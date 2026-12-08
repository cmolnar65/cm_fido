<?php
defined('ABSPATH') || exit;

final class CM_FIDO_NNTP_Settings
{
    public const OPTION = 'cm_fido_nntp';

    public static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + [
            'port' => 0, 'tls_port' => 0, 'remote' => 0, 'cert' => '', 'key' => '', 'areas' => [], 'echo_enabled' => 0, 'echo_areas' => [],
        ];
    }

    public static function init(): void
    {
        add_action('admin_post_cm_fido_nntp_save', [self::class, 'save']);
    }

    public static function eligibleAreas(): array
    {
        global $wpdb;
        return (array) $wpdb->get_results('SELECT id,area_tag,display_name FROM '
            . CM_FIDO_Packet_Bulletins::areas_table() . ' WHERE enabled=1 ORDER BY area_tag');
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'cm-fido'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_nntp_save');
        $settings = self::settings();
        foreach (['port', 'tls_port'] as $field) {
            $value = $_POST[$field] ?? '';
            if (!is_string($value) || !preg_match('/^[0-9]{1,5}$/D', $value) || (int) $value > 65535) {
                wp_die(esc_html__('Enter a TCP port from 0 to 65535.', 'cm-fido'), '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$field] = (int) $value;
        }
        $settings['remote'] = ($_POST['remote'] ?? '') === '1' ? 1 : 0;
        foreach (['cert', 'key'] as $field) {
            $value = is_string($_POST[$field] ?? null) ? trim(wp_unslash($_POST[$field])) : '';
            if ($value !== '' && ($value[0] !== '/' || strlen($value) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $value))) {
                wp_die(esc_html__('Use an absolute certificate or key path.', 'cm-fido'), '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$field] = $value;
        }
        if (($settings['port'] && $settings['port'] === $settings['tls_port'])
            || ($settings['remote'] && !$settings['tls_port'])
            || ($settings['tls_port'] && (!$settings['cert'] || !$settings['key']))) {
            wp_die(esc_html__('Use distinct ports and configure a certificate and key for TLS. Remote access requires a TLS port.', 'cm-fido'),
                '', ['response' => 400, 'back_link' => true]);
        }
        $settings['areas'] = self::selectedAreas('areas', self::eligibleAreas());
        $settings['echo_enabled'] = ($_POST['echo_enabled'] ?? '') === '1' ? 1 : 0;
        $settings['echo_areas'] = self::selectedAreas('echo_areas', self::eligibleEchoAreas());
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    private static function eligibleEchoAreas(): array
    {
        global $wpdb;
        return (array) $wpdb->get_results('SELECT id,area_tag,display_name FROM '
            . CM_FIDO_EchoMail::areas_table() . ' WHERE enabled=1 ORDER BY area_tag');
    }

    private static function selectedAreas(string $field, array $areas): array
    {
        $allowed = array_map(static fn(object $row): int => (int) $row->id, $areas);
        $posted = is_array($_POST[$field] ?? null) ? $_POST[$field] : [];
        $selected = array_map('intval', array_filter($posted, static fn($value): bool => is_string($value) && ctype_digit($value)));
        return array_values(array_intersect($allowed, $selected));
    }

    public static function render(): void
    {
        $settings = self::settings();
        $statusPath = self::statusPath();
        $status = [];
        if (is_file($statusPath) && !is_link($statusPath)) {
            $json = @file_get_contents($statusPath, false, null, 0, 4096);
            $status = is_string($json) ? (array) json_decode($json, true) : [];
        }
        echo '<details class="postbox" style="padding:1rem"><summary><strong>' . esc_html__('NNTP reader', 'cm-fido') . '</strong></summary>';
        echo '<p>' . esc_html__('Select areas to publish to authenticated newsreaders. Restart the NNTP service after saving.', 'cm-fido') . '</p>';
        if (!empty($status['at']) && (int) $status['at'] >= time() - 90) {
            echo '<p>' . esc_html(sprintf(__('Worker listening on %s', 'cm-fido'), implode(', ', (array) ($status['listeners'] ?? [])))) . '</p>';
        } else {
            echo '<p>' . esc_html__('No recent NNTP worker status.', 'cm-fido') . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_nntp_save">';
        wp_nonce_field('cm_fido_nntp_save');
        foreach (['port' => 'Plain TCP port (loopback only)', 'tls_port' => 'Implicit TLS port'] as $field => $label) {
            echo '<p><label>' . esc_html($label) . ' <input type="number" name="' . esc_attr($field)
                . '" min="0" max="65535" value="' . (int) $settings[$field] . '"></label></p>';
        }
        echo '<p>' . esc_html__('Use 0 to disable a listener.', 'cm-fido') . '</p>';
        echo '<p><label><input type="checkbox" name="remote" value="1"' . checked(1, $settings['remote'], false)
            . '> ' . esc_html__('Enable remote access over TLS', 'cm-fido') . '</label></p>';
        foreach (['cert' => 'TLS certificate chain path', 'key' => 'TLS private key path'] as $field => $label) {
            echo '<p><label>' . esc_html($label) . ' <input class="regular-text" name="' . esc_attr($field)
                . '" value="' . esc_attr($settings[$field]) . '"></label></p>';
        }
        self::renderAreas('areas', __('Packet bulletin areas', 'cm-fido'), (array) $settings['areas'], self::eligibleAreas());
        echo '<p><label><input type="checkbox" name="echo_enabled" value="1"' . checked(1, $settings['echo_enabled'], false)
            . '> ' . esc_html__('Enable FidoNet echomail reading', 'cm-fido') . '</label></p>';
        self::renderAreas('echo_areas', __('FidoNet echomail areas', 'cm-fido'), (array) $settings['echo_areas'], self::eligibleEchoAreas());
        submit_button(__('Save NNTP settings', 'cm-fido'));
        echo '</form></details>';
    }

    private static function renderAreas(string $field, string $label, array $selected, array $areas): void
    {
        echo '<fieldset><legend>' . esc_html($label) . '</legend>';
        foreach ($areas as $area) {
            echo '<label><input type="checkbox" name="' . esc_attr($field) . '[]" value="' . (int) $area->id . '"'
                . checked(in_array((int) $area->id, $selected, true), true, false) . '> '
                . esc_html($area->area_tag . ' ' . $area->display_name) . '</label><br>';
        }
        echo '</fieldset>';
    }

    public static function statusPath(): string
    {
        return '/var/lib/cm-fido-nntp/status.json';
    }
}
