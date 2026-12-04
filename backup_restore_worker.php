<?php # /backup_restore_worker.php v:1.3.2 d:2026-11-30 i:evs
# Modtager en uploadet backup-ZIP fra backup_restore.php, pakker den ud og
# gendanner database + json-data/ + uploads/ fra den. Kun admin. Afviser en
# cross-engine restore (motoren i dumpens header-kommentar skal matche den
# aktive motor), og en ZIP der reelt mangler database_dump.sql (fx en
# ugyldig/korrupt upload) - i begge tilfælde uden at røre den eksisterende
# database. Gemmer altid en sikkerhedskopi af DEN NUVÆRENDE database til
# backups/ FØR den destruktive DROP TABLE + import, og logger selve
# gendannelsen til backups/restore_log.txt (en fil, ikke DB - at logge til
# audit_log-tabellen ville være selvmodsigende, da gendannelsen netop
# overskriver den tabel).
set_time_limit(600); // Giver scriptet op til 10 minutter
ini_set('memory_limit', '256M'); // Øger hukommelsen, hvis du har store filer/zip

require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';

if ($_SESSION['user_role'] !== 'admin') die("Access denied");

// Rekursiv sletning af den midlertidige udpakningsmappe. Bruges både ved
// normal afslutning og ved tidligt afbrud (fx motor-mismatch), så vi aldrig
// efterlader en halv-udpakket backup på disken.
// temp_restore/'s egen .htaccess bevares (og mappen selv): før blev den slettet med, så næste gendannelses ukrypterede
// databasedump lå i en mappe uden adgangsspærring.
function cleanup_extract($dir) {
    if (!is_dir($dir)) return;
    $root = rtrim(str_replace('\\', '/', realpath($dir)), '/');
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $fileinfo) {
        $p = str_replace('\\', '/', $fileinfo->getRealPath());
        if ($p === $root . '/.htaccess') continue;
        $fileinfo->isDir() ? rmdir($fileinfo->getRealPath()) : unlink($fileinfo->getRealPath());
    }
    if (!file_exists($root . '/.htaccess')) @rmdir($dir);
}
// Kun almindelige bilags-/dokumenttyper gendannes til uploads/ og storage/ - en ZIP kan komme fra hvem som helst, og
// en .php-fil i den offentlige uploads/ ville kunne køres
function restore_file_allowed(string $name): bool {
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'xml', 'json'], true);
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['backup_file'])) {
    $tmpFile = $_FILES['backup_file']['tmp_name'];
    $extractDir = 'temp_restore/';
    // Rester fra en tidligere, afbrudt gendannelse (timeout) fjernes først - ellers kunne en gammel database_dump.sql eller
    // gamle bilag blive gendannet sammen med en ZIP, der ikke selv havde dem (.htaccess beholdes)
    if (is_dir($extractDir)) {
        foreach (scandir($extractDir) as $rf) {
            if ($rf === '.' || $rf === '..' || $rf === '.htaccess') continue;
            is_dir($extractDir . $rf) ? cleanup_extract($extractDir . $rf) : @unlink($extractDir . $rf);
        }
    }
    if (!is_dir($extractDir)) mkdir($extractDir, 0755);

    $zip = new ZipArchive();
    if ($zip->open($tmpFile) === TRUE) {
        $zip->extractTo($extractDir);
        $zip->close();
    } else {
        redirect('backup_restore.php', '@Restore failed. The backup file could not be read or processed.', 'error');
    }

    // 3. Gendan Database
    // Genbruger den forbindelse db_connect.inc.php allerede har åbnet ($pdo/$conn,
    // $db_type) - så vi undgår den manglende inc/config.inc.php og rammer altid
    // den motor, der faktisk er aktiv for sessionen.
    global $pdo, $conn, $db_type;
    $sqlFile = $extractDir . 'database_dump.sql';

    // KRITISK: hvis den uploadede ZIP mangler database_dump.sql (forkert/
    // gammel/korrupt fil - brugeren kan uploade HVILKEN SOM HELST zip, ikke
    // kun ægte TinyCash-backups), sprang hele database-gendannelsen FØR
    // stiltiende over uden varsel - trin 4/5/6 (json-data/uploads) fortsatte
    // alligevel, og siden endte på msg=success, som om HELE gendannelsen
    // lykkedes. Databasen var reelt slet ikke rørt, men brugeren fik besked
    // om at gendannelsen var fuldført. Fundet ved en backup-/
    // gendannelsesgennemgang.
    if (!file_exists($sqlFile)) {
        cleanup_extract($extractDir);
        redirect('backup_restore.php', '@Restore aborted: the uploaded file does not contain a database_dump.sql and is not a valid TinyCash backup. No data was changed.', 'error');
    }

    $sql = file_get_contents($sqlFile);

        // MOTOR-TJEK: En dump må kun gendannes på den motor, den blev lavet på.
        // SQLite- og MySQL-dialekterne (citationstegn, AUTO_INCREMENT, backticks
        // osv.) er ikke kompatible, så en cross-engine restore ville droppe alle
        // tabeller og derefter fejle på import - og efterlade databasen tom.
        // DB::dump_to_sql() skriver motoren i header-kommentaren:
        // "-- TinyCash System Dump - Type: <motor> - ...". Kan motoren ikke
        // aflæses (ældre/fremmed dump), springer vi tjekket over og fortsætter.
        $current_engine = DB::is_sqlite() ? 'sqlite' : 'mysql';
        if (preg_match('/Type:\s*(sqlite|mysql)/i', $sql, $m)) {
            $backup_engine = strtolower($m[1]);
            if ($backup_engine !== $current_engine) {
                cleanup_extract($extractDir);
                redirect('backup_restore.php', lang('@Restore aborted: the backup was created on a different database engine and cannot be restored here.')
                    . ' (' . htmlspecialchars(strtoupper($backup_engine)) . ' &rarr; ' . htmlspecialchars(strtoupper($current_engine)) . '). '
                    . lang('@Switch the active database engine to match the backup, then try again. No data was changed.'), 'error');
            }
        }

        // SIKKERHEDSKOPI: gem en frisk dump af DEN NUVÆRENDE database FØR den
        // destruktive gendannelse (DROP TABLE + import) går i gang. Uden dette
        // var der ingen vej tilbage, hvis selve importen fejlede halvvejs (fx
        // en korrupt upload, eller en fremmed/ukendt dump uden motor-mærke der
        // glider forbi tjekket ovenfor) - originaldata var på det tidspunkt
        // allerede droppet. Fundet ved en backup-/gendannelsesgennemgang.
        $safety_dir  = 'backups/';
        if (!is_dir($safety_dir)) mkdir($safety_dir, 0755, true);
        $safety_file = $safety_dir . tc_backup_name('pre_restore_safety', date('Y-m-d_His') . '.sql');
        $safety_ok   = @file_put_contents($safety_file, DB::dump_to_sql($conn)) !== false;
        if (!$safety_ok) {
            // Kan vi ikke garantere en sikkerhedskopi, er det tryggere at
            // afbryde gendannelsen end at risikere data uden nogen vej tilbage.
            cleanup_extract($extractDir);
            redirect('backup_restore.php', '@Restore aborted: could not save a safety copy of the current database before restoring (check that backups/ is writable). No data was changed.', 'error');
        }

        // REVISIONSSPOR (2026-08-20): en gendannelse overskriver hele
        // databasen, så at logge til audit_log-tabellen ville være
        // selvmodsigende - selve handlingen ville overskrive loggen med
        // indholdet fra backuppen. Logges derfor til en almindelig fil i
        // stedet, som IKKE berøres af selve database-gendannelsen, og som
        // derfor overlever handlingen den er et spor af. Fundet under en
        // revisionsspor-gennemgang.
        $restore_log_line = '[' . date('Y-m-d H:i:s') . '] '
            . lang('@Restore initiated by') . ' ' . ($_SESSION['user_name'] ?? '#' . ($_SESSION['user_id'] ?? 0))
            . ' - ' . lang('@Uploaded file:') . ' ' . basename($_FILES['backup_file']['name'] ?? '?')
            . ' - ' . lang('@Safety backup saved as:') . ' ' . basename($safety_file) . "\n";
        @file_put_contents($safety_dir . 'restore_log.txt', $restore_log_line, FILE_APPEND | LOCK_EX);

        try {
            if (DB::is_sqlite()) {
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec("PRAGMA foreign_keys = OFF;");
                $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%';")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $table) { $pdo->exec("DROP TABLE IF EXISTS \"$table\""); }
                $pdo->exec($sql);
                $pdo->exec("PRAGMA foreign_keys = ON;");
            } else {
                mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 0;");
                $result = mysqli_query($conn, "SHOW TABLES;");
                while ($row = mysqli_fetch_array($result)) { mysqli_query($conn, "DROP TABLE IF EXISTS `" . $row[0] . "`"); }
                mysqli_multi_query($conn, $sql);
                while (mysqli_more_results($conn) && mysqli_next_result($conn)) {;}
                mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1;");
            }
        } catch (Exception $e) {
            // Ryd altid op ved fejl - temp_restore/ rummer et ukrypteret databasedump.
            error_log("Restore fejl: " . $e->getMessage());
            cleanup_extract($extractDir);
            redirect('backup_restore.php', '@Restore failed. The backup file could not be read or processed.', 'error');
        }

    // 4. Gendan JSON-data (sprogfiler, konfiguration m.m.) - rekursivt, så json-data/languages/ også kommer med.
    $jsonSrc = $extractDir . 'json-data/';
    if (is_dir($jsonSrc)) {
        if (!is_dir('json-data/')) mkdir('json-data/', 0755, true);
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($jsonSrc, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $target = 'json-data/' . str_replace('\\', '/', $items->getSubPathName());
            if ($item->isDir()) {
                if (!is_dir($target)) mkdir($target, 0755, true);
            } elseif (strtolower($item->getExtension()) === 'json') {
                copy($item->getRealPath(), $target);
            }
        }
    }

    // 5. Gendan uploads (bilag, kvitteringer, rapporter) - bevarer undermapper
    $uploadSrc = $extractDir . 'uploads/';
    if (is_dir($uploadSrc)) {
        if (!is_dir('uploads/')) mkdir('uploads/', 0755, true);
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($uploadSrc, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $target = 'uploads/' . $items->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target)) mkdir($target, 0755, true);
            } elseif (restore_file_allowed($item->getFilename())) {
                copy($item->getRealPath(), $target);
            }
        }
    }

    // 5b. Gendan storage (voucher_depot/einvoices/saf-t) - manglede FØR helt,
    // parret med den tilsvarende manglende sikkerhedskopiering i
    // full_project_backup.php. Samme mønster som uploads/ ovenfor.
    $storageSrc = $extractDir . 'storage/';
    if (is_dir($storageSrc)) {
        if (!is_dir('storage/')) mkdir('storage/', 0755, true);
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($storageSrc, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $target = 'storage/' . $items->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target)) mkdir($target, 0755, true);
            } elseif (restore_file_allowed($item->getFilename())) {
                copy($item->getRealPath(), $target);
            }
        }
    }

    // 6. Ryd op
    cleanup_extract($extractDir);

    redirect('backup_restore.php', lang('@Backup restored successfully. Please verify your data.') . ' '
        . lang('@A safety copy of your previous database was saved to the backups/ folder before restoring (pre_restore_safety_*.sql), in case you need to go back.'));
} else {
    redirect('backup_restore.php', '@Restore failed. The backup file could not be read or processed.', 'error');
}
?>