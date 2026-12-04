<?php # /login.php v:1.3.4 d:2026-12-02 i:evs
# Login-siden. Understøtter valgbar database-type (SQLite/MySQL) via
# formularen, to-faktor-login (TOTP, trin 2 efter korrekt adgangskode, kun
# for brugere der har slået det til via my_2fa.php), session_regenerate_id()
# ved login (sessionsfiksering), og real_user_level (kan ikke selv-eskaleres
# via ?set_level=). En simpel 5-forsøg/15-minutters kontolåsning pr.
# brugernavn genbruger den eksisterende login_log-tabel til at tælle nylige
# mislykkede forsøg, før adgangskode/2FA overhovedet tjekkes.
ob_start();

// Sørg for at login bruger NØJAGTIG samme sessionsnavn og cookie-parametre som auth.inc.php (tc_session_start()).
require_once 'inc/session.inc.php';
tc_session_start();
// --- NYT: LÆS EVT. VALGT DATABASE-TYPE FRA FORMULAREN, FØR db_connect.inc.php KØRER. db_connect.inc.php læser
// $_SESSION['db_type'] og bruger den sektion (mysql_config/sqlite_config) i stedet for env.ini's statiske
// ACTIVE_DB.
if (isset($_POST['db_type']) && in_array($_POST['db_type'], ['mysql', 'sqlite'], true)) {
    $_SESSION['db_type'] = $_POST['db_type'];
}

// --- NYT: VALG AF REGNSKAB (flere regnskaber pr. installation) --- Læses FØR db_connect.inc.php køres, præcis som
// db_type ovenfor - så det regnskab brugeren lige har valgt bliver det, siden rent faktisk forbinder til på denne
// sidevisning. Findes inc/data/accounts.json slet ikke (almindelig ét-regnskabs-installation), returnerer
// account_list altid et tomt array, og hele denne mekanisme er et no-op - se inc/account.lib.php og
// inc/db_connect.inc.php.
require_once 'inc/account.lib.php';
// Et skift af regnskab logger ud - samme user_id er en anden bruger i et andet regnskab (auth.inc.php afviser også
// en uoverensstemmelse).
function login_forget_user(): void {
    foreach (['user_id', 'user_name', 'user_level', 'real_user_level', 'user_role', 'auth_account_id', 'totp_pending', 'csrf_token'] as $k) unset($_SESSION[$k]);
}
// Kun et aktivt, registreret regnskab (som vælgeren viser) - et deaktiveret regnskab kunne ellers stadig logges ind i
// med et håndlavet POST, og et ukendt id faldt tilbage til env.inis database
if (isset($_POST['account_id']) && $_POST['account_id'] !== ''
    && in_array((string)$_POST['account_id'], array_map(fn($e) => (string)($e['id'] ?? ''), account_list()), true)) {
    if ((string)$_POST['account_id'] !== (string)($_SESSION['account_id'] ?? '')) login_forget_user();
    $_SESSION['account_id'] = (string)$_POST['account_id'];
}
// Skift regnskab: ryd valget og vis vælgeren igen fra bunden.
if (isset($_GET['change_account'])) {
    login_forget_user();
    unset($_SESSION['account_id']);
    header("Location: login.php");
    exit;
}
// Intet regnskab valgt endnu -> det første registrerede vælges automatisk (ved 2+ kan det skiftes i dropdown'en
// øverst i login-formularen). Sker FØR db_connect.inc.php køres, så selv denne (første) sidevisning
// forbinder til det rigtige regnskab, ikke env.inis statiske fallback.
// (et regnskab der er deaktiveret, mens det stod valgt i sessionen, vælges fra)
$la_active_ids = array_map(fn($e) => (string)($e['id'] ?? ''), account_list());
if (!empty($_SESSION['account_id']) && $la_active_ids && !in_array((string)$_SESSION['account_id'], $la_active_ids, true)) {
    login_forget_user();
    unset($_SESSION['account_id']);
}
if (empty($_SESSION['account_id'])) {
    $first_account = account_list();
    if (count($first_account) >= 1) {
        $_SESSION['account_id'] = $first_account[0]['id'];
    }
}

// Afbryd en igangværende 2FA-udfordring (trin 2) og start forfra - fx hvis
// brugeren indtastede forkert brugernavn/kodeord og vil starte helt om.
if (isset($_GET['cancel_2fa'])) {
    unset($_SESSION['totp_pending']);
    header("Location: login.php");
    exit;
}

require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/totp.lib.php';

// Regnskabsvælger: ved 2+ aktive regnskaber vises en dropdown øverst i login-formularen (se nedenfor);
// 0 eller 1 -> ingen vælger. At oprette et nyt regnskab kræver admin-login og sker derfor bevidst IKKE
// herfra, men fra regnskabs-administration inde i selve programmet.
$accounts = account_list();

// Find env-filen (samme logik som db_connect) - inc/data/env.ini først, de gamle stier som fallback.
$env_paths = ['inc/data/env.ini', 'env.ini', '.env', 'inc/env.ini', 'inc/.env'];
$env_file = '';
foreach ($env_paths as $path) {
    if (file_exists($path)) { $env_file = $path; break; }
}

// Læs konfigurationen
$config = $env_file ? parse_ini_file($env_file, true) : [];

// Tjek om MySQL er opsat
$mysql_configured = (
    !empty($config['mysql_config']['DB_HOST']) && 
    !empty($config['mysql_config']['DB_NAME'])
);

$error_msg = "";

// 1. Tjek for eksisterende brugere (Setup-tjek)
$check_users = DB::query($conn, "SELECT COUNT(*) FROM users");
if ($check_users) {
    $user_count = DB::fetch_row($check_users)[0];
    if ($user_count == 0 && file_exists('inc/user_create_admin.php')) {
        require_once 'inc/user_create_admin.php';
        exit;
    }
}

// Fuldfører selve login-sessionen - fælles for både almindeligt login (uden
// 2FA) og trin 2 nedenfor (efter en bekræftet 2FA-kode). Uændret indhold ift.
// den oprindelige login-blok, kun udtrukket så den kan genbruges to steder.
function login_complete_session(array $row, string $chosen_db_type, ?string $chosen_account_id = null): void {
    // Sessions-fiksering: nyt sessions-ID ved login, så et ID en angriber evt.
    // har "fikseret" før login ikke kan genbruges til at kapre den nu-
    // autentificerede session bagefter.
    session_regenerate_id(true);

    $keep_lang = (string)($_SESSION['lang'] ?? '');      // (sproget valgt på login-siden - nulstillingen herunder slettede det)
    $_SESSION = array();
    $_SESSION['user_id']    = (int)$row['user_id'];
    $_SESSION['user_name']  = (string)$row['username'];
    $_SESSION['user_level'] = (int)$row['user_level'];
    // Ægte niveau fra databasen - IKKE det samme som user_level ovenfor, som
    // kan sænkes midlertidigt via ?set_level= (se inc/auth.inc.php) for at
    // forhåndsvise et lavere niveau. Sat KUN her, ved reelt login -
    // ?set_level= må aldrig kunne hæve user_level over dette, ellers kan
    // enhver bruger give sig selv admin-niveau blot ved at besøge ?set_level=3.
    $_SESSION['real_user_level'] = (int)$row['user_level'];
    $_SESSION['user_role']  = (string)$row['user_role'];
    if (!empty($row['password_hash'])) $_SESSION['pw_fp'] = tc_pw_fingerprint((string)$row['password_hash']);      // (et nyt kodeord logger andre sessioner ud - se inc/auth.inc.php; 2FA-trinnet: sættes ved første side)
    // (sproget valgt på login-siden - før blev det altid sat til dansk ved login)
    $_SESSION['lang']       = preg_match('/^[a-z]{2}$/', $keep_lang) ? $keep_lang : tc_default_lang();
    $_SESSION['db_type']    = $chosen_db_type;
    // NYT: bevar det valgte regnskab på tværs af session-nulstillingen ovenfor, præcis som db_type - ellers ville
    // en vellykket 2FA-runde (som selv går via denne funktion) stille skifte tilbage til intet regnskab valgt.
    if ($chosen_account_id !== null) {
        $_SESSION['account_id'] = $chosen_account_id;
    }
    // Det regnskab login'et gælder (se inc/auth.inc.php) - et andet regnskab kræver et nyt login
    $_SESSION['auth_account_id'] = (string)($_SESSION['account_id'] ?? '');
}

// Efter login sendes brugeren til den side, de var på vej til (redirect_to-cookien fra auth.inc.php).
function login_get_safe_redirect(): string {
    $target = $_COOKIE['redirect_to'] ?? '';
    // Kun en lokal sti: præcis ét indledende "/" + et alfanumerisk tegn (ikke "//evil.com"), og intet ":" (intet skema).
    // "%" er tilladt - REQUEST_URI er procent-kodet (fx en OAuth-kode i bank_integration_callback.php?code=...).
    if ($target !== ''
        && preg_match('#^/[A-Za-z0-9][A-Za-z0-9_\-./?=&%]*$#', $target)
        && strpos($target, 'login.php') === false) {
        return $target;
    }
    return 'index.php';
}
// Cookien er sat med installationens mappe som sti (inc/auth.inc.php) - sletningen skal bruge samme sti. Med '/' blev den
// aldrig slettet i en undermappe-installation, og hvert login den næste time endte på den gamle side igen.
function login_clear_redirect_cookie(): void {
    $o = tc_session_cookie_opts(time() - 3600);      // (samme flag som ved oprettelsen i inc/auth.inc.php)
    setcookie('redirect_to', '', $o);
    if ($o['path'] !== '/') setcookie('redirect_to', '', ['path' => '/'] + $o);
}

// 1b. Login med MitID (tilvalg - inc/oidc.inc.php): ?mitid=start sender til brokeren, og brokeren sender tilbage til
// mitid_callback.php (-> ?mitid=cb her). Samme tilbagekald knytter MitID til en indlogget bruger (startet fra my_2fa.php).
// MitID er selv to-faktor, så app-koden springes over.
require_once 'inc/oidc.inc.php';
if (isset($_GET['mitid']) && mitid_ready($conn)) {
    $mi_ip = $_SERVER['REMOTE_ADDR'] ?? '';  $mi_ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 240);
    try {
        if ($_GET['mitid'] === 'start') {
            header('Location: ' . oidc_start('login', ['account_id' => (string)($_SESSION['account_id'] ?? '')]));
            exit;
        }
        if ($_GET['mitid'] === 'cb') {
            $mi_was_link = (($_SESSION['oidc']['purpose'] ?? '') === 'link');      // (oidc_finish fjerner den, også ved en fejl)
            [$mi_purpose, $mi_claims, $mi_pending] = oidc_finish($_GET);
            $mi_sub = (string)$mi_claims['sub'];
            if ($mi_purpose === 'link') {
                $mi_uid = (int)($_SESSION['user_id'] ?? 0);
                if ($mi_uid <= 0 || $mi_uid !== (int)($mi_pending['user_id'] ?? -1)) throw new Exception(lang('@MitID: log in with your password first.'));
                if (DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT user_id FROM users WHERE mitid_sub = ? AND user_id <> ?", [$mi_sub, $mi_uid]))) {
                    throw new Exception(lang('@This MitID is already linked to another user.'));
                }
                DB::prepare_and_execute($conn, "UPDATE users SET mitid_sub = ? WHERE user_id = ?", [$mi_sub, $mi_uid]);
                log_action($conn, 'LINK_MITID', 'users', $mi_uid, null, ['mitid' => 'linked']);
                redirect('my_2fa.php', '@Your MitID is now linked - you can log in with MitID.');
            }
            // (login'et gælder det regnskab, der var valgt, da det blev startet)
            if ((string)($mi_pending['account_id'] ?? '') !== (string)($_SESSION['account_id'] ?? '')) throw new Exception(lang('@MitID: the login session has expired - please try again.'));
            $mi_active = db_has_column($conn, 'users', 'is_active');
            $row = DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT user_id, username, password_hash, user_role, user_level" . ($mi_active ? ', is_active' : '') . " FROM users WHERE mitid_sub = ?", [$mi_sub]));
            if (!$row || ($mi_active && (int)$row['is_active'] === 0)) {
                DB::prepare_and_execute($conn, "INSERT INTO login_log (logged_username, ip_address, status, user_agent) VALUES (?, ?, 'Failed - MitID', ?)", ['MitID', $mi_ip, $mi_ua]);
                throw new Exception(lang('@This MitID is not linked to an active user in this ledger. Log in with your password and link MitID under Password and Two-Factor Login.'));
            }
            DB::prepare_and_execute($conn, "INSERT INTO login_log (user_id, logged_username, ip_address, status, user_agent) VALUES (?, ?, ?, 'Success', ?)", [$row['user_id'], $row['username'], $mi_ip, 'MitID; ' . $mi_ua]);
            login_complete_session($row, (string)$db_type, isset($_SESSION['account_id']) ? (string)$_SESSION['account_id'] : null);
            $redirect = login_get_safe_redirect();
            login_clear_redirect_cookie();
            header('Location: ' . $redirect);
            exit;
        }
    } catch (Throwable $e) {
        // Knyt MitID (fra Opsætning) der mislykkes eller afbrydes: tilbage til siden man kom fra - brugeren er stadig
        // logget ind, og fejlen stod før på login-siden
        if (!empty($mi_was_link) && !empty($_SESSION['user_id'])) redirect('my_2fa.php', htmlspecialchars($e->getMessage()), 'error');
        $error_msg = htmlspecialchars($e->getMessage());
    }
}

// 2. Håndter Login-post, TRIN 1 (brugernavn + adgangskode)
if (isset($_POST['login'])) {
    // Login-CSRF: auth.inc.php's centrale tjek gælder kun logget-ind brugere, så login tjekker selv.
    if (!csrf_verify()) {
        $error_msg = lang('@Security check failed (CSRF) - reload the page and try again.');
    } else {
    $initials = trim($_POST['initials'] ?? '');
    $pass     = $_POST['password'] ?? '';
    $ip       = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ua       = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');      // (en klient uden User-Agent gav PHP-advarsler)

    // Højst 5 mislykkede forsøg (adgangskode og 2FA, 'Failed%') pr. 15 minutter siden seneste rigtige login - tjekket før
    // password_verify. Uafhængigt af store/små bogstaver (MySQL matcher brugernavnet sådan).
    $lock_check_sql = "SELECT COUNT(*) AS n FROM login_log
                        WHERE LOWER(logged_username) = LOWER(?) AND status LIKE 'Failed%'
                          AND log_id > COALESCE((SELECT MAX(s.log_id) FROM login_log s WHERE LOWER(s.logged_username) = LOWER(?) AND s.status = 'Success'), 0)      -- (kun forsøg efter seneste rigtige login - ellers spærrede gamle tastefejl en bruger, der lige var logget ind)
                          AND login_time >= " . (DB::is_sqlite() ? "datetime('now', '-15 minutes')" : "DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $lock_res = DB::prepare_and_execute($conn, $lock_check_sql, [$initials, $initials]);
    $recent_failures = $lock_res ? (int)(DB::fetch_assoc($lock_res)['n'] ?? 0) : 0;

    if ($recent_failures >= 5) {
        $error_msg = lang('@Too many failed login attempts. Try again in 15 minutes.');
    } else {
        // VIGTIGT: hvis migrate_2fa.php ikke er kørt endnu, findes totp_*- kolonnerne ikke, og forespørgslen ville
        // ellers kaste en uhåndteret PDOException - der ville låse ALLE brugere (inkl. admin) helt ude, også fra
        // at kunne nå frem til selve migrationen (som kræver login). Prøv derfor den fulde forespørgsel først, og
        // fald tilbage til den gamle 5-kolonne-udgave (2FA behandlet som slået fra) hvis den fejler.
        // NYT: samme "prøv den fulde forespørgsel, fald tilbage hvis kolonnen ikke findes endnu"-mønster som
        // totp_*-kolonnerne allerede bruger nedenfor - is_active findes kun efter
        // db-setup/migrate_user_active_status.php er kørt. Manglende kolonne behandles som "aktiv" (kolonnens eget
        // DEFAULT 1 når den findes), ikke som "afvist" - en frisk installation uden migrationen kørt endnu må
        // aldrig kunne låse admin ude af sit eget system.
        // Brugernavnet uden hensyn til store/små bogstaver på begge motorer (MySQL's collation gør det selv; på SQLite kunne
        // "Jens" ikke logge ind som "jens") - et eksakt match vinder, hvis to gamle brugere kun adskiller sig derved
        $u_where  = (DB::is_sqlite() ? "tc_lower(username) = ?" : "username = ?") . " ORDER BY CASE WHEN username = ? THEN 0 ELSE 1 END LIMIT 1";
        $u_params = [DB::is_sqlite() ? mb_strtolower($initials, 'UTF-8') : $initials, $initials];
        try {
            $sql = "SELECT user_id, username, password_hash, user_role, user_level, totp_enabled, totp_secret, totp_recovery_codes, is_active FROM users WHERE $u_where";
            $res = DB::prepare_and_execute($conn, $sql, $u_params);
        } catch (\Throwable $e) {
            try {
                $sql = "SELECT user_id, username, password_hash, user_role, user_level, totp_enabled, totp_secret, totp_recovery_codes FROM users WHERE $u_where";
                $res = DB::prepare_and_execute($conn, $sql, $u_params);
            } catch (\Throwable $e2) {
                $sql = "SELECT user_id, username, password_hash, user_role, user_level FROM users WHERE $u_where";
                $res = DB::prepare_and_execute($conn, $sql, $u_params);
            }
        }

        // Tjek om vi får et resultat tilbage
        if ($res && $row = DB::fetch_assoc($res)) {
            // (kun med det rigtige kodeord: før fik enhver at vide, at et brugernavn fandtes og var deaktiveret)
            if (isset($row['is_active']) && (int)$row['is_active'] === 0 && password_verify($pass, $row['password_hash'])) {
                $error_msg = lang('@This user account is deactivated. Contact your administrator.');
                $fail_sql = "INSERT INTO login_log (logged_username, ip_address, status, user_agent) VALUES (?, ?, 'Failed', ?)";
                DB::prepare_and_execute($conn, $fail_sql, [$initials, $ip, $ua]);
            } elseif (password_verify($pass, $row['password_hash'])) {
                // Bevar db_type i sessionen på tværs af $_SESSION-nulstillingen herunder,
                // så resten af sessionen efter login forbliver på samme database.
                $chosen_db_type    = $_SESSION['db_type'] ?? $db_type;
                // NYT: samme princip for det valgte regnskab.
                $chosen_account_id = $_SESSION['account_id'] ?? null;

                // To-faktor-login: hvis slået til for denne bruger, er adgangskoden kun FØRSTE faktor - login
                // fuldføres IKKE her. $_SESSION['user_id'] sættes bevidst ikke endnu - auth.inc.php ville ellers
                // betragte brugeren som fuldt logget ind før 2.
                if (!empty($row['totp_enabled'])) {
                    $_SESSION['totp_pending'] = [
                        'user_id'         => (int)$row['user_id'],
                        'username'        => (string)$row['username'],
                        'user_role'       => (string)$row['user_role'],
                        'user_level'      => (int)$row['user_level'],
                        'db_type'         => $chosen_db_type,
                        'account_id'      => $chosen_account_id,
                        'totp_secret'     => $row['totp_secret'],
                        'recovery_codes'  => $row['totp_recovery_codes'],
                        'logged_username' => $initials,
                    ];
                } else {
                    $log_sql = "INSERT INTO login_log (user_id, logged_username, ip_address, status, user_agent) VALUES (?, ?, ?, 'Success', ?)";
                    DB::prepare_and_execute($conn, $log_sql, [$row['user_id'], $initials, $ip, $ua]);

                    login_complete_session($row, $chosen_db_type, $chosen_account_id);
                    $redirect = login_get_safe_redirect();
                    login_clear_redirect_cookie();
                    header("Location: " . $redirect);
                    exit;
                }
            } else {
                $error_msg = lang('@Wrong username or password.');
                $fail_sql = "INSERT INTO login_log (logged_username, ip_address, status, user_agent) VALUES (?, ?, 'Failed', ?)";
                DB::prepare_and_execute($conn, $fail_sql, [$initials, $ip, $ua]);
            }
        } else {
            $error_msg = lang('@Wrong username or password.');      // (samme besked som et forkert kodeord - afslørede ellers hvilke brugernavne der findes)
            $fail_sql = "INSERT INTO login_log (logged_username, ip_address, status, user_agent) VALUES (?, ?, 'Failed', ?)";
            DB::prepare_and_execute($conn, $fail_sql, [$initials, $ip, $ua]);
        }
    }
    }
}

// 2b. Håndter Login-post, TRIN 2 (6-cifret app-kode ELLER en gendannelseskode)
if (isset($_POST['totp_login']) && !empty($_SESSION['totp_pending'])) {
    // Samme CSRF-rettelse som TRIN 1 ovenfor - se dens kommentar.
    if (!csrf_verify()) {
        $error_msg = lang('@Security check failed (CSRF) - reload the page and try again.');
    } else {
    $pending = $_SESSION['totp_pending'];
    $code    = trim($_POST['totp_code'] ?? '');
    $ip      = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ua      = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');      // (en klient uden User-Agent gav PHP-advarsler)

    // Samme 5-forsøg/15-minutters-låsning på 2FA-trinnet.
    $lock_check_sql = "SELECT COUNT(*) AS n FROM login_log
                        WHERE LOWER(logged_username) = LOWER(?) AND status LIKE 'Failed%'
                          AND log_id > COALESCE((SELECT MAX(s.log_id) FROM login_log s WHERE LOWER(s.logged_username) = LOWER(?) AND s.status = 'Success'), 0)      -- (kun forsøg efter seneste rigtige login - ellers spærrede gamle tastefejl en bruger, der lige var logget ind)
                          AND login_time >= " . (DB::is_sqlite() ? "datetime('now', '-15 minutes')" : "DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $lock_res = DB::prepare_and_execute($conn, $lock_check_sql, [$pending['logged_username'], $pending['logged_username']]);
    $recent_failures = $lock_res ? (int)(DB::fetch_assoc($lock_res)['n'] ?? 0) : 0;

    if ($recent_failures >= 5) {
        $error_msg = lang('@Too many failed login attempts. Try again in 15 minutes.');
    } else {
        // Et tidstrin, der allerede er brugt til et login (totp_last_step_<user_id> i settings), afvises - en kode kan ikke
        // genbruges inden for sit vindue.
        $step_key       = 'totp_last_step_' . (int)$pending['user_id'];
        $step           = totp_match_step($pending['totp_secret'], $code);
        $last_step_row  = DB::fetch_assoc(DB::query($conn, "SELECT setting_value FROM settings WHERE setting_key = '" . DB::escape($conn, $step_key) . "'"));
        $valid          = $step !== null && $step > (int)($last_step_row['setting_value'] ?? 0);
        $used_recovery  = false;
        $remaining_codes = null;

        // Faldt appens 6-cifrede kode ikke igennem, prøv om det i stedet er en
        // af de gemte engangs-gendannelseskoder (bcrypt-hashet, ligesom kodeord).
        // Koderne læses fra databasen nu, ikke fra sessionens kopi fra trin 1: med to login-faner kunne en brugt kode ellers
        // bruges igen i den anden fane, og dens gemte liste skrev de allerede brugte koder tilbage
        $rc_row = DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT totp_recovery_codes FROM users WHERE user_id = ?", [(int)$pending['user_id']]));
        $rc_old = (string)($rc_row['totp_recovery_codes'] ?? '');
        if (!$valid && $rc_old !== '') {
            $codes = json_decode($rc_old, true) ?: [];
            // Koderne er "ABCD-EFGH" - skrevet med små bogstaver, uden bindestreg eller med mellemrum blev de afvist
            $rc_in = strtoupper((string)preg_replace('/[^0-9A-Za-z]/', '', $code));
            $rc_code = strlen($rc_in) === 8 ? substr($rc_in, 0, 4) . '-' . substr($rc_in, 4) : $code;
            foreach ($codes as $i => $hash) {
                if ($rc_code !== '' && password_verify($rc_code, $hash)) {
                    unset($codes[$i]);
                    $remaining_codes = array_values($codes); // engangskode - fjernes efter brug
                    // Koden tages atomisk (kun hvis listen er uændret) - to samtidige forsøg med samme kode giver ét login
                    $rc_claim = DB::prepare_and_execute($conn, "UPDATE users SET totp_recovery_codes = ? WHERE user_id = ? AND totp_recovery_codes = ?",
                        [json_encode($remaining_codes), (int)$pending['user_id'], $rc_old]);
                    $valid = $used_recovery = ($rc_claim && DB::affected_rows($conn, $rc_claim) > 0);
                    break;
                }
            }
        }

        if ($valid) {
            $log_sql = "INSERT INTO login_log (user_id, logged_username, ip_address, status, user_agent) VALUES (?, ?, ?, 'Success', ?)";
            DB::prepare_and_execute($conn, $log_sql, [$pending['user_id'], $pending['logged_username'], $ip, $ua]);

            $row = [
                'user_id'    => $pending['user_id'],
                'username'   => $pending['username'],
                'user_role'  => $pending['user_role'],
                'user_level' => $pending['user_level'],
            ];
            if ($step !== null && !$used_recovery) {
                setting_set($conn, $step_key, (string)$step);
            }
            login_complete_session($row, $pending['db_type'], $pending['account_id'] ?? null);

            if ($used_recovery && $remaining_codes !== null) {
                log_action($conn, 'USE_2FA_RECOVERY_CODE', 'users', $pending['user_id'], null, ['remaining' => count($remaining_codes)]);
            }

            $redirect = login_get_safe_redirect();
            login_clear_redirect_cookie();
            header("Location: " . $redirect);
            exit;
        } else {
            $error_msg = lang('@Incorrect code. Please try again.');
            $fail_sql = "INSERT INTO login_log (logged_username, ip_address, status, user_agent) VALUES (?, ?, 'Failed - 2FA', ?)";
            DB::prepare_and_execute($conn, $fail_sql, [$pending['logged_username'], $ip, $ua]);
        }
    }
    }
}

// 3. Generer HTML
// Login-siden låses bevidst til light-tema: der findes ingen temavælger her
// (showMenu() vises jo ikke før login), så en tidligere gemt dark/custom-
// cookie ville ellers gøre siden svær at bruge uden mulighed for selv at
// skifte tilbage. Se htm_Header()'s $force_theme-parameter.
htm_Header(lang('@Login'), 1600, true, 'light');

echo '<div style="display: flex; justify-content: center; align-items: center; min-height: 80vh;">';

htm_Card_(
    capt: "TinyCash " . lang('@Login'), 
    wdth: '400', 
    form: 'login.php'
);

// Regnskabsvælger (bruger-anmodet: flyttet op øverst som dropdown i stedet for et separat trin med knapper).
// Vises ved 1+ regnskaber (også ét, så navn og motor altid ses øverst) og ikke under 2FA-trinnet (et skift dér ville glemme den halvt indloggede bruger).
// Et skift poster formularen med det samme (uden 'login'), så siden genindlæses forbundet til det valgte
// regnskab - og med et nyt csrf_token, da login_forget_user() rydder det gamle ved skift af regnskab.
if (count($accounts) >= 1 && empty($_SESSION['totp_pending'])) {
    $eng_names = ['sqlite' => 'SQLite', 'mysql' => 'MySQL'];
    $acc_opts  = [];
    foreach ($accounts as $acc) {
        $eng = (($acc['engine'] ?? 'sqlite') === 'mysql') ? 'mysql' : 'sqlite';
        $acc_opts[$acc['id']] = ($acc['name'] ?? $acc['id'])
            . (!empty($acc['is_demo']) ? ' (' . lang('@Demo') . ')' : '')
            . ' · ' . $eng_names[$eng];
    }
    htm_Field(icon: 'fa-building', labl: '@Ledger', name: 'account_id', valu: (string)($_SESSION['account_id'] ?? ''),
        type: 'sele', opti: $acc_opts, extr: 'onchange="this.form.submit()"',
        hint: '@Choose which ledger to sign in to.');
    htm_nl(2);
}

if ($error_msg) { htm_alert($error_msg, 'error', 300); }
if (($_GET['msg'] ?? '') === 'admin_created') {
    htm_alert(lang('@Administrator account created. Please log in.'), 'success', 300);
}
if (($_GET['msg'] ?? '') === 'account_disabled') {
    // NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): inc/auth.inc.php
    // sender hertil, når en allerede aktiv session opdages tilhøre en konto
    // der siden er blevet deaktiveret (se dens egen kommentar).
    htm_alert(lang('@Your account has been disabled. Contact your administrator.'), 'error', 300);
}

if (!empty($_SESSION['totp_pending'])) {
    // --- TRIN 2: 2FA-kode (kun nået hertil efter en korrekt adgangskode
    // for en bruger der har 2FA slået til - se my_2fa.php) ---
    echo '<p style="text-align:center; color:var(--text-muted); font-size:0.9rem;">'
        . sprintf(lang('@Enter the 6-digit code from your authenticator app for %s.'), htmlspecialchars($_SESSION['totp_pending']['username']))
        . '</p>';
    htm_Field(icon: 'fa-key', labl: '@6-digit Code', name: 'totp_code', type: 'text',
        extr: 'required autofocus maxlength="9" autocomplete="one-time-code"',
        hint: '@Or one of your recovery codes', plho: '000000');
    htm_nl(1);
    htm_Button(
        icon: 'fa-check', labl: '@Verify', type: 'primary',
        styl: 'width: 100%; padding: 12px; font-size: 1.1em;',
        attr: 'name="totp_login" data-hint="'.lang('@Verify the code and complete login').'"',
        cont: '<div style="margin-top: 20px;"></div>'
    );
    echo '<div style="text-align:center; margin-top:15px;"><a href="login.php?cancel_2fa=1" data-hint="' . lang('@Cancel the two-factor step and log in again from the beginning') . '" style="color:var(--text-muted); font-size:0.85em; text-decoration:none;"><i class="fa fa-arrow-left"></i> ' . lang('@Cancel and start over') . '</a></div>';
    htm_Card_end();
    echo '</div>';
    htm_Footer();
    exit;
}

// Input felter
htm_Field(icon: 'fa-user', labl: '@Initials', name: 'initials', extr: 'required autofocus',
    hint:'@User name', plho: '@Enter initials...');
htm_nl(2);

htm_Field(icon: 'fa-lock', labl: '@Password', name: 'password', type: 'password',
    extr: 'required style="padding-right: 35px; box-sizing: border-box;"',
    hint:'@User password', plho: '••••••••');
htm_nl(2);

// --- NYT: DATABASE-TYPE VÆLGER --- $db_type er sat af db_connect.inc.php og afspejler den database, siden rent
// faktisk lige har forbundet til.
$is_mysql  = ($db_type === 'mysql');
$is_sqlite = ($db_type === 'sqlite');

// ... (din eksisterende kode)

// Logik for MySQL-feltet
$mysql_disabled = $mysql_configured ? '' : 'disabled';
$mysql_style    = $mysql_configured ? 'cursor:pointer;' : 'cursor:not-allowed; opacity: 0.4;';
$mysql_title    = $mysql_configured ? '' : ' title="'.lang('@MySQL is not configured').'"';
$info           = '';
if ($mysql_disabled ) $info= '<br>'.lang('@MySQL is not setup (disabled) ');
    
// Med regnskaber (accounts.json) bestemmer det valgte regnskab motoren - motor-radioen vises kun på en klassisk
// installation uden regnskaber.
if (empty($accounts)):
echo '<div style="margin-bottom: 15px; padding: 10px 12px; border: 1px solid var(--border-fieldset, #ccc); border-radius: 8px; background: var(--bg-panel, #f8f9fa);"
      data-hint="'.lang('@SQLite up to 50,000 accounting entries<br>MySQL Many many more...<br>MySQL requires advanced installation').$info.'">';

echo '  <div style="font-size: 0.8rem; color: var(--text-muted, #666); margin-bottom: 8px;">
            <i class="fa fa-database" style="margin-right: 5px; color: var(--color-primary);"></i>' . lang('@Database') . '
        </div>';

// SQLite
echo '  <label style="display:inline-flex; align-items:center; gap:5px; margin-right:20px; cursor:pointer; font-size:0.9rem;">
            <input type="radio" name="db_type" value="sqlite" ' . ($is_sqlite ? 'checked' : '') . '> ' . lang('@SQLite (local file)') . '
        </label>';

// MySQL (deaktiveret hvis ikke opsat)
echo '  <label style="display:inline-flex; align-items:center; gap:5px; '.$mysql_style.' font-size:0.9rem;" '.$mysql_title.'>
            <input type="radio" name="db_type" value="mysql" ' . ($is_mysql ? 'checked' : '') . ' ' . $mysql_disabled .'> ' . lang('@MySQL (server)') . '
        </label>';
echo '</div>';
endif;
/* 
echo '<div style="margin-bottom: 15px; padding: 10px 12px; border: 1px solid var(--border-fieldset, #ccc); border-radius: 8px; background: var(--bg-panel, #f8f9fa);"
      data-hint="'.lang('@SQLite up to 50,000 accounting entries<br>MySQL Many many more...<br>MySQL requires advanced installation').'">';
echo '  <div style="font-size: 0.8rem; color: var(--text-muted, #666); margin-bottom: 8px;">';
echo '      <i class="fa fa-database" style="margin-right: 5px; color: var(--color-primary);"></i>' . lang('@Database');
echo '  </div>';
echo '  <label style="display:inline-flex; align-items:center; gap:5px; margin-right:20px; cursor:pointer; font-size:0.9rem;">';
echo '      <input type="radio" name="db_type" value="sqlite" ' . ($is_sqlite ? 'checked' : '') . '>';
echo '      ' . lang('@SQLite (local file)');
echo '  </label>';
echo '  <label style="display:inline-flex; align-items:center; gap:5px; cursor:pointer; font-size:0.9rem;">';
echo '      <input type="radio" name="db_type" value="mysql" ' . ($is_mysql ? 'checked' : '') . '>';
echo '      ' . lang('@MySQL (server)');
echo '  </label>';
echo '</div>';
 */
htm_nl(1);

htm_Button(
        icon: 'fa-sign-in-alt', labl: '@Sign In', type: 'primary',
        styl: 'width: 100%; padding: 12px; font-size: 1.1em;',
        attr: 'name="login" data-hint="'.lang('@Sign in with these credentials').'"',
        cont: '<div style="margin-top: 25px;"></div>'
    );
// MitID som tilvalg - kun når en broker er sat op (inc/oidc.inc.php) og ikke midt i 2FA-trinnet
if (mitid_ready($conn) && empty($_SESSION['totp_pending'])) {
    echo '<a href="login.php?mitid=start" style="display:block; text-align:center; margin-top:10px; padding:11px; border-radius:4px; background:#0060e6; color:#fff; text-decoration:none; font-weight:600;"'
        . ' data-hint="' . htmlspecialchars(lang('@Log in with MitID - your MitID must first be linked to your user under Password and Two-Factor Login.')) . '">'
        . lang('@Log in with MitID') . '</a>';
}
// Sprogvælgeren: dansk, engelsk og landepakkens sprog (fx svensk i Sverige) - før kun dansk og engelsk, så en bruger
// uden for Danmark kunne ikke vælge sit eget sprog, før vedkommende var logget ind.
$ls_langs = ['da' => null, 'en' => null];
$ls_def = tc_default_lang();
if (!isset($ls_langs[$ls_def])) $ls_langs[$ls_def] = null;
foreach (tc_lang_meta() as $ls_l)
    if (array_key_exists((string)($ls_l['code'] ?? ''), $ls_langs)) $ls_langs[$ls_l['code']] = $ls_l;
$ls_links = [];
foreach ($ls_langs as $ls_code => $ls_l) {
    if (!$ls_l) continue;
    // Flaget som flag-icons (som menuen) - Windows viser flag-emoji som bogstaverne "DK"/"GB"
    $ls_flag = strtolower((string)($ls_l['flag'] ?? ''));
    $ls_icon = preg_match('/^[a-z]{2}$/', $ls_flag) ? '<span class="fi fi-' . $ls_flag . '" style="width:20px; height:15px; margin-right:4px;"></span>' : '';
    $ls_links[] = '<a href="set_lang.php?l=' . $ls_code . '" style="text-decoration: none; margin: 0 10px; color: #2c3e50;">' . $ls_icon . htmlspecialchars((string)($ls_l['native'] ?? $ls_code)) . '</a>';
}
echo '<div class="lang-switcher" style="text-align: center; margin-top: 20px; font-family: sans-serif; font-size: 0.9rem;">'
    . implode('<span style="color: #ccc;">|</span>', $ls_links) . '</div>';
/* 
echo '<div class="lang-switcher" style="text-align: center; margin-top: 20px; font-family: sans-serif; font-size: 0.9rem;">
    <a href="?l=da"><img src="dk.svg" alt="Dansk"></a>
    <a href="?l=en"><img src="gb.svg" alt="English"></a>
</div>';  */

htm_Card_end(); 
echo '</div>'; 
?>

<script>
document.addEventListener("DOMContentLoaded", function() {
    var pwdField = document.getElementById('password');
    if (pwdField) {
        var wrapper = document.createElement('div');
        wrapper.style.position = 'relative';
        wrapper.style.display = 'block';
        wrapper.style.width = '100%';
        
        pwdField.parentNode.insertBefore(wrapper, pwdField);
        wrapper.appendChild(pwdField);
        
        var eyeIcon = document.createElement('i');
        eyeIcon.className = 'fas fa-eye';
        eyeIcon.style.position = 'absolute';
        eyeIcon.style.right = '10px';
        eyeIcon.style.top = '50%';
        eyeIcon.style.transform = 'translateY(-50%)';
        eyeIcon.style.cursor = 'pointer';
        eyeIcon.style.color = '#7f8c8d';
        eyeIcon.style.zIndex = '100';
        eyeIcon.style.fontSize = '1rem';
        eyeIcon.title = 'Vis/Skjul adgangskode';
        
        wrapper.appendChild(eyeIcon);
        
        eyeIcon.addEventListener('click', function(e) {
            e.preventDefault();
            if (pwdField.type === 'password') {
                pwdField.type = 'text';
                eyeIcon.className = 'fas fa-eye-slash';
            } else {
                pwdField.type = 'password';
                eyeIcon.className = 'fas fa-eye';
            }
        });
    }
});
</script>

<?php
htm_Footer(); 
?>
