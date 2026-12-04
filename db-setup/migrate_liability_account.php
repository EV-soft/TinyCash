<?php # /db-setup/migrate_liability_account.php v:1.3.1 d:2026-11-20 i:evs
# RETTET 2026-08-15: filen var en copy/paste-fejl af migrate_equity_account.php
# - oprettede SAMME konto-ID (3000) med SAMME navn ("Egenkapital / Overført
# resultat"), kun acc_type differerede. Da de to migrationer tjekker på
# acc_id, ville kun den der blev kørt FØRST reelt oprette noget - man kunne
# aldrig ende med både en rigtig egenkapital- OG gældskonto. Bruger nu et
# separat konto-ID og et navn der faktisk er gæld, ikke egenkapital.
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// RETTET: oprettede den faste konto, selvom rollen allerede var dækket af en anden konto (en kontoplan fra
// setup_chart.php eller et skift til standardkontoplanen) - en ekstra, ikke-standard konto i kontoplanen
$acc_id = 4000;
$check = DB::query($conn, "SELECT COUNT(*) FROM accounts WHERE acc_id = $acc_id");
$covered = tc_role_account($conn, 'conf_acc_creditor', $acc_id);

if ($covered > 0 && $covered !== $acc_id) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Creditors are already posted to account %s (Company Settings) - no changes made.'), $covered) . "\n");
} elseif ($check) {
    $row = DB::fetch_row($check);
    if ((int)$row[0] > 0) {
        echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Account %s already exists - no changes made.'), $acc_id) . "\n");
        echo (lang("@Check manually in the Chart of Accounts that its acc_type is 'liability' if it was created with another type.") . "\n");
    } else {
        $ok = DB::insert($conn, 'accounts', [
            'acc_id'   => $acc_id,
            'acc_name' => lang('@Trade payables and other debt'),
            'acc_type' => 'liability',
            'vat_code' => null,
            'vat_rate' => 0
        ]);
        if ($ok) {
            echo ('[OK] ' . sprintf(lang("@Account %s 'Trade payables and other liabilities' (type: liability) created."), $acc_id) . "\n");
        } else {
            echo ('[' . lang('@ERROR') . '] ' . lang('@Could not create the account:') . ' ') . DB::error($conn) . "\n";
        }
    }
} else {
    echo ('[' . lang('@ERROR') . '] ' . lang('@Could not check the accounts table:') . ' ') . DB::error($conn) . "\n";
}

echo ("\n" . lang('@This is a simple, combined liability account (matching the simplified layout for reporting class B in the Danish Financial Statements Act). You can create more/more specific liability accounts manually in the Chart of Accounts if needed. You can delete the db-setup/ folder when you have finished the setup.') . "\n");
