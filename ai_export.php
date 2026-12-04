<?php # /ai_export.php v:1.3.2 d:2026-11-22 i:evs
# Udtræk til en AI-assistent: databaseskema (+ evt. kildekode) som én tekstfil, der hentes direkte.
# Erstatter tools/Master_Advisor.php for brugere: intet skrives på serveren, virker på SQLite og MySQL,
# og hemmeligheder fra env.ini maskeres, hvis de skulle stå i koden.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';

// Tabeller og kolonner, ens for begge motorer
function aix_schema($conn): string {
    $out = '';
    $tables = [];
    if (DB::is_sqlite()) {
        $res = DB::query($conn, "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        while ($r = DB::fetch_row($res)) $tables[] = $r[0];
    } else {
        $res = DB::query($conn, "SHOW TABLES");
        while ($r = DB::fetch_row($res)) $tables[] = $r[0];
        sort($tables);
    }
    foreach ($tables as $t) {
        if (!preg_match('/^\w+$/', $t)) continue;   // tabelnavnet sættes ind i SQL'en nedenfor
        $cols = [];
        if (DB::is_sqlite()) {
            $res = DB::query($conn, "PRAGMA table_info(\"$t\")");
            while ($c = DB::fetch_assoc($res)) {
                $cols[] = $c['name'] . ' ' . $c['type'] . ($c['pk'] ? ' PK' : '') . ($c['notnull'] ? ' NOT NULL' : '');
            }
        } else {
            $res = DB::query($conn, "SHOW COLUMNS FROM `$t`");
            while ($c = DB::fetch_assoc($res)) {
                $cols[] = $c['Field'] . ' ' . $c['Type'] . ($c['Key'] === 'PRI' ? ' PK' : '') . ($c['Null'] === 'NO' ? ' NOT NULL' : '');
            }
        }
        $out .= "Table: $t\n  " . implode("\n  ", $cols) . "\n\n";
    }
    return $out;
}

// Programmets egne PHP-filer: roden + inc/ (ikke inc/data = installationens data, ikke tredjepartsbiblioteker)
function aix_source_files(): array {
    $files = glob('*.php') ?: [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('inc', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = str_replace('\\', '/', $f->getPathname());
        if (!str_ends_with($p, '.php') || str_starts_with($p, 'inc/data/') || stripos($p, 'phpmailer') !== false) continue;
        $files[] = $p;
    }
    sort($files);
    return $files;
}

// Værdier fra env.ini, hvis nøgle ligner en hemmelighed
function aix_secrets(): array {
    global $env_file;
    $ini = (!empty($env_file) && is_file($env_file)) ? @parse_ini_file($env_file, true) : false;
    $out = [];
    $walk = function ($arr) use (&$walk, &$out) {
        foreach ((array)$arr as $k => $v) {
            if (is_array($v)) { $walk($v); continue; }
            if (preg_match('/pass|pwd|key|secret|token/i', (string)$k) && strlen((string)$v) >= 6) $out[] = (string)$v;
        }
    };
    $walk($ini ?: []);
    return array_unique($out);
}

$dl = $_GET['dl'] ?? '';
if (in_array($dl, ['schema', 'full'], true)) {
    ini_set('display_errors', 0);
    while (ob_get_level()) ob_end_clean();
    $settings = get_settings($conn);
    $txt  = "### TinyCash - udtræk til AI-assistent ###\n";
    $txt .= 'TinyCash ' . APP_VERSION . ' | PHP ' . PHP_VERSION . ' | DB: ' . (DB::is_sqlite() ? 'SQLite' : 'MySQL') . ' | ' . date('Y-m-d H:i') . "\n";
    $txt .= 'Sprog: ' . ($_SESSION['lang'] ?? 'da') . ' | Land: ' . ($settings['country'] ?? '-') . "\n\n";
    $txt .= "### DATABASESKEMA ###\n\n" . aix_schema($conn);
    if ($dl === 'full') {
        // (hver fil læses én gang: funktionslisten og kildekoden bygges samtidig)
        $fn_txt = '';  $src_txt = '';
        foreach (aix_source_files() as $f) {
            $code = (string)file_get_contents($f);
            if (preg_match_all('/^\s*(?:public\s+|private\s+|protected\s+)?(?:static\s+)?function\s+(\w+)\s*\(([^)]*)\)/m', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $fn) $fn_txt .= "$f: {$fn[1]}(" . trim(preg_replace('/\s+/', ' ', $fn[2])) . ")\n";
            }
            $src_txt .= "################ FILE: $f ################\n$code\n\n";
        }
        $txt .= "### FUNKTIONER ###\n\n$fn_txt\n### KILDEKODE ###\n\n$src_txt";
    }
    foreach (aix_secrets() as $s) $txt = str_replace($s, '***', $txt);
    $name = 'TinyCash_AI_' . $dl . '_' . date('Y-m-d') . '.txt';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($txt));
    echo $txt;
    exit;
}

require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

htm_Header(capt: '@AI export', mwidth: 800);
showMenu();
htm_Card_(capt: '@AI export', wdth: 800);
htm_Note(lang('@Download a text file you can give an AI assistant, so it knows your database structure and program version. Nothing is stored on the server, and passwords and keys from the configuration are never included.'));
echo '<p>';
htm_Button(icon: 'fa-database', labl: '@Database structure only', type: 'primary', link: 'ai_export.php?dl=schema',
    attr: 'data-hint="' . htmlspecialchars(lang('@Tables and columns - small file, usually enough')) . '"');
echo ' ';
htm_Button(icon: 'fa-code', labl: '@Database structure + source code', type: 'secondary', link: 'ai_export.php?dl=full',
    attr: 'data-hint="' . htmlspecialchars(lang('@Also the program code (several MB) - for errors in the program itself')) . '"');
echo '</p>';
htm_Note(lang('@The file contains no accounting data - only the structure of the tables.'));
htm_Card_end();
htm_Footer();
