<?php # /about.php v:1.3.3 d:2026-11-27 i:evs
# v1.3.0: viser seneste linje fra inc/system_errors.log i systemstatus, hvis
# den er under 24 timer gammel - kun for admin (level 3). Fuld besked i
# data-hint ved hovering, kort udgave vist inline. Bruger-anmodet.
# v1.4.0: tilføjet webserver-info ($_SERVER['SERVER_SOFTWARE']) i systemstatus.
# Bruger-anmodet.
# v1.4.1: viser "(Apache-kompatibel)" ved LiteSpeed, så det er tydeligt at
# .htaccess-baserede rettelser (Require all denied osv.) også virker der.
require_once __DIR__ . '/inc/auth.inc.php';
require_once __DIR__ . '/inc/db_connect.inc.php';
require_once __DIR__ . '/inc/menu.inc.php';
require_once __DIR__ . '/inc/php2htm.lib.php';

if (!defined('APP_VERSION')) {
    die("Fejl: Kunne ikke indlæse konfiguration (db_connect.inc.php). Tjek stien eller rettigheder.");
}

// --- Effekt-kontrol af .htaccess ---
// Prøver de filer, der rummer hemmelighederne (env.ini, databasen) - og kun via 127.0.0.1, aldrig Host-headeren (SSRF).
function check_security_lock() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $port  = (int)($_SERVER['SERVER_PORT'] ?? ($https ? 443 : 80));
    $base  = ($https ? 'https' : 'http') . '://127.0.0.1:' . $port . rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
    $host  = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 1, 'header' => "Host: $host\r\n"],
                                      'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    // true = låst, false = åben, null = kunne ikke tjekkes (fx kun IPv6 på loopback eller en enkelttrådet php -S).
    $reached = false;
    // (også nøglen til CPR-numrene, når den findes - en webserver der kun spærrer *.ini og *.sqlite, udleverede den)
    $files = ['/inc/data/env.ini', '/inc/data/tinycash.sqlite'];
    if (is_file(__DIR__ . '/inc/data/cpr.key')) $files[] = '/inc/data/cpr.key';
    foreach ($files as $f) {
        $headers = @get_headers($base . $f, 1, $context);
        if ($headers === false) { if (!$reached) return null; continue; }      // (første kald fejlede: prøv ikke igen)
        $reached = true;
        if (preg_match('/\s200\b/', (string)$headers[0])) return false;
    }
    return true;
}

// (huskes 10 minutter i sessionen - tjekket er to HTTP-kald til serveren selv, op til 2 sekunder ved hver visning)
$sec_cache = $_SESSION['about_security'] ?? null;
if (is_array($sec_cache) && ($sec_cache['t'] ?? 0) > time() - 600) {
    $security_ok = $sec_cache['ok'];
} else {
    $security_ok = check_security_lock();
    $_SESSION['about_security'] = ['t' => time(), 'ok' => $security_ok];
}

// --- Seneste fejl fra fejlloggen, hvis den er "frisk" (under 24 timer gammel) ---
// Kun vist for admin (level 3) - loggen kan indeholde interne detaljer
// (SQL, tabelnavne, filstier) der ikke bør vises til almindelige brugere.
$fresh_error = null;
if ((int)($_SESSION['user_level'] ?? 1) >= 3) {
    // Loggen ligger i inc/data/; den gamle sti er fallback for ældre installationer.
    $error_log_path = __DIR__ . '/inc/data/system_errors.log';
    if (!file_exists($error_log_path)) $error_log_path = __DIR__ . '/inc/system_errors.log';
    if (file_exists($error_log_path) && is_readable($error_log_path)) {
        $max_read = 8192; // læs kun halen af filen, uanset hvor stor den er blevet
        $size = filesize($error_log_path);
        $fh = @fopen($error_log_path, 'r');
        if ($fh) {
            if ($size > $max_read) fseek($fh, -$max_read, SEEK_END);
            $tail = stream_get_contents($fh);
            fclose($fh);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $tail)), fn($l) => $l !== ''));
            if (!empty($lines)) {
                $last_line = end($lines);
                if (preg_match('/^\[(.*?)\]\s*(.*)$/', $last_line, $m)) {
                    $ts = strtotime($m[1]);
                    if ($ts !== false) {
                        $age_hours = (time() - $ts) / 3600;
                        if ($age_hours >= 0 && $age_hours <= 24) {
                            $fresh_error = ['time' => date(CONF_DATE_FORMAT . ' H:i', $ts), 'message' => $m[2]];
                        }
                    }
                }
            }
        }
    }
}

htm_Header('@About TinyCash');
showMenu();

htm_Card_(capt: '@TinyCash Accounting System', wdth: '500'); // fold: kun relevant på sider med flere cards
?>
<div style="text-align: center; font-family: sans-serif; line-height: 1.6;">
    <div style="font-size: 2.5em; font-weight: bold; margin-bottom: 10px;">
        <span style="color:#3498db;">Tiny</span>Cash
    </div>
    <p><strong><?php echo lang('@Version'); ?>:</strong> <?php echo APP_VERSION; ?></p>
    <p><strong><?php echo lang('@Last Updated'); ?>:</strong> <?php echo APP_DATE; ?></p>
    <hr>
    <p><?php echo lang('@© 2026 - Developed with a focus on simplicity and speed.'); ?></p>
    
    <p style="text-align: left; 
              background: rgba(128, 128, 128, 0.1); /* Semi-transparent grå - virker i begge modes */
              padding: 15px; 
              border-radius: 5px; 
              border-left: 4px solid #3498db; 
              color: inherit;"> <strong>TinyCash </strong> 
              <?php echo
                lang('@is a lightweight accounting system designed for small/smaller businesses, that want full control over their own data.').
                '<br>'. lang('@Supports invoicing in foreign currencies with automatic exchange rate lookup and currency gain/loss posting on settlement - the ledger is kept in the base currency chosen under Settings.');
              ?>
    </p>

    <?php
    // NYT (bruger-anmodet): link til den nye AI-manual (json-data/ai_manual.md,
    // se ai_manual.php) - en naturlig placering, da denne side allerede er
    // det sted en bruger går hen for at forstå "hvad er dette program".
    htm_Button(icon: 'fa-robot', labl: '@AI Manual', type: 'info', link: 'ai_manual.php',
        attr: 'data-hint="'.lang('@A comprehensive, AI-readable description of everything TinyCash can do - useful for an AI assistant or support chatbot answering questions about the program.').'" target="_blank"',
        styl: 'margin-bottom:20px; display:inline-block;');
    ?>

    <div style="margin: 25px 0; text-align: left;">
        <h4 style="margin-bottom: 5px;"><?php echo lang('@Developed by:'); ?></h4>
        <p style="margin-top: 0;"><?php echo lang('@EV-soft & AI agents / For your Business'); ?></p>
        
        <h4 style="margin-bottom: 5px;"><?php echo lang('@System status:'); ?></h4>
        <ul style="list-style: none; padding: 0;">
            <li>✅ <?php echo lang('@PHP Version:'); echo ' '.phpversion(); ?></li>
            <li>✅ <?php
                echo lang('@Web Server:');
                $server_software = $_SERVER['SERVER_SOFTWARE'] ?? lang('@Unknown');
                echo ' '.htmlspecialchars($server_software);
                // LiteSpeed er en selvstændig webserver, men bygget som en drop-in-
                // erstatning for Apache: den forstår/håndhæver .htaccess på samme
                // måde (herunder "Require all denied", som flere sikkerhedsrettelser
                // i dette projekt bygger på) - tilføjer en tydelig note, så det ikke
                // fejlagtigt læses som "ingen .htaccess-understøttelse".
                if (stripos($server_software, 'litespeed') !== false) {
                    echo ' <span style="color:var(--text-muted); font-size:0.9em;">('.lang('@Apache-compatible').')</span>';
                }
                ?></li>
            <li>✅
                <?php 
                $db_display = ($db_type === 'sqlite') ? 'SQLite (File-based)' : 'MySQL (Server-based)';
                echo lang('@Database:') . ' ' . $db_display;
                ?>
            </li>
            <?php
            // NYT (bruger-anmodet: "på about er forældede info - angiv
            // tilgængelige regnskaber"): siden viste FØR kun den aktuelt
            // forbundne motor - forældet nu hvor der kan være flere regnskaber
            // (multi-account) på hver sin motor. Lister de tilgængelige
            // regnskaber med motor, samme kilde (account_list()) som
            // login-vælgeren bruger.
            $about_accounts = function_exists('account_list') ? account_list(false) : [];
            if (!empty($about_accounts)):
                $active_acc_id = (string)($_SESSION['account_id'] ?? '');
            ?>
            <li style="margin-top:4px;">
                📒 <?php echo lang('@Available ledgers:'); ?>
                <ul style="list-style:none; margin:4px 0 0; padding-left:22px;">
                    <?php foreach ($about_accounts as $acc):
                        $acc_eng = (($acc['engine'] ?? 'sqlite') === 'mysql') ? 'MySQL' : 'SQLite';
                        $acc_on  = ($active_acc_id !== '' && (string)($acc['id'] ?? '') === $active_acc_id);
                    ?>
                    <li style="padding:1px 0;">
                        <i class="fa fa-building" style="color:var(--color-primary); margin-right:6px;"></i>
                        <?php echo htmlspecialchars($acc['name'] ?? ($acc['id'] ?? '')); ?>
                        <span style="color:var(--text-muted); font-size:0.9em;">(<?php echo $acc_eng; ?>)</span>
                        <?php if (!empty($acc['is_demo'])): ?><span style="color:var(--text-warning); font-size:0.85em;"> · <?php echo lang('@Demo'); ?></span><?php endif; ?>
                        <?php if ($acc_on): ?><span style="color:var(--color-success); font-size:0.85em;"> · <?php echo lang('@Active'); ?></span><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </li>
            <?php endif; ?>
            <li>
                ✅ <?php echo lang('@Language:');
                $current_l = $_SESSION['lang'] ?? 'da';

                // Flaget læses fra languages.json - samme kilde som menuen.
                $display_name = strtoupper($current_l); // Fallback
                $fCode = $current_l; // Fallback hvis sproget ikke findes i tabellen

                foreach (tc_lang_meta() as $l) {
                    if ($l['code'] == $current_l) {
                        $display_name = $l['native'];
                        $fCode = $l['flag'] ?? $current_l;
                        break;
                    }
                }
                
                // Udskriv flaget via CSS-klassen og det pæne navn bagefter
                echo '<span class="fi fi-'.$fCode.'" style="margin-right: 5px; display: inline-block;"></span>';
                echo '<span>' . $display_name . '</span>';
                ?>
            </li>

            <li>
                <?php if ($security_ok === null): ?>
                    <span style="color: var(--text-warning);">❔ </span><?php echo lang('@Security: Could not check whether the core files are locked - the server could not reach itself. Check manually that inc/data/ cannot be opened in a browser.'); ?>
                <?php elseif ($security_ok): ?>
                    <span style="color: #27ae60;">🛡️ </span><?php echo lang('@Security: Core files are locked (.htaccess)'); ?>
                <?php else: ?>
                    <span style="color: #e74c3c;">⚠️ </span><?php echo lang('@Security: Core files are EXPOSED (.htaccess inactive)'); ?>
                <?php endif; ?>
            </li>
            <?php if ((int)($_SESSION['user_level'] ?? 1) >= 3): ?>
            <li>
                <?php if ($fresh_error): ?>
                    <span style="color: #e74c3c;">🐞 </span><?php echo lang('@Recent error:'); ?>
                    <span data-hint="<?php echo htmlspecialchars($fresh_error['message']); ?>" style="cursor:help; text-decoration:underline dotted; text-decoration-color:#e74c3c;">
                        <?php echo htmlspecialchars($fresh_error['time']); ?> — <?php echo htmlspecialchars(mb_strimwidth($fresh_error['message'], 0, 90, '…')); ?>
                    </span>
                <?php else: ?>
                    <span style="color: #27ae60;">✅ </span><?php echo lang('@No errors logged in the last 24 hours'); ?>
                <?php endif; ?>
            </li>
            <?php endif; ?>
        </ul>
    </div>

    <hr style="border: 0; border-top: 1px solid #eee; margin: 20px 0;">
    <small style="color: #9a9d9e;">&copy; <?php echo date('Y'); ?> 𝘓𝘐𝘊𝘌𝘕𝘚𝘌 & 𝘊𝘰𝘱𝘺𝘳𝘪𝘨𝘩𝘵 © EV-soft. All rights reserved.</small>
</div>

<?php
htm_Card_end();

// Funktionsoversigt: navn, kort tekst og status (y = bygget, p = delvist, n = ikke bygget)
$about_feat = [
    ['@Automatic bookkeeping', '@Upload receipts and invoices or mail them to the voucher inbox - AI reads the voucher (also PDF) and suggests the expense', 'y'],
    ['@Stock', '@Products with stock, goods receipt, stock count, stock movements and the posted inventory value', 'y'],
    ['@API integration', '@Webhook with API keys for draft invoices, and direct connections to WooCommerce, Shopify and PrestaShop', 'y'],
    ['@Invoice / order / quote', '@Quotes and order confirmations, invoices, partial credit notes, several layouts with design mode, invoices in the customer\'s language', 'y'],
    ['@Bank reconciliation', '@Import of CSV and CAMT, bank rules and suggestions learned from earlier reconciliations - PSD2 bank connection built, not yet tested with a real bank', 'y'],
    ['@CRM', '@Customers with contact persons, account statements, credit limit and quote follow-up - no sales pipeline', 'p'],
    ['@Annual accounts', '@Year-end closing and annual report (class B) - no direct reporting to the authorities', 'p'],
    ['@Import / export', '@CSV, SAF-T (DK and NO), chart of accounts import, GDPR export, voucher archive and backup', 'y'],
    ['@EAN invoice', '@OIOUBL 2.1 and Peppol BIS 3, validated against the official rules - sending needs your own access point agreement; receiving is not built', 'p'],
    ['@Dimension / department', '@Projects on invoices, expense lines and entries - no other dimensions (e.g. department or car)', 'p'],
    ['@Payroll', '@Posting of payslips from your payroll system (encrypted CPR) - the figures are entered; no tax calculation', 'p'],
    ['@Debt collection', '@Not built', 'n'],
    ['@Direct debit (Betalingsservice)', '@Not built - only a payment file to suppliers (CSV for the netbank)', 'n'],
    ['@Production', '@Not built', 'n'],
    ['@Reminders', '@Reminders with fees under the Interest Act, reminder letter, sending by post and in bulk - not sent automatically on a schedule', 'y'],
    ['@Visual bookkeeping', '@Posting guidance per account - no colour coding', 'p'],
    ['@Discount', '@Discount in percent per line and in line templates - no quantity discount', 'p'],
    ['@Delivery addresses', '@Delivery address per invoice - no list of several fixed delivery addresses per customer', 'p'],
    ['@Payment slip +71', '@FIK +71 on the invoice, so the reconciliation finds the invoice - also KID, OCR, RF and other countries\' references', 'y'],
    ['@Subscription', '@Recurring invoices and recurring expenses, created automatically', 'y'],
    ['@Auditor access', '@User levels (user, bookkeeper, admin), audit trail, sequence check, reconciliations and segregation of duties check', 'y'],
    ['@Currency', '@Invoices in foreign currency, currency gain and loss, and a base currency other than DKK', 'y'],
    ['@Support', '@Built-in help, AI manual and AI help - no phone support (TinyCash is self-hosted)', 'p'],
    ['@Also in TinyCash', '@VAT return, EU sales list, OSS and IOSS, MitID and two-factor login, several ledgers, time tracking, fixed assets, accruals, CVR and VIES lookup, Nordic and European country packs, a ledger that cannot be changed afterwards and locked periods', 'y'],
];
htm_Card_(capt: '@What TinyCash can do', wdth: 700, fold: true);
htm_Note(lang('@Overview of the functions:') . ' <i class="fa-solid fa-circle-check" style="color:var(--color-success);"></i> ' . lang('@built')
    . ' · <i class="fa-solid fa-circle-half-stroke" style="color:var(--text-warning);"></i> ' . lang('@partly')
    . ' · <i class="fa-solid fa-circle-xmark" style="color:var(--text-muted);"></i> ' . lang('@not built'), 'margin-top:0;');
$about_icon = ['y' => 'fa-circle-check" style="color:var(--color-success);', 'p' => 'fa-circle-half-stroke" style="color:var(--text-warning);', 'n' => 'fa-circle-xmark" style="color:var(--text-muted);'];
echo '<ul style="line-height:1.5; padding-left:0; margin:0; list-style:none;">';
foreach ($about_feat as [$f_name, $f_text, $f_st]) {
    echo '<li style="margin-bottom:6px; display:flex; gap:8px;"><i class="fa-solid ' . $about_icon[$f_st] . ' margin-top:4px;"></i><span><strong>' . lang($f_name) . '</strong><br>'
       . '<span style="color:var(--text-muted); font-size:0.92em;">' . lang($f_text) . '</span></span></li>';
}
echo '</ul>';
htm_Card_end();

// Selvhost / betalingsaftale / hvad TinyCash ikke kan endnu - tre lister, der kan foldes
$about_list = function (string $capt, string $note, array $items, string $icon) {
    htm_Card_(capt: $capt, wdth: 700, fold: true);
    htm_Note(lang($note), 'margin-top:0;');
    echo '<ul style="line-height:1.6; padding-left:20px; margin:0;">';
    foreach ($items as $it) echo '<li><i class="fa-solid ' . $icon . '" style="color:var(--color-primary); margin-right:6px;"></i>' . lang($it) . '</li>';
    echo '</ul>';
    htm_Card_end();
};
$about_list('@TinyCash - free when self-hosted', '@All functions are included when you run TinyCash on your own server.', [
    '@All functions: invoicing, bank, VAT, payroll, stock, projects, fixed assets, accruals, web shops, several ledgers and all country packs',
    '@You run the web host or server (PHP and a database), the updates and the migrations',
    '@You take care of the backup - also a copy outside the server',
    '@Some functions also need your own agreement with the provider of the function - see the next card',
    '@Download: github.com/EV-soft/TinyCash',
], 'fa-server');
$about_list('@TinyCash - requires an agreement with the provider', '@These functions require your own, direct agreement with the provider of the function (an account, a key, maybe a payment to the provider) and its setup in inc/data/env.ini:', [
    '@AI scan of vouchers and AI suggestions for translations (OpenAI)',
    '@Automatic bank statements from the bank (PSD2 via Enable Banking)',
    '@Log in with MitID (a MitID broker, e.g. Idura)',
    '@Mailboxes for invoices, vouchers and suppliers (IMAP at a mail provider)',
    '@Sending mail: invoices, reminders, account statements and the backup copy (SMTP at a mail provider)',
    '@Later: e-invoices via Nemhandel/Peppol (an access point provider)',
], 'fa-handshake');
$about_list('@TinyCash cannot (yet)', '@Known gaps and ideas that are not built yet:', [
    '@Receive e-invoices via Nemhandel/Peppol (only send them)',
    '@Mileage log and employee expenses to be refunded',
    '@Send reminders automatically on a fixed schedule',
    '@Comments and questions on vouchers between the auditor and the bookkeeper',
    '@Month-end closing with a common checklist',
    '@A customer portal with the customer\'s own invoices and account statements',
    '@Report VAT directly to the Danish Tax Agency',
    '@Dimensions beyond projects (e.g. department or car)',
    '@Keep the full backup separate per ledger (it includes the vouchers and invoices of all ledgers)',
    '@Read the payment code from fields that plugins add in the web shop',
    '@Separate mailboxes per ledger (today all ledgers read the same inboxes from env.ini)',
    '@Hand over overdue invoices to debt collection',
    '@Direct debit through Betalingsservice (PBS)',
    '@Production (raw materials and finished goods)',
    '@That one thing you are missing ... It can probably be made.',
], 'fa-hourglass-half');

htm_Footer();
?>
