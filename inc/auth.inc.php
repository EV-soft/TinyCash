<?php # /inc/auth.inc.php v:1.3.3 d:2026-11-30 i:evs
# v1.2.0: KRITISK - ?set_level= tillod enhver logget-ind bruger at give sig
# selv admin-niveau uden noget tjek. Kræver nu real_user_level fra login.php
# og tillader kun at sænke, aldrig hæve. Fundet ved en adgangskontrol-
# gennemgang. Se også login.php + user_edit.php/user_create.php (samme fund).
require_once 'inc/php2htm.lib.php';

// UTF-8-kontrol af alt hvad en side modtager (formularer, links) - se tc_utf8() i inc/core_utils.lib.php
$_GET  = tc_utf8($_GET);
$_POST = tc_utf8($_POST);
$_REQUEST = tc_utf8($_REQUEST);

// Sessionen (navn, cookie kun for installationens mappe, httponly/secure/samesite, fornyelse) - inc/session.inc.php
require_once __DIR__ . '/session.inc.php';
tc_session_start();

// 1. --- HÅNDTER NIVEAUSKIFT FRA L-INDIKATOR (Kører ALTID) ---
// Kun en midlertidig forhåndsvisning af et LAVERE niveau end brugerens ægte niveau (real_user_level, sat ved login)
// - aldrig højere. Uden ægte niveau i sessionen afvises skiftet.
if (isset($_GET['set_level'])) {
    $requested_level = (int)$_GET['set_level'];
    $real_level = $_SESSION['real_user_level'] ?? null;
    if ($real_level !== null && $requested_level >= 1 && $requested_level <= $real_level) {
        $_SESSION['user_level'] = $requested_level;
    }
}

// 2. --- SPROG-HÅNDTERING (Kører ALTID) ---
if (isset($_GET['l'])) {
    $requested_lang = strtolower((string)$_GET['l']);
    // (kun et sprog brugerfladen har - ?l=xx gav en blanding af rå nøgler og <html lang="xx">, som set_lang.php)
    $tc_lang_codes = tc_lang_codes();
    if (preg_match('/^[a-z]{2}$/', $requested_lang) && (!$tc_lang_codes || in_array($requested_lang, $tc_lang_codes, true))) {
        $_SESSION['lang'] = $requested_lang;
        
        // Opdater proglang med det samme, så biblioteket forstår det
        if ($requested_lang === 'en') {
            $_SESSION['proglang'] = 'en : English';
        } else {
            $_SESSION['proglang'] = 'da : Dansk';
        }
    }
}

// Fallback hvis sessionen ikke er sat endnu
// (sat længere nede, efter forbindelsen til regnskabet - standardsproget følger landepakken)
if (!isset($_SESSION['proglang'])) {
    $_SESSION['proglang'] = 'da : Dansk';
}

// Hent den aktuelle sti med det samme
$current_url = $_SERVER['REQUEST_URI'];
// Er det selve login-siden? Afgøres af scriptets filnavn - før var det "login.php" et sted i adressen, så
// fx sales_hub.php?x=login.php sprang hele login-kontrollen over og viste siden uden login
$auth_is_login_page = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'login.php';

// 3. --- AKTIV HARD TIMEOUT KONTROL (Kører kun hvis logget ind og ikke på login.php) ---
$max_inactivity = 43200; // 12 timers inaktivitet tilladt inden hårdt udsmid
if (isset($_SESSION['user_id']) && !$auth_is_login_page) {
    if (isset($_SESSION['last_activity'])) {
        $inactive_time = time() - $_SESSION['last_activity'];
        
        if ($inactive_time > $max_inactivity) {
            // Tving udsmidning
            $_SESSION = array();
            session_destroy();
            
            // Gem arbejdssiden i cookien inden vi dør
            if (!empty($current_url)) {
                setcookie('redirect_to', $current_url, tc_session_cookie_opts(time() + 3600));      // (HttpOnly/Secure/SameSite som sessionscookien - før ingen af dem)
            }
            header("Location: " . tc_base_path() . "login.php");
            exit;
        }
    }
    $_SESSION['last_activity'] = time(); // Opdater aktivitet ved gyldigt klik
}

// 4. --- LOGIN-KONTROL ---
if ($auth_is_login_page) {
    return; 
}

if (!isset($_SESSION['user_id']) || $_SESSION['user_id'] <= 0) {
    if (!empty($current_url)) {
        setcookie('redirect_to', $current_url, tc_session_cookie_opts(time() + 3600));      // (HttpOnly/Secure/SameSite som sessionscookien)
    }
    header("Location: " . tc_base_path() . "login.php");
    exit;
}

// 4a. --- DEAKTIVERET-KONTO-TJEK: denne fil har ALDRIG genslået den logget-ind bruger op i databasen efter selve
// login-øjeblikket - alt (rolle, niveau, brugernavn) kom udelukkende fra sessionsvariabler sat én gang ved login.
// En admin der ændrede en andens rolle, kodeord, eller (denne feature) deaktiverede kontoen, havde derfor INGEN
// effekt på en allerede aktiv session, som forblev fuldt funktionsdygtig indtil brugeren selv loggede ud.
require_once 'inc/db_connect.inc.php';
if (!isset($_SESSION['lang'])) $_SESSION['lang'] = tc_default_lang();      // (landepakkens sprog - ikke altid dansk)
$auth_has_is_active_col = db_has_column($conn, 'users', 'is_active');
// Kodeordet ændret siden login (fx nulstillet af en administrator efter et brud): sessionen er ikke længere gyldig.
// En session fra før denne kontrol får blot sit fingeraftryk sat første gang.
// (ét opslag af brugeren pr. side - kodeord, aktiv og rolle/niveau nedenfor; før tre)
$auth_pw_row = DB::fetch_assoc(DB::query($conn, "SELECT password_hash, user_role, user_level" . ($auth_has_is_active_col ? ', is_active' : '') . " FROM users WHERE user_id = " . (int)$_SESSION['user_id']));
$auth_pw_fp  = tc_pw_fingerprint((string)($auth_pw_row['password_hash'] ?? ''));
if (!isset($_SESSION['pw_fp'])) $_SESSION['pw_fp'] = $auth_pw_fp;
elseif (!$auth_pw_row || !hash_equals((string)$_SESSION['pw_fp'], $auth_pw_fp)) {
    $_SESSION = array();
    session_destroy();
    header("Location: " . tc_base_path() . "login.php");
    exit;
}
if ($auth_has_is_active_col) {
    if (!$auth_pw_row || (int)$auth_pw_row['is_active'] === 0) {
        $_SESSION = array();
        session_destroy();
        header("Location: " . tc_base_path() . "login.php?msg=account_disabled");
        exit;
    }
}
// ?Debug=true for en indlogget bruger - også på sider der indlæser db_connect.inc.php før denne fil (sessionen fandtes
// ikke endnu, da db_connect afgjorde om fejl måtte vises)
if (isset($_GET['Debug']) && $_GET['Debug'] === 'true' && !ini_get('display_errors')) {
    ini_set('display_errors', 1);
    $GLOBAL_DEBUG_ALERT = '<div style="background:red; color:white; padding:5px; position:fixed; bottom:0; right:0; z-index:9999; font-size:10px; opacity:0.7;">DEBUG ACTIVE</div>';
}
// Login'et gælder kun det regnskab, det blev givet i - er et andet valgt i sessionen, logges brugeren ud.
if ((string)($_SESSION['auth_account_id'] ?? '-') !== (string)($_SESSION['account_id'] ?? '')) {
    foreach (['user_id', 'user_name', 'user_level', 'real_user_level', 'user_role', 'auth_account_id'] as $k) unset($_SESSION[$k]);
    header("Location: " . tc_base_path() . "login.php");
    exit;
}
// Rolle og niveau læses ved hver side, så en ændret rolle virker straks. Et midlertidigt sænket visningsniveau
// (?set_level=) bevares, men kan aldrig ligge over det nye niveau.
$auth_role_row = $auth_pw_row;
if ($auth_role_row) {
    $auth_db_level = (int)$auth_role_row['user_level'];
    $auth_real     = (int)($_SESSION['real_user_level'] ?? $auth_db_level);
    if ($auth_db_level !== $auth_real || (string)($_SESSION['user_role'] ?? '') !== (string)$auth_role_row['user_role']) {
        $auth_cur = (int)($_SESSION['user_level'] ?? $auth_db_level);
        $_SESSION['user_level']      = ($auth_cur >= $auth_real) ? $auth_db_level : min($auth_cur, $auth_db_level);
        $_SESSION['real_user_level'] = $auth_db_level;
        $_SESSION['user_role']       = (string)$auth_role_row['user_role'];
    }
}

// 4b. --- CSRF-BESKYTTELSE (kun POST, kun for logget-ind brugere) ---
// SameSite=Lax beskytter ikke mod en auto-indsendt formular på en fremmed side. En forespørgsel over post_max_size
// kommer med tom $_POST - den får beskeden "for stor" i stedet for en CSRF-fejl.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $tc_back = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $tc_back = (parse_url($tc_back, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') || parse_url($tc_back, PHP_URL_HOST) === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) ? $tc_back : 'index.php';
    redirect($tc_back, sprintf(lang('@The upload was too large (the maximum is %s) - nothing was saved.'), ini_get('post_max_size')), 'error');
}
// En formular med flere felter end max_input_vars (typisk 1000) skæres STILLE af af PHP - fx en lageroptælling med
// over 1000 varer eller en meget lang faktura: resten blev aldrig gemt, uden besked. Afvises nu i stedet.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($tc_max_vars = (int)ini_get('max_input_vars')) > 0) {
    $tc_nvars = 0;
    array_walk_recursive($_POST, function () use (&$tc_nvars) { $tc_nvars++; });
    if ($tc_nvars >= $tc_max_vars) {
        $tc_back = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $tc_back = (parse_url($tc_back, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') || parse_url($tc_back, PHP_URL_HOST) === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) ? $tc_back : 'index.php';
        redirect($tc_back, sprintf(lang('@The form has more fields than the server accepts (max_input_vars = %d) - nothing was saved. Save it in smaller parts, or raise max_input_vars in the PHP settings.'), $tc_max_vars), 'error');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_verify()) {
    http_response_code(403);
    die(lang('@Security check failed (CSRF). Please reload the page and try again.'));
}
// Handlinger der startes af et LINK kommer som POST (htm_Header()'s tcPost) - en handling som GET afvises
// altid, også med csrf_token i URL'en. Se csrf_get_actions()/csrf_action_by_name() i inc/php2htm.lib.php.
if (csrf_get_is_action()) {
    http_response_code(403);
    die(lang('@Security check failed (CSRF). Please reload the page and try again.'));
}
// Et link sendt som POST (nøglen er tjekket ovenfor) behandles som den GET det var: handlings-scriptet
// læser stadig $_GET, og en side der også har en formular, tager det ikke for en indsendt formular.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_tc_link'])) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_REQUEST = $_GET;
}

// 5. --- BRUGER-NIVEAU KONTROL ---
// Fail-safe er det laveste niveau (1), som users.user_level's egen standardværdi.
$uLev = $_SESSION['user_level'] ?? 1;

if (isset($rLev) && $uLev < $rLev) {
    deny_access_gracefully((int)$rLev);
}

// Central funktion til at afvise adgang med bevaret menu og design - med årsagen: $need_level = siden kræver et
// brugerniveau; uden = siden kræver administrator-rollen (sådan kalder admin-siderne den). Før stod der altid "dit
// brugerniveau er ikke højt nok" - også for en bruger på niveau 3, der manglede administrator-rollen.
function deny_access_gracefully(?int $need_level = null) {
    $lvl  = (int)($_SESSION['user_level'] ?? 1);
    $real = (int)($_SESSION['real_user_level'] ?? $lvl);
    $role = (string)($_SESSION['user_role'] ?? '');
    if ($need_level !== null) {
        $why = sprintf(lang('@This page requires user level %d - you are logged in with level %d.'), $need_level, $lvl);
        $how = $real >= $need_level
            ? lang('@You have lowered your own level for this session - raise it again with the level selector in the top bar.')
            : lang('@Ask an administrator to raise your user level under System -> User Management.');
    } elseif ($role !== 'admin') {
        $role_txt = ['user' => '@User', 'accountant' => '@Accountant', 'admin' => '@Administrator'][$role] ?? null;
        $why = sprintf(lang('@This page is only for administrators - your user has the role "%s".'), $role_txt ? lang($role_txt) : htmlspecialchars($role !== '' ? $role : '-'));
        $how = lang('@Ask an administrator to give you the administrator role under System -> User Management.');
    } else {
        $why = lang('@Your user level is not high enough to view this page.');
        $how = '';
    }
    auth_block_page('@Access Denied', 'fa-exclamation-triangle', $why, $how);
}

// Afvisningssiden (menu og design bevaret): $why = årsagen, $how = hvad brugeren kan gøre (begge færdig HTML)
function auth_block_page(string $title, string $icon, string $why, string $how = ''): void {
    if (ob_get_length()) ob_clean();
    if (!function_exists('showMenu')) require_once __DIR__ . '/menu.inc.php';
    htm_Header(lang($title));
    showMenu();
    htm_Card_(lang($title), 600, '', 'access_error', false);
    echo '<div data-tc-denied="1" style="text-align:center; padding:20px;">';      // (markøren genkendes af testpakkens adgangstjek, trin 6b)
    echo '<i class="fa ' . $icon . '" style="font-size:48px; color:var(--color-danger); margin-bottom:15px;"></i>';
    echo '<p style="font-size:1.2em; color:var(--text-main); margin-bottom:10px;">' . $why . '</p>';
    if ($how !== '') echo '<p style="color:var(--text-muted);">' . $how . '</p>';
    echo '<div style="margin-top:25px;">';
    htm_Button('fa-arrow-left', '@Back to Dashboard', 'primary', 'sales_hub.php', '', 'data-hint="' . htmlspecialchars(lang('@Return to the main dashboard')) . '"', '', true);
    echo '</div></div>';
    htm_Card_end();
    htm_Footer();
    exit;
}

// Fælles afvisning af en side, der hører til et lands regler (momsangivelse, OIOUBL, SAF-T DK ...), når den valgte
// landepakke ikke har den - eller bogføringsvalutaen ikke er landets egen.
// $feature: se tc_pack_feature() i inc/country.inc.php - landepakken afgør, om siden findes for virksomhedens land.
function require_country_feature($conn, string $feature) {
    if (tc_pack_feature($feature)) return;
    $base = strtoupper(get_settings($conn)['currency'] ?? 'DKK');
    auth_block_page('@Access Restricted', 'fa-flag',
        lang('@This feature follows the tax and bookkeeping rules of another country, or needs the country\'s own currency as base currency.'),
        sprintf(lang('@Your company is set up with the country %s and %s as its base currency (Company Settings).'), htmlspecialchars((string)tc_country_pack('name', '')), htmlspecialchars($base)));
}
