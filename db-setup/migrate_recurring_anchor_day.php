<?php # /db-setup/migrate_recurring_anchor_day.php v:1.0.0 d:2026-11-21 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Den valgte dag i måneden på faste fakturaer og udgifter - uden den blev en skabelon den 29./30. flyttet til den 28/2 og
// derefter til månedens sidste dag for altid (31/3, 30/4 ...). Eksisterende skabeloner får dagen fra næste kørselsdato.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

foreach (['recurring_invoices', 'recurring_expenses'] as $tbl) {
    if (!db_has_table($conn, $tbl)) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' does not exist yet."), $tbl) . "\n");
        continue;
    }
    if (db_has_column($conn, $tbl, 'anchor_day')) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'anchor_day', $tbl) . "\n");
        continue;
    }
    if (DB::query($conn, "ALTER TABLE $tbl ADD COLUMN anchor_day " . (DB::is_sqlite() ? 'INTEGER' : 'INT') . " DEFAULT NULL")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'anchor_day', $tbl) . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . htmlspecialchars((string)DB::error($conn)) . "\n";
        continue;
    }
    $day_sql = DB::is_sqlite() ? "CAST(substr(next_run_date, 9, 2) AS INTEGER)" : "DAY(next_run_date)";
    DB::query($conn, "UPDATE $tbl SET anchor_day = $day_sql WHERE anchor_day IS NULL AND next_run_date IS NOT NULL AND next_run_date >= '1990-01-01'");
}

echo ("\n" . lang('@Done. Recurring invoices and expenses keep their day of the month.') . "\n");
