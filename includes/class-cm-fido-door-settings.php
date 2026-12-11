<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Door_Settings
{
    public const OPTION = 'cm_fido_door_settings';
    private const PAGE = 'cm-fido-doors';
    private static ?array $workerSettings = null;

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cm_fido_save_doors', [self::class, 'save']);
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, 'Door Settings', 'Door Settings', 'manage_options',
            self::PAGE, [self::class, 'render']);
    }

    public static function settings(): array
    {
        return self::$workerSettings ?? self::normalize(get_option(self::OPTION, []));
    }

    public static function reload($saved): void
    {
        self::$workerSettings = self::normalize($saved);
    }

    private static function normalize($saved): array
    {
        $saved = (array) $saved;
        return [
            'enabled' => !empty($saved['enabled']),
            'ansi' => !isset($saved['ansi']) || !empty($saved['ansi']),
            'text' => !isset($saved['text']) || !empty($saved['text']),
            'minutes' => max(1, min(120, (int) ($saved['minutes'] ?? 30))),
        ];
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = self::settings();
        echo '<div class="wrap"><h1>Door Settings</h1><h2>Usurper Reborn</h2>';
        echo '<p>Available to approved Telnet and SSH callers when enabled.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_save_doors');
        echo '<input type="hidden" name="action" value="cm_fido_save_doors">';
        foreach (['enabled' => 'Enable Usurper Reborn', 'ansi' => 'Allow ANSI', 'text' => 'Allow plain text'] as $key => $label) {
            echo '<p><label><input type="checkbox" name="' . esc_attr($key) . '" value="1"'
                . checked($settings[$key], true, false) . '> ' . esc_html($label) . '</label></p>';
        }
        echo '<p><label>Time limit in minutes <input type="number" name="minutes" min="1" max="120" required value="'
            . esc_attr((string) $settings['minutes']) . '"></label></p>';
        submit_button();
        echo '</form></div>';
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Door Settings require administrator access.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_save_doors');
        $minutes = filter_var($_POST['minutes'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]]);
        if ($minutes === false) {
            wp_die('Enter a time limit from 1 to 120 minutes.', '', ['response' => 400, 'back_link' => true]);
        }
        update_option(self::OPTION, self::normalize([
            'enabled' => ($_POST['enabled'] ?? '') === '1',
            'ansi' => ($_POST['ansi'] ?? '') === '1',
            'text' => ($_POST['text'] ?? '') === '1',
            'minutes' => $minutes,
        ]), false);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }
}
