<?php # /db-setup/migrate_currency_gainloss.php v:1.3.2 d:2026-11-28 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Kursgevinst/-tab: en udenlandsk faktura bogføres til fakturakursen, men betales til dagskursen. Én ny særlig
// posteringskonto (conf_acc_fx), som bankafstemningen bogfører forskellen på - ellers stod en rest på debitor.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// RETTET: oprettede den faste konto, selvom rollen allerede var dækket af en anden konto (en kontoplan fra
// setup_chart.php eller et skift til standardkontoplanen) - en ekstra, ikke-standard konto i kontoplanen
$mcg_covered = tc_role_account($conn, 'conf_acc_fx', 7200);
if ($mcg_covered > 0 && $mcg_covered !== 7200) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Exchange gain/loss is already posted to account %s (Company Settings).'), $mcg_covered) . "\n");
} elseif (tc_account_ok($conn, 7200)) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Account %s already exists.'), '7200') . "\n");
} else {
    if (DB::insert($conn, 'accounts', ['acc_id' => 7200, 'acc_name' => lang('@Exchange rate gains/losses'), 'acc_type' => 'income'])) {
        echo ('[OK] ' . lang("@Account 7200 'Exchange gain/loss, currency' (type: income) created.") . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang("@Done. If needed, set another account under Company Settings -> 'Exchange gain/loss account' if 7200 is already used for something else in your chart of accounts.") . "\n");
echo (lang('@The account is used automatically in bank reconciliation when you mark a foreign-currency invoice as settled despite an exchange difference.') . "\n");
