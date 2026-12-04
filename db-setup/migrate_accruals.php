<?php # /db-setup/migrate_accruals.php v:1.3.2 d:2026-11-24 i:evs
// Periodiseringer: tabellen accruals og balancekontiene 6390/8070 (kun hvis de mangler) - se inc/accrual.inc.php
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/accrual.inc.php';
header('Content-Type: text/plain; charset=utf-8');

echo sprintf(lang('@Engine: %s'), $db_type) . "\n\n";
echo implode("\n", accrual_ensure_schema($conn, DB::is_sqlite())) . "\n";
echo "\n" . lang('@Done.') . "\n";
