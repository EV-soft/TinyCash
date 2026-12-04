<?php # /inc/payroll.inc.php v:1.3.3 d:2026-12-02 i:evs
# Løn (model A - lønbilag): lønnen beregnes og indberettes i et lønsystem (Danløn, DataLøn ...) eller hos revisor.
# TinyCash registrerer lønsedlens tal pr. medarbejder og måned, kontrollerer at de går op, og bogfører ét bilag:
# udgifterne (bruttoløn, arbejdsgivers ATP/pension, feriepenge) og de skyldige beløb (A-skat, AM-bidrag, ATP,
# pension, feriepenge, nettoløn eller banken). TinyCash beregner IKKE skat og indberetter ikke til e-Indkomst.

// Konti pr. rolle - indstilling => [standardkonto (Erhvervsstyrelsens standardkontoplan 2026), type, navn]
const PAYROLL_ACCOUNTS = [
    'conf_acc_pay_salary'      => [2845, 'expense',   '@Salaries (AM-liable A-income)'],
    'conf_acc_pay_atp_er'      => [2898, 'expense',   '@ATP, employer'],
    'conf_acc_pay_pension_er'  => [2910, 'expense',   '@Pensions, employer'],
    'conf_acc_pay_holiday'     => [2860, 'expense',   '@Holiday pay'],
    'conf_acc_pay_atax'        => [7920, 'liability', '@A-tax payable'],
    'conf_acc_pay_am'          => [7940, 'liability', '@AM contribution payable'],
    'conf_acc_pay_atp'         => [7960, 'liability', '@ATP contribution payable'],
    'conf_acc_pay_pension'     => [8000, 'liability', '@Other pension payable'],
    'conf_acc_pay_holiday_liab'=> [7900, 'liability', '@Holiday pay payable'],
    'conf_acc_pay_net'         => [7860, 'liability', '@Salaries payable'],
];

function payroll_acc($conn, string $key): int {
    $v = get_settings($conn)[$key] ?? '';
    return (int)($v !== '' ? $v : PAYROLL_ACCOUNTS[$key][0]);
}

function payroll_ready($conn): bool {
    return db_has_table($conn, 'employees') && db_has_table($conn, 'payslips');
}

// Tabeller + manglende konti (statuslinjer som de øvrige migrationer)
function payroll_ensure_schema($conn, bool $is_sqlite): array {
    $out = [];
    if (!db_has_table($conn, 'employees')) {
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE employees (emp_id INTEGER PRIMARY KEY AUTOINCREMENT, emp_no TEXT, emp_name TEXT NOT NULL, emp_cpr TEXT,
                   emp_email TEXT, emp_phone TEXT, emp_address TEXT, emp_reg_no TEXT, emp_account_no TEXT, emp_pension_pct REAL,
                   emp_start TEXT, emp_end TEXT, emp_note TEXT, proj_id INTEGER, is_active INTEGER DEFAULT 1, created_at TEXT)"
            : "CREATE TABLE employees (emp_id INT AUTO_INCREMENT PRIMARY KEY, emp_no VARCHAR(20), emp_name VARCHAR(150) NOT NULL, emp_cpr VARCHAR(255),
                   emp_email VARCHAR(150), emp_phone VARCHAR(50), emp_address VARCHAR(255), emp_reg_no VARCHAR(10), emp_account_no VARCHAR(20),
                   emp_pension_pct DECIMAL(5,2), emp_start DATE, emp_end DATE, emp_note TEXT, proj_id INT, is_active TINYINT DEFAULT 1, created_at DATETIME
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? '[OK] ' . sprintf(lang("@The table '%s' was created."), 'employees') : '[' . lang('@ERROR') . '] employees: ' . DB::error($conn);
    } else {
        $out[] = '[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'employees');
    }
    if (!db_has_table($conn, 'payslips')) {
        $num = $is_sqlite ? 'REAL' : 'DECIMAL(14,2)';
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE payslips (pay_id INTEGER PRIMARY KEY AUTOINCREMENT, emp_id INTEGER NOT NULL, period TEXT NOT NULL, pay_date TEXT NOT NULL,
                   gross $num NOT NULL, am_contrib $num DEFAULT 0, a_tax $num DEFAULT 0, atp_emp $num DEFAULT 0, atp_er $num DEFAULT 0,
                   pension_emp $num DEFAULT 0, pension_er $num DEFAULT 0, holiday_pay $num DEFAULT 0, net_pay $num NOT NULL,
                   paid_now INTEGER DEFAULT 0, bank_acc INTEGER, proj_id INTEGER, note TEXT, voucher_no INTEGER, jou_id INTEGER,
                   is_cancelled INTEGER DEFAULT 0, cancel_jou_id INTEGER, created_by INTEGER, created_at TEXT)"
            : "CREATE TABLE payslips (pay_id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, period CHAR(7) NOT NULL, pay_date DATE NOT NULL,
                   gross $num NOT NULL, am_contrib $num DEFAULT 0, a_tax $num DEFAULT 0, atp_emp $num DEFAULT 0, atp_er $num DEFAULT 0,
                   pension_emp $num DEFAULT 0, pension_er $num DEFAULT 0, holiday_pay $num DEFAULT 0, net_pay $num NOT NULL,
                   paid_now TINYINT DEFAULT 0, bank_acc INT, proj_id INT, note VARCHAR(255), voucher_no INT, jou_id INT,
                   is_cancelled TINYINT DEFAULT 0, cancel_jou_id INT, created_by INT, created_at DATETIME, INDEX (emp_id), INDEX (period)
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? '[OK] ' . sprintf(lang("@The table '%s' was created."), 'payslips') : '[' . lang('@ERROR') . '] payslips: ' . DB::error($conn);
    } else {
        $out[] = '[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'payslips');
    }
    // Manglende konti oprettes med standardkontoplanens nummer - en konto der findes, røres aldrig
    foreach (PAYROLL_ACCOUNTS as $key => [$def, $type, $name]) {
        $acc = payroll_acc($conn, $key);
        if (tc_account_ok($conn, $acc)) continue;
        // (standardnummeret er standardkontoplanens konto - SAF-T kræver henvisningen, og kontoplansskiftet genkender den)
        $row = ['acc_id' => $acc, 'acc_name' => lang($name), 'acc_type' => $type, 'vat_rate' => 0];
        if ($acc === $def && db_has_column($conn, 'accounts', 'std_ref_id')) $row['std_ref_id'] = $acc;
        $out[] = DB::insert($conn, 'accounts', $row)
            ? '[OK] ' . sprintf(lang("@Account %s '%s' created."), $acc, lang($name))
            : '[' . lang('@ERROR') . '] ' . sprintf(lang('@Account %s:'), $acc) . ' ' . DB::error($conn);
    }
    return $out;
}

// --- CPR-nummer: krypteret i databasen (AES-256-GCM), vist maskeret ---
// Nøglen: CPR_KEY i inc/data/env.ini - ellers en nøglefil inc/data/cpr.key, der laves første gang (tag den med i backup)
function payroll_cpr_key(): string {
    static $key = null;
    if ($key !== null) return $key;
    $ini = @parse_ini_file(__DIR__ . '/data/env.ini', true) ?: [];
    $raw = '';
    foreach ($ini as $k => $v) {
        if ($k === 'CPR_KEY') $raw = (string)$v;
        if (is_array($v) && !empty($v['CPR_KEY'])) $raw = (string)$v['CPR_KEY'];
    }
    if ($raw === '') {
        $file = __DIR__ . '/data/cpr.key';
        if (!is_file($file)) {
            // Kun en ny nøgle, når intet CPR-nummer er gemt endnu: mangler nøglefilen efter en flytning eller gendannelse,
            // ville en ny nøgle tavst gøre alle gemte numre ulæselige (og blande to nøgler i tabellen)
            global $conn;
            if ($conn && db_has_table($conn, 'employees')
                && DB::fetch_row(DB::query($conn, "SELECT 1 FROM employees WHERE emp_cpr LIKE 'v1:%' LIMIT 1"))) {
                throw new Exception(lang('@The key for CPR numbers is missing (CPR_KEY in env.ini or inc/data/cpr.key).'));
            }
            if (@file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX) === false) {
                throw new Exception(lang('@The key for CPR numbers could not be saved - the folder inc/data must be writable.'));
            }
        }
        $raw = trim((string)@file_get_contents($file));
    }
    if ($raw === '') throw new Exception(lang('@The key for CPR numbers is missing (CPR_KEY in env.ini or inc/data/cpr.key).'));
    return $key = hash('sha256', $raw, true);
}
function payroll_cpr_encrypt(string $cpr): string {
    $cpr = preg_replace('/\D/', '', $cpr);
    if ($cpr === '') return '';
    $iv = random_bytes(12);
    $ct = openssl_encrypt($cpr, 'aes-256-gcm', payroll_cpr_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}
function payroll_cpr_decrypt(?string $stored): string {
    if (!$stored || !str_starts_with($stored, 'v1:')) return '';
    $b = base64_decode(substr($stored, 3), true);
    if ($b === false || strlen($b) < 29) return '';
    $pt = openssl_decrypt(substr($b, 28), 'aes-256-gcm', payroll_cpr_key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    return $pt === false ? '' : $pt;
}
// Kun fødselsdatoen vises i lister: 010180-XXXX
function payroll_cpr_mask(?string $stored): string {
    if (!$stored) return '';
    try { $c = payroll_cpr_decrypt($stored); } catch (Throwable $e) { $c = ''; }
    // (et gemt nummer der ikke kan læses - forkert eller manglende nøgle - vises ikke som "intet CPR-nummer")
    if ($c === '') return '⚠ ' . lang('@cannot be read (CPR key)');
    return strlen($c) === 10 ? substr($c, 0, 6) . '-XXXX' : ($c !== '' ? '******' : '');
}

// --- Lønbilag ---
// Tallene fra lønsedlen (alle >= 0). Returnerer ['net' => nettoløn] eller kaster en fejl med forklaring.
function payroll_check(array $p): array {
    foreach (['gross', 'am_contrib', 'a_tax', 'atp_emp', 'atp_er', 'pension_emp', 'pension_er', 'holiday_pay'] as $f) {
        if (!is_numeric($p[$f] ?? 0) || (float)($p[$f] ?? 0) < 0) throw new Exception(lang('@Amounts must be 0 or more.'));
    }
    if ((float)$p['gross'] <= 0) throw new Exception(lang('@Enter the gross salary.'));
    $net = round((float)$p['gross'] - (float)$p['am_contrib'] - (float)$p['a_tax'] - (float)$p['atp_emp'] - (float)$p['pension_emp'], 2);
    if ($net < 0) throw new Exception(lang('@The deductions are larger than the gross salary.'));
    // Kontrol mod lønsedlens nettoløn, når den er tastet
    if (isset($p['net_control']) && $p['net_control'] !== null && abs((float)$p['net_control'] - $net) >= 0.005) {
        throw new Exception(sprintf(lang('@The figures do not add up: gross minus deductions is %s, but the payslip says %s.'), fmt_dk($net), fmt_dk((float)$p['net_control'])));
    }
    return ['net' => $net];
}

// Bogfører ét lønbilag (atomisk). $p: emp_id, period (YYYY-MM), pay_date, beløbene, paid_now, bank_acc, proj_id, note.
function payroll_post($conn, array $p): int {
    // Beløbene til øre FØR nettolønnen regnes - ellers blev nettolønnen regnet af de uafrundede tal og hver postering
    // afrundet for sig ("100,006" og to gange "0,003" gav et bilag 0,01 i ubalance)
    foreach (['gross', 'am_contrib', 'a_tax', 'atp_emp', 'atp_er', 'pension_emp', 'pension_er', 'holiday_pay'] as $f) {
        if (isset($p[$f]) && is_numeric($p[$f])) $p[$f] = round((float)$p[$f], 2);
    }
    return DB::transaction($conn, function () use ($conn, $p) {
        global $global_settings;
        $chk = payroll_check($p);
        $net = $chk['net'];
        $emp = DB::fetch_assoc(DB::query($conn, "SELECT emp_id, emp_name FROM employees WHERE emp_id = " . (int)$p['emp_id']));
        if (!$emp) throw new Exception(lang('@Choose an employee.'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)$p['period'])) throw new Exception(lang('@Choose the pay period.'));
        if (!tc_is_date((string)$p['pay_date'])) throw new Exception(lang('@Please enter a valid date.'));
        if (is_date_locked($conn, $p['pay_date'])) throw new Exception(lang('@This date is in a locked accounting period.'));
        // Bogføringsdatoen skal ligge tæt på lønperioden (måneden før til to måneder efter) - en tastefejl i året
        // bogførte ellers lønnen tavst i et andet regnskabsår
        $pm = (int)substr($p['period'], 0, 4) * 12 + (int)substr($p['period'], 5, 2);
        $dm = (int)substr($p['pay_date'], 0, 4) * 12 + (int)substr($p['pay_date'], 5, 2);
        if ($dm < $pm - 1 || $dm > $pm + 2) throw new Exception(lang('@The posting date is far from the pay period - check the year and month.'));
        $paid_now = !empty($p['paid_now']);
        $bank = $paid_now ? (int)($p['bank_acc'] ?: ($global_settings['conf_acc_bank'] ?? 5000)) : 0;
        // Nettolønnen må kun krediteres en bankkonto (valglisten) eller standardbanken - ikke en vilkårlig konto fra formularen
        if ($bank > 0 && $bank !== (int)($global_settings['conf_acc_bank'] ?? 0)
            && !DB::fetch_row(DB::query($conn, "SELECT 1 FROM accounts WHERE acc_id = $bank AND acc_type = 'bank'"))) {
            throw new Exception(lang('@Choose a bank account.'));
        }
        $proj = (int)($p['proj_id'] ?? 0);
        if ($proj > 0 && !tc_project_ok($conn, $proj)) $proj = 0;

        [$jou, $voucher] = journal_insert($conn, (string)$p['pay_date'], sprintf(lang('@Salary %s: %s'), $p['period'], $emp['emp_name']), 'payroll', null, $proj ?: null);
        $a = fn(string $k) => payroll_acc($conn, $k);
        $post = function (int $acc, float $amt) use ($conn, $jou) { if (abs($amt) >= 0.005) ledger_post($conn, $jou, $acc, round($amt, 2)); };
        // Debet: udgifterne
        $post($a('conf_acc_pay_salary'), (float)$p['gross']);
        $post($a('conf_acc_pay_atp_er'), (float)$p['atp_er']);
        $post($a('conf_acc_pay_pension_er'), (float)$p['pension_er']);
        $post($a('conf_acc_pay_holiday'), (float)$p['holiday_pay']);
        // Kredit: det skyldige og nettolønnen (banken, når den er udbetalt nu)
        $post($a('conf_acc_pay_atax'), -(float)$p['a_tax']);
        $post($a('conf_acc_pay_am'), -(float)$p['am_contrib']);
        $post($a('conf_acc_pay_atp'), -((float)$p['atp_emp'] + (float)$p['atp_er']));
        $post($a('conf_acc_pay_pension'), -((float)$p['pension_emp'] + (float)$p['pension_er']));
        $post($a('conf_acc_pay_holiday_liab'), -(float)$p['holiday_pay']);
        $post($paid_now ? $bank : $a('conf_acc_pay_net'), -$net);

        $row = ['emp_id' => (int)$emp['emp_id'], 'period' => $p['period'], 'pay_date' => $p['pay_date'], 'net_pay' => $net,
                'paid_now' => $paid_now ? 1 : 0, 'bank_acc' => $bank ?: null, 'proj_id' => $proj ?: null, 'note' => trim((string)($p['note'] ?? '')) ?: null,
                'voucher_no' => $voucher, 'jou_id' => $jou, 'is_cancelled' => 0, 'created_by' => (int)($_SESSION['user_id'] ?? 0), 'created_at' => date('Y-m-d H:i:s')];
        foreach (['gross', 'am_contrib', 'a_tax', 'atp_emp', 'atp_er', 'pension_emp', 'pension_er', 'holiday_pay'] as $f) $row[$f] = round((float)$p[$f], 2);
        if (!DB::insert($conn, 'payslips', $row)) throw new Exception(DB::error($conn));
        $pay_id = (int)DB::insert_id($conn);
        if (function_exists('log_action')) log_action($conn, 'POST_PAYSLIP', 'payslips', $pay_id, null, $row);
        return $pay_id;
    });
}

// Annullerer et lønbilag med en modpostering dateret i dag (bogføringsloven: intet slettes)
function payroll_cancel($conn, int $pay_id): int {
    return DB::transaction($conn, function () use ($conn, $pay_id) {
        global $global_settings;
        $ps = DB::fetch_assoc(DB::query($conn, "SELECT * FROM payslips WHERE pay_id = $pay_id"));
        if (!$ps) throw new Exception(lang('@Not found - it may already have been deleted.'));
        $today = date('Y-m-d');
        if (is_date_locked($conn, $today)) throw new Exception(lang("@Today's date is in a locked accounting period and this cannot be posted."));
        $claim = DB::query($conn, "UPDATE payslips SET is_cancelled = 1 WHERE pay_id = $pay_id AND is_cancelled = 0");
        if (!$claim || DB::affected_rows($conn, $claim) < 1) throw new Exception(lang('@This payslip has already been cancelled.'));
        $orig = DB::fetch_assoc(DB::query($conn, "SELECT voucher_no, jou_text, proj_id FROM journal WHERE jou_id = " . (int)$ps['jou_id']));
        [$jou, $voucher] = journal_insert($conn, $today, sprintf(lang('@Cancellation of payslip (voucher %s)'), $orig['voucher_no'] ?? '') . ': ' . ($orig['jou_text'] ?? ''),
            'payroll', null, !empty($orig['proj_id']) ? (int)$orig['proj_id'] : null);
        $res = DB::query($conn, "SELECT acc_id, amount FROM ledger WHERE jou_id = " . (int)$ps['jou_id']);
        while ($res && ($l = DB::fetch_assoc($res))) ledger_post($conn, $jou, (int)$l['acc_id'], -(float)$l['amount'], true);
        DB::query($conn, "UPDATE payslips SET cancel_jou_id = $jou WHERE pay_id = $pay_id");
        if (DB::query($conn, "UPDATE journal SET is_cancelled = 1 WHERE jou_id = " . (int)$ps['jou_id'] . " AND is_cancelled = 0") === false) throw new Exception(DB::error($conn));
        if (function_exists('log_action')) log_action($conn, 'CANCEL_PAYSLIP', 'payslips', $pay_id, ['is_cancelled' => 0], ['is_cancelled' => 1, 'voucher_no' => $voucher]);
        return $voucher;
    });
}

// Pr. måned: hvad skal betales (det bogførte på de skyldige konti for lønbilagene i perioden)
function payroll_month_totals($conn, string $period): array {
    $r = DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT COUNT(*) AS n, COALESCE(SUM(gross),0) AS gross, COALESCE(SUM(am_contrib),0) AS am, COALESCE(SUM(a_tax),0) AS atax,
            COALESCE(SUM(atp_emp + atp_er),0) AS atp, COALESCE(SUM(pension_emp + pension_er),0) AS pension, COALESCE(SUM(holiday_pay),0) AS holiday,
            COALESCE(SUM(net_pay),0) AS net, COALESCE(SUM(CASE WHEN paid_now = 0 THEN net_pay ELSE 0 END),0) AS net_unpaid
        FROM payslips WHERE period = ? AND is_cancelled = 0", [$period])) ?: [];
    return array_map('floatval', $r);
}

// Gemmer lønkontiene (kun kendte nøgler og konti der findes, af rollens type) - tom = standardkontoen.
// Returnerer antallet der IKKE blev gemt (fx bruttoløn på en gældskonto ville vende lønnen om i regnskabet).
function payroll_save_accounts($conn, array $in): int {
    $bad = 0;
    foreach (PAYROLL_ACCOUNTS as $key => $def) {
        if (!array_key_exists($key, $in)) continue;
        $acc = (int)$in[$key];
        if ($acc > 0 && !DB::fetch_row(DB::query($conn, "SELECT 1 FROM accounts WHERE acc_id = $acc AND acc_type = '" . $def[1] . "'"))) { $bad++;  continue; }
        if ($acc > 0 && $acc !== $def[0]) setting_set($conn, $key, (string)$acc);  else setting_delete($conn, $key);      // (standardkontoen gemmes ikke)
    }
    if (function_exists('tc_settings_forget')) tc_settings_forget();
    return $bad;
}

// Løn er et modul, der slås til under Indstillinger (som Projekter) - slået fra skjules menuen og siderne viser en besked
function payroll_module_on(): bool {
    return setting('module_payroll', '0') == '1';
}
