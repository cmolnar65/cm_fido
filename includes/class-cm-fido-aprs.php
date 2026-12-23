<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** WordPress settings, routes, and storage for APRS. */
final class CM_FIDO_APRS
{
    public const OPTION_NAME = 'cm_fido_aprs_settings';
    private const PAGE = 'cm-fido-aprs';
    private const GROUP = 'cm_fido_aprs';
    private const SCHEMA_OPTION = 'cm_fido_aprs_schema';
    private const ROUTE_OPTION = 'cm_fido_aprs_routes';
    private const SCHEMA_VERSION = '4';
    private const ROUTE_VERSION = '3';
    private const RETENTION = 'cm_fido_aprs_prune_packets';

    public static function init(): void
    {
        add_action('init', [self::class, 'routes']);
        add_filter('query_vars', [CM_FIDO_APRS_Views::class, 'query_vars']);
        add_action('wp_loaded', [self::class, 'upgrade']);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('template_redirect', [self::class, 'page'], 8);
        add_action(self::RETENTION, [self::class, 'prune_packets']);
        CM_FIDO_APRS_Message_Pages::init();
    }

    public static function settings(): array
    {
        return array_replace([
            'enabled' => 0,
            'callsign' => '',
            'receive_ports' => [],
            'history_days' => 30,
            'weather_enabled' => 0,
            'weather_file' => '',
            'weather_latitude' => '',
            'weather_longitude' => '',
            'weather_interval' => 30,
            'weather_ports' => [],
        ] + CM_FIDO_APRS_TX_Settings::defaults() + CM_FIDO_APRS_Gateway::defaults(), (array) get_option(self::OPTION_NAME, []));
    }

    public static function enabled(): bool
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($system['enable_packet_mail']) && !empty(self::settings()['enabled']);
    }

    public static function url(): string
    {
        return CM_FIDO_BBS_URL::url('aprs/');
    }

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/aprs/?$', 'index.php?cm_fido_route=aprs');
        CM_FIDO_APRS_Views::routes();
        CM_FIDO_APRS_Message_Pages::routes();
    }

    public static function upgrade(): void
    {
        self::install();
        if (get_option(self::ROUTE_OPTION) !== self::ROUTE_VERSION) {
            flush_rewrite_rules(false);
            update_option(self::ROUTE_OPTION, self::ROUTE_VERSION, false);
        }
        if (self::enabled() && !wp_next_scheduled(self::RETENTION)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::RETENTION);
        }
    }

    public static function deactivate(): void
    {
        delete_option(self::ROUTE_OPTION);
        wp_clear_scheduled_hook(self::RETENTION);
    }

    public static function prune_packets(): void
    {
        global $wpdb;
        $packets = self::packet_table();
        $days = min(365, max(1, (int) self::settings()['history_days']));
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        for ($batch = 0; $batch < 10; ++$batch) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->query($wpdb->prepare(
                "DELETE FROM %i WHERE received_at < %s ORDER BY received_at,id LIMIT 1000", $packets, $cutoff
            )) !== 1000) {
                break;
            }
        }
        $messages = CM_FIDO_APRS_Messages::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE created_at < %d ORDER BY created_at,id LIMIT 1000",
            $messages, time() - $days * DAY_IN_SECONDS));
    }

    public static function station_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_aprs_stations';
    }

    public static function packet_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_aprs_packets';
    }

    public static function install(): void
    {
        if (CM_FIDO_Schema::current(self::SCHEMA_OPTION, self::SCHEMA_VERSION)) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $stations = self::station_table();
        $packets = self::packet_table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$stations} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entity_type varchar(12) NOT NULL,
            source_call varchar(9) NOT NULL,
            object_name varchar(16) NOT NULL DEFAULT '',
            latitude decimal(9,6) NULL,
            longitude decimal(9,6) NULL,
            symbol_table char(1) NOT NULL DEFAULT '',
            symbol_code char(1) NOT NULL DEFAULT '',
            comment text NULL,
            position_at datetime NULL,
            status_text text NULL,
            status_at datetime NULL,
            weather_json text NULL,
            weather_at datetime NULL,
            is_active tinyint unsigned NOT NULL DEFAULT 1,
            last_port smallint unsigned NOT NULL,
            last_heard_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY entity (entity_type,source_call,object_name),
            KEY heard (last_heard_at,id)
        ) {$collate};", self::SCHEMA_OPTION, self::SCHEMA_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$packets} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entity_id bigint(20) unsigned NULL,
            source_call varchar(9) NOT NULL,
            destination_call varchar(9) NOT NULL,
            port smallint unsigned NOT NULL,
            digipeater_path varchar(80) NOT NULL DEFAULT '',
            packet_type varchar(24) NOT NULL DEFAULT '',
            packet_hash char(64) NOT NULL,
            raw_payload blob NOT NULL,
            decoded_fields text NULL,
            is_duplicate tinyint unsigned NOT NULL DEFAULT 0,
            latitude decimal(9,6) NULL,
            longitude decimal(9,6) NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY entity_history (entity_id,received_at,id),
            KEY packet_receptions (packet_hash,received_at),
            KEY port_history (port,received_at,id),
            KEY received (received_at,id)
        ) {$collate};", self::SCHEMA_OPTION, self::SCHEMA_VERSION)) {
            return;
        }
        if (!CM_FIDO_APRS_Messages::install($collate) || !CM_FIDO_APRS_Gateway::install($collate)) {
            CM_FIDO_Schema::invalidate(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
            return;
        }
        $messages = CM_FIDO_APRS_Messages::table();
        foreach (['gateway_queue', 'rf_heard'] as $suffix) {
            $table = CM_FIDO_APRS_Gateway::table($suffix);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($stations))) === $stations
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $stations, $wpdb->esc_like('position_at'))) === 'position_at'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $packets, $wpdb->esc_like('decoded_fields'))) === 'decoded_fields'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($messages))) === $messages) {
            CM_FIDO_Schema::mark(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
        }
    }

    private static function ports(): array
    {
        $ports = [1 => ['label' => __('Port 1 · AX/IP', 'anything-goes-bbs'), 'enabled' => true, 'transmit' => true]];
        foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
            $number = (int) $number;
            if ($number < 3 || $number > 255 || !is_array($port)) {
                continue;
            }
            $label = trim((string) ($port['id'] ?? ''));
            $ports[$number] = [
                /* translators: 1: KISS port number. 2: port name. */
                'label' => sprintf(__('Port %1$d · %2$s', 'anything-goes-bbs'), $number, $label === '' ? 'KISS' : $label),
                'enabled' => !empty($port['enabled']),
                'transmit' => !empty($port['enabled']) && empty($port['listen_only']),
            ];
        }
        return $ports;
    }

    /** Effective capture targets. Port 2 carries terminal sessions. */
    public static function receive_ports(): array
    {
        if (!self::enabled()) {
            return [];
        }
        return array_keys(array_intersect_key(array_filter(self::ports(), static function (array $port): bool {
            return $port['enabled'];
        }), array_fill_keys(array_map('intval', (array) self::settings()['receive_ports']), true)));
    }

    public static function transmit_ports(): array
    {
        return self::enabled() ? array_keys(array_filter(self::ports(), static fn(array $port): bool => $port['transmit'])) : [];
    }

    public static function message_ports(): array
    {
        return array_values(array_intersect(self::transmit_ports(), self::receive_ports(), array_map('intval', (array) self::settings()['message_ports'])));
    }

    public static function weather_ports(): array
    {
        $settings = self::settings();
        if (!self::enabled() || empty($settings['weather_enabled'])) {
            return [];
        }
        return array_keys(array_intersect_key(array_filter(self::ports(), static fn(array $port): bool => $port['transmit']),
            array_fill_keys(array_map('intval', (array) $settings['weather_ports']), true)));
    }

    private static function selected_ports($input): array
    {
        $selected = [];
        foreach ((array) $input as $number) {
            if ((is_string($number) || is_int($number)) && ctype_digit((string) $number)) {
                $selected[(int) $number] = true;
            }
        }
        return array_keys(array_intersect_key(self::ports(), $selected));
    }

    public static function register_settings(): void
    {
        register_setting(self::GROUP, self::OPTION_NAME, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'show_in_rest' => false,
        ]);
    }

    public static function validWeatherPath(string $path): bool
    {
        return $path === '' || (str_starts_with($path, '/') && strlen($path) <= 512 && !preg_match('/[\x00-\x1f\x7f]/', $path));
    }

    public static function sanitize($input): array
    {
        $saved = self::settings();
        if (!is_array($input)) {
            return $saved;
        }
        $call = is_string($input['callsign'] ?? null) ? strtoupper(trim($input['callsign'])) : '';
        if ($call !== '' && !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $call)) {
            add_settings_error(self::OPTION_NAME, 'bad_callsign', __('Enter a callsign of up to six letters or digits with an optional SSID from 0 through 15.', 'anything-goes-bbs'));
            return $saved;
        }
        $days = filter_var($input['history_days'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 365],
        ]);
        if ($days === false) {
            add_settings_error(self::OPTION_NAME, 'bad_history_days', __('Enter a packet history duration from 1 through 365 days.', 'anything-goes-bbs'));
            return $saved;
        }
        $weatherEnabled = empty($input['weather_enabled']) ? 0 : 1;
        $file = is_string($input['weather_file'] ?? null) ? trim($input['weather_file']) : '';
        $lat = is_string($input['weather_latitude'] ?? null) ? trim($input['weather_latitude']) : '';
        $lon = is_string($input['weather_longitude'] ?? null) ? trim($input['weather_longitude']) : '';
        $interval = filter_var($input['weather_interval'] ?? 30, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 5, 'max_range' => 1440]]);
        $ports = self::selected_ports($input['weather_ports'] ?? []);
        if ($interval === false || !self::validWeatherPath($file)
            || ($lat !== '' && (!is_numeric($lat) || abs((float) $lat) > 90))
            || ($lon !== '' && (!is_numeric($lon) || abs((float) $lon) > 180))
            || (($weatherEnabled || !empty($input['is_weather_enabled'])) && ($file === '' || $lat === '' || $lon === ''))
            || ($weatherEnabled && !$ports)) {
            add_settings_error(self::OPTION_NAME, 'bad_weather', __('Weather transmission requires an absolute local file path, valid decimal coordinates, and a 5–1440 minute interval. RF weather transmission also requires a transmit port.', 'anything-goes-bbs'));
            return $saved;
        }
        $transmit = CM_FIDO_APRS_TX_Settings::sanitize($input, self::ports());
        if ($transmit === null) {
            add_settings_error(self::OPTION_NAME, 'bad_beacon', __('Check the station beacon coordinates, symbol, comment, port intervals, and digipeater paths.', 'anything-goes-bbs'));
            return $saved;
        }
        $gateway = CM_FIDO_APRS_Gateway::sanitize($input, self::ports());
        if ($gateway === null) {
            add_settings_error(self::OPTION_NAME, 'bad_gateway', __('Check the APRS-IS host, TCP port, filter, downlink digipeater paths, and 5–1440 minute beacon and weather intervals.', 'anything-goes-bbs'));
            return $saved;
        }
        if ($gateway['is_beacon_enabled'] && ($transmit['beacon_latitude'] === '' || $transmit['beacon_longitude'] === '')) {
            add_settings_error(self::OPTION_NAME, 'bad_is_beacon', __('Enter the station beacon coordinates before enabling the APRS-IS beacon.', 'anything-goes-bbs'));
            return $saved;
        }
        return [
            'enabled' => empty($input['enabled']) ? 0 : 1,
            'callsign' => preg_replace('/-0$/D', '', $call),
            'receive_ports' => self::selected_ports($input['receive_ports'] ?? []),
            'history_days' => $days,
            'weather_enabled' => $weatherEnabled,
            'weather_file' => $file,
            'weather_latitude' => $lat,
            'weather_longitude' => $lon,
            'weather_interval' => $interval,
            'weather_ports' => $ports,
        ] + $transmit + $gateway;
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('APRS Settings', 'anything-goes-bbs'), __('APRS', 'anything-goes-bbs'),
            'manage_options', self::PAGE, [self::class, 'admin_page']);
    }

    public static function admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage APRS.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $settings = self::settings();
        $selected = array_map('intval', (array) $settings['receive_ports']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('APRS Settings', 'anything-goes-bbs'); ?></h1>
            <?php settings_errors(); ?>
            <p><?php esc_html_e('Configure APRS reception and optional weather transmission.', 'anything-goes-bbs'); ?></p>
            <form action="options.php" method="post">
                <?php settings_fields(self::GROUP); ?>
                <h2><?php esc_html_e('General', 'anything-goes-bbs'); ?></h2>
                <p><label><input type="checkbox" name="cm_fido_aprs_settings[enabled]" value="1" <?php checked($settings['enabled']); ?>>
                    <?php esc_html_e('Show APRS in the BBS when Packet Mail is enabled', 'anything-goes-bbs'); ?></label></p>
                <p><label for="cm-fido-aprs-call"><?php esc_html_e('APRS callsign', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-call" name="cm_fido_aprs_settings[callsign]" maxlength="9" value="<?php echo esc_attr($settings['callsign']); ?>">
                    <span class="description"><?php esc_html_e('Leave blank to inherit NODECALL.', 'anything-goes-bbs'); ?></span></p>
                <p><label for="cm-fido-aprs-days"><?php esc_html_e('Packet history days', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-days" type="number" min="1" max="365" required name="cm_fido_aprs_settings[history_days]" value="<?php echo esc_attr((string) $settings['history_days']); ?>"></p>
                <h2><?php esc_html_e('Receive ports', 'anything-goes-bbs'); ?></h2>
                <fieldset>
                    <legend class="screen-reader-text"><?php esc_html_e('Receive ports', 'anything-goes-bbs'); ?></legend>
                    <?php foreach (self::ports() as $number => $port): ?>
                        <p><label><input type="checkbox" name="cm_fido_aprs_settings[receive_ports][]" value="<?php echo esc_attr((string) $number); ?>" <?php checked(in_array($number, $selected, true)); ?>>
                            <?php echo esc_html($port['label']); ?></label>
                            <?php if (!$port['enabled']): ?>
                                <span class="description"><?php esc_html_e('Disabled in Packet Mail settings.', 'anything-goes-bbs'); ?></span>
                            <?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                </fieldset>
                <h2><?php esc_html_e('Weather transmission', 'anything-goes-bbs'); ?></h2>
                <p><label><input type="checkbox" name="cm_fido_aprs_settings[weather_enabled]" value="1" <?php checked($settings['weather_enabled']); ?>>
                    <?php esc_html_e('Transmit APRS weather beacons', 'anything-goes-bbs'); ?></label></p>
                <p><label for="cm-fido-aprs-wxfile"><?php esc_html_e('Weather text file (WXFileName)', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-wxfile" class="regular-text" name="cm_fido_aprs_settings[weather_file]" maxlength="512" value="<?php echo esc_attr($settings['weather_file']); ?>">
                    <span class="description"><?php esc_html_e('Absolute path on the worker host, readable by the packet service.', 'anything-goes-bbs'); ?></span></p>
                <p><label for="cm-fido-aprs-lat"><?php esc_html_e('Latitude (decimal degrees)', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-lat" type="number" step="any" min="-90" max="90" name="cm_fido_aprs_settings[weather_latitude]" value="<?php echo esc_attr($settings['weather_latitude']); ?>">
                    <label for="cm-fido-aprs-lon"><?php esc_html_e('Longitude (decimal degrees)', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-lon" type="number" step="any" min="-180" max="180" name="cm_fido_aprs_settings[weather_longitude]" value="<?php echo esc_attr($settings['weather_longitude']); ?>"></p>
                <p><label for="cm-fido-aprs-wxinterval"><?php esc_html_e('Weather interval (minutes)', 'anything-goes-bbs'); ?></label>
                    <input id="cm-fido-aprs-wxinterval" type="number" min="5" max="1440" required name="cm_fido_aprs_settings[weather_interval]" value="<?php echo esc_attr((string) $settings['weather_interval']); ?>"></p>
                <fieldset>
                    <legend><?php esc_html_e('Weather transmit ports', 'anything-goes-bbs'); ?></legend>
                    <?php foreach (self::ports() as $number => $port): ?>
                        <p><label><input type="checkbox" name="cm_fido_aprs_settings[weather_ports][]" value="<?php echo esc_attr((string) $number); ?>" <?php checked(in_array($number, array_map('intval', (array) $settings['weather_ports']), true)); ?> <?php disabled(!$port['transmit']); ?>>
                            <?php echo esc_html($port['label']); ?></label>
                            <?php if (!$port['transmit']): ?>
                                <span class="description"><?php esc_html_e('Disabled or listen only.', 'anything-goes-bbs'); ?></span>
                            <?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                </fieldset>
                <?php CM_FIDO_APRS_TX_Settings::render($settings, self::ports()); ?>
                <?php CM_FIDO_APRS_Gateway::render($settings, self::ports()); ?>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public static function page(): void
    {
        if (get_query_var('cm_fido_route') !== 'aprs') {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $enabled = self::enabled();
        $view = (string) get_query_var('cm_fido_aprs_view');
        $call = strtoupper((string) get_query_var('cm_fido_aprs_call'));
        $station = $enabled && $view === 'station' ? CM_FIDO_APRS_Views::station($call) : null;
        status_header($enabled && ($view !== 'station' || $station !== null) ? 200 : 404);
        nocache_headers();
        if ($enabled) {
            CM_FIDO_APRS_Views::assets($view === 'map' || $station !== null);
        }
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail">';
        if ($enabled) {
            CM_FIDO_APRS_Views::render($view, $station);
        } else {
            echo '<h1>APRS</h1><p>' . esc_html__('APRS is disabled on this station.', 'anything-goes-bbs') . '</p>';
        }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
