<?php # /db-setup/migrate_suppliers.php v:1.3.3 d:2026-12-02 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Leverandører: stamdata (suppliers) koblet til udgifter via expenses.supplier_id (fritekstfeltet supplier bevares).
// due_date/paid_date giver leverandørgæld: en ubetalt udgift krediterer kreditorkontoen, betalingen banken.
// Eksisterende udgifter blev betalt på deres egen dato - backfill paid_date = exp_date.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// --- 1. Tabellen 'suppliers' ---
if (db_has_table($conn, 'suppliers')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'suppliers') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE suppliers (
              supplier_id INTEGER PRIMARY KEY AUTOINCREMENT,
              supplier_name TEXT NOT NULL,
              contact_person TEXT,
              address TEXT,
              cvr TEXT,
              phone TEXT,
              email TEXT,
              payment_days INTEGER DEFAULT 8,
              notes TEXT,
              is_active INTEGER DEFAULT 1,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          )"
        : "CREATE TABLE suppliers (
              supplier_id INT AUTO_INCREMENT PRIMARY KEY,
              supplier_name VARCHAR(255) NOT NULL,
              contact_person VARCHAR(255),
              address TEXT,
              cvr VARCHAR(20),
              phone VARCHAR(50),
              email VARCHAR(255),
              payment_days INT DEFAULT 8,
              notes TEXT,
              is_active TINYINT(1) DEFAULT 1,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'suppliers') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 2. expenses.supplier_id (valgfri kobling til suppliers, fritekstfeltet
//     'supplier' bevares uændret som visnings-/AI-scan-felt) ---
if (db_has_column($conn, 'expenses', 'supplier_id')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'supplier_id', 'expenses') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "ALTER TABLE expenses ADD COLUMN supplier_id INTEGER"
        : "ALTER TABLE expenses ADD COLUMN supplier_id INT";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'supplier_id', 'expenses') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 3. expenses.due_date / paid_date (leverandørgæld) ---
if (db_has_column($conn, 'expenses', 'due_date')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'due_date', 'expenses') . "\n");
} else {
    if (DB::query($conn, "ALTER TABLE expenses ADD COLUMN due_date DATE")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'due_date', 'expenses') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

if (db_has_column($conn, 'expenses', 'paid_date')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'paid_date', 'expenses') . "\n");
} else {
    if (DB::query($conn, "ALTER TABLE expenses ADD COLUMN paid_date DATE")) {
        echo ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), 'paid_date', 'expenses') . "\n");

        // Bagudkompatibilitet (se filens header-kommentar): ALLE eksisterende
        // udgifter har allerede krediteret banken direkte ved oprettelse -
        // de skal betragtes som betalt på deres egen dato, IKKE som en
        // pludselig bunke "skyldige" beløb i den nye restanceliste.
        $backfill = DB::query($conn, "UPDATE expenses SET paid_date = exp_date WHERE paid_date IS NULL");
        if ($backfill) {
            echo ('[OK] ' . lang('@Existing expenses marked as paid on their original date (backward compatibility).') . "\n");
        } else {
            echo ('[' . lang('@ERROR') . '] Bagudkompatibilitets-backfill: ') . DB::error($conn) . "\n";
        }
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. You can now create suppliers under Purchases -> Suppliers and see the aged payables list under Accounting -> Reports -> Aging Report.') . "\n");
echo (lang("@Remember to set 'Default creditor account' under Company Settings if you want to use 'Not paid yet' when registering an expense.") . "\n");
