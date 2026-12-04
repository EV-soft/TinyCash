<?php # /inc/mail_config.inc.php v:1.3.2 d:2026-12-02 i:evs
// SMTP-afsender. Nøglerne ligger i inc/data/env.ini under sektionen
// [mail_config] (single source of connection settings, jf. Kodestandard).
// Værdierne herunder er kun fallback, hvis env.ini eller sektionen mangler -
// så al udgående post (fakturaer via mail_handler.lib.php OG den automatiske
// backup) trækker fra samme ét sted i stedet for hardkodede hemmeligheder i
// denne fil. Gammel sti (inc/env.ini) bevaret som bagudkompatibel fallback.
// (samme env.ini som forbindelsen, tc_env_config() - også én i projektroden)
$__mc_ini = function_exists('tc_env_config') ? tc_env_config() : (@parse_ini_file(__DIR__ . '/data/env.ini', true) ?: @parse_ini_file(__DIR__ . '/env.ini', true));
$__mc = (is_array($__mc_ini) && isset($__mc_ini['mail_config'])) ? $__mc_ini['mail_config'] : [];

// Uden [mail_config] er mail IKKE sat op (tomme værdier) - før var udviklerens egen server og adresse standard, så en
// installation uden opsætning forsøgte at sende kundernes fakturaer og backups via den, med svar til den adresse.
define('MAIL_HOST',      trim((string)($__mc['MAIL_HOST'] ?? '')));
define('MAIL_USER',      trim((string)($__mc['MAIL_USER'] ?? '')));
define('MAIL_PASS',      (string)($__mc['MAIL_PASS'] ?? ''));
define('MAIL_PORT',      (int)($__mc['MAIL_PORT'] ?? 587));
define('MAIL_FROM',      trim((string)($__mc['MAIL_FROM'] ?? '')) ?: MAIL_USER);
define('MAIL_FROM_NAME', trim((string)($__mc['MAIL_FROM_NAME'] ?? '')));      // (tom: firmanavnet - se sendTinyMail())
define('MAIL_REPLY_TO',  trim((string)($__mc['MAIL_REPLY_TO'] ?? '')) ?: MAIL_FROM);

unset($__mc_ini, $__mc);
