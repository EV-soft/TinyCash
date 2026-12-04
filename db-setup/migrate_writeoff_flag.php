<?php # /db-setup/migrate_writeoff_flag.php v:1.3.0 d:2026-11-30 i:evs
# Migration: invoice_payments.is_writeoff - markerer en afskrivning som tab (invoice_writeoff.php). Før blev den kun
# genkendt på notens oversatte tekst, så en ændret oversættelse gjorde en afskrevet faktura krediterbar igen.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/customer_statement.inc.php';      // cs_is_writeoff_note() til de eksisterende rækker
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (db_has_column($conn, 'invoice_payments', 'is_writeoff')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'is_writeoff', 'invoice_payments') . "\n");
} else {
    $type = DB::is_sqlite() ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0';
    if (DB::query($conn, "ALTER TABLE invoice_payments ADD COLUMN is_writeoff $type")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'is_writeoff', 'invoice_payments') . "\n");
        // De eksisterende afskrivninger findes én gang på noten (oversættelserne er de samme som da de blev skrevet)
        $ids = [];
        $res = DB::query($conn, "SELECT payment_id, note FROM invoice_payments WHERE amount > 0");
        while ($res && ($r = DB::fetch_assoc($res))) if (cs_is_writeoff_note((string)($r['note'] ?? ''))) $ids[] = (int)$r['payment_id'];
        if ($ids) DB::query($conn, "UPDATE invoice_payments SET is_writeoff = 1 WHERE payment_id IN (" . implode(',', $ids) . ")");
        echo ('[OK] ' . sprintf(lang('@%d existing write-offs were marked.'), count($ids)) . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done.') . "\n");
