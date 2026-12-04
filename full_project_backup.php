<?php # /full_project_backup.php v:1.3.1 d:2026-11-24 i:evs
// Fejlvisning styres centralt med ?Debug=true (inc/db_connect.inc.php).

ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

if (!isset($_SESSION['user_level']) || (int)$_SESSION['user_level'] < 3) { 
    die(lang('@Access denied')); 
}

$backupDir = 'backups/';
if (!is_dir($backupDir)) { mkdir($backupDir, 0755, true); }

$msg = ""; $err = "";

if (isset($_POST['create_zip'])) {
    $db_suffix = DB::is_sqlite() ? '_sqlite' : '_mysql';
    $zipName = tc_backup_name('FULL_BACKUP', date('Y-m-d_H-i-s') . $db_suffix . '.zip');      // (regnskabets id i navnet)
    $zipPath = $backupDir . $zipName;
    $zip = new ZipArchive();

    if ($zip->open($zipPath, ZipArchive::CREATE) === TRUE) {
        
        // 1. GENERER SQL DUMP
        $sqlDump = DB::dump_to_sql($conn);
        $zip->addFromString('database_dump.sql', $sqlDump);

        // 2. PAK JSON-DATA MAPPE - rekursivt, så json-data/languages/ (de oversatte hjælpetekster) kommer med.
        if (is_dir('json-data/')) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator('json-data/', RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($items as $item) {
                if ($item->isFile() && strtolower($item->getExtension()) === 'json') {
                    $zip->addFile($item->getRealPath(), 'json-data/' . str_replace('\\', '/', $items->getSubPathName()));
                }
            }
        }

        // 3. PAK UPLOADS MAPPE - entry-navne med "/" (getSubPathName giver "\" på Windows; Linux pakker ellers ud til én
        // flad fil). Bruges også til storage/, som har undermapper.
        if (is_dir('uploads/')) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator('uploads/', RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $zip->addFile($file->getRealPath(), 'uploads/' . str_replace('\\', '/', $files->getSubPathName()));
                }
            }
        }

        // 4. PAK STORAGE MAPPE (manglede FØR helt, selvom siden hævder at
        // arkivere "alt") - storage/voucher_depot indeholder allerede
        // scannede/uploadede bilag der endnu ikke er koblet til en bestemt
        // udgift, storage/einvoices og storage/saf-t indeholder arkiverede
        // kopier af udsendte e-fakturaer/SAF-T-eksporter. Fundet ved en
        // backup-/gendannelsesgennemgang.
        if (is_dir('storage/')) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator('storage/', RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $zip->addFile($file->getRealPath(), 'storage/' . str_replace('\\', '/', $files->getSubPathName()));
                }
            }
        }
        $zip->close();
        
        // --- SKUDSIKKER OPDATERING (REPLACE INTO fjerner dubletter automatisk) ---
        $now = time();
        $key = 'last_backup_time';

        // REPLACE INTO sletter automatisk den gamle række, hvis den findes, og indsætter den nye.
        // Dette virker både i MySQL og SQLite.
        $sql = "REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)";
        DB::prepare_and_execute($conn, $sql, [$key, $now]);
        
        // (linket gik direkte til backups/, som .htaccess spærrer - 403; filbrowseren henter filen bag login)
        $msg = lang('@Full ZIP-Backup created successfully!') . 
            '<span style="text-align:right; width: 50%; display: inline-block;"> 
            <a href="storage_browser.php?folder=backups&download='. urlencode($zipName) . '" style="display:inline-block; background:#16a34a; color:white; 
            padding:8px 15px; text-decoration:none; border-radius:4px; font-weight:bold;" 
            download>💾 ' . lang('@Download archive now') . "</a></span>";
    } else {
        $err = lang('@Error: Could not create ZIP file.');
    }
}

htm_Header('@Full Project Backup');
showMenu();

if ($msg) { htm_Alert($msg, 'success'); }
if ($err) { htm_Alert($err, 'error'); }

htm_Shell_('max-width:600px; margin:20px auto;');
htm_Card_('@Full ZIP-Archive', 600);

echo '<div style="text-align:center; padding:20px;">
        <i class="fa-solid fa-file-zipper" style="font-size:4em; color:#8e44ad; margin-bottom:20px;"></i>
        <p style="color:#666;">'.lang('@This will archive everything: Database, JSON settings, and all uploaded files (receipts & reports).').'</p>
        
        <form method="post" style="margin-top:30px;">
            '.csrf_field(false).'
            <button type="submit" name="create_zip" style="background:#8e44ad; color:white; padding:15px 30px; border:none; border-radius:8px; font-size:1.2em; cursor:pointer; font-weight:bold;">
                <i class="fa fa-box-archive"></i> '.lang('@Generate Full Archive').'
            </button>
        </form>
      </div>';
htm_Card_end();
htm_Shell_end();
htm_Footer();
ob_end_flush();
?>