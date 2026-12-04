<?php # /db-setup/migrate_recurring_expenses.php v:1.3.3 d:2026-11-28 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// NYT: Gentagne/faste udgifter (§bogholder-behov-gennemgang 2026-09-01) -
// udgiftssidens modstykke til recurring_invoices (se
// db-setup/migrate_recurring_invoices.php). Én tabel - i modsætning til
// fakturaer er en udgift i dette system altid ÉN flad række (ingen separat
// linje-tabel, expenses har ingen "expense_lines"), så skabelonen kan være
// det samme. Selve genereringen sker automatisk (inc/recurring_expenses.inc.php,
// hooket ind i htm_Footer() ligesom recurring_invoices/auto_backup) og
// opretter altid en UBOGFØRT udgift (voucher_no IS NULL), aldrig en bogført
// direkte - samme uforanderlighedsprincip som fakturaflowet, og strengt taget
// endnu mere begrundet her: INGEN mennesker har set beløbet før det rammer
// bogen, i modsætning til en manuelt indtastet udgift.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (db_has_table($conn, 'recurring_expenses')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'recurring_expenses') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE recurring_expenses (
              recur_id INTEGER PRIMARY KEY AUTOINCREMENT,
              supplier TEXT,
              supplier_id INTEGER,
              account_id INTEGER,
              amount NUMERIC,
              description TEXT,
              exp_type TEXT NOT NULL DEFAULT 'expense',
              interval_type TEXT NOT NULL DEFAULT 'monthly',
              next_run_date DATE,
              last_run_date DATE,
              is_active INTEGER DEFAULT 1,
              proj_id INTEGER,
              created_by INTEGER,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          )"
        : "CREATE TABLE recurring_expenses (
              recur_id INT AUTO_INCREMENT PRIMARY KEY,
              supplier VARCHAR(150),
              supplier_id INT,
              account_id INT,
              amount DECIMAL(12,2),
              description VARCHAR(255),
              exp_type VARCHAR(20) NOT NULL DEFAULT 'expense',
              interval_type VARCHAR(20) NOT NULL DEFAULT 'monthly',
              next_run_date DATE,
              last_run_date DATE,
              is_active TINYINT(1) DEFAULT 1,
              proj_id INT,
              created_by INT,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'recurring_expenses') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. You can now create recurring expenses under Purchases -> Recurring expenses.') . "\n");
?>
