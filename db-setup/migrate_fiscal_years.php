<?php # /db-setup/migrate_fiscal_years.php v:1.3.1 d:2026-11-21 i:evs
# Understøtter nu forskudt regnskabsår
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
require_once __DIR__ . '/../inc/php2htm.lib.php';

// -------------------------------------------------------------------------
// 1. OPRET SELVE TABELLEN (altid sikkert at genkøre)
// -------------------------------------------------------------------------
if (DB::is_sqlite()) {
    $sql = "CREATE TABLE IF NOT EXISTS fiscal_years (
        year_id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        is_closed INTEGER NOT NULL DEFAULT 0,
        closed_at TIMESTAMP,
        closed_by INTEGER,
        closing_jou_id INTEGER,
        equity_acc_id INTEGER,
        net_result NUMERIC
    )";
} else {
    $sql = "CREATE TABLE IF NOT EXISTS fiscal_years (
        year_id INT AUTO_INCREMENT PRIMARY KEY,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        is_closed TINYINT NOT NULL DEFAULT 0,
        closed_at TIMESTAMP NULL,
        closed_by INT,
        closing_jou_id INT,
        equity_acc_id INT,
        net_result DECIMAL(14,2)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
}
DB::query($conn, $sql);

// -------------------------------------------------------------------------
// 2. HÅNDTER OPRETTELSE AF NYT REGNSKABSÅR (brugerdefineret periode -
//    understøtter forskudt regnskabsår, fx 1/7-30/6, ikke kun kalenderår)
// -------------------------------------------------------------------------
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_year'])) {
    $start = $_POST['start_date'] ?? '';
    $end   = $_POST['end_date'] ?? '';

    // Et år der overlapper et andet eller ligger i den låste periode kan aldrig lukkes - og som ældste åbne år
    // blokerer det så for årsafslutningen af alle senere år (year_end_close.php)
    if (empty($start) || empty($end)) {
        $err = lang('@Fill in both start and end date.');
    } elseif (!tc_is_date($start) || !tc_is_date($end)) {
        $err = lang('@Invalid date.');
    } elseif ($end <= $start) {
        $err = lang('@End date must be after start date.');
    } elseif (is_date_locked($conn, $start)) {
        $err = lang('@The fiscal year starts on or before the accounting lock date.');
    } else {
        $check = DB::prepare_and_execute($conn, "SELECT start_date, end_date FROM fiscal_years WHERE start_date <= ? AND end_date >= ? ORDER BY start_date LIMIT 1", [$end, $start]);
        $overlap = $check ? DB::fetch_assoc($check) : null;

        if ($overlap) {
            $err = sprintf(lang('@The period overlaps the existing fiscal year %s to %s.'), substr((string)$overlap['start_date'], 0, 10), substr((string)$overlap['end_date'], 0, 10));
        } else {
            DB::insert($conn, 'fiscal_years', ['start_date' => $start, 'end_date' => $end, 'is_closed' => 0]);
            $msg = sprintf(lang('@Fiscal year created: %s to %s.'), $start, $end);
        }
    }
}

// -------------------------------------------------------------------------
// 3. VIS FORM + EKSISTERENDE REGNSKABSÅR
// -------------------------------------------------------------------------
htm_Header('@Fiscal Years Setup');
echo "<div style='max-width:700px; margin:0 auto; padding:10px;'>";

if ($msg) htm_Alert($msg, 'success');
if ($err) htm_Alert($err, 'error');

htm_Card_('@Create Fiscal Year', 700);
?>
<p style="font-size:0.9em; color:#7f8c8d;">
    <?= lang('@Enter the <strong>actual</strong> start and end of your fiscal year - it does NOT have to be the calendar year (1/1-31/12). If you have a staggered fiscal year (e.g. 1/7-30/6), enter it here. You can create several fiscal years in a row (e.g. both the current and the next), and always add more later.') ?>
</p>
<form method="post">
    <?php csrf_field(); ?>
    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px; margin-bottom:15px;">
        <div>
            <label style="font-size:0.85em; font-weight:bold; display:block; margin-bottom:5px;"><?= lang('@Start Date') ?></label>
            <input type="date" name="start_date" required value="<?php echo date('Y') . '-01-01'; ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; box-sizing:border-box;">
        </div>
        <div>
            <label style="font-size:0.85em; font-weight:bold; display:block; margin-bottom:5px;"><?= lang('@End Date') ?></label>
            <input type="date" name="end_date" required value="<?php echo date('Y') . '-12-31'; ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; box-sizing:border-box;">
        </div>
    </div>
    <?php
    htm_Button(icon: 'fa-plus', labl: '@Create Fiscal Year', type: 'success', styl: 'width:100%; padding:12px;', attr: 'name="add_year" type="submit"');
    ?>
</form>
<?php
htm_Card_end();

// Vis eksisterende regnskabsår
$existing = DB::query($conn, "SELECT year_id, start_date, end_date, is_closed FROM fiscal_years ORDER BY start_date ASC");
$rows = [];
if ($existing) {
    while ($r = DB::fetch_assoc($existing)) {
        $rows[] = [
            $r['start_date'] . ' - ' . $r['end_date'],
            $r['is_closed'] ? '<span style="color:#e74c3c; font-weight:bold;">' . lang('@Closed') . '</span>' : '<span style="color:#2ecc71; font-weight:bold;">' . lang('@Open') . '</span>'
        ];
    }
}

htm_Card_('@Existing fiscal years', 700);
if (empty($rows)) {
    echo ("<p style='color:#999;'>" . lang('@No fiscal years created yet.') . '</p>');
} else {
    htm_Table([lang('@Period'), lang('@Status')], $rows, 'fy_tbl', 50);
}
htm_Card_end();

echo "</div>";
htm_Footer();
?>
