<?php # /db-setup/migrate_customer_ean.php v:1.0.1 d:2026-11-20 i:evs
// customers.cust_ean - kundens EAN-/GLN-lokationsnummer. Offentlige myndigheder modtager e-fakturaer (OIOUBL) på
// EAN-nummeret, ikke på CVR; tomt = e-fakturaen adresseres til kundens CVR som hidtil.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (db_has_column($conn, 'customers', 'cust_ean')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'cust_ean', 'customers') . "\n");
} elseif (DB::query($conn, "ALTER TABLE customers ADD COLUMN cust_ean " . (DB::is_sqlite() ? 'TEXT' : 'VARCHAR(13)'))) {
    echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'cust_ean', 'customers') . "\n");
} else {
    echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
}
echo ("\n" . lang('@Done. Fill in the EAN number on the customer card (customer_edit.php) for public-sector customers.') . "\n");
