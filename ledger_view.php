<?php # /ledger_view.php v:1.3.5 d:2026-11-29 i:evs
# bilagsdato brugte hårdkodet d.m.Y i stedet for CONF_DATE_FORMAT
# v1.5.0: bogførte posteringer (har voucher_no) er nu urørlige UANSET
# periodelås - kun Annullér vises. Slet er kun tilbage til ikke-bogførte
# manuelle/legacy-poster (§C1, bogforingslov-compliance).
# v1.6.0: Annullér-modposteringens egen journalpost manglede et voucher_no -
# fundet ved en systematisk gennemgang af alle "INSERT INTO journal"-steder
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';   // log_action() - revisionsspor for slet/annullér
require_once 'inc/reconcile.inc.php';   // reconcile_reopen_bank_line()

// --- DELETE JOURNAL ENTRY LOGIC ---
// Hovedbogen må ses af alle niveauer, men annullering og sletning er bogføring - niveau 3, som journal_entry.php.
$lv_can_edit = ((int)($_SESSION['user_level'] ?? 1) >= 3);
if (!$lv_can_edit && isset($_GET['action']) && in_array($_GET['action'], ['delete_jou', 'cancel_jou'], true)) {
    redirect('ledger_view.php', '@Access denied', 'error');
}
if (isset($_GET['action']) && $_GET['action'] == 'delete_jou' && isset($_GET['jou_id'])) {
    $jou_id = (int)$_GET['jou_id'];

    // Server-side håndhævelse - IKKE kun UI-knapskjul, da action-URL'en kan
    // kaldes direkte. Bogført (har voucher_no) er urørlig uanset periodelås;
    // ellers gælder den gamle periodelås-regel.
    $jrow = DB::fetch_assoc(DB::query($conn, "SELECT jou_date, voucher_no FROM journal WHERE jou_id = $jou_id"));
    if (!$jrow) redirect('ledger_view.php', '@Not found - it may already have been deleted.', 'error');      // (meldte "slettet" om en postering der ikke fandtes - dobbeltklik, en anden fane)
    if (!empty($jrow['voucher_no'])) {
        redirect('ledger_view.php', '@This entry is posted and can never be deleted, only reversed with an opposite counter-posting.', 'error');
    }
    if ($jrow && is_date_locked($conn, $jrow['jou_date'])) {
        redirect('ledger_view.php', '@This entry is in a locked accounting period and cannot be deleted.', 'error');
    }

    // Log de FULDE gamle værdier (journal + alle ledger-linjer) FØR sletning,
    // så der altid findes et spor i audit_log - selv efter rækkerne er væk.
    $jou_full = DB::fetch_assoc(DB::query($conn, "SELECT * FROM journal WHERE jou_id = $jou_id"));
    $led_rows = [];
    $lres = DB::query($conn, "SELECT * FROM ledger WHERE jou_id = $jou_id");
    while ($lr = DB::fetch_assoc($lres)) { $led_rows[] = $lr; }
    DB::begin_transaction($conn);
    try {
        if (DB::query($conn, "DELETE FROM ledger WHERE jou_id = $jou_id") === false || DB::query($conn, "DELETE FROM journal WHERE jou_id = $jou_id") === false) {
            throw new Exception((string)DB::error($conn));
        }
        // (i samme transaktion - før stod sletningen i revisionssporet, også når den fejlede og blev rullet tilbage)
        log_action($conn, 'DELETE_JOURNAL_ENTRY', 'journal', $jou_id, ['journal' => $jou_full, 'ledger_lines' => $led_rows], null);

        DB::commit($conn);
        redirect('ledger_view.php', '@Journal entry and all related ledger lines have been deleted.');
    } catch (Exception $e) {
        DB::rollback($conn);
        redirect('ledger_view.php', lang('@Error:') . ' ' . htmlspecialchars($e->getMessage()), 'error');      // (var en hvid side med en hårdkodet dansk tekst)
    }
}

// --- ANNULLÉR (MODPOSTERING) LOGIC --- Den korrekte rettelsesmetode jf. bogføringsloven: originalen røres IKKE
// (kun et is_cancelled-flag), og en ny modsat postering tilføjes med dags dato. Virker UANSET periodelås - det er
// netop mekanismen til at rette låste perioder. Kun manuelle posteringer og bankposteringer kan vendes her;
// dokumenter (faktura, udgift, afskrivning, årsafslutning ...) annulleres fra deres egen side.
const LEDGER_DOC_TRANS_TYPES = ['credit_note', 'expense', 'expense_payment', 'shop_day', 'year_end_close', 'bad_debt_writeoff', 'cancellation',
                                'depreciation', 'fixed_asset_cancellation', 'fixed_asset_disposal', 'fixed_asset_acquisition', 'chart_switch',
                                'shop_payout', 'payroll', 'accrual', 'reminder_fee', 'stock_value'];      // (et lønbilag annulleres fra Lønbilag - payroll_cancel(); et
                                // rykkergebyr står på fakturaen (invoice_fees) og lagerværdien rettes ved en ny optælling - en vending her efterlod dem)
// Posteringer uden trans_type der rører debitor- eller kreditorkontoen: fakturaens bogføring, betalinger af
// fakturaer og udgifter (bankafstemningen) (jou_id => true)
function ledger_debtor_jous($conn, ?int $only = null): array {
    $st  = get_settings($conn);
    $deb = (int)($st['conf_acc_debitor'] ?? 8100);  $cre = (int)($st['conf_acc_creditor'] ?? 4000);
    $out = [];
    $r = DB::query($conn, "SELECT DISTINCT l.jou_id FROM ledger l JOIN journal j ON j.jou_id = l.jou_id
                           WHERE l.acc_id IN ($deb, $cre) AND (j.trans_type IS NULL OR j.trans_type IN ('', 'bank_direct'))" . ($only ? " AND l.jou_id = $only" : ''));
    if ($r) while ($x = DB::fetch_assoc($r)) $out[(int)$x['jou_id']] = true;
    // ... og bankposteringer der har oprettet en (bogført) udgift med samme bilagsnummer - rettes via udgiften
    $r = DB::query($conn, "SELECT DISTINCT j.jou_id FROM journal j JOIN expenses e ON e.voucher_no = j.voucher_no
                           WHERE (j.trans_type IS NULL OR j.trans_type IN ('', 'bank_direct'))" . ($only ? " AND j.jou_id = $only" : ''));
    if ($r) while ($x = DB::fetch_assoc($r)) $out[(int)$x['jou_id']] = true;
    return $out;
}
function ledger_is_doc_entry(array $jou, array $debtor_jous): bool {
    return in_array((string)($jou['trans_type'] ?? ''), LEDGER_DOC_TRANS_TYPES, true) || isset($debtor_jous[(int)$jou['jou_id']]);
}

if (isset($_GET['action']) && $_GET['action'] == 'cancel_jou' && isset($_GET['jou_id'])) {
    $jou_id = (int)$_GET['jou_id'];

    $orig = DB::fetch_assoc(DB::query($conn, "SELECT * FROM journal WHERE jou_id = $jou_id"));
    if (!$orig) {
        redirect('ledger_view.php', '@Entry not found or has no ledger lines to reverse.', 'error');
    }
    if (ledger_is_doc_entry($orig, ledger_debtor_jous($conn, $jou_id))) {
        redirect('ledger_view.php', '@This entry belongs to an invoice, a payment, a credit note, an expense, a depreciation or the year-end closing - correct it there (credit note, cancel the expense ...). A reversal here would leave the document unchanged.', 'error');
    }
    if ((int)($orig['is_cancelled'] ?? 0) === 1) {
        redirect('ledger_view.php', '@This entry has already been reversed.', 'error');
    }
    // Modposteringen dateres i dag - som enhver anden postering må den ikke lande i en låst periode (tjekket manglede)
    if (is_date_locked($conn, date('Y-m-d'))) {
        redirect('ledger_view.php', "@Today's date is in a locked accounting period and this cannot be posted.", 'error');
    }

    $lines = [];
    $lres = DB::query($conn, "SELECT acc_id, amount FROM ledger WHERE jou_id = $jou_id");
    while ($lr = DB::fetch_assoc($lres)) { $lines[] = $lr; }

    if (empty($lines)) {
        redirect('ledger_view.php', '@Entry not found or has no ledger lines to reverse.', 'error');
    }

    DB::begin_transaction($conn);
    try {
        $today       = date('Y-m-d');
        // Teksten henviser til bilagsnummeret (det revisoren slår op på). Modposteringen har sit eget bilagsnummer og arver
        // originalens valuta; en Diverse postering med projekt giver modposteringen samme projekt, så beløbet trækkes ud af
        // projektets regnskab igen (se project_ledger_sql())
        $cancel_proj = (($orig['trans_type'] ?? '') === 'manual' && !empty($orig['proj_id'])) ? (int)$orig['proj_id'] : null;
        [$new_jou_id, $cancel_voucher_no] = journal_insert($conn, $today,
            sprintf(lang('@Reversal of voucher %s'), !empty($orig['voucher_no']) ? (string)$orig['voucher_no'] : '#' . $jou_id) . ': ' . $orig['jou_text'],
            'cancellation', null, $cancel_proj, $orig['currency'] ?? null);

        foreach ($lines as $l) {
            ledger_post($conn, $new_jou_id, (int)$l['acc_id'], -1 * (float)$l['amount'], true);      // (modpostering - se ledger_post())
        }

        // WHERE is_cancelled = 0 + DB::affected_rows gør tjek og skrivning atomisk - to samtidige annulleringer giver ikke
        // to modposteringer.
        $cancel_upd = DB::query($conn, "UPDATE journal SET is_cancelled = 1 WHERE jou_id = $jou_id AND is_cancelled = 0");
        if (!$cancel_upd || DB::affected_rows($conn, $cancel_upd) < 1) {
            throw new Exception(lang('@This entry was already cancelled by another, simultaneous request (race) - nothing was duplicated.'));
        }

        log_action($conn, 'CANCEL_JOURNAL_ENTRY', 'journal', $jou_id,
            ['is_cancelled' => 0],
            ['is_cancelled' => 1, 'reversed_by_jou_id' => $new_jou_id]);
        // (en direkte bankpostering: bankkontoens side er også vendt - banklinjen skal afstemmes igen, se reconcile_reopen_bank_line())
        $lv_reopened = ($orig['trans_type'] ?? '') === 'bank_direct' && reconcile_reopen_bank_line($conn, $jou_id) > 0;

        DB::commit($conn);
        redirect('ledger_view.php', $lv_reopened
            ? lang('@Entry reversed with an opposite counter-posting. The original is kept for the audit trail.') . ' ' . lang('@The bank line is back in the bank reconciliation - post it to the right account there.')
            : '@Entry reversed with an opposite counter-posting. The original is kept for the audit trail.');
    } catch (Exception $e) {
        DB::rollback($conn);
        redirect('ledger_view.php', lang('@Error:') . ' ' . htmlspecialchars($e->getMessage()), 'error');      // (var en hvid side med en hårdkodet dansk tekst)
    }
}

htm_Header(lang('@General Ledger'));
showMenu();

echo "<div style='max-width:1200px; margin:0 auto; padding:10px;'>";

flash_render();

// 1. Hent transaktioner
$debtor_jous = ledger_debtor_jous($conn);
// Ét regnskabsår ad gangen (standard: det igangværende) - hele hovedbogen på én side blev flere MB HTML
$lv_span = DB::fetch_row(DB::query($conn, "SELECT MIN(jou_date), MAX(jou_date) FROM journal"));
[$lv_from, $lv_to, $lv_year, $lv_years] = tc_list_year_filter($conn, $lv_span[0] ?? null, $lv_span[1] ?? null);
// LEFT JOIN - også posteringer på et kontonummer, der ikke findes i kontoplanen.
$sql = "SELECT j.jou_id, j.jou_date, j.jou_text, j.is_cancelled, j.voucher_no, j.trans_type, l.acc_id,
               COALESCE(a.acc_name, '" . DB::escape($conn, '⚠ ' . lang('@not in the chart of accounts')) . "') AS acc_name, l.amount
        FROM ledger l
        JOIN journal j ON l.jou_id = j.jou_id
        LEFT JOIN accounts a ON l.acc_id = a.acc_id"
     . ($lv_from !== null ? " WHERE j.jou_date BETWEEN '" . DB::escape($conn, $lv_from) . "' AND '" . DB::escape($conn, $lv_to) . "'" : '') . "
        ORDER BY j.jou_date DESC, j.jou_id DESC, l.led_id ASC";

$res = DB::query($conn, $sql);

// 2. Forbered data til htm_Table
$tableData = [];
$last_jou = null;

if ($res) {
    while ($row = DB::fetch_assoc($res)) {
        $is_new_jou   = ($last_jou !== $row['jou_id']);
        $is_cancelled = ((int)($row['is_cancelled'] ?? 0) === 1);

        // Handlinger (kun på bilagets første linje), ét ikon: bogført (voucher_no) -> kun Annullér, uanset
        // periodelås; ubogført (gammel postering) -> låst periode: Annullér, åben: Slet (logges). Et annulleret
        // bilag får ingen knap.
        $is_posted  = !empty($row['voucher_no']);
        $actionCell = '';
        if ($is_new_jou && !$lv_can_edit) {
            $actionCell = $is_cancelled ? '<span style="color:#94a3b8; font-size:11px; font-style:italic;">' . lang('@Cancelled') . '</span>' : '';
        } elseif ($is_new_jou) {
            if ($is_cancelled) {
                $actionCell = '<span style="color:#94a3b8; font-size:11px; font-style:italic;">' . lang('@Cancelled') . '</span>';
            } elseif ($is_posted && ledger_is_doc_entry($row, $debtor_jous)) {
                $actionCell = '<span style="color:#94a3b8; font-size:11px; font-style:italic; cursor:help;" data-hint="' . htmlspecialchars(lang('@This entry belongs to an invoice, a payment, a credit note, an expense, a depreciation or the year-end closing - correct it there (credit note, cancel the expense ...). A reversal here would leave the document unchanged.'), ENT_QUOTES) . '">' . lang('@Corrected via its document') . '</span>';
            } elseif ($is_posted) {
                $actionCell = htm_ConfirmLink(
                    icon: 'fa-rotate-left',
                    link: "ledger_view.php?action=cancel_jou&jou_id={$row['jou_id']}",
                    mess: '@Reverse this entry with an opposite counter-posting? The original is kept for the audit trail.',
                    type: 'warning',
                    styl: 'padding:2px 6px; font-size:11px;',
                    attr: 'data-hint="' . htmlspecialchars(lang('@This entry is posted (voucher no. ') . $row['voucher_no'] . lang('@). Posted entries can never be deleted, only reversed with an opposite counter-posting — regardless of period lock.'), ENT_QUOTES) . '"',
                    echo: false
                );
            } elseif (is_date_locked($conn, $row['jou_date'])) {
                $actionCell = htm_ConfirmLink(
                    icon: 'fa-rotate-left',
                    link: "ledger_view.php?action=cancel_jou&jou_id={$row['jou_id']}",
                    mess: '@Reverse this entry with an opposite counter-posting? The original is kept for the audit trail.',
                    type: 'warning',
                    styl: 'padding:2px 6px; font-size:11px;',
                    attr: 'data-hint="' . htmlspecialchars(lang('@This period is locked, so deletion is blocked. Reversal (an opposite counter-posting) is the correct way to correct it — the original stays visible for the audit trail.'), ENT_QUOTES) . '"',
                    echo: false
                );
            } else {
                // Erstattet htm_Button+manuel confirm()-onclick med htm_ConfirmLink,
                // som escaper bekræftelsesteksten centralt.
                $actionCell = htm_ConfirmLink(
                    icon: 'fa-trash-can',
                    link: "ledger_view.php?action=delete_jou&jou_id={$row['jou_id']}",
                    mess: '@Are you sure?',
                    type: 'danger',
                    styl: 'padding:2px 6px; font-size:11px;',
                    attr: 'data-hint="' . htmlspecialchars(lang('@This entry has no voucher number, so it is not part of the official posted bookkeeping. Open period — it can still be deleted (logged for the audit trail).'), ENT_QUOTES) . '"',
                    echo: false
                );
            }
        }

        // Formater beløb
        $debit = ($row['amount'] > 0) ? '<span style="color:green; font-weight:500;">' . fmt_dk($row['amount']) . '</span>' : '';
        $credit = ($row['amount'] < 0) ? '<span style="color:red; font-weight:500;">' . fmt_dk(abs($row['amount'])) . '</span>' : '';

        // Annullerede bilag vises overstreget/nedtonet, men BLIVER i oversigten
        // (i modsætning til før, hvor sletning fjernede dem sporløst).
        $rowStyle = $is_cancelled ? 'text-decoration:line-through; opacity:0.55;' : '';

        // Tilføj række til array
        $tableData[] = [
            $is_new_jou ? '<span style="'.$rowStyle.'">'.date(CONF_DATE_FORMAT, strtotime($row['jou_date'])).'</span>' : '<span style="color:var(--text-muted);">»</span>',
            $is_new_jou ? "<strong style='$rowStyle'>#{$row['jou_id']}</strong>" : '',
            $is_new_jou ? "<span style='$rowStyle'>".htmlspecialchars($row['jou_text'])."</span>" : '',
            "<small style='color:var(--text-muted);'>{$row['acc_id']}</small> " . htmlspecialchars($row['acc_name']),
            "<div style='text-align:right;'>$debit</div>",
            "<div style='text-align:right;'>$credit</div>",
            "<div style='text-align:center; white-space:nowrap;'>$actionCell</div>"
        ];
        
        $last_jou = $row['jou_id'];
    }
}

// 3. Overskrifter
$headers = ['@Date', '@Journal #', '@Description', '@Account', '@Debit (+)', '@Credit (-)', ''];

// 4. Visning i Card
htm_Card_(lang('@Transaction History'), 1200); // fold: kun relevant på sider med flere cards
echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:10px;">';
htm_Field(icon: 'fa-calendar', labl: '@Year', name: 'year', valu: $lv_year, type: 'sele', opti: $lv_years, extr: 'onchange="this.form.submit()"', wdth: '160px');
echo '</form>';

if (empty($tableData)) {
    htm_Alert(lang('@No transactions found'), 'info');
} else {
    // Nu med automatiske zebrastriber og søgefunktion fra biblioteket
    // NYT: CSV-eksport tilføjet - export.php understøtter kun kunder/fakturaer, ikke selve hovedbogen, og det er
    // typisk netop disse data en ekstern revisor beder om. Samme delte exportCsv-mekanisme som resten af appen.
    htm_Table($headers, $tableData, 'ledger_table', 100, expo: 'hovedbog.csv');
}

htm_Card_end();
echo "</div>";

htm_Footer();
ob_end_flush();
?>
