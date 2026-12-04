<?php # /inc/field_visibility.inc.php v:1.3.2 d:2026-11-24 i:evs
/* ==========================================================================
   HØJREKLIK-SKJUL FOR ENKELTE FORMULARFELTER (bruger-anmodet)

   Samme princip og tabel-facon som den allerede eksisterende menu_visibility
   (inc/menu.inc.php/menu_hide_action.php) - en administrator kan højreklikke
   et markeret felt og skjule det for L1/L2, uafhængigt pr. niveau, uden
   nogensinde at kunne skjule det for sig selv (level_3 røres aldrig).
   Mangler en række for et givent felt, er det synligt for alle tre niveauer
   som standard.

   Bruges parvis:
     $fv_overrides = get_field_visibility_overrides($conn);   // ét opslag pr. side
     render_hideable_field($fv_overrides, 'customer_edit.credit_limit', $is_admin, $uLev, function() {
         htm_Field(...);
     });

   $item_key-konventionen er "<side>.<feltnavn>" (fx "customer_edit.credit_limit")
   - samme fil kan derfor sagtens have flere skjulbare felter uden kollision
   med andre siders felter af samme navn.
   ========================================================================== */

function get_field_visibility_overrides($conn): array {
    $overrides = [];
    if (!$conn) return $overrides;
    $res = @DB::query($conn, "SELECT item_key, level_1, level_2, level_3 FROM field_visibility");
    if ($res) {
        while ($row = DB::fetch_assoc($res)) {
            $overrides[$row['item_key']] = [
                1 => (int)$row['level_1'] === 1,
                2 => (int)$row['level_2'] === 1,
                3 => (int)$row['level_3'] === 1,
            ];
        }
    }
    return $overrides;
}

function field_visibility_defaults(): array {
    return [1 => true, 2 => true, 3 => true];
}

// Kan den indloggede bruger se feltet (samme regel som render_hideable_field)? Et skjult felt må ikke slettes,
// når en L1/L2-bruger gemmer.
function field_visible_to_user($conn, string $item_key): bool {
    static $overrides = null;
    if ($overrides === null) $overrides = get_field_visibility_overrides($conn);
    $vis = $overrides[$item_key] ?? field_visibility_defaults();
    return !empty($vis[(int)($_SESSION['user_level'] ?? 1)]);
}

/**
 * Renderer et enkelt skjulbart felt via $render_field (en closure der selv kalder htm_Field()/echoer feltets HTML).
 * Er feltet skjult for brugerens niveau, udelades det HELT fra outputtet (ikke kun CSS-skjult, som stadig ville
 * sende værdien med). Admin får data-attributter til højreklik-menuen.
 * $has_own_box: true = feltet har sin egen fieldset, som omfarves stiplet blå (".tc-hideable-field fieldset");
 * false = en ny stiplet ramme tilføjes udenom ("tc-no-existing-box").
 */
function render_hideable_field($overrides, string $item_key, bool $is_admin, int $user_level, callable $render_field, bool $has_own_box = false): void {
    $vis = $overrides[$item_key] ?? field_visibility_defaults();

    // Skjul-reglen gælder ens for alle niveauer - niveau 3 kan aldrig sættes skjult i menuen, så admin skifter til L3.
    if (empty($vis[$user_level])) {
        return; // skjult for dette niveau - udelades helt, ikke kun CSS-skjult
    }

    if ($is_admin) {
        // Den stiplede blå kant markerer tillægsfeltet; data-hint forklarer ved hover.
        $cls = 'tc-hideable-field' . ($has_own_box ? '' : ' tc-no-existing-box');
        echo '<div class="' . $cls . '" data-fieldkey="' . htmlspecialchars($item_key, ENT_QUOTES) . '"'
            . ' data-hidden-l1="' . (empty($vis[1]) ? '1' : '0') . '"'
            . ' data-hidden-l2="' . (empty($vis[2]) ? '1' : '0') . '"'
            . ' data-hint="' . htmlspecialchars(lang('@This is an extra field - right-click to hide it for specific user levels'), ENT_QUOTES) . '">';
    }
    $render_field();
    if ($is_admin) {
        echo '</div>';
    }
}
?>
