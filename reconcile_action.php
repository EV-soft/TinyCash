<?php # /reconcile_action.php v:1.3.3 d:2026-11-28 i:evs
# POST-handler for afstemning af én banklinje. Posteringslogikken ligger i reconcile_one_bank_line()
# (inc/reconcile.inc.php) - delt med reconcile_list.php's "bekræft alle foreslåede match", så den finansielt
# kritiske logik (dobbelt bogholderi, FX, gebyr) kun findes ét sted. Hver linje har sin egen transaktion.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/audit.inc.php';
// NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): reconcile_one_
// bank_line() bor nu i inc/reconcile.inc.php, se dens egen header for
// hvorfor - denne fils bundlogik (nedenfor) er uændret.
require_once 'inc/reconcile.inc.php';

// --- BULK: bekræft flere foreslåede match på én gang --- Bevidst begrænset til scenarie A (fakturamatch) - kun
// der findes et entydigt, allerede validerede forslag (reconcile_list.php's $match_candidates-tjek: PRÆCIS én
// kandidat). Ingen gebyr-/FX-justering i bulk-tilstand (samme neutrale standardværdier som et enkelt-match uden
// ekstra input fra brugeren).
if (isset($_POST['bulk_pairs']) && is_array($_POST['bulk_pairs'])) {
    $sent = 0; $failed = 0;
    foreach ($_POST['bulk_pairs'] as $pair) {
        $p_tmp    = isset($pair['tmp_id'])    ? (int)$pair['tmp_id']    : 0;
        $p_target = isset($pair['target_id']) ? (int)$pair['target_id'] : 0;
        if ($p_tmp <= 0 || $p_target <= 0) { $failed++; continue; }
        $result = reconcile_one_bank_line($conn, $global_settings, $p_tmp, $p_target, 0, 0.0, 2320, 0, false);
        if ($result['ok']) { $sent++; } else { $failed++; }
    }
    redirect('reconcile_list.php', $failed > 0
        ? sprintf(lang('@%d transaction(s) matched and posted. %d could not be posted (already processed in the meantime, or a posting error) - please check them individually.'), $sent, $failed)
        : sprintf(lang('@%d transaction(s) matched and posted successfully.'), $sent), $failed > 0 ? 'warning' : 'success');
    ob_end_flush();
    exit;
}

// --- ENKELT-TILSTAND (uændret ekstern opførsel ift. tidligere version) ---
$tmp_id     = isset($_POST['tmp_id'])     ? (int)$_POST['tmp_id']     : 0;
// (et gebyr som "abc" eller "15 kr" blev stille til 0 eller 15 - kun et rigtigt tal godtages; tomt = intet gebyr)
if (trim((string)($_POST['fee_amount'] ?? '')) !== '' && tc_num($_POST['fee_amount'], 0) === null) redirect('reconcile_list.php', '@Please enter a valid amount.', 'error');
// NYT (webbutik): "Udbetaling fra webbutik X" (target_id = "shop:<id>") - mod butikkens mellemregningskonto, gebyret med
if (preg_match('/^shop:(\d+)$/', (string)($_POST['target_id'] ?? ''), $sm)) {
    $p_res = reconcile_shop_payout($conn, $global_settings, $tmp_id, (int)$sm[1],
        isset($_POST['fee_amount']) ? parse_dk_number($_POST['fee_amount']) : 0.0, (int)($_POST['fee_acc_id'] ?? 0));
    if (!empty($p_res['ok'])) { redirect('reconcile_list.php', '@Transaction Processed Successfully'); }
    elseif (!empty($p_res['already_processed'])) { redirect('reconcile_list.php', '@This transaction was already processed (possibly by a duplicate click) - nothing was posted twice.', 'info'); }
    else { redirect('reconcile_list.php', htmlspecialchars((string)($p_res['message'] ?? lang('@Error:'))), 'error'); }
    ob_end_flush();
    exit;
}
$target_id  = isset($_POST['target_id'])  ? (int)$_POST['target_id']  : 0;
$acc_id     = isset($_POST['acc_id'])     ? (int)$_POST['acc_id']     : 0;
$fee_amount = isset($_POST['fee_amount']) ? parse_dk_number($_POST['fee_amount']) : 0;
$fee_acc_id = isset($_POST['fee_acc_id']) ? (int)$_POST['fee_acc_id'] : 2320;
$proj_id    = isset($_POST['proj_id'])    ? (int)$_POST['proj_id']    : 0;
if (!tc_project_ok($conn, $proj_id, $proj_id)) $proj_id = 0;
$close_fx_invoice = isset($_POST['close_fx_invoice']) && $_POST['close_fx_invoice'] === '1';

$result = reconcile_one_bank_line($conn, $global_settings, $tmp_id, $target_id, $acc_id, $fee_amount, $fee_acc_id, $proj_id, $close_fx_invoice);

// NYT: "Husk denne regel"-afkrydsningsfeltet på reconcile_list.php - gemmer et "beskrivelse indeholder X -> konto
// Y"-mønster, som fremover foreslås automatisk for tilsvarende banklinjer. Stille degradering hvis migrationen
// ikke er kørt.
if ($result['ok'] && $target_id === 0 && $acc_id > 0 && isset($_POST['save_rule']) && $_POST['save_rule'] === '1') {
    $rule_pattern = trim($_POST['rule_pattern'] ?? '');
    if (mb_strlen($rule_pattern) >= 3) {      // (som bank_rules.php: et mønster på 1-2 tegn rammer næsten alle linjer)
        $has_rules_table = db_has_table($conn, 'bank_match_rules');
        if ($has_rules_table) {
            $dup = bank_rule_exists($conn, $rule_pattern);      // (SQL's LOWER() kender kun a-z: "ØRSTED" og "Ørsted" blev to regler)
            if (!$dup) {
                $rule_ok = DB::insert($conn, 'bank_match_rules', [
                    'pattern'    => $rule_pattern,
                    'acc_id'     => $acc_id,
                    'created_by' => (int)($_SESSION['user_id'] ?? 0),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if ($rule_ok && function_exists('log_action')) log_action($conn, 'CREATE_BANK_RULE', 'bank_match_rules', (int)DB::insert_id($conn), null, ['pattern' => $rule_pattern, 'acc_id' => $acc_id]);
            }
        }
    }
}

if (!empty($result['already_processed'])) {
    redirect('reconcile_list.php', '@This transaction was already processed (possibly by a duplicate click) - nothing was posted twice.', 'info');
} elseif ($result['ok']) {
    redirect('reconcile_list.php', '@Transaction Processed Successfully');
} else {
    // (en afvisning - låst periode, modkonto = bankkontoen selv osv. - gav en hvid side med den rå tekst)
    redirect('reconcile_list.php', htmlspecialchars((string)($result['message'] ?? lang('@Error:'))), 'error');
}
ob_end_flush();
?>
