<?php # /expense_actions.php v:1.3.3 d:2026-11-30 i:evs
# POST-handler for sletning/annullering og betaling af en udgift (fra expense_list.php). En ikke-bogført udgift
# slettes; en bogført annulleres med en fuld modpostering med eget bilagsnummer (rapporter og årsafslutning
# filtrerer bevidst ikke på is_cancelled). mark_expense_paid() deles med expense_list.php's "Betal valgte".
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php'; // Sikrer adgang til lang()
require_once 'inc/audit.inc.php';    // SIKRER ADGANG TIL log_action()

/**
 * Bogfører den faktiske betaling af én tidligere "Ikke betalt endnu"-udgift.
 * Returnerer status som en af: 'paid', 'already_paid' (tabt kapløb eller
 * allerede betalt), 'locked' (perioden er låst), 'not_eligible' (findes
 * ikke, er annulleret, ikke bogført, eller ikke en udgift).
 */
function mark_expense_paid($conn, array $s, int $id): string {
    if ($id <= 0) return 'not_eligible';

    $exp = DB::fetch_assoc(DB::query($conn, "SELECT * FROM expenses WHERE exp_id = $id AND is_cancelled = 0"));
    // Kun en udgift bogført som GÆLD (forfaldsdato = ført på kreditorkontoen) kan betales her - samme betingelse som
    // "Betal nu"-knappen ($is_payable i expense_list.php). En udgift betalt direkte fra banken (eller oprettet før
    // leverandørmodulet) har ingen forfaldsdato, og en "betaling" ville trække pengene fra banken en gang til.
    if (!$exp || empty($exp['voucher_no']) || $exp['exp_type'] !== 'expense' || empty($exp['due_date'])) {
        return 'not_eligible';
    }

    $today = date('Y-m-d');
    if (is_date_locked($conn, $today)) {
        return 'locked';
    }
    if (ledger_accounts_missing($conn, [(int)($s['conf_acc_bank'] ?? 5000), (int)($s['conf_acc_creditor'] ?? 4000)])) {
        return 'missing_account';      // (se ledger_post() - bank- eller kreditorkontoen findes ikke)
    }

    // (en fejl midt i bilaget - fx en konto der ikke findes - ruller kun denne udgift tilbage; før stoppede en
    // massebetaling med en fejlside, med transaktionen åben, og resten af de valgte udgifter blev ikke behandlet)
    try { return DB::transaction($conn, fn() => mark_expense_paid_steps($conn, $s, $id, $exp, $today)); }
    catch (\Throwable $e) { error_log('[mark_expense_paid ' . $id . '] ' . $e->getMessage());  return 'error'; }
}
function mark_expense_paid_steps($conn, array $s, int $id, array $exp, string $today): string {
    // Atomisk claim - kun den forespørgsel der reelt ændrer paid_date fra NULL, må fortsætte til selve betalingsposteringen
    $claim = DB::prepare_and_execute($conn, "UPDATE expenses SET paid_date = ? WHERE exp_id = ? AND paid_date IS NULL", [$today, $id]);
    if (!$claim || DB::affected_rows($conn, $claim) < 1) return 'already_paid';

    $acc_bank   = (int)($s['conf_acc_bank']     ?? 5000);
    $acc_credit = (int)($s['conf_acc_creditor'] ?? 4000);
    $gross      = (float)$exp['amount'];

    [$pay_jou_id, $pay_voucher] = journal_insert($conn, $today,
        sprintf(lang('@Payment of expense #%d (voucher #%s): %s'), $id, (string)$exp['voucher_no'], (string)$exp['supplier']), 'expense_payment', null, null, $s['currency'] ?? null);

    ledger_post($conn, $pay_jou_id, $acc_credit, $gross);   // DEBET kreditorkonto - gælden udlignes
    ledger_post($conn, $pay_jou_id, $acc_bank,  -$gross);   // KREDIT bank - pengene forlader banken nu

    log_action($conn, 'PAY_EXPENSE', 'expenses', $id, ['paid_date' => null], ['paid_date' => $today, 'voucher_no' => $pay_voucher]);

    return 'paid';
}

// --- BULK-FLOW (bruger-anmodet): POST med ids[] - "Betal valgte" ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ids']) && is_array($_POST['ids'])) {
    $s = get_settings($conn);
    $paid = 0; $failed = 0;
    foreach ($_POST['ids'] as $raw_id) {
        $status = mark_expense_paid($conn, $s, (int)$raw_id);
        if ($status === 'paid') { $paid++; } else { $failed++; }
    }
    redirect('expense_list.php', $failed > 0
        ? sprintf(lang('@%d expense(s) marked paid. %d could not be paid (already paid, not posted, cancelled, or the accounting period is locked) - please check them individually.'), $paid, $failed)
        : sprintf(lang('@%d expense(s) marked paid successfully.'), $paid), $failed > 0 ? 'warning' : 'success');
    ob_end_flush();
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Tving scriptet til KUN at køre, hvis parametrene er 100% korrekte
if (!in_array($action, ['delete', 'mark_paid'], true) || $id <= 0) {
    redirect("expense_list.php");
}

// --- ENKELT-FLOW "Betal nu" (uændret ekstern adfærd) ---
if ($action === 'mark_paid') {
    $s = get_settings($conn);
    $status = mark_expense_paid($conn, $s, $id);
    if ($status === 'paid') {
        redirect('expense_list.php', '@Payment registered successfully.');
    } elseif ($status === 'locked') {
        redirect('expense_list.php', '@This transaction date is in a locked accounting period and cannot be posted.', 'error');
    } elseif ($status === 'missing_account') {
        redirect('expense_list.php', sprintf(lang('@The account %d does not exist in the chart of accounts - check Company Settings (posting accounts) or the chart of accounts. Nothing was posted.'), ledger_accounts_missing($conn, [(int)($s['conf_acc_bank'] ?? 5000), (int)($s['conf_acc_creditor'] ?? 4000)])[0] ?? 0), 'error');
    } elseif ($status === 'already_paid') {
        redirect('expense_list.php', '@This expense was already marked paid (possibly by a duplicate click).', 'info');
    } elseif ($status === 'error') {
        redirect('expense_list.php', '@The payment could not be posted - nothing was changed. See the error log.', 'error');
    } else {
        redirect('expense_list.php');
    }
    exit;
}

$current_user_id = (int)($_SESSION['user_id'] ?? 1);

DB::begin_transaction($conn);

// 1. HENT VOUCHER_NO OG FILNAVN FØR HANDLING
$voucher_no = null;
$filename = "";
$is_already_cancelled = 0;

$stmt = DB::prepare_and_execute($conn, "SELECT voucher_no, attachment, is_cancelled FROM expenses WHERE exp_id = ?", [$id]);
if ($stmt) {
    $expense = DB::fetch_assoc($stmt);
    if (!$expense) { DB::rollback($conn); redirect('expense_list.php', '@Not found - it may already have been deleted.', 'error'); }
    if ($expense) {
        $voucher_no = !empty($expense['voucher_no']) ? $expense['voucher_no'] : null;
        $filename = $expense['attachment'];
        $is_already_cancelled = (int)$expense['is_cancelled'];
    }
    // En udgift ført som gæld og SIDEN betalt kan ikke blot annulleres: modposteringen tilbagefører kun gælden, mens
    // betalingen (et eget bilag) står tilbage - kreditorkontoen fik en debetsaldo uden nogen udgift bag. Pengene
    // skal tilbage fra leverandøren: bogfør leverandørens kreditnota (en negativ udgift) i stedet.
    if ($expense && $voucher_no && db_has_column($conn, 'expenses', 'paid_date') && db_has_column($conn, 'expenses', 'due_date')) {
        $pd = DB::fetch_assoc(DB::query($conn, "SELECT due_date, paid_date FROM expenses WHERE exp_id = " . (int)$id));
        if (!empty($pd['due_date']) && !empty($pd['paid_date'])) {
            DB::rollback($conn);
            redirect('expense_list.php', '@This expense has already been paid to the supplier and cannot be cancelled - post the supplier\'s credit note (a negative expense) instead.', 'error');
        }
    }
}

// Hvis posten ikke findes, eller den allerede ER annulleret, afbryd
if ($is_already_cancelled === 1) {
    DB::rollback($conn);
    redirect('expense_list.php', '@This expense was already cancelled (possibly by a duplicate click) - nothing was posted twice.', 'info');      // (gav ingen besked)
}

// 2. SCENARIEOPDELING BASERET PÅ BOGFØRINGSSTATUS
if ($voucher_no !== null) {
    // Låst periode tjekkes, før noget skrives - annulleringen poster en dags-dateret modpostering.
    if (is_date_locked($conn, date('Y-m-d'))) {
        DB::rollback($conn);
        redirect('expense_list.php', '@This transaction date is in a locked accounting period and cannot be posted.', 'error');
    }

    // SCENARIE A: Posten ER bogført -> soft-delete (bevar fil og revisionsspor)
    // WHERE is_cancelled = 0 gør tjek og skrivning atomisk: to samtidige annulleringer giver ikke to modposteringer.
    $upd_stmt = DB::prepare_and_execute($conn, "UPDATE expenses SET is_cancelled = 1, cancelled_by = ? WHERE exp_id = ? AND is_cancelled = 0", [$current_user_id, $id]);
    $success  = $upd_stmt && DB::affected_rows($conn, $upd_stmt) > 0;
    if (!$success) {
        // Ingen påvirkede rækker = en anden nåede først; kun den forespørgsel, der selv satte flaget, poster.
        DB::rollback($conn);
        redirect('expense_list.php', '@This expense was already cancelled (possibly by a duplicate click) - nothing was posted twice.', 'info');
    }

    if ($success) {
      // (en fejl midt i modposteringen - fx i ledger_post() - gav en hvid side med transaktionen åben)
      try {
        // REVISIONSLOG FOR ANNULLERING
        log_action($conn, 'CANCEL_EXPENSE', 'expenses', $id, ['is_cancelled' => 0], ['is_cancelled' => 1]);

        // Synkroniser finansjournalen
        DB::prepare_and_execute($conn, "UPDATE journal SET is_cancelled = 1 WHERE voucher_no = ?", [$voucher_no]);

        // Annulleringen modposterer originalens linjer til 0 (som ledger_view.php's Annullér) - rapporter og årsafslutning
        // filtrerer bevidst ikke på is_cancelled.
        $orig_jou = DB::fetch_assoc(DB::query($conn, "SELECT jou_id, jou_date, currency, trans_type FROM journal WHERE voucher_no = " . (int)$voucher_no . " LIMIT 1"));
        $ea_reopened = false;
        if ($orig_jou) {
            $orig_lines = [];
            $lres = DB::query($conn, "SELECT acc_id, amount FROM ledger WHERE jou_id = " . (int)$orig_jou['jou_id']);
            while ($lr = DB::fetch_assoc($lres)) { $orig_lines[] = $lr; }

            if (!empty($orig_lines)) {
                // Modposteringen arver originalens valuta.
                [$new_jou_id] = journal_insert($conn, date('Y-m-d'), sprintf(lang('@Cancellation of expense #%d (voucher #%s)'), (int)$id, (string)$voucher_no),
                    'cancellation', null, null, $orig_jou['currency'] ?? null);
                foreach ($orig_lines as $ol) {
                    ledger_post($conn, $new_jou_id, (int)$ol['acc_id'], -1 * (float)$ol['amount'], true);      // (en modpostering må nulstille en konto der ikke findes)
                }
                // Udgiften er oprettet ved bankafstemningen: modposteringen vender også banken - banklinjen afstemmes igen
                if (($orig_jou['trans_type'] ?? '') === 'bank_direct') {
                    require_once __DIR__ . '/inc/reconcile.inc.php';
                    $ea_reopened = reconcile_reopen_bank_line($conn, (int)$orig_jou['jou_id']) > 0;
                }
            }
        }

        DB::commit($conn);
      } catch (\Throwable $e) {
        DB::rollback($conn);
        error_log('[cancel expense ' . $id . '] ' . $e->getMessage());
        redirect('expense_list.php', lang('@Error saving to database:') . ' ' . htmlspecialchars($e->getMessage()), 'error');
      }
        redirect('expense_list.php', $ea_reopened
            ? lang('@The expense has been cancelled (a reversing entry was posted) or the draft deleted.') . ' ' . lang('@The bank line is back in the bank reconciliation - post it to the right account there.')
            : '@The expense has been cancelled (a reversing entry was posted) or the draft deleted.');
    } else {
        DB::rollback($conn);
        redirect('expense_list.php', lang('@Error marking cancellation in database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');      // (var en hvid side)
    }
} else {
    // SCENARIE B: Posten er en ubehandlet kladde -> Slet permanent (Fjern fil og DB-række)
    // (kun en ubogført kladde - blev den bogført i en anden fane efter opslaget ovenfor, slettede en ubetinget DELETE et bogført bilag)
    $success = DB::prepare_and_execute($conn, "DELETE FROM expenses WHERE exp_id = ? AND voucher_no IS NULL AND is_cancelled = 0", [$id]);
    if ($success && DB::affected_rows($conn, $success) < 1) {
        DB::rollback($conn);
        redirect('expense_list.php', '@This expense was changed by another, simultaneous request - nothing was deleted.', 'error');
    }

    if ($success) {
        // REVISIONSLOG FOR SLETNING AF KLADDE (Før commit)
        log_action($conn, 'DELETE_DRAFT', 'expenses', $id, ['is_draft' => 1], null);

        DB::commit($conn);

        // Fysisk rengøring på disken, da kladden aldrig har været en del af regnskabet
        if (!empty($filename)) {
            $file_path = __DIR__ . '/uploads/' . basename($filename);
            if (file_exists($file_path) && is_file($file_path)) {
                @unlink($file_path);
            }
        }
        redirect('expense_list.php', '@The expense has been cancelled (a reversing entry was posted) or the draft deleted.');
    } else {
        DB::rollback($conn);
        redirect('expense_list.php', lang('@Error deleting draft from database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');      // (var en hvid side)
    }
}

ob_end_flush();
?>
