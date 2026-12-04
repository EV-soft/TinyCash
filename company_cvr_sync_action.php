<?php # /company_cvr_sync_action.php v:1.3.3 d:2026-11-28 i:evs
# Eneste vej til at ændre de låste stamoplysninger (CVR, navn, adresse, postnr., by - BEK 811/2026 bilag 3):
# CVR-nummeret slås op på serveren, og kun registrets svar skrives - company_settings.php ignorerer de fem nøgler.
# Telefon og mail er ikke låste og rettes i den almindelige formular.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/cvr_lookup.inc.php';
require_once 'inc/audit.inc.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    redirect('company_settings.php', lang('@The company register lookup failed:') . ' ' . lang('@Security check failed (CSRF). Please reload the page and try again.'), 'error');
}

$cvr = preg_replace('/\D/', '', $_POST['cvr'] ?? '');
$lookup = tc_registry_lookup($conn, $cvr);      // landets firmaregister (inc/country.inc.php)

if (empty($lookup['success'])) {
    redirect('company_settings.php', lang('@The company register lookup failed:') . ' ' . htmlspecialchars((string)($lookup['error'] ?? lang('@The company register lookup failed. Please fill in the details manually.'))), 'error');
}

$before = get_settings($conn);
$locked_fields = [
    'company_cvr'     => $lookup['cvr'],
    'company_name'    => $lookup['name'],
    'company_address' => $lookup['street'],
    'company_zip'     => $lookup['zipcode'],
    'company_city'    => $lookup['city'],
];

$old = [];
$new = [];
foreach ($locked_fields as $key => $val) {
    $old[$key] = $before[$key] ?? null;
    $new[$key] = $val;

    setting_set($conn, $key, $val);
}

log_action($conn, 'UPDATE_COMPANY_CVR_SYNC', 'settings', 0, $old, $new);

redirect('company_settings.php', ($before['cvr_master_data_lock'] ?? '0') === '1'
    ? '@Company name and address fetched and locked from the official CVR register.'
    : (tc_registry() === 'dk_cvr' ? '@Company name and address fetched from the official CVR register.' : '@Company name and address fetched from the official company register.'));      // (også Norges og Finlands register)
