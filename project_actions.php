<?php # /project_actions.php v:1.4.3 d:2026-11-30 i:evs
# v1.4.0: 4 fund ved en projekt-gennemgang - se [[project-bugs-review]]:
# (2) proj_no havde ingen dublet-kontrol, (3) delete_project nulstillede kun
# 4 af 7 tabeller med en proj_id-kolonne, (4) toggle_module manglede upsert
# og fejlede tavst hvis module_projects-nøglen ikke fandtes endnu.
# logger nu projektsletning til revisionssporet
# v1.3.0: rettet en åben omdirigering - return_to gik før direkte fra POST
# til header(Location:) uden validering, kunne pege et vilkårligt eksternt
# site. Tillader nu kun en lokal, relativ sti. Projekt-/kundefunktions-gennemgang.
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/audit.inc.php';

// Runtime-tjek for tabeller der kun findes efter deres egen db-setup/
// migrate_*.php er kørt - samme "stille degradering hvis ikke migreret
// endnu"-mønster som resten af appen (se fx aging_report.php).
function pa_table_exists($conn, $name) {
    return db_has_table($conn, (string)$name);
}

$action = $_GET['action'] ?? '';

switch ($action) {

    case 'create_project':
        $proj_no   = DB::escape($conn, trim($_POST['proj_no'] ?? ''));
        $cust_id   = (int)($_POST['cust_id'] ?? 0);
        $start     = DB::escape($conn, $_POST['proj_start'] ?? '');
        $stop      = DB::escape($conn, $_POST['proj_stop']  ?? '');
        $desc      = DB::escape($conn, $_POST['proj_description'] ?? '');
        $concept   = DB::escape($conn, $_POST['proj_concept'] ?? '');
        $is_active = (int)($_POST['is_active'] ?? 1);

        if (empty($proj_no)) {
            redirect('project_edit.php?id=0', '@Project Code is required', 'error');
        }
        // Start/slut blev ikke kontrolleret - "2026-02-31" og en slutdato før starten blev gemt
        if (($start !== '' && !tc_is_date($start)) || ($stop !== '' && !tc_is_date($stop))) redirect('project_edit.php?id=0', '@Please enter a valid date.', 'error');
        if ($start !== '' && $stop !== '' && $stop < $start) redirect('project_edit.php?id=0', '@The end date cannot be before the start date.', 'error');
        $is_active = $is_active ? 1 : 0;
        // proj_no skal være unik - det er sådan et projekt genkendes i resten af appen.
        if (DB::num_rows(DB::query($conn, "SELECT proj_id FROM projects WHERE proj_no = '$proj_no'")) > 0) {
            redirect('project_edit.php?id=0', '@This project code is already in use by another project.', 'error');
        }

        $start_sql   = $start   ? "'$start'"   : 'NULL';
        $stop_sql    = $stop    ? "'$stop'"    : 'NULL';
        if ($cust_id !== 0 && !tc_customer_ok($conn, $cust_id, $cust_id)) redirect('project_edit.php?id=0', '@Please choose a customer from the list.', 'error');
        $cust_sql    = $cust_id ? $cust_id     : 'NULL';

        $pa_ok = DB::query($conn, "INSERT INTO projects
            (proj_no, cust_id, proj_start, proj_stop, proj_description, proj_concept, is_active)
            VALUES ('$proj_no', $cust_sql, $start_sql, $stop_sql, '$desc', '$concept', $is_active)");

        $new_id = $pa_ok ? DB::insert_id($conn) : 0;
        // (en fejlet oprettelse gav før "Projekt oprettet" og en tom projektside)
        if ($new_id <= 0) redirect('project_edit.php?id=0', lang('@Error saving to database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
        redirect("project_view.php?id=$new_id", '@Project created');

    case 'update_project':
        $proj_id   = (int)($_POST['proj_id'] ?? 0);
        $proj_no   = DB::escape($conn, trim($_POST['proj_no'] ?? ''));
        $cust_id   = (int)($_POST['cust_id'] ?? 0);
        $start     = DB::escape($conn, $_POST['proj_start'] ?? '');
        $stop      = DB::escape($conn, $_POST['proj_stop']  ?? '');
        $desc      = DB::escape($conn, $_POST['proj_description'] ?? '');
        $concept   = DB::escape($conn, $_POST['proj_concept'] ?? '');
        $is_active = (int)($_POST['is_active'] ?? 1);

        if ($proj_id <= 0 || empty($proj_no)) {
            redirect("project_edit.php?id=$proj_id", '@Project Code is required', 'error');
        }
        // Start/slut blev ikke kontrolleret - "2026-02-31" og en slutdato før starten blev gemt
        if (($start !== '' && !tc_is_date($start)) || ($stop !== '' && !tc_is_date($stop))) redirect('project_edit.php?id=' . $proj_id, '@Please enter a valid date.', 'error');
        if ($start !== '' && $stop !== '' && $stop < $start) redirect('project_edit.php?id=' . $proj_id, '@The end date cannot be before the start date.', 'error');
        $is_active = $is_active ? 1 : 0;
        // Samme dublet-tjek som create_project, men udelukker projektets egen
        // række (ellers ville "gem uden at ændre koden" altid fejle).
        if (DB::num_rows(DB::query($conn, "SELECT proj_id FROM projects WHERE proj_no = '$proj_no' AND proj_id != $proj_id")) > 0) {
            redirect("project_edit.php?id=$proj_id", '@This project code is already in use by another project.', 'error');
        }

        $start_sql = $start   ? "'$start'"   : 'NULL';
        $stop_sql  = $stop    ? "'$stop'"    : 'NULL';
        if ($cust_id !== 0 && !tc_customer_ok($conn, $cust_id, $cust_id)) redirect("project_edit.php?id=$proj_id", '@Please choose a customer from the list.', 'error');
        $cust_sql  = $cust_id ? $cust_id     : 'NULL';

        $pa_before = DB::fetch_assoc(DB::query($conn, "SELECT * FROM projects WHERE proj_id = $proj_id"));
        if (!$pa_before) redirect('project_view.php', '@Not found - it may already have been deleted.', 'error');
        // (resultatet blev ikke tjekket - en afvist gemning gav "gemt"; og ændringen af fx kunden stod ikke i revisionssporet)
        $pa_upd = DB::query($conn, "UPDATE projects SET
            proj_no = '$proj_no',
            cust_id = $cust_sql,
            proj_start = $start_sql,
            proj_stop  = $stop_sql,
            proj_description = '$desc',
            proj_concept = '$concept',
            is_active = $is_active
            WHERE proj_id = $proj_id");
        if (!$pa_upd) redirect("project_edit.php?id=$proj_id", lang('@Error saving to database:') . ' ' . htmlspecialchars((string)DB::error($conn)), 'error');
        $pa_after = DB::fetch_assoc(DB::query($conn, "SELECT * FROM projects WHERE proj_id = $proj_id"));
        if ($pa_after && $pa_before != $pa_after) log_action($conn, 'UPDATE_PROJECT', 'projects', $proj_id, array_diff_assoc($pa_before, $pa_after), array_diff_assoc($pa_after, $pa_before));

        redirect("project_view.php?id=$proj_id", '@Changes saved successfully');

    case 'delete_project':
        $proj_id = (int)($_GET['id'] ?? 0);
        if ($proj_id > 0) {
            // Hent projektets data FØR sletning, til revisionssporet.
            $old_res = DB::query($conn, "SELECT proj_id, proj_no, cust_id FROM projects WHERE proj_id = $proj_id");
            $old_row = $old_res ? DB::fetch_assoc($old_res) : null;
            if (!$old_row) redirect('project_view.php', '@Not found - it may already have been deleted.', 'error');

            // Et projekt med bogførte fakturaer, udgifter eller posteringer afsluttes (Aktiv: nej) i stedet for at blive
            // slettet - projektregnskabet skal kunne dokumenteres. Kun et ubrugt projekt slettes.
            $pa_used = (int)(DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM invoices WHERE proj_id = $proj_id AND LOWER(inv_status) <> 'draft'"))[0] ?? 0)
                     + (int)(DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM (" . expense_parts_sql($conn) . ") ep WHERE part_proj = $proj_id AND voucher_no IS NOT NULL"))[0] ?? 0)      // (også en linje i en delt udgift)
                     + (int)(DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM journal WHERE proj_id = $proj_id"))[0] ?? 0)
                     // (også en bogført faktura med projektet på en LINJE)
                     + (int)(DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM invoice_lines il JOIN invoices i ON i.inv_id = il.inv_id
                                                              WHERE il.proj_id = $proj_id AND LOWER(i.inv_status) <> 'draft'"))[0] ?? 0);
            if (pa_table_exists($conn, 'time_entries')) {
                $pa_used += (int)(DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM time_entries WHERE proj_id = $proj_id AND is_billable = 1 AND is_invoiced = 0"))[0] ?? 0);
            }
            if ($pa_used > 0) {
                redirect("project_edit.php?id=$proj_id", '@This project has posted invoices, expenses or entries, or hours not yet invoiced, and cannot be deleted - set it to inactive instead.', 'error');
            }
            // Alt i én transaktion: fejlede sletningen til sidst, stod referencerne nulstillet, men projektet fandtes stadig
            DB::begin_transaction($conn);
            if (pa_table_exists($conn, 'recurring_expenses')) {      // (manglede i listen herunder)
                DB::query($conn, "UPDATE recurring_expenses SET proj_id = NULL WHERE proj_id = $proj_id");
            }
            // (medarbejderens standardprojekt og periodiseringer manglede - nye lønbilag og månedsandele blev bogført på et
            // projekt der ikke fandtes)
            foreach (['employees', 'payslips', 'accruals'] as $pa_t) {
                if (pa_table_exists($conn, $pa_t) && db_has_column($conn, $pa_t, 'proj_id')) DB::query($conn, "UPDATE $pa_t SET proj_id = NULL WHERE proj_id = $proj_id");
            }

            // Nulstil proj_id-referencer i alle tabeller med en proj_id-kolonne i stedet for at slette data. time_entries får
            // is_billable=0 - uden projekt er der ingen kunde at fakturere til.
            DB::query($conn, "UPDATE invoices                SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE invoice_lines           SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE expenses                SET proj_id = NULL WHERE proj_id = $proj_id");
            if (db_has_column($conn, 'expense_lines', 'proj_id')) DB::query($conn, "UPDATE expense_lines SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE journal                 SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE recurring_invoices       SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE recurring_invoice_lines  SET proj_id = NULL WHERE proj_id = $proj_id");
            DB::query($conn, "UPDATE transactions             SET proj_id = NULL WHERE proj_id = $proj_id");
            if (pa_table_exists($conn, 'fixed_assets')) {
                DB::query($conn, "UPDATE fixed_assets SET proj_id = NULL WHERE proj_id = $proj_id");
            }
            if (pa_table_exists($conn, 'quotes')) {
                DB::query($conn, "UPDATE quotes       SET proj_id = NULL WHERE proj_id = $proj_id");
                DB::query($conn, "UPDATE quote_lines  SET proj_id = NULL WHERE proj_id = $proj_id");
            }
            if (pa_table_exists($conn, 'time_entries')) {
                DB::query($conn, "UPDATE time_entries SET proj_id = NULL, is_billable = 0 WHERE proj_id = $proj_id");
            }
            if (!DB::query($conn, "DELETE FROM projects WHERE proj_id = $proj_id")) {
                $pa_err = (string)DB::error($conn);  DB::rollback($conn);
                redirect("project_edit.php?id=$proj_id", lang('@Error saving to database:') . ' ' . htmlspecialchars($pa_err), 'error');
            }
            log_action($conn, 'DELETE_PROJECT', 'projects', $proj_id, $old_row, null);
            DB::commit($conn);
        }
        redirect('project_view.php', '@Project deleted');

    case 'toggle_module':
        // Et regnskabsvalg (som de andre moduler i firmaindstillingerne, niveau 3) - enhver bruger kunne slå
        // projektmodulet til og fra for hele regnskabet
        if ((int)($_SESSION['user_level'] ?? 0) < 3) redirect('project_view.php', '@Access denied', 'error');
        // Slå projekt-modulet til/fra fra settings-siden
        $val = ($_POST['module_projects'] ?? '0') === '1' ? '1' : '0';
        setting_set($conn, 'module_projects', $val);
        // Åben omdirigering rettet: return_to kom FØR ukontrolleret fra POST
        // og blev sendt direkte til header(Location:) - en manipuleret
        // formular kunne sende brugeren videre til et hvilket som helst
        // eksternt site (fx phishing) efter en tilsyneladende tillidsfuld
        // handling. Tillader nu kun en lokal, relativ sti (samme mønster
        // browseres egen "åben omdirigering"-beskyttelse bruger: skal starte
        // med bogstav/tal, aldrig med "//" eller indeholde "://").
        $return_to = $_POST['return_to'] ?? 'project_view.php';
        if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_\-./?=&]*$#', $return_to) || str_starts_with($return_to, '//')) {
            $return_to = 'project_view.php';
        }
        redirect($return_to);

    default:
        redirect("project_view.php");
}
?>
