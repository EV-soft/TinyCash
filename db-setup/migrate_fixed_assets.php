<?php # /db-setup/migrate_fixed_assets.php v:1.3.2 d:2026-11-28 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Anlægsaktiver: et kartotek (fixed_assets) med én kontrolkonto pr. kategori i kontoplanen. Anskaffelsen bogføres
// direkte (DEBET aktiv, KREDIT bank), afskrivning lineært pr. hel måned (DEBET afskrivning, KREDIT aktiv), og
// afhændelse fjerner restværdien og bogfører gevinst/tab.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// --- 1. Tabellen 'fixed_assets' ---
if (db_has_table($conn, 'fixed_assets')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'fixed_assets') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE fixed_assets (
              asset_id INTEGER PRIMARY KEY AUTOINCREMENT,
              asset_name TEXT NOT NULL,
              description TEXT,
              acquisition_date DATE NOT NULL,
              acquisition_cost NUMERIC NOT NULL,
              residual_value NUMERIC DEFAULT 0,
              useful_life_years INTEGER NOT NULL DEFAULT 5,
              asset_account_id INTEGER NOT NULL,
              depreciation_account_id INTEGER NOT NULL,
              accumulated_depreciation NUMERIC DEFAULT 0,
              last_depreciated_date DATE,
              status TEXT NOT NULL DEFAULT 'active',
              disposed_date DATE,
              disposal_proceeds NUMERIC,
              voucher_no INTEGER,
              proj_id INTEGER,
              created_by INTEGER,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          )"
        : "CREATE TABLE fixed_assets (
              asset_id INT AUTO_INCREMENT PRIMARY KEY,
              asset_name VARCHAR(255) NOT NULL,
              description TEXT,
              acquisition_date DATE NOT NULL,
              acquisition_cost DECIMAL(12,2) NOT NULL,
              residual_value DECIMAL(12,2) DEFAULT 0,
              useful_life_years INT NOT NULL DEFAULT 5,
              asset_account_id INT NOT NULL,
              depreciation_account_id INT NOT NULL,
              accumulated_depreciation DECIMAL(12,2) DEFAULT 0,
              last_depreciated_date DATE,
              status VARCHAR(20) NOT NULL DEFAULT 'active',
              disposed_date DATE,
              disposal_proceeds DECIMAL(12,2),
              voucher_no INT,
              proj_id INT,
              created_by INT,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'fixed_assets') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 2. Standard-konti til anlægsaktiver, samme mønster som
//     migrate_liability_account.php/migrate_equity_account.php - oprettes
//     kun hvis kontonummeret ikke allerede er i brug til noget andet. ---
function fa_ensure_account($conn, $acc_id, $acc_name, $acc_type) {
    $check = DB::query($conn, "SELECT acc_id, acc_name, acc_type FROM accounts WHERE acc_id = " . (int)$acc_id);
    $row = $check ? DB::fetch_assoc($check) : null;
    if ($row) {
        if ($row['acc_type'] !== $acc_type) {
            echo (sprintf(lang("@[NOTE] Account %s already exists as '%s' (type: %s) - NOT '%s' as expected. If needed, create another account manually in the Chart of Accounts and choose it instead when you create a fixed asset."), $acc_id, $row['acc_name'], $row['acc_type'], $acc_type) . "\n");
        } else {
            echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@Account %s already exists ('%s')."), $acc_id, $row['acc_name']) . "\n");
        }
        return;
    }
    $ok = DB::insert($conn, 'accounts', [
        'acc_id' => $acc_id, 'acc_name' => $acc_name, 'acc_type' => $acc_type, 'vat_code' => null, 'vat_rate' => 0,
    ]);
    echo $ok ? ('[OK] ' . sprintf(lang("@Account %s '%s' (type: %s) created."), $acc_id, $acc_name, $acc_type) . "\n") : ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
}

fa_ensure_account($conn, 8200, 'Anlægsaktiver (driftsmidler og inventar)', 'asset');
fa_ensure_account($conn, 2600, 'Af- og nedskrivninger af anlægsaktiver', 'expense');

echo ("\n" . lang('@Done. You can now register fixed assets under Accounting -> Fixed assets.') . "\n");
echo (lang('@The two suggested accounts (8200/2600) are only preselected defaults - you can choose other existing accounts per asset in the form if you want to split by asset category (e.g. land/buildings separately).') . "\n");
