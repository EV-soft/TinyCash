<?php # /user_create.php v:1.3.2 d:2026-11-30 i:evs
# KRITISK: samme user_level-fund som user_edit.php - se [[user-role-level-sync-fix]]
# v1.2.0: INSERT satte kun user_role, aldrig user_level - enhver ny bruger
# blev født på niveau 1 (kolonnens standard) uanset valgt rolle. Rettet med
# role_to_level() (inc/db_connect.inc.php).
# v1.1.0: KRITISK - denne side havde INTET adgangstjek overhovedet. Enhver
# logget-ind bruger, uanset niveau, kunne oprette en helt ny bruger med
# user_role=admin direkte via formularen. Tilføjet samme admin-rolletjek som
# user_list.php allerede havde. Fundet ved en adgangskontrol-gennemgang.
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

// Sikkerhed: kun admins må oprette brugere (samme tjek som user_list.php) - undtagen når der ingen admin findes:
// så må enhver indlogget bruger oprette den første ("Opret første admin" i menuen).
$admin_check = DB::query($conn, "SELECT user_id FROM users WHERE user_role = 'admin' LIMIT 1");
$no_admin_yet = !($admin_check && DB::num_rows($admin_check) > 0);
if (!$no_admin_yet && (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin')) {
    deny_access_gracefully();
}

$msg = ""; $err = "";

// --- 1. HÅNDTER OPRETTELSE (POST) ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['create_user'])) {
    // Brugernavnet trimmes (som login), og dublet-tjekket er uafhængigt af store/små bogstaver (som låsningen).
    $username = DB::escape($conn, trim((string)($_POST['username'] ?? '')));
    $role     = DB::escape($conn, (string)($_POST['user_role'] ?? ''));
    $pw1      = (string)($_POST['password'] ?? '');
    $pw2      = (string)($_POST['confirm_password'] ?? '');

    if (empty($username) || empty($pw1)) {
        $err = lang('@All fields are required');
    } elseif (!in_array((string)($_POST['user_role'] ?? ''), ['admin', 'accountant', 'user'], true)) {
        $err = lang('@Invalid role');      // (en ukendt rolle blev gemt som tekst med niveau 1)
    } elseif ($pw1 !== $pw2) {
        $err = lang('@Passwords do not match');
    } elseif (strlen($pw1) < 8) {
        // Mindst 8 tegn - ingen kompleksitetsregler (NIST fraråder dem).
        $err = lang('@Password must be at least 8 characters long');
    } else {
        $check = DB::query($conn, "SELECT user_id FROM users WHERE LOWER(username) = LOWER('$username')");
        if (DB::num_rows($check) > 0) {
            $err = lang('@Username already exists');
        } else {
            $hash  = password_hash($pw1, PASSWORD_DEFAULT);
            // user_level sættes ud fra rollen (role_to_level).
            $level = role_to_level($_POST['user_role']);
            $sql = "INSERT INTO users (username, password_hash, user_role, user_level)
                    VALUES ('$username', '$hash', '$role', $level)";
            
            if (DB::query($conn, $sql)) {
                // Oprettelse af en bruger (og dermed nye rettigheder) skal stå i revisionssporet - som ændring/sletning
                require_once 'inc/audit.inc.php';
                log_action($conn, 'CREATE_USER', 'users', (int)DB::insert_id($conn), null,
                    ['username' => trim((string)$_POST['username']), 'user_role' => (string)$_POST['user_role'], 'user_level' => $level]);
                // Bootstrap: den aktuelle session er ikke admin - send til login, så den nye konto kan bruges.
                $is_admin_session = isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
                if ($is_admin_session) redirect('user_list.php', '@User created.');      // (msg=user_created blev aldrig vist)
                redirect("login.php?msg=admin_created");
            } else {
                $err = lang('@Error:') . ' ' . htmlspecialchars((string)DB::error($conn));
            }
        }
    }
}

htm_Header('@Create New User');
showMenu();

// --- 2. BRUG DIN EKSISTERENDE ALERT FUNKTION ---
if (!empty($err)) {
    // Vi kalder din centrale alert funktion fra biblioteket
    htm_Alert($err); 
}

htm_Card_('@New User Account', '400');
?>

<form method="post">
    <?php
    csrf_field();
    htm_Field('', lang('@Username'), 'username', '', 'text');
    // 'sele' (ikke 'select') er htm_Field's type for en valgliste.
    $role_options = ['user' => lang('@User'), 'accountant' => lang('@Accountant'), 'admin' => lang('@Administrator')];
    htm_Field('', lang('@Role'), 'user_role', 'user', 'sele', $role_options);
    echo "<hr style='margin:25px 0; border:0; border-top:1px dashed #ccc;'>";
    htm_Field('', lang('@Password'), 'password', '', 'password');
    htm_Field('', lang('@Confirm Password'), 'confirm_password', '', 'password');
    ?>

    <div style="margin-top:30px; display:flex; gap:10px;">
        <button type="submit" name="create_user" style="flex:2; padding:12px; font-weight:bold; cursor:pointer; border:none; border-radius:4px; background:#2ecc71; color:white;">
            👤 <?php echo lang('@Create User'); ?>
        </button>
        <a href="user_list.php" data-hint="<?php echo lang('@Return to the user list without creating the user'); ?>" style="flex:1; background:#95a5a6; color:white; text-decoration:none; padding:12px; border-radius:4px; text-align:center; font-weight:bold; line-height:1.2;">
            <?php echo lang('@Cancel'); ?>
        </a>
    </div>
</form>

<?php 
htm_Card_end();
htm_Footer(); 
ob_end_flush();
?>
