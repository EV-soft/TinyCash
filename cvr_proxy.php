<?php # /cvr_proxy.php v:1.3.2 d:2026-11-24 i:evs
# CVR-opslag via cvrapi.dk (gratis, ingen nøgle, kræver et identificerende User-Agent). Tynd wrapper om
# inc/cvr_lookup.inc.php, som cacher opslag i storage/cvr_cache/ og stopper ved 40 af de 50 daglige opslag med en
# fil-låst tæller - delt med company_cvr_sync_action.php, så kvoten tælles ét sted.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';

header('Content-Type: application/json; charset=utf-8');

$cvr = preg_replace('/\D/', '', $_GET['cvr'] ?? '');
echo json_encode(tc_registry_lookup($conn, $cvr), JSON_UNESCAPED_UNICODE);      // landets firmaregister (inc/country.inc.php)
ob_end_flush();
?>
