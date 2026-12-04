<?php # /inc/reconcile.inc.php v:1.0.4 d:2026-12-04 i:evs
# reconcile_one_bank_line() i sin egen fil: reconcile_action.php kører kode ved indlæsning, så den kan ikke
# require'es af andre (fx invoice_mark_paid.php), der kun skal bruge funktionen.
// Bankkontoen for en banklinje: den konto linjen er hentet fra (en bankforbindelse er knyttet til en bestemt konto, fx
// opsparingen), ellers standard-bankkontoen. Før gik alt på standard-bankkontoen, og begge kontis saldi blev forkerte.
function tc_bank_line_account($conn, array $bank, array $s): int {
    $line_acc = (int)($bank['acc_id'] ?? 0);
    return ($line_acc > 0 && tc_account_ok($conn, $line_acc)) ? $line_acc : (int)($s['conf_acc_bank'] ?? 5000);
}

// En direkte bankpostering (bank_direct) der vendes - annullering af den oprettede udgift eller "Annullér" i hovedbogen -
// vender også bankkontoens side, men pengene ER gået ind/ud af banken. Banklinjen sættes derfor tilbage til afstemning,
// så den kan bogføres rigtigt igen; før stod den som afstemt, og bevægelsen manglede på bankkontoen. Genkendes på dato,
// beløb på linjens bankkonto og teksten (journalteksten er "Bankpostering: <bankens tekst>"). Returnerer tmp_id eller 0.
function reconcile_reopen_bank_line($conn, int $jou_id): int {
    $j = DB::fetch_assoc(DB::query($conn, "SELECT jou_date, jou_text FROM journal WHERE jou_id = $jou_id AND trans_type = 'bank_direct'"));
    if (!$j) return 0;
    $s = get_settings($conn);
    $lines = [];      // (bilagets linjer hentes én gang - ikke én forespørgsel pr. banklinje)
    $lres = DB::query($conn, "SELECT acc_id, amount FROM ledger WHERE jou_id = $jou_id");
    while ($lres && ($l = DB::fetch_assoc($lres))) $lines[] = [(int)$l['acc_id'], (float)$l['amount']];
    $res = DB::query($conn, "SELECT * FROM bank_statement_temp WHERE is_processed = 1 AND trans_date = '" . DB::escape($conn, substr((string)$j['jou_date'], 0, 10)) . "' ORDER BY tmp_id DESC");
    while ($res && ($b = DB::fetch_assoc($res))) {
        $txt = mb_substr(trim((string)$b['text_val']), 0, 60);
        if ($txt !== '' && mb_strpos((string)$j['jou_text'], $txt) === false) continue;
        $bacc = tc_bank_line_account($conn, $b, $s);
        $hit = false;
        foreach ($lines as [$acc, $amt]) if ($acc === $bacc && abs($amt - (float)$b['amount']) < 0.005) { $hit = true; break; }
        if (!$hit) continue;
        $upd = DB::query($conn, "UPDATE bank_statement_temp SET is_processed = 0 WHERE tmp_id = " . (int)$b['tmp_id'] . " AND is_processed = 1");
        if ($upd && DB::affected_rows($conn, $upd) > 0) return (int)$b['tmp_id'];
    }
    return 0;
}

function reconcile_one_bank_line($conn, $global_settings, int $tmp_id, int $target_id, int $acc_id, float $fee_amount, int $fee_acc_id, int $proj_id, bool $close_fx_invoice): array {
    if ($tmp_id === 0) return ['ok' => false, 'message' => lang('@No transaction selected.')];

    $res  = DB::query($conn, "SELECT * FROM bank_statement_temp WHERE tmp_id = $tmp_id");
    $bank = DB::fetch_assoc($res);
    if (!$bank) return ['ok' => false, 'message' => lang('@Bank entry not found.')];

    // En allerede behandlet banklinje bogføres ikke igen (dobbeltklik, browserens tilbage-knap).
    if ((int)$bank['is_processed'] === 1) {
        return ['ok' => false, 'already_processed' => true];
    }

    $bank_date   = $bank['trans_date'];
    $bank_amount = (float)$bank['amount'];
    $bank_text   = DB::real_escape_string($conn, $bank['text_val']);

    // Tjek om projekt-modulet er aktivt (for at afgøre om expense-auto-oprettelse er relevant)
    $s = get_settings($conn);
    $projects_active = !empty($s['module_projects']) && $s['module_projects'] == '1';

    // Bankkontoen - konfigurerbar (company_settings.php), IKKE hardkodet 1000.
    // 1000 er "Salg af eventyrvarer" i standard-kontoplanen, en SALGSKONTO -
    // tidligere bogførte hver bankafstemning derfor bankbeløbet som salg i
    // stedet for på bankkontoen. Rettet 2026-08-15, se posting-accounts.
    $acc_bank = tc_bank_line_account($conn, $bank, $s);

    // Debitorkontoen - bruges nu (2026-08-20) til at nedbringe tilgodehavendet,
    // når en faktura betales. Se ALVORLIGT FUND lige nedenfor.
    $acc_debitor = (int)($s['conf_acc_debitor'] ?? 8100);

    // Periodespærring: en NY postering må ikke kunne bogføres ind i en allerede låst periode - manglede her.
    // $bank_date kommer fra den importerede banklinje, så et gammelt/glemt bankudtog kan ikke bogføres bagom en
    // lukket periode.
    if (is_date_locked($conn, $bank_date)) {
        return ['ok' => false, 'message' => lang('@This transaction date is in a locked accounting period and cannot be posted.')];
    }
    // Gebyrkontoen skal findes (standardkontoplanen bruger 2390, ikke 2320).
    if ($fee_amount > 0 && ($fee_acc_id <= 0 || !tc_account_ok($conn, $fee_acc_id))) {
        return ['ok' => false, 'message' => lang('@Please choose an existing account for the fee.')];
    }
    // Modkontoen = linjens egen bankkonto gav en postering der gik i nul (debet og kredit på samme konto) - banklinjen
    // stod som afstemt, men intet var bogført
    if ($target_id <= 0 && $acc_id > 0 && $acc_id === $acc_bank) {
        return ['ok' => false, 'message' => lang('@The counter account cannot be the bank account the line belongs to - choose the account the amount should be posted to.')];
    }

    // KRITISK: en kladde-faktura (aldrig bogført) kunne før markeres 'paid'
    // direkte her, helt uden om invoice_post_action.php - fakturaen ville aldrig
    // få et fakturanummer, ingen posteringer, intet lagertræk, men fremstå som
    // betalt. reconcile_list.php's dropdown filtrerede kun 'paid' fra, ikke
    // 'draft', så dette var nåbart via den almindelige brugerflade. Fundet ved
    // en faktura-/fakturaflow-gennemgang.
    $target_status = null;
    if ($target_id > 0) {
        $target_status = DB::fetch_assoc(DB::query($conn, "SELECT inv_status, invoice_no FROM invoices WHERE inv_id = $target_id"));
        if (!$target_status) {
            return ['ok' => false, 'message' => lang('@Invoice not found.')];
        }
        if (strtolower($target_status['inv_status']) === 'draft') {
            return ['ok' => false, 'message' => lang('@This invoice is still a draft and must be posted before it can be marked as paid.')];
        }
        // En faktura betales med en indbetaling, en kreditnota (tilbagebetaling til kunden) med en udbetaling.
        $is_cn = DB::fetch_assoc(DB::query($conn, "SELECT credit_ref FROM invoices WHERE inv_id = $target_id"));
        $is_cn = !empty($is_cn['credit_ref']);
        if ($bank_amount == 0 || ($is_cn ? $bank_amount > 0 : $bank_amount < 0)) {
            return ['ok' => false, 'message' => $is_cn
                ? lang('@A credit note can only be matched with an outgoing payment (a refund to the customer).')
                : lang('@An invoice can only be matched with an incoming payment - this bank transaction is an outgoing payment.')];
        }
    }

    $rc_warn = '';      // (vises først efter commit - en tilbagerullet afstemning har intet markeret)
    DB::begin_transaction($conn);
    try {

        // --- 1. OPRET JOURNAL POST ---
        // Bilagsnummer fra den fælles tæller (manglede helt før - bankafstemninger
        // var usporbare i den samlede bilagsrække).
        // Fakturanummeret (ikke det interne id), så posteringen kan findes i hovedbog, kontokort og SAF-T. Projektet gemmes
        // på bilaget (uanset scenarie); en direkte bankpostering - uden faktura - får typen bank_direct (momsafstemningen)
        $journal_text = ($target_id > 0)
            ? lang('@Payment inv. #') . ($target_status['invoice_no'] ?: $target_id)
            : lang('@Bank entry:') . ' ' . (string)$bank['text_val'];
        [$jou_id, $voucher_no] = journal_insert($conn, (string)$bank_date, $journal_text, $target_id > 0 ? null : 'bank_direct', null, $proj_id > 0 ? $proj_id : null);

        // --- 2. BOGFØR SELVE TRANSAKTIONEN ---
        if ($target_id > 0) {
            // Scenarie A: faktura (helt eller delvist) betalt: DEBET bank, KREDIT debitor. Hver indbetaling logges i
            // invoice_payments; fakturaen bliver først 'paid', når alle indbetalinger dækker beløbet.
            // Et gebyr (betalingsudbyderens) er trukket før banklinjen - kunden har betalt beløb + gebyr, som
            // reconcile_shop_payout() gør.
            $settle = ($bank_amount > 0 && $fee_amount > 0) ? round($bank_amount + $fee_amount, 2) : $bank_amount;
            // (uden rækken stod fakturaen stadig åben, selv om banken og debitor var bogført - og kunne betales igen)
            if (!DB::query($conn, "INSERT INTO invoice_payments (inv_id, payment_date, amount, created_by)
                              VALUES ($target_id, '$bank_date', $settle, " . (int)($_SESSION['user_id'] ?? 0) . ")")) throw new Exception(lang('@Error saving to database:') . ' ' . DB::error($conn));

            // Fakturaens total i bogføringsvaluta (invoice_dkk_totals - som ved bogføringen), så den kan sammenlignes med
            // bankbeløbet også for en udenlandsk faktura.
            $inv_totals = invoice_dkk_totals($conn, $target_id);
            $inv_total    = round($inv_totals['incl'] + invoice_credited_dkk($conn, $target_id) + invoice_fees_dkk($conn, $target_id), 2);      // (+ bogførte rykkergebyrer)    // (minus en delvis kreditnota)
            $is_fx_invoice = ($inv_totals['exch_rate'] > 0);

            // Det betalte = totalen minus det åbne fra invoice_open_dkk() - den tæller også tilbagebetalinger på kreditnotaen
            $total_paid = round($inv_total - invoice_open_dkk($conn, $target_id), 2);

            // NYT: en udenlandsk faktura rammer stort set ALDRIG sin bogførte DKK-total præcist ved betaling
            // (kursen har typisk flyttet sig siden faktureringen) - uden en eksplicit bekræftelse ville den derfor
            // aldrig kunne nå 'paid' via det almindelige beløbs-match nedenfor. $close_fx_invoice (kun tilbudt i
            // UI'en for reelt udenlandske fakturaer, se reconcile_list.php) lukker fakturaen uanset beløbsforskel
            // og bogfører differencen som en rigtig kursgevinst/-tab i stedet for at lade en uforklaret rest stå.
            $fx_residual = 0.0;
            if ($close_fx_invoice && $is_fx_invoice) {
                $fx_residual = round($inv_total - $total_paid, 2);
                if ($inv_total > 0 && abs($fx_residual) > $inv_total * 0.5) {
                    throw new Exception(lang('@The difference is too large to be interpreted as a currency exchange adjustment. Please check that the correct invoice and bank transaction are matched.'));
                }
            }
            $fully_paid = ($total_paid >= $inv_total - 0.01) || ($close_fx_invoice && $is_fx_invoice);
            // (en krediteret faktura forbliver 'credited', når et resterende rykkergebyr betales - kun 'sent' bliver 'paid')
            $new_status = ($fully_paid && strtolower($target_status['inv_status']) === 'sent') ? 'paid' : $target_status['inv_status'];
            if ($new_status === 'paid' && !DB::query($conn, "UPDATE invoices SET inv_status = 'paid' WHERE inv_id = $target_id")) throw new Exception(lang('@Error saving to database:') . ' ' . DB::error($conn));
            log_action($conn, 'RECORD_INVOICE_PAYMENT', 'invoices', $target_id,
                ['status' => $target_status['inv_status'], 'total_paid_before' => round($total_paid - $settle, 2)],
                ['status' => $new_status, 'amount' => $settle, 'fee' => $fee_amount, 'total_paid' => round($total_paid, 2), 'invoice_total' => $inv_total, 'fx_residual' => $fx_residual]);

            ledger_post($conn, $jou_id, $acc_bank, $bank_amount);
            ledger_post($conn, $jou_id, $acc_debitor, $settle * -1);

            // NYT: selve kursgevinst/-tab-posteringen. Debitorkontoens samlede bevægelse for denne faktura er nu
            // ($inv_total - $total_paid) = $fx_residual - nulstiller den PRÆCIST med én sidste postering, og
            // lægger den modsatte side på kursgevinst/-tab-kontoen. De to linjer summerer altid til 0 uanset
            // fortegn.
            if (abs($fx_residual) >= 0.005) {      // (også 1 øre - ellers stod fakturaen betalt med 0,01 på debitorkontoen)
                $acc_fx = (int)($s['conf_acc_fx'] ?? 7200);
                ledger_post($conn, $jou_id, $acc_debitor, $fx_residual * -1);
                ledger_post($conn, $jou_id, $acc_fx, $fx_residual);
                // Kursdifferencen registreres også på fakturaen (som en afskrivning) - ellers stod en "betalt" faktura med
                // et restbeløb: kontoudtoget sagde at kunden skyldte differencen, og debitorafstemningen fik en difference
                if (!DB::query($conn, "INSERT INTO invoice_payments (inv_id, payment_date, amount, note, created_by)
                    VALUES ($target_id, '$bank_date', " . round($fx_residual, 2) . ", '" . DB::escape($conn, lang('@Currency exchange difference')) . "', " . (int)($_SESSION['user_id'] ?? 0) . ")")) throw new Exception(lang('@Error saving to database:') . ' ' . DB::error($conn));
            }

            if ($fee_amount > 0) {
                ledger_post($conn, $jou_id, $fee_acc_id, $fee_amount);
                if ($settle == $bank_amount) ledger_post($conn, $jou_id, $acc_bank, $fee_amount * -1);      // (en udbetaling: gebyret går fra banken)
            }

        } elseif ($acc_id > 0) {
            // Scenarie B: Direkte bogføring (udgift/intern postering) - banken følger bankens eget fortegn, modkontoen det modsatte.
            $b_acc   = DB::fetch_assoc(DB::query($conn, "SELECT acc_type, vat_rate FROM accounts WHERE acc_id = $acc_id"));
            $b_pl    = $b_acc && in_array($b_acc['acc_type'], ['income', 'expense'], true);
            // En salgskonto uden sats (fx importeret fra en kontoplanfil) har landets standardsats - som på fakturaen
            // (invoice_edit.php); før blev salgsmomsen ikke udskilt, når et salg blev bogført direkte fra banken
            $b_rate  = !$b_pl ? 0.0 : (($b_acc['vat_rate'] === null && $b_acc['acc_type'] === 'income') ? tc_vat_std_rate() : (float)($b_acc['vat_rate'] ?? 0));
            $b_gross = round(-$bank_amount, 2);                                   // modkontoens side (positiv = debet)
            $b_vat   = $b_rate > 0 ? round($b_gross * $b_rate / (100 + $b_rate), 2) : 0.0;
            // Omvendt betalingspligt (EU-køb m.m.): beløbet er uden moms; momsen beregnes oven i og bogføres som
            // både købsmoms og skyldig moms - samme regel som expense_get_lines()
            $b_rc = ($b_acc['acc_type'] ?? '') === 'expense' ? tc_vat_rc_info($conn, $acc_id) : null;
            if ($b_rc) {
                $b_vat = 0.0;
                $b_rc_vat = round($b_gross * $b_rc['rate'] / 100, 2);
                ledger_post($conn, $jou_id, (int)($s['conf_acc_purchase_vat'] ?? 6910), $b_rc_vat);
                ledger_post($conn, $jou_id, $b_rc['acc'], -$b_rc_vat);
            }
            ledger_post($conn, $jou_id, $acc_id, round($b_gross - $b_vat, 2));
            if (abs($b_vat) >= 0.005) {
                // Momskontoen følger KONTOTYPEN, ikke pengenes retning: en refusion fra en leverandør (penge ind på en udgiftskonto)
                // nedsætter købsmomsen - før landede den på salgsmomsen, i den forkerte rubrik på momsangivelsen (og omvendt)
                $b_vat_acc = $b_acc['acc_type'] === 'expense' ? (int)($s['conf_acc_purchase_vat'] ?? 6910) : (int)($s['conf_acc_vat'] ?? 6900);
                ledger_post($conn, $jou_id, $b_vat_acc, $b_vat);
            }
            ledger_post($conn, $jou_id, $acc_bank, $bank_amount);

            // Auto-opret expense-række så udgiften er synlig i udgiftslisten
            // og korrekt knyttet til projektet hvis modulet er aktivt
            $supplier_esc = $bank_text;
            $created_by   = $_SESSION['user_id'] ?? 0;
            $exp_proj_sql = ($projects_active && $proj_id > 0) ? $proj_id : 'NULL';

            // Udgiften stammer fra en gennemført banktransaktion - paid_date = bankdatoen (hvis kolonnen findes).
            $has_paid_date_col = db_has_column($conn, 'expenses', 'paid_date');
            $paid_date_col_sql = $has_paid_date_col ? ", paid_date" : "";
            $paid_date_val_sql = $has_paid_date_col ? ", '$bank_date'" : "";

            // Rækken får journalens bilagsnummer (= bogført, kan annulleres som andre udgifter), beløbet som positivt brutto,
            // typen efter retningen og den brugte momssats - ellers lignede den en kladde, der kunne bogføres igen.
            if ($b_pl) {
                // (typen følger kontoen; en refusion på en udgiftskonto er en negativ udgift - som en leverandørkreditnota)
                $b_type = $b_acc['acc_type'] === 'expense' ? 'expense' : 'income';
                $b_amount_row = $b_type === 'expense' ? $b_gross : -$b_gross;
                // (uden rækken manglede posteringen i udgiftslisten og momsafstemningen, selv om den stod i hovedbogen)
                $b_exp_ok = DB::query($conn, "INSERT INTO expenses
                                    (exp_date, supplier, account_id, amount, description, voucher_no, exp_type, vat_rate,
                                     proj_id,     created_by, created_at$paid_date_col_sql)
                                  VALUES
                                    ('$bank_date', '$supplier_esc', $acc_id, " . round($b_amount_row, 2) . ", '$bank_text', $voucher_no, '$b_type', $b_rate,
                                     $exp_proj_sql, $created_by, CURRENT_TIMESTAMP$paid_date_val_sql)");
                if (!$b_exp_ok) throw new Exception(lang('@Error saving to database:') . ' ' . DB::error($conn));
            }
            // En udbetaling bogført på kreditorkontoen betaler en leverandørfaktura: den ubetalte udgift med samme beløb
            // markeres betalt - den hvis leverandør står i banklinjens tekst, ellers den ældste. Er der flere kandidater,
            // siges det tydeligt hvilken (uden markering stod de alle med "Betal nu", og pengene kunne trækkes igen).
            if ($acc_id === (int)($s['conf_acc_creditor'] ?? 4000) && $bank_amount < 0 && db_has_column($conn, 'expenses', 'paid_date')) {
                $rc_amt = round(-$bank_amount, 2);
                $rc_res = DB::query($conn, "SELECT exp_id, supplier FROM expenses WHERE is_cancelled = 0 AND voucher_no IS NOT NULL AND exp_type = 'expense'
                                            AND due_date IS NOT NULL AND paid_date IS NULL AND ABS(amount - $rc_amt) < 0.005 ORDER BY due_date, exp_id");
                $rc_pick = 0;  $rc_cands = [];
                while ($rc_res && ($rc_e = DB::fetch_assoc($rc_res))) {
                    $rc_cands[(int)$rc_e['exp_id']] = trim((string)$rc_e['supplier']);
                    $rc_sup = trim((string)$rc_e['supplier']);
                    if ($rc_sup !== '' && mb_stripos((string)$bank['text_val'], $rc_sup) !== false) { $rc_pick = (int)$rc_e['exp_id']; break; }
                }
                if (!$rc_pick && $rc_cands) {
                    $rc_pick = (int)array_key_first($rc_cands);
                    if (count($rc_cands) > 1) $rc_warn = sprintf(lang('@%d unpaid supplier bills have this amount, and the bank text names none of them - the oldest (expense #%d, %s) was marked paid. Check that it is the right one.'),
                        count($rc_cands), $rc_pick, htmlspecialchars($rc_cands[$rc_pick] !== '' ? $rc_cands[$rc_pick] : '-'));
                }
                if ($rc_pick > 0) {
                    // (forblev udgiften ubetalt, betalte "Betal nu" den en gang til fra banken)
                    if (!DB::query($conn, "UPDATE expenses SET paid_date = '" . DB::escape($conn, $bank_date) . "' WHERE exp_id = $rc_pick AND paid_date IS NULL")) throw new Exception(lang('@Error saving to database:') . ' ' . DB::error($conn));
                    if (function_exists('log_action')) log_action($conn, 'PAY_EXPENSE', 'expenses', $rc_pick, ['paid_date' => null], ['paid_date' => $bank_date, 'voucher_no' => $voucher_no, 'bank_line' => $tmp_id]);
                }
            }
        }

        // --- 3. MARKER SOM BEHANDLET --- WHERE is_processed = 0 tjekker atomisk, så to samtidige forsøg ikke bogfører
        // samme banklinje to gange.
        $upd_result = DB::query($conn, "UPDATE bank_statement_temp SET is_processed = 1 WHERE tmp_id = $tmp_id AND is_processed = 0");
        if (!$upd_result || DB::affected_rows($conn, $upd_result) < 1) {
            throw new Exception(lang('@This bank transaction was already posted by another, simultaneous request - nothing was duplicated.'));
        }

        DB::commit($conn);
        if ($rc_warn !== '' && function_exists('flash')) flash($rc_warn, 'warning');
        return ['ok' => true];

    } catch (Exception $e) {
        DB::rollback($conn);
        return ['ok' => false, 'message' => lang('@Error:') . " " . $e->getMessage()];
    }
}


// UDBETALING FRA EN BETALINGSUDBYDER (webbutik): Bambora / Stripe / Shopify Payments / MobilePay samler kundernes
// betalinger og udbetaler dem - fratrukket deres gebyr - til banken. Butikkens ordrer står på butikkens
// mellemregningskonto (inc/shop.inc.php); udbetalingen nulstiller den:
//   DEBET bank = udbetalt beløb   DEBET gebyrkonto = gebyret   KREDIT mellemregning = udbetalt + gebyr
// Et brutto der er STØRRE end mellemregningens saldo afvises (ordrerne er ikke kommet ind endnu, eller forkert butik).
function reconcile_shop_payout($conn, $global_settings, int $tmp_id, int $shop_id, float $fee_amount, int $fee_acc_id): array {
    $bank = DB::fetch_assoc(DB::query($conn, "SELECT * FROM bank_statement_temp WHERE tmp_id = $tmp_id"));
    if (!$bank) return ['ok' => false, 'message' => lang('@Bank entry not found.')];
    if ((int)$bank['is_processed'] === 1) return ['ok' => false, 'already_processed' => true];
    $amount = round((float)$bank['amount'], 2);
    if ($amount <= 0) return ['ok' => false, 'message' => lang('@A payout from a payment provider must be an incoming payment.')];
    $fee_amount = round($fee_amount, 2);
    if ($fee_amount < 0) return ['ok' => false, 'message' => lang('@The fee cannot be negative.')];
    $shop = DB::fetch_assoc(DB::query($conn, "SELECT shop_id, name, clearing_acc FROM shop_connections WHERE shop_id = $shop_id"));
    $clear = (int)($shop['clearing_acc'] ?? 0);
    if (!$shop || $clear <= 0 || !tc_account_ok($conn, $clear)) {
        return ['ok' => false, 'message' => lang('@The web shop has no valid clearing account.')];
    }
    if ($fee_amount > 0 && ($fee_acc_id <= 0 || !tc_account_ok($conn, $fee_acc_id))) {
        return ['ok' => false, 'message' => lang('@Please choose an existing account for the fee.')];
    }
    $date = (string)$bank['trans_date'];
    if (is_date_locked($conn, $date)) return ['ok' => false, 'message' => lang('@This transaction date is in a locked accounting period and cannot be posted.')];
    $gross = round($amount + $fee_amount, 2);
    $bal   = acc_balance($conn, $clear);
    if ($gross > $bal + 0.01) {
        return ['ok' => false, 'message' => sprintf(lang('@The payout plus fee (%1$s) is more than the clearing account of %2$s holds (%3$s) - are all orders received, and is it the right shop?'),
            fmt_dk($gross), htmlspecialchars((string)$shop['name']), fmt_dk($bal))];      // (beskeden vises som HTML)
    }
    $s = get_settings($conn);
    $acc_bank = tc_bank_line_account($conn, $bank, $s);
    if (ledger_accounts_missing($conn, [$acc_bank])) return ['ok' => false, 'message' => sprintf(lang('@The account %d does not exist in the chart of accounts - check Company Settings (posting accounts) or the chart of accounts. Nothing was posted.'), $acc_bank)];
    DB::begin_transaction($conn);
    try {
        [$jou_id, $voucher] = journal_insert($conn, $date, sprintf(lang('@Payout web shop %s'), $shop['name']) . ': ' . $bank['text_val'], 'shop_payout');
        ledger_post($conn, $jou_id, $acc_bank, $amount);
        if ($fee_amount > 0) ledger_post($conn, $jou_id, $fee_acc_id, $fee_amount);
        ledger_post($conn, $jou_id, $clear, -$gross);
        $upd = DB::query($conn, "UPDATE bank_statement_temp SET is_processed = 1 WHERE tmp_id = $tmp_id AND is_processed = 0");
        if (!$upd || DB::affected_rows($conn, $upd) < 1) throw new Exception(lang('@This bank transaction was already posted by another, simultaneous request.'));
        log_action($conn, 'SHOP_PAYOUT', 'journal', $jou_id, null, ['shop' => $shop['name'], 'amount' => $amount, 'fee' => $fee_amount, 'voucher_no' => $voucher, 'tmp_id' => $tmp_id]);
        DB::commit($conn);
        return ['ok' => true];
    } catch (Throwable $e) {
        DB::rollback($conn);
        return ['ok' => false, 'message' => lang('@Error:') . ' ' . $e->getMessage()];
    }
}

// --- Lær af tidligere afstemninger ---
// Banktekstens nøgle: ordene uden tal, tegn og korte ord ("Dankort-nota NETTO 4021 12.03" -> "dankort nota netto").
function reconcile_text_key(string $t): string {
    $t = mb_strtolower(preg_replace('/[^\p{L}]+/u', ' ', $t));
    $w = array_values(array_filter(explode(' ', $t), fn($x) => mb_strlen($x) >= 2));
    return implode(' ', array_slice($w, 0, 6));
}
// Det der tidligere er afstemt direkte mod en konto (bank_direct, ikke annulleret, seneste to år): [nøgle => [konto => antal]].
// Modkontoen er den største linje, der hverken er en bank- eller momskonto.
function reconcile_learned($conn, array $s): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    $skip = [(int)($s['conf_acc_bank'] ?? 5000)];
    $r = DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_type IN ('bank', 'vat')");
    while ($r && ($x = DB::fetch_row($r))) $skip[] = (int)$x[0];
    foreach (['conf_acc_vat', 'conf_acc_purchase_vat'] as $k) if (!empty($s[$k])) $skip[] = (int)$s[$k];
    $since = date('Y-m-d', strtotime('-2 years'));
    $res = DB::query($conn, "SELECT j.jou_id, j.jou_text, l.acc_id, l.amount FROM journal j JOIN ledger l ON l.jou_id = j.jou_id
        WHERE j.trans_type = 'bank_direct' AND COALESCE(j.is_cancelled, 0) = 0 AND j.jou_date >= '$since'
          AND l.acc_id NOT IN (" . implode(',', array_unique($skip)) . ")");
    $best = [];
    while ($res && ($x = DB::fetch_assoc($res))) {
        $id = (int)$x['jou_id'];
        if (!isset($best[$id]) || abs((float)$x['amount']) > $best[$id][2]) $best[$id] = [(string)$x['jou_text'], (int)$x['acc_id'], abs((float)$x['amount'])];
    }
    foreach ($best as [$text, $acc]) {
        // (journalteksten er "Bankpostering: <banktekst>" på bogførerens sprog - kun det første præfiks fjernes, så en
        // banktekst med kolon, fx "MobilePay: Hansen", får samme nøgle som den nye banklinje)
        $key = reconcile_text_key((string)preg_replace('/^[^:]{1,30}:\s*/u', '', trim($text)));
        if ($key !== '') $memo[$key][$acc] = ($memo[$key][$acc] ?? 0) + 1;
    }
    return $memo;
}
// Forslag til modkonto for en banklinje ud fra tidligere afstemninger: ['acc_id', 'count'] eller null. Samme nøgle først,
// ellers den mest lignende tekst (mindst 2/3 fælles ord). Kontoen skal stå for mindst 2/3 af de tidligere valg.
function reconcile_learned_account($conn, array $s, string $text, array $valid_accs): ?array {
    $learned = reconcile_learned($conn, $s);
    $key = reconcile_text_key($text);
    if ($key === '' || !$learned) return null;
    $pick = $learned[$key] ?? null;
    if ($pick === null) {
        // (de lærte teksters ord deles op én gang pr. forespørgsel - ikke igen for hver banklinje)
        static $kw_sets = null;
        if ($kw_sets === null) { $kw_sets = [];  foreach ($learned as $k => $_) $kw_sets[$k] = array_flip(explode(' ', (string)$k)); }
        $words = array_flip(explode(' ', $key));
        $score = 0.0;
        foreach ($kw_sets as $k => $kw) {
            $common = count(array_intersect_key($words, $kw));
            if ($common === 0) continue;
            $j = $common / (count($words) + count($kw) - $common);
            if ($j >= 0.66 && $j > $score) { $score = $j;  $pick = $learned[$k]; }
        }
    }
    if (!$pick) return null;
    arsort($pick);
    $acc = (int)array_key_first($pick);
    $n = array_sum($pick);
    if ($pick[$acc] * 3 < $n * 2 || !isset($valid_accs[$acc])) return null;
    return ['acc_id' => $acc, 'count' => (int)$pick[$acc]];
}
