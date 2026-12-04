<?php # /db-setup/migrate_invoice_no_counter.php v:1.3.1 d:2026-11-20 i:evs
// auth.inc.php bruger CWD-relative includes; chdir til roden så det virker fra db-setup/.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// invoice_post_action.php brugte før "SELECT MAX(invoice_no)+1" uden nogen
// låsning for at finde næste fakturanummer - sårbart for et kapløb, hvor to
// samtidige bogføringer kunne læse samme MAX() og få samme nummer. Denne
// migration opretter en atomisk tæller-tabel (samme mønster som
// voucher_counter) og seeder den til over det højeste invoice_no der
// allerede findes, så intet eksisterende fakturanummer kan blive genbrugt.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n");

$sql_sqlite = "CREATE TABLE IF NOT EXISTS invoice_no_counter (
    id INTEGER PRIMARY KEY,
    next_no INTEGER NOT NULL
)";
$sql_mysql = "CREATE TABLE IF NOT EXISTS invoice_no_counter (
    id INT PRIMARY KEY,
    next_no INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (DB::query($conn, DB::is_sqlite() ? $sql_sqlite : $sql_mysql)) {
    echo ('[OK] ' . sprintf(lang('@The table %s exists/was created.'), 'invoice_no_counter') . "\n");
} else {
    echo ('[' . lang('@ERROR') . '] ' . sprintf(lang('@Could not create %s:'), 'invoice_no_counter') . ' ') . DB::error($conn) . "\n";
    exit;
}

$existing = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM invoice_no_counter WHERE id = 1"));
if ($existing) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@The counter already exists (next number: %s).'), $existing['next_no']) . "\n");
} else {
    $max_invoice = DB::fetch_assoc(DB::query($conn, "SELECT MAX(invoice_no) AS m FROM invoices"));
    $seed = max((int)($max_invoice['m'] ?? 0) + 1, 1001);

    if (DB::insert($conn, 'invoice_no_counter', ['id' => 1, 'next_no' => $seed])) {
        echo ('[OK] ' . sprintf(lang('@Counter seeded - the next invoice number assigned will be %s.'), $seed) . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ' . lang('@Could not seed the counter:') . ' ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. New invoices now get their invoice number from an atomic, race-safe counter. Delete db-setup/ when the setup is complete.') . "\n");
