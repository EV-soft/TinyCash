<?php # /db-setup/migrate_auto_backup_indexes.php v:1.3.2 d:2026-11-28 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Indeks på de kolonner auto_backup_check() tæller på (audit_log/expenses/journal) - ellers en fuld tabelscanning
// ved hvert tjek, værre jo mere historik.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n");

$indexes = [
    ['name' => 'idx_audit_log_date',  'table' => 'audit_log', 'column' => 'log_date'],
    ['name' => 'idx_expenses_created', 'table' => 'expenses',  'column' => 'created_at'],
    ['name' => 'idx_journal_created',  'table' => 'journal',   'column' => 'created_at'],
];

foreach ($indexes as $idx) {
    $name  = $idx['name'];
    $table = $idx['table'];
    $col   = $idx['column'];

    $has_index = false;
    if (DB::is_sqlite()) {
        $res = DB::query($conn, "SELECT name FROM sqlite_master WHERE type='index' AND name='$name'");
        $has_index = ($res && DB::fetch_assoc($res));
    } else {
        $res = DB::query($conn, "SELECT INDEX_NAME FROM information_schema.STATISTICS
                                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND INDEX_NAME = '$name'");
        $has_index = ($res && DB::fetch_assoc($res));
    }

    if ($has_index) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The index '%s' already exists on %s."), $name, $table) . "\n");
        continue;
    }

    if (DB::query($conn, "CREATE INDEX $name ON $table($col)")) {
        echo ('[OK] ' . sprintf(lang("@Index '%s' created on %s.%s."), $name, $table, $col) . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ' . sprintf(lang("@Could not create the index '%s':"), $name) . ' ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done.') . "\n");
