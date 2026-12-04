<?php # /db-setup/fix_login_log.php v:1.3.1 d:2026-11-20 i:evs
# - opretter KUN login_log-tabellen
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers fatal error - se
// subdir-scripts-need-chdir i hukommelsen; samme fejl som create_all_tables.php).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

echo (sprintf(lang('@Engine in use: %s'), $db_type) . "\n");

if (DB::is_sqlite()) {
    $sql = "CREATE TABLE IF NOT EXISTS login_log (
        log_id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        logged_username TEXT,
        login_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        ip_address TEXT,
        status TEXT,
        user_agent TEXT
    )";
} else {
    $sql = "CREATE TABLE IF NOT EXISTS login_log (
        log_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        logged_username VARCHAR(100),
        login_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        ip_address VARCHAR(45),
        status VARCHAR(20),
        user_agent VARCHAR(255)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
}

if (DB::query($conn, $sql)) {
    echo ('[OK] ' . lang('@The login_log table now exists (created, or already existed).') . "\n");
    $check = DB::query($conn, "SELECT COUNT(*) FROM login_log");
    if ($check) {
        $row = DB::fetch_row($check);
        echo ('[OK] ' . sprintf(lang('@Confirmed: login_log is readable and contains %s row(s).'), $row[0]) . "\n");
    }
} else {
    echo ('[' . lang('@ERROR') . '] ' . sprintf(lang('@Could not create %s:'), 'login_log') . ' ') . DB::error($conn) . "\n";
}

echo ("\n" . lang('@You can now delete the setup/ folder and try logging in again.') . "\n");
