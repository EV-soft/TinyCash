<?php # /backup_test_restore.php v:1.3.4 d:2026-11-30 i:evs
# Testgendannelse: importerer en backup til en NY, midlertidig SQLite-fil (egen PDO-forbindelse) og verificerer den -
# rører aldrig den rigtige database. Kun SQLite: en MySQL-test kræver CREATE DATABASE-rettighed, som delt hosting
# sjældent giver - så siger siden det ærligt.
set_time_limit(300);
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}

function btr_cleanup($dir) {
    if (!is_dir($dir)) return;
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    // @ foran unlink/rmdir: en fil Windows endnu ikke har frigivet (fx SQLite's -journal) må ikke stoppe oprydningen.
    foreach ($files as $fileinfo) {
        $fileinfo->isDir() ? @rmdir($fileinfo->getRealPath()) : @unlink($fileinfo->getRealPath());
    }
    rmdir($dir);
}

$result = null; // ['ok' => bool, 'message' => string, 'tables' => [[name, count], ...]]

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['backup_file'])) {
    if (!DB::is_sqlite()) {
        $result = ['ok' => false, 'message' => lang('@Test restore is only supported for SQLite installations - a MySQL test would require CREATE DATABASE privileges the normal connection account may not have.')];
    } else {
        // Under temp_restore/, hvis .htaccess spærrer webadgang - temp_test_restore/ havde ingen, og det ukrypterede dump og
        // test-databasen lå frit tilgængelige, mens testen kørte
        $extractDir = 'temp_restore/test_restore/';
        btr_cleanup($extractDir);      // (rester fra en afbrudt test må ikke blandes ind)
        if (!is_dir($extractDir)) mkdir($extractDir, 0755, true);

        $zip = new ZipArchive();
        if ($zip->open($_FILES['backup_file']['tmp_name']) !== TRUE) {
            $result = ['ok' => false, 'message' => lang('@Could not open the uploaded file as a ZIP archive.')];
        } else {
            $zip->extractTo($extractDir);
            $zip->close();
            $sqlFile = $extractDir . 'database_dump.sql';

            if (!file_exists($sqlFile)) {
                $result = ['ok' => false, 'message' => lang('@This ZIP does not contain a database_dump.sql - it may not be a valid TinyCash backup.')];
                btr_cleanup($extractDir);
            } else {
                $sql = file_get_contents($sqlFile);
                if (preg_match('/Type:\s*(sqlite|mysql)/i', $sql, $m) && strtolower($m[1]) !== 'sqlite') {
                    $result = ['ok' => false, 'message' => sprintf(lang('@This backup was made on a %s database - a test restore of a non-SQLite backup is not supported.'), strtoupper($m[1]))];
                    btr_cleanup($extractDir);
                } else {
                    $testDbPath = $extractDir . 'test_restore_' . date('Y-m-d_His') . '.sqlite';
                    try {
                        $testPdo = new PDO('sqlite:' . $testDbPath);
                        $testPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                        // Én transaktion om hele importen - ellers laver SQLite en fsync pr. INSERT (minutter for få hundrede rækker).
                        $testPdo->exec('PRAGMA synchronous = OFF');
                        $testPdo->beginTransaction();
                        $testPdo->exec($sql);
                        $testPdo->commit();

                        // Stikprøve på nogle af de vigtigste tabeller - bekræfter
                        // at importen reelt skabte brugbare, forespørgelige tabeller
                        // med data, ikke bare at exec() ikke kastede en fejl.
                        $check_tables = ['customers', 'invoices', 'expenses', 'journal', 'ledger', 'settings', 'users'];
                        $tables = [];
                        foreach ($check_tables as $t) {
                            try {
                                $cnt = $testPdo->query("SELECT COUNT(*) FROM \"$t\"")->fetchColumn();
                                $tables[] = [$t, (int)$cnt, true];
                            } catch (Exception $e) {
                                $tables[] = [$t, null, false];
                            }
                        }
                        $missing = array_filter($tables, fn($t) => !$t[2]);
                        $testPdo = null; // luk forbindelsen før vi sletter filen

                        if (!empty($missing)) {
                            $result = ['ok' => false, 'message' => sprintf(lang('@The dump imported without a fatal error, but %d expected table(s) could not be queried afterward - see details below.'), count($missing)), 'tables' => $tables];
                        } else {
                            $result = ['ok' => true, 'message' => lang('@This backup imported successfully into a temporary, isolated database and all core tables are queryable. Your live database was never touched.'), 'tables' => $tables];
                        }
                    } catch (Exception $e) {
                        $result = ['ok' => false, 'message' => lang('@The dump failed to import:') . ' ' . htmlspecialchars($e->getMessage())];      // (fejlen citerer et stykke af dumpen - kundenavne m.m. - og vises som HTML)
                    }
                    btr_cleanup($extractDir);
                }
            }
        }
    }
}

htm_Header('@Backup Test Restore');
showMenu();

echo "<div style='max-width:700px; margin:0 auto; padding:10px;'>";
htm_Card_('@Backup Test Restore', 700);
htm_Note(lang('@Upload a TinyCash backup ZIP to verify it can actually be restored, WITHOUT touching your live database - the dump is imported into a temporary, isolated file that is deleted immediately afterward.'), 'font-size:0.9em; margin-top:-5px;');

if (!DB::is_sqlite()) {
    htm_Banner('<i class="fa fa-triangle-exclamation"></i> ' . lang('@Test restore is only supported for SQLite installations - a MySQL test would require CREATE DATABASE privileges the normal connection account may not have.'), 'warning');
} else {
    echo '<form method="post" enctype="multipart/form-data">';
    csrf_field();
    echo '<input type="file" name="backup_file" accept=".zip" required style="margin-bottom:12px;">';
    htm_Button(icon: 'fa-vial', labl: '@Test This Backup', type: 'primary', attr: 'data-hint="'.lang('@Verify this backup file without touching the live database').'"');
    echo '</form>';
}

if ($result !== null) {
    htm_Alert($result['message'], $result['ok'] ? 'success' : 'error', 700, true);
    if (!empty($result['tables'])) {
        $rows = [];
        foreach ($result['tables'] as [$name, $count, $ok]) {
            $rows[] = [
                '<span style="font-family:monospace;">' . htmlspecialchars($name) . '</span>',
                $ok ? fmt_dk((int)$count, 0) : '<span style="color:var(--color-danger);">' . lang('@Missing') . '</span>',
            ];
        }
        htm_Table(['@Table', '@Row Count'], $rows, 'btrTbl', 20);
    }
}

htm_Card_end();
echo "</div>";
htm_Footer();
