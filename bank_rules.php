<?php # /bank_rules.php v:1.3.4 d:2026-11-30 i:evs
# NY FUNKTION (bruger-anmodet, "kan bogholderen ønske sig mere", runde 33):
# administration af de gemte "hvis beskrivelse indeholder X -> konto Y"-
# regler (bank_match_rules), som reconcile_list.php slår op og foreslår
# automatisk ved bankafstemning. Regler kan også oprettes direkte derfra
# ("Husk denne regel"-afkrydsningsfelt) - denne side er til overblik/oprydning.
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';

$has_rules_table = db_has_table($conn, 'bank_match_rules');

// --- HANDLINGER (skal køre FØR htm_Header() - header("Location: ...") kan
// ikke sendes efter der allerede er skrevet HTML-output). ---
if ($has_rules_table && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!csrf_verify()) {
        redirect('bank_rules.php', '@Security check failed (CSRF). Please reload the page and try again.', 'error');
    }
    if ($_POST['action'] === 'add') {
        $pattern = trim($_POST['pattern'] ?? '');
        $acc_id  = (int)($_POST['acc_id'] ?? 0);
        // (et mønster på 1-2 tegn - fx "a" - findes i næsten hver banktekst og foreslog sin konto på alle linjer)
        if (mb_strlen($pattern) < 3) redirect('bank_rules.php', '@The pattern must be at least 3 characters - a shorter one matches almost every bank line.', 'error');
        if ($pattern !== '' && $acc_id > 0 && tc_account_ok($conn, $acc_id)) {      // (en konto der ikke findes, gav et forslag der ikke kunne bogføres)
            // (matchningen ser bort fra store/små bogstaver - det skal dublettjekket også: "Netto" og "NETTO" er samme regel)
            $dup = bank_rule_exists($conn, $pattern);      // (SQL's LOWER() kender kun a-z: "ØRSTED" og "Ørsted" blev to regler)
            if ($dup) redirect('bank_rules.php', '@A rule with this pattern already exists - delete it first if it should suggest another account.', 'info');
            if (!$dup) {
                $rule_ok = DB::insert($conn, 'bank_match_rules', [
                    'pattern'    => $pattern,
                    'acc_id'     => $acc_id,
                    'created_by' => (int)($_SESSION['user_id'] ?? 0),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                // (MySQL afviser et mønster over 255 tegn - før stod der "tilføjet" og et revisionsspor for række 0)
                if (!$rule_ok) redirect('bank_rules.php', lang('@Could not save:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
                // (en regel styrer, hvilken konto bankafstemningen foreslår - den hører med i revisionssporet)
                log_action($conn, 'CREATE_BANK_RULE', 'bank_match_rules', (int)DB::insert_id($conn), null, ['pattern' => $pattern, 'acc_id' => $acc_id]);
            }
            redirect('bank_rules.php', '@Rule added.');
        }
        redirect('bank_rules.php', '@Please fill in both a pattern and an account.', 'error');
    }
    if ($_POST['action'] === 'delete') {
        $rule_id = (int)($_POST['rule_id'] ?? 0);
        $old_rule = $rule_id > 0 ? DB::fetch_assoc(DB::query($conn, "SELECT pattern, acc_id FROM bank_match_rules WHERE rule_id = $rule_id")) : null;
        // (meldte "slettet" også om en regel der ikke fandtes, eller når DELETE fejlede)
        if (!$old_rule) redirect('bank_rules.php', '@Not found - it may already have been deleted.', 'error');
        if (!DB::query($conn, "DELETE FROM bank_match_rules WHERE rule_id = $rule_id")) redirect('bank_rules.php', lang('@Error saving to database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
        log_action($conn, 'DELETE_BANK_RULE', 'bank_match_rules', $rule_id, $old_rule, null);
        redirect('bank_rules.php', '@Rule deleted.');
    }
}

htm_Header('@Bank Matching Rules');
showMenu();

if (!$has_rules_table) {
    htm_Card_(capt: '@Bank Matching Rules', wdth: 700);
    htm_Alert(lang('@The bank matching rules database structure has not been set up yet. Run the migration under System -> Maintenance -> Database migration.'), 'warning');
    htm_Card_end();
    htm_Footer();
    exit;
}


htm_Card_(capt: '@Bank Matching Rules', wdth: 900);

htm_Note(lang('@When a bank line\'s description contains the pattern below, the account is suggested automatically during reconciliation. The bookkeeper can still change it before confirming.'), 'font-size:13px; margin-top:0;');

$acc_options = ['' => '-- ' . lang('@Select Account') . ' --'];
require_once __DIR__ . '/inc/accounts.inc.php';     // valglisten: slukkede konti udeladt, dæmpede nederst
$res_acc = DB::query($conn, "SELECT acc_id, acc_name" . acc_status_col($conn) . " FROM accounts WHERE " . acc_visible_sql($conn) . " ORDER BY " . acc_order_sql($conn) . "acc_id");
while ($row = DB::fetch_assoc($res_acc)) { $acc_options[$row['acc_id']] = $row['acc_id'] . ' - ' . acc_label($row['acc_name'], $row['acc_status'] ?? null); }

echo '<form method="post" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:20px; flex-wrap:wrap;">';
csrf_field();
echo '<input type="hidden" name="action" value="add">';
htm_Field(icon: 'fa-magnet', labl: '@Pattern (part of the description)', name: 'pattern', extr: 'required minlength="3"', wdth: '280px');
htm_Field(icon: 'fa-book', labl: '@Account', name: 'acc_id', type: 'sele', opti: $acc_options, wdth: '280px');
echo '<button type="submit" class="btn-success" style="padding:8px 16px;">' . lang('@Add Rule') . '</button>';
echo '</form>';

$res_rules = DB::query($conn, "SELECT r.*, a.acc_name FROM bank_match_rules r LEFT JOIN accounts a ON r.acc_id = a.acc_id ORDER BY r.rule_id DESC");
$headers = ['@Pattern', '@Account', '@Created', '@Actions'];
$rows = [];
if ($res_rules) {
    while ($r = DB::fetch_assoc($res_rules)) {
        $del_form = '<form method="post" style="display:inline;" onsubmit="' . htm_confirm_js('@Are you sure?') . '">'
            . csrf_field(false) . '<input type="hidden" name="action" value="delete">'
            . '<input type="hidden" name="rule_id" value="' . (int)$r['rule_id'] . '">'
            . '<button type="submit" style="background:transparent; border:none; color:var(--color-danger); cursor:pointer; font-size:16px;" data-hint="' . htmlspecialchars(lang('@Delete this rule')) . '"><i class="fa fa-trash"></i></button></form>';
        $rows[] = [
            htmlspecialchars($r['pattern']),
            htmlspecialchars($r['acc_id'] . ' - ' . ($r['acc_name'] ?: '?')),
            !empty($r['created_at']) ? date(CONF_DATE_FORMAT, strtotime($r['created_at'])) : '-',
            $del_form,
        ];
    }
}
if (empty($rows)) {
    htm_Note(lang('@No rules saved yet.'));
} else {
    htm_Table($headers, $rows, 'bank_rules_tbl');
}

htm_Card_end();
htm_Footer();
