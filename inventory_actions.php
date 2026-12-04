<?php # /inventory_actions.php v:1.3.4 d:2026-11-30 i:evs
# fund 2+3 fra en produkt-/lagergennemgang - se [[inventory-bugs-review]]
# v1.3.0: (2) tilføjet en rigtig delete_product-handling - der var før slet
# ingen måde at slette et produkt på nogen steder i UI'et, den eneste
# eksisterende logik (invoice_actions.php) er helt ukoblet/ureferet. Kaldes
# via et GET-link (samme mønster som account_delete.php/project_actions.php),
# så den generelle POST-spærre gælder nu kun create/update.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/field_visibility.inc.php';
require_once 'inc/stock.inc.php';

$action = $_GET['action'] ?? '';

if ($action === 'delete_product') {
    $del_id = (int)($_GET['id'] ?? 0);
    if ($del_id > 0) {
        // NYT: denne fil (og product_edit.php, som kun er visningen) kaldte FØR ALDRIG log_action nogen steder -
        // hverken opret, redigér eller slet - i modsætning til customer_edit.php/account_edit.php/vat_codes.php,
        // som alle logger ændringer af stamdata. Henter "før"-billedet FØR selve sletningen, samme mønster som
        // customer_edit.php/supplier_list.php's egne sletnings-logninger.
        $del_old_row = DB::fetch_assoc(DB::query($conn, "SELECT * FROM products WHERE prod_id = $del_id"));
        if (!$del_old_row) redirect('inventory_status.php', '@Not found - it may already have been deleted.', 'error');
        // Bevar samme sikkerhedstjek som den tidligere ukoblede logik i invoice_actions.php havde: bloker sletning
        // hvis produktet er brugt på en fakturalinje, i stedet for at efterlade en løs fremmednøgle.
        // NYT: samme fejlklasse som batch 30 - dette tjek dækkede kun invoice_lines. Et slettet produkt kunne
        // derfor stå tilbage som en løs reference i en gentagen fakturaskabelon eller et tilbud - og da BÅDE
        // quote_actions.php's "Konvertér til faktura" OG recurring_invoices.inc.php's generator kopierer prod_id
        // videre uden selv at tjekke det stadig findes, ville det løse ID stille forplante sig ind i en helt ny
        // faktura-linje.
        $in_use = DB::num_rows(DB::query($conn, "SELECT line_id FROM invoice_lines WHERE prod_id = $del_id LIMIT 1")) > 0;
        if (!$in_use) {
            $in_use = DB::num_rows(DB::query($conn, "SELECT rline_id FROM recurring_invoice_lines WHERE prod_id = $del_id LIMIT 1")) > 0;
        }
        if (!$in_use) {
            $chk = @DB::query($conn, "SELECT line_id FROM quote_lines WHERE prod_id = $del_id LIMIT 1");
            $in_use = ($chk && DB::num_rows($chk) > 0);
        }
        if (!$in_use) {      // (også en linjeskabelon med varen)
            $chk = @DB::query($conn, "SELECT item_id FROM invoice_line_template_items WHERE prod_id = $del_id LIMIT 1");
            $in_use = ($chk && DB::fetch_assoc($chk));
        }
        if ($in_use) {
            redirect('inventory_status.php', '@Cannot delete product: it is used on an invoice, a quote, a recurring invoice or a line template.', 'error');
        }
        // En vare med beholdning eller lagerhistorik må ikke forsvinde: lagerværdien (bogført på varelagerkontoen) og
        // bevægelserne der forklarer den, ville pege på en vare der ikke findes - sæt beholdningen til 0 ved en optælling først
        $has_moves = stock_ready($conn) && DB::fetch_assoc(DB::query($conn, "SELECT move_id FROM stock_movements WHERE prod_id = $del_id LIMIT 1"));
        if (abs((float)($del_old_row['prod_stock'] ?? 0)) >= 0.0005 || $has_moves) {
            redirect('inventory_status.php', '@Cannot delete product: it has stock or stock movements. A product with a history is kept for the documentation.', 'error');
        }
        // (beskeden "slettet" kom før også, når DELETE fejlede eller intet id var sendt)
        $del_res = DB::query($conn, "DELETE FROM products WHERE prod_id = $del_id");
        if (!$del_res || DB::affected_rows($conn, $del_res) < 1) {
            redirect('inventory_status.php', lang('@Error saving to database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
        }
        log_action($conn, 'DELETE_PRODUCT', 'products', $del_id, $del_old_row, null);
        redirect('inventory_status.php', '@Product deleted');
    }
    redirect('inventory_status.php', '@Not found - it may already have been deleted.', 'error');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect("inventory_status.php");
}

$prod_id = (int)($_POST['prod_id'] ?? 0);

// Pris, kostpris og lager skal være gyldige tal ("abc" blev gemt som 0 kr), og priserne må ikke være negative.
// En vare skal have et navn (ellers umulig at finde på fakturaen).
if (in_array($action, ['create_product', 'update_product'], true) && trim((string)($_POST['prod_name'] ?? '')) === '') {
    redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), '@Please enter a product name.', 'error');
}
// Salgskontoen skal findes - ellers kan ingen faktura med varen bogføres.
if (in_array($action, ['create_product', 'update_product'], true) && !empty($_POST['acc_id']) && !tc_account_ok($conn, (int)$_POST['acc_id'])) {
    redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), '@The selected account does not exist in the chart of accounts.', 'error');
}
$ia_bad = fn($k, $min) => trim((string)($_POST[$k] ?? '')) !== '' && tc_num($_POST[$k], $min) === null;      // (tomt felt = 0)
if ($ia_bad('prod_price', 0) || $ia_bad('prod_stock', null) || $ia_bad('prod_cost_price', 0) || $ia_bad('prod_min_stock', 0)) {      // (minimumslager "abc" blev 0 = ingen advarsel)
    redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), '@Please enter a valid amount.', 'error');
}

// Forbered data fra formularen (uden prod_vat_rate, da momsen styres via kontoplanen). Tomt SKU gemmes som NULL, så
// UNIQUE-indekset tillader mange varer uden SKU.
$prod_sku_raw   = trim($_POST['prod_sku'] ?? '');
$prod_sku_sql   = $prod_sku_raw !== '' ? "'" . DB::escape($conn, $prod_sku_raw) . "'" : 'NULL';
$prod_name      = DB::escape($conn, $_POST['prod_name'] ?? '');
$prod_stock     = parse_dk_number($_POST['prod_stock'] ?? 0);      // (brøkdele tilladt, fx 7,5 kg)
$prod_min_stock = trim((string)($_POST['prod_min_stock'] ?? '')) === '' ? 0 : (int)ceil((float)tc_num($_POST['prod_min_stock'], 0));      // ("2,5" blev 2 - nu rundet op, så advarslen kommer i tide)
$prod_price     = parse_dk_money($_POST['prod_price'] ?? 0);      // (beløb: "1.250" er tusind kr.)
$acc_id         = isset($_POST['acc_id']) ? (int)$_POST['acc_id'] : "NULL";

// NYT: valgfri kostpris, samme "stille degradering hvis ikke migreret endnu"-mønster som andre nyere kolonner -
// prod_cost_price findes kun efter db-setup/migrate_product_cost_price.php er kørt. Tomt felt gemmes som NULL
// (ukendt), ikke som en falsk 0-kr-kostpris.
$has_cost_col = db_has_column($conn, 'products', 'prod_cost_price');
$has_cost_col = $has_cost_col && field_visible_to_user($conn, 'product_edit.prod_cost_price');     // Skjult felt (ikke i formularen): den gemte kostpris bevares
$prod_cost_raw = trim($_POST['prod_cost_price'] ?? '');
$prod_cost_sql = $prod_cost_raw !== '' ? parse_dk_money($prod_cost_raw) : 'NULL';

// NYT: valgfrit kategori-/gruppefelt, samme "stille degradering hvis ikke migreret endnu"- mønster som kostprisen
// ovenfor - prod_category findes kun efter db-setup/migrate_product_category.php er kørt.
$has_category_col = db_has_column($conn, 'products', 'prod_category');
$prod_category_raw = trim($_POST['prod_category'] ?? '');
$prod_category_sql = $prod_category_raw !== '' ? "'" . DB::escape($conn, $prod_category_raw) . "'" : 'NULL';

// NYT (bruger-anmodet, "kan bogholderen ønske sig mere", runde 31): valgfrit
// stregkode-/EAN-felt, samme "stille degradering hvis ikke migreret endnu"-
// mønster som kategorien ovenfor.
$has_ean_col = db_has_column($conn, 'products', 'prod_ean');
$prod_ean_raw = trim($_POST['prod_ean'] ?? '');
$prod_ean_sql = $prod_ean_raw !== '' ? "'" . DB::escape($conn, $prod_ean_raw) . "'" : 'NULL';

// Et SKU, der allerede bruges af en anden vare, afvises med en pæn besked. UNIQUE-indekset
// (db-setup/migrate_product_sku_unique.php) er den reelle garanti ved to samtidige gem - fanget nedenfor som en fejl.
if ($prod_sku_raw !== '') {
    $sku_check_sql = "SELECT prod_id FROM products WHERE prod_sku = '" . DB::escape($conn, $prod_sku_raw) . "'";
    if ($prod_id > 0) $sku_check_sql .= " AND prod_id != $prod_id";
    $sku_in_use = DB::num_rows(DB::query($conn, $sku_check_sql)) > 0;
    if ($sku_in_use) {
        redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), '@Error: This SKU is already used by another product.', 'error');
    }
}

$success = false;
$after_row = [
    'prod_sku' => $prod_sku_raw !== '' ? $prod_sku_raw : null, 'prod_name' => $_POST['prod_name'] ?? '',
    'prod_stock' => $prod_stock, 'prod_min_stock' => $prod_min_stock, 'prod_price' => $prod_price,
    'acc_id' => $acc_id === 'NULL' ? null : $acc_id,
];
if ($has_cost_col) $after_row['prod_cost_price'] = $prod_cost_sql === 'NULL' ? null : $prod_cost_sql;
if ($has_category_col) $after_row['prod_category'] = $prod_category_raw !== '' ? $prod_category_raw : null;
if ($has_ean_col) $after_row['prod_ean'] = $prod_ean_raw !== '' ? $prod_ean_raw : null;

if ($action === 'create_product') {
    $cols = "prod_sku, prod_name, prod_stock, prod_min_stock, prod_price, acc_id";
    $vals = "$prod_sku_sql, '$prod_name', $prod_stock, $prod_min_stock, $prod_price, $acc_id";
    if ($has_cost_col) { $cols .= ", prod_cost_price"; $vals .= ", $prod_cost_sql"; }
    if ($has_category_col) { $cols .= ", prod_category"; $vals .= ", $prod_category_sql"; }
    if ($has_ean_col) { $cols .= ", prod_ean"; $vals .= ", $prod_ean_sql"; }
    $sql = "INSERT INTO products ($cols) VALUES ($vals)";
    $success = DB::query($conn, $sql);
    if ($success) {
        $new_pid = (int)DB::insert_id($conn);
        log_action($conn, 'CREATE_PRODUCT', 'products', $new_pid, null, $after_row);
        // (varen er gemt; kun lagerloggen fejlede - vises som advarsel i stedet for en fejlside)
        try { stock_log_move($conn, $new_pid, (float)$prod_stock, 'manual', date('Y-m-d'), ['note' => lang('@Opening stock')]); }
        catch (Throwable $e) { flash(lang('@Error saving to database:') . ' ' . htmlspecialchars($e->getMessage()), 'warning'); }
    }
}
elseif ($action === 'update_product' && $prod_id > 0) {
    $before_row = DB::fetch_assoc(DB::query($conn, "SELECT * FROM products WHERE prod_id = $prod_id"));
    // Kun en ændring af feltet skrives - som en regulering (+/-) af den aktuelle beholdning, så salg bogført mens
    // formularen stod åben, ikke overskrives.
    if (!isset($_POST['prod_stock'])) {
        $stock_sql  = 'prod_stock = prod_stock';      // feltet ikke sendt: beholdningen røres ikke (ellers -hele beholdningen)
        $prod_stock = (float)($before_row['prod_stock'] ?? 0);
        $after_row['prod_stock'] = $prod_stock;
    } elseif (isset($_POST['prod_stock_orig']) && trim((string)$_POST['prod_stock_orig']) !== '') {
        $stock_delta = round($prod_stock - parse_dk_number($_POST['prod_stock_orig']), 4);
        $stock_sql   = "prod_stock = prod_stock + ($stock_delta)";
        $prod_stock  = round((float)($before_row['prod_stock'] ?? 0) + $stock_delta, 4);
        $after_row['prod_stock'] = $prod_stock;
    } else {
        $stock_sql = "prod_stock = $prod_stock";
    }
    $sql = "UPDATE products SET
                prod_sku = $prod_sku_sql,
                prod_name = '$prod_name',
                $stock_sql,
                prod_min_stock = $prod_min_stock,
                prod_price = $prod_price,
                acc_id = $acc_id"
        . ($has_cost_col ? ", prod_cost_price = $prod_cost_sql" : "")
        . ($has_category_col ? ", prod_category = $prod_category_sql" : "")
        . ($has_ean_col ? ", prod_ean = $prod_ean_sql" : "") . "
            WHERE prod_id = $prod_id";
    $success = DB::query($conn, $sql);
    if ($success) {
        log_action($conn, 'UPDATE_PRODUCT', 'products', $prod_id, $before_row, $after_row);
        // En rettelse af beholdningen på varekortet logges som lagerbevægelse - ellers forklarede varekortets liste ikke beholdningen
        $after_stock = (float)(DB::fetch_row(DB::query($conn, "SELECT prod_stock FROM products WHERE prod_id = $prod_id"))[0] ?? 0);
        try { stock_log_move($conn, $prod_id, round($after_stock - (float)($before_row['prod_stock'] ?? 0), 3), 'manual', date('Y-m-d'), ['note' => lang('@Changed on the product card')]); }
        catch (Throwable $e) { flash(lang('@Error saving to database:') . ' ' . htmlspecialchars($e->getMessage()), 'warning'); }
    }
}

if (!$success) {
    // Databasens UNIQUE-indeks (se ovenfor) kan i sjældne tilfælde afvise et
    // reelt kapløbstab her, selvom SELECT-tjekket ovenfor lige var bestået -
    // vis samme brugervenlige besked som det almindelige tjek i stedet for
    // en rå SQL-fejl, hvis det ligner en dubletkollision.
    $db_err = DB::error($conn);
    if ($prod_sku_raw !== '' && (stripos($db_err, 'unique') !== false || stripos($db_err, 'duplicate') !== false)) {
        redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), '@Error: This SKU is already used by another product.', 'error');
    }
    redirect('product_edit.php' . ($prod_id > 0 ? "?id=$prod_id" : ''), lang('@Error saving to database:') . ' ' . htmlspecialchars((string)$db_err), 'error');
}

redirect("inventory_status.php");
?>