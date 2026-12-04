<?php # /db-setup/db_migrate.php v:1.3.2 d:2026-11-28 i:evs
# flyttet fra inc/; auth-gate + chdir; stier via __DIR__
# v1.3.0: ryddet op i migrations-løkken, som tidligere dublerede kolonne-
# tjek og ALTER-kørsel to gange i træk (harmløst, men rodet - resultat af
# iterativ redigering). Nu ét samlet, rent gennemløb. Tilføjet manglende
# fejlvisning ved en fejlet ALTER, og INSERT IGNORE/OR IGNORE konsekvent
# ved logning, så den ikke kan fejle på en allerede-logget nøgle.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';   // session + php2htm + deny_access_gracefully
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/menu.inc.php';    // til showMenu() i selve siden

// Migrationerne (kolonnen tilføjes kun, hvis tabellen findes og kolonnen mangler)
$migrations = [
    '20260706_add_currency_expenses' => "ALTER TABLE expenses ADD COLUMN currency VARCHAR(3) DEFAULT 'DKK'",
    '20260706_add_currency_invoices' => "ALTER TABLE invoices ADD COLUMN currency VARCHAR(3) DEFAULT 'DKK'",
    '20260706_add_currency_journal'  => "ALTER TABLE journal ADD COLUMN currency VARCHAR(3) DEFAULT 'DKK'",
    '20260706_add_currency_transactions' => "ALTER TABLE transactions ADD COLUMN currency VARCHAR(3) DEFAULT 'DKK'",
    '20260706_add_currency_invoice_lines' => "ALTER TABLE invoice_lines ADD COLUMN currency VARCHAR(3) DEFAULT 'DKK'"
];
// 1. Header kaldes (indeholder menuen)
htm_Header("Migration Engine");
showMenu();

echo '<div class="cardW000"><h1>' . lang('@Database Migration') . '</h1>';

// 1. Sørg for at log-tabellen findes
if (DB::is_sqlite()) {
    DB::query($conn, "CREATE TABLE IF NOT EXISTS system_migrations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        migration_key TEXT UNIQUE,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
} else {
    DB::query($conn, "CREATE TABLE IF NOT EXISTS system_migrations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        migration_key VARCHAR(100) UNIQUE,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
}


foreach ($migrations as $key => $sql) {
    // 1. Find tabelnavnet
    preg_match('/ALTER TABLE `?(\w+)`?/', $sql, $matches);
    $table = $matches[1] ?? '';

    // 2. Tjek tabellens eksistens (Sikker metode)
    if (!db_has_table($conn, $table)) {
        echo ("<p style='color:orange;'>⏭️ " . sprintf(lang("@Ignored: %s (the table '%s' does not exist)"), $key, $table) . '</p>');
        continue; // GÅ VIDERE TIL NÆSTE MIGRATION - dette er afgørende!
    }

    // 3. Tjek om kolonnen findes (RYDDET OP 2026-08-19 - dette tjek og selve
    // ALTER-kørslen stod tidligere dublet to gange i træk pga. iterativ
    // redigering; det andet forsøg fejlede altid stille, fordi kolonnen
    // allerede var tilføjet af det første - harmløst, men rodet. Nu ét
    // samlet, rent gennemløb.)
    $col_exists = db_has_column($conn, $table, 'currency');

    // 4. Kør KUN hvis kolonnen ikke allerede findes
    if (!$col_exists) {
        if (DB::query($conn, $sql)) {
            $log_sql = DB::is_sqlite()
                ? "INSERT OR IGNORE INTO system_migrations (migration_key) VALUES ('$key')"
                : "INSERT IGNORE INTO system_migrations (migration_key) VALUES ('$key')";
            DB::query($conn, $log_sql);
            echo ("<p style='color:green;'>✅ " . sprintf(lang('@Created: %s'), $key) . '</p>');
        } else {
            echo ("<p style='color:red;'>❌ [" . lang('@ERROR') . '] ' . sprintf(lang('@Error in %s:'), $key) . ' ') . htmlspecialchars((string)DB::error($conn)) . "</p>";
        }
    } else {
        echo ("<p style='color:gray;'>⏭️ " . sprintf(lang('@Already exists: %s'), $key) . '</p>');
        // Log den som kørt, hvis den mangler i loggen
        $log_sql = DB::is_sqlite()
            ? "INSERT OR IGNORE INTO system_migrations (migration_key) VALUES ('$key')"
            : "INSERT IGNORE INTO system_migrations (migration_key) VALUES ('$key')";
        DB::query($conn, $log_sql);
    }
}