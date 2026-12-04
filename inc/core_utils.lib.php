<?php # /inc/core_utils.lib.php v:1.3.1 d:2026-11-24 i:evs
/* ==========================================================================
   KERNE-UTILITY-FUNKTIONER (IKKE HTML-BYGGENDE)

   Udskilt fra php2htm.lib.php, som nu udelukkende indeholder HTML-byggende
   htm_*-rutiner. Denne fil rummer lang() og andre hjælpefunktioner, der
   returnerer rene strenge/data - ikke markup.

   Inkluderes automatisk af php2htm.lib.php, som stadig er masterfilen.
   Intet andet sted i projektet skal require'e denne fil direkte.
   ========================================================================== */

# -------------------------------------------------------------------------
# SPROGFUNKTION (Sikret mod dobbeltindlæsning, men dynamisk ved sprogskift)
# -------------------------------------------------------------------------
// UTF-8-KONTROL: tekst der ikke er gyldig UTF-8 (typisk Windows-1252 - fra et ældre program, en integration eller
// curl på Windows) blev gemt som den var, og "ø" blev vist som et ødelagt tegn overalt. Den konverteres nu fra
// Windows-1252, før den bruges. Gyldig UTF-8 røres ikke. Arrays behandles rekursivt (også nøglerne).
if (!function_exists('tc_utf8')) {
    function tc_utf8($v) {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) $out[is_string($k) ? tc_utf8($k) : $k] = tc_utf8($x);
            return $out;
        }
        if (!is_string($v) || $v === '' || mb_check_encoding($v, 'UTF-8')) return $v;
        return mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }
}

// --- Sprogtabellen (json-data/languages.json) ---
// Filen er 1,3 MB med alle 13 sprog, og at afkode den tager ~8 ms - før skete det 2-3 gange pr. side (lang(), menuen,
// sprogvalget), selvom en side kun bruger ét sprog. Nu deles den i små filer i inc/data/cache/ (ét sprog pr. fil +
// sproglisten uden tekster) i PHP's serialize-format (~1 ms, også uden opcache - en PHP-fil var lige så langsom som
// JSON uden opcache). De bygges igen, når languages.json ændres (tid+størrelse).
if (!function_exists('tc_lang_data')) {
    function tc_lang_file(): string { return dirname(__DIR__) . '/json-data/languages.json'; }

    // Hele filen afkodet - kun til det sjældne behov for alle sprogs tekster (højst én afkodning pr. forespørgsel)
    function tc_lang_data(): array {
        static $d = null;
        return $d ??= (json_decode((string)@file_get_contents(tc_lang_file()), true) ?: []);
    }

    // $part = 'meta' (sprogene uden tekster, + 'n' = antal oversatte tekster) eller en sprogkode (dens tekster)
    function tc_lang_cache(string $part): array {
        static $mem = [];
        if (isset($mem[$part])) return $mem[$part];
        if ($part !== 'meta' && !preg_match('/^[a-z]{2,3}$/', $part)) return [];
        $src = tc_lang_file();
        $sig = @filemtime($src) . '-' . @filesize($src);
        $dir = __DIR__ . '/data/cache';
        $raw = @file_get_contents("$dir/lang_$part.ser");
        $c = $raw !== false ? @unserialize($raw, ['allowed_classes' => false]) : null;
        if (is_array($c) && ($c['sig'] ?? '') === $sig && is_array($c['data'] ?? null)) return $mem[$part] = $c['data'];
        // Bygges igen: alle dele på én gang (skrevet til en midlertidig fil og omdøbt, så en samtidig side aldrig ser en halv fil)
        $parts = ['meta' => []];
        foreach ((array)(tc_lang_data()['language'] ?? []) as $l) {
            $code = (string)($l['code'] ?? '');
            if (!preg_match('/^[a-z]{2,3}$/', $code)) continue;
            $tr = (array)($l['translation'] ?? []);
            unset($l['translation']);
            $l['n'] = count(array_filter($tr, fn($v) => is_string($v) && $v !== ''));
            $parts['meta'][] = $l;
            $parts[$code] = $tr;
        }
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            foreach ($parts as $p => $data) {
                $file = "$dir/lang_$p.ser";  $tmp = "$file." . getmypid() . '.tmp';
                if (@file_put_contents($tmp, serialize(['sig' => $sig, 'data' => $data])) === false || !@rename($tmp, $file)) @unlink($tmp);
            }
        }
        foreach ($parts as $p => $data) $mem[$p] = $data;
        return $mem[$part] ?? [];
    }
    function tc_lang_meta(): array { return tc_lang_cache('meta'); }
    function tc_lang_codes(): array { return array_column(tc_lang_meta(), 'code'); }
    // En teksts oversættelse på alle sprog (fx til at genkende en note skrevet på brugerens sprog dengang)
    function tc_lang_all(string $key): array {
        $out = [];
        foreach (tc_lang_codes() as $code) { $v = tc_lang_cache($code)[$key] ?? ''; if (is_string($v) && $v !== '') $out[] = $v; }
        return $out;
    }
}

// Sproget uden et valg i sessionen: landepakkens sprog, når brugerfladen har det - ellers engelsk (Danmark og Grønland:
// dansk). Før var det altid dansk: login-siden og alt uden en session (webhooks, webbutikkens ordrer) var dansk i fx Tyskland.
if (!function_exists('tc_default_lang')) {
    function tc_default_lang(): string {
        static $memo = null;
        if ($memo !== null) return $memo;
        if (!function_exists('tc_country_pack') || !function_exists('setting')) return 'da';      // (regnskabet ikke indlæst endnu - huskes ikke)
        $memo = 'da';
        $want = (string)tc_country_pack('language', 'da');
        if ($want === 'da' || !preg_match('/^[a-z]{2}$/', $want)) return $memo;
        // Kun et sprog der er (næsten) fuldt oversat - ellers blev brugerfladen en blanding af fx 10 % tysk og 90 %
        // engelsk. Så er engelsk (altid komplet - nøglerne er engelske) bedre; i Grønland er dansk administrationssproget.
        $cnt = array_column(tc_lang_meta(), 'n', 'code');
        if (($cnt[$want] ?? 0) >= 0.8 * max(1, $cnt['da'] ?? 1)) $memo = $want;
        elseif ($want !== 'kl') $memo = 'en';
        return $memo;
    }
}
if (!function_exists('lang')) {
    function lang($key, $echo=false) {
        $current_lang = isset($_SESSION['lang']) ? $_SESSION['lang'] : tc_default_lang();
        static $tr = null;
        static $loaded_lang = null; // Holder øje med, hvilket sprog der ligger i cachen
        // Hvis vi ikke har indlæst noget endnu, ELLER hvis sproget har ændret sig undervejs:
        if ($tr === null || $loaded_lang !== $current_lang) {
            $loaded_lang = $current_lang;
            $tr = tc_lang_cache((string)$current_lang);      // (kun dette sprogs tekster - se tc_lang_cache())
        }
        if ($tr === null || !isset($tr[$key]) || $tr[$key] === "") {
            return ltrim($key, '@');
        }
        if ($echo) echo $tr[$key]; else return $tr[$key];
    }
}

// Oversat månedsnavn (1-12) - date('F') giver altid engelsk. $short = de første 3 bogstaver af det oversatte navn.
if (!function_exists('tc_month_name')) {
    function tc_month_name(int $m, bool $short = false): string {
        $names = ['January','February','March','April','May','June','July','August','September','October','November','December'];
        $full  = lang('@' . $names[max(1, min(12, $m)) - 1]);
        return $short ? mb_substr($full, 0, 3) : $full;
    }
}

# -------------------------------------------------------------------------
# TEKST- OG STI-HJÆLPEFUNKTIONER (returnerer rene strenge, ikke HTML)
# -------------------------------------------------------------------------

function clean_address_text($text) { // Renser adresse-tekst for linjeskift og overflødigt whitespace
    if (empty($text)) return '';
    $text = preg_replace('/\R+/', ' ', $text);       // Fjerner alle linjeskift (\r, \n) og erstatter med et mellemrum
    return trim(preg_replace('/\s+/', ' ', $text));  // Fjerner dobbelte mellemrum der kan opstå efter udskiftning
}

function get_tc_doc($filename, $type = 'DOC') {
    if (empty($filename)) return false;
    $base_dir = 'uploads/'; $clean_name = basename($filename); $path = $base_dir . $clean_name;
    if (file_exists(__DIR__ . '/../' . $path) || file_exists($path)) { return $path; }
    return false;
}

// OMDØBT fra htm_DocPath(): returnerer kun en filsti (string), ikke HTML -
// hørte derfor reelt aldrig hjemme i den htm_*-navngivne gruppe af
// markup-byggende funktioner. Kaldes internt fra htm_GetDocIcon() i
// php2htm.lib.php.
function resolve_doc_path($filename) {
    if (!$filename) return false;
    $clean_name = basename($filename); $paths = array('uploads/', 'expenses/', 'bilag/');
    foreach ($paths as $p) { if (file_exists($p . $clean_name)) { return $p . $clean_name; } }
    return false;
}
