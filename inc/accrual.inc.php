<?php # /inc/accrual.inc.php v:1.3.3 d:2026-12-04 i:evs
# Periodisering: en omkostning (fx et års forsikring) eller en indtægt (fx et forudbetalt abonnement) fordeles over de
# måneder, den dækker. Oprettelsen flytter beløbet fra resultatkontoen til en balancekonto (forudbetalte omkostninger /
# periodeafgrænsningsposter); hver måned flyttes en del tilbage, dateret den sidste dag i måneden. Bilaget for selve
# købet/salget er bogført som normalt - periodiseringen er en efterfølgende fordeling af det bogførte beløb.

// Standard-balancekonti (standardkontoplanen 2026): 6390 Periodeafgrænsningsposter (aktiv) og 8070 (kortfristet gæld)
const ACCRUAL_ACCOUNTS = [
    'conf_acc_prepaid'  => [6390, 'asset',     '@Prepaid expenses'],
    'conf_acc_deferred' => [8070, 'liability', '@Deferred income'],
];

function accrual_acc($conn, string $key): int {
    return (int)setting($key, ACCRUAL_ACCOUNTS[$key][0]);
}
// Samlekonti som programmet selv afstemmer (debitorer, kreditorer, lager, bank, moms) - de kan ikke bære en periodisering,
// ellers passer fx debitorsaldoen ikke længere med de åbne fakturaer
function accrual_blocked_accs($conn): array {
    $s = get_settings($conn);
    $out = [];
    foreach (['conf_acc_debitor' => 8100, 'conf_acc_creditor' => 4000, 'conf_acc_inventory' => 8150, 'conf_acc_bank' => 5000,
              'conf_acc_vat' => 6900, 'conf_acc_purchase_vat' => 6910] as $k => $def) $out[(int)(($s[$k] ?? '') !== '' ? $s[$k] : $def)] = true;
    return $out;
}
function accrual_ready($conn): bool {
    return db_has_table($conn, 'accruals');
}
function accrual_ensure_schema($conn, bool $is_sqlite): array {
    $out = [];
    if (!db_has_table($conn, 'accruals')) {
        $num = $is_sqlite ? 'REAL' : 'DECIMAL(14,2)';
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE accruals (accr_id INTEGER PRIMARY KEY AUTOINCREMENT, descr TEXT NOT NULL, target_acc INTEGER NOT NULL, balance_acc INTEGER NOT NULL,
                   amount $num NOT NULL, sign INTEGER NOT NULL DEFAULT 1, src_date TEXT NOT NULL, start_ym TEXT NOT NULL, months INTEGER NOT NULL,
                   posted_months INTEGER DEFAULT 0, posted_amount $num DEFAULT 0, proj_id INTEGER, voucher_no INTEGER, jou_id INTEGER,
                   is_cancelled INTEGER DEFAULT 0, cancel_jou_id INTEGER, created_by INTEGER, created_at TEXT)"
            : "CREATE TABLE accruals (accr_id INT AUTO_INCREMENT PRIMARY KEY, descr VARCHAR(255) NOT NULL, target_acc INT NOT NULL, balance_acc INT NOT NULL,
                   amount $num NOT NULL, sign TINYINT NOT NULL DEFAULT 1, src_date DATE NOT NULL, start_ym CHAR(7) NOT NULL, months INT NOT NULL,
                   posted_months INT DEFAULT 0, posted_amount $num DEFAULT 0, proj_id INT, voucher_no INT, jou_id INT,
                   is_cancelled TINYINT DEFAULT 0, cancel_jou_id INT, created_by INT, created_at DATETIME
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? '[OK] ' . sprintf(lang("@The table '%s' was created."), 'accruals') : '[' . lang('@ERROR') . '] accruals: ' . DB::error($conn);
    } else {
        $out[] = '[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'accruals');
    }
    // Manglende balancekonti oprettes med standardkontoplanens nummer - en konto der findes, røres aldrig
    foreach (ACCRUAL_ACCOUNTS as $key => [$def, $type, $name]) {
        $acc = accrual_acc($conn, $key);
        if (tc_account_ok($conn, $acc)) continue;
        $row = ['acc_id' => $acc, 'acc_name' => lang($name), 'acc_type' => $type, 'vat_rate' => 0];
        if ($acc === $def && db_has_column($conn, 'accounts', 'std_ref_id')) $row['std_ref_id'] = $acc;
        $out[] = DB::insert($conn, 'accounts', $row)
            ? '[OK] ' . sprintf(lang("@Account %s '%s' created."), $acc, lang($name))
            : '[' . lang('@ERROR') . '] ' . sprintf(lang('@Account %s:'), $acc) . ' ' . DB::error($conn);
    }
    return $out;
}

// Den sidste dag i måned nr. $i (0 = startmåneden)
function accrual_month_end(string $start_ym, int $i): string {
    [$y, $m] = array_map('intval', explode('-', $start_ym));
    $t = mktime(0, 0, 0, $m + $i, 1, $y);
    return date('Y-m-t', $t);
}
// Månedens del: lige store dele rundet NED i hele øre, den sidste tager resten. Rundet op blev den sidste negativ ved små
// beløb (0,90 kr over 120 måneder: 119 x 0,01 og så -0,29). Er alle andre måneder bogført, tager den sidste præcis det,
// der står tilbage - også for en periodisering hvis tidligere måneder blev bogført med den gamle afrunding.
function accrual_part(array $a, int $i): float {
    $cents = (int)round((float)$a['amount'] * 100);  $n = max(1, (int)$a['months']);
    if ($i < $n - 1) return intdiv($cents, $n) / 100;
    if ((int)($a['posted_months'] ?? -1) === $n - 1) return round((float)$a['amount'] - (float)$a['posted_amount'], 2);
    return ($cents - intdiv($cents, $n) * ($n - 1)) / 100;
}
// Antal måneder der er forfaldne (månedens sidste dag er nået) men ikke bogført
function accrual_due_months(array $a, ?string $today = null): int {
    if (!empty($a['is_cancelled'])) return 0;
    $today = $today ?? date('Y-m-d');
    $due = 0;
    for ($i = (int)$a['posted_months']; $i < (int)$a['months'] && accrual_month_end($a['start_ym'], $i) <= $today; $i++) $due++;
    return $due;
}

function accrual_journal($conn, string $date, string $text, ?int $proj): array {
    return journal_insert($conn, $date, $text, 'accrual', null, $proj ?: null);
}

// Opretter en periodisering og bogfører flytningen til balancekontoen (atomisk). $p: descr, target_acc, amount, src_date,
// start_ym, months, proj_id, balance_acc (tom = standard efter kontoens type). Returnerer accr_id.
function accrual_create($conn, array $p): int {
    return DB::transaction($conn, function () use ($conn, $p) {
        $descr  = trim((string)($p['descr'] ?? ''));
        $amount = round((float)($p['amount'] ?? 0), 2);
        $months = (int)($p['months'] ?? 0);
        $date   = (string)($p['src_date'] ?? '');
        $start  = (string)($p['start_ym'] ?? '');
        if ($descr === '') throw new Exception(lang('@Enter a description.'));
        if ($amount < 0.01) throw new Exception(lang('@Enter an amount greater than 0.'));
        if ($months < 2 || $months > 120) throw new Exception(lang('@Spread over 2 to 120 months.'));
        if (!tc_is_date($date) || $date > date('Y-m-d')) throw new Exception(lang('@Enter the date of the voucher (not in the future).'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $start)) throw new Exception(lang('@Choose the first month.'));
        if (is_date_locked($conn, $date)) throw new Exception(lang('@This date is in a locked accounting period.'));
        if (is_date_locked($conn, accrual_month_end($start, 0))) throw new Exception(lang('@The first month is in a locked accounting period.'));
        $t = DB::fetch_assoc(DB::query($conn, "SELECT acc_id, acc_type FROM accounts WHERE acc_id = " . (int)($p['target_acc'] ?? 0)));
        if (!$t || !in_array($t['acc_type'], ['expense', 'income'], true)) throw new Exception(lang('@Choose an expense or income account.'));
        $sign = $t['acc_type'] === 'expense' ? 1 : -1;
        $bal  = (int)($p['balance_acc'] ?? 0) ?: accrual_acc($conn, $sign > 0 ? 'conf_acc_prepaid' : 'conf_acc_deferred');
        $b = DB::fetch_assoc(DB::query($conn, "SELECT acc_type FROM accounts WHERE acc_id = $bal"));
        if (!$b || !in_array($b['acc_type'], ['asset', 'liability'], true) || isset(accrual_blocked_accs($conn)[$bal])) throw new Exception(lang('@Choose a balance account (asset or liability) for the accrual.'));
        $proj = (int)($p['proj_id'] ?? 0);
        if ($proj > 0 && !tc_project_ok($conn, $proj)) $proj = 0;
        // Flytningen: resultatkontoen fritages for beløbet, balancekontoen bærer det, til månederne bogføres
        [$jou, $voucher] = accrual_journal($conn, $date, sprintf(lang('@Accrual over %d months: %s'), $months, $descr), $proj ?: null);
        ledger_post($conn, $jou, (int)$t['acc_id'], -$sign * $amount);
        ledger_post($conn, $jou, $bal, $sign * $amount);
        $row = ['descr' => mb_substr($descr, 0, 255), 'target_acc' => (int)$t['acc_id'], 'balance_acc' => $bal, 'amount' => $amount, 'sign' => $sign,
                'src_date' => $date, 'start_ym' => $start, 'months' => $months, 'posted_months' => 0, 'posted_amount' => 0, 'proj_id' => $proj ?: null,
                'voucher_no' => $voucher, 'jou_id' => $jou, 'is_cancelled' => 0, 'created_by' => (int)($_SESSION['user_id'] ?? 0), 'created_at' => date('Y-m-d H:i:s')];
        if (!DB::insert($conn, 'accruals', $row)) throw new Exception(DB::error($conn));
        $id = (int)DB::insert_id($conn);
        if (function_exists('log_action')) log_action($conn, 'CREATE_ACCRUAL', 'accruals', $id, null, $row);
        return $id;
    });
}

// Bogfører de forfaldne måneder for alle aktive periodiseringer (én postering pr. måned). En måned i en låst periode
// bogføres i dag i stedet (ellers sad periodiseringen fast for altid); er i dag også låst, stopper den.
// Returnerer ['months' => antal bogført, 'amount' => beløb, 'locked' => antal ikke bogført, 'late' => antal bogført i dag].
function accrual_post_due($conn, ?string $today = null): array {
    $out = ['months' => 0, 'amount' => 0.0, 'locked' => 0, 'late' => 0];
    $res = DB::query($conn, "SELECT * FROM accruals WHERE is_cancelled = 0 AND posted_months < months ORDER BY accr_id");
    $list = [];
    while ($res && ($a = DB::fetch_assoc($res))) $list[] = $a;
    foreach ($list as $a) {
        for ($k = accrual_due_months($a, $today); $k > 0; $k--) {
            $i = (int)$a['posted_months'];
            $date = accrual_month_end($a['start_ym'], $i);
            $late = false;
            if (is_date_locked($conn, $date)) {
                $date = $today ?? date('Y-m-d');
                if (is_date_locked($conn, $date)) { $out['locked']++;  break; }
                $late = true;
            }
            $part = accrual_part($a, $i);
            try { DB::transaction($conn, function () use ($conn, $a, $i, $date, $part) {
                // (kapløb: kun den kørsel der selv rykker posted_months, bogfører måneden)
                $claim = DB::query($conn, "UPDATE accruals SET posted_months = " . ($i + 1) . ", posted_amount = " . round((float)$a['posted_amount'] + $part, 2)
                    . " WHERE accr_id = " . (int)$a['accr_id'] . " AND posted_months = $i AND is_cancelled = 0");
                if (!$claim || DB::affected_rows($conn, $claim) < 1) throw new Exception('claimed');
                if (abs($part) < 0.005) return;      // (et meget lille beløb: måneden har 0,00 - intet bilag med nul-posteringer)
                [$jou] = accrual_journal($conn, $date, sprintf(lang('@Accrual %d/%d: %s'), $i + 1, (int)$a['months'], $a['descr']), !empty($a['proj_id']) ? (int)$a['proj_id'] : null);
                ledger_post($conn, $jou, (int)$a['target_acc'], (int)$a['sign'] * $part);
                ledger_post($conn, $jou, (int)$a['balance_acc'], -(int)$a['sign'] * $part);
            }); } catch (Exception $e) { if ($e->getMessage() === 'claimed') break;  throw $e; }      // (en samtidig kørsel tog måneden)
            $a['posted_months'] = $i + 1;  $a['posted_amount'] = round((float)$a['posted_amount'] + $part, 2);
            $out['months']++;  $out['amount'] += $part;  if ($late) $out['late']++;
        }
    }
    $out['amount'] = round($out['amount'], 2);
    return $out;
}

// Annullerer resten: det endnu ikke fordelte beløb føres tilbage til resultatkontoen i dag (fx en opsagt forsikring)
function accrual_cancel($conn, int $id): float {
    return DB::transaction($conn, function () use ($conn, $id) {
        $a = DB::fetch_assoc(DB::query($conn, "SELECT * FROM accruals WHERE accr_id = $id"));
        if (!$a) throw new Exception(lang('@Not found - it may already have been deleted.'));
        $rest = round((float)$a['amount'] - (float)$a['posted_amount'], 2);
        if ((int)$a['posted_months'] >= (int)$a['months'] || $rest < 0.005) throw new Exception(lang('@The accrual is already fully posted.'));
        $today = date('Y-m-d');
        if (is_date_locked($conn, $today)) throw new Exception(lang("@Today's date is in a locked accounting period and this cannot be posted."));
        $claim = DB::query($conn, "UPDATE accruals SET is_cancelled = 1 WHERE accr_id = $id AND is_cancelled = 0");
        if (!$claim || DB::affected_rows($conn, $claim) < 1) throw new Exception(lang('@The accrual has already been stopped.'));
        [$jou] = accrual_journal($conn, $today, sprintf(lang('@Accrual stopped - the rest: %s'), $a['descr']), !empty($a['proj_id']) ? (int)$a['proj_id'] : null);
        ledger_post($conn, $jou, (int)$a['target_acc'], (int)$a['sign'] * $rest);
        ledger_post($conn, $jou, (int)$a['balance_acc'], -(int)$a['sign'] * $rest);
        DB::query($conn, "UPDATE accruals SET cancel_jou_id = $jou WHERE accr_id = $id");
        if (function_exists('log_action')) log_action($conn, 'STOP_ACCRUAL', 'accruals', $id, ['is_cancelled' => 0], ['is_cancelled' => 1, 'rest' => $rest]);
        return $rest;
    });
}
