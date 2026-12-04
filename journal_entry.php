<?php # /journal_entry.php v:1.3.5 d:2026-12-02 i:evs
# Diverse postering: fri journalpostering (periodeafgrænsning, rettelser, primo ved opstart midt i et år). Samme
# opskrift som de andre flows; bogført = urørlig, rettes med Annullér i ledger_view.php. Serveren kræver mindst to
# linjer, debet ELLER kredit pr. linje og balance til 0 (1 øres tolerance).
$rLev = 3;
require_once 'inc/auth.inc.php';
require_once 'inc/db_connect.inc.php';
require_once 'inc/menu.inc.php';
require_once 'inc/php2htm.lib.php';
require_once 'inc/audit.inc.php';
require_once __DIR__ . '/inc/accounts.inc.php';     // valglisten + acc_status_ready() til tjekket af slukkede konti

$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_entry'])) {
    $jou_date  = trim($_POST['jou_date'] ?? '');
    $jou_text  = trim($_POST['jou_text'] ?? '');
    $je_proj   = (int)($_POST['proj_id'] ?? 0);      // (projektkode: posteringen på resultatkonti tæller i projektets regnskab)
    if (!tc_project_ok($conn, $je_proj)) $je_proj = 0;
    $raw_lines = $_POST['lines'] ?? [];
    // Felterne lines[][acc_id]/[debit]/[credit] giver tre array-elementer pr. linje - de samles igen: et acc_id starter
    // en ny linje.
    $je_grouped = [];
    foreach ((array)$raw_lines as $je_part) {
        if (!is_array($je_part)) continue;
        if (array_key_exists('acc_id', $je_part) || !$je_grouped) $je_grouped[] = [];
        $je_grouped[count($je_grouped) - 1] += $je_part;
    }
    $raw_lines = $je_grouped;

    if (!tc_is_date($jou_date)) {
        $err = lang('@Please enter a valid date.');
    } elseif ($jou_text === '') {
        $err = lang('@Please enter a description for this entry.');
    } elseif (is_date_locked($conn, $jou_date)) {
        $err = lang('@This date is in a locked accounting period.');
    } elseif ($jou_date > ($je_fy_end = tc_fiscal_year_bounds($conn)[1])) {
        // Som faktura, udgift og periodisering: en tastefejl i året (2062 for 2026) blev bogført i en periode, der ikke er
        // nået. En dato lidt frem i det igangværende år er tilladt (fx månedens løn et par dage før)
        $err = sprintf(lang('@The date is after the end of the current fiscal year (%s) - check the year.'), date(CONF_DATE_FORMAT, strtotime($je_fy_end)));
    } else {
        $clean_lines = [];
        $total = 0.0;
        foreach ($raw_lines as $l) {
            $acc_id = (int)($l['acc_id'] ?? 0);
            // Dansk beløbsformat ("1.500,00", "1.250") læses som tusinder.
            foreach (['debit', 'credit'] as $je_f) if (trim((string)($l[$je_f] ?? '')) !== '' && tc_num($l[$je_f]) === null) { $err = lang('@Please enter a valid amount.');  break 2; }
            $debit  = parse_dk_money($l['debit'] ?? '0');
            $credit = parse_dk_money($l['credit'] ?? '0');

            if ($acc_id <= 0 && $debit == 0.0 && $credit == 0.0) continue; // ubrugt skabelon-række

            if ($debit != 0.0 && $credit != 0.0) {
                $err = lang('@A line cannot have both a debit and a credit amount - use separate lines.');
                break;
            }
            if ($acc_id <= 0) {
                $err = lang('@Please select an account for every line with an amount.');
                break;
            }
            // En slukket konto er kun skjult i valglisten - en formular åbnet før kontoen blev slukket, kunne stadig bogføre på den
            if (acc_status_ready($conn) && (string)(DB::fetch_assoc(DB::query($conn, "SELECT acc_status FROM accounts WHERE acc_id = $acc_id"))['acc_status'] ?? '') === 'off') {
                $err = sprintf(lang('@The account %d is switched off - switch it on in the chart of accounts to post to it.'), $acc_id);
                break;
            }

            $amount = round($debit - $credit, 2);
            if ($amount == 0.0) continue; // konto valgt, men intet beløb - ignoreres stille

            $clean_lines[] = ['acc_id' => $acc_id, 'amount' => $amount];
            $total += $amount;
        }

        if ($err === '' && count($clean_lines) < 2) {
            $err = lang('@A journal entry needs at least two lines (double-entry bookkeeping).');
        } elseif ($err === '' && abs(round($total, 2)) >= 0.005) {      // (med "> 0.01" kunne en difference på præcis 1 øre slippe igennem - et bilag der ikke balancerer)
            $err = sprintf(lang('@The entry does not balance: debit and credit differ by %s. Debit must equal credit.'), fmt_dk(abs($total)));
        }

        if ($err === '') {
            DB::begin_transaction($conn);
            try {
                [$jou_id, $voucher_no] = journal_insert($conn, $jou_date, $jou_text, 'manual', null, $je_proj > 0 ? $je_proj : null);

                foreach ($clean_lines as $cl) {
                    ledger_post($conn, $jou_id, $cl['acc_id'], $cl['amount']);
                }

                log_action($conn, 'CREATE_MANUAL_JOURNAL_ENTRY', 'journal', $jou_id, null,
                    ['jou_date' => $jou_date, 'jou_text' => $jou_text, 'voucher_no' => $voucher_no, 'lines' => $clean_lines]);

                DB::commit($conn);
                redirect('journal_entry.php', sprintf(lang('@Journal entry posted successfully (voucher no. %d).'), (int)$voucher_no)
                    . ' <a href="ledger_view.php">' . lang('@View in General Ledger') . '</a>');
            } catch (Exception $e) {
                DB::rollback($conn);
                $err = lang('@Error saving entry') . ': ' . htmlspecialchars($e->getMessage());
            }
        }
    }
}

// Kontoplan til dropdowns
$acc_options = [];
// NYT: kontoens frie konteringsvejledning (account_edit.php) sendes med til JS'en nedenfor, så den kan vises
// direkte når brugeren vælger kontoen - det mest håndgribelige sted at vise en konteringsvejledning, da dette er
// den eneste frie, manuelle posteringsside i systemet.
$acc_guidance = [];
$je_keep = array_map(fn($l) => (int)(is_array($l) ? ($l['acc_id'] ?? 0) : 0), (array)($raw_lines ?? []));      // (en afvist postering vises igen med sine konti)
$acc_res = DB::query($conn, "SELECT acc_id, acc_name, guidance" . acc_status_col($conn) . " FROM accounts WHERE " . acc_visible_sql($conn, '', $je_keep) . " ORDER BY " . acc_order_sql($conn) . "acc_id ASC");
if ($acc_res) {
    while ($a = DB::fetch_assoc($acc_res)) {
        $acc_options[$a['acc_id']] = $a['acc_id'] . ' - ' . acc_label($a['acc_name'], $a['acc_status'] ?? null);
        if (!empty($a['guidance'])) $acc_guidance[$a['acc_id']] = $a['guidance'];
    }
}

htm_Header('@Manual Journal Entry');
showMenu();

echo "<div style='max-width:900px; margin:0 auto; padding:10px;'>";

flash_render();
if ($err !== '') {
    htm_Alert($err, 'error', 700);
}

htm_Card_('@Manual Journal Entry', 900, '', 'journalEntryForm');

echo '<div style="display:flex; gap:15px; margin-bottom:15px; flex-wrap:wrap;">';
echo '<div style="flex:1; min-width:180px;"><label style="display:block; font-weight:bold; margin-bottom:5px;">' . lang('@Date') . ':</label>'
    . '<input type="date" name="jou_date" value="' . htmlspecialchars($_POST['jou_date'] ?? date('Y-m-d')) . '" required style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></div>';
echo '<div style="flex:2; min-width:280px;"><label style="display:block; font-weight:bold; margin-bottom:5px;">' . lang('@Description') . ':</label>'
    . '<input type="text" name="jou_text" value="' . htmlspecialchars($_POST['jou_text'] ?? '') . '" required maxlength="255" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></div>';
echo '<div style="flex:1; min-width:180px;">';
htm_ProjektCodeField($conn, (int)($_POST['proj_id'] ?? 0) ?: null);      // (kun når projektmodulet er slået til)
echo '</div>';
echo '</div>';

echo '<table id="linesTable" style="width:100%; border-collapse:collapse; margin-bottom:10px;">';
echo '<thead><tr style="border-bottom:2px solid var(--border-color);">';
echo '<th style="text-align:left; padding:6px;">' . lang('@Account') . '</th>';
echo '<th style="text-align:right; padding:6px; width:140px;">' . lang('@Debit') . '</th>';
echo '<th style="text-align:right; padding:6px; width:140px;">' . lang('@Credit') . '</th>';
echo '<th style="width:40px;"></th>';
echo '</tr></thead>';
echo '<tbody id="linesBody">';

$acc_select_html = '';
foreach (['' => lang('@Select account...')] + $acc_options as $val => $labl) {
    $acc_select_html .= '<option value="' . htmlspecialchars((string)$val) . '">' . htmlspecialchars($labl) . '</option>';
}

// En afvist postering (ubalance, låst dato ...) vises igen med sine linjer - før kom fire tomme rækker, og alt skulle tastes om
$je_rows = [];
foreach ((array)($raw_lines ?? []) as $l) {
    if (!is_array($l)) continue;
    $a = (int)($l['acc_id'] ?? 0);  $d = trim((string)($l['debit'] ?? ''));  $c = trim((string)($l['credit'] ?? ''));
    if ($a > 0 || $d !== '' || $c !== '') $je_rows[] = [$a, $d, $c];
}
while (count($je_rows) < 4) $je_rows[] = [0, '', ''];
foreach ($je_rows as [$je_acc, $je_deb, $je_cre]) {
    $je_sel = $je_acc > 0 ? str_replace('<option value="' . $je_acc . '">', '<option value="' . $je_acc . '" selected>', $acc_select_html) : $acc_select_html;
    echo '<tr>';
    echo '<td style="padding:4px;"><select name="lines[][acc_id]" style="width:100%; padding:6px; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);">' . $je_sel . '</select></td>';
    echo '<td style="padding:4px;"><input type="number" step="0.01" name="lines[][debit]" value="' . htmlspecialchars($je_deb) . '" style="width:100%; padding:6px; text-align:right; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></td>';
    echo '<td style="padding:4px;"><input type="number" step="0.01" name="lines[][credit]" value="' . htmlspecialchars($je_cre) . '" style="width:100%; padding:6px; text-align:right; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></td>';
    echo '<td style="padding:4px; text-align:center;"><button type="button" onclick="removeLine(this)" data-hint="' . htmlspecialchars(lang('@Remove line')) . '" style="background:none; border:none; color:var(--color-danger); cursor:pointer; font-size:16px;"><i class="fa fa-times-circle"></i></button></td>';
    echo '</tr>';
}
echo '</tbody></table>';

echo '<div id="acctGuidanceBox" style="display:none; background:var(--bg-panel); border-left:3px solid var(--color-info); padding:8px 12px; margin-bottom:10px; font-size:0.9em;"><i class="fa-solid fa-circle-info" style="color:var(--color-info);"></i> <span id="acctGuidanceText"></span></div>';

echo '<template id="lineTemplate"><tr>';
echo '<td style="padding:4px;"><select name="lines[][acc_id]" style="width:100%; padding:6px; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);">' . $acc_select_html . '</select></td>';
echo '<td style="padding:4px;"><input type="number" step="0.01" name="lines[][debit]" style="width:100%; padding:6px; text-align:right; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></td>';
echo '<td style="padding:4px;"><input type="number" step="0.01" name="lines[][credit]" style="width:100%; padding:6px; text-align:right; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card); color:var(--text-main);"></td>';
echo '<td style="padding:4px; text-align:center;"><button type="button" onclick="removeLine(this)" data-hint="' . htmlspecialchars(lang('@Remove line')) . '" style="background:none; border:none; color:var(--color-danger); cursor:pointer; font-size:16px;"><i class="fa fa-times-circle"></i></button></td>';
echo '</tr></template>';

echo '<div style="margin-bottom:15px;">';
htm_Button('fa-plus', '@Add Line', 'secondary', '', '', 'type="button" onclick="addLine()"');
echo '</div>';

echo '<div id="balanceBox" style="display:flex; gap:25px; padding:12px; background:var(--bg-panel); border-radius:6px; margin-bottom:15px; font-weight:bold;">';
echo '<div>' . lang('@Debit') . ': <span id="balDebit">0,00</span></div>';
echo '<div>' . lang('@Credit') . ': <span id="balCredit">0,00</span></div>';
echo '<div id="balDiffWrap">' . lang('@Difference') . ': <span id="balDiff">0,00</span></div>';
echo '</div>';

echo '<div style="display:flex; justify-content:space-between;">';
htm_Button('fa-save', '@Post Entry', 'primary', '', '', 'name="post_entry" data-hint="' . lang('@Post this journal entry - it will be immutable once saved, same as every other posted entry.') . '"');
htm_Button('fa-arrow-left', '@Back', 'secondary', 'ledger_view.php', '', 'data-hint="' . lang('@Return to the general ledger - the entry is not saved') . '"');
echo '</div>';

htm_Card_end();
echo "</div>";
?>
<script>
function addLine() {
    var tpl = document.getElementById('lineTemplate');
    var clone = tpl.content.cloneNode(true);
    document.getElementById('linesBody').appendChild(clone);
    updateBalance();
}
function removeLine(btn) {
    var tbody = document.getElementById('linesBody');
    if (tbody.rows.length <= 2) return; // mindst 2 linjer skal altid stå tilbage
    btn.closest('tr').remove();
    updateBalance();
}
function parseAmt(v) {
    return tcMoney(v);      // ("1.500,00" blev til 1,5 i balance-kontrollen)
}
function updateBalance() {
    var debit = 0, credit = 0;
    document.querySelectorAll('#linesBody [name="lines[][debit]"]').forEach(function(el) { debit += parseAmt(el.value); });
    document.querySelectorAll('#linesBody [name="lines[][credit]"]').forEach(function(el) { credit += parseAmt(el.value); });
    var diff = Math.round((debit - credit) * 100) / 100;
    var fmt = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
    document.getElementById('balDebit').innerText = debit.toLocaleString(window.tcLocale || 'da-DK', fmt);
    document.getElementById('balCredit').innerText = credit.toLocaleString(window.tcLocale || 'da-DK', fmt);
    document.getElementById('balDiff').innerText = diff.toLocaleString(window.tcLocale || 'da-DK', fmt);
    document.getElementById('balDiffWrap').style.color = (Math.abs(diff) < 0.01) ? 'var(--color-success)' : 'var(--color-danger)';
}
document.getElementById('linesTable').addEventListener('input', updateBalance);
document.addEventListener('DOMContentLoaded', updateBalance);

// NYT (BEK 811/2026-gennemgang, Bilag 3 "bogføringsguide/konterings-
// vejledning", se [[digital-standard-bookkeeping-registration-goal]]): viser
// kontoens frie konteringsvejledning (sat på account_edit.php) direkte, når
// den vælges i en af linjernes konto-dropdowns - event delegation på selve
// tabellen, da rækker klones dynamisk via <template> (addLine()) og derfor
// ikke findes i DOM'et ved sideindlæsning.
var ACCT_GUIDANCE = <?php echo json_encode($acc_guidance, JSON_UNESCAPED_UNICODE); ?>;
document.getElementById('linesTable').addEventListener('change', function(e) {
    if (!e.target.matches('[name="lines[][acc_id]"]')) return;
    var g = ACCT_GUIDANCE[e.target.value];
    var box = document.getElementById('acctGuidanceBox');
    if (g) {
        document.getElementById('acctGuidanceText').textContent = g;
        box.style.display = 'block';
    } else {
        box.style.display = 'none';
    }
});
</script>
<?php
htm_Footer();
