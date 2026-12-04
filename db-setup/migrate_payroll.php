<?php # /db-setup/migrate_payroll.php v:1.3.2 d:2026-11-22 i:evs
// Løn (lønbilag) og medarbejderkartotek: tabellerne employees + payslips og de manglende lønkonti - se inc/payroll.inc.php
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/payroll.inc.php';
header('Content-Type: text/plain; charset=utf-8');

echo sprintf(lang('@Engine: %s'), $db_type) . "\n\n";
echo implode("\n", payroll_ensure_schema($conn, DB::is_sqlite())) . "\n";
echo "\n" . lang('@Done.') . "\n";
