<?php # /expense_list.php v:1.3.6 d:2026-12-02 i:evs
# valuta var hårdkodet til DKK, ignorerede indstillingen "Valuta"
ob_start();
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';

$s   = get_settings($conn);
$cur = $s['currency'] ?? 'DKK';
// expense_edit.php gemmer bilag fladt i uploads/ (som resolve_doc_path/get_tc_doc).
$upload_dir = 'uploads/';

htm_Header('@Expenses');
showMenu();

// NYT (leverandørmodul): findes due_date/paid_date-kolonnerne endnu (kun
// tilfældet efter db-setup/migrate_suppliers.php er kørt)? Samme "stille
// degradering hvis ikke migreret endnu"-mønster som expense_edit.php.
$supplier_module_ready = db_has_column($conn, 'expenses', 'paid_date');

// Vi bruger htm_Shell til den ydre container
htm_Shell_('max-width:1400px; margin:0 auto; padding:10px;');

$top_btn = htm_Button(icon:'fa-plus', labl:'@Add Expense', type:'success', link:'expense_edit.php', attr: 'data-hint="'.lang('@Register a new expense or voucher').'"', echo:false);

htm_Card_('@Expense Overview', 1200, '', 'exp_card', true, $top_btn); // fold: kun relevant på sider med flere cards

// Udgifter pr. konto i det igangværende regnskabsår: kun bogførte, ikke annullerede og ikke indtægter, uden
// fradragsberettiget moms (som resultatopgørelsen). expense_get_lines, så en opdelt udgift tæller på alle sine konti.
[$eba_from, $eba_to] = tc_fiscal_year_bounds($conn);
$exp_by_acc_ids = DB::query($conn, "SELECT exp_id FROM expenses WHERE is_cancelled = 0 AND voucher_no IS NOT NULL AND (exp_type IS NULL OR exp_type != 'income')
    AND exp_date BETWEEN '" . DB::escape($conn, $eba_from) . "' AND '" . DB::escape($conn, $eba_to) . "'");
$exp_by_acc_sums = []; // acc_id => sum
$exp_by_acc_grand = 0.0;
$eba_ids = [];
while ($exp_by_acc_ids && ($eid = DB::fetch_assoc($exp_by_acc_ids))) $eba_ids[] = (int)$eid['exp_id'];
foreach (expense_get_lines_many($conn, $eba_ids) as $eba_lines) {      // (alle årets udgifter i få opslag - før to-tre pr. udgift)
    foreach ($eba_lines as $line) {
        $exp_by_acc_sums[$line['account_id']] = ($exp_by_acc_sums[$line['account_id']] ?? 0) + $line['net'];
        $exp_by_acc_grand += $line['net'];
    }
}
arsort($exp_by_acc_sums);
$exp_by_acc_rows = [];
foreach ($exp_by_acc_sums as $acc_id => $total) {
    if (abs($total) < 0.01) continue;
    $acc_row = DB::fetch_assoc(DB::query($conn, "SELECT acc_name FROM accounts WHERE acc_id = " . (int)$acc_id));
    $pct = $exp_by_acc_grand > 0 ? ($total / $exp_by_acc_grand * 100) : 0;
    $exp_by_acc_rows[] = [
        htmlspecialchars($acc_row['acc_name'] ?? lang('@No account')),
        fmt_dk($total) . ' ' . $cur,
        fmt_dk($pct, 1) . ' %',
    ];
}
if (!empty($exp_by_acc_rows)) {
    echo '<details style="margin-bottom:15px;"><summary style="cursor:pointer; font-weight:bold; color:var(--text-muted); user-select:none; list-style:none; display:flex; align-items:center; gap:6px;">'
        . '<i class="fa-solid fa-chart-pie" style="color:var(--color-primary);"></i> ' . lang('@Expense Breakdown by Account') . ' (' . lang('@excl. VAT') . ', ' . date(CONF_DATE_FORMAT, strtotime($eba_from)) . ' - ' . date(CONF_DATE_FORMAT, strtotime($eba_to)) . ')</summary>';
    echo '<div style="margin-top:8px;">';
    htm_Table(['@Account', '@Amount', '@Share'], $exp_by_acc_rows, 'expByAccTbl', 20, '', true, ['', 'width:150px; text-align:right;', 'width:100px; text-align:right;']);
    echo '</div></details>';
}

$el_span = DB::fetch_row(DB::query($conn, "SELECT MIN(exp_date), MAX(exp_date) FROM expenses"));
[$el_from, $el_to, $el_year, $el_years] = tc_list_year_filter($conn, $el_span[0] ?? null, $el_span[1] ?? null);
echo '<form method="get" style="display:flex; gap:10px; align-items:flex-end; margin-bottom:10px;">';
htm_Field(icon: 'fa-calendar', labl: '@Year', name: 'year', valu: $el_year, type: 'sele', opti: $el_years, extr: 'onchange="this.form.submit()"', wdth: '160px');
echo '</form>';

// Bulk "Betal nu" kun med leverandørmodulet. "&nbsp;" foran checkboksen - ellers erstatter htm_Table en tom
// kolonneoverskrift med "@Actions" (som i reminders.php).
$headers = $supplier_module_ready
    ? ['&nbsp;<input type="checkbox" id="bulkSelectAll" onchange="toggleAllExpensePayments(this.checked)" data-hint="' . htmlspecialchars(lang('@Select all')) . '">',
       '@Date', '@Supplier', '@Description', '@Account', '@Amount', '@Payment', '@File', '@Actions']
    : ['@Date', '@Supplier', '@Description', '@Account', '@Amount', '@File', '@Actions'];
$data = [];

if (!$conn) {
    htm_Alert(lang('@Error:') . ' ' . lang('@Could not connect to the database.'), 'error');
} else {
    // Ét regnskabsår ad gangen (hele listen blev flere MB HTML) - men kladder og ubetalte regninger fra tidligere år
    // står der altid, så intet der venter på handling forsvinder ud af syne
    $sql = "SELECT e.*, a.acc_name
            FROM expenses e
            LEFT JOIN accounts a ON e.account_id = a.acc_id"
         . ($el_from !== null ? " WHERE (e.exp_date BETWEEN '" . DB::escape($conn, $el_from) . "' AND '" . DB::escape($conn, $el_to) . "' OR e.voucher_no IS NULL"
            . ($supplier_module_ready ? " OR (e.due_date IS NOT NULL AND e.paid_date IS NULL AND e.is_cancelled = 0)" : '') . ")" : '') . "
            ORDER BY e.exp_date DESC";
    $res = DB::query($conn, $sql);

    // NYT: en opdelt udgift har mere end én reel konto - "Konto"-kolonnens enkelt-kontonavn ville være misvisende
    // (viser kun expenses.account_id, som forbliver et "primært"/historisk felt, ikke længere nødvendigvis
    // fyldestgørende). Henter ÉN gang, ikke pr. udgift i loopet nedenfor.
    $exp_split_ids = [];
    if (expense_lines_has_table($conn)) {
        $spl_res = DB::query($conn, "SELECT exp_id, COUNT(*) AS n FROM expense_lines GROUP BY exp_id HAVING COUNT(*) > 1");
        if ($spl_res) { while ($sr = DB::fetch_assoc($spl_res)) { $exp_split_ids[(int)$sr['exp_id']] = true; } }
    }

    if (!$res) {
        htm_Alert(lang('@Error:') . ' ' . htmlspecialchars((string)DB::error($conn)), "error");
    } else {
        while ($r = DB::fetch_assoc($res)) {
            $id = (int)$r['exp_id'];
            $date = date(CONF_DATE_FORMAT, strtotime($r['exp_date']));
            $amt = fmt_dk($r['amount']) . " " . $cur;

            // Bilags-indikator med htm_Shell: tre tilstande. "Mangler bilag"/"Undtaget" står som tekst i cellen, så tabellens
            // søgefelt kan filtrere på dem.
            $attachment_cell = '---';
            if (!empty($r['attachment'])) {
                $file_path = $upload_dir . $r['attachment'];
                $attachment_cell = htm_Shell_('display:inline-block; color:#e67e22;', 'span', false);
                $attachment_cell .= '<a href="'.$file_path.'" target="_blank" style="color:inherit;"><i class="fa-solid fa-paperclip" data-hint="'.htmlspecialchars($r['attachment']).'"></i></a>';
                $attachment_cell .= htm_Shell_end(false);
            } elseif (!empty($r['no_attachment_reason'])) {
                $attachment_cell = '<span style="color:var(--text-muted); font-size:0.8em;" data-hint="'.htmlspecialchars($r['no_attachment_reason']).'">'
                    . '<i class="fa-solid fa-circle-info"></i> ' . lang('@Exempt') . '</span>';
            } elseif ($r['exp_type'] === 'expense') {
                // Kun rigtige udgifter kan mangle et bilag i bogføringslovens
                // forstand - en indtægt (exp_type='income') har ikke samme
                // bilagskrav og skal ikke flages som non-compliant her.
                $attachment_cell = '<span style="color:var(--color-danger); font-size:0.8em; font-weight:bold;" data-hint="'.htmlspecialchars(lang('@This entry has no attachment and no documented reason - a bookkeeping-law risk')).'">'
                    . '<i class="fa-solid fa-triangle-exclamation"></i> ' . lang('@Missing Receipt') . '</span>';
            }

            // Bogført afgør selve handlingen (og dermed dens ikon/farve):
            // expense_actions.php soft-annullerer (bevarer alt til revisionssporet,
            // synkroniserer journalens is_cancelled) hvis udgiften har et voucher_no,
            // og hård-sletter kun rene, ubogførte kladder. Knappen viser derfor det
            // den reelt gør - ingen separat "Bogført"-kolonne nødvendig.
            $is_posted = !empty($r['voucher_no']);
            // En ubogført kladde ældre end 30 dage fremhæves (som fakturakladderne i sales_hub.php).
            if (!$is_posted) {
                $exp_age_days = days_between($r['exp_date'], date('Y-m-d'));
                if ($exp_age_days > 30) {
                    $date .= ' <span style="color:var(--color-danger); font-weight:bold; font-size:0.85em;" data-hint="'.htmlspecialchars(sprintf(lang('@This draft was created %d days ago and may have been forgotten'), $exp_age_days)).'">(' . sprintf(lang('@%d days'), $exp_age_days) . ')</span>';
                }
            }
            $delAction = $is_posted
                ? ['icon' => 'fa-rotate-left', 'link' => 'expense_actions.php?action=delete&id='.$id,
                   'hint' => '@Posted — this cancels the expense with a matching journal reversal and keeps everything for the audit trail.',
                   'confirm' => '@This expense is posted. It will be cancelled, not deleted — the entry and its journal are kept for the audit trail. Continue?',
                   'type' => 'warning']
                : ['icon' => 'fa-trash', 'link' => 'expense_actions.php?action=delete&id='.$id,
                   'hint' => '@Not yet posted — this permanently deletes the draft.',
                   'confirm' => '@Are you sure?', 'type' => 'danger'];

            $actionsList = [];
            // En annulleret postering er urørlig - ingen Rediger-knap.
            if (empty($r['is_cancelled'])) {
                $actionsList[] = ['icon' => 'fa-edit', 'link' => 'expense_edit.php?id='.$id, 'hint' => '@Edit', 'type' => 'primary'];
            }
            // NYT: "Dupliker" - forudfylder en NY udgifts-formular (id=0) med denne posts leverandør/beløb/konto -
            // se expense_edit.php's egen kommentar for hvorfor det bevidst IKKE opretter en postering direkte (i
            // modsætning til invoice_duplicate.php).
            $actionsList[] = ['icon' => 'fa-copy', 'link' => 'expense_edit.php?id=0&dup='.$id, 'hint' => '@Duplicate - pre-fill a new entry with this one\'s supplier, amount and account', 'type' => 'secondary'];
            // "Betal nu" direkte i listen for en bogført, ikke betalt og ikke annulleret udgift. $is_payable bruges også af
            // bulk-checkboksen, så de to altid følges ad.
            $is_payable = $supplier_module_ready && $is_posted && empty($r['is_cancelled']) && !empty($r['due_date']) && empty($r['paid_date']);
            if ($is_payable) {
                $actionsList[] = ['icon' => 'fa-money-bill-wave', 'link' => 'expense_actions.php?action=mark_paid&id='.$id,
                    'hint' => '@Register that this expense has now been paid from the bank account', 'type' => 'success',
                    'confirm' => '@Register that this expense has now been paid from the bank account?'];
            }
            if (empty($r['is_cancelled'])) $actionsList[] = $delAction;      // (en annulleret udgift kan ikke annulleres igen - knappen gjorde intet)
            $rowActions = htm_ActionButtons($actionsList, false);

            $row = [];
            if ($supplier_module_ready) {
                $row[] = $is_payable
                    ? '<input type="checkbox" class="bulk-pay-checkbox" value="'.$id.'" onchange="updateExpensePaySelectedCount()">'
                    : '';
            }
            $row[] = $date;
            $row[] = "<strong>" . htmlspecialchars($r['supplier']) . "</strong>";
            $row[] = "<span style='font-size:0.85em; color:var(--text-muted);'>" . htmlspecialchars($r['description'] ?? '') . "</span>";
            $row[] = !empty($exp_split_ids[$id])
                ? '<span data-hint="' . htmlspecialchars(lang('@Split across multiple accounts - see Edit for the breakdown')) . '">' . lang('@Multiple Accounts') . '</span>'
                : htmlspecialchars($r['acc_name'] ?? '---');
            $row[] = "<strong>$amt</strong>";
            if ($supplier_module_ready) {
                // En annulleret udgift beholder sin due_date, men skal ikke betales.
                if (!empty($r['is_cancelled'])) {
                    $row[] = '<span style="color:var(--text-muted);">' . lang('@Cancelled') . '</span>';
                } elseif (!empty($r['paid_date'])) {
                    $row[] = '<span style="color:var(--color-success);"><i class="fa-solid fa-circle-check"></i> ' . lang('@Paid') . '</span>';
                } elseif (!empty($r['due_date'])) {
                    $overdue = ($r['due_date'] < date('Y-m-d'));
                    $row[] = '<span style="color:'.($overdue ? 'var(--color-danger)' : 'var(--color-warning)').';"><i class="fa-solid fa-clock"></i> '
                        . date(CONF_DATE_FORMAT, strtotime($r['due_date'])) . '</span>';
                } else {
                    $row[] = '---'; // fx en indtægt, eller en udgift oprettet før leverandørmodulet fandtes
                }
            }
            $row[] = $attachment_cell;
            $row[] = $rowActions;
            $data[] = $row;
        }
    }
}

if (empty($data) && isset($res) && $res) {
    echo "<p style='padding:40px; text-align:center; color:var(--text-muted);'>" . lang('@No expenses found') . "</p>";
} elseif (!empty($data)) {
    // "Betal valgte" via htm_Table's $html-parameter (som reminders.php) - kun med leverandørmodulet.
    $bulk_html = '';
    if ($supplier_module_ready) {
        $bulk_html = '<button type="button" id="bulkPayBtn" onclick="submitBulkExpensePayment()" disabled '
            . 'style="background:var(--color-success); color:#fff; border:none; padding:6px 14px; '
            . 'border-radius:4px; font-weight:bold; cursor:pointer; font-size:13px; opacity:0.5;">'
            . '<i class="fa-solid fa-money-bill-wave"></i> ' . lang('@Mark Selected as Paid')
            . ' (<span id="bulkPayCount">0</span>)</button>';
    }

    htm_Table($headers, $data, 'expTbl', 100, $bulk_html, true, [], '500px', 'udgiftsliste.csv');

    if ($supplier_module_ready) {
        ?>
        <form id="bulkPayForm" method="post" action="expense_actions.php" style="display:none;"><?php csrf_field(); ?></form>
        <script>
        function updateExpensePaySelectedCount() {
            var n = document.querySelectorAll('.bulk-pay-checkbox:checked').length;
            document.getElementById('bulkPayCount').innerText = n;
            var btn = document.getElementById('bulkPayBtn');
            btn.disabled = (n === 0);
            btn.style.opacity = (n === 0) ? '0.5' : '1';
        }
        function toggleAllExpensePayments(checked) {
            tcCheckAll('.bulk-pay-checkbox', checked);      // (kun de rækker søgningen viser)
            updateExpensePaySelectedCount();
        }
        function submitBulkExpensePayment() {
            var checked = document.querySelectorAll('.bulk-pay-checkbox:checked');
            if (checked.length === 0) return;
            var confirmMsg = <?php echo json_encode(lang('@Register that %d selected expense(s) have now been paid from the bank account?')); ?>.replace('%d', checked.length);
            if (!confirm(confirmMsg)) return;
            var form = document.getElementById('bulkPayForm');
            checked.forEach(function(cb) {
                var inp = document.createElement('input');
                inp.type = 'hidden'; inp.name = 'ids[]'; inp.value = cb.value;
                form.appendChild(inp);
            });
            form.submit();
        }
        </script>
        <?php
    }
}

htm_Card_end();
htm_Shell_end(); // Lukker den ydre container

htm_Footer();
ob_end_flush();
?>
