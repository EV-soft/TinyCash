<?php # /employee_list.php v:1.3.2 d:2026-11-22 i:evs
# Medarbejderkartotek (løn, model A - se inc/payroll.inc.php). CPR vises kun maskeret.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/payroll.inc.php';

htm_Header('@Employees');
showMenu();
$new_btn = htm_Button('fa-plus', '@New Employee', 'success', 'employee_edit.php?id=0', '', 'data-hint="' . htmlspecialchars(lang('@Create a new employee')) . '"', '', false);
htm_Card_(capt: '@Employees', wdth: 1100, tool: payroll_module_on() && payroll_ready($conn) ? $new_btn : '');

if (!payroll_module_on()) {
    htm_Banner(lang('@The payroll module is switched off.') . ' <a href="company_settings.php">' . lang('@Switch it on under Company Settings -> Module Settings.') . '</a>', 'info');
} elseif (!payroll_ready($conn)) {
    htm_Banner(lang('@Payroll needs a database update: System -> Maintenance -> Database migration (Payroll (payslips) and employees).'), 'warning');
} else {
    htm_Note(lang('@The employees you register payslips for. Salary is calculated and reported in your payroll system - TinyCash posts the payslip figures.'), 'font-size:0.9em; margin-top:-5px;');
    $show_all = !empty($_GET['all']);
    $res = DB::query($conn, "SELECT e.*, (SELECT COUNT(*) FROM payslips p WHERE p.emp_id = e.emp_id AND p.is_cancelled = 0) AS n_pay,
            (SELECT MAX(period) FROM payslips p WHERE p.emp_id = e.emp_id AND p.is_cancelled = 0) AS last_period
        FROM employees e" . ($show_all ? '' : ' WHERE e.is_active = 1') . " ORDER BY e.is_active DESC, e.emp_name");
    $rows = [];
    while ($res && ($e = DB::fetch_assoc($res))) {
        $rows[] = [
            htmlspecialchars((string)$e['emp_no']),
            '<a href="employee_edit.php?id=' . (int)$e['emp_id'] . '" style="font-weight:bold;">' . htmlspecialchars($e['emp_name']) . '</a>',
            htmlspecialchars(payroll_cpr_mask($e['emp_cpr'])),
            htmlspecialchars((string)$e['emp_email']),
            !empty($e['emp_start']) ? date(CONF_DATE_FORMAT, strtotime($e['emp_start'])) : '-',
            htm_Badge($e['is_active'] ? '@Active' : '@Inactive', $e['is_active'] ? 'success' : 'secondary', false),
            (int)$e['n_pay'] . ($e['last_period'] ? ' (' . htmlspecialchars($e['last_period']) . ')' : ''),
            htm_ActionButtons([
                ['icon' => 'fa-edit', 'type' => 'secondary', 'link' => 'employee_edit.php?id=' . (int)$e['emp_id'], 'hint' => '@Edit'],
                ['icon' => 'fa-money-check', 'type' => 'primary', 'link' => 'payslip_edit.php?emp=' . (int)$e['emp_id'], 'hint' => '@Register Payslip'],
            ], false),
        ];
    }
    if (!$rows) htm_Note(lang('@No employees yet.'), 'font-style:italic;');
    else htm_Table(['@No.', '@Name', '@CPR', '@Email', '@Start', '@Status', '@Payslips', ''], $rows, 'emp_tbl', 0, '', true);
    echo '<p style="margin-top:10px;"><a href="employee_list.php' . ($show_all ? '' : '?all=1') . '">' . lang($show_all ? '@Show active only' : '@Show inactive too') . '</a></p>';
}
htm_Card_end();
htm_Footer();
