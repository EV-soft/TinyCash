<?php # /accrual_actions.php v:1.3.2 d:2026-11-25 i:evs
# Periodiseringer: bogfør de forfaldne måneder, eller stop en periodisering (inc/accrual.inc.php)
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/accrual.inc.php';

$action = (string)($_GET['action'] ?? '');
if (!accrual_ready($conn)) redirect('accruals.php');
try {
    if ($action === 'post_due') {
        $r = accrual_post_due($conn);
        if ($r['months'] === 0 && $r['locked'] === 0) redirect('accruals.php', '@No months are due for posting.', 'info');
        $msg = sprintf(lang('@%d month(s) posted (%s).'), $r['months'], fmt_dk($r['amount']));
        if ($r['late'] > 0) $msg .= ' ' . sprintf(lang('@%d month(s) were in a locked accounting period and are posted today instead.'), $r['late']);
        if ($r['locked'] > 0) redirect('accruals.php', $msg . ' ' . lang('@Some months are in a locked accounting period and were not posted.'), 'warning');
        redirect('accruals.php', $msg);
    }
    if ($action === 'cancel') {
        $rest = accrual_cancel($conn, (int)($_GET['id'] ?? 0));
        redirect('accruals.php', sprintf(lang('@The accrual is stopped - the rest (%s) is posted to the account today.'), fmt_dk($rest)));
    }
} catch (Throwable $e) {
    redirect('accruals.php', htmlspecialchars($e->getMessage()), 'error');
}
redirect('accruals.php');
