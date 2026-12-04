<?php # /project_view.php v:1.4.4 d:2026-12-02 i:evs
# Projektoversigt: indtægter (fakturaer inkl. moms, andre indtægter), omkostninger, ufaktureret tid med "Opret
# faktura fra timer" og noter pr. sektion.
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/invoice_layouts.inc.php';  // il_column_exists()

$s   = get_settings($conn);
$cur = $s['currency'] ?? 'DKK';
$id  = (int)($_GET['id'] ?? 0);

// --- GEM NOTER via POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_notes']) && $id > 0) {
    $n_exp = DB::escape($conn, trim($_POST['note_expenses'] ?? ''));
    $n_inc = DB::escape($conn, trim($_POST['note_income']   ?? ''));
    $n_gen = DB::escape($conn, trim($_POST['note_general']  ?? ''));
    DB::query($conn, "UPDATE projects SET
        note_expenses = '$n_exp',
        note_income   = '$n_inc',
        note_general  = '$n_gen'
        WHERE proj_id = $id");
    redirect("project_view.php?id=$id", '@Changes saved successfully');
}

htm_Header('@Projects');
showMenu();

flash_render();

// =========================================================
// ØVERST: Oversigtstabel
// =========================================================
// Kladder tæller ikke med i omsætningen. Krediterede fakturaer nulstilles af kreditnotaens negative linjer (de arver
// proj_id).
$pv_disc = invoice_discount_sql($conn, 'il.');
$res_all = DB::query($conn, "
    SELECT p.proj_id, p.proj_no, p.is_active, p.proj_start, p.proj_stop,
           c.cust_name,
           (SELECT COALESCE(SUM(CASE WHEN pa.acc_type = 'expense' THEN pl.amount ELSE 0 END), 0) FROM " . project_ledger_sql('p.proj_id') . ") AS ledger_cost,
           (SELECT COALESCE(SUM(CASE WHEN pa.acc_type = 'income' THEN -pl.amount ELSE 0 END), 0) FROM " . project_ledger_sql('p.proj_id') . ") AS ledger_inc,
           (SELECT COALESCE(SUM(il.quantity * il.price_each $pv_disc * (100 + il.line_vat_rate) / 100.0 * COALESCE(NULLIF(iv.exch_rate, 0), 1)),0)
            FROM invoice_lines il JOIN invoices iv ON il.inv_id = iv.inv_id
            WHERE COALESCE(NULLIF(il.proj_id, 0), iv.proj_id) = p.proj_id AND LOWER(iv.inv_status) != 'draft') AS total_inv      -- (linjens projekt, ellers fakturaens)
    FROM projects p
    LEFT JOIN customers c ON p.cust_id = c.cust_id
    ORDER BY p.is_active DESC, p.proj_no ASC
");

// Bogførte udgifter og andre indtægter pr. projekt - en delt udgift med hver linjes projekt (expense_parts_sql())
$pv_exp = [];
$pv_res = DB::query($conn, "SELECT ep.part_proj, ep.exp_type, SUM(ep.part_amount) AS amt FROM (" . expense_parts_sql($conn) . ") ep
    WHERE ep.part_proj IS NOT NULL AND ep.is_cancelled = 0 AND ep.voucher_no IS NOT NULL AND ep.exp_type IN ('expense', 'income')
    GROUP BY ep.part_proj, ep.exp_type");
while ($pv_res && ($r = DB::fetch_assoc($pv_res))) $pv_exp[(int)$r['part_proj']][$r['exp_type']] = (float)$r['amt'];

$tbl_rows = [];
while ($p = DB::fetch_assoc($res_all)) {
    $p['total_exp']       = $pv_exp[(int)$p['proj_id']]['expense'] ?? 0.0;
    $p['total_other_inc'] = $pv_exp[(int)$p['proj_id']]['income'] ?? 0.0;
    $active_badge = htm_Badge($p['is_active'] ? '@Active' : '@Inactive',
                              $p['is_active'] ? 'success' : 'secondary', false);
    $actions = htm_ActionButtons([
        ['icon' => 'fa-eye',  'type' => 'primary',  'link' => 'project_view.php?id='.$p['proj_id'], 'hint' => '@View'],
        ['icon' => 'fa-edit', 'type' => 'secondary', 'link' => 'project_edit.php?id='.$p['proj_id'], 'hint' => '@Edit'],
        // NYT (bruger-anmodet, forbillede: en "Sagers kontokort"-rapport fra et advokatsystem)
        // - genvej direkte fra oversigtstabellen, samme princip som View/Edit
        // ovenfor, til det nye projekt-kontokort (project_statement.php).
        ['icon' => 'fa-file-invoice-dollar', 'type' => 'info', 'link' => 'project_statement.php?id='.$p['proj_id'], 'hint' => '@Account Card'],
    ], false);

    // (+ Diverse posteringer og afskrivninger med projektkode - project_ledger_sql())
    $total_inc = (float)$p['total_inv'] + (float)$p['total_other_inc'] + (float)$p['ledger_inc'];
    $total_out = (float)$p['total_exp'] + (float)$p['ledger_cost'];
    $balance   = $total_inc - $total_out;
    $bal_col   = $balance >= 0 ? 'var(--color-success)' : 'var(--color-danger)';

    $tbl_rows[] = [
        '<a href="project_view.php?id='.$p['proj_id'].'" style="font-weight:bold;">'.htmlspecialchars($p['proj_no']).'</a>',
        htmlspecialchars($p['cust_name'] ?? '—'),
        $active_badge,
        $p['proj_start'] ? date(CONF_DATE_FORMAT, strtotime($p['proj_start'])) : '—',
        $p['proj_stop']  ? date(CONF_DATE_FORMAT, strtotime($p['proj_stop']))  : '—',
        fmt_dk($total_out) . ' ' . $cur,
        fmt_dk($total_inc) . ' ' . $cur,
        '<span style="font-weight:bold; color:'.$bal_col.';">' . fmt_dk($balance) . ' ' . $cur . '</span>',
        $actions,
    ];
}

$new_btn = htm_Button('fa-plus', '@New Project', 'success', 'project_edit.php?id=0', '', 'data-hint="'.lang('@Create a new project').'"', '', false);
htm_Card_('@Projects', 1200, tool: $new_btn);
htm_Table(
    ['@Code', '@Customer', '@Status', '@Start', '@End', '@Expenses', '@Income', '@Balance', ''],
    $tbl_rows, 'proj_tbl', 0, '', true,
    ['width:10%','width:20%','width:8%','width:9%','width:9%',
     'width:12%; text-align:right','width:12%; text-align:right',
     'width:12%; text-align:right','width:8%; text-align:right']
);
htm_Card_end();

// =========================================================
// DETALJEVISNING
// =========================================================
if ($id > 0):

$proj = DB::fetch_assoc(DB::query($conn, "
    SELECT p.*, c.cust_name
    FROM projects p
    LEFT JOIN customers c ON p.cust_id = c.cust_id
    WHERE p.proj_id = $id
"));
if (!$proj) { echo htm_Alert(lang('@Project not found'), 'error'); htm_Footer(); exit; }

// Udgifter
$exp_res = DB::query($conn, "
    SELECT ep.exp_id, ep.exp_date, ep.supplier, COALESCE(ep.part_desc, ep.description) AS description, ep.part_amount AS amount, a.acc_name
    FROM (" . expense_parts_sql($conn) . ") ep
    LEFT JOIN accounts a ON ep.part_acc = a.acc_id
    WHERE ep.part_proj = $id AND ep.is_cancelled = 0 AND ep.voucher_no IS NOT NULL AND ep.exp_type = 'expense'      -- (en delt udgift: kun projektets linjer)
    ORDER BY ep.exp_date DESC
");
$exp_rows = []; $exp_total = 0;
while ($e = DB::fetch_assoc($exp_res)) {
    $exp_total += (float)$e['amount'];
    $exp_rows[] = [
        date(CONF_DATE_FORMAT, strtotime($e['exp_date'])),
        htmlspecialchars($e['supplier'] ?? ''),
        htmlspecialchars($e['description'] ?? ''),
        htmlspecialchars($e['acc_name'] ?? ''),
        fmt_dk((float)$e['amount']) . ' ' . $cur,
        htm_ActionButtons([['icon'=>'fa-edit','type'=>'secondary','link'=>'expense_edit.php?id='.$e['exp_id'],'hint'=>'@Edit this expense']], false),
    ];
}

// Andre indtægter (exp_type = 'income')
$inc_res = DB::query($conn, "
    SELECT ep.exp_id, ep.exp_date, ep.supplier, COALESCE(ep.part_desc, ep.description) AS description, ep.part_amount AS amount, a.acc_name
    FROM (" . expense_parts_sql($conn) . ") ep
    LEFT JOIN accounts a ON ep.part_acc = a.acc_id
    WHERE ep.part_proj = $id AND ep.is_cancelled = 0 AND ep.voucher_no IS NOT NULL AND ep.exp_type = 'income'
    ORDER BY ep.exp_date DESC
");
$inc_rows = []; $inc_total = 0;
while ($e = DB::fetch_assoc($inc_res)) {
    $inc_total += (float)$e['amount'];
    $inc_rows[] = [
        date(CONF_DATE_FORMAT, strtotime($e['exp_date'])),
        htmlspecialchars($e['supplier'] ?? ''),
        htmlspecialchars($e['description'] ?? ''),
        htmlspecialchars($e['acc_name'] ?? ''),
        fmt_dk((float)$e['amount']) . ' ' . $cur,
        htm_ActionButtons([['icon'=>'fa-edit','type'=>'secondary','link'=>'expense_edit.php?id='.$e['exp_id'],'hint'=>'@Edit this income entry']], false),
    ];
}

// NYT: ufaktureret, fakturerbar tid på PRÆCIS dette projekt - time_list.php viser allerede dette på tværs af alle
// projekter, men et enkelt projekts egen side (denne) viste intet om det, selvom tidsregistrerings-modulet findes
// netop for at kunne fakturere timer videre. Samme kriterium/forespørgsel som time_list.php's egen (is_billable=1,
// is_invoiced=0) - @-hæmmet, da time_entries kun findes efter db-setup/migrate_time_tracking.php er kørt.
$unbilled_row = @DB::fetch_assoc(DB::query($conn,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(hours * hourly_rate),0) AS total
     FROM time_entries WHERE proj_id = $id AND is_billable = 1 AND is_invoiced = 0"));
$unbilled_cnt   = (int)($unbilled_row['cnt'] ?? 0);
$unbilled_total = (float)($unbilled_row['total'] ?? 0);

// Fakturaer i fremmed valuta omregnes med kursen; kun bogførte udgifter tæller.
// Fakturaer
$inv_res = DB::query($conn, "
    SELECT i.inv_id, i.invoice_no, i.inv_date, i.inv_status, i.inv_due_date, i.credit_ref" . (il_column_exists($conn, 'invoices', 'credit_note_no') ? ", i.credit_note_no" : "") . ",
           COALESCE((SELECT SUM(il.quantity * il.price_each $pv_disc * (100 + il.line_vat_rate) / 100.0)
                     FROM invoice_lines il WHERE il.inv_id = i.inv_id AND COALESCE(NULLIF(il.proj_id, 0), i.proj_id) = $id), 0) * COALESCE(NULLIF(i.exch_rate, 0), 1) AS total
    FROM invoices i WHERE i.proj_id = $id OR i.inv_id IN (SELECT inv_id FROM invoice_lines WHERE proj_id = $id) ORDER BY i.inv_date DESC
");
$inv_rows = []; $inv_total = 0;
while ($i = DB::fetch_assoc($inv_res)) {
    // Case-ufølsom: status kan være 'draft' (backend) eller 'DRAFT' (ældre data).
    $status_map = ['draft'=>'secondary','sent'=>'primary','paid'=>'success','credit'=>'danger','credited'=>'warning'];
    $st = strtolower($i['inv_status'] ?? '');
    // Kladder vises i listen, men tæller ikke i projektets balance.
    if ($st !== 'draft') { $inv_total += (float)$i['total']; }
    // En kreditnota (arver projektet, intet invoice_no) vises som "KN-NNNNNN" og linker til visningen.
    $pv_is_cn = !empty($i['credit_ref']);
    $inv_rows[] = [
        $pv_is_cn ? 'KN-' . str_pad((string)($i['credit_note_no'] ?? ''), 6, '0', STR_PAD_LEFT) : '#' . $i['invoice_no'],
        date(CONF_DATE_FORMAT, strtotime($i['inv_date'])),
        !empty($i['inv_due_date']) ? date(CONF_DATE_FORMAT, strtotime($i['inv_due_date'])) : '-',
        htm_Badge(tc_invoice_status_label($st), $status_map[$st] ?? 'secondary', false),      // (en kreditnota stod som bogføringsordet "Kredit")
        fmt_dk((float)$i['total']) . ' ' . $cur,
        htm_ActionButtons([$pv_is_cn || $st !== 'draft'
            ? ['icon'=>'fa-eye','type'=>'secondary','link'=>'invoice_view.php?id='.$i['inv_id'],'hint'=>'@View Invoice']
            : ['icon'=>'fa-edit','type'=>'secondary','link'=>'invoice_edit.php?id='.$i['inv_id'],'hint'=>'@Edit this invoice']], false),
    ];
}

// Diverse posteringer og afskrivninger med projektkode (project_ledger_sql()) - én række pr. bilag og konto
$led_res = DB::query($conn, "SELECT pj.jou_id, pj.jou_date, pj.voucher_no, pj.jou_text, pj.trans_type, pa.acc_id, pa.acc_name, pa.acc_type, SUM(pl.amount) AS amount
    FROM " . project_ledger_sql((string)$id) . "
    GROUP BY pj.jou_id, pj.jou_date, pj.voucher_no, pj.jou_text, pj.trans_type, pa.acc_id, pa.acc_name, pa.acc_type
    ORDER BY pj.jou_date DESC, pj.jou_id DESC");
$led_rows = []; $led_cost = 0.0; $led_inc = 0.0;
while ($led_res && ($l = DB::fetch_assoc($led_res))) {
    $amt = (float)$l['amount'];
    if ($l['acc_type'] === 'expense') $led_cost += $amt; else $led_inc -= $amt;
    $led_rows[] = [
        date(CONF_DATE_FORMAT, strtotime($l['jou_date'])),
        htmlspecialchars((string)($l['voucher_no'] ?? '')),
        htmlspecialchars(journal_text_for_viewer($l['jou_text'], $l['trans_type'] ?? null)),
        htmlspecialchars($l['acc_id'] . ' - ' . $l['acc_name']),
        // (som omkostning/indtægt: en omkostning positiv på en udgiftskonto, en indtægt positiv på en indtægtskonto)
        fmt_dk($l['acc_type'] === 'expense' ? $amt : -$amt) . ' ' . $cur,
    ];
}

$total_income = $inv_total + $inc_total + $led_inc;
$balance      = $total_income - $exp_total - $led_cost;
$bal_type     = $balance >= 0 ? 'success' : 'danger';

// --- Projekthoved-kort START ---
$edit_btn = htm_Button('fa-edit', '@Edit Project', 'secondary', 'project_edit.php?id='.$id, '', 'data-hint="'.lang('@Edit this project\'s details').'"', '', false);
// NYT (bruger-anmodet, forbillede: en "Sagers kontokort"-rapport fra et advokatsystem) - genvej
// til det nye projekt-kontokort direkte fra selve projektets egen side, ikke
// kun fra oversigtstabellen (se denne fils øverste del).
$edit_btn .= ' ' . htm_Button('fa-file-invoice-dollar', '@Account Card', 'info', 'project_statement.php?id='.$id, '', 'data-hint="'.lang('@View the chronological account card for this project').'"', '', false);
htm_Card_($proj['proj_no'] . ' — ' . ($proj['cust_name'] ?? ''), 1200, tool: $edit_btn);      // (htm_Card_ escaper selv titlen - en ekstra escaping viste "&" som "&amp;")

echo '<div style="display:flex; gap:30px; flex-wrap:wrap; font-size:0.95em; color:var(--text-muted); margin-bottom:10px;">';
if ($proj['proj_start']) echo '<span><i class="fa fa-calendar"></i> ' . lang('@Start') . ': <b>' . date(CONF_DATE_FORMAT, strtotime($proj['proj_start'])) . '</b></span>';
if ($proj['proj_stop'])  echo '<span><i class="fa fa-calendar-check"></i> ' . lang('@End') . ': <b>' . date(CONF_DATE_FORMAT, strtotime($proj['proj_stop'])) . '</b></span>';
echo '<span>' . htm_Badge($proj['is_active'] ? '@Active' : '@Inactive', $proj['is_active'] ? 'success' : 'secondary', false) . '</span>';
echo '</div>';
if (!empty($proj['proj_description'])) echo '<p style="margin:0 0 10px 0;">'.nl2br(htmlspecialchars($proj['proj_description'])).'</p>';
if (!empty($proj['proj_concept'])) {
    echo '<div style="margin-bottom:15px; padding:10px; background:var(--bg-panel); border-radius:4px; font-size:0.9em;">';
    echo '<b>' . lang('@Invoice Concept') . ':</b> ' . nl2br(htmlspecialchars($proj['proj_concept']));
    echo '</div>';
}

// Note-formular (én POST for alle tre noter)
echo '<form method="post" action="project_view.php?id='.$id.'" id="notes_form"><input type="hidden" name="save_notes" value="1">';
csrf_field();

// Helper: sammenklappeligt notefelt (lukket som standard)
function render_note_field($name, $value, $label) {
    $has = !empty(trim($value ?? ''));
    echo '<details style="margin-top:8px; margin-bottom:4px;">';
    echo '<summary style="cursor:pointer; color:var(--text-muted); user-select:none; list-style:none; display:flex; align-items:center; gap:6px;">';
    echo '<i class="fa fa-sticky-note" style="color:var(--text-warning);"></i> ';
    echo '<span>' . lang($label) . ($has ? ' ✎' : '') . '</span>';
    echo '</summary>';
    echo '<textarea name="'.$name.'" form="notes_form" style="width:100%; min-height:60px; margin-top:6px; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main); font-size:0.9em; resize:vertical; box-sizing:border-box;">'.
            htmlspecialchars($value ?? '').
        '</textarea>';
    echo '</details>';
}

// Funktion til at generere HTML-knapperne til tool-parameteren
function render_section_tools() {
    return '<button type="button" onclick="toggleAllSections(true)" data-hint="' . lang('@Expand All') . '" style="background:none; border:none; cursor:pointer; color:var(--text-muted); font-size:1em; padding:0;"><i class="fa fa-angle-double-down"></i></button>'
         . '<button type="button" onclick="toggleAllSections(false)" data-hint="' . lang('@Collapse All') . '" style="background:none; border:none; cursor:pointer; color:var(--text-muted); font-size:1em; padding:0;"><i class="fa fa-angle-double-up"></i></button>';
}

// --- Sektion: Udgifter ---
htm_SectionStart('fa-receipt', '@Expenses / Receipts', false, show_toggle: true);
if (empty($exp_rows)) {
    htm_Note(lang('@No expenses registered for this project'));
} else {
    htm_Table(['@Date','@Supplier','@Description','@Account','@Amount',''], $exp_rows, 'exp_tbl', 0, '', true,
        ['width:10%','width:20%','width:25%','width:20%','width:15%; text-align:right','width:10%']);
    echo '<div style="text-align:right; font-weight:bold; padding:8px 0;">'
        . lang('@Total') . ': ' . fmt_dk($exp_total) . ' ' . $cur . '</div>';
}
echo '<div style="margin-top:10px;">';
// Knappen sender projektet med (?proj_id).
htm_Button('fa-plus', '@Register Expense', 'primary', 'expense_edit.php?id=0&proj_id='.$id, '', 'data-hint="'.lang('@Register a new expense for this project').'"');
echo '</div>';
render_note_field('note_expenses', $proj['note_expenses'] ?? '', '@Notes on expenses');
htm_SectionEnd();

// --- Sektion: Indtægter / Fakturaer ---
$income_rows  = [];
$income_total = 0;

foreach ($inv_rows as $row) {
    array_unshift($row, htm_Badge('@Invoice', 'primary', false));
    $income_rows[] = $row;
}
$income_total += $inv_total;

foreach ($inc_rows as $row) {
    array_unshift($row, htm_Badge('@Income', 'success', false));
    $income_rows[] = $row;
}
$income_total = $inv_total + $inc_total;

htm_SectionStart('fa-coins', '@Income / Invoices', false, show_toggle: true);
if (empty($income_rows)) {
    htm_Note(lang('@No income registered for this project'));
} else {
    if (!empty($inv_rows)) {
        echo '<p style="font-weight:bold; margin:0 0 4px 0; font-size:0.9em; color:var(--text-muted);">📄 ' . lang('@Invoices') . '</p>';
        htm_Table(['@Invoice','@Date','@Due','@Status','@Amount',''], $inv_rows, 'inv_tbl', 0, '', true,
            ['width:10%','width:12%','width:12%','width:12%','width:15%; text-align:right','width:10%']);
        echo '<div style="text-align:right; font-size:0.9em; padding:4px 0; color:var(--text-muted);">'
            . lang('@Subtotal') . ': ' . fmt_dk($inv_total) . ' ' . $cur . '</div>';
    }
    if (!empty($inc_rows)) {
        echo '<p style="font-weight:bold; margin:10px 0 4px 0; font-size:0.9em; color:var(--text-muted);">💰 ' . lang('@Other Income') . '</p>';
        htm_Table(['@Date','@Source','@Description','@Account','@Amount',''], $inc_rows, 'inc_tbl', 0, '', true,
            ['width:10%','width:20%','width:25%','width:20%','width:15%; text-align:right','width:10%']);
        echo '<div style="text-align:right; font-size:0.9em; padding:4px 0; color:var(--text-muted);">'
            . lang('@Subtotal') . ': ' . fmt_dk($inc_total) . ' ' . $cur . '</div>';
    }
    echo '<div style="text-align:right; font-weight:bold; padding:8px 0; border-top:1px solid var(--border-subtle); margin-top:4px;">'
        . lang('@Total Income') . ': ' . fmt_dk($income_total) . ' ' . $cur . '</div>';
}
if ($unbilled_cnt > 0) {
    echo '<div style="margin-top:10px; padding:12px 15px; background:var(--bg-panel); border-radius:8px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">';
    echo '<div><i class="fa-solid fa-clock" style="color:var(--text-warning);"></i> '
        . sprintf(lang('@%d unbilled, billable hour entries for this project, totaling %s.'), $unbilled_cnt, fmt_dk($unbilled_total) . ' ' . $cur)
        . '</div>';
    htm_Button(icon: 'fa-file-invoice', labl: '@Create Invoice from Hours', type: 'success',
        link: 'time_actions.php?action=invoice&proj_id='.$id,
        attr: 'onclick="' . htm_confirm_js('@Create a draft invoice with one line per unbilled hour entry for this project?') . '" data-hint="'.lang('@Generate a draft invoice from all unbilled hours on this project').'"');
    echo '</div>';
}
echo '<div style="margin-top:10px; display:flex; gap:8px;">';
// Projektet sendes med til den nye faktura og indtægt (?proj_id).
htm_Button('fa-plus', '@Create Invoice', 'primary', 'invoice_edit.php?id=0&proj_id='.$id, '', 'data-hint="'.lang('@Create a new invoice for this project').'"');
htm_Button('fa-plus', '@Register Income', 'success', 'expense_edit.php?id=0&type=income&proj_id='.$id, '', 'data-hint="'.lang('@Register a new income entry for this project').'"');
echo '</div>';
render_note_field('note_income', $proj['note_income'] ?? '', '@Notes on income');
htm_SectionEnd();

// --- Sektion: Diverse posteringer og afskrivninger med projektkode ---
if ($led_rows) {
    htm_SectionStart('fa-book', '@Journal entries and depreciation', false, show_toggle: true);
    htm_Note(lang('@Manual journal entries and depreciation with this project code - amounts without VAT, as an expense or as income.'), 'font-size:0.9em;');
    htm_Table(['@Date', '@Voucher', '@Description', '@Account', '@Amount'], $led_rows, 'led_tbl', 0, '', true,
        ['width:10%', 'width:10%', 'width:35%', 'width:25%', 'width:20%; text-align:right']);
    echo '<div style="text-align:right; font-weight:bold; padding:8px 0;">'
        . lang('@Expenses') . ': ' . fmt_dk($led_cost) . ' ' . $cur . ' &nbsp;·&nbsp; ' . lang('@Income') . ': ' . fmt_dk($led_inc) . ' ' . $cur . '</div>';
    htm_SectionEnd();
}

// --- Sektion: Økonomi-sammendrag ---
htm_SectionStart('fa-chart-bar', '@Financial Summary', false, show_toggle: true);
echo '<div style="display:grid; grid-template-columns: repeat(4,1fr); gap:20px; text-align:center;">';
foreach ([
    ['@Invoiced',      $inv_total,    'primary'],
    ['@Other Income',  $inc_total + $led_inc,    'info'],
    ['@Total Expenses',$exp_total + $led_cost,   'danger'],
    ['@Balance',       $balance,      $bal_type],
] as [$lbl, $val, $type]) {
    echo '<div style="background:var(--bg-panel); padding:20px; border-radius:8px;">';
    echo '<div style="font-size:0.85em; color:var(--text-muted); margin-bottom:6px;">' . lang($lbl) . '</div>';
    echo '<div style="font-size:1.6em; font-weight:bold; color:var(--color-'.$type.');">'
        . fmt_dk($val) . ' ' . $cur . '</div>';
    echo '</div>';
}
echo '</div>';
render_note_field('note_general', $proj['note_general'] ?? '', '@General financial notes');
htm_SectionEnd();

// Gem-knap for noter
echo '<div style="margin-top:15px; text-align:right;">';
htm_Button('fa-save', '@Save Notes', 'success', '', '', 'type="submit" form="notes_form" data-hint="'.lang('@Save the notes above').'"');
echo '</div>';
echo '</form>';

htm_Card_end();

endif;

htm_Footer();
?>