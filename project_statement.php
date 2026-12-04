<?php # /project_statement.php v:1.3.3 d:2026-12-02 i:evs
# Projekt-kontokort: en kronologisk oversigt pr. projekt/sag over bogførte
# fakturaer, fakturabetalinger, udlæg/omkostninger og andre indtægter, med
# løbende saldo - det klassiske "kontokort"-princip fra advokat-/
# konsulentbranchens sagsøkonomi. Forbillede: en "Sagers kontokort"-rapport
# fra et advokatsystem. Samme arkitektur
# som customer_statement.php - se inc/project_statement.inc.php for
# beregningslogikken og dens begrundelse for fortegns-konventionen (udlæg
# er en debet her, modsat project_view.php's rentabilitets-perspektiv).
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/project_statement.inc.php';

$proj_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($proj_id <= 0) { redirect("project_view.php"); }

$s   = get_settings($conn);
$cur = $s['currency'] ?? 'DKK';

$from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';      // (?from[]= gav en TypeError i datotjekket)
$to   = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
// En ugyldig periodedato ignoreres (som customer_statement.php).
foreach (['from', 'to'] as $ps_k) if ($$ps_k !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $$ps_k) || !checkdate((int)substr($$ps_k, 5, 2), (int)substr($$ps_k, 8, 2), (int)substr($$ps_k, 0, 4)))) $$ps_k = '';
if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];      // (som kontoudtoget: en omvendt periode gav et tomt udtog med saldo primo fra slutdatoen)

$stmt = get_project_statement_data($conn, $proj_id, $from, $to);
if ($stmt === null) { redirect("project_view.php"); }
$proj             = $stmt['proj'];
$visible_events   = $stmt['visible_events'];
$opening_balance  = $stmt['opening_balance'];
$total_balance    = $stmt['closing_balance'];      // (saldoen ved periodens slutning)

$title = lang('@Account Card') . ': ' . $proj['proj_no'];
htm_Header($title, 1100);
showMenu();

// --- Projektinfo --- Kortet og menuen skjules ved print (@media print nederst); en print-only-overskrift står i
// Kontokort-kortet.
echo '<div class="no-print" id="projInfoCard">';
htm_Card_(capt: '@Project Information', wdth: 1100);
echo '<div style="display:flex; flex-wrap:wrap; gap:25px; align-items:flex-start;">';
echo '<div style="flex:1; min-width:220px;">';
echo '<strong style="font-size:1.1em;">' . htmlspecialchars($proj['proj_no']) . '</strong><br>';
echo htmlspecialchars($proj['cust_name'] ?? '—') . '<br>';
echo '</div>';
echo '<div style="flex:1; min-width:220px;">';
if ($proj['proj_start']) echo lang('@Start') . ': ' . date(CONF_DATE_FORMAT, strtotime($proj['proj_start'])) . '<br>';
if ($proj['proj_stop'])  echo lang('@End')   . ': ' . date(CONF_DATE_FORMAT, strtotime($proj['proj_stop']))  . '<br>';
echo htm_Badge($proj['is_active'] ? '@Active' : '@Inactive', $proj['is_active'] ? 'success' : 'secondary', false);
echo '</div>';
echo '<div class="no-print" style="display:flex; flex-direction:column; gap:8px;">';
    htm_Button(icon: 'fa-pencil', labl: '@Edit Project', type: 'secondary', link: 'project_edit.php?id=' . $proj_id, attr: 'data-hint="'.lang('@Edit this project\'s details').'"');
    htm_Button(icon: 'fa-print',  labl: '@Print',        type: 'primary',   link: '', attr: 'onclick="window.print()" data-hint="'.lang('@Print this statement').'"');
    htm_Button(icon: 'fa-arrow-left', labl: '@Back',     type: 'secondary', link: 'project_view.php?id=' . $proj_id, attr: 'data-hint="'.lang('@Back to the project').'"');
echo '</div>';
echo '</div>';
htm_Card_end();
echo '</div>'; // #projInfoCard

// --- Periodefilter --- i kontokort-kortets værktøjslinje (htm_PeriodPicker).
$filter_tool = '<form method="get" action="project_statement.php" class="no-print" style="display:flex; gap:8px; align-items:center;">'
    . '<input type="hidden" name="id" value="' . $proj_id . '">'
    . htm_PeriodPicker('from', 'to', $from, $to, true, false)      // (én periodevælger i stedet for Fra/Til)
    . '<button type="submit" style="background:var(--color-primary); color:var(--text-light); border:none; border-radius:4px; padding:8px 14px; cursor:pointer; font-size:1em;" data-hint="' . htmlspecialchars(lang('@Filter the statement to the selected date range'), ENT_QUOTES) . '"><i class="fa fa-filter"></i></button>';
if ($from !== '' || $to !== '') {
    $filter_tool .= '<a href="project_statement.php?id=' . $proj_id . '" style="color:var(--text-muted); padding:8px; font-size:1.1em;" data-hint="' . htmlspecialchars(lang('@Clear the date filter and show all history'), ENT_QUOTES) . '"><i class="fa fa-times"></i></a>';
}
$filter_tool .= '</form>';

// --- Kontokort (tabel + sammendrag i ÉT kort) --- saldoen står under tabellen.
htm_Card_(capt: '@Account Card', wdth: 1100, tool: $filter_tool);

// Print-only overskrift (sagsnummer + kundenavn) - se begrundelsen ved
// Projektinfo-kortet ovenfor. Skjult på skærm, vist KUN ved print.
echo '<div class="print-only" style="display:none; margin-bottom:12px;">'
    . '<strong style="font-size:1.2em;">' . htmlspecialchars($proj['proj_no']) . '</strong>'
    . ($proj['cust_name'] ? ' — ' . htmlspecialchars($proj['cust_name']) : '')
    . '</div>';

$headers = ['@Date', '@Description', '@Amount', '@Balance'];
$data    = [];

if ($from !== '' && !empty($opening_balance)) {
    $data[] = [
        date(CONF_DATE_FORMAT, strtotime($from . ' -1 day')) . ' ' . lang('@or earlier'),      // (primo er alt FØR fra-datoen)
        '<em>' . lang('@Opening Balance') . '</em>',
        '',
        '<strong>' . fmt_dk($opening_balance) . ' ' . $cur . '</strong>',
    ];
}

foreach ($visible_events as $e) {
    $amount_color = $e['amount'] > 0 ? 'var(--color-danger)' : ($e['amount'] < 0 ? 'var(--color-success)' : 'var(--text-main)');
    $data[] = [
        date(CONF_DATE_FORMAT, strtotime($e['date'])),
        '<a href="' . $e['link'] . '">' . htmlspecialchars($e['label']) . '</a>',
        '<span style="color:' . $amount_color . ';">' . fmt_dk($e['amount']) . ' ' . $cur . '</span>',
        fmt_dk($e['balance']) . ' ' . $cur,
    ];
}

if (empty($data)) {
    echo "<p style='padding:30px; text-align:center; color:var(--text-muted);'>" . lang('@No transactions in this period.') . "</p>";
} else {
    htm_Table($headers, $data, 'statementTbl', 200, '', true,
        ['width:120px;', '', 'width:160px; text-align:right;', 'width:160px; text-align:right;'],
        '600px', 'kontokort_' . $proj_id . '.csv');
}

// --- Sammendrag (saldo) - se begrundelsen for flytningen ovenfor. ---
$bal_color = $total_balance > 0.01 ? 'var(--color-danger)' : ($total_balance < -0.01 ? 'var(--color-success)' : 'var(--text-main)');
echo '<div style="margin-top:15px; padding-top:15px; border-top:1px solid var(--border-subtle); display:flex; justify-content:flex-end; align-items:center; gap:10px;">'
    . '<span style="font-size:0.85em; color:var(--text-muted); text-transform:uppercase;">' . lang('@Balance') . '</span>'
    . '<span style="font-size:1.4em; font-weight:bold; color:' . $bal_color . ';">' . fmt_dk($total_balance) . ' ' . $cur . '</span>'
    . '</div>';

htm_Card_end();

// Ved print vises kun kontokort-kortet: menu, værktøjslinje og CSV-knappen skjules (knappen matches på sin onclick).
// htm_Table's scroll-wrapper har ingen class/id - den fjernes med JS ved print, så hele tabellen kommer med.
echo '<style>@media print {
    .no-print, .floating-action-bar, #top-nav, #tc-sidebar, #projInfoCard,
    #tc-hint, button[onclick*="exportCsv"] { display:none !important; }
    .print-only { display:block !important; }
    body.sidebar-mode { margin-left:0 !important; margin-top:0 !important; }
}</style>';
?>
<script>
(function() {
    var _printHidden = [];
    window.onbeforeprint = function() {
        var tbl = document.getElementById('statementTbl');
        var wrap = tbl ? tbl.parentElement : null;
        if (wrap) {
            _printHidden.push({el: wrap, maxHeight: wrap.style.maxHeight, overflow: wrap.style.overflow});
            wrap.style.setProperty('max-height', 'none', 'important');
            wrap.style.setProperty('overflow', 'visible', 'important');
        }
    };
    window.onafterprint = function() {
        _printHidden.forEach(function(item) {
            item.el.style.removeProperty('max-height');
            item.el.style.removeProperty('overflow');
            if (item.maxHeight) item.el.style.maxHeight = item.maxHeight;
            if (item.overflow) item.el.style.overflow = item.overflow;
        });
        _printHidden = [];
    };
})();
</script>
<?php
htm_Footer();
ob_end_flush();
?>
