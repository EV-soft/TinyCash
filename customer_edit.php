<?php # /customer_edit.php v:1.3.6 d:2026-12-02 i:evs
# NY: knap til det nye kundekontoudtog, customer_statement.php
# (Opdateret til at bruge htm_ConfirmLink)
# v1.3.0: KRITISK - sletnings-sikkerhedstjekket forespurgte en ikke-
# eksisterende kolonne (invoice_id, skal være inv_id) og fejlede derfor
# altid tavst - enhver kunde kunne slettes uanset tilknyttede fakturaer.
# Rettet + udvidet til også at tjekke tilknyttede projekter.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once 'inc/field_visibility.inc.php';

$cust_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$msg = ""; $err = "";

// -------------------------------------------------------------------------
// NYT: HÅNDTER SLET-ANMODNING (Kører før gem eller hent)
// -------------------------------------------------------------------------
if (isset($_GET['del']) && (int)$_GET['del'] > 0) {
    $del_id = (int)$_GET['del'];

    // Sikkerhedstjek: fakturaer tilknyttet kunden.
    $check_inv = DB::query($conn, "SELECT inv_id FROM invoices WHERE cust_id = $del_id");
    $linked_invoices = [];
    if ($check_inv) {
        while ($inv = DB::fetch_assoc($check_inv)) { $linked_invoices[] = $inv['inv_id']; }
    }

    // Samme problem gjaldt projekter (projects.cust_id) - ikke tjekket
    // overhovedet før. En kunde tilknyttet et projekt kunne slettes, og
    // projektet fik en dinglende kunde-reference.
    $check_proj = DB::query($conn, "SELECT proj_id FROM projects WHERE cust_id = $del_id");
    $linked_projects = [];
    if ($check_proj) {
        while ($p = DB::fetch_assoc($check_proj)) { $linked_projects[] = $p['proj_id']; }
    }

    // NYT: samme fejlklasse igen - quotes (tilbud/ordrebekræftelser) har også en cust_id, men blev tilføjet EFTER
    // dette tjek blev skrevet og var derfor aldrig med. quote_list.php joiner customers med et INNER JOIN, så en
    // kunde kunne slettes og efterlade et tilbud der ikke bare fik en løs reference, men blev fuldstændig
    // usynligt/uopnåeligt overalt i UI'et (ingen fejl, bare væk).
    $linked_quotes = [];
    $check_quotes = @DB::query($conn, "SELECT quote_id FROM quotes WHERE cust_id = $del_id");
    if ($check_quotes) {
        while ($q = DB::fetch_assoc($check_quotes)) { $linked_quotes[] = $q['quote_id']; }
    }

    // En fast faktura på kunden ville ellers blive ved med at danne kladder til en slettet kunde.
    $linked_recurring = [];
    $check_rec = @DB::query($conn, "SELECT recur_id FROM recurring_invoices WHERE cust_id = $del_id");
    if ($check_rec) {
        while ($rr = DB::fetch_assoc($check_rec)) { $linked_recurring[] = $rr['recur_id']; }
    }

    if (!empty($linked_invoices)) {
        $err = lang('@Cannot delete customer: The following invoice ID(s) are linked:') . ' ' . implode(', ', $linked_invoices);
    } elseif (!empty($linked_projects)) {
        $err = lang('@Cannot delete customer: The following project ID(s) are linked:') . ' ' . implode(', ', $linked_projects);
    } elseif (!empty($linked_quotes)) {
        $err = lang('@Cannot delete customer: The following quote ID(s) are linked:') . ' ' . implode(', ', $linked_quotes);
    } elseif (!empty($linked_recurring)) {
        $err = lang('@Cannot delete customer: The following recurring invoice(s) are linked - delete them first:') . ' ' . implode(', ', $linked_recurring);
    } else {
        // Hent kundens data FØR sletning, til revisionssporet.
        $old_res = DB::query($conn, "SELECT cust_id, cust_name, cust_email, cust_cvr FROM customers WHERE cust_id = $del_id");
        $old_row = $old_res ? DB::fetch_assoc($old_res) : null;
        // (meldte "flyttet til papirkurven" og skrev en sletning i revisionssporet, selv om kunden ikke fandtes - et
        // dobbeltklik eller en anden fane der allerede havde slettet den endeligt; som leverandørlisten)
        if (!$old_row) redirect('sales_hub.php', '@Not found - it may already have been deleted.', 'error');

        // Sletning = papirkurv (deleted_at) - se trash_bin.php for gendannelse.
        $has_trash_col = db_has_column($conn, 'customers', 'deleted_at');
        $del_sql = $has_trash_col
            ? "UPDATE customers SET deleted_at = '" . date('Y-m-d H:i:s') . "' WHERE cust_id = $del_id AND deleted_at IS NULL"      // (en kunde der allerede ligger i papirkurven, beholder sin dato)
            : "DELETE FROM customers WHERE cust_id = $del_id";

        $del_res = DB::query($conn, $del_sql);
        if ($del_res && DB::affected_rows($conn, $del_res) < 1) redirect('sales_hub.php', '@It is already in the trash bin.', 'info');      // (dobbeltklik / anden fane: ingen ekstra sletning i revisionssporet)
        if ($del_res) {
            if ($old_row) log_action($conn, 'DELETE_CUSTOMER', 'customers', $del_id, $old_row, null);
            redirect("sales_hub.php", $has_trash_col ? '@Moved to the trash bin - it can be restored from there.' : '@Deleted successfully');      // (sletningen gav ingen besked)
        } else {
            $err = lang('@SQL Error:') . ' ' . htmlspecialchars((string)DB::error($conn));      // (MySQL-fejlen gentager den indtastede værdi)
        }
    }
}

// 1. HÅNDTER GEM (Både ny og opdatering)
// (sletningen kommer også som POST - en afvist sletning løb ellers videre hertil: fejlen blev "Angiv kundens navn" i stedet
// for grunden, og de manglende formularfelter gav PHP-advarsler)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_GET['del'])) {
    $name    = DB::escape($conn, $_POST['cust_name']);
    $email   = DB::escape($conn, trim((string)($_POST['cust_email'] ?? '')));      // (blev valideret trimmet, men gemt med mellemrummene - afsendelsen fejlede så)
    $phone   = DB::escape($conn, $_POST['cust_phone']);
    $address = DB::escape($conn, $_POST['cust_address']);
    $cvr     = DB::escape($conn, $_POST['cust_cvr']);
    $contact = DB::escape($conn, $_POST['cust_contact_person']);
    $notes   = DB::escape($conn, $_POST['cust_notes']);
    $days    = max(0, (int)$_POST['cust_payment_days']);      // (negative dage ville give en forfaldsdato før fakturadatoen)

    // NYT: valgfrit fravalg af automatiske rykkere - samme "stille degradering hvis ikke migreret endnu"-mønster
    // som andre nyere kolonner. cust_no_reminders findes kun efter db-setup/migrate_customer_no_reminders.php er
    // kørt.
    $has_no_rem_col = db_has_column($conn, 'customers', 'cust_no_reminders');
    $no_reminders = !empty($_POST['cust_no_reminders']) ? 1 : 0;
    $has_no_rem_col = $has_no_rem_col && field_visible_to_user($conn, 'customer_edit.cust_no_reminders');     // Skjult felt: den gemte værdi bevares

    // NYT: valgfri kreditgrænse - samme "stille degradering hvis ikke migreret endnu"- mønster. Tomt felt gemmes
    // som NULL (ingen grænse sat), ikke som en falsk 0-kr-grænse, der ville blokere enhver ny faktura.
    $has_credit_limit_col = db_has_column($conn, 'customers', 'credit_limit');
    $has_credit_limit_col = $has_credit_limit_col && field_visible_to_user($conn, 'customer_edit.credit_limit');
    $credit_limit_raw = trim($_POST['credit_limit'] ?? '');
    $credit_limit_sql = tc_money($credit_limit_raw, 0) ?? 'NULL';      // tomt = ingen grænse (et ugyldigt beløb afvises nedenfor)

    // NYT (bruger-anmodet, "kan bogholderen ønske sig mere", runde 28):
    // valgfrit fakturasprog - samme "stille degradering hvis ikke migreret
    // endnu"-mønster. Tomt = brug systemets standardsprog (uændret adfærd).
    $has_language_col = db_has_column($conn, 'customers', 'cust_language');
    $has_language_col = $has_language_col && field_visible_to_user($conn, 'customer_edit.cust_language');
    $cust_language_raw = trim($_POST['cust_language'] ?? '');
    // (sproget blev gemt ukontrolleret og bruges som sessionens sprog, når kundens dokumenter laves - kun en sprogkode)
    if ($cust_language_raw !== '' && !preg_match('/^[a-z]{2}$/', $cust_language_raw)) $cust_language_raw = '';
    $cust_language_sql = $cust_language_raw !== '' ? "'" . DB::escape($conn, $cust_language_raw) . "'" : 'NULL';

    // EAN-nummer (offentlige kunder: OIOUBL-e-fakturaens modtageradresse) - kun når migreret
    $has_ean_col = db_has_column($conn, 'customers', 'cust_ean') && field_visible_to_user($conn, 'customer_edit.cust_ean');
    $cust_ean = tc_ean($_POST['cust_ean'] ?? '');
    $cust_ean_sql = $cust_ean ? "'$cust_ean'" : 'NULL';

    // Land og momsnummer (EU-handel/landepakker) - kun når migreret. Tomt land = virksomhedens eget land.
    $has_country_col = db_has_column($conn, 'customers', 'cust_vat_id') && field_visible_to_user($conn, 'customer_edit.cust_country');
    $cust_country = strtoupper(trim((string)($_POST['cust_country'] ?? '')));
    $cust_country_sql = isset(tc_country_codes()[$cust_country]) ? "'" . DB::escape($conn, $cust_country) . "'" : 'NULL';
    $cust_vat_id = tc_vat_id_clean($_POST['cust_vat_id'] ?? '');
    $cust_vat_id_sql = $cust_vat_id ? "'" . DB::escape($conn, $cust_vat_id) . "'" : 'NULL';
    // Peppol-ID ("0184:12345678") til Peppol BIS 3-e-fakturaer - kun når migreret
    require_once 'inc/peppol.inc.php';
    $has_peppol_col = db_has_column($conn, 'customers', 'cust_peppol_id') && field_visible_to_user($conn, 'customer_edit.cust_country');
    $cust_peppol_raw = trim((string)($_POST['cust_peppol_id'] ?? ''));
    $cust_peppol_sql = ($cust_peppol_raw !== '' && peppol_id_parse($cust_peppol_raw)) ? "'" . DB::escape($conn, $cust_peppol_raw) . "'" : 'NULL';

    // Flere fakturalayouts: kundens layout (tomt = standardlayoutet) - kun når migreret
    require_once 'inc/invoice_layouts.inc.php';
    $has_layout_col = il_ready($conn) && field_visible_to_user($conn, 'customer_edit.cust_layout_id');
    $cust_layout_sql = ($has_layout_col && ($cl_id = il_valid_id($conn, $_POST['cust_layout_id'] ?? 0)) > 0) ? $cl_id : 'NULL';

    // E-mailen kontrolleres på serveren - en forkert adresse ville først vise sig, når en faktura eller rykker sendes.
    $raw_email = trim($_POST['cust_email'] ?? '');
    if (trim((string)($_POST['cust_name'] ?? '')) === '') {
        $err = lang('@Please enter the customer name.');
    } elseif ($has_credit_limit_col && $credit_limit_raw !== '' && tc_money($credit_limit_raw, 0) === null) {
        // (et ugyldigt beløb, fx "10.000 kr", fjernede stille en eksisterende kreditgrænse)
        $err = lang('@The credit limit must be an amount of 0 or more, or leave the field empty for no limit.');
    } elseif ($raw_email !== '' && filter_var($raw_email, FILTER_VALIDATE_EMAIL) === false) {
        $err = lang('@Please enter a valid email address, or leave the field empty.');
    } elseif ($has_ean_col && $cust_ean === null) {
        $err = lang('@The EAN number must be 13 digits with a valid check digit, or leave the field empty.');
    } elseif ($has_peppol_col && $cust_peppol_raw !== '' && !peppol_id_parse($cust_peppol_raw)) {
        $err = lang('@The Peppol ID must be a 4-digit scheme and the ID, e.g. 0184:12345678 or 0088:5790000000000, or leave the field empty.');
    } elseif ($has_country_col && $cust_vat_id === null) {
        $err = lang('@The VAT number must start with the country code, e.g. SE556677889901, or leave the field empty.');
    // (et momsnummer fra et andet land end kundens - fx et dansk nummer på en tysk kunde - gjorde salget til EU-salg uden
    // moms med omvendt betalingspligt; Grækenlands momsnumre starter med EL)
    } elseif ($has_country_col && $cust_vat_id !== '' && in_array($cust_country, TC_EU_COUNTRIES, true)
              && substr($cust_vat_id, 0, 2) !== ($cust_country === 'GR' ? 'EL' : $cust_country)) {
        $err = sprintf(lang('@The VAT number %s does not belong to the chosen country (%s) - check the country or the number.'), htmlspecialchars($cust_vat_id), htmlspecialchars($cust_country));
    } elseif ($cust_id > 0) {
        $sql = "UPDATE customers SET
                cust_name = '$name', cust_email = '$email', cust_phone = '$phone',
                cust_address = '$address', cust_cvr = '$cvr', cust_contact_person = '$contact',
                cust_notes = '$notes', cust_payment_days = $days"
                . ($has_no_rem_col ? ", cust_no_reminders = $no_reminders" : "")
                . ($has_credit_limit_col ? ", credit_limit = $credit_limit_sql" : "")
                . ($has_language_col ? ", cust_language = $cust_language_sql" : "")
                . ($has_layout_col ? ", cust_layout_id = $cust_layout_sql" : "")
                . ($has_ean_col ? ", cust_ean = $cust_ean_sql" : "")
                . ($has_country_col ? ", cust_country = $cust_country_sql, cust_vat_id = $cust_vat_id_sql" : "")
                . ($has_peppol_col ? ", cust_peppol_id = $cust_peppol_sql" : "") . "
                WHERE cust_id = $cust_id";
    } else {
        $insert_cols = "cust_name, cust_email, cust_phone, cust_address, cust_cvr, cust_contact_person, cust_notes, cust_payment_days";
        $insert_vals = "'$name', '$email', '$phone', '$address', '$cvr', '$contact', '$notes', $days";
        if ($has_no_rem_col)       { $insert_cols .= ", cust_no_reminders"; $insert_vals .= ", $no_reminders"; }
        if ($has_credit_limit_col) { $insert_cols .= ", credit_limit";      $insert_vals .= ", $credit_limit_sql"; }
        if ($has_language_col)     { $insert_cols .= ", cust_language";     $insert_vals .= ", $cust_language_sql"; }
        if ($has_layout_col)       { $insert_cols .= ", cust_layout_id";    $insert_vals .= ", $cust_layout_sql"; }
        if ($has_ean_col)          { $insert_cols .= ", cust_ean";          $insert_vals .= ", $cust_ean_sql"; }
        if ($has_country_col)      { $insert_cols .= ", cust_country, cust_vat_id"; $insert_vals .= ", $cust_country_sql, $cust_vat_id_sql"; }
        if ($has_peppol_col)       { $insert_cols .= ", cust_peppol_id";    $insert_vals .= ", $cust_peppol_sql"; }
        $sql = "INSERT INTO customers ($insert_cols) VALUES ($insert_vals)";
    }

    // Kundens stamdata (CVR, e-mail, betalingsfrist ...) hører med i revisionssporet - som leverandørkortet
    $ce_before = ($err === '' && isset($sql) && $cust_id > 0) ? DB::fetch_assoc(DB::query($conn, "SELECT * FROM customers WHERE cust_id = $cust_id")) : null;
    if ($err === '' && isset($sql) && DB::query($conn, $sql)) {
        $ce_new = $cust_id == 0;
        if ($ce_new) $cust_id = DB::insert_id($conn);
        $ce_after = DB::fetch_assoc(DB::query($conn, "SELECT * FROM customers WHERE cust_id = " . (int)$cust_id));
        if ($ce_new) log_action($conn, 'CREATE_CUSTOMER', 'customers', (int)$cust_id, null, $ce_after);
        elseif ($ce_before && $ce_after && $ce_before != $ce_after) log_action($conn, 'UPDATE_CUSTOMER', 'customers', (int)$cust_id, array_diff_assoc($ce_before, $ce_after), array_diff_assoc($ce_after, $ce_before));
        $msg = lang('@Customer saved successfully');
    } elseif ($err === '') {      // ($err er altid sat - "!isset($err)" skjulte en afvist gemning, fx en for lang tekst på MySQL)
        $err = lang('@SQL Error:') . ' ' . htmlspecialchars((string)DB::error($conn));      // (MySQL-fejlen gentager den indtastede værdi)
    }
}

// 2. HENT DATA ELLER FORBERED TOM
// Efter en valideringsfejl vises de indsendte værdier, så brugerens øvrige rettelser ikke går tabt.
if (isset($err) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cust_name'])) {
    $cust = [
        'cust_name' => $_POST['cust_name'], 'cust_email' => $_POST['cust_email'] ?? '',
        'cust_phone' => $_POST['cust_phone'] ?? '', 'cust_address' => $_POST['cust_address'] ?? '',
        'cust_cvr' => $_POST['cust_cvr'] ?? '', 'cust_contact_person' => $_POST['cust_contact_person'] ?? '',
        'cust_notes' => $_POST['cust_notes'] ?? '', 'cust_payment_days' => max(0, (int)($_POST['cust_payment_days'] ?? 8)),
        'cust_no_reminders' => !empty($_POST['cust_no_reminders']) ? 1 : 0,
        'credit_limit' => $_POST['credit_limit'] ?? '',
        'cust_language' => $_POST['cust_language'] ?? '',
        'cust_layout_id' => $_POST['cust_layout_id'] ?? '',
        'cust_ean' => $_POST['cust_ean'] ?? '',
        'cust_country' => $_POST['cust_country'] ?? '', 'cust_vat_id' => $_POST['cust_vat_id'] ?? '', 'cust_peppol_id' => $_POST['cust_peppol_id'] ?? '',
    ];
} elseif ($cust_id > 0) {
    $res = DB::query($conn, "SELECT * FROM customers WHERE cust_id = $cust_id");
    $cust = DB::fetch_assoc($res);
    // Hvis kunden ikke findes (f.eks. lige slettet), stopper vi ikke med "die", men sender til hubben
    if (!$cust) {
        redirect("sales_hub.php");
    }
} else {
    $cust = [
        'cust_name' => '', 'cust_email' => '', 'cust_phone' => '', 'cust_address' => '',
        'cust_cvr' => '', 'cust_contact_person' => '', 'cust_notes' => '', 'cust_payment_days' => 8, 'cust_no_reminders' => 0,
        'credit_limit' => null, 'cust_language' => null, 'cust_layout_id' => null, 'cust_ean' => '',
        'cust_country' => '', 'cust_vat_id' => '',
    ];
}

// Hvis navnet er tomt i databasen, giv det en synlig tekst i titlen, så du ved det er den tomme række
/* $display_name = !empty($cust['cust_name']) ? $cust['cust_name'] : '[Empty Row / Ghost Customer]';
$title = $cust_id > 0 ? lang('@Edit Customer') . ": " . $display_name : lang('@Add New Customer');
 */
$display_name = !empty($cust['cust_name']) ? $cust['cust_name'] : '[Empty Row / Ghost Customer]';
$title = $cust_id > 0 ? lang('@Edit Customer') . ": " . $display_name .
            " (ID: " . $cust_id . ")" : lang('@Add New Customer');
htm_Header($title);
showMenu();

// NYT: tillader en admin at højreklikke og skjule "tillægsfelter" for L1/L2 - samme mønster som menuens egen
// højreklik-skjul-funktion, se inc/field_visibility.inc.php.
$fv_overrides = get_field_visibility_overrides($conn);
$fv_is_admin  = (($_SESSION['user_role'] ?? '') === 'admin');
$fv_uLev      = (int)($_SESSION['user_level'] ?? 1);

if ($msg) htm_Alert($msg, 'success');
if ($err) htm_Alert($err, 'error');

// NYT: kundekortet viste FØR kun stamdata - intet om kundens økonomiske historik. Genbruger den allerede udtrukne
// get_customer_statement_data (inc/customer_statement.inc.php) i stedet for at genopfinde
// saldo-/forfaldsberegningen endnu en gang et tredje sted.
if ($cust_id > 0) {
    require_once 'inc/customer_statement.inc.php';
    $stmt_data = get_customer_statement_data($conn, $cust_id);
    if ($stmt_data && !empty($stmt_data['invoices'])) {
        // Omsætning = uden moms, i det igangværende regnskabsår (før inkl. moms og pr. kalenderår)
        [$fy_from, $fy_to] = tc_fiscal_year_bounds($conn);
        $revenue_this_year = 0.0;
        $ce_ids = [];
        foreach ($stmt_data['invoices'] as $si) {
            $si_d = substr((string)$si['inv_date'], 0, 10);
            if ($si_d >= $fy_from && $si_d <= $fy_to) $ce_ids[] = (int)$si['inv_id'];
        }
        // (alle årets fakturaer i ét opslag - før to opslag pr. faktura)
        if ($ce_ids) foreach (invoice_dkk_totals_many($conn, 'i.inv_id IN (' . implode(',', $ce_ids) . ')') as $ce_t) $revenue_this_year += $ce_t['excl'];
        $last_inv = end($stmt_data['invoices']);
        $bal_type = $stmt_data['total_outstanding'] > 0.01 ? 'warning' : 'success';

        echo '<div style="max-width:650px; margin:0 auto 15px auto; display:grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap:12px; text-align:center;">';
        foreach ([
            ['@Outstanding Balance', fmt_dk($stmt_data['total_outstanding']) . ' ' . ($global_settings['currency'] ?? 'DKK'), $bal_type],
            ['@Overdue Invoices',    $stmt_data['overdue_invoices'], $stmt_data['overdue_invoices'] > 0 ? 'danger' : 'success'],
            ['@Revenue This Year',   fmt_dk($revenue_this_year) . ' ' . ($global_settings['currency'] ?? 'DKK'), 'primary'],
            ['@Last Invoice',        date(CONF_DATE_FORMAT, strtotime($last_inv['inv_date'])), 'secondary'],
        ] as [$lbl, $val, $type]) {
            echo '<div style="background:var(--bg-panel); padding:12px; border-radius:8px;">';
            echo '<div style="font-size:0.75em; color:var(--text-muted); margin-bottom:4px;">' . lang($lbl) . '</div>';
            echo '<div style="font-size:1.1em; font-weight:bold; color:var(--color-'.$type.');">' . $val . '</div>';
            echo '</div>';
        }
        echo '</div>';
    }
}

echo "<div style='margin: 20px auto; width: fit-content;'>";
htm_Card_(capt: '@Customer Information', wdth: 650, form: 'edit_customer_form');
    echo "<div style='display:flex; width:100%; gap:10px;'>";
        htm_Field(icon: 'fa-id-badge', labl: '@ID', name: 'cust_id_display', valu: $cust_id > 0 ? $cust_id : '-', type: 'view', extr: 'align-center', wdth: '15%');
        htm_Field(icon: 'fa-user', labl: '@Customer Name', name: 'cust_name', valu: $cust['cust_name'], extr: 'align-left', wdth: '85%');
    echo "</div>";
    htm_Field(icon: 'fa-map-marker-alt', labl: '@Address', name: 'cust_address', valu: $cust['cust_address'], type: 'textarea', extr: 'align-left', wdth: '100%');
    
    echo "<div style='display:flex; width:100%; gap:6px; align-items:flex-end;'>";
        echo '<div style="width:33%; display:flex; gap:4px; align-items:flex-end;">';
        echo '<div style="flex:1;">';
        htm_Field(icon: 'fa-id-card', labl: '@' . tc_country_pack('company_id.short', 'CVR'), name: 'cust_cvr', valu: $cust['cust_cvr'], plho: tc_id_example('company_id'), extr: 'align-left onblur="checkCvrDuplicate(this.value, \'customer\', '.$cust_id.')"', wdth: '100%');
        echo '</div>';
        // NYT: slår CVR-nummeret op via cvr_proxy.php (cvrapi.dk) og udfylder navn/adresse/telefon/email
        // automatisk - se cvrLookup nedenfor. "tc-info-fill" (htm_page.lib.php): mørkere tekst/ikon i dark-temaet,
        // hvor var(--color-info) er lysegrå og ellers gør ikonet ulæseligt.
        if (tc_registry() !== null)      // (kun når landepakken har et firmaregister)
        echo '<button type="button" onclick="cvrLookup(this)" class="tc-info-fill" style="flex-shrink:0; margin-bottom:2px; padding:9px 10px; background:var(--color-info); color:var(--text-light); border:none; border-radius:4px; cursor:pointer;" data-hint="'.htmlspecialchars(sprintf(lang('@Look up company name, address, phone and email from the %s'), tc_company_id_label())).'"><i class="fa-solid fa-magnifying-glass"></i></button>';
        echo '</div>';
        htm_Field(icon: 'fa-phone', labl: '@Phone', name: 'cust_phone', valu: $cust['cust_phone'], extr: 'align-left', wdth: '33%');
        htm_Field(icon: 'fa-calendar-check', labl: '@Payment Days', name: 'cust_payment_days', valu: $cust['cust_payment_days'], type: 'number', extr: 'min="0" align-left', wdth: '34%');
    echo "</div>";
    // NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): advarer - ikke
    // blokerende - hvis CVR-nummeret allerede er registreret på en ANDEN
    // kunde eller leverandør. Se cvr_duplicate_check.php for baggrunden.
    echo '<div id="cvr_dup_warning" style="display:none; margin:8px 0; padding:8px 12px; background:var(--bg-panel); border-left:4px solid var(--color-warning); border-radius:4px; font-size:0.85em;"></div>';
    
    echo "<div style='display:flex; width:100%;'>";
        htm_Field(icon: 'fa-envelope', labl: '@Email', name: 'cust_email', valu: $cust['cust_email'], type: 'email', extr: 'align-left', wdth: '50%');
        htm_Field(icon: 'fa-user-tie', labl: '@Contact Person', name: 'cust_contact_person', valu: $cust['cust_contact_person'], extr: 'align-left', wdth: '50%');
    echo "</div>";
    
    htm_Field(icon: 'fa-sticky-note', labl: '@Notes', name: 'cust_notes', valu: $cust['cust_notes'], type: 'textarea', extr: 'align-left', wdth: '100%');

    // NYT: valgfrit fakturasprog - stille degraderet hvis migrationen ikke er kørt endnu. Bruges af
    // invoice_view.php til at vise/sende selve faktura-papiret på kundens sprog, uden at påvirke bogholderens egen
    // session/UI-sprog (.
    $has_language_col_disp = db_has_column($conn, 'customers', 'cust_language');
    // NYT: valgfri kreditgrænse - der findes allerede en advarsel om FORFALDEN saldo ved fakturaoprettelse
    // (customer_balance_check.php), men ingen grænse for den samlede udestående saldo. Tomt felt = ingen grænse
    // sat (viser ingen advarsel, uanset saldo) - kun vist hvis migrationen er kørt.
    $show_credit_limit_field = db_has_column($conn, 'customers', 'credit_limit');

    // Fakturasprog og Kreditgrænse deler linje. Fakturalayout kun når migreret (inc/invoice_layouts.inc.php).
    require_once 'inc/invoice_layouts.inc.php';
    $show_layout_field = il_ready($conn);
    $show_ean_field = db_has_column($conn, 'customers', 'cust_ean');
    if ($has_language_col_disp || $show_credit_limit_field || $show_layout_field || $show_ean_field) {
        echo "<div style='display:flex; gap:15px; align-items:flex-start; flex-wrap:wrap;'>";
    }
    if ($has_language_col_disp) {
        render_hideable_field($fv_overrides, 'customer_edit.cust_language', $fv_is_admin, $fv_uLev, function() use ($cust) {
            $lang_json = ['language' => tc_lang_meta()];
            $lang_opts = ['' => lang('@Use system default')];
            if ($lang_json && isset($lang_json['language'])) {
                foreach ($lang_json['language'] as $l) { $lang_opts[$l['code']] = $l['name'] ?? $l['code']; }
            }
            htm_Field(
                icon: 'fa-language',
                labl: '@Invoice Language',
                name: 'cust_language',
                valu: $cust['cust_language'] ?? '',
                type: 'sele',
                opti: $lang_opts,
                wdth: '260px',
                hint: '@The invoice document (view/print/PDF/email) will be shown in this language instead of your own, when set.'
            );
        }, true); // has_own_box: htm_Field() tegner allerede sin egen fieldset-kant
    }
    if ($show_layout_field) {
        render_hideable_field($fv_overrides, 'customer_edit.cust_layout_id', $fv_is_admin, $fv_uLev, function() use ($cust, $conn) {
            $il_opts = ['' => lang('@Use the default layout')];
            foreach (il_list($conn) as $lid => $l) $il_opts[$lid] = $l['name'] . ((int)$l['is_default'] === 1 ? ' ★' : '');
            htm_Field(
                icon: 'fa-table-cells-large',
                labl: '@Invoice Layout',
                name: 'cust_layout_id',
                valu: (string)($cust['cust_layout_id'] ?? ''),
                type: 'sele',
                opti: $il_opts,
                wdth: '260px',
                hint: '@The layout of the invoices of this customer (view/print/PDF/email), unless an invoice has its own. Layouts are made in Design Mode on the invoice.'
            );
        }, true); // has_own_box: htm_Field() tegner allerede sin egen fieldset-kant
    }
    if (db_has_column($conn, 'customers', 'cust_vat_id')) {
        // Land og momsnummer: tomt land = virksomhedens eget land. Momsnummeret skal med ved EU-salg uden moms.
        render_hideable_field($fv_overrides, 'customer_edit.cust_country', $fv_is_admin, $fv_uLev, function() use ($cust, $conn, $cust_id) {
            $c_opts = ['' => '-- ' . lang('@Same as the company') . ' --'];
            foreach (tc_country_codes() as $iso => $nm) $c_opts[$iso] = $iso . ' - ' . lang($nm);
            echo '<div style="display:flex; gap:6px; width:100%;">';
            htm_Field(icon: 'fa-globe', labl: '@Country', name: 'cust_country', valu: (string)($cust['cust_country'] ?? ''), type: 'sele', opti: $c_opts, wdth: '40%',
                hint: '@Only needed for customers abroad - used for EU sales without VAT, the VAT return and e-invoices.');
            htm_Field(icon: 'fa-receipt', labl: '@VAT Number', name: 'cust_vat_id', valu: (string)($cust['cust_vat_id'] ?? ''), extr: 'align-left maxlength="20"', wdth: '60%',
                plho: 'SE556677889901', hint: '@The VAT number with country code. A business customer in another EU country must have one before you can invoice without VAT (reverse charge).');
            echo '</div>';
            require_once 'inc/vies.inc.php';
            htm_vies_button($conn, 'cust_vat_id', 'customers', (int)$cust_id);
            if (db_has_column($conn, 'customers', 'cust_peppol_id')) {
                htm_Field(icon: 'fa-network-wired', labl: '@Peppol ID', name: 'cust_peppol_id', valu: (string)($cust['cust_peppol_id'] ?? ''), extr: 'align-left maxlength="60"', wdth: '60%',
                    plho: '0184:12345678', hint: '@Address of the customer in the Peppol e-invoice network: a 4-digit scheme and the ID (0184 = Danish CVR, 0088 = EAN/GLN, 0007 = Swedish org. no., 0192 = Norwegian org. no.). Leave empty if it is the EAN or Danish CVR number.');
            }
        }, true);
    }
    if ($show_ean_field) {
        render_hideable_field($fv_overrides, 'customer_edit.cust_ean', $fv_is_admin, $fv_uLev, function() use ($cust) {
            htm_Field(icon: 'fa-barcode', labl: '@EAN Number', name: 'cust_ean', valu: (string)($cust['cust_ean'] ?? ''),
                extr: 'align-left inputmode="numeric" maxlength="17"', wdth: '260px', plho: '5790000000000',
                hint: '@Public authorities receive e-invoices (OIOUBL) on their 13-digit EAN location number. Leave empty for private customers - the e-invoice then goes to the CVR number.');
        }, true); // has_own_box: htm_Field() tegner allerede sin egen fieldset-kant
    }
    // Kan kunden modtage e-faktura via Nemhandel? (opslag på EAN, ellers CVR - inc/nemhandel.inc.php)
    if ($cust_id > 0) {
        require_once __DIR__ . '/inc/nemhandel.inc.php';
        echo htm_nemhandel_status($cust_id, 'display:block; margin:-4px 0 8px 4px;');
    }
    if ($show_credit_limit_field) {
        render_hideable_field($fv_overrides, 'customer_edit.credit_limit', $fv_is_admin, $fv_uLev, function() use ($cust) {
            htm_Field(icon: 'fa-shield-halved', labl: '@Credit Limit', name: 'credit_limit',
                valu: isset($cust['credit_limit']) && $cust['credit_limit'] !== null && $cust['credit_limit'] !== ''
                    ? fmt_dk_input((float)$cust['credit_limit']) : '',
                extr: 'align-left', wdth: '260px',
                hint: '@Optional. Warns when creating a new invoice would push this customer\'s total outstanding balance above this amount. Leave empty for no limit.');
        }, true); // has_own_box: htm_Field() tegner allerede sin egen fieldset-kant
    }
    if ($has_language_col_disp || $show_credit_limit_field || $show_layout_field || $show_ean_field) {
        echo "</div>";
    }

    // NYT: fravalg af automatiske rykkere - relevant for følsomme kunderelationer, hvor bogholderen hellere vil
    // rykke manuelt/telefonisk. Kun vist hvis migrationen er kørt.
    $show_no_rem_field = db_has_column($conn, 'customers', 'cust_no_reminders');
    if ($show_no_rem_field) {
        // Fieldset + legend skrevet her, fordi htm_Field ikke har type 'checkbox' - så feltet har et navn som de andre.
        render_hideable_field($fv_overrides, 'customer_edit.cust_no_reminders', $fv_is_admin, $fv_uLev, function() use ($cust) {
            echo '<div style="display:inline-block; width:260px; min-width:0;">'
                . '<fieldset style="border-radius:8px; margin:2px; border:1px solid var(--border-fieldset); background-color: var(--bg-card); min-width:0; box-sizing:border-box; padding:5px 10px;">'
                . '<legend style="font-size:0.85rem; padding:2px 5px; color:var(--text-muted); margin:0; text-align:left;"><i class="fa fa-bell-slash" style="margin-right:5px; color: var(--color-primary);"></i> ' . lang('@Overdue Reminders') . '</legend>'
                . '<label style="display:flex; align-items:center; gap:8px; margin:2px 0; cursor:pointer; font-size:0.9em;">'
                . '<input type="checkbox" name="cust_no_reminders" value="1" ' . (!empty($cust['cust_no_reminders']) ? 'checked' : '') . ' style="width:16px; height:16px; flex-shrink:0;">'
                . '<span>' . lang('@Exclude this customer from automatic payment reminders') . '</span>'
                . '</label>'
                . '</fieldset>'
                . '</div>';
        }, true); // has_own_box: tegner nu selv sin fieldset-kant, ligesom de andre felter
    }

    echo "<div style='display:flex; gap:10px; margin-top:20px; border-top:1px solid #eee; padding-top:20px;'>";
        htm_Button(icon: 'fa-save', labl: '@Save Changes', type: 'success', link: '', styl: 'flex:2;', attr: 'onclick="document.getElementById(\'edit_customer_form\').submit();" data-hint="'.lang('@Save this customer').'"');

        if ($cust_id > 0) {
            htm_Button(icon: 'fa-file-invoice-dollar', labl: '@Account Statement', type: 'info', link: 'customer_statement.php?id='.$cust_id, styl: 'flex:1;', attr: 'data-hint="'.lang('@View this customer\'s invoice and payment history').'"');
        }
        // NYT (bruger-anmodet, "kan bogholderen ønske sig mere", runde 28):
        // direkte link til netop DENNE kundes historik.
        if ($cust_id > 0 && ($_SESSION['user_role'] ?? '') === 'admin') {
            htm_Button(icon: 'fa-clock-rotate-left', labl: '@View History', type: 'secondary', link: 'audit_log.php?table_name=customers&row_id='.$cust_id, styl: 'flex:1;', attr: 'data-hint="'.lang('@See who created or edited this customer').'"');
        }

        // Erstattet htm_Button+confirmDelete()-JS med htm_ConfirmLink, som
        // escaper bekræftelsesteksten korrekt centralt i php2htm.lib.php.
        if ($cust_id > 0) {
            htm_ConfirmLink(
                icon: 'fa-trash',
                labl: '@Delete',
                link: 'customer_edit.php?id='.$cust_id.'&del='.$cust_id,
                mess: '@Delete this customer? It is moved to the trash bin, where it can be restored.',      // (sletningen er en blødsletning - "kan ikke fortrydes" var forkert)
                type: 'danger',
                styl: 'flex:1; text-align:center;',
                attr: 'data-hint="'.lang('@Delete this customer - only possible if no invoices or projects are linked').'"'
            );
        }

        htm_Button(icon: 'fa-arrow-left', labl: '@Back', type: 'secondary', link: 'sales_hub.php', styl: 'flex:1;', attr: 'data-hint="'.lang('@Return to the sales hub without saving').'"');
    echo "</div>";
    
htm_Card_end();

// NYT: kunden havde kun ét fladt sæt kontaktfelter (cust_contact_person/cust_email/cust_phone) ovenfor - en kunde
// med fx en separat fakturamodtager og en anden daglig kontaktperson kunne ikke registreres. Kun for allerede
// oprettede kunder (en kontaktperson skal knyttes til et rigtigt cust_id).
if ($cust_id > 0) {
    $has_contacts_table = db_has_table($conn, 'customer_contacts');
    if ($has_contacts_table) {
        echo '<div id="contacts" style="margin-top:20px;">';
        htm_Card_(capt: '@Contact Persons', wdth: 650);
        htm_Note(lang('@Use this for a customer with more than one relevant contact - e.g. a separate invoice recipient and a general contact person.'), 'font-size:12px; margin-top:0;');

        $res_contacts = DB::query($conn, "SELECT * FROM customer_contacts WHERE cust_id = $cust_id ORDER BY contact_id ASC");
        $has_any_contact = false;
        if ($res_contacts) {
            while ($cc = DB::fetch_assoc($res_contacts)) {
                $has_any_contact = true;
                echo '<div style="display:flex; gap:10px; align-items:center; padding:8px 0; border-bottom:1px solid var(--border-color); flex-wrap:wrap;">';
                echo '<div style="flex:1; min-width:150px;"><strong>' . htmlspecialchars($cc['contact_name'] ?: '-') . '</strong>';
                if (!empty($cc['contact_note'])) echo ' <span style="color:var(--text-muted); font-size:11px;">(' . htmlspecialchars($cc['contact_note']) . ')</span>';
                echo '</div>';
                echo '<div style="flex:1; min-width:150px; font-size:13px; color:var(--text-main);">' . htmlspecialchars($cc['contact_email'] ?: '-') . '</div>';
                echo '<div style="width:120px; font-size:13px; color:var(--text-main);">' . htmlspecialchars($cc['contact_phone'] ?: '-') . '</div>';
                echo '<form method="post" action="customer_contact_action.php" style="margin:0;" onsubmit="' . htm_confirm_js('@Are you sure?') . '">'
                    . csrf_field(false)
                    . '<input type="hidden" name="action" value="delete">'
                    . '<input type="hidden" name="cust_id" value="' . $cust_id . '">'
                    . '<input type="hidden" name="contact_id" value="' . (int)$cc['contact_id'] . '">'
                    . '<button type="submit" style="background:transparent; border:none; color:var(--color-danger); cursor:pointer; font-size:16px;" data-hint="' . htmlspecialchars(lang('@Delete this contact')) . '"><i class="fa fa-trash"></i></button></form>';
                echo '</div>';
            }
        }
        if (!$has_any_contact) {
            htm_Note(lang('@No contact persons added yet.'));
        }

        echo '<form method="post" action="customer_contact_action.php" style="display:flex; gap:8px; align-items:flex-end; margin-top:15px; flex-wrap:wrap;">';
        csrf_field();
        echo '<input type="hidden" name="action" value="add">';
        echo '<input type="hidden" name="cust_id" value="' . $cust_id . '">';
        echo '<div><label style="font-size:11px; color:var(--text-muted); display:block;">' . lang('@Name') . '</label><input type="text" name="contact_name" maxlength="200" style="padding:6px; width:150px;"></div>';
        echo '<div><label style="font-size:11px; color:var(--text-muted); display:block;">' . lang('@Email') . '</label><input type="email" name="contact_email" maxlength="200" style="padding:6px; width:170px;"></div>';
        echo '<div><label style="font-size:11px; color:var(--text-muted); display:block;">' . lang('@Phone') . '</label><input type="text" name="contact_phone" maxlength="50" style="padding:6px; width:100px;"></div>';
        echo '<div><label style="font-size:11px; color:var(--text-muted); display:block;">' . lang('@Role/Note') . '</label><input type="text" name="contact_note" maxlength="200" placeholder="' . htmlspecialchars(lang('@e.g. Invoicing')) . '" style="padding:6px; width:130px;"></div>';
        echo '<button type="submit" class="btn-success" style="padding:8px 16px;">' . lang('@Add Contact') . '</button>';
        echo '</form>';

        htm_Card_end();
        echo '</div>';
    }
}

echo "</div>";
?>
<script>
// NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): kalder
// cvr_duplicate_check.php ved blur på CVR-feltet - advarer, blokerer ikke,
// se dens egen header for baggrunden.
function checkCvrDuplicate(cvrRaw, type, excludeId) {
    var box = document.getElementById('cvr_dup_warning');
    if (!box) return;
    var cvr = (cvrRaw || '').replace(/\D/g, '');
    if (cvr.length < 6) { box.style.display = 'none'; return; }
    var params = new URLSearchParams({ type: type, cvr: cvr, exclude_id: excludeId || 0 });
    fetch('cvr_duplicate_check.php?' + params.toString())
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.duplicate && data.matches && data.matches.length > 0) {
                // (navnene sættes som tekst - kun "<" blev erstattet, så fx "&amp;" i et navn blev vist som "&")
                var names = data.matches.map(function(m) { return m.name; }).join(', ');
                box.innerHTML = '<i class="fa-solid fa-triangle-exclamation" style="color:var(--text-warning);"></i> ';
                box.appendChild(document.createTextNode(<?php echo json_encode(sprintf(lang('@This %s is already registered on:'), tc_company_id_label())); ?> + ' '));
                var st = document.createElement('strong');  st.textContent = names;  box.appendChild(st);  box.appendChild(document.createTextNode('.'));
                box.style.display = 'block';
            } else {
                box.style.display = 'none';
            }
        })
        .catch(function() { box.style.display = 'none'; });
}
// NYT (bruger-anmodet, CVR-opslag): kalder cvr_proxy.php (cvrapi.dk) og
// udfylder navn/adresse (altid - det er selve formålet med et klik her) samt
// telefon/email (kun hvis de endnu er tomme, så et allerede udfyldt,
// kundespecifikt kontaktfelt ikke tavst overskrives af CVR-registrets
// officielle stamdata).
function cvrLookup(btn) {
    var cvrField = document.querySelector('[name="cust_cvr"]');
    var cvr = (cvrField.value || '').replace(/\D/g, '');
    if (cvr.length !== <?= tc_company_id_digits() ?>) {
        sysAlert(<?php echo json_encode(sprintf(lang('@Please enter a valid %s first.'), tc_company_id_label())); ?>);
        return;
    }
    var icon = btn.querySelector('i');
    var origClass = icon.className;
    icon.className = 'fa-solid fa-spinner fa-spin';
    btn.disabled = true;

    fetch('cvr_proxy.php?cvr=' + cvr)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success) {
                sysAlert(data.error || <?php echo json_encode(lang('@The company register lookup failed.')); ?>);
                return;
            }
            var nameField  = document.querySelector('[name="cust_name"]');
            var addrField  = document.querySelector('[name="cust_address"]');
            var phoneField = document.querySelector('[name="cust_phone"]');
            var emailField = document.querySelector('[name="cust_email"]');
            if (nameField && data.name) nameField.value = data.name;
            if (addrField && data.address) addrField.value = data.address;
            if (phoneField && !phoneField.value && data.phone) phoneField.value = data.phone;
            if (emailField && !emailField.value && data.email) emailField.value = data.email;
        })
        .catch(function() {
            sysAlert(<?php echo json_encode(lang('@Could not reach the company register.')); ?>);
        })
        .finally(function() {
            icon.className = origClass;
            btn.disabled = false;
        });
}
</script>
<?php
htm_Footer();
ob_end_flush();
?>
