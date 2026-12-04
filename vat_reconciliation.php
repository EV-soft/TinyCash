<?php # /vat_reconciliation.php v:1.3.5 d:2026-12-02 i:evs
# Momsafstemning: genberegner momsen bottom-up (fakturalinjer og udgifter, samme formler som bogføringen) og
# sammenligner med det bogførte på momskontiene - fanger fx en manuel postering direkte på en momskonto.
$rLev = 3;
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/vat_return.inc.php';

require_country_feature($conn, 'vat_report');

$s   = get_settings($conn);
$cur = $s['currency'] ?? 'DKK';
$acc_vat_out = (int)($s['conf_acc_vat']          ?? 6900);
$acc_vat_in  = (int)($s['conf_acc_purchase_vat'] ?? 6910);

// --- Periodevalg - samme logik/valgmuligheder som vat_report.php, så de to
// rapporter altid kan vise "samme periode" side om side.
// (uden valg: den senest afsluttede periode af landets type - den der skal angives)
[$def_year, $def_num] = vat_period_last_closed((string)($_GET['period_type'] ?? vat_period_default()));
$year = isset($_GET['year']) ? (int)$_GET['year'] : $def_year;
// Samme perioder som momsangivelsen (vat_period_bounds) - også landets egen, fx Norges 2-månedersterminer
[$period_start, $period_end, $period_label, $period_type, $period_num] =
    vat_period_bounds($year, (string)($_GET['period_type'] ?? vat_period_default()), (int)($_GET['period_num'] ?? (isset($_GET['year']) ? 1 : $def_num)));
$ps = DB::escape($conn, $period_start);
$pe = DB::escape($conn, $period_end);

// --- 1. FAKTISK BOGFØRT MOMS (samme forespørgsel som vat_report.php) ---
$sv_row = DB::fetch_assoc(DB::query($conn,
    "SELECT SUM(-l.amount) AS total FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_out) . ") AND j.jou_date BETWEEN '$ps' AND '$pe'"));
$gl_sales_vat = (float)($sv_row['total'] ?? 0);

$pv_row = DB::fetch_assoc(DB::query($conn,
    "SELECT SUM(l.amount) AS total FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_in) . ") AND j.jou_date BETWEEN '$ps' AND '$pe'"));
$gl_purchase_vat = (float)($pv_row['total'] ?? 0);

// --- 2. BOTTOM-UP GENBEREGNET MOMS - udgående: samme formel som invoice_dkk_totals (inc/db_connect.inc.php), for
// FAKTISK bogførte fakturaer (alt der ikke længere er en kladde). Ikke via invoices.jou_id (NULL på ældre fakturaer).
// Med linjerabat, indtægtsbilag og webbutikkens dagsbilag (moms på salgsmomskontoen uden faktura); kun bogførte
// udgifter. Pr. faktura, afrundet som ved bogføringen - en uafrundet samlet sum gav øreafvigelser.
$sub_sales_vat = 0.0;
// En annulleret udgift: dens moms står i hovedbogen i udgiftens periode, og modposteringen på ANNULLERINGENS dato -
// ofte en senere periode. Før blev den sprunget helt over, så begge perioder fik en falsk difference. Nu tælles
// udgiften på sin egen dato, og modposteringen (genkendt på sin tekst) regnes som forklaret i sin egen periode.
// Teksten står på det sprog, brugeren havde ved annulleringen - alle sprogs udgave genkendes (før kun dansk, engelsk og
// det aktuelle: en udgift annulleret med fx tysk brugerflade gav en falsk difference i momsafstemningen)
$vr_cx_like = ["j.jou_text LIKE 'Annullering af udgift #%'", "j.jou_text LIKE 'Cancellation of expense #%'"];
foreach (array_merge([lang('@Cancellation of expense #%d (voucher #%s)')], tc_lang_all('@Cancellation of expense #%d (voucher #%s)')) as $vr_t) {
    $vr_p = strstr((string)$vr_t, '#', true);
    if ($vr_p !== false && trim($vr_p) !== '') $vr_cx_like[] = "j.jou_text LIKE '" . DB::escape($conn, str_replace(['%', '_'], ['\\%', '\\_'], $vr_p . '#')) . "%'";
}
$vr_cx_sql  = "(j.trans_type = 'cancellation' AND (" . implode(' OR ', array_unique($vr_cx_like)) . "))";
// (alle periodens fakturaer i ét opslag - før to opslag pr. faktura)
$vr_where = "i.inv_date BETWEEN '$ps' AND '$pe' AND LOWER(i.inv_status) != 'draft'"
     . (db_has_column($conn, 'invoices', 'inv_oss') ? " AND (i.inv_oss IS NULL OR i.inv_oss = '')" : '')
     . (db_has_column($conn, 'invoices', 'inv_ioss') ? " AND (i.inv_ioss IS NULL OR i.inv_ioss = '')" : '');
foreach (invoice_dkk_totals_many($conn, $vr_where) as $vr_t) $sub_sales_vat += $vr_t['vat'];
// En direkte bankpostering (bank_direct) får også en udgiftsrække med samme bilagsnummer - dens moms tælles via journalen
// nedenfor (også ældre posteringer uden udgiftsrække), så rækken springes over her; før blev momsen talt to gange
$vr_not_bank = "voucher_no NOT IN (SELECT voucher_no FROM journal WHERE trans_type = 'bank_direct' AND voucher_no IS NOT NULL)";
$inc_res = @DB::query($conn,
    "SELECT exp_id FROM expenses
     WHERE voucher_no IS NOT NULL AND exp_date BETWEEN '$ps' AND '$pe' AND exp_type = 'income' AND $vr_not_bank");
$vr_ids = [];
while ($inc_res && ($r = DB::fetch_assoc($inc_res))) $vr_ids[] = (int)$r['exp_id'];
foreach (expense_get_lines_many($conn, $vr_ids) as $vr_lines) foreach ($vr_lines as $line) $sub_sales_vat += $line['vat'];      // (få opslag i alt - før to-tre pr. udgift)
// (efter dagsbilagets dato - en dag i en låst periode bogføres på første åbne dag, se shop_book_days())
$shop_vat = @DB::query($conn, "SELECT COALESCE(SUM(o.vat), 0) AS v FROM shop_orders o JOIN journal j ON j.jou_id = o.day_jou_id WHERE o.status = 'booked' AND j.jou_date BETWEEN '$ps' AND '$pe'");
if ($shop_vat && ($sv = DB::fetch_assoc($shop_vat))) $sub_sales_vat += (float)$sv['v'];
// Moms der bogføres på salgsmomskontoen uden en faktura bag: salg af et anlægsaktiv (fixed_asset_dispose.php) og
// momsreguleringen ved et konstateret tab (invoice_writeoff.php) - før gav de en falsk difference
$expl = DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(-l.amount), 0) FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_out) . ") AND j.jou_date BETWEEN '$ps' AND '$pe'
       AND (j.trans_type IN ('fixed_asset_disposal', 'bad_debt_writeoff', 'bank_direct') OR $vr_cx_sql)"));
$sub_sales_vat += (float)($expl[0] ?? 0);

// --- indgående: genbruger nu expense_get_lines (inc/db_connect.inc.php) - den ENESTE autoritative kilde til
// beløb/momssats pr. udgift, siden en udgift blev splitbar på flere konti - en udgift UDEN linjer giver samme
// "gross - net"-tal som før (én syntetisk linje), så denne rettelse er bagudkompatibel. Periode filtreres stadig
// på udgiftens EGEN dato, samme mønster som supplier_list.php/aging_report.php.
$exp_res = @DB::query($conn,
    "SELECT exp_id FROM expenses
     WHERE voucher_no IS NOT NULL AND exp_date BETWEEN '$ps' AND '$pe' AND (exp_type IS NULL OR exp_type != 'income') AND $vr_not_bank");
$sub_purchase_vat = 0.0;
$vr_ids = [];
while ($exp_res && ($r = DB::fetch_assoc($exp_res))) $vr_ids[] = (int)$r['exp_id'];
foreach (expense_get_lines_many($conn, $vr_ids) as $vr_lines) {
    foreach ($vr_lines as $line) {
        $sub_purchase_vat += $line['vat'] + ($line['rc_vat'] ?? 0);      // (+ den beregnede moms ved omvendt betalingspligt)
    }
}

// (købsmomsen af et anlægsaktiv bogføres ved anskaffelsen, fixed_asset_edit.php - uden en udgift bag)
$expl = DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(l.amount), 0) FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_in) . ") AND j.jou_date BETWEEN '$ps' AND '$pe' AND (j.trans_type IN ('fixed_asset_acquisition', 'fixed_asset_cancellation', 'bank_direct') OR $vr_cx_sql)"));
$sub_purchase_vat += (float)($expl[0] ?? 0);

$diff_sales    = round($sub_sales_vat - $gl_sales_vat, 2);
$diff_purchase = round($sub_purchase_vat - $gl_purchase_vat, 2);

function vat_reconciliation_render_section($capt, $sub_total, $gl_total, $diff, $acc_id, $cur) {
    htm_Card_($capt, 900);
    echo '<div style="display:grid; grid-template-columns: repeat(3, 1fr); gap:15px; margin-bottom:15px;">';
    echo '<div><div style="color:var(--text-muted); font-size:0.85em;">' . lang('@Recalculated from source documents') . '</div><div style="font-weight:bold; font-size:1.2em;">' . fmt_dk($sub_total) . ' ' . $cur . '</div></div>';
    echo '<div><div style="color:var(--text-muted); font-size:0.85em;">' . lang('@Posted General Ledger Balance') . ' (' . lang('@Account') . ' ' . $acc_id . ')</div><div style="font-weight:bold; font-size:1.2em;"><a href="account_card.php?acc_id=' . $acc_id . '">' . fmt_dk($gl_total) . ' ' . $cur . '</a></div></div>';
    echo '<div><div style="color:var(--text-muted); font-size:0.85em;">' . lang('@Difference') . '</div><div style="font-weight:bold; font-size:1.2em; color:' . (abs($diff) >= 0.005 ? 'var(--color-danger)' : 'inherit') . ';">' . fmt_dk($diff) . ' ' . $cur . '</div></div>';
    echo '</div>';

    // (begge sider afrundes pr. dokument som bogføringen - 1 øre er en reel difference, som i subledger_reconciliation.php)
    if (abs($diff) < 0.005) {
        htm_Alert(lang('@Reconciled - the recalculated VAT matches the posted general ledger account.'), 'success', 900, true);
    } else {
        htm_Alert(sprintf(lang('@NOT reconciled - the recalculated VAT and the posted general ledger account differ by %s. This may indicate a manual posting outside the normal invoicing/expense flow, or a mixed VAT rate on this account.'), fmt_dk(abs($diff)) . ' ' . $cur), 'error', 900, true);
    }
    echo '<p><a href="vat_report.php">' . lang('@View VAT Report') . '</a> · <a href="account_card.php?acc_id=' . $acc_id . '">' . lang('@View Account Card') . '</a></p>';
    htm_Card_end();
}

htm_Header('@VAT Reconciliation');
showMenu();

echo "<div style='max-width:1000px; margin:0 auto; padding:10px;'>";

htm_Note(lang('@Compares VAT recalculated from source invoices/expenses against the actually posted VAT account balances - a mismatch may indicate a manual journal entry that bypassed the normal invoicing/expense flow.'), 'margin-bottom:10px;');

echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:20px; flex-wrap:wrap;">';
htm_Field(icon: 'fa-calendar', labl: '@Year', name: 'year', valu: (string)$year, type: 'number', wdth: '120px');
htm_Field(icon: 'fa-calendar-week', labl: '@Period Type', name: 'period_type', valu: $period_type, type: 'sele', opti: array_map(fn($t) => lang($t[0]), VAT_PERIOD_TYPES),
    extr: 'onchange="document.getElementById(\'period_num_wrap\').style.display = (this.value==\'year\'?\'none\':\'inline-block\');"', wdth: '170px');
echo '<div id="period_num_wrap" style="display:' . ($period_type === 'year' ? 'none' : 'inline-block') . ';">';
htm_Field(icon: 'fa-hashtag', labl: '@Period No.', name: 'period_num', valu: (string)$period_num, type: 'number', extr: 'min="1"', wdth: '110px');
echo '</div>';
htm_Button(labl: '@Show', type: 'primary', attr: 'data-hint="'.lang('@Show the VAT reconciliation for the selected period').'"');
echo '</form>';

vat_reconciliation_render_section(lang('@Sales VAT Reconciliation') . ' - ' . $period_label, $sub_sales_vat, $gl_sales_vat, $diff_sales, $acc_vat_out, $cur);
vat_reconciliation_render_section(lang('@Purchase VAT Reconciliation') . ' - ' . $period_label, $sub_purchase_vat, $gl_purchase_vat, $diff_purchase, $acc_vat_in, $cur);

echo "</div>";
htm_Footer();
ob_end_flush();
?>
