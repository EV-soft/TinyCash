<?php # /customer_contact_action.php v:1.3.3 d:2026-12-02 i:evs
# NY FUNKTION (bruger-anmodet, "kan bogholderen ønske sig mere", runde 33):
# gemmer/sletter en enkelt kontaktperson på customer_contacts - kaldet fra
# customer_edit.php's "Kontaktpersoner"-sektion. Rører aldrig selve customers.
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/php2htm.lib.php';      // (redirect(), lang())
require_once 'inc/audit.inc.php';        // (log_action())

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    redirect("sales_hub.php");
}

$action  = $_POST['action'] ?? '';
$cust_id = (int)($_POST['cust_id'] ?? 0);

if ($cust_id <= 0) {
    redirect("sales_hub.php");
}

if ($action === 'add') {
    $name  = trim($_POST['contact_name'] ?? '');
    $email = trim($_POST['contact_email'] ?? '');
    $phone = trim($_POST['contact_phone'] ?? '');
    $note  = trim($_POST['contact_note'] ?? '');
    // (som kunde- og leverandørkortet: en ugyldig adresse - og en kunde der ikke findes - afvises på serveren, ikke kun i browseren)
    if (!tc_customer_ok($conn, $cust_id)) redirect('sales_hub.php', '@Not found - it may already have been deleted.', 'error');
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        redirect("customer_edit.php?id=$cust_id", '@Please enter a valid email address.', 'error');
    }
    // En kontakt med kun et telefonnummer blev stille smidt væk (ingen besked) - nu gemmes den, og en tom formular afvises
    if ($name === '' && $email === '' && $phone === '') {
        redirect("customer_edit.php?id=$cust_id#contacts", '@Enter at least a name, an email address or a phone number for the contact.', 'error');
    }
    if ($name !== '' || $email !== '' || $phone !== '') {
        // (MySQL afviser en for lang tekst - kontakten forsvandt før uden en besked)
        $cc_ok = DB::insert($conn, 'customer_contacts', [
            'cust_id'       => $cust_id,
            'contact_name'  => $name !== '' ? $name : null,
            'contact_email' => $email !== '' ? $email : null,
            'contact_phone' => $phone !== '' ? $phone : null,
            'contact_note'  => $note !== '' ? $note : null,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
        if (!$cc_ok) redirect("customer_edit.php?id=$cust_id#contacts", lang('@Could not save:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
        // (kontaktpersoner er kundens stamdata og persondata - som customer_edit.php logges de, og brugeren får en besked)
        log_action($conn, 'CREATE_CUSTOMER_CONTACT', 'customers', $cust_id, null, ['contact_id' => (int)DB::insert_id($conn), 'name' => $name, 'email' => $email, 'phone' => $phone]);
        redirect("customer_edit.php?id=$cust_id#contacts", '@Saved');
    }
} elseif ($action === 'delete') {
    $contact_id = (int)($_POST['contact_id'] ?? 0);
    $old = $contact_id > 0 ? DB::fetch_assoc(DB::query($conn, "SELECT contact_name, contact_email, contact_phone FROM customer_contacts WHERE contact_id = $contact_id AND cust_id = $cust_id")) : null;
    if (!$old) redirect("customer_edit.php?id=$cust_id#contacts", '@Not found - it may already have been deleted.', 'error');
    $del = DB::query($conn, "DELETE FROM customer_contacts WHERE contact_id = $contact_id AND cust_id = $cust_id");
    if ($del && DB::affected_rows($conn, $del) > 0) {
        log_action($conn, 'DELETE_CUSTOMER_CONTACT', 'customers', $cust_id, ['contact_id' => $contact_id] + $old, null);
        redirect("customer_edit.php?id=$cust_id#contacts", '@Deleted successfully');
    }
    redirect("customer_edit.php?id=$cust_id#contacts", '@Not found - it may already have been deleted.', 'error');
}

redirect("customer_edit.php?id=$cust_id#contacts");
