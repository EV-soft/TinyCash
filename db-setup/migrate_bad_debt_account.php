<?php # /db-setup/migrate_bad_debt_account.php v:1.3.3 d:2026-11-28 i:evs
chdir(dirname(__DIR__));
require_once __DIR__ . '/../inc/auth.inc.php';
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    deny_access_gracefully();
}
require_once __DIR__ . '/../inc/db_connect.inc.php';
header('Content-Type: text/plain; charset=utf-8');

// NY FUNKTION: Afskrivning af tab på debitorer (bruger-anmodet, "kan
// bogholderen ønske sig mere"). Der fandtes ingen formel måde at afskrive en
// uerholdelig faktura som et reelt tab - kun "marker betalt" (bankafstemning,
// forudsætter en reel indbetaling) eller kreditnota (invoice_credit.php, som
// reelt FORTRYDER selve salget/omsætningen). Et tab på en debitor er
// bogføringsmæssigt noget helt tredje: salget/leverancen var reel og
// omsætningen skal blive stående, men beløbet opgives som uerholdeligt.
// Samme "én ny særlig posteringskonto"-mønster som migrate_currency_
// gainloss.php (konto 7200) - ingen ny tabel nødvendig, se
// invoice_writeoff.php for selve handlingen.
echo (sprintf(lang('@Engine: %s'), $db_type) . "\n\n");

// RETTET: oprettede den faste konto, selvom rollen allerede var dækket af en anden konto (en kontoplan fra
// setup_chart.php eller et skift til standardkontoplanen) - en ekstra, ikke-standard konto i kontoplanen
$mbd_covered = tc_role_account($conn, 'conf_acc_bad_debt', 7100);
if ($mbd_covered > 0 && $mbd_covered !== 7100) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Bad debts are already posted to account %s (Company Settings).'), $mbd_covered) . "\n");
} elseif (tc_account_ok($conn, 7100)) {
    echo ('[' . lang('@SKIPPED') . '] ' . sprintf(lang('@Account %s already exists.'), '7100') . "\n");
} else {
    if (DB::insert($conn, 'accounts', ['acc_id' => 7100, 'acc_name' => lang('@Bad debts'), 'acc_type' => 'expense'])) {
        echo ('[OK] ' . lang("@Account 7100 'Bad debts' (type: expense) created.") . "\n");
    } else {
        echo ('[' . lang('@ERROR') . '] ') . DB::error($conn) . "\n";
    }
}

echo ("\n" . lang("@Done. If needed, set another account under Company Settings -> 'Bad debt account' if 7100 is already used for something else in your chart of accounts. The account is used automatically when an invoice is written off as a bad debt (invoice_view.php -> 'Write off as loss').") . "\n");
?>
