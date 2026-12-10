<?php
/**
 * Modul Komentáře – administrace.
 *
 *  - MarMal → Komentáře: režim (všude / vybrané typy obsahu), počty, smazání spamu a koše.
 *    Nastavení přes options.php (register_setting: nonce + manage_options hlídá WordPress),
 *    mazání přes admin-post: manage_options + moderate_comments + nonce + zaškrtnuté potvrzení.
 *  - Režim „všude“: zmizí menu Komentáře, Nastavení → Diskuze, widget na nástěnce a počty komentářů;
 *    jejich stránky přesměrují na nástěnku.
 */

namespace MarmalElements\Komentare;

if (!defined('ABSPATH')) {
    exit;
}

const STRANKA = 'marmal-komentare';
const DAVKA   = 200;  // komentářů na jeden dotaz při mazání
const LIMIT_S = 20;   // max. sekund mazání v jednom požadavku (zbytek dalším kliknutím)

add_action('admin_init', function () {
    register_setting('marmal_komentare', OPTION, array(
        'type'              => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\sanitizovat',
        'show_in_rest'      => false,
    ));
});

/** Z formuláře nastavení. Typy jen ze seznamu typů, které komentáře podporují. */
function sanitizovat($vstup): array
{
    $vstup = is_array($vstup) ? $vstup : array();
    $typy  = isset($vstup['typy']) && is_array($vstup['typy']) ? array_map('sanitize_key', $vstup['typy']) : array();
    return array(
        'rezim' => (isset($vstup['rezim']) && $vstup['rezim'] === 'typy') ? 'typy' : 'vse',
        'typy'  => array_values(array_intersect($typy, array_keys(typy_s_podporou()))),
    );
}

add_action('admin_menu', function () {
    add_submenu_page('marmal', __('Komentáře', 'marmal-breakdance-plus'), __('Komentáře', 'marmal-breakdance-plus'), 'manage_options', STRANKA, __NAMESPACE__ . '\stranka');
}, 20);

function url_stranky(array $arg = array()): string
{
    return add_query_arg(array_merge(array('page' => STRANKA), $arg), admin_url('admin.php'));
}

// ================================================================= úklid administrace (režim „všude“)

if (vse()) {
    add_action('admin_menu', function () {
        remove_menu_page('edit-comments.php');
        remove_submenu_page('options-general.php', 'options-discussion.php');
    }, 9999);

    // Přímé adresy stránek komentářů a diskuze → nástěnka.
    foreach (array('edit-comments.php', 'comment.php', 'options-discussion.php') as $soubor) {
        add_action('load-' . $soubor, function () {
            wp_safe_redirect(admin_url());
            exit;
        });
    }

    add_action('wp_dashboard_setup', function () {
        remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
    });

    // Počty komentářů v boxech „Přehled“ a „Aktivita“ na nástěnce a zkratky v profilu.
    add_action('admin_head', function () {
        $obr = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$obr || !in_array($obr->base, array('dashboard', 'profile', 'user-edit'), true)) {
            return;
        }
        echo '<style>#dashboard_right_now .comment-count,#dashboard_right_now .comment-mod-count,#latest-comments,#welcome-panel .welcome-comments,.user-comment-shortcuts-wrap{display:none!important}</style>';
    });
}

// ================================================================= smazání spamu a koše

add_action('admin_post_marmal_komentare_smazat', function () {
    if (!current_user_can('manage_options') || !current_user_can('moderate_comments')) {
        wp_die(esc_html__('Nemáš oprávnění.', 'marmal-breakdance-plus'), 403);
    }
    check_admin_referer('marmal_komentare_smazat');
    if (empty($_POST['potvrzeni'])) {
        wp_safe_redirect(url_stranky(array('zprava' => 'potvrdit')));
        exit;
    }

    global $wpdb;
    $typy    = "'" . implode("','", array_map('esc_sql', TYPY_DISKUZE)) . "'";
    $start   = time();
    $smazano = 0;
    $zbyva   = false;
    do {
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash') AND comment_type IN ({$typy}) ORDER BY comment_ID LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- typy z pevné konstanty
            DAVKA
        )); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        foreach ((array) $ids as $id) {
            if (wp_delete_comment((int) $id, true)) { // trvale; odpovědi se přepojí na rodiče, meta se smažou
                $smazano++;
            }
        }
        if (count((array) $ids) === DAVKA && time() - $start >= LIMIT_S) {
            $zbyva = true;
            break;
        }
    } while (count((array) $ids) === DAVKA);

    wp_safe_redirect(url_stranky(array('zprava' => $zbyva ? 'smazano-cast' : 'smazano', 'pocet' => $smazano)));
    exit;
});

// ================================================================= stránka MarMal → Komentáře

function stranka(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $n      = nastaveni();
    $typy   = typy_s_podporou();
    $pocty  = pocty();
    $zprava = sanitize_key(wp_unslash($_GET['zprava'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification
    $pocet  = absint($_GET['pocet'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Komentáře', 'marmal-breakdance-plus'); ?></h1>
        <p><?php esc_html_e('Vypnuté komentáře zmizí z webu i z administrace a web je nepřijme ani přes formulář, REST API nebo XML-RPC. Existující komentáře se nemažou – po vypnutí modulu nebo změně režimu se vrátí.', 'marmal-breakdance-plus'); ?></p>

        <?php if ($zprava === 'smazano') : ?>
            <div class="notice notice-success is-dismissible"><p><?php
                /* translators: %d: počet komentářů */
                echo esc_html(sprintf(__('Hotovo: trvale smazáno %d komentářů ze spamu a koše.', 'marmal-breakdance-plus'), $pocet));
            ?></p></div>
        <?php elseif ($zprava === 'smazano-cast') : ?>
            <div class="notice notice-warning is-dismissible"><p><?php
                /* translators: %d: počet komentářů */
                echo esc_html(sprintf(__('Smazáno %d komentářů, další ještě zbývají – klikni na tlačítko znovu.', 'marmal-breakdance-plus'), $pocet));
            ?></p></div>
        <?php elseif ($zprava === 'potvrdit') : ?>
            <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Nic se nesmazalo – nejdřív zaškrtni, že mazání nejde vrátit.', 'marmal-breakdance-plus'); ?></p></div>
        <?php endif; ?>

        <?php if (!empty($n['zdroj'])) : ?>
            <div class="notice notice-info"><p><?php esc_html_e('Nastavení bylo převzato z pluginu Disable Comments. Zkontroluj ho a ulož – plugin Disable Comments pak můžeš v Pluginech smazat.', 'marmal-breakdance-plus'); ?></p></div>
        <?php endif; ?>

        <?php if (class_exists('WooCommerce') && isset($typy['product']) && vypnuto_pro_typ('product')) : ?>
            <div class="notice notice-warning"><p><?php esc_html_e('Na webu běží WooCommerce: recenze produktů jsou také komentáře, takže jsou teď vypnuté. Jestli je chceš, zvol „Jen u vybraných typů obsahu“ a Produkty nezaškrtávej.', 'marmal-breakdance-plus'); ?></p></div>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('options.php')); ?>">
            <?php settings_fields('marmal_komentare'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Vypnout komentáře', 'marmal-breakdance-plus'); ?></th>
                    <td>
                        <fieldset>
                            <label><input type="radio" name="<?php echo esc_attr(OPTION); ?>[rezim]" value="vse" <?php checked($n['rezim'], 'vse'); ?>> <strong><?php esc_html_e('Na celém webu', 'marmal-breakdance-plus'); ?></strong></label>
                            <p class="description"><?php esc_html_e('Zmizí i menu Komentáře, Nastavení → Diskuze, widgety a počty komentářů v administraci. Vypnou se i avatary (Gravatar) – bez komentářů nejsou potřeba a jejich načítání posílá údaje mimo web.', 'marmal-breakdance-plus'); ?></p>
                            <br>
                            <label><input type="radio" name="<?php echo esc_attr(OPTION); ?>[rezim]" value="typy" <?php checked($n['rezim'], 'typy'); ?>> <strong><?php esc_html_e('Jen u vybraných typů obsahu', 'marmal-breakdance-plus'); ?></strong></label>
                            <div style="margin:8px 0 0 24px">
                                <?php if (!$typy) : ?>
                                    <p class="description"><?php esc_html_e('Žádný typ obsahu na webu komentáře nepodporuje.', 'marmal-breakdance-plus'); ?></p>
                                <?php endif; ?>
                                <?php foreach ($typy as $typ => $nazev) : ?>
                                    <label style="display:block;margin:4px 0">
                                        <input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[typy][]" value="<?php echo esc_attr($typ); ?>" <?php checked(in_array($typ, $n['typy'], true)); ?>>
                                        <?php echo esc_html($nazev); ?> <code><?php echo esc_html($typ); ?></code>
                                    </label>
                                <?php endforeach; ?>
                                <p class="description"><?php esc_html_e('Zaškrtnuté typy komentáře nemají. U ostatních se komentáře zapínají u každé stránky v boxu Diskuze jako dosud.', 'marmal-breakdance-plus'); ?></p>
                            </div>
                        </fieldset>
                    </td>
                </tr>
            </table>
            <?php submit_button(__('Uložit nastavení', 'marmal-breakdance-plus')); ?>
        </form>

        <hr>
        <h2><?php esc_html_e('Komentáře v databázi', 'marmal-breakdance-plus'); ?></h2>
        <table class="widefat striped" style="max-width:520px">
            <tbody>
                <tr><td><?php esc_html_e('Schválené', 'marmal-breakdance-plus'); ?></td><td><strong><?php echo esc_html(number_format_i18n($pocty['schvalene'])); ?></strong></td></tr>
                <tr><td><?php esc_html_e('Čekají na schválení', 'marmal-breakdance-plus'); ?></td><td><strong><?php echo esc_html(number_format_i18n($pocty['cekajici'])); ?></strong></td></tr>
                <tr><td><?php esc_html_e('Spam', 'marmal-breakdance-plus'); ?></td><td><strong><?php echo esc_html(number_format_i18n($pocty['spam'])); ?></strong></td></tr>
                <tr><td><?php esc_html_e('Koš', 'marmal-breakdance-plus'); ?></td><td><strong><?php echo esc_html(number_format_i18n($pocty['kos'])); ?></strong></td></tr>
            </tbody>
        </table>
        <p class="description"><?php esc_html_e('Počítají se jen komentáře, pingbacky a recenze – ne poznámky k objednávkám ani záznamy jiných pluginů.', 'marmal-breakdance-plus'); ?></p>

        <?php if ($pocty['spam'] + $pocty['kos'] > 0) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:16px">
                <?php wp_nonce_field('marmal_komentare_smazat'); ?>
                <input type="hidden" name="action" value="marmal_komentare_smazat">
                <label><input type="checkbox" name="potvrzeni" value="1" required> <?php esc_html_e('Rozumím, že smazání je trvalé a nejde vrátit.', 'marmal-breakdance-plus'); ?></label>
                <p><button type="submit" class="button button-secondary"><?php
                    /* translators: %d: počet komentářů */
                    echo esc_html(sprintf(__('Trvale smazat spam a koš (%d)', 'marmal-breakdance-plus'), $pocty['spam'] + $pocty['kos']));
                ?></button></p>
                <p class="description"><?php esc_html_e('Schválené komentáře ani komentáře čekající na schválení se nemažou.', 'marmal-breakdance-plus'); ?></p>
            </form>
        <?php else : ?>
            <p><?php esc_html_e('Spam ani koš nejsou potřeba čistit.', 'marmal-breakdance-plus'); ?></p>
        <?php endif; ?>
    </div>
    <?php
}
