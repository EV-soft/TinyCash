<?php # /db-setup/migrate_equity_account.php v:1.3.1 d:2026-11-20 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// RETTET: oprettede den faste konto, selvom rollen allerede var dækket af en anden konto (en kontoplan fra
// setup_chart.php eller et skift til standardkontoplanen) - en ekstra, ikke-standard konto i kontoplanen
$acc_id = 3000;
$check = DB::query($conn, "SELECT COUNT(*) FROM accounts WHERE acc_id = $acc_id");
$covered = tc_equity_account($conn);

if ($covered > 0 && $covered !== $acc_id) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@The chart of accounts already has an equity account (%s) - no changes made.'), $covered) . "\n");
} elseif ($check) {
    $row = DB::fetch_row($check);
    if ((int)$row[0] > 0) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Account %s already exists - no changes made.'), $acc_id) . "\n");
        echo (lang("@Check manually in the Chart of Accounts that its acc_type is 'equity' if it was created with another type.") . "\n");
    } else {
        $ok = DB::insert($conn, 'accounts', [
            'acc_id'   => $acc_id,
            'acc_name' => lang('@Equity / retained earnings'),
            'acc_type' => 'equity',
            'vat_code' => null,
            'vat_rate' => 0
        ]);
        if ($ok) {
            echo ('[OK] ' . sprintf(lang("@Account %s 'Equity / Retained earnings' (type: equity) created."), $acc_id) . "\n");
        } else {
            echo ('[' . lang('@ERROR') . '] ' . lang('@Could not create the account:') . ' ') . DB::error($conn) . "\n";
        }
    }
} else {
    echo ('[' . lang('@ERROR') . '] ' . lang('@Could not check the accounts table:') . ' ') . DB::error($conn) . "\n";
}

echo ("\n" . lang('@You can now use this account in year_end_close.php. You can delete the setup/ folder when you are done.') . "\n");
