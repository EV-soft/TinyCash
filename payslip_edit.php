<?php # /payslip_edit.php v:1.3.2 d:2026-11-24 i:evs
# Registrér og bogfør et lønbilag ud fra lønsedlen (model A - TinyCash beregner ikke skat, se inc/payroll.inc.php)
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/accounts.inc.php';
require_once 'inc/payroll.inc.php';

if (!payroll_module_on() || !payroll_ready($conn)) redirect('employee_list.php');      // (modulet slået fra eller ikke migreret: forklaringen står dér)
$fields = ['gross' => '@Gross salary', 'am_contrib' => '@AM contribution', 'a_tax' => '@A-tax', 'atp_emp' => '@ATP, employee share',
           'pension_emp' => '@Pension, employee share', 'atp_er' => '@ATP, employer share', 'pension_er' => '@Pension, employer share',
           'holiday_pay' => '@Holiday pay (employer)'];
$err = '';
$in = [];
$dup_warn = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_payslip'])) {
    $in = ['emp_id' => (int)($_POST['emp_id'] ?? 0), 'period' => tc_period_ym((string)($_POST['period'] ?? '')), 'pay_date' => (string)($_POST['pay_date'] ?? ''),
           'paid_now' => !empty($_POST['paid_now']), 'bank_acc' => (int)($_POST['bank_acc'] ?? 0), 'proj_id' => (int)($_POST['proj_id'] ?? 0),
           'note' => (string)($_POST['note'] ?? '')];
    foreach ($fields as $k => $l) {
        $raw = trim((string)($_POST[$k] ?? ''));
        $num = $raw === '' ? 0.0 : tc_money($raw, 0);
        if ($num === null) { $err = sprintf(lang('@%s: please enter a valid amount.'), lang($l)); break; }
        $in[$k] = (float)$num;
    }
    $nc = trim((string)($_POST['net_control'] ?? ''));
    $in['net_control'] = $nc === '' ? null : tc_money($nc, 0);
    if ($err === '' && $nc !== '' && $in['net_control'] === null) $err = lang('@Net salary on the payslip: please enter a valid amount.');
    // Samme medarbejder og måned to gange er oftest en dobbeltregistrering (fx genindsendt formular) - kræver et ekstra hak
    if ($err === '' && empty($_POST['dup_ok'])) {
        $dup = DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT voucher_no FROM payslips WHERE emp_id = ? AND period = ? AND is_cancelled = 0 ORDER BY pay_id DESC LIMIT 1", [$in['emp_id'], $in['period']]));
        if ($dup) { $err = sprintf(lang('@This employee already has a payslip for %s (voucher no. %d). Tick "Extra payslip" to post another one.'), htmlspecialchars($in['period']), (int)$dup['voucher_no']);  $dup_warn = true; }
    }
    if ($err === '') {
        try {
            $pay_id = payroll_post($conn, $in);
            $vno = (int)(DB::fetch_row(DB::query($conn, "SELECT voucher_no FROM payslips WHERE pay_id = " . (int)$pay_id))[0] ?? 0);
            redirect('payslip_list.php?period=' . urlencode($in['period']), sprintf(lang('@Payslip posted (voucher no. %d).'), $vno));
        } catch (Throwable $e) {
            $err = htmlspecialchars($e->getMessage());
        }
    }
}

// Forudfyldning: en valgt medarbejders seneste lønbilag (samme løn hver måned er det almindelige)
$emp_sel = (int)($_POST['emp_id'] ?? ($_GET['emp'] ?? 0));
if (!$in && $emp_sel > 0) {
    $last = DB::fetch_assoc(DB::query($conn, "SELECT * FROM payslips WHERE emp_id = $emp_sel AND is_cancelled = 0 ORDER BY period DESC, pay_id DESC LIMIT 1"));
    if ($last) foreach (array_keys($fields) as $k) $in[$k] = (float)$last[$k];
}
$emps = [];
$res = DB::query($conn, "SELECT emp_id, emp_no, emp_name FROM employees WHERE is_active = 1" . ($emp_sel ? " OR emp_id = $emp_sel" : '') . " ORDER BY emp_name");
while ($res && ($r = DB::fetch_assoc($res))) $emps[(int)$r['emp_id']] = trim(($r['emp_no'] ? $r['emp_no'] . ' - ' : '') . $r['emp_name']);
$banks = [];
$s = get_settings($conn);
$res = DB::query($conn, "SELECT acc_id, acc_name" . acc_status_col($conn) . " FROM accounts WHERE acc_type = 'bank' AND " . acc_visible_sql($conn, '', [(int)($s['conf_acc_bank'] ?? 0)]) . " ORDER BY " . acc_order_sql($conn) . "acc_id");
while ($res && ($r = DB::fetch_assoc($res))) $banks[(int)$r['acc_id']] = $r['acc_id'] . ' - ' . acc_label($r['acc_name'], $r['acc_status'] ?? null);

htm_Header('@Register Payslip');
showMenu();
htm_Card_(capt: '@Register Payslip', wdth: 900, form: 'payslip_edit.php');
htm_Note(lang('@Enter the figures from the payslip your payroll system made. TinyCash checks that they add up and posts the salary - it does not calculate tax and does not report to e-Income.'), 'font-size:0.9em; margin-top:-5px;');
if ($err) htm_Alert($err, 'error', 860);
if (!$emps) {
    htm_Note(lang('@No employees yet.') . ' <a href="employee_edit.php?id=0">' . lang('@New Employee') . '</a>', '');
} else {
    $prev = date('Y-m', strtotime('first day of last month'));
    echo '<div style="display:flex; flex-wrap:wrap; gap:5px;">';
    htm_Field(icon: 'fa-user', labl: '@Employee', name: 'emp_id', valu: $emp_sel ?: '', type: 'sele', opti: ['' => lang('@Choose...')] + $emps, wdth: '48%',
        extr: 'required onchange="psPickEmp(this.value)"');
    // (periode og dato følger med, når medarbejderen vælges - siden genindlæses for at forudfylde beløbene)
    $g_period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['period'] ?? '')) ? (string)$_GET['period'] : $prev;
    $g_date = tc_is_date((string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : date('Y-m-d');
    htm_Field(icon: 'fa-calendar', labl: '@Pay period', name: 'period', valu: (string)($in['period'] ?? $g_period), type: 'month', extr: 'required', plho: lang('@YYYY-MM'), wdth: '24%');      // (Safari/Firefox på computer kender ikke type=month - et tekstfelt med formatet som vejledning)
    htm_Field(icon: 'fa-calendar-day', labl: '@Posting date', name: 'pay_date', valu: (string)($in['pay_date'] ?? $g_date), type: 'date', extr: 'required', wdth: '24%');
    echo '</div><div style="display:flex; flex-wrap:wrap; gap:5px; margin-top:6px;">';
    foreach ($fields as $k => $l) {
        htm_Field(icon: 'fa-coins', labl: $l, name: $k, valu: isset($in[$k]) && $in[$k] !== 0.0 ? fmt_dk_input((float)$in[$k]) : '', wdth: '24%',
            extr: 'inputmode="decimal" oninput="psRecalc()"' . ($k === 'gross' ? ' required' : ''));
    }
    echo '</div>';
    echo '<div style="margin:10px 5px; padding:10px; background:var(--bg-panel); border-radius:6px;">'
        . lang('@Net salary (gross minus AM contribution, A-tax, ATP and pension):') . ' <strong id="psNet">0,00</strong></div>';
    echo '<div style="display:flex; flex-wrap:wrap; gap:5px;">';
    htm_Field(icon: 'fa-check-double', labl: '@Net salary on the payslip (control)', name: 'net_control', valu: (string)($_POST['net_control'] ?? ''), wdth: '32%',
        hint: '@Optional: type the net salary from the payslip - the payslip is only posted if it matches.', extr: 'inputmode="decimal"');
    htm_Field(icon: 'fa-building-columns', labl: '@Paid from bank account', name: 'bank_acc', valu: (string)($in['bank_acc'] ?? ($s['conf_acc_bank'] ?? '')), type: 'sele', opti: $banks, wdth: '32%');
    echo '<div style="width:32%; display:flex; align-items:center;"><label style="display:inline-flex; gap:6px; align-items:center;"><input type="checkbox" name="paid_now" value="1"'
        . (!$_POST || !empty($_POST['paid_now']) ? ' checked' : '') . '> ' . lang('@The salary is paid out now') . '</label></div>';
    echo '</div>';
    htm_Note(lang('@Not paid out now: the net salary is posted as salaries payable and paid later via the bank reconciliation.'), 'font-size:0.85em;');
    echo '<div style="display:flex; flex-wrap:wrap; gap:5px;">';
    echo '<div style="width:32%;">';
    htm_ProjektCodeField($conn, (int)($in['proj_id'] ?? 0) ?: null);
    echo '</div>';
    htm_Field(icon: 'fa-comment', labl: '@Note', name: 'note', valu: (string)($in['note'] ?? ''), extr: 'maxlength="255"', wdth: '64%');
    echo '</div>';
    if ($dup_warn) echo '<label style="display:inline-flex; gap:6px; align-items:center; margin:10px 5px;"><input type="checkbox" name="dup_ok" value="1"> ' . lang('@Extra payslip (e.g. bonus or correction) - post it anyway') . '</label>';
    echo '<div style="margin-top:12px; display:flex; gap:10px;">';
    htm_Button('fa-check', '@Post Payslip', 'success', '', '', 'type="submit" name="post_payslip" value="1" onclick="' . htm_confirm_js('@Post this payslip? A posted payslip can only be corrected by cancelling it.') . '"');
    htm_Button('fa-arrow-left', '@Back', 'secondary', 'payslip_list.php');
    echo '</div>';
    ?>
    <script>
    function psPickEmp(v) {
        if (!v) return;
        var g = function (n) { var e = document.querySelector('[name="' + n + '"]'); return e ? e.value : ''; };
        location.href = 'payslip_edit.php?emp=' + encodeURIComponent(v) + '&period=' + encodeURIComponent(g('period')) + '&date=' + encodeURIComponent(g('pay_date'));
    }
    function psRecalc() {
        var v = function (n) { var e = document.querySelector('[name="' + n + '"]'); return e ? (tcMoney(e.value) || 0) : 0; };
        var net = v('gross') - v('am_contrib') - v('a_tax') - v('atp_emp') - v('pension_emp');
        document.getElementById('psNet').textContent = net.toLocaleString(window.tcLocale || 'da-DK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }
    document.addEventListener('DOMContentLoaded', psRecalc);
    </script>
    <?php
}
htm_Card_end();
htm_Footer();
