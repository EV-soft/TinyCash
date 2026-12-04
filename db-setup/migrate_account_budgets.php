<?php # /db-setup/migrate_account_budgets.php v:1.3.2 d:2026-11-20 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// NY FUNKTION: Simpelt budget vs. faktisk (bruger-anmodet, "kan bogholderen
// ønske sig mere"). Der findes slet ingen budgetfunktion i systemet -
// report_income.php viser kun faktiske tal, uden sammenligning til noget
// planlagt. Bevidst afgrænset til ÉT årligt beløb pr. konto (ikke månedlig
// granularitet) - se budget_edit.php for selve redigeringen og
// report_income.php for sammenligningen.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

$has_table = false;
if (DB::is_sqlite()) {
    $res = DB::query($conn, "SELECT name FROM sqlite_master WHERE type='table' AND name='account_budgets'");
    $has_table = ($res && DB::fetch_assoc($res));
} else {
    $res = DB::query($conn, "SHOW TABLES LIKE 'account_budgets'");
    $has_table = ($res && DB::num_rows($res) > 0);
}

if ($has_table) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'account_budgets') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE account_budgets (
              acc_id INTEGER NOT NULL,
              year INTEGER NOT NULL,
              budget_amount NUMERIC NOT NULL DEFAULT 0,
              PRIMARY KEY (acc_id, year)
           )"
        : "CREATE TABLE account_budgets (
              acc_id INT NOT NULL,
              year INT NOT NULL,
              budget_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
              PRIMARY KEY (acc_id, year)
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'account_budgets') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. Set an annual budget per account on budget_edit.php - it is then shown automatically as a variance column on report_income.php when a specific year is selected.') . "\n");
?>
