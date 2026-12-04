<?php # /accruals.php v:1.3.2 d:2026-11-25 i:evs
# Periodiseringer: fordel en bogført omkostning eller indtægt over de måneder, den dækker (inc/accrual.inc.php).
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/accounts.inc.php';
require_once 'inc/accrual.inc.php';

$err = '';
$in  = ['descr' => '', 'amount' => '', 'target_acc' => '', 'balance_acc' => '', 'src_date' => date('Y-m-d'), 'start_ym' => date('Y-m'), 'months' => '12', 'proj_id' => ''];
if (accrual_ready($conn) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_accrual'])) {
    foreach ($in as $k => $v) $in[$k] = trim((string)($_POST[$k] ?? $v));
    $amount = tc_money($in['amount'], 0.01);
    if ($amount === null) {
        $err = lang('@Enter an amount greater than 0.');
    } else {
        try {
            $id = accrual_create($conn, ['descr' => $in['descr'], 'amount' => $amount, 'target_acc' => (int)$in['target_acc'], 'balance_acc' => (int)$in['balance_acc'],
                                         'src_date' => $in['src_date'], 'start_ym' => tc_period_ym($in['start_ym']), 'months' => (int)$in['months'], 'proj_id' => (int)$in['proj_id']]);
            $vno = (int)(DB::fetch_row(DB::query($conn, "SELECT voucher_no FROM accruals WHERE accr_id = $id"))[0] ?? 0);
            redirect('accruals.php', sprintf(lang('@The accrual is created (voucher no. %d) - the months are posted with the button "Post due months".'), $vno));
        } catch (Throwable $e) {
            $err = htmlspecialchars($e->getMessage());
        }
    }
}

htm_Header('@Accruals', 1200);
showMenu();

if (!accrual_ready($conn)) {
    htm_Card_(capt: '@Accruals', wdth: 1200);
    htm_Banner('<i class="fa fa-triangle-exclamation"></i> ' . lang('@The accruals database structure has not been set up yet. Run the migration under System -> Maintenance -> Database migration.'), 'warning');
    htm_Card_end();
    htm_Footer();
    exit;
}

$cur = htmlspecialchars((string)setting('currency', 'DKK'));
$rows = [];
$res = DB::query($conn, "SELECT a.*, ac.acc_name FROM accruals a LEFT JOIN accounts ac ON ac.acc_id = a.target_acc ORDER BY a.is_cancelled ASC, a.accr_id DESC");
while ($res && ($r = DB::fetch_assoc($res))) $rows[] = $r;
$due_months = 0;  $due_amount = 0.0;
foreach ($rows as $r) {
    $n = accrual_due_months($r);
    for ($i = 0; $i < $n; $i++) $due_amount += accrual_part($r, (int)$r['posted_months'] + $i);
    $due_months += $n;
}

$new_btn = htm_Button('fa-plus', '@New accrual', 'success', '#accrual_form', '', 'data-hint="' . lang('@Spread a posted expense or income over the months it covers') . '"', '', false);
htm_Card_(capt: '@Accruals', wdth: 1200, tool: $new_btn);
htm_Note(lang('@An amount that covers several months (e.g. a year of insurance paid in advance) is moved to a balance account and posted back month by month - so each month carries its own part. The purchase or sale itself is posted as usual first.'));
if ($due_months > 0) {
    echo '<div style="display:flex; gap:15px; align-items:center; flex-wrap:wrap; margin:10px 0; padding:12px 15px; border-radius:6px; background:var(--bg-panel); border-left:4px solid var(--color-warning);">';
    echo '<span>' . sprintf(lang('@%d month(s) are due for posting (%s %s).'), $due_months, fmt_dk($due_amount), $cur) . '</span>';
    htm_Button(icon: 'fa-calendar-check', labl: '@Post due months', type: 'warning', link: 'accrual_actions.php?action=post_due',
        attr: 'data-hint="' . lang('@Post the share of each month whose last day has passed - one entry per month, dated the last day of the month') . '"');
    echo '</div>';
}

$data = [];
foreach ($rows as $r) {
    $months_lbl = tc_month_name((int)substr($r['start_ym'], 5, 2), true) . ' ' . substr($r['start_ym'], 0, 4) . ' - '
        . tc_month_name((int)date('n', strtotime(accrual_month_end($r['start_ym'], (int)$r['months'] - 1))), true) . ' ' . date('Y', strtotime(accrual_month_end($r['start_ym'], (int)$r['months'] - 1)));
    $rest = round((float)$r['amount'] - (float)$r['posted_amount'], 2);
    if (!empty($r['is_cancelled']))                     $st = '<span style="color:var(--text-muted);"><i class="fa-solid fa-ban"></i> ' . lang('@Stopped') . '</span>';
    elseif ((int)$r['posted_months'] >= (int)$r['months']) $st = '<span style="color:var(--color-secondary);">' . lang('@Done') . '</span>';
    else                                                 $st = '<span style="color:var(--color-success);">' . lang('@Active') . '</span>';
    $acts = [];
    if (empty($r['is_cancelled']) && (int)$r['posted_months'] < (int)$r['months'])
        $acts[] = ['icon' => 'fa-stop', 'link' => 'accrual_actions.php?action=cancel&id=' . (int)$r['accr_id'], 'hint' => '@Stop the accrual - the rest is posted to the account today', 'type' => 'danger',
                   'confirm' => sprintf(lang('@Stop the accrual? The rest (%s) is posted to the account today.'), fmt_dk($rest))];
    $data[] = [
        '<strong>' . htmlspecialchars($r['descr']) . '</strong><div style="font-size:0.8em; color:var(--text-muted);">' . lang('@Voucher') . ' ' . (int)$r['voucher_no'] . ' · ' . date(CONF_DATE_FORMAT, strtotime($r['src_date'])) . '</div>',
        (int)$r['target_acc'] . ' ' . htmlspecialchars((string)($r['acc_name'] ?? '')) . ((int)$r['sign'] < 0 ? ' <small>(' . lang('@income') . ')</small>' : ''),
        htmlspecialchars($months_lbl),
        fmt_dk((float)$r['amount']) . ' ' . $cur,
        (int)$r['posted_months'] . '/' . (int)$r['months'] . ' · ' . fmt_dk((float)$r['posted_amount']),
        fmt_dk(empty($r['is_cancelled']) ? $rest : 0) . ' ' . $cur,
        $st,
        $acts ? htm_ActionButtons($acts, false) : '',
    ];
}
if (!$data) echo "<p style='padding:20px; text-align:center; color:var(--text-muted);'>" . lang('@No accruals yet.') . '</p>';
else htm_Table(['@Description', '@Account', '@Months', '@Amount', '@Posted', '@Rest', '@Status', '@Actions'], $data, 'accrTbl', 50, '', true,
    ['', 'width:200px;', 'width:160px;', 'width:120px; text-align:right;', 'width:130px;', 'width:120px; text-align:right;', 'width:90px;', 'width:70px;'], '500px', 'periodiseringer.csv');
htm_Card_end();

// --- Ny periodisering ---
$opt = function (string $types, string $sel) use ($conn) {
    $o = ['' => '-- ' . lang('@Select Account') . ' --'];
    $r = DB::query($conn, "SELECT acc_id, acc_name, acc_type" . acc_status_col($conn) . " FROM accounts WHERE acc_type IN ($types) AND " . acc_visible_sql($conn, '', $sel !== '' ? [(int)$sel] : []) . " ORDER BY " . acc_order_sql($conn) . "acc_id");
    while ($r && ($a = DB::fetch_assoc($r))) $o[$a['acc_id']] = $a['acc_id'] . ' - ' . acc_label($a['acc_name'], $a['acc_status'] ?? null);
    return $o;
};
$bal_opts = ['' => sprintf(lang('@Standard (%d for expenses, %d for income)'), accrual_acc($conn, 'conf_acc_prepaid'), accrual_acc($conn, 'conf_acc_deferred'))] + array_diff_key(array_slice($opt("'asset','liability'", $in['balance_acc']), 1, null, true), accrual_blocked_accs($conn));      // (ikke debitorer, kreditorer, lager ...)
echo '<div id="accrual_form"></div>';
htm_Card_(capt: '🆕 ' . lang('@New accrual'), wdth: 1200, form: 'accruals.php');
if ($err !== '') htm_Alert($err, 'error');
htm_Field(icon: 'fa-pen', labl: '@Description', name: 'descr', valu: $in['descr'], extr: 'required maxlength="255"', wdth: '100%', plho: lang('@E.g. Insurance 2027'));
htm_Field(icon: 'fa-book', labl: '@Expense or income account', name: 'target_acc', valu: $in['target_acc'], type: 'sele', opti: $opt("'expense','income'", $in['target_acc']), wdth: '48%',
    hint: '@The account the amount was posted on - its share is moved back to it month by month');
htm_Field(icon: 'fa-coins', labl: '@Amount (excl. VAT)', name: 'amount', valu: $in['amount'], extr: 'required', wdth: '24%', hint: '@The amount on the account - without VAT (the VAT is deducted when the voucher is posted)');
htm_Field(icon: 'fa-calendar', labl: '@Voucher date', name: 'src_date', valu: $in['src_date'], type: 'date', wdth: '24%', hint: '@The date of the purchase or sale - the amount is moved to the balance account on this date');
htm_Field(icon: 'fa-calendar-day', labl: '@First month', name: 'start_ym', valu: $in['start_ym'], type: 'month', plho: lang('@YYYY-MM'), wdth: '24%');
htm_Field(icon: 'fa-hashtag', labl: '@Number of months', name: 'months', valu: $in['months'], type: 'number', extr: 'min="2" max="120" step="1" required', wdth: '24%');
htm_Field(icon: 'fa-building-columns', labl: '@Balance account', name: 'balance_acc', valu: $in['balance_acc'], type: 'sele', opti: $bal_opts, wdth: '48%',
    hint: '@Where the not yet used part stands meanwhile - prepaid expenses (asset) or deferred income (liability)');
if (setting('module_projects', '0') == '1') {
    $po = ['' => '-- ' . lang('@No project') . ' --'];
    $pr = DB::query($conn, "SELECT proj_id, proj_no FROM projects WHERE is_active = 1 ORDER BY proj_no");
    while ($pr && ($p = DB::fetch_assoc($pr))) $po[$p['proj_id']] = $p['proj_no'];
    htm_Field(icon: 'fa-diagram-project', labl: '@Project', name: 'proj_id', valu: $in['proj_id'], type: 'sele', opti: $po, wdth: '48%');
}
echo '<div style="margin-top:15px;">';
htm_Button(icon: 'fa-save', labl: '@Create accrual', type: 'success', attr: 'name="save_accrual" value="1" data-hint="' . lang('@Post the move to the balance account now - the months follow') . '"');
echo '</div>';
htm_Card_end();
htm_Footer();
