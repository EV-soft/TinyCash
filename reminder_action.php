<?php # /reminder_action.php v:1.3.2 d:2026-11-24 i:evs
# Sender rykker-mailen for reminders.php og opdaterer reminder_sent_at/reminder_count via sendTinyMail().
# send_single_reminder() deles af enkelt-afsendelsen og reminders.php's "Send valgte rykkere".
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/mail_handler.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/invoice_layouts.inc.php';  // il_column_exists()
require_once 'inc/reminder.inc.php';
require_once 'inc/doc_paper.inc.php';      // (doc_uploaded_pdf())

/**
 * Sender én rykker for fakturaen med id $id. Returnerer status som en
 * af: 'sent', 'already_sent_today', 'error' (ugyldig/ikke-rykkerbar
 * faktura, eller mailen fejlede reelt).
 */
// $by_post: rykkeren er udskrevet og sendt med posten (rykkerblanketten) - ingen mail, men den tælles og gebyret bogføres
// $pdf: rykkerblanketten som PDF (fra reminder_view.php) - vedhæftes mailen
function send_single_reminder($conn, array $s, int $id, bool $by_post = false, ?string $pdf = null): string {
    if ($id <= 0) return 'error';

    // reminder_due() håndhæver også kundens fravalg af rykkere her på serveren, ikke kun i listen.
    $inv = reminder_fetch($conn, $id);      // (se inc/reminder.inc.php - fælles med rykkerblanketten)
    if (!$inv || !reminder_due($inv)) return 'not_due';      // (fik før beskeden "tjek dine mailindstillinger")
    $reminder_no = (int)$inv['reminder_count'] + 1;

    // Claim: højst én rykker pr. faktura pr. dag - et dobbeltklik eller to faner sender ikke to.
    $today_start = date('Y-m-d') . ' 00:00:00';
    $now         = date('Y-m-d H:i:s');
    $old_sent_at = $inv['reminder_sent_at']; // til evt. tilbagerulning, se nedenfor
    $claim_sql   = $old_sent_at
        ? "UPDATE invoices SET reminder_sent_at = '$now' WHERE inv_id = $id AND reminder_sent_at < '$today_start'"
        : "UPDATE invoices SET reminder_sent_at = '$now' WHERE inv_id = $id AND reminder_sent_at IS NULL";
    $claim_res = DB::query($conn, $claim_sql);
    if (!$claim_res || DB::affected_rows($conn, $claim_res) < 1) {
        // Enten et tabt kapløb mod en anden, samtidig anmodning, eller der
        // allerede er sendt en rykker for denne faktura i dag.
        return 'already_sent_today';
    }

    // Rykkeren skrives på kundens sprog (som send_invoice_action.php); sproget rulles tilbage, når mailen er bygget.
    require_once __DIR__ . '/inc/doc_paper.inc.php';
    doc_lang_push((string)($inv['cust_language'] ?? ''));
    if (!rf_ready($conn)) $s['reminder_fee_amount'] = 0;      // (et gebyr der ikke kan bogføres, kræves heller ikke)
    $rm = reminder_compose($s, $inv, $reminder_no, $old_sent_at);      // (tekst, beløb og gebyr - samme som blanketten)
    $subject   = $rm['subject'];
    $body_text = $rm['body_text'];
    $body = nl2br(htmlspecialchars($body_text));
    $rm_label = tc_mail_doc_label('Rykker', '@Payment Reminder');
    doc_lang_pop();

    $result = $by_post ? ['success' => true] : sendTinyMail($inv['cust_email'], $inv['cust_name'], $subject, $body, $pdf, $inv['invoice_no'], $rm_label);

    if (isset($result['success']) && $result['success'] == true) {
        DB::query($conn, "UPDATE invoices SET reminder_count = reminder_count + 1 WHERE inv_id = $id");
        // Gebyret bogføres (debet debitor, kredit gebyrkontoen) og lægges på fakturaen - før stod det kun i teksten
        $fee_voucher = 0;
        if ($rm['fee'] > 0) {
            // (rf_post_fee() er atomisk - fejler den, står der intet halvt bilag; rykkeren er sendt, gebyret logges som 0)
            try { $fee_voucher = rf_post_fee($conn, $id, (float)$rm['fee'], $reminder_no, date('Y-m-d')); }
            catch (\Throwable $e) {
                $fee_voucher = 0;  error_log('[reminder fee] faktura ' . $id . ': ' . $e->getMessage());
                // Rykkeren (med gebyret i teksten) ER sendt - brugeren skal vide at gebyret ikke står på fakturaen (før kun i fejlloggen)
                flash(sprintf(lang('@The reminder for invoice #%s was sent, but the reminder fee could not be posted: %s'), htmlspecialchars((string)$inv['invoice_no']), htmlspecialchars($e->getMessage())), 'warning');
            }
        }
        log_action($conn, 'SEND_REMINDER', 'invoices', $id,
            ['reminder_count' => (int)$inv['reminder_count']],
            ['reminder_count' => (int)$inv['reminder_count'] + 1, 'to' => $by_post ? 'post' : $inv['cust_email'], 'days_overdue' => $rm['days_overdue'],
             'fee' => $fee_voucher ? $rm['fee'] : 0, 'fee_voucher' => $fee_voucher]);      // (gebyret: rykkerblanketten viser det for en sendt rykker)
        return 'sent';
    }

    // Mailen fejlede reelt - rul claim'et tilbage, så en efterfølgende
    // legitim gensendelse (fx efter at mailindstillingerne er rettet) ikke
    // blokeres af "allerede rykket i dag" for noget der faktisk aldrig blev
    // sendt.
    $revert_sql = $old_sent_at
        ? "UPDATE invoices SET reminder_sent_at = '" . DB::escape($conn, $old_sent_at) . "' WHERE inv_id = $id"
        : "UPDATE invoices SET reminder_sent_at = NULL WHERE inv_id = $id";
    DB::query($conn, $revert_sql);
    $GLOBALS['rm_mail_error'] = (string)($result['error'] ?? '');      // (mailserverens egen fejl - fx "Mail er ikke sat op")
    return 'error';
}

// Beskeden for en rykker der ikke blev sendt: hvorfor (ikke rykkerbar, eller mailserverens egen fejl)
function rm_status_text(string $status): string {
    if ($status === 'already_sent_today') return lang('@A reminder was already sent for this invoice today - please wait until tomorrow to send another.');
    if ($status === 'not_due') return lang('@This invoice cannot be reminded - it is paid, not yet overdue, or the customer is excluded from reminders.');
    $err = trim((string)($GLOBALS['rm_mail_error'] ?? ''));
    return lang('@Could not send the reminder. Check your mail settings.') . ($err !== '' ? ' (' . $err . ')' : '');
}

$s = get_settings($conn);

// --- BULK-FLOW (bruger-anmodet): POST med ids[] - "Send valgte rykkere" ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ids']) && is_array($_POST['ids'])) {
    $sent = 0; $failed = 0;
    foreach ($_POST['ids'] as $raw_id) {
        $status = send_single_reminder($conn, $s, (int)$raw_id);
        if ($status === 'sent') { $sent++; } else { $failed++; }
    }
    // (en kunde der har fravalgt rykkere, tæller også som "kunne ikke sendes" - se send_single_reminder())
    redirect('reminders.php', $failed > 0
        ? sprintf(lang('@%d reminder(s) sent. %d could not be sent (already reminded today, already paid, excluded from reminders, or a mail error) - please check them individually.'), $sent, $failed)
        : sprintf(lang('@%d reminder(s) sent successfully.'), $sent), $failed > 0 ? 'warning' : 'success');
    ob_end_flush();
    exit;
}

// --- ENKELT-FLOW (uændret ekstern adfærd) ---
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) { redirect("reminders.php"); }

// Fra rykkerblanketten: blanketten som PDF vedhæftes, svaret er JSON (docPdfSend() i inc/doc_design.inc.php)
if (!empty($_POST['ajax'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    $pdf = doc_uploaded_pdf();
    if ($pdf === null) { echo json_encode(['success' => false, 'error' => lang('@The PDF could not be made - nothing was sent.')]);  exit; }
    $status = send_single_reminder($conn, $s, $id, false, $pdf);
    if ($status === 'sent') {
        flash(lang('@Reminder sent successfully.'));
        echo json_encode(['success' => true, 'redirect' => "reminder_view.php?id=$id"]);
    } else {
        echo json_encode(['success' => false, 'error' => rm_status_text($status)]);
    }
    exit;
}
$by_post = ($_GET['mode'] ?? '') === 'post';      // (fra rykkerblanketten: udskrevet og sendt med posten)
$status = send_single_reminder($conn, $s, $id, $by_post);
if ($by_post) {
    redirect("reminder_view.php?id=$id", $status === 'sent' ? '@The reminder is registered as sent by post.' : ($status === 'already_sent_today'
        ? '@A reminder was already sent for this invoice today - please wait until tomorrow to send another.' : '@The reminder could not be registered.'), $status === 'sent' ? 'success' : 'warning');
}
if ($status === 'sent') {
    redirect('reminders.php', '@Reminder sent successfully.');
} elseif ($status === 'already_sent_today') {
    redirect('reminders.php', '@A reminder was already sent for this invoice today - please wait until tomorrow to send another.', 'warning');
} else {
    redirect('reminders.php', htmlspecialchars(rm_status_text($status)), 'error');
}
ob_end_flush();
exit;
?>
