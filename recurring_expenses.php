<?php # /recurring_expenses.php v:1.3.3 d:2026-11-30 i:evs
# NY FUNKTION: Gentagne/faste udgifter (§bogholder-behov-gennemgang
# 2026-09-01) - udgiftssidens modstykke til recurring_invoices.php. Liste
# over faste udgiftsskabeloner (recurring_expenses) - oprettelse/redigering
# sker i recurring_expense_edit.php, selve den automatiske generering i
# inc/recurring_expenses.inc.php (hooket ind i htm_Footer()).
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/recurring_expenses.inc.php';

// --- Slet ---
if (isset($_GET['del']) && (int)$_GET['del'] > 0) {
    $del_id = (int)$_GET['del'];
    $old = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_expenses WHERE recur_id = $del_id"));
    if (!$old) redirect('recurring_expenses.php', '@Not found - it may already have been deleted.', 'error');
    if (DB::query($conn, "DELETE FROM recurring_expenses WHERE recur_id = $del_id")) {
        log_action($conn, 'DELETE_RECURRING_EXPENSE', 'recurring_expenses', $del_id, $old, null);
        redirect('recurring_expenses.php', '@Deleted successfully');
    }
    redirect('recurring_expenses.php', lang('@Error saving to database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');      // (en fejlet sletning gav ingen besked)
}

// --- Pause/genoptag ---
if (isset($_GET['toggle']) && (int)$_GET['toggle'] > 0) {
    $tid = (int)$_GET['toggle'];
    $cur = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_expenses WHERE recur_id = $tid"));
    if (!$cur) redirect('recurring_expenses.php', '@Not found - it may already have been deleted.', 'error');
    if ($cur) {
        $new_active = $cur['is_active'] ? 0 : 1;
        DB::query($conn, "UPDATE recurring_expenses SET is_active = $new_active WHERE recur_id = $tid");
        // Genaktiveres en skabelon efter en pause, rykkes næste kørsel frem til første planlagte dato fra i dag - ellers
        // dannede det automatiske tjek én kladde for hver måned i pausen.
        if ($new_active === 1 && !empty($cur['next_run_date']) && $cur['next_run_date'] < date('Y-m-d')) {
            $nx = $cur['next_run_date'];
            for ($g = 0; $g < 600 && $nx < date('Y-m-d'); $g++) $nx = recurring_next_date($nx, (string)$cur['interval_type'], recurring_anchor($cur));
            DB::query($conn, "UPDATE recurring_expenses SET next_run_date = '" . DB::escape($conn, $nx) . "' WHERE recur_id = $tid");
        }
        log_action($conn, 'TOGGLE_RECURRING_EXPENSE', 'recurring_expenses', $tid, ['is_active' => $cur['is_active']], ['is_active' => $new_active]);
    }
    redirect('recurring_expenses.php', '@Status updated');
}

// --- Generér nu ---
if (isset($_GET['gen']) && (int)$_GET['gen'] > 0) {
    $gid = (int)$_GET['gen'];
    $new_exp_id = generate_recurring_expense($conn, $gid);
    if ($new_exp_id) {
        redirect("expense_edit.php?id=$new_exp_id", '@Draft created from the recurring expense - review and save it to post it.');
    } else {
        redirect('recurring_expenses.php', '@Could not generate an expense from this template', 'error');
    }
}

// --- Spring næste kørsel over - samme funktion/begrundelse som recurring_invoices.php's egen tilføjelse samme
// runde, se dens kommentar. ---
if (isset($_GET['skip']) && (int)$_GET['skip'] > 0) {
    $sid = (int)$_GET['skip'];
    $cur = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_expenses WHERE recur_id = $sid"));
    if (!$cur) redirect('recurring_expenses.php', '@Not found - it may already have been deleted.', 'error');
    if ($cur && !empty($cur['next_run_date'])) {
        $new_next = recurring_next_date($cur['next_run_date'], $cur['interval_type'], recurring_anchor($cur));
        $claim = DB::prepare_and_execute($conn,
            "UPDATE recurring_expenses SET next_run_date = ? WHERE recur_id = ? AND next_run_date = ?",
            [$new_next, $sid, $cur['next_run_date']]);
        if ($claim && DB::affected_rows($conn, $claim) > 0) {
            log_action($conn, 'SKIP_RECURRING_EXPENSE', 'recurring_expenses', $sid,
                ['next_run_date' => $cur['next_run_date']], ['next_run_date' => $new_next]);
            redirect('recurring_expenses.php', '@Next occurrence skipped - the schedule has moved forward by one interval.');
        }
    }
    // (meldte "sprunget over", også uden næste kørselsdato eller når en anden fane allerede havde rykket datoen)
    redirect('recurring_expenses.php', '@Nothing was changed - reload the page and check the next run date.', 'info');
}

htm_Header('@Recurring Expenses', 1200);
showMenu();

$tools = htm_Button(icon: 'fa-plus', labl: '@New Recurring Expense', type: 'success', link: 'recurring_expense_edit.php?id=0', attr: 'data-hint="'.lang('@Create a new recurring expense template').'"', echo: false);
htm_Card_(capt: '@Recurring Expenses', wdth: 1200, tool: $tools);

htm_Note(lang('@Templates for expenses that repeat automatically (e.g. rent, subscriptions or insurance). An unposted draft expense is generated on the scheduled date - it is never posted automatically, you still review and save it yourself like any other expense.'), 'font-size:0.9em; margin-top:-5px;');

$res = DB::query($conn, "SELECT r.*, a.acc_name FROM recurring_expenses r
                          LEFT JOIN accounts a ON r.account_id = a.acc_id
                          ORDER BY r.is_active DESC, r.next_run_date ASC");

$interval_labels = ['monthly' => '@Monthly', 'quarterly' => '@Quarterly', 'yearly' => '@Yearly'];
$headers = ['@Supplier', '@Account', '@Interval', '@Next Run', '@Last Run', '@Status', '@Actions'];
$data = [];

if ($res) {
    while ($row = DB::fetch_assoc($res)) {
        $status_html = $row['is_active']
            ? '<span style="color:var(--color-success); font-weight:bold;">' . lang('@Active') . '</span>'
            : '<span style="color:var(--text-muted);">' . lang('@Paused') . '</span>';

        $actions = [
            ['icon' => 'fa-pencil', 'link' => 'recurring_expense_edit.php?id='.$row['recur_id'], 'hint' => '@Edit', 'type' => 'primary'],
            ['icon' => 'fa-bolt',   'link' => 'recurring_expenses.php?gen='.$row['recur_id'], 'hint' => '@Generate Now', 'type' => 'info'],
        ];
        if ($row['is_active'] && !empty($row['next_run_date'])) {
            $actions[] = ['icon' => 'fa-forward-step', 'link' => 'recurring_expenses.php?skip='.$row['recur_id'],
                'hint' => '@Skip next occurrence (e.g. no bill expected this period) without generating an expense', 'type' => 'secondary',
                'confirm' => '@Skip the next scheduled occurrence for this template? The schedule will move forward by one interval without creating an expense.'];
        }
        $actions[] = ['icon' => $row['is_active'] ? 'fa-pause' : 'fa-play',
             'link' => 'recurring_expenses.php?toggle='.$row['recur_id'],
             'hint' => $row['is_active'] ? '@Pause' : '@Resume', 'type' => 'warning'];

        $data[] = [
            htmlspecialchars($row['supplier'] ?: '---') . '<br><small style="color:var(--text-muted);">' . fmt_dk((float)$row['amount']) . ' ' . htmlspecialchars(setting('currency', 'DKK')) . '/' . lang($interval_labels[$row['interval_type']] ?? $row['interval_type']) . '</small>',
            $row['account_id'] . ' - ' . htmlspecialchars($row['acc_name'] ?? '---'),
            lang($interval_labels[$row['interval_type']] ?? $row['interval_type']),
            $row['next_run_date'] ? date(CONF_DATE_FORMAT, strtotime($row['next_run_date'])) : '-',
            $row['last_run_date'] ? date(CONF_DATE_FORMAT, strtotime($row['last_run_date'])) : lang('@Never'),
            $status_html,
            // (sletning i samme knapgruppe - som et separat link efter gruppen kom den på en ny linje)
            htm_ActionButtons(array_merge($actions, [['icon' => 'fa-trash', 'link' => 'recurring_expenses.php?del='.$row['recur_id'], 'hint' => '@Delete this recurring expense template',
                'type' => 'danger', 'confirm' => '@Are you sure you want to delete this recurring expense template? This cannot be undone.']]), false),
        ];
    }
}

if (empty($data)) {
    echo "<p style='padding:30px; text-align:center; color:var(--text-muted);'>" . lang('@No recurring expenses set up yet.') . "</p>";
} else {
    htm_Table($headers, $data, 'recurExpTbl', 100, '', true,
        ['width:200px;', 'width:180px;', 'width:100px;', 'width:110px;', 'width:110px;', 'width:90px;', 'width:175px; white-space:nowrap;']);
}

htm_Card_end();
htm_Footer();
ob_end_flush();
?>
