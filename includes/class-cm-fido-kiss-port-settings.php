<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-js8-relay.php';
require_once __DIR__ . '/class-cm-fido-kiss-port-status.php';
require_once __DIR__ . '/class-cm-fido-rf-beacon.php';
require_once __DIR__ . '/class-cm-fido-js8-radio-control.php';
require_once __DIR__ . '/class-cm-fido-js8-rig-health.php';
require_once __DIR__ . '/class-cm-fido-js8-response-ownership.php';
require_once __DIR__ . '/class-cm-fido-js8-microblog.php';
require_once __DIR__ . '/class-cm-fido-js8-group-mail.php';

/** Persistent configuration for TCP radio ports. */
final class CM_FIDO_KISS_Port_Settings
{
    public const OPTION_NAME = 'cm_fido_kiss_ports';
    private const ACTION = 'cm_fido_save_kiss_port';

    public static function init(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_action('admin_post_cm_fido_js8_weather_file', [self::class, 'saveWeatherFile']);
        add_action('admin_post_cm_fido_kiss_recovery', [self::class, 'recovery']);
        add_action('admin_post_cm_fido_rf_beacon', [self::class, 'send_beacon']);
        add_action('admin_post_cm_fido_js8_tx_queue', [self::class, 'txQueue']);
        add_action('admin_post_cm_fido_js8_radio_control', [self::class, 'radioControl']);
    }

    public static function ports(): array
    {
        $ports = get_option(self::OPTION_NAME, []);
        if (!is_array($ports)) {
            return [];
        }
        ksort($ports, SORT_NUMERIC);
        return $ports;
    }

    /** Update only the JS8Modem-owned list under the same lock as port-card saves. */
    public static function changeModemGroups(int $number, array $request, array $command): string
    {
        global $wpdb;
        $lock = 'cm_fido_radio_ports_' . md5($wpdb->options);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
            return 'Radio port settings are busy; try again';
        }
        try {
            wp_cache_delete(self::OPTION_NAME, 'options');
            wp_cache_delete('notoptions', 'options');
            $ports = self::ports();
            $card = $ports[$number] ?? [];
            if (($card['driver'] ?? '') !== 'js8modem'
                || CM_FIDO_JS8_Radio_Control::authorize($request, $number, $card, time()) !== $command) {
                return 'Port or authorization changed; no groups changed';
            }
            $groups = CM_FIDO_JS8_Groups::subscriptions($card['js8_modem_groups'] ?? []);
            if ($groups === null || count($groups) > 16) {
                return 'Saved JS8Modem group list is invalid; no groups changed';
            }
            $action = $command['action'];
            if ($action === 'groups') {
                return 'BBS JS8Modem groups: ' . ($groups ? implode(' ', $groups) : '(none)');
            }
            if ($action === 'add_group') {
                $group = $command['args']['GROUP'];
                if (!in_array($group, $groups, true)) {
                    if (count($groups) >= 16) { return 'Group limit reached; no groups changed'; }
                    $groups[] = $group;
                }
            } elseif ($action === 'remove_group') {
                $groups = array_values(array_diff($groups, [$command['args']['GROUP']]));
            } elseif ($action === 'set_groups') {
                $groups = $command['args']['GROUPS'];
                foreach ($groups as $group) {
                    if (!CM_FIDO_JS8_Groups::subscribable($group)) {
                        return 'Reserved or invalid group; no groups changed';
                    }
                }
            } else {
                return 'Unsupported group command';
            }
            $previous = $card['js8_modem_groups'] ?? [];
            $ports[$number]['js8_modem_groups'] = $groups;
            if ($groups !== $previous && !update_option(self::OPTION_NAME, $ports, false)) {
                return 'Unable to save JS8Modem groups; no change confirmed';
            }
            return 'BBS JS8Modem groups saved: ' . ($groups ? implode(' ', $groups) : '(none)');
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function stateDirectory(): string
    {
        return defined('CM_FIDO_KISS_STATE_DIR') ? (string) CM_FIDO_KISS_STATE_DIR : '/var/lib/cm-fido-kiss';
    }

    public static function liveStatus(): array
    {
        return self::readStatus(self::js8StateDirectory()) + self::readStatus(self::varaStateDirectory()) + self::readStatus(self::stateDirectory());
    }

    public static function js8StateDirectory(): string
    {
        return defined('CM_FIDO_JS8_STATE_DIR') ? (string) CM_FIDO_JS8_STATE_DIR : '/var/lib/cm-fido-js8';
    }

    public static function varaStateDirectory(): string
    {
        return defined('CM_FIDO_VARA_STATE_DIR') ? (string) CM_FIDO_VARA_STATE_DIR : '/var/lib/cm-fido-vara';
    }

    public static function varaSocketPath(int $port): string
    {
        return '/run/cm-fido-vara/port-' . $port . '.sock';
    }

    private static function readStatus(string $directory): array
    {
        $path = $directory . '/status.json';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded private local worker snapshot.
        $contents = @file_get_contents($path, false, null, 0, 524288);
        $snapshot = is_string($contents) ? json_decode($contents, true) : null;
        $updated = is_array($snapshot) && is_string($snapshot['updated_at'] ?? null) ? strtotime($snapshot['updated_at']) : false;
        if ($updated === false || $updated < time() - 10 || empty($snapshot['running']) || !is_array($snapshot['ports'] ?? null)) {
            return [];
        }
        return array_column(array_filter($snapshot['ports'], 'is_array'), null, 'port');
    }

    public static function numberFields(): array
    {
        return [
            'portnum' => ['PORTNUM', 3, 255, 3, 1, __('Unique logical packet port. Ports 1 and 2 are reserved.', 'anything-goes-bbs')],
            'tcpport' => ['TCPPORT', 1, 65535, 8001, 1, __('TCP listener for the selected driver.', 'anything-goes-bbs')],
            'channel' => ['CHANNEL', 0, 15, 0, 1, __('Zero-based channel on the selected listener. KISS A=0, B=1, C=2. For AGWPE, use the radio port index.', 'anything-goes-bbs')],
            'paclen' => ['PACLEN', 1, 255, 80, 1, __('AX.25 information payload size in bytes.', 'anything-goes-bbs')],
            'maxframe' => ['MAXFRAME', 1, 7, 6, 1, __('Outstanding I-frames in a modulo-8 link.', 'anything-goes-bbs')],
            'frack' => ['FRACK', 1, 6553500, 10000, 1, __('AX.25 acknowledgment timeout in milliseconds.', 'anything-goes-bbs')],
            'resptime' => ['RESPTIME', 0, 6553500, 3000, 1, __('AX.25 delayed acknowledgment interval in milliseconds. Zero means immediate.', 'anything-goes-bbs')],
            'retries' => ['RETRIES', 0, 255, 5, 1, __('AX.25 retransmission limit.', 'anything-goes-bbs')],
            'txdelay' => ['TXDELAY', 0, 2550, 100, 10, __('Radio key-up lead time in milliseconds.', 'anything-goes-bbs')],
            'txtail' => ['TXTAIL', 0, 2550, 100, 10, __('Radio transmit tail in milliseconds.', 'anything-goes-bbs')],
            'slottime' => ['SLOTTIME', 0, 2550, 100, 10, __('Channel access slot interval in milliseconds.', 'anything-goes-bbs')],
            'persist' => ['PERSIST', 0, 255, 64, 1, __('Radio channel access persistence byte.', 'anything-goes-bbs')],
            'quality' => ['QUALITY', 0, 255, 0, 1, __('NET/ROM link quality on KISS. Zero disables NET/ROM on this port.', 'anything-goes-bbs')],
            'digiport' => ['DIGIPORT', 0, 255, 0, 1, __('Zero uses the receiving radio port. Otherwise select another enabled transmit-capable radio port.', 'anything-goes-bbs')],
        ];
    }

    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
    }

    private static function integer($value, int $min, int $max): ?int
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value)) {
            return null;
        }
        $number = (int) $value;
        return $number >= $min && $number <= $max ? $number : null;
    }

    public static function endpoint(string $value): ?string
    {
        if (substr($value, 0, 1) === '[' && substr($value, -1) === ']') {
            $address = substr($value, 1, -1);
            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? null : inet_ntop(inet_pton($address));
        }
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return inet_ntop(inet_pton($value));
        }
        $hostname = strtolower(substr($value, -1) === '.' ? substr($value, 0, -1) : $value);
        if ($hostname === '' || strlen($hostname) > 253 || preg_match('/^[0-9.]+$/D', $hostname)) {
            return null;
        }
        return filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false ? null : $hostname;
    }

    /** @return array|WP_Error */
    private static function sanitize(array $input, array $prior = [], array &$warnings = [], array $others = [])
    {
        if (!in_array($prior['driver'] ?? '', ['js8', 'js8net', 'js8modem'], true)) {
            $prior = [];
        }
        $driver = $input['driver'] ?? 'kiss';
        if (!in_array($driver, ['kiss', 'agw', 'vara', 'js8', 'js8net', 'js8modem'], true)) {
            return new WP_Error('bad_driver', __('Select a supported radio port driver.', 'anything-goes-bbs'));
        }
        $port = ['mheard' => (int) in_array($driver, ['kiss', 'agw'], true), 'driver' => $driver];
        if (in_array($driver, CM_FIDO_Radio_Archive::DRIVERS, true)) {
            $days = self::integer($input['radio_log_days'] ?? '365', 0, 3650);
            if ($days === null) {
                $message = __('Enter 0 to 3650 archive retention days (0 for indefinite retention).', 'anything-goes-bbs');
                if (!in_array($driver, ['js8', 'js8modem'], true)) {
                    return new WP_Error('bad_radio_log_days', $message);
                }
                $warnings[] = $message;
                $days = $prior['radio_log_days'] ?? 365;
            }
            $logging = ['driver' => $driver, 'radio_log_days' => $days];
            foreach (['radio_log_enabled', 'radio_log_rx', 'radio_log_tx', 'radio_log_overheard', 'radio_log_content', 'radio_log_events'] as $field) {
                $logging[$field] = self::text($input, $field) === '1';
            }
            $port += CM_FIDO_Radio_Archive::policy($logging);
        }
        if (in_array($driver, ['js8', 'js8modem'], true)) {
            // BBS-owned JS8Modem groups survive card saves and conversions among JS8 drivers.
            $port['js8_modem_groups'] = $prior['js8_modem_groups'] ?? [];
            $recoveryMinutes = self::integer($input['js8_recovery_minutes'] ?? (string) ($prior['js8_recovery_minutes'] ?? 5), 1, 1440);
            if ($recoveryMinutes === null) {
                $warnings[] = __('JS8Modem recovery delay must be 1–1440 minutes.', 'anything-goes-bbs');
                $recoveryMinutes = $prior['js8_recovery_minutes'] ?? 5;
            }
            $port['js8_recovery_minutes'] = $recoveryMinutes;
            $ackMinutes = self::integer($input['js8_ack_window_minutes'] ?? (string) ($prior['js8_ack_window_minutes'] ?? 3), 1, 60);
            if ($ackMinutes === null) {
                $warnings[] = __('ACK observation period must be 1–60 minutes.', 'anything-goes-bbs');
                $ackMinutes = $prior['js8_ack_window_minutes'] ?? 3;
            }
            $port['js8_ack_window_minutes'] = $ackMinutes;
            $limits = [
                'js8_heartbeat_interval'=>[0, 1440, 0, __('Heartbeat interval must be 0–1440 minutes.', 'anything-goes-bbs')],
                'js8_history_hours'=>[1, 168, 24, __('Activity retention must be 1–168 hours.', 'anything-goes-bbs')],
                'js8_rx_protection_slots'=>[1, 12, 6, __('Receive protection must be 1–12 slots.', 'anything-goes-bbs')],
                'js8_tune_seconds'=>[5, 30, 20, __('TUNE timeout must be 5–30 seconds.', 'anything-goes-bbs')],
                'js8_guest_days'=>[1, 30, 7, __('Guest mailbox retention must be 1–30 days.', 'anything-goes-bbs')],
                'js8_guest_limit'=>[1, 100, 20, __('Guest mailbox limit must be 1–100 messages per callsign.', 'anything-goes-bbs')],
            ];
            foreach ($limits as $field => [$min, $max, $default, $message]) {
                $value = self::integer($input[$field] ?? (string) $default, $min, $max);
                if ($value === null) {
                    $warnings[] = $message;
                    $value = $prior[$field] ?? $default;
                }
                $port[$field] = $value;
            }
            $port['js8_rx_protection'] = self::text($input, 'js8_rx_protection') !== '0';
            $group = CM_FIDO_JS8_Microblog::group(self::text($input, 'js8_microblog_group') ?: CM_FIDO_JS8_Microblog::GROUP);
            if ($group === null || (isset($input['js8_microblog_group']) && !is_string($input['js8_microblog_group']))) {
                $warnings[] = __('Enter a valid JS8 microblog group, such as @BLOG.', 'anything-goes-bbs');
                $group = $prior['js8_microblog_group'] ?? CM_FIDO_JS8_Microblog::GROUP;
            }
            foreach (['js8_group_mail','js8_repost','js8_origin','js8_relay'] as $section) {
                if (isset($input[$section]) && !is_array($input[$section])) {
                    /* translators: %s: settings section. */
                    $warnings[] = sprintf(__('Invalid %s settings. Previous values retained.', 'anything-goes-bbs'), $section);
                    if (isset($prior[$section])) {
                        $port[$section] = $prior[$section];
                    }
                    unset($input[$section]);
                }
            }
            $groups = $input['js8_group_mail'] ?? [];
            $port['js8_group_mail'] ??= CM_FIDO_JS8_Group_Mail::settings($groups);
            if ($port['js8_group_mail'] === null) {
                $warnings[] = __('Group mail rules need a unique group, senders and up to 50 ID:callsign pairs per line. Previous rules retained.', 'anything-goes-bbs');
                $port['js8_group_mail'] = $prior['js8_group_mail'] ?? CM_FIDO_JS8_Group_Mail::settings([]);
                if (empty($groups['enabled'])) {
                    $port['js8_group_mail']['enabled'] = false;
                }
            }
            $port['js8_repost'] ??= CM_FIDO_JS8_Repost::settings($input['js8_repost'] ?? [], $prior['js8_repost'] ?? [], $warnings);
            $port['js8_microblog_group'] = $group;
            $port['js8_microblog_receive'] = self::text($input, 'js8_microblog_receive') === '1';
            foreach (['announce', 'direct_reply', 'group_reply', 'share_other'] as $blogFlag) {
                $port['js8_microblog_' . $blogFlag] = self::text($input, 'js8_microblog_' . $blogFlag) === '1';
            }
            $presets = array_key_exists('js8_band_presets', $input)
                ? (is_string($input['js8_band_presets']) ? CM_FIDO_JS8_Radio_Control::parsePresets($input['js8_band_presets']) : null) : CM_FIDO_JS8_Radio_Control::PRESETS;
            if ($presets === null) {
                $warnings[] = __('Use valid JS8 band=Hz presets, one per line.', 'anything-goes-bbs');
                $presets = $prior['js8_band_presets'] ?? CM_FIDO_JS8_Radio_Control::PRESETS;
            }
            $port['js8_band_presets'] = $presets;
            $port['js8_console_local_time'] = self::text($input, 'js8_console_local_time') === '1';
            foreach (CM_FIDO_JS8_Allcall::SWITCHES as $key => $label) {
                $port[$key] = CM_FIDO_JS8_Allcall::enabled($input + $prior, $key);
            }
            foreach (CM_FIDO_JS8_Allcall::MINUTES as $key => $label) {
                $value = self::integer($input[$key] ?? (string)($prior[$key] ?? 30), 1, 1440);
                if ($value === null) {
                    $warnings[] = $label . ' must be between 1 and 1440. Previous value retained.';
                }
                $port[$key] = $value ?? CM_FIDO_JS8_Allcall::minutes($prior, $key);
            }
            $port['js8_auto_reply'] = self::text($input, 'js8_auto_reply') === '1';
            $port['js8_auto_query_reply'] = !empty($input['js8_auto_query_reply']);
            $port['js8_weather_reply'] = !empty($input['js8_weather_reply']);
            $port['js8_weather_location'] = trim(substr((string) preg_replace('/[^A-Z0-9 ,.-]/', '',
                strtoupper(self::text($input, 'js8_weather_location'))), 0, 24));
            $port['js8_mail'] = !empty($input['js8_mail']);
            $port['js8_auto_pickup'] = !empty($input['js8_auto_pickup']);
            $port['js8_mail_ack'] = !empty($input['js8_mail_ack']);
            foreach (['js8_station_info', 'js8_station_status'] as $field) {
                $port[$field] = is_string($input[$field] ?? null) ? substr(sanitize_text_field($input[$field]), 0, 120) : '';
            }
            $port['js8_origin'] ??= CM_FIDO_JS8_Origin::settings($input['js8_origin'] ?? [], $prior['js8_origin'] ?? [], $warnings);
            $relay = $input['js8_relay'] ?? [];
            $owner = $input['js8_response_owner'] ?? 'conservative';
            if (!in_array($owner, ['conservative', 'bbs', 'native'], true)) {
                $warnings[] = __('Select a valid automatic response owner.', 'anything-goes-bbs');
                $owner = $prior['js8_response_owner'] ?? 'conservative';
            }
            $port['js8_response_owner'] = $owner;
            $confirmation = self::text($input, 'js8_response_confirmation');
            $listenOnly = self::text($input, 'js8_listen_only') !== '0';
            $input = array_intersect_key($input, array_flip(['enabled', 'host', 'id', 'portnum', 'js8_tcpport']));
            $input['tcpport'] = $input['js8_tcpport'] ?? '2242';
            $input['listen_only'] = $listenOnly ? '1' : '0';
            $input['digiflag'] = '0';
            $input += array_map(static fn(array $field): string => (string) $field[3],
                array_diff_key(self::numberFields(), array_flip(['portnum', 'tcpport'])));
        }
        if ($driver === 'js8net') {
            // Retain the saved service policy even while modem-specific actions are unavailable.
            // Values come from the previous validated card, not hidden unvalidated form fields.
            foreach ($prior as $key => $value) {
                if (str_starts_with((string) $key, 'js8_') && $key !== 'js8_response_confirmation') {
                    $port[$key] = $value;
                }
            }
            $port['js8_saved_listen_only'] = in_array($prior['driver'] ?? '', ['js8', 'js8modem'], true)
                ? (bool) ($prior['listen_only'] ?? true) : (bool) ($prior['js8_saved_listen_only'] ?? true);
            // Only passive options are editable while JS8Net is receive-only.
            if (isset($input['js8net_passive_present'])) {
                foreach (['js8_history_hours' => [1,168,24], 'js8_rx_protection_slots' => [1,12,6]] as $key => [$min,$max,$default]) {
                    $value = self::integer($input['js8net_' . $key] ?? '', $min, $max);
                    if ($value === null) {
                        $warnings[] = __('Invalid JS8Net receive limit; previous value retained.', 'anything-goes-bbs');
                    }
                    $port[$key] = $value ?? $prior[$key] ?? $default;
                }
                foreach (['js8_console_local_time', 'js8_rx_protection'] as $key) {
                    $port[$key] = self::text($input, 'js8net_' . $key) === '1';
                }
            }
            $input = array_intersect_key($input, array_flip(['enabled', 'host', 'id', 'portnum', 'js8net_tcpport']));
            $input['tcpport'] = $input['js8net_tcpport'] ?? '';
            $input['listen_only'] = '1';
            $input['digiflag'] = '0';
            $input += array_map(static fn(array $field): string => (string) $field[3],
                array_diff_key(self::numberFields(), array_flip(['portnum', 'tcpport'])));
        }
        if ($driver === 'vara') {
            $input['tcpport'] = $input['vara_tcpport'] ?? $input['tcpport'] ?? '8300';
            $input = array_replace($input, array_map(
                static fn(array $field): string => (string) $field[3],
                array_diff_key(self::numberFields(), array_flip(['portnum', 'tcpport']))
            ));
            $input['digiflag'] = '0';
            $input['unproto'] = '';
            foreach (['apply_kiss_settings', 'fulldup', 'enable_unproto', 'enable_digipeating', 'beacon_mail', 'beacon_id', 'id_interval'] as $key) {
                unset($input[$key]);
            }
            $call = strtoupper(self::text($input, 'vara_call'));
            $bandwidth = self::integer($input['vara_bandwidth'] ?? null, 500, 2750);
            $interlock = self::integer($input['vara_interlock'] ?? null, 1, 255);
            if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $call)
                || !in_array($bandwidth, [500, 2300, 2750], true) || $interlock === null) {
                return new WP_Error('bad_vara', __('Enter a valid VARA callsign, bandwidth, and radio interlock group.', 'anything-goes-bbs'));
            }
            $port += ['vara_call' => $call, 'vara_bandwidth' => $bandwidth, 'vara_interlock' => $interlock,
                'vara_inbound' => self::text($input, 'vara_inbound') === '1' && self::text($input, 'listen_only') !== '1'];
        }
        foreach (self::numberFields() as $key => [$label, $min, $max, $default, $step]) {
            $max = $driver === 'vara' && $key === 'tcpport' ? 65534 : $max;
            $value = self::integer($input[$key] ?? null, $min, $max);
            if ($value === null || $value % $step !== 0) {
                $message = sprintf(
                    /* translators: 1: field name. 2: minimum. 3: maximum. 4: increment. */
                    __('%1$s must be between %2$d and %3$d in increments of %4$d.', 'anything-goes-bbs'),
                    $label, $min, $max, $step
                );
                if (!in_array($driver, ['js8', 'js8modem'], true) || !isset($prior[$key])) {
                    return new WP_Error('bad_number', $message);
                }
                $warnings[] = $message;
                $value = $prior[$key];
            }
            $port[$key] = $value;
        }
        $address = self::endpoint(self::text($input, 'host'));
        if ($address === null) {
            $message = __('Enter a DNS hostname, IPv4 address, or IPv6 address for the modem.', 'anything-goes-bbs');
            if (!in_array($driver, ['js8', 'js8modem'], true) || !isset($prior['host'])) {
                return new WP_Error('bad_host', $message);
            }
            $warnings[] = $message;
            $address = $prior['host'];
        }
        $port['host'] = $address;
        $label = sanitize_text_field(self::text($input, 'id'));
        $port['id'] = wp_html_excerpt($label, 80);

        foreach (['enabled', 'listen_only', 'apply_kiss_settings', 'fulldup', 'enable_unproto', 'enable_digipeating', 'beacon_mail'] as $key) {
            $port[$key] = self::text($input, $key) === '1' ? 1 : 0;
        }
        if ($driver==='kiss') {
            $neighbours=preg_split('/[\s,]+/',strtoupper(trim(self::text($input,'netrom_peers'))),-1,PREG_SPLIT_NO_EMPTY);
            $peers=[];
            foreach ($neighbours as $peer) {
                if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D',$peer)) {
                    return new WP_Error('bad_netrom_neighbour',__('Use valid AX.25 callsigns for NET/ROM neighbours.', 'anything-goes-bbs'));
                }
                $peers[]=preg_replace('/-0$/D','',$peer);
            }
            $port['netrom_peers']=array_values(array_unique($peers));
            $port['netrom_advertise']=self::integer($input['netrom_advertise'] ?? '25',0,25);
            if ($port['netrom_advertise']===null) {
                return new WP_Error('bad_netrom_limit',__('Advertise between 0 and 25 learned NET/ROM routes.', 'anything-goes-bbs'));
            }
            if (count($port['netrom_peers'])>8 || ($port['netrom_peers'] && $port['quality']>0 && $port['paclen']<40)) {
                return new WP_Error('bad_netrom_port',__('NET/ROM supports up to eight neighbours and requires PACLEN of at least 40.', 'anything-goes-bbs'));
            }
        }
        if ($driver !== 'vara') {
            $port['beacon_id'] = self::text($input, 'beacon_id') === '1' ? 1 : 0;
            $interval = $input['id_interval'] ?? '';
            $port['id_interval'] = $interval === '' ? null : self::integer($interval, 0, 1440);
            if ($interval !== '' && $port['id_interval'] === null) {
                return new WP_Error('bad_id_interval', __('Leave the station ID interval blank to inherit IDINTERVAL, or enter 0 to 1440 minutes.', 'anything-goes-bbs'));
            }
        }
        $digiflag = self::text($input, 'digiflag');
        if (!in_array($digiflag, ['0', '1', '-1'], true) || $port['digiport'] === 2 || $port['digiport'] === $port['portnum']
            || ($port['enable_digipeating'] && $port['digiport'] === 1)) {
            return new WP_Error('bad_digipeat', __('Use a valid digipeating mode and DIGIPORT 0 for this port or another radio port.', 'anything-goes-bbs'));
        }
        $port['digiflag'] = (int) $digiflag;

        $path = self::parseUnproto(self::text($input, 'unproto'));
        if ($path === null) {
            return new WP_Error('bad_unproto', __('UNPROTO accepts a destination callsign and up to eight comma-separated digipeater callsigns.', 'anything-goes-bbs'));
        }
        if ($driver === 'js8') {
            // Resolve conflicts before validating the attestation against the final endpoint.
            if ($prior && isset($others[$port['portnum']])) {
                $warnings[] = __('Logical port already in use. Port number unchanged.', 'anything-goes-bbs');
                $port['portnum'] = $prior['portnum'];
            }
            foreach ($others as $existing) {
                if ($prior && ($existing['driver'] ?? '') === 'js8' && $existing['host'] === $port['host']
                    && $existing['tcpport'] === $port['tcpport'] && $existing['channel'] === $port['channel']) {
                    $warnings[] = __('JS8Call endpoint already in use. Previous host and TCP port retained.', 'anything-goes-bbs');
                    $port['host'] = $prior['host'];
                    $port['tcpport'] = $prior['tcpport'];
                    break;
                }
            }
            $binding = self::responseBinding($port);
            if ($binding !== '' && $confirmation !== '' && hash_equals($binding, $confirmation)) {
                // Save the attestation independently without granting BBS ownership.
                $port['js8_response_confirmation'] = $binding;
            } elseif ($owner === 'bbs') {
                $port['js8_response_owner'] = ($prior['js8_response_owner'] ?? '') === 'native' ? 'native' : 'conservative';
                $warnings[] = __('BBS managed was not enabled. Reopen this port and confirm the local-only JS8Call allowlist and disabled native HB controls.', 'anything-goes-bbs');
            } elseif ($confirmation !== '') {
                $warnings[] = __('The endpoint or station changed. Recheck the JS8Call confirmation on the saved card.', 'anything-goes-bbs');
            }
            $confirmed = $port['js8_response_owner'] === 'bbs' && isset($port['js8_response_confirmation']);
            if (isset($port['js8_relay'])) {
                // Even a retained relay policy must honor a change of ownership.
                $relay = array_map(static fn($v) => is_scalar($v) ? (string) $v : '', $port['js8_relay']);
                $relay['rules'] = implode("\n", array_keys($port['js8_relay']['blocked'] ?? []));
            }
            $port['js8_relay'] = CM_FIDO_JS8_Relay::settings($relay, $prior['js8_relay'] ?? [], $warnings, $confirmed);
            if (!$confirmed && $owner === 'bbs' && isset($prior['js8_restore_owner'])) {
                $port['js8_restore_owner']='bbs';
                if (isset($prior['js8_restore_relay'])) { $port['js8_restore_relay']=$prior['js8_restore_relay']; }
            }
        }
        if ($driver === 'js8modem') {
            if (!in_array($port['host'], ['127.0.0.1','::1'], true)) {
                return new WP_Error('bad_host', __('JS8Modem requires a loopback SSH tunnel endpoint.', 'anything-goes-bbs'));
            }
            foreach ($others as $existing) {
                if (($existing['driver'] ?? '') === 'js8modem' && $existing['host'] === $port['host'] && $existing['tcpport'] === $port['tcpport']) {
                    return new WP_Error('duplicate_endpoint', __('JS8Modem endpoint already in use.', 'anything-goes-bbs'));
                }
            }
            if (in_array($prior['driver'] ?? '', ['js8','js8net'], true)) {
                foreach ($prior as $key => $value) {
                    if ((str_starts_with((string)$key, 'js8_') || str_starts_with((string)$key, 'radio_log_')) && $key !== 'js8_response_confirmation') { $port[$key]=$value; }
                }
                $port['listen_only']=(int)($prior['js8_saved_listen_only'] ?? $prior['listen_only'] ?? true);
                if (isset($prior['js8_restore_relay'])) { $port['js8_relay']=$prior['js8_restore_relay']; }
            } else {
                $relay['native_off']='1'; // JS8Modem does not implement native relaying.
                $port['js8_relay']=CM_FIDO_JS8_Relay::settings($relay, $prior['js8_relay'] ?? [], $warnings, true);
            }
            if (isset($port['js8_relay'])) { $port['js8_relay']['native_off']=true; }
            unset($port['js8_response_confirmation'], $port['js8_saved_listen_only']);
        }
        $port['unproto'] = implode(',', $path);
        if ($driver === 'js8net' && in_array($prior['driver'] ?? '', ['js8', 'js8modem'], true)) {
            foreach ($prior as $key => $value) {
                if (str_starts_with((string)$key, 'radio_log_')) { $port[$key]=$value; }
            }
        }
        if ($driver === 'js8' && in_array($prior['driver'] ?? '', ['js8net','js8modem'], true)) {
            foreach ($prior as $key => $value) {
                if ((str_starts_with((string)$key, 'js8_') || str_starts_with((string)$key, 'radio_log_'))
                    && !in_array($key, ['js8_response_confirmation','js8_saved_listen_only'], true)) { $port[$key]=$value; }
            }
            $port['listen_only']=(int)($prior['js8_saved_listen_only'] ?? $prior['listen_only'] ?? true);
            unset($port['js8_response_confirmation']);
            if (($port['js8_response_owner'] ?? '') === 'bbs') {
                $port['js8_restore_owner']='bbs';
                $port['js8_response_owner']='conservative';
                $warnings[] = __('Saved BBS ownership and inbound relay preferences require confirmation on the returned JS8Call card. Reopen and confirm the new endpoint.', 'anything-goes-bbs');
            }
            if (isset($port['js8_relay'])) {
                $port['js8_restore_relay']=$port['js8_relay'];
                foreach (['from','forward','return_ack','delayed','native_off'] as $key) { $port['js8_relay'][$key]=false; }
            }
        }
        return $port;
    }

    public static function parseUnproto(string $text): ?array
    {
        $text = strtoupper(trim($text));
        $path = $text === '' ? [] : array_map('trim', explode(',', $text));
        if (count($path) > 9 || preg_grep('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $path, PREG_GREP_INVERT)) {
            return null;
        }
        return array_map(static fn(string $call): string => preg_replace('/-0$/D', '', $call), $path);
    }

    public static function save(): void
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!current_user_can('manage_options') || empty($system['enable_packet_mail'])) {
            wp_die(esc_html__('You do not have permission to configure radio ports.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The existing port must pass the bounded integer validator.
        $original = self::integer($_POST['original_port'] ?? null, 0, 255);
        global $wpdb;
        $lock = 'cm_fido_radio_ports_' . md5($wpdb->options);
        // Serialize changes to the shared logical port registry.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks are scoped to the current database connection.
            self::redirect(__('Radio port settings are busy. Try saving again.', 'anything-goes-bbs'));
        }
        register_shutdown_function(static function () use ($wpdb, $lock): void {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks are scoped to the current database connection.
        });
        wp_cache_delete(self::OPTION_NAME, 'options');
        wp_cache_delete('notoptions', 'options');
        $ports = self::ports();
        $previous = $ports;
        if ($original === null || ($original !== 0 && !isset($ports[$original]))) {
            self::redirect(__('This radio port is no longer available. Reload the settings and try again.', 'anything-goes-bbs'));
        }
        if (isset($_POST['remove_kiss_port']) && $original !== 0) {
            unset($ports[$original]);
        } else {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
            $input = isset($_POST['kiss_port']) && is_array($_POST['kiss_port']) ? wp_unslash($_POST['kiss_port']) : [];
            $warnings = [];
            $port = self::sanitize($input, $ports[$original] ?? [], $warnings, array_diff_key($ports, [$original=>true]));
            if (is_wp_error($port)) {
                self::redirect($port->get_error_message());
            }
            $number = $port['portnum'];
            unset($ports[$original]);
            if (isset($ports[$number])) {
                self::redirect(__('That logical port number is already in use.', 'anything-goes-bbs'), $port, $original);
            }
            foreach ($ports as $existing) {
                if (($existing['driver'] ?? 'kiss') === $port['driver'] && $existing['host'] === $port['host']
                    && (($port['driver'] === 'vara' && abs($existing['tcpport'] - $port['tcpport']) <= 1)
                        || ($existing['tcpport'] === $port['tcpport'] && $existing['channel'] === $port['channel']))) {
                    self::redirect(__('That modem endpoint overlaps with another port using this driver.', 'anything-goes-bbs'), $port, $original);
                }
            }
            $ports[$number] = $port;
        }
        ksort($ports, SORT_NUMERIC);
        if ($ports !== $previous && !update_option(self::OPTION_NAME, $ports, false)) {
            self::redirect(__('The Radio port settings could not be saved.', 'anything-goes-bbs'));
        }
        if (!empty($warnings)) {
            self::redirect('', [], $number, $warnings);
        }
        self::redirect();
    }

    private static function redirect(string $error = '', array $draft = [], int $original = 0, array $warnings = []): void
    {
        set_transient('cm_fido_kiss_notice_' . get_current_user_id(), ['error' => $error, 'draft' => $draft, 'original' => $original, 'warnings'=>$warnings], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PORTS_PAGE_SLUG . '#cm-fido-kiss-ports'));
        exit;
    }

    public static function saveWeatherFile(): void
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!current_user_can('manage_options') || empty($system['enable_packet_mail'])) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_js8_weather_file');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the exact local path without rewriting it.
        $path = isset($_POST['weather_file']) && is_string($_POST['weather_file']) ? trim(wp_unslash($_POST['weather_file'])) : null;
        if ($path === null || !CM_FIDO_APRS::validWeatherPath($path)) {
            self::redirect(__('Enter an absolute local weather file path of up to 512 bytes.', 'anything-goes-bbs'));
        }
        $settings = CM_FIDO_APRS::settings();
        if ($path === '' && (!empty($settings['weather_enabled']) || !empty($settings['is_weather_enabled']))) {
            self::redirect(__('The enabled APRS weather beacon requires a weather file.', 'anything-goes-bbs'));
        }
        if ($path !== $settings['weather_file']) {
            $settings['weather_file'] = $path;
            if (!update_option(CM_FIDO_APRS::OPTION_NAME, $settings, false)
                && CM_FIDO_APRS::settings()['weather_file'] !== $path) {
                self::redirect(__('The weather file path could not be saved. Check the APRS weather settings.', 'anything-goes-bbs'));
            }
        }
        self::redirect();
    }

    public static function send_beacon(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_rf_beacon');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the bounded integer parser can produce a port number.
        $port = self::integer($_POST['beacon_port'] ?? null, 3, 255) ?? 0;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The selected value is validated as an available beacon type.
        $type = is_string($_POST['beacon_type'] ?? null) ? sanitize_key(wp_unslash($_POST['beacon_type'])) : '';
        if (class_exists(CM_FIDO_Services::class) && in_array($type,['heartbeat','position','weather'],true)
            && !CM_FIDO_Services::allows($type==='heartbeat'?'js8':'aprs',get_current_user_id())) {
            wp_die('Transmission disabled for this user.','',['response'=>403]);
        }
        $error = CM_FIDO_RF_Beacon::request($port, $type);
        $return = isset($_POST['return_to_js8_map']) && is_string($_POST['return_to_js8_map'])
            ? sanitize_key(wp_unslash($_POST['return_to_js8_map'])) : '';
        if ($type === 'heartbeat' && $return === '1') {
            set_transient('cm_fido_js8_query_notice_' . get_current_user_id(),
                $error ?? __('JS8 heartbeat request queued for the radio worker.', 'anything-goes-bbs'), MINUTE_IN_SECONDS);
            wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/js8map/'), 303);
            exit;
        }
        set_transient('cm_fido_rf_beacon_notice_' . get_current_user_id(),
            ['error' => $error !== null, 'message' => $error ?? __('Beacon request queued for the radio worker.', 'anything-goes-bbs')],
            MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PORTS_PAGE_SLUG . '#cm-fido-kiss-ports'));
        exit;
    }

    public static function txQueue(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response'=>403]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Bounded integer.
        $port = self::integer($_POST['queue_port'] ?? null, 3, 255) ?? 0;
        check_admin_referer('cm_fido_js8_tx_queue_' . $port, '_js8_queue_nonce_' . $port);
        $action = isset($_POST['queue_action']) && is_string($_POST['queue_action'])
            ? sanitize_text_field(wp_unslash($_POST['queue_action'])) : '';
        $user = get_current_user_id();
        $message = CM_FIDO_JS8_Tx_Queue::control($user, $port, $action);
        set_transient('cm_fido_js8_queue_notice_' . $user, $message, MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PORTS_PAGE_SLUG . '#js8-tx-queue'), 303);
        exit;
    }

    public static function radioControl(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response'=>403]);
        }
        check_admin_referer('cm_fido_js8_radio_control');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Strict bounded integer parser.
        $port = self::integer($_POST['radio_port'] ?? null, 3, 255) ?? 0;
        $verb = isset($_POST['radio_command']) && is_string($_POST['radio_command']) ? sanitize_text_field(wp_unslash($_POST['radio_command'])) : '';
        $arg = isset($_POST['radio_args']) && is_string($_POST['radio_args']) ? sanitize_text_field(wp_unslash($_POST['radio_args'])) : '';
        $line = isset($_POST['radio_args']) && !is_string($_POST['radio_args']) ? '' : trim($verb . ' ' . $arg);
        $error = CM_FIDO_JS8_Radio_Control::request(get_current_user_id(), $port, $line);
        set_transient('cm_fido_js8_radio_notice_' . get_current_user_id(), ['port'=>$port,
            'error'=>$error !== null, 'message'=>$error ?? __('Radio control queued. Refresh this port after a few seconds to see the modem result.', 'anything-goes-bbs')], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PORTS_PAGE_SLUG . '#cm-fido-js8-radio-' . $port), 303);
        exit;
    }

    public static function render(): void
    {
        $noticeKey = 'cm_fido_kiss_notice_' . get_current_user_id();
        $notice = get_transient($noticeKey);
        if (is_array($notice)) {
            delete_transient($noticeKey);
        }
        $beacon_key = 'cm_fido_rf_beacon_notice_' . get_current_user_id();
        $beacon_notice = get_transient($beacon_key);
        if (is_array($beacon_notice)) {
            delete_transient($beacon_key);
        }
        $ports = self::ports();
        ?>
        <section id="cm-fido-kiss-ports">
            <h2 id="bbs-radio"><?php esc_html_e('Radio Ports', 'anything-goes-bbs'); ?></h2>
            <?php CM_FIDO_JS8_Web::dashboard(); ?>
            <?php if (!empty($notice['warnings'])): ?>
                <div class="notice inline notice-warning">
                    <p><?php esc_html_e('Valid JS8 settings saved. The following settings need attention.', 'anything-goes-bbs'); ?></p>
                    <ul class="ul-disc">
                        <?php foreach ($notice['warnings'] as $warning): ?>
                            <li><?php echo esc_html($warning); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php elseif (is_array($notice)): ?>
                <div class="notice inline <?php echo $notice['error'] === '' ? 'notice-success' : 'notice-error'; ?>">
                    <p><?php echo esc_html($notice['error'] !== '' ? $notice['error'] : __('Radio port settings saved.', 'anything-goes-bbs')); ?></p>
                </div>
            <?php endif; ?>
            <?php if (is_array($beacon_notice)): ?>
                <div class="notice inline <?php echo !empty($beacon_notice['error']) ? 'notice-error' : 'notice-success'; ?>"><p><?php echo esc_html($beacon_notice['message']); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Configure each KISS, BPQtoAGW, VARA HF, or JS8 port as a logical Port 3 or higher. Each worker loads its cards at startup. To schedule direct FBB forwarding on a transmit-capable KISS, BPQtoAGW or VARA HF port, select its logical number at the start of the forwarding partner\'s Connect script.', 'anything-goes-bbs'); ?></p>
            <?php
            $status = self::liveStatus();
            foreach ($ports as $port) {
                $draft = ($notice['original'] ?? null) === $port['portnum'] ? ($notice['draft'] ?? []) : [];
                $partial = !empty($notice['warnings']) && $notice['original'] === $port['portnum'];
                self::renderCard($port, false, $status[$port['portnum']] ?? [], $draft, $partial);
            }
            for ($next = 3; $next <= 255 && isset($ports[$next]); $next++) {
                // Select the first unassigned logical port.
            }
            if ($next <= 255) {
                self::renderCard(['portnum' => $next], true, [], ($notice['original'] ?? null) === 0 ? ($notice['draft'] ?? []) : []);
            }
            ?>
        </section>
        <?php
    }

    private static function responseBinding(array $port): string
    {
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        return CM_FIDO_JS8_Response_Ownership::binding($port, CM_FIDO_JS8_Queries::stationCall($packet),
            (int) ($packet['js8_station_revision'] ?? 0));
    }

    private static function renderCard(array $port, bool $new = false, array $status = [], array $draft = [], bool $partial = false): void
    {
        $original = $new ? 0 : (int) $port['portnum'];
        $prefix = 'cm-fido-kiss-' . $original . '-';
        $port = array_replace($port, $draft);
        $driver = $port['driver'] ?? 'kiss';
        $driverName = match ($driver) {
            'vara' => __('VARA HF', 'anything-goes-bbs'),
            'js8' => __('JS8 (JS8Call TCP)', 'anything-goes-bbs'),
            'js8net' => __('JS8Net (WebSocket)', 'anything-goes-bbs'),
            'js8modem' => __('JS8Modem (authenticated TCP)', 'anything-goes-bbs'),
            'agw' => __('BPQtoAGW', 'anything-goes-bbs'),
            default => __('TCP KISS', 'anything-goes-bbs'),
        };
        /* translators: 1: logical port number. 2: radio port driver. */
        $heading = $new ? __('Add radio port', 'anything-goes-bbs') : sprintf(__('Port %1$d: %2$s', 'anything-goes-bbs'), $original, $driverName);
        if (!$new && $port['id'] !== '') {
            $heading .= ' — ' . $port['id'];
        }
        $radio_notice = get_transient('cm_fido_js8_radio_notice_' . get_current_user_id());
        ?>
        <details id="bbs-port-<?php echo (int) $original; ?>" class="postbox" <?php if ($partial || $draft !== [] || (!$new && is_array($radio_notice) && ($radio_notice['port'] ?? 0) === $original)) { echo 'open'; } ?>>
            <summary class="inside"><?php echo esc_html($heading); ?></summary>
            <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="original_port" value="<?php echo esc_attr((string) $original); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <p><label><input type="checkbox" name="kiss_port[enabled]" value="1" <?php checked(!empty($port['enabled'])); ?>> <?php esc_html_e('Enable this radio port', 'anything-goes-bbs'); ?></label></p>

                <p class="cm-fido-listen-setting"><label><input type="checkbox" name="kiss_port[listen_only]" value="1" <?php checked(!empty($port['listen_only'])); ?>> <?php esc_html_e('Listen only', 'anything-goes-bbs'); ?></label></p>
                <p class="description cm-fido-ax25-settings"><?php esc_html_e('Receive and log AX.25 traffic while suppressing outbound radio frames and modem commands on this channel.', 'anything-goes-bbs'); ?></p>

                <h3><?php esc_html_e('Connection', 'anything-goes-bbs'); ?></h3>
                <p><label for="<?php echo esc_attr($prefix . 'driver'); ?>"><?php esc_html_e('Driver', 'anything-goes-bbs'); ?></label>
                    <select class="cm-fido-radio-driver" id="<?php echo esc_attr($prefix . 'driver'); ?>" name="kiss_port[driver]">
                        <option value="kiss" <?php selected($driver, 'kiss'); ?>><?php esc_html_e('KISS', 'anything-goes-bbs'); ?></option>
                        <option value="agw" <?php selected($driver, 'agw'); ?>><?php esc_html_e('BPQtoAGW (AGWPE TCP)', 'anything-goes-bbs'); ?></option>
                        <option value="js8" <?php selected($driver, 'js8'); ?>><?php esc_html_e('JS8 (JS8Call TCP)', 'anything-goes-bbs'); ?></option>
                        <option value="js8modem" <?php selected($driver, 'js8modem'); ?>><?php esc_html_e('JS8Modem (authenticated TCP)', 'anything-goes-bbs'); ?></option>
                         <option value="js8net" <?php selected($driver, 'js8net'); ?>><?php esc_html_e('JS8Net (WebSocket)', 'anything-goes-bbs'); ?></option>
                        <option value="vara" <?php selected($driver, 'vara'); ?>><?php esc_html_e('VARA HF', 'anything-goes-bbs'); ?></option>
                    </select></p>
                <p class="description cm-fido-agw-help"><?php esc_html_e('Enter the AGWPE TCP listener and configure modem timing on the AGWPE server.', 'anything-goes-bbs'); ?></p>
                <?php self::renderNumber($prefix, 'portnum', $port); ?>
                <p><label for="<?php echo esc_attr($prefix . 'id'); ?>"><?php esc_html_e('Port label (ID)', 'anything-goes-bbs'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'id'); ?>" name="kiss_port[id]" value="<?php echo esc_attr($port['id'] ?? ''); ?>" maxlength="80"></p>
                <p><label for="<?php echo esc_attr($prefix . 'host'); ?>"><?php esc_html_e('Modem hostname or IP address', 'anything-goes-bbs'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'host'); ?>" name="kiss_port[host]" value="<?php echo esc_attr($port['host'] ?? ''); ?>" maxlength="253" required></p>
                <div class="cm-fido-ax25-settings"><?php self::renderNumber($prefix, 'tcpport', in_array($driver, ['vara', 'js8', 'js8net', 'js8modem'], true) ? [] : $port); ?></div>
                <?php if (in_array($driver, ['js8','js8net','js8modem'], true)): ?>
                    <p class="description"><?php esc_html_e('MHEARD records decoded source callsigns per JS8 port. Observations are not authenticated and follow the shared log retention setting.', 'anything-goes-bbs'); ?></p>
                <?php endif; ?>
                <div class="cm-fido-js8net-settings">
                    <p><label><?php esc_html_e('JS8Net WebSocket port', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="65535" name="kiss_port[js8net_tcpport]" value="<?php echo esc_attr((string) ($driver === 'js8net' ? $port['tcpport'] : '')); ?>"></label></p>
                    <p><label><input type="checkbox" checked disabled> <?php esc_html_e('Listen only', 'anything-goes-bbs'); ?></label></p>
                    <p class="description"><?php esc_html_e('JS8Net is receive only. Switching retains saved JS8Call service settings; RF actions remain unavailable. Switching back requires fresh endpoint confirmation for BBS-managed responses. Configure audio/CAT/PTT on the RF host; use a private network or SSH tunnel.', 'anything-goes-bbs'); ?></p>
                    <?php if ($driver === 'js8net'): ?>
                        <input type="hidden" name="kiss_port[js8net_passive_present]" value="1">
                        <p><label><?php esc_html_e('Received activity retention (hours)', 'anything-goes-bbs'); ?>
                            <input type="number" min="1" max="168" name="kiss_port[js8net_js8_history_hours]" value="<?php echo esc_attr((string) ($port['js8_history_hours'] ?? 24)); ?>"></label></p>
                        <p><label><input type="checkbox" name="kiss_port[js8net_js8_console_local_time]" value="1" <?php checked(!empty($port['js8_console_local_time'])); ?>> <?php esc_html_e('Show local time in JS8 Console', 'anything-goes-bbs'); ?></label></p>
                        <p><label><input type="checkbox" name="kiss_port[js8net_js8_rx_protection]" value="1" <?php checked($port['js8_rx_protection'] ?? true); ?>> <?php esc_html_e('Observe directed receive protection', 'anything-goes-bbs'); ?></label>
                           <label><?php esc_html_e('Slots', 'anything-goes-bbs'); ?> <input type="number" min="1" max="12" name="kiss_port[js8net_js8_rx_protection_slots]" value="<?php echo esc_attr((string) ($port['js8_rx_protection_slots'] ?? 6)); ?>"></label></p>
                    <?php endif; ?>
                </div>
                <div class="cm-fido-js8-settings">
                     <p class="description"><?php esc_html_e('JS8Modem: enter the private loopback tunnel host and TCP port. Set the shared token per logical port in wp-config.php (CM_FIDO_JS8MODEM_API_TOKENS). Native JS8Call ownership controls are retained for return to JS8Call; JS8Modem uses BBS ownership. Message handling requires checksum verification. Eligible complete checksum-less station or subscribed-group queries and normal heartbeat frames can trigger separately enabled BBS replies; custom groups need modem support. Marked bare QUERY MSGS uses JS8 Mail and RF Pickup controls. ACK matches are tentative.', 'anything-goes-bbs'); ?></p>
                    <p><label><?php esc_html_e('JS8Call / JS8Modem TCP API port', 'anything-goes-bbs'); ?> <input type="number" min="1" max="65535" name="kiss_port[js8_tcpport]" value="<?php echo esc_attr((string) (in_array($driver, ['js8', 'js8modem'], true) ? $port['tcpport'] : 2242)); ?>"></label></p>
                    <input type="hidden" name="kiss_port[js8_listen_only]" value="0">
                    <p><label><input type="checkbox" name="kiss_port[js8_listen_only]" value="1" <?php checked($driver === 'js8net' ? ($port['js8_saved_listen_only'] ?? true) : (!in_array($driver, ['js8', 'js8modem'], true) || !isset($port['listen_only']) || !empty($port['listen_only']))); ?>> <?php esc_html_e('Listen only', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Received activity retention (hours)', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="168" name="kiss_port[js8_history_hours]" value="<?php echo esc_attr((string) ($port['js8_history_hours'] ?? 24)); ?>"></label>
                        <span class="description"><?php esc_html_e('Default 24 hours. Up to 2,048 messages are kept per port.', 'anything-goes-bbs'); ?></span></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_console_local_time]" value="1" <?php checked(!empty($port['js8_console_local_time'])); ?>> <?php esc_html_e('Show local time in JS8 Console', 'anything-goes-bbs'); ?></label>
                        <span class="description"><?php esc_html_e('Use the WordPress site timezone instead of UTC.', 'anything-goes-bbs'); ?></span></p>
                    <input type="hidden" name="kiss_port[js8_rx_protection]" value="0">
                    <p><label><input type="checkbox" name="kiss_port[js8_rx_protection]" value="1" <?php checked($port['js8_rx_protection'] ?? true); ?>> <?php esc_html_e('Enable directed receive protection', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Directed receive protection (slots)', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="12" name="kiss_port[js8_rx_protection_slots]" value="<?php echo esc_attr((string) ($port['js8_rx_protection_slots'] ?? 6)); ?>"></label>
                        <span class="description"><?php esc_html_e('Default 6 (90 seconds at Normal speed). Defers unrelated BBS transmissions after queries and directed receive activity. Allows required replies after a complete request. Heartbeat replies, including mail offers, leave the timer unchanged.', 'anything-goes-bbs'); ?></span></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_microblog_receive]" value="1" <?php checked(!empty($port['js8_microblog_receive'])); ?>> <?php esc_html_e('Receive microblog posts into MICROBLOG', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Microblog group', 'anything-goes-bbs'); ?>
                        <input type="text" name="kiss_port[js8_microblog_group]" maxlength="12" value="<?php echo esc_attr($port['js8_microblog_group'] ?? CM_FIDO_JS8_Microblog::GROUP); ?>"></label>
                        <span class="description"><?php esc_html_e('Default @BLOG. Also enable Microblog storage on JS8 Bulletin Areas. Receives complete POST messages only, including directed replies; works in Listen only and never subscribes automatically.', 'anything-goes-bbs'); ?></span></p>
                    <?php foreach ([
                        'announce' => __('Announce new local station microblog posts', 'anything-goes-bbs'),
                        'direct_reply' => __('Reply to directed POST? requests', 'anything-goes-bbs'),
                        'group_reply' => __('Reply to group POST? requests (random delay)', 'anything-goes-bbs'),
                        'share_other' => __('Allow named-author replies with received posts (unverified)', 'anything-goes-bbs'),
                    ] as $blogFlag => $blogLabel) : ?>
                        <p><label><input type="checkbox" name="kiss_port[js8_microblog_<?php echo esc_attr($blogFlag); ?>]" value="1" <?php checked(!empty($port['js8_microblog_' . $blogFlag])); ?>> <?php echo esc_html($blogLabel); ?></label></p>
                    <?php endforeach; ?>
                    <?php CM_FIDO_JS8_Repost::render($port['js8_repost'] ?? []); ?>
                    <p><label><?php esc_html_e('TUNE timeout (seconds)', 'anything-goes-bbs'); ?>
                        <input type="number" min="5" max="30" name="kiss_port[js8_tune_seconds]" value="<?php echo esc_attr((string) ($port['js8_tune_seconds'] ?? 20)); ?>"></label>
                        <span class="description"><?php esc_html_e('Default 20; allowed 5–30. TUNE stops automatically and the BBS remains on transmit hold until RIG RESUME.', 'anything-goes-bbs'); ?></span></p>
                    <p><label><?php esc_html_e('JS8 dial frequency presets (band=Hz, one per line)', 'anything-goes-bbs'); ?><br>
                        <textarea name="kiss_port[js8_band_presets]" rows="5" maxlength="512"><?php echo esc_textarea(CM_FIDO_JS8_Radio_Control::presetText($port)); ?></textarea></label>
                        <span class="description"><?php esc_html_e('BAND uses these saved frequencies. Verify that each is appropriate for your station and operating privileges.', 'anything-goes-bbs'); ?></span></p>
                    <?php if ($driver === 'js8modem'): ?>
                    <p><label><?php esc_html_e('Automatic TX recovery delay (minutes)', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="1440" name="kiss_port[js8_recovery_minutes]" value="<?php echo esc_attr((string) ($port['js8_recovery_minutes'] ?? 5)); ?>"></label>
                        <span class="description"><?php esc_html_e('Default 5 minutes. Interruption holds first check modem connection and capabilities, then require stable modem idle and rig PTT-off observations. Modems without TX.GET_STATUS require manual recovery; manual and unknown holds remain held.', 'anything-goes-bbs'); ?></span></p>
                    <?php endif; ?>
                    <p><label><?php esc_html_e('ACK observation period (minutes)', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="60" name="kiss_port[js8_ack_window_minutes]" value="<?php echo esc_attr((string) ($port['js8_ack_window_minutes'] ?? 3)); ?>"></label>
                        <span class="description"><?php esc_html_e('Default 3 minutes after TX completes. Manual and scheduled heartbeats wait while a direct message is awaiting an ACK; other transmit readiness checks still apply.', 'anything-goes-bbs'); ?></span></p>
                    <p><label><?php esc_html_e('Send Heartbeat Every (minutes, 0 for off)', 'anything-goes-bbs'); ?>
                        <input type="number" min="0" max="1440" name="kiss_port[js8_heartbeat_interval]" value="<?php echo esc_attr((string) ($port['js8_heartbeat_interval'] ?? 0)); ?>"></label>
                        <?php if (($port['driver'] ?? '') === 'js8modem'): ?><span class="description"><?php esc_html_e('JS8Modem heartbeats use a 500–950 Hz audio offset selected from recent decoded activity, with 500 Hz fallback. Decoded activity cannot guarantee a clear channel. A decoded normal heartbeat can trigger an SNR reply when Auto Respond to Heartbeats is enabled; CQ does not.', 'anything-goes-bbs'); ?></span><?php endif; ?></p>
                    <?php
                    $owner = $port['js8_restore_owner'] ?? ($port['js8_response_owner'] ?? 'conservative');
                    $binding = self::responseBinding($port);
                    $confirmed = $binding !== '' && ($port['js8_response_confirmation'] ?? '') === $binding;
                    ?>
                    <p><label><?php esc_html_e('Automatic Response Ownership', 'anything-goes-bbs'); ?>
                        <select name="kiss_port[js8_response_owner]">
                            <option value="conservative" <?php selected($owner, 'conservative'); ?>><?php esc_html_e('Conservative (default)', 'anything-goes-bbs'); ?></option>
                            <option value="bbs" <?php selected($owner, 'bbs'); ?>><?php esc_html_e('BBS managed — restricted native AUTO', 'anything-goes-bbs'); ?></option>
                            <option value="native" <?php selected($owner, 'native'); ?>><?php esc_html_e('JS8Call managed', 'anything-goes-bbs'); ?></option>
                        </select></label></p>
                    <p class="description"><?php esc_html_e('Conservative requires AUTO off for BBS storage ACKs, pickup replies, heartbeat mail offers, station queries and microblog replies. BBS managed also allows AUTO on after confirmation. JS8Call managed suppresses these BBS responses even with AUTO off. Mail storage, ordinary BBS heartbeats, WX and BULL keep their own controls.', 'anything-goes-bbs'); ?></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_response_confirmation]" value="<?php echo esc_attr($binding); ?>" <?php checked($confirmed); disabled($binding === ''); ?>>
                        <?php esc_html_e('For BBS managed, I confirm the JS8Call auto-reply allowlist contains only this station’s base callsign and native HB timer and HB ACK are off.', 'anything-goes-bbs'); ?></label></p>
                    <p class="description"><?php esc_html_e('Confirmation saves independently. Select BBS managed to use it. To clear confirmation, uncheck it with another mode selected. The API cannot verify the allowlist. An empty list permits native replies. Recheck after modem changes. Save new or changed endpoints in Conservative mode first, then reopen and confirm. Use RIG STATUS to check ownership. The BBS never toggles native AUTO.', 'anything-goes-bbs'); ?></p>
                    <?php if ($driver !== 'js8modem' && $owner === 'bbs' && !$confirmed): ?>
                        <p><strong><?php esc_html_e('Confirmation required. BBS-managed responses are blocked.', 'anything-goes-bbs'); ?></strong></p>
                    <?php endif; ?>
                    <?php CM_FIDO_JS8_Origin::render($port['js8_origin'] ?? []); ?>
                    <?php CM_FIDO_JS8_Relay::render(isset($port['js8_restore_relay']) ? array_replace($port['js8_restore_relay'], ['native_off'=>false]) : ($port['js8_relay'] ?? [])); ?>
                    <fieldset><legend><strong><?php esc_html_e('Automatic responses and @ALLCALL', 'anything-goes-bbs'); ?></strong></legend>
                    <?php foreach (CM_FIDO_JS8_Allcall::SWITCHES as $key => $label): ?>
                        <p><label><input type="hidden" name="kiss_port[<?php echo esc_attr($key); ?>]" value="0">
                        <input type="checkbox" name="kiss_port[<?php echo esc_attr($key); ?>]" value="1" <?php checked(CM_FIDO_JS8_Allcall::enabled($port, $key)); ?>> <?php echo esc_html($label); ?></label></p>
                    <?php endforeach; ?>
                    <?php foreach (CM_FIDO_JS8_Allcall::MINUTES as $key => $label): ?>
                        <p><label><?php echo esc_html($label); ?> <input type="number" min="1" max="1440" name="kiss_port[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr((string) CM_FIDO_JS8_Allcall::minutes($port, $key)); ?>"></label></p>
                    <?php endforeach; ?>
                    <p class="description"><?php esc_html_e('Disable AUTO where automatic replies are prohibited. Also disable native AUTO and heartbeat controls in JS8Call. Use Listen Only to prevent all BBS transmissions. ALLCALL has separate query switches and requires response ownership. Only positive answers are sent.', 'anything-goes-bbs'); ?></p>
                    </fieldset>
                    <p><label><input type="checkbox" name="kiss_port[js8_auto_reply]" value="1" <?php checked(!empty($port['js8_auto_reply'])); ?>> <?php esc_html_e('Auto Respond to Heartbeats', 'anything-goes-bbs'); ?></label></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_mail]" value="1" <?php checked(!empty($port['js8_mail'])); ?>> <?php esc_html_e('JS8 Mail and RF Pickup', 'anything-goes-bbs'); ?></label></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_auto_pickup]" value="1" <?php checked(!empty($port['js8_auto_pickup'])); ?>> <?php esc_html_e('Automatically pick up advertised JS8 mail', 'anything-goes-bbs'); ?></label>
                        <span class="description"><?php esc_html_e('Retrieve mail advertised to this station, including eligible heartbeat responses, and save it unread for its verified Personal Mail account. Checksum-less offers remain unverified.', 'anything-goes-bbs'); ?></span></p>
                    <details><summary><?php esc_html_e('JS8 group mail', 'anything-goes-bbs'); ?></summary>
                        <label><input type="checkbox" name="kiss_port[js8_group_mail][enabled]" value="1" <?php checked(!empty($port['js8_group_mail']['enabled'])); ?>>
                            <?php esc_html_e('Deliver group MSG copies to eligible Personal Mail subscribers', 'anything-goes-bbs'); ?></label>
                        <p><label><?php esc_html_e('One group, allowed senders and approved WordPress ID:callsign pairs per line. Separate list entries with commas. Example with placeholders', 'anything-goes-bbs'); ?>
                            <textarea name="kiss_port[js8_group_mail][rules]" rows="4" class="large-text code" placeholder="@CLUB KO4YAW 42:XX9XXX"><?php echo esc_textarea($port['js8_group_mail']['rules'] ?? ''); ?></textarea></label></p>
                        <p><?php esc_html_e('Requires JS8 Mail, confirmed modem subscription and individual opt-in. Blank denies all. RF callsigns are unverified. No group ACK, forwarding or RF pickup.', 'anything-goes-bbs'); ?></p>
                    </details>
                    <p><label><input type="checkbox" name="kiss_port[js8_mail_ack]" value="1" <?php checked(!empty($port['js8_mail_ack'])); ?>> <?php esc_html_e('ACK Stored JS8 Mail', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Guest retention (days)', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="30" name="kiss_port[js8_guest_days]" value="<?php echo esc_attr((string) ($port['js8_guest_days'] ?? 7)); ?>"></label>
                        <label><?php esc_html_e('Guest messages per callsign', 'anything-goes-bbs'); ?>
                        <input type="number" min="1" max="100" name="kiss_port[js8_guest_limit]" value="<?php echo esc_attr((string) ($port['js8_guest_limit'] ?? 20)); ?>"></label></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_weather_reply]" value="1" <?php checked(!empty($port['js8_weather_reply'])); ?>> <?php esc_html_e('Reply to directed WX? requests', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Weather report location (optional)', 'anything-goes-bbs'); ?>
                        <input name="kiss_port[js8_weather_location]" maxlength="24" value="<?php echo esc_attr($port['js8_weather_location'] ?? ''); ?>"></label></p>
                    <p><label><input type="checkbox" name="kiss_port[js8_auto_query_reply]" value="1" <?php checked(!empty($port['js8_auto_query_reply'])); ?>> <?php esc_html_e('Auto Reply to Queries', 'anything-goes-bbs'); ?></label></p>
                    <p><label><?php esc_html_e('Station Info', 'anything-goes-bbs'); ?>
                        <input type="text" class="regular-text" maxlength="120" name="kiss_port[js8_station_info]" value="<?php echo esc_attr($port['js8_station_info'] ?? ''); ?>"></label></p>
                    <p><label><?php esc_html_e('Station Status', 'anything-goes-bbs'); ?>
                        <input type="text" class="regular-text" maxlength="120" name="kiss_port[js8_station_status]" value="<?php echo esc_attr($port['js8_station_status'] ?? ''); ?>"></label></p>
                    <p class="description"><?php esc_html_e('Optional text for public INFO? and STATUS? replies. Blank fields use the corresponding JS8Call setting.', 'anything-goes-bbs'); ?></p>
                    <p class="description"><?php esc_html_e('Reply only to queries addressed to this station. Restrict native replies to the local callsign whenever the BBS owns replies. Listen only blocks all BBS transmissions.', 'anything-goes-bbs'); ?></p>
                    <p class="description"><?php esc_html_e('Listen only blocks heartbeat sends and replies. Disable the JS8Call heartbeat timer and heartbeat acknowledgments before letting Fido transmit. Use MON with this logical port number to see received activity and outbound events.', 'anything-goes-bbs'); ?></p>
                </div>
                <div class="cm-fido-radio-archive-settings">
                    <?php CM_FIDO_Radio_Archive_Admin::portFields($port); ?>
                </div>
                <div class="cm-fido-vara-settings">
                    <p><label><?php esc_html_e('Command TCP port', 'anything-goes-bbs'); ?> <input type="number" min="1" max="65534" name="kiss_port[vara_tcpport]" value="<?php echo esc_attr((string) ($driver === 'vara' ? $port['tcpport'] : 8300)); ?>"></label></p>
                    <p><?php esc_html_e('For VARA HF, set the command port (normally 8300). The data port is the next TCP port. Listen only disables RF sessions, including scheduled FBB. Use the partner\'s Connect script and Allowed times for mailbox push and reverse pickup.', 'anything-goes-bbs'); ?></p>
                    <p><label><?php esc_html_e('Station callsign', 'anything-goes-bbs'); ?> <input name="kiss_port[vara_call]" maxlength="9" value="<?php echo esc_attr($port['vara_call'] ?? ''); ?>"></label></p>
                    <p><label><?php esc_html_e('Bandwidth (Hz)', 'anything-goes-bbs'); ?>
                        <select name="kiss_port[vara_bandwidth]">
                        <?php foreach ([500, 2300, 2750] as $bandwidth): ?>
                            <option <?php selected($port['vara_bandwidth'] ?? 2300, $bandwidth); ?>><?php echo esc_html((string) $bandwidth); ?></option>
                        <?php endforeach; ?>
                        </select></label></p>
                    <p><label><?php esc_html_e('Radio interlock group', 'anything-goes-bbs'); ?> <input type="number" min="1" max="255" name="kiss_port[vara_interlock]" value="<?php echo esc_attr((string) ($port['vara_interlock'] ?? 1)); ?>"></label></p>
                    <p><label><input type="checkbox" name="kiss_port[vara_inbound]" value="1" <?php checked(!empty($port['vara_inbound'])); ?>> <?php esc_html_e('Accept inbound node connections', 'anything-goes-bbs'); ?></label></p>
                </div>
                <?php if (!$new) {
                    self::renderStatus($port, $status);
                } ?>
                <div class="cm-fido-ax25-settings">
                <?php self::renderNumber($prefix, 'channel', $port); ?>
                <p><strong><?php esc_html_e('MHEARD', 'anything-goes-bbs'); ?></strong> <?php esc_html_e('Persistent heard logging is enabled for every radio port.', 'anything-goes-bbs'); ?></p>

                <h3><?php esc_html_e('AX.25 link and timing', 'anything-goes-bbs'); ?></h3>
                <?php foreach (['paclen', 'maxframe', 'frack', 'resptime', 'retries'] as $key) {
                    self::renderNumber($prefix, $key, $port);
                } ?>

                <div class="cm-fido-kiss-modem-settings">
                    <h3><?php esc_html_e('Modem transmit settings', 'anything-goes-bbs'); ?></h3>
                    <p><label><input type="checkbox" name="kiss_port[apply_kiss_settings]" value="1" <?php checked(!empty($port['apply_kiss_settings'])); ?>> <?php esc_html_e('Apply these KISS parameters on each connection. Leave unchecked to use Dire Wolf settings.', 'anything-goes-bbs'); ?></label></p>
                    <?php foreach (['txdelay', 'txtail', 'slottime', 'persist'] as $key) {
                        self::renderNumber($prefix, $key, $port);
                    } ?>
                    <p><label><input type="checkbox" name="kiss_port[fulldup]" value="1" <?php checked(!empty($port['fulldup'])); ?>> <?php esc_html_e('Full duplex (FULLDUP)', 'anything-goes-bbs'); ?></label></p>
                </div>

                <h3><?php esc_html_e('RF features', 'anything-goes-bbs'); ?></h3>
                <?php self::renderNumber($prefix, 'quality', $port); ?>
                <div class="cm-fido-kiss-modem-settings">
                    <p><label><?php esc_html_e('NET/ROM neighbours', 'anything-goes-bbs'); ?>
                        <input class="regular-text" name="kiss_port[netrom_peers]" maxlength="80"
                            value="<?php echo esc_attr(implode(' ',(array)($port['netrom_peers'] ?? []))); ?>"></label></p>
                    <p class="description"><?php esc_html_e('List up to eight callsigns on this KISS channel. A nonzero QUALITY enables directed NODES exchange and forwarding on this channel.', 'anything-goes-bbs'); ?></p>
                    <p><label><?php esc_html_e('Maximum learned routes per NODES table', 'anything-goes-bbs'); ?>
                        <input type="number" min="0" max="25" name="kiss_port[netrom_advertise]"
                            value="<?php echo esc_attr((string)($port['netrom_advertise'] ?? 25)); ?>"></label></p>
                    <p class="description"><?php esc_html_e('Zero advertises the home station only. Otherwise, advertise up to this many eligible learned routes, highest quality first. The local route table retains routes beyond this limit.', 'anything-goes-bbs'); ?></p>
                </div>
                <p><label><input type="checkbox" name="kiss_port[enable_digipeating]" value="1" <?php checked(!empty($port['enable_digipeating'])); ?>> <?php esc_html_e('Enable explicit-path digipeating', 'anything-goes-bbs'); ?></label></p>
                <p><label for="<?php echo esc_attr($prefix . 'digiflag'); ?>"><?php esc_html_e('DIGIFLAG', 'anything-goes-bbs'); ?></label>
                    <select id="<?php echo esc_attr($prefix . 'digiflag'); ?>" name="kiss_port[digiflag]">
                        <option value="0" <?php selected($port['digiflag'] ?? 0, 0); ?>><?php esc_html_e('Off', 'anything-goes-bbs'); ?></option>
                        <option value="1" <?php selected($port['digiflag'] ?? 0, 1); ?>><?php esc_html_e('Enabled', 'anything-goes-bbs'); ?></option>
                        <option value="-1" <?php selected($port['digiflag'] ?? 0, -1); ?>><?php esc_html_e('UI frames only', 'anything-goes-bbs'); ?></option>
                    </select></p>
                <?php self::renderNumber($prefix, 'digiport', $port); ?>
                <p><label><input type="checkbox" name="kiss_port[beacon_id]" value="1" <?php checked(!empty($port['beacon_id'])); ?>> <?php esc_html_e('Send station ID (IDMSG)', 'anything-goes-bbs'); ?></label></p>
                <p><label for="<?php echo esc_attr($prefix . 'id_interval'); ?>"><?php esc_html_e('Station ID interval override (minutes)', 'anything-goes-bbs'); ?></label>
                    <input type="number" class="small-text" min="0" max="1440" step="1" id="<?php echo esc_attr($prefix . 'id_interval'); ?>" name="kiss_port[id_interval]" value="<?php echo esc_attr((string) ($port['id_interval'] ?? '')); ?>">
                    <span class="description"><?php esc_html_e('Blank uses the station IDINTERVAL from Packet Mail. Zero disables scheduled IDs. Listen only blocks transmission.', 'anything-goes-bbs'); ?></span></p>
                <p><label><input type="checkbox" name="kiss_port[beacon_mail]" value="1" <?php checked(!empty($port['beacon_mail'])); ?>> <?php esc_html_e('Send Mail For beacons', 'anything-goes-bbs'); ?></label></p>
                <p><label><input type="checkbox" name="kiss_port[enable_unproto]" value="1" <?php checked(!empty($port['enable_unproto'])); ?>> <?php esc_html_e('Allow UNPROTO transmission', 'anything-goes-bbs'); ?></label></p>
                <p><label for="<?php echo esc_attr($prefix . 'unproto'); ?>"><?php esc_html_e('UNPROTO destination and path', 'anything-goes-bbs'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'unproto'); ?>" name="kiss_port[unproto]" value="<?php echo esc_attr($port['unproto'] ?? ''); ?>" maxlength="89"></p>

                </div>
                <p>
                    <?php if (in_array($driver, ['js8', 'js8modem'], true)): ?>
                        <span class="description"><?php esc_html_e('Valid changes are saved even if another field fails. Invalid limits keep their previous values or defaults. Both blacklists are optional. Dependent relay functions stay off until their prerequisites are met.', 'anything-goes-bbs'); ?></span><br>
                    <?php endif; ?>
                    <?php submit_button($new ? __('Add port', 'anything-goes-bbs') : __('Save port', 'anything-goes-bbs'), 'primary', 'submit', false, in_array($driver, ['js8', 'js8modem'], true) || $new ? ['formnovalidate'=>'formnovalidate'] : ''); ?>
                    <?php if (!$new): ?>
                        <button type="submit" class="button button-link-delete" name="remove_kiss_port" value="1" formnovalidate><?php esc_html_e('Remove port', 'anything-goes-bbs'); ?></button>
                    <?php endif; ?>
                </p>
            </form>
            <?php if (!$new && in_array($driver, ['kiss','agw'], true) && current_user_can('manage_options')) {
                self::renderRecovery($original, $status);
            } ?>
            <?php if (!$new && in_array($driver, ['js8', 'js8modem'], true) && current_user_can('manage_options')) {
                self::renderRadioControl($original, $port, $status);
            } ?>
            <?php if (!$new && in_array($driver, ['js8', 'js8modem'], true)): ?>
                <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="cm_fido_js8_weather_file">
                    <?php wp_nonce_field('cm_fido_js8_weather_file'); ?>
                    <p><label><?php esc_html_e('Weather text file (WXFileName)', 'anything-goes-bbs'); ?>
                        <input type="text" class="regular-text" maxlength="512" name="weather_file"
                            value="<?php echo esc_attr(CM_FIDO_APRS::settings()['weather_file']); ?>"></label></p>
                    <p class="description"><?php esc_html_e('Shared with APRS Weather transmission. APRS can remain disabled.', 'anything-goes-bbs'); ?></p>
                    <button type="submit" class="button"><?php esc_html_e('Save Weather File', 'anything-goes-bbs'); ?></button>
                </form>
            <?php endif; ?>
            <?php if (!$new && in_array($driver, ['kiss', 'agw', 'js8', 'js8modem'], true)):
                $choices = CM_FIDO_RF_Beacon::choices($port, $status); ?>
                <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="cm_fido_rf_beacon">
                    <input type="hidden" name="beacon_port" value="<?php echo esc_attr((string) $original); ?>">
                    <?php wp_nonce_field('cm_fido_rf_beacon'); ?>
                    <?php if (in_array($driver, ['js8', 'js8modem'], true)): ?>
                        <input type="hidden" name="beacon_type" value="heartbeat">
                        <button type="submit" class="button" <?php disabled(!isset($choices['heartbeat'])); ?>><?php esc_html_e('Send Heartbeat', 'anything-goes-bbs'); ?></button>
                    <?php else: ?>
                    <label><?php esc_html_e('Beacon type', 'anything-goes-bbs'); ?>
                        <select name="beacon_type" required <?php disabled(!$choices); ?>>
                            <option value=""><?php esc_html_e('Select a beacon', 'anything-goes-bbs'); ?></option>
                            <?php foreach (array_diff_key(CM_FIDO_RF_Beacon::labels(), ['heartbeat' => true]) as $key => $label): ?>
                                <option value="<?php echo esc_attr($key); ?>" <?php disabled(!isset($choices[$key])); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="button" <?php disabled(!$choices); ?>><?php esc_html_e('Send Beacon Now', 'anything-goes-bbs'); ?></button>
                    <?php endif; ?>
                    <?php if (!$choices): ?>
                        <p class="description"><?php esc_html_e('Requires a connected transmit-enabled port with an enabled beacon.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </details>
        <?php
    }

    public static function recovery(): void
    {
        global $wpdb;
        if (!current_user_can('manage_options')) wp_die('Forbidden', '', 403);
        $port = absint($_POST['port'] ?? 0);
        check_admin_referer('cm_fido_kiss_recovery_' . $port);
        $card = self::ports()[$port] ?? [];
        $action = sanitize_key($_POST['operation'] ?? '');
        $peer = strtoupper(sanitize_text_field(wp_unslash($_POST['peer'] ?? '')));
        if (empty($card['enabled']) || !in_array($card['driver'] ?? 'kiss', ['kiss','agw'], true)
            || !in_array($action, ['scan','retry','archive','restore'], true)
            || ($action !== 'scan' && !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $peer))
            || ($action === 'retry' && !empty($card['listen_only']))) {
            wp_die('Check the port, operation and peer callsign.');
        }

        // Single mailbox shared with the CLI worker. Never replace an unexpired request.
        $key = 'cm_fido_kiss_recovery_request';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate a single recovery request with the KISS worker using live option state.
        $old = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key));
        if ($old !== null && (maybe_unserialize($old)['expires'] ?? 0) < time()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate a single recovery request with the KISS worker using live option state.
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s',
                $wpdb->options, $key, $old));
        }
        $request = compact('port','peer','action') + ['user'=>get_current_user_id(),
            'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card), 'expires'=>time()+30];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate a single recovery request with the KISS worker using live option state.
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
            $wpdb->options, $key, maybe_serialize($request))) !== 1) {
            wp_die('Recovery request busy or unavailable. Try again in 30 seconds.');
        }
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PORTS_PAGE_SLUG . '#kiss-recovery-' . $port), 303);
        exit;
    }

    private static function renderRecovery(int $number, array $status): void
    {
        if (!$status) return;
        $fbb = $status['fbb'] ?? [];
        $spool = $fbb['spool'] ?? [];
        $metrics = array_intersect_key($status, array_flip(['connection_state','retry_in_seconds','last_error',
            'modem_pending_bytes','modem_discarded_bytes','queued_frames','written_frames','refused_frames',
            'settings_ms','loop_max_ms','beacon_backlog','modem_refusals','modem_written_bytes']));
        $metrics['links'] = $status['links'] ?? [];
        foreach (['sessions','receiver','error','last_transfer'] as $key) {
            if (isset($fbb[$key])) $metrics[$key] = $fbb[$key];
        }
        if (!empty($spool['oldest'])) $spool['oldest'] = gmdate('c', $spool['oldest']);
        foreach ($metrics['last_transfer'] ?? [] as $key=>$time) $metrics['last_transfer'][$key] = gmdate('c', $time);
        ?>
        <details class="inside" id="kiss-recovery-<?php echo (int)$number; ?>">
            <summary><?php echo esc_html('KISS diagnostics · ' . (($status['restriction'] ?? '') ?:
                (!empty($status['listen_only']) ? 'Listen only' : 'Transmission enabled'))); ?></summary>
            <pre style="white-space:pre-wrap"><?php echo esc_html(wp_json_encode($metrics, JSON_PRETTY_PRINT)); ?></pre>
            <?php if ($spool): ?>
                <strong>Inbound spool</strong>
                <pre><?php echo esc_html(wp_json_encode($spool, JSON_PRETTY_PRINT)); ?></pre>
                <p><?php echo esc_html($status['recovery_result'] ?? ''); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('cm_fido_kiss_recovery_' . $number); ?>
                    <input type="hidden" name="action" value="cm_fido_kiss_recovery">
                    <input type="hidden" name="port" value="<?php echo (int)$number; ?>">
                    <label>Peer including SSID <input name="peer" maxlength="9"></label>
                    <button class="button" name="operation" value="scan">Rescan port</button>
                    <button class="button" name="operation" value="retry" <?php disabled(!empty($status['listen_only'])); ?>>Request fresh poll</button>
                    <button class="button" name="operation" value="archive" onclick="return confirm('Archive up to 100 inactive records for this peer?')">Archive inactive</button>
                    <button class="button" name="operation" value="restore">Restore for review</button>
                    <p>Restore never transmits. Refresh to see the worker result. Requests expire after 30 seconds.</p>
                </form>
            <?php endif; ?>
        </details>
        <?php
    }

    private static function renderRadioControl(int $number, array $port, array $status): void
    {
        $connected = CM_FIDO_JS8_Radio_Control::matches($port, $status) && ($status['connection_state'] ?? '') === 'connected';
        $notice = get_transient('cm_fido_js8_radio_notice_' . get_current_user_id());
        $result = $status['radio_control'] ?? [];
        $commands = [
            'RIG STATUS'=>__('Rig status', 'anything-goes-bbs'), 'FREQ'=>__('Frequency (view or Hz)', 'anything-goes-bbs'),
            'BAND'=>__('Band (e.g. 40m)', 'anything-goes-bbs'), 'OFFSET'=>__('Offset (view or Hz)', 'anything-goes-bbs'),
            'SPEED'=>($port['driver'] ?? '') === 'js8modem'
                ? __('BBS transmit speed (view or Normal/Fast/Slow; all receive modes enabled)', 'anything-goes-bbs')
                : __('Speed (view or Normal/Fast/JS8 40/Slow/JS8 60)', 'anything-goes-bbs'),
            'FREE'=>__('Free offsets', 'anything-goes-bbs'), 'FILTER'=>__('Filter (view, ON/OFF or center width)', 'anything-goes-bbs'),
            'GROUPS'=>($port['driver'] ?? '') === 'js8modem'
                ? __('BBS groups (view, ADD/REMOVE @GROUP, @GROUP list or CLEAR)', 'anything-goes-bbs')
                : __('Groups (view, ADD @GROUP, @GROUP list or CLEAR)', 'anything-goes-bbs'),
            'VERSION'=>__('Modem version', 'anything-goes-bbs'), 'HB STATUS'=>__('BBS heartbeat status', 'anything-goes-bbs'),
        ];
        ?>
        <div class="inside" id="cm-fido-js8-radio-<?php echo esc_attr((string) $number); ?>">
            <h3><?php esc_html_e('Sysop radio controls', 'anything-goes-bbs'); ?></h3>
            <?php if (($port['driver'] ?? '') === 'js8modem'): ?>
                <p class="description"><?php esc_html_e('SPEED changes BBS TX only. All supported A/B/E receive modes are enabled and verified on connection. TX defaults to Normal on worker start; reconnects retain the selection.', 'anything-goes-bbs'); ?></p>
                <?php if ($connected && isset($status['tx_speed']) && is_array($status['rx_modes'] ?? null)): ?>
                    <p><?php /* translators: 1: transmit speed, 2: active receive modes. */ echo esc_html(sprintf(__('TX speed: %1$s; confirmed RX modes: %2$s', 'anything-goes-bbs'),
                        [0=>'Normal (A)',1=>'Fast (B)',4=>'Slow (E)'][$status['tx_speed']] ?? '?', implode(', ', $status['rx_modes']))); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (is_array($notice) && ($notice['port'] ?? 0) === $number): ?>
                <p><?php echo esc_html($notice['message']); ?></p>
            <?php endif; ?>
            <?php if ($connected): ?>
                <?php if (($port['driver'] ?? '') === 'js8modem'): ?>
                    <p><?php echo esc_html(CM_FIDO_JS8_Rig_Health::fromPort($status, time())); ?></p>
                <?php elseif (!empty($status['rig_status']) && ($status['rig_time'] ?? 0) >= time() - 45): ?>
                    <p><?php echo esc_html($status['rig_status']); ?></p>
                <?php endif; ?>
                <p><?php echo esc_html(!empty($status['radio_hold']) ? __('BBS transmit HOLD active', 'anything-goes-bbs') : __('BBS transmit hold off', 'anything-goes-bbs')); ?>
                <?php if (!empty($status['radio_hold']) && is_string($status['radio_hold_reason'] ?? null) && $status['radio_hold_reason'] !== ''): ?>
                    <?php echo esc_html(' — ' . $status['radio_hold_reason']); ?>
                <?php endif; ?>
                    <?php if (is_int($status['dial'] ?? null) && ($status['dial_time'] ?? 0) >= time() - 45): ?>
                        — <?php echo esc_html(CM_FIDO_JS8_Received::band($status['dial']) . ' ' . sprintf('%.6f MHz', $status['dial'] / 1000000)); ?>
                    <?php endif; ?></p>
            <?php else: ?><p><?php echo esc_html(($port['driver'] ?? '') === 'js8modem' ? 'JS8Modem connection unavailable.' : 'JS8Call connection unavailable.'); ?></p><?php endif; ?>
            <?php if (is_array($result) && !empty($result['message'])): ?>
                <p><strong><?php echo esc_html($result['line'] . ' — ' . gmdate('H:i:s', (int) $result['time']) . ' UTC'); ?></strong></p>
                <p><?php echo esc_html($result['message']); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('cm_fido_js8_radio_control'); ?>
                <input type="hidden" name="action" value="cm_fido_js8_radio_control">
                <input type="hidden" name="radio_port" value="<?php echo esc_attr((string) $number); ?>">
                <label><?php esc_html_e('Command', 'anything-goes-bbs'); ?>
                    <select name="radio_command"><?php foreach ($commands as $verb=>$label): ?>
                        <option value="<?php echo esc_attr($verb); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?></select>
                </label>
                <label><?php esc_html_e('Argument (optional)', 'anything-goes-bbs'); ?>
                    <input type="text" name="radio_args" maxlength="220" placeholder="7078000"></label>
                <button class="button" type="submit"><?php esc_html_e('Run command', 'anything-goes-bbs'); ?></button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('cm_fido_js8_radio_control'); ?>
                <input type="hidden" name="action" value="cm_fido_js8_radio_control">
                <input type="hidden" name="radio_port" value="<?php echo esc_attr((string) $number); ?>">
                <p><button class="button" name="radio_command" value="HALT" <?php disabled(!$connected); ?>><?php esc_html_e('HALT TX', 'anything-goes-bbs'); ?></button>
                    <button class="button" name="radio_command" value="TUNE ON" <?php disabled(!$connected || !empty($port['listen_only']) || !empty($status['radio_hold'])); ?>><?php esc_html_e('TUNE ON', 'anything-goes-bbs'); ?></button>
                    <button class="button" name="radio_command" value="TUNE OFF" <?php disabled(!$connected); ?>><?php esc_html_e('TUNE OFF', 'anything-goes-bbs'); ?></button>
                    <button class="button" name="radio_command" value="RIG RESUME" <?php disabled(!$connected); ?>><?php esc_html_e('Resume BBS TX', 'anything-goes-bbs'); ?></button></p>
            </form>
            <h4><?php esc_html_e('Heard groups on this port', 'anything-goes-bbs'); ?></h4>
            <?php $isModemGroups = ($port['driver'] ?? '') === 'js8modem'; ?>
            <?php if ($isModemGroups): ?>
                <p class="description"><?php esc_html_e('JS8Modem subscriptions are saved by the BBS per port. The table shows saved subscriptions and heard groups; a saved group can remain after its heard history expires. Discovery never subscribes or transmits. Personal Mail subscriptions and group-mail rules are separate.', 'anything-goes-bbs'); ?></p>
                <?php
                $savedGroups = CM_FIDO_JS8_Groups::subscriptions($port['js8_modem_groups'] ?? []);
                if ($savedGroups !== null && count($savedGroups) > 16) { $savedGroups = null; }
                if ($savedGroups === null): ?>
                    <p><?php esc_html_e('Invalid saved subscription list; subscription status is unknown.', 'anything-goes-bbs'); ?></p>
                <?php endif; ?>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Subscribe adds the selected group to a fresh modem list without removing existing groups. Discovery alone never subscribes or transmits. Native modem group reply settings still apply after subscription.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
            <?php
            $heard = [];
            foreach (CM_FIDO_JS8_Groups::summaries(time(), 'all', $number) as $row) {
                if (!isset($heard[$row['group']])) {
                    $heard[$row['group']] = $row;
                }
            }
            if ($isModemGroups && is_array($savedGroups)) {
                foreach ($savedGroups as $savedGroup) {
                    if (!isset($heard[$savedGroup])) {
                        $heard[$savedGroup] = ['group'=>$savedGroup, 'time'=>null, 'subscribed'=>true];
                    }
                }
            }
            if (!$heard): ?>
                <p><?php echo esc_html($isModemGroups
                    ? __('No heard or subscribed groups on this port.', 'anything-goes-bbs')
                    : __('No heard groups on this port in retained history.', 'anything-goes-bbs')); ?></p>
            <?php else: ?>
                <table class="widefat striped"><thead><tr><th><?php esc_html_e('Group','anything-goes-bbs'); ?></th>
                    <th><?php esc_html_e('Last heard (UTC)','anything-goes-bbs'); ?></th><th><?php esc_html_e('Subscription','anything-goes-bbs'); ?></th></tr></thead><tbody>
                <?php foreach ($heard as $row): ?>
                    <tr><th scope="row"><?php echo esc_html($row['group']); ?></th><td><?php echo esc_html($row['time'] === null
                        ? __('Not in retained history', 'anything-goes-bbs') : gmdate('Y-m-d H:i:s',$row['time'])); ?></td><td>
                        <?php if ($isModemGroups):
                            $subscribed = is_array($savedGroups) ? in_array($row['group'], $savedGroups, true) : null;
                            if ($subscribed === true || ($subscribed === false && CM_FIDO_JS8_Groups::subscribable($row['group']))): ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <?php wp_nonce_field('cm_fido_js8_radio_control'); ?>
                                    <input type="hidden" name="action" value="cm_fido_js8_radio_control">
                                    <input type="hidden" name="radio_port" value="<?php echo esc_attr((string) $number); ?>">
                                    <input type="hidden" name="radio_command" value="<?php echo esc_attr($subscribed ? 'GROUPS REMOVE' : 'GROUPS ADD'); ?>">
                                    <input type="hidden" name="radio_args" value="<?php echo esc_attr($row['group']); ?>">
                                    <?php echo esc_html($subscribed ? __('Subscribed', 'anything-goes-bbs') : __('Not subscribed', 'anything-goes-bbs')); ?>
                                    <button class="button" type="submit" <?php disabled(!$connected); ?>><?php echo esc_html($subscribed ? __('Unsubscribe', 'anything-goes-bbs') : __('Subscribe', 'anything-goes-bbs')); ?></button>
                                </form>
                            <?php elseif ($subscribed === null): ?>
                                <?php esc_html_e('Current subscription unknown', 'anything-goes-bbs'); ?>
                            <?php else: ?>
                                <?php esc_html_e('Not available for subscription', 'anything-goes-bbs'); ?>
                            <?php endif; ?>
                        <?php elseif ($row['subscribed'] === true): ?>
                            <?php esc_html_e('Subscribed','anything-goes-bbs'); ?>
                        <?php elseif (!CM_FIDO_JS8_Groups::subscribable($row['group'])): ?>
                            <?php esc_html_e('Not available for subscription','anything-goes-bbs'); ?>
                        <?php else: ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <?php wp_nonce_field('cm_fido_js8_radio_control'); ?>
                                <input type="hidden" name="action" value="cm_fido_js8_radio_control">
                                <input type="hidden" name="radio_port" value="<?php echo esc_attr((string) $number); ?>">
                                <input type="hidden" name="radio_command" value="GROUPS ADD">
                                <input type="hidden" name="radio_args" value="<?php echo esc_attr($row['group']); ?>">
                                <button class="button" type="submit" <?php disabled(!$connected); ?>><?php esc_html_e('Subscribe','anything-goes-bbs'); ?></button>
                                <?php if ($row['subscribed'] === null): esc_html_e('Current subscription unknown','anything-goes-bbs'); endif; ?>
                            </form>
                        <?php endif; ?>
                    </td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
            <p class="description"><?php esc_html_e('Read-only commands use a blank argument. Frequency and offset use Hz. Changes require an idle modem. HALT and TUNE hold BBS transmissions until resumed. Refresh the page for the correlated modem response; no control changes the native heartbeat scheduler.', 'anything-goes-bbs'); ?></p>
        </div>
        <?php
    }

    private static function renderStatus(array $port, array $status): void
    {
        if ($status !== [] && (($status['driver'] ?? 'kiss') !== ($port['driver'] ?? 'kiss')
            || ($status['host'] ?? '') !== $port['host']
            || ($status['tcpport'] ?? null) !== $port['tcpport'] || ($status['channel'] ?? null) !== $port['channel']
            || ($status['listen_only'] ?? null) !== !empty($port['listen_only']) || empty($port['enabled']))) {
            echo '<p>' . esc_html__('The worker is still using an earlier configuration for this port. Restart the worker for the selected driver.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $states = [
            'waiting' => __('Waiting to retry', 'anything-goes-bbs'),
            'resolving' => __('Resolving hostname', 'anything-goes-bbs'),
            'connecting' => __('Connecting', 'anything-goes-bbs'),
            'connected' => __('Connected', 'anything-goes-bbs'),
        ];
        $state = empty($port['enabled']) ? __('Disabled', 'anything-goes-bbs')
            : ($states[$status['connection_state'] ?? ''] ?? __('No recent worker status', 'anything-goes-bbs'));
        ?>
        <p><strong><?php esc_html_e('Connection status', 'anything-goes-bbs'); ?></strong> <?php echo esc_html($state); ?></p>
        <?php if (isset($status['netrom']) && is_array($status['netrom'])): ?>
            <details><summary><?php esc_html_e('NET/ROM routes on this channel', 'anything-goes-bbs'); ?></summary>
                <?php /* translators: %1$d is the route cap per update and %2$d is the minimum interval in minutes. */ ?>
                <p><?php echo esc_html(sprintf(__('Up to %1$d learned routes per update, at least %2$d minutes between tables for each neighbour.', 'anything-goes-bbs'),
                    (int)($status['netrom']['max_advertised'] ?? 25),(int)ceil(($status['netrom']['refresh_seconds'] ?? 1800)/60))); ?></p>
                <?php foreach ((array)($status['netrom']['nodes'] ?? []) as $node): ?>
                    <p><?php echo esc_html($node['callsign'].' · '.implode(', ',array_column($node['neighbours'],'call'))); ?></p>
                <?php endforeach; ?>
                <?php foreach ((array)($status['netrom']['next'] ?? []) as $peer=>$next): ?>
                    <p><?php echo esc_html($peer.' · '.($next ? gmdate('H:i:s',(int)$next).' UTC' : '—')); ?></p>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <?php if (in_array($port['driver'] ?? '', ['js8', 'js8net', 'js8modem'], true) && !empty($status['last_decode'])): ?>
            <p><strong><?php esc_html_e('Last decode (UTC)', 'anything-goes-bbs'); ?></strong> <?php echo esc_html($status['last_decode']); ?></p>
        <?php endif; ?>
        <?php if (is_array($status['radio_archive'] ?? null)): ?>
            <p><strong><?php esc_html_e('Radio activity archive', 'anything-goes-bbs'); ?></strong>
                <?php echo esc_html(!empty($status['radio_archive']['enabled']) ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs')); ?>
                <?php if (!empty($status['radio_archive']['failures'])): ?>
                    — <?php echo esc_html(sprintf(/* translators: number of archive write failures. */ __('%d write failures since worker startup', 'anything-goes-bbs'), (int) $status['radio_archive']['failures'])); ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if (($port['driver'] ?? '') === 'js8net' && isset($status['rig_online'])): ?>
            <p><?php echo esc_html(sprintf(
                /* translators: 1: JS8Net station callsign. 2: rig status. */
                __('JS8Net station: %1$s. Rig: %2$s.', 'anything-goes-bbs'),
                $status['station_call'] ?: '—', $status['rig_online'] ? __('Online', 'anything-goes-bbs') : __('Offline', 'anything-goes-bbs')
            )); ?></p>
            <p><?php /* translators: 1: dial frequency in Hz, 2: transmitter state, 3: receive protection state. */ echo esc_html(sprintf(__('Dial: %1$s Hz. PTT: %2$s. RX protection: %3$s.', 'anything-goes-bbs'),
                $status['dial'] ?? '—', isset($status['ptt']) ? ($status['ptt'] ? 'ON' : 'OFF') : 'unknown',
                $status['rx_protection'] ?? 'unknown')); ?></p>
        <?php endif; ?>
        <?php if (($port['driver'] ?? '') === 'vara' && isset($status['session_state'])): ?>
            <p><?php echo esc_html(sprintf(
                /* translators: 1: session state. 2: peer callsign. 3: bandwidth in Hz. */
                __('Session: %1$s. Peer: %2$s. Bandwidth: %3$d Hz.', 'anything-goes-bbs'),
                $status['session_state'], $status['peer'] ?: '—', $status['vara_bandwidth']
            )); ?></p>
            <?php if (!empty($status['busy'])): ?><p><?php esc_html_e('Radio busy', 'anything-goes-bbs'); ?></p><?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($status['resolved_address'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: Resolved endpoint address. */ __('Resolved address: %s', 'anything-goes-bbs'), $status['resolved_address'])); ?></p>
        <?php endif; ?>
        <?php if (isset($status['retry_in_seconds'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: Seconds until the next retry. */ __('Next retry in %d seconds at the time of the snapshot.', 'anything-goes-bbs'), $status['retry_in_seconds'])); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['last_error'])): ?>
            <p><?php echo esc_html($status['last_error']); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['last_heard']['source'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: 1: last-heard callsign. 2: reception time. */ __('Last heard: %1$s at %2$s', 'anything-goes-bbs'), $status['last_heard']['source'], $status['last_heard']['received_at'])); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['mheard_error'])): ?>
            <p><?php echo esc_html($status['mheard_error']); ?></p>
        <?php endif;
    }

    private static function renderNumber(string $prefix, string $key, array $port): void
    {
        [$label, $min, $max, $default, $step, $description] = self::numberFields()[$key];
        $id = $prefix . $key;
        ?>
        <p>
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <input type="number" class="small-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr('kiss_port[' . $key . ']'); ?>"
                min="<?php echo esc_attr((string) $min); ?>" max="<?php echo esc_attr((string) $max); ?>"
                step="<?php echo esc_attr((string) $step); ?>" value="<?php echo esc_attr((string) ($port[$key] ?? $default)); ?>"
                aria-describedby="<?php echo esc_attr($id . '-description'); ?>" required>
            <span class="description" id="<?php echo esc_attr($id . '-description'); ?>"><?php echo esc_html($description); ?></span>
        </p>
        <?php
    }
}
