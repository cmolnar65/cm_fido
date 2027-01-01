<?php
/**
 * FidoNet nodelist download, parsing, storage, and scheduling.
 *
 * @package CM_FIDO
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-external-service-defaults.php';
require_once __DIR__ . '/class-cm-fido-ftn-networks.php';

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once __DIR__ . '/trait-cm-fido-nodelist-sources.php';

/**
 * Maintains the local searchable copy of the FidoNet distribution nodelist.
 */
final class CM_FIDO_Nodelist
{
    use CM_FIDO_Nodelist_Sources;
    const SOURCES = 'cm_fido_nodelist_sources';
    const SOURCE_HOOK = 'cm_fido_nodelist_source_check';

    const OPTION_NAME = 'cm_fido_nodelist_state';
    const CONFIG_OPTION_NAME = 'cm_fido_nodelist_config';
    const SCHEMA_OPTION_NAME = 'cm_fido_nodelist_schema';
    const CRON_HOOK = 'cm_fido_nodelist_update';
    const NOTICE_KEY = 'cm_fido_nodelist_notice_';
    const SOURCE_URL = 'https://nodelist.5001.ru/download/latest?domain=fidonet';
    const MAX_DOWNLOAD_BYTES = 2097152;
    const SCHEMA_VERSION = '2';

    /** Attach scheduled and administrator actions. */
    public static function init(): void
    {
        add_action('init', [self::class, 'maybe_install']);
        add_action('admin_post_cm_fido_nodelist_source', [self::class, 'source_action']);
        add_action(self::SOURCE_HOOK, [self::class, 'scheduled_source']);
        add_action('init', [self::class, 'ensure_schedule']);
        add_action(self::CRON_HOOK, [self::class, 'scheduled_update']);
        add_action('admin_post_cm_fido_nodelist_update', [self::class, 'manual_update']);
        add_action('admin_post_cm_fido_nodelist_upload', [self::class, 'upload_zone']);
        add_action('admin_post_cm_fido_nodelist_save_schedule', [self::class, 'save_schedule']);
        add_action('wp_ajax_cm_fido_nodelist_lookup', [self::class, 'ajax_lookup']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_admin_script']);
    }

    /** Create or upgrade the indexed directory table. */
    public static function activate(): void
    {
        self::install_table();
        self::ensure_schedule();
    }

    /** Remove scheduled work when the plugin is deactivated. */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_unschedule_hook(self::SOURCE_HOOK);
    }

    /** Install the table once on an existing installation after an update. */
    public static function maybe_install(): void
    {
        if (!CM_FIDO_Schema::current(self::SCHEMA_OPTION_NAME, self::SCHEMA_VERSION)) {
            self::install_table();
        }
    }

    /** Create the nodelist table using WordPress' current database charset. */
    private static function install_table(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table_name();
        $collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            directory_zone smallint unsigned NOT NULL DEFAULT 0,
            zone smallint(5) unsigned NOT NULL,
            net smallint(5) unsigned NOT NULL,
            node smallint(5) unsigned NOT NULL,
            address varchar(32) NOT NULL,
            entry_type varchar(12) NOT NULL,
            status varchar(12) NOT NULL DEFAULT '',
            system_name varchar(255) NOT NULL DEFAULT '',
            location varchar(255) NOT NULL DEFAULT '',
            sysop varchar(100) NOT NULL DEFAULT '',
            phone varchar(64) NOT NULL DEFAULT '',
            speed varchar(20) NOT NULL DEFAULT '',
            flags text NOT NULL,
            PRIMARY KEY  (id),
            KEY address (address),
            KEY components (zone,net,node),
            KEY directory_address (directory_zone,address),
            KEY directory_components (directory_zone,zone,net,node),
            KEY entry_type (entry_type),
            KEY system_name (system_name(80)),
            KEY location (location(80))
        ) {$collate};";
        if (!CM_FIDO_Schema::apply($sql, self::SCHEMA_OPTION_NAME, self::SCHEMA_VERSION)) {
            return;
        }
        CM_FIDO_Schema::mark(self::SCHEMA_OPTION_NAME, self::SCHEMA_VERSION);
    }

    /** Return the prefixed table name. */
    private static function table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_nodelist';
    }

    private static function isolated_zones(): array
    {
        return CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
    }

    /** Select an isolated directory by numeric zone, regardless of the address suffix. */
    private static function directory_for_address(string $address, array $zones): ?int
    {
        $aka = CM_FIDO_FTN_Networks::canonical_aka($address);
        if ($aka === null) {
            return null;
        }
        $directory = CM_FIDO_FTN_Networks::scope($aka, $zones);
        return $directory !== 0 || !str_contains($address, '@') || str_ends_with($aka, '@fidonet') ? $directory : null;
    }

    private static function directory_address(string $numeric, int $directory, array $zones): string
    {
        if ($directory === 0) {
            return $numeric;
        }
        $domain = explode('@', $zones[$directory], 2)[1];
        return $domain === 'fidonet' ? $numeric : $numeric . '@' . $domain;
    }

    /** Look up a node only in its assigned directory. */
    public static function find_by_address(string $address): ?array
    {
        global $wpdb;
        $zones = self::isolated_zones();
        $directory = self::directory_for_address($address, $zones);
        $aka = CM_FIDO_FTN_Networks::canonical_aka($address);
        if ($directory === null || $aka === null) {
            return null;
        }
        $canonical = CM_FIDO_FTN_Networks::numeric($aka);
        if (str_contains($canonical, '.')) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE directory_zone=%d AND address=%s ORDER BY entry_type = %s DESC LIMIT 1',
            self::table_name(), $directory, $canonical,
            'node'
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * Return nodelist Hub then Host route candidates for a node in the local zone.
     * The parser preserves source order in the row IDs, which identifies the
     * Hub segment containing a destination node.
     *
     * @param string $address Final recipient AKA.
     * @param int    $local_zone The zone of the system sending the message.
     * @return array<int, array{address:string,type:string}>
     */
    public static function routing_candidates(string $address, int $local_zone): array
    {
        global $wpdb;
        $zones = self::isolated_zones();
        $directory = self::directory_for_address($address, $zones);
        $aka = CM_FIDO_FTN_Networks::canonical_aka($address);
        if ($directory === null || $aka === null) {
            return [];
        }
        $address = CM_FIDO_FTN_Networks::numeric($aka);
        if (!preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?$/', $address, $parts)) {
            return [];
        }
        $zone = (int) $parts[1];
        $net = (int) $parts[2];
        $node = (int) $parts[3];
        $point = isset($parts[4]) ? (int) $parts[4] : 0;
        $limit = $directory === 0 ? 32767 : 65535;
        if ($zone < 1 || $zone !== $local_zone || $net > $limit || $node > $limit || $point > $limit) {
            return [];
        }

        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $entry = $wpdb->get_row($wpdb->prepare(
            "SELECT id,entry_type,status FROM %i WHERE directory_zone=%d AND zone=%d AND net=%d AND node=%d ORDER BY entry_type='node' DESC,id DESC LIMIT 1",
            $table, $directory, $zone,
            $net,
            $node
        ), ARRAY_A);
        if (!is_array($entry) || !in_array((string) $entry['entry_type'], ['node', 'hub'], true) || strtolower((string) $entry['status']) === 'down') {
            return [];
        }

        $candidates = [];
        if ((string) $entry['entry_type'] === 'node') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $hub = $wpdb->get_var($wpdb->prepare(
                "SELECT node FROM %i WHERE directory_zone=%d AND zone=%d AND net=%d AND entry_type=%s AND id<%d ORDER BY id DESC LIMIT 1",
                $table, $directory, $zone,
                $net,
                'hub',
                (int) $entry['id']
            ));
            if ($hub !== null) {
                $hub_address = sprintf('%d:%d/%d', $zone, $net, (int) $hub);
                if ($hub_address !== $address) {
                    $candidates[] = ['address' => self::directory_address($hub_address, $directory, $zones), 'type' => 'hub'];
                }
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $host = $wpdb->get_var($wpdb->prepare(
            "SELECT node FROM %i WHERE directory_zone=%d AND zone=%d AND net=%d AND entry_type=%s ORDER BY id ASC LIMIT 1",
            $table, $directory, $zone,
            $net,
            'host'
        ));
        if ($host !== null) {
            $host_address = sprintf('%d:%d/%d', $zone, $net, (int) $host);
            $host_aka = self::directory_address($host_address, $directory, $zones);
            if ($host_address !== $address && !in_array($host_aka, array_column($candidates, 'address'), true)) {
                $candidates[] = ['address' => $host_aka, 'type' => 'host'];
            }
        }
        return $candidates;
    }

    /** Extract a node's advertised BinkP endpoint from its nodelist flags. */
    public static function connection_details(array $entry): array
    {
        $host = '';
        $binkp = false;
        $port = 24554;
        foreach (explode(',', (string) ($entry['flags'] ?? '')) as $flag) {
            $flag = trim($flag);
            if (stripos($flag, 'INA:') === 0) {
                $host = trim(substr($flag, 4));
            } elseif (preg_match('/^IBN(?::(\d{1,5}))?$/i', $flag, $matches)) {
                $binkp = true;
                if (!empty($matches[1]) && (int) $matches[1] >= 1 && (int) $matches[1] <= 65535) {
                    $port = (int) $matches[1];
                }
            }
        }
        return [
            'binkp' => $binkp,
            'host' => $host,
            'port' => $port,
        ];
    }

    /** A FidoNet node without continuous mail or additional online hours advertises only ZMH. */
    public static function zmh_only(array $entry): bool
    {
        if (!empty($entry['directory_zone'])) {
            return false;
        }
        $flags = array_map('trim', explode(',', (string) ($entry['flags'] ?? '')));
        foreach ($flags as $flag) {
            if (in_array(strtoupper($flag), ['ZMH', 'ZMHONLY'], true)) {
                return true;
            }
        }
        foreach ($flags as $flag) {
            if (in_array(strtoupper($flag), ['CM', 'ICM'], true) || preg_match('/^T[A-X]{2}$/iD', $flag)) {
                return false;
            }
        }
        $details = self::connection_details($entry);
        return !empty($details['binkp']) && ($entry['status'] ?? '') === '';
    }

    /** Load the small script used to search the directory from peer settings. */
    public static function enqueue_admin_script(string $hook_suffix): void
    {
        if ($hook_suffix !== CM_FIDO_Settings::admin_page_hook()) {
            return;
        }
        wp_enqueue_script(
            'cm-fido-node-lookup',
            CM_FIDO_URL . 'assets/cm-fido-node-lookup.js',
            [],
            (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-node-lookup.js'),
            true
        );
        wp_localize_script('cm-fido-node-lookup', 'cmFidoNodeLookup', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('cm_fido_nodelist_lookup'),
            'searching' => __('Searching nodelist…', 'anything-goes-bbs'),
            'minimum' => __('Enter at least two characters to search.', 'anything-goes-bbs'),
            'noResults' => __('No matching nodelist entries found. You can still enter any FTN address manually.', 'anything-goes-bbs'),
            'error' => __('Nodelist search failed. You can still enter any FTN address manually.', 'anything-goes-bbs'),
            'select' => __('Use this node', 'anything-goes-bbs'),
            'binkp' => __('BinkP', 'anything-goes-bbs'),
            'notAdvertised' => __('BinkP endpoint not advertised in this entry.', 'anything-goes-bbs'),
            'hostMissing' => __('BinkP is listed, but the nodelist entry has no INA hostname.', 'anything-goes-bbs'),
            'sysopLabel' => __('Sysop', 'anything-goes-bbs'),
            'statusLabel' => __('Nodelist status', 'anything-goes-bbs'),
            'routingLabel' => __('Outbound routing', 'anything-goes-bbs'),
            'noRoute' => __('No configured outbound route is available for this address.', 'anything-goes-bbs'),
            'viaLabel' => __('Via', 'anything-goes-bbs'),
            'messageAddressLabel' => __('Message routing AKA', 'anything-goes-bbs'),
            'candidateLabel' => __('Nodelist candidates', 'anything-goes-bbs'),
            'enabledPeer' => __('enabled peer', 'anything-goes-bbs'),
            'peerNotConfigured' => __('not configured as an enabled peer', 'anything-goes-bbs'),
            'hubLabel' => __('Hub', 'anything-goes-bbs'),
            'hostLabel' => __('Host', 'anything-goes-bbs'),
            'searchTitle' => __('Search results', 'anything-goes-bbs'),
            'addressLabel' => __('Address', 'anything-goes-bbs'),
            'typeLabel' => __('Type / status', 'anything-goes-bbs'),
            'systemLabel' => __('System', 'anything-goes-bbs'),
            'locationLabel' => __('Location', 'anything-goes-bbs'),
            'routeLabel' => __('Route', 'anything-goes-bbs'),
            'searchFailed' => __('Nodelist search failed. Please try again.', 'anything-goes-bbs'),
            'limitNote' => __('Showing up to 25 entries. Refine the search by address, system name, location, sysop, zone, or net.', 'anything-goes-bbs'),
        ]);
    }

    /** Search the stored directory for the administrator's peer editor. */
    public static function ajax_lookup(): void
    {
        check_ajax_referer('cm_fido_nodelist_lookup', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to search the nodelist.', 'anything-goes-bbs')], 403);
        }

        self::maybe_install();
        $query = is_string($_POST['query'] ?? null) ? trim(sanitize_text_field(wp_unslash($_POST['query']))) : '';
        if (strlen($query) < 2) {
            wp_send_json_success(['results' => []]);
        }
        $directory = filter_var(wp_unslash($_POST['directory_zone'] ?? 0), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>65535]]);
        $zones = self::isolated_zones();
        if ($directory === false || ($directory !== 0 && !isset($zones[$directory]))) {
            wp_send_json_error(['message'=>__('Select a configured nodelist.', 'anything-goes-bbs')], 400);
        }
        $rows = self::search_entries($query, $directory);
        $results = [];
        $local_settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $local_zone = $directory ?: CM_FIDO_FTN_Networks::zone((string) ($local_settings['primary_aka'] ?? ''));
        $enabled_peers = [];
        foreach ((array) get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []) as $peer_row) {
            if (is_array($peer_row) && !empty($peer_row['enabled'])) {
                $peer_aka = CM_FIDO_FTN_Networks::canonical_aka((string) ($peer_row['address'] ?? ''));
                if ($peer_aka !== null) {
                    $enabled_peers[$peer_aka] = true;
                }
            }
        }
        foreach ($rows as $row) {
            if ($directory === 0 && isset($zones[(int) $row['zone']])) {
                continue;
            }
            $address = self::directory_address((string) $row['address'], $directory, $zones);
            $endpoint = self::connection_details($row);
            $routing = class_exists('CM_FIDO_Messages') ? CM_FIDO_Messages::preview_outbound_route($address) : null;
            $route_candidates = [];
            foreach (self::routing_candidates($address, $local_zone) as $candidate) {
                $candidate_aka = CM_FIDO_FTN_Networks::canonical_aka($candidate['address']);
                $route_candidates[] = $candidate + ['configured'=>isset($enabled_peers[$candidate_aka])];
            }
            $results[] = [
                'address' => $address,
                'entry_type' => (string) $row['entry_type'],
                'status' => (string) $row['status'],
                'system_name' => (string) $row['system_name'],
                'location' => (string) $row['location'],
                'sysop' => (string) $row['sysop'],
                'phone' => (string) $row['phone'],
                'flags' => (string) $row['flags'],
                'zmh_only' => self::zmh_only($row),
                'binkp' => $endpoint['binkp'],
                'host' => $endpoint['host'],
                'port' => $endpoint['port'],
                'routing' => $routing,
                'route_candidates' => $route_candidates,
            ];
        }
        wp_send_json_success(['results' => $results]);
    }

    private static function search_entries(string $query, int $directory): array
    {
        global $wpdb;
        $table = self::table_name();
        if (preg_match('/^zone\s+(\d{1,5})$/i', $query, $zone_query) && (int) $zone_query[1] <= 65535) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            return (array) $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE directory_zone=%d AND zone=%d ORDER BY net,node LIMIT 25",
                $table, $directory, (int) $zone_query[1]
            ), ARRAY_A);
        }
        if (preg_match('/^net\s+(\d{1,5}):(\d{1,5})$/i', $query, $net_query) && (int) $net_query[1] <= 65535 && (int) $net_query[2] <= 65535) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            return (array) $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE directory_zone=%d AND zone=%d AND net=%d ORDER BY node LIMIT 25",
                $table, $directory, (int) $net_query[1],
                (int) $net_query[2]
            ), ARRAY_A);
        }
        $aka = CM_FIDO_FTN_Networks::canonical_aka($query);
        $like = '%' . $wpdb->esc_like($aka !== null ? CM_FIDO_FTN_Networks::numeric($aka) : $query) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Search only the selected stored directory.
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE directory_zone=%d AND (address LIKE %s OR system_name LIKE %s OR location LIKE %s OR sysop LIKE %s)
             ORDER BY zone,net,node LIMIT 25',
            $table, $directory, $like, $like, $like, $like
        ), ARRAY_A);
    }

    /** Default scheduled update configuration. */
    public static function config(): array
    {
        $config = get_option(self::CONFIG_OPTION_NAME, []);
        if (!is_array($config)) {
            $config = [];
        }
        return array_merge([
            'enabled' => CM_FIDO_External_Service_Defaults::enabledByDefault(),
            'frequency' => 'daily',
            'weekly_day' => 5,
        ], $config);
    }

    /** Ensure exactly one update event is scheduled according to settings. */
    public static function ensure_schedule(): void
    {
        self::ensure_sources();
        $scheduled = wp_next_scheduled(self::CRON_HOOK);
        if (empty(self::config()['enabled']) || self::source(0)['mode'] !== 'legacy') {
            if ($scheduled) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
            }
            return;
        }
        if (!$scheduled) {
            self::schedule_next();
        }
    }

    /** Recreate the recurring event after an administrator changes its cadence. */
    private static function schedule_next(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        $config = self::config();
        if (empty($config['enabled']) || self::source(0)['mode'] !== 'legacy') {
            return;
        }

        self::schedule_download($config, self::CRON_HOOK, []);
    }

    private static function schedule_download(array $config, string $hook, array $args): void
    {
        $timezone = wp_timezone();
        $now = new DateTimeImmutable('now', $timezone);
        $first_run = $now->setTime(3, 0, 0);
        $frequency = $config['frequency'] === 'weekly' ? 'weekly' : 'daily';

        if ($frequency === 'daily') {
            if ($first_run <= $now) {
                $first_run = $first_run->modify('+1 day');
            }
        } else {
            $weekday = max(0, min(6, (int) $config['weekly_day']));
            $days_ahead = ($weekday - (int) $now->format('w') + 7) % 7;
            if ($days_ahead === 0 && $first_run <= $now) {
                $days_ahead = 7;
            }
            if ($days_ahead > 0) {
                $first_run = $first_run->modify('+' . $days_ahead . ' days');
            }
        }

        wp_schedule_event($first_run->getTimestamp(), $frequency, $hook, $args);
    }

    /** Save cron controls and reschedule the event. */
    public static function save_schedule(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_nodelist_save_schedule');
        $frequency = is_string($_POST['frequency'] ?? null) ? sanitize_key(wp_unslash($_POST['frequency'])) : 'daily';
        if (!in_array($frequency, ['daily', 'weekly'], true)) {
            $frequency = 'daily';
        }
        $weekly_day = is_string($_POST['weekly_day'] ?? null) ? absint(wp_unslash($_POST['weekly_day'])) : 5;
        if ($weekly_day > 6) {
            $weekly_day = 5;
        }
        $enabled = sanitize_key(wp_unslash($_POST['enabled'] ?? '')) === '1' ? 1 : 0;
        update_option(self::CONFIG_OPTION_NAME, [
            'enabled' => $enabled,
            'frequency' => $frequency,
            'weekly_day' => $weekly_day,
        ], false);
        self::schedule_next();
        self::set_notice('success', [__('Nodelist update schedule saved.', 'anything-goes-bbs')]);
        self::redirect_to_settings();
    }

    /** Run the scheduled refresh and record failures in the PHP error log. */
    public static function scheduled_update(): void
    {
        $config = self::config();
        if (empty($config['enabled']) || self::source(0)['mode'] !== 'legacy') {
            return;
        }
        $result = self::update_directory();
        self::source_log(0, 'FidoNet download', $result);
        if (is_wp_error($result)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Record operational nodelist updates for the site administrator.
            error_log('[cm_fido] Nodelist update failed: ' . $result->get_error_message());
        } elseif (!empty($result['changed'])) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Record operational nodelist updates for the site administrator.
            error_log(sprintf(
                '[cm_fido] Nodelist updated: edition=%s entries=%d updated_at=%s',
                $result['edition'],
                $result['count'],
                $result['updated_at']
            ));
        }
    }

    /** Run the update from the administrator's manual button. */
    public static function manual_update(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_nodelist_update');
        if (self::source(0)['mode'] !== 'legacy') {
            self::set_notice('error', [__('Source changed. Check the current FidoNet settings.', 'anything-goes-bbs')]);
            self::redirect_to_settings();
        }
        $result = self::update_directory();
        self::source_log(0, 'FidoNet download', $result);
        if (is_wp_error($result)) {
            $message = $result->get_error_message();
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Record operational nodelist updates for the site administrator.
            error_log('[cm_fido] Manual nodelist update failed: ' . $message);
            self::set_notice('error', [$message]);
        } else {
            $message = !empty($result['changed'])
                ? sprintf(
                    /* translators: 1: edition identifier, 2: number of entries. */
                    __('Nodelist %1$s imported with %2$d entries.', 'anything-goes-bbs'),
                    $result['edition'],
                    $result['count']
                )
                : __('The downloaded nodelist matches the copy already stored; no database changes were needed.', 'anything-goes-bbs');
            self::set_notice('success', [$message]);
            if (!empty($result['changed'])) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Record operational nodelist updates for the site administrator.
                error_log(sprintf(
                    '[cm_fido] Nodelist updated manually: edition=%s entries=%d updated_at=%s',
                    $result['edition'],
                    $result['count'],
                    $result['updated_at']
                ));
            }
        }
        self::redirect_to_settings();
    }

    /** Import the administrator's plain-text nodelist for one configured zone. */
    public static function upload_zone(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_nodelist_upload');
        $zone = filter_var(wp_unslash($_POST['directory_zone'] ?? null), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>65535]]);
        $zones = self::isolated_zones();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the PHP upload before reading its private temporary path.
        $file = $_FILES['nodelist_file'] ?? [];
        if ($zone === false || ($zone !== 0 && !isset($zones[$zone]))) {
            $result = new WP_Error('nodelist_zone_invalid', __('Select a configured isolated FTN zone.', 'anything-goes-bbs'));
        } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            $result = new WP_Error('nodelist_upload_invalid', __('Choose a text or ZIP nodelist and upload it again.', 'anything-goes-bbs'));
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded read of the verified PHP upload. The file is never published.
            $body = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_DOWNLOAD_BYTES);
            $result = self::import_source($zone, (string) $body, 'Manual upload');
            self::source_log($zone, 'Manual upload', $result);
        }
        if (is_wp_error($result)) {
            self::set_notice('error', [$result->get_error_message()]);
        } else {
            self::set_notice('success', [sprintf(
                /* translators: 1: edition identifier, 2: network or local AKA, 3: entry count. */
                __('Nodelist %1$s is stored for %2$s (%3$d entries).', 'anything-goes-bbs'),
                $result['edition'], $zones[$zone] ?? 'FidoNet', $result['count']
            )]);
        }
        self::redirect_to_settings();
    }

    /** @return array|WP_Error */
    public static function import_zone(int $zone, string $body)
    {
        if (!isset(self::isolated_zones()[$zone])) {
            return new WP_Error('nodelist_zone_invalid', __('Select a configured isolated FTN zone.', 'anything-goes-bbs'));
        }
        if ($body === '' || strlen($body) >= self::MAX_DOWNLOAD_BYTES) {
            return new WP_Error('nodelist_size_error', __('The nodelist was empty or exceeded the 2 MiB safety limit.', 'anything-goes-bbs'));
        }
        self::maybe_install();
        $parsed = self::parse_nodelist($body, $zone);
        return is_wp_error($parsed) ? $parsed : self::store_directory($parsed, $zone);
    }

    /** Validate, download, parse, and replace the stored directory if changed. */
    private static function update_directory()
    {
        self::maybe_install();
        $download = wp_remote_get(self::SOURCE_URL, [
            'timeout' => 60,
            'redirection' => 5,
            'limit_response_size' => self::MAX_DOWNLOAD_BYTES,
            'headers' => [
                'Accept' => 'text/plain, application/octet-stream;q=0.9, */*;q=0.1',
                'User-Agent' => 'Fido-For-WordPress/' . (defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : 'dev'),
            ],
        ]);
        if (is_wp_error($download)) {
            return self::record_failure(new WP_Error('nodelist_download_failed', sprintf(
                /* translators: %s is a network error. */
                __('Could not download the nodelist: %s', 'anything-goes-bbs'),
                $download->get_error_message()
            )));
        }
        $status = (int) wp_remote_retrieve_response_code($download);
        if ($status < 200 || $status >= 300) {
            return self::record_failure(new WP_Error('nodelist_http_error', sprintf(
                /* translators: %d is an HTTP status code. */
                __('The nodelist server returned HTTP %d.', 'anything-goes-bbs'),
                $status
            )));
        }
        $body = wp_remote_retrieve_body($download);
        if (!is_string($body) || $body === '' || strlen($body) >= self::MAX_DOWNLOAD_BYTES) {
            return self::record_failure(new WP_Error('nodelist_size_error', __('The nodelist response was empty or exceeded the 2 MiB safety limit.', 'anything-goes-bbs')));
        }

        $parsed = self::parse_nodelist($body);
        if (is_wp_error($parsed)) {
            return self::record_failure($parsed);
        }

        $result = self::store_directory($parsed, 0);
        return is_wp_error($result) ? self::record_failure($result) : $result;
    }

    private static function state_option(int $directory): string
    {
        return $directory === 0 ? self::OPTION_NAME : self::OPTION_NAME . '_zone_' . $directory;
    }

    /** Serialize updates to a directory so its edition describes the last committed rows. */
    private static function store_directory(array $parsed, int $directory)
    {
        global $wpdb;
        $lock = 'cm_fido_nodelist_' . md5(DB_NAME . ':' . $wpdb->prefix . ':' . $directory);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exclude concurrent imports for this directory.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return new WP_Error('nodelist_import_busy', __('This nodelist is already being updated. Try again after the current import.', 'anything-goes-bbs'));
        }
        try {
            $result = self::write_directory($parsed, $directory);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped import lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (!is_wp_error($result) && !empty($result['changed']) && class_exists('CM_FIDO_Messages')) {
            CM_FIDO_Messages::routes_updated($directory);
        }
        return $result;
    }

    private static function write_directory(array $parsed, int $directory)
    {
        $now = current_time('mysql', true);
        $option = self::state_option($directory);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare against the committed edition under the import lock, including in long-lived workers.
        $state = maybe_unserialize($wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option)));
        if ($wpdb->last_error !== '') {
            return new WP_Error('directory_read', __('Could not verify the current edition.', 'anything-goes-bbs'));
        }
        if (!is_array($state)) {
            $state = [];
        }
        $guard = self::check_edition($parsed, $state);
        if (is_wp_error($guard)) { return $guard; }
        $state['last_checked_at'] = $now;
        $state['last_error'] = '';

        if (empty($parsed['rebuild']) && !empty($state['content_sha256']) && hash_equals((string) $state['content_sha256'], $parsed['sha256'])) {
            $state['edition'] = $parsed['edition'];
            $state['header'] = $parsed['header'];
            $state['crc'] = $parsed['crc'];
            if (!update_option($option, $state, false) && get_option($option) !== $state) {
                return new WP_Error('directory_state', __('Could not save the checked edition.', 'anything-goes-bbs'));
            }
            return [
                'changed' => false,
                'edition' => $parsed['edition'],
                'count' => (int) ($state['entry_count'] ?? 0),
                'updated_at' => (string) ($state['last_updated_at'] ?? ''),
            ];
        }

        $state = [
            'edition' => $parsed['edition'],
            'header' => $parsed['header'],
            'crc' => $parsed['crc'],
            'content_sha256' => $parsed['sha256'],
            'entry_count' => count($parsed['entries']),
            'last_checked_at' => $now,
            'last_updated_at' => $now,
            'last_error' => '',
        ];
        $stored = self::replace_entries($parsed['entries'], $directory, $state);
        if (is_wp_error($stored)) {
            return $stored;
        }

        return [
            'changed' => true,
            'edition' => $parsed['edition'],
            'count' => count($parsed['entries']),
            'updated_at' => $now,
        ];
    }

    /** Record the time and reason for a failed check without touching node rows. */
    private static function record_failure(WP_Error $error): WP_Error
    {
        $state = get_option(self::OPTION_NAME, []);
        if (!is_array($state)) {
            $state = [];
        }
        $state['last_checked_at'] = current_time('mysql', true);
        $state['last_error'] = $error->get_error_message();
        update_option(self::OPTION_NAME, $state, false);
        return $error;
    }

    /** Parse a full FTS-5000 list and verify its header CRC before import. */
    private static function parse_nodelist(string $body, int $directory = 0)
    {
        if (strpos(substr($body, 0, 512), '<html') !== false || stripos(substr($body, 0, 512), '<!doctype') !== false) {
            return new WP_Error('nodelist_not_text', __('The nodelist server returned HTML instead of a nodelist.', 'anything-goes-bbs'));
        }
        $body = preg_replace('/\x1A\z/', '', $body);
        if (!is_string($body) || strpos($body, "\x1A") !== false || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) {
            return new WP_Error('nodelist_control_character', __('The nodelist contains an unexpected control character.', 'anything-goes-bbs'));
        }

        // Normalize platform line endings while retaining the required CRLF
        // representation for the FTS-5000 CRC calculation.
        $lf_body = str_replace(["\r\n", "\r"], "\n", $body);
        $lf_body = rtrim($lf_body, "\n") . "\n";
        $lines = explode("\n", substr($lf_body, 0, -1));
        $header = (string) array_shift($lines);
        if (!preg_match('/Day number\s+(\d{1,3})\s*:\s*(\d{1,5})\s*$/i', $header, $matches)) {
            return new WP_Error('nodelist_header_invalid', __('The nodelist header did not contain a valid day number and CRC.', 'anything-goes-bbs'));
        }
        $day = (int) $matches[1];
        $expected_crc = (int) $matches[2];
        if ($day < 1 || $day > 366 || $expected_crc > 65535 || count($lines) < 2) {
            return new WP_Error('nodelist_header_range', __('The nodelist header values or file contents were invalid.', 'anything-goes-bbs'));
        }

        $crc_data = implode("\r\n", $lines) . "\r\n";
        if (self::crc16_xmodem($crc_data) !== $expected_crc) {
            return new WP_Error('nodelist_crc_invalid', __('The nodelist CRC did not match its header. The stored directory was left unchanged.', 'anything-goes-bbs'));
        }

        $zone = null;
        $net = null;
        $entries = [];
        foreach ($lines as $line_number => $line) {
            if ($line === '' || $line[0] === ';') {
                continue;
            }
            $fields = str_getcsv($line, ',', '"', '\\');
            if (count($fields) < 7) {
                return new WP_Error('nodelist_record_invalid', sprintf(
                    /* translators: %d is a one-based line number. */
                    __('Nodelist data line %d has fewer than seven fields.', 'anything-goes-bbs'),
                    $line_number + 2
                ));
            }
            $keyword = trim((string) $fields[0]);
            $number_text = trim((string) $fields[1]);
            if (!ctype_digit($number_text)) {
                return new WP_Error('nodelist_node_invalid', sprintf(
                    /* translators: %d is a one-based line number. */
                    __('Nodelist data line %d has an invalid node number.', 'anything-goes-bbs'),
                    $line_number + 2
                ));
            }
            $number = (int) $number_text;
            if ($number < 1 || $number > ($directory === 0 ? 32767 : 65535)) {
                return new WP_Error('nodelist_node_range', sprintf(
                    /* translators: %d is a one-based line number. */
                    __('Nodelist data line %d has a node number outside the FTS-5000 range.', 'anything-goes-bbs'),
                    $line_number + 2
                ));
            }

            if (strcasecmp($keyword, 'Zone') === 0) {
                if ($directory !== 0 && $number !== $directory) {
                    return new WP_Error('nodelist_wrong_zone', sprintf(
                        /* translators: 1: zone in the uploaded list, 2: selected isolated zone. */
                        __('The nodelist contains zone %1$d. The selected directory accepts only zone %2$d.', 'anything-goes-bbs'),
                        $number, $directory
                    ));
                }
                $zone = $number;
                $net = $number;
                $entries[] = self::make_entry($zone, $net, 0, 'zone', '', $fields);
                continue;
            }
            if (strcasecmp($keyword, 'Region') === 0) {
                if ($zone === null) {
                    return new WP_Error('nodelist_hierarchy_invalid', __('A Region entry appeared before a Zone entry.', 'anything-goes-bbs'));
                }
                $net = $number;
                $entries[] = self::make_entry($zone, $net, 0, 'region', '', $fields);
                continue;
            }
            if (strcasecmp($keyword, 'Host') === 0) {
                if ($zone === null) {
                    return new WP_Error('nodelist_hierarchy_invalid', __('A Host entry appeared before a Zone entry.', 'anything-goes-bbs'));
                }
                $net = $number;
                $entries[] = self::make_entry($zone, $net, 0, 'host', '', $fields);
                continue;
            }
            if ($zone === null || $net === null) {
                return new WP_Error('nodelist_hierarchy_invalid', __('A member or Hub entry appeared before its Zone and net entries.', 'anything-goes-bbs'));
            }
            if (strcasecmp($keyword, 'Hub') === 0) {
                $entries[] = self::make_entry($zone, $net, $number, 'hub', '', $fields);
                continue;
            }

            $status = in_array(strtolower($keyword), ['pvt', 'hold', 'down'], true) ? ucfirst(strtolower($keyword)) : '';
            $entries[] = self::make_entry($zone, $net, $number, 'node', $status, $fields);
        }

        if ($zone === null || $entries === []) {
            return new WP_Error('nodelist_empty', __('No valid nodelist entries were found.', 'anything-goes-bbs'));
        }
        $year = '';
        if (preg_match('/\b(19|20)\d{2}\b/', $header, $year_match)) {
            $year = $year_match[0];
        }
        $edition = ($year !== '' ? $year . '-' : '') . sprintf('%03d', $day) . '-' . sprintf('%05d', $expected_crc);

        return [
            'header' => $header,
            'edition' => $edition,
            'crc' => $expected_crc,
            'sha256' => hash('sha256', serialize($entries)),
            'entries' => $entries,
        ];
    }

    /** Calculate the FTS-5000 CRC-16 (polynomial 0x1021, initial value 0). */
    private static function crc16_xmodem(string $data): int
    {
        $crc = 0;
        $length = strlen($data);
        for ($index = 0; $index < $length; $index++) {
            $crc ^= ord($data[$index]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }
        return $crc;
    }

    /** Map one nodelist row into a database record. */
    private static function make_entry(int $zone, int $net, int $node, string $type, string $status, array $fields): array
    {
        $flags = array_slice($fields, 7);
        return [
            'zone' => $zone,
            'net' => $net,
            'node' => $node,
            'address' => sprintf('%d:%d/%d', $zone, $net, $node),
            'entry_type' => $type,
            'status' => $status,
            'system_name' => trim((string) ($fields[2] ?? '')),
            'location' => trim((string) ($fields[3] ?? '')),
            'sysop' => trim((string) ($fields[4] ?? '')),
            'phone' => trim((string) ($fields[5] ?? '')),
            'speed' => trim((string) ($fields[6] ?? '')),
            'flags' => implode(',', array_map('trim', $flags)),
        ];
    }

    /** Replace only this directory in a single transaction after a complete parse. */
    private static function replace_entries(array $entries, int $directory, array $state)
    {
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        $table_status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name=%s', $table), ARRAY_A);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Edition metadata must roll back with the entries.
        $options_status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name=%s', $wpdb->options), ARRAY_A);
        if (strcasecmp((string) ($table_status['Engine'] ?? ''), 'InnoDB') !== 0
            || strcasecmp((string) ($options_status['Engine'] ?? ''), 'InnoDB') !== 0
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Start the atomic directory import on this connection.
            || $wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('nodelist_transaction_failed', __('Updating a nodelist requires transactional database storage.', 'anything-goes-bbs'));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE directory_zone=%d', $table, $directory)) === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return new WP_Error('nodelist_table_clear_failed', __('Could not clear the existing nodelist table; no update was applied.', 'anything-goes-bbs'));
        }
        foreach ($entries as $entry) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert($table, $entry + ['directory_zone'=>$directory], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d']);
            if ($inserted === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('nodelist_insert_failed', __('A database error occurred while importing the nodelist. The previous directory was preserved.', 'anything-goes-bbs'));
            }
        }
        $option = self::state_option($directory);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit edition and node rows together before exposing the new edition to other workers.
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')
             ON DUPLICATE KEY UPDATE option_value=VALUES(option_value), autoload='no'",
            $wpdb->options, $option, maybe_serialize($state)
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if ($saved === false || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nodelist_commit_failed', __('The nodelist update could not be committed.', 'anything-goes-bbs'));
        }
        wp_cache_delete($option, 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('alloptions', 'options');
        return true;
    }

    /** Enforce the administrator capability for nodelist changes. */
    private static function require_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage the FidoNet nodelist.', 'anything-goes-bbs'));
        }
    }

    /** Store a one-time notice for the current administrator. */
    private static function set_notice(string $type, array $messages): void
    {
        set_transient(self::NOTICE_KEY . (int) get_current_user_id(), [
            'type' => $type,
            'messages' => $messages,
        ], MINUTE_IN_SECONDS);
    }

    /** Redirect to the plugin settings page. */
    private static function redirect_to_settings(): void
    {
        wp_safe_redirect(CM_FIDO_Settings::card_url('nodelist'));
        exit;
    }

    /** Reuse the same network names in directory and peer search controls. */
    public static function render_directory_selector(bool $include_fidonet = true, int $selected_zone = 0): void
    {
        $zones = self::isolated_zones();
        if ($zones === []) {
            return;
        }
        ?>
        <label><?php esc_html_e('Nodelist network', 'anything-goes-bbs'); ?>
            <select class="cm-fido-nodelist-directory" <?php if (!$include_fidonet) echo 'name="directory_zone"'; ?>>
                <?php if ($include_fidonet) : ?>
                    <option value="0"><?php esc_html_e('FidoNet', 'anything-goes-bbs'); ?></option>
                <?php endif; ?>
                <?php foreach ($zones as $zone => $aka) : ?>
                    <option value="<?php echo (int) $zone; ?>" <?php selected($selected_zone, $zone); ?>><?php echo esc_html($aka); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php
    }

    /** Render nodelist controls, update status, and a small directory search. */
    public static function render_admin_panel(): void
    {
        global $wpdb;
        $state = get_option(self::OPTION_NAME, []);
        if (!is_array($state)) {
            $state = [];
        }
        $notice_key = self::NOTICE_KEY . (int) get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && !empty($notice['messages'])) {
            $notice_class = isset($notice['type']) && $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($notice_class) . ' inline"><ul>';
            foreach ((array) $notice['messages'] as $message) {
                echo '<li>' . esc_html((string) $message) . '</li>';
            }
            echo '</ul></div>';
            delete_transient($notice_key);
        }

        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $entry_count = $table_exists ? (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE directory_zone=0', $table)) : 0;
        $config = self::config();
        ?>
        <p><?php echo esc_html__('The full distribution nodelist is downloaded, CRC-checked, parsed, and stored in its own indexed database table. It is separate from remote-node credentials and passwords.', 'anything-goes-bbs'); ?></p>
        <table class="widefat striped" style="max-width: 900px">
            <tbody>
                <tr><th scope="row"><?php echo esc_html__('Stored edition', 'anything-goes-bbs'); ?></th><td><?php echo esc_html((string) ($state['edition'] ?? __('Not downloaded', 'anything-goes-bbs'))); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html__('Entries', 'anything-goes-bbs'); ?></th><td><?php echo esc_html(number_format_i18n($entry_count)); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html__('Last checked', 'anything-goes-bbs'); ?></th><td><?php echo esc_html(self::format_local_time((string) ($state['last_checked_at'] ?? ''))); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html__('Last successful update', 'anything-goes-bbs'); ?></th><td><?php echo esc_html(self::format_local_time((string) ($state['last_updated_at'] ?? ''))); ?></td></tr>
                <?php if (!empty($state['header'])) : ?><tr><th scope="row"><?php echo esc_html__('Nodelist header', 'anything-goes-bbs'); ?></th><td><?php echo esc_html((string) $state['header']); ?></td></tr><?php endif; ?>
                <?php if (!empty($state['last_error'])) : ?><tr><th scope="row"><?php echo esc_html__('Last error', 'anything-goes-bbs'); ?></th><td><?php echo esc_html((string) $state['last_error']); ?></td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php self::source_panel(); ?>
        <?php if (self::source(0)['mode'] === 'legacy') : ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" style="margin-top: 12px">
            <input type="hidden" name="action" value="cm_fido_nodelist_update" />
            <?php wp_nonce_field('cm_fido_nodelist_update'); ?>
            <?php submit_button(__('Download and update nodelist now', 'anything-goes-bbs'), 'secondary', 'submit', false); ?>
        </form>

        <h3><?php echo esc_html__('Automatic updates', 'anything-goes-bbs'); ?></h3>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_nodelist_save_schedule" />
            <?php wp_nonce_field('cm_fido_nodelist_save_schedule'); ?>
            <p><label><input type="checkbox" name="enabled" value="1" <?php checked(!empty($config['enabled'])); ?> /> <?php echo esc_html__('Enable scheduled nodelist checks', 'anything-goes-bbs'); ?></label></p>
            <p>
                <label for="cm-fido-nodelist-frequency"><?php echo esc_html__('Check frequency', 'anything-goes-bbs'); ?></label>
                <select id="cm-fido-nodelist-frequency" name="frequency">
                    <option value="daily" <?php selected($config['frequency'], 'daily'); ?>><?php echo esc_html__('Daily; import only when changed', 'anything-goes-bbs'); ?></option>
                    <option value="weekly" <?php selected($config['frequency'], 'weekly'); ?>><?php echo esc_html__('Weekly', 'anything-goes-bbs'); ?></option>
                </select>
                <label for="cm-fido-nodelist-weekday"><?php echo esc_html__('Weekly day', 'anything-goes-bbs'); ?></label>
                <select id="cm-fido-nodelist-weekday" name="weekly_day">
                    <?php foreach ([__('Sunday', 'anything-goes-bbs'), __('Monday', 'anything-goes-bbs'), __('Tuesday', 'anything-goes-bbs'), __('Wednesday', 'anything-goes-bbs'), __('Thursday', 'anything-goes-bbs'), __('Friday', 'anything-goes-bbs'), __('Saturday', 'anything-goes-bbs')] as $day => $label) : ?>
                        <option value="<?php echo (int) $day; ?>" <?php selected((int) $config['weekly_day'], $day); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="description"><?php echo esc_html__('Runs at 3:00 a.m. in the WordPress site timezone. Daily checks are recommended for the configured source; the table is rewritten only when parsed directory entries change. WordPress cron runs when the site receives traffic.', 'anything-goes-bbs'); ?></p>
            <?php submit_button(__('Save nodelist schedule', 'anything-goes-bbs'), 'secondary'); ?>
        </form>

        <?php endif; ?>
        <?php $zones = self::isolated_zones(); ?>
        <?php if ($zones !== []) : ?>
            <h3><?php esc_html_e('Isolated-zone nodelists', 'anything-goes-bbs'); ?></h3>
            <table class="widefat striped" style="max-width: 900px">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Local AKA', 'anything-goes-bbs'); ?></th>
                    <th scope="col"><?php esc_html_e('Stored edition', 'anything-goes-bbs'); ?></th>
                    <th scope="col"><?php esc_html_e('Entries', 'anything-goes-bbs'); ?></th>
                    <th scope="col"><?php esc_html_e('Last successful update', 'anything-goes-bbs'); ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($zones as $zone => $aka) :
                        $edition = (array) get_option(self::state_option($zone), []);
                        ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($aka); ?></th>
                            <td><?php echo esc_html((string) ($edition['edition'] ?? __('Not uploaded', 'anything-goes-bbs'))); ?></td>
                            <td><?php echo esc_html(number_format_i18n((int) ($edition['entry_count'] ?? 0))); ?></td>
                            <td><?php echo esc_html(self::format_local_time((string) ($edition['last_updated_at'] ?? ''))); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" enctype="multipart/form-data" style="margin-top: 12px">
                <input type="hidden" name="action" value="cm_fido_nodelist_upload" />
                <?php wp_nonce_field('cm_fido_nodelist_upload'); ?>
                <label><?php esc_html_e('Upload destination', 'anything-goes-bbs'); ?>
                    <select name="directory_zone" required>
                        <option value=""><?php esc_html_e('Select network', 'anything-goes-bbs'); ?></option>
                        <?php foreach ([0=>'FidoNet'] + $zones as $id => $label) : ?>
                            <option value="<?php echo (int) $id; ?>"><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?php esc_html_e('Text or ZIP nodelist', 'anything-goes-bbs'); ?> <input type="file" name="nodelist_file" required /></label>
                <?php submit_button(__('Upload nodelist', 'anything-goes-bbs'), 'secondary', 'submit', false); ?>
                <p class="description"><?php esc_html_e('Upload a complete text or ZIP nodelist for the selected directory.', 'anything-goes-bbs'); ?></p>
            </form>

        <h3><?php echo esc_html__('Search stored nodes', 'anything-goes-bbs'); ?></h3>
        <div class="cm-fido-directory-search">
            <?php self::render_directory_selector(); ?>
            <label class="screen-reader-text" for="cm-fido-nodelist-search"><?php echo esc_html__('Search address, system, location, sysop, zone, or net', 'anything-goes-bbs'); ?></label>
            <input id="cm-fido-nodelist-search" type="search" class="regular-text cm-fido-directory-search-input" autocomplete="off" placeholder="<?php echo esc_attr__('Address, system, location, Zone 1, or Net 1:105', 'anything-goes-bbs'); ?>" />
            <button type="button" class="button button-secondary cm-fido-directory-search-submit"><?php echo esc_html__('Search nodelist', 'anything-goes-bbs'); ?></button>
            <div class="cm-fido-directory-search-results" aria-live="polite" style="margin-top: 12px"></div>
        </div>
        <?php
    }

    /** Format the stored WordPress-local timestamp for display. */
    private static function format_local_time(string $mysql_time): string
    {
        if ($mysql_time === '') {
            return __('Never', 'anything-goes-bbs');
        }
        $timestamp = mysql2date('U', $mysql_time, false);
        if (!$timestamp) {
            return $mysql_time;
        }
        return get_date_from_gmt($mysql_time, get_option('date_format') . ' ' . get_option('time_format'));
    }
}
