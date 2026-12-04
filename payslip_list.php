<?php # /payslip_list.php v:1.3.2 d:2026-11-24 i:evs
# Lønbilag pr. måned + hvad der skal afregnes (A-skat og AM-bidrag, ATP, pension, feriepenge, nettoløn) og lønkontiene
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/accounts.inc.php';
require_once 'inc/payroll.inc.php';

if (!payroll_module_on() || !payroll_ready($conn)) redirect('employee_list.php');      // (modulet slået fra eller ikke migreret: forklaringen står dér)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_pay_accounts'])) {
    if (payroll_save_accounts($conn, (array)($_POST['acc'] ?? [])) > 0) redirect('payslip_list.php', '@Some accounts were not saved - an expense role needs an expense account and a payable role a liability account.', 'warning');
    redirect('payslip_list.php', '@Payroll accounts saved.');
}

$period = tc_period_ym((string)($_GET['period'] ?? ''));      // ("10-2026" fra et tekstfelt)
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
    $period = (string)(DB::fetch_row(DB::query($conn, "SELECT MAX(period) FROM payslips"))[0] ?? '') ?: date('Y-m');
}
$cur = htmlspecialchars((string)setting('currency', 'DKK'));

htm_Header('@Payslips');
showMenu();
$new_btn = htm_Button('fa-plus', '@Register Payslip', 'success', 'payslip_edit.php', '', '', '', false);
htm_Card_(capt: '@Payslips', wdth: 1200, tool: $new_btn);
echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:10px;">';
htm_Field(icon: 'fa-calendar', labl: '@Pay period', name: 'period', valu: $period, type: 'month', plho: lang('@YYYY-MM'), wdth: '200px');
htm_Button('fa-filter', '@Show', 'primary', '', '', 'type="submit"');
echo '</form>';

$res = DB::prepare_and_execute($conn, "SELECT p.*, e.emp_name, e.emp_no FROM payslips p JOIN employees e ON e.emp_id = p.emp_id WHERE p.period = ? ORDER BY e.emp_name, p.pay_id", [$period]);
$rows = [];
while ($res && ($p = DB::fetch_assoc($res))) {
    $c = !empty($p['is_cancelled']);
    $m = fn($v) => ($c ? '<s>' : '') . fmt_dk((float)$v) . ($c ? '</s>' : '');
    $rows[] = [
        htmlspecialchars(trim(($p['emp_no'] ? $p['emp_no'] . ' - ' : '') . $p['emp_name'])),
        (int)$p['voucher_no'],
        $m($p['gross']), $m($p['a_tax']), $m($p['am_contrib']), $m((float)$p['atp_emp'] + (float)$p['atp_er']),
        $m((float)$p['pension_emp'] + (float)$p['pension_er']), $m($p['holiday_pay']), '<strong>' . $m($p['net_pay']) . '</strong>',
        $c ? htm_Badge('@Cancelled', 'secondary', false) : htm_Badge($p['paid_now'] ? '@Paid' : '@Payable', $p['paid_now'] ? 'success' : 'warning', false),
        $c ? '' : htm_ActionButtons([['icon' => 'fa-rotate-left', 'type' => 'danger', 'link' => 'payroll_actions.php?action=cancel&id=' . (int)$p['pay_id'], 'hint' => '@Cancel (reversing entry)',
            'confirm' => '@Cancel this payslip? A reversing entry dated today is posted.']], false),
    ];
}
if (!$rows) htm_Note(sprintf(lang('@No payslips for %s.'), htmlspecialchars($period)), 'font-style:italic;');
else htm_Table(['@Employee', '@Voucher', '@Gross', '@A-tax', '@AM contr.', '@ATP', '@Pension', '@Holiday pay', '@Net', '@Status', ''], $rows, 'pay_tbl', 0, '', true);

// Afregning for måneden
$t = payroll_month_totals($conn, $period);
// Skyldig nettoløn = saldoen på kontoen nu (en udbetaling via bankafstemningen nedskriver den) - lønbilagenes "ikke udbetalt
// ved bogføringen" blev aldrig mindre og viste løn som skyldig, længe efter den var betalt
$net_owed = -(float)(DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(amount), 0) FROM ledger WHERE acc_id = " . payroll_acc($conn, 'conf_acc_pay_net')))[0] ?? 0);
if (($t['n'] ?? 0) > 0) {
    echo '<h4 style="margin:20px 0 8px;">' . sprintf(lang('@To pay for %s'), htmlspecialchars($period)) . '</h4>';
    echo '<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px;">';
    foreach ([['@A-tax and AM contribution (tax account)', $t['atax'] + $t['am']], ['@ATP', $t['atp']], ['@Pension', $t['pension']],
              ['@Holiday pay', $t['holiday']], ['@Salaries payable now (all months)', $net_owed]] as [$l, $v]) {
        echo '<div style="background:var(--bg-panel); padding:12px; border-radius:6px; text-align:center;"><div style="font-size:0.8em; color:var(--text-muted);">' . lang($l)
            . '</div><div style="font-size:1.2em; font-weight:bold;">' . fmt_dk($v) . ' ' . $cur . '</div></div>';
    }
    echo '</div>';
    htm_Note(lang('@Pay the amounts as usual and match them in the bank reconciliation against the payable accounts. Report the salary to e-Income in your payroll system.'), 'font-size:0.85em; margin-top:8px;');
}
htm_Card_end();

// Lønkontiene
htm_Card_(capt: '@Payroll Accounts', wdth: 1200, form: 'payslip_list.php', fold: true);
htm_Note(lang('@The default accounts are from the standard chart of accounts. Choose others if your chart of accounts uses other numbers.'), 'font-size:0.9em;');
$accs = ['expense' => [], 'liability' => []];      // (hver rolle vælger kun blandt konti af sin egen type)
$res = DB::query($conn, "SELECT acc_id, acc_name, acc_type" . acc_status_col($conn) . " FROM accounts WHERE acc_type IN ('expense', 'liability') ORDER BY acc_id");
while ($res && ($r = DB::fetch_assoc($res))) $accs[$r['acc_type']][(int)$r['acc_id']] = $r['acc_id'] . ' - ' . acc_label($r['acc_name'], $r['acc_status'] ?? null);
echo '<div style="display:flex; flex-wrap:wrap; gap:5px;">';
foreach (PAYROLL_ACCOUNTS as $key => [$def, $type, $name]) {
    htm_Field(icon: $type === 'expense' ? 'fa-arrow-down' : 'fa-arrow-up', labl: $name, name: "acc[$key]", valu: (string)payroll_acc($conn, $key), type: 'sele', opti: $accs[$type], wdth: '32%');
}
echo '</div><div style="margin-top:10px;">';
htm_Button('fa-save', '@Save', 'success', '', '', 'type="submit" name="save_pay_accounts" value="1"');
echo '</div>';
htm_Card_end();
htm_Footer();
