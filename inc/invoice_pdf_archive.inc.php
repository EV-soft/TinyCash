<?php # /inc/invoice_pdf_archive.inc.php v:1.3.3 d:2026-11-28 i:evs
# Permanent PDF-arkiv for fakturaer (bilagsopbevaring, BEK 811/2026 bilag 1 pkt. 4b): storage/invoices/
# invoice_{invoice_no}.pdf - før blev PDF'en kun gemt midlertidigt til mailen. storage_browser.php genkender
# fakturanummeret i filnavnet og spærrer sletning af en bogført fakturas arkivfil.

// Den permanente arkivsti for en fakturas PDF-kopi. null hvis fakturaen (endnu) ikke er bogført. En kreditnota er
// også et bilag: creditnote_<nr>.pdf (uden nummerserie: creditnote_id<id>).
function invoice_archive_pdf_path($conn, int $inv_id): ?string {
    $row = DB::fetch_assoc(DB::query($conn, "SELECT * FROM invoices WHERE inv_id = $inv_id"));
    if (!$row) return null;
    $dir = __DIR__ . '/../storage/invoices/' . tc_account_storage_subdir();      // (eget regnskab - se tc_account_storage_subdir())
    if (!empty($row['invoice_no'])) return $dir . 'invoice_' . (int)$row['invoice_no'] . '.pdf';
    if (!empty($row['credit_ref']) && strtolower((string)$row['inv_status']) !== 'draft') {
        return $dir . (!empty($row['credit_note_no']) ? 'creditnote_' . (int)$row['credit_note_no'] : 'creditnote_id' . $inv_id) . '.pdf';
    }
    return null;
}

// Findes der allerede en arkiveret PDF-kopi for denne faktura?
function invoice_has_archived_pdf($conn, int $inv_id): bool {
    $path = invoice_archive_pdf_path($conn, $inv_id);
    return $path !== null && file_exists($path) && filesize($path) > 0;
}

// Gemmer en klient-uploadet PDF (fra html2pdf.js, se invoice_view.php) til
// den permanente arkivsti. Delt mellem send_invoice_action.php (mail-
// afsendelse) og det nye invoice_archive_pdf.php (stille arkivering uden
// afsendelse), så de to ALDRIG kan ende med at gemme PDF'en to forskellige
// steder eller på to forskellige måder.
// Returnerer ['success'=>bool, 'error'=>?string, 'path'=>?string].
function invoice_store_uploaded_pdf($conn, int $inv_id): array {
    $path = invoice_archive_pdf_path($conn, $inv_id);
    if ($path === null) {
        return ['success' => false, 'error' => lang('@The invoice has not been posted yet - there is no invoice number to archive it under.'), 'path' => null];
    }

    // Et allerede arkiveret PDF bruges uændret igen (arkiv og vedhæftning) - det overskrives aldrig.
    if (invoice_has_archived_pdf($conn, $inv_id)) {
        return ['success' => true, 'error' => null, 'path' => $path];
    }

    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    if (isset($_FILES['pdf_file']) && $_FILES['pdf_file']['error'] === UPLOAD_ERR_OK) {
        if (!move_uploaded_file($_FILES['pdf_file']['tmp_name'], $path)) {
            return ['success' => false, 'error' => lang('@Could not move the uploaded file.'), 'path' => null];
        }
    } elseif (isset($_POST['pdf_data'])) {
        $data = $_POST['pdf_data'];
        if (strpos($data, ',') !== false) $data = explode(',', $data)[1];
        if (file_put_contents($path, base64_decode($data)) === false) {
            return ['success' => false, 'error' => lang('@Could not write the PDF file to disk.'), 'path' => null];
        }
    } else {
        return ['success' => false, 'error' => lang('@No PDF data received from the browser.'), 'path' => null];
    }

    if (!file_exists($path) || filesize($path) === 0) {
        return ['success' => false, 'error' => lang('@PDF file could not be saved or was empty.'), 'path' => null];
    }
    // Kun en komplet PDF (%PDF- ... %%EOF) beholdes - ellers ville en fejlside blive det permanente arkiv.
    $fh = @fopen($path, 'rb');  $head = $fh ? fread($fh, 5) : '';  if ($fh) { fseek($fh, max(0, filesize($path) - 1024));  $tail = fread($fh, 1024);  fclose($fh); }
    if ($head !== '%PDF-' || strpos($tail ?? '', '%%EOF') === false) {
        @unlink($path);
        return ['success' => false, 'error' => lang('@The received file is not a complete PDF - it was not saved (it is tried again the next time the invoice is shown).'), 'path' => null];
    }
    return ['success' => true, 'error' => null, 'path' => $path];
}
