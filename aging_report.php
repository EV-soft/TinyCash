<?php # /aging_report.php v:1.3.3 d:2026-11-30 i:evs
# NY FUNKTION: Aldersfordelt restanceliste (bruger-anmodet, "byg
# leverandørmodul og aldersfordelt restanceliste"). To sektioner:
#  1) Debitorer - ubetalte, bogførte fakturaer (samme grundlag som
#     reminders.php/customer_statement.php), bucket-opdelt efter dage
#     overskredet forfaldsdato.
#  2) Kreditorer - udgifter registreret som "Ikke betalt endnu" (se
#     db-setup/migrate_suppliers.php), samme bucket-opdeling. Kræver
#     leverandørmodulets due_date/paid_date-kolonner - degraderer stille til
#     kun debitor-sektionen på en ikke-migreret installation.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

$s   = get_settings($conn);
$cur = $s['currency'] ?? 'DKK';
$today = date('Y-m-d');

// Fælles bucket-inddeling for begge sektioner. Forfaldsdagen selv er ikke overskredet ("<= 0" = ikke forfalden),
// som i reminders.php og customer_statement.php.
function aging_bucket(int $days_overdue): string {
    if ($days_overdue <= 0)  return 'not_due';
    if ($days_overdue <= 30) return 'd30';
    if ($days_overdue <= 60) return 'd60';
    if ($days_overdue <= 90) return 'd90';
    return 'd90p';
}
$bucket_labels = [
    'not_due' => '@Not Yet Due', 'd30' => '@1-30 Days', 'd60' => '@31-60 Days',
    'd90' => '@61-90 Days', 'd90p' => '@90+ Days',
];

htm_Header('@Aging Report', 1300);
showMenu();

htm_Card_(capt: '@Aging Report', wdth: 1300);
htm_Note(lang('@Outstanding amounts grouped by how many days past due they are - the classic "restanceliste" used to prioritize follow-up.'), 'font-size:0.9em; margin-top:-5px;');
htm_Card_end();

// =============================================================================
// 1. DEBITORER (kunder / ubetalte fakturaer)
// =============================================================================
// Restbeløbet og hvilke fakturaer der kan have et: den fælles definition (invoice_open_sql(), inc/db_connect.inc.php)
$res_i = DB::query($conn, "SELECT i.inv_id, i.invoice_no, COALESCE(NULLIF(i.inv_due_date, ''), i.inv_date) AS inv_due_date, c.cust_id, c.cust_name,
        " . invoice_open_sql($conn) . " AS open_amt
    FROM invoices i JOIN customers c ON i.cust_id = c.cust_id
    WHERE " . invoice_open_where());

$debtor_rows = []; // keyed by cust_id
$debtor_totals = ['not_due' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90p' => 0];

if ($res_i) {
    while ($row = DB::fetch_assoc($res_i)) {
        // Den fælles definition af restbeløbet - total minus betalinger glemte kreditnotaer og rykkergebyrer, så en
        // fuldt krediteret faktura stod som et forfaldent tilgodehavende
        $due = (float)$row['open_amt'];
        if ($due <= 0.01) continue; // reelt allerede betalt (afrundingsrest)

        $days = days_between($row['inv_due_date'], $today);
        $bucket = aging_bucket($days);

        $cid = (int)$row['cust_id'];
        if (!isset($debtor_rows[$cid])) {
            $debtor_rows[$cid] = ['name' => $row['cust_name'], 'buckets' => ['not_due' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90p' => 0], 'link' => 'customer_statement.php?id=' . $cid];
        }
        $debtor_rows[$cid]['buckets'][$bucket] += $due;
        $debtor_totals[$bucket] += $due;
    }
}

htm_Card_(capt: '@Accounts Receivable (Customers)', wdth: 1300);
echo '<div style="display:flex; gap:15px; flex-wrap:wrap; margin-bottom:20px;">';
foreach ($bucket_labels as $bkey => $blabel) {
    $color = ($bkey === 'd90p' || $bkey === 'd90') ? 'var(--color-danger)' : (($bkey === 'd60') ? 'var(--color-warning)' : 'var(--text-main)');
    echo '<div style="flex:1; min-width:140px; background:var(--bg-panel); border-radius:6px; padding:12px; text-align:center;">'
        . '<div style="font-size:0.75em; color:var(--text-muted); text-transform:uppercase; font-weight:bold;">' . lang($blabel) . '</div>'
        . '<div style="font-size:1.2em; font-weight:bold; color:' . $color . ';">' . fmt_dk($debtor_totals[$bkey], 0) . ' ' . $cur . '</div></div>';
}
$grand_total_debtor = array_sum($debtor_totals);
echo '<div style="flex:1; min-width:140px; background:var(--color-primary); border-radius:6px; padding:12px; text-align:center; color:#fff;">'
    . '<div style="font-size:0.75em; text-transform:uppercase; font-weight:bold; opacity:0.9;">' . lang('@Total Outstanding') . '</div>'
    . '<div style="font-size:1.2em; font-weight:bold;">' . fmt_dk($grand_total_debtor, 0) . ' ' . $cur . '</div></div>';
echo '</div>';

$headers_d = ['@Customer', '@Not Yet Due', '@1-30 Days', '@31-60 Days', '@61-90 Days', '@90+ Days', '@Total'];
$data_d = [];
uasort($debtor_rows, fn($a, $b) => array_sum($b['buckets']) <=> array_sum($a['buckets']));
foreach ($debtor_rows as $r) {
    $row_total = array_sum($r['buckets']);
    $data_d[] = [
        '<a href="' . $r['link'] . '">' . htmlspecialchars($r['name']) . '</a>',
        fmt_dk($r['buckets']['not_due']),
        $r['buckets']['d30']  > 0 ? '<span style="color:var(--text-main);">'    . fmt_dk($r['buckets']['d30']) . '</span>' : '-',
        $r['buckets']['d60']  > 0 ? '<span style="color:var(--text-warning);">' . fmt_dk($r['buckets']['d60']) . '</span>' : '-',
        $r['buckets']['d90']  > 0 ? '<span style="color:var(--color-danger);">'  . fmt_dk($r['buckets']['d90']) . '</span>' : '-',
        $r['buckets']['d90p'] > 0 ? '<strong style="color:var(--color-danger);">' . fmt_dk($r['buckets']['d90p']) . '</strong>' : '-',
        '<strong>' . fmt_dk($row_total) . ' ' . $cur . '</strong>',
    ];
}

if (empty($data_d)) {
    echo "<p style='padding:20px; text-align:center; color:var(--text-muted);'>" . lang('@No outstanding customer invoices.') . "</p>";
} else {
    htm_Table($headers_d, $data_d, 'debtorAgingTbl', 100, '', true,
        ['', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;'],
        '500px', 'restanceliste_debitorer.csv');
}
htm_Card_end();

// =============================================================================
// 2. KREDITORER (leverandører / ikke betalte udgifter)
// =============================================================================
// @ - degraderer stille hvis migrate_suppliers.php ikke er kørt endnu
// (due_date/paid_date findes ikke), i stedet for at fejle hele siden.
$res_e = @DB::query($conn, "SELECT e.exp_id, e.supplier, e.supplier_id, e.due_date, e.amount, s.supplier_name
    FROM expenses e LEFT JOIN suppliers s ON e.supplier_id = s.supplier_id
    WHERE e.is_cancelled = 0 AND e.voucher_no IS NOT NULL AND (e.exp_type IS NULL OR e.exp_type != 'income') AND e.due_date IS NOT NULL AND e.paid_date IS NULL");
// Kun bogførte udgifter er en skyld - en kladde tæller ikke med.

if ($res_e === false) {
    htm_Banner('<i class="fa fa-triangle-exclamation"></i> ' . lang('@The supplier module database structure has not been set up yet. Run the migration under System -> Maintenance -> Database migration to enable the creditor side of this report.'), 'warning');
} else {
    $creditor_rows = []; // keyed by supplier_id, or 'txt:name' when unlinked
    $creditor_totals = ['not_due' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90p' => 0];

    while ($row = DB::fetch_assoc($res_e)) {
        $days = days_between($row['due_date'], $today);
        $bucket = aging_bucket($days);
        $amount = (float)$row['amount'];

        $sid = !empty($row['supplier_id']) ? (int)$row['supplier_id'] : null;
        $key = $sid ? "sid_$sid" : 'txt_' . mb_strtolower(trim((string)($row['supplier'] ?? lang('@Unknown supplier'))));      // (strtolower kender kun a-z: "Ærø" og "ærø" blev to rækker)
        $label = $sid ? $row['supplier_name'] : ($row['supplier'] ?: lang('@Unknown supplier'));
        $link = $sid ? ('supplier_statement.php?id=' . $sid) : '';

        if (!isset($creditor_rows[$key])) {
            $creditor_rows[$key] = ['name' => $label, 'buckets' => ['not_due' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90p' => 0], 'link' => $link];
        }
        $creditor_rows[$key]['buckets'][$bucket] += $amount;
        $creditor_totals[$bucket] += $amount;
    }

    htm_Card_(capt: '@Accounts Payable (Suppliers)', wdth: 1300);
    echo '<div style="display:flex; gap:15px; flex-wrap:wrap; margin-bottom:20px;">';
    foreach ($bucket_labels as $bkey => $blabel) {
        $color = ($bkey === 'd90p' || $bkey === 'd90') ? 'var(--color-danger)' : (($bkey === 'd60') ? 'var(--color-warning)' : 'var(--text-main)');
        echo '<div style="flex:1; min-width:140px; background:var(--bg-panel); border-radius:6px; padding:12px; text-align:center;">'
            . '<div style="font-size:0.75em; color:var(--text-muted); text-transform:uppercase; font-weight:bold;">' . lang($blabel) . '</div>'
            . '<div style="font-size:1.2em; font-weight:bold; color:' . $color . ';">' . fmt_dk($creditor_totals[$bkey], 0) . ' ' . $cur . '</div></div>';
    }
    $grand_total_creditor = array_sum($creditor_totals);
    echo '<div style="flex:1; min-width:140px; background:var(--color-dark); border-radius:6px; padding:12px; text-align:center; color:#fff;">'
        . '<div style="font-size:0.75em; text-transform:uppercase; font-weight:bold; opacity:0.9;">' . lang('@Total Owed') . '</div>'
        . '<div style="font-size:1.2em; font-weight:bold;">' . fmt_dk($grand_total_creditor, 0) . ' ' . $cur . '</div></div>';
    echo '</div>';

    $headers_c = ['@Supplier', '@Not Yet Due', '@1-30 Days', '@31-60 Days', '@61-90 Days', '@90+ Days', '@Total'];
    $data_c = [];
    uasort($creditor_rows, fn($a, $b) => array_sum($b['buckets']) <=> array_sum($a['buckets']));
    foreach ($creditor_rows as $r) {
        $row_total = array_sum($r['buckets']);
        $name_cell = $r['link'] !== '' ? ('<a href="' . $r['link'] . '">' . htmlspecialchars($r['name']) . '</a>') : htmlspecialchars($r['name']);
        $data_c[] = [
            $name_cell,
            fmt_dk($r['buckets']['not_due']),
            // (abs: en leverandørs åbne kreditnota er negativ - den stod som "-", men talte med i totalen)
            abs($r['buckets']['d30'])  >= 0.005 ? '<span style="color:var(--text-main);">'    . fmt_dk($r['buckets']['d30']) . '</span>' : '-',
            abs($r['buckets']['d60'])  >= 0.005 ? '<span style="color:var(--text-warning);">' . fmt_dk($r['buckets']['d60']) . '</span>' : '-',
            abs($r['buckets']['d90'])  >= 0.005 ? '<span style="color:var(--color-danger);">'  . fmt_dk($r['buckets']['d90']) . '</span>' : '-',
            abs($r['buckets']['d90p']) >= 0.005 ? '<strong style="color:var(--color-danger);">' . fmt_dk($r['buckets']['d90p']) . '</strong>' : '-',
            '<strong>' . fmt_dk($row_total) . ' ' . $cur . '</strong>',
        ];
    }

    if (empty($data_c)) {
        echo "<p style='padding:20px; text-align:center; color:var(--text-muted);'>" . lang('@No outstanding supplier bills.') . "</p>";
    } else {
        htm_Table($headers_c, $data_c, 'creditorAgingTbl', 100, '', true,
            ['', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;', 'text-align:right;'],
            '500px', 'restanceliste_kreditorer.csv');
    }
    htm_Card_end();
}

htm_Footer();
ob_end_flush();
?>
