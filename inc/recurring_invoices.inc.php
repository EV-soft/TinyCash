<?php # /inc/recurring_invoices.inc.php v:1.3.3 d:2026-12-02 i:evs
# Faste fakturaer: dannes ved sidevisning (htm_Footer() - ingen cron på delt hosting), kun når noget er forfaldent.
# Altid som KLADDE, aldrig bogført. Højst én faktura pr. skabelon pr. sidevisning, så en lang pause indhentes
# gradvist i stedet for i ét hug.

function recurring_invoices_check($conn) {
    $today = date('Y-m-d');

    // En skabelon på en kunde i papirkurven står stille, til kunden gendannes.
    $res = DB::query($conn, "SELECT recur_id FROM recurring_invoices
                              WHERE is_active = 1 AND next_run_date IS NOT NULL AND next_run_date >= '1990-01-01' AND next_run_date <= '$today'
                                AND cust_id IN (SELECT cust_id FROM customers WHERE " . customers_active_filter($conn) . ")
                              ORDER BY next_run_date ASC");
    if (!$res) return;

    while ($row = DB::fetch_assoc($res)) {
        generate_recurring_invoice($conn, (int)$row['recur_id'], true);
    }
}

// Genererer én kladde-faktura fra en skabelon og fremrykker next_run_date med
// ét interval. Kaldes både fra det automatiske tjek ovenfor ($auto=true) og
// fra "Generér nu"-knappen i recurring_invoices.php ($auto=false).
// Atomisk: reservationen af perioden, fakturahovedet og linjerne - fejler et trin, rulles alt tilbage, og perioden
// prøves igen ved næste sidevisning (før var perioden brugt op, og der kunne stå en kladde uden linjer)
function generate_recurring_invoice($conn, int $recur_id, bool $auto = false): ?int {
    try { return DB::transaction($conn, fn() => generate_recurring_invoice_steps($conn, $recur_id, $auto)); }
    catch (\Throwable $e) { error_log("[recurring invoice $recur_id] " . $e->getMessage());  return null; }
}
function generate_recurring_invoice_steps($conn, int $recur_id, bool $auto): ?int {
    $tmpl = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_invoices WHERE recur_id = $recur_id"));
    if (!$tmpl) return null;
    if (!tc_customer_ok($conn, (int)$tmpl['cust_id'])) return null;

    $today = date('Y-m-d');

    // Det automatiske tjek kører ved hver sidevisning: claim-trinnet fremrykker next_run_date atomisk, så to samtidige
    // sidevisninger ikke danner to kladder. "Generér nu" skal kunne kaldes flere gange og låses ikke.
    if ($auto) {
        if (empty($tmpl['next_run_date']) || !strtotime((string)$tmpl['next_run_date']) || $tmpl['next_run_date'] < '1990-01-01' || $today < $tmpl['next_run_date']) return null;      // (en ugyldig dato kører aldrig)
        $claim_next = recurring_next_date($tmpl['next_run_date'], $tmpl['interval_type'], recurring_anchor($tmpl));
        $old_next   = DB::escape($conn, $tmpl['next_run_date']);
        $claim_sql  = DB::query($conn, "UPDATE recurring_invoices
                                         SET last_run_date = '$today', next_run_date = '$claim_next'
                                         WHERE recur_id = $recur_id AND next_run_date = '$old_next'");
        if (!$claim_sql || DB::affected_rows($conn, $claim_sql) < 1) {
            return null; // en anden, samtidig sidevisning nåede allerede at behandle denne skabelon
        }
    }

    $due_days = max(0, (int)($tmpl['inv_due_days'] ?? 8));
    $due_date = date('Y-m-d', strtotime("+$due_days days"));
    $proj_sql = tc_new_doc_proj_sql($conn, $tmpl['proj_id'] ?? 0);      // (et siden afsluttet projekt fik ellers en ny faktura hver periode)

    $cust_ref = DB::escape($conn, $tmpl['cust_reference'] ?? '');
    $note     = DB::escape($conn, $tmpl['inv_note'] ?? '');
    $deliv    = DB::escape($conn, $tmpl['delivery_address'] ?? '');
    // Firmaets bogføringsvaluta (Firmaindstillinger -> Valuta).
    $settings     = get_settings($conn);
    $inv_currency = DB::escape($conn, $settings['currency'] ?? 'DKK');

    $ok = DB::query($conn, "INSERT INTO invoices
        (cust_id, inv_date, inv_due_date, inv_status, cust_reference, inv_note, delivery_address, currency, proj_id)
        VALUES (" . (int)$tmpl['cust_id'] . ", '$today', '$due_date', 'draft', '$cust_ref', '$note', '$deliv', '$inv_currency', $proj_sql)");
    if (!$ok) throw new Exception('fakturahovedet: ' . DB::error($conn));
    $inv_id = DB::insert_id($conn);

    // EU-OSS: en privatkunde i et andet EU-land får modtagerlandets standardsats (som ved tilbud -> faktura) - ellers
    // afviste bogføringen hver måneds kladde, til hver linje var rettet i hånden
    require_once __DIR__ . '/oss.inc.php';
    $oss_cc = oss_ready($conn) ? oss_dest_for_customer($conn, (int)$tmpl['cust_id'], $today) : null;
    $lines_res = DB::query($conn, "SELECT * FROM recurring_invoice_lines WHERE recur_id = $recur_id ORDER BY rline_id");
    while ($l = DB::fetch_assoc($lines_res)) {
        if ($oss_cc !== null) $l['line_vat_rate'] = oss_map_rate($oss_cc, (float)$l['line_vat_rate']);
        $txt = DB::escape($conn, $l['line_text']);
        $lproj_sql = !empty($l['proj_id']) ? tc_new_doc_proj_sql($conn, $l['proj_id']) : $proj_sql;
        if (!DB::query($conn, "INSERT INTO invoice_lines
            (inv_id, line_text, quantity, price_each, line_vat_rate, prod_id, proj_id)
            VALUES ($inv_id, '$txt', " . (float)$l['quantity'] . ", " . (float)$l['price_each'] . ", "
            . (float)$l['line_vat_rate'] . ", " . (int)$l['prod_id'] . ", $lproj_sql)")) throw new Exception('en linje: ' . DB::error($conn));
    }

    // "Generér nu" fremrykker kun skemaet, hvis skabelonen var forfalden - et tidligt tryk giver en ekstra faktura uden
    // at forbruge den planlagte kørsel. ($auto=true har allerede fremrykket i claim-trinnet ovenfor.)
    if (!$auto) {
        if ($today >= $tmpl['next_run_date']) {
            $next_run = recurring_next_date($tmpl['next_run_date'], $tmpl['interval_type'], recurring_anchor($tmpl));
            DB::query($conn, "UPDATE recurring_invoices SET last_run_date = '$today', next_run_date = '$next_run' WHERE recur_id = $recur_id");
        } else {
            DB::query($conn, "UPDATE recurring_invoices SET last_run_date = '$today' WHERE recur_id = $recur_id");
        }
    }

    if (function_exists('log_action')) {
        log_action($conn, 'GENERATE_RECURRING_INVOICE', 'invoices', $inv_id,
            null, ['recur_id' => $recur_id, 'cust_id' => (int)$tmpl['cust_id']]);
    }

    return $inv_id;
}

// Beregner næste kørselsdato UD FRA den seneste planlagte dato (ikke fra "i dag") - undgår datodrift. Samme dag i
// måneden, højst månedens sidste dag; er datoen den sidste i sin måned, er den næste også (31/1 -> 28/2 -> 31/3).
// En ny eller ændret næste kørselsdato må højst ligge et år tilbage: det automatiske tjek danner én kladde pr. sidevisning
// for hver overset periode - et forkert årstal (2002 for 2026) gav hundredvis af kladder. $old = den gemte dato.
function recurring_next_run_too_old(string $new, ?string $old): bool {
    return $new !== (string)$old && $new < date('Y-m-d', strtotime('-1 year'));
}
// $anchor_day: skabelonens valgte dag i måneden (anchor_day). Uden den kan dagen ikke genfindes efter en kort måned: den 30/1
// blev 28/2, og den 28/2 er månedens sidste, så næste blev 31/3 - skabelonen gled til månedens sidste dag for altid.
function recurring_next_date(string $from_date, string $interval_type, int $anchor_day = 0): string {
    $months = $interval_type === 'quarterly' ? 3 : ($interval_type === 'yearly' ? 12 : 1);
    $t = strtotime($from_date);
    $y = (int)date('Y', $t);  $m = (int)date('n', $t);  $d = (int)date('j', $t);
    $was_last = $d === (int)date('t', $t);
    $m += $months;
    $y += intdiv($m - 1, 12);  $m = ($m - 1) % 12 + 1;
    $last = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
    if ($anchor_day >= 1 && $anchor_day <= 31) return sprintf('%04d-%02d-%02d', $y, $m, min($anchor_day, $last));
    return sprintf('%04d-%02d-%02d', $y, $m, $was_last ? $last : min($d, $last));
}
// Skabelonens dag i måneden (0 = ukendt: kolonnen er ikke migreret, eller skabelonen er fra før)
function recurring_anchor(array $tmpl): int {
    return (int)($tmpl['anchor_day'] ?? 0);
}
// Gemmer dagen fra den dato brugeren valgte - kun når datoen er ændret (eller ingen dag kendes), så en skabelon der står
// på 28/2 med dagen 30 ikke mister den, når noget andet på skabelonen rettes
function recurring_set_anchor($conn, string $table, int $recur_id, string $new_date, ?string $old_date): void {
    if ($recur_id <= 0 || !tc_is_date($new_date) || !db_has_column($conn, $table, 'anchor_day')) return;
    $day = (int)substr($new_date, 8, 2);
    $only_unset = ($old_date !== null && substr($old_date, 0, 10) === $new_date) ? ' AND anchor_day IS NULL' : '';
    DB::query($conn, "UPDATE $table SET anchor_day = $day WHERE recur_id = $recur_id$only_unset");
}
