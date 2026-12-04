<?php # /db-setup/migrate_lookup_indexes.php v:1.3.2 d:2026-11-22 i:evs
// Indeks på opslagskolonnerne (fakturalinjer, betalinger, kreditnotaer, posteringer ...) - se inc/db_indexes.inc.php
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/db_indexes.inc.php';
header('Content-Type: text/plain; charset=utf-8');

echo sprintf(lang('@Engine: %s'), $db_type) . "\n";
$lines = tc_lookup_indexes_apply($conn);
echo $lines ? implode("\n", $lines) . "\n" : '[' . lang('@SKIPPED') . '] ' . lang('@All lookup indexes already exist.') . "\n";
echo "\n" . lang('@Done.') . "\n";
