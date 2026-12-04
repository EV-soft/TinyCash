<?php # /invoice_credit.php v:1.3.6 d:2026-12-02 i:evs
# Kreditnota-flow - opretter en ny kreditnota-faktura + modpostering til en
# allerede bogført faktura. Kaldet fra sales_hub.php med ?credit_ref=INV_ID.
# Opfylder bogføringsloven § 16: bogførte fakturaer må ikke ændres, fejl
# korrigeres i stedet med en kreditnota der nulstiller den originale faktura.
# Journalposten får sit eget voucher_no fra next_voucher_no(); beløb
# omregnes til DKK med den ORIGINALE fakturas gemte exch_rate, og
# orig_currency/exch_rate kopieres til den nye kreditnota-faktura; varen
# lægges tilbage på lager (modpost til lagertrækket i invoice_post_action.php).
# En kreditnota kan ikke selv krediteres igen (server-side spærret).
require_once 'inc/db_connect.inc.php';
require_once 'inc/auth.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/menu.inc.php';
require_once 'inc/audit.inc.php';
require_once 'inc/invoice_post.inc.php';

$credit_ref = (int)($_GET['credit_ref'] ?? 0);

if ($credit_ref <= 0) {
    redirect('sales_hub.php', '@Invoice or customer not found', 'error');
}

// Hent original faktura
$orig = DB::fetch_assoc(DB::query($conn,
    "SELECT i.*, c.cust_name FROM invoices i
     JOIN customers c ON i.cust_id = c.cust_id
     WHERE i.inv_id = $credit_ref"));

if (!$orig) {
    redirect('sales_hub.php', '@Invoice or customer not found', 'error');
}

// Kun bogførte fakturaer kan krediteres
if (strtolower($orig['inv_status']) === 'draft') {
    redirect("invoice_edit.php?id=$credit_ref", '@A draft cannot be credited - edit or delete it instead.', 'error');
}

// En kreditnota kan ikke selv krediteres.
if (!empty($orig['credit_ref'])) {
    redirect('sales_hub.php', '@A credit note cannot itself be credited.', 'error');
}

// Allerede krediteret?
$existing_credit = DB::fetch_assoc(DB::query($conn,
    "SELECT inv_id FROM invoices WHERE credit_ref = $credit_ref LIMIT 1"));
if ($existing_credit) {
    redirect('sales_hub.php', '@This invoice has already been credited.', 'error');
}
if (invoice_is_written_off($conn, $credit_ref)) {      // (se invoice_is_written_off() i inc/invoice_post.inc.php)
    redirect('sales_hub.php', '@This invoice has been written off as bad debt and cannot be credited - the receivable is already closed.', 'error');
}

// Kun kreditnotaens egen dato tjekkes mod låste perioder (is_date_locked() nedenfor og i invoice_create_credit()) -
// en kreditnota i den åbne periode er den lovlige måde at rette en gammel faktura på.

// Hent originale linjer
$orig_lines = [];
$lines_res  = DB::query($conn, "SELECT * FROM invoice_lines WHERE inv_id = $credit_ref ORDER BY line_id");
while ($l = DB::fetch_assoc($lines_res)) { $orig_lines[] = $l; }

// ── HÅNDTER BEKRÆFTELSE ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_credit'])) {

    $credit_date = (string)($_POST['credit_date'] ?? date('Y-m-d'));

    if (is_date_locked($conn, $credit_date)) {
        $err = lang('@Credit date is in a locked accounting period.');
    } else {
        DB::begin_transaction($conn);
        try {
            // Selve kreditnotaen: invoice_create_credit() (inc/invoice_post.inc.php) - samme kode som returneringer fra en webbutik
            $new_inv_id = invoice_create_credit($conn, $credit_ref, (array)($_POST['credit_qty'] ?? []), $credit_date, (string)($_POST['credit_note'] ?? ''));
            DB::commit($conn);
            redirect("invoice_view.php?id=$new_inv_id", '@Credit note created and posted.');

        } catch (Exception $e) {
            DB::rollback($conn);
            $err = lang('@Error creating credit note:') . ' ' . htmlspecialchars($e->getMessage());
        }
    }
}

// ── RENDER BEKRÆFTELSESSIDE ───────────────────────────────────────────────────
htm_Header(lang('@Create Credit Note'));
showMenu();

// Beregn totaler til visning
$sub = 0; $vat = 0;
foreach ($orig_lines as $l) {
    $lt   = (float)$l['quantity'] * (float)$l['price_each'] * (100 - (float)($l['discount_pct'] ?? 0)) / 100.0;
    $sub += $lt;
    $vat += $lt * ((float)$l['line_vat_rate'] / 100);
}

$tools = htm_Button('fa-times', '@Cancel', 'secondary', 'sales_hub.php', '', 'data-hint="'.lang('@Discard the credit note and return to the sales hub').'"', '<div></div>', false);
htm_Card_(lang('@Create Credit Note') . ' — ' . lang('@Invoice') . ' #' . (string)($orig['invoice_no'] ?: $credit_ref), 900, '', '', true, $tools);

if (isset($err)) htm_Alert($err, 'error');

// Info-boks om hvad der sker
$credit_notice = '<strong><i class="fa fa-info-circle"></i> ' . lang('@What happens when you create a credit note:') . '</strong><ul style="margin:8px 0 0 0; padding-left:20px; line-height:1.8;">'
    . '<li>' . lang('@A new credit invoice is created with negative quantities') . '</li>'
    . '<li>' . lang('@You can adjust or zero out the quantity per line below to credit only part of the invoice') . '</li>'
    . '<li>' . lang('@If you credit all of it, the original invoice is marked as credited - a partial credit keeps its status. Only ONE credit note can be created per invoice, so choose the quantities carefully') . '</li>'
    . '<li>' . lang('@A reversal journal entry is posted to the ledger, matching only what you actually credit') . '</li>'
    . '<li>' . lang('@The credit note can be sent to the customer from the invoice view') . '</li>'
    . '</ul>';
htm_Banner($credit_notice, 'warning');

// Formular - starter før linjeoversigten, fordi "Antal at kreditere"-felterne sidder i tabellen.
echo '<form method="POST">';
csrf_field();

// Original faktura — oversigt
echo '<div style="margin-bottom:20px; padding:14px; background:var(--bg-panel); border-radius:6px; border:1px solid var(--border-color);">';
echo '<strong>' . lang('@Original invoice') . ':</strong><br>';
// "Antal" er et redigerbart felt (forudfyldt til hele mængden; 0 = udelades), så en delmængde kan krediteres.
$credit_line_rows = [];
$credit_has_discount = false;
foreach ($orig_lines as $l) { if (!empty($l['discount_pct'])) $credit_has_discount = true; }
foreach ($orig_lines as $l) {
    $disc = (float)($l['discount_pct'] ?? 0);
    $qty_abs = abs((float)$l['quantity']);
    $sign = (float)$l['quantity'] < 0 ? -1 : 1;      // (en linje med negativt antal, fx en rabat- eller returlinje, trækker fra)
    $lt = $sign * $qty_abs * (float)$l['price_each'] * (100 - $disc) / 100.0;
    $line_id = (int)$l['line_id'];
    // (efter en fejl beholdes de indtastede antal - før stod hele mængden igen, og et nyt klik krediterede hele fakturaen)
    $cq_val = isset($_POST['credit_qty'][$line_id]) ? (string)$_POST['credit_qty'][$line_id] : fmt_dk_input($qty_abs);
    $row = [
        htmlspecialchars($l['line_text']),
        '<input type="text" class="credit-qty-input" data-sign="' . $sign . '" data-max="' . $qty_abs . '" data-price="' . (float)$l['price_each'] . '" data-vat="' . (float)$l['line_vat_rate'] . '" data-disc="' . $disc . '" name="credit_qty[' . $line_id . ']" value="' . htmlspecialchars($cq_val) . '" style="width:80px; text-align:right;" oninput="recalcCreditTotals()" data-hint="' . htmlspecialchars(lang('@Max') . ': ' . fmt_dk($qty_abs)) . '">',
        fmt_dk($l['price_each']),
        fmt_pct($l['line_vat_rate']) . '%',
    ];
    if ($credit_has_discount) $row[] = ($disc > 0 ? fmt_dk($disc) . '%' : '—');
    $row[] = '<div class="credit-line-total" style="text-align:right; font-weight:500;">' . fmt_dk($lt) . '</div>';
    $credit_line_rows[] = $row;
}
$credit_headers = ['@Description', '@Qty to Credit', '@Price', '@VAT%'];
if ($credit_has_discount) $credit_headers[] = '@Discount %';
$credit_headers[] = '@Line total';
htm_Table($credit_headers, $credit_line_rows, 'credit_line_tbl', 100);
echo '<div style="text-align:right; margin-top:10px; font-size:13px;">';
echo lang('@Subtotal') . ': <strong id="credit_sub_display">' . fmt_dk($sub) . '</strong> | ';
echo lang('@VAT') . ': <strong id="credit_vat_display">' . fmt_dk($vat) . '</strong> | ';
echo lang('@Total') . ': <strong id="credit_total_display" style="font-size:1.1em; color:var(--color-danger);">'
    . fmt_dk($sub + $vat) . ' ' . htmlspecialchars((string)$orig['currency']) . '</strong>';
echo '</div></div>';

echo '<div style="display:flex; gap:15px; margin-bottom:15px;">';
htm_Field(icon:'fa-calendar', labl:'@Credit date', name:'credit_date',
    valu:(string)($_POST['credit_date'] ?? date('Y-m-d')), type:'date', echo:true);
echo '</div>';
htm_Field(icon:'fa-comment', labl:'@Credit note reason', name:'credit_note',
    valu:(string)($_POST['credit_note'] ?? (lang('@Credit note for invoice') . ' #' . ($orig['invoice_no'] ?: $credit_ref))),
    type:'text', hint:'@This text appears on the credit note sent to the customer', echo:true);

echo '<div style="margin-top:20px; display:flex; gap:10px; border-top:1px solid var(--border-color); padding-top:20px;">';
echo '<button type="submit" name="confirm_credit" value="1"
    style="flex:2; background:var(--color-danger); color:white; border:none; padding:12px;
    border-radius:4px; font-weight:bold; cursor:pointer; font-size:14px;">
    <i class="fa fa-undo"></i> ' . lang('@Confirm — Create Credit Note') . '</button>';
echo '<a href="sales_hub.php" data-hint="' . lang('@Return to sales without creating a credit note') . '" style="flex:1; background:var(--bg-panel); color:var(--text-main);
    border:1px solid var(--border-color); padding:12px; border-radius:4px; font-weight:bold;
    text-align:center; text-decoration:none; display:flex; align-items:center; justify-content:center;">
    ' . lang('@Cancel') . '</a>';
echo '</div>';
echo '</form>';
?>
<script>
// NYT (runde 32, delvis kreditnota): live-genberegning af Subtotal/Moms/
// Total ud fra de faktisk indtastede "Antal at kreditere"-værdier, samme
// tal-parsing-konvention (komma som decimaltegn) som resten af sitets
// danske talfelter.
function parseDkNum(v) {
    return tcNum(v);      // ("12.50" blev til 1250 - alle punktummer blev fjernet)
}
function recalcCreditTotals() {
    var sub = 0, vat = 0;
    document.querySelectorAll('.credit-qty-input').forEach(function(inp) {
        // Samme regel som bogføringen (invoice_create_credit_steps()): absolut værdi, 2 decimaler, højst linjens antal -
        // før viste totalen fx 5 stk. på en linje med 2, eller 0 for "-2", mens der blev krediteret 2
        var qty   = Math.min(Math.round(Math.abs(parseDkNum(inp.value)) * 100) / 100, parseFloat(inp.getAttribute('data-max')) || 0);
        var price = parseFloat(inp.getAttribute('data-price')) || 0;
        var disc  = parseFloat(inp.getAttribute('data-disc')) || 0;
        var rate  = parseFloat(inp.getAttribute('data-vat')) || 0;
        var sign  = parseFloat(inp.getAttribute('data-sign')) || 1;
        var lt    = sign * qty * price * (100 - disc) / 100;
        sub += lt;
        vat += lt * (rate / 100);
        var totalCell = inp.closest('tr').querySelector('.credit-line-total');
        if (totalCell) totalCell.textContent = lt.toLocaleString(window.tcLocale || 'da-DK', {minimumFractionDigits:2, maximumFractionDigits:2});
    });
    document.getElementById('credit_sub_display').textContent = sub.toLocaleString(window.tcLocale || 'da-DK', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('credit_vat_display').textContent = vat.toLocaleString(window.tcLocale || 'da-DK', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('credit_total_display').textContent = (tcRound2(sub) + tcRound2(vat)).toLocaleString(window.tcLocale || 'da-DK', {minimumFractionDigits:2, maximumFractionDigits:2}) + ' <?php echo htmlspecialchars($orig['currency'], ENT_QUOTES); ?>';
}
recalcCreditTotals();      // (totalerne følger de antal, der står i felterne - også efter en fejl)
</script>
<?php
htm_Card_end();
htm_Footer();
?>
