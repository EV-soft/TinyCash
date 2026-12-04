<?php # /employee_edit.php v:1.3.3 d:2026-12-02 i:evs
# Opret/ret en medarbejder. CPR gemmes krypteret (inc/payroll.inc.php) og vises kun maskeret - tomt felt = uændret.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/payroll.inc.php';

if (!payroll_module_on() || !payroll_ready($conn)) redirect('employee_list.php');      // (modulet slået fra eller ikke migreret: forklaringen står dér)
$id  = (int)($_GET['id'] ?? 0);
$emp = $id > 0 ? DB::fetch_assoc(DB::query($conn, "SELECT * FROM employees WHERE emp_id = $id")) : null;
if ($id > 0 && !$emp) redirect('employee_list.php', '@Not found - it may already have been deleted.', 'error');
$err = '';

// Slet en medarbejder uden lønbilag (fx oprettet ved en fejl): ellers lå personens CPR-nummer der for altid (GDPR).
// Med lønbilag er medarbejderen en del af regnskabet og kan kun gøres inaktiv.
$emp_has_pay = $id > 0 && (bool)DB::fetch_row(DB::query($conn, "SELECT 1 FROM payslips WHERE emp_id = $id LIMIT 1"));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_employee']) && $id > 0) {
    if ($emp_has_pay) redirect('employee_edit.php?id=' . $id, '@The employee has payslips and cannot be deleted - set the employee inactive instead.', 'error');
    $del = DB::query($conn, "DELETE FROM employees WHERE emp_id = $id AND NOT EXISTS (SELECT 1 FROM payslips WHERE emp_id = $id)");
    if ($del && DB::affected_rows($conn, $del) > 0) {
        log_action($conn, 'DELETE_EMPLOYEE', 'employees', $id, ['emp_no' => $emp['emp_no'] ?? '', 'emp_name' => $emp['emp_name'] ?? ''], null);      // (CPR aldrig i revisionssporet)
        redirect('employee_list.php', '@Employee deleted.');
    }
    redirect('employee_edit.php?id=' . $id, '@The employee has payslips and cannot be deleted - set the employee inactive instead.', 'error');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_employee'])) {
    $f = fn($k) => trim((string)($_POST[$k] ?? ''));
    $row = ['emp_no' => $f('emp_no'), 'emp_name' => $f('emp_name'), 'emp_email' => $f('emp_email'), 'emp_phone' => $f('emp_phone'),
            'emp_address' => $f('emp_address'), 'emp_reg_no' => preg_replace('/\D/', '', $f('emp_reg_no')), 'emp_account_no' => preg_replace('/\D/', '', $f('emp_account_no')),
            'emp_start' => $f('emp_start') ?: null, 'emp_end' => $f('emp_end') ?: null, 'emp_note' => $f('emp_note'),
            'is_active' => !empty($_POST['is_active']) ? 1 : 0];
    $cpr = preg_replace('/\D/', '', $f('emp_cpr'));
    if ($row['emp_name'] === '') {
        $err = lang('@Enter the name.');
    // (et erstatningspersonnummer - for den der ikke har et CPR-nummer - har dagen + 60: 61-91)
    } elseif ($cpr !== '' && (strlen($cpr) !== 10 || !checkdate((int)substr($cpr, 2, 2), (int)substr($cpr, 0, 2) % 60 ?: 60, 2000 + (int)substr($cpr, 4, 2)))) {
        $err = lang('@The CPR number must be 10 digits (DDMMYY-XXXX).');
    } elseif (($row['emp_start'] && !tc_is_date($row['emp_start'])) || ($row['emp_end'] && !tc_is_date($row['emp_end']))) {
        $err = lang('@Please enter a valid date.');
    // (medarbejdernummeret er nøglen over for lønsystemet - to med samme nummer blandede lønsedlerne sammen)
    } elseif ($row['emp_no'] !== '' && DB::fetch_row(DB::prepare_and_execute($conn, "SELECT 1 FROM employees WHERE emp_no = ? AND emp_id <> ?", [$row['emp_no'], $id]))) {
        $err = sprintf(lang('@Employee number %s is already used.'), htmlspecialchars($row['emp_no']));
    } elseif ($row['emp_start'] && $row['emp_end'] && $row['emp_end'] < $row['emp_start']) {
        $err = lang('@The end date is before the start date.');
    } elseif ($row['emp_email'] !== '' && !filter_var($row['emp_email'], FILTER_VALIDATE_EMAIL)) {
        $err = lang('@Please enter a valid email address.');
    } else {
        try {
            if ($cpr !== '') $row['emp_cpr'] = payroll_cpr_encrypt($cpr);
            elseif (!empty($_POST['clear_cpr'])) $row['emp_cpr'] = null;
        } catch (Throwable $e) {
            $err = htmlspecialchars($e->getMessage());      // (manglende nøgle: en besked i stedet for en hvid side)
        }
    }
    if ($err === '' && $row['emp_name'] !== '') {
        // (MySQL afviser en for lang tekst - før stod der "gemt", selvom intet var gemt)
        if ($id > 0) {
            if (DB::update($conn, 'employees', $row, 'emp_id', $id) === false) redirect('employee_edit.php?id=' . $id, lang('@Could not save:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
            log_action($conn, 'UPDATE_EMPLOYEE', 'employees', $id, null, array_diff_key($row, ['emp_cpr' => 1]) + ['cpr_changed' => isset($row['emp_cpr'])]);
        } else {
            $row['created_at'] = date('Y-m-d H:i:s');
            if (!DB::insert($conn, 'employees', $row)) redirect('employee_edit.php?id=0', lang('@Could not save:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
            $id = (int)DB::insert_id($conn);
            log_action($conn, 'CREATE_EMPLOYEE', 'employees', $id, null, array_diff_key($row, ['emp_cpr' => 1]));      // (CPR aldrig i revisionssporet)
        }
        redirect('employee_list.php', '@Employee saved.');
    }
    $emp = array_merge((array)$emp, $row);
}

htm_Header($id > 0 ? '@Edit Employee' : '@New Employee');
showMenu();
htm_Card_(capt: $id > 0 ? '@Edit Employee' : '@New Employee', wdth: 800, form: 'employee_edit.php?id=' . $id);
if ($err) htm_Alert($err, 'error', 760);
$v = fn($k) => (string)($emp[$k] ?? '');
echo '<div style="display:flex; flex-wrap:wrap; gap:5px;">';
htm_Field(icon: 'fa-hashtag', labl: '@Employee No.', name: 'emp_no', valu: $v('emp_no'), extr: 'maxlength="20"', wdth: '20%');
htm_Field(icon: 'fa-user', labl: '@Name', name: 'emp_name', valu: $v('emp_name'), extr: 'required maxlength="150"', wdth: '50%');
$cpr_mask = $emp ? payroll_cpr_mask($emp['emp_cpr'] ?? null) : '';
htm_Field(icon: 'fa-id-card', labl: '@CPR No.', name: 'emp_cpr', valu: '', extr: 'autocomplete="off" maxlength="11"', wdth: '28%',
    hint: '@Stored encrypted and only shown masked. Leave empty to keep the current number.', plho: $cpr_mask !== '' ? $cpr_mask : 'DDMMÅÅ-XXXX');
htm_Field(icon: 'fa-envelope', labl: '@Email', name: 'emp_email', valu: $v('emp_email'), type: 'email', extr: 'maxlength="150"', wdth: '49%');
htm_Field(icon: 'fa-phone', labl: '@Phone', name: 'emp_phone', valu: $v('emp_phone'), extr: 'maxlength="50"', wdth: '49%');
htm_Field(icon: 'fa-location-dot', labl: '@Address', name: 'emp_address', valu: $v('emp_address'), extr: 'maxlength="255"', wdth: '99%');
htm_Field(icon: 'fa-building-columns', labl: '@Reg. No.', name: 'emp_reg_no', valu: $v('emp_reg_no'), extr: 'maxlength="4"', wdth: '24%', plho: tc_bank_example('reg'));
htm_Field(icon: 'fa-building-columns', labl: '@Account No.', name: 'emp_account_no', valu: $v('emp_account_no'), extr: 'maxlength="14"', wdth: '24%', plho: tc_bank_example('account'));
htm_Field(icon: 'fa-calendar', labl: '@Start', name: 'emp_start', valu: substr($v('emp_start'), 0, 10), type: 'date', wdth: '24%');
htm_Field(icon: 'fa-calendar', labl: '@End', name: 'emp_end', valu: substr($v('emp_end'), 0, 10), type: 'date', wdth: '24%');
htm_Field(icon: 'fa-comment', labl: '@Note', name: 'emp_note', valu: $v('emp_note'), type: 'textarea', wdth: '99%');
echo '</div>';
echo '<label style="display:inline-flex; gap:6px; align-items:center; margin:10px 5px;"><input type="checkbox" name="is_active" value="1"'
    . (!$emp || !empty($emp['is_active']) ? ' checked' : '') . '> ' . lang('@Active') . '</label>';
if ($cpr_mask !== '') echo '<label style="display:inline-flex; gap:6px; align-items:center; margin:10px 15px;"><input type="checkbox" name="clear_cpr" value="1"> ' . lang('@Remove the CPR number') . '</label>';
echo '<div style="margin-top:10px; display:flex; gap:10px;">';
htm_Button('fa-save', '@Save', 'success', '', '', 'type="submit" name="save_employee" value="1"');
htm_Button('fa-arrow-left', '@Back', 'secondary', 'employee_list.php');
if ($id > 0 && !$emp_has_pay) htm_Button('fa-trash', '@Delete', 'danger', '', '', 'type="submit" name="delete_employee" value="1" formnovalidate onclick="' . htm_confirm_js('@Delete this employee? Only possible because no payslips are posted.') . '"');
echo '</div>';
htm_Card_end();
htm_Footer();
