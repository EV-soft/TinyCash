<?php # /inc/menu.inc.php v:1.3.4 d:2026-12-02 i:evs
# Menuen: get_menu_structure() + showMenu(); synligheden pr. niveau styres af tabellen menu_visibility.
// Menutræet ét sted - bruges både af showMenu() og menu_visibility.php, så de ikke glider fra hinanden. $conn kan
// være null (før login) - modulbaserede punkter udelades så.
function get_menu_structure($conn): array {
    $module_projects = false;  $module_payroll = false;
    // Momsangivelse og årsrapport følger landepakken (tc_pack_feature); siderne spærrer selv via require_country_feature
    $has_vat_report = true;  $has_annual = true;  $has_oss = false;  $has_ioss = false;  $has_eu_list = false;  $has_saft = false;
    if ($conn) {
        $company_settings = get_settings($conn);
        $module_projects  = !empty($company_settings['module_projects']) && $company_settings['module_projects'] == '1';
        $module_payroll   = !empty($company_settings['module_payroll']) && $company_settings['module_payroll'] == '1';      // (Løn vises kun med modulet slået til)
        $has_vat_report   = tc_pack_feature('vat_report');
        $has_annual       = tc_pack_feature('annual_report');
        $has_oss          = tc_pack_feature('oss');
        $has_ioss         = ioss_registered();      // (kun når virksomheden har et IOSS-nummer - ordningen er sjælden)
        $has_eu_list      = tc_pack_feature('eu_sales_list');
        $has_saft         = tc_pack_feature('saft_dk') || tc_pack_feature('saft_no');      // (dansk eller norsk SAF-T - export_saft.php)
    }

    $menu = [
        'index.php'  => ['label' => '🏠 ' . lang('@Overview'),   'hint' => lang('@Dashboard and quick stats')],
        // search.php flyttet UD af selve menuen (bruger-anmodet) - har i
        // stedet fået sin egen flydende knap, samme mønster som notesblokken
        // (se inc/notepad.inc.php + inc/htm_page.lib.php's htm_Footer()).
        'sales'      => ['label' => '📄 ' . lang('@Sales'),      'hint' => lang('@Manage invoices and customers'),
            'submenu' => [
                // Grupperet: fakturaer - tilbud - kunder og opfølgning (før én lang liste uden opdeling)
                'sales_hub.php'              => '🚀 ' . lang('@Sales Hub Dashboard'),
                'invoice_edit.php?id=0'      => '✳️ ' . lang('@Create New Invoice'),
                'recurring_invoices.php'     => '🔁 ' . lang('@Recurring Invoices'),
                'mail_inbox.php?box=invoice' => '🗂️ ' . lang('@Invoice Copies Inbox'),
                '---_s1'                     => '---',
                // NYT (bruger-anmodet): Tilbud/Ordrebekræftelse - se
                // db-setup/migrate_quotes.php for den fulde begrundelse.
                'quote_list.php'             => '📝 ' . lang('@Quotes'),
                'quote_edit.php?id=0'        => '✳️ ' . lang('@Create New Quote'),
                // NYT: parallel til reminders.php, blot for udløbne/snart-udløbne SENDTE tilbud i stedet for
                // forfaldne fakturaer - se db-setup/migrate_quote_followup.php.
                'quote_followup.php'         => '📨 ' . lang('@Quote Follow-up'),
                '---_s2'                     => '---',
                // NYT: "Indkøb" har et direkte underpunkt til leverandørlisten (supplier_list.php), men "Salg"
                // havde intet tilsvarende direkte punkt til kundelisten - kun den kombinerede fakturaoversigt
                // (sales_hub.php, allerede linket ovenfor). Kundelisten lever selv inde i sales_hub.php (der
                // findes ingen separat customer_list.php), så punktet her peger på samme side med et anker
                // (#c_card, sales_hub.php's kundekort-formular-id) direkte til kundesektionen, i stedet for at
                // duplikere kundelisten i en helt ny fil.
                'sales_hub.php#c_card'       => '🤝 ' . lang('@Customers'),
                'reminders.php'              => '⏰ ' . lang('@Payment Reminders'),
                // NYT: masse-udsendelse af kontoudtog til alle kunder med en åben saldo - hidtil kunne
                // customer_statement_send.php kun sende ét kontoudtog ad gangen, manuelt pr. kunde.
                'customer_statements.php'    => '📊 ' . lang('@Account Statements'),
                // NYT: ingen side kunne samle ALT om én kunde til ét dokument til en GDPR-indsigtsanmodning - se
                // filens egen kommentar for hvorfor sletning/anonymisering bevidst ikke er en del af det.
                'customer_data_export.php'   => '🔒 ' . lang('@Customer Data Export (GDPR)'),
            ]],
        'expenses'   => ['label' => '🛒 ' . lang('@Purchases'),   'hint' => lang('@Manage expenses, vouchers and supplier invoices'),
            'submenu' => [
                'expense_list.php'           => '📋 ' . lang('@Expense List'),
                'expense_edit.php?id=0'      => '📥 ' . lang('@Register Expense'),
                'recurring_expenses.php'     => '🔁 ' . lang('@Recurring Expenses'),
                'supplier_list.php'          => '🏭 ' . lang('@Suppliers'),
                // NYT (bruger-anmodet, "kan bogholderen ønske sig mere",
                // runde 31): CSV-eksport til bankbetaling af flere udgifter
                // på én gang - se filens egen kommentar for scope.
                'supplier_payment_export.php'=> '🏦 ' . lang('@Supplier Payment Export'),
                '---'                        => '---',
                'mail_inbox.php?box=voucher' => '📬 ' . lang('@Voucher Inbox'),
            ]],
        'inventory'  => ['label' => '📦 ' . lang('@Inventory'),   'hint' => lang('@Stock levels and products'),
            'submenu' => [
                'inventory_status.php'       => '📉 ' . lang('@Stock Status'),
                'picking_list.php'           => '📋 ' . lang('@Picking and Packing List'),
                'stock_receipt.php'          => '📥 ' . lang('@Goods Receipt'),
                'stock_count.php'            => '🧮 ' . lang('@Stock Count'),
                'product_edit.php?id=0'      => '✳️ ' . lang('@Create New Product'),
            ]],
        // Løn (model A - lønbilag fra et lønsystem bogføres; inc/payroll.inc.php). Fortroligt: kun niveau 3 som standard.
        'payroll'    => ['label' => '💵 ' . lang('@Payroll'),     'hint' => lang('@Payslips and employees'),
            'submenu' => [
                'payslip_list.php'           => '📃 ' . lang('@Payslips'),
                'payslip_edit.php'           => '✳️ ' . lang('@Register Payslip'),
                'employee_list.php'          => '🧑 ' . lang('@Employees'),
            ]],
        'accounting' => ['label' => '💰 ' . lang('@Accounting'),  'hint' => lang('@Ledger, banking, reports and settings'),
            'submenu' => [
                // Et punkt med egen flyout står øverst i sin liste - flyout'en åbner ud for punktets egen position og ville ellers
                // løbe ud over vinduets underkant.
                'reports' => ['label' => '📊 ' . lang('@Reports') . ' <span style="float:right">▶</span>',
                    'submenu' => array_merge(
                        [
                            // Revision rummer kun kontrollerne - kontokort/saldobalance er almindelige rapporter (nedenfor), og logfilerne er
                            // samlet under System -> Logfiler.
                            'audit' => ['label' => '🔍 ' . lang('@Audit') . ' <span style="float:right">▶</span>',
                                'submenu' => [
                                    'sequence_check.php'            => '🔢 ' . lang('@Sequence Number Check'),
                                    'entry_balance_check.php'       => '⚖️ ' . lang('@Journal Entry Balance Check'),
                                    'subledger_reconciliation.php'  => '🔗 ' . lang('@Subledger Reconciliation'),
                                    'bank_balance_check.php'        => '🏦 ' . lang('@Bank Balance Reconciliation'),
                                    'vat_reconciliation.php'        => '🧾 ' . lang('@VAT Reconciliation'),
                                    'segregation_audit.php'         => '👀 ' . lang('@Segregation of Duties Audit'),      // (fire-øjne-princippet - 👤 var mørkegrå på den mørke menu)
                                    // bilagsarkivet for ét regnskabsår til revisor/bogføringslovens 5-års opbevaringspligt
                                    'voucher_archive_export.php'    => '🗃️ ' . lang('@Voucher Archive Export'),
                                ]],
                            'account_card.php'        => '🗒️ ' . lang('@Account Card'),
                            'trial_balance.php'       => '🧮 ' . lang('@Trial Balance'),
                        ],
                        $has_vat_report ? ['vat_report.php' => '🧾 ' . lang('@VAT Report')] : [],
                        $has_eu_list ? ['eu_sales_list.php' => '📋 ' . lang('@EU sales without VAT')] : [],
                        $has_oss ? ['oss_report.php' => '🇪🇺 ' . lang('@EU-OSS Return')] : [],
                        $has_ioss ? ['ioss_report.php' => '📦 ' . lang('@IOSS Return')] : [],
                        [
                            'aging_report.php'       => '📆 ' . lang('@Aging Report'),
                            'report_income.php'      => '📊 ' . lang('@Profit & Loss Report'),
                            'budget_edit.php'        => '🎯 ' . lang('@Account Budgets'),
                            'balance_sheet.php'      => '⚖️ ' . lang('@Balance Sheet'),
                        ],
                        $has_annual ? ['annual_report.php' => '📜 ' . lang('@Annual Report')] : [],
                        // SAF-T til myndighederne (dansk eller norsk) - før kun at finde via Indstillinger
                        $has_saft ? ['export_saft.php' => '📤 ' . lang('@SAF-T Export')] : []
                    )],
                '---_1'                      => '---',
                // Hovedbog og Diverse postering er det daglige arbejde, ikke rapporter - og årsafslutningen manglede i menuen
                'ledger_view.php'            => '📖 ' . lang('@General Ledger'),
                'journal_entry.php'          => '✍️ ' . lang('@Manual Journal Entry'),
                'year_end_close.php'         => '📅 ' . lang('@Year-end closing'),
                '---_4'                      => '---',
                'bank_import_step1.php'      => '📥 ' . lang('@Import Bank File'),
                'bank_integration.php'       => '🏦 ' . lang('@Bank Integration (PSD2)'),
                'reconcile_list.php'         => '⚖️ ' . lang('@Bank Reconciliation'),
                'bank_rules.php'             => '🧲 ' . lang('@Bank Matching Rules'),
                'settings_fees.php'          => '⚙️ ' . lang('@Bank Fee Rules'),      // (bankgebyrer ved afstemningen - ikke rykkergebyrer)
                '---'                        => '---',
                'fixed_asset_list.php'       => '🏗️ ' . lang('@Fixed Assets'),
                'accruals.php'               => '📆 ' . lang('@Accruals'),
                'chart_of_accounts.php'      => '📑 ' . lang('@Chart of Accounts'),
                'vat_codes.php'              => '🧾 ' . lang('@VAT Codes & Rates'),      // (bogføringsopsætning ved kontoplanen - stod under System)
            ]],
        /* 'production' => ['label' => '🛠️ ' . lang('@Production'),  'hint' => lang('@Production lines and management'),
            'submenu' => [
                'xx.php'                     => '📉 ' . lang('@No content'),
            ]], */ 
        'system'     => ['label' => '⚙️ ' . lang('@System'),      'hint' => lang('@Settings and user management'),
            'submenu' => [
                // "Vedligeholdelse" har en flyout med otte punkter - derfor allerøverst.
                'maintenance'              => ['label' => '🛠️ ' . lang('@Maintenance') . ' <span style="float:right">▶</span>',
                    'submenu' => [
                        'backup.php'              => '📥 ' . lang('@Backup Management'),
                        'backup_restore.php'      => '🔄 ' . lang('@Restore System'),
                        // NYT: verificerer en backup uden at overskrive den rigtige database - se filens egen
                        // kommentar.
                        'backup_test_restore.php' => '🧪 ' . lang('@Backup Test Restore'),
                        'setup_chart.php'         => ['label' => '📑 ' . lang('@Chart of Accounts Proposal'), 'hint' => lang('@Only Danish layout')],
                        'run_migrate.php'         => ['label' => '📦 ' . lang('@Database migration'),         'hint' => lang('@Update database structure')],
                        'db-setup/migrate_engine.php' => ['label' => '🔀 ' . lang('@Convert Database Engine'),  'hint' => lang('@Convert the ledger between SQLite and MySQL')],
                        'translation_manager.php' => '🌐 ' . lang('@Language Editor'),
                        'menu_visibility.php'     => '👁️ ' . lang('@Menu Visibility'),
                    ]],
                // De fire logfiler samlet ét sted - login-historik og mail-log stod før under Regnskab -> Rapporter -> Revision
                'logs'                     => ['label' => '📜 ' . lang('@Logs') . ' <span style="float:right">▶</span>',
                    'submenu' => [
                        'audit_log.php'           => '📜 ' . lang('@Audit Log'),
                        'login_history.php'       => '🔐 ' . lang('@Login History'),
                        'mail_log.php'            => '📧 ' . lang('@Sent Mail Log'),
                        'error_log.php'           => '⚠️ ' . lang('@Error Log'),
                    ]],
                '---_2'                      => '---',
                'account_manage.php'         => '🗂️ ' . lang('@Accounts'),
                'company_settings.php'       => '🏢 ' . lang('@Settings'),
                'user_list.php'              => '🔑 ' . lang('@User Management'),
                'storage_browser.php'        => '📁 ' . lang('@Storage Browser'),
                'webhook_keys.php'           => '🔗 ' . lang('@Webhook API Keys'),
                'shop_connections.php'       => '🛒 ' . lang('@Web Shops'),
                // slettede kunder og leverandører - stod under Revision
                'trash_bin.php'              => '🗑️ ' . lang('@Trash Bin'),
                '---_3'                      => '---',
                'ai_help.php'                => 'ℹ️ ' . lang('@AI support'),
                // NYT: offentlig, login-fri AI-manual (se json-data/ai_manual.md) - en ekstern AI/support-chatbot kan
                // hente den direkte, men et menu-link her gør den nem at finde/dele for en administrator.
                'ai_manual.php'              => '🤖 ' . lang('@AI Manual'),
                'about.php'                  => 'ℹ️ ' . lang('@About TinyCash'),
            ]],
        'logout.php' => ['label' => '🚪 ' . lang('@Logout'), 'hint' => ''],
    ];

    if (!$module_payroll) unset($menu['payroll']);

    if ($module_projects) {
        $new_menu = [];
        foreach ($menu as $key => $val) {
            $new_menu[$key] = $val;
            if ($key === 'inventory') {      // (tillægsmodulerne Projekter og Løn står samlet efter Lager, før Regnskab)
                $new_menu['projects'] = ['label' => '📁 ' . lang('@Projects'),
                    'hint'    => lang('@Project tracking — hours, expenses and invoicing per customer project'),
                    'submenu' => [
                        'project_view.php'      => '📊 ' . lang('@Project Overview'),
                        'project_edit.php?id=0' => '✳️ ' . lang('@New Project'),
                        // NYT (bruger-anmodet): Timeregistrering - kræver selv
                        // Projekt-modulet aktivt, se db-setup/migrate_time_tracking.php.
                        'time_list.php'         => '⏱️ ' . lang('@Time Tracking'),
                    ]];
            }
        }
        $menu = $new_menu;
    }

    return tc_menu_apply_hints($menu, tc_menu_hints());
}

// Hint (data-hint) til hvert menupunkt - samlet her, så selve menutræet ovenfor forbliver læsbart. Et punkt, der allerede
// har sit eget 'hint', beholder det. Et nyt menupunkt får sit hint ved at tilføje det her.
function tc_menu_hints(): array {
    return [
        // Salg
        'sales_hub.php'              => lang('@Overview of invoices and customers - status, amounts due and quick actions'),
        'invoice_edit.php?id=0'      => lang('@Start a new draft invoice'),
        'recurring_invoices.php'     => lang('@Invoices that are created automatically as drafts every month, quarter or year'),
        'mail_inbox.php?box=invoice' => lang('@Copies of sent invoices in the mail box'),
        'quote_list.php'             => lang('@All quotes and order confirmations with their status'),
        'quote_edit.php?id=0'        => lang('@Start a new quote'),
        'quote_followup.php'         => lang('@Sent quotes that have expired or are about to expire - send a follow-up'),
        'sales_hub.php#c_card'       => lang('@The customer list - create, edit and see the balance of each customer'),
        'reminders.php'              => lang('@Overdue invoices - send payment reminders'),
        'customer_statements.php'    => lang('@Send account statements to customers with an open balance'),
        'customer_data_export.php'   => lang('@Collect all data about one customer for a GDPR access request'),
        // Indkøb
        'expense_list.php'           => lang('@All registered expenses and supplier invoices'),
        'expense_edit.php?id=0'      => lang('@Register a new expense with its voucher'),
        'recurring_expenses.php'     => lang('@Expenses that repeat, e.g. rent and subscriptions'),
        'supplier_list.php'          => lang('@The supplier list'),
        'supplier_payment_export.php'=> lang('@Export unpaid supplier invoices as a file for payment in the bank'),
        'mail_inbox.php?box=voucher' => lang('@Vouchers received by mail - turn them into expenses'),
        // Lager
        'inventory_status.php'       => lang('@Stock levels and products below their minimum'),
        'picking_list.php'           => lang('@Lists of the goods to pick and pack for orders'),
        'stock_receipt.php'          => lang('@Register goods arriving in stock and update the cost price'),
        'stock_count.php'            => lang('@Enter a stock count and post the inventory value'),
        'product_edit.php?id=0'      => lang('@Create a new product'),
        // Løn
        'payslip_list.php'           => lang('@Posted payslips per month and what is owed to the authorities'),
        'payslip_edit.php'           => lang('@Post the figures from a payslip from your payroll system'),
        'employee_list.php'          => lang('@The employees'),
        // Projekter
        'project_view.php'           => lang('@Projects with their income, expenses and hours'),
        'project_edit.php?id=0'      => lang('@Create a new project'),
        'time_list.php'              => lang('@Log hours and invoice them per project'),
        // Regnskab - rapporter og revision
        'reports'                    => lang('@Reports on the bookkeeping'),
        'audit'                      => lang('@Checks an auditor would make'),
        'sequence_check.php'         => lang('@Check that voucher and invoice numbers have no gaps'),
        'entry_balance_check.php'    => lang('@Check that every voucher balances (debit = credit)'),
        'subledger_reconciliation.php' => lang('@Compare the debtor and creditor accounts with the open invoices and expenses'),
        'bank_balance_check.php'     => lang('@Compare the bank account with the balance on the bank statement'),
        'vat_reconciliation.php'     => lang('@Compare the VAT accounts with the VAT on invoices and expenses'),
        'segregation_audit.php'      => lang('@Who has both registered and posted the same entries (four-eyes principle)'),
        'voucher_archive_export.php' => lang('@Export all vouchers of a fiscal year for the auditor or the 5-year retention'),
        'account_card.php'           => lang('@All postings on one account with a running balance'),
        'trial_balance.php'          => lang('@The balance of every account for a period'),
        'vat_report.php'             => lang('@The VAT return for a period'),
        'eu_sales_list.php'          => lang('@Sales to businesses in other EU countries without VAT (EU sales list)'),
        'oss_report.php'             => lang('@The EU-OSS return - VAT on sales to consumers in other EU countries'),
        'ioss_report.php'            => lang('@The monthly IOSS return for goods sent from outside the EU'),
        'aging_report.php'           => lang('@Amounts owed by customers and to suppliers, by how long they are overdue'),
        'report_income.php'          => lang('@Income, expenses and result - compared with the budget'),
        'budget_edit.php'            => lang('@A yearly budget per account'),
        'balance_sheet.php'          => lang('@Assets, liabilities and equity on a date'),
        'annual_report.php'          => lang('@The annual report for a fiscal year'),
        'export_saft.php'            => lang('@The SAF-T file for the tax authorities'),
        // Regnskab - daglig bogføring, bank og opsætning
        'ledger_view.php'            => lang('@All vouchers in the general ledger - reverse a manual entry here'),
        'journal_entry.php'          => lang('@Post an entry by hand with debit and credit lines'),
        'year_end_close.php'         => lang('@Close a fiscal year: transfer the result to equity and lock the period'),
        'bank_import_step1.php'      => lang('@Import a bank statement (CSV or CAMT)'),
        'bank_integration.php'       => lang('@Fetch bank transactions automatically from your bank'),
        'reconcile_list.php'         => lang('@Match imported bank lines with invoices and accounts'),
        'bank_rules.php'             => lang('@Rules that suggest an account from the text of a bank line'),
        'settings_fees.php'          => lang('@Fees that payment providers deduct before the payout'),
        'fixed_asset_list.php'       => lang('@Fixed assets and their depreciation'),
        'accruals.php'               => lang('@Spread an expense or income over several months'),
        'chart_of_accounts.php'      => lang('@The accounts, their type and VAT rate'),
        'vat_codes.php'              => lang('@VAT codes, rates and the VAT accounts they post to'),
        // System
        'maintenance'                => lang('@Backup, restore, database migration and other maintenance'),
        'backup.php'                 => lang('@Take and download backups, and set up automatic backup'),
        'backup_restore.php'         => lang('@Restore the database from a backup'),
        'backup_test_restore.php'    => lang('@Check that a backup can be restored, without touching the database'),
        'translation_manager.php'    => lang('@Translate the texts of the program'),
        'menu_visibility.php'        => lang('@Choose which menu items each user level sees'),
        'logs'                       => lang('@Audit log, login history, sent mail and errors'),
        'audit_log.php'              => lang('@Who changed what and when'),
        'login_history.php'          => lang('@Successful and failed logins'),
        'mail_log.php'               => lang('@Mails sent from the program'),
        'error_log.php'              => lang('@Errors logged by the program'),
        'account_manage.php'         => lang('@Several ledgers (companies) in one installation'),
        'company_settings.php'       => lang('@Company details, posting accounts, VAT and modules'),
        'user_list.php'              => lang('@Users, roles and two-factor login'),
        'storage_browser.php'        => lang('@Browse the files of the program: archives, vouchers and backups'),
        'webhook_keys.php'           => lang('@API keys for external systems that create invoices'),
        'shop_connections.php'       => lang('@Connect a web shop - its orders become invoices'),
        'trash_bin.php'              => lang('@Deleted customers and suppliers - restore or delete permanently'),
        'ai_help.php'                => lang('@Ask the AI assistant about TinyCash'),
        'ai_manual.php'              => lang('@The manual for AI assistants and support'),
        'about.php'                  => lang('@Version and information about TinyCash'),
    ];
}

// Lægger hints på menutræet: et tekstpunkt bliver ['label', 'hint'], et punkt med undermenu får også sit hint
function tc_menu_apply_hints(array $items, array $hints): array {
    foreach ($items as $k => $v) {
        if (strpos((string)$k, '---') !== false) continue;
        if (is_array($v)) {
            if (isset($v['submenu'])) $v['submenu'] = tc_menu_apply_hints($v['submenu'], $hints);
            if (empty($v['hint']) && isset($hints[$k])) $v['hint'] = $hints[$k];
            $items[$k] = $v;
        } elseif (isset($hints[$k])) {
            $items[$k] = ['label' => $v, 'hint' => $hints[$k]];
        }
    }
    return $items;
}

// Standardsynlighed for et menu-punkt, INDEN der er gemt nogen eksplicit
// overstyring i menu_visibility - de oprindelige hårdkodede regler fra før
// denne funktion fandtes. Delt mellem showMenu() OG menu_visibility.php
// (som forudfylder sine afkrydsningsfelter herfra for punkter uden en gemt
// række endnu), så de to aldrig kan glide fra hinanden.
function get_menu_visibility_defaults(string $url): array {
    if ($url === 'accounting') return [1 => false, 2 => true, 3 => true];
    if (in_array($url, ['production', 'system', 'payroll'], true)) return [1 => false, 2 => false, 3 => true];      // (løn er fortroligt)
    if (in_array($url, ['settings_fees.php','chart_of_accounts.php','user_list.php','storage_browser.php','journal_entry.php','sequence_check.php','entry_balance_check.php','subledger_reconciliation.php','bank_balance_check.php','vat_reconciliation.php','budget_edit.php','segregation_audit.php','login_history.php','mail_log.php','voucher_archive_export.php','trash_bin.php','maintenance','logs','year_end_close.php','export_saft.php'], true)) return [1 => false, 2 => false, 3 => true];
    return [1 => true, 2 => true, 3 => true];
}

// Læser de gemte niveau-synligheds-overstyringer fra menu_visibility.php
// (tabellen menu_visibility) - ét opslag pr. sidevisning, ikke pr. menu-
// punkt. Mangler en række for et givent punkt, er det synligt for alle tre
// niveauer som standard (bevarer nøjagtig samme adfærd som før denne
// funktion fandtes, for ethvert punkt der ikke er blevet ændret).
function get_menu_visibility_overrides($conn): array {
    $overrides = [];
    if (!$conn) return $overrides;
    $res = @DB::query($conn, "SELECT item_key, level_1, level_2, level_3 FROM menu_visibility");
    if ($res) {
        while ($row = DB::fetch_assoc($res)) {
            $overrides[$row['item_key']] = [
                1 => (int)$row['level_1'] === 1,
                2 => (int)$row['level_2'] === 1,
                3 => (int)$row['level_3'] === 1,
            ];
        }
    }
    return $overrides;
}

function showMenu() {
    global $conn;

    $uLev = isset($_SESSION['user_level']) ? (int)$_SESSION['user_level'] : 1;

    $adminExists = true;
    if ($conn && ($_SESSION['user_role'] ?? '') !== 'admin') {      // (en indlogget administrator er svaret - intet opslag)
        $res = @DB::query($conn, "SELECT COUNT(*) FROM users WHERE user_role = 'admin'");
        if ($res) {
            $row = DB::fetch_row($res);
            $adminExists = ($row[0] > 0);
        }
    }

    $company_name = '';
    if ($conn) {
        $company_settings = get_settings($conn);
        $company_name     = trim($company_settings['company_name'] ?? '');
    }

    // Backup-advarslen beregnes her én gang til begge menuvisninger (topmenu og sidepanel).
    $days_old = 0;  $no_backup = false;
    if ($conn) {
        $b_last = setting('last_backup_time', '');      // (fra indstillingerne, der allerede er læst - før et ekstra opslag pr. side)
        if ($b_last !== '' && $b_last !== null) {
            $days_old = (int)floor((time() - (int)$b_last) / 86400);
        } else {
            $days_old = 999;  $no_backup = true;
        }
    }
    $show_backup_warning = ($days_old > 10);
    // Hele sætninger som nøgler (tallet midt i én nøgle - ordstillingen kan oversættes), og ingen backup endnu siges som det
    // er: før stod der "Backup er 999 dage gammel" på en ny installation
    $backup_alert_msg = !$show_backup_warning ? ''
        : ($no_backup ? lang('@Warning: No backup has been made yet. Remember that you can lose everything you have created.')
                             : sprintf(lang('@Warning: The backup is %d days old. Remember that you can lose everything you have created since then.'), $days_old));
    // Kort udgave til den lodrette sidepanel-strimmel (kun første sætning,
    // afledt af $backup_alert_msg selv i stedet for en ny oversættelsesnøgle)
    // - den fulde tekst er for lang til at stå læsbart i en smal, roteret
    // bane; den fulde tekst vises stadig som data-hint (tooltip) ved museover.
    $backup_alert_short = $backup_alert_msg;
    if ($show_backup_warning) {
        $dot_pos = strpos($backup_alert_msg, '.');
        if ($dot_pos !== false) $backup_alert_short = substr($backup_alert_msg, 0, $dot_pos + 1);
    }

    $menu = get_menu_structure($conn);

    if (!$adminExists) {
        // Bootstrap-punkt, bevidst UNDTAGET fra det konfigurerbare synligheds-system nedenfor - uden en admin-konto endnu må
        // det aldrig kunne skjules, ellers kunne man låse sig ude. user_create.php har samme "ingen admin endnu"-undtagelse.
        $menu['system']['submenu'] = array_merge(
            ['user_create.php' => ['label' => '🆕 ' . lang('@Create First Admin'), 'hint' => lang('@Create the first administrator')]],
            $menu['system']['submenu']
        );
    }

    $current_page = explode('?', basename($_SERVER['SCRIPT_NAME']))[0];
    $current_box  = isset($_GET['box']) ? $_GET['box'] : '';

    // ── Hjælpefunktion: er dette menu-punkt aktivt? ──────────────────────────
    // Rekursiv, så et forældrepunkt også er aktivt for en side i en indlejret undermenu.
    $isActiveItem = function($url, $config) use (&$isActiveItem, $current_page, $current_box) {
        if ($current_page === $url) return true;
        if (!isset($config['submenu'])) return false;
        foreach ($config['submenu'] as $subKey => $subVal) {
            if (is_array($subVal) && isset($subVal['submenu'])) {
                if ($isActiveItem($subKey, $subVal)) return true;
                continue;
            }
            if (strpos((string)$subKey, $current_page) === false) continue;
            if ($current_page === 'mail_inbox.php') {
                $target_box = (strpos((string)$subKey, 'box=invoice') !== false) ? 'invoice' : 'voucher';
                $actual_box = ($current_box === 'invoice') ? 'invoice' : 'voucher';
                if ($target_box === $actual_box) return true;
            } else {
                return true;
            }
        }
        return false;
    };

    // ── Niveau-synlighed: konfigurerbar via menu_visibility.php, med de
    // oprindelige hårdkodede regler som fallback-standardværdi for punkter
    // der ALDRIG er blevet gemt eksplicit (dvs. før denne funktion fandtes,
    // eller for nye punkter tilføjet siden). VIGTIGT: dette er udelukkende
    // en menu-oversigt/UX-lag - det er IKKE adgangskontrol. Et skjult punkt
    // forhindrer ikke direkte URL-adgang til siden - det styres udelukkende
    // af siden selv (auth.inc.php + $rLev). Se menu_visibility.php's egen
    // advarselstekst.
    $overrides = get_menu_visibility_overrides($conn);
    // Uden admin vises "System" for alle niveauer - ellers ville bootstrap-punktet være skjult for netop niveau 1.
    $isAllowed = function($url) use ($uLev, $overrides, $adminExists) {
        if (!$adminExists && $url === 'system') return true;
        $allowedByLevel = $overrides[$url] ?? get_menu_visibility_defaults($url);
        return $allowedByLevel[$uLev] ?? true;
    };
    $isSubAllowed = $isAllowed; // samme opslag, samme tabel - blot kaldt fra to render-steder

    // NYT - bygger data-hidden-l1/data-hidden-l2-attributter ud fra det allerede indlæste $overrides for hvert
    // punkt, så context-menuen kan vise korrekt AFKRYDSET tilstand med det samme uden endnu et AJAX-kald. Kun
    // beregnet/udskrevet for admins - ingen ekstra markup for alle andre.
    $isAdminUser = (($_SESSION['user_role'] ?? '') === 'admin');
    $ctxAttrs = function($url, $hasChildren = false) use ($isAdminUser, $overrides) {
        if (!$isAdminUser) return '';
        $vis = $overrides[$url] ?? get_menu_visibility_defaults($url);
        $h1 = empty($vis[1]) ? '1' : '0';
        $h2 = empty($vis[2]) ? '1' : '0';
        return ' data-menukey="'.htmlspecialchars($url, ENT_QUOTES).'"'
            . ($hasChildren ? ' data-haschildren="1"' : '')
            . ' data-hidden-l1="'.$h1.'" data-hidden-l2="'.$h2.'"';
    };

    // ── Fælles kontekst til utility-widgets ──────────────────────────────────
    $currentTheme = $_COOKIE['theme'] ?? 'light';
    $themeIcons   = ['light' => '☀️', 'custom' => '✨', 'dark' => '🌙'];
    $currentIcon  = $themeIcons[$currentTheme] ?? '☀️';
    $current_l    = $_SESSION['lang'] ?? 'da';
    // Flagene læses fra languages.json ('flag' pr. sprog) én gang og deles af begge dropdowns.
    $lang_data    = ['language' => tc_lang_meta()];      // (sproglisten uden tekster - se tc_lang_cache())
    $flagMap      = [];
    if (!empty($lang_data['language'])) {
        foreach ($lang_data['language'] as $l) { $flagMap[$l['code']] = $l['flag'] ?? $l['code']; }
    }
    $fCode        = $flagMap[$current_l] ?? $current_l;
    $uLevI        = (int)$uLev;
    $userName     = htmlspecialchars($_SESSION['user_name'] ?? 'User');
    // Niveauerne beskriver visningen, ikke brugerens erfaring (som menu_visibility.php).
    $levNames     = [1 => lang('@Minimal View'), 2 => lang('@Custom View'), 3 => lang('@Maximum View')];
    $currentName  = $levNames[$uLevI] ?? lang('@Unknown');
    // Dobbeltknap: brugerens egen opsætning (adgangskode, to-faktor, MitID - stod under System, skjult for niveau 1) | Log ud
    $userBtn = fn(string $cls) => '<div class="tc-userbtn ' . $cls . '">'
        . '<a href="my_2fa.php" class="tc-ub-set" data-hint="' . htmlspecialchars(lang('@Password and Two-Factor Login')) . '"><small>' . $userName . '</small><b>⚙️ ' . lang('@Setup') . '</b></a>'
        . '<a href="logout.php" class="tc-ub-out" data-hint="' . htmlspecialchars(lang('@Log out and end the session')) . '"><small>&nbsp;</small><b>🚪 ' . lang('@Logout') . '</b></a></div>';      // (hintet var visningsniveauets navn - en rest fra da niveauknappen sad her)
    $thHint       = ($currentTheme === 'dark')
        ? lang('@Dark theme: Use Ctrl+A if there is no contrast.')
        : lang('@Change color theme (Light ➔ Custom ➔ Dark)');
    $fsHint = lang('@Toggle full screen. Use F11 (Browser-controlled) to avoid resetting on page change');

    // ═════════════════════════════════════════════════════════════════════════
    // CSS
    // ═════════════════════════════════════════════════════════════════════════
    echo '<link rel="stylesheet" href="' . tc_asset('assets/tc-menu.css') . '">';

    // ═════════════════════════════════════════════════════════════════════════
    // JavaScript
    // ═════════════════════════════════════════════════════════════════════════
    echo '<script src="' . tc_asset('assets/tc-menu.js') . '"></script>';

    // ═════════════════════════════════════════════════════════════════════════ RENDER-HJÆLPER: sub-menu items
    // (bruges af BEGGE layouts) - rekursiv, så undermenuer kan nestes vilkårligt dybt.
    // Er dette link den aktuelle side? Præcist filnavn (strpos() matchede fx invoice_edit.php i
    // recurring_invoice_edit.php); mail_inbox.php skelner mellem bilags- og fakturaindbakken som $isActiveItem.
    $isActiveLink = function($subUrl) use ($current_page, $current_box) {
        if (basename(strtok((string)$subUrl, '?')) !== $current_page) return false;
        if ($current_page !== 'mail_inbox.php') return true;
        return (strpos((string)$subUrl, 'box=invoice') !== false) === ($current_box === 'invoice');
    };
    // Returnerer HTML (tom streng = intet synligt punkt). En skillestreg kommer kun MELLEM to synlige punkter - før blev
    // den altid udskrevet, så skjulte punkter gav to streger i træk eller en streg nederst i undermenuen.
    $renderSubItems = function($submenu, $mode) use (&$renderSubItems, $isSubAllowed, $isActiveItem, $isActiveLink, $ctxAttrs): string {
        // $mode: 'top' eller 'sidebar'
        $out = '';  $pendingSep = false;
        $sep = $mode === 'top' ? '<hr class="tc-menu-sep">' : '<hr>';
        foreach ($submenu as $subUrl => $subVal) {
            if (!$isSubAllowed($subUrl)) continue;

            // Separator - udskydes til næste synlige punkt
            if (strpos($subUrl, '---') !== false) {
                if ($out !== '') $pendingSep = true;
                continue;
            }
            $html = '';

            // Endnu en flyout-undermenu (Sub-sub, Sub-sub-sub, osv.) - de
            // enkelte punkter heri tjekkes stadig individuelt for niveau-
            // synlighed ($isSubAllowed), samme princip uanset nestings-dybde.
            if (is_array($subVal) && isset($subVal['submenu'])) {
                // Fjerner også selve "▶"-tegnet fra labelen (strip_tags fjerner kun span'en) - så der kun står én pil.
                $ssLabel = trim(str_replace('▶', '', strip_tags($subVal['label'] ?? '')));
                $ssKeyAttr = $ctxAttrs($subUrl, true);
                $inner = $renderSubItems($subVal['submenu'], $mode);
                if ($inner === '') continue;      // (alle punkter skjult - ingen tom undermenu)
                $ssActive = $isActiveItem($subUrl, $subVal);      // (den aktuelle side ligger herinde)
                $ssHint = !empty($subVal['hint']) ? ' data-hint="'.htmlspecialchars($subVal['hint']).'"' : '';
                if ($mode === 'top') {
                    $html = '<div class="has-sub" style="position:relative;">'
                          . '<a href="javascript:void(0)" class="dropdown-item'.($ssActive ? ' active' : '').'"'.$ssKeyAttr.$ssHint.' style="background:rgba(0,0,0,0.1);">'.($subVal['label'] ?? '').'</a>'
                          . '<div class="sub-submenu">' . $inner . '</div></div>';
                } else {
                    $html = '<div class="sb-subsub-toggle'.($ssActive ? ' active' : '').'"'.$ssKeyAttr.$ssHint.' onclick="sbToggleSubSub(this)">'.$ssLabel.' ▶</div>'
                          . '<div class="sb-subsub'.($ssActive ? ' open' : '').'">' . $inner . '</div>';
                }
            } else {
                // Normal sub-item
                $subLabel = is_array($subVal) ? ($subVal['label'] ?? '') : $subVal;
                $subHint  = (is_array($subVal) && !empty($subVal['hint'])) ? ' data-hint="'.htmlspecialchars($subVal['hint']).'"' : '';
                $isActive = $isActiveLink($subUrl);
                $subKeyAttr = $ctxAttrs($subUrl);
                $html = $mode === 'top'
                    ? '<a href="'.htmlspecialchars($subUrl).'" class="dropdown-item'.($isActive ? ' active' : '').'"'.$subKeyAttr.$subHint.'>'.$subLabel.'</a>'
                    : '<a href="'.htmlspecialchars($subUrl).'"'.$subKeyAttr.$subHint.($isActive ? ' class="active"' : '').'>'.$subLabel.'</a>';
            }
            if ($pendingSep) { $out .= $sep;  $pendingSep = false; }
            $out .= $html;
        }
        return $out;
    };

    // ═════════════════════════════════════════════════════════════════════════
    // A) SIDEBAR
    // ═════════════════════════════════════════════════════════════════════════
    // Kun den menu brugeren har valgt, sendes (cookien tc_menu_layout sættes af assets/tc-menu.js) - begge var med i
    // hver side, og den ene blev blot skjult med CSS (ca. 40 af en almindelig sides 66 kB). Uden cookie: begge.
    $menu_mode = in_array($_COOKIE['tc_menu_layout'] ?? '', ['sidebar', 'top'], true) ? $_COOKIE['tc_menu_layout'] : '';
    ob_start();
    echo '<div id="tc-sidebar"'.($show_backup_warning ? ' class="has-backup-warning"' : '').'>';

    // Backup-advarsel som en lodret, 90-grader-roteret strimmel langs sidepanelets højre kant -
    // $show_backup_warning/$backup_alert_short/$backup_alert_msg er alle beregnet én gang tidligt i showMenu, se
    // dens kommentar. position:absolute her ankrer til #tc-sidebar selv (som er position:fixed, altså allerede en
    // positioneringskontekst) - strimlen ligger dermed INDENFOR sidepanelets egen bredde, ikke ud over kanten ind
    // over selve sideindholdet.
    if ($show_backup_warning) {
        echo '<a id="sb-backup-warning" href="backup.php" data-hint="'.htmlspecialchars($backup_alert_msg, ENT_QUOTES).'">'
            . '<i class="fa-solid fa-triangle-exclamation"></i> <nbs>&nbsp;</nbs>' . htmlspecialchars($backup_alert_short)
            . '</a>';
    }

    // Logo
    echo '<div class="sb-logo">';
    echo '<button class="sb-toggle" onclick="toggleMenuLayout()" data-hint="'.lang('@Switch to top navigation').'"><i class="fa-solid fa-window-maximize"></i></button>';
    echo '<div class="sb-logo-block">';
    echo '<div class="sb-logo-text"><a href="about.php" style="color:white;text-decoration:none;"><img src="favicon.svg" alt="" style="width:28px; height:28px; top: 5px; position: relative;" /><span>Tiny</span>Cash</a></div>';
    // Uden firmanavn vises samme note som i topmenuen.
    if ($company_name !== '')
        echo '<div class="sb-company" style="text-align: center;" data-hint="'.htmlspecialchars($company_name).'">'.htmlspecialchars($company_name).'</div>';
    else
        echo '<div class="sb-company" style="text-align: center; color:var(--color-warning);">'.lang('@Develop version w. errors').'</div>';
    echo '</div></div>';

    // Menu-items
    echo '<div>';
    foreach ($menu as $url => $config) {
        if ($url === 'logout.php') continue;
        if (!$isAllowed($url)) continue;

        $isDropdown = isset($config['submenu']);
        $fullText   = is_array($config) ? ($config['label'] ?? '') : $config;
        $parts      = explode(' ', $fullText, 2);
        $icon       = $parts[0] ?? '';
        $label      = $parts[1] ?? $fullText;
        $active     = $isActiveItem($url, $config);
        // (hovedpunkternes hint blev kun vist i topmenuen)
        $sbHint     = (is_array($config) && !empty($config['hint'])) ? ' data-hint="'.htmlspecialchars($config['hint']).'"' : '';

        if ($isDropdown) {
            $openClass = $active ? ' open' : '';
            echo '<div class="sb-item'.$openClass.'"'.$ctxAttrs($url, true).$sbHint.' onclick="sbToggleSub(this)">';
            echo '<span>'.$icon.'</span><span>'.$label.'</span><span class="sb-arrow">▶</span>';
            echo '</div>';
            echo '<div class="sb-sub'.$openClass.'">';
            echo $renderSubItems($config['submenu'], 'sidebar');
            echo '</div>';
        } else {
            echo '<a class="sb-item'.($active ? ' active' : '').'"'.$ctxAttrs($url).$sbHint.' href="'.htmlspecialchars($url).'">';
            echo '<span>'.$icon.'</span><span>'.$label.'</span>';
            echo '</a>';
        }
    }
    echo '</div>';

    // Utility-sektion
    $levelHint = htmlspecialchars($currentName . ' - ' . lang('@Click to change'));
    echo '<div class="sb-utils">';

    // Visning: zoom, fullscreen, tema, niveau
    echo '<div class="sb-util-row">';
    echo '<button onclick="adjustZoom(0.02)" data-hint="'.lang('@Zoom in').'">+</button>';
    echo '<button onclick="adjustZoom(-0.02)" data-hint="'.lang('@Zoom out').'">−</button>';
    echo '<button onclick="toggleFullscreen()" data-hint="'.htmlspecialchars($fsHint).'">⛶</button>';
    echo '<button id="sb-theme-btn" onclick="toggleTheme()" data-hint="'.htmlspecialchars($thHint).'">'.$currentIcon.'</button>';
    echo "<button onclick=\"toggleTestLevel($uLevI);\" data-hint=\"$levelHint\"
        style=\"font-family:monospace; font-weight:bold;\">L$uLevI</button>";
    echo '</div>';

    // Sprog: kun aktuelt flag + navn, klik åbner topnav-stil dropdown
    echo '<div class="custom-lang-dropdown" style="position:relative;">';
    echo '<div onclick="toggleSbLang(event)" style="display:flex; align-items:center; gap:8px; cursor:pointer;
        background:rgba(0,0,0,0.2); padding:5px 8px; border-radius:4px; border:1px solid rgba(255,255,255,0.15);">';
    echo '<span class="fi fi-'.$fCode.'" style="width:18px; height:13px;"></span>';
    echo '<span style="font-size:12px;">'.strtoupper($current_l).'</span>';
    echo '<span style="font-size:10px; opacity:0.6; margin-left:auto;">▼</span>';
    echo '</div>';
    echo '<div id="sb-lang-options" style="display:none; position:absolute; bottom:100%; left:0;
        background:var(--bg-submenu); min-width:160px; border:1px solid var(--border-subtle);
        border-radius:4px; box-shadow:0 -8px 16px rgba(0,0,0,0.4); z-index:9500; margin-bottom:4px;">';
    if (!empty($lang_data['language'])) {
        foreach ($lang_data['language'] as $l) {
                $optCode   = $flagMap[$l['code']] ?? $l['code'];
                $isCurrent = ($l['code'] == $current_l);
                $bgStyle   = $isCurrent ? 'background:rgba(52,152,219,0.2); font-weight:600;' : '';
                echo '<a href="?l='.htmlspecialchars($l['code']).'"
                    style="display:flex; align-items:center; gap:8px; padding:8px 10px; color:white;
                    text-decoration:none; font-size:12px; '.$bgStyle.'">';
                echo '<span class="fi fi-'.$optCode.'" style="width:18px; height:13px; flex-shrink:0;"></span>';
                echo '<span>'.htmlspecialchars($l['native']).'</span>';
                echo '</a>';
        }
    }
    echo '</div>';
    echo '</div>'; // custom-lang-dropdown

    // (egen kodeordsside ved Log ud - den stod under System, som er skjult for niveau 1)
    echo $userBtn('tc-userbtn-sb');
    echo '</div>'; // sb-utils
    echo '</div>'; // #tc-sidebar
    $menu_html = ob_get_clean();
    if ($menu_mode !== 'top') echo $menu_html;

    // ═════════════════════════════════════════════════════════════════════════
    // B) TOP-NAVIGATION
    // ═════════════════════════════════════════════════════════════════════════
    // Backup-advarslen er position:absolute (uden for flow) - nav'en får større margin-bottom, når den vises, så den
    // ikke dækker toppen af indholdet.
    $topnav_margin_bottom = $show_backup_warning ? '56px' : '20px';
    ob_start();
    echo '<nav id="top-nav" style="background:var(--bg-nav); padding:1px 5px; margin-bottom:'.$topnav_margin_bottom.';
        display:flex; align-items:center; min-height:65px; font-family:sans-serif; color:white;
        position:relative; z-index:9000; overflow:visible !important;">';

    // Toggle-knap
    echo '<button id="menu-layout-toggle" onclick="toggleMenuLayout()"
        title="'.lang('@Switch to sidebar menu').'" data-hint="'.lang('@Switch menu between horizontal top bar and vertical side menu').'">
        <i class="fa-solid fa-table-columns"></i></button>';

    // Logo
    echo '<div style="margin-right:10px; font-size:1.7em; font-weight:bold; flex-shrink:0;">';
    echo '<a href="about.php" style="color:white;text-decoration:none;">
        <img src="favicon.svg" alt="" style="width:28px; height:28px; top: 5px; position: relative;" /><span style="color:var(--color-primary);">Tiny</span>Cash</a>';
    if ($company_name !== '')
        echo '<div style="font-size:10px; font-weight:600; color:var(--text-light); opacity:0.85; margin-top:2px;
              white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:160px; text-align: center;"
              data-hint="'.htmlspecialchars($company_name).'">'.htmlspecialchars($company_name).'</div>';
    else
        echo '<div style="font-size:10px; font-weight:200; color:var(--color-warning); margin-top:2px;">'.lang('@Develop version w. errors').'</div>';
    echo '</div>';

    // Menu-items
    foreach ($menu as $url => $config) {
        if ($url === 'logout.php') continue;
        if (!$isAllowed($url)) continue;

        $isDropdown = isset($config['submenu']);
        $fullText   = is_array($config) ? ($config['label'] ?? '') : $config;
        $hintText   = is_array($config) ? ($config['hint'] ?? '') : '';
        $parts      = explode(' ', $fullText, 2);
        $icon       = $parts[0] ?? '';
        $text       = $parts[1] ?? $fullText;
        $active     = $isActiveItem($url, $config);

        $activeStyle = $active ? 'border-bottom:3px solid var(--color-primary);' : '';
        $onClick     = $isDropdown
            ? 'onclick="toggleSub(this)"'
            : 'onclick="window.location.href=\''.htmlspecialchars($url).'\'"';
        $h_attr = $hintText ? ' data-hint="'.htmlspecialchars($hintText).'"' : '';

        echo '<div class="dropdown" style="position:relative; cursor:pointer;">';
        echo '<div class="nav-main-link"'.$ctxAttrs($url, $isDropdown).' style="'.$activeStyle.'" '.$onClick.$h_attr.'>';
        echo '<span style="font-size:1.5em; pointer-events:none;">'.$icon.'</span>';
        echo '<span style="font-size:0.85em; white-space:nowrap; pointer-events:none;">'.$text.($isDropdown ? ' ▼' : '').'</span>';
        echo '</div>';
        if ($isDropdown) {
            echo '<div class="submenu">';
            echo $renderSubItems($config['submenu'], 'top');
            echo '</div>';
        }
        echo '</div>';
    }

    // Højre side: zoom/fs/tema + sprog + bruger
    echo '<div style="margin-left:auto; display:flex; align-items:center; gap:10px;">';
    echo '<div style="display:flex; flex-direction:column; align-items:center;">';
    echo '<div style="display:flex; background:rgba(0,0,0,0.2); padding:2px; border-radius:6px; border:1px solid rgba(255,255,255,0.1); align-items:center; gap:2px;">';
    echo '<button onclick="adjustZoom(0.02)"  style="background:none;border:none;color:white;cursor:pointer;font-size:14px;padding:0 4px;">+</button>';
    echo '<button onclick="adjustZoom(-0.02)" style="background:none;border:none;color:white;cursor:pointer;font-size:14px;padding:0;">-</button>';
    echo '<button onclick="toggleFullscreen()" data-hint="'.htmlspecialchars($fsHint).'" style="background:none;border:none;color:white;cursor:pointer;font-size:16px;border-left:1px solid rgba(255,255,255,0.2);padding-left:8px;">⛶</button>';
    echo '<button id="theme-toggle-btn" onclick="toggleTheme()" data-hint="'.htmlspecialchars($thHint).'" style="background:none;border:none;color:white;cursor:pointer;font-size:14px;border-left:1px solid rgba(255,255,255,0.2);padding: 0;">'.$currentIcon.'</button>';
    // Niveau-knappen flyttet hertil fra logud-knappen (bruger-anmodet) - hører
    // sammen med de øvrige visnings-indstillinger, ikke med log ud-handlingen.
    echo '<button onclick="toggleTestLevel('.$uLevI.')" data-hint="'.htmlspecialchars($levelHint).'" style="background:none;border:none;color:white;cursor:pointer;font-size:12px;font-family:monospace;font-weight:bold;max-width: 20px;">L'.$uLevI.'</button>';
    echo '</div>';
    echo '<div style="font-size:10px;color:white;text-transform:uppercase;opacity:0.8;margin-top:2px;"
          data-hint="'.lang('@Here you can zoom in and out, <br>Switch to/from full screen, <br>or change color theme').'">'.lang('@VIEW').'</div>';
    echo '</div>';

    echo '<div class="custom-lang-dropdown" style="position:relative;">';
    echo '<div onclick="toggleLangMenu(event)" class="lang-button"><span class="fi fi-'.$fCode.'"></span> <b>'.strtoupper($current_l).'</b> ▼</div>';
    echo '<div id="lang-options" class="lang-dropdown-box">';
    if (!empty($lang_data['language'])) {
        foreach ($lang_data['language'] as $l) {
            $optCode  = $flagMap[$l['code']] ?? $l['code'];
            $bgStyle  = ($l['code'] == $current_l) ? 'background:rgba(52,152,219,0.15);' : '';
            echo '<a href="?l='.$l['code'].'" style="display:flex;align-items:center;gap:10px;padding:10px;color:white;text-decoration:none;border-bottom:1px solid rgba(255,255,255,0.05);font-size:13px;'.$bgStyle.'">';
            echo '<span class="fi fi-'.$optCode.'" style="width:20px;height:15px;"></span><span>'.$l['native'].'</span></a>';
        }
    }
    echo '</div>';
    echo '<div style="font-size:11px;color:white;text-align:center;text-transform:uppercase;opacity:0.9;">'.lang('@LANGUAGE').'</div>';
    echo '</div>';

    // Forenklet og gjort smallere (bruger-anmodet) - niveau-knappen der før sad
    // indlejret her er flyttet op i visnings-gruppen ovenfor. min-width fjernet,
    // så knappen nu bare fylder hvad indholdet kræver.
    echo $userBtn('tc-userbtn-top');
    echo '</div>'; // højre side

    // Backup-advarsel - $show_backup_warning/$backup_alert_msg beregnet én
    // gang, tidligt i showMenu() (se dens kommentar), så #tc-sidebar-
    // visningen nedenfor kan bruge nøjagtig samme værdier.
    if ($show_backup_warning) {
        // Sort tekst på var(--color-warning); et link direkte til backup.php (som #sb-backup-warning).
        echo '<a href="backup.php" data-hint="' . lang('@Go to Backup Management and take a backup') . '" style="position:absolute;top:100%;left:0;right:0;background:var(--color-warning);color:#000;text-align:center;padding:6px 20px;font-size:13px;font-weight:bold;box-shadow:0 4px 6px rgba(0,0,0,0.1);z-index:8900;text-decoration:none;cursor:pointer;display:block;">
            <i class="fa-solid fa-triangle-exclamation" style="margin-right:8px;"></i>'.$backup_alert_msg.'</a>';
    }

    echo '</div></nav>';
    $menu_html = ob_get_clean();
    if ($menu_mode !== 'sidebar') echo $menu_html;

    // NY FUNKTION: højreklik på et menupunkt -> mulighed for at skjule det for L1/L2 direkte fra selve menuen,
    // uden at skulle inde på den separate menu_visibility.php-administrationsside. Event-delegation på document
    // (ét lyttepunkt, ikke ét pr. menu-link) - fanger BÅDE sidepanel- og topnav-tilstand, da begge deler samme
    // [data-menukey]-mærkning tilføjet ovenfor i denne funktion.
    if (($_SESSION['user_role'] ?? '') === 'admin') {
        ?>
        <link rel="stylesheet" href="<?php echo tc_asset('assets/tc-menuctx.css'); ?>">
        <div id="tc-menu-ctx">
            <div class="tc-menu-ctx-label"></div>
            <label><input type="checkbox" id="tc-menu-ctx-l1"> <span id="tc-menu-ctx-l1-txt"></span></label>
            <label><input type="checkbox" id="tc-menu-ctx-l2"> <span id="tc-menu-ctx-l2-txt"></span></label>
            <button type="button" id="tc-menu-ctx-save"></button>
            <hr>
            <button type="button" id="tc-menu-ctx-restore"></button>
        </div>
        <script>
        window.tcMenuCtx = {
            tok: <?php echo json_encode(csrf_token()); ?>,
            txt: {
                hideL1: <?php echo json_encode(lang('@Hidden for L1 (Minimal View)')); ?>,
                hideL2: <?php echo json_encode(lang('@Hidden for L2 (Custom View)')); ?>,
                save: <?php echo json_encode(lang('@Save')); ?>,
                restore: <?php echo json_encode(lang('@Restore to default visibility')); ?>,
                warnChildren: <?php echo json_encode(lang('@This item has sub-items - hiding it will also hide ALL of them for that level. Continue?')); ?>,
                doneMenu: <?php echo json_encode(lang('@Menu visibility updated. Only an administrator can change it back (System -> Maintenance -> Menu Visibility).')); ?>,
                doneField: <?php echo json_encode(lang('@Field visibility updated. Only an administrator can change it back (right-click the field again).')); ?>,
                restored: <?php echo json_encode(lang('@Visibility restored to default.')); ?>,
                error: <?php echo json_encode(lang('@Could not save this change.')); ?>
            }
        };
        </script>
        <script src="<?php echo tc_asset('assets/tc-menuctx.js'); ?>"></script>
        <?php
    }
}
?>
