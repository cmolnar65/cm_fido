<?php
defined('ABSPATH') || exit;

final class CM_FIDO_NNTP_Settings
{
    public const OPTION = 'cm_fido_nntp';

    public static function settings(): array
    {
        $stored = get_option(self::OPTION, null);
        $settings = (array) $stored + [
            'port' => 0, 'tls_port' => 0, 'remote' => 0, 'cert' => '', 'key' => '', 'echo_enabled' => 0,
            'packet_excluded' => [], 'fidonet_excluded' => [], 'packet_read_only' => [], 'fidonet_read_only' => [],
        ];
        $settings += ['bind' => '127.0.0.1', 'tls_bind' => empty($settings['remote']) ? '127.0.0.1' : '0.0.0.0'];
        // Preserve explicit selections and the read-only behavior of existing areas.
        // Defaults for later area IDs are approved and writable through NNTP.
        if (!isset($settings['area_policy'])) {
            foreach (['packet' => 'areas', 'fidonet' => 'echo_areas'] as $network => $legacy) {
                $all = self::areaIds($network);
                $settings[$network . '_excluded'] = is_array($stored)
                    ? array_values(array_diff($all, array_map('intval', (array) ($stored[$legacy] ?? [])))) : [];
                $settings[$network . '_read_only'] = is_array($stored) ? $all : [];
            }
            $settings['area_policy'] = 1;
            if ($stored === null) {
                add_option(self::OPTION, $settings, '', false);
            } else {
                update_option(self::OPTION, $settings, false);
            }
        }
        return $settings;
    }

    private static function areaIds(string $network): array
    {
        global $wpdb;
        $table = $network === 'packet' ? CM_FIDO_Packet_Bulletins::areas_table() : CM_FIDO_EchoMail::areas_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM %i", $table)));
    }

    public static function init(): void
    {
        add_action('admin_post_cm_fido_nntp_save', [self::class, 'save']);
    }

    public static function eligibleAreas(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare('SELECT id,area_tag,display_name FROM %i WHERE enabled=1 ORDER BY area_tag', CM_FIDO_Packet_Bulletins::areas_table()));
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_nntp_save');
        $settings = self::settings();
        foreach (['port', 'tls_port'] as $field) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only a decimal port in the range 0 to 65535.
            $value = is_string($_POST[$field] ?? null) ? wp_unslash($_POST[$field]) : '';
            if (!is_string($value) || !preg_match('/^[0-9]{1,5}$/D', $value) || (int) $value > 65535) {
                wp_die(esc_html__('Enter a TCP port from 0 to 65535.', 'anything-goes-bbs'), '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$field] = (int) $value;
        }
        foreach (['bind', 'tls_bind'] as $field) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bind address or absolute TLS path is validated below.
            $value = is_string($_POST[$field] ?? null) ? trim(wp_unslash($_POST[$field])) : '';
            if (filter_var($value, FILTER_VALIDATE_IP) === false) {
                wp_die(esc_html__('Enter a valid IPv4 or IPv6 bind address for each NNTP listener.', 'anything-goes-bbs'),
                    '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$field] = inet_ntop(inet_pton($value));
        }
        foreach (['cert', 'key'] as $field) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bind address or absolute TLS path is validated below.
            $value = is_string($_POST[$field] ?? null) ? trim(wp_unslash($_POST[$field])) : '';
            if ($value !== '' && ($value[0] !== '/' || strlen($value) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $value))) {
                wp_die(esc_html__('Use an absolute certificate or key path.', 'anything-goes-bbs'), '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$field] = $value;
        }
        if (($settings['port'] && $settings['port'] === $settings['tls_port'])
            || ($settings['tls_port'] && (!$settings['cert'] || !$settings['key']))) {
            wp_die(esc_html__('Use distinct ports and configure a certificate and key for TLS.', 'anything-goes-bbs'),
                '', ['response' => 400, 'back_link' => true]);
        }
        foreach (self::listeners($settings) as $listener) {
            if (!self::portAccessible($listener, self::liveStatus())) {
                /* translators: 1: TCP port number. 2: listener address. */
                wp_die(esc_html(sprintf(__('NNTP cannot use TCP port %1$d on %2$s. Check for a port conflict, listener permissions, or a local firewall rule. The settings were not saved.', 'anything-goes-bbs'),
                    $listener['port'], $listener['bind'])), '', ['response' => 400, 'back_link' => true]);
            }
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the exact supported form value.
        $settings['echo_enabled'] = ($_POST['echo_enabled'] ?? '') === '1' ? 1 : 0;
        foreach (['packet' => self::eligibleAreas(), 'fidonet' => self::eligibleEchoAreas()] as $network => $areas) {
            $current = array_map(static fn(object $row): int => (int) $row->id, $areas);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Accept only digit strings matching the authorized area IDs.
            $present = self::selectedAreas($_POST[$network . '_present'] ?? null, $current);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Accept only digit strings matching the authorized area IDs.
            $approved = self::selectedAreas($_POST[$network . '_approved'] ?? null, $present);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Accept only digit strings matching the authorized area IDs.
            $readOnly = self::selectedAreas($_POST[$network . '_read_only'] ?? null, $present);
            $settings[$network . '_excluded'] = array_values(array_merge(
                array_diff($settings[$network . '_excluded'], $present), array_diff($present, $approved)
            ));
            $settings[$network . '_read_only'] = array_values(array_merge(
                array_diff($settings[$network . '_read_only'], $present), $readOnly
            ));
        }
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    private static function eligibleEchoAreas(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare('SELECT id,area_tag,display_name FROM %i WHERE enabled=1 ORDER BY area_tag', CM_FIDO_EchoMail::areas_table()));
    }

    private static function selectedAreas(mixed $input, array $allowed): array
    {
        $posted = is_array($input) ? $input : [];
        $selected = array_map('intval', array_filter($posted, static fn($value): bool => is_string($value) && ctype_digit($value)));
        return array_values(array_intersect($allowed, $selected));
    }

    public static function render(): void
    {
        $settings = self::settings();
        $status = self::liveStatus();
        echo '<details id="bbs-nntp" class="postbox" style="padding:1rem"><summary><strong>' . esc_html__('NNTP reader', 'anything-goes-bbs') . '</strong></summary>';
        echo '<p>' . esc_html__('Select areas to publish to authenticated newsreaders. Restart the NNTP service after saving.', 'anything-goes-bbs') . '</p>';
        if ($status) {
            /* translators: Configured NNTP listener addresses. */
            echo '<p>' . esc_html(sprintf(__('Worker listening on %s', 'anything-goes-bbs'), implode(', ', (array) ($status['listeners'] ?? [])))) . '</p>';
        } else {
            echo '<p>' . esc_html__('No recent NNTP worker status.', 'anything-goes-bbs') . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_nntp_save">';
        wp_nonce_field('cm_fido_nntp_save');
        foreach (['port' => ['Plain TCP', 'bind'], 'tls_port' => ['Implicit TLS', 'tls_bind']] as $field => [$label, $bind]) {
            echo '<p><label>' . esc_html($label . ' bind address') . ' <input name="' . esc_attr($bind)
                . '" maxlength="45" required value="' . esc_attr($settings[$bind]) . '"></label> ';
            echo '<label>' . esc_html($label . ' port') . ' <input type="number" name="' . esc_attr($field)
                . '" min="0" max="65535" value="' . (int) $settings[$field] . '"></label></p>';
        }
        echo '<p>' . esc_html__('Use 127.0.0.1 for local IPv4, 0.0.0.0 for all IPv4 interfaces, or enter a local IPv4 or IPv6 address. Use 0 as the port to disable a listener. Use TLS for an externally reachable listener. Saving checks local access.', 'anything-goes-bbs') . '</p>';
        foreach (['cert' => 'TLS certificate chain path', 'key' => 'TLS private key path'] as $field => $label) {
            echo '<p><label>' . esc_html($label) . ' <input class="regular-text" name="' . esc_attr($field)
                . '" value="' . esc_attr($settings[$field]) . '"></label></p>';
        }
        self::renderAreas('packet', __('Packet bulletin areas', 'anything-goes-bbs'), $settings, self::eligibleAreas());
        echo '<p><label><input type="checkbox" name="echo_enabled" value="1"' . checked(1, $settings['echo_enabled'], false)
            . '> ' . esc_html__('Enable FidoNet echomail reading', 'anything-goes-bbs') . '</label></p>';
        self::renderAreas('fidonet', __('FidoNet echomail areas', 'anything-goes-bbs'), $settings, self::eligibleEchoAreas());
        submit_button(__('Save NNTP settings', 'anything-goes-bbs'));
        echo '</form></details>';
    }

    private static function renderAreas(string $network, string $label, array $settings, array $areas): void
    {
        echo '<fieldset><legend>' . esc_html($label) . '</legend>';
        foreach ($areas as $area) {
            $id = (int) $area->id;
            echo '<p><strong>' . esc_html($area->area_tag . ' ' . $area->display_name) . '</strong> ';
            echo '<input type="hidden" name="' . esc_attr($network) . '_present[]" value="' . esc_attr((string) $id) . '">';
            echo '<label><input type="checkbox" name="' . esc_attr($network) . '_approved[]" value="' . esc_attr((string) $id) . '"'
                . checked(!in_array($id, $settings[$network . '_excluded'], true), true, false) . '> '
                . esc_html__('Approve for NNTP', 'anything-goes-bbs') . '</label> ';
            echo '<label><input type="checkbox" name="' . esc_attr($network) . '_read_only[]" value="' . esc_attr((string) $id) . '"'
                . checked(in_array($id, $settings[$network . '_read_only'], true), true, false) . '> '
                . esc_html__('Read only (NNTP)', 'anything-goes-bbs') . '</label></p>';
        }
        echo '</fieldset>';
    }

    public static function listeners(array $settings): array
    {
        $listeners = [];
        foreach (['port' => false, 'tls_port' => true] as $field => $tls) {
            $port = (int) $settings[$field];
            if (!$port) {
                continue;
            }
            $bind = $settings[$tls ? 'tls_bind' : 'bind'] ?? ($tls && !empty($settings['remote']) ? '0.0.0.0' : '127.0.0.1');
            $endpoint = self::endpoint($bind, $port);
            $probe = ['0.0.0.0' => '127.0.0.1', '::' => '::1'][$bind] ?? $bind;
            $listeners[] = ['port' => $port, 'bind' => $bind, 'tls' => $tls, 'endpoint' => $endpoint,
                'probe' => self::endpoint($probe, $port), 'label' => $endpoint . ($tls ? ' (TLS)' : '')];
        }
        return $listeners;
    }

    private static function endpoint(string $address, int $port): string
    {
        return (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
    }

    public static function portAccessible(array $listener, array $status): bool
    {
        $port = (int) $listener['port'];
        if ($port < 1 || $port > 65535) {
            return false;
        }
        $socket = @stream_socket_server('tcp://' . $listener['endpoint'], $code, $error);
        if ($socket !== false) {
            try {
                $probe = @stream_socket_client('tcp://' . $listener['probe'], $code, $error, 0.75);
                if ($probe === false) {
                    return false;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the protocol socket opened for this connection.
                fclose($probe);
                return true;
            } finally {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the protocol socket opened for this connection.
                fclose($socket);
            }
        }
        if (!in_array($listener['label'], (array) ($status['listeners'] ?? []), true)) {
            return false;
        }
        // The local status names the exact listener. Check its live greeting
        // before accepting an already occupied port. This probe sends no credentials.
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $scheme = $listener['tls'] ? 'tls://' : 'tcp://';
        $probe = @stream_socket_client($scheme . $listener['probe'], $code, $error, 0.75, STREAM_CLIENT_CONNECT, $context);
        if ($probe === false) {
            return false;
        }
        try {
            stream_set_timeout($probe, 1);
            $greeting = @fgets($probe, 128);
            return in_array($greeting, ["201 Packet NNTP reader ready\r\n", "200 Packet NNTP reader ready\r\n"], true);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the protocol socket opened for this connection.
            fclose($probe);
        }
    }

    private static function liveStatus(): array
    {
        $path = self::statusPath();
        if (!is_file($path) || is_link($path)) {
            return [];
        }
        $json = @file_get_contents($path, false, null, 0, 4096);
        $status = is_string($json) ? (array) json_decode($json, true) : [];
        return (int) ($status['at'] ?? 0) >= time() - 90 ? $status : [];
    }

    public static function statusPath(): string
    {
        return '/var/lib/cm-fido-nntp/status.json';
    }
}
