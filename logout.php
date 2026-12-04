<?php # /logout.php v:1.3.1 d:2026-11-24 i:evs
# Rettet: manglende session_name() gjorde at logout ikke rensede den rigtige session

// tc_session_end() bruger det rigtige sessionsnavn - ellers ville brugeren ikke blive logget ud.
require_once 'inc/session.inc.php';
tc_session_end();
header("Location: login.php");
exit;
?>
