<?php # /bank_import_process.php v:1.3.3 d:2026-12-02 i:evs
# Trin 2 af CSV-bankimport (kaldes fra bank_import_step1.php's formular):
# læser den uploadede CSV-fil linje for linje efter den valgte kolonne-
# mapping og indsætter rækkerne i bank_statement_temp, klar til afstemning
# i reconcile_list.php. file_path skal (efter realpath) ligge inden for
# uploads/, hvor step 1 altid gemmer sine egne uploads - forhindrer at det
# skjulte POST-felt bruges til at læse/slette vilkårlige filer på serveren.
# En dato der ikke kan parses falder ikke stille tilbage til dagens dato -
# den markeres tydeligt i tekstfeltet og tælles som advarsel (msg=imported&
# date_warnings=N).
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // KRITISK: file_path kom ukontrolleret fra et skjult POST-felt (sat af
    // bank_import_step1.php, men intet forhindrer klienten i selv at ændre
    // værdien før step 2 sendes) og blev brugt direkte i fopen()/unlink() -
    // "file_path=inc/env.ini" ville læse hele hemmeligheds-filen linje for
    // linje ind i bank_statement_temp (synlig bagefter via reconcile_list.php)
    // OG SÅ SLETTE inc/env.ini via @unlink() nedenfor. Samme sårbarhedsklasse
    // som depot_file_path i expense_edit.php (scanner-/OCR-gennemgangen) -
    // kræver nu at den kanoniske sti (realpath) reelt ligger inden for
    // uploads/, hvor bank_import_step1.php altid gemmer sine egne uploads.
    $upload_base = realpath(__DIR__ . '/uploads');
    $candidate   = realpath(__DIR__ . '/' . ($_POST['file_path'] ?? ''));
    $file_path   = ($upload_base && $candidate && strpos($candidate, $upload_base . DIRECTORY_SEPARATOR) === 0)
        ? $candidate : null;
    $delimiter = in_array($_POST['delimiter'] ?? ',', [',', ';', "\t", '|'], true) ? $_POST['delimiter'] : ',';      // (fgetcsv kræver ét tegn - ellers en fatal fejl)
    // Et manglende map[] behandles som tomt (kontrollen nedenfor afviser det).
    $mapping   = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];
    // Kilden: 'bank' eller en gebyrregels navn (valget i bank_import_step1.php) - alt andet er 'bank'
    $source    = (string)($_POST['import_source'] ?? 'bank');
    if ($source === '' || strlen($source) > 50 || !array_key_exists('fee_rule_' . $source, get_settings($conn))) $source = 'bank';
    $source    = DB::real_escape_string($conn, $source);
    // Bankkontoen udtoget hører til (bank_import_step1.php) - kun en eksisterende bankkonto; ellers NULL = standard-bankkontoen
    $imp_acc   = (int)($_POST['import_acc'] ?? 0);
    if ($imp_acc > 0 && !DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = $imp_acc AND acc_type = 'bank'"))) $imp_acc = 0;
    $imp_acc_sql = $imp_acc > 0 ? (string)$imp_acc : 'NULL';

    // Uden dato- og beløbskolonne ville alle linjer få dags dato og 0 kr.
    if (!in_array('trans_date', $mapping, true) || !array_intersect(['amount', 'net_amount'], $mapping)) {
        redirect('bank_import_step1.php', '@Choose which column holds the date and which holds the amount before importing.', 'error');
    }
    if (!$file_path || !file_exists($file_path)) {
        redirect('bank_import_step1.php', '@Error: File not found', 'error');      // (var en hvid side)
    }
    // Et udfyldt profilnavn gemmes også, når der importeres (samme format som "Gem kun profil" i bank_import_step1.php) -
    // før blev navnet stille ignoreret, og kun knappen, der ikke importerer, gemte profilen
    $bi_profile = strtolower(trim((string)($_POST['profile_name'] ?? '')));
    if ($bi_profile !== '') {
        setting_set($conn, 'import_profile_' . $bi_profile, json_encode(['col_date' => (string)($_POST['col_date'] ?? ''), 'col_text' => (string)($_POST['col_text'] ?? ''),
            'col_amount' => (string)($_POST['col_amount'] ?? ''), 'skip_lines' => (string)($_POST['skip_lines'] ?? '1')]));
    }

    $handle = fopen($file_path, "r");
    $importCount = 0;
    $dateWarnCount = 0;
    $emptyCount = 0;
    // NYT: dublet-tjekket nedenfor fandtes allerede (samme dato+tekst+beløb importeres ikke to gange), men var
    // STUMT - genimporterer man ved en fejl den samme periode, ser man bare et lavere antal importerede rækker end
    // forventet, uden nogen forklaring på hvorfor, hvilket let ligner en fejl i stedet for at være den beskyttelse
    // der reelt virkede. Tælles nu og vises i succesbeskeden på reconcile_list.php.
    $duplicateCount = 0;
    $seen_in_file = [];       // dato|tekst|beløb => antal gange set i DENNE fil (se dublet-tjekket nedenfor)

    // Brugerens "Spring linjer over" (fx en linje med kontonummer før kolonneoverskrifterne).
    $skip_lines = max(0, (int)($_POST['skip_lines'] ?? 1));
    for ($i = 0; $i < $skip_lines; $i++) {
        if (fgetcsv($handle, 0, $delimiter, '"', '') === false) break;
    }

    // Mange danske banker eksporterer Windows-1252: BOM fjernes, og felter der ikke er gyldig UTF-8, omkodes.
    $bom_done = false;
    // Længde 0 = ubegrænset, så en lang posteringstekst ikke deles i to linjer.
    while (($data = fgetcsv($handle, 0, $delimiter, '"', '')) !== FALSE) {
        if (!$bom_done && isset($data[0])) { $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$data[0]);  $bom_done = true; }
        foreach ($data as $di => $dv) {
            if ($dv !== null && !mb_check_encoding((string)$dv, 'UTF-8')) $data[$di] = mb_convert_encoding((string)$dv, 'UTF-8', 'Windows-1252');
        }
        // En helt tom linje (typisk sidst i bankens fil; fgetcsv giver [null]) er ingen transaktion - før blev den til 0 kr. med dagens dato
        if (!array_filter($data, fn($v) => trim((string)$v) !== '')) { $emptyCount++;  continue; }
        $raw = ['date' => date('Y-m-d'), 'text' => '', 'net' => 0.0, 'fee' => 0.0, 'gross' => 0.0, 'date_ok' => true];
        $has_net = false;
        $has_gross = false;

        foreach ($mapping as $index => $db_field) {
            if ($db_field == 'ignore' || !isset($data[$index])) continue;
            $val = trim((string)$data[$index]);

            if (in_array($db_field, ['amount', 'net_amount', 'fee_amount'])) {
                // --- Robust numeric cleaning ---
                // Efterstillet minus ("1.234,50-"), typografisk minus og regnskabsparenteser betyder et negativt beløb.
                $neg = (bool)preg_match('/^\s*\(.*\)\s*$|-\s*$|^\s*[−–]|^\s*-/u', $val);
                $val = str_replace(['−', '–', '(', ')'], '', $val);
                $val = ltrim(rtrim($val, " -\t"), " -\t");
                // Både "1.234,56" og "1234.56" (Stripe, PayPal, udenlandske banker): parse_dk_money() afgør decimaltegnet pr.
                // værdi. Formularen sender intet decimaltegn, så komma var altid antaget - "1234.56" blev til 123.456 kr.
                $val = preg_replace('/[^0-9.,\s]/u', '', $val);      // (valutakoder, "kr" o.l.)
                $num = abs(parse_dk_money($val));
                if ($neg) $num = -$num;
                if ($db_field == 'amount')     { $raw['gross'] = $num; $has_gross = true; }
                if ($db_field == 'net_amount') { $raw['net'] = $num; $has_net = true; }
                if ($db_field == 'fee_amount') { $raw['fee'] = $num; }
            } 
            elseif ($db_field == 'trans_date') {
                $val_orig = $val;
                $val = str_replace(['/', '.'], '-', trim($val));
                // Dansk dag-måned-år læses eksplicit (strtotime læser "05.03.26" som 2005-03-26); ISO som før.
                if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{2}|\d{4})$/', $val, $dm)) {
                    $yy = strlen($dm[3]) === 2 ? 2000 + (int)$dm[3] : (int)$dm[3];
                    $date_ts = checkdate((int)$dm[2], (int)$dm[1], $yy) ? mktime(0, 0, 0, (int)$dm[2], (int)$dm[1], $yy) : false;
                } else {
                    $date_ts = strtotime($val);
                }
                if ($date_ts) {
                    $raw['date'] = date('Y-m-d', $date_ts);
                } else {
                    // Faldt tidligere STILLE tilbage til dagens dato - en
                    // banktransaktion kunne havne i en helt forkert periode
                    // uden nogen advarsel. Nu markeres den tydeligt i tekst-
                    // feltet i stedet, så den er synlig til manuel rettelse
                    // i reconcile_list.php.
                    $raw['date']    = date('Y-m-d');
                    $raw['date_ok'] = false;
                    $raw['date_raw'] = $val_orig;
                }
            }
            elseif ($db_field == 'text_val') {
                $raw['text'] = DB::real_escape_string($conn, $val);
            }
        }

        // LOGIC: Calculate missing values (Net, Fee, Gross)
        // If we have Net and Fee, but no Gross: Gross = Net + Fee
        if ($has_net && !$has_gross) {
            $raw['gross'] = $raw['net'] + $raw['fee'];
        }
        // If we have both Gross and Net: Fee = Gross - Net
        elseif ($has_gross && $has_net && $raw['fee'] == 0) {
            $raw['fee'] = $raw['gross'] - $raw['net'];
        }

        // Dato kunne ikke læses - marker det synligt i teksten (i stedet for
        // at lade den forkerte dagens-dato-værdi passere ubemærket) og tæl
        // den med, så importresultatet på reconcile_list.php viser en
        // advarsel.
        if (!$raw['date_ok']) {
            $dateWarnCount++;
            $warn_prefix = DB::real_escape_string($conn, '[' . sprintf(lang('@DATE NOT RECOGNISED: "%s"'), $raw['date_raw']) . '] ');      // (var dansk i alle lande)
            $raw['text'] = $warn_prefix . $raw['text'];
        }

        // En linje uden beløb (fx en saldo- eller overskriftslinje i bunden af filen) er heller ingen transaktion
        if (abs($raw['gross']) < 0.005 && abs($raw['fee']) < 0.005) { $emptyCount++;  continue; }
        $d = $raw['date'];
        $t = $raw['text'];
        $a = $raw['gross']; // Gross amount is used for bank matching
        $f = $raw['fee'];

        // DUPLICATE CHECK & INSERT: den n'te ens linje i filen (samme dag, tekst og beløb - fx to parkeringer) er kun en
        // dublet, hvis der allerede findes n af dem.
        $dup_key = "$d|$t|$a";
        $nth = ($seen_in_file[$dup_key]['seen'] ?? 0) + 1;                       // den n'te ens linje i denne fil
        $ins = $seen_in_file[$dup_key]['inserted'] ?? 0;                          // heraf allerede indsat fra denne fil
        $seen_in_file[$dup_key] = ['seen' => $nth, 'inserted' => $ins];
        // (kun på SAMME bankkonto - en ens linje på en anden konto, fx et gebyr samme dag, blev afvist som dublet)
        $check = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM bank_statement_temp WHERE trans_date='$d' AND text_val='$t' AND amount=$a AND " . tc_bank_dup_acc_sql($imp_acc)));
        $before = (int)($check[0] ?? 0) - $ins;                                    // fra tidligere importer

        if ($before < $nth) {
            $seen_in_file[$dup_key]['inserted']++;
            $sql = "INSERT INTO bank_statement_temp (trans_date, text_val, amount, fee_amount, import_source, acc_id)
                    VALUES ('$d', '$t', $a, $f, '$source', $imp_acc_sql)";
            if (DB::query($conn, $sql)) $importCount++;
        } else {
            $duplicateCount++;
        }
    }
    fclose($handle);
    @unlink($file_path);

    flash(sprintf(lang('@%d transaction(s) imported.'), $importCount));
    if (!empty($emptyCount)) flash(sprintf(lang('@%d empty line(s) or line(s) without an amount were skipped.'), $emptyCount), 'info');
    if ($dateWarnCount > 0) flash(sprintf(lang("@%d row(s) had a date that could not be read and were set to today's date instead - marked in the text field below, please correct manually."), $dateWarnCount), 'warning');
    // (dublet-tjekket ovenfor: forklarer hvorfor færre end forventet blev importeret)
    if ($duplicateCount > 0) flash(sprintf(lang('@%d row(s) were skipped because a transaction with the same date, text and amount was already imported previously.'), $duplicateCount), 'info');
    redirect('reconcile_list.php');
}