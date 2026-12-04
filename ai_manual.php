<?php # /ai_manual.php v:1.3.2 d:2026-11-28 i:evs
# AI-manualen (json-data/ai_manual.md) - en brugervendt beskrivelse af TinyCash til en AI-assistent. Bevidst uden
# login (ren funktionsbeskrivelse, ingen regnskabsdata). ?raw=1 = rå markdown, ?view=text = uformateret, ellers
# formateret visning (tc_md_html() - kun det manualen bruger).
$manual_path = __DIR__ . '/json-data/ai_manual.md';
if (!file_exists($manual_path)) $manual_path = __DIR__ . '/docs/ai_manual.md';      // (ældre installation)

if (!file_exists($manual_path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "AI-manualen findes ikke (json-data/ai_manual.md mangler).";
    exit;
}

$content = file_get_contents($manual_path);

if (isset($_GET['raw'])) {
    header('Content-Type: text/markdown; charset=utf-8');
    echo $content;
    exit;
}

// Lille markdown-visning til manualen: al tekst escapes først, så kun de kendte markeringer bliver til HTML
function tc_md_inline(string $t): string {
    $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $t = preg_replace('/`([^`]+)`/', '<code>$1</code>', $t);
    $t = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $t);
    $t = preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $t);
    return preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', fn($m) => preg_match('~^(https?://|/|#|[a-z0-9_.-]+\.php)~i', html_entity_decode($m[2]))
        ? '<a href="' . $m[2] . '">' . $m[1] . '</a>' : $m[0], $t);
}
function tc_md_html(string $md, array &$toc = []): string {
    $lines = explode("\n", str_replace("\r\n", "\n", $md));
    $out = '';  $para = [];  $stack = [];  $item = null;  $quote = [];
    $flush_para = function () use (&$para, &$out) { if ($para) { $out .= '<p>' . tc_md_inline(implode(' ', $para)) . "</p>\n";  $para = []; } };
    $flush_item = function () use (&$item, &$out) { if ($item !== null) { $out .= tc_md_inline($item);  $item = null; } };
    $close_lists = function (int $to = 0) use (&$stack, &$out, $flush_item) {
        $flush_item();
        while (count($stack) > $to) { $out .= '</li></' . array_pop($stack)[1] . ">\n"; }
    };
    $flush_quote = function () use (&$quote, &$out) {
        if (!$quote) return;
        $out .= '<blockquote>' . tc_md_html(implode("\n", $quote)) . "</blockquote>\n";  $quote = [];
    };
    foreach ($lines as $ln) {
        if (preg_match('/^>\s?(.*)$/', $ln, $m)) { $flush_para();  $close_lists();  $quote[] = $m[1];  continue; }
        $flush_quote();
        if (trim($ln) === '') { $flush_para();  if ($item !== null) { $flush_item(); }  continue; }
        if (preg_match('/^(#{1,6})\s+(.*)$/', $ln, $m)) {
            $flush_para();  $close_lists();
            $lvl = strlen($m[1]);  $id = trim(preg_replace('/[^a-z0-9æøå]+/u', '-', mb_strtolower($m[2])), '-');
            if ($lvl === 2) $toc[] = [$id, $m[2]];
            $out .= "<h$lvl id=\"" . htmlspecialchars($id) . "\">" . tc_md_inline($m[2]) . "</h$lvl>\n";
            continue;
        }
        if (preg_match('/^-{3,}\s*$/', $ln)) { $flush_para();  $close_lists();  $out .= "<hr>\n";  continue; }
        if (preg_match('/^(\s*)([-*]|\d+\.)\s+(.*)$/', $ln, $m)) {
            $flush_para();
            $depth = intdiv(strlen($m[1]), 2) + 1;  $tag = ctype_digit(rtrim($m[2], '.')) ? 'ol' : 'ul';
            if ($depth > count($stack)) { $flush_item();  while (count($stack) < $depth) { $out .= "<$tag><li>";  $stack[] = [$depth, $tag]; } }
            else { $close_lists($depth);  $out .= "</li>\n<li>"; }
            $item = $m[3];
            continue;
        }
        if ($stack && preg_match('/^\s+\S/', $ln) && $item !== null) { $item .= ' ' . trim($ln);  continue; }
        if ($stack) $close_lists();
        $para[] = trim($ln);
    }
    $flush_para();  $flush_quote();  $close_lists();
    return $out;
}

$view_text = (($_GET['view'] ?? '') === 'text');
$toc = [];
$html = $view_text ? '' : tc_md_html($content, $toc);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<title>TinyCash — AI-manual</title>
<meta name="robots" content="index, follow">
<style>
    body { font-family: -apple-system, "Segoe UI", Arial, sans-serif; background:#f4f7f6; color:#2c3e50; margin:0; padding:0 20px 60px; }
    .wrap { max-width: 820px; margin: 0 auto; }
    .banner { background:#2c3e50; color:#fff; padding:25px 20px; margin: 0 -20px 25px; }
    .banner h1 { margin:0 0 8px 0; font-size:1.6em; }
    .banner p { margin:0; color:#bdc3c7; font-size:0.95em; }
    .toolbar { display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; }
    .toolbar a { background:#3498db; color:#fff; text-decoration:none; padding:8px 16px; border-radius:4px; font-size:0.9em; font-weight:600; }
    .toolbar a.secondary { background:#95a5a6; }
    .manual-html { background:#fff; border:1px solid #dee2e6; border-radius:8px; padding:10px 34px 30px; box-shadow:0 2px 8px rgba(0,0,0,0.05); line-height:1.6; font-size:15.5px; }
    .manual-html h1 { font-size:1.7em; border-bottom:2px solid #3498db; padding-bottom:6px; }
    .manual-html h2 { font-size:1.3em; margin-top:1.8em; border-bottom:1px solid #e3e8ec; padding-bottom:4px; }
    .manual-html h3 { font-size:1.1em; margin-top:1.4em; }
    .manual-html blockquote { margin:1em 0; padding:4px 16px; background:#f1f6fb; border-left:4px solid #3498db; color:#34495e; }
    .manual-html li { margin:3px 0; }
    .manual-html code { background:#f1f3f5; padding:1px 5px; border-radius:3px; font-size:0.92em; }
    /* Indholdsfortegnelsen: en ramme med label som programmets felter - følger med ved siderul (bred skærm: fast i venstre
       side, ellers en smal bjælke øverst); afsnittet man læser, fremhæves */
    fieldset.toc { border:1px solid #c8d1d8; border-radius:8px; background:#fff; padding:4px 14px 10px; margin:0 0 18px; font-size:0.92em; min-width:0; }
    fieldset.toc legend { font-size:0.85rem; color:#6c7a86; padding:0 6px; }
    .toc a { color:#2c3e50; text-decoration:none; display:block; padding:2px 0; }
    .toc a:hover, .toc a.active { color:#3498db; }
    .toc a.active { font-weight:600; }
    @media (min-width:1400px) {
        /* (--toc-top: under den mørke header, til den er rullet væk - sættes af scriptet nederst) */
        fieldset.toc { position:fixed; top:var(--toc-top, 150px); left:calc(50% - 410px - 285px); width:260px; max-height:calc(100vh - var(--toc-top, 150px) - 20px); overflow-y:auto; box-sizing:border-box; margin:0; }
    }
    @media (max-width:1399px) {
        fieldset.toc { position:sticky; top:0; z-index:5; box-shadow:0 2px 6px rgba(0,0,0,0.08); }
        .toc-links { display:flex; gap:2px 16px; overflow-x:auto; white-space:nowrap; scrollbar-width:thin; }
        .toc a { display:inline-block; }
        .manual-html h1, .manual-html h2, .manual-html h3 { scroll-margin-top:80px; }
    }
    @media (max-width:640px) { .manual-html { padding:6px 16px 20px; } }
    pre.manual { white-space: pre-wrap; word-wrap: break-word; background:#fff; border:1px solid #dee2e6; border-radius:8px; padding:30px; font-family: ui-monospace, "Cascadia Code", Consolas, monospace; font-size:14.5px; line-height:1.6; box-shadow:0 2px 8px rgba(0,0,0,0.05); }
</style>
</head>
<body>
<div class="banner"><div class="wrap">
    <h1>🤖 TinyCash — AI-manual</h1>
    <p>En maskinlæsbar funktionsoversigt til AI-assistenter og supportværktøjer. Kræver ikke login.</p>
</div></div>
<div class="wrap">
    <div class="toolbar">
        <?php if ($view_text): ?>
        <a href="ai_manual.php">📘 Formateret</a>
        <?php else: ?>
        <a href="?view=text">🔤 Ren tekst</a>
        <?php endif; ?>
        <a href="?raw=1">📄 Rå Markdown (til AI/maskinel hentning)</a>
        <a href="index.php" class="secondary">← Til TinyCash</a>
    </div>
    <?php if ($view_text): ?>
    <pre class="manual"><?php echo htmlspecialchars($content); ?></pre>
    <?php else: ?>
    <?php if ($toc): ?><fieldset class="toc"><legend>📑 Dokumentafsnit</legend><nav class="toc-links"><?php foreach ($toc as [$id, $t]) echo '<a href="#' . htmlspecialchars($id) . '">' . tc_md_inline($t) . '</a>'; ?></nav></fieldset><?php endif; ?>
    <div class="manual-html"><?php echo $html; ?></div>
    <?php endif; ?>
</div>
<?php if (!$view_text && $toc): ?>
<script>
// Fremhæv afsnittet man læser, og hold dets link synligt i bjælken
(function () {
    var links = {}, heads = document.querySelectorAll('.manual-html h2');
    document.querySelectorAll('.toc a').forEach(function (a) { links[decodeURIComponent(a.getAttribute('href').slice(1))] = a; });
    if (!('IntersectionObserver' in window) || !heads.length) return;
    var cur = null;
    var obs = new IntersectionObserver(function (es) {
        es.forEach(function (e) {
            if (!e.isIntersecting) return;
            var a = links[e.target.id];
            if (!a || a === cur) return;
            if (cur) cur.classList.remove('active');
            cur = a;  a.classList.add('active');
            var box = a.parentElement;      // (rul kun linkets egen bjælke/liste - ikke siden)
            if (box.scrollWidth > box.clientWidth) box.scrollLeft = a.offsetLeft - box.clientWidth / 3;
            var fs = box.parentElement;
            if (fs.scrollHeight > fs.clientHeight) fs.scrollTop = a.offsetTop - fs.clientHeight / 3;
        });
    }, { rootMargin: '-20% 0px -70% 0px' });
    heads.forEach(function (h) { obs.observe(h); });
})();
// Feltet i venstre side starter under den mørke header og følger med op til toppen, når headeren er rullet væk
(function () {
    var banner = document.querySelector('.banner'), root = document.documentElement;
    if (!banner) return;
    function place() { root.style.setProperty('--toc-top', Math.max(20, banner.getBoundingClientRect().bottom + 20) + 'px'); }
    window.addEventListener('scroll', place, { passive: true });
    window.addEventListener('resize', place);
    place();
})();
</script>
<?php endif; ?>
</body>
</html>
