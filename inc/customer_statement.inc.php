<?php # /inc/customer_statement.inc.php v:1.3.3 d:2026-11-30 i:evs
# NYT (bruger-anmodet, "kan bogholderen ønske sig mere"): kundekontoudtogets
# beregningslogik (kronologisk begivenhedsliste, løbende saldo, åbne/
# forfaldne fakturaer, "Saldo primo" ved periodefilter) udtrukket fra
# customer_statement.php til en genbrugelig funktion - customer_statement.php
# selv og den nye customer_statement_send.php (mail-udgaven) skal begge
# kunne beregne PRÆCIS samme saldo, uden at have samme forretningslogik
# kopieret to steder. Samme "udtræk til fælles funktion"-mønster som
# reconcile_one_bank_line()/send_single_reminder()/mark_expense_paid() fra
# samme session.

// Er noten en kursdifference (inc/reconcile.inc.php, lukning af en udenlandsk faktura)? Genkendes på alle sprogs tekst
function cs_is_fx_note(string $note): bool {
    static $texts = null;
    if ($note === '') return false;
    if ($texts === null) {
        $texts = ['Currency exchange difference'];
        foreach (tc_lang_all('@Currency exchange difference') as $t) $texts[] = trim($t);
    }
    return in_array(trim($note), $texts, true);
}
function cs_is_writeoff_note(string $note): bool {
    static $prefixes = null;
    if ($note === '') return false;
    if ($prefixes === null) {
        $prefixes = ['Written off as bad debt'];
        foreach (tc_lang_all('@Written off as bad debt') as $t) $prefixes[] = trim($t);
        $prefixes = array_unique($prefixes);
    }
    foreach ($prefixes as $pre) if (strncasecmp($note, $pre, strlen($pre)) === 0) return true;
    return false;
}
// Er betalingsrækken en afskrivning? Kolonnen is_writeoff (db-setup/migrate_writeoff_flag.php) afgør det - en note kan
// redigeres i oversættelsen eller skrives af en bruger. Kun uden kolonnen genkendes den på notens præfiks (ovenfor).
function cs_payment_is_writeoff(array $p): bool {
    if (array_key_exists('is_writeoff', $p)) return !empty($p['is_writeoff']);
    return cs_is_writeoff_note((string)($p['note'] ?? ''));
}
// ", is_writeoff" til en SELECT på invoice_payments (tom før migrationen), så cs_payment_is_writeoff() kan bruge kolonnen
function cs_writeoff_col($conn, string $alias = ''): string {
    return db_has_column($conn, 'invoice_payments', 'is_writeoff') ? ", {$alias}is_writeoff" : '';
}

/**
 * Beregner et kundekontoudtogs fulde datagrundlag: kronologisk
 * begivenhedsliste, løbende saldo, "Saldo primo" ved periodefilter, samt
 * åbne/forfaldne fakturatællinger. Returnerer null hvis kunden ikke findes.
 */
function get_customer_statement_data($conn, int $cust_id, string $from = '', string $to = ''): ?array {
    $res_c = DB::query($conn, "SELECT * FROM customers WHERE cust_id = $cust_id");
    $cust  = DB::fetch_assoc($res_c);
    if (!$cust) return null;

    // --- Hent alle bogførte fakturaer (kladder udelades - ingen fakturanummer, ingen reel transaktion endnu) ---
    // NYT: credit_note_no findes kun efter db-setup/migrate_credit_note_no.php er kørt - samme "stille
    // degradering"-mønster som andre nyere kolonner.
    $has_cn_no_col = db_has_column($conn, 'invoices', 'credit_note_no');
    $cs_cn_no_select = $has_cn_no_col ? ", credit_note_no" : "";
    $res_i = DB::query($conn, "SELECT inv_id, invoice_no, inv_date, inv_due_date, credit_ref, inv_status$cs_cn_no_select
                                FROM invoices
                                WHERE cust_id = $cust_id AND LOWER(inv_status) != 'draft'
                                ORDER BY inv_date ASC, inv_id ASC");
    $invoices = [];
    while ($row = DB::fetch_assoc($res_i)) { $invoices[] = $row; }

    // --- Byg den fulde, kronologiske begivenhedsliste (hele historikken,
    // uanset periodefilter - saldoen skal altid være korrekt, se "Saldo
    // primo" nedenfor) ---
    $events           = [];
    $open_invoices    = 0;
    $overdue_invoices = 0;
    $overdue_amount   = 0.0;      // (restbeløbet på netop de forfaldne - "N forfaldne på i alt X" viste før hele saldoen)
    $today            = date('Y-m-d');
    // Alt pr. faktura hentes for hele kunden i fire opslag (før ca. ni pr. faktura: invoice_open_dkk(), gebyrer, betalinger).
    // Restbeløbet regnes som invoice_open_dkk(): total + kreditnotaer + gebyrer - betalinger (også kreditnotaernes), afrundet ens.
    $cs_totals = invoice_dkk_totals_many($conn, "i.cust_id = $cust_id");
    $cs_cn = [];      // [original => [kreditnota-id, ...]]
    $cs_res = DB::query($conn, "SELECT inv_id, credit_ref FROM invoices WHERE cust_id = $cust_id AND credit_ref IS NOT NULL");
    while ($cs_res && ($r = DB::fetch_assoc($cs_res))) $cs_cn[(int)$r['credit_ref']][] = (int)$r['inv_id'];
    $cs_fees = [];  $cs_fee_rows = [];
    if (db_has_table($conn, 'invoice_fees')) {
        $cs_res = DB::query($conn, "SELECT f.inv_id, f.fee_date, f.amount, f.reminder_no FROM invoice_fees f JOIN invoices i ON i.inv_id = f.inv_id WHERE i.cust_id = $cust_id ORDER BY f.fee_id");
        while ($cs_res && ($r = DB::fetch_assoc($cs_res))) { $cs_fee_rows[(int)$r['inv_id']][] = $r;  $cs_fees[(int)$r['inv_id']] = ($cs_fees[(int)$r['inv_id']] ?? 0) + (float)$r['amount']; }
    }
    $cs_paid = [];  $cs_pay_rows = [];
    $cs_res = DB::query($conn, "SELECT p.inv_id, p.payment_date, p.amount, p.note" . cs_writeoff_col($conn, 'p.') . " FROM invoice_payments p JOIN invoices i ON i.inv_id = p.inv_id
                                 WHERE i.cust_id = $cust_id ORDER BY p.payment_date ASC, p.payment_id ASC");
    while ($cs_res && ($r = DB::fetch_assoc($cs_res))) { $cs_pay_rows[(int)$r['inv_id']][] = $r;  $cs_paid[(int)$r['inv_id']] = ($cs_paid[(int)$r['inv_id']] ?? 0) + (float)$r['amount']; }
    $cs_open = function (int $id) use ($cs_totals, $cs_cn, $cs_fees, $cs_paid): float {
        $cred = 0.0;  $paid = $cs_paid[$id] ?? 0.0;
        foreach ($cs_cn[$id] ?? [] as $cn) { $cred += $cs_totals[$cn]['incl'] ?? 0.0;  $paid += $cs_paid[$cn] ?? 0.0; }
        return round(($cs_totals[$id]['incl'] ?? 0.0) + round($cred, 2) + round($cs_fees[$id] ?? 0.0, 2) - $paid, 2);
    };

    foreach ($invoices as $inv) {
        // Se customer_statement.php's tidligere version af denne kommentar
        // (§reel-multi-valuta-bogforing, §bugs-batch-32-review) for baggrunden
        // om invoice_dkk_totals().
        $inv_total = ($cs_totals[(int)$inv['inv_id']] ?? invoice_dkk_totals($conn, (int)$inv['inv_id']))['incl'];

        $is_credit = !empty($inv['credit_ref']);
        // En kreditnota har intet invoice_no - dens eget credit_note_no.
        if ($is_credit) {
            $inv_label = lang('@Credit Note') . ' ' . (!empty($inv['credit_note_no']) ? 'KN-'.str_pad($inv['credit_note_no'], 6, '0', STR_PAD_LEFT) : '#------');
        } else {
            $inv_label = lang('@Invoice') . ' #' . str_pad((string)$inv['invoice_no'], 6, '0', STR_PAD_LEFT);
        }

        $events[] = [
            'date'   => $inv['inv_date'],
            'label'  => $inv_label,
            'link'   => 'invoice_view.php?id=' . $inv['inv_id'],
            'amount' => $inv_total,
        ];

        $fees = $is_credit ? 0.0 : round($cs_fees[(int)$inv['inv_id']] ?? 0.0, 2);
        // Restbeløbet: den fælles definition (som invoice_open_dkk()) - en kreditnota indgår i sin fakturas restbeløb
        $remaining = $is_credit ? 0.0 : $cs_open((int)$inv['inv_id']);
        // Bogførte rykkergebyrer er en egen linje på udtoget (de står på debitorkontoen)
        if ($fees > 0) {
            foreach ($cs_fee_rows[(int)$inv['inv_id']] ?? [] as $f) {
                $events[] = ['date' => $f['fee_date'], 'label' => sprintf(lang('@Reminder fee, reminder no. %d, invoice #%s'), (int)$f['reminder_no'], str_pad((string)$inv['invoice_no'], 6, '0', STR_PAD_LEFT)),
                             'link' => 'invoice_view.php?id=' . $inv['inv_id'], 'amount' => round((float)$f['amount'], 2)];
            }
        }

        // (også en krediteret faktura, der stadig skylder et rykkergebyr - status alene siger ikke om noget er åbent)
        if (!$is_credit && $remaining > 0.01) {
            $open_invoices++;
            if (!empty($inv['inv_due_date']) && $inv['inv_due_date'] < $today) { $overdue_invoices++;  $overdue_amount += $remaining; }
        }

        foreach ($cs_pay_rows[(int)$inv['inv_id']] ?? [] as $p) {
            // En afskrivning (tab på debitor) og en kursdifference gemmes som "betalinger", men er ikke betalinger fra kunden.
            $is_wo = cs_payment_is_writeoff($p);
            $is_fx = !$is_wo && cs_is_fx_note((string)($p['note'] ?? ''));      // (en kursdifference er ikke en betaling fra kunden)
            // En udbetaling på en kreditnota er en tilbagebetaling til kunden - kreditnotaen har intet fakturanummer
            $label = $is_credit
                ? lang('@Refund paid out') . ' - ' . $inv_label
                : lang($is_wo ? '@Written off as bad debt' : ($is_fx ? '@Currency exchange difference' : '@Payment for invoice')) . (($is_wo || $is_fx) ? ' - ' . lang('@Invoice') : '') . ' #' . str_pad((string)$inv['invoice_no'], 6, '0', STR_PAD_LEFT);
            $events[] = [
                'date'   => $p['payment_date'],
                'label'  => $label,
                'link'   => 'invoice_view.php?id=' . $inv['inv_id'],
                'amount' => round((float)$p['amount'], 2) * -1,
            ];
        }
    }

    // Kronologisk rækkefølge - stabil sortering, samme dato beholder
    // indsættelsesrækkefølgen (faktura før dens egne betalinger).
    usort($events, function ($a, $b) { return strcmp($a['date'], $b['date']); });

    // Løbende saldo over HELE historikken.
    $running = 0;
    foreach ($events as &$e) { $running += $e['amount']; $e['balance'] = round($running, 2); }
    unset($e);
    $total_outstanding = round($running, 2);

    // --- Periodefilter: saldoen bevares korrekt via en "Saldo primo"-linje,
    // selv når kun en del af historikken vises. ---
    $opening_balance = 0;
    $visible_events  = [];
    foreach ($events as $e) {
        if ($from !== '' && $e['date'] < $from) { $opening_balance = $e['balance']; continue; }
        if ($to   !== '' && $e['date'] > $to)   { continue; }
        $visible_events[] = $e;
    }
    // Saldoen ved periodens slutning - samme som sidste linje på udtoget.
    $closing_balance = $visible_events ? end($visible_events)['balance'] : $opening_balance;

    return [
        'cust'              => $cust,
        'invoices'          => $invoices,
        'events'            => $events,
        'visible_events'    => $visible_events,
        'opening_balance'   => $opening_balance,
        'total_outstanding' => $total_outstanding,
        'closing_balance'   => round((float)$closing_balance, 2),
        'open_invoices'     => $open_invoices,
        'overdue_invoices'  => $overdue_invoices,
        'overdue_amount'    => round($overdue_amount, 2),
    ];
}
