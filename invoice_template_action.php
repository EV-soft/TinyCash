<?php # /invoice_template_action.php v:1.3.3 d:2026-11-28 i:evs
# NY FUNKTION (bruger-anmodet, "kan bogholderen ønske sig mere", runde 32):
# lille JSON-endepunkt der lader invoice_edit.php gemme det nuværende sæt
# fakturalinjer som en navngivet, genbrugelig skabelon, liste eksisterende
# skabeloner, hente én skabelons linjer til indsættelse, eller slette en
# skabelon. Rører ALDRIG selve invoices/invoice_lines - kun de nye
# invoice_line_templates(_items)-tabeller.
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';

header('Content-Type: application/json; charset=utf-8');

$action = trim($_POST['action'] ?? $_GET['action'] ?? '');

$has_table = db_has_table($conn, 'invoice_line_templates');
if (!$has_table) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => lang('@The invoice templates database structure has not been set up yet. Run the migration under System -> Maintenance -> Database migration.')]);
    exit;
}

if ($action === 'list') {
    $rows = [];
    $res = DB::query($conn, "SELECT template_id, name FROM invoice_line_templates ORDER BY name ASC");
    if ($res) { while ($r = DB::fetch_assoc($res)) { $rows[] = $r; } }
    echo json_encode(['success' => true, 'templates' => $rows]);
    exit;
}

if ($action === 'get') {
    $tid = (int)($_GET['template_id'] ?? $_POST['template_id'] ?? 0);
    $items = [];
    $tpl_disc = db_has_column($conn, 'invoice_line_template_items', 'discount_pct') ? ', discount_pct' : '';
    $res = DB::query($conn, "SELECT line_text, quantity, price_each, line_vat_rate, prod_id$tpl_disc FROM invoice_line_template_items WHERE template_id = $tid ORDER BY item_id ASC");
    if ($res) { while ($r = DB::fetch_assoc($res)) { $items[] = $r; } }
    echo json_encode(['success' => true, 'items' => $items]);
    exit;
}

if ($action === 'save') {
    // NYT: CSRF for POST er allerede håndhævet globalt af inc/auth.inc.php
    // (csrf_verify(), kaldt for enhver POST) - intet ekstra tjek nødvendigt her.
    $name = trim($_POST['name'] ?? '');
    $lines = json_decode($_POST['lines'] ?? '[]', true);
    // Kun linjer med tekst tæller - før blev en skabelon med lutter tomme linjer gemt uden indhold, trods fejlteksten
    $lines = is_array($lines) ? array_values(array_filter($lines, fn($l) => is_array($l) && trim((string)($l['line_text'] ?? '')) !== '')) : [];
    if ($name === '' || empty($lines)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => lang('@Please enter a name and include at least one non-empty line.')]);
        exit;
    }
    $current_user_id = (int)($_SESSION['user_id'] ?? 0);
    // Skabelon og linjer gemmes samlet - fejlede en linje, stod en halv skabelon tilbage (og svaret sagde success)
    DB::begin_transaction($conn);
    // Tidspunktet laves i PHP (datetime('now') findes kun i SQLite); en fejlet INSERT stopper med en fejlmelding.
    $ok_tpl = DB::query($conn, "INSERT INTO invoice_line_templates (name, created_by, created_at) VALUES ('" . DB::escape($conn, $name) . "', $current_user_id, '" . date('Y-m-d H:i:s') . "')");
    $tid = $ok_tpl ? (int)DB::insert_id($conn) : 0;
    if ($tid <= 0) {
        $tpl_err = DB::error($conn);  DB::rollback($conn);
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => lang('@Error saving to database:') . ' ' . $tpl_err]);
        exit;
    }
    foreach ($lines as $l) {
        $txt = DB::escape($conn, trim($l['line_text'] ?? ''));
        if ($txt === '') continue;
        // Feltværdierne sendes rå og læses med parse_dk_number() ("1.500,00").
        $qty = parse_dk_number($l['quantity'] ?? 0);
        $prc = parse_dk_number($l['price_each'] ?? 0);
        $vat = tc_pct($l['line_vat_rate'] ?? 0) ?? 0.0;
        $pid = (int)($l['prod_id'] ?? 0);
        // (en vare der ikke findes - slettet i en anden fane - gav en linje der pegede på ingenting, når skabelonen blev indsat)
        if ($pid > 0 && !DB::fetch_assoc(DB::query($conn, "SELECT prod_id FROM products WHERE prod_id = $pid"))) $pid = 0;
        $pid_sql = $pid > 0 ? $pid : 'NULL';
        // Linjerabatten gemmes med i skabelonen.
        $has_disc = db_has_column($conn, 'invoice_line_template_items', 'discount_pct');
        $disc = tc_pct($l['discount_pct'] ?? 0) ?? 0.0;
        if (!DB::query($conn, "INSERT INTO invoice_line_template_items (template_id, line_text, quantity, price_each, line_vat_rate, prod_id" . ($has_disc ? ', discount_pct' : '') . ") VALUES ($tid, '$txt', $qty, $prc, $vat, $pid_sql" . ($has_disc ? ", $disc" : '') . ")")) {
            $tpl_err = DB::error($conn);  DB::rollback($conn);
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => lang('@Error saving to database:') . ' ' . $tpl_err]);
            exit;
        }
    }
    DB::commit($conn);
    echo json_encode(['success' => true, 'template_id' => $tid]);
    exit;
}

if ($action === 'delete') {
    $tid = (int)($_POST['template_id'] ?? 0);
    // Samlet: fejlede den anden sletning, stod en tom skabelon tilbage, og svaret sagde success
    DB::begin_transaction($conn);
    if (!DB::query($conn, "DELETE FROM invoice_line_template_items WHERE template_id = $tid")
        || !DB::query($conn, "DELETE FROM invoice_line_templates WHERE template_id = $tid")) {
        $tpl_err = DB::error($conn);  DB::rollback($conn);
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => lang('@Error saving to database:') . ' ' . $tpl_err]);
        exit;
    }
    DB::commit($conn);
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Invalid action']);
