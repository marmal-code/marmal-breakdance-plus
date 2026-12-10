<?php
/**
 * Modul Komentáře – blokování na webu i na serveru.
 *
 * Nestačí schovat formulář: spam chodí přímo na wp-comments-post.php, REST API (/wp/v2/comments),
 * XML-RPC (pingbacky) a wp-trackback.php. Všechny tyto cesty se ptají comments_open() / pings_open(),
 * které tu vrací false; REST a XML-RPC mají navíc vlastní pojistky.
 */

namespace MarmalElements\Komentare;

if (!defined('ABSPATH')) {
    exit;
}

// ================================================================= typy obsahu

/*
 * Pozdě na init: CPT jsou zaregistrované. Nejdřív si zapamatovat, které typy komentáře podporují
 * (pro nastavení), pak jim podporu odebrat – zmizí box Diskuze, sloupec komentářů a pole v REST.
 */
add_action('init', function () {
    $typy = typy_s_podporou(zjistit_typy());
    foreach (array_keys($typy) as $typ) {
        if (vypnuto_pro_typ($typ)) {
            remove_post_type_support($typ, 'comments');
            remove_post_type_support($typ, 'trackbacks');
        }
    }
}, 999);

// Nové příspěvky vypnutých typů vznikají se zavřenými komentáři i pingbacky.
add_filter('get_default_comment_status', function ($stav, $typ) {
    return vypnuto_pro_typ((string) $typ) ? 'closed' : $stav;
}, 20, 2);

// ================================================================= otevřeno / zavřeno, výpis

add_filter('comments_open', __NAMESPACE__ . '\zavrit', 20, 2);
add_filter('pings_open', __NAMESPACE__ . '\zavrit', 20, 2);

function zavrit($otevreno, $prispevek)
{
    return vypnuto_pro($prispevek) ? false : $otevreno;
}

add_filter('comments_array', function ($komentare, $prispevek) {
    return vypnuto_pro($prispevek) ? array() : $komentare;
}, 20, 2);

add_filter('get_comments_number', function ($pocet, $prispevek) {
    return vypnuto_pro($prispevek) ? 0 : $pocet;
}, 20, 2);

// Šablona komentářů (téma i element, který volá comments_template()) → prázdná.
add_filter('comments_template', function ($sablona) {
    return vypnuto_pro() ? dirname(__DIR__) . '/prazdna-sablona.php' : $sablona;
}, 20);

// WooCommerce: záložka Recenze u produktu.
add_filter('woocommerce_product_tabs', function ($zalozky) {
    if (is_array($zalozky) && vypnuto_pro_typ('product')) {
        unset($zalozky['reviews']);
    }
    return $zalozky;
}, 98);

// ================================================================= stránka na webu

add_action('template_redirect', function () {
    // Kanál komentářů: celý web (jen v režimu „všude“) nebo jednoho vypnutého příspěvku → 404.
    if (is_comment_feed() && (vse() || (is_singular() && vypnuto_pro(get_queried_object_id())))) {
        wp_die(esc_html__('Komentáře jsou na tomto webu vypnuté.', 'marmal-breakdance-plus'), '', array('response' => 404));
    }
    if (is_singular() && vypnuto_pro(get_queried_object_id())) {
        remove_action('wp_head', 'feed_links_extra', 3); // odkaz na kanál komentářů příspěvku
        add_action('wp_enqueue_scripts', function () {
            wp_dequeue_script('comment-reply');
        }, 100);
    }
}, 9); // před redirect_canonical

if (vse()) {
    // Odkaz na kanál komentářů v hlavičce webu.
    add_filter('feed_links_show_comments_feed', '__return_false');

    // Hlavička X-Pingback.
    add_filter('wp_headers', function ($hlavicky) {
        unset($hlavicky['X-Pingback']);
        return $hlavicky;
    });

    // Pingbacky se u nových příspěvků neposílají ani nepřijímají.
    add_filter('pre_option_default_pingback_flag', '__return_zero');

    // Avatary (Gravatar) – bez komentářů nejsou potřeba a každé zobrazení posílá otisk e-mailu
    // na servery Gravataru (GDPR). get_avatar() s 'force_display' je zobrazí dál.
    add_filter('pre_option_show_avatars', function () {
        return '0';
    });

    // Widget Poslední komentáře.
    add_action('widgets_init', function () {
        unregister_widget('WP_Widget_Recent_Comments');
    });
    add_filter('show_recent_comments_widget_style', '__return_false');

    // Horní lišta (web i administrace).
    add_action('admin_bar_menu', function ($lista) {
        $lista->remove_node('comments');
    }, 999);
}

// ================================================================= XML-RPC

add_filter('xmlrpc_methods', function ($metody) {
    if (vse()) {
        foreach (array('pingback.ping', 'pingback.extensions.getPingbacks', 'wp.newComment', 'wp.editComment', 'wp.deleteComment') as $m) {
            unset($metody[$m]);
        }
    }
    return $metody; // v režimu „typy“ wp.newComment i pingback.ping odmítne comments_open() / pings_open()
});

// ================================================================= odeslání formuláře (wp-comments-post.php)

// Pojistka k comments_open(): sem se požadavek dostane, jen kdyby někdo komentáře znovu otevřel filtrem.
add_action('pre_comment_on_post', function ($prispevek) {
    if (vypnuto_pro((int) $prispevek)) {
        wp_die(esc_html__('Komentáře jsou na tomto webu vypnuté.', 'marmal-breakdance-plus'), '', array('response' => 403));
    }
}, 1);

// ================================================================= REST API

/** Smí uživatel komentáře číst v administraci (moderátor)? */
function moderator(): bool
{
    return current_user_can('moderate_comments');
}

/** Poznámky bloků (WordPress 6.9+, typ „note“) jsou interní pro editory – modul je nechává být. */
function je_poznamka(\WP_REST_Request $pozadavek, ?\WP_Comment $komentar = null): bool
{
    if ($komentar instanceof \WP_Comment) {
        return $komentar->comment_type === 'note';
    }
    $typ = $pozadavek->get_param('type');
    return (is_string($typ) && $typ === 'note') || (is_array($typ) && $typ === array('note'));
}

add_filter('rest_pre_dispatch', function ($vysledek, $server, $pozadavek) {
    if (is_wp_error($vysledek) || !$pozadavek instanceof \WP_REST_Request) {
        return $vysledek;
    }
    $cesta = untrailingslashit((string) $pozadavek->get_route());
    if (!preg_match('#^/wp/v2/comments(?:/(\d+))?$#', $cesta, $shoda)) {
        return $vysledek;
    }
    $id       = isset($shoda[1]) ? (int) $shoda[1] : 0;
    $komentar = $id ? get_comment($id) : null;
    $komentar = $komentar instanceof \WP_Comment ? $komentar : null;
    if (je_poznamka($pozadavek, $komentar)) {
        return $vysledek;
    }
    $cteni = $pozadavek->get_method() === 'GET' || $pozadavek->get_method() === 'HEAD';

    // Konkrétní komentář u vypnutého obsahu: číst ho smí jen moderátor, měnit nikdo.
    if ($komentar) {
        if (vypnuto_pro((int) $komentar->comment_post_ID) && !($cteni && moderator())) {
            return chyba_rest();
        }
        return $vysledek;
    }

    if (!$cteni) {
        // Nový komentář: „všude“ vždy, jinak podle příspěvku (kontroluje i rest_pre_insert_comment).
        if (vse() || vypnuto_pro((int) $pozadavek->get_param('post'))) {
            return chyba_rest();
        }
        return $vysledek;
    }

    // Výpis komentářů veřejně: „všude“ nic, v režimu „typy“ jen u typů se zapnutými komentáři (rest_comment_query).
    if (vse() && !moderator()) {
        return chyba_rest();
    }
    return $vysledek;
}, 10, 3);

add_filter('rest_comment_query', function ($argumenty, $pozadavek) {
    if (vse() || moderator() || ($pozadavek instanceof \WP_REST_Request && je_poznamka($pozadavek))) {
        return $argumenty;
    }
    $povolene = array();
    foreach (array_keys(typy_s_podporou()) as $typ) {
        if (!vypnuto_pro_typ($typ)) {
            $povolene[] = $typ;
        }
    }
    $argumenty['post_type'] = $povolene ? $povolene : array('marmal-zadny-typ');
    return $argumenty;
}, 10, 2);

add_filter('rest_pre_insert_comment', function ($komentar, $pozadavek) {
    if (is_wp_error($komentar)) {
        return $komentar;
    }
    // WordPress sem posílá pole připravené pro wp_insert_comment().
    $komentar_pole = (array) $komentar;
    if (($komentar_pole['comment_type'] ?? '') === 'note') {
        return $komentar;
    }
    $prispevek = (int) ($komentar_pole['comment_post_ID'] ?? 0);
    if (vse() || vypnuto_pro($prispevek)) {
        return chyba_rest();
    }
    return $komentar;
}, 10, 2);

function chyba_rest(): \WP_Error
{
    return new \WP_Error('marmal_komentare_vypnute', __('Komentáře jsou na tomto webu vypnuté.', 'marmal-breakdance-plus'), array('status' => 403));
}
