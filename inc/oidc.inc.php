<?php # /inc/oidc.inc.php v:1.3.3 d:2026-12-02 i:evs
# Login med MitID som tilvalg - via en MitID-broker (Criipto/Idura, Signicat, NemLog-in ...) over OpenID Connect.
# Authorization code + PKCE, state og nonce; id_token'ets signatur kontrolleres mod brokerens nøgler (JWKS, RS256),
# og udsteder, modtager, udløb og nonce tjekkes. Brugeren knyttes til MitID's faste id (sub) - CPR bruges ikke.
# Opsætning: sektionen [mitid] i inc/data/env.ini: ISSUER, CLIENT_ID, CLIENT_SECRET (+ evt. ACR_VALUES, REDIRECT_URI).

// Opsætningen - tom = MitID-login er ikke slået til
function oidc_cfg(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $c = [];
    // (testpakken: en lokal efterligning af en broker - kun fra kommandolinjen og PHP's testserver, som TINYCASH_TEST_DB)
    $t = in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? (string)getenv('TINYCASH_TEST_OIDC') : '';
    if ($t !== '') $c = (array)json_decode($t, true);
    else {
        // (samme env.ini som forbindelsen - også en ikke-flyttet inc/env.ini)
        $ini = function_exists('tc_env_config') ? tc_env_config() : (@parse_ini_file(__DIR__ . '/data/env.ini', true) ?: []);
        $c = (array)($ini['mitid'] ?? []);
    }
    $cfg = [];
    foreach (['ISSUER', 'CLIENT_ID', 'CLIENT_SECRET', 'ACR_VALUES', 'REDIRECT_URI'] as $k) $cfg[$k] = trim((string)($c[$k] ?? ''));
    $cfg['ISSUER'] = rtrim($cfg['ISSUER'], '/');
    if ($cfg['ACR_VALUES'] === '') $cfg['ACR_VALUES'] = 'urn:grn:authn:dk:mitid:substantial';
    return $cfg;
}
function oidc_enabled(): bool {
    $c = oidc_cfg();
    return $c['ISSUER'] !== '' && $c['CLIENT_ID'] !== '' && $c['CLIENT_SECRET'] !== '' && function_exists('curl_init') && function_exists('openssl_verify');
}
// Tilbageadressen, som skal være registreret præcis sådan hos brokeren
function oidc_redirect_uri(): string {
    $c = oidc_cfg();
    if ($c['REDIRECT_URI'] !== '') return $c['REDIRECT_URI'];
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return ($https ? 'https' : 'http') . '://' . $host . tc_base_path() . 'mitid_callback.php';
}

function oidc_http(string $url, ?array $post = null, array $headers = []): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers)]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $err = curl_error($c);
    curl_close($c);
    if ($body === false) throw new Exception(lang('@MitID: the broker could not be reached.') . ' ' . $err);
    $j = json_decode((string)$body, true);
    if (!is_array($j)) throw new Exception(sprintf(lang('@MitID: unexpected answer from the broker (HTTP %d).'), $code));
    return [$code, $j];
}
// Brokerens adresser (.well-known) og nøgler - gemt en time i installationens egen cache-mappe. Ikke i den fælles
// temp-mappe: på et webhotel kan en anden konto lægge en fil med det forudsigelige navn dér og få sine nøgler godtaget.
function oidc_cached(string $what, string $url, bool $refresh = false): array {
    $dir = __DIR__ . '/data/cache';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $f = $dir . '/oidc_' . md5($what . '|' . $url) . '.json';
    if (!$refresh && is_file($f) && time() - (int)@filemtime($f) < 3600) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j)) return $j;
    }
    [$code, $j] = oidc_http($url);
    if ($code !== 200) throw new Exception(sprintf(lang('@MitID: unexpected answer from the broker (HTTP %d).'), $code));
    @file_put_contents($f, json_encode($j), LOCK_EX);
    return $j;
}
function oidc_discovery(): array {
    return oidc_cached('disc', oidc_cfg()['ISSUER'] . '/.well-known/openid-configuration');
}

function oidc_b64url_enc(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function oidc_b64url_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

// Start: $purpose 'login' eller 'link' (knyt MitID til den indloggede bruger). Returnerer adressen hos brokeren.
function oidc_start(string $purpose, array $extra = []): string {
    $c = oidc_cfg();
    $d = oidc_discovery();
    $verifier = oidc_b64url_enc(random_bytes(32));
    $state = bin2hex(random_bytes(16));
    $nonce = bin2hex(random_bytes(16));
    $_SESSION['oidc'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'purpose' => $purpose, 't' => time()] + $extra;
    return $d['authorization_endpoint'] . (str_contains((string)$d['authorization_endpoint'], '?') ? '&' : '?') . http_build_query([
        'response_type' => 'code', 'client_id' => $c['CLIENT_ID'], 'redirect_uri' => oidc_redirect_uri(), 'scope' => 'openid',
        'state' => $state, 'nonce' => $nonce, 'code_challenge' => oidc_b64url_enc(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256', 'acr_values' => $c['ACR_VALUES'],
    ]);
}

// Tilbagekaldet: kontrollerer state, henter tokens og validerer id_token. Returnerer [purpose, claims, pending].
function oidc_finish(array $get): array {
    $pending = $_SESSION['oidc'] ?? null;
    unset($_SESSION['oidc']);      // (et tilbagekald kan kun bruges én gang)
    if (!empty($get['error'])) throw new Exception(lang('@MitID login was cancelled or failed.') . ' (' . htmlspecialchars(substr((string)$get['error'], 0, 60)) . ')');
    if (!is_array($pending) || !hash_equals((string)$pending['state'], (string)($get['state'] ?? '')) || time() - (int)$pending['t'] > 600) {
        throw new Exception(lang('@MitID: the login session has expired - please try again.'));
    }
    $code = (string)($get['code'] ?? '');
    if ($code === '') throw new Exception(lang('@MitID login was cancelled or failed.'));
    $c = oidc_cfg();
    $d = oidc_discovery();
    // Klienten godkendes på ÉN måde (RFC 6749 2.3): Basic, medmindre brokeren kun tilbyder client_secret_post
    $post = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => oidc_redirect_uri(), 'code_verifier' => $pending['verifier']];
    $methods = (array)($d['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic']);
    $hdr = [];
    if (in_array('client_secret_basic', $methods, true) || !in_array('client_secret_post', $methods, true)) {
        $hdr[] = 'Authorization: Basic ' . base64_encode(rawurlencode($c['CLIENT_ID']) . ':' . rawurlencode($c['CLIENT_SECRET']));
    } else {
        $post += ['client_id' => $c['CLIENT_ID'], 'client_secret' => $c['CLIENT_SECRET']];
    }
    [$http, $tok] = oidc_http((string)$d['token_endpoint'], $post, $hdr);
    if ($http !== 200 || empty($tok['id_token'])) throw new Exception(sprintf(lang('@MitID: the broker did not accept the login (HTTP %d).'), $http));
    $claims = oidc_verify_id_token((string)$tok['id_token'], (string)$pending['nonce'], (string)($d['issuer'] ?? $c['ISSUER']), $c['CLIENT_ID'], (string)$d['jwks_uri']);
    // Sikringsniveauet bedes om i browseren (acr_values) - dér kan det ændres til "low". Svaret skal derfor selv vise
    // mindst det niveau, installationen kræver (low < substantial < high); ellers kunne et stjålet MitID-kodeord alene række.
    $rank = fn(string $a) => ['low' => 1, 'substantial' => 2, 'high' => 3][strtolower((string)substr(strrchr(':' . $a, ':'), 1))] ?? 0;
    $need = $rank((string)strtok($c['ACR_VALUES'], ' '));
    if ($need > 0 && $rank((string)($claims['acr'] ?? '')) < $need) throw new Exception(lang('@MitID: the login was not made at the required assurance level.'));
    return [(string)$pending['purpose'], $claims, $pending];
}

function oidc_verify_id_token(string $jwt, string $nonce, string $issuer, string $client_id, string $jwks_uri): array {
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) throw new Exception(lang('@MitID: the identity token is invalid.'));
    $hdr = json_decode(oidc_b64url_dec($parts[0]), true);
    $cl  = json_decode(oidc_b64url_dec($parts[1]), true);
    if (!is_array($hdr) || !is_array($cl) || ($hdr['alg'] ?? '') !== 'RS256') throw new Exception(lang('@MitID: the identity token is invalid.'));
    $pem = oidc_key_pem($jwks_uri, (string)($hdr['kid'] ?? ''));
    if (openssl_verify($parts[0] . '.' . $parts[1], oidc_b64url_dec($parts[2]), $pem, OPENSSL_ALGO_SHA256) !== 1) {
        throw new Exception(lang('@MitID: the signature of the identity token is not valid.'));
    }
    $aud = (array)($cl['aud'] ?? []);
    $now = time();
    if (rtrim((string)($cl['iss'] ?? ''), '/') !== rtrim($issuer, '/') || !in_array($client_id, $aud, true)
        || (int)($cl['exp'] ?? 0) < $now - 60 || (int)($cl['iat'] ?? 0) > $now + 120 || !hash_equals($nonce, (string)($cl['nonce'] ?? ''))
        || (string)($cl['sub'] ?? '') === '') {
        throw new Exception(lang('@MitID: the identity token is invalid.'));
    }
    return $cl;
}
// Nøglen med det kid fra JWKS (hentes igen én gang, hvis brokeren har skiftet nøgle) - som PEM
function oidc_key_pem(string $jwks_uri, string $kid): string {
    foreach ([false, true] as $refresh) {
        foreach ((array)(oidc_cached('jwks', $jwks_uri, $refresh)['keys'] ?? []) as $k) {
            if (($k['kty'] ?? '') === 'RSA' && ($kid === '' || ($k['kid'] ?? '') === $kid) && !empty($k['n']) && !empty($k['e'])) return oidc_rsa_pem($k['n'], $k['e']);
        }
    }
    throw new Exception(lang('@MitID: the identity token is invalid.'));
}
// RSA-nøgle (modulus n, eksponent e i base64url) -> PEM (SubjectPublicKeyInfo)
function oidc_rsa_pem(string $n, string $e): string {
    $int = function (string $b) { if (ord($b[0]) > 0x7f) $b = "\0" . $b; return "\x02" . oidc_der_len(strlen($b)) . $b; };
    $rsa = $int(oidc_b64url_dec($n)) . $int(oidc_b64url_dec($e));
    $rsa = "\x30" . oidc_der_len(strlen($rsa)) . $rsa;
    $bit = "\x03" . oidc_der_len(strlen($rsa) + 1) . "\0" . $rsa;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $spki = "\x30" . oidc_der_len(strlen($alg . $bit)) . $alg . $bit;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function oidc_der_len(int $l): string {
    if ($l < 0x80) return chr($l);
    $s = ltrim(pack('N', $l), "\0");
    return chr(0x80 | strlen($s)) . $s;
}

// --- Koblingen bruger <-> MitID (users.mitid_sub) ---
function mitid_ensure_schema($conn, bool $is_sqlite): array {
    if (db_has_column($conn, 'users', 'mitid_sub')) return ['[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'mitid_sub', 'users')];
    $ok = DB::query($conn, "ALTER TABLE users ADD COLUMN mitid_sub " . ($is_sqlite ? 'TEXT' : 'VARCHAR(255) NULL'));
    return [$ok ? '[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'mitid_sub', 'users') : '[' . lang('@ERROR') . '] ' . DB::error($conn)];
}
function mitid_ready($conn): bool {
    return oidc_enabled() && db_has_column($conn, 'users', 'mitid_sub');
}
