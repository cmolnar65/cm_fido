<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** WordPress settings, routes, and storage for APRS. */
final class CM_FIDO_APRS
{
    public const OPTION_NAME = 'cm_fido_aprs_settings';
    private const PAGE = 'cm-fido-aprs';
    private const GROUP = 'cm_fido_aprs';
    private const SCHEMA_OPTION = 'cm_fido_aprs_schema';
    private const ROUTE_OPTION = 'cm_fido_aprs_routes';
    private const SCHEMA_VERSION = '2';
    private const ROUTE_VERSION = '1';
    private const RETENTION = 'cm_fido_aprs_prune_packets';

    public static function init(): void
    {
        add_action('init', [self::class, 'routes']);
        add_action('wp_loaded', [self::class, 'upgrade']);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('template_redirect', [self::class, 'page'], 8);
        add_action(self::RETENTION, [self::class, 'prune_packets']);
    }

    public static function settings(): array
    {
        return array_replace([
            'enabled' => 0,
            'callsign' => '',
            'receive_ports' => [],
            'history_days' => 30,
        ], (array) get_option(self::OPTION_NAME, []));
    }

    public static function enabled(): bool
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($system['enable_packet_mail']) && !empty(self::settings()['enabled']);
    }

    public static function url(): string
    {
        return home_url('/cm-fido/aprs/');
    }

    public static function routes(): void
    {
        add_rewrite_rule('^cm-fido/aprs/?$', 'index.php?cm_fido_route=aprs', 'top');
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
            if ($wpdb->query($wpdb->prepare(
                "DELETE FROM {$packets} WHERE received_at < %s ORDER BY received_at,id LIMIT 1000", $cutoff
            )) !== 1000) {
                break;
            }
        }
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
        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $stations = self::station_table();
        $packets = self::packet_table();
        dbDelta("CREATE TABLE {$stations} (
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
        ) {$collate};");
        dbDelta("CREATE TABLE {$packets} (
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
        ) {$collate};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($stations))) === $stations
            && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$stations} LIKE %s", $wpdb->esc_like('position_at'))) === 'position_at'
            && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$packets} LIKE %s", $wpdb->esc_like('decoded_fields'))) === 'decoded_fields') {
            update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
        }
    }

    private static function ports(): array
    {
        $ports = [1 => ['label' => __('Port 1 · AX/IP', 'cm-fido'), 'enabled' => true]];
        foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
            $number = (int) $number;
            if ($number < 3 || $number > 255 || !is_array($port)) {
                continue;
            }
            $label = trim((string) ($port['id'] ?? ''));
            $ports[$number] = [
                'label' => sprintf(__('Port %1$d · %2$s', 'cm-fido'), $number, $label === '' ? 'KISS' : $label),
                'enabled' => !empty($port['enabled']),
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

    public static function register_settings(): void
    {
        register_setting(self::GROUP, self::OPTION_NAME, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'show_in_rest' => false,
        ]);
    }

    public static function sanitize($input): array
    {
        $saved = self::settings();
        if (!is_array($input)) {
            return $saved;
        }
        $call = is_string($input['callsign'] ?? null) ? strtoupper(trim($input['callsign'])) : '';
        if ($call !== '' && !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $call)) {
            add_settings_error(self::OPTION_NAME, 'bad_callsign', __('Enter a callsign of up to six letters or digits with an optional SSID from 0 through 15.', 'cm-fido'));
            return $saved;
        }
        $days = filter_var($input['history_days'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 365],
        ]);
        if ($days === false) {
            add_settings_error(self::OPTION_NAME, 'bad_history_days', __('Enter a packet history duration from 1 through 365 days.', 'cm-fido'));
            return $saved;
        }
        $selected = [];
        foreach ((array) ($input['receive_ports'] ?? []) as $number) {
            if ((is_string($number) || is_int($number)) && ctype_digit((string) $number)) {
                $selected[(int) $number] = true;
            }
        }
        return [
            'enabled' => empty($input['enabled']) ? 0 : 1,
            'callsign' => preg_replace('/-0$/D', '', $call),
            'receive_ports' => array_keys(array_intersect_key(self::ports(), $selected)),
            'history_days' => $days,
        ];
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('APRS Settings', 'cm-fido'), __('APRS', 'cm-fido'),
            'manage_options', self::PAGE, [self::class, 'admin_page']);
    }

    public static function admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage APRS.', 'cm-fido'), '', ['response' => 403]);
        }
        $settings = self::settings();
        $selected = array_map('intval', (array) $settings['receive_ports']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('APRS Settings', 'cm-fido'); ?></h1>
            <?php settings_errors(); ?>
            <p><?php esc_html_e('Configure the APRS identity, receive ports, and packet history. APRS collection is receive-only.', 'cm-fido'); ?></p>
            <form action="options.php" method="post">
                <?php settings_fields(self::GROUP); ?>
                <h2><?php esc_html_e('General', 'cm-fido'); ?></h2>
                <p><label><input type="checkbox" name="cm_fido_aprs_settings[enabled]" value="1" <?php checked($settings['enabled']); ?>>
                    <?php esc_html_e('Show APRS in the BBS when Packet Mail is enabled', 'cm-fido'); ?></label></p>
                <p><label for="cm-fido-aprs-call"><?php esc_html_e('APRS callsign', 'cm-fido'); ?></label>
                    <input id="cm-fido-aprs-call" name="cm_fido_aprs_settings[callsign]" maxlength="9" value="<?php echo esc_attr($settings['callsign']); ?>">
                    <span class="description"><?php esc_html_e('Leave blank to inherit NODECALL.', 'cm-fido'); ?></span></p>
                <p><label for="cm-fido-aprs-days"><?php esc_html_e('Packet history days', 'cm-fido'); ?></label>
                    <input id="cm-fido-aprs-days" type="number" min="1" max="365" required name="cm_fido_aprs_settings[history_days]" value="<?php echo esc_attr((string) $settings['history_days']); ?>"></p>
                <h2><?php esc_html_e('Receive ports', 'cm-fido'); ?></h2>
                <fieldset>
                    <legend class="screen-reader-text"><?php esc_html_e('Receive ports', 'cm-fido'); ?></legend>
                    <?php foreach (self::ports() as $number => $port): ?>
                        <p><label><input type="checkbox" name="cm_fido_aprs_settings[receive_ports][]" value="<?php echo esc_attr((string) $number); ?>" <?php checked(in_array($number, $selected, true)); ?>>
                            <?php echo esc_html($port['label']); ?></label>
                            <?php if (!$port['enabled']): ?>
                                <span class="description"><?php esc_html_e('Disabled in Packet Mail settings.', 'cm-fido'); ?></span>
                            <?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                </fieldset>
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
        status_header($enabled ? 200 : 404);
        nocache_headers();
        CM_FIDO_Page_Layout::header();
        ?>
        <main class="cm-fido-netmail">
            <header class="cm-fido-mail-heading">
                <a class="cm-fido-mail-back" href="<?php echo esc_url(home_url('/cm-fido/')); ?>">← <?php esc_html_e('BBS home', 'cm-fido'); ?></a>
                <h1><?php esc_html_e('APRS', 'cm-fido'); ?></h1>
                <p><?php echo esc_html($enabled
                    ? __('APRS capture is available on selected receive ports. Station and map views come in the next phase.', 'cm-fido')
                    : __('APRS is disabled on this station.', 'cm-fido')); ?></p>
            </header>
        </main>
        <?php
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
