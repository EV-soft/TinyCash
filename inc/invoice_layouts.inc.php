<?php # /inc/invoice_layouts.inc.php v:1.3.3 d:2026-11-28 i:evs
# Flere navngivne fakturalayouts: blokkenes placering gemmes pr. layout i invoice_layout_blocks.
#
# Hvilket layout en faktura bruger (il_for_invoice):
#   1. fakturaens eget valg (invoices.inv_layout_id) - sat på invoice_edit.php og stemplet ved bogføring, så en
#      bogført faktura beholder sit udseende, selv om kundens eller standardens layout senere skiftes,
#   2. ellers kundens layout (customers.cust_layout_id),
#   3. ellers standardlayoutet (invoice_layouts.is_default = 1).
# PDF'en laves i browseren ud fra fakturasiden, så den følger automatisk med. Ikke migreret (il_ready() = false):
# ét fælles layout i layout_settings. Skemaet laves af il_ensure_schema() - fra både migrationen og
# create_all_tables_for(), så de to veje ikke kan glide fra hinanden.

// De design-blokke der kan placeres (samme id'er som invoice_view.php's blokke)
const IL_BLOCK_IDS = [
    'block-stamp', 'block-logo', 'block-sender', 'block-recipient',
    'block-cust-ref', 'block-delivery', 'block-inv-no', 'block-inv-date', 'block-inv-due', 'block-lines',
    'block-totals', 'block-notes', 'block-foot-pay', 'block-foot-contact', 'block-foot-online', 'block-foot-legal',
    'block-foot-message',
];
const IL_NAME_MAX = 60;
// Blokke der kan skjules pr. layout (Design Mode: øje-ikonet) - pligtoplysningerne på en faktura (afsender med
// CVR, modtager, fakturanummer, dato, linjer og totaler) kan IKKE skjules
const IL_OPTIONAL_BLOCKS = [
    'block-logo', 'block-stamp', 'block-cust-ref', 'block-delivery', 'block-inv-due', 'block-notes',
    'block-foot-pay', 'block-foot-contact', 'block-foot-online', 'block-foot-legal', 'block-foot-message',
];
// Er blokken skjult i layoutet? ($blocks: il_blocks()) - kun valgfrie blokke kan være det
function il_block_hidden(array $blocks, string $element_id): bool {
    return in_array($element_id, IL_OPTIONAL_BLOCKS, true) && isset($blocks[$element_id]) && (string)($blocks[$element_id]['is_visible'] ?? '1') === '0';
}

function il_table_exists($conn, string $table, ?bool $is_sqlite = null): bool {
    return db_has_table($conn, $table);
}

function il_column_exists($conn, string $table, string $column, ?bool $is_sqlite = null): bool {
    return db_has_column($conn, $table, $column);
}

// Er migrationen kørt (begge tabeller + begge kolonner)? Husket pr. forespørgsel.
function il_ready($conn): bool {
    static $ready = null;
    if ($ready === null) {
        $ready = il_table_exists($conn, 'invoice_layouts') && il_table_exists($conn, 'invoice_layout_blocks')
              && il_column_exists($conn, 'customers', 'cust_layout_id') && il_column_exists($conn, 'invoices', 'inv_layout_id');
    }
    return $ready;
}

// Opretter tabeller og kolonner (idempotent) og flytter det hidtidige ene
// layout (layout_settings) over som layoutet "Standard". Returnerer linjer til
// kalderens udskrift.
function il_ensure_schema($conn, bool $is_sqlite): array {
    $out = [];
    if (!il_table_exists($conn, 'invoice_layouts', $is_sqlite)) {
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE invoice_layouts (
                   layout_id INTEGER PRIMARY KEY AUTOINCREMENT,
                   name TEXT NOT NULL,
                   is_default INTEGER DEFAULT 0,
                   created_at TEXT,
                   doc_type TEXT DEFAULT 'invoice'
               )"
            : "CREATE TABLE invoice_layouts (
                   layout_id INT AUTO_INCREMENT PRIMARY KEY,
                   name VARCHAR(100) NOT NULL,
                   is_default TINYINT DEFAULT 0,
                   created_at DATETIME,
                   doc_type VARCHAR(10) NOT NULL DEFAULT 'invoice'
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'invoice_layouts')) : ('[' . lang('@ERROR') . '] invoice_layouts: ') . DB::error($conn);
    } else {
        $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'invoice_layouts'));
    }
    if (!il_table_exists($conn, 'invoice_layout_blocks', $is_sqlite)) {
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE invoice_layout_blocks (
                   layout_id INTEGER NOT NULL,
                   element_id TEXT NOT NULL,
                   pos_x REAL,
                   pos_y REAL,
                   width_mm REAL,
                   is_visible INTEGER DEFAULT 1,
                   PRIMARY KEY (layout_id, element_id)
               )"
            : "CREATE TABLE invoice_layout_blocks (
                   layout_id INT NOT NULL,
                   element_id VARCHAR(100) NOT NULL,
                   pos_x FLOAT,
                   pos_y FLOAT,
                   width_mm FLOAT,
                   is_visible TINYINT DEFAULT 1,
                   PRIMARY KEY (layout_id, element_id)
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? ('[OK] ' . sprintf(lang("@The table '%s' was created."), 'invoice_layout_blocks')) : ('[' . lang('@ERROR') . '] invoice_layout_blocks: ') . DB::error($conn);
    } else {
        $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'invoice_layout_blocks'));
    }
    // Tilbud/ordrebekræftelser har deres egne layouts (doc_type 'quote') - eksisterende layouts er fakturalayouts
    if (il_table_exists($conn, 'invoice_layouts', $is_sqlite)) {
        if (il_column_exists($conn, 'invoice_layouts', 'doc_type', $is_sqlite)) {
            $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), 'doc_type', 'invoice_layouts'));
        } else {
            $ok = DB::query($conn, "ALTER TABLE invoice_layouts ADD COLUMN doc_type " . ($is_sqlite ? "TEXT DEFAULT 'invoice'" : "VARCHAR(10) NOT NULL DEFAULT 'invoice'"));
            if ($ok) DB::query($conn, "UPDATE invoice_layouts SET doc_type = 'invoice' WHERE doc_type IS NULL OR doc_type = ''");
            $out[] = $ok ? ('[OK] ' . lang("@The column 'doc_type' was added to invoice_layouts - quotes can now have their own layouts.")) : ('[' . lang('@ERROR') . '] invoice_layouts.doc_type: ') . DB::error($conn);
        }
    }
    // Grafik i et layout (linjer, rammer, flader) - se il_shapes()
    if (!il_table_exists($conn, 'invoice_layout_shapes', $is_sqlite)) {
        $ok = DB::query($conn, $is_sqlite
            ? "CREATE TABLE invoice_layout_shapes (
                   shape_id INTEGER PRIMARY KEY AUTOINCREMENT,
                   layout_id INTEGER NOT NULL,
                   shape_type TEXT NOT NULL,
                   pos_x REAL, pos_y REAL, width_mm REAL, height_mm REAL,
                   stroke_color TEXT, fill_color TEXT, stroke_mm REAL, radius_mm REAL DEFAULT 0
               )"
            : "CREATE TABLE invoice_layout_shapes (
                   shape_id INT AUTO_INCREMENT PRIMARY KEY,
                   layout_id INT NOT NULL,
                   shape_type VARCHAR(10) NOT NULL,
                   pos_x FLOAT, pos_y FLOAT, width_mm FLOAT, height_mm FLOAT,
                   stroke_color VARCHAR(11), fill_color VARCHAR(11), stroke_mm FLOAT, radius_mm FLOAT DEFAULT 0,
                   INDEX (layout_id)
               ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $out[] = $ok ? ('[OK] ' . lang("@The table 'invoice_layout_shapes' was created - layouts can now have lines, frames and areas.")) : ('[' . lang('@ERROR') . '] invoice_layout_shapes: ') . DB::error($conn);
    } else {
        $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The table '%s' already exists."), 'invoice_layout_shapes'));
    }
    foreach ([['customers', 'cust_layout_id'], ['invoices', 'inv_layout_id']] as [$table, $col]) {
        if (!il_table_exists($conn, $table, $is_sqlite)) continue;
        if (il_column_exists($conn, $table, $col, $is_sqlite)) {
            $out[] = ('[' . lang('@SKIPPED') . '] ' . sprintf(lang("@The column '%s' already exists on %s."), $col, $table));
        } else {
            $ok = DB::query($conn, "ALTER TABLE $table ADD COLUMN $col " . ($is_sqlite ? 'INTEGER' : 'INT NULL'));
            $out[] = $ok ? ('[OK] ' . sprintf(lang("@The column '%s' was added to %s."), $col, $table)) : ('[' . lang('@ERROR') . '] ' . sprintf('%s.%s:', $table, $col) . ' ') . DB::error($conn);
        }
    }
    // Det hidtidige ene layout bliver "Standard" (kun når der endnu ingen layouts er)
    $cnt = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM invoice_layouts WHERE 1=1" . il_doc_sql($conn, 'invoice')));
    if ($cnt && (int)$cnt[0] === 0) {
        $id = il_create_default($conn);
        $moved = 0;
        if ($id > 0 && il_table_exists($conn, 'layout_settings', $is_sqlite)) {
            $res = DB::query($conn, "SELECT element_id, pos_x, pos_y, width_mm, is_visible FROM layout_settings");
            if ($res) while ($r = DB::fetch_assoc($res)) {
                if (!in_array($r['element_id'], IL_BLOCK_IDS, true)) continue;
                if (DB::insert($conn, 'invoice_layout_blocks', ['layout_id' => $id, 'element_id' => $r['element_id'],
                        'pos_x' => (float)$r['pos_x'], 'pos_y' => (float)$r['pos_y'], 'width_mm' => (float)$r['width_mm'],
                        'is_visible' => (int)($r['is_visible'] ?? 1)])) $moved++;
            }
        }
        $out[] = $id > 0 ? ('[OK] ' . sprintf(lang("@The layout 'Standard' was created as default - %s block position(s) moved over from layout_settings."), $moved))
                         : ('[' . lang('@ERROR') . '] ' . lang("@Could not create the layout 'Standard':") . ' ') . DB::error($conn);
        // Allerede bogførte fakturaer får "Standard" stemplet - det layout de blev sendt med - så de ikke skifter udseende.
        if ($id > 0 && il_table_exists($conn, 'invoices', $is_sqlite)) {
            DB::query($conn, "UPDATE invoices SET inv_layout_id = $id WHERE inv_layout_id IS NULL AND LOWER(COALESCE(inv_status, 'draft')) <> 'draft'");
            $n = DB::fetch_row(DB::query($conn, "SELECT COUNT(*) FROM invoices WHERE inv_layout_id = $id"));
            $out[] = '[OK] ' . sprintf(lang("@%s posted invoice(s) keep the layout 'Standard'."), (int)($n[0] ?? 0));
        }
    } else {
        $out[] = ('[' . lang('@SKIPPED') . '] ' . lang('@Layouts already exist - nothing moved.'));
    }
    return $out;
}

// LAYOUTTYPER: fakturaer (og kreditnotaer) og tilbud/ordrebekræftelser har hver deres sæt layouts (doc_type), så
// et tilbud kan designes uden at flytte fakturaens blokke. Uden kolonnen (ikke migreret) findes kun fakturalayouts.
const IL_DOC_TYPES = ['invoice', 'quote', 'reminder', 'statement', 'delivery'];
function il_doc_ready($conn): bool {
    return il_ready($conn) && db_has_column($conn, 'invoice_layouts', 'doc_type');
}
// SQL-betingelse for en layouttype (' AND ...'); uden doc_type-kolonnen er alle layouts fakturalayouts
function il_doc_sql($conn, string $doc, string $alias = ''): string {
    if (!in_array($doc, IL_DOC_TYPES, true)) $doc = 'invoice';
    if (!db_has_column($conn, 'invoice_layouts', 'doc_type')) return $doc === 'invoice' ? '' : ' AND 1 = 0';
    return " AND COALESCE({$alias}doc_type, 'invoice') = '$doc'";
}
// Layouttypen for et layout ('invoice' hvis ukendt)
function il_layout_doc($conn, int $id): string {
    if ($id <= 0 || !db_has_column($conn, 'invoice_layouts', 'doc_type')) return 'invoice';
    $r = DB::fetch_row(DB::query($conn, "SELECT doc_type FROM invoice_layouts WHERE layout_id = $id"));
    return in_array((string)($r[0] ?? ''), IL_DOC_TYPES, true) ? (string)$r[0] : 'invoice';
}

function il_create_default($conn, string $doc = 'invoice'): int {
    $row = ['name' => 'Standard', 'is_default' => 1, 'created_at' => date('Y-m-d H:i:s')];
    if ($doc !== 'invoice') {
        if (!il_doc_ready($conn)) return 0;
        $row['doc_type'] = $doc;
    }
    if (!DB::insert($conn, 'invoice_layouts', $row)) return 0;
    $id = (int)DB::insert_id($conn);
    // Tilbuddets første layout starter som en kopi af fakturaens standardlayout - samme udseende fra dag ét
    if ($doc !== 'invoice' && $id > 0) {
        foreach (il_blocks($conn, il_default_id($conn, 'invoice')) as $b) {
            DB::insert($conn, 'invoice_layout_blocks', ['layout_id' => $id, 'element_id' => $b['element_id'], 'pos_x' => (float)$b['pos_x'],
                'pos_y' => (float)$b['pos_y'], 'width_mm' => (float)$b['width_mm'], 'is_visible' => (int)($b['is_visible'] ?? 1)]);
        }
        il_copy_shapes($conn, il_default_id($conn, 'invoice'), $id);
    }
    return $id;
}

// GRAFIK: simple elementer i et layout - vandret/lodret linje, ramme (med valgfrit fyld), flade. Mål i mm fra papirets
// kant som blokkene; farver som #rrggbb ('' = ingen). Ligger bag teksten.
const IL_SHAPE_TYPES = ['hline', 'vline', 'rect', 'fill'];
function il_shapes_ready($conn): bool {
    return il_table_exists($conn, 'invoice_layout_shapes');
}
function il_shapes($conn, int $layout_id): array {
    if ($layout_id <= 0 || !il_shapes_ready($conn)) return [];
    $out = [];
    $res = DB::query($conn, "SELECT * FROM invoice_layout_shapes WHERE layout_id = $layout_id ORDER BY shape_id");
    while ($res && ($r = DB::fetch_assoc($res))) $out[] = $r;
    return $out;
}
// Grafikken fra ét layout kopieres til et andet (nyt layout = kopi af det viste). Returnerer false ved en fejl.
function il_copy_shapes($conn, int $from, int $to): bool {
    $ok = true;
    foreach (il_shapes($conn, $from) as $sh) {
        unset($sh['shape_id']);
        $sh['layout_id'] = $to;
        $ok = $ok && DB::insert($conn, 'invoice_layout_shapes', $sh);
    }
    return $ok;
}
// Et grafikelement fra en formular/JSON - kun gyldige værdier (typen, mål inden for papiret, farver som #rrggbb)
function il_shape_clean(array $in, ?string $type = null): array {
    $num = fn($k, $min, $max, $def) => is_numeric($in[$k] ?? null) ? max($min, min($max, round((float)$in[$k], 2))) : $def;
    $col = fn($k, $def) => (isset($in[$k]) && preg_match('/^#[0-9a-f]{6}$/i', (string)$in[$k])) ? strtolower((string)$in[$k]) : ((isset($in[$k]) && $in[$k] === '') ? '' : $def);
    $type = $type ?? (in_array($in['shape_type'] ?? '', IL_SHAPE_TYPES, true) ? $in['shape_type'] : 'rect');
    return ['shape_type' => $type,
            'pos_x' => $num('x', 0, 210, 15), 'pos_y' => $num('y', 0, 297, 120),
            'width_mm' => $num('w', 0.2, 210, 60), 'height_mm' => $num('h', 0.2, 297, 20),
            'stroke_color' => $col('stroke', '#333333'), 'fill_color' => $col('fill', ''),
            'stroke_mm' => $num('stroke_mm', 0, 10, 0.5), 'radius_mm' => $num('radius_mm', 0, 50, 0)];
}

// Alle layouts af en type: [layout_id => ['layout_id', 'name', 'is_default']] - standarden først, så efter navn
function il_list($conn, string $doc = 'invoice'): array {
    $list = [];
    $res = DB::query($conn, "SELECT layout_id, name, is_default FROM invoice_layouts WHERE 1=1" . il_doc_sql($conn, $doc) . " ORDER BY is_default DESC, name ASC");
    if ($res) while ($r = DB::fetch_assoc($res)) $list[(int)$r['layout_id']] = $r;
    return $list;
}

// Standardlayoutets id for en type - mangler der et (fx et nyt regnskab, eller det første tilbud), laves "Standard"
function il_default_id($conn, string $doc = 'invoice'): int {
    $w = il_doc_sql($conn, $doc);
    $r = DB::fetch_assoc(DB::query($conn, "SELECT layout_id FROM invoice_layouts WHERE is_default = 1$w ORDER BY layout_id LIMIT 1"));
    if ($r) return (int)$r['layout_id'];
    $r = DB::fetch_assoc(DB::query($conn, "SELECT layout_id FROM invoice_layouts WHERE 1=1$w ORDER BY layout_id LIMIT 1"));
    if ($r) { DB::query($conn, "UPDATE invoice_layouts SET is_default = 1 WHERE layout_id = " . (int)$r['layout_id']);  return (int)$r['layout_id']; }
    return il_create_default($conn, $doc);
}

// $id hvis layoutet findes og er af typen $doc (null = enhver type) - ellers 0
function il_valid_id($conn, $id, ?string $doc = 'invoice'): int {
    $id = (int)$id;
    if ($id <= 0) return 0;
    $r = DB::fetch_assoc(DB::query($conn, "SELECT layout_id FROM invoice_layouts WHERE layout_id = $id" . ($doc !== null ? il_doc_sql($conn, $doc) : '')));
    return $r ? $id : 0;
}

// Layoutet en faktura bruger: dens eget valg, ellers kundens, ellers standarden ($inv: en invoices-række)
function il_for_invoice($conn, array $inv): int {
    if ($id = il_valid_id($conn, $inv['inv_layout_id'] ?? 0)) return $id;
    $cust_id = (int)($inv['cust_id'] ?? 0);
    if ($cust_id > 0) {
        $c = DB::fetch_assoc(DB::query($conn, "SELECT cust_layout_id FROM customers WHERE cust_id = $cust_id"));
        if ($c && ($id = il_valid_id($conn, $c['cust_layout_id'] ?? 0))) return $id;
    }
    return il_default_id($conn);
}

// Blokplaceringerne i et layout: [element_id => ['pos_x', 'pos_y', 'width_mm', 'is_visible']] - en blok
// uden række står på sin standardplads (invoice_view.php's getStyle())
function il_blocks($conn, int $layout_id): array {
    $blocks = [];
    $res = DB::query($conn, "SELECT element_id, pos_x, pos_y, width_mm, is_visible FROM invoice_layout_blocks WHERE layout_id = $layout_id");
    if ($res) while ($r = DB::fetch_assoc($res)) $blocks[$r['element_id']] = $r;
    return $blocks;
}

// Et navn til et layout: trimmet, højst IL_NAME_MAX tegn - '' hvis tomt
function il_clean_name($name): string {
    $name = trim(preg_replace('/\s+/u', ' ', (string)$name));
    return mb_substr($name, 0, IL_NAME_MAX);
}

// Er navnet taget af et andet layout af samme type (store/små bogstaver ens)?
function il_name_taken($conn, string $name, int $except_id = 0, string $doc = 'invoice'): bool {
    foreach (il_list($conn, $doc) as $id => $l) {
        if ($id !== $except_id && mb_strtolower($l['name']) === mb_strtolower($name)) return true;
    }
    return false;
}
