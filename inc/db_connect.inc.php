<?php # /inc/db_connect.inc.php v:1.3.7 d:2026-12-04 i:evs
# Databaseforbindelsen (env.ini / valgt regnskab), DB-klassen over MySQL og SQLite, indstillinger og fælles hjælpefunktioner.
# PROGRAMVERSIONEN: APP_VERSION / APP_DATE herunder er hele programmets version (vises på Om-siden, i backups og AI-eksporten).
# Filen indlæses før hver sidevisning. Linje 1 i hver PHP-fil er filens EGEN version og dato - hæves når filen ændres.
define('APP_VERSION', '1.6');
define('APP_DATE', '2026-12-04');
/* 
// --- 1. SIKKER SESSIONSSTART & SPROGVÆLGER-LOGIK ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
 */
/* 
if (isset($_GET['lang'])) {
    $_SESSION['lang'] = strtolower($_GET['lang']);
    
    // Fjern ?lang= parameteren fra URL'en og genindlæs siden rent
    $clean_url = strtok($_SERVER['REQUEST_URI'], '?');
    header("Location: " . $clean_url);
    exit;
} */

// --- 2. GLOBAL DEBUG CONTROL ---
// Fejl VISES kun med ?Debug=true for en indlogget bruger (eller den lokale udviklingsserver) - før kunne enhver, også
// uden login, få filstier og SQL-fejl vist. Fejl LOGGES altid: error_reporting(0) slog også logningen fra, så hverken
// advarsler eller fatale fejl (en hvid side) nogensinde kom i system_errors.log eller systemsundhedens tjek.
error_reporting(E_ALL);
if (isset($_GET['Debug']) && $_GET['Debug'] === 'true' && (!empty($_SESSION['user_id']) || PHP_SAPI === 'cli-server')) {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    $GLOBAL_DEBUG_ALERT = '<div style="background:red; color:white; padding:5px; position:fixed; bottom:0; right:0; z-index:9999; font-size:10px; opacity:0.7;">DEBUG ACTIVE</div>';
} else {
    ini_set('display_errors', 0);
}

// --- 3. DYNAMISK KONFIGURATIONSLÆSER ---
// inc/data/env.ini først; de to gamle stier er fallback for installationer, der ikke har flyttet filen.
$env_file = null;
$SøgeStier = [
    __DIR__ . '/data/env.ini',
    __DIR__ . '/env.ini',
    __DIR__ . '/.env',
    __DIR__ . '/../env.ini',
    __DIR__ . '/../.env'
];

foreach ($SøgeStier as $sti) {
    if (file_exists($sti)) {
        $env_file = $sti;
        break;
    }
}

if ($env_file === null) {
    die("<div style='font-family:sans-serif; padding:50px; text-align:center;'>
            <h1 style='color:#e67e22;'>Konfigurationsfejl</h1>
            <p>Hverken <code>env.ini</code> eller <code>.env</code> kunne findes i dine mapper.</p>
         </div>");
}

$lines = @file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if ($lines !== false) {
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line) || strpos($line, '#') === 0) continue;
        
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            $value = trim($value, "\"' ");
            
            if ($key !== '') {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}

// --- 4. HENT PARAMETRE FRA MILJØET (Med Sektioner) ---
$config = parse_ini_file($env_file, true);

// FEJLFINDING:
if ($config === false) {
    die("Fejl: Kunne ikke læse env.ini. Tjek rettigheder!");
}
if (!isset($config['ACTIVE_DB'])) {
    die("Fejl: Nøglen ACTIVE_DB blev ikke afundet i env.ini. Indhold fundet: " . implode(', ', array_keys($config)));
}
// Den env.ini forbindelsen bruger (inc/data/env.ini eller en af de gamle stier ovenfor) - til moduler med egen sektion,
// så de ikke kun kigger i inc/data/env.ini (fx [mitid] i en ikke-flyttet inc/env.ini blev aldrig fundet)
function tc_env_config(): array {
    static $c = null;
    return $c ??= (@parse_ini_file($GLOBALS['env_file'] ?? (__DIR__ . '/data/env.ini'), true) ?: []);
}
//   var_dump($config['ACTIVE_DB']);  exit; // DEBUG: Fjern denne linje når det virker

// --- TIDSZONE ---
// TIMEZONE i env.ini, ellers dansk tid - serverens php.ini er ofte UTC.
$tc_timezone = trim((string)($config['TIMEZONE'] ?? ''));
if ($tc_timezone === '' || !in_array($tc_timezone, timezone_identifiers_list(), true)) $tc_timezone = 'Europe/Copenhagen';
date_default_timezone_set($tc_timezone);

// --- NYT: FLERE REGNSKABER --- Er et regnskab valgt på login-siden, slår vi dets forbindelsesoplysninger op i
// inc/data/accounts.json og bruger DEM i stedet for den eneste, statiske ACTIVE_DB-sektion. Er intet regnskab
// valgt, springer denne gren helt over, og resten af filen opfører sig 100% som før - det er det, der gør
// bagudkompatibiliteten for eksisterende ét-regnskabs-installationer strukturel, ikke tilfældig.
require_once __DIR__ . '/account.lib.php';
$account_entry = (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['account_id']))
    ? account_get($_SESSION['account_id'])
    : null;

if ($account_entry) {
    $db_type     = $account_entry['engine'];
    $db_settings = account_resolve_settings($account_entry, $config['mysql_config'] ?? []);
} else {

// --- NYT: VALGBAR DATABASE-TYPE VIA SESSION (login.php) --- Hvis brugeren har valgt DB-type på login-siden,
// bruger vi DEN i stedet for den statiske ACTIVE_DB fra env.ini. NOTE: Selve forbindelsesoplysningerne
// (host/bruger/kodeord/sti) kommer STADIG udelukkende fra env.ini's [mysql_config]/[sqlite_config] - brugeren
// vælger kun HVILKEN af de to allerede konfigurerede sektioner der bruges, aldrig hvilke credentials der forbindes
// med.
$session_override = null;
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['db_type']) && in_array($_SESSION['db_type'], ['mysql', 'sqlite'], true)) {
    $session_override = $_SESSION['db_type'] . '_config';
}

// Hent den aktive sektion fra roden af arrayet (session-valg vinder over ACTIVE_DB)
$active_section = $session_override ?? ($config['ACTIVE_DB'] ?? 'mysql_config');
// Hent kun indstillingerne for den aktive sektion
$db_settings = $config[$active_section] ?? [];
$db_type = $db_settings['DB_TYPE'] ?? 'mysql';

} // slut på "intet regnskab valgt"-grenen

// Gem den FAKTISK anvendte type tilbage i sessionen, så resten af sessionen
// (alle sider efter login) er konsistent, selv hvis valget kom fra env.ini's
// fallback i stedet for et eksplicit brugervalg.
if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['db_type'] = $db_type;
}

// Testpakken (tools/tests/run_tests.php): en isoleret SQLite-database via miljøvariablen TINYCASH_TEST_DB - kun fra
// kommandolinjen og PHP's indbyggede testserver, aldrig under en rigtig webserver
$tc_test_db = in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? (string)getenv('TINYCASH_TEST_DB') : '';
if ($tc_test_db !== '') $db_type = 'sqlite';
// ... eller en isoleret MySQL-database: mysql://bruger:kode@vært:port/tinycash_test_xxx (navnet SKAL starte med
// tinycash_test, så testpakken aldrig kan ramme en rigtig database)
if (str_starts_with($tc_test_db, 'mysql://')) {
    $tc_u = parse_url($tc_test_db);
    $tc_name = ltrim((string)($tc_u['path'] ?? ''), '/');
    if (!preg_match('/^tinycash_test\w*$/', $tc_name)) die("TINYCASH_TEST_DB: MySQL-databasens navn skal starte med tinycash_test\n");
    $db_type = 'mysql';
    $db_settings = ['DB_HOST' => ($tc_u['host'] ?? '127.0.0.1') . (isset($tc_u['port']) ? ':' . $tc_u['port'] : ''), 'DB_USER' => urldecode($tc_u['user'] ?? 'root'),
                    'DB_PASS' => urldecode($tc_u['pass'] ?? ''), 'DB_NAME' => $tc_name];
}

// --- 5. DATABASE CONNECTION (DYNAMISK MOTOR) ---
if ($db_type === 'sqlite') {
    // SQLite Engine
    $db_path_rel = $db_settings['DB_PATH'] ?? 'data/tinycash.sqlite';

    // realpath virker kun på noget der findes: opret mappen først, og brug realpath på den.
    $db_dir_rel = dirname($db_path_rel);
    $db_dir_abs = __DIR__ . '/' . $db_dir_rel;

    if (!is_dir($db_dir_abs)) {
        mkdir($db_dir_abs, 0755, true);
    }

    $db_path_abs = realpath($db_dir_abs) . '/' . basename($db_path_rel);
    if ($tc_test_db !== '') $db_path_abs = $tc_test_db;      // (testpakken - se ovenfor)

    // PHP 8.4+: PDO::connect() giver Pdo\Sqlite med createFunction(); sqliteCreateFunction() er forældet fra 8.5
    $pdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite:' . $db_path_abs) : new PDO('sqlite:' . $db_path_abs);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // SQLite's LOWER()/LIKE kender kun A-Z - "ælling" fandt ikke "Ælling". tc_lower() er Unicode (bruges af search.php)
    $tc_lower = fn($v) => $v === null ? null : mb_strtolower((string)$v, 'UTF-8');
    if ($pdo instanceof Pdo\Sqlite) $pdo->createFunction('tc_lower', $tc_lower, 1);
    else                            $pdo->sqliteCreateFunction('tc_lower', $tc_lower, 1);
    // SQLite's ROUND() runder en halv øre i et kommatal anderledes end PHP (1,005 -> 1,00 mod PHP's 1,01) - tc_round() er
    // PHP's round(), så et beløb regnet i SQL (sql_round()) bliver det samme som det bogførte
    $tc_round = fn($v, $d = 0) => $v === null ? null : round((float)$v, (int)$d);
    if ($pdo instanceof Pdo\Sqlite) $pdo->createFunction('tc_round', $tc_round, -1);
    else                            $pdo->sqliteCreateFunction('tc_round', $tc_round, -1);

    // Global $conn skal være vores PDO objekt for at Shim virker
    $conn = $pdo;
   
} else {
    // MySQL Engine
    $db_host = $db_settings['DB_HOST'] ?? 'localhost';
    $db_user = $db_settings['DB_USER'] ?? '';
    $db_pass = $db_settings['DB_PASS'] ?? '';
    $db_name = $db_settings['DB_NAME'] ?? '';

    // try/catch: siden PHP 8.1 kaster mysqli en mysqli_sql_exception ved fejl ("@" fanger kun advarsler) - begge
    // fejlformer giver den pæne besked nedenfor.
    try {
        $db_port = null;      // ("vært:port" - fx testpakkens lokale MariaDB)
        if (preg_match('/^(.+):(\d+)$/', $db_host, $hp)) { $db_host = $hp[1];  $db_port = (int)$hp[2]; }
        $conn = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, $db_port);
    } catch (\Throwable $e) {
        die("MySQL forbindelse fejlede: " . $e->getMessage());
    }

    if (!$conn) {
        die("MySQL forbindelse fejlede: " . mysqli_connect_error());
    }
    mysqli_set_charset($conn, "utf8mb4");
    // MySQL regner i samme tidszone som PHP: NOW() / CURRENT_TIMESTAMP og visningen af TIMESTAMP-kolonner
    @mysqli_query($conn, "SET time_zone = '" . date('P') . "'");
}

// Et tidspunkt databasen selv har skrevet (DEFAULT CURRENT_TIMESTAMP: login_log.login_time, audit_log.log_date,
// mail_log.sent_at, journal/expenses.created_at ...) - vist i lokal tid. SQLite skriver altid UTC; MySQL
// bruger allerede PHP's tidszone (SET time_zone ovenfor), så der er det uændret.
function db_ts_local($ts): string {
    $ts = (string)$ts;
    if ($ts === '' || !DB::is_sqlite()) return $ts;
    try { return (new DateTime($ts, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'); }
    catch (\Throwable $e) { return $ts; }
}
// Det modsatte: et lokalt tidspunkt (fx et filter "fra 2026-10-01 00:00:00") til sammenligning med sådan en kolonne
function db_ts_param(string $local): string {
    if (!DB::is_sqlite()) return $local;
    try { return (new DateTime($local))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
    catch (\Throwable $e) { return $local; }
}


// system_errors.log ligger i inc/data/ (beskyttet af inc/data/.htaccess).
ini_set('log_errors', 1);
// (testpakken logger ved siden af sin testdatabase - ellers fyldte hver testkørsel den rigtige fejllog med forventede fejl)
ini_set('error_log', $tc_test_db !== '' ? sys_get_temp_dir() . '/tinycash_test_errors.log' : __DIR__ . '/data/system_errors.log');
// Loggen roteres ved 5 MB (den forrige del gemmes som .1) - ellers voksede den uden grænse på webhotellet
$tc_err_log = (string)ini_get('error_log');
if ($tc_err_log !== '' && @filesize($tc_err_log) > 5 * 1048576) @rename($tc_err_log, $tc_err_log . '.1');

// Indstillingerne hentes én gang pr. forespørgsel; enhver skrivning til settings gennem DB-klassen glemmer dem igen
// (tc_settings_touched()). setting('nøgle', standard) giver standardværdien hvis nøglen mangler eller er tom.
function get_settings($conn) {
    if (isset($GLOBALS['tc_settings_cache'])) return $GLOBALS['tc_settings_cache'];
    $settings = [];
    $sql = "SELECT setting_key, setting_value FROM settings";
    $res = DB::query($conn, $sql);
    if ($res) {
        while ($row = DB::fetch_assoc($res)) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        // Brug DB-klassens metode i stedet for mysqli_free_result
        DB::free_result($res); 
        $GLOBALS['tc_settings_cache'] = $settings;      // (kun ved en vellykket læsning)
    }
    return $settings;
}
function setting(string $key, $default = '') {
    global $conn;
    $v = get_settings($conn)[$key] ?? null;
    return ($v === null || $v === '') ? $default : $v;
}
// Gem/slet én indstilling - den ene måde at skrive til settings på (før havde hver side sin egen: ON CONFLICT /
// ON DUPLICATE KEY / INSERT OR REPLACE / DELETE+INSERT). Med parametre; indstillings-cachen glemmes.
function setting_set($conn, string $key, $value): bool {
    $sql = DB::is_sqlite()
        ? "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value"
        : "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    $ok = DB::prepare_and_execute($conn, $sql, [$key, (string)$value]) !== false;
    tc_settings_forget();
    return $ok;
}
function setting_delete($conn, string $key): bool {
    $ok = DB::prepare_and_execute($conn, "DELETE FROM settings WHERE setting_key = ?", [$key]) !== false;
    tc_settings_forget();
    return $ok;
}
function tc_settings_forget(): void {
    unset($GLOBALS['tc_settings_cache']);
}
function tc_settings_touched($sql): void {
    // (kun en skrivning til selve settings-tabellen - før ryddede enhver skrivning med ordet "settings" i teksten cachen)
    if (isset($GLOBALS['tc_settings_cache']) && preg_match('/^\s*(?:INSERT(?:\s+OR\s+\w+)?\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+[`"]?settings\b/i', (string)$sql)) tc_settings_forget();
}

require_once __DIR__ . '/country.inc.php';      // landepakken (talformat, momssats, ...) - læses først når den bruges

// --- 6. INDSTILLINGER  ---
$global_settings = get_settings($conn);
$current_date_format = (!empty($global_settings['date_format'])) ? $global_settings['date_format'] : 'd.m.Y';
define('CONF_DATE_FORMAT', $current_date_format);
// Tidszonen pr. regnskab (Firmaindstillinger); ellers TIMEZONE i env.ini, ellers landepakkens
$tc_tz_set = trim((string)($global_settings['timezone'] ?? ''));
if ($tc_tz_set === '' && trim((string)($config['TIMEZONE'] ?? '')) === '') $tc_tz_set = (string)tc_country_pack('timezone', '');
if ($tc_tz_set !== '' && $tc_tz_set !== date_default_timezone_get() && in_array($tc_tz_set, timezone_identifiers_list(), true)) {
    date_default_timezone_set($tc_tz_set);
    // MySQL fik sin tidszone ved forbindelsen (ovenfor, før regnskabets/landepakkens var kendt) - ellers skrev NOW() og
    // DEFAULT CURRENT_TIMESTAMP fx dansk tid i et finsk eller grønlandsk regnskab
    if (!DB::is_sqlite() && $conn instanceof mysqli) @mysqli_query($conn, "SET time_zone = '" . date('P') . "'");
}

// SPROG-LOGIK ER FJERNET HERFRA. STYRES UDELUKKENDE AF AUTH.INC.PHP.

// Fortolker et beløb/antal skrevet af en bruger, uanset om det er skrevet med dansk (komma-decimal, evt.
// punktum-tusindtalsseparator, fx "1.500,00") eller engelsk/HTML5-number-notation (punktum-decimal, fx "1500.00"
// eller "1500").
// BAGGRUND: en tidligere rettelse erstattede blot komma med punktum (str_replace(',', '.', $s)) på en række
// beløbsfelter i hele projektet. Det retter "199,95" -> "199.95" korrekt, MEN gør det værre for et beløb der ER
// hævet til noget større og skrevet med fuld dansk tusindtals-formatering: "1.500,00" bliver til "1.500.00" (TO
// punktummer), og PHPs (float)-cast stopper simpelthen ved det FØRSTE ekstra punktum og returnerer 1.5 - altså et
// beløb der lige er hævet til 1500 kr endte som 1,50 kr efter gem.
// Antal eller stykpris på en dokumentlinje: kolonnerne er DECIMAL(12,2) - MySQL afrundede 0,125 stille til 0,13, mens
// SQLite gemte 0,125, så samme faktura fik to forskellige totaler (og en anden end skærmens forhåndsvisning).
// Afrundes nu ens på begge motorer; en ændret værdi tælles, så siden kan sige det (tc_rounded_lines_flash()).
function tc_line_num($raw): float {
    $v = parse_dk_number($raw);
    $r = round($v, 2);
    if (abs($r - $v) > 0.0000001) $GLOBALS['tc_rounded_lines'] = ($GLOBALS['tc_rounded_lines'] ?? 0) + 1;
    return $r;
}
function tc_rounded_lines_flash(): void {
    if (!empty($GLOBALS['tc_rounded_lines'])) flash(sprintf(lang('@%d quantity or price field(s) had more than 2 decimals and were rounded to 2 decimals.'), (int)$GLOBALS['tc_rounded_lines']), 'warning');
}
function parse_dk_number($s): float {
    // Mellemrum (også hårdt mellemrum) som tusindtalsseparator ("1 234,50" fra bankudtræk).
    $s = str_replace([' ', "\u{00A0}", "\u{202F}", "'"], '', trim((string)$s));
    if ($s === '') return 0.0;
    // Samme tegn flere gange kan kun være tusindtalsseparatoren ("1.234.567").
    if (substr_count($s, '.') > 1) $s = str_replace('.', '', $s);
    if (substr_count($s, ',') > 1) $s = str_replace(',', '', $s);
    $has_comma = strpos($s, ',') !== false;
    $has_dot   = strpos($s, '.') !== false;
    if ($has_comma && $has_dot) {
        // Begge tegn til stede - det der optræder SIDST er decimal-tegnet,
        // det andet er en tusindtalsseparator og fjernes.
        if (strrpos($s, ',') > strrpos($s, '.')) {
            $s = str_replace('.', '', $s);   // punktum var tusindtalsseparator
            $s = str_replace(',', '.', $s);  // komma er decimal-tegnet
        } else {
            $s = str_replace(',', '', $s);   // komma var tusindtalsseparator (fx "1,500.00")
        }
    } elseif ($has_comma) {
        // Kun komma til stede: decimaltegnet i lande med komma-decimal (Danmark), ellers tusindtalsseparatoren
        $s = tc_num_sep()[0] === '.' ? str_replace(',', '', $s) : str_replace(',', '.', $s);
    }
    // Kun punktum (eller intet separator-tegn) til stede: allerede gyldig
    // float-syntaks (matcher hvad en native <input type="number"> selv ville
    // sende), rør ikke ved den.
    return (float)$s;
}

// En gyldig kalenderdato i formatet åååå-mm-dd ("2026-02-31" afvises - strtotime gør den til 3. marts).
// En måned som ÅÅÅÅ-MM - også tastet i et tekstfelt (Firefox/Safari kender ikke type=month): "3-2026", "03/2026", "2026-3"
function tc_period_ym(string $s): string {
    $s = trim($s);
    if (preg_match('~^(\d{1,2})\s*[-/.]\s*(\d{4})$~', $s, $m)) return sprintf('%04d-%02d', (int)$m[2], (int)$m[1]);
    if (preg_match('~^(\d{4})\s*[-/.]\s*(\d{1,2})$~', $s, $m)) return sprintf('%04d-%02d', (int)$m[1], (int)$m[2]);
    return $s;
}
function tc_is_date($d): bool {
    $d = (string)$d;
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
}

// KONTROL AF INDTASTNINGER - fælles for alle formularer (i stedet for hver sin håndskrevne grænse).
// tc_num(): et gyldigt tal (dansk "1.234,56" eller "1234.56") inden for grænserne, ellers null. Tomt felt = null.
// parse_dk_number() alene gør "abc" til 0 og "250" til 250 - den afgør ikke om værdien er gyldig.
function tc_num($raw, ?float $min = null, ?float $max = null): ?float {
    $s = trim((string)$raw);
    if ($s === '' || !preg_match('/^[-+]?[0-9.,][0-9.,\s\x{00A0}\x{202F}\']*$/u', $s) || !preg_match('/[0-9]/', $s)) return null;
    // Et tusindtalsskilletegn skal stå i grupper af 3 cifre - "1.2.3" og "1.2,5" er tastefejl, ikke 123 og 12,5
    $t = str_replace([' ', "\u{00A0}", "\u{202F}", "'"], '', $s);
    $thou = (strpos($t, '.') !== false && strpos($t, ',') !== false) ? (strrpos($t, ',') > strrpos($t, '.') ? '.' : ',')
          : (substr_count($t, '.') > 1 ? '.' : (substr_count($t, ',') > 1 ? ',' : null));
    if ($thou !== null && !preg_match('/^[-+]?\d{1,3}(' . preg_quote($thou, '/') . '\d{3})+(' . preg_quote($thou === '.' ? ',' : '.', '/') . '\d*)?$/', $t)) return null;
    $n = parse_dk_number($s);
    if (!is_finite($n) || ($min !== null && $n < $min) || ($max !== null && $n > $max)) return null;
    return $n;
}
// Et BELØB fra et tekstfelt: med komma som decimaltegn er "9.000" og "1.250.000" tusindtal (et beløb har aldrig tre
// decimaler) - parse_dk_number() gav 9 og 1,25. Ikke til antal/timer fra et number-felt, der sender "1.125" for 1,125.
function parse_dk_money($s): float {
    $t = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim((string)$s));
    if (tc_num_sep()[0] === ',' && preg_match('/^[-+]?[1-9]\d{0,2}(\.\d{3})+$/', $t)) $t = str_replace('.', '', $t);
    return parse_dk_number($t);
}
function tc_money($raw, ?float $min = null, ?float $max = null): ?float {
    if (tc_num($raw) === null) return null;
    $n = parse_dk_money($raw);
    return (($min !== null && $n < $min) || ($max !== null && $n > $max)) ? null : $n;
}
// En procent (momssats, rabat): 0-100
function tc_pct($raw): ?float {
    return tc_num($raw, 0, 100);
}
// EAN-/GLN-lokationsnummer (13 cifre med GS1-kontrolciffer, fx en offentlig myndigheds e-faktura-adresse).
// Returnerer de 13 cifre, '' for tomt, null for ugyldigt.
function tc_ean($raw): ?string {
    $d = preg_replace('/[\s-]/', '', (string)$raw);
    if ($d === '') return '';
    if (!preg_match('/^\d{13}$/', $d)) return null;
    $sum = 0;
    for ($i = 0; $i < 12; $i++) $sum += (int)$d[$i] * ($i % 2 ? 3 : 1);
    return (10 - $sum % 10) % 10 === (int)$d[12] ? $d : null;
}
// Findes kontoen i kontoplanen? (en konto der er slået fra, findes stadig - den må bare ikke vælges i nye bilag)
// Resultatet før $date, der ikke er lukket ind på egenkapitalen (resultatkontienes samlede saldo før datoen, uden
// årsafslutning har den ikke været 0), og egenkapitalkontoen det hører til (den laveste) - til SAF-T-primo. [beløb, konto|0]
function saft_prior_result($conn, string $date): array {
    $d = DB::escape($conn, $date);
    $r = DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(l.amount), 0) FROM ledger l JOIN journal j ON j.jou_id = l.jou_id JOIN accounts a ON a.acc_id = l.acc_id
                                       WHERE a.acc_type IN ('income', 'expense') AND j.jou_date < '$d'"));
    $prior = round((float)($r[0] ?? 0), 2);
    if (abs($prior) < 0.005) return [0.0, 0];
    $eq = DB::fetch_row(DB::query($conn, "SELECT MIN(acc_id) FROM accounts WHERE acc_type = 'equity'"));
    return [$prior, (int)($eq[0] ?? 0)];
}

function tc_account_ok($conn, $acc_id): bool {
    $acc_id = (int)$acc_id;
    return $acc_id > 0 && (bool)DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = $acc_id"));
}
// Et aktivt projekt (eller $keep_id: det projekt posten allerede har, selv om det er afsluttet). 0 = intet projekt = ok.
function tc_project_ok($conn, $proj_id, int $keep_id = 0): bool {
    $proj_id = (int)$proj_id;
    return $proj_id <= 0 || (bool)DB::fetch_assoc(DB::query($conn, "SELECT proj_id FROM projects WHERE proj_id = $proj_id AND (is_active = 1 OR proj_id = $keep_id)"));
}
// Projektet på et NYT dokument dannet af et andet (kopi, tilbud -> faktura, fast faktura): kun et aktivt projekt følger
// med som SQL-værdi, ellers 'NULL' - et afsluttet projekt fik ellers ny omsætning hver måned
function tc_new_doc_proj_sql($conn, $proj_id): string {
    $p = (int)$proj_id;
    return ($p > 0 && tc_project_ok($conn, $p)) ? (string)$p : 'NULL';
}
// En kunde der findes og ikke ligger i papirkurven (eller $keep_id: den kunde posten allerede har)
function tc_customer_ok($conn, $cust_id, int $keep_id = 0): bool {
    $cust_id = (int)$cust_id;
    if ($cust_id <= 0) return false;
    $trash = db_has_column($conn, 'customers', 'deleted_at') ? " AND (deleted_at IS NULL OR cust_id = $keep_id)" : '';
    return (bool)DB::fetch_assoc(DB::query($conn, "SELECT cust_id FROM customers WHERE cust_id = $cust_id$trash"));
}

// Fakturastatus som tekst på brugerens sprog. Status gemmes som et lille engelsk ord (draft/sent/paid/credit/
// credited); lang('@' . strtoupper($s)) fandt kun @DRAFT, så listen viste "KLADDE" ved siden af SENT/PAID, og
// lang('@' . ucfirst('credit')) gav bogføringsordet "Kredit" i stedet for "Kreditnota".
function tc_invoice_status_label(?string $status): string {
    $keys = ['draft' => '@Draft', 'sent' => '@Sent', 'paid' => '@Paid', 'credit' => '@Credit Note',
             'credited' => '@Credited', 'cancelled' => '@Cancelled'];
    $s = strtolower(trim((string)$status));
    return isset($keys[$s]) ? lang($keys[$s]) : htmlspecialchars(ucfirst($s));
}

// Et kort fingeraftryk af en brugers kodeords-hash (gemt i sessionen ved login; ændres kodeordet, passer det ikke længere)
function tc_pw_fingerprint(string $hash): string { return $hash === '' ? '' : substr(hash('sha256', $hash), 0, 16); }

// Regnskabsåret (fiscal_years) der indeholder $date - ellers kalenderåret. [start, slut]. Rapporternes standardperiode:
// date('Y-01-01') var forkert for et forskudt regnskabsår (fx 1/7-30/6)
function tc_fiscal_year_bounds($conn, ?string $date = null): array {
    $date = $date ?? date('Y-m-d');
    if (db_has_table($conn, 'fiscal_years')) {
        $d = DB::escape($conn, $date);
        $r = DB::fetch_assoc(DB::query($conn, "SELECT start_date, end_date FROM fiscal_years WHERE start_date <= '$d' AND end_date >= '$d' ORDER BY start_date DESC LIMIT 1"));
        if ($r && tc_is_date((string)$r['start_date'])) return [(string)$r['start_date'], (string)$r['end_date']];
        // Ikke oprettet endnu (det nye år oprettes først ved lukningen af det gamle): det nærmeste kendte regnskabsår
        // forskudt hele år - ellers blev 1/7-31/12 i et forskudt år regnet som en del af kalenderåret
        if ($fy = tc_fiscal_year_extrapolate($conn, $date)) return $fy;
    }
    return [substr($date, 0, 4) . '-01-01', substr($date, 0, 4) . '-12-31'];
}
// Det regnskabsår der indeholder $date, udledt af det nærmeste oprettede år (samme start-dag, hele år frem/tilbage), eller null
function tc_fiscal_year_extrapolate($conn, string $date): ?array {
    $d = DB::escape($conn, $date);
    $r = DB::fetch_assoc(DB::query($conn, "SELECT start_date FROM fiscal_years WHERE start_date <= '$d' ORDER BY start_date DESC LIMIT 1"))
      ?: DB::fetch_assoc(DB::query($conn, "SELECT start_date FROM fiscal_years ORDER BY start_date ASC LIMIT 1"));
    $s = substr((string)($r['start_date'] ?? ''), 0, 10);
    if (!tc_is_date($s) || substr($s, 5) === '01-01') return null;      // (et kalenderår giver samme svar som standarden)
    $y = (int)substr($date, 0, 4);
    $start = $y . substr($s, 4);
    if ($start > $date) $start = ($y - 1) . substr($s, 4);
    if (!tc_is_date($start)) return null;      // (29/2 som startdag)
    return [$start, date('Y-m-d', strtotime("$start +1 year -1 day"))];
}
// Regnskabsåret "$year" = det regnskabsår der slutter i $year (1/7/2025-30/6/2026 er 2026); ellers kalenderåret
function tc_fiscal_year_of($conn, int $year): array {
    if (db_has_table($conn, 'fiscal_years')) {
        $r = DB::fetch_assoc(DB::query($conn, "SELECT start_date, end_date FROM fiscal_years WHERE end_date >= '$year-01-01' AND end_date <= '$year-12-31' ORDER BY end_date DESC LIMIT 1"));
        if ($r && tc_is_date((string)$r['start_date']) && tc_is_date((string)$r['end_date'])) return [(string)$r['start_date'], (string)$r['end_date']];
        // (ikke oprettet endnu: regnskabsåret der slutter i $year, udledt af de oprettede år)
        if ($fy = tc_fiscal_year_extrapolate($conn, "$year-12-31")) {
            if ((int)substr($fy[1], 0, 4) === $year) return $fy;
            if ($fy2 = tc_fiscal_year_extrapolate($conn, ($year - 1) . "-12-31")) if ((int)substr($fy2[1], 0, 4) === $year) return $fy2;
        }
    }
    return ["$year-01-01", "$year-12-31"];
}
// Årsvalg til lange lister (hovedbog, udgifter): ?year=<regnskabsårets slutår> eller 'all', ellers det igangværende
// regnskabsår - hele historikken på én side blev flere MB HTML. Returnerer [fra|null, til|null, valgt, valgmuligheder].
function tc_list_year_filter($conn, ?string $first_date, ?string $last_date): array {
    $fy_year = fn(?string $d) => tc_is_date(substr((string)$d, 0, 10)) ? (int)substr(tc_fiscal_year_bounds($conn, substr((string)$d, 0, 10))[1], 0, 4) : null;
    $cur  = (int)substr(tc_fiscal_year_bounds($conn)[1], 0, 4);
    $high = max($cur, $fy_year($last_date) ?? $cur);
    $low  = min($cur, $fy_year($first_date) ?? $cur);
    $opts = [];
    for ($y = $high; $y >= $low; $y--) $opts[(string)$y] = (string)$y;
    $opts['all'] = lang('@All Time');
    $raw = (string)($_GET['year'] ?? '');
    $sel = isset($opts[$raw]) ? $raw : (string)$cur;
    if ($sel === 'all') return [null, null, $sel, $opts];
    [$from, $to] = tc_fiscal_year_of($conn, (int)$sel);
    return [$from, $to, $sel, $opts];
}

// Tal i landets format (landepakkens number.dec/thou - i Danmark 1.234,56). fmt_dk(): til visning.
// fmt_dk_input(): til et inputfelt eller en CSV-celle, uden tusindtalsseparator (1234,56) - læses igen af
// parse_dk_number() og af landets Excel. Maskinformat (OIOUBL/XML, 1234.56) er stadig number_format($n, 2, '.', '').
function fmt_dk($n, int $dec = 2): string {
    [$d, $t] = tc_num_sep();
    return number_format((float)$n, $dec, $d, $t);
}
// En sats/procent uden overflødige nuller: 25 -> "25", 12.5 -> "12,5". (fmt_dk($rate, 0) viste 12,5 % som "13 %")
function fmt_pct($n): string {
    return rtrim(rtrim(fmt_dk($n, 2), '0'), tc_num_sep()[0]);
}
function fmt_dk_input($n, int $dec = 2): string {
    return number_format((float)$n, $dec, tc_num_sep()[0], '');
}

// Findes tabellen/kolonnen (er migrationen kørt)? Begge motorer, uden fejl hvis tabellen mangler. Kolonnelisten
// huskes pr. forespørgsel - en side der selv ændrer en tabel undervejs, kalder db_schema_forget($table) bagefter.
function db_table_columns($conn, string $table): array {
    $cache = &$GLOBALS['tc_schema_cache'];
    $key = strtolower($table);
    if (isset($cache[$key])) return $cache[$key];
    $cols = [];
    if (preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        $res = DB::is_sqlite()
            ? @DB::query($conn, "PRAGMA table_info($table)")
            : @DB::query($conn, "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'");
        if ($res) while ($row = DB::fetch_assoc($res)) $cols[] = strtolower((string)($row['name'] ?? $row['NAME'] ?? ''));
    }
    return $cache[$key] = $cols;
}
function db_has_table($conn, string $table): bool {
    return db_table_columns($conn, $table) !== [];
}
function db_has_column($conn, string $table, string $column): bool {
    return in_array(strtolower($column), db_table_columns($conn, $table), true);
}
// Findes indekset? (tabellen skal findes - på SQLite er indeksnavnet globalt)
function tc_index_exists($conn, string $table, string $name): bool {
    if (!db_has_table($conn, $table) || !preg_match('/^[A-Za-z0-9_]+$/', $table . $name)) return false;
    if (DB::is_sqlite()) {
        $res = DB::query($conn, "SELECT name FROM sqlite_master WHERE type = 'index' AND name = '$name'");
    } else {
        $res = DB::query($conn, "SELECT INDEX_NAME FROM information_schema.STATISTICS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND INDEX_NAME = '$name'");
    }
    return (bool)($res && DB::fetch_assoc($res));
}
// Saldoen på en konto i hovedbogen (alle datoer)
function acc_balance($conn, int $acc_id): float {
    $r = DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(amount), 0) FROM ledger WHERE acc_id = $acc_id"));
    return round((float)($r[0] ?? 0), 2);
}
// En CSV-celle der starter med =, +, - eller @, får et anførselstegn foran, så Excel/LibreOffice aldrig læser
// fritekst som en formel (CSV-injektion). Kun strenge - tal er upåvirkede.
function csv_safe($v) {
    if (!is_string($v) || $v === '') return $v;
    return (strpbrk($v[0], '=+-@') !== false) ? "'" . $v : $v;
}
function db_schema_forget(?string $table = null): void {
    if ($table === null) $GLOBALS['tc_schema_cache'] = [];
    else unset($GLOBALS['tc_schema_cache'][strtolower($table)]);
}

// Oversætter en bruger-rolle (users.user_role - "admin"/"accountant"/"user", valgt i
// user_create.php/user_edit.php's "Rolle"-dropdown) til det numeriske adgangsniveau (users.user_level, 1-3), som
// ALT sidespecifikt $rLev-tjek i inc/auth.inc.php reelt gatekeeper på - IKKE user_role direkte.
// BAGGRUND: user_role og user_level er to helt uafhængige kolonner i users-tabellen, og INTET sted i koden har
// nogensinde holdt dem synkroniseret - hverken user_create.php (INSERT satte kun user_role, user_level faldt til
// kolonnens standard på 1) eller user_edit.php (UPDATE satte også kun user_role, rørte aldrig user_level på en
// eksisterende bruger). Den ENESTE konto der nogensinde har fået begge sat korrekt er bootstrap-adminkontoen fra
// init_demo_data.php, som sætter dem direkte i et enkelt DB::insert-kald - derfor er dette hul aldrig blevet
// opdaget af nogen af denne sessions mange adgangskontrol-tests, som alle brugte netop den konto.
function role_to_level(string $role): int {
    return ['admin' => 3, 'accountant' => 2, 'user' => 1][$role] ?? 1;
}

// Momskontoen $acc + de konti den har AFLØST ved et skift til standardkontoplanen (slukket, std_ref_id = $acc) -
// som SQL-liste til "l.acc_id IN (...)". Efter et skift midt i en periode manglede momsen der var bogført på den
// gamle konto før skiftet, og skiftets saldooverførsel blev talt med som årets moms på den nye konto.
function tc_vat_acc_list($conn, int $acc): string {
    $has_status = db_has_column($conn, 'accounts', 'acc_status');
    $ids = [$acc];
    $st  = $has_status ? " AND acc_status = 'off'" : '';
    $res = DB::query($conn, "SELECT acc_id FROM accounts WHERE std_ref_id = $acc AND acc_id <> $acc$st");
    if ($res) while ($r = DB::fetch_row($res)) $ids[] = (int)$r[0];
    return implode(',', array_unique($ids));
}

// Den konto en bogføringsrolle (conf_acc_*) reelt bruger, hvis den findes i kontoplanen - ellers 0. Til de gamle
// "opret konto NNNN"-migreringer: efter en kontoplan fra setup_chart.php eller et skift til standardkontoplanen er
// rollen dækket af en anden konto, og den faste konto må ikke oprettes oven i (3000 er fx et standardnummer).
function tc_role_account($conn, string $key, int $default): int {
    $v = get_settings($conn)[$key] ?? '';
    $acc = (int)($v !== '' ? $v : $default);
    return ($acc > 0 && DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = $acc"))) ? $acc : 0;
}
// Første egenkapitalkonto i kontoplanen (årsafslutningen) - 0 hvis ingen
function tc_equity_account($conn): int {
    $r = DB::fetch_row(DB::query($conn, "SELECT MIN(acc_id) FROM accounts WHERE acc_type = 'equity'"));
    return (int)($r[0] ?? 0);
}

// Antal hele kalenderdage fra $from til $to (negativt hvis $to ligger før) - kun datodelen tæller, så skiftet til
// sommertid (et døgn på 23 timer) ikke giver en dag for lidt.
function days_between($from, $to): int {
    $f = DateTime::createFromFormat('!Y-m-d', substr((string)$from, 0, 10));
    $t = DateTime::createFromFormat('!Y-m-d', substr((string)$to, 0, 10));
    if (!$f || !$t) return 0;
    return (int)$f->diff($t)->format('%r%a');
}

// Ligger datoen i en låst periode (på eller før accounting_lock_date)? Låsedatoen kommer fra den cachede get_settings()
// (ryddes ved enhver skrivning til settings) - før én databaseforespørgsel pr. kald, også i løkker over bilag og banklinjer.
function is_date_locked($conn, $date) {
    $lock_date = (string)(get_settings($conn)['accounting_lock_date'] ?? '');
    return $lock_date !== '' && strtotime((string)$date) <= strtotime($lock_date);
}

/* ==========================================================================
   DB::num_rows() på SQLite: PDO (som SQLite bruger) har ingen pålidelig "tæl rækker uden at
   forbruge dem"-funktion for SELECT, i modsætning til MySQLi, som som
   standard bufrer hele resultatet med det samme (så num_rows() OG en
   efterfølgende fetch_assoc() begge virker på samme resultat). Det er netop
   dette MySQLi-mønster - num_rows() efterfulgt af fetch_assoc() på samme
   variabel - som bruges 14+ steder i projektet.

   Løsningen er denne lille wrapper-klasse: for SQLite SELECT-forespørgsler
   hentes ALLE rækker øjeblikkeligt ind i et PHP-array (ligesom MySQLi gør
   internt), så både optælling og efterfølgende, gentagen rækkehentning
   virker korrekt - uden at ændre opførslen for MySQL-installationer eller
   for ikke-SELECT-forespørgsler (INSERT/UPDATE/DELETE) på SQLite.
   ========================================================================== */
class SQLiteBufferedResult {
    private $rows;
    private $pointer = 0;
    private $count;

    public function __construct(array $rows) {
        $this->rows = $rows;
        $this->count = count($rows);
    }

    public function fetch($mode = 'assoc') {
        if ($this->pointer >= $this->count) return false;
        $row = $this->rows[$this->pointer];
        $this->pointer++;
        if ($mode === 'num') {
            return array_values($row);
        } elseif ($mode === 'both') {
            return array_merge($row, array_values($row));
        }
        return $row; // 'assoc'
    }

    public function numRows() {
        return $this->count;
    }
}

class DB {
    // Fejlede den seneste DB::query()? En fejlet INSERT efterlod på SQLite lastInsertId() fra en TIDLIGERE indsættelse -
    // insert_id() gav så et gammelt journal-id, og posteringslinjerne kom på et andet, allerede bogført bilag
    private static bool $last_failed = false;
    public static function is_sqlite() {
        global $db_type;
        return ($db_type === 'sqlite');
    }
    public static function query($conn, $sql) {
        global $pdo, $db_type;
        // En strukturændring gør den huskede kolonneliste (db_table_columns()) forældet
        if (preg_match('/^\s*(ALTER|CREATE|DROP|RENAME)\s+TABLE/i', (string)$sql)) $GLOBALS['tc_schema_cache'] = [];
        tc_settings_touched($sql);
        self::$last_failed = true;
        try {
            if ($db_type === 'sqlite') {
                $stmt = $pdo->query($sql);
                if ($stmt === false) return false;
                self::$last_failed = false;
                // Kun SELECT-forespørgsler bufres til et array (se klassen
                // ovenfor) - INSERT/UPDATE/DELETE returnerer stadig det rå
                // PDOStatement-objekt som hidtil, uændret opførsel.
                if (preg_match('/^\s*SELECT/i', $sql)) {
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    return new SQLiteBufferedResult($rows);
                }
                return $stmt;
            } else {
                self::$stmt_affected = null;
                $r = mysqli_query($conn, $sql);
                self::$last_failed = ($r === false);
                return $r;
            }
        } catch (Exception $e) {
            // Vi returnerer false, men vi logger fejlen, så du kan se den i logfilen
            error_log("DB Query Suppressed Error: " . $e->getMessage() . " | SQL: " . $sql);
            return false;
        }
    }
    // Tilføj denne metode inde i din DB klasse i inc/db_connect.inc.php
    public static function error($conn) {
        global $db_type, $pdo;
        if ($db_type === 'sqlite') {
            return $pdo->errorInfo()[2] ?? 'Unknown SQLite error';
        } else {
            return mysqli_error($conn);
        }
    }
    // fetch_assoc/fetch_row/num_rows/free_result tjekkede FØR ikke om $result
    // overhovedet var et gyldigt resultat, før de kaldte ->fetch()/mysqli_*()
    // på det. En fejlet DB::query() (fx pga. en manglende tabel/kolonne -
    // typisk på en installation hvor create_all_tables.php/migrationer ikke
    // er kørt) returnerer false, og false->fetch() er et PHP fatal error
    // ("Call to a member function fetch() on bool") i stedet for en pæn
    // fejl. Ramte reelt en bruger på en anden installation (invoice_view.php
    // via layout_settings). Guard tilføjet alle fire steder.
    public static function fetch_assoc($result) {
        global $db_type;
        if ($result === false || $result === null || $result === true) return false;      // (true = en skrivning uden resultatsæt)
        if ($result instanceof SQLiteBufferedResult) return $result->fetch('assoc');
        return ($db_type === 'sqlite') ? $result->fetch(PDO::FETCH_ASSOC) : mysqli_fetch_assoc($result);
    }
    public static function fetch_row($result) {
        global $db_type;
        if ($result === false || $result === null || $result === true) return false;      // (true = en skrivning uden resultatsæt)
        if ($result instanceof SQLiteBufferedResult) return $result->fetch('num');
        return ($db_type === 'sqlite') ? $result->fetch(PDO::FETCH_NUM) : mysqli_fetch_row($result);
    }
    // Denne metode er den, der fejler lige nu. Sørg for den står præcis sådan her:
    public static function free_result($result) {
        global $db_type;
        if ($result === false || $result === null) return;
        if ($result instanceof SQLiteBufferedResult) return; // rent PHP-array, intet at frigøre
        if ($db_type !== 'sqlite') {
            mysqli_free_result($result);
        }
        // Hvis det er sqlite, gør vi ingenting (derfor fejler den ikke)
    }
    public static function insert($conn, $table, $data) {
            global $db_type;
            if ($table === 'settings') tc_settings_forget();
            self::$stmt_affected = null;
            $keys = array_keys($data);
            $fields = implode(", ", $keys);
            // Lav pladsholdere: SQLite/PDO bruger '?', MySQLi bruger '?' (hvis vi bruger prepared statements)
            $placeholders = implode(", ", array_fill(0, count($data), "?"));
            $sql = "INSERT INTO $table ($fields) VALUES ($placeholders)";
            self::$last_failed = true;
            if ($db_type === 'sqlite') {
                global $pdo;
                $stmt = $pdo->prepare($sql);
                $ok = $stmt->execute(array_values($data));
                self::$last_failed = !$ok;
                return $ok;
            } else {
                $stmt = mysqli_prepare($conn, $sql);
                if (!$stmt) return false;
                // Generer types-string (f.eks. "sss" for 3 strenge)
                $types = str_repeat("s", count($data));
                mysqli_stmt_bind_param($stmt, $types, ...array_values($data));
                $ok = mysqli_stmt_execute($stmt);
                self::$last_failed = !$ok;
                return $ok;
            }
        }
    // Denne metode gør, at du kan bruge samme kode til både MySQL og SQLite
    public static function prepare_and_execute($conn, $sql, $params = []) {
        global $pdo, $db_type;
        tc_settings_touched($sql);
        self::$last_failed = true;
        if ($db_type === 'sqlite') {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            self::$last_failed = false;
            return $stmt;
        } else {
            $stmt = mysqli_prepare($conn, $sql);
            if (!$stmt) return false;
            // Her forenkler vi: Vi antager kun strenge for nu, eller du kan udvide
            $types = str_repeat("s", count($params));
            if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
            if (!mysqli_stmt_execute($stmt)) return false;
            // En UPDATE/DELETE/INSERT har intet resultatsæt - mysqli_stmt_get_result() giver da false, også når den lykkedes.
            // Alle "claim"-mønstre (if (!$claim || DB::affected_rows(...) < 1)) fejlede derfor altid på MySQL: en udgift
            // kunne ikke betales, et tilbud ikke skifte status osv. Som på SQLite: noget sandt ved succes.
            // (antallet tages fra statementet - mysqli_affected_rows($conn) giver -1 efter et prepared statement på PHP 8.5)
            self::$last_failed = false;
            self::$stmt_affected = (int)mysqli_stmt_affected_rows($stmt);
            $res = mysqli_stmt_get_result($stmt);
            return ($res === false && mysqli_stmt_errno($stmt) === 0) ? true : $res;
        }
    }
    public static function num_rows($result) {
        global $db_type;
        if ($result === false || $result === null || $result === true) return 0;
        if ($result instanceof SQLiteBufferedResult) return $result->numRows();
        if ($db_type === 'sqlite') {
            // Fallback for evt. resultater der ikke gik gennem DB::query()
            // (fx et rå PDOStatement fra prepare_and_execute) - dette bør
            // normalt ikke ramme SELECT-tilfælde længere, jf. rettelsen ovenfor.
            return ($result) ? 1 : 0;
        } else {
            return mysqli_num_rows($result);
        }
    }
    // NYT: Transaktionsstøtte - kræves af expense_actions.php (og ethvert andet sted, der skal garantere flere
    // sammenhørende opdateringer enten lykkes helt eller fortrydes helt, fx annullering af en bogført udgift +
    // synkronisering af journalen i samme operation).
    // Indlejring: en bogføringsfunktion kan selv starte en transaktion, også når kalderen allerede har en - den inderste
    // bliver et SAVEPOINT (begge motorer), så den kan rulles tilbage alene, og kun den yderste committer rigtigt.
    private static int $tx_depth = 0;
    public static function begin_transaction($conn) {
        global $pdo, $db_type;
        if (self::$tx_depth > 0) {
            self::exec_raw($conn, 'SAVEPOINT tc_sp' . self::$tx_depth);
            self::$tx_depth++;
            return true;
        }
        $ok = ($db_type === 'sqlite') ? $pdo->beginTransaction() : mysqli_begin_transaction($conn);
        if ($ok) self::$tx_depth = 1;
        return $ok;
    }
    public static function commit($conn) {
        global $pdo, $db_type;
        if (self::$tx_depth > 1) {
            self::$tx_depth--;
            self::exec_raw($conn, 'RELEASE SAVEPOINT tc_sp' . self::$tx_depth);
            return true;
        }
        self::$tx_depth = 0;
        return ($db_type === 'sqlite') ? $pdo->commit() : mysqli_commit($conn);
    }
    public static function rollback($conn) {
        global $pdo, $db_type;
        if (self::$tx_depth > 1) {
            self::$tx_depth--;
            self::exec_raw($conn, 'ROLLBACK TO SAVEPOINT tc_sp' . self::$tx_depth);
            self::exec_raw($conn, 'RELEASE SAVEPOINT tc_sp' . self::$tx_depth);
            return true;
        }
        self::$tx_depth = 0;
        if ($db_type === 'sqlite') return $pdo->inTransaction() ? $pdo->rollBack() : false;
        return mysqli_rollback($conn);
    }
    public static function in_transaction(): bool {
        return self::$tx_depth > 0;
    }
    // Kører $fn i en transaktion (indlejret = savepoint): alt eller intet. Returnerer $fn's værdi; en fejl ruller tilbage og
    // kastes videre. Brug den i enhver funktion der skriver et bilag (journal + ledger + evt. følgetabeller).
    public static function transaction($conn, callable $fn) {
        self::begin_transaction($conn);
        try {
            $result = $fn();
            self::commit($conn);
            return $result;
        } catch (\Throwable $e) {
            self::rollback($conn);
            throw $e;
        }
    }
    private static function exec_raw($conn, string $sql): void {
        global $pdo, $db_type;
        if ($db_type === 'sqlite') $pdo->exec($sql); else mysqli_query($conn, $sql);
    }
    public static function prepare($conn, $sql) {
        global $pdo, $db_type;
        tc_settings_touched($sql);
        return ($db_type === 'sqlite') ? $pdo->prepare($sql) : mysqli_prepare($conn, $sql);
    }
    public static function fetch_array($result) {
        global $db_type;
        if ($result instanceof SQLiteBufferedResult) return $result->fetch('both');
        return ($db_type === 'sqlite') ? $result->fetch(PDO::FETCH_BOTH) : mysqli_fetch_array($result);
    }
    public static function update($conn, $table, $data, $where_field, $where_value) {
        global $db_type;
        if ($table === 'settings') tc_settings_forget();
        self::$stmt_affected = null;
        $fields = "";
        foreach (array_keys($data) as $key) {
            $fields .= "$key = ?, ";
        }
        $fields = rtrim($fields, ", ");
        $sql = "UPDATE $table SET $fields WHERE $where_field = ?";
        $params = array_values($data);
        $params[] = $where_value; // Tilføj WHERE-værdien til sidst
        if ($db_type === 'sqlite') {
            global $pdo;
            $stmt = $pdo->prepare($sql);
            return $stmt->execute($params);
        } else {
            $stmt = mysqli_prepare($conn, $sql);
            if (!$stmt) return false;
            $types = str_repeat("s", count($params));
            mysqli_stmt_bind_param($stmt, $types, ...$params);
            return mysqli_stmt_execute($stmt);
        }
    }
    public static function dump_to_sql($conn) {
        global $db_type, $pdo;
        $sqlDump = "-- TinyCash System Dump - Type: $db_type - Date: " . date('Y-m-d H:i:s') . "\n\n";
        if ($db_type === 'sqlite') {
            $res = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            foreach ($res as $row) {
                $table = $row['name'];
                $createRes = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'");
                $create = $createRes->fetch();
                $sqlDump .= $create['sql'] . ";\n";
                $data = $pdo->query("SELECT * FROM \"$table\"");
                $data->setFetchMode(PDO::FETCH_ASSOC);
                foreach ($data as $item) {
                    // Nu indeholder $item kun kolonnenavne, og array_values() vil kun returnere data én gang
                    // Tekst i enkelte anførselstegn (SQL-standarden): "..." er et navn og godtages kun af SQLite i en
                    // kompatibilitetstilstand (DQS), som SQLite anbefaler at bygge uden - så kunne dumpet ikke gendannes
                    $vals = array_map(function($v) use ($pdo) {
                        return is_null($v) ? 'NULL' : $pdo->quote((string)$v);
                    }, array_values($item));
                    $sqlDump .= "INSERT INTO \"$table\" VALUES (" . implode(", ", $vals) . ");\n";
                }
                $sqlDump .= "\n";
            }
            // Triggere (fx den append-only-beskyttelse migrate_append_only_ledger.php
            // opretter på journal/ledger) manglede FØR helt i dumpet - en gendannelse
            // (backup_restore_worker.php: DROP TABLE + reimport) ville derfor stille
            // fjerne beskyttelsen igen, selvom selve tabellerne kom tilbage korrekt.
            // Fundet ved samme arbejde som selve append-only-triggerne blev tilføjet.
            // Indeksene manglede også - efter en gendannelse var bl.a. de unikke indeks væk (webbutikkens ordre-id, så en
            // genfremsendt ordre blev bogført to gange, og varenummeret). (sql er NULL for SQLite's egne autoindeks.)
            $idxRes = $pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL AND name NOT LIKE 'sqlite_%'");
            foreach ($idxRes as $idx) $sqlDump .= $idx['sql'] . ";\n";
            $trigRes = $pdo->query("SELECT sql FROM sqlite_master WHERE type='trigger'");
            foreach ($trigRes as $trig) {
                if (!empty($trig['sql'])) $sqlDump .= $trig['sql'] . ";\n";
            }
        } else {
            $res = mysqli_query($conn, "SHOW TABLES");
            while ($row = mysqli_fetch_row($res)) {
                $table = $row[0];
                $createRes = mysqli_query($conn, "SHOW CREATE TABLE `$table`");
                $create = mysqli_fetch_row($createRes);
                $sqlDump .= "\n" . $create[1] . ";\n";
                $data = mysqli_query($conn, "SELECT * FROM `$table`");
                while ($item = mysqli_fetch_assoc($data)) {
                    $vals = array_map(function($v) use ($conn) { return is_null($v) ? 'NULL' : '"' . mysqli_real_escape_string($conn, $v) . '"'; }, array_values($item));
                    $sqlDump .= "INSERT INTO `$table` VALUES(" . implode(",", $vals) . ");\n";
                }
            }
            // Samme begrundelse som SQLite-grenen ovenfor - triggere manglede FØR i dumpet.
            $trigRes = mysqli_query($conn, "SHOW TRIGGERS");
            if ($trigRes) {
                while ($trig = mysqli_fetch_assoc($trigRes)) {
                    $createTrig = mysqli_query($conn, "SHOW CREATE TRIGGER `" . $trig['Trigger'] . "`");
                    if ($createTrig) {
                        $ct = mysqli_fetch_assoc($createTrig);
                        if (!empty($ct['SQL Original Statement'])) $sqlDump .= "\n" . $ct['SQL Original Statement'] . ";\n";
                    }
                }
            }
        }
        return $sqlDump;
    }
    // Kun DB-STRUKTUR (CREATE TABLE m.m.), ingen data. Bruges af program-backup,
    // hvor det er skemaet - ikke regnskabsdataene - der skal kunne rulles tilbage
    // sammen med koden. Cross-engine som dump_to_sql().
    public static function dump_schema($conn) {
        global $db_type, $pdo;
        $out = "-- TinyCash Schema (structure only) - Type: $db_type - Date: " . date('Y-m-d H:i:s') . "\n\n";
        if ($db_type === 'sqlite') {
            $res = $pdo->query("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY CASE type WHEN 'table' THEN 1 WHEN 'index' THEN 2 ELSE 3 END");
            foreach ($res as $row) {
                $out .= $row['sql'] . ";\n";
            }
        } else {
            $res = mysqli_query($conn, "SHOW TABLES");
            while ($row = mysqli_fetch_row($res)) {
                $table   = $row[0];
                $created = mysqli_fetch_row(mysqli_query($conn, "SHOW CREATE TABLE `$table`"));
                $out .= "\n" . $created[1] . ";\n";
            }
        }
        return $out;
    }
    // Tilføj denne til din DB klasse i inc/db_connect.inc.php
    public static function escape($conn, $string) {
        global $db_type, $pdo;
        if ($db_type === 'sqlite') {
            return str_replace("'", "''", $string); // SQLite escape
        } else {
            return mysqli_real_escape_string($conn, $string); // MySQLi escape
        }
    }
    // Alias for escape(): mange kaldesteder (expense_edit, bank_import, vat_save,
    // auto_backup m.fl.) bruger MySQLi-navnet real_escape_string(). Uden dette gav
    // de "Call to undefined method DB::real_escape_string()". Håndterer både
    // MySQL og SQLite via escape().
    public static function real_escape_string($conn, $string) {
        return self::escape($conn, $string);
    }
    // Tilføj denne til din DB klasse i inc/db_connect.inc.php
    public static function insert_id($conn) {
        global $db_type, $pdo;
        if (self::$last_failed) return 0;      // (den seneste forespørgsel fejlede - intet nyt id, ikke et gammelt)
        if ($db_type === 'sqlite') {
            return $pdo->lastInsertId();
        } else {
            return mysqli_insert_id($conn);
        }
    }
    // Antal rækker, DENNE forespørgsel ændrede - til kapløb ("UPDATE ... WHERE <forventet gammel tilstand>"): en
    // SELECT bagefter viser kun sluttilstanden, ikke hvem der satte den.
    public static function affected_rows($conn, $result = null) {
        global $db_type;
        if ($db_type === 'sqlite') {
            return ($result instanceof PDOStatement) ? $result->rowCount() : 0;
        } else {
            return ($result === true && self::$stmt_affected !== null) ? self::$stmt_affected : mysqli_affected_rows($conn);
        }
    }
    private static ?int $stmt_affected = null;      // (kun sat af den seneste prepare_and_execute - DB::query() nulstiller)
    public static function stmt_bind_param(&$stmt, $types, ...$params) {
        global $db_type;
        if ($db_type !== 'sqlite') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        // SQLite kræver ikke bind_param, da vi binder direkte i execute()
    }
    public static function stmt_execute($stmt, $params = []) {
        global $db_type;
        if ($db_type === 'sqlite') {
            // SQLite: Send parametre med direkte i execute
            return $stmt->execute($params);
        } else {
            // MySQL: Parametre er allerede bundet via bind_param
            return mysqli_stmt_execute($stmt);
        }
    }
}

// Mappe pr. regnskab ('' eller '<regnskabs-id>/') til fakturaarkiv, e-fakturaer og SAF-T - alle regnskaber starter
// deres nummerserie samme sted.
function tc_account_storage_subdir(): string {
    $id = (string)($_SESSION['account_id'] ?? '');
    if ($id === '' || !function_exists('account_list')) return '';
    $all = account_list(true);
    if (count($all) < 2 || (string)($all[0]['id'] ?? '') === $id) return '';
    $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    return $safe !== '' ? $safe . '/' : '';
}
// Backupfiler i den fælles backups/-mappe bærer regnskabets id (også det første regnskabs), så hvert regnskab kun ser
// sine egne: tc_backup_name('FULL_BACKUP', '2026-11-24_...zip') -> FULL_BACKUP_<regnskab>_2026-11-24_....zip.
// Uden regnskabsregister (klassisk installation med én database) er navnene som før.
function tc_backup_tag(): string {
    $id = (string)($_SESSION['account_id'] ?? '');
    if ($id === '' || !function_exists('account_list') || !account_list(true)) return '';
    return preg_replace('/[^A-Za-z0-9_-]/', '', $id);
}
function tc_backup_name(string $prefix, string $rest): string {
    $t = tc_backup_tag();
    return $prefix . '_' . ($t !== '' ? $t . '_' : '') . $rest;
}
// Hører backupfilen til det aktuelle regnskab? Ældre filer uden regnskabs-id tilhører det første regnskab.
function tc_backup_is_mine(string $file): bool {
    $b = basename($file);
    $t = tc_backup_tag();
    if ($t === '') return true;
    if (strpos($b, '_' . $t . '_') !== false) return true;
    $all = account_list(true);
    foreach ($all as $a) {
        $o = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($a['id'] ?? ''));
        if ($o !== '' && strpos($b, '_' . $o . '_') !== false) return false;
    }
    return (string)($all[0]['id'] ?? '') === (string)($_SESSION['account_id'] ?? '');
}
// Mappen <base>/<undermappe> - oprettes ved behov
function tc_account_storage_dir(string $base): string {
    $dir = rtrim($base, '/') . '/' . tc_account_storage_subdir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

// Firmalogoets mappe og fil - pr. regnskab som tc_account_storage_dir(): det første regnskab beholder images/logo.*,
// de øvrige images/<regnskab>/logo.*.
const TC_LOGO_EXTS = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
function tc_logo_dir(): string {
    return tc_account_storage_dir('images');
}
function tc_logo_path(): ?string {
    $dir = tc_logo_dir();
    foreach (TC_LOGO_EXTS as $e) if (file_exists($dir . 'logo.' . $e)) return $dir . 'logo.' . $e;
    return null;
}

// Firmaets egen standardtekst til fakturamails - '' når den ikke er sat, eller når den blot er den gamle
// engelske forudfyldning fra Firmaindstillinger ("Please find your invoice attached."), som blev gemt ved
// enhver gemning og overstyrede den oversatte tekst på kundens sprog
function tc_custom_mail_body(array $settings): string {
    $b = trim(str_replace("\r\n", "\n", (string)($settings['default_mail_body'] ?? '')));
    return ($b === '' || $b === "Please find your invoice attached.\n\nBest regards,") ? '' : $b;
}

// Et kontonummer, der ikke findes i kontoplanen, giver en Exception - kalderne bogfører i en transaktion og ruller
// tilbage med en forklaring.
function ledger_accounts_missing($conn, array $acc_ids): array {
    $missing = [];
    foreach (array_unique(array_map('intval', $acc_ids)) as $a) {
        if ($a <= 0 || !DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = $a"))) $missing[] = $a;
    }
    return $missing;
}
function ledger_post($conn, $jou_id, $acc_id, $amount, bool $allow_missing = false) {
    static $known = [];
    if (!$allow_missing && !isset($known[(int)$acc_id])) {
        if (!DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = " . (int)$acc_id))) {
            $lm_key = '@The account %d does not exist in the chart of accounts - check Company Settings (posting accounts) or the chart of accounts. Nothing was posted.';
            throw new Exception(sprintf(function_exists('lang') ? lang($lm_key) : substr($lm_key, 1), (int)$acc_id));
        }
        $known[(int)$acc_id] = true;
    }
    $has_audit = db_has_column($conn, 'ledger', 'created_at');
    $jou_id = (int)$jou_id;
    $acc_id = (int)$acc_id;
    $amount = (float)$amount;
    // (et bilag der ikke blev oprettet - INSERT INTO journal fejlede: linjerne må ikke stå uden bilag)
    if ($jou_id <= 0) throw new Exception(function_exists('lang') ? lang('@The journal entry could not be created - nothing was posted.') : 'The journal entry could not be created - nothing was posted.');
    if ($has_audit) {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $lp_ok = DB::query($conn, "INSERT INTO ledger (jou_id, acc_id, amount, created_at, user_id) VALUES ($jou_id, $acc_id, $amount, '$now', $uid)");
    } else {
        $lp_ok = DB::query($conn, "INSERT INTO ledger (jou_id, acc_id, amount) VALUES ($jou_id, $acc_id, $amount)");
    }
    // En fejlet linje kaster, så transaktionen rulles tilbage - næsten ingen kaldere tjekker svaret, og bilaget
    // blev ellers gemt med kun den ene side (ubalance i hovedbogen).
    if (!$lp_ok) throw new Exception((function_exists('lang') ? lang('@Error saving to database:') : 'Error saving to database:') . ' ' . DB::error($conn));
    return $lp_ok;
}

// Opretter et bilag i journalen - alle posteringsflows bruger den, så hvert bilag får det samme: bilagsnummer fra den
// fælles tæller ($voucher = null) eller et givet, firmaets bogføringsvaluta (eller $currency, fx originalens ved en
// modpostering), hvem der bogførte (created_by, når kolonnen findes) og evt. projekt. $text er RÅ tekst (parametriseret).
// Kaster ved fejl, så ledger-linjerne aldrig står uden bilag. Returnerer [jou_id, voucher_no].
function journal_insert($conn, string $date, string $text, ?string $type = null, ?int $voucher = null, ?int $proj = null, ?string $currency = null): array {
    $voucher = $voucher ?? next_voucher_no($conn);
    $row = ['jou_date' => $date, 'jou_text' => $text, 'voucher_no' => $voucher,
            'currency' => ($currency !== null && $currency !== '') ? $currency : (string)setting('currency', 'DKK')];
    if ($type !== null && $type !== '') $row['trans_type'] = $type;
    if ($proj !== null && $proj > 0) $row['proj_id'] = $proj;
    if (db_has_column($conn, 'journal', 'created_by')) $row['created_by'] = (int)($_SESSION['user_id'] ?? 0);
    $ok = DB::insert($conn, 'journal', $row);
    $id = $ok ? (int)DB::insert_id($conn) : 0;
    if ($id <= 0) {
        $msg = function_exists('lang') ? lang('@Could not create the journal entry:') : 'Could not create the journal entry:';
        throw new Exception($msg . ' ' . DB::error($conn));
    }
    return [$id, (int)$voucher];
}

// Fælles, hulfrit bilagsnummer (voucher_no) på tværs af ALLE posteringstyper
// (fakturaer, kreditnotaer, udgifter, bankafstemning) - jf. bogføringsloven.
// Atomisk via en tæller-tabel (voucher_counter): kaldes inde i den kaldende
// flows egen DB::begin_transaction()/commit(), så en rullet-tilbage postering
// også frigiver nummeret igen (ingen huller fra mislykkede forsøg). Falder
// gracefult tilbage til et best-effort MAX+1 hvis migrationen (db-setup/
// migrate_voucher_counter.php) ikke er kørt endnu, ligesom ledger_post().
function next_voucher_no($conn) {
    $has_counter = db_has_table($conn, 'voucher_counter');

    if (!$has_counter) {
        return _voucher_fallback_max($conn) + 1;
    }

    $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM voucher_counter WHERE id = 1"));
    if (!$row) {
        // Tabellen findes, men er ikke seedet endnu - seed den defensivt.
        DB::insert($conn, 'voucher_counter', ['id' => 1, 'next_no' => _voucher_fallback_max($conn) + 1]);
    }

    // UPDATE'en tager en rækkelås (MySQL InnoDB) / eksklusiv skrivelås (SQLite) inden for den kaldende transaktion, så
    // to samtidige posteringer aldrig får samme nummer. Et allerede brugt nummer (import, nulstillet tæller) springes over.
    for ($guard = 0; $guard < 3; $guard++) {
        DB::query($conn, "UPDATE voucher_counter SET next_no = next_no + 1 WHERE id = 1");
        $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM voucher_counter WHERE id = 1"));
        $no  = (int)$row['next_no'] - 1;
        if (!DB::fetch_assoc(DB::query($conn, "SELECT jou_id FROM journal WHERE voucher_no = $no LIMIT 1"))
            && !DB::fetch_assoc(DB::query($conn, "SELECT exp_id FROM expenses WHERE voucher_no = $no LIMIT 1"))) return $no;
        $max = _voucher_fallback_max($conn);
        DB::query($conn, "UPDATE voucher_counter SET next_no = " . ($max + 1) . " WHERE id = 1 AND next_no <= $max");
    }
    return _voucher_fallback_max($conn) + 1;
}

function _voucher_fallback_max($conn) {
    $mj = DB::fetch_assoc(DB::query($conn, "SELECT MAX(voucher_no) AS m FROM journal"));
    $me = DB::fetch_assoc(DB::query($conn, "SELECT MAX(voucher_no) AS m FROM expenses"));
    $mi = DB::fetch_assoc(DB::query($conn, "SELECT MAX(invoice_no) AS m FROM invoices"));
    return max((int)($mj['m'] ?? 0), (int)($me['m'] ?? 0), (int)($mi['m'] ?? 0));
}

// Det kundevendte fakturanummer (invoice_no) - SEPARAT fra voucher_no (det
// interne, fælles bilagsnummer på tværs af alle posteringstyper). Brugte før
// et "SELECT MAX(invoice_no)+1"-mønster i invoice_post_action.php, som er
// sårbart over for et kapløb: to samtidige bogføringer kunne i teorien læse
// samme MAX() før nogen af dem når at skrive, og få samme nummer - der er
// heller ingen UNIQUE-begrænsning på kolonnen som sidste sikkerhedsnet.
// Samme atomiske mønster som next_voucher_no() ovenfor, egen tæller-tabel
// (invoice_no_counter) så de to nummerserier ikke blander sig. Fundet ved en
// faktura-/fakturaflow-gennemgang.
function next_invoice_no($conn) {
    $has_counter = db_has_table($conn, 'invoice_no_counter');

    if (!$has_counter) {
        return _invoice_no_fallback_max($conn) + 1;
    }

    $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM invoice_no_counter WHERE id = 1"));
    if (!$row) {
        // Tabellen findes, men er ikke seedet endnu - seed den defensivt,
        // startende fra 1001 hvis der slet ingen fakturaer er endnu (samme
        // startpunkt invoice_post_action.php altid har brugt).
        $start = max(_invoice_no_fallback_max($conn) + 1, 1001);
        DB::insert($conn, 'invoice_no_counter', ['id' => 1, 'next_no' => $start]);
    }

    // Et allerede brugt nummer (import, demodata, ændret startværdi) springes over: tælleren rykkes forbi det højeste.
    for ($guard = 0; $guard < 3; $guard++) {
        // Samme atomiske UPDATE-mønster som next_voucher_no().
        DB::query($conn, "UPDATE invoice_no_counter SET next_no = next_no + 1 WHERE id = 1");
        $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM invoice_no_counter WHERE id = 1"));
        $no  = (int)$row['next_no'] - 1;
        if (!DB::fetch_assoc(DB::query($conn, "SELECT inv_id FROM invoices WHERE invoice_no = $no LIMIT 1"))) return $no;
        $max = _invoice_no_fallback_max($conn);
        DB::query($conn, "UPDATE invoice_no_counter SET next_no = " . ($max + 1) . " WHERE id = 1 AND next_no <= $max");
    }
    return _invoice_no_fallback_max($conn) + 1;
}

function _invoice_no_fallback_max($conn) {
    $mi = DB::fetch_assoc(DB::query($conn, "SELECT MAX(invoice_no) AS m FROM invoices"));
    return max((int)($mi['m'] ?? 0), 1000);
}

// NY: en kreditnota (invoice_credit.php) fik aldrig sit eget kundevendte fakturanummer - kun invoice_no=NULL,
// hvilket fik invoice_view.php til at vise "@DRAFT" for en fuldt bogført kreditnota. Egen, separat nummerserie
// (credit_note_no_counter) - samme atomiske mønster som next_invoice_no ovenfor - så kreditnotaer og almindelige
// fakturaer aldrig deler numre.
function next_credit_note_no($conn) {
    $has_counter = db_has_table($conn, 'credit_note_no_counter');

    if (!$has_counter) {
        return null; // migration ikke kørt endnu - stille degradering, samme mønster som andre nyere kolonner
    }

    $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM credit_note_no_counter WHERE id = 1"));
    $cn_max = fn() => (int)(DB::fetch_row(DB::query($conn, "SELECT MAX(credit_note_no) FROM invoices"))[0] ?? 0);
    if (!$row) {
        // Starter efter den højeste eksisterende kreditnota.
        DB::insert($conn, 'credit_note_no_counter', ['id' => 1, 'next_no' => $cn_max() + 1]);
    }

    for ($guard = 0; $guard < 3; $guard++) {      // (et brugt nummer springes over - samme værn som next_invoice_no())
        DB::query($conn, "UPDATE credit_note_no_counter SET next_no = next_no + 1 WHERE id = 1");
        $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM credit_note_no_counter WHERE id = 1"));
        $no  = (int)$row['next_no'] - 1;
        if (!DB::fetch_assoc(DB::query($conn, "SELECT inv_id FROM invoices WHERE credit_note_no = $no LIMIT 1"))) return $no;
        $max = $cn_max();
        DB::query($conn, "UPDATE credit_note_no_counter SET next_no = " . ($max + 1) . " WHERE id = 1 AND next_no <= $max");
    }
    return $cn_max() + 1;
}

// NY: fælles, ENESTE beregning af en fakturas bogførte DKK-total (netto/moms/inkl.) - genbruges nu af BÅDE
// invoice_post_action.php (selve bogføringen) OG reconcile_action.php (afstemning). Konsekvens: en 1.000
// EUR-faktura (7.450 DKK bogført) blev markeret 'paid' efter blot én DKK-bankindbetaling på 1.000 DKK (langt fra
// hele beløbet), eller omvendt aldrig nåede 'paid' selvom kunden reelt havde betalt fuldt ud i EUR.
// NYT: valgfri rabat pr. linje (invoice_lines.discount_pct, db-setup/migrate_invoice_line_discount.php) - trækkes
// fra NETTOBELØBET før moms beregnes, samme rækkefølge som standard dansk fakturapraksis. Udtrukket til to delte
// hjælpefunktioner, da MANGE steder i kodebasen selv genberegner en linje-/fakturatotal direkte fra invoice_lines
// i stedet for at kalde invoice_dkk_totals (som kun tager ét inv_id ad gangen, upraktisk for en rapport der
// summerer på tværs af mange fakturaer) - se
// aging_report.php/index.php/project_view.php/reconcile_list.php/recurring_invoices.php/reminder_action.php/reminders.php/subledger_reconciliation.php
// for de øvrige kaldesteder, alle rettet i samme runde.
function invoice_lines_has_discount_col($conn): bool {
    return db_has_column($conn, 'invoice_lines', 'discount_pct');
}

// Returnerer SQL-fragmentet der ganger et linjebeløb ned med rabatten - eller
// en tom streng, hvis discount_pct-kolonnen slet ikke findes endnu. $prefix
// er tabel-aliaset i den konkrete forespørgsel (fx "il." i et JOIN), inkl.
// det afsluttende punktum, eller en tom streng hvis der ikke joines.
function invoice_discount_sql($conn, string $prefix = ''): string {
    return invoice_lines_has_discount_col($conn) ? "* (100 - COALESCE({$prefix}discount_pct, 0)) / 100.0" : "";
}

// NYT: en udgift kan nu VALGFRIT splittes på flere konti via expense_lines - se
// db-setup/migrate_expense_lines.php. Returnerer ALTID mindst én "linje" - findes ingen rigtige
// expense_lines-rækker for denne udgift (langt de fleste, bagudkompatibelt), bygges én SYNTETISK linje af selve
// expense-rækkens egne account_id/amount/vat_rate, så en kaldende funktion aldrig behøver et separat if/else for
// "har linjer eller ej".
function expense_lines_has_table($conn): bool {
    return db_has_table($conn, 'expense_lines');
}

function expense_get_lines($conn, int $exp_id): array {
    return expense_get_lines_many($conn, [$exp_id])[$exp_id] ?? [];
}

// expense_get_lines() for mange udgifter i få opslag (lister og momsafstemning gik før to-tre opslag pr. udgift).
// Returnerer [exp_id => linjer]; en udgift der ikke findes, er ikke med.
function expense_get_lines_many($conn, array $exp_ids): array {
    $exp_ids = array_values(array_unique(array_filter(array_map('intval', $exp_ids), fn($i) => $i > 0)));
    $raw = [];
    foreach (array_chunk($exp_ids, 500) as $chunk) {
        $in = implode(',', $chunk);
        if (expense_lines_has_table($conn)) {
            $res = DB::query($conn, "SELECT exp_id, account_id, amount, line_vat_rate, description FROM expense_lines WHERE exp_id IN ($in) ORDER BY exp_id, line_id ASC");
            if ($res) { while ($r = DB::fetch_assoc($res)) { $raw[(int)$r['exp_id']][] = $r; } }
        }
        // En udgift uden linjer er én linje på udgiftens egen konto
        $missing = array_values(array_filter($chunk, fn($i) => !isset($raw[$i])));
        if ($missing) {
            $res = DB::query($conn, "SELECT exp_id, account_id, amount, vat_rate FROM expenses WHERE exp_id IN (" . implode(',', $missing) . ")");
            if ($res) { while ($exp = DB::fetch_assoc($res)) {
                $raw[(int)$exp['exp_id']] = [['account_id' => $exp['account_id'], 'amount' => $exp['amount'], 'line_vat_rate' => $exp['vat_rate'], 'description' => null]];
            } }
        }
    }

    // Løs hver linjes momssats: linjens egen, ellers dens konto standardsats
    // (samme "pr.-post override, ellers kontoens standard"-mønster som
    // expenses.vat_rate/accounts.vat_rate allerede brugte for én-konto-udgifter).
    $acc_cache = [];
    $out = [];
    foreach ($exp_ids as $exp_id) {
        if (!isset($raw[$exp_id])) continue;
        $result = [];
        foreach ($raw[$exp_id] as $r) {
            $acc_id = (int)$r['account_id'];
            $gross  = (float)$r['amount'];
            $rate   = (isset($r['line_vat_rate']) && $r['line_vat_rate'] !== null && $r['line_vat_rate'] !== '') ? (float)$r['line_vat_rate'] : null;
            if ($rate === null) {
                if (!array_key_exists($acc_id, $acc_cache)) $acc_cache[$acc_id] = DB::fetch_assoc(DB::query($conn, "SELECT vat_rate, acc_type FROM accounts WHERE acc_id = $acc_id")) ?: null;
                $acc_row = $acc_cache[$acc_id];
                // (en salgskonto uden sats har landets standardsats, som på fakturaen og i bankafstemningen)
                $rate = ($acc_row && $acc_row['vat_rate'] === null && $acc_row['acc_type'] === 'income') ? tc_vat_std_rate() : (float)($acc_row['vat_rate'] ?? 0);
            }
            $vat = ($rate > 0) ? round($gross * $rate / (100 + $rate), 2) : 0.0;
            $net = round($gross - $vat, 2);
            // Omvendt betalingspligt (EU-køb m.m.): fakturaen er uden moms, så beløbet er netto. Momsen beregnes oven i
            // og bogføres både som skyldig (rc_acc) og som købsmoms - rc_vat, uden at ændre betalingen. Se tc_vat_rc_info().
            $rc = tc_vat_rc_info($conn, $acc_id);
            $rc_vat = 0.0;
            if ($rc) { $vat = 0.0;  $net = $gross;  $rate = 0.0;  $rc_vat = round($gross * $rc['rate'] / 100, 2); }
            $result[] = ['account_id' => $acc_id, 'gross' => $gross, 'vat_rate' => $rate, 'vat' => $vat, 'net' => $net, 'description' => $r['description'] ?? null,
                         'rc_vat' => $rc_vat, 'rc_acc' => $rc ? $rc['acc'] : 0, 'rc_type' => $rc ? $rc['type'] : null];
        }
        $out[$exp_id] = $result;
    }
    return $out;
}

// NYT: "Slet" på en kunde/leverandør er nu en gendannelig blødsletning (deleted_at) - se
// db-setup/migrate_trash_bin.php/trash_bin.php. Stille degraderet til "vis alle" (tom streng) hvis migrationen
// ikke er kørt endnu.
function customers_active_filter($conn, string $prefix = ''): string {
    return db_has_column($conn, 'customers', 'deleted_at') ? "{$prefix}deleted_at IS NULL" : "1=1";
}

function suppliers_active_filter($conn, string $prefix = ''): string {
    return db_has_column($conn, 'suppliers', 'deleted_at') ? "{$prefix}deleted_at IS NULL" : "1=1";
}

function invoice_dkk_totals($conn, int $inv_id): array {
    $disc_factor = invoice_discount_sql($conn);
    $tot_row = DB::fetch_assoc(DB::query($conn,
        "SELECT COALESCE(SUM(quantity * price_each $disc_factor), 0) AS net,
                COALESCE(SUM(quantity * price_each $disc_factor * line_vat_rate / 100.0), 0) AS vat
         FROM invoice_lines WHERE inv_id = $inv_id"));
    // Beløbene er i FAKTURAENS EGEN valuta her (den linjerne er indtastet i) -
    // afrundes til øre i den valuta først, samme rækkefølge som invoice_post_
    // action.php altid har brugt (undgår binær flydende-komma-støj i SUM()).
    $total_excl = round((float)($tot_row['net'] ?? 0), 2);
    $total_vat  = round((float)($tot_row['vat'] ?? 0), 2);

    $exch_row  = DB::fetch_assoc(DB::query($conn, "SELECT exch_rate FROM invoices WHERE inv_id = $inv_id"));
    $exch_rate = (float)($exch_row['exch_rate'] ?? 0);
    if ($exch_rate > 0) {
        $total_excl = round($total_excl * $exch_rate, 2);
        $total_vat  = round($total_vat * $exch_rate, 2);
    }
    $total_incl = round($total_excl + $total_vat, 2);

    return ['excl' => $total_excl, 'vat' => $total_vat, 'incl' => $total_incl, 'exch_rate' => $exch_rate];
}

// invoice_dkk_totals() for mange fakturaer i ét opslag (før to opslag pr. faktura) - samme afrunding: først i fakturaens
// valuta, så omregnet. $where er en betingelse på fakturaerne (alias i). Returnerer [inv_id => samme felter].
function invoice_dkk_totals_many($conn, string $where): array {
    $disc = invoice_discount_sql($conn, 'l.');
    $out = [];
    $res = DB::query($conn, "SELECT i.inv_id, i.exch_rate, COALESCE(SUM(l.quantity * l.price_each $disc), 0) AS net,
            COALESCE(SUM(l.quantity * l.price_each $disc * l.line_vat_rate / 100.0), 0) AS vat
        FROM invoices i LEFT JOIN invoice_lines l ON l.inv_id = i.inv_id WHERE $where GROUP BY i.inv_id, i.exch_rate");
    while ($res && ($r = DB::fetch_assoc($res))) {
        $excl = round((float)$r['net'], 2);  $vat = round((float)$r['vat'], 2);  $rate = (float)($r['exch_rate'] ?? 0);
        if ($rate > 0) { $excl = round($excl * $rate, 2);  $vat = round($vat * $rate, 2); }
        $out[(int)$r['inv_id']] = ['excl' => $excl, 'vat' => $vat, 'incl' => round($excl + $vat, 2), 'exch_rate' => $rate];
    }
    return $out;
}

// DELVIS KREDITNOTA: en faktura der kun er krediteret for en del, beholder sin status (sendt/betalt) - det kunden
// stadig skylder er fakturaen + dens kreditnota(er) (negative) - betalingerne. Kreditnotaernes beløb (DKK inkl.
// moms, negativt) for en faktura:
function invoice_credited_dkk($conn, int $inv_id): float {
    $sum = 0.0;
    $res = DB::query($conn, "SELECT inv_id FROM invoices WHERE credit_ref = $inv_id");
    if ($res) while ($r = DB::fetch_assoc($res)) $sum += invoice_dkk_totals($conn, (int)$r['inv_id'])['incl'];
    return round($sum, 2);
}
// Bogførte rykkergebyrer på en faktura (DKK) - en del af det kunden skylder på fakturaen (se inc/reminder.inc.php)
function invoice_fees_dkk($conn, int $inv_id): float {
    if (!db_has_table($conn, 'invoice_fees')) return 0.0;
    return round((float)(DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(amount), 0) FROM invoice_fees WHERE inv_id = $inv_id"))[0] ?? 0), 2);
}
// Samme som SQL-udtryk til lister (fakturaen har alias $alias); 0 uden tabellen
// Dubletkontrollen ved bankimport (CSV, CAMT) gælder kun linjer på samme bankkonto - en linje uden konto (NULL/0) hører
// til standard-bankkontoen. Før blev en ens linje på en anden konto (samme dato, tekst og beløb) afvist som dublet.
function tc_bank_dup_acc_sql(int $acc_id): string {
    $def = (int)setting('conf_acc_bank', 5000);
    return "COALESCE(NULLIF(acc_id, 0), $def) = " . ($acc_id > 0 ? $acc_id : $def);
}
function invoice_fees_sql($conn, string $alias = 'i'): string {
    return db_has_table($conn, 'invoice_fees') ? "(SELECT COALESCE(SUM(fe.amount), 0) FROM invoice_fees fe WHERE fe.inv_id = $alias.inv_id)" : '0';
}
// Det åbne beløb på en faktura (DKK): total + kreditnotaer + rykkergebyrer - betalinger
function invoice_open_dkk($conn, int $inv_id): float {
    $paid = DB::fetch_assoc(DB::query($conn, "SELECT COALESCE(SUM(amount), 0) AS paid FROM invoice_payments WHERE inv_id = $inv_id OR inv_id IN (SELECT ci.inv_id FROM invoices ci WHERE ci.credit_ref = $inv_id)"));      // (som invoice_paid_sql())
    return round(invoice_dkk_totals($conn, $inv_id)['incl'] + invoice_credited_dkk($conn, $inv_id) + invoice_fees_dkk($conn, $inv_id) - (float)($paid['paid'] ?? 0), 2);
}
// Samme kreditnotabeløb som et SQL-udtryk til lister (fakturaen har alias $alias)
function invoice_credited_sql($conn, string $alias = 'i'): string {
    return "(SELECT COALESCE(SUM(" . invoice_incl_sql($conn, 'ci') . "), 0) FROM invoices ci WHERE ci.credit_ref = $alias.inv_id)";
}
// Et beløb afrundet til $dec decimaler som PHP's round() - på SQLite via tc_round() (se forbindelsen ovenfor)
function sql_round(string $expr, int $dec = 2): string {
    return (DB::is_sqlite() ? 'tc_round(' : 'ROUND(') . $expr . ', ' . $dec . ')';
}
// Fakturaen $alias' total inkl. moms i bogføringsvalutaen, afrundet PRÆCIS som ved bogføringen (invoice_dkk_totals():
// netto og moms hver for sig til øre i fakturaens valuta, så x kurs og igen til øre). Uden afrundingen gik summen
// over mange fakturaer fra debitorkontoen (33,33 + 25 % moms = 41,6625 her, 41,66 bogført).
function invoice_incl_sql($conn, string $alias = 'i'): string {
    $disc = invoice_discount_sql($conn, 'tl.');
    $x    = "COALESCE(NULLIF($alias.exch_rate, 0), 1)";
    $net  = "(SELECT COALESCE(SUM(tl.quantity * tl.price_each $disc), 0) FROM invoice_lines tl WHERE tl.inv_id = $alias.inv_id)";
    $vat  = "(SELECT COALESCE(SUM(tl.quantity * tl.price_each $disc * tl.line_vat_rate / 100.0), 0) FROM invoice_lines tl WHERE tl.inv_id = $alias.inv_id)";
    return "(" . sql_round(sql_round($net) . " * $x") . " + " . sql_round(sql_round($vat) . " * $x") . ")";
}

// ÅBNE FAKTURAER - den ene definition alle lister og rapporter bruger (før havde hver side sin egen kopi af formlen og sit
// eget statusfilter, og de gik i utakt: et gebyr manglede ét sted, en krediteret faktura med et skyldigt gebyr et andet).
// Som SQL-udtryk for fakturaen med alias $alias, i bogføringsvalutaen (samme beløb som invoice_open_dkk() pr. faktura):
//   invoice_total_sql = linjer inkl. moms x kurs + kreditnotaer (negative) + bogførte rykkergebyrer
//   invoice_paid_sql  = registrerede betalinger
//   invoice_open_sql  = total - betalt (negativt = kunden har penge til gode)
// Tilbuddets total inkl. moms, afrundet som på tilbuddet (quote_view.php: netto og moms hver for sig) - listen og
// opfølgningsmailen viste ellers en øre mere end selve tilbuddet
function quote_incl_sql(string $alias = 'q'): string {
    $net = "(SELECT COALESCE(SUM(ql.quantity * ql.price_each), 0) FROM quote_lines ql WHERE ql.quote_id = $alias.quote_id)";
    $vat = "(SELECT COALESCE(SUM(ql.quantity * ql.price_each * ql.line_vat_rate / 100.0), 0) FROM quote_lines ql WHERE ql.quote_id = $alias.quote_id)";
    return "(" . sql_round($net) . " + " . sql_round($vat) . ")";
}
function invoice_total_sql($conn, string $alias = 'i'): string {
    return "(" . invoice_incl_sql($conn, $alias) . " + " . invoice_credited_sql($conn, $alias) . " + " . invoice_fees_sql($conn, $alias) . ")";
}
// En tilbagebetaling til kunden registreres på kreditnotaen (bankafstemningen) - den hører med til originalens betalinger.
// Før stod originalen efter en tilbagebetaling stadig med det tilbagebetalte som "til gode", og debitorafstemningen afveg.
// (to separate summer: med "inv_id = x OR inv_id IN (SELECT ... credit_ref = x)" blev underforespørgslen kørt for HVER
// betalingsrække for hver faktura - 3.000 fakturaer tog over 5 minutter)
function invoice_paid_sql(string $alias = 'i'): string {
    return "((SELECT COALESCE(SUM(tp.amount), 0) FROM invoice_payments tp WHERE tp.inv_id = $alias.inv_id)"
         . " + (SELECT COALESCE(SUM(tcp.amount), 0) FROM invoices cp JOIN invoice_payments tcp ON tcp.inv_id = cp.inv_id WHERE cp.credit_ref = $alias.inv_id))";
}
function invoice_open_sql($conn, string $alias = 'i'): string {
    return "(" . invoice_total_sql($conn, $alias) . " - " . invoice_paid_sql($alias) . ")";
}
// Et projekts posteringer fra hovedbogen, der ikke kommer fra en faktura eller udgift (dem tæller projektet fra deres egne
// tabeller): Diverse posteringer, afskrivninger, lønbilag, periodiseringer (og deres annullering) - kun på resultatkonti.
// Hovedbogens fortegn: + på en udgiftskonto = omkostning, - på en indtægtskonto = indtægt. Brug: SELECT ... FROM + WHERE.
function project_ledger_sql(string $proj_expr): string {
    return "ledger pl JOIN journal pj ON pj.jou_id = pl.jou_id JOIN accounts pa ON pa.acc_id = pl.acc_id
            WHERE pj.proj_id = $proj_expr AND pj.trans_type IN ('manual', 'depreciation', 'cancellation', 'payroll', 'accrual') AND pa.acc_type IN ('income', 'expense')";
}

// Findes en bankregel med samme mønster? Uden hensyn til store/små bogstaver - også æøå, som matchningen (mb_stripos)
function bank_rule_exists($conn, string $pattern): bool {
    $want = mb_strtolower(trim($pattern));
    $res = DB::query($conn, "SELECT pattern FROM bank_match_rules");
    while ($res && ($r = DB::fetch_row($res))) if (mb_strtolower(trim((string)$r[0])) === $want) return true;
    return false;
}

// Et lønbilags tekst ("Løn 2026-10: navn") er fortrolig som resten af lønmodulet (niveau 3) - andre ser kun "Løn"
function journal_text_for_viewer(?string $text, ?string $trans_type): string {
    if ($trans_type === 'payroll' && (int)($_SESSION['user_level'] ?? 0) < 3) return lang('@Salary (confidential)');
    return (string)$text;
}

// En udgifts dele pr. projekt: en delt udgift (expense_lines) med hver linjes projekt - ellers udgiftens eget - og en
// udgift uden linjer som én del. Kolonner: exp_id, part_proj, part_amount, part_acc, part_desc + udgiftens exp_date,
// exp_type, is_cancelled, voucher_no, supplier, description. Brug: SELECT ... FROM (expense_parts_sql($conn)) ep WHERE ...
function expense_parts_sql($conn): string {
    $cols = 'e.exp_id, e.exp_date, e.exp_type, e.is_cancelled, e.voucher_no, e.supplier, e.description';
    if (!db_has_table($conn, 'expense_lines')) return "SELECT $cols, e.proj_id AS part_proj, e.amount AS part_amount, e.account_id AS part_acc, NULL AS part_desc FROM expenses e";
    $lp = db_has_column($conn, 'expense_lines', 'proj_id') ? 'COALESCE(NULLIF(el.proj_id, 0), e.proj_id)' : 'e.proj_id';
    return "SELECT $cols, $lp AS part_proj, el.amount AS part_amount, el.account_id AS part_acc, el.description AS part_desc
              FROM expenses e JOIN expense_lines el ON el.exp_id = e.exp_id
            UNION ALL
            SELECT $cols, e.proj_id AS part_proj, e.amount AS part_amount, e.account_id AS part_acc, NULL AS part_desc
              FROM expenses e WHERE NOT EXISTS (SELECT 1 FROM expense_lines x WHERE x.exp_id = e.exp_id)";
}

// De fakturaer der kan have et restbeløb: bogførte originaler (ikke kladder, ikke kreditnotaerne selv - de indgår i
// originalens total). Status alene siger ikke om der er noget åbent: 'credited' kan stadig skylde et gebyr eller have
// en betaling der skal tilbage, og 'paid' kan være overbetalt. Brug "... AND " . invoice_open_sql(...) . " > 0.01" for
// det kunden skylder.
function invoice_open_where(string $alias = 'i'): string {
    return "$alias.credit_ref IS NULL AND LOWER($alias.inv_status) <> 'draft'";
}

// Nummerserie til Tilbud/Ordrebekræftelse (quotes) - egen tæller
// (quote_no_counter), adskilt fra invoice_no_counter, så et tilbuds nummer
// aldrig kan kollidere med eller "bruge af" den rigtige fakturaserie. I
// modsætning til next_invoice_no() (som bevidst kun tildeles ved selve
// BOGFØRINGEN, af hensyn til bogføringsloven) tildeles quote_no med det
// samme ved oprettelse - et tilbud er intet regnskabsdokument, så der er
// ingen tilsvarende juridisk grund til at vente.
function next_quote_no($conn) {
    $has_counter = db_has_table($conn, 'quote_no_counter');

    if (!$has_counter) {
        $mq = DB::fetch_assoc(DB::query($conn, "SELECT MAX(quote_no) AS m FROM quotes"));
        return (int)($mq['m'] ?? 0) + 1;
    }

    $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM quote_no_counter WHERE id = 1"));
    $q_max = fn() => (int)(DB::fetch_row(DB::query($conn, "SELECT MAX(quote_no) FROM quotes"))[0] ?? 0);
    if (!$row) {
        DB::insert($conn, 'quote_no_counter', ['id' => 1, 'next_no' => $q_max() + 1]);
    }

    // Samme atomiske UPDATE-mønster som next_voucher_no()/next_invoice_no(). Et brugt nummer springes over - en
    // nulstillet tæller (fx efter flytning af data mellem regnskaber) gav ellers to tilbud med samme nummer.
    for ($guard = 0; $guard < 3; $guard++) {
        DB::query($conn, "UPDATE quote_no_counter SET next_no = next_no + 1 WHERE id = 1");
        $row = DB::fetch_assoc(DB::query($conn, "SELECT next_no FROM quote_no_counter WHERE id = 1"));
        $no  = (int)$row['next_no'] - 1;
        if (!DB::fetch_assoc(DB::query($conn, "SELECT quote_id FROM quotes WHERE quote_no = $no LIMIT 1"))) return $no;
        $max = $q_max();
        DB::query($conn, "UPDATE quote_no_counter SET next_no = " . ($max + 1) . " WHERE id = 1 AND next_no <= $max");
    }
    return $q_max() + 1;
}

// -----------------------------------------------------------------------
// DB-NIVEAU APPEND-ONLY PÅ HOVEDBOGEN (bogføringsloven)
// -----------------------------------------------------------------------
// Delt mellem db-setup/migrate_append_only_ledger.php og create_all_tables.core.php, så de ikke glider fra
// hinanden. "Best effort" - kaster aldrig videre (PHP-laget er det primære værn). Returnerer både antal oprettede
// og hvad der fejlede (fx manglende TRIGGER-rettighed på delt hosting), så migrationen kan vise det ærligt.
function create_append_only_triggers($conn): array {
    global $pdo, $db_type;
    $created = 0;
    $failed = [];

    // Også trg_expenses_*: samme feltlås på en bogført udgift som expense_edit.php (beløb/konto/dato/type).
    // Ubetinget DROP+CREATE, så en ændret trigger-definition slår igennem ved en ny kørsel.
    $journal_has_created_by = db_has_column($conn, 'journal', 'created_by');

    if ($db_type === 'sqlite') {
        $jou_created_by_chk = $journal_has_created_by ? " OR NEW.created_by IS NOT OLD.created_by" : "";
        $triggers = [
            'trg_journal_no_delete_posted' => "
                CREATE TRIGGER trg_journal_no_delete_posted
                BEFORE DELETE ON journal FOR EACH ROW
                WHEN OLD.voucher_no IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Bogforte journalposter kan ikke slettes (bogforingsloven) - brug Annuller i stedet'); END;",
            'trg_journal_restrict_update_posted' => "
                CREATE TRIGGER trg_journal_restrict_update_posted
                BEFORE UPDATE ON journal FOR EACH ROW
                WHEN OLD.voucher_no IS NOT NULL AND (
                    NEW.voucher_no IS NOT OLD.voucher_no OR NEW.jou_date IS NOT OLD.jou_date OR
                    NEW.created_at IS NOT OLD.created_at OR NEW.trans_type IS NOT OLD.trans_type OR
                    NEW.currency IS NOT OLD.currency OR (OLD.is_cancelled = 1 AND NEW.is_cancelled = 0)
                    $jou_created_by_chk
                )
                BEGIN SELECT RAISE(ABORT, 'Bogforte journalposter kan kun rettes i tekst/projekt eller annulleres (bogforingsloven)'); END;",
            'trg_ledger_no_delete_posted' => "
                CREATE TRIGGER trg_ledger_no_delete_posted
                BEFORE DELETE ON ledger FOR EACH ROW
                WHEN (SELECT voucher_no FROM journal WHERE jou_id = OLD.jou_id) IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Bogforte hovedbogslinjer kan ikke slettes (bogforingsloven)'); END;",
            'trg_ledger_no_update_posted' => "
                CREATE TRIGGER trg_ledger_no_update_posted
                BEFORE UPDATE ON ledger FOR EACH ROW
                WHEN (SELECT voucher_no FROM journal WHERE jou_id = OLD.jou_id) IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Bogforte hovedbogslinjer kan ikke rettes (bogforingsloven)'); END;",
            'trg_expenses_no_delete_posted' => "
                CREATE TRIGGER trg_expenses_no_delete_posted
                BEFORE DELETE ON expenses FOR EACH ROW
                WHEN OLD.voucher_no IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Bogforte udgifter kan ikke slettes (bogforingsloven) - brug Annuller i stedet'); END;",
            'trg_expenses_restrict_update_posted' => "
                CREATE TRIGGER trg_expenses_restrict_update_posted
                BEFORE UPDATE ON expenses FOR EACH ROW
                WHEN OLD.voucher_no IS NOT NULL AND (
                    NEW.voucher_no IS NOT OLD.voucher_no OR NEW.exp_date IS NOT OLD.exp_date OR
                    NEW.account_id IS NOT OLD.account_id OR NEW.amount IS NOT OLD.amount OR
                    NEW.vat_rate IS NOT OLD.vat_rate OR NEW.currency IS NOT OLD.currency OR
                    NEW.exp_type IS NOT OLD.exp_type OR NEW.orig_currency IS NOT OLD.orig_currency OR
                    NEW.orig_amount IS NOT OLD.orig_amount OR NEW.exch_rate IS NOT OLD.exch_rate OR
                    NEW.created_at IS NOT OLD.created_at OR NEW.created_by IS NOT OLD.created_by OR
                    (OLD.is_cancelled = 1 AND NEW.is_cancelled = 0)
                )
                BEGIN SELECT RAISE(ABORT, 'Bogforte udgifter kan kun rettes i leverandor/beskrivelse/projekt/bilag eller annulleres (bogforingsloven)'); END;",
        ];
        foreach ($triggers as $name => $sql) {
            try {
                @$pdo->exec("DROP TRIGGER IF EXISTS $name");
                $pdo->exec($sql);
                $created++;
            } catch (Exception $e) {
                error_log("create_append_only_triggers: $name fejlede: " . $e->getMessage());
                $failed[$name] = $e->getMessage();
            }
        }
    } else {
        $jou_created_by_chk = $journal_has_created_by ? " OR NOT (NEW.created_by <=> OLD.created_by)" : "";
        $triggers = [
            'trg_journal_no_delete_posted' => "
                CREATE TRIGGER trg_journal_no_delete_posted BEFORE DELETE ON journal FOR EACH ROW
                BEGIN IF OLD.voucher_no IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte journalposter kan ikke slettes (bogforingsloven) - brug Annuller i stedet';
                END IF; END",
            'trg_journal_restrict_update_posted' => "
                CREATE TRIGGER trg_journal_restrict_update_posted BEFORE UPDATE ON journal FOR EACH ROW
                BEGIN IF OLD.voucher_no IS NOT NULL AND (
                    NOT (NEW.voucher_no <=> OLD.voucher_no) OR NOT (NEW.jou_date <=> OLD.jou_date) OR
                    NOT (NEW.created_at <=> OLD.created_at) OR NOT (NEW.trans_type <=> OLD.trans_type) OR
                    NOT (NEW.currency <=> OLD.currency) OR (OLD.is_cancelled = 1 AND NEW.is_cancelled = 0)
                    $jou_created_by_chk
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte journalposter kan kun rettes i tekst/projekt eller annulleres (bogforingsloven)';
                END IF; END",
            'trg_ledger_no_delete_posted' => "
                CREATE TRIGGER trg_ledger_no_delete_posted BEFORE DELETE ON ledger FOR EACH ROW
                BEGIN IF (SELECT voucher_no FROM journal WHERE jou_id = OLD.jou_id) IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte hovedbogslinjer kan ikke slettes (bogforingsloven)';
                END IF; END",
            'trg_ledger_no_update_posted' => "
                CREATE TRIGGER trg_ledger_no_update_posted BEFORE UPDATE ON ledger FOR EACH ROW
                BEGIN IF (SELECT voucher_no FROM journal WHERE jou_id = OLD.jou_id) IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte hovedbogslinjer kan ikke rettes (bogforingsloven)';
                END IF; END",
            'trg_expenses_no_delete_posted' => "
                CREATE TRIGGER trg_expenses_no_delete_posted BEFORE DELETE ON expenses FOR EACH ROW
                BEGIN IF OLD.voucher_no IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte udgifter kan ikke slettes (bogforingsloven) - brug Annuller i stedet';
                END IF; END",
            'trg_expenses_restrict_update_posted' => "
                CREATE TRIGGER trg_expenses_restrict_update_posted BEFORE UPDATE ON expenses FOR EACH ROW
                BEGIN IF OLD.voucher_no IS NOT NULL AND (
                    NOT (NEW.voucher_no <=> OLD.voucher_no) OR NOT (NEW.exp_date <=> OLD.exp_date) OR
                    NOT (NEW.account_id <=> OLD.account_id) OR NOT (NEW.amount <=> OLD.amount) OR
                    NOT (NEW.vat_rate <=> OLD.vat_rate) OR NOT (NEW.currency <=> OLD.currency) OR
                    NOT (NEW.exp_type <=> OLD.exp_type) OR NOT (NEW.orig_currency <=> OLD.orig_currency) OR
                    NOT (NEW.orig_amount <=> OLD.orig_amount) OR NOT (NEW.exch_rate <=> OLD.exch_rate) OR
                    NOT (NEW.created_at <=> OLD.created_at) OR NOT (NEW.created_by <=> OLD.created_by) OR
                    (OLD.is_cancelled = 1 AND NEW.is_cancelled = 0)
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bogforte udgifter kan kun rettes i leverandor/beskrivelse/projekt/bilag eller annulleres (bogforingsloven)';
                END IF; END",
        ];
        foreach ($triggers as $name => $sql) {
            // try/catch: mysqli kaster siden PHP 8.1 - en manglende TRIGGER-rettighed må ikke vælte installationen.
            try {
                @mysqli_query($conn, "DROP TRIGGER IF EXISTS `$name`");
                if (mysqli_query($conn, $sql)) {
                    $created++;
                } else {
                    $err = mysqli_error($conn);
                    error_log("create_append_only_triggers: $name fejlede: " . $err);
                    $failed[$name] = $err;
                }
            } catch (\Throwable $e) {
                error_log("create_append_only_triggers: $name fejlede: " . $e->getMessage());
                $failed[$name] = $e->getMessage();
            }
        }
    }
    return ['created' => $created, 'failed' => $failed];
}

// CA-rodcertifikater bundlet i inc/cacert.pem (Mozillas, fra curl.se) - ellers fejler alle HTTPS-kald (OpenAI,
// Enable Banking) med curl-fejl 60 på en server uden konfigureret CA-liste. Ligger her, fordi alle kaldssteder
// inkluderer db_connect.inc.php.
function tc_curl_init(string $url) {
    $ch = curl_init($url);
    $cacert = __DIR__ . '/cacert.pem';
    if (is_file($cacert)) {
        curl_setopt($ch, CURLOPT_CAINFO, $cacert);
        curl_setopt($ch, CURLOPT_CAPATH, dirname($cacert));
    }
    return $ch;
}

?>