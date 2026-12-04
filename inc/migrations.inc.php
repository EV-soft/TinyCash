<?php # /inc/migrations.inc.php v:1.3.4 d:2026-11-30 i:evs
// Alle kendte databasemigrationer med et live statustjek - fælles for run_migrate.php (oversigten) og systemsundheden på
// forsiden (inc/health.inc.php). En ny migration tilføjes nederst i migration_registry().

// --- Generiske statustjek, genbrugt af flere migrationer nedenfor ---
function rm_account_exists($conn, $acc_id) {
    $res = DB::query($conn, "SELECT acc_id FROM accounts WHERE acc_id = " . (int)$acc_id);
    return ($res && DB::fetch_assoc($res));
}
function rm_trigger_exists($conn, $name) {
    if (DB::is_sqlite()) {
        $res = DB::query($conn, "SELECT name FROM sqlite_master WHERE type='trigger' AND name='$name'");
        return ($res && DB::fetch_assoc($res));
    }
    $res = DB::query($conn, "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = '$name'");
    return ($res && DB::fetch_assoc($res));
}
// Findes alle landepakkens momskoder? (den der fjerner en kode med vilje, kan bare køre migrationen igen - den er idempotent)
function rm_vat_codes_complete($conn) {
    foreach ((array)tc_country_pack('vat.codes', []) as $vc) {
        if (is_array($vc) && isset($vc['id']) && !DB::fetch_assoc(DB::prepare_and_execute($conn, "SELECT vat_id FROM vat_codes WHERE vat_id = ?", [(string)$vc['id']]))) return false;
    }
    return true;
}
function rm_migration_logged($conn, $key) {
    if (!db_has_table($conn, 'system_migrations')) return false;
    $res = DB::query($conn, "SELECT id FROM system_migrations WHERE migration_key = '" . DB::escape($conn, $key) . "'");
    return ($res && DB::fetch_assoc($res));
}

// --- Alle kendte migrationer, ældste til nyeste (også db_migrate.php, som ikke følger navnekonventionen) ---
// label/desc er engelske nøgler: run_migrate.php og inc/health.inc.php viser dem med lang('@' . ...) - de danske (og
// andre sprogs) tekster står i json-data/languages.json. Nøglerne bruges dynamisk, så et oprydningsværktøj ser dem ikke.
function migration_registry(): array {
    return [
    ['file' => 'db_migrate.php', 'label' => 'Currency columns (July 2026)', 'desc' => 'currency on expenses/invoices/journal/invoice_lines/transactions. Runs all of them at once (not one script per column like the rest of the list).',
     'check' => fn($c) => db_has_column($c, 'invoices', 'currency') && db_has_column($c, 'expenses', 'currency')],
    // TILFØJET: fandtes i db-setup/, gør sit arbejde korrekt og er fuldt idempotent, men var slet ikke listet her
    // og lå ikke linket noget andet sted i appen - en admin, der havde brug for den (ældre installationer uden
    // login_log-tabellen), kunne kun finde den ved at gætte det præcise filnavn.
    ['file' => 'fix_login_log.php', 'label' => 'Login log (repair of older installations)', 'desc' => 'Only creates the login_log table if it is missing - for installations set up before the table was part of the normal setup.',
     'check' => fn($c) => db_has_table($c, 'login_log')],
    ['file' => 'migration_projects.php',        'label' => 'Project module (v1.3.0 additions)',   'desc' => 'expenses.exp_type + projects.note_expenses/note_income/note_general. Requires that the projects table already exists.',
     'check' => fn($c) => db_has_column($c, 'expenses', 'exp_type') && db_has_column($c, 'projects', 'note_expenses')],
    ['file' => 'migrate_equity_account.php',     'label' => 'Equity account',                    'desc' => 'Creates the standard equity account (3000) if it is missing.',
     'check' => fn($c) => rm_account_exists($c, 3000) || tc_equity_account($c) > 0],      // (eller en anden egenkapitalkonto, fx standardkontoplanens)
    ['file' => 'migrate_liability_account.php',  'label' => 'Liability account',                           'desc' => 'Creates the standard liability account (4000) if it is missing.',
     'check' => fn($c) => rm_account_exists($c, 4000) || tc_role_account($c, 'conf_acc_creditor', 4000) > 0],
    ['file' => 'migrate_fiscal_years.php',       'label' => 'Fiscal years',                          'desc' => 'The fiscal_years table (supports a fiscal year that differs from the calendar year).',
     'check' => fn($c) => db_has_table($c, 'fiscal_years')],
    ['file' => 'migrate_cust_reference.php',     'label' => 'Customer reference on invoices',            'desc' => 'invoices.cust_reference (for example an order number or EAN).',
     'check' => fn($c) => db_has_column($c, 'invoices', 'cust_reference')],
    ['file' => 'migrate_cancelled_by.php',       'label' => 'Cancelled-by on expenses',              'desc' => 'expenses.cancelled_by.',
     'check' => fn($c) => db_has_column($c, 'expenses', 'cancelled_by')],
    ['file' => 'migration_credit.php',           'label' => 'Credit note support',            'desc' => 'invoices.credit_ref + expenses.no_attachment_reason/cancelled_by.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'credit_ref')],
    ['file' => 'migration_auto_backup.php',      'label' => 'Automatic backup - default settings', 'desc' => 'Seeds the settings keys for the automatic encrypted off-site backup.',
     'check' => fn($c) => rm_migration_logged($c, 'auto_backup_settings_2026_08_04')],
    ['file' => 'migrate_invoice_currency.php',   'label' => 'Foreign currency on invoices',            'desc' => 'invoices.orig_currency + exch_rate (if missing, an invoice cannot be saved at all).',
     'check' => fn($c) => db_has_column($c, 'invoices', 'orig_currency')],
    ['file' => 'migrate_ledger_audit.php',       'label' => 'Audit fields on the general ledger',          'desc' => 'ledger.created_at + user_id.',
     'check' => fn($c) => db_has_column($c, 'ledger', 'created_at')],
    ['file' => 'migrate_voucher_counter.php',    'label' => 'Shared voucher number without gaps',         'desc' => 'The voucher_counter table - without it, voucher numbers fall back to a best-effort MAX+1 (not fully gap-free across posting types).',
     'check' => fn($c) => db_has_table($c, 'voucher_counter')],
    ['file' => 'migrate_invoice_no_counter.php', 'label' => 'Shared invoice number counter',          'desc' => 'The invoice_no_counter table - fixes a race condition in the old "MAX(invoice_no)+1" pattern.',
     'check' => fn($c) => db_has_table($c, 'invoice_no_counter')],
    ['file' => 'migrate_append_only_ledger.php', 'label' => 'Append-only general ledger at database level',  'desc' => 'SQLite/MySQL triggers that prevent deleting or changing a posted journal or ledger entry, whatever the access path. The last item of the bookkeeping act review.',
     'check' => fn($c) => rm_trigger_exists($c, 'trg_journal_no_delete_posted')],
    ['file' => 'migrate_invoice_reminders.php',  'label' => 'Reminders for overdue invoices',      'desc' => 'invoices.reminder_sent_at + reminder_count.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'reminder_sent_at')],
    ['file' => 'migrate_invoice_payments.php',   'label' => 'Partial payment of invoices',         'desc' => 'The invoice_payments table - tracks every single payment against an invoice.',
     'check' => fn($c) => db_has_table($c, 'invoice_payments')],
    ['file' => 'migrate_recurring_invoices.php', 'label' => 'Recurring invoices',             'desc' => 'The recurring_invoices + recurring_invoice_lines tables.',
     'check' => fn($c) => db_has_table($c, 'recurring_invoices')],
    ['file' => 'migrate_bank_integration.php',   'label' => 'Bank integration (PSD2)',        'desc' => 'The bank_connections table (Enable Banking - GoCardless closed for new sign-ups in July 2025).',
     'check' => fn($c) => db_has_table($c, 'bank_connections') && db_has_column($c, 'bank_connections', 'state_token')],
    ['file' => 'migrate_2fa.php',                'label' => 'Two-factor login (2FA)',                'desc' => 'users.totp_secret/totp_enabled/totp_recovery_codes.',
     'check' => fn($c) => db_has_column($c, 'users', 'totp_enabled')],
    ['file' => 'migrate_menu_visibility.php',    'label' => 'Menu visibility per user level',      'desc' => 'The menu_visibility table - controls which menu items are shown to which user levels (System -> Maintenance -> Menu Visibility).',
     'check' => fn($c) => db_has_table($c, 'menu_visibility')],
    ['file' => 'migrate_product_sku_unique.php', 'label' => 'Unique SKU on products',               'desc' => 'Unique index on products.prod_sku (+ empty SKUs become NULL) - closes a race where two simultaneous product creations could get the same SKU.',
     'check' => fn($c) => tc_index_exists($c, 'products', 'idx_products_sku_unique')],
    ['file' => 'migrate_suppliers.php',          'label' => 'Supplier module',                      'desc' => 'The suppliers table + expenses.supplier_id/due_date/paid_date - supplier master data and "not paid yet" expenses (the creditor side of the aging report).',
     'check' => fn($c) => db_has_table($c, 'suppliers') && db_has_column($c, 'expenses', 'paid_date')],
    ['file' => 'migrate_fixed_assets.php',       'label' => 'Fixed assets / depreciation',          'desc' => 'The fixed_assets table + standard accounts 8200/2600 - an asset register with real, posted straight-line depreciation.',
     'check' => fn($c) => db_has_table($c, 'fixed_assets')],
    ['file' => 'migrate_quotes.php',             'label' => 'Quotes / order confirmations',              'desc' => 'The quotes/quote_lines/quote_no_counter tables - quotes never affect the bookkeeping, they are only converted to a draft invoice after acceptance.',
     'check' => fn($c) => db_has_table($c, 'quotes')],
    ['file' => 'migrate_time_tracking.php',      'label' => 'Time tracking',                     'desc' => 'The time_entries table + projects.default_hourly_rate - hours logged per project that can be collected into a draft invoice ("Create invoice from hours").',
     'check' => fn($c) => db_has_table($c, 'time_entries')],
    ['file' => 'migrate_currency_gainloss.php',  'label' => 'Currency gain/loss on payment',         'desc' => 'Account 7200 "Currency gain/loss" - used by the bank reconciliation when a foreign invoice is closed with an exchange difference between the posted and the received amount in your base currency.',
     'check' => fn($c) => rm_account_exists($c, 7200) || tc_role_account($c, 'conf_acc_fx', 7200) > 0],
    // TILFØJET (bruger-rapporteret: langsom sidevisning ved sideskift): tre
    // manglende indekser fundet under samme fejlsøgning som rettede
    // inc/auto_backup.inc.php's tidsstempel-bug (se filens egen header-
    // kommentar) - uden dem var auto_backup_check()'s ændrings-tjek (kørt på
    // hver sidevisning, hver 7. dag) fulde tabel-scanninger.
    ['file' => 'migrate_auto_backup_indexes.php', 'label' => 'Indexes for the automatic backup check',   'desc' => 'Indexes on audit_log.log_date, expenses.created_at and journal.created_at - used by the automatic backup check (run on every page view) to find out whether anything changed since the last backup.',
     'check' => fn($c) => tc_index_exists($c, 'audit_log', 'idx_audit_log_date') && tc_index_exists($c, 'expenses', 'idx_expenses_created') && tc_index_exists($c, 'journal', 'idx_journal_created')],
    // TILFØJET: denne liste er en hårdkodet registrering, ikke en mappe-scanning af db-setup/ - en ny migration
    // bliver ALDRIG synlig her af sig selv, uanset hvor idempotent/korrekt selve scriptet er. Se.
    ['file' => 'migrate_customer_no_reminders.php', 'label' => 'Opt out of reminders per customer',          'desc' => 'customers.cust_no_reminders - excludes a customer from payment reminders, enforced both in the interface and on the server.',
     'check' => fn($c) => db_has_column($c, 'customers', 'cust_no_reminders')],
    ['file' => 'migrate_customer_credit_limit.php', 'label' => 'Credit limit per customer',                'desc' => 'customers.credit_limit - an optional credit limit; the balance warning when creating an invoice also checks the total outstanding against it.',
     'check' => fn($c) => db_has_column($c, 'customers', 'credit_limit')],
    ['file' => 'migrate_bad_debt_account.php',       'label' => 'Bad debt account',                'desc' => 'Creates the standard account 7100 "Bad debt loss" - used when an uncollectable invoice is written off as a loss (invoice -> "Write off as bad debt").',
     'check' => fn($c) => rm_account_exists($c, 7100) || tc_role_account($c, 'conf_acc_bad_debt', 7100) > 0],
    ['file' => 'migrate_stock.php',                  'label' => 'Goods receipt and stock count',      'desc' => 'The stock_movements table and the inventory account 8150 "Inventory" - goods receipt, stock count and posting of the inventory value.',
     'check' => fn($c) => db_has_table($c, 'stock_movements') && tc_role_account($c, 'conf_acc_inventory', 8150) > 0],
    ['file' => 'migrate_reminder_fees.php',          'label' => 'Reminder fees are posted',                'desc' => 'The invoice_fees table and the fee account 1090 "Reminder fees" (VAT-free) - a reminder fee is posted on the debtor and added to the invoice when the reminder is sent. Without the migration no fee is charged.',
     'check' => fn($c) => db_has_table($c, 'invoice_fees') && tc_role_account($c, 'conf_acc_reminder_fee', 1090) > 0],
    ['file' => 'migrate_account_budgets.php',        'label' => 'Budget per account',                      'desc' => 'The account_budgets table - one annual budget amount per account, set on Account Budgets and compared with the actual figures on the income statement.',
     'check' => fn($c) => db_has_table($c, 'account_budgets')],
    ['file' => 'migrate_user_active_status.php',     'label' => 'Deactivate user account',                 'desc' => 'users.is_active - lets an administrator deactivate a user account (blocks new logins and ends an active session at once, checked on every page load).',
     'check' => fn($c) => db_has_column($c, 'users', 'is_active')],
    ['file' => 'migrate_field_visibility.php',       'label' => 'Right-click hide for fields',             'desc' => 'The field_visibility table - the same principle as menu visibility, but for single form fields (credit limit, reminder opt-out, account status, bad debt account and others).',
     'check' => fn($c) => db_has_table($c, 'field_visibility')],
    ['file' => 'migrate_bank_consent_expiry.php',    'label' => 'PSD2 consent expiry date',              'desc' => 'bank_connections.consent_expires_at - warns before the consent of an automatic bank connection expires, instead of it silently stopping. Requires the bank integration migration.',
     'check' => fn($c) => db_has_column($c, 'bank_connections', 'consent_expires_at')],
    ['file' => 'migrate_invoice_line_discount.php',  'label' => 'Discount per invoice line',                 'desc' => 'invoice_lines.discount_pct - an optional percentage discount per line, deducted from the net amount before VAT.',
     'check' => fn($c) => db_has_column($c, 'invoice_lines', 'discount_pct')],
    ['file' => 'migrate_prod_stock_decimal.php',     'label' => 'Stock quantity with decimals (MySQL)',       'desc' => 'products.prod_stock INT -> DECIMAL(15,3) on MySQL - decimals (for example 7.5 kg) were cut off. SQLite is not affected.',
     'check' => function ($c) { if (DB::is_sqlite()) return true; $r = DB::query($c, "SHOW COLUMNS FROM products LIKE 'prod_stock'"); $col = $r ? DB::fetch_assoc($r) : null; return $col && stripos((string)$col['Type'], 'int') === false; }],
    ['file' => 'migrate_product_category.php',       'label' => 'Product categories',                     'desc' => 'products.prod_category - an optional group/category field, used by the "sales per category" panel on the inventory page.',
     'check' => fn($c) => db_has_column($c, 'products', 'prod_category')],
    ['file' => 'migrate_customer_language.php',      'label' => 'Invoice language per customer',           'desc' => 'customers.cust_language - the invoice can be shown and sent in the customer\'s own language instead of the bookkeeper\'s, if filled in.',
     'check' => fn($c) => db_has_column($c, 'customers', 'cust_language')],
    ['file' => 'migrate_expense_lines.php',          'label' => 'Split expenses over several accounts',  'desc' => 'expense_lines - an expense/voucher can be split over several accounts (and projects) instead of only one.',
     'check' => fn($c) => db_has_table($c, 'expense_lines') && db_has_column($c, 'expense_lines', 'proj_id')],
    ['file' => 'migrate_trash_bin.php',              'label' => 'Trash bin for customers/suppliers',      'desc' => 'customers/suppliers.deleted_at - "Delete" becomes a restorable soft delete instead of permanent, see the trash bin.',
     'check' => fn($c) => db_has_column($c, 'customers', 'deleted_at')],
    ['file' => 'migrate_product_ean.php',            'label' => 'EAN/barcode on products',            'desc' => 'products.prod_ean - an optional barcode field.',
     'check' => fn($c) => db_has_column($c, 'products', 'prod_ean')],
    ['file' => 'migrate_supplier_bank_details.php',  'label' => 'Supplier bank details',             'desc' => 'suppliers.supplier_reg_no/supplier_account_no - needed for the CSV export for bank payment (Supplier Payment Export).',
     'check' => fn($c) => db_has_column($c, 'suppliers', 'supplier_reg_no')],
    ['file' => 'migrate_invoice_templates.php',      'label' => 'Invoice templates (line bundles)',       'desc' => 'invoice_line_templates/invoice_line_template_items - save and reuse a named set of invoice lines.',
     'check' => fn($c) => db_has_table($c, 'invoice_line_templates')],
    ['file' => 'migrate_template_discount.php',      'label' => 'Discount on invoice templates',             'desc' => 'invoice_line_template_items.discount_pct - an invoice template also saves the line discount (requires Invoice templates).',
     'check' => fn($c) => !db_has_table($c, 'invoice_line_template_items') || db_has_column($c, 'invoice_line_template_items', 'discount_pct')],
    ['file' => 'migrate_credit_note_no.php',         'label' => 'Credit note number series',                 'desc' => 'invoices.credit_note_no + credit_note_no_counter - credit notes get their own customer-facing number.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'credit_note_no')],
    ['file' => 'migrate_bank_match_rules.php',       'label' => 'Bank matching rules',                'desc' => 'bank_match_rules - "if the description contains X -> account Y", suggested automatically in the bank reconciliation and managed under Bank Matching Rules.',
     'check' => fn($c) => db_has_table($c, 'bank_match_rules')],
    ['file' => 'migrate_customer_contacts.php',      'label' => 'Several contact persons per customer',        'desc' => 'customer_contacts - a customer can have several named contact persons (for example a separate invoice recipient).',
     'check' => fn($c) => db_has_table($c, 'customer_contacts')],
    ['file' => 'migrate_invoice_external_ref.php',   'label' => 'Webhook invoices (external order id)',  'desc' => 'invoices.external_ref + index - lets the invoice webhook recognise and refuse a repeated call instead of creating the same invoice twice.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'external_ref') && tc_index_exists($c, 'invoices', 'idx_invoices_external_ref')],
    ['file' => 'migrate_journal_created_by.php',     'label' => 'User id on journal entries (BEK 811)',   'desc' => 'journal.created_by + upgrades the append-only triggers (extends trg_journal_restrict_update_posted and adds trg_expenses_no_delete_posted/trg_expenses_restrict_update_posted). Run it even if journal.created_by already exists, to upgrade the triggers.',
     'check' => fn($c) => db_has_column($c, 'journal', 'created_by')],
    ['file' => 'migrate_bank_reconciliations.php',   'label' => 'Saved bank reconciliations (BEK 811)',       'desc' => 'bank_reconciliations - turns a completed bank reconciliation into a permanent, dated, append-only record instead of an on-demand view only.',
     'check' => fn($c) => db_has_table($c, 'bank_reconciliations')],
    ['file' => 'migrate_account_guidance.php',       'label' => 'Posting guidance per account (BEK 811)', 'desc' => 'accounts.guidance - free-text posting guidance per account, shown on the account, the chart of accounts and the manual journal entry.',
     'check' => fn($c) => db_has_column($c, 'accounts', 'guidance')],
    ['file' => 'migrate_account_status.php',         'label' => 'Chart of accounts visibility',                'desc' => 'accounts.acc_status (active / dimmed / off) - only the accounts you use appear in the selection lists; the Danish Business Authority\'s standard chart of accounts can then be imported (off) on the chart of accounts page.',
     'check' => fn($c) => db_has_column($c, 'accounts', 'acc_status')],
    ['file' => 'migrate_recurring_expenses.php',     'label' => 'Recurring expenses',                        'desc' => 'recurring_expenses - templates that create an unposted expense every period.',
     'check' => fn($c) => db_has_table($c, 'recurring_expenses')],
    ['file' => 'migrate_recurring_anchor_day.php',   'label' => 'Day of the month on recurring templates',     'desc' => 'recurring_invoices/recurring_expenses.anchor_day - a template on the 29th or 30th keeps its day after February instead of moving to the last day of the month.',
     'check' => fn($c) => (!db_has_table($c, 'recurring_invoices') || db_has_column($c, 'recurring_invoices', 'anchor_day')) && (!db_has_table($c, 'recurring_expenses') || db_has_column($c, 'recurring_expenses', 'anchor_day'))],
    ['file' => 'migrate_mail_log.php',              'label' => 'Mail log',                              'desc' => 'mail_log - all outgoing mail is logged centrally (Mail Log).',
     'check' => fn($c) => db_has_table($c, 'mail_log')],
    ['file' => 'migrate_product_cost_price.php',     'label' => 'Cost price on products',                     'desc' => 'products.prod_cost_price - margin / contribution per product.',
     'check' => fn($c) => db_has_column($c, 'products', 'prod_cost_price')],
    ['file' => 'migrate_quote_followup.php',         'label' => 'Quote follow-up',                  'desc' => 'quotes.followup_sent_at / followup_count - reminder about quotes that are waiting for an answer.',
     'check' => fn($c) => db_has_column($c, 'quotes', 'followup_count')],
    ['file' => 'migrate_shop_connections.php',       'label' => 'Web shops',                           'desc' => 'shop_connections/shop_orders - connect a web shop with its own choices (invoice per order or total sales per day, automatic posting, clearing account ...).',
     'check' => fn($c) => db_has_table($c, 'shop_connections') && db_has_table($c, 'shop_orders') && db_has_column($c, 'shop_connections', 'pay_link')],
    ['file' => 'migrate_invoice_layouts.php',        'label' => 'Several invoice layouts',                  'desc' => 'invoice_layouts/invoice_layout_blocks + customers.cust_layout_id + invoices.inv_layout_id - save several named layouts in Design Mode, choose a layout per customer and per invoice (the PDF follows). The current layout becomes "Standard".',
     'check' => fn($c) => db_has_table($c, 'invoice_layouts') && db_has_column($c, 'invoices', 'inv_layout_id') && db_has_column($c, 'invoice_layouts', 'doc_type') && db_has_table($c, 'invoice_layout_shapes')],      // (doc_type: egne tilbudslayouts; shapes: grafik i layouts)
    ['file' => 'migrate_customer_ean.php',           'label' => 'EAN number on customers',                  'desc' => 'customers.cust_ean - public customers receive the OIOUBL e-invoice on their EAN number instead of the CVR number.',
     'check' => fn($c) => db_has_column($c, 'customers', 'cust_ean')],
    ['file' => 'migrate_vat_code_types.php',         'label' => 'Type of VAT codes',                     'desc' => 'vat_codes.vat_type - sales, purchase, EU goods/services, export, exempt or reverse charge. The basis of the VAT return fields (country packs).',
     'check' => fn($c) => db_has_column($c, 'vat_codes', 'vat_type')],
    ['file' => 'migrate_party_country.php',          'label' => 'Country and VAT number on customers/suppliers', 'desc' => 'customers.cust_country/cust_vat_id and suppliers.country/vat_id - the basis of EU trade and country packs. An empty country = the company\'s own country.',
     'check' => fn($c) => db_has_column($c, 'customers', 'cust_vat_id') && (!db_has_table($c, 'suppliers') || db_has_column($c, 'suppliers', 'vat_id'))],
    ['file' => 'migrate_eu_vat_codes.php',           'label' => 'VAT codes for EU trade and export',     'desc' => 'The country pack\'s VAT codes for EU sales, export and purchases with reverse charge (the VAT return\'s EU/export boxes and VAT on purchases abroad). Links the standard chart\'s foreign accounts.',
     'check' => fn($c) => db_has_column($c, 'vat_codes', 'vat_type') && rm_vat_codes_complete($c)],
    ['file' => 'migrate_customer_peppol_id.php',     'label' => 'Peppol ID on customers',                   'desc' => 'customers.cust_peppol_id - the customer\'s address in the Peppol network for Peppol BIS 3 e-invoices (for example 0184:12345678). Empty = derived from EAN/CVR.',
     'check' => fn($c) => db_has_column($c, 'customers', 'cust_peppol_id')],
    ['file' => 'migrate_oss.php',                    'label' => 'EU-OSS on invoices',                   'desc' => 'invoices.inv_oss - the destination country of a sale to a private customer in another EU country (EU-OSS). The basis of the OSS return.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'inv_oss') && db_has_column($c, 'invoices', 'inv_oss_off')],      // (inv_oss_off: ydelse beskattet i eget land)
    ['file' => 'migrate_ioss.php',                   'label' => 'IOSS on invoices and web shops',      'desc' => 'invoices.inv_ioss - the destination country of an IOSS sale (goods worth at most 150 EUR sent from a country outside the EU to a consumer in the EU) and shop_connections.ioss. The basis of the monthly IOSS return.',
     'check' => fn($c) => db_has_column($c, 'invoices', 'inv_ioss') && (!db_has_table($c, 'shop_connections') || db_has_column($c, 'shop_connections', 'ioss'))],
    ['file' => 'migrate_lookup_indexes.php',       'label' => 'Indexes for lookups',                 'desc' => 'Indexes on the columns the tables are looked up by (invoice lines, payments, credit notes, postings, expense lines ...) - without them every invoice list scanned all lines and payments for each invoice, which got very slow with thousands of invoices.',
     'check' => function ($c) { require_once __DIR__ . '/db_indexes.inc.php'; return !tc_lookup_indexes_missing($c); }],
    ['file' => 'migrate_payroll.php',              'label' => 'Payroll (payslips) and employees',    'desc' => 'employees + payslips and the payroll accounts (standard chart of accounts numbers, only if missing) - register the figures from a payslip made in a payroll system, and TinyCash posts them.',
     'check' => fn($c) => db_has_table($c, 'employees') && db_has_table($c, 'payslips')],
    ['file' => 'migrate_accruals.php',             'label' => 'Accruals',                            'desc' => 'accruals + the balance accounts 6390/8070 (standard chart of accounts numbers, only if missing) - spread a posted expense or income over the months it covers.',
     'check' => fn($c) => db_has_table($c, 'accruals')],
    ['file' => 'migrate_mitid.php',                'label' => 'Log in with MitID',                   'desc' => 'users.mitid_sub - the fixed MitID id from the broker, so a user can link MitID and log in with it (optional, set up under [mitid] in env.ini). No CPR number is stored.',
     'check' => fn($c) => db_has_column($c, 'users', 'mitid_sub')],
    ['file' => 'migrate_writeoff_flag.php',        'label' => 'Write-offs are marked',               'desc' => 'invoice_payments.is_writeoff - a write-off as bad debt is marked on the payment row instead of being recognised by its translated note, so a written-off invoice can never be credited.',
     'check' => fn($c) => db_has_column($c, 'invoice_payments', 'is_writeoff')],
    ];
}

// De migrationer der ikke er kørt på denne installation (et statustjek der fejler, tæller som ikke kørt)
function migrations_pending($conn): array {
    $out = [];
    foreach (migration_registry() as $m) {
        try { $ok = (bool)$m['check']($conn); } catch (\Throwable $e) { $ok = false; }
        if (!$ok) $out[] = $m;
    }
    return $out;
}
