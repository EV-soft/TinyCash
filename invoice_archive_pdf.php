<?php # /invoice_archive_pdf.php v:1.3.2 d:2026-11-24 i:evs
# AJAX-endpoint, der gemmer en klient-genereret PDF-kopi af en bogført faktura i det permanente arkiv
# (storage/invoices/, inc/invoice_pdf_archive.inc.php) - uden mail. Kaldes automatisk fra invoice_view.php, når en
# bogført faktura uden arkiveret PDF vises. Fejl logges; svaret er ren JSON.
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);
header('Content-Type: application/json');

try {
    require_once 'inc/auth.inc.php';
    require_once 'inc/db_connect.inc.php';
    require_once 'inc/php2htm.lib.php';
    require_once 'inc/invoice_pdf_archive.inc.php';

    if (!csrf_verify()) {
        echo json_encode(['success' => false, 'error' => lang('@Security check failed (CSRF). Please reload the page and try again.')]);
        exit;
    }

    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id === 0) {
        echo json_encode(['success' => false, 'error' => lang('@Invalid ID')]);
        exit;
    }

    $inv = DB::fetch_assoc(DB::query($conn, "SELECT inv_id, inv_status FROM invoices WHERE inv_id = $id"));
    if (!$inv) {
        echo json_encode(['success' => false, 'error' => lang('@Invoice or customer not found')]);
        exit;
    }

    // Samme regel som send_invoice_action.php: kun bogførte fakturaer har et
    // fakturanummer at arkivere under - en kladde skal (endnu) ikke
    // arkiveres.
    if (strtolower($inv['inv_status']) === 'draft') {
        echo json_encode(['success' => false, 'error' => lang('@This invoice is still a draft and must be posted before it can be sent.')]);
        exit;
    }

    $result = invoice_store_uploaded_pdf($conn, $id);
    echo json_encode($result);
    exit;

} catch (Throwable $e) {
    error_log('[invoice_archive_pdf] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    echo json_encode([
        'success' => false,
        'error' => lang('@PHP Error:') . ' ' . $e->getMessage(),      // (fil og linje kun i loggen)
    ]);
    exit;
}
?>
