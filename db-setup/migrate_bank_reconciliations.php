<?php # /db-setup/migrate_bank_reconciliations.php v:1.3.3 d:2026-11-28 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// bank_reconciliations: en udført bankafstemning som permanent, dateret post (dokumentation for løbende afstemning,
// BEK 811/2026 bilag 3). Bevidst append-only - der findes ingen rette- eller sletvej.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

$sql_sqlite = "CREATE TABLE IF NOT EXISTS bank_reconciliations (
    recon_id INTEGER PRIMARY KEY AUTOINCREMENT,
    acc_id INTEGER NOT NULL,
    stmt_date TEXT NOT NULL,
    gl_balance NUMERIC NOT NULL,
    stmt_balance NUMERIC NOT NULL,
    difference NUMERIC NOT NULL,
    note TEXT,
    created_by INTEGER,
    created_at TEXT
)";
$sql_mysql = "CREATE TABLE IF NOT EXISTS bank_reconciliations (
    recon_id INT AUTO_INCREMENT PRIMARY KEY,
    acc_id INT NOT NULL,
    stmt_date DATE NOT NULL,
    gl_balance DECIMAL(15,2) NOT NULL,
    stmt_balance DECIMAL(15,2) NOT NULL,
    difference DECIMAL(15,2) NOT NULL,
    note TEXT,
    created_by INT,
    created_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (DB::query($conn, DB::is_sqlite() ? $sql_sqlite : $sql_mysql)) {
    echo ('[OK] ' . sprintf(lang('@The table %s exists/was created.'), 'bank_reconciliations') . "\n");
} else {
    echo ('[' . lang('@ERROR') . '] ' . sprintf(lang('@Could not create %s:'), 'bank_reconciliations') . ' ') . DB::error($conn) . "\n";
}

echo ("\n" . lang('@Done. Reconciliations are now saved from bank_balance_check.php (the "Save reconciliation" button after a comparison) - no history was migrated, since earlier on-demand comparisons were never stored.') . "\n");
