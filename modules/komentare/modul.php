<?php
/**
 * Modul Komentáře (od Breakdance Plus 0.26.0) – náhrada pluginu Disable Comments.
 *
 *  includes/data.php        nastavení (režim „všude“ / vybrané typy obsahu), převzetí z Disable Comments, počty
 *  includes/blokovani.php   web, REST API, XML-RPC, kanály, výchozí stav nových příspěvků, avatary
 *  includes/admin.php       MarMal → Komentáře, úklid administrace, smazání spamu a koše
 *  prazdna-sablona.php      prázdná šablona komentářů místo šablony tématu / Breakdance
 *
 * Komentáře se nemažou – jen schovají a zablokují. Po vypnutí modulu je vše zpět.
 * Jiné typy komentářů (poznámky k objednávkám WooCommerce, poznámky bloků „note“, logy pluginů)
 * modul nechává být – týká se jen diskuze: comment, pingback, trackback a recenze (review).
 */

namespace MarmalElements\Komentare;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/blokovani.php';

if (is_admin()) {
    require_once __DIR__ . '/includes/admin.php';
}
