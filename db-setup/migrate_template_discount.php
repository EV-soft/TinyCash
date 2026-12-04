<?php # /db-setup/migrate_template_discount.php v:1.0.1 d:2026-11-20 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Linjerabat (%) på fakturaskabelonernes linjer - en skabelon gemte ikke rabatten, så en linje indsat fra en
// skabelon fik fuld pris. Kræver at migrate_invoice_templates.php er kørt (tabellen findes).
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (!db_has_table($conn, 'invoice_line_template_items')) {
    echo ('[' . lang('@SKIPPED') . '] ' . lang("@The table 'invoice_line_template_items' does not exist - run migrate_invoice_templates.php first.") . "\n");
} elseif (db_has_column($conn, 'invoice_line_template_items', 'discount_pct')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'discount_pct', 'invoice_line_template_items') . "\n");
} else {
    $type = DB::is_sqlite() ? 'NUMERIC DEFAULT 0' : 'DECIMAL(5,2) DEFAULT 0';
    if (DB::query($conn, "ALTER TABLE invoice_line_template_items ADD COLUMN discount_pct $type")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'discount_pct', 'invoice_line_template_items') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. Invoice templates now store the line discount.') . "\n");
