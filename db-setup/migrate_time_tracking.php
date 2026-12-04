<?php # /db-setup/migrate_time_tracking.php v:1.3.2 d:2026-11-28 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Timeregistrering (time_entries) oven på projekterne - rører aldrig hovedbogen; timer samles til en almindelig
// fakturakladde. Timesats og moms gemmes pr. registrering, så en senere ændret sats ikke ændrer historikken.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// --- 1. Tabellen 'time_entries' ---
if (db_has_table($conn, 'time_entries')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'time_entries') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE time_entries (
              entry_id INTEGER PRIMARY KEY AUTOINCREMENT,
              proj_id INTEGER,
              user_id INTEGER,
              entry_date DATE,
              description TEXT,
              hours NUMERIC,
              hourly_rate NUMERIC,
              line_vat_rate NUMERIC DEFAULT 25,
              is_billable INTEGER DEFAULT 1,
              is_invoiced INTEGER DEFAULT 0,
              inv_id INTEGER,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          )"
        : "CREATE TABLE time_entries (
              entry_id INT AUTO_INCREMENT PRIMARY KEY,
              proj_id INT,
              user_id INT,
              entry_date DATE,
              description VARCHAR(500),
              hours DECIMAL(8,2),
              hourly_rate DECIMAL(12,2),
              line_vat_rate DECIMAL(5,2) DEFAULT 25,
              is_billable TINYINT DEFAULT 1,
              is_invoiced TINYINT DEFAULT 0,
              inv_id INT,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'time_entries') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 2. projects.default_hourly_rate (kun en forvalgt værdi til nye
//     registreringer på det pågældende projekt - ren bekvemmelighed, ikke
//     en regnskabsstyrende værdi). ---
if (db_has_column($conn, 'projects', 'default_hourly_rate')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'default_hourly_rate', 'projects') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "ALTER TABLE projects ADD COLUMN default_hourly_rate NUMERIC"
        : "ALTER TABLE projects ADD COLUMN default_hourly_rate DECIMAL(12,2)";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'default_hourly_rate', 'projects') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. You can now register hours under Projects -> Time tracking.') . "\n");
echo (lang('@Requires the Project module to be active (Company Settings), since each hour is linked to a project to know which customer to invoice.') . "\n");
echo (lang("@A registered hour NEVER affects the general ledger or the VAT return - only 'Create invoice from hours' produces an ordinary draft invoice.") . "\n");
