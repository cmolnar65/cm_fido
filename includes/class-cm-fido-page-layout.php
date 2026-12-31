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
        $key = self::filter_key($list);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Check for a filter request before verifying its nonce.
        if ($key === '' || !isset($_GET['cm_fido_messages'])) {
            return;
        }
        check_admin_referer('cm_fido_message_filter');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the two exact filter values below.
        $selection = wp_unslash($_GET['cm_fido_messages']);
        if ($selection !== 'unread' && $selection !== 'all') {
            return;
        }
        if ($selection === 'unread') {
            set_transient($key, 1, MONTH_IN_SECONDS);
        } else {
            set_transient($key, 0, MONTH_IN_SECONDS);
        }
        nocache_headers();
        wp_safe_redirect($area_url);
        exit;
    }

    public static function unread_only(string $list): bool
    {
        $key = self::filter_key($list);
        $view = $key !== '' ? get_transient($key) : false;
        if ($view !== false) {
            return (bool) $view;
        }
        return is_user_logged_in()
            && (CM_FIDO_Caller_Settings::preferences(get_current_user_id())['reader'] ?? '') === 'unread';
    }

    public static function message_filter(string $url, bool $unread): void
    {
        echo '<nav aria-label="' . esc_attr__('Message filter', 'anything-goes-bbs') . '">';
        foreach (['all' => __('Show All', 'anything-goes-bbs'), 'unread' => __('Show Unread', 'anything-goes-bbs')] as $view => $label) {
            $selected = ($view === 'unread') === $unread;
            echo '<a class="cm-fido-mail-button' . ($selected ? ' cm-fido-mail-primary' : '') . '" href="' . esc_url(wp_nonce_url(add_query_arg('cm_fido_messages', $view, $url), 'cm_fido_message_filter')) . '"'
                . ($selected ? ' aria-current="true"' : '') . '>' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
    }

    public static function mark_all_read_form(string $action, int $area_id, string $prompt): void
    {
        ?>
        <button type="button" class="cm-fido-mail-button" data-cm-fido-mark-read-open><?php esc_html_e('Mark All Read', 'anything-goes-bbs'); ?></button>
        <dialog aria-labelledby="cm-fido-mark-all-read-title">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>" />
                <input type="hidden" name="area_id" value="<?php echo (int) $area_id; ?>" />
                <?php wp_nonce_field($action . '_' . $area_id); ?>
                <h2 id="cm-fido-mark-all-read-title"><?php esc_html_e('Are you sure?', 'anything-goes-bbs'); ?></h2>
                <p><?php echo esc_html($prompt); ?></p>
                <button type="button" class="cm-fido-mail-button" autofocus data-cm-fido-mark-read-close><?php esc_html_e('Cancel', 'anything-goes-bbs'); ?></button>
                <button type="submit" class="cm-fido-mail-button cm-fido-mail-primary"><?php esc_html_e('Continue', 'anything-goes-bbs'); ?></button>
            </form>
        </dialog>
        <?php
    }

    public static function area_preference_controls(): void
    {
        ?>
        <?php foreach (['subscriptions' => __('Subscribe', 'anything-goes-bbs'), 'downloads' => __('Download', 'anything-goes-bbs')] as $column => $label) : ?>
            <div class="cm-fido-area-choice-heading">
                <?php
                /* translators: %s: Area preference column heading, Subscribe or Download. */
                $checkAll = sprintf(__('%s: check all', 'anything-goes-bbs'), $label);
                /* translators: %s: Area preference column heading, Subscribe or Download. */
                $uncheckAll = sprintf(__('%s: uncheck all', 'anything-goes-bbs'), $label);
                ?>
                <span><?php echo esc_html($label); ?></span>
                <div class="cm-fido-area-bulk" data-area-column="<?php echo esc_attr($column); ?>" hidden>
                    <button type="button" data-check="all" aria-label="<?php echo esc_attr($checkAll); ?>"><?php esc_html_e('All', 'anything-goes-bbs'); ?></button>
                    <button type="button" data-check="none" aria-label="<?php echo esc_attr($uncheckAll); ?>"><?php esc_html_e('None', 'anything-goes-bbs'); ?></button>
                </div>
            </div>
        <?php endforeach; ?>
        <?php
    }

    public static function area_list_header(bool $echomail, bool $preferences = false): void
    {
        ?>
        <li class="cm-fido-area-index-heading"<?php if (!$preferences) { echo ' aria-hidden="true"'; } ?>>
            <div class="cm-fido-area-columns">
                <span><?php esc_html_e('Area', 'anything-goes-bbs'); ?></span>
                <span><?php esc_html_e('Unread', 'anything-goes-bbs'); ?></span>
                <span><?php esc_html_e('Total', 'anything-goes-bbs'); ?></span>
                <?php if (!$echomail) : ?>
                    <span><?php esc_html_e('Latest bulletin', 'anything-goes-bbs'); ?></span>
                <?php endif; ?>
            </div>
            <?php if ($preferences) : ?>
                <?php self::area_preference_controls(); ?>
            <?php endif; ?>
        </li>
        <?php
    }

    public static function area_list_link(
        string $url,
        string $tag,
        string $title,
        int $unread,
        int $total,
        ?string $latest = null,
        bool $moderated = false,
        string $description = ''
    ): void {
        $title = trim($title) ?: $tag;
        ?>
        <a class="cm-fido-area-link cm-fido-area-columns<?php echo $unread > 0 ? ' cm-fido-area-unread' : ''; ?>" href="<?php echo esc_url($url); ?>">
            <span class="cm-fido-area-name">
                <span class="cm-fido-area-title"><?php echo esc_html($title); ?></span>
                <?php if ($moderated) : ?>
                    <span class="cm-fido-mail-badge cm-fido-mail-badge-neutral"><?php esc_html_e('Moderated', 'anything-goes-bbs'); ?></span>
                <?php endif; ?>
                <?php if (strcasecmp($title, $tag) !== 0) : ?>
                    <span class="cm-fido-area-detail"><?php echo esc_html($tag); ?></span>
                <?php endif; ?>
                <?php if ($description !== '') : ?>
                    <span class="cm-fido-area-detail"><?php echo esc_html($description); ?></span>
                <?php endif; ?>
            </span>
            <span class="cm-fido-area-count cm-fido-area-unread-count">
                <span class="cm-fido-area-count-label"><?php esc_html_e('Unread', 'anything-goes-bbs'); ?></span>
                <?php echo esc_html(number_format_i18n($unread)); ?>
            </span>
            <span class="cm-fido-area-count cm-fido-area-total">
                <span class="cm-fido-area-count-label"><?php esc_html_e('Total', 'anything-goes-bbs'); ?></span>
                <?php echo esc_html(number_format_i18n($total)); ?>
            </span>
            <?php if ($latest !== null) : ?>
                <span class="cm-fido-area-latest">
                    <span class="cm-fido-area-count-label"><?php esc_html_e('Latest bulletin', 'anything-goes-bbs'); ?></span>
                    <?php echo esc_html($latest !== '' ? $latest : __('No messages yet', 'anything-goes-bbs')); ?>
                </span>
            <?php endif; ?>
        </a>
        <?php
    }

    /** Shared mailbox table. Use the same headings for desktop and narrow-screen labels. */
    public static function open_list(string $label, string $class, array $columns): void
    {
        echo '<div class="cm-fido-mailbox"><table class="mailbox-list ' . esc_attr($class) . '" aria-label="' . esc_attr($label) . '"><thead><tr>';
        foreach ($columns as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
    }

    /** Text is escaped here. Closures render their own links, badges or forms. */
    public static function list_row(array $columns, array $cells, bool $unread = false): void
    {
        echo $unread ? '<tr class="is-unread">' : '<tr>';
        foreach ($columns as $index => $heading) {
            echo '<td data-label="' . esc_attr($heading) . '">';
            $cell = $cells[$index];
            if ($cell instanceof Closure) {
                $cell();
            } else {
                echo esc_html((string) $cell);
            }
            echo '</td>';
        }
        echo '</tr>';
    }

    public static function close_list(): void
    {
        echo '</tbody></table></div>';
    }

    public static function area_cell(string $url, string $tag, string $title): void
    {
        $title = trim($title) ?: $tag;
        echo '<a href="' . esc_url($url) . '">' . esc_html($title) . '</a>';
        if (strcasecmp($title, $tag) !== 0) {
            echo '<small class="mailbox-detail">' . esc_html($tag) . '</small>';
        }
    }

    public static function unread_count(int $count): void
    {
        echo '<span class="' . ($count ? 'mailbox-unread' : 'mailbox-state') . '">' . esc_html(number_format_i18n($count)) . '</span>';
    }

    public static function message_navigation(?string $previous_url, ?string $next_url): void
    {
        echo '<nav class="cm-fido-echo-message-navigation" aria-label="' . esc_attr__('Message navigation', 'anything-goes-bbs') . '">';
        if ($previous_url !== null) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url($previous_url) . '">' . esc_html__('← Previous Message', 'anything-goes-bbs') . '</a>';
        } else {
            echo '<span class="cm-fido-mail-button" aria-disabled="true">' . esc_html__('← Previous Message', 'anything-goes-bbs') . '</span>';
        }
        if ($next_url !== null) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url($next_url) . '">' . esc_html__('Next Message →', 'anything-goes-bbs') . '</a>';
        } else {
            echo '<span class="cm-fido-mail-button" aria-disabled="true">' . esc_html__('Next Message →', 'anything-goes-bbs') . '</span>';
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
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress renders the theme template-part block and its assets.
        echo $header; // Rendered by WordPress's template-part block.
    }

    public static function footer(): void
    {
        echo '<p class="cm-fido-build"><small>Anything Goes BBS ' . esc_html(CM_FIDO_Build::display()) . '</small></p>';
        if (!wp_is_block_theme()) {
            get_footer();
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress renders the theme template-part block and its assets.
        echo self::$block_footer; // Rendered by WordPress's template-part block.
        echo '</div>';
        wp_footer();
        echo '</body></html>';
    }
}
