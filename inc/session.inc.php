<?php # /inc/session.inc.php v:1.3.2 d:2026-11-22 i:evs
# Den ene sessionsstart for hele programmet (auth, login, logout, sprogvalg, notesblok, sidehoved, phpLiteAdmin).
# Cookien gælder kun installationens egen mappe: med stien '/' delte flere installationer på samme domæne
# (fx /tinyC-1.x og /TC) session, og et besøg i den ene loggede brugeren ud af den anden.

if (!function_exists('tc_base_path')) {
    // Installationens URL-sti med afsluttende '/', fx '/tinyC-1.x/' - også fra en side i en undermappe (db-setup/ ...)
    function tc_base_path(): string {
        static $memo = null;      // (samme svar hele forespørgslen - realpath() rammer filsystemet)
        return $memo ??= tc_base_path_calc();
    }
    function tc_base_path_calc(): string {
        $root   = str_replace('\\', '/', (string)realpath(dirname(__DIR__)));
        $file   = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if ($root !== '' && $file !== '' && stripos($file, $root . '/') === 0) {
            $rel = substr($file, strlen($root));      // fx '/db-setup/x.php'
            if ($rel !== '' && str_ends_with($script, $rel)) return substr($script, 0, -strlen($rel)) . '/';
        }
        return '/';
    }

    function tc_session_cookie_opts(int $expires = 0): array {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ($_SERVER['SERVER_PORT'] ?? '') == 443;
        return ['expires' => $expires, 'path' => tc_base_path(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https];
    }

    function tc_session_start(): void {
        if (session_status() !== PHP_SESSION_NONE) return;
        $session_time = 14400;      // 4 timer uden aktivitet
        ini_set('session.gc_maxlifetime', (string)$session_time);
        session_name('TCC_V100_SESSION');
        $o = tc_session_cookie_opts();
        session_set_cookie_params(['lifetime' => $session_time, 'path' => $o['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $o['secure']]);
        session_start();
        // Cookien fornyes ved hver side, så de 4 timer regnes fra seneste aktivitet og ikke fra login
        if (!headers_sent() && isset($_COOKIE[session_name()]) && $_COOKIE[session_name()] === session_id()) {
            setcookie(session_name(), session_id(), tc_session_cookie_opts(time() + $session_time));
        }
    }

    // Logud: cookien slettes på installationens sti - og på '/', hvor en ældre version satte den
    function tc_session_end(): void {
        if (session_status() === PHP_SESSION_NONE) tc_session_start();
        $_SESSION = [];
        if (!headers_sent()) {
            $o = tc_session_cookie_opts(time() - 42000);
            setcookie(session_name(), '', $o);
            if ($o['path'] !== '/') setcookie(session_name(), '', ['path' => '/'] + $o);
        }
        session_destroy();
    }
}
