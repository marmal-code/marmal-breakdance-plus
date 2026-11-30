<?php
/**
 * Galerie Plus – pole „Fotky a videa“ přímo v editaci příspěvku.
 *
 * V MarMal → Galerie příspěvků se zaškrtnou typy obsahu (např. realizace,
 * reference, projekty). U nich se v editaci objeví box „Fotky a videa“:
 * výběr fotek z knihovny médií, řazení přetažením, odebrání a kolonka
 * na odkazy videí (jeden na řádek).
 *
 * Uložení (post meta):
 *   _marmal_galerie        pole ID příloh v pořadí
 *   _marmal_videa          text, odkaz na video na řádek
 *   _marmal_galerie_pocet  počet fotek + videí (pro podmínky zobrazení v šabloně)
 *
 * Element Galerie Plus je čte při zdroji „Fotky a videa příspěvku“.
 */

namespace MarmalElements;

if (!defined('ABSPATH')) {
    exit;
}

const GALERIE_META_FOTKY = '_marmal_galerie';
const GALERIE_META_VIDEA = '_marmal_videa';
const GALERIE_META_POCET = '_marmal_galerie_pocet';
const GALERIE_OPTION     = 'marmal_galerie_typy';

/**
 * Typy obsahu, u kterých je box zapnutý.
 */
function galerie_typy(): array
{
    $typy = get_option(GALERIE_OPTION, []);
    return is_array($typy) ? array_values(array_filter(array_map('sanitize_key', $typy))) : [];
}

/**
 * Fotky příspěvku (ID příloh v pořadí).
 */
function galerie_prispevku_fotky(int $postId): array
{
    $ids = get_post_meta($postId, GALERIE_META_FOTKY, true);
    return is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];
}

/**
 * Odkazy na videa příspěvku.
 */
function galerie_prispevku_videa(int $postId): array
{
    $raw = (string) get_post_meta($postId, GALERIE_META_VIDEA, true);
    $out = [];
    foreach (preg_split('~[\s,]+~', $raw) as $u) {
        if (preg_match('~^https?://~i', $u)) {
            $out[] = $u;
        }
    }
    return $out;
}

/* ---------- Nastavení: MarMal → Galerie příspěvků ---------- */

add_action('admin_menu', function () {
    add_submenu_page(
        'marmal',
        __('Galerie příspěvků', 'marmal-breakdance-plus'),
        __('Galerie příspěvků', 'marmal-breakdance-plus'),
        'manage_options',
        'marmal-galerie',
        __NAMESPACE__ . '\galerie_stranka'
    );
}, 30);

add_action('admin_init', function () {
    register_setting('marmal_galerie', GALERIE_OPTION, [
        'type'              => 'array',
        'sanitize_callback' => function ($v) {
            return is_array($v) ? array_values(array_filter(array_map('sanitize_key', $v))) : [];
        },
        'default'           => [],
    ]);
});

function galerie_stranka(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $vybrane = galerie_typy();
    $typy    = get_post_types(['show_ui' => true], 'objects');
    unset($typy['attachment'], $typy['wp_block'], $typy['wp_navigation'], $typy['wp_template'], $typy['wp_template_part']);
    foreach (array_keys($typy) as $slug) {
        if (strpos($slug, 'breakdance') === 0 || strpos($slug, 'acf-') === 0) {
            unset($typy[$slug]);
        }
    }
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Galerie příspěvků', 'marmal-breakdance-plus'); ?></h1>
        <p><?php esc_html_e('U zaškrtnutých typů obsahu se v editaci objeví box „Fotky a videa“. V šabloně pak v elementu Galerie Plus zvolte zdroj „Fotky a videa příspěvku“.', 'marmal-breakdance-plus'); ?></p>
        <form method="post" action="options.php">
            <?php settings_fields('marmal_galerie'); ?>
            <fieldset>
                <?php foreach ($typy as $slug => $typ) : ?>
                    <label style="display:block;margin:6px 0">
                        <input type="checkbox" name="<?php echo esc_attr(GALERIE_OPTION); ?>[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $vybrane, true)); ?>>
                        <?php echo esc_html($typ->labels->name); ?> <code><?php echo esc_html($slug); ?></code>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

/* ---------- Box v editaci příspěvku ---------- */

add_action('add_meta_boxes', function ($postType) {
    if (!in_array($postType, galerie_typy(), true)) {
        return;
    }
    add_meta_box('marmal-galerie', __('Fotky a videa', 'marmal-breakdance-plus'), __NAMESPACE__ . '\galerie_box', $postType, 'normal', 'high');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
        return;
    }
    $screen = get_current_screen();
    if (!$screen || !in_array($screen->post_type, galerie_typy(), true)) {
        return;
    }
    wp_enqueue_media();
    wp_enqueue_script('jquery-ui-sortable');
});

function galerie_box(\WP_Post $post): void
{
    wp_nonce_field('marmal_galerie_ulozit', 'marmal_galerie_nonce');
    $ids   = galerie_prispevku_fotky($post->ID);
    $videa = (string) get_post_meta($post->ID, GALERIE_META_VIDEA, true);
    ?>
    <style>
        .mg-box-list{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px;padding:0;list-style:none;min-height:24px}
        .mg-box-list li{position:relative;width:112px;height:84px;margin:0;border-radius:6px;overflow:hidden;background:#f0f0f1;cursor:move}
        .mg-box-list img{width:100%;height:100%;object-fit:cover;display:block}
        .mg-box-list .mg-box-del{position:absolute;top:4px;right:4px;width:24px;height:24px;border:0;border-radius:50%;background:rgba(0,0,0,.65);color:#fff;font-size:16px;line-height:24px;text-align:center;cursor:pointer;padding:0}
        .mg-box-list .mg-box-num{position:absolute;left:4px;bottom:4px;padding:0 6px;border-radius:9px;background:rgba(0,0,0,.6);color:#fff;font-size:11px;line-height:18px}
        .mg-box-list .ui-sortable-placeholder{visibility:visible!important;background:#dcdcde;border:2px dashed #8c8f94}
        .mg-box-help{color:#646970;margin:4px 0 12px}
    </style>
    <p class="mg-box-help"><?php esc_html_e('Pořadí změníte přetažením. První fotky se zobrazí v galerii, ostatní v lightboxu („+N“).', 'marmal-breakdance-plus'); ?></p>
    <ul class="mg-box-list" id="mg-box-list">
        <?php foreach ($ids as $id) :
            $thumb = wp_get_attachment_image_url($id, 'thumbnail');
            if (!$thumb) {
                continue;
            } ?>
            <li data-id="<?php echo (int) $id; ?>"><img src="<?php echo esc_url($thumb); ?>" alt=""><span class="mg-box-num"></span><button type="button" class="mg-box-del" aria-label="<?php esc_attr_e('Odebrat', 'marmal-breakdance-plus'); ?>">×</button></li>
        <?php endforeach; ?>
    </ul>
    <input type="hidden" name="marmal_galerie_ids" id="mg-box-ids" value="<?php echo esc_attr(implode(',', $ids)); ?>">
    <p>
        <button type="button" class="button button-primary" id="mg-box-add"><?php esc_html_e('Přidat fotky', 'marmal-breakdance-plus'); ?></button>
        <button type="button" class="button" id="mg-box-clear"><?php esc_html_e('Odebrat všechny', 'marmal-breakdance-plus'); ?></button>
    </p>
    <p style="margin-top:18px">
        <label for="mg-box-videa"><strong><?php esc_html_e('Videa', 'marmal-breakdance-plus'); ?></strong></label><br>
        <textarea name="marmal_galerie_videa" id="mg-box-videa" rows="3" class="large-text code" placeholder="https://www.youtube.com/watch?v=…"><?php echo esc_textarea($videa); ?></textarea>
        <span class="mg-box-help"><?php esc_html_e('Odkaz na video na řádek (YouTube, Vimeo, MP4). V galerii jsou podle nastavení elementu, obvykle na začátku.', 'marmal-breakdance-plus'); ?></span>
    </p>
    <script>
    (function ($) {
        var $list = $('#mg-box-list'), $ids = $('#mg-box-ids'), frame;
        function sync() {
            var ids = [];
            $list.children('li').each(function (i) { ids.push($(this).data('id')); $(this).find('.mg-box-num').text(i + 1); });
            $ids.val(ids.join(','));
        }
        $list.sortable({ update: sync, tolerance: 'pointer' });
        $list.on('click', '.mg-box-del', function () { $(this).closest('li').remove(); sync(); });
        $('#mg-box-clear').on('click', function () {
            if (window.confirm(<?php echo wp_json_encode(__('Odebrat z galerie všechny fotky? (Z knihovny médií se nesmažou.)', 'marmal-breakdance-plus')); ?>)) { $list.empty(); sync(); }
        });
        $('#mg-box-add').on('click', function (e) {
            e.preventDefault();
            if (!frame) {
                frame = wp.media({ title: <?php echo wp_json_encode(__('Fotky do galerie', 'marmal-breakdance-plus')); ?>, button: { text: <?php echo wp_json_encode(__('Přidat do galerie', 'marmal-breakdance-plus')); ?> }, library: { type: 'image' }, multiple: 'add' });
                frame.on('select', function () {
                    var have = {};
                    $list.children('li').each(function () { have[$(this).data('id')] = true; });
                    frame.state().get('selection').each(function (a) {
                        a = a.toJSON();
                        if (have[a.id]) { return; }
                        var src = (a.sizes && a.sizes.thumbnail) ? a.sizes.thumbnail.url : a.url;
                        $('<li/>').attr('data-id', a.id).data('id', a.id)
                            .append($('<img alt=""/>').attr('src', src))
                            .append('<span class="mg-box-num"></span>')
                            .append($('<button type="button" class="mg-box-del">×</button>').attr('aria-label', <?php echo wp_json_encode(__('Odebrat', 'marmal-breakdance-plus')); ?>))
                            .appendTo($list);
                    });
                    sync();
                });
            }
            frame.open();
        });
        sync();
    })(jQuery);
    </script>
    <?php
}

add_action('save_post', function ($postId, $post) {
    if (!isset($_POST['marmal_galerie_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['marmal_galerie_nonce'])), 'marmal_galerie_ulozit')) {
        return;
    }
    if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($postId) || !current_user_can('edit_post', $postId)) {
        return;
    }
    if (!in_array($post->post_type, galerie_typy(), true)) {
        return;
    }

    $raw = isset($_POST['marmal_galerie_ids']) ? sanitize_text_field(wp_unslash($_POST['marmal_galerie_ids'])) : '';
    $ids = [];
    foreach (explode(',', $raw) as $id) {
        $id = (int) $id;
        if ($id > 0 && wp_attachment_is_image($id) && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    $ids ? update_post_meta($postId, GALERIE_META_FOTKY, $ids) : delete_post_meta($postId, GALERIE_META_FOTKY);

    $videa = isset($_POST['marmal_galerie_videa']) ? sanitize_textarea_field(wp_unslash($_POST['marmal_galerie_videa'])) : '';
    trim($videa) !== '' ? update_post_meta($postId, GALERIE_META_VIDEA, $videa) : delete_post_meta($postId, GALERIE_META_VIDEA);

    galerie_prepocitat($postId);
}, 10, 2);

/**
 * Přepočítá _marmal_galerie_pocet (fotky + videa); 0 = meta smazána.
 */
function galerie_prepocitat(int $postId): int
{
    $n = count(galerie_prispevku_fotky($postId)) + count(galerie_prispevku_videa($postId));
    $n ? update_post_meta($postId, GALERIE_META_POCET, $n) : delete_post_meta($postId, GALERIE_META_POCET);
    return $n;
}
