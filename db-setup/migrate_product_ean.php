<?php # /db-setup/migrate_product_ean.php v:1.3.2 d:2026-11-20 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// NY FUNKTION (bruger-anmodet, "kan bogholderen ønske sig mere", runde 31):
// products-tabellen havde intet stregkode-/EAN-felt - mange leverandører/
// fakturaer kræver et EAN-nummer. Samme mønster som prod_category (runde 27).
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

$has_column = false;
if (DB::is_sqlite()) {
    $res = DB::query($conn, "PRAGMA table_info(products)");
    if ($res) { while ($row = DB::fetch_assoc($res)) { if (strtolower($row['name']) === 'prod_ean') { $has_column = true; break; } } }
} else {
    $res = DB::query($conn, "SHOW COLUMNS FROM products LIKE 'prod_ean'");
    $has_column = ($res && DB::num_rows($res) > 0);
}

if ($has_column) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'prod_ean', 'products') . "\n");
} else {
    $type = DB::is_sqlite() ? 'TEXT' : 'VARCHAR(20)';
    if (DB::query($conn, "ALTER TABLE products ADD COLUMN prod_ean $type")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'prod_ean', 'products') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. Optional text field - existing products have no EAN until they are edited on product_edit.php.') . "\n");
?>
