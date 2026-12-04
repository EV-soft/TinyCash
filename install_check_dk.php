<?php # /install_check_dk.php v:1.3.1 d:2026-11-30 i:evs
# fjernet ukonditioneret phpInfo()-lækage; selvlåser når accounts har data
ob_start();
session_start();

echo "<style>
    body { font-family: 'Segoe UI', sans-serif; background: #f4f7f6; padding: 40px; color: #333; }
    .container { max-width: 800px; margin: auto; background: white; padding: 30px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
    h1 { border-bottom: 2px solid #eee; padding-bottom: 15px; color: #2c3e50; }
    .check-item { display: flex; align-items: center; padding: 15px; border-bottom: 1px solid #f0f0f0; }
    .status { font-weight: bold; margin-right: 20px; width: 100px; text-transform: uppercase; font-size: 0.8em; }
    .ok { color: #27ae60; }
    .fail { color: #e74c3c; }
    .warn { color: #f39c12; }
    .desc { flex-grow: 1; }
    .btn { display: inline-block; padding: 12px 25px; background: #3498db; color: white; text-decoration: none; border-radius: 6px; margin-top: 20px; font-weight: bold; }
    .hint { font-size: 0.85em; color: #7f8c8d; margin-top: 5px; }
</style>";

echo "<div class='container'>";
echo "<h1>🔍 System-tjek (Dansk version)</h1>";

function getStatus($bool, $warn = false) {
    if ($bool) return "<span class='status ok'>✅ OK</span>";
    return $warn ? "<span class='status warn'>⚠️ OBS</span>" : "<span class='status fail'>❌ FEJL</span>";
}

// 1. PHP Version (krav: 8.1+ - koden bruger 8.1-træk som returtypen "never"; 8.0 bestod her, og så fejlede alle sider)
$php_ok = version_compare(PHP_VERSION, '8.1.0', '>=');
echo "<div class='check-item'>
        " . getStatus($php_ok) . "
        <div class='desc'><strong>PHP Version:</strong> " . PHP_VERSION . "
            <div class='hint'>Kræver min. PHP 8.1.</div>
        </div>
      </div>";

// 2. Database Konfigurationsfil
$db_file = file_exists('inc/db_connect.inc.php');
echo "<div class='check-item'>
        " . getStatus($db_file) . "
        <div class='desc'><strong>Database-fil:</strong> inc/db_connect.inc.php
            <div class='hint'>" . ($db_file ? "Fil fundet." : "Fil mangler! Husk at tilrette og omdøbe db_connect.doc.php.") . "</div>
        </div>
      </div>";

// 3. Aktiv Database-forbindelse
$db_conn = false;
$db_msg = "Kan ikke teste uden konfigurationsfil.";
if ($db_file) {
    include 'inc/db_connect.inc.php';
    if (isset($conn) && $conn) {
        $db_conn = true;
        $db_msg = "Forbindelse til MySQL er etableret.";

        // SELVLÅS (2026-08-19): se install_check.php for begrundelse.
        $res = DB::query($conn, "SELECT COUNT(*) FROM accounts");
        if ($res) {
            $row = DB::fetch_row($res);
            if ((int)($row[0] ?? 0) > 0) {
                ob_clean();
                echo "<div style='font-family:sans-serif;max-width:600px;margin:60px auto;text-align:center;padding:30px;background:#fff3cd;border:1px solid #ffeeba;border-radius:8px;color:#856404;'>
                        <h2>⚠️ Installation allerede gennemført</h2>
                        <p>Systemet indeholder allerede data. Denne diagnoseside er slået fra af sikkerhedshensyn.</p>
                        <p><strong>Slet denne fil (" . htmlspecialchars(basename(__FILE__)) . ") fra serveren.</strong></p>
                      </div>";
                ob_end_flush();
                exit;
            }
        }
    } else {
        $db_msg = "Forbindelse mislykkedes. Tjek dine koder i filen.";
    }
}
echo "<div class='check-item'>
        " . getStatus($db_conn) . "
        <div class='desc'><strong>MySQL Forbindelse:</strong>
            <div class='hint'>$db_msg</div>
        </div>
      </div>";

// 4. Skrivbare Mapper (Tjekker for dine README-filer indirekte)
$folders = ['uploads', 'backups', 'json-data', 'temp_restore'];
foreach ($folders as $folder) {
    $writable = is_dir($folder) && is_writable($folder);
    echo "<div class='check-item'>
            " . getStatus($writable) . "
            <div class='desc'><strong>Mappe-rettigheder:</strong> /$folder/
                <div class='hint'>" . ($writable ? "Mappen er fundet og er skrivbar." : "Mappen mangler eller er ikke skrivbar (CHMOD 775).") . "</div>
            </div>
          </div>";
}

// 5. Sikkerhed i inc-mappen
$htaccess = file_exists('inc/.htaccess');
echo "<div class='check-item'>
        " . getStatus($htaccess, true) . "
        <div class='desc'><strong>Sikkerhed (inc/.htaccess):</strong>
            <div class='hint'>" . ($htaccess ? "Beskyttelse er aktiv." : "Inaktiv! Husk at omdøbe inc/..htaccess til inc/.htaccess.") . "</div>
        </div>
      </div>";

if ($db_conn && $php_ok) {
    echo "<div style='text-align:center; margin-top:30px;'>
            <p style='color:#27ae60; font-weight:bold;'>Systemet er klar til brug!</p>
            <a href='index.php' class='btn'>Gå til Login →</a>
            <p style='font-size:0.8em; margin-top:10px; color:#e74c3c;'>Husk at slette install_check_dk.php efter brug!</p>
          </div>";
} else {
    echo "<div style='text-align:center; margin-top:30px;'>
            <p style='color:#e74c3c;'>Løs de røde punkter ovenfor for at fortsætte.</p>
            <a href='install_check_dk.php' class='btn' style='background:#95a5a6;'>Genindlæs tjekliste</a>
          </div>";
}

echo "</div>";
// FJERNET 2026-08-19: et ukonditioneret phpInfo()-kald stod her og kørte ved
// hvert eneste kald af siden - denne side er bevidst uden login (skal kunne
// køres FØR admin-kontoen findes), så det betød et fuldt PHP-konfigurations-
// dump (moduler, versioner, $_SERVER, deaktiverede funktioner, servermiljø)
// var permanent tilgængeligt uden login, hvis filen blev glemt efter
// installation.

ob_end_flush();
?>
