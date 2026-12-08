<?php

defined('ABSPATH') || exit;

/** Render the theme shell around plugin-owned front-end routes. */
final class CM_FIDO_Page_Layout
{
    private static string $block_footer = '';

    private static function filter_key(string $list): string
    {
        $token = wp_get_session_token();
        return $token === '' ? '' : 'cm_fido_list_' . $list . '_' . hash('sha256', $token);
    }

    public static function save_message_filter(string $list, string $area_url): void
    {
        $selection = $_GET['cm_fido_messages'] ?? '';
        $key = self::filter_key($list);
        if ($key === '' || ($selection !== 'unread' && $selection !== 'all')) {
            return;
        }
        if ($selection === 'unread') {
            set_transient($key, 1, MONTH_IN_SECONDS);
        } else {
            delete_transient($key);
        }
        nocache_headers();
        wp_safe_redirect($area_url);
        exit;
    }

    public static function unread_only(string $list): bool
    {
        $key = self::filter_key($list);
        return $key !== '' && (bool) get_transient($key);
    }

    public static function message_filter(string $url, bool $unread): void
    {
        echo '<nav aria-label="' . esc_attr__('Message filter', 'cm-fido') . '">';
        foreach (['all' => __('Show All', 'cm-fido'), 'unread' => __('Show Unread', 'cm-fido')] as $view => $label) {
            $selected = ($view === 'unread') === $unread;
            echo '<a class="cm-fido-mail-button' . ($selected ? ' cm-fido-mail-primary' : '') . '" href="' . esc_url(add_query_arg('cm_fido_messages', $view, $url)) . '"'
                . ($selected ? ' aria-current="true"' : '') . '>' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
    }

    public static function header(): void
    {
        if (!wp_is_block_theme()) {
            get_header();
            return;
        }

        // Render both parts before wp_head() so their blocks can enqueue assets.
        $header = do_blocks('<!-- wp:template-part {"slug":"header","tagName":"header"} /-->');
        self::$block_footer = do_blocks('<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->');
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
<?php
        echo $header; // Rendered by WordPress's template-part block.
    }

    public static function footer(): void
    {
        if (!wp_is_block_theme()) {
            get_footer();
            return;
        }

        echo self::$block_footer; // Rendered by WordPress's template-part block.
        echo '</div>';
        wp_footer();
        echo '</body></html>';
    }
}
