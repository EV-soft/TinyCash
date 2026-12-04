<?php # /vat_report.php v:1.3.3 d:2026-11-30 i:evs
# v1.2.0: ALVORLIGT FUND - beregnede FØR selv moms ud fra en kontos statiske
# vat_rate ganget med nettobeløbet, i stedet for at læse den faktisk bogførte
# moms fra momskontiene. Kunne afvige væsentligt fra virkeligheden, hvis en
# enkelt postering havde en momssats der afveg fra kontoens standard (fx et
# momsfrit udenlandsk køb på en ellers 25%-konto - expense_edit.php
# understøtter netop dette per-postering). Verificeret konkret: 1.000 kr til
# 0% moms på en 25%-konto gav FØR 250 kr beregnet moms mod 0 kr reelt
# bogført. Omskrevet til at læse de faktiske bogførte beløb fra de
# konfigurerede momskonti - samme mønster som report_income.php allerede
# brugte korrekt. Tilføjet valg af periode (måned/kvartal/halvår/år) -
# støttede før kun et helt kalenderår, mens de fleste danske virksomheder
# afregner moms kvartalsvis eller halvårligt. Slutbeløbene til selve
# indberetningen afrundes nu til hele kroner (som SKATs TastSelv Erhverv
# kræver) - de øre-præcise beløb vises stadig i detaljetabellen.
ob_start();
require_once 'inc/php2htm.lib.php';
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';

// NYT: denne rapport er specifikt formet efter dansk momsindberetning (afrunding til hele kroner til SKATs
// TastSelv Erhverv, jf. kommentaren ovenfor) og giver ikke mening for en virksomhed, der bruger en anden
// bogføringsvaluta end DKK.
require_country_feature($conn, 'vat_report');

htm_Header('@VAT Report');
showMenu();

// -------------------------------------------------------------------------
// 1. PERIODEVALG - år er altid påkrævet; periodetype afgør om det er hele
// året eller et udsnit af det (halvår/kvartal/måned), som er de faktiske
// afregningsperioder de fleste danske virksomheder bruger over for SKAT.
// -------------------------------------------------------------------------
require_once 'inc/vat_return.inc.php';      // (momsperioderne og angivelsens felter)
// (uden valg: den senest afsluttede periode af landets type - den der skal angives)
[$def_year, $def_num] = vat_period_last_closed((string)($_GET['period_type'] ?? vat_period_default()));
$year = isset($_GET['year']) ? (int)$_GET['year'] : $def_year;
[$period_start, $period_end, $period_label, $period_type, $period_num] =
    vat_period_bounds($year, (string)($_GET['period_type'] ?? vat_period_default()), (int)($_GET['period_num'] ?? (isset($_GET['year']) ? 1 : $def_num)));

$ps = DB::escape($conn, $period_start);
$pe = DB::escape($conn, $period_end);

// -------------------------------------------------------------------------
// 2. FAKTISK BOGFØRT MOMS - læses direkte fra de konfigurerede momskonti,
// IKKE genberegnet fra nettobeløb × kontoens statiske sats (se v1.2.0-note
// ovenfor for hvorfor det var forkert). Samme mønster som report_income.php.
// -------------------------------------------------------------------------
$s           = get_settings($conn);
$acc_vat_out = (int)($s['conf_acc_vat']          ?? 6900); // udgående moms (salg)
$acc_vat_in  = (int)($s['conf_acc_purchase_vat'] ?? 6910); // indgående moms (køb)

$sv_row = DB::fetch_assoc(DB::query($conn,
    "SELECT SUM(-l.amount) AS total FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_out) . ") AND j.jou_date BETWEEN '$ps' AND '$pe'"));
$sales_vat = (float)($sv_row['total'] ?? 0);

$pv_row = DB::fetch_assoc(DB::query($conn,
    "SELECT SUM(l.amount) AS total FROM ledger l JOIN journal j ON l.jou_id = j.jou_id
     WHERE l.acc_id IN (" . tc_vat_acc_list($conn, $acc_vat_in) . ") AND j.jou_date BETWEEN '$ps' AND '$pe'"));
$purchase_vat = (float)($pv_row['total'] ?? 0);

$vat_payable = $sales_vat - $purchase_vat;

// Momsangivelsens felter efter landepakken (inc/vat_return.inc.php) - momstilsvaret tager nu også moms af køb i
// udlandet (omvendt betalingspligt) med, som ikke står på salgsmomskontoen
require_once 'inc/vat_return.inc.php';
$vr = vat_return_fields($conn, $period_start, $period_end);
$vat_payable_whole = (int)round($vat_payable);
if ($vr['fields']) { $vat_payable = $vr['payable'];  $vat_payable_whole = $vr['payable_whole']; }

// -------------------------------------------------------------------------
// 3. NETTOOMSÆTNING/-KØB PR. MOMSGRUPPE - kontekst/detalje der viser
// GRUNDLAGET (hvilke konti/satser beløbene stammer fra), IKKE selve
// momstallet - det tal kommer udelukkende fra punkt 2 ovenfor.
// -------------------------------------------------------------------------
// Uden årsafslutningens lukkepostering (den nulstiller indtægts-/udgiftskontiene på årets sidste dag).
$sql = "SELECT a.vat_code AS vat_id, a.vat_rate, SUM(l.amount) AS net_amount
        FROM ledger l
        JOIN journal j ON l.jou_id = j.jou_id
        JOIN accounts a ON l.acc_id = a.acc_id
        WHERE j.jou_date BETWEEN '$ps' AND '$pe' AND a.vat_code IS NOT NULL AND a.vat_code <> '' AND (j.trans_type IS NULL OR j.trans_type NOT IN ('year_end_close', 'accrual'))
        GROUP BY a.vat_code, a.vat_rate
        HAVING ROUND(SUM(l.amount), 2) != 0
        ORDER BY a.vat_code ASC";
$res = DB::query($conn, $sql);

// lang() på den statiske del alene - den sammensatte streng med perioden findes ikke som nøgle.
htm_Card_(lang('@VAT Report') . ' - ' . $period_label, 900);

// --- Periodevælger ---
echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:20px; flex-wrap:wrap;">';
htm_Field(icon: 'fa-calendar', labl: '@Year', name: 'year', valu: (string)$year, type: 'number', wdth: '120px');
htm_Field(icon: 'fa-calendar-week', labl: '@Period Type', name: 'period_type', valu: $period_type, type: 'sele', opti: array_map(fn($t) => lang($t[0]), VAT_PERIOD_TYPES),
    extr: 'onchange="document.getElementById(\'period_num_wrap\').style.display = (this.value==\'year\'?\'none\':\'inline-block\');"', wdth: '170px');
echo '<div id="period_num_wrap" style="display:' . ($period_type === 'year' ? 'none' : 'inline-block') . ';">';
htm_Field(icon: 'fa-hashtag', labl: '@Period No.', name: 'period_num', valu: (string)$period_num, type: 'number', extr: 'min="1"', wdth: '110px');
echo '</div>';
htm_Button(labl: '@Show', type: 'primary', attr: 'data-hint="'.lang('@Show the VAT report for the selected period').'"');
// CSV-knappen yderst til højre i samme række (som tabellernes eksportknap) - siden bygger selv sin tabel i hånden, så
// vat_report_export.php genberegner samme forespørgsler ud fra samme URL-parametre
$export_qs = http_build_query(['year' => $year, 'period_type' => $period_type, 'period_num' => $period_num]);
echo '<span style="margin-left:auto;">';
htm_Button(icon: 'fa-file-csv', labl: '@Download CSV', type: 'success', link: 'vat_report_export.php?' . $export_qs,
    attr: 'data-hint="'.lang('@Download this VAT report as CSV').'"');
echo '</span>';
echo '</form>';

// --- Hovedresultat: de tal der reelt skal bruges til TastSelv Erhverv ---
$box_color = $vat_payable >= 0 ? '#c0392b' : '#27ae60';
echo '<div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:15px; margin-bottom:25px;">';
echo '<div style="background:var(--bg-panel); border-radius:6px; padding:15px; text-align:center;">
        <div style="font-size:0.8em; color:var(--text-muted); text-transform:uppercase; font-weight:bold;">' . lang('@Sales VAT') . '</div>
        <div style="font-size:1.4em; font-weight:bold; margin-top:5px;">' . fmt_dk($sales_vat) . ' ' . htmlspecialchars(tc_cur_label()) . '</div></div>';
echo '<div style="background:var(--bg-panel); border-radius:6px; padding:15px; text-align:center;">
        <div style="font-size:0.8em; color:var(--text-muted); text-transform:uppercase; font-weight:bold;">' . lang('@Purchase VAT') . '</div>
        <div style="font-size:1.4em; font-weight:bold; margin-top:5px;">' . fmt_dk($purchase_vat) . ' ' . htmlspecialchars(tc_cur_label()) . '</div></div>';
echo '<div style="background:var(--bg-panel); border-radius:6px; padding:15px; text-align:center; border:2px solid ' . $box_color . ';">
        <div style="font-size:0.8em; color:var(--text-muted); text-transform:uppercase; font-weight:bold;">' . sprintf(lang('@VAT payable (rounded to whole %s for %s)'), tc_cur_label(), (string)tc_country_pack('vat_portal', '')) . '</div>
        <div style="font-size:1.6em; font-weight:bold; color:' . $box_color . '; margin-top:5px;">' . fmt_dk($vat_payable_whole, 0) . ' ' . htmlspecialchars(tc_cur_label()) . '</div></div>';
echo '</div>';

// --- Momsangivelsens felter (landepakken) ---
if ($vr['fields']) {
    $vr_cur = htmlspecialchars(tc_cur_label());
    echo '<h3 style="margin:10px 0 5px;">' . lang('@VAT return fields') . '</h3>';
    echo '<table style="width:100%; border-collapse:collapse; margin-bottom:20px;">';
    foreach ($vr['fields'] as $i => $fld) {
        $sep = ($i > 0 && !$fld['payable'] && $vr['fields'][$i - 1]['payable']) ? 'border-top:2px solid var(--border-color);' : '';
        echo '<tr style="border-bottom:1px solid var(--border-color);' . $sep . '"><td style="padding:8px;">' . htmlspecialchars(lang($fld['label'])) . '</td>'
           . '<td style="padding:8px; text-align:right; white-space:nowrap; font-weight:bold;">' . fmt_dk(round($fld['value']), 0) . ' ' . $vr_cur . '</td></tr>';
    }
    echo '</table>';
    htm_Note(lang('@Amounts are rounded to whole units as on the VAT return. The boxes A, B and C come from accounts whose VAT code has an EU or export type (VAT Codes page). Box B sales must also be reported to "EU sales without VAT".'), 'font-size:0.85em; margin-top:-12px;');
    if (tc_pack_feature('eu_sales_list')) {
        // (halvår: periodens første kvartal - 2. halvår gav før altid 1. kvartal)
        $eu_qs = match ($period_type) { 'month' => ['ptype' => 'month', 'num' => $period_num], 'bimonth' => ['ptype' => 'month', 'num' => $period_num * 2 - 1],
                                        'quarter' => ['ptype' => 'quarter', 'num' => $period_num], 'half' => ['ptype' => 'quarter', 'num' => $period_num * 2 - 1],
                                        default => ['ptype' => 'quarter', 'num' => 1] };
        htm_Button(icon: 'fa-list', labl: '@EU sales without VAT', type: 'secondary', link: 'eu_sales_list.php?' . http_build_query(['year' => $year] + $eu_qs));
    }
    if ($vr['unplaced']) {
        $rows = '';
        foreach ($vr['unplaced'] as $u) $rows .= '<li>' . sprintf(lang('@Invoice %s to %s (%s): %s on account %d'), htmlspecialchars((string)$u['invoice_no']), htmlspecialchars((string)$u['cust_name']), htmlspecialchars($u['country']), fmt_dk($u['net']) . ' ' . $vr_cur, (int)$u['acc']) . '</li>';
        echo '<div style="margin:0 0 20px; padding:10px 14px; border-left:4px solid var(--color-warning); background:var(--bg-panel); border-radius:4px; font-size:0.9em;">'
           . '<strong>' . lang('@Sales without VAT to customers abroad that are not in box B or C:') . '</strong><ul style="margin:6px 0 4px 18px;">' . $rows . '</ul>'
           . lang('@Give the product an account with an EU or export VAT code (e.g. 1050 / 1150 / 1100 in the standard chart), so the sale is counted in the right box.') . '</div>';
    }
    // Tilsvaret på angivelsen skal være det, momskontiene i hovedbogen siger (salgsmoms - købsmoms + moms af køb med omvendt
    // betalingspligt). Står en konto med en momskodetype, som landets felter ikke kender (fx EU-køb i Norge før
    // batch 84), kom fradraget med, men den skyldige moms ikke - uden at nogen kunne se det. Nu en advarsel.
    $vr_ledger = $sales_vat - $purchase_vat;
    if (db_has_column($conn, 'vat_codes', 'vat_type')) {
        $vr_rc = [];
        $vr_res = DB::query($conn, "SELECT DISTINCT vat_account FROM vat_codes WHERE vat_account IS NOT NULL AND vat_type IN ('" . implode("','", TC_VAT_RC_TYPES) . "')");
        while ($vr_res && ($vr_r = DB::fetch_row($vr_res))) if ((int)$vr_r[0] > 0) $vr_rc[] = (int)$vr_r[0];
        $vr_rc = array_diff($vr_rc, array_map('intval', array_merge(explode(',', tc_vat_acc_list($conn, $acc_vat_out)), explode(',', tc_vat_acc_list($conn, $acc_vat_in)))));
        if ($vr_rc) $vr_ledger += -(float)(DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(l.amount), 0) FROM ledger l JOIN journal j ON j.jou_id = l.jou_id
            WHERE l.acc_id IN (" . implode(',', $vr_rc) . ") AND j.jou_date BETWEEN '" . DB::escape($conn, $period_start) . "' AND '" . DB::escape($conn, $period_end) . "'"))[0] ?? 0);
    }
    if (abs(round($vr_ledger - (float)$vr['payable'], 2)) >= 1.0) {      // (en hel valutaenhed: et felt regnet som grundlag x sats må afvige med øre)
        echo '<div style="margin:0 0 20px; padding:10px 14px; border-left:4px solid var(--color-warning); background:var(--bg-panel); border-radius:4px; font-size:0.9em;">'
           . sprintf(lang('@The VAT payable on the return (%s) differs from the VAT accounts in the general ledger (%s) by %s. An account may have a VAT code whose type is in no box of the return for this country (e.g. a reverse charge purchase) - check the VAT codes of the accounts.'),
                     fmt_dk((float)$vr['payable']), fmt_dk($vr_ledger), fmt_dk(round($vr_ledger - (float)$vr['payable'], 2))) . '</div>';
    }
}

// --- Detalje/kontekst-tabel ---
if (DB::num_rows($res) == 0) {
    echo "<p style='padding:10px 0; color:var(--text-muted);'>" . lang('@No data found for this period') . '</p>';
} else {
?>
<p style="font-size:0.85em; color:var(--text-muted); margin-bottom:5px;"><?php echo lang('@Breakdown by account VAT category - for reference only. The figures above (from the actual posted VAT accounts) are the ones to report.'); ?></p>
<table style="width:100%; border-collapse:collapse; margin-top:5px;">
    <thead>
        <tr style="background:#2c3e50; color:white;">
            <th style="padding:12px; text-align:left;"><?php echo lang('@VAT Code'); ?></th>
            <th style="padding:12px; text-align:right;"><?php echo lang('@Net Amount'); ?></th>
            <th style="padding:12px; text-align:right;"><?php echo lang('@VAT Rate'); ?></th>
        </tr>
    </thead>
    <tbody>
        <?php while ($row = DB::fetch_assoc($res)): ?>
        <tr style="border-bottom:1px solid #eee;">
            <td style="padding:10px;"><?php echo htmlspecialchars($row['vat_id'] ?? '-'); ?></td>
            <td style="padding:10px; text-align:right;"><?php echo fmt_dk($row['net_amount']); ?></td>
            <td style="padding:10px; text-align:right;"><?php echo fmt_pct($row['vat_rate']); ?>%</td>
        </tr>
        <?php endwhile; ?>
    </tbody>
</table>
<?php
}
htm_Card_end();
htm_Footer();
ob_end_flush();
?>
