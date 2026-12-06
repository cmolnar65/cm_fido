<?php

defined('ABSPATH') || exit;

/** Render the theme shell around plugin-owned front-end routes. */
final class CM_FIDO_Page_Layout
{
    private static string $block_footer = '';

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
