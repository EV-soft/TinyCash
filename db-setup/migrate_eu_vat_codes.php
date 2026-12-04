<?php # /db-setup/migrate_eu_vat_codes.php v:1.0.1 d:2026-11-20 i:evs
// Momskoder til EU-handel og eksport fra landepakken (Danmark: EUV, EUY, EXP, IEUV, IEUY, IUV, IUY) - grundlaget for
// momsangivelsens rubrik A/B/C og "moms af køb i udlandet" (omvendt betalingspligt). Kobler standardkontoplanens
// udlandskonti (1050-1200, 1630-1740) til koderne, når nummer og navn er standardkontoplanens. Eksisterende momskoder
// og konti med en EU-/eksportkode røres ikke. Se tc_apply_pack_vat_setup() i inc/country.inc.php.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

if (!db_has_column($conn, 'vat_codes', 'vat_type')) {
    echo ('[' . lang('@ERROR') . '] ' . lang('@vat_codes.vat_type is missing - run db-setup/migrate_vat_code_types.php first.') . "\n");
    exit;
}
$log = tc_apply_pack_vat_setup($conn);
foreach ($log as $l) echo "[OK] $l\n";
if (!$log) echo ('[' . lang('@SKIPPED') . '] ' . lang('@All VAT codes already exist.') . "\n");
echo ("\n" . lang('@Done. See the VAT codes on vat_codes.php - a reverse-charge account must point to the account for "VAT on purchases of goods/services abroad" (standard chart of accounts: 7700/7720).') . "\n");
