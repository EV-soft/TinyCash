<?php # /payroll_actions.php v:1.3.2 d:2026-11-22 i:evs
# Annullering af et lønbilag (modpostering i dag - se payroll_cancel() i inc/payroll.inc.php)
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/payroll.inc.php';

$action = (string)($_GET['action'] ?? '');
$id = (int)($_GET['id'] ?? 0);
if ($action !== 'cancel' || $id <= 0 || !payroll_module_on() || !payroll_ready($conn)) redirect('employee_list.php');
$period = (string)(DB::fetch_row(DB::query($conn, "SELECT period FROM payslips WHERE pay_id = $id"))[0] ?? '');
try {
    $vno = payroll_cancel($conn, $id);
    redirect('payslip_list.php?period=' . urlencode($period), sprintf(lang('@The payslip was cancelled (reversing entry, voucher no. %d).'), $vno));
} catch (Throwable $e) {
    redirect('payslip_list.php?period=' . urlencode($period), htmlspecialchars($e->getMessage()), 'error');
}
