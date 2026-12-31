<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Browser_Help
{
    public static function init(): void
    {
        add_action('init', [self::class, 'routes'], 1);
        add_filter('query_vars', [self::class, 'queryVars']);
        add_action('template_redirect', [self::class, 'dispatch'], 5);
    }

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/help/?$', 'index.php?cm_fido_route=bbs-help');
        CM_FIDO_BBS_URL::addRule('/help/([a-z0-9-]+)/?$', 'index.php?cm_fido_route=bbs-help&cm_fido_help_topic=$matches[1]');
    }

    public static function queryVars(array $vars): array
    {
        $vars[] = 'cm_fido_help_topic';
        return $vars;
    }

    public static function dispatch(): void
    {
        if (get_query_var('cm_fido_route') !== 'bbs-help') {
            return;
        }
        $topic = get_query_var('cm_fido_help_topic', '');
        $topics = CM_FIDO_Help_Registry::forCaller(current_user_can('manage_options'),get_current_user_id());
        status_header(is_string($topic) && ($topic === '' || isset($topics[$topic])) ? 200 : 404);
        CM_FIDO_Page_Layout::header();
        self::render(is_string($topic) ? $topic : '-', $topics);
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function render(string $topic, ?array $topics = null): void
    {
        $topics ??= CM_FIDO_Help_Registry::forCaller(current_user_can('manage_options'),get_current_user_id());
        $entry = $topics[$topic] ?? null;
        echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content">';
        echo '<nav aria-label="' . esc_attr__('Help navigation', 'anything-goes-bbs') . '"><p>';
        echo wp_kses_post(CM_FIDO_Menu_Standard::back('help'));
        if ($topic !== '') {
            echo ' / ';
            self::link('help/', __('Help index', 'anything-goes-bbs'));
        }
        echo '</p></nav>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only help search.
        $query = is_string($_GET['help_search'] ?? null) ? sanitize_text_field(wp_unslash($_GET['help_search'])) : '';
        $query = trim(substr($query, 0, 100));
        echo '<form method="get" action="' . esc_url(CM_FIDO_BBS_URL::url('help/')) . '"><label>'
            . esc_html__('Search topics and commands', 'anything-goes-bbs')
            . ' <input name="help_search" type="search" maxlength="100" value="' . esc_attr($query) . '"></label> '
            . '<button type="submit">' . esc_html__('Search', 'anything-goes-bbs') . '</button></form>';
        if ($topic === '') {
            $topics = CM_FIDO_Help_Registry::search($topics, $query);
            if (!$topics) {
                echo '<p>' . esc_html__('No matches. Try a shorter command or service name.', 'anything-goes-bbs') . '</p>';
                self::link('help/', __('All topics', 'anything-goes-bbs'));
            }
            echo '<h1>' . esc_html__('BBS User Manual', 'anything-goes-bbs') . '</h1><dl>';
            foreach ($topics as $slug => $item) {
                echo '<dt>';
                self::link('help/' . $slug . '/', $item['title']);
                echo '</dt><dd>' . esc_html($item['summary']) . '</dd>';
            }
            echo '</dl>';
        } elseif ($entry === null) {
            echo '<h1>' . esc_html__('Help topic not found', 'anything-goes-bbs') . '</h1>';
        } else {
            echo '<article><h1>' . esc_html($entry['title']) . '</h1><p>' . esc_html($entry['summary']) . '</p>';
            if (isset($entry['web_path']) && empty($entry['unavailable'])) {
                echo '<p><strong>'.esc_html__('Main Menu', 'anything-goes-bbs').' &gt; '.esc_html($entry['web_path']).'</strong></p>';
            }
            if (isset($entry['terminal'])) {
                echo '<h2>'.esc_html__('Terminal navigation', 'anything-goes-bbs').'</h2>';
                foreach (array_diff($entry['terminal'], $entry['browser']) as $step) {
                    echo '<p>'.esc_html($step).'</p>';
                }
            }
            echo '<h2>' . esc_html__('How to use it', 'anything-goes-bbs') . '</h2>';
            foreach ($entry['browser'] as $step) {
                echo '<p>' . esc_html($step) . '</p>';
            }
            if (!empty($entry['links'])) {
                echo '<ul>';
                foreach ($entry['links'] as $path => $label) {
                    echo '<li>';
                    self::link($path, $label);
                    echo '</li>';
                }
                echo '</ul>';
            }
            if (!empty($entry['commands'])) {
                echo '<h2>' . esc_html__('Terminal commands', 'anything-goes-bbs') . '</h2><dl>';
                foreach ($entry['commands'] as $command => $description) {
                    echo '<dt><code>' . esc_html($command) . '</code></dt><dd>' . esc_html($description) . '</dd>';
                }
                echo '</dl>';
            }
            if (!empty($entry['radio'])) {
                echo '<h2>' . esc_html__('Commands sent from JS8Call over RF', 'anything-goes-bbs') . '</h2><dl>';
                foreach ($entry['radio'] as $command => $description) {
                    echo '<dt><code>' . esc_html($command) . '</code></dt><dd>' . esc_html($description) . '</dd>';
                }
                echo '</dl>';
            }
            echo '<h2>' . esc_html__('See also', 'anything-goes-bbs') . '</h2><ul>';
            foreach ($entry['related'] as $related) {
                echo '<li>';
                self::link('help/' . $related . '/', $topics[$related]['title']);
                echo '</li>';
            }
            echo '</ul></article>';
        }
        echo '</div></main>';
    }

    private static function link(string $path, string $label): void
    {
        $url = $path === 'fleet/' ? CM_FIDO_Fleet_Web::url() : CM_FIDO_BBS_URL::url($path);
        echo '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }
}
