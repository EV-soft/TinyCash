<?php # /db-setup/migrate_party_country.php v:1.0.1 d:2026-11-20 i:evs
// Land og momsnummer på kunder og leverandører: customers.cust_country/cust_vat_id, suppliers.country/vat_id.
// Grundlaget for EU-handel (omvendt betalingspligt, EU-salg uden moms, VIES) og andre landepakker.
// Tomt land = samme land som virksomheden (landepakken), så eksisterende kunder/leverandører behøver ingen udfyldning.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

$cols = [
    ['customers', 'cust_country', 2],  ['customers', 'cust_vat_id', 20],
    ['suppliers', 'country', 2],       ['suppliers', 'vat_id', 20],
];
foreach ($cols as [$table, $col, $len]) {
    if (!db_has_table($conn, $table)) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' does not exist (the module is not installed)."), $table) . "\n");
    } elseif (db_has_column($conn, $table, $col)) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), $col, $table) . "\n");
    } elseif (DB::query($conn, "ALTER TABLE $table ADD COLUMN $col " . (DB::is_sqlite() ? 'TEXT' : "VARCHAR($len)"))) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), $col, $table) . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ' . sprintf('%s.%s:', $table, $col) . ' ') . DB::error($conn) . "\n";
    }
}
echo ("\n" . lang('@Done. Country and VAT number are filled in on the customer and supplier card (only needed for foreign ones).') . "\n");
