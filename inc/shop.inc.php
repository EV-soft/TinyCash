<?php # /inc/shop.inc.php v:1.3.4 d:2026-11-30 i:evs
# Webbutikker - valgene træffes når butikken tilkobles.
#
# En BUTIKSFORBINDELSE (shop_connections) hører til én webhook-nøgle (inc/webhook.lib.php) og bærer
# butikkens valg: platform (adapter), model, automatisk bogføring, priser inkl./ekskl. moms, betalt ved
# bestilling, mellemregningskonto, salgs-/fragtkonto og lager. Valgene kan ændres når som helst - de
# gælder de ordrer der kommer ind derefter; allerede bogførte ordrer røres aldrig.
#
#   Platform-adapter (inc/shop_adapters/<platform>.php): butikkens egen JSON -> det FÆLLES ordreformat
#   shop_process(): det fælles ordreformat -> det butikkens valg siger:
#     model 'invoice' (A): en faktura pr. ordre - kladde, eller bogført (invoice_post()) og betalt
#                          (invoice_register_payment() på mellemregningskontoen) - returnering = kreditnota
#     model 'daily'   (B): ordren noteres (shop_orders) - en dags ordrer bogføres samlet (shop_book_days()):
#                          DEBET mellemregning / KREDIT salg, fragt og moms. Butikkens kvitteringer er bilagene.
#
# Det fælles ordreformat:
#   ['kind' => 'order'|'refund', 'external_id' => ordrenummer, 'order_ref' => (refund) ordrenummeret der
#    returneres fra, 'date' => 'Y-m-d', 'currency' => null|'DKK', 'paid' => null|bool, 'prices_incl_vat' =>
#    null|bool (null: butikkens valg), 'customer' => [email, name, phone, address, cvr], 'delivery_address',
#    'lines' => [['type' => product|shipping|fee|discount|text, 'sku', 'text', 'qty', 'price', 'vat_rate']],
#    'total' => null|beløb inkl. moms (kontrol), 'note']
#
# Ikke migreret (shop_ready() = false): webhook_invoice.php virker som før (kun kladder, eget format).
#
# TRE MÅDER ordrerne kommer ind:
#   - TinyCash JSON (native): butikken POSTer til webhook_invoice.php med butikkens API-nøgle (X-Webhook-Key)
#   - WooCommerce / Shopify: platformens EGNE ordre-webhooks POSTes til webhook_shop.php?acc=..&shop=.. og
#     godkendes med platformens HMAC-signatur (butikkens hemmelighed, shop_connections.secret). Et gentaget kald og
#     en ordre der ikke er betalt endnu, svares med 200 (ellers slår platformen webhooken fra efter nogle fejl).
#   - PrestaShop: TinyCash HENTER selv nye ordrer via butikkens Webservice-API (api_url + api_key) - knappen
#     "Hent nye ordrer", eller en cron-adresse (webhook_shop.php?..&fetch=<hemmelighed>). last_remote_id husker hvor.
# Udbetalingen fra betalingsudbyderen (Bambora, Stripe, Shopify Payments ...) afstemmes i bankafstemningen mod
# butikkens mellemregningskonto - gebyret bogføres samtidig (reconcile_shop_payout(), inc/reconcile.inc.php).
require_once __DIR__ . '/invoice_post.inc.php';

const SHOP_PLATFORMS = ['native' => 'TinyCash JSON', 'woocommerce' => 'WooCommerce', 'shopify' => 'Shopify', 'prestashop' => 'PrestaShop', 'magento' => 'Magento'];
const SHOP_LINE_TYPES = ['product', 'shipping', 'fee', 'discount', 'text'];

class ShopError extends Exception {
    public int $http;
    public function __construct(string $message, int $http = 400) { parent::__construct($message);  $this->http = $http; }
}
// Et kald der bevidst IKKE bliver til noget (en ubetalt / annulleret ordre, en anden webhook-type) - svares med 200
class ShopIgnore extends Exception {}

// Platforme hvor TinyCash selv henter ordrerne (i stedet for at butikken sender dem)
const SHOP_PULL_PLATFORMS = ['prestashop'];
// Platforme der sender deres egne webhooks med en HMAC-signatur (webhook_shop.php)
const SHOP_SIGNED_PLATFORMS = ['woocommerce', 'shopify'];

function shop_ready($conn): bool {
    static $ready = null;
    if ($ready === null) $ready = db_has_table($conn, 'shop_connections') && db_has_table($conn, 'shop_orders');
    return $ready;
}

// Tabellerne (idempotent) - kaldt af db-setup/migrate_shop_connections.php og create_all_tables_for()
function shop_ensure_schema($conn, bool $is_sqlite): array {
    $out = [];
    $id  = $is_sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $txt = $is_sqlite ? 'TEXT' : 'VARCHAR(190)';
    $big = $is_sqlite ? 'TEXT' : 'MEDIUMTEXT';
    $int = $is_sqlite ? 'INTEGER' : 'INT';
    $num = $is_sqlite ? 'REAL' : 'DECIMAL(15,2)';
    $eng = $is_sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $tables = [
        'shop_connections' => "CREATE TABLE shop_connections (
            shop_id $id, name $txt NOT NULL, platform $txt NOT NULL, key_id $txt, mode $txt NOT NULL, mode_since $txt,
            auto_post $int DEFAULT 0, paid_default $int DEFAULT 1, prices_incl_vat $int DEFAULT 1, track_stock $int DEFAULT 1,
            clearing_acc $int, sales_acc $int, shipping_acc $int, shipping_vat $num DEFAULT 25, active $int DEFAULT 1,
            created_at $txt, updated_at $txt, secret $txt, api_url $txt, api_key $txt, last_remote_id $txt, last_fetch_at $txt, last_fetch_msg $big)$eng",
        'shop_orders' => "CREATE TABLE shop_orders (
            order_id $id, shop_id $int NOT NULL, kind $txt NOT NULL, external_id $txt NOT NULL, order_ref $txt, order_date $txt,
            mode $txt, cust_id $int, customer_name $txt, net_sales $num DEFAULT 0, net_shipping $num DEFAULT 0, vat $num DEFAULT 0,
            gross $num DEFAULT 0, paid $int DEFAULT 0, payment_done $int DEFAULT 0, inv_id $int, credit_inv_id $int, day_jou_id $int,
            status $txt, message $big, payload $big, created_at $txt)$eng",
    ];
    foreach ($tables as $t => $sql) {
        if (db_has_table($conn, $t)) { $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), $t));  continue; }
        $out[] = DB::query($conn, $sql) ? ('[OK] ' . sprintf(lang("@The table '%s' was created."), $t)) : ('[' . lang('@ERROR') . '] ' . sprintf('%s:', $t) . ' ') . DB::error($conn);
    }
    // Ét ordrenummer pr. butik og art: et gentaget kald (retry) afvises i stedet for at give en dublet
    $has_idx = tc_index_exists($conn, 'shop_orders', 'ux_shop_orders_ext');
    if (!$has_idx) $out[] = DB::query($conn, "CREATE UNIQUE INDEX ux_shop_orders_ext ON shop_orders (shop_id, kind, external_id)") ? ('[OK] ' . lang('@Index ux_shop_orders_ext created.')) : ('[' . lang('@ERROR') . '] ' . lang('@index:') . ' ') . DB::error($conn);
    // Platform-integrationerne (signeret webhook / hentning): kolonner på en ældre shop_connections
    // (ioss: butikkens varer sendes fra et land uden for EU - se shop_is_ioss())
    // (pay_link: skabelonen til fakturaernes betalingslink - se shop_pay_link())
    foreach (['secret' => $txt, 'api_url' => $txt, 'api_key' => $txt, 'last_remote_id' => $txt, 'last_fetch_at' => $txt, 'last_fetch_msg' => $big, 'ioss' => "$int DEFAULT 0", 'pay_link' => $big] as $col => $type) {
        if (shop_col_exists($conn, 'shop_connections', $col)) continue;
        $out[] = DB::query($conn, "ALTER TABLE shop_connections ADD COLUMN $col $type") ? ('[OK] ' . sprintf(lang('@The column shop_connections.%s was added.'), $col)) : ('[' . lang('@ERROR') . '] ' . sprintf('%s:', $col) . ' ') . DB::error($conn);
    }
    return $out;
}
// Har shop_connections platform-kolonnerne? (shop_connections.php opgraderer selv, hvis ikke)
function shop_platform_ready($conn): bool {
    return shop_ready($conn) && shop_col_exists($conn, 'shop_connections', 'secret');
}

function shop_list($conn): array {
    $list = [];
    $res = DB::query($conn, "SELECT * FROM shop_connections ORDER BY name");
    if ($res) while ($r = DB::fetch_assoc($res)) $list[(int)$r['shop_id']] = $r;
    return $list;
}
function shop_get($conn, int $shop_id): ?array {
    return DB::fetch_assoc(DB::query($conn, "SELECT * FROM shop_connections WHERE shop_id = $shop_id")) ?: null;
}
function shop_get_by_key($conn, string $key_id): ?array {
    if ($key_id === '') return null;
    return DB::fetch_assoc(DB::query($conn, "SELECT * FROM shop_connections WHERE key_id = '" . DB::escape($conn, $key_id) . "' AND active = 1")) ?: null;
}

// Konti til valglisterne: [acc_id => "1000 - Salg"] for de givne kontotyper
function shop_account_options($conn, array $types, array $keep = []): array {
    require_once __DIR__ . '/accounts.inc.php';     // slukkede konti udeladt (de valgte beholdes), dæmpede nederst
    $in = implode(',', array_map(fn($t) => "'" . DB::escape($conn, $t) . "'", $types));
    $opts = [];
    $res = DB::query($conn, "SELECT acc_id, acc_name" . acc_status_col($conn) . " FROM accounts WHERE acc_type IN ($in) AND " . acc_visible_sql($conn, '', $keep) . " ORDER BY " . acc_order_sql($conn) . "acc_id");
    if ($res) while ($r = DB::fetch_assoc($res)) $opts[(int)$r['acc_id']] = $r['acc_id'] . ' - ' . acc_label($r['acc_name'], $r['acc_status'] ?? null);
    return $opts;
}
function shop_account_exists($conn, int $acc_id): bool {
    return $acc_id > 0 && (bool)tc_account_ok($conn, $acc_id);
}
// "Mellemregning webbutik" (balancekonto) - første ledige nummer 5850-5899
function shop_create_clearing_account($conn, string $name): int {
    // Clearingkontoen må ikke få et standardnummer (5850-5899 rummer standardkonti) og knyttes til 6330 "Øvrige
    // tilgodehavender", når standardkontoplanen er indlæst (SAF-T).
    $std = [];
    $doc = json_decode((string)@file_get_contents(__DIR__ . '/../json-data/standardkontoplan_2026.json'), true);
    foreach ((array)($doc['accounts'] ?? []) as $sa) $std[(int)$sa['no']] = true;
    $ref = DB::fetch_assoc(@DB::query($conn, "SELECT std_id FROM std_accounts WHERE std_id = 6330")) ? 6330 : null;
    for ($n = 5850; $n <= 5899; $n++) {
        if (isset($std[$n]) || shop_account_exists($conn, $n) || DB::fetch_assoc(DB::query($conn, "SELECT acc_id FROM ledger WHERE acc_id = $n LIMIT 1"))) continue;
        $row = ['acc_id' => $n, 'acc_name' => $name, 'acc_type' => 'asset', 'vat_rate' => 0];
        if ($ref) $row['std_ref_id'] = $ref;
        if (!DB::insert($conn, 'accounts', $row)) throw new Exception(DB::error($conn));
        log_action($conn, 'CREATE_ACCOUNT', 'accounts', $n, null, ['acc_name' => $name, 'reason' => 'webbutik mellemregning']);
        return $n;
    }
    throw new Exception('No free account numbers between 5850 and 5899.');
}

// --- Adaptere ---------------------------------------------------------------------------------
function shop_adapter_available(string $platform): bool {
    return isset(SHOP_PLATFORMS[$platform]) && is_file(__DIR__ . '/shop_adapters/' . $platform . '.php');
}
function shop_parse(array $shop, string $raw, array $headers): array {
    $platform = (string)$shop['platform'];
    if (!shop_adapter_available($platform)) throw new ShopError('No adapter for the platform "' . $platform . '" yet - choose "TinyCash JSON" or send the TinyCash format.', 501);
    require_once __DIR__ . '/shop_adapters/' . $platform . '.php';
    $fn = 'shop_adapter_' . $platform;
    return $fn($raw, $headers, $shop);
}
// Kaldets headere - getallheaders() findes ikke under alle PHP-opsætninger (fx ældre FastCGI); ellers fra $_SERVER
function shop_request_headers(): array {
    if (function_exists('getallheaders')) { $h = getallheaders();  if (is_array($h) && $h) return $h; }
    $out = [];
    foreach ($_SERVER as $k => $v) if (strpos($k, 'HTTP_') === 0) $out[str_replace('_', '-', substr($k, 5))] = $v;
    return $out;
}
// Headernavne uden forskel på store/små bogstaver: ['x-wc-webhook-signature' => '...']
function shop_headers_lc(array $headers): array {
    $out = [];
    foreach ($headers as $k => $v) $out[strtolower((string)$k)] = is_array($v) ? (string)reset($v) : (string)$v;
    return $out;
}
// HMAC-SHA256 i base64 (WooCommerce og Shopify bruger begge den form) - sammenlignes i konstant tid
function shop_hmac_ok(string $raw, string $secret, string $given): bool {
    if ($secret === '' || $given === '') return false;
    return hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), trim($given));
}
// En ny hemmelighed til en butik (vises i shop_connections.php - indsættes i butikkens webhook-opsætning)
function shop_new_secret(): string {
    return 'tcs_' . bin2hex(random_bytes(20));
}
// Tal / ja-nej fra en butiks JSON (bruges af alle adaptere)
if (!function_exists('shop_num')) {
    function shop_num($v): float {
        if (is_int($v) || is_float($v)) return (float)$v;
        return parse_dk_number(preg_replace('/[^0-9,.\-]/', '', (string)$v));
    }
}
if (!function_exists('shop_bool')) {
    function shop_bool($v): bool {
        if (is_bool($v)) return $v;
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'ja', 'on', 'y'], true);
    }
}

// Et SIGNERET kald fra en platform (webhook_shop.php): signaturen kontrolleres af adapterens shop_verify_<platform>(),
// derefter som ethvert andet kald. En gentagelse (409) og en ignoreret webhook svares med 200.
function shop_handle_signed_request($conn, array $shop, string $raw, array $headers): array {
    $platform = (string)$shop['platform'];
    if (!in_array($platform, SHOP_SIGNED_PLATFORMS, true) || !shop_adapter_available($platform)) {
        return ['http' => 400, 'body' => ['success' => false, 'error' => 'This shop does not receive signed platform webhooks.']];
    }
    require_once __DIR__ . '/shop_adapters/' . $platform . '.php';
    $verify = 'shop_verify_' . $platform;
    $h = shop_headers_lc($headers);
    if (!$verify($raw, $h, (string)($shop['secret'] ?? ''))) return ['http' => 401, 'body' => ['success' => false, 'error' => 'Invalid or missing signature.']];
    try {
        $res = shop_process($conn, $shop, shop_parse($shop, $raw, $h));
    } catch (ShopIgnore $e) {
        return ['http' => 200, 'body' => ['success' => true, 'ignored' => $e->getMessage()]];
    } catch (ShopError $e) {
        return ['http' => $e->http, 'body' => ['success' => false, 'error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('[shop] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        // (en uventet fejl - fx fra databasen - sendes ikke til butikken: den kan afsløre tabeller og stier; ShopError ovenfor er de tilsigtede svar)
        return ['http' => 500, 'body' => ['success' => false, 'error' => 'Internal error in TinyCash - see the error log.']];
    }
    if ($res['http'] === 409) { $res['http'] = 200;  $res['body']['success'] = true;  $res['body']['duplicate'] = true;  unset($res['body']['error']); }
    return $res;
}

// HENT nye ordrer fra en pull-platform (PrestaShop) og behandl dem. Returnerer ['fetched' => n, 'created' => n,
// 'ignored' => n, 'errors' => [ordre => fejl]]. last_remote_id flyttes kun frem forbi ordrer der er behandlet eller
// bevidst sprunget over - en ordre der fejlede, prøves igen næste gang (den og alt efter den).
function shop_fetch_orders($conn, array $shop, int $limit = 50): array {
    $platform = (string)$shop['platform'];
    $out = ['fetched' => 0, 'created' => 0, 'ignored' => 0, 'duplicates' => 0, 'errors' => []];
    if (!in_array($platform, SHOP_PULL_PLATFORMS, true) || !shop_adapter_available($platform)) { $out['errors']['*'] = 'This platform is not fetched by TinyCash.';  return $out; }
    require_once __DIR__ . '/shop_adapters/' . $platform . '.php';
    $pull = 'shop_pull_' . $platform;
    $sid  = (int)$shop['shop_id'];
    $last = (string)($shop['last_remote_id'] ?? '');
    try {
        $items = $pull($shop, $last, $limit);            // [['remote_id' => .., 'order' => fælles format | null, 'ignore' => grund | null], ...] stigende
    } catch (Throwable $e) {
        $out['errors']['*'] = $e->getMessage();
        $items = [];
    }
    // En ordre der venter på betaling, eller som fejlede, holder last_remote_id tilbage (den hentes igen næste gang) -
    // de senere ordrer behandles alligevel; når de hentes igen, er de dubletter (409) og røres ikke.
    $new_last = $last;  $blocked = false;
    foreach ($items as $it) {
        $out['fetched']++;
        $rid = (string)$it['remote_id'];
        if (!empty($it['ignore'])) {
            $out['ignored']++;
            if (!empty($it['wait'])) $blocked = true; elseif (!$blocked) $new_last = $rid;
            continue;
        }
        try {
            $res = shop_process($conn, $shop, $it['order']);
            if ($res['http'] === 409) $out['duplicates']++; else $out['created']++;
            if (!$blocked) $new_last = $rid;
        } catch (ShopIgnore $e) {
            $out['ignored']++;
            if (!$blocked) $new_last = $rid;
        } catch (Throwable $e) {
            $out['errors'][$rid] = $e->getMessage();
            $blocked = true;
        }
    }
    // (statusteksten vises på forbindelsessiden - den var dansk i alle lande)
    $msg = sprintf(lang('@%s: %d fetched, %d created, %d duplicates, %d skipped'), date('Y-m-d H:i'), $out['fetched'], $out['created'], $out['duplicates'], $out['ignored'])
         . ($out['errors'] ? ' - ' . lang('@errors:') . ' ' . implode('; ', array_map(fn($k, $v) => "$k: $v", array_keys($out['errors']), $out['errors'])) : '');
    DB::query($conn, "UPDATE shop_connections SET last_remote_id = '" . DB::escape($conn, $new_last) . "', last_fetch_at = '" . date('Y-m-d H:i:s')
        . "', last_fetch_msg = '" . DB::escape($conn, mb_substr($msg, 0, 2000)) . "' WHERE shop_id = $sid");
    if (function_exists('log_action')) log_action($conn, 'SHOP_FETCH', 'shop_connections', $sid, null, $out + ['last_remote_id' => $new_last]);
    return $out;
}

// Et kald fra butikken: adapter + behandling -> ['http' => kode, 'body' => svar]
function shop_handle_request($conn, array $shop, string $raw, array $headers): array {
    try {
        return shop_process($conn, $shop, shop_parse($shop, $raw, $headers));
    } catch (ShopError $e) {
        return ['http' => $e->http, 'body' => ['success' => false, 'error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('[shop] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        return ['http' => 500, 'body' => ['success' => false, 'error' => 'Internal error in TinyCash - see the error log.']];      // (som shop_handle_signed_request())
    }
}

// --- Linjer -----------------------------------------------------------------------------------
// Linjerne i DKK ekskl./inkl. moms. Pris inkl. moms: linjens BRUTTO er det butikken tog - netto og moms
// regnes ud af den (så brutto passer på øren). Varenummer: kendt produkt -> produktets navn/konto-moms;
// ukendt -> fritekst (advarsel). Fragt/gebyr/rabat/fritekst kræver intet varenummer.
function shop_resolve_lines($conn, array $shop, array $order, array &$warnings): array {
    // EU-OSS/IOSS: en sats ordren ikke selv sender (varens konto, butikkens fragtmoms) er hjemlandets - den skal være
    // modtagerlandets (fragten følger varen); ellers blev hver sådan ordre en kladde med "landet har ikke 25 %"
    $party = shop_party((array)($order['customer'] ?? []));
    $odate = tc_is_date((string)($order['date'] ?? '')) ? (string)$order['date'] : null;
    $dest  = shop_is_ioss($conn, $shop, $order) ? ioss_dest_for(...$party) : (oss_ready($conn) ? oss_dest_for($party[0], $party[1], $odate) : null);
    $incl = $order['prices_incl_vat'] ?? null;
    $incl = ($incl === null) ? !empty($shop['prices_incl_vat']) : (bool)$incl;
    $out = [];
    foreach ($order['lines'] as $i => $l) {
        $type = in_array($l['type'] ?? 'product', SHOP_LINE_TYPES, true) ? ($l['type'] ?? 'product') : 'product';
        // (et tal sendt som tekst med komma - "2,5", "12,50" - blev til 2 og 12; som webhook_invoice.php)
        $num  = fn($v) => (is_int($v) || is_float($v)) ? (float)$v : parse_dk_number((string)$v);
        $qty  = $num($l['qty'] ?? 1);
        if ($qty <= 0 && $type !== 'discount') throw new ShopError("lines[$i]: the quantity must be greater than 0.");
        if ($type === 'discount') $qty = 1;
        $sku  = trim((string)($l['sku'] ?? ''));
        $prod = null;
        if ($sku !== '') {
            $prod = DB::fetch_assoc(DB::query($conn, "SELECT p.prod_id, p.prod_name, p.prod_price, a.vat_rate FROM products p
                LEFT JOIN accounts a ON p.acc_id = a.acc_id WHERE p.prod_sku = '" . DB::escape($conn, $sku) . "'"));
            if (!$prod && $type === 'product') $warnings[] = "lines[$i]: no product with sku \"$sku\" - booked as a text line";
        }
        $text = trim((string)($l['text'] ?? '')) !== '' ? trim((string)$l['text']) : ($prod['prod_name'] ?? ($type === 'shipping' ? lang('@Shipping') : ($type === 'discount' ? lang('@Discount') : ($type === 'fee' ? lang('@Fee') : ''))));
        if ($text === '') throw new ShopError("lines[$i]: a text is needed for a line without a known sku.");
        $vat = isset($l['vat_rate']) ? $num($l['vat_rate'])
             : ($prod && $prod['vat_rate'] !== null ? (float)$prod['vat_rate'] : ($type === 'shipping' ? (float)($shop['shipping_vat'] ?? tc_vat_std_rate()) : tc_vat_std_rate()));
        if (!isset($l['vat_rate']) && $dest !== null) $vat = oss_map_rate($dest, $vat);
        if (!isset($l['price']) && !$prod) throw new ShopError("lines[$i]: a price is needed for a line without a known sku.");
        $price = isset($l['price']) ? $num($l['price']) : (float)$prod['prod_price'] * ($incl ? (1 + $vat / 100) : 1);
        // Momssats 0-100 (-100 gav division med nul) og ikke-negative priser (undtagen rabatlinjer).
        if (!is_finite($vat) || $vat < 0 || $vat > 100) throw new ShopError("lines[$i]: vat_rate must be between 0 and 100.");
        if (!is_finite($price) || !is_finite($qty) || ($price < 0 && $type !== 'discount')) throw new ShopError("lines[$i]: the price must be 0 or more (use a line of type discount for a discount).");
        if ($type === 'discount') $price = -abs($price);
        $line_amount = round($qty * $price, 2);                        // what the shop charged for the line (incl. or excl. VAT)
        if ($incl) { $gross = $line_amount;  $net = round($gross / (1 + $vat / 100), 2);  $line_vat = round($gross - $net, 2); }
        else       { $net = $line_amount;  $line_vat = round($net * $vat / 100, 2);  $gross = round($net + $line_vat, 2); }
        $out[] = ['type' => $type, 'prod_id' => $prod ? (int)$prod['prod_id'] : 0, 'text' => $text, 'qty' => $qty, 'vat' => $vat,
                  'net' => $net, 'line_vat' => $line_vat, 'gross' => $gross, 'unit_net' => $qty != 0 ? round($net / $qty, 4) : $net];
    }
    return $out;
}

// --- Kunde ------------------------------------------------------------------------------------
// Kundens land (ISO) og momsnummer fra ordren: ['DE', 'DE123456789']. Et "cvr" med landekode (WooCommerce' momsnummer-
// felt) tæller som momsnummer. Afgør EU-OSS (privat i et andet EU-land) og omvendt betalingspligt (erhverv).
function shop_party(array $c): array {
    $cc = strtoupper(trim((string)($c['country'] ?? '')));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) $cc = '';
    $vat = (string)(tc_vat_id_clean($c['vat_id'] ?? '') ?? '');
    if ($vat === '') {
        $cvr = (string)(tc_vat_id_clean($c['cvr'] ?? '') ?? '');
        if (preg_match('/^[A-Z]{2}[0-9A-Z]/', $cvr) && in_array(substr($cvr, 0, 2), array_merge(TC_EU_COUNTRIES, ['EL']), true)) $vat = $cvr;
    }
    return [$cc, $vat];
}

// IOSS-salg: butikken (eller ordren med "ioss": true/false) sender fra et land uden for EU, virksomheden har et
// IOSS-nummer, og køberen er en forbruger i EU. Grænsen på 150 EUR og satserne tjekkes ved bogføringen.
function shop_is_ioss($conn, array $shop, array $order): bool {
    if (!ioss_ready($conn) || !ioss_registered()) return false;
    $flag = array_key_exists('ioss', $order) && $order['ioss'] !== null ? (bool)$order['ioss'] : !empty($shop['ioss']);
    return $flag && ioss_dest_for(...shop_party((array)($order['customer'] ?? []))) !== null;
}

// Match på e-mail - ellers oprettes kunden; uden e-mail: butikkens fælles "kunde uden e-mail"
function shop_customer($conn, array $shop, array $c): int {
    $s = get_settings($conn);
    // default_payment_terms er firmaets betalingsTEKST, ikke et antal dage - derfor 8 dage, medmindre den er et tal.
    $terms = is_numeric(trim((string)($s['default_payment_terms'] ?? ''))) ? (int)$s['default_payment_terms'] : 8;
    $email = trim((string)($c['email'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new ShopError('customer.email is not a valid email address.');
    // Kun aktive kunder matches; en kunde i papirkurven oprettes på ny.
    $active = customers_active_filter($conn);
    [$cc, $vat] = shop_party($c);
    $has_ctry = db_has_column($conn, 'customers', 'cust_country') && db_has_column($conn, 'customers', 'cust_vat_id');
    if ($email === '') {
        // (en privatkunde i et andet land får en fælles kunde pr. land med landet sat - ellers mistede ordren landet,
        // og EU-OSS/eksport kunne ikke afgøres; momsnummeret hører til én virksomhed og gemmes ikke på den fælles kunde)
        $home = strtoupper((string)tc_country_pack('iso', 'DK'));
        $foreign = $has_ctry && $cc !== '' && $cc !== $home && $vat === '';
        // (navnet var fast dansk - nu på firmaets sprog; en kunde oprettet under det gamle navn findes stadig)
        $old_name = 'Webbutik ' . $shop['name'] . ' - kunder uden e-mail' . ($foreign ? " ($cc)" : '');
        $name = sprintf(lang('@Web shop %s - customers without email'), $shop['name']) . ($foreign ? " ($cc)" : '');
        $row = DB::fetch_assoc(DB::query($conn, "SELECT cust_id FROM customers WHERE cust_name = '" . DB::escape($conn, $old_name) . "' AND (cust_email IS NULL OR cust_email = '') AND $active"));
        if ($row) return (int)$row['cust_id'];
        $row = DB::fetch_assoc(DB::query($conn, "SELECT cust_id FROM customers WHERE cust_name = '" . DB::escape($conn, $name) . "' AND (cust_email IS NULL OR cust_email = '') AND $active"));
        if ($row) return (int)$row['cust_id'];
        DB::insert($conn, 'customers', ['cust_name' => $name, 'cust_email' => '', 'cust_payment_days' => 0] + ($foreign ? ['cust_country' => $cc, 'cust_vat_id' => ''] : []));
        return (int)DB::insert_id($conn);
    }
    $row = DB::fetch_assoc(DB::query($conn, "SELECT cust_id" . ($has_ctry ? ', cust_country, cust_vat_id' : '') . " FROM customers WHERE LOWER(cust_email) = LOWER('" . DB::escape($conn, $email) . "') AND $active"));
    if ($row) {
        // (en kendt kunde uden land/momsnummer får dem fra ordren - et udfyldt felt røres ikke)
        if ($has_ctry && $cc !== '' && trim((string)$row['cust_country']) === '') DB::prepare_and_execute($conn, "UPDATE customers SET cust_country = ? WHERE cust_id = ?", [$cc, (int)$row['cust_id']]);
        if ($has_ctry && $vat !== '' && trim((string)$row['cust_vat_id']) === '') DB::prepare_and_execute($conn, "UPDATE customers SET cust_vat_id = ? WHERE cust_id = ?", [$vat, (int)$row['cust_id']]);
        return (int)$row['cust_id'];
    }
    $name = trim((string)($c['name'] ?? '')) ?: $email;
    $new = ['cust_name' => $name, 'cust_email' => $email, 'cust_phone' => trim((string)($c['phone'] ?? '')),
            'cust_address' => trim((string)($c['address'] ?? '')), 'cust_cvr' => trim((string)($c['cvr'] ?? '')), 'cust_payment_days' => $terms];
    if ($has_ctry) $new += ['cust_country' => $cc, 'cust_vat_id' => $vat];
    if (!DB::insert($conn, 'customers', $new)) {
        throw new Exception('Could not create the customer: ' . DB::error($conn));
    }
    $id = (int)DB::insert_id($conn);
    log_action($conn, 'CREATE_CUSTOMER_WEBHOOK', 'customers', $id, null, ['cust_name' => $name, 'cust_email' => $email, 'shop' => $shop['name']]);
    return $id;
}

// --- Behandling -------------------------------------------------------------------------------
function shop_process($conn, array $shop, array $order): array {
    global $global_settings;
    $kind = ($order['kind'] ?? 'order') === 'refund' ? 'refund' : 'order';
    $ext  = trim((string)($order['external_id'] ?? ''));
    if ($ext === '') throw new ShopError('external_id (the order / refund number of the shop) is required.');
    $base = strtoupper($global_settings['currency'] ?? 'DKK');
    if (!empty($order['currency']) && strtoupper((string)$order['currency']) !== $base) throw new ShopError('Orders in ' . $order['currency'] . ' are not supported yet - only ' . $base . '.', 422);
    $date = (string)($order['date'] ?? '');
    if (!tc_is_date($date)) $date = date('Y-m-d');
    // En dato i fremtiden afvises (dagsbogføringen ville bogføre en ufærdig dag); en låst periode bogføres i dag.
    if ($date > date('Y-m-d')) throw new ShopError("The order date $date is in the future.", 422);
    $date_note = '';
    if (is_date_locked($conn, $date)) { $date_note = "order date $date is in a locked period - booked " . date('Y-m-d');  $date = date('Y-m-d'); }
    if (empty($order['lines']) || !is_array($order['lines'])) throw new ShopError('At least one line is required in "lines".');
    $ref = trim((string)($order['order_ref'] ?? ''));
    if ($kind === 'refund' && $ref === '') throw new ShopError('refund_of (the order number that is refunded) is required for a refund.');

    $dup = DB::fetch_assoc(DB::query($conn, "SELECT order_id, inv_id, credit_inv_id, status FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id']
        . " AND kind = '$kind' AND external_id = '" . DB::escape($conn, $ext) . "'"));
    if ($dup) return ['http' => 409, 'body' => ['success' => false, 'error' => 'This ' . $kind . ' is already received.', 'order_id' => (int)$dup['order_id'],
                      'invoice_id' => (int)($dup['inv_id'] ?: $dup['credit_inv_id']) ?: null, 'status' => $dup['status']]];

    // En ordre der betaler en TinyCash-faktura (via fakturaens betalingslink) er ikke et salg - den registreres som betaling
    // af fakturaen på butikkens mellemregningskonto, uanset bogføringsmodel
    $pay_inv = shop_invoice_payment_target($conn, $order, $kind, $shop, $ref);
    if ($pay_inv !== null) return shop_process_invoice_payment($conn, $shop, $order, $kind, $ext, $ref, $date, $pay_inv, $date_note);

    $warnings = $date_note !== '' ? [$date_note] : [];
    $lines = shop_resolve_lines($conn, $shop, $order, $warnings);
    $gross = round(array_sum(array_column($lines, 'gross')), 2);
    // Kontrol mod butikkens total: op til 1 kr forskel er øreafrunding (en linje uden moms) - mere er en fejl
    if (isset($order['total']) && $order['total'] !== null) {
        $o_total = (is_int($order['total']) || is_float($order['total'])) ? (float)$order['total'] : parse_dk_number((string)$order['total']);      // ("1.250,00" som tekst blev til 1,25)
        $diff = round($o_total - $gross, 2);
        if (abs($diff) > 1.00) throw new ShopError("The lines add up to $gross, but the order total is " . $o_total . '.', 422);
        if (abs($diff) >= 0.01) {
            $lines[] = ['type' => 'text', 'prod_id' => 0, 'text' => lang('@Rounding'), 'qty' => 1, 'vat' => 0, 'net' => $diff, 'line_vat' => 0, 'gross' => $diff, 'unit_net' => $diff];
            $gross = round($gross + $diff, 2);
        }
    }
    $paid = ($order['paid'] ?? null) === null ? !empty($shop['paid_default']) : (bool)$order['paid'];
    $mode = ($shop['mode'] ?? 'invoice') === 'daily' ? 'daily' : 'invoice';
    // EU-OSS: et salg til en privat kunde i et andet EU-land har modtagerlandets moms og hører på OSS-angivelsen - det
    // kan ikke stå i dagens samlede bilag (model B), så ordren bliver en faktura; dens returnering en kreditnota
    if ($mode === 'daily' && $kind === 'order' && oss_ready($conn) && oss_dest_for(...[...shop_party((array)($order['customer'] ?? [])), $date]) !== null) {
        $mode = 'invoice';
        $warnings[] = 'EU-OSS sale (private customer in another EU country) - booked as an invoice, not in the day voucher.';
    }
    // IOSS ligeså: salget hører på den månedlige IOSS-angivelse, ikke i dagens bilag
    if ($mode === 'daily' && $kind === 'order' && shop_is_ioss($conn, $shop, $order)) {
        $mode = 'invoice';
        $warnings[] = 'IOSS sale (sent from outside the EU) - booked as an invoice, not in the day voucher.';
    }
    // Salg til en kunde i et andet land (eksport, EU-salg til en virksomhed) hører i momsangivelsens rubrik B/C og evt. på
    // listeindberetningen med købers momsnummer - dagens bilag står på den hjemlige salgskonto og har ingen køber, så ordren
    // bliver en faktura
    if ($mode === 'daily' && $kind === 'order') {
        [$cc_o] = shop_party((array)($order['customer'] ?? []));
        if ($cc_o !== '' && $cc_o !== strtoupper((string)tc_country_pack('iso', 'DK'))) {
            $mode = 'invoice';
            $warnings[] = "Sale to a customer in $cc_o - booked as an invoice, not in the day voucher (VAT return boxes for sales abroad).";
        }
    }
    // En sats landet ikke har (fx tysk moms uden EU-OSS) må ikke i dagens bilag på den hjemlige momskonto - som i model A
    // bliver ordren en faktura, der står som kladde med advarslen fra shop_vat_check()
    if ($mode === 'daily' && $kind === 'order') {
        foreach ($lines as $l) if (!tc_home_rate_ok($conn, (float)$l['vat'])) {
            $mode = 'invoice';
            $warnings[] = 'A line has ' . (float)$l['vat'] . ' % VAT, which is not a VAT rate of ' . strtoupper((string)tc_country_pack('iso', 'DK')) . ' - booked as an invoice, not in the day voucher.';
            break;
        }
    }
    if ($mode === 'daily' && $kind === 'refund') {
        $om = DB::fetch_assoc(DB::query($conn, "SELECT mode FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = 'order' AND external_id = '" . DB::escape($conn, $ref) . "'"));
        if ($om && $om['mode'] === 'invoice') $mode = 'invoice';
    }
    $sign = $kind === 'refund' ? -1 : 1;
    // Model B: en returnering kræver en kendt ordre og højst ordrens beløb (model A tjekker på fakturaen,
    // shop_make_credit).
    if ($mode === 'daily' && $kind === 'refund') {
        $o = DB::fetch_assoc(DB::query($conn, "SELECT gross FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = 'order' AND external_id = '" . DB::escape($conn, $ref) . "'"));
        if (!$o) throw new ShopError("The order \"$ref\" is not known in TinyCash - a refund needs the order first.", 404);
        $done = DB::fetch_row(DB::query($conn, "SELECT COALESCE(SUM(gross), 0) FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = 'refund' AND order_ref = '" . DB::escape($conn, $ref) . "'"));
        $left = round((float)$o['gross'] + (float)($done[0] ?? 0), 2);         // refunderinger er gemt negative
        if ($gross > $left + 0.01) throw new ShopError("The refund ($gross) is more than what is left of order \"$ref\" ($left).", 422);
    }
    $net_sales = 0.0;  $net_ship = 0.0;  $vat = 0.0;
    foreach ($lines as $l) {
        if ($l['type'] === 'shipping') $net_ship += $l['net']; else $net_sales += $l['net'];
        $vat += $l['line_vat'];
    }
    $row = ['shop_id' => (int)$shop['shop_id'], 'kind' => $kind, 'external_id' => $ext, 'order_ref' => $ref, 'order_date' => $date, 'mode' => $mode,
            'customer_name' => trim((string)($order['customer']['name'] ?? ($order['customer']['email'] ?? ''))),
            'net_sales' => round($sign * $net_sales, 2), 'net_shipping' => round($sign * $net_ship, 2), 'vat' => round($sign * $vat, 2), 'gross' => round($sign * $gross, 2),
            'paid' => $paid ? 1 : 0, 'payment_done' => 0, 'message' => $warnings ? implode("\n", $warnings) : null,
            'payload' => json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => date('Y-m-d H:i:s')];

    DB::begin_transaction($conn);
    try {
        if ($mode === 'daily') {
            $row['status'] = 'pending_day';
            if (!empty($shop['track_stock'])) foreach ($lines as $l) if ($l['prod_id'] > 0) {
                stock_move($conn, (int)$l['prod_id'], -$sign * (float)$l['qty'], 'shop', $date, ['reference' => $shop['name'] . ' ' . $ext]);
            }
            $answer = ['status' => 'pending_day'];
        } elseif ($kind === 'order') {
            $answer = shop_make_invoice($conn, $shop, $order, $lines, $date, $paid, $row);
            if (!empty($answer['warnings'])) {
                $warnings = array_merge($warnings, $answer['warnings']);
                $row['message'] = implode("\n", $warnings);
                unset($answer['warnings']);
            }
        } else {
            $answer = shop_make_credit($conn, $shop, $lines, $date, $paid, $ref, $row);
        }
        if (!DB::insert($conn, 'shop_orders', $row)) throw new Exception('Could not save the order: ' . DB::error($conn));
        $answer['order_id'] = (int)DB::insert_id($conn);
        DB::commit($conn);
    } catch (Throwable $e) {
        DB::rollback($conn);
        throw $e;
    }
    if ($mode === 'daily' && !empty($shop['auto_post'])) {                   // Model B, automatisk: dage FØR denne ordres dag er hele - de bogføres
        $booked = shop_book_days($conn, $shop, $date);                          // (en sen ordre fra i går bogfører altså ikke i går - først en ordre fra i dag gør)
        if ($booked['days']) $answer['booked_days'] = $booked['days'];
    }
    return ['http' => 201, 'body' => ['success' => true, 'kind' => $kind, 'mode' => $mode] + $answer + ($warnings ? ['warnings' => $warnings] : [])];
}

// --- Betaling af en TinyCash-faktura gennem webbutikken (fakturaens "Betal nu"-link) ---
// Fakturaens betalingskode: "TC-<fakturanr>-<kontrolciffer>" (Luhn) - står i linket og kommer tilbage i ordren (varenummer,
// linjetekst eller note), uanset platform. Kontrolcifret gør, at et tilfældigt tal i en ordre ikke tages for en faktura.
function shop_pay_code($invoice_no): string {
    $d = ltrim(preg_replace('/\D/', '', (string)$invoice_no), '0');
    return $d === '' ? '' : 'TC-' . $d . '-' . tc_luhn_digit($d);
}
function shop_pay_code_find(string $text): ?string {
    // (præcis "TC-<nr>-<ciffer>" som et helt ord - et varenummer som "TC100" eller "XTC-10-01" er ikke en kode)
    if (!preg_match_all('/(?<![A-Z0-9-])TC-(\d{1,14})-(\d)(?![A-Z0-9-])/i', $text, $m, PREG_SET_ORDER)) return null;
    foreach ($m as $x) if ((int)$x[2] === tc_luhn_digit($x[1])) return $x[1];
    return null;
}
// Butikken der modtager fakturabetalinger: den første aktive med en betalingslink-skabelon
function shop_pay_shop($conn): ?array {
    if (!shop_ready($conn) || !shop_col_exists($conn, 'shop_connections', 'pay_link')) return null;
    return DB::fetch_assoc(DB::query($conn, "SELECT * FROM shop_connections WHERE active = 1 AND pay_link IS NOT NULL AND pay_link <> '' ORDER BY shop_id LIMIT 1")) ?: null;
}
// Fakturaens betalingslink - null for en kladde, en kreditnota, en faktura uden skyldigt beløb eller uden en butik med skabelon
// (status alene siger ikke om der skyldes noget: en krediteret faktura kan stadig skylde et rykkergebyr).
// Pladsholdere: {code} {invoice_no} {amount} (1250.00) {amount_dk} (1.250,00) {currency} {email} {name} {ref} (betalingsreference)
function shop_pay_link($conn, int $inv_id): ?string {
    $shop = shop_pay_shop($conn);
    if (!$shop) return null;
    $inv = DB::fetch_assoc(DB::query($conn, "SELECT i.*, c.cust_email, c.cust_name FROM invoices i LEFT JOIN customers c ON c.cust_id = i.cust_id WHERE i.inv_id = $inv_id"));
    if (!$inv || !empty($inv['credit_ref']) || empty($inv['invoice_no']) || strtolower((string)$inv['inv_status']) === 'draft') return null;
    // En faktura i fremmed valuta: butikken tager kun imod regnskabets valuta (shop_process()) - linket ville bede kunden
    // betale det omregnede beløb i en anden valuta end fakturaens
    $base = strtoupper((string)setting('currency', 'DKK'));
    if (!empty($inv['currency']) && strtoupper((string)$inv['currency']) !== $base) return null;
    $open = invoice_open_dkk($conn, $inv_id);
    if ($open <= 0.01) return null;
    $ref = function_exists('tc_payment_ref') ? tc_payment_ref($inv['invoice_no']) : null;
    $vals = ['code' => shop_pay_code($inv['invoice_no']), 'invoice_no' => (string)$inv['invoice_no'], 'amount' => number_format($open, 2, '.', ''),
             'amount_dk' => fmt_dk($open), 'currency' => $base, 'email' => (string)($inv['cust_email'] ?? ''),
             'name' => (string)($inv['cust_name'] ?? ''), 'ref' => (string)($ref['ref'] ?? '')];
    $url = preg_replace_callback('/\{(code|invoice_no|amount|amount_dk|currency|email|name|ref)\}/', fn($m) => rawurlencode($vals[$m[1]]), (string)$shop['pay_link']);
    return preg_match('~^https://~i', $url) ? $url : null;
}
// Er ordren en betaling af en faktura? -> fakturaens inv_id. En returnering af en sådan ordre følger ordren.
function shop_invoice_payment_target($conn, array $order, string $kind, array $shop, string $ref): ?int {
    if ($kind === 'refund') {
        if ($ref === '') return null;
        $o = DB::fetch_assoc(DB::query($conn, "SELECT inv_id FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = 'order' AND mode = 'invoice_payment' AND external_id = '" . DB::escape($conn, $ref) . "'"));
        return $o ? (int)$o['inv_id'] : null;
    }
    $hay = (string)($order['note'] ?? '') . "\n" . (string)($order['pay_code'] ?? '');
    foreach ((array)($order['lines'] ?? []) as $l) $hay .= "\n" . ($l['sku'] ?? '') . "\n" . ($l['text'] ?? '');
    $no = shop_pay_code_find($hay);
    if ($no === null) return null;
    $inv = DB::fetch_assoc(DB::query($conn, "SELECT inv_id FROM invoices WHERE invoice_no = " . (int)$no . " AND credit_ref IS NULL"));
    if (!$inv) throw new ShopError("The order pays invoice $no, which is not known in TinyCash.", 404);
    return (int)$inv['inv_id'];
}
function shop_process_invoice_payment($conn, array $shop, array $order, string $kind, string $ext, string $ref, string $date, int $inv_id, string $date_note): array {
    $dup = DB::fetch_assoc(DB::query($conn, "SELECT order_id FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = '$kind' AND external_id = '" . DB::escape($conn, $ext) . "'"));
    if ($dup) return ['http' => 409, 'body' => ['success' => false, 'error' => 'This ' . $kind . ' is already received.', 'order_id' => (int)$dup['order_id'], 'invoice_id' => $inv_id]];
    $num = fn($v) => (is_int($v) || is_float($v)) ? (float)$v : parse_dk_number((string)$v);
    $gross = 0.0;
    $incl  = $order['prices_incl_vat'] ?? null;
    $incl  = ($incl === null) ? !empty($shop['prices_incl_vat']) : (bool)$incl;      // (priser uden moms: kunden betalte prisen + moms)
    foreach ((array)$order['lines'] as $l) {
        $lg = ($l['type'] ?? '') === 'discount' ? -abs($num($l['price'] ?? 0)) : $num($l['qty'] ?? 1) * $num($l['price'] ?? 0);
        $gross += $incl ? $lg : $lg * (1 + $num($l['vat_rate'] ?? 0) / 100);
    }
    if (isset($order['total']) && $order['total'] !== null) $gross = $num($order['total']);      // (det kunden betalte)
    $gross = round(abs($gross), 2);
    if ($gross < 0.01) throw new ShopError('The payment of the invoice has no amount.', 422);
    $clearing = (int)($shop['clearing_acc'] ?? 0);
    if ($clearing <= 0 || !shop_account_exists($conn, $clearing)) throw new ShopError('The shop has no clearing account - choose one under Web shops.', 422);
    $inv = DB::fetch_assoc(DB::query($conn, "SELECT inv_id, invoice_no, inv_status, cust_id FROM invoices WHERE inv_id = $inv_id"));
    if (strtolower((string)$inv['inv_status']) === 'draft') throw new ShopError('Invoice ' . $inv['invoice_no'] . ' is a draft and cannot be paid yet.', 422);
    $warnings = $date_note !== '' ? [$date_note] : [];
    $open = invoice_open_dkk($conn, $inv_id);
    if ($kind === 'order' && $gross > $open + 0.01) $warnings[] = 'The payment (' . fmt_dk($gross) . ') is more than what was owed (' . fmt_dk($open) . ') - the difference is a credit for the customer.';
    $sign = $kind === 'refund' ? -1 : 1;
    $row = ['shop_id' => (int)$shop['shop_id'], 'kind' => $kind, 'external_id' => $ext, 'order_ref' => $ref, 'order_date' => $date, 'mode' => 'invoice_payment',
            'cust_id' => (int)$inv['cust_id'], 'customer_name' => trim((string)($order['customer']['name'] ?? ($order['customer']['email'] ?? ''))),
            'net_sales' => 0, 'net_shipping' => 0, 'vat' => 0, 'gross' => round($sign * $gross, 2), 'paid' => 1, 'payment_done' => 1,
            'inv_id' => $inv_id, 'status' => 'invoice_payment', 'message' => $warnings ? implode("\n", $warnings) : null,
            'payload' => json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => date('Y-m-d H:i:s')];
    $order_id = DB::transaction($conn, function () use ($conn, $shop, $inv_id, $date, $gross, $sign, $ext, $row) {
        invoice_register_payment_steps($conn, $inv_id, $date, $sign * $gross, (int)$shop['clearing_acc'], $shop['name'] . ' ' . $ext);
        if (!DB::insert($conn, 'shop_orders', $row)) throw new Exception('Could not save the order: ' . DB::error($conn));
        return (int)DB::insert_id($conn);
    });
    return ['http' => 201, 'body' => ['success' => true, 'kind' => $kind, 'mode' => 'invoice_payment', 'invoice_id' => $inv_id,
            'invoice_no' => $inv['invoice_no'], 'amount' => $sign * $gross, 'order_id' => $order_id] + ($warnings ? ['warnings' => $warnings] : [])];
}

// Model A, ordre: kladde - og bogført + betalt, hvis butikken har valgt det
function shop_make_invoice($conn, array $shop, array $order, array $lines, string $date, bool $paid, array &$row): array {
    global $global_settings;
    $cust_id = shop_customer($conn, $shop, (array)($order['customer'] ?? []));
    $row['cust_id'] = $cust_id;
    $c = DB::fetch_assoc(DB::query($conn, "SELECT cust_payment_days FROM customers WHERE cust_id = $cust_id"));
    $due = date('Y-m-d', strtotime($date . ' +' . (int)($c['cust_payment_days'] ?? 8) . ' days'));
    $inv = ['cust_id' => $cust_id, 'inv_date' => $date, 'inv_due_date' => $due, 'inv_status' => 'draft',
            'inv_note' => trim((string)($order['note'] ?? '')), 'cust_reference' => 'Ordre ' . $row['external_id'],
            'delivery_address' => trim((string)($order['delivery_address'] ?? '')), 'currency' => $global_settings['currency'] ?? 'DKK'];
    if (shop_col_exists($conn, 'invoices', 'external_ref')) $inv['external_ref'] = $shop['shop_id'] . ':' . $row['external_id'];
    $ioss = shop_is_ioss($conn, $shop, $order);
    if ($ioss) $inv['inv_ioss'] = 'Y';
    if (!DB::insert($conn, 'invoices', $inv)) throw new Exception('Could not create the invoice: ' . DB::error($conn));
    $inv_id = (int)DB::insert_id($conn);
    foreach ($lines as $l) {
        if (!DB::insert($conn, 'invoice_lines', ['inv_id' => $inv_id, 'line_text' => $l['text'], 'quantity' => $l['qty'], 'price_each' => $l['unit_net'],
                'line_vat_rate' => $l['vat'], 'prod_id' => $l['prod_id']])) throw new Exception('Could not save a line: ' . DB::error($conn));
    }
    // MySQL gemmer stykprisen med 2 decimaler - en øreforskel til det betalte lægges på en øreafrundingslinje (uden moms).
    $want = round(array_sum(array_column($lines, 'gross')), 2);
    $diff = round($want - invoice_dkk_totals($conn, $inv_id)['incl'], 2);
    if (abs($diff) >= 0.01 && abs($diff) <= 1.00) {
        DB::insert($conn, 'invoice_lines', ['inv_id' => $inv_id, 'line_text' => lang('@Rounding'), 'quantity' => 1, 'price_each' => $diff, 'line_vat_rate' => 0, 'prod_id' => 0]);
    }
    $row['inv_id'] = $inv_id;
    log_action($conn, 'CREATE_DRAFT_INVOICE_WEBHOOK', 'invoices', $inv_id, null, ['shop' => $shop['name'], 'external_id' => $row['external_id']]);
    if (empty($shop['auto_post'])) { $row['status'] = 'draft';  return ['invoice_id' => $inv_id, 'status' => 'draft']; }
    // Momsen skal passe til landet, før fakturaen bogføres automatisk - ellers bliver den en kladde til rettelse
    $hold = '';
    if ($ioss) {
        try { ioss_check_invoice($conn, $inv_id, $cust_id);  ioss_accounts($conn); }
        catch (Exception $e) { $hold = 'IOSS sale: ' . $e->getMessage() . ' - left as a draft.'; }
    } else {
        $hold = shop_vat_check($conn, $cust_id, $lines, $date);
    }
    if ($hold !== '') { $row['status'] = 'draft';  return ['invoice_id' => $inv_id, 'status' => 'draft', 'warnings' => [$hold]]; }
    $no = invoice_post($conn, $inv_id, !empty($shop['track_stock']));
    $row['status'] = 'posted';
    if ($paid) {
        $amount = invoice_open_dkk($conn, $inv_id);
        invoice_register_payment($conn, $inv_id, is_date_locked($conn, $date) ? date('Y-m-d') : $date, $amount, (int)$shop['clearing_acc'], sprintf(lang('@web shop %s, order %s'), $shop['name'], $row['external_id']));
        $row['payment_done'] = 1;
        $row['status'] = 'paid';
    }
    return ['invoice_id' => $inv_id, 'invoice_no' => $no, 'status' => $row['status']];
}

// '' = ordrens momssatser kan bogføres; ellers hvorfor ikke (fakturaen bliver en kladde). EU-OSS: modtagerlandets satser
// og OSS-konti. Ellers hjemlandets satser - en butik der opkræver fx tysk moms, uden at virksomheden er OSS-registreret
// i TinyCash, ville ellers få den udenlandske moms med på den hjemlige momsangivelse.
function shop_vat_check($conn, int $cust_id, array $lines, ?string $date = null): string {
    $oss = oss_ready($conn) ? oss_dest_for_customer($conn, $cust_id, $date) : null;
    if ($oss !== null) {
        try { oss_accounts($conn); } catch (Exception $e) { return "EU-OSS sale to $oss, but the OSS accounts are not set (Company Settings) - left as a draft."; }
        foreach ($lines as $l) if (!oss_rate_valid($oss, (float)$l['vat'])) return "EU-OSS sale to $oss with " . (float)$l['vat'] . " % VAT, which $oss does not have - left as a draft.";
        return '';
    }
    foreach ($lines as $l) {
        if (!tc_home_rate_ok($conn, (float)$l['vat'])) return 'A line has ' . (float)$l['vat'] . ' % VAT, which is not a VAT rate of ' . strtoupper((string)tc_country_pack('iso', 'DK'))
            . '. If the shop charged foreign VAT (EU-OSS), register for EU-OSS under Company Settings and give the customer a country - left as a draft.';
    }
    return '';
}

// Model A, returnering: kreditnota på den oprindelige ordres faktura (linje for linje) - og tilbagebetaling
function shop_make_credit($conn, array $shop, array $lines, string $date, bool $paid, string $ref, array &$row): array {
    $orig = DB::fetch_assoc(DB::query($conn, "SELECT * FROM shop_orders WHERE shop_id = " . (int)$shop['shop_id'] . " AND kind = 'order' AND external_id = '" . DB::escape($conn, $ref) . "'"));
    if (!$orig || empty($orig['inv_id'])) throw new ShopError("The order \"$ref\" is not known as an invoice in TinyCash.", 404);
    $inv_id = (int)$orig['inv_id'];
    $st = DB::fetch_assoc(DB::query($conn, "SELECT inv_status FROM invoices WHERE inv_id = $inv_id"));
    if (!$st || strtolower((string)$st['inv_status']) === 'draft') throw new ShopError("The invoice of order \"$ref\" is still a draft - correct the draft in TinyCash instead.", 409);
    // Hver returneret linje findes på fakturaen: samme produkt, ellers samme tekst
    $inv_lines = [];
    $res = DB::query($conn, "SELECT line_id, prod_id, line_text, quantity FROM invoice_lines WHERE inv_id = $inv_id ORDER BY line_id");
    while ($l = DB::fetch_assoc($res)) $inv_lines[] = $l;
    $qtys = [];
    foreach ($inv_lines as $l) $qtys[(int)$l['line_id']] = 0.0;
    foreach ($lines as $i => $l) {
        if (in_array($l['text'], [lang('@Rounding'), 'Øreafrunding'], true)) continue;      // (også en linje fra før teksten blev oversat)
        $hit = null;
        foreach ($inv_lines as $il) {
            $same = $l['prod_id'] > 0 ? ((int)$il['prod_id'] === $l['prod_id']) : (mb_strtolower(trim($il['line_text'])) === mb_strtolower($l['text']));
            if ($same && $qtys[(int)$il['line_id']] < abs((float)$il['quantity'])) { $hit = $il;  break; }
        }
        if (!$hit) throw new ShopError("lines[$i]: \"{$l['text']}\" is not on the invoice of order \"$ref\".", 422);
        $qtys[(int)$hit['line_id']] = min(abs((float)$hit['quantity']), $qtys[(int)$hit['line_id']] + ($l['type'] === 'discount' ? abs((float)$hit['quantity']) : $l['qty']));
    }
    $inv_dt = (string)(DB::fetch_assoc(DB::query($conn, "SELECT inv_date FROM invoices WHERE inv_id = $inv_id"))['inv_date'] ?? '');
    $cr_date = is_date_locked($conn, $date) ? date('Y-m-d') : $date;
    if ($inv_dt !== '' && $cr_date < $inv_dt) $cr_date = $inv_dt;      // (aldrig før fakturaen - fx når ordren blev bogført i dag pga. en låst periode)
    // En regel der afviser kreditnotaen (fakturaen er allerede krediteret - fx en ANDEN delvis returnering af samme ordre -,
    // afskrevet, eller datoen er låst) er ikke en serverfejl: svaret var 500, og butikken gentog kaldet i timevis
    try {
        $credit_id = invoice_create_credit($conn, $inv_id, $qtys, $cr_date, 'Returnering ' . $row['external_id'] . ' fra webbutik ' . $shop['name'], !empty($shop['track_stock']));
    } catch (ShopError $e) {
        throw $e;
    } catch (Exception $e) {
        throw new ShopError($e->getMessage() . " (order \"$ref\" - a further refund of the same invoice must be booked by hand in TinyCash)", 409);
    }
    $row['inv_id'] = $inv_id;
    $row['credit_inv_id'] = $credit_id;
    $row['status'] = 'credited';
    $credit_gross = invoice_dkk_totals($conn, $credit_id)['incl'];          // negative
    if ($paid && !empty($orig['payment_done'])) {                           // pengene er sendt tilbage til kunden
        invoice_register_payment($conn, $inv_id, is_date_locked($conn, $date) ? date('Y-m-d') : $date, $credit_gross, (int)$shop['clearing_acc'], sprintf(lang('@web shop %s, return %s'), $shop['name'], $row['external_id']));
        $row['payment_done'] = 1;
    }
    return ['invoice_id' => $inv_id, 'credit_note_id' => $credit_id, 'status' => 'credited'];
}

function shop_col_exists($conn, string $table, string $col): bool {
    return db_has_column($conn, $table, $col);
}

// En faktura bogført i hånden (invoice_post_action.php): hører den til en BETALT webordre, registreres betalingen nu
// (kalderens transaktion)
function shop_after_invoice_posted($conn, int $inv_id): void {
    $o = DB::fetch_assoc(DB::query($conn, "SELECT o.*, s.clearing_acc, s.name AS shop_name FROM shop_orders o JOIN shop_connections s ON s.shop_id = o.shop_id
        WHERE o.inv_id = $inv_id AND o.kind = 'order' AND o.paid = 1 AND o.payment_done = 0"));
    if (!$o) { DB::query($conn, "UPDATE shop_orders SET status = 'posted' WHERE inv_id = $inv_id AND kind = 'order' AND status = 'draft'");  return; }
    $date = is_date_locked($conn, (string)$o['order_date']) ? date('Y-m-d') : (string)$o['order_date'];
    invoice_register_payment($conn, $inv_id, $date, invoice_open_dkk($conn, $inv_id), (int)$o['clearing_acc'], sprintf(lang('@web shop %s, order %s'), $o['shop_name'], $o['external_id']));
    DB::query($conn, "UPDATE shop_orders SET payment_done = 1, status = 'paid' WHERE order_id = " . (int)$o['order_id']);
}

// Model B: bogfør hver hele dag før $before_date samlet - én journalpost pr. dag (eget bilagsnummer):
//   DEBET mellemregning = brutto   KREDIT salg = netto varer   KREDIT fragt = netto fragt   KREDIT moms = moms
// Returneringer indgår med modsat fortegn. Returnerer ['days' => [dato => bilagsnr], 'skipped' => [dato => grund]]
function shop_book_days($conn, array $shop, string $before_date): array {
    global $global_settings;
    $sid = (int)$shop['shop_id'];
    $out = ['days' => [], 'skipped' => []];
    $acc_sales = shop_account_exists($conn, (int)$shop['sales_acc']) ? (int)$shop['sales_acc'] : (int)($global_settings['conf_acc_sales'] ?? 1000);
    $acc_ship  = shop_account_exists($conn, (int)$shop['shipping_acc']) ? (int)$shop['shipping_acc'] : $acc_sales;
    $acc_vat   = (int)($global_settings['conf_acc_vat'] ?? 6900);
    $acc_clear = (int)$shop['clearing_acc'];
    if (!shop_account_exists($conn, $acc_clear)) { $out['skipped']['*'] = lang('@The web shop has no valid clearing account.');  return $out; }
    $days = [];
    $res = DB::query($conn, "SELECT DISTINCT order_date FROM shop_orders WHERE shop_id = $sid AND status = 'pending_day' AND order_date < '" . DB::escape($conn, $before_date) . "' ORDER BY order_date");
    if ($res) while ($r = DB::fetch_assoc($res)) $days[] = (string)$r['order_date'];
    foreach ($days as $day) {
        // En dag i en (siden) låst periode bogføres på første åbne dag - som ordremodtagelsen gør (shop_process). Før blev
        // den sprunget over ved hver kørsel: dagens salg og moms blev aldrig bogført, mens udbetalingen kom på mellemregningen
        $book_date = $day;
        if (is_date_locked($conn, $day)) {
            $book_date = date('Y-m-d', strtotime((string)setting('accounting_lock_date', $day) . ' +1 day'));
            if ($book_date > date('Y-m-d') || is_date_locked($conn, $book_date)) { $out['skipped'][$day] = lang('@locked accounting period');  continue; }
        }
        DB::begin_transaction($conn);
        try {
            $sum = DB::fetch_assoc(DB::query($conn, "SELECT COUNT(*) AS n, SUM(CASE WHEN kind = 'refund' THEN 1 ELSE 0 END) AS n_ref,
                    COALESCE(SUM(net_sales), 0) AS ns, COALESCE(SUM(net_shipping), 0) AS nf, COALESCE(SUM(vat), 0) AS v, COALESCE(SUM(gross), 0) AS g
                FROM shop_orders WHERE shop_id = $sid AND status = 'pending_day' AND order_date = '$day'"));
            // (bilagsteksten var dansk i alle lande - den står i hovedbogen, på kontokortet og i SAF-T)
            $text = (int)$sum['n_ref']
                ? sprintf(lang('@Web shop %s: sales %s (%d orders, of which %d returns)'), $shop['name'], $day, (int)$sum['n'], (int)$sum['n_ref'])
                : sprintf(lang('@Web shop %s: sales %s (%d orders)'), $shop['name'], $day, (int)$sum['n']);
            if ($book_date !== $day) $text .= ' - ' . sprintf(lang('@posted %s, the day is in a locked accounting period'), $book_date);
            [$jou_id, $voucher] = journal_insert($conn, $book_date, $text, 'shop_day');
            $g = round((float)$sum['g'], 2);  $ns = round((float)$sum['ns'], 2);  $nf = round((float)$sum['nf'], 2);  $v = round((float)$sum['v'], 2);
            if (abs($g - $ns - $nf - $v) > 0.005) throw new Exception("The day $day does not balance ($g <> $ns + $nf + $v).");
            ledger_post($conn, $jou_id, $acc_clear, $g);
            if (abs($ns) >= 0.005) ledger_post($conn, $jou_id, $acc_sales, -$ns);
            if (abs($nf) >= 0.005) ledger_post($conn, $jou_id, $acc_ship, -$nf);
            if (abs($v)  >= 0.005) ledger_post($conn, $jou_id, $acc_vat, -$v);
            // Kapløb: kun den kørsel, der selv flytter ALLE dagens ordrer til 'booked', må committe - ellers bogføres dagen to gange.
            $upd = DB::query($conn, "UPDATE shop_orders SET status = 'booked', day_jou_id = $jou_id WHERE shop_id = $sid AND status = 'pending_day' AND order_date = '$day'");
            if (!$upd || DB::affected_rows($conn, $upd) !== (int)$sum['n']) throw new Exception("The day $day was posted by another, simultaneous run - nothing was duplicated.");
            log_action($conn, 'SHOP_BOOK_DAY', 'journal', $jou_id, null, ['shop' => $shop['name'], 'date' => $day, 'orders' => (int)$sum['n'], 'gross' => $g, 'voucher_no' => $voucher]);
            DB::commit($conn);
            $out['days'][$day] = $voucher;
        } catch (Throwable $e) {
            DB::rollback($conn);
            $out['skipped'][$day] = $e->getMessage();
        }
    }
    return $out;
}
