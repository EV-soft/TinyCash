<?php # /db-setup/migrate_oss.php v:1.3.2 d:2026-11-20 i:evs
// invoices.inv_oss - modtagerlandet (ISO-kode) når fakturaen er et EU-OSS-salg til en privat kunde i et andet EU-land.
// Sættes ved bogføringen (inc/invoice_post.inc.php); kreditnotaen arver det. Grundlaget for OSS-angivelsen (oss_report.php).
// invoices.inv_oss_off - 1 = salget til en sådan kunde er IKKE OSS: en almindelig ydelse, der beskattes i sælgerens eget
// land (momssystemdirektivet art. 45, fx konsulenttimer). Valgt pr. faktura.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

$cols = [['inv_oss', DB::is_sqlite() ? 'TEXT NULL' : 'VARCHAR(2) NULL'], ['inv_oss_off', (DB::is_sqlite() ? 'INTEGER' : 'INT') . ' DEFAULT 0']];
foreach ($cols as [$c, $type]) {
    if (db_has_column($conn, 'invoices', $c)) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), $c, 'invoices') . "\n");
    } elseif (DB::query($conn, "ALTER TABLE invoices ADD COLUMN $c $type")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), $c, 'invoices') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ' . sprintf('%s:', $c) . ' ') . DB::error($conn) . "\n";
    }
}
echo ("\n" . lang('@Done. Turn on OSS under Company Settings and choose the OSS accounts under Auto posting.') . "\n");
