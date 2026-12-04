<?php # /inc/account.lib.php v:1.3.2 d:2026-11-28 i:evs
# Registret over regnskaber (inc/data/accounts.json) - hvert regnskab er en separat database. Ren fil-I/O, så den
# kan bruges fra login.php før nogen database forbindes. Mangler filen, er det en installation med ét regnskab (filen
# oprettes aldrig her). Ingen legitimation: MySQL-poster har kun db_name; resten kommer fra env.ini.

// (testpakken - TINYCASH_TEST_DB, kun cli/cli-server: et eget register i temp-mappen; ellers registrerede account_manage.php
// testkørslens MySQL-database som et regnskab i det rigtige inc/data/accounts.json)
define('ACCOUNTS_REGISTRY_FILE', in_array(PHP_SAPI, ['cli', 'cli-server'], true) && (string)getenv('TINYCASH_TEST_DB') !== ''
    ? sys_get_temp_dir() . '/tinycash_test_accounts.json' : __DIR__ . '/data/accounts.json');
define('ACCOUNTS_SQLITE_DIR', __DIR__ . '/data/accounts');

// --- Interne hjælpefunktioner (fil-læsning/-skrivning) ------------------

// Læser hele registreringen. Returnerer altid et array (tomt hvis filen
// mangler eller er ugyldig JSON) - aldrig false/null - så kaldere ikke
// behøver egne isset/is_array-tjek før de looper over resultatet.
// Registret læses én gang pr. forespørgsel (det slås op flere gange pr. sidevisning - forbindelse, notesblok, logo,
// lagermapper - og én gang pr. fil i backup-listen); en ændring gennem _account_update_all() rydder cachen.
function _account_read_all(bool $refresh = false): array {
    static $cache = null;
    if ($refresh) { $cache = null;  return []; }
    if ($cache !== null) return $cache;
    $cache = [];
    if (!file_exists(ACCOUNTS_REGISTRY_FILE)) return $cache;
    $raw = @file_get_contents(ACCOUNTS_REGISTRY_FILE);
    if ($raw === false || trim($raw) === '') return $cache;
    $data = json_decode($raw, true);
    return $cache = (is_array($data) ? $data : []);
}

// Læs, ændr og skriv under én flock - ellers kan to samtidige ændringer af registret overskrive hinanden.
function _account_update_all(callable $mutator): bool {
    $dir = dirname(ACCOUNTS_REGISTRY_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $fp = @fopen(ACCOUNTS_REGISTRY_FILE, 'c+');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }

    rewind($fp);
    $raw = stream_get_contents($fp);
    $entries = [];
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) $entries = $decoded;
    }

    $entries = $mutator($entries);

    $json = json_encode(array_values($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ok = false;
    if ($json !== false) {
        rewind($fp);
        ftruncate($fp, 0);
        $ok = (fwrite($fp, $json) !== false);
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    _account_read_all(true);
    return $ok;
}

// --- Offentlig API -------------------------------------------------------

function account_list(bool $include_inactive = false): array {
    $all = _account_read_all();
    if ($include_inactive) return $all;
    return array_values(array_filter($all, fn($e) => !empty($e['active'])));
}

function account_get(string $id): ?array {
    foreach (_account_read_all() as $entry) {
        if (($entry['id'] ?? null) === $id) return $entry;
    }
    return null;
}

// Upsert på 'id'. Kan sende et delvist array ved opdatering af enkelte felter
// (fx account_save(['id' => $id, 'active' => false]) - se account_deactivate())
// - eksisterende felter bevares, kun de medsendte overskrives/tilføjes.
function account_save(array $entry): bool {
    if (empty($entry['id'])) return false;

    return _account_update_all(function (array $all) use ($entry) {
        $found = false;
        foreach ($all as $i => $existing) {
            if (($existing['id'] ?? null) === $entry['id']) {
                $all[$i] = array_merge($existing, $entry);
                $found   = true;
                break;
            }
        }
        if (!$found) {
            $all[] = array_merge([
                'name'       => $entry['id'],
                'engine'     => 'sqlite',
                'is_demo'    => false,
                'active'     => true,
                'created_at' => date('Y-m-d H:i:s'),
            ], $entry);
        }
        return $all;
    });
}

// Blid deaktivering ALTID - sætter kun active:false, rører aldrig selve
// databasen/filen. Ingen hård-sletningsfunktion findes bevidst i denne fil
// (bruger-bekræftet: reel sletning skal aldrig være muligt for noget
// regnskab, hverken demo eller rigtigt).
function account_deactivate(string $id): bool {
    return account_save(['id' => $id, 'active' => false]);
}

// Slug afledt af navnet + kort tilfældig endelse for entydighed. Id'er er
// ikke hemmelige - læsbarhed vægtes over ren tilfældighed.
function account_generate_id(string $name): string {
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
    if ($slug === '') $slug = 'regnskab';
    $suffix = substr(bin2hex(random_bytes(3)), 0, 6);
    return $slug . '-' . $suffix;
}

// Oversætter en accounts.json-post til samme $db_settings-form som
// inc/db_connect.inc.php allerede bruger internt for de to motorer - så
// resultatet kan bruges direkte, uden at ændre selve forbindelseskoden.
// $mysql_config er den delte [mysql_config]-sektion fra env.ini (host/
// bruger/kodeord) - regnskabets egen post indeholder ALDRIG
// legitimationsoplysninger, kun hvilken database den peger på.
function account_resolve_settings(array $entry, array $mysql_config): array {
    if (($entry['engine'] ?? '') === 'mysql') {
        return [
            'DB_TYPE' => 'mysql',
            'DB_HOST' => $mysql_config['DB_HOST'] ?? 'localhost',
            'DB_USER' => $mysql_config['DB_USER'] ?? '',
            'DB_PASS' => $mysql_config['DB_PASS'] ?? '',
            'DB_NAME' => $entry['db_name'] ?? '',
        ];
    }
    // SQLite: db_path er relativ til inc/ (samme konvention som env.inis
    // egen DB_PATH), så db_connect.inc.php's eksisterende sti-opbygning
    // (mkdir + realpath) genbruges helt uændret for nye regnskaber.
    return [
        'DB_TYPE' => 'sqlite',
        'DB_PATH' => $entry['db_path'] ?? ('data/accounts/' . ($entry['id'] ?? 'unknown') . '.sqlite'),
    ];
}
