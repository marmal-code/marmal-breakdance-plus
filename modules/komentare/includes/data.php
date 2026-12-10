<?php
/**
 * Modul Komentáře – nastavení, převzetí z Disable Comments, typy obsahu a počty komentářů.
 */

namespace MarmalElements\Komentare;

if (!defined('ABSPATH')) {
    exit;
}

const OPTION = 'marmal_bdp_komentare';

/** Option pluginu Disable Comments (WPDeveloper) – jen se čte při převzetí nastavení. */
const OPTION_DC = 'disable_comments_options';

/** Typy komentářů, které jsou diskuze. Ostatní (order_note, note, logy pluginů…) modul nechává být. */
const TYPY_DISKUZE = array('comment', '', 'pingback', 'trackback', 'review');

function vychozi(): array
{
    return array(
        'rezim' => 'vse',   // vse = celý web, typy = jen vybrané typy obsahu
        'typy'  => array(), // typy obsahu, kde jsou komentáře vypnuté (režim „typy“)
    );
}

/**
 * Uložené nastavení. Když ještě neexistuje, převezme se z pluginu Disable Comments
 * (po převodu na kartě modulu), jinak výchozí „vypnout všude“ – a hned se uloží.
 */
function nastaveni(bool $znovu = false): array
{
    static $cache = null;
    if (null !== $cache && !$znovu) {
        return $cache;
    }
    $ulozene = get_option(OPTION, null);
    if (!is_array($ulozene)) {
        $ulozene = z_disable_comments() ?? vychozi();
        add_option(OPTION, $ulozene, '', true);
    }
    $cache = normalizovat($ulozene);
    return $cache;
}

add_action('update_option_' . OPTION, function () {
    nastaveni(true);
});

function normalizovat(array $n): array
{
    $vystup          = vychozi();
    $vystup['rezim'] = (isset($n['rezim']) && $n['rezim'] === 'typy') ? 'typy' : 'vse';
    $typy            = isset($n['typy']) && is_array($n['typy']) ? $n['typy'] : array();
    $vystup['typy']  = array_values(array_unique(array_filter(array_map('sanitize_key', $typy))));
    if (!empty($n['zdroj']) && $n['zdroj'] === 'disable-comments') {
        $vystup['zdroj'] = 'disable-comments';
    }
    return $vystup;
}

/**
 * Nastavení z Disable Comments: „všude“ → vse, vybrané typy → typy. Null = není co převzít.
 * Výjimky Disable Comments (role, pravidla podle kategorií, povolené typy komentářů) modul nemá.
 */
function z_disable_comments(): ?array
{
    $dc = get_option(OPTION_DC, null);
    if (!is_array($dc) || !$dc) {
        return null;
    }
    if (!empty($dc['remove_everywhere'])) {
        return array('rezim' => 'vse', 'typy' => array(), 'zdroj' => 'disable-comments');
    }
    $typy = isset($dc['disabled_post_types']) && is_array($dc['disabled_post_types']) ? $dc['disabled_post_types'] : array();
    $typy = array_values(array_filter(array_map('sanitize_key', $typy)));
    return $typy ? array('rezim' => 'typy', 'typy' => $typy, 'zdroj' => 'disable-comments') : null;
}

function vse(): bool
{
    return nastaveni()['rezim'] === 'vse';
}

/** Jsou komentáře vypnuté u tohoto typu obsahu? */
function vypnuto_pro_typ(string $typ): bool
{
    if (vse()) {
        return true;
    }
    return $typ !== '' && in_array($typ, nastaveni()['typy'], true);
}

/** Jsou komentáře vypnuté u tohoto příspěvku? (ID, objekt nebo null = aktuální příspěvek) */
function vypnuto_pro($prispevek = null): bool
{
    if (vse()) {
        return true;
    }
    $p = get_post($prispevek);
    return $p instanceof \WP_Post && vypnuto_pro_typ($p->post_type);
}

/**
 * Typy obsahu, které komentáře podporují (zjištěno dřív, než jim modul podporu odebere).
 * @return array<string,string> typ => název
 */
function typy_s_podporou(?array $nastavit = null): array
{
    static $typy = null;
    if (null !== $nastavit) {
        $typy = $nastavit;
    }
    if (null === $typy) {
        $typy = zjistit_typy();
    }
    return $typy;
}

function zjistit_typy(): array
{
    $vystup = array();
    foreach (get_post_types(array(), 'objects') as $typ) {
        if (!post_type_supports($typ->name, 'comments')) {
            continue;
        }
        if (!$typ->public && !$typ->show_ui) {
            continue;
        }
        $vystup[$typ->name] = $typ->name === 'attachment'
            ? __('Média (stránky příloh)', 'marmal-breakdance-plus')
            : (string) $typ->labels->name;
    }
    return $vystup;
}

/**
 * Počty komentářů diskuze podle stavu (jen comment / pingback / trackback / recenze).
 * @return array{schvalene:int,cekajici:int,spam:int,kos:int}
 */
function pocty(): array
{
    global $wpdb;
    $typy  = "'" . implode("','", array_map('esc_sql', TYPY_DISKUZE)) . "'";
    $radky = $wpdb->get_results("SELECT comment_approved AS stav, COUNT(*) AS n FROM {$wpdb->comments} WHERE comment_type IN ({$typy}) GROUP BY comment_approved"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- pevné hodnoty z konstanty
    $vystup = array('schvalene' => 0, 'cekajici' => 0, 'spam' => 0, 'kos' => 0);
    foreach ((array) $radky as $r) {
        $mapa = array('1' => 'schvalene', '0' => 'cekajici', 'spam' => 'spam', 'trash' => 'kos');
        if (isset($mapa[(string) $r->stav])) {
            $vystup[$mapa[(string) $r->stav]] = (int) $r->n;
        }
    }
    return $vystup;
}

/** Krátké shrnutí pro kartu modulu v MarMal → Moduly. */
function shrnuti(): string
{
    if (vse()) {
        $text = __('Komentáře jsou vypnuté na celém webu.', 'marmal-breakdance-plus');
    } else {
        $nazvy = array();
        foreach (typy_s_podporou() as $typ => $nazev) {
            if (in_array($typ, nastaveni()['typy'], true)) {
                $nazvy[] = $nazev;
            }
        }
        $text = $nazvy
            /* translators: %s: seznam typů obsahu */
            ? sprintf(__('Komentáře jsou vypnuté u: %s.', 'marmal-breakdance-plus'), implode(', ', $nazvy))
            : __('Komentáře nejsou vypnuté u žádného typu obsahu.', 'marmal-breakdance-plus');
    }
    $p = pocty();
    if ($p['spam'] + $p['kos'] > 0) {
        /* translators: %d: počet komentářů */
        $text .= ' ' . sprintf(__('Ve spamu a koši čeká %d komentářů ke smazání.', 'marmal-breakdance-plus'), $p['spam'] + $p['kos']);
    }
    return $text;
}
