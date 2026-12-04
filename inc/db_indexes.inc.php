<?php # /inc/db_indexes.inc.php v:1.3.3 d:2026-11-28 i:evs
# Indeks på de kolonner tabellerne slås op på (fakturaens linjer, betalinger, kreditnotaer, bilagets posteringer ...).
# Uden dem gennemsøgte hver fakturaliste hele linje- og betalingstabellen for HVER faktura: 3.000 fakturaer tog 3,4 s
# at regne åbne beløb for - med indeks 21 ms. Én liste for ny installation (create_all_tables), migrationen
# (db-setup/migrate_lookup_indexes.php) og migrationsoversigten (inc/migrations.inc.php).

const TC_LOOKUP_INDEXES = [
    ['idx_invoice_lines_inv',    'invoice_lines',    'inv_id'],
    ['idx_invoice_payments_inv', 'invoice_payments', 'inv_id'],
    ['idx_invoice_fees_inv',     'invoice_fees',     'inv_id'],
    ['idx_invoices_credit_ref',  'invoices',         'credit_ref'],
    ['idx_invoices_cust',        'invoices',         'cust_id'],
    ['idx_ledger_jou',           'ledger',           'jou_id'],
    ['idx_ledger_acc',           'ledger',           'acc_id'],
    ['idx_journal_voucher',      'journal',          'voucher_no'],
    ['idx_journal_date',         'journal',          'jou_date'],
    ['idx_expenses_voucher',     'expenses',         'voucher_no'],
    ['idx_expense_lines_exp',    'expense_lines',    'exp_id'],
    ['idx_quote_lines_quote',    'quote_lines',      'quote_id'],
    ['idx_stock_movements_prod', 'stock_movements',  'prod_id'],
    ['idx_time_entries_proj',    'time_entries',     'proj_id'],
];

// De indeks der mangler - på tabeller og kolonner der findes (en tabel fra en ikke-kørt migration tæller ikke)
function tc_lookup_indexes_missing($conn): array {
    $out = [];
    foreach (TC_LOOKUP_INDEXES as [$name, $table, $col]) {
        if (!db_has_table($conn, $table) || !db_has_column($conn, $table, $col)) continue;
        if (!tc_index_exists($conn, $table, $name)) $out[] = [$name, $table, $col];
    }
    return $out;
}

// Opretter de manglende; returnerer statuslinjer ([OK] / [ERROR] som de øvrige migrationer)
function tc_lookup_indexes_apply($conn): array {
    $lines = [];
    foreach (tc_lookup_indexes_missing($conn) as [$name, $table, $col]) {
        $lines[] = DB::query($conn, "CREATE INDEX $name ON $table($col)")
            ? '[OK] ' . sprintf(lang("@Index '%s' created on %s.%s."), $name, $table, $col)
            : '[' . lang('@ERROR') . '] ' . sprintf(lang("@Could not create the index '%s':"), $name) . ' ' . DB::error($conn);
    }
    return $lines;
}
