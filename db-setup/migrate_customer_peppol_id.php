<?php # /db-setup/migrate_customer_peppol_id.php v:1.0.1 d:2026-11-20 i:evs
// customers.cust_peppol_id - kundens adresse i Peppol-netværket ("0184:12345678" = dansk CVR, "0088:<EAN>",
// "0007:<svensk org.nr.>" ...). Bruges af Peppol BIS 3-e-fakturaen (inc/peppol.inc.php); tomt = udledes af EAN/CVR.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (db_has_column($conn, 'customers', 'cust_peppol_id')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'cust_peppol_id', 'customers') . "\n");
} elseif (DB::query($conn, "ALTER TABLE customers ADD COLUMN cust_peppol_id " . (DB::is_sqlite() ? 'TEXT' : 'VARCHAR(60)'))) {
    echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'cust_peppol_id', 'customers') . "\n");
} else {
    echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
}
echo ("\n" . lang("@Done. The Peppol ID is filled in on the customer card (only needed if it is not the customer's EAN or Danish CVR number).") . "\n");
