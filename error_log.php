<?php # /error_log.php v:1.3.1 d:2026-11-24 i:evs
# v1.2.0: manglede ethvert niveau-tjek - enhver logget-ind bruger kunne se
# hele den interne fejllog (filstier, stack traces), i modsætning til
# about.php's tilsvarende "seneste fejl"-visning, som allerede korrekt er
# admin-only. Tilføjet samme tjek. Gennemgang af tilbageværende sider.
ob_start();
require_once 'inc/php2htm.lib.php';
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';

if (!isset($_SESSION['user_level']) || (int)$_SESSION['user_level'] < 3) {
    deny_access_gracefully(3);
}

htm_Header('@System Logs');
showMenu();

// Loggen ligger i inc/data/; den gamle sti er fallback for ældre installationer.
$log_file = file_exists('inc/data/system_errors.log') ? 'inc/data/system_errors.log' : 'inc/system_errors.log';

// Kun halen (seneste ~500 KB) læses - en fejllog kan blive stor.
$max_read = 500 * 1024;
$log_size = file_exists($log_file) ? filesize($log_file) : 0;

if (file_exists($log_file)) {
    htm_Card_('@System Error Log', 1200);
    if ($log_size > $max_read) {
        htm_Banner('<i class="fa fa-info-circle"></i> ' . sprintf(lang('@This log file is %s - showing only the most recent part below. Check the file directly on the server for the full history.'), fmt_dk($log_size / 1048576) . ' MB'), 'info');
    }
    $fh = @fopen($log_file, 'r');
    $tail = '';
    if ($fh) {
        if ($log_size > $max_read) fseek($fh, -$max_read, SEEK_END);
        $tail = stream_get_contents($fh);
        fclose($fh);
    }
    echo "<pre style='background:#f4f4f4; color:#222; padding:15px; border-radius:5px; overflow:auto; max-height:500px;'>";
    echo htmlspecialchars($tail);
    echo "</pre>";
    htm_Card_end();
} else {
    echo "<p>" . lang('@No logs found') . "</p>";
}

htm_Footer();
?>