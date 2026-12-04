<?php # /send_invoice_action.php v:1.3.2 d:2026-11-30 i:evs
# AJAX-handler der mailer en faktura til kunden. Kræver at fakturaen allerede er bogført (kladder kan ikke sendes).
# Status sættes til 'sent' efter afsendelse - men en betalt/krediteret faktura rulles ikke tilbage. Logges til
# revisionssporet. Fejl logges; svaret er ren JSON.
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);
header('Content-Type: application/json');

try {
    require_once 'inc/auth.inc.php';
    require_once 'inc/db_connect.inc.php';
    require_once 'inc/mail_handler.lib.php';
    require_once 'inc/php2htm.lib.php';
    require_once 'inc/audit.inc.php';
    require_once 'inc/invoice_pdf_archive.inc.php';

    // tbl_maillog oprettes af db-setup (create_all_tables) - ikke længere ved hver afsendelse. Mangler den på en
    // gammel installation, springes loggen over (al udgående post logges også centralt i mail_log af sendTinyMail()).
    $has_maillog = db_has_table($conn, 'tbl_maillog');

    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id === 0) {
        echo json_encode(['success' => false, 'error' => lang('@Invalid ID')]);
        exit;
    }

    $has_cust_lang_col_si = db_has_column($conn, 'customers', 'cust_language');
    $cust_lang_select_si = $has_cust_lang_col_si ? ", c.cust_language" : "";

    $sql = "SELECT i.*, c.cust_name, c.cust_email $cust_lang_select_si FROM invoices i JOIN customers c ON i.cust_id = c.cust_id WHERE i.inv_id = $id";
    $res = DB::query($conn, $sql);
    if (!$res) throw new Exception("Database error: " . DB::error($conn));
    $inv = DB::fetch_assoc($res);
    if (!$inv) {
        echo json_encode(['success' => false, 'error' => lang('@Invoice or customer not found')]);
        exit;
    }
    require_once __DIR__ . '/inc/doc_paper.inc.php';
    if ($has_cust_lang_col_si) $inv['cust_language'] = doc_customer_lang($conn, (int)$inv['cust_id']);      // (udenlandsk kunde uden valgt sprog: engelsk)

    // KRITISK: en kladde-faktura (aldrig bogført - intet fakturanummer,
    // ingen posteringer, intet lagertræk) kunne før mailes til kunden og
    // derefter blive markeret 'sent' nedenfor, som om den var en færdig,
    // bogført faktura - fakturaindhold og bogholderi kunne dermed glide fra
    // hinanden. Kræv nu at fakturaen er bogført (invoice_post_action.php)
    // FØR den kan sendes. Fundet ved en faktura-/fakturaflow-gennemgang.
    if (strtolower($inv['inv_status']) === 'draft') {
        echo json_encode(['success' => false, 'error' => lang('@This invoice is still a draft and must be posted before it can be sent.')]);
        exit;
    }

    // (uden mailadresse kom mailbibliotekets egen fejl, der lignede en fejl i mailopsætningen - som kontoudtoget nu)
    if (trim((string)($inv['cust_email'] ?? '')) === '') {
        echo json_encode(['success' => false, 'error' => lang('@The customer has no email address - add one on the customer card first.')]);
        exit;
    }

    // PDF'en gemmes som permanent arkivkopi (invoice_store_uploaded_pdf, inc/invoice_pdf_archive.inc.php) og bruges
    // som vedhæftning.
    $store_result = invoice_store_uploaded_pdf($conn, $id);
    if (!$store_result['success']) {
        echo json_encode(['success' => false, 'error' => $store_result['error']]);
        exit;
    }
    $pdfPath = $store_result['path'];

    // En kreditnota får "Kreditnota KN-000012" i emnelinjen.
    $is_credit_note = !empty($inv['credit_ref']);
    $invoice_number = !empty($inv['invoice_no']) ? $inv['invoice_no'] : ($is_credit_note && !empty($inv['credit_note_no']) ? 'KN-' . str_pad($inv['credit_note_no'], 6, '0', STR_PAD_LEFT) : $id);
    $f_no = !empty($inv['invoice_no']) ? '#' . str_pad($inv['invoice_no'], 6, "0", STR_PAD_LEFT)
          : ($is_credit_note && !empty($inv['credit_note_no']) ? 'KN-' . str_pad($inv['credit_note_no'], 6, '0', STR_PAD_LEFT) : '#' . $id);
    $doc_key  = $is_credit_note ? '@Credit Note' : '@Invoice';
    $text_key = $is_credit_note ? "@Hi %s,\n\nPlease find your credit note attached.\n\nBest regards," : "@Hi %s,\n\nPlease find your invoice attached.\n\nBest regards,";

    // NYT: samme princip som invoice_view.php's papir-sprogskift - kun emnelinjen (den eneste lang-afhængige del
    // af selve mailen her) skiftes midlertidigt til kundens sprog, straks tilbagerullet bagefter.
    if ($has_cust_lang_col_si && !empty($inv['cust_language'])) {
        require_once __DIR__ . '/inc/doc_paper.inc.php';
        doc_lang_push((string)$inv['cust_language']);
        $subject = lang($doc_key) . ' ' . $f_no;
        $default_text = sprintf(lang($text_key), $inv['cust_name']);
        $si_label = tc_mail_doc_label($is_credit_note ? 'Kreditnota' : 'Faktura', $doc_key);
        $pay_label = lang('@Pay online:');
        doc_lang_pop();
    } else {
        $subject = lang($doc_key) . ' ' . $f_no;
        $si_label = tc_mail_doc_label($is_credit_note ? 'Kreditnota' : 'Faktura', $doc_key);
        $default_text = sprintf(lang($text_key), $inv['cust_name']);
        $pay_label = lang('@Pay online:');
    }

    // Her sikrer vi os, at funktionen get_settings rent faktisk eksisterer i dit miljø
    $sys_settings = function_exists('get_settings') ? get_settings($conn) : [];

    if (isset($_POST['custom_body']) && trim($_POST['custom_body']) !== '') {
        $body = nl2br(htmlspecialchars($_POST['custom_body']));
    } else {
        // Standardteksten er oversat til kundens sprog og escapes én gang (herunder).
        $fallback_text = (!$is_credit_note && tc_custom_mail_body($sys_settings) !== '') ? tc_custom_mail_body($sys_settings) : $default_text;
        $body = nl2br(htmlspecialchars($fallback_text));
    }
    // Betalingslinket gennem webbutikken (shop_pay_link()) - kun på en åben faktura, når en butik har en skabelon
    require_once __DIR__ . '/inc/shop.inc.php';
    $pay_url = $is_credit_note ? null : shop_pay_link($conn, (int)$id);
    if ($pay_url) $body .= '<br><br><strong>' . htmlspecialchars($pay_label) . '</strong> <a href="' . htmlspecialchars($pay_url) . '">' . htmlspecialchars($pay_url) . '</a>';

    // KØR SELVE AFSENDELSEN
    $result = sendTinyMail($inv['cust_email'], $inv['cust_name'], $subject, $body, $pdfPath, $invoice_number, $si_label ?? 'Faktura');

    // ANALYSER REEL STATUS FRA MAIL-HANDLEREN
    if (isset($result['success']) && $result['success'] == true) {
        $log_status = 'Sendt';
        $_SESSION['tc_sent_invoice'] = $id;      // (invoice_view.php viser kun "sendt"-bekræftelsen efter en reel afsendelse)
        $log_msg = 'Mail afleveret fejlfrit til den lokale mail-server/relay.';

        // Status sættes kun til 'sent', hvis fakturaen ikke er betalt, krediteret eller en kreditnota - en gensendt kopi må
        // ikke rulle status tilbage.
        if (!in_array(strtolower($inv['inv_status']), ['paid', 'credited', 'credit'], true)) {
            // (statussen tjekkes også i selve UPDATE: mailen tager tid, og en betaling registreret imens blev rullet tilbage til 'sent')
            DB::query($conn, "UPDATE invoices SET inv_status = 'sent' WHERE inv_id = $id AND LOWER(inv_status) NOT IN ('paid', 'credited', 'credit', 'draft')");
            log_action($conn, 'MARK_INVOICE_SENT', 'invoices', $id,
                ['status' => $inv['inv_status']], ['status' => 'sent', 'to' => $inv['cust_email']]);
        }

        // PDF'en er en permanent arkivkopi (bogføringslovens opbevaringskrav) og slettes ikke.
    } else {
        $log_status = 'Fejl';
        $log_msg = isset($result['error']) ? $result['error'] : 'Ukendt fejl opstået i sendTinyMail()biblioteket.';
    }

    // SKRIV DET HISTORISKE BEVIS - via DB::insert() (cross-engine, parameteriseret,
    // ingen manuel stmt-håndtering og ingen MySQL-specifik NOW()).
    if ($has_maillog) DB::insert($conn, 'tbl_maillog', [
        'faktura_id'     => $id,
        'modtager_mail'  => $inv['cust_email'],
        'afsendt_dato'   => date('Y-m-d H:i:s'),
        'status'         => $log_status,
        'server_respons' => $log_msg,
    ]);

    echo json_encode($result);
    exit;

} catch (Throwable $e) {
    error_log('[send_invoice_action] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $sys_err = lang('@PHP Error:') . ' ' . $e->getMessage();      // (fil og linje kun i loggen - ikke serverens stier til browseren)

    // Log-forsøget må ALDRIG selv kunne kaste en uhåndteret fejl videre - det
    // var netop det der før gjorde en almindelig fejl (fx mail-serverfejl) til
    // en hård 500 i stedet for en pæn JSON-fejlbesked til browseren.
    try {
        if (isset($conn) && isset($id) && $id > 0 && !empty($has_maillog)) {
            DB::insert($conn, 'tbl_maillog', [
                'faktura_id'     => $id,
                'modtager_mail'  => isset($inv['cust_email']) ? $inv['cust_email'] : 'unknown',
                'afsendt_dato'   => date('Y-m-d H:i:s'),
                'status'         => 'Fejl',
                'server_respons' => $sys_err,
            ]);
        }
    } catch (Throwable $log_e) {
        error_log('[send_invoice_action] Kunne heller ikke logge fejlen: ' . $log_e->getMessage());
    }

    echo json_encode([
        'success' => false,
        'error' => $sys_err
    ]);
    exit;
}
?>
