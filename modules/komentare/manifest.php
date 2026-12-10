<?php
/**
 * Manifest modulu Komentáře. Čte ho MarmalElements\Moduly.
 *
 * Výchozí stav VYPNUTO. Na webu, kde běží plugin Disable Comments, je výchozí stav zapnuto –
 * karta pak ukáže „Čeká na převod“ a tlačítko „Převést ze starého pluginu“ (deaktivuje ho,
 * modul převezme jeho nastavení).
 */

if (!defined('ABSPATH')) {
    exit;
}

return array(
    'id'         => 'komentare',
    'soubor'     => 'modul.php',
    'breakdance' => false,
    'zamceny'    => false,
    'poradi'     => 29,

    'vychozi'    => function () {
        $aktivni = array_merge(
            (array) get_option('active_plugins', array()),
            array_keys((array) get_site_option('active_sitewide_plugins', array()))
        );
        return in_array('disable-comments/disable-comments.php', $aktivni, true);
    },

    // Plugin Disable Comments (WPDeveloper) – dokud běží, modul se nenačte (dvojí blokování by se pletlo).
    'konflikt'   => array(
        'konstanta' => 'DC_VERSION',
        'plugin'    => 'disable-comments/disable-comments.php',
        'nazev'     => 'Disable Comments',
    ),

    'texty'      => function () {
        return array(
            'nazev' => __('Komentáře', 'marmal-breakdance-plus'),
            'popis' => __('Vypne komentáře a pingbacky na celém webu nebo jen u vybraných typů obsahu: skryje je na webu i v administraci a zablokuje odesílání přes formulář, REST API i XML-RPC (zdroj spamu). Smazání spamu a koše jedním tlačítkem. Nahrazuje plugin Disable Comments.', 'marmal-breakdance-plus'),
        );
    },
    'odkazy'     => function () {
        return array(
            __('Nastavení', 'marmal-breakdance-plus') => admin_url('admin.php?page=marmal-komentare'),
        );
    },
    'info'       => function () {
        if (!function_exists('MarmalElements\Komentare\shrnuti')) {
            return '';
        }
        return \MarmalElements\Komentare\shrnuti();
    },
);
