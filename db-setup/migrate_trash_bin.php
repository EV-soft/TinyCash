<?php # /db-setup/migrate_trash_bin.php v:1.3.3 d:2026-11-28 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// NY FUNKTION (bruger-anmodet, "kan bogholderen ønske sig mere", runde 31):
// sletning af en kunde/leverandør var permanent og uigenkaldelig (siden
// sagde det ligefrem: "Dette kan ikke fortrydes") - kun beskyttet mod at
// slette en kunde/leverandør der reelt er koblet til fakturaer/udgifter
// (det tjek bevares UÆNDRET). En slettet, ubrugt testkunde var tabt for
// evigt ved et uheld. Tilføjer deleted_at til begge tabeller - "Slet"
// sætter nu blot denne dato i stedet for at fjerne rækken, og en ny
// trash_bin.php lader en admin gendanne (eller slette permanent, med
// samme sikkerhedstjek som hidtil) fra en oversigt.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

foreach (['customers', 'suppliers'] as $table) {
    $has_column = db_has_column($conn, $table, 'deleted_at');

    if ($has_column) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'deleted_at', $table) . "\n");
    } else {
        $type = DB::is_sqlite() ? 'TEXT' : 'DATETIME';
        if (DB::query($conn, "ALTER TABLE $table ADD COLUMN deleted_at $type")) {
            echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'deleted_at', $table) . "\n");
        } else {
            echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
        }
    }
}

echo ("\n" . lang('@Done. NULL = not deleted (unchanged for all existing rows).') . "\n");
?>
