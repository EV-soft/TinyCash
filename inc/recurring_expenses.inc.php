<?php # /inc/recurring_expenses.inc.php v:1.3.3 d:2026-11-28 i:evs
# Faste udgifter: dannes ved sidevisning (htm_Footer() - ingen cron på delt hosting), kun når noget er forfaldent.
# Altid som UBOGFØRT udgift: en automatisk udgift skal gennemses af et menneske, før den rammer bogen - bogholderen
# gemmer den igen fra expense_list.php, og så får den bilagsnummer.
require_once __DIR__ . '/recurring_invoices.inc.php'; // genbruger recurring_next_date()

// Samme mønster som expense_edit.php's egen expense_edit_col_exists() -
// tjekker om en given kolonne på expenses reelt findes (leverandørmodulets
// supplier_id/due_date/paid_date findes kun EFTER db-setup/migrate_suppliers.php
// er kørt).
function recurring_expenses_col_exists($conn, $col) {
    return db_has_column($conn, 'expenses', $col);
}

function recurring_expenses_check($conn) {
    $today = date('Y-m-d');

    $res = @DB::query($conn, "SELECT recur_id FROM recurring_expenses
                              WHERE is_active = 1 AND next_run_date IS NOT NULL AND next_run_date >= '1990-01-01' AND next_run_date <= '$today'
                              ORDER BY next_run_date ASC");
    if (!$res) return; // tabel findes evt. ikke endnu (migrate_recurring_expenses.php ikke kørt)

    while ($row = DB::fetch_assoc($res)) {
        generate_recurring_expense($conn, (int)$row['recur_id'], true);
    }
}

// Genererer én UBOGFØRT udgift fra en skabelon og fremrykker next_run_date
// med ét interval. Kaldes både fra det automatiske tjek ovenfor ($auto=true)
// og fra "Generér nu"-knappen i recurring_expenses.php ($auto=false). Samme
// kapløbssikring (atomisk compare-and-swap på next_run_date) som
// generate_recurring_invoice() - se dens kommentar for fuld begrundelse.
// Atomisk som generate_recurring_invoice(): fejler indsættelsen, er perioden ikke brugt op
function generate_recurring_expense($conn, int $recur_id, bool $auto = false): ?int {
    try { return DB::transaction($conn, fn() => generate_recurring_expense_steps($conn, $recur_id, $auto)); }
    catch (\Throwable $e) { error_log("[recurring expense $recur_id] " . $e->getMessage());  return null; }
}
function generate_recurring_expense_steps($conn, int $recur_id, bool $auto): ?int {
    $tmpl = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_expenses WHERE recur_id = $recur_id"));
    if (!$tmpl) return null;
    // En leverandør i papirkurven får ikke flere kladder (som faste fakturaer og kunder i papirkurven) - før kom der en ny
    // hver måned, og leverandøren kunne heller ikke slettes endeligt, så længe skabelonen fandtes
    if (!empty($tmpl['supplier_id']) && !DB::fetch_assoc(DB::query($conn, "SELECT supplier_id FROM suppliers WHERE supplier_id = " . (int)$tmpl['supplier_id'] . " AND " . suppliers_active_filter($conn)))) return null;

    $today = date('Y-m-d');

    if ($auto) {
        if (empty($tmpl['next_run_date']) || !strtotime((string)$tmpl['next_run_date']) || $tmpl['next_run_date'] < '1990-01-01' || $today < $tmpl['next_run_date']) return null;      // (en ugyldig dato kører aldrig)
        $claim_next = recurring_next_date($tmpl['next_run_date'], $tmpl['interval_type'], recurring_anchor($tmpl));
        $old_next   = DB::escape($conn, $tmpl['next_run_date']);
        $claim_sql  = DB::query($conn, "UPDATE recurring_expenses
                                         SET last_run_date = '$today', next_run_date = '$claim_next'
                                         WHERE recur_id = $recur_id AND next_run_date = '$old_next'");
        if (!$claim_sql || DB::affected_rows($conn, $claim_sql) < 1) {
            return null; // en anden, samtidig sidevisning nåede allerede at behandle denne skabelon
        }
    }

    $supplier    = DB::escape($conn, $tmpl['supplier'] ?? '');
    $description = DB::escape($conn, $tmpl['description'] ?? '');
    $account_id  = (int)$tmpl['account_id'];
    $amount      = (float)$tmpl['amount'];
    $exp_type    = ($tmpl['exp_type'] === 'income') ? 'income' : 'expense';
    $proj_sql    = !empty($tmpl['proj_id']) ? (int)$tmpl['proj_id'] : 'NULL';
    $supplier_id_sql = !empty($tmpl['supplier_id']) ? (int)$tmpl['supplier_id'] : 'NULL';
    // Skabelonens EGEN ejer (den der satte den faste udgift op) som "oprettet
    // af" på den genererede udgift - ikke NULL/0 ("Ukendt"), og ikke den der
    // tilfældigvis besøger en side lige nu (auto-tjekket kører for enhver
    // indlogget bruger). Traceable + meningsfuldt for segregation_audit.php:
    // en anden bruger der senere gemmer/bogfører kladden tæller korrekt som
    // en reel adskillelse, en der selv laver begge dele tæller korrekt som
    // ikke.
    $created_by = (int)($tmpl['created_by'] ?? 0);

    $settings = get_settings($conn);
    $currency = DB::escape($conn, $settings['currency'] ?? 'DKK');

    // BEVIDST ingen 'attachment'/'voucher_no' i INSERT'en (begge forbliver NULL) - se filens header.
    // expense_edit.php's bilagskrav tager over, når bogholderen åbner og gemmer kladden. Kolonnelisten bygges ud fra
    // hvad der findes (supplier_id kræver migrate_suppliers.php).
    $has_supplier_id = recurring_expenses_col_exists($conn, 'supplier_id');
    $cols = "exp_date, supplier, description, account_id, amount, created_by, proj_id, exp_type, currency";
    // Det automatiske tjek indhenter én periode ad gangen: kladden får periodens planlagte dato (før fik alle i dag -
    // tre måneders husleje efter en pause landede i samme, forkerte momsperiode). "Generér nu" = i dag.
    $exp_date = ($auto && tc_is_date((string)($tmpl['next_run_date'] ?? ''))) ? $tmpl['next_run_date'] : $today;
    $vals = "'$exp_date', '$supplier', '$description', $account_id, $amount, $created_by, $proj_sql, '$exp_type', '$currency'";
    if ($has_supplier_id) {
        $cols = "supplier_id, $cols";
        $vals = "$supplier_id_sql, $vals";
    }
    $ok = DB::query($conn, "INSERT INTO expenses ($cols) VALUES ($vals)");
    if (!$ok) throw new Exception('udgiften: ' . DB::error($conn));
    $exp_id = DB::insert_id($conn);

    // Samme "spring ikke den planlagte kørsel over ved et tidligt manuelt
    // tryk"-logik som generate_recurring_invoice() - se dens kommentar.
    if (!$auto) {
        if ($today >= $tmpl['next_run_date']) {
            $next_run = recurring_next_date($tmpl['next_run_date'], $tmpl['interval_type'], recurring_anchor($tmpl));
            DB::query($conn, "UPDATE recurring_expenses SET last_run_date = '$today', next_run_date = '$next_run' WHERE recur_id = $recur_id");
        } else {
            DB::query($conn, "UPDATE recurring_expenses SET last_run_date = '$today' WHERE recur_id = $recur_id");
        }
    }

    if (function_exists('log_action')) {
        log_action($conn, 'GENERATE_RECURRING_EXPENSE', 'expenses', $exp_id,
            null, ['recur_id' => $recur_id, 'amount' => $amount]);
    }

    return $exp_id;
}
