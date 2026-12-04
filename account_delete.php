<?php # /account_delete.php v:1.3.4 d:2026-11-30 i:evs
# Sletter en konto fra kontoplanen, kun hvis den ikke har posteringer, ikke bruges af produkter, ikke er en af
# Firmaindstillingernes posteringskonti og ikke er aktiv- eller afskrivningskonto på et anlæg - en afskrivningskonto
# har ingen posteringer før første afskrivning, og ledger har ingen fremmednøgle, der ville fange det. Logges.
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id > 0 && !tc_account_ok($conn, $id)) redirect('chart_of_accounts.php', '@Not found - it may already have been deleted.', 'error');
if ($id > 0) {
    // 1. SIKKERHEDSTJEK: Er kontoen i brug i din ledger (bogføring)?
    $check_ledger = DB::query($conn, "SELECT led_id FROM ledger WHERE acc_id = $id LIMIT 1");

    // 2. SIKKERHEDSTJEK: Er kontoen i brug på produkter?
    $check_products = DB::query($conn, "SELECT prod_id FROM products WHERE acc_id = $id LIMIT 1");

    // 3. Særlige posteringskonti (Firmaindstillinger) må ikke slettes, heller ikke uden posteringer - al automatisk
    // bogføring peger på dem. Standardværdierne er de samme som posteringskoden bruger, når indstillingen aldrig er gemt.
    $company_settings = get_settings($conn);
    $special_accounts = array_filter([
        (int)($company_settings['conf_acc_bank']         ?? 5000),
        (int)($company_settings['conf_acc_debitor']      ?? 8100),
        (int)($company_settings['conf_acc_creditor']     ?? 4000),
        (int)($company_settings['conf_acc_sales']        ?? 1000),
        (int)($company_settings['conf_acc_vat']          ?? 6900),
        (int)($company_settings['conf_acc_purchase_vat'] ?? 6910),
        // NYT: se db-setup/migrate_currency_gainloss.php - samme "glemt ved næste tilføjelse"-risiko som
        // conf_acc_creditor blev fundet at have i Tilføjet fra dag ét denne gang i stedet for at vente på et fund.
        (int)($company_settings['conf_acc_fx']           ?? 7200),
        (int)($company_settings['conf_acc_bad_debt']     ?? 7100),      // (tab på debitorer, invoice_writeoff.php)
        // Standardkonti, der bruges selv om de aldrig er gemt i indstillingerne - slettet faldt rykkergebyret, lageret
        // og lagerreguleringen stille bort (rf_ready(), inc/stock.inc.php)
        (int)($company_settings['conf_acc_reminder_fee'] ?? 1090),
        (int)($company_settings['conf_acc_inventory']    ?? 8150),
        (int)($company_settings['conf_acc_stock_adjust'] ?? 2100),
    ]);
    $is_special_account = in_array($id, $special_accounts, true);
    // acc_protected_ids() kender også de konti, andre indstillinger og webbutikker bogfører på.
    require_once 'inc/accounts.inc.php';
    $protected_why = acc_protected_ids($conn)[$id] ?? '';
    if ($protected_why !== '') $is_special_account = true;

    // Tjek (4): er kontoen valgt som aktiv- eller afskrivningskonto på et
    // (ikke-annulleret) anlægsaktiv? Tabellen findes kun efter db-setup/
    // migrate_fixed_assets.php er kørt - runtime-tjekket herunder holder
    // dette tjek ufarligt på en installation der endnu ikke har kørt den.
    $used_by_asset = false;
    $fa_table_exists = db_has_table($conn, 'fixed_assets');
    if ($fa_table_exists) {
        $check_assets = DB::query($conn,
            "SELECT asset_id FROM fixed_assets WHERE status != 'cancelled' AND (asset_account_id = $id OR depreciation_account_id = $id) LIMIT 1");
        $used_by_asset = $check_assets && DB::num_rows($check_assets) > 0;
    }

    // Også konti som momskoder, bankregler, faste udgifter, bankforbindelser, budgetter og kladder peger på - ellers
    // fejler bogføringen bagefter.
    if (!$used_by_asset) {
        foreach ([['vat_codes', 'vat_account'], ['bank_match_rules', 'acc_id'], ['recurring_expenses', 'account_id'], ['bank_connections', 'acc_id'],
                  ['account_budgets', 'acc_id'], ['expenses', 'account_id'], ['expense_lines', 'account_id'],
                  ['products', 'acc_id'], ['invoice_lines', 'acc_id'],
                  ['bank_statement_temp', 'is_processed = 0 AND acc_id']] as [$rt, $rc]) {      // (uafstemte banklinjer importeret til kontoen - afstemningen fejlede bagefter)
            $rr = @DB::query($conn, "SELECT 1 FROM $rt WHERE $rc = $id LIMIT 1");
            if ($rr && DB::fetch_assoc($rr)) { $used_by_asset = true;  $used_by_other = $rt;  break; }
        }
    }
    if ($used_by_asset) {
        htm_Header('@Error');
        echo "<div style='max-width:600px; margin:50px auto;'>";
        htm_Alert(!empty($used_by_other) ? sprintf(lang('@Cannot delete account: it is still used (%s).'), htmlspecialchars($used_by_other)) : lang('@Cannot delete account: it is assigned as the asset or depreciation account on a fixed asset.'), 'error');
        htm_Button('fa-arrow-left', '@Back', 'secondary', 'chart_of_accounts.php', '', 'data-hint="'.lang('@Return to the chart of accounts').'"');
        echo "</div>";
        htm_Footer();
        exit;
    }

    if ($is_special_account) {
        htm_Header('@Error');
        echo "<div style='max-width:600px; margin:50px auto;'>";
        htm_Alert(lang('@Cannot delete account: it is configured as a special posting account in Company Settings.') . ($protected_why !== '' ? ' (' . htmlspecialchars($protected_why) . ')' : ''), 'error');
        htm_Button('fa-arrow-left', '@Back', 'secondary', 'chart_of_accounts.php', '', 'data-hint="'.lang('@Return to the chart of accounts').'"');
        echo "</div>";
        htm_Footer();
        exit;
    }

    if (DB::num_rows($check_ledger) > 0) {
        // Stop! Der er posteringer på kontoen
        htm_Header('@Error');
        echo "<div style='max-width:600px; margin:50px auto;'>";
        htm_Alert('@Cannot delete account: It has existing transactions in the ledger.', 'error');
        htm_Button('fa-arrow-left', '@Back', 'secondary', 'chart_of_accounts.php', '', 'data-hint="'.lang('@Return to the chart of accounts').'"');
        echo "</div>";
        htm_Footer();
        exit;
    } 
    elseif (DB::num_rows($check_products) > 0) {
        // Stop! Der er produkter tilknyttet
        htm_Header('@Error');
        echo "<div style='max-width:600px; margin:50px auto;'>";
        htm_Alert('@Cannot delete account: It is assigned to one or more products.', 'error');
        htm_Button('fa-arrow-left', '@Back', 'secondary', 'chart_of_accounts.php', '', 'data-hint="'.lang('@Return to the chart of accounts').'"');
        echo "</div>";
        htm_Footer();
        exit;
    }
    else {
        // Hent kontoens data FØR sletning, så revisionssporet kan vise hvad
        // der reelt blev slettet, ikke bare at "noget med id $id" er væk.
        $old_res = DB::query($conn, "SELECT acc_id, acc_name, acc_type FROM accounts WHERE acc_id = $id");
        $old_row = $old_res ? DB::fetch_assoc($old_res) : null;
        // (en konto der ikke fandtes - dobbeltklik, en anden fane - blev meldt "slettet", uden spor i revisionssporet)
        if (!$old_row) redirect('chart_of_accounts.php', '@Account not found', 'error');

        // OK - Ingen afhængigheder fundet, vi kan slette den
        $sql = "DELETE FROM accounts WHERE acc_id = $id";
        if (DB::query($conn, $sql)) {
            log_action($conn, 'DELETE_ACCOUNT', 'accounts', $id, $old_row, null);
            redirect('chart_of_accounts.php', '@Account deleted.');
        } else {
            // Samme fejlside med skal som de andre fejlveje i filen.
            htm_Header('@Error');
            echo "<div style='max-width:600px; margin:50px auto;'>";
            htm_Alert(lang('@Error deleting account:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
            htm_Button('fa-arrow-left', '@Back', 'secondary', 'chart_of_accounts.php', '', 'data-hint="'.lang('@Return to the chart of accounts').'"');
            echo "</div>";
            htm_Footer();
            exit;
        }
    }
} else {
    redirect("chart_of_accounts.php");
}
?>
