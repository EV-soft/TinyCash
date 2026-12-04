<?php # /mitid_callback.php v:1.3.2 d:2026-11-22 i:evs
// Tilbageadressen for login med MitID - registreres præcis sådan hos MitID-brokeren (https://.../mitid_callback.php).
// Fuldføres af login.php (?mitid=cb), som vælger regnskab og opretter sessionen som ved et almindeligt login. Uden et
// igangværende MitID-login sendes man blot til login-siden - login-logikken må ikke køre i en almindelig session.
require_once __DIR__ . '/inc/session.inc.php';
tc_session_start();
if (empty($_SESSION['oidc'])) {
    header('Location: ' . tc_base_path() . 'login.php');
    exit;
}
$_GET['mitid'] = 'cb';
require __DIR__ . '/login.php';
