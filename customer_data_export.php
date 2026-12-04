<?php # /customer_data_export.php v:1.3.3 d:2026-12-02 i:evs
# Samler alt om én kunde (stamdata, kontaktpersoner, fakturaer, tilbud, faste fakturaer, webordrer, mails) til en
# indsigtsanmodning (GDPR art. 15). Kun eksport - sletning ville støde mod bogføringslovens opbevaringspligt.
# Kun administrator: personoplysninger.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/invoice_layouts.inc.php';  // il_column_exists()

$cust_id = isset($_GET['cust_id']) ? (int)$_GET['cust_id'] : 0;

$cust_res = DB::query($conn, "SELECT cust_id, cust_name FROM customers ORDER BY cust_name ASC");
$cust_options = ['' => lang('@Select a customer') . '...'];
while ($cr = DB::fetch_assoc($cust_res)) { $cust_options[$cr['cust_id']] = $cr['cust_name']; }

function gdpr_collect_customer_data($conn, int $cust_id): ?array {
    $cust = DB::fetch_assoc(DB::query($conn, "SELECT * FROM customers WHERE cust_id = $cust_id"));
    if (!$cust) return null;

    $data = ['customer' => $cust, 'invoices' => [], 'quotes' => [], 'recurring_invoices' => [], 'sent_mail' => []];

    $disc = invoice_discount_sql($conn);
    // Kreditnotaer har credit_note_no (ikke invoice_no); fakturaens egne personoplysninger (leveringsadresse,
    // reference, note) er med.
    $cn_col  = il_column_exists($conn, 'invoices', 'credit_note_no') ? 'credit_note_no, ' : '';
    $inv_res = DB::query($conn, "SELECT invoice_no, {$cn_col}credit_ref, inv_date, inv_due_date, inv_status, currency, delivery_address, cust_reference, inv_note,
            (SELECT COALESCE(SUM(quantity * price_each $disc * (100 + line_vat_rate) / 100.0), 0)
             FROM invoice_lines WHERE inv_id = i.inv_id) AS total      -- (i fakturaens egen valuta, som står ved siden af - ikke omregnet til kroner)
        FROM invoices i WHERE cust_id = $cust_id ORDER BY inv_date DESC");
    while ($r = DB::fetch_assoc($inv_res)) { $data['invoices'][] = $r; }

    // (som fakturaerne: leveringsadresse, kundens reference og note er også personoplysninger - de manglede for tilbud og
    // faste fakturaer)
    $q_res = @DB::query($conn, "SELECT quote_no, quote_date, valid_until, status, delivery_address, cust_reference, quote_note FROM quotes WHERE cust_id = $cust_id ORDER BY quote_date DESC");
    if ($q_res) { while ($r = DB::fetch_assoc($q_res)) { $data['quotes'][] = $r; } }

    $ri_res = @DB::query($conn, "SELECT interval_type, next_run_date, is_active, delivery_address, cust_reference, inv_note FROM recurring_invoices WHERE cust_id = $cust_id");
    if ($ri_res) { while ($r = DB::fetch_assoc($ri_res)) { $data['recurring_invoices'][] = $r; } }

    // Også mails til kontaktpersonernes adresser.
    $mail_to = [];
    if (!empty($cust['cust_email'])) $mail_to[] = strtolower(trim($cust['cust_email']));
    $ce_res = @DB::query($conn, "SELECT contact_email FROM customer_contacts WHERE cust_id = $cust_id AND contact_email IS NOT NULL AND contact_email != ''");
    while ($ce_res && ($ce = DB::fetch_assoc($ce_res))) $mail_to[] = strtolower(trim($ce['contact_email']));
    $mail_to = array_unique($mail_to);
    if ($mail_to) {
        $in = implode(',', array_map(fn($m) => "'" . DB::escape($conn, $m) . "'", $mail_to));
        $m_res = @DB::query($conn, "SELECT sent_at, to_email, subject, success FROM mail_log WHERE LOWER(to_email) IN ($in) ORDER BY sent_at DESC");
        if ($m_res) { while ($r = DB::fetch_assoc($m_res)) { $data['sent_mail'][] = $r; } }
    }

    // Kontaktpersoner og webbutiksordrer rummer også kundens personoplysninger.
    $data['contacts'] = [];
    $c_res = @DB::query($conn, "SELECT * FROM customer_contacts WHERE cust_id = $cust_id");
    if ($c_res) { while ($r = DB::fetch_assoc($c_res)) { unset($r['cust_id']);  $data['contacts'][] = $r; } }
    $data['web_shop_orders'] = [];
    $o_res = @DB::query($conn, "SELECT o.kind, o.external_id, o.order_date, o.customer_name, o.gross, o.status, o.payload
                                FROM shop_orders o LEFT JOIN invoices i ON i.inv_id = o.inv_id
                                WHERE o.cust_id = $cust_id OR i.cust_id = $cust_id ORDER BY o.order_date DESC");
    if ($o_res) { while ($r = DB::fetch_assoc($o_res)) { $r['payload'] = json_decode((string)$r['payload'], true);  $data['web_shop_orders'][] = $r; } }

    return $data;
}

if (isset($_GET['download']) && $cust_id > 0) {
    $data = gdpr_collect_customer_data($conn, $cust_id);
    if ($data === null) redirect('customer_data_export.php', '@Customer not found', 'error');      // (var en hvid side)

    if (ob_get_level()) ob_end_clean();
    $safe_name = preg_replace('/[^A-Za-z0-9_-]/', '_', $data['customer']['cust_name']);
    $filename = 'GDPR_' . $safe_name . '_' . date('Y-m-d') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    // JSON_INVALID_UTF8_SUBSTITUTE: uden dette flag fejler json_encode TAVST i stedet for reelt ugyldig
    // UTF-8-data. Erstatter den ugyldige byte med Unicode-erstatningstegnet i stedet for at fejle - eksporten skal
    // virke for ENHVER kunde, uanset om deres stamdata tilfældigvis er korrupt fra før.
    echo json_encode(['generated_at' => date('c'), 'data' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

htm_Header('@Customer Data Export (GDPR)');
showMenu();

echo "<div style='max-width:900px; margin:0 auto; padding:10px;'>";
htm_Card_('@Customer Data Export (GDPR)', 900);
htm_Note(lang('@Collects everything the system holds about one customer - master data, invoices, quotes, recurring invoice templates, and sent emails - into a single document, for responding to a data access request (GDPR Art. 15). This is an EXPORT tool only - it does not delete or anonymize anything, since bookkeeping-posted invoices must be retained for 5 years under Danish bookkeeping law regardless.'), 'font-size:0.9em; margin-top:-5px;');

echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:20px;">';
echo '<div style="flex:1;">';
htm_Field(icon: 'fa-user', labl: '@Customer', name: 'cust_id', valu: (string)$cust_id, type: 'sele', opti: $cust_options, wdth: '100%');
echo '</div>';
htm_Button(labl: '@Show', type: 'primary', attr: 'data-hint="'.lang('@Show all data held for this customer').'"');
echo '</form>';

if ($cust_id > 0) {
    $data = gdpr_collect_customer_data($conn, $cust_id);
    if ($data === null) {
        htm_Alert(lang('@Customer not found'), 'error');
    } else {
        echo '<div style="margin-bottom:15px;">';
        htm_Button(icon: 'fa-download', labl: '@Download as JSON', type: 'success', link: 'customer_data_export.php?cust_id=' . $cust_id . '&download=1',
            attr: 'data-hint="'.lang('@Download this data as a single JSON file').'"');
        echo '</div>';

        echo '<h4>' . lang('@Master Data') . '</h4>';
        $master_rows = [];
        foreach ($data['customer'] as $k => $v) { $master_rows[] = [htmlspecialchars($k), htmlspecialchars((string)($v ?? ''))]; }
        htm_Table(['@Field', '@Value'], $master_rows, 'gdprMasterTbl', 20);

        echo '<h4>' . lang('@Invoices') . ' (' . count($data['invoices']) . ')</h4>';
        if (empty($data['invoices'])) {
            htm_Note(lang('@None found.'), 'font-style:italic;');
        } else {
            $rows = [];
            // (visningen på brugerens sprog og datoformat - status stod som databasens "sent"/"paid", datoen som 2026-12-02;
            // JSON-filen beholder de rå værdier)
            $gd_date = fn($d) => tc_is_date(substr((string)$d, 0, 10)) ? date(CONF_DATE_FORMAT, strtotime(substr((string)$d, 0, 10))) : htmlspecialchars((string)$d);
            foreach ($data['invoices'] as $r) { $rows[] = [htmlspecialchars((string)(!empty($r['invoice_no']) ? $r['invoice_no'] : (!empty($r['credit_note_no']) ? 'KN-' . str_pad((string)$r['credit_note_no'], 6, '0', STR_PAD_LEFT) : '---'))), $gd_date($r['inv_date']), tc_invoice_status_label($r['inv_status']), fmt_dk((float)$r['total']) . ' ' . htmlspecialchars((string)$r['currency'])]; }
            htm_Table(['@Invoice No', '@Date', '@Status', '@Total'], $rows, 'gdprInvTbl', 50);
        }

        echo '<h4>' . lang('@Quotes') . ' (' . count($data['quotes']) . ')</h4>';
        if (empty($data['quotes'])) {
            htm_Note(lang('@None found.'), 'font-style:italic;');
        } else {
            $rows = [];
            $gd_date = fn($d) => tc_is_date(substr((string)$d, 0, 10)) ? date(CONF_DATE_FORMAT, strtotime(substr((string)$d, 0, 10))) : htmlspecialchars((string)$d);
            foreach ($data['quotes'] as $r) { $rows[] = ['T-' . str_pad((string)$r['quote_no'], 6, '0', STR_PAD_LEFT), $gd_date($r['quote_date']), htmlspecialchars(lang('@' . ucfirst((string)$r['status'])))]; }      // (T-nummeret som på tilbuddet)
            htm_Table(['@Quote No', '@Date', '@Status'], $rows, 'gdprQuoteTbl', 50);
        }

        echo '<h4>' . lang('@Sent Mail Log') . ' (' . count($data['sent_mail']) . ')</h4>';
        if (empty($data['sent_mail'])) {
            htm_Note(lang('@None found.'), 'font-style:italic;');
        } else {
            $rows = [];
            foreach ($data['sent_mail'] as $r) { $rows[] = [date(CONF_DATE_FORMAT . ' H:i', strtotime(db_ts_local($r['sent_at']))), htmlspecialchars((string)$r['subject']), $r['success'] ? lang('@Yes') : lang('@No')]; }
            htm_Table(['@Date', '@Subject', '@Success'], $rows, 'gdprMailTbl', 50);
        }
    }
}

htm_Card_end();
echo "</div>";
htm_Footer();
