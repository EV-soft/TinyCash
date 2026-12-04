<?php # /recurring_invoices.php v:1.3.3 d:2026-11-30 i:evs
# NY FUNKTION: Gentagne/faste fakturaer
# Fra forslagslisten, næste punkt efter kundekontoudtog. Liste over faste
# fakturaskabeloner (recurring_invoices) - oprettelse/redigering sker i
# recurring_invoice_edit.php, selve den automatiske generering i
# inc/recurring_invoices.inc.php (hooket ind i htm_Footer()).
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/recurring_invoices.inc.php';

$msg = ''; $err = '';

// --- Slet ---
if (isset($_GET['del']) && (int)$_GET['del'] > 0) {
    $del_id = (int)$_GET['del'];
    $old = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_invoices WHERE recur_id = $del_id"));
    if (!$old) redirect('recurring_invoices.php', '@Not found - it may already have been deleted.', 'error');
    // (linjerne blev slettet før skabelonen - fejlede det sidste trin, stod en skabelon uden linjer, og siden sagde intet)
    DB::begin_transaction($conn);
    if (DB::query($conn, "DELETE FROM recurring_invoice_lines WHERE recur_id = $del_id") && DB::query($conn, "DELETE FROM recurring_invoices WHERE recur_id = $del_id")) {
        log_action($conn, 'DELETE_RECURRING_INVOICE', 'recurring_invoices', $del_id, $old, null);
        DB::commit($conn);
        redirect('recurring_invoices.php', '@Deleted successfully');
    }
    $ri_err = (string)DB::error($conn);  DB::rollback($conn);
    redirect('recurring_invoices.php', lang('@Error saving to database:') . ' ' . htmlspecialchars($ri_err), 'error');
}

// --- Pause/genoptag ---
if (isset($_GET['toggle']) && (int)$_GET['toggle'] > 0) {
    $tid = (int)$_GET['toggle'];
    $cur = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_invoices WHERE recur_id = $tid"));
    if (!$cur) redirect('recurring_invoices.php', '@Not found - it may already have been deleted.', 'error');
    if ($cur) {
        $new_active = $cur['is_active'] ? 0 : 1;
        DB::query($conn, "UPDATE recurring_invoices SET is_active = $new_active WHERE recur_id = $tid");
        // Genaktiveres en skabelon efter en pause, rykkes næste kørsel frem til første planlagte dato fra i dag - ellers
        // dannede det automatiske tjek én kladde for hver måned i pausen.
        if ($new_active === 1 && !empty($cur['next_run_date']) && $cur['next_run_date'] < date('Y-m-d')) {
            $nx = $cur['next_run_date'];
            for ($g = 0; $g < 600 && $nx < date('Y-m-d'); $g++) $nx = recurring_next_date($nx, (string)$cur['interval_type'], recurring_anchor($cur));
            DB::query($conn, "UPDATE recurring_invoices SET next_run_date = '" . DB::escape($conn, $nx) . "' WHERE recur_id = $tid");
        }
        log_action($conn, 'TOGGLE_RECURRING_INVOICE', 'recurring_invoices', $tid, ['is_active' => $cur['is_active']], ['is_active' => $new_active]);
    }
    redirect('recurring_invoices.php', '@Status updated');
}

// --- Generér nu ---
if (isset($_GET['gen']) && (int)$_GET['gen'] > 0) {
    $gid = (int)$_GET['gen'];
    $new_inv_id = generate_recurring_invoice($conn, $gid);
    if ($new_inv_id) {
        redirect("invoice_edit.php?id=$new_inv_id", '@Draft invoice created from the recurring invoice - review it and post it.');      // ("Ændringer gemt" passede ikke)
    } else {
        redirect('recurring_invoices.php', '@Could not generate an invoice from this template', 'error');
    }
}

// --- Spring næste kørsel over: før kunne en skabelon kun sættes helt til/fra - en kunde der fx holder ferie én
// måned krævede enten at bogholderen huskede at slå skabelonen fra OG til igen bagefter, eller bare lod den
// generere en kladde man alligevel aldrig bogførte. ---
if (isset($_GET['skip']) && (int)$_GET['skip'] > 0) {
    $sid = (int)$_GET['skip'];
    $cur = DB::fetch_assoc(DB::query($conn, "SELECT * FROM recurring_invoices WHERE recur_id = $sid"));
    if (!$cur) redirect('recurring_invoices.php', '@Not found - it may already have been deleted.', 'error');
    if ($cur && !empty($cur['next_run_date'])) {
        $new_next = recurring_next_date($cur['next_run_date'], $cur['interval_type'], recurring_anchor($cur));
        $claim = DB::prepare_and_execute($conn,
            "UPDATE recurring_invoices SET next_run_date = ? WHERE recur_id = ? AND next_run_date = ?",
            [$new_next, $sid, $cur['next_run_date']]);
        if ($claim && DB::affected_rows($conn, $claim) > 0) {
            log_action($conn, 'SKIP_RECURRING_INVOICE', 'recurring_invoices', $sid,
                ['next_run_date' => $cur['next_run_date']], ['next_run_date' => $new_next]);
            redirect('recurring_invoices.php', '@Next occurrence skipped - the schedule has moved forward by one interval.');
        }
    }
    // (meldte "sprunget over", også uden næste kørselsdato eller når en anden fane allerede havde rykket datoen)
    redirect('recurring_invoices.php', '@Nothing was changed - reload the page and check the next run date.', 'info');
}

htm_Header('@Recurring Invoices', 1200);
showMenu();

$tools = htm_Button(icon: 'fa-plus', labl: '@New Recurring Invoice', type: 'success', link: 'recurring_invoice_edit.php?id=0', attr: 'data-hint="'.lang('@Create a new recurring invoice template').'"', echo: false);
htm_Card_(capt: '@Recurring Invoices', wdth: 1200, tool: $tools);

htm_Note(lang('@Templates for invoices that repeat automatically (e.g. monthly rent or a subscription). A new draft invoice is generated on the scheduled date - it is never posted automatically, you still review and post it yourself like any other invoice.'), 'font-size:0.9em; margin-top:-5px;');

$res = DB::query($conn, "SELECT r.*, c.cust_name FROM recurring_invoices r
                          LEFT JOIN customers c ON r.cust_id = c.cust_id
                          ORDER BY r.is_active DESC, r.next_run_date ASC");

$interval_labels = ['monthly' => '@Monthly', 'quarterly' => '@Quarterly', 'yearly' => '@Yearly'];
$headers = ['@Customer', '@Interval', '@Next Run', '@Last Run', '@Status', '@Actions'];
$data = [];

if ($res) {
    while ($row = DB::fetch_assoc($res)) {
        // (netto og moms afrundes hver for sig, som på den faktura der dannes - summen kunne vise en øre for meget)
        $tot_row = DB::fetch_assoc(DB::query($conn,
            "SELECT COALESCE(SUM(quantity * price_each), 0) AS net, COALESCE(SUM(quantity * price_each * line_vat_rate / 100.0), 0) AS vat
             FROM recurring_invoice_lines WHERE recur_id = " . (int)$row['recur_id']));
        $total = round(round((float)($tot_row['net'] ?? 0), 2) + round((float)($tot_row['vat'] ?? 0), 2), 2);

        $status_html = $row['is_active']
            ? '<span style="color:var(--color-success); font-weight:bold;">' . lang('@Active') . '</span>'
            : '<span style="color:var(--text-muted);">' . lang('@Paused') . '</span>';

        $actions = [
            ['icon' => 'fa-pencil', 'link' => 'recurring_invoice_edit.php?id='.$row['recur_id'], 'hint' => '@Edit', 'type' => 'primary'],
            ['icon' => 'fa-bolt',   'link' => 'recurring_invoices.php?gen='.$row['recur_id'], 'hint' => '@Generate Now', 'type' => 'info'],
        ];
        // NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): kun
        // meningsfuldt for en aktiv skabelon med en kendt næste-dato - en
        // pauset skabelon har jo allerede ingen kørsel at springe over.
        if ($row['is_active'] && !empty($row['next_run_date'])) {
            $actions[] = ['icon' => 'fa-forward-step', 'link' => 'recurring_invoices.php?skip='.$row['recur_id'],
                'hint' => '@Skip next occurrence (e.g. customer on holiday) without generating an invoice', 'type' => 'secondary',
                'confirm' => '@Skip the next scheduled occurrence for this template? The schedule will move forward by one interval without creating an invoice.'];
        }
        $actions[] = ['icon' => $row['is_active'] ? 'fa-pause' : 'fa-play',
             'link' => 'recurring_invoices.php?toggle='.$row['recur_id'],
             'hint' => $row['is_active'] ? '@Pause' : '@Resume', 'type' => 'warning'];

        $data[] = [
            htmlspecialchars($row['cust_name'] ?? '---') . '<br><small style="color:var(--text-muted);">' . fmt_dk($total) . ' ' . htmlspecialchars(setting('currency', 'DKK')) . '/' . lang($interval_labels[$row['interval_type']] ?? $row['interval_type']) . '</small>',
            lang($interval_labels[$row['interval_type']] ?? $row['interval_type']),
            $row['next_run_date'] ? date(CONF_DATE_FORMAT, strtotime($row['next_run_date'])) : '-',
            $row['last_run_date'] ? date(CONF_DATE_FORMAT, strtotime($row['last_run_date'])) : lang('@Never'),
            $status_html,
            // (sletning i samme knapgruppe - som et separat link efter gruppen kom den på en ny linje)
            htm_ActionButtons(array_merge($actions, [['icon' => 'fa-trash', 'link' => 'recurring_invoices.php?del='.$row['recur_id'], 'hint' => '@Delete this recurring invoice template',
                'type' => 'danger', 'confirm' => '@Are you sure you want to delete this recurring invoice template? This cannot be undone.']]), false),
        ];
    }
}

if (empty($data)) {
    echo "<p style='padding:30px; text-align:center; color:var(--text-muted);'>" . lang('@No recurring invoices set up yet.') . "</p>";
} else {
    htm_Table($headers, $data, 'recurTbl', 100, '', true,
        ['width:220px;', 'width:100px;', 'width:110px;', 'width:110px;', 'width:90px;', 'width:175px; white-space:nowrap;']);
}

htm_Card_end();
htm_Footer();
ob_end_flush();
?>
