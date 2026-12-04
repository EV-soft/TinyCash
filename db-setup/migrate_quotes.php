<?php # /db-setup/migrate_quotes.php v:1.3.2 d:2026-11-28 i:evs
// Skift til projektroden så auth.inc.php's CWD-relative includes ('inc/...')
// virker når scriptet køres direkte fra db-setup/ (ellers 500).
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// Tilbud/ordrebekræftelse i egne tabeller (quotes/quote_lines) - et tilbud må aldrig lække ind i regnskabstal, og
// alle rapporter går ud fra, at en invoices-række er en rigtig faktura. Samme dokument hedder Tilbud eller
// Ordrebekræftelse efter status; et godkendt tilbud bliver en almindelig fakturakladde.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// --- 1. Tabellen 'quotes' ---
if (db_has_table($conn, 'quotes')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'quotes') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE quotes (
              quote_id INTEGER PRIMARY KEY AUTOINCREMENT,
              quote_no INTEGER,
              cust_id INTEGER,
              quote_date DATE,
              valid_until DATE,
              status TEXT DEFAULT 'draft',
              cust_reference TEXT,
              delivery_address TEXT,
              quote_note TEXT,
              proj_id INTEGER,
              converted_invoice_id INTEGER,
              accepted_at TIMESTAMP,
              rejected_at TIMESTAMP,
              created_by INTEGER,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          )"
        : "CREATE TABLE quotes (
              quote_id INT AUTO_INCREMENT PRIMARY KEY,
              quote_no INT,
              cust_id INT,
              quote_date DATE,
              valid_until DATE,
              status VARCHAR(20) DEFAULT 'draft',
              cust_reference VARCHAR(255),
              delivery_address TEXT,
              quote_note TEXT,
              proj_id INT,
              converted_invoice_id INT,
              accepted_at DATETIME,
              rejected_at DATETIME,
              created_by INT,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'quotes') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 2. Tabellen 'quote_lines' ---
if (db_has_table($conn, 'quote_lines')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'quote_lines') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE quote_lines (
              line_id INTEGER PRIMARY KEY AUTOINCREMENT,
              quote_id INTEGER,
              line_text TEXT,
              quantity NUMERIC,
              price_each NUMERIC,
              line_vat_rate NUMERIC,
              prod_id INTEGER,
              proj_id INTEGER
          )"
        : "CREATE TABLE quote_lines (
              line_id INT AUTO_INCREMENT PRIMARY KEY,
              quote_id INT,
              line_text TEXT,
              quantity NUMERIC(15,2),
              price_each NUMERIC(15,2),
              line_vat_rate NUMERIC(5,2),
              prod_id INT,
              proj_id INT
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        echo ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'quote_lines') . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

// --- 3. Tabellen 'quote_no_counter' - egen, atomisk nummerserie for
//     tilbud/ordrebekræftelser, adskilt fra invoice_no_counter, så de to
//     nummerserier aldrig blander sig. Samme mønster som next_invoice_no()/
//     next_voucher_no() i inc/db_connect.inc.php. ---
if (db_has_table($conn, 'quote_no_counter')) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'quote_no_counter') . "\n");
} else {
    $sql = DB::is_sqlite()
        ? "CREATE TABLE quote_no_counter (id INTEGER PRIMARY KEY, next_no INTEGER NOT NULL)"
        : "CREATE TABLE quote_no_counter (id INT PRIMARY KEY, next_no INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (DB::query($conn, $sql)) {
        DB::insert($conn, 'quote_no_counter', ['id' => 1, 'next_no' => 1]);
        echo ('[OK] ' . lang("@The table 'quote_no_counter' was created and set to start at 1.") . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang('@Done. You can now create quotes under Sales -> Quotes.') . "\n");
echo (lang('@A quote NEVER affects the general ledger, the VAT return or the aged receivables list - only when it is converted into a real invoice (after the customer accepts) is an ordinary draft invoice created, which is posted as normal from there.') . "\n");
