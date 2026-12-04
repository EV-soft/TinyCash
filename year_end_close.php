<?php # /year_end_close.php v:1.3.3 d:2026-12-02 i:evs
# Afslutter et regnskabsår i to trin: (1) forhåndsvisning - beregner
# periodens indtægts-/udgiftskonto-saldi og nettoresultat uden at bogføre
# noget, (2) bekræftelse - poster ÉN journalpostering der nulstiller de
# konti og lægger nettoresultatet over på den valgte egenkapitalkonto,
# opdaterer accounting_lock_date og markerer regnskabsåret som lukket i
# fiscal_years. year_end_validate_period() håndhæver at hverken periodens
# start- eller slutdato må overlappe en allerede låst periode (forhindrer
# en efterfølgende afslutning i at række baglæns ind i et allerede afsluttet
# år); equity_acc_id valideres server-side til reelt at være acc_type='equity'.
# calc_closing_lines() udelukker selve tidligere lukkeposteringer
# (trans_type='year_end_close') fra periodens egen beregning.
# v1.1.0: rettet to type-forvekslinger der gjorde årsafslutning ikke-
# funktionel: søgte efter acc_type='liability' i stedet for 'equity' til
# egenkapitalkonto-dropdown, og 'revenue' i stedet for 'income' ved
# beregning af posteringer til nulstilling (se regnskabsloven-analyse)
# v1.2.0: årsafslutningens journalpostering fik intet voucher_no og gik uden
# om ledger_post() - brød dermed C1/C2-garantierne (hulfrit bilagsnummer på
# tværs af ALLE posteringstyper, og uforanderlighed for bogførte poster).
# Fundet ved en opfølgende bogføringslov-kontrol, rettet med det samme.
# v1.3.0: tilføjet year_end_validate_period() - manglede is_date_locked()-
# tjek (i modsætning til alle andre posteringsflows), ingen validering af
# period_end >= period_start, og accounting_lock_date kunne flyttes baglæns
# uden varsel. Fundet ved en periodehåndtering-gennemgang.
# v1.4.0: ALVORLIGT FUND - "AND j.is_cancelled = 0" fjernet fra
# calc_closing_lines(). Se inc/annual_report.lib.php for den fulde
# forklaring (samme fund, samme dag).
/* ==========================================================================
   AFSLUT REGNSKABSÅR

   1. Viser en forhåndsvisning af årets resultat pr. income/expense-konto
      for den valgte periode, uden at bogføre noget.
   2. Ved bekræftelse: opretter ÉN afsluttende journalpostering (samme
      journal+ledger-mønster som resten af systemet), der nulstiller
      income/expense-kontiene og lægger nettoresultatet over på den
      valgte egenkapitalkonto.
   3. Opdaterer settings.accounting_lock_date og markerer regnskabsåret
      som lukket i fiscal_years (kræver migrate_fiscal_years.php kørt først).

   VIGTIGT: rører IKKE invoice_no/voucher_no-sekvenserne - de skal ifølge
   bogføringsloven forblive fortløbende på tværs af årsskiftet.
   ========================================================================== */

require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';

// Kun admin må afslutte et regnskabsår - det er en irreversibel handling.
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}

$msg = ''; $err = '';

// -------------------------------------------------------------------------
// Hent åbne regnskabsår (kræver fiscal_years-tabellen - se migrate_fiscal_years.php)
// -------------------------------------------------------------------------
$open_years = [];
$fy_check = DB::query($conn, "SELECT year_id, start_date, end_date FROM fiscal_years WHERE is_closed = 0 ORDER BY start_date ASC");
if ($fy_check) {
    while ($fy = DB::fetch_assoc($fy_check)) {
        $open_years[$fy['year_id']] = $fy['start_date'] . ' - ' . $fy['end_date'];
    }
}

// -------------------------------------------------------------------------
// Hent KUN egenkapitalkonti (acc_type = 'equity') til dropdown - forhindrer
// at resultatet ved en fejl posteres på en almindelig indtægts-/udgiftskonto.
// -------------------------------------------------------------------------
$acc_options = ['' => '-- ' . lang('@Select Account') . ' --'];
require_once __DIR__ . '/inc/accounts.inc.php';     // valglisten: slukkede konti udeladt, dæmpede nederst
$acc_res = DB::query($conn, "SELECT acc_id, acc_name, acc_type" . acc_status_col($conn) . " FROM accounts WHERE acc_type = 'equity' AND " . acc_visible_sql($conn) . " ORDER BY " . acc_order_sql($conn) . "acc_id ASC");
if ($acc_res) {
    while ($a = DB::fetch_assoc($acc_res)) {
        $acc_options[$a['acc_id']] = $a['acc_id'] . ' - ' . acc_label($a['acc_name'], $a['acc_status'] ?? null);
    }
}
$has_equity_accounts = (count($acc_options) > 1);

// -------------------------------------------------------------------------
// Hjælpefunktion: beregn saldo pr. income/expense-konto for en periode
// -------------------------------------------------------------------------
function calc_closing_lines($conn, $period_start, $period_end) {
    // Indtægtskonti har typen 'income'. Årsafslutningens egne lukkeposteringer udelukkes; NULL trans_type skal med
    // (SQL's "NULL != x" er ikke sand).
    $sql = "SELECT l.acc_id, a.acc_name, a.acc_type, SUM(l.amount) as balance
            FROM ledger l
            JOIN journal j ON l.jou_id = j.jou_id
            JOIN accounts a ON l.acc_id = a.acc_id
            WHERE j.jou_date BETWEEN '$period_start' AND '$period_end'
              AND (j.trans_type IS NULL OR j.trans_type != 'year_end_close')
              AND a.acc_type IN ('income', 'expense')
            GROUP BY l.acc_id
            HAVING ROUND(SUM(l.amount), 2) != 0";
    $res = DB::query($conn, $sql);

    $lines = []; $net_result = 0.0;
    if ($res) {
        while ($row = DB::fetch_assoc($res)) {
            $bal = round((float)$row['balance'], 2);      // (float-støj må ikke give 0,00-linjer i lukkeposteringen)
            if ($bal == 0.0) continue;
            $lines[] = ['acc_id' => (int)$row['acc_id'], 'acc_name' => $row['acc_name'], 'acc_type' => $row['acc_type'], 'balance' => $bal];
            $net_result += $bal;
        }
    }
    return ['lines' => $lines, 'net_result' => round($net_result, 2)];
}

// -------------------------------------------------------------------------
// Hjælpefunktion: validér den valgte periode FØR beregning/bogføring.
// Manglede før - i modsætning til alle andre posteringsflows (faktura,
// kreditnota, udgift, bankafstemning), som allerede tjekker is_date_locked()
// - årsafslutningen, den mest irreversible handling i hele systemet, kunne
// bogføres ind i en allerede låst periode. Genbruges af både forhånds-
// visningen (trin 1) og selve bogføringen (trin 2), så en bruger der
// manipulerer de skjulte felter mellem de to trin fanges på begge steder.
// -------------------------------------------------------------------------
function year_end_validate_period($conn, $period_start, $period_end, int $year_id = 0) {
    if ($period_start === '' || $period_end === '') {
        return lang('@Please select a period start and end date.');
    }
    // Perioden skal være præcis det valgte regnskabsår, og det skal være det ældste åbne - ellers blev en del af året
    // aldrig ført over, eller et tidligere år låst for altid.
    if ($year_id > 0) {
        $fy = DB::fetch_assoc(DB::query($conn, "SELECT start_date, end_date FROM fiscal_years WHERE year_id = $year_id AND is_closed = 0"));
        if (!$fy || substr((string)$fy['start_date'], 0, 10) !== $period_start || substr((string)$fy['end_date'], 0, 10) !== $period_end) {
            return lang('@The period must match the selected fiscal year exactly.');
        }
        $older = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM fiscal_years WHERE is_closed = 0 AND start_date < '" . DB::escape($conn, $period_start) . "'"));
        if ((int)($older[0] ?? 0) > 0) {
            return lang('@Close the oldest open fiscal year first.');
        }
    }
    if (strtotime($period_end) < strtotime($period_start)) {
        return lang('@Period end date cannot be before period start date.');
    }
    // is_date_locked() returnerer true hvis $period_end er PÅ eller FØR den
    // nuværende accounting_lock_date - dvs. samme tjek forhindrer BÅDE at
    // bogføre ind i en allerede låst periode OG at flytte lock-datoen
    // baglæns (denne funktion sætter altid lock-datoen til $period_end
    // bagefter, så "ikke låst endnu" garanterer at den nye lock-dato er
    // senere end den gamle).
    if (is_date_locked($conn, $period_end)) {
        return lang('@This period is on or before the current accounting lock date - it may already be closed, or would move the lock date backwards.');
    }
    // Også starten tjekkes mod låsedatoen - perioden må ikke række ind i et afsluttet år.
    if (is_date_locked($conn, $period_start)) {
        return lang('@This period starts on or before the current accounting lock date - it would overlap with an already closed period.');
    }
    return null;
}

// Kontoen tjekkes på serveren - kun en egenkapitalkonto må modtage årets resultat.
function year_end_is_equity_account($conn, $acc_id) {
    if ($acc_id <= 0) return false;
    $row = DB::fetch_assoc(DB::query($conn, "SELECT acc_type FROM accounts WHERE acc_id = " . (int)$acc_id));
    return $row && $row['acc_type'] === 'equity';
}

$preview = null;
$posted_period_start = $_POST['period_start'] ?? '';
$posted_period_end   = $_POST['period_end'] ?? '';
$posted_year_id      = (int)($_POST['year_id'] ?? 0);
$posted_equity_acc   = (int)($_POST['equity_acc_id'] ?? 0);

// -------------------------------------------------------------------------
// STEP 1: FORHÅNDSVISNING - beregner og VISER, men bogfører intet endnu
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['preview'])) {
    $ps = DB::escape($conn, $posted_period_start);
    $pe = DB::escape($conn, $posted_period_end);

    if ($posted_equity_acc <= 0) {
        $err = lang('@Please select an equity account to post the result to.');
    } elseif (!year_end_is_equity_account($conn, $posted_equity_acc)) {
        $err = lang('@The selected account is not an equity account.');
    } elseif (($period_err = year_end_validate_period($conn, $posted_period_start, $posted_period_end, $posted_year_id)) !== null) {
        $err = $period_err;
    } else {
        // Et år uden resultatposteringer (fx et hvilende selskab) skal også kunne lukkes - ellers kan intet senere
        // år lukkes ("luk det ældste åbne år først"). Der bogføres så ingen lukkepostering, kun lås + nyt år.
        $preview = calc_closing_lines($conn, $ps, $pe);
        if (empty($preview['lines']) && $posted_year_id <= 0) {
            $err = lang('@No income or expense postings found in the selected period - nothing to close.');
            $preview = null;
        }
    }
}

// -------------------------------------------------------------------------
// STEP 2: BOGFØR AFSLUTNINGEN (efter bekræftelse fra preview)
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_close'])) {
    $year_id      = (int)$_POST['year_id'];
    $period_start = DB::escape($conn, $_POST['period_start']);
    $period_end   = DB::escape($conn, $_POST['period_end']);
    $equity_acc   = (int)$_POST['equity_acc_id'];

    if ($equity_acc <= 0) {
        $err = lang('@Please select an equity account to post the result to.');
    } elseif (!year_end_is_equity_account($conn, $equity_acc)) {
        $err = lang('@The selected account is not an equity account.');
    } elseif (($period_err = year_end_validate_period($conn, $_POST['period_start'], $_POST['period_end'], $year_id)) !== null) {
        $err = $period_err;
    } else {
        $calc = calc_closing_lines($conn, $period_start, $period_end);
        $closing_lines = array_map(fn($l) => ['acc_id' => $l['acc_id'], 'amount' => -$l['balance']], $calc['lines']);
        $net_result = $calc['net_result'];

        $jou_id = 0;
        if (empty($closing_lines) && $year_id <= 0) {
            $err = lang('@No income or expense postings found in the selected period - nothing to close.');
        } else {
          // Hele lukningen (journalpost, ledger-linjer, låsedato, år markeret lukket) i én transaktion, og året claimes
          // atomisk (is_closed = 0) - et dobbeltklik giver ikke to lukkeposteringer.
          DB::begin_transaction($conn);
          try {
            if ($year_id > 0) {
                $claim_res = DB::prepare_and_execute($conn,
                    "UPDATE fiscal_years SET is_closed = 1 WHERE year_id = ? AND is_closed = 0", [$year_id]);
                if (!$claim_res || DB::affected_rows($conn, $claim_res) < 1) {
                    throw new Exception(lang('@This fiscal year was already closed by another, simultaneous request (race) - nothing was duplicated.'));
                }
            }

            // Opret journalpostering. Får et bilagsnummer fra den fælles tæller
            // (manglede FØR helt - årsafslutningen var dermed usporbar i
            // bilagsrækken, OG ville forblive hård-sletbar under den nyere
            // regel i ledger_view.php der kun beskytter poster MED voucher_no).
            if (!empty($closing_lines)) {
            [$jou_id, $voucher_no] = journal_insert($conn, (string)$_POST['period_end'], lang('@Year-end closing') . ' ' . $_POST['period_start'] . ' - ' . $_POST['period_end'], 'year_end_close');

            // Bogfør nulstillings-linjerne for hver income/expense-konto. Via
            // ledger_post() (ikke rå DB::insert) så created_at/user_id også
            // udfyldes, ligesom alle andre posteringsflows.
            foreach ($closing_lines as $line) {
                ledger_post($conn, $jou_id, (int)$line['acc_id'], (float)$line['amount']);
            }

            // Bogfør nettoresultatet over på egenkapitalkontoen (modsat fortegn,
            // så hele posteringen går i nul - dobbelt bogføring)
            ledger_post($conn, $jou_id, $equity_acc, $net_result);
            }

            // Opdater lock-dato, så det afsluttede år ikke kan rettes bagudrettet
            setting_set($conn, 'accounting_lock_date', $period_end);

            // Udfyld de resterende detaljer på regnskabsåret - selve
            // is_closed=1-flaget blev allerede atomisk sat/reserveret
            // ovenfor, FØR noget blev bogført.
            if ($year_id > 0) {
                $sql_close = DB::is_sqlite()
                    ? "UPDATE fiscal_years SET closed_at = CURRENT_TIMESTAMP, closed_by = ?, closing_jou_id = ?, equity_acc_id = ?, net_result = ? WHERE year_id = ?"
                    : "UPDATE fiscal_years SET closed_at = NOW(), closed_by = ?, closing_jou_id = ?, equity_acc_id = ?, net_result = ? WHERE year_id = ?";
                DB::prepare_and_execute($conn, $sql_close, [$_SESSION['user_id'], $jou_id ?: null, $equity_acc, $net_result, $year_id]);
            }

            log_action($conn, 'YEAR_END_CLOSE', $jou_id ? 'journal' : 'fiscal_years', $jou_id ?: $year_id, null,
                ['period' => "$period_start - $period_end", 'net_result' => $net_result, 'equity_acc' => $equity_acc]);

            // Næste regnskabsår oprettes her (12 måneder) - ellers fandtes intet åbent år efter den første lukning.
            $ny_start = date('Y-m-d', strtotime($period_end . ' +1 day'));
            $ny_end   = date('Y-m-d', strtotime($ny_start . ' +12 months -1 day'));      // (et forlænget første år efterfølges af et almindeligt år)
            if (!DB::fetch_assoc(DB::query($conn, "SELECT year_id FROM fiscal_years WHERE start_date <= '$ny_start' AND end_date >= '$ny_start'"))) {
                DB::insert($conn, 'fiscal_years', ['start_date' => $ny_start, 'end_date' => $ny_end, 'is_closed' => 0]);
            }

            DB::commit($conn);
          } catch (Exception $e) {
            DB::rollback($conn);
            $err = htmlspecialchars($e->getMessage());      // (vises som HTML - en databasefejl kan gengive brugerdata)
          }
        }

        if ($err === '') {
            $msg = lang('@Fiscal year closed successfully.') . ' '
                 . lang('@Net result:') . ' ' . fmt_dk($net_result) . ' ' . htmlspecialchars($global_settings['currency'] ?? 'DKK') . '. '
                 . ($jou_id ? lang('@Journal entry:') . ' ' . lang('@Voucher') . ' ' . (int)($voucher_no ?? 0) : lang('@No closing entry was needed.'));      // (bilagsnummeret som i hovedbogen - før det interne journal-id, der ikke kunne slås op)
        }
    }
}

htm_Header('@Close Fiscal Year');
showMenu();

echo "<div style='max-width:900px; margin:0 auto; padding:10px;'>";

if ($msg) htm_Alert($msg, 'success');
if ($err) htm_Alert($err, 'error');

htm_Card_('@Close Fiscal Year', 900);

if (empty($open_years)) {
    htm_Alert(lang('@No open fiscal years found. Run migrate_fiscal_years.php once to set one up.'), 'error');
} elseif (!$has_equity_accounts) {
    htm_Alert(lang('@No equity accounts found (acc_type = \'equity\'). Run migrate_equity_account.php once, or add one manually in the Chart of Accounts, before closing a fiscal year.'), 'error');
} elseif ($preview !== null) {
    // -------------------------------------------------------------------
    // VIS FORHÅNDSVISNING + BEKRÆFT-FORMULAR (intet er bogført endnu)
    // -------------------------------------------------------------------
    echo '<p style="font-size:0.9em; color:var(--text-muted);">' . lang('@Review the calculation below. Nothing has been posted yet.') . '</p>';

    // NYT: ingen advarsel fandtes om løse ender inden for den periode der lukkes - en fakturakladde/ubogført
    // udgift dateret ind i året BLIVER IKKE med i selve nulstillingen ovenfor (calc_closing_lines læser kun fra
    // ledger/journal, altså kun det der reelt er bogført), men efterlades stille i et regnskabsår der ellers
    // fremstår "lukket". Rent INFORMATIV - blokerer bevidst IKKE selve lukningen (det er bogholderens egen
    // vurdering), samme "gør opmærksom, ikke stop"-princip som index.php's "Mine opgaver"-tællere.
    $ps_chk = DB::escape($conn, $posted_period_start);
    $pe_chk = DB::escape($conn, $posted_period_end);
    $checklist = [];

    $r = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM invoices WHERE LOWER(inv_status) = 'draft' AND inv_date BETWEEN '$ps_chk' AND '$pe_chk'"));
    if ($r && (int)$r[0] > 0) $checklist[] = sprintf(lang('@%d draft invoice(s) dated within this period - they will not be included in the closing entry.'), (int)$r[0]);

    $r = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM expenses WHERE voucher_no IS NULL AND is_cancelled = 0 AND exp_date BETWEEN '$ps_chk' AND '$pe_chk'"));
    if ($r && (int)$r[0] > 0) $checklist[] = sprintf(lang('@%d unposted expense(s) dated within this period - they will not be included in the closing entry.'), (int)$r[0]);

    $r = @DB::query($conn, "SELECT COUNT(*) FROM bank_statement_temp WHERE is_processed = 0 AND trans_date BETWEEN '$ps_chk' AND '$pe_chk'");
    $r = $r ? DB::fetch_row($r) : null;
    if ($r && (int)$r[0] > 0) $checklist[] = sprintf(lang('@%d unreconciled bank line(s) dated within this period.'), (int)$r[0]);
    // Webbutikkens ubogførte dagssalg i perioden nævnes - efter lukningen kan de aldrig bogføres.
    $r = @DB::query($conn, "SELECT COUNT(DISTINCT order_date) FROM shop_orders WHERE status = 'pending_day' AND order_date BETWEEN '$ps_chk' AND '$pe_chk'");
    $r = $r ? DB::fetch_row($r) : null;
    if ($r && (int)$r[0] > 0) $checklist[] = sprintf(lang('@%d day(s) of web shop sales within this period are not booked yet - book them under Web shops first.'), (int)$r[0]);
    // Periodiseringsmåneder i perioden, der ikke er bogført - efter lukningen ligger de i en låst periode
    if (db_has_table($conn, 'accruals')) {
        require_once __DIR__ . '/inc/accrual.inc.php';
        $ye_accr = 0;
        $ar = DB::query($conn, "SELECT * FROM accruals WHERE is_cancelled = 0 AND posted_months < months");
        while ($ar && ($a = DB::fetch_assoc($ar))) for ($i = (int)$a['posted_months']; $i < (int)$a['months'] && accrual_month_end($a['start_ym'], $i) <= $pe_chk; $i++) $ye_accr++;
        if ($ye_accr > 0) $checklist[] = sprintf(lang('@%d accrual month(s) within this period are not posted yet - post them under Accruals first.'), $ye_accr);
    }
    // Afskrivninger i perioden, der ikke er kørt - samme grund
    if (db_has_table($conn, 'fixed_assets')) {
        require_once __DIR__ . '/inc/fixed_assets.inc.php';
        $ye_fa = 0;
        $fr = DB::query($conn, "SELECT * FROM fixed_assets WHERE status = 'active'");
        while ($fr && ($fa = DB::fetch_assoc($fr))) if (fa_calculate_due_depreciation($fa, (string)$posted_period_end)) $ye_fa++;
        if ($ye_fa > 0) $checklist[] = sprintf(lang('@%d fixed asset(s) have depreciation within this period that is not posted yet - run the depreciation under Fixed Assets first.'), $ye_fa);
    }

    if (!empty($checklist)) {
        htm_Banner('<i class="fa-solid fa-triangle-exclamation"></i> ' . lang('@Open items found within this period:') . '<ul style="margin:8px 0 0 20px; padding:0;">'
            . implode('', array_map(fn($t) => '<li>' . htmlspecialchars($t) . '</li>', $checklist))
            . '</ul>', 'warning');
    }

    $headers = ['@Account', '@Type', '@Balance'];
    $rows = [];
    foreach ($preview['lines'] as $l) {
        // acc_type er småt, nøglerne har stort forbogstav - de mulige nøgler står her som literaler, så skanneren finder dem:
        // '@Income', '@Expense'
        $rows[] = [
            $l['acc_id'] . ' - ' . htmlspecialchars($l['acc_name']),
            lang('@' . ucfirst($l['acc_type'])),
            '<div style="text-align:right; font-weight:bold; color:' . ($l['balance'] >= 0 ? 'green' : 'red') . ';">' . fmt_dk($l['balance']) . '</div>'
        ];
    }
    htm_Table($headers, $rows, 'preview_tbl', 100);

    echo '<div style="display:flex; justify-content:space-between; align-items:center; padding:15px 0; border-top:2px solid var(--color-primary); margin-top:10px; font-weight:bold; font-size:1.1em;">';
    echo '<span>' . lang('@Net Result') . '</span>';
    echo '<span style="color:' . ($preview['net_result'] >= 0 ? 'green' : 'red') . ';">' . fmt_dk($preview['net_result']) . ' ' . htmlspecialchars($global_settings['currency'] ?? 'DKK') . '</span>';
    echo '</div>';

    echo '<form method="post" onsubmit="' . htm_confirm_js('@Are you sure you want to close this fiscal year? This cannot be undone.') . '">';
    csrf_field();
    echo '<input type="hidden" name="year_id" value="' . $posted_year_id . '">';
    echo '<input type="hidden" name="period_start" value="' . htmlspecialchars($posted_period_start) . '">';
    echo '<input type="hidden" name="period_end" value="' . htmlspecialchars($posted_period_end) . '">';
    echo '<input type="hidden" name="equity_acc_id" value="' . $posted_equity_acc . '">';
    echo '<div style="display:flex; gap:10px; margin-top:15px;">';
    htm_Button(icon: 'fa-lock', labl: '@Close Fiscal Year', type: 'danger', styl: 'flex:2; padding:12px;', attr: 'name="confirm_close" type="submit" data-hint="'.lang('@Post the closing entry and lock this fiscal year').'"');
    htm_Button(icon: 'fa-arrow-left', labl: '@Back', type: 'secondary', link: 'year_end_close.php', styl: 'flex:1;', attr: 'data-hint="'.lang('@Cancel and choose a different period').'"');
    echo '</div>';
    echo '</form>';
} else {
    // -------------------------------------------------------------------
    // TRIN 1: VALG AF PERIODE + EGENKAPITALKONTO -> SUBMITTER TIL PREVIEW
    // -------------------------------------------------------------------
    ?>
    <p style="font-size:0.9em; color:var(--text-muted);">
        <?php echo lang('@This will zero out all income and expense accounts for the selected period and post the net result to the equity account you choose below. Nothing is posted until you confirm the preview on the next step.'); ?>
    </p>

    <form method="post">
        <?php csrf_field(); ?>
        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px; margin-bottom:15px;">
            <?php // Når et regnskabsår vælges, udfyldes periode-felterne automatisk (fillPeriod læser datoerne af valgets tekst)
            htm_Field(icon: 'fa-calendar', labl: '@Fiscal Year', name: 'year_id', type: 'sele', opti: $open_years, extr: 'id="year_id" onchange="fillPeriod(this)"', wdth: '100%');
            htm_Field(icon: 'fa-scale-balanced', labl: '@Post Result To', name: 'equity_acc_id', type: 'sele', opti: $acc_options, wdth: '100%'); ?>
        </div>

        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px; margin-bottom:20px;">
            <?php htm_Field(icon: 'fa-calendar-day', labl: '@Period Start', name: 'period_start', type: 'date', extr: 'id="period_start" required readonly', wdth: '100%');
            htm_Field(icon: 'fa-calendar-day', labl: '@Period End', name: 'period_end', type: 'date', extr: 'id="period_end" required readonly', wdth: '100%'); ?>
        </div>

        <?php
        htm_Button(
            icon: 'fa-calculator', labl: '@Calculate Preview', type: 'primary',
            styl: 'width:100%; padding:12px;', attr: 'name="preview" type="submit" data-hint="'.lang('@Calculate the closing result for this period without posting anything').'"'
        );
        ?>
    </form>

    <script>
    function fillPeriod(sel) {
        var opt = sel.options[sel.selectedIndex], t = opt ? opt.text : '';      // ("ÅÅÅÅ-MM-DD - ÅÅÅÅ-MM-DD")
        document.getElementById('period_start').value = t.substr(0, 10);
        document.getElementById('period_end').value = t.slice(-10);
    }
    document.addEventListener('DOMContentLoaded', function() {
        fillPeriod(document.getElementById('year_id'));
    });
    </script>
    <?php
}

htm_Card_end();
echo "</div>";
htm_Footer();
?>
