<?php # /inc/field_hints.inc.php v:1.0.0 d:2026-12-02 i:evs
// Hjælpetekster til felter, hvor siden ikke selv giver et hint - htm_Field() slår op her ud fra feltets label.
// "side.php|@Label" vinder over "@Label", når samme label betyder noget forskelligt på flere sider ('' = intet hint).
// Selvforklarende felter (e-mail, telefon, navn, søg, år ...) har bevidst intet hint - en gentagelse af labelen er kun støj.

function tc_field_hint(string $labl): string {
    static $h = null;
    if ($h === null) $h = [
        // Konti og afstemning
        'account_card.php|@Account'       => '@The account whose postings are shown.',
        'bank_balance_check.php|@Account' => '@The bank account in the chart of accounts that is compared with the bank statement.',
        'bank_rules.php|@Account'         => '@The account that bank lines matching the pattern are posted to.',
        'product_edit.php|@Account'       => '@The sales account the revenue from this product is posted to when it is invoiced.',
        'eu_sales_list.php|@Period'       => '@Report per quarter or per month - as agreed with the tax authority.',
        '@Period'                         => '@Only entries in this period are shown.',
        '@Status as of'                   => '@The balance sheet shows the balances at the end of this date.',
        '@Statement Date'                 => '@The date of the closing balance on the bank statement. Postings up to and including this date are compared.',
        '@Statement Closing Balance'      => '@The balance the bank statement shows on that date. Use a minus for an overdrawn account.',
        '@Load Saved Profile'             => '@Reuse the column setup from an earlier import from the same bank.',
        '@Pattern (part of the description)' => '@A bank line matches when its text contains this text, e.g. the name of the shop.',
        '@Period Type'                    => '@Your VAT period - half-year, quarter or month, as registered with the tax authority.',
        '@Period No.'                     => '@Which period of the year, e.g. 2 = the second quarter.',
        'budget_edit.php|@Year'           => '@The fiscal year the budget applies to.',
        'ioss_report.php|@Month'          => '@The month the IOSS return covers.',
        'oss_report.php|@Quarter'         => '@The quarter the OSS return covers.',

        // Periodisering
        'accruals.php|@Description'       => '@The text on the postings that spread the amount over the months.',
        '@First month'                    => '@The first month that gets a share of the amount.',
        '@Number of months'               => '@The amount is spread evenly over this many months (2-120).',

        // Revisionsspor og logs (filtre)
        'audit_log.php|@Action'           => '@Only show log entries with this action.',
        'audit_log.php|@Table'            => '@Only show changes in this table, e.g. invoices or customers.',
        'audit_log.php|@User'             => '@Only show changes made by this user.',
        'login_history.php|@Username'     => '@Only show logins for this user.',
        'mail_log.php|@Recipient'         => '@Only show mail sent to this address (or part of it).',

        // Firmaoplysninger
        '@Company Name'                   => '@The official name shown on invoices, quotes and reports.',
        '@City (for signing location)'    => '@Shown as the place of signing in the annual report.',
        'company_settings.php|@Postal Code' => '@Used in the address on invoices and on OIOUBL e-invoices.',
        'company_settings.php|@Address'   => '@Street and number - shown on invoices and other documents.',
        'company_settings.php|@Email'     => '@Shown on invoices and quotes.',
        'company_settings.php|@Reg. No.'  => '@The bank\'s 4-digit registration number - shown in the payment details on invoices.',
        'company_settings.php|@Account No.' => '@The account number at the bank - shown in the payment details on invoices.',
        '@Reg. No.'                       => '@The bank\'s 4-digit registration number.',
        '@Account No.'                    => '@The account number at the bank, up to 10 digits.',
        '@MobilePay Number'               => '@Shown on invoices as a way to pay. Leave empty to leave it out.',
        'company_settings.php|@Website'   => '@Shown at the bottom of invoices. Leave empty to leave it out.',
        '@Payment Terms (shown on OIOUBL e-invoices)' => '@Free text about payment terms in the e-invoice, e.g. "Net 30 days".',
        '@Default Email Message'          => '@The text in the email when you send an invoice or a quote. Empty = a standard text in the language of the customer.',
        '@Invoice Footer Message (shown at the bottom of invoices)' => '@A short text at the bottom of every invoice, e.g. a thank you.',
        '@Date Format'                    => '@How dates are shown throughout the program and on documents.',
        '@Default Bank Account'           => '@The account payments are posted to when no other account is chosen.',
        '@Default Debitor Account'        => '@The account for what customers owe. An invoice stays here until it is paid.',
        '@Default Creditor Account'       => '@The account for what you owe suppliers. A bill stays here until it is paid.',
        '@Currency Gain/Loss Account'     => '@Exchange rate differences on payments in foreign currency are posted here.',
        '@Default Sales Account'          => '@The income account for invoice lines that have no account of their own.',
        '@Default Output VAT Account'     => '@The VAT on sales (output VAT) is posted here.',
        '@Default Input (Purchase) VAT Account' => '@The deductible VAT on expenses (input VAT) is posted here.',

        // Kunder og leverandører
        '@Customer Name'                  => '@The name on invoices. For a company, use the registered name.',
        'customer_edit.php|@Email'        => '@Invoices, quotes and reminders are sent to this address.',
        'customer_edit.php|@Address'      => '@The billing address shown on invoices.',
        '@Payment Days'                   => '@Number of days from the invoice date to the due date.',
        '@Contact Person'                 => '@The person you deal with at the company.',
        '@Notes'                          => '@Internal notes - not shown on documents.',
        'supplier_edit.php|@VAT Number'   => '@The supplier\'s VAT number with country code. Needed for purchases from other EU countries (reverse charge).',

        // Udgifter og faste udgifter
        'expense_edit.php|@Voucher'       => '@The voucher number is given automatically and in sequence when the expense is posted.',
        'expense_edit.php|@Date'          => '@The date on the receipt. It decides which VAT period the expense belongs to.',
        'expense_edit.php|@Description'   => '@What was bought - shown in the journal and on reports.',
        'expense_edit.php|@Due Date'      => '@When the bill must be paid. Used in the overview of what you owe.',
        '@Link to Supplier'               => '@Link the expense to a supplier, so it is shown on the supplier\'s statement and in the payables.',
        'stock_receipt.php|@Supplier'     => '@Optional: the supplier the goods came from.',
        '@Supplier'                       => '@The supplier the purchase is from.',
        'recurring_expense_edit.php|@Amount' => '@The amount incl. VAT that is entered each time.',
        '@Repeat Interval'                => '@How often a new one is made, e.g. every month.',

        // Fakturaer og tilbud
        '@Customer'                       => '@The customer the document is made out to. Address, payment terms and language are taken from the customer.',
        '@Invoice Date'                   => '@The date on the invoice. It decides the VAT period and the due date.',
        'invoice_edit.php|@Due Date'      => '@When the customer must pay. Calculated from the payment days, but can be changed.',
        '@Delivery Address'               => '@Only if the goods go to another address than the billing address.',

        // Anlægsaktiver
        'fixed_asset_edit.php|@Description' => '@Optional details about the asset, e.g. serial number or location.',
        'fixed_asset_edit.php|@Project Code' => '@Optional: the project the asset belongs to.',
        '@Acquisition Date'               => '@The date the asset was bought. Depreciation is calculated from this date.',
        '@Acquisition Cost'               => '@The price excl. deductible VAT, incl. delivery and installation.',
        '@Useful Life (years)'            => '@The number of years the cost is spread over in the depreciation.',

        // Varer og lager
        '@SKU / Item number'              => '@Your own item number - used for searching and on delivery notes.',
        '@Category'                       => '@Groups the products in lists and reports.',
        '@EAN / Barcode'                  => '@The product\'s EAN number from the barcode, usually 13 digits.',
        '@In Stock'                       => '@The current stock. It goes down automatically when the product is invoiced - only change it here after a stock count.',
        '@Min. Level'                     => '@At this stock or lower the product is marked as low in the stock overview. 0 = no warning.',
        'product_edit.php|@Cost Price'    => '@What you pay for the product, excl. VAT. Used for the margin.',
        'stock_receipt.php|@Cost price'   => '@Purchase price per unit excl. VAT for the goods received.',

        // Projekter
        'project_edit.php|@Project Code'  => '@A short, unique code for the project - used in postings and reports.',
        '@Client'                         => '@The customer the project is for. Time on the project is billed to this customer.',
        'project_edit.php|@Start Date'    => '@When the project starts.',
        'project_edit.php|@End Date'      => '@When the project ends. Leave empty if it is ongoing.',

        // Medarbejdere og løn
        '@Employee No.'                   => '@Your own number for the employee, e.g. from the payroll system.',
        'employee_edit.php|@End'          => '@The last day of employment. Leave empty while the employee is still employed.',
        'employee_edit.php|@Reg. No.'     => '@The registration number of the account the salary is paid to.',
        'employee_edit.php|@Account No.'  => '@The account number the salary is paid to.',
        '@Pay period'                     => '@The month the salary is for.',
        '@Posting date'                   => '@The date the payslip is posted - usually the payday.',
        '@Gross salary'                   => '@The salary before deductions, as on the payslip.',
        '@AM contribution'                => '@The labour market contribution, as on the payslip (8 % of the AM-liable pay).',
        '@A-tax'                          => '@The A-tax withheld, as on the payslip.',
        '@ATP, employee share'            => '@The employee\'s third of the ATP contribution, as on the payslip.',
        '@ATP, employer share'            => '@The company\'s two thirds of the ATP contribution.',
        '@Pension, employee share'        => '@The employee\'s own pension contribution, deducted from the salary.',
        '@Pension, employer share'        => '@The pension the company pays on top of the salary.',
        '@Holiday pay (employer)'         => '@Holiday pay earned this month, as calculated by the payroll system.',
        '@Paid from bank account'         => '@The bank account the net salary is paid from.',
        '@Salaries (AM-liable A-income)'  => '@Expense account for the gross salaries.',
        '@ATP, employer'                  => '@Expense account for the company\'s share of ATP.',
        '@Pensions, employer'             => '@Expense account for the company\'s pension contributions.',
        'payslip_list.php|@Holiday pay'   => '@Expense account for holiday pay.',
        '@A-tax payable'                  => '@Liability account for the A-tax withheld, until it is paid to the tax account.',
        '@AM contribution payable'        => '@Liability account for the AM contribution, until it is paid to the tax account.',
        '@ATP contribution payable'       => '@Liability account for ATP, until it is paid to ATP.',
        '@Other pension payable'          => '@Liability account for pension, until it is paid to the pension company.',
        '@Holiday pay payable'            => '@Liability account for holiday pay, until it is paid out.',
        '@Salaries payable'               => '@Liability account for net salary that has not been paid out yet.',

        // Brugere og adgangskoder
        'user_edit.php|@Username'         => '@The name used to log in.',
        '@Role'                           => '@Decides which menus and pages the user can open.',
        '@Current password'               => '@Your present password, to confirm that it is you.',
        '@New Password'                   => '@At least 8 characters.',
        '@Confirm new password'           => '@Type the new password again to avoid typing errors.',
        '@Confirm Password'               => '@Type the password again to avoid typing errors.',

        // Øvrige
        'vat_codes.php|@Name'             => '@The name shown when the VAT code is chosen.',
        'settings_fees.php|@Source'       => '@The payment source the fee applies to, e.g. MobilePay or a card provider.',
        '@Rate / Fixed'                   => '@The fee as a percentage of the amount and/or a fixed amount per payment.',
    ];
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return $h["$page|$labl"] ?? $h[$labl] ?? '';
}
