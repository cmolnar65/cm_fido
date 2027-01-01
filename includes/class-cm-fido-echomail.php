<?php
/**
 * Public, area-scoped FTN echomail storage, tossing, and portal.
 *
 * Echomail is deliberately stored separately from private netmail.
 *
 * @package CM_Fido
 */

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-ftn-networks.php';

require_once __DIR__ . '/class-cm-fido-external-service-defaults.php';

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once __DIR__ . '/class-cm-fido-packed-message.php';
require_once __DIR__ . '/class-cm-fido-ansi.php';

final class CM_FIDO_EchoMail
{
    private const DB_VERSION = '8';
    private const BULK_AREA_FIELDS = ['enabled', 'moderated', 'downloadable', 'sysop_only'];
    private const DB_VERSION_OPTION = 'cm_fido_echomail_db_version';
    private const ROUTE_VERSION_OPTION = 'cm_fido_echomail_route_version';
    private const MAX_PACKET_BYTES = 10485760;
    private const MAX_MESSAGE_BYTES = 1048576;
    private const MAX_PACKET_MESSAGES = 2000;
    private const PAGE_SIZE = 25;
    private const BACKBONE_SOURCE_URL = 'https://ftp.csc.fi/pub/msdos/Mirrors/zeus/backbone/backbone.na';
    private const BACKBONE_SCHEDULE_OPTION = 'cm_fido_backbone_schedule_enabled';
    private const BACKBONE_CACHE_OPTION = 'cm_fido_backbone_na_cache';
    private const BACKBONE_CRON_HOOK = 'cm_fido_refresh_backbone_na';
    private const OUTBOUND_CRON_HOOK = 'cm_fido_process_echo_outbound_queue';

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 101);
        add_action('template_redirect', [self::class, 'dispatch_route'], 1);
        add_action('init', [self::class, 'maybe_install'], 0);
        add_action('init', [self::class, 'schedule_backbone_refresh'], 20);
        add_filter('cron_schedules', [self::class, 'add_backbone_cron_interval']);
        add_action(self::BACKBONE_CRON_HOOK, [self::class, 'scheduled_backbone_refresh']);
        add_action(self::OUTBOUND_CRON_HOOK, [self::class, 'process_outbound_queue']);
        add_action('admin_menu', [self::class, 'add_admin_menu']);
        add_action('admin_post_cm_fido_echo_save_area', [self::class, 'save_area']);
        add_action('admin_post_cm_fido_echo_save_bulk', [self::class, 'save_bulk_area_settings']);
        add_action('admin_post_cm_fido_echo_refresh_backbone', [self::class, 'refresh_backbone_action']);
        add_action('admin_post_cm_fido_echo_save_backbone_schedule', [self::class, 'save_backbone_schedule']);
        add_action('admin_post_cm_fido_echo_areafix_request', [self::class, 'areafix_request']);
        add_action('admin_post_cm_fido_echo_area_action', [self::class, 'area_action']);
        add_action('admin_post_cm_fido_echo_message_action', [self::class, 'message_action']);
        add_action('admin_post_cm_fido_echo_quarantine_action', [self::class, 'quarantine_action']);
        add_action('admin_post_cm_fido_echo_quarantine_area_action', [self::class, 'quarantine_area_action']);
        add_action('admin_post_cm_fido_echo_submit', [self::class, 'submit_post']);
        add_action('admin_post_cm_fido_echo_view_mode', [self::class, 'view_mode_action']);
        add_action('admin_post_cm_fido_echo_mark_all_read', [self::class, 'mark_all_read_action']);
    }

    public static function activate(): void
    {
        self::install_tables();
        self::register_routes();
        flush_rewrite_rules(false);
        update_option(self::ROUTE_VERSION_OPTION, '2', false);
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::BACKBONE_CRON_HOOK);
        wp_clear_scheduled_hook(self::OUTBOUND_CRON_HOOK);
        flush_rewrite_rules(false);
    }

    /** Register the weekly refresh interval used by the advisory backbone list. */
    public static function add_backbone_cron_interval(array $schedules): array
    {
        $schedules['cm_fido_weekly'] = [
            'interval' => WEEK_IN_SECONDS,
            'display' => __('Once weekly', 'anything-goes-bbs'),
        ];
        return $schedules;
    }

    public static function backbone_schedule_enabled(): bool
    {
        return in_array(get_option(self::BACKBONE_SCHEDULE_OPTION, CM_FIDO_External_Service_Defaults::enabledByDefault()), [1, '1'], true);
    }

    /** Retain the existing schedule when enabled; remove it when disabled. */
    public static function schedule_backbone_refresh(): void
    {
        $scheduled = wp_next_scheduled(self::BACKBONE_CRON_HOOK);
        if (!self::backbone_schedule_enabled()) {
            if ($scheduled) {
                wp_clear_scheduled_hook(self::BACKBONE_CRON_HOOK);
            }
            return;
        }
        if (!$scheduled) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'cm_fido_weekly', self::BACKBONE_CRON_HOOK);
        }
    }

    /** Guard against stale cron events after the sysop disables the schedule. */
    public static function scheduled_backbone_refresh(): void
    {
        if (self::backbone_schedule_enabled()) {
            self::refresh_backbone_list();
        }
    }

    public static function save_backbone_schedule(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage the backbone area list schedule.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare an exact HTTP method.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        check_admin_referer('cm_fido_echo_save_backbone_schedule');
        $enabled = is_string($_POST['enabled'] ?? null) && sanitize_key(wp_unslash($_POST['enabled'])) === '1' ? 1 : 0;
        update_option(self::BACKBONE_SCHEDULE_OPTION, $enabled, false);
        $success = self::backbone_schedule_enabled() === (bool) $enabled;
        if ($success) {
            self::schedule_backbone_refresh();
            $scheduled = (bool) wp_next_scheduled(self::BACKBONE_CRON_HOOK);
            $success = $scheduled === (bool) $enabled;
        }
        set_transient('cm_fido_echomail_backbone_notice_' . (int) get_current_user_id(), [
            'type' => $success ? 'success' : 'error',
            'message' => $success
                ? __('BACKBONE.NA update schedule saved.', 'anything-goes-bbs')
                : __('Could not save or apply the BACKBONE.NA update schedule. Check scheduled tasks and try again.', 'anything-goes-bbs'),
        ], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail'));
        exit;
    }

    /** Fetch and validate BACKBONE.NA, preserving the previous cache on failure. */
    public static function refresh_backbone_list(): bool
    {
        $response = wp_remote_get(self::BACKBONE_SOURCE_URL, [
            'timeout' => 20,
            'redirection' => 3,
            'limit_response_size' => 2097152,
            'headers' => ['Accept' => 'text/plain'],
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }
        $body = wp_remote_retrieve_body($response);
        if (!is_string($body) || $body === '' || strlen($body) > 2097152) {
            return false;
        }
        $entries = self::parse_backbone_list($body);
        if (count($entries) < 25) {
            return false;
        }
        update_option(self::BACKBONE_CACHE_OPTION, [
            'entries' => $entries,
            'fetched_at' => current_time('mysql', true),
            'source_url' => self::BACKBONE_SOURCE_URL,
        ], false);
        return true;
    }

    /** Parse the BACKBONE.NA fixed-column list into area-tag and description pairs. */
    private static function parse_backbone_list(string $contents): array
    {
        $entries = [];
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        foreach ($lines as $line) {
            $line = rtrim($line, "\t \0\x0B");
            if ($line === '' || preg_match('/[^\x20-\x7E\t]/', $line)) {
                continue;
            }
            if (!preg_match('/^(\S{1,64})(?:[\t ]{2,}(.*))?$/D', $line, $matches)) {
                continue;
            }
            $tag = strtoupper((string) $matches[1]);
            if (in_array($tag[0], ['+', '-', ';'], true) || strpbrk($tag, '<>') !== false || preg_match('/[\x00-\x20\x7F]/', $tag)) {
                continue;
            }
            $description = trim((string) ($matches[2] ?? ''));
            $entries[$tag] = substr($description, 0, 300);
        }
        ksort($entries, SORT_STRING);
        return $entries;
    }

    /** Handle the administrator's on-demand BACKBONE.NA refresh. */
    public static function refresh_backbone_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to refresh the backbone area list.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_echo_refresh_backbone');
        $success = self::refresh_backbone_list();
        set_transient('cm_fido_echomail_backbone_notice_' . (int) get_current_user_id(), [
            'type' => $success ? 'success' : 'error',
            'message' => $success
                ? __('BACKBONE.NA area list refreshed.', 'anything-goes-bbs')
                : __('BACKBONE.NA could not be refreshed. The previous cached list was kept.', 'anything-goes-bbs'),
        ], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail'));
        exit;
    }

    public static function maybe_install(): void
    {
        if (!CM_FIDO_Schema::current(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            self::install_tables();
        }
        if (get_option(self::ROUTE_VERSION_OPTION) !== '2') {
            self::register_routes();
            flush_rewrite_rules(false);
            update_option(self::ROUTE_VERSION_OPTION, '2', false);
        }
    }

    public static function areas_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_areas';
    }

    public static function messages_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_messages';
    }

    private static function user_state_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_user_area_state';
    }

    public static function thread_state_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_user_thread_state';
    }

    /** Single replies opened out of order, without advancing the whole conversation. */
    public static function individual_reads_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_individual_reads';
    }

    private static function quarantine_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_quarantine';
    }

    private static function deliveries_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_deliveries';
    }

    /** Reserved for future Areafix requests from remote downlinks; no handler is exposed yet. */
    private static function links_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_echo_area_links';
    }

    private static function install_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $areas = self::areas_table();
        $messages = self::messages_table();
        $state = self::user_state_table();
        $thread_state = self::thread_state_table();
        $quarantine = self::quarantine_table();
        $deliveries = self::deliveries_table();
        $links = self::links_table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$areas} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_tag varchar(64) NOT NULL,
            network_zone smallint unsigned NOT NULL DEFAULT 0,
            wire_area_tag varchar(64) DEFAULT NULL,
            display_name varchar(160) NOT NULL DEFAULT '',
            description text NOT NULL,
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            downloadable tinyint(1) unsigned NOT NULL DEFAULT 1,
            sysop_only tinyint(1) unsigned NOT NULL DEFAULT 0,
            uplink_address varchar(128) NOT NULL DEFAULT '',
            moderated tinyint(1) unsigned NOT NULL DEFAULT 0,
            moderator_user_id bigint(20) unsigned NULL,
            next_message_number bigint(20) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_tag (area_tag),
            UNIQUE KEY network_area (network_zone,wire_area_tag),
            KEY enabled_tag (enabled,area_tag)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$messages} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_id bigint(20) unsigned NOT NULL,
            message_number bigint(20) unsigned NULL,
            parent_id bigint(20) unsigned NULL,
            thread_root_number bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(24) NOT NULL DEFAULT 'published',
            source_type varchar(16) NOT NULL DEFAULT 'inbound',
            network_status varchar(16) NOT NULL DEFAULT 'local',
            author_name varchar(72) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            ansi_source longtext NULL,
            msgid varchar(255) NOT NULL DEFAULT '',
            reply_msgid varchar(255) NOT NULL DEFAULT '',
            dedupe_key char(64) NOT NULL,
            origin_line varchar(255) NOT NULL DEFAULT '',
            origin_address varchar(128) NOT NULL DEFAULT '',
            control_data longtext NOT NULL,
            ftn_date varchar(20) NOT NULL DEFAULT '',
            packet_sha256 char(64) NOT NULL DEFAULT '',
            packet_source varchar(128) NOT NULL DEFAULT '',
            packet_destination varchar(128) NOT NULL DEFAULT '',
            created_by_user_id bigint(20) unsigned NULL,
            created_by_packet_id bigint(20) unsigned NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_message_number (area_id,message_number),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY area_status_number (area_id,status,message_number),
            KEY area_created (area_id,created_at),
            KEY parent_id (parent_id),
            KEY area_thread (area_id,thread_root_number,status,message_number),
            KEY msgid (msgid(191))
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$state} (
            user_id bigint(20) NOT NULL,
            area_id bigint(20) unsigned NOT NULL,
            subscribed tinyint(1) unsigned NOT NULL DEFAULT 0,
            last_read_message_number bigint(20) unsigned NOT NULL DEFAULT 0,
            group_threads tinyint(1) unsigned NOT NULL DEFAULT 1,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (user_id,area_id),
            KEY area_subscription (area_id,subscribed)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$thread_state} (
            user_id bigint(20) NOT NULL,
            area_id bigint(20) unsigned NOT NULL,
            thread_root_number bigint(20) unsigned NOT NULL,
            last_read_message_number bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (user_id,area_id,thread_root_number),
            KEY area_thread_read (area_id,thread_root_number,last_read_message_number)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        $individual = self::individual_reads_table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$individual} (
            user_id bigint(20) NOT NULL,
            area_id bigint(20) unsigned NOT NULL,
            message_number bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (user_id,area_id,message_number)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$quarantine} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_tag varchar(64) NOT NULL DEFAULT '',
            network_zone smallint unsigned NOT NULL DEFAULT 0,
            reason varchar(64) NOT NULL,
            detail text NOT NULL,
            message_data longtext NOT NULL,
            packet_sha256 char(64) NOT NULL DEFAULT '',
            message_key char(64) NOT NULL DEFAULT '',
            packet_source varchar(128) NOT NULL DEFAULT '',
            packet_destination varchar(128) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY area_received (area_tag,received_at),
            KEY packet_sha256 (packet_sha256),
            UNIQUE KEY message_key (message_key)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$deliveries} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint(20) unsigned NOT NULL,
            area_id bigint(20) unsigned NOT NULL,
            peer_address varchar(128) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'queued',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            next_attempt_at datetime NOT NULL,
            last_error text NOT NULL,
            packet_filename varchar(128) NOT NULL DEFAULT '',
            packet_sha256 char(64) NOT NULL DEFAULT '',
            packet_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            sent_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY message_peer (message_id,peer_address),
            KEY peer_status_due (peer_address,status,next_attempt_at),
            KEY area_status (area_id,status)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$links} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_id bigint(20) unsigned NOT NULL,
            peer_address varchar(128) NOT NULL,
            direction varchar(12) NOT NULL DEFAULT 'downlink',
            status varchar(16) NOT NULL DEFAULT 'pending',
            request_source varchar(16) NOT NULL DEFAULT 'areafix',
            request_msgid varchar(255) NOT NULL DEFAULT '',
            request_key char(64) NOT NULL,
            requested_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            decided_at datetime NULL,
            decided_by_user_id bigint(20) unsigned NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_peer_direction (area_id,peer_address,direction),
            UNIQUE KEY request_key (request_key),
            KEY peer_status (peer_address,status),
            KEY area_status (area_id,status)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if ((int) get_option(self::DB_VERSION_OPTION, 0) < 4
            && CM_FIDO_Schema::needsMigration(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            // Backfill stable thread roots for messages stored before thread views existed.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->query($wpdb->prepare('UPDATE %i SET thread_root_number=message_number WHERE parent_id IS NULL AND thread_root_number=0 AND message_number IS NOT NULL', $messages)) === false) {
                CM_FIDO_Schema::invalidate(self::DB_VERSION_OPTION, self::DB_VERSION);
                return;
            }
            do {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                if ($wpdb->query($wpdb->prepare('UPDATE %i child INNER JOIN %i parent ON parent.id=child.parent_id SET child.thread_root_number=parent.thread_root_number WHERE child.message_number IS NOT NULL AND parent.thread_root_number>0 AND child.thread_root_number<>parent.thread_root_number', $messages, $messages)) === false) {
                    CM_FIDO_Schema::invalidate(self::DB_VERSION_OPTION, self::DB_VERSION);
                    return;
                }
                $updated = (int) $wpdb->rows_affected;
            } while ($updated > 0);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->query($wpdb->prepare('UPDATE %i SET thread_root_number=message_number WHERE thread_root_number=0 AND message_number IS NOT NULL', $messages)) === false) {
                CM_FIDO_Schema::invalidate(self::DB_VERSION_OPTION, self::DB_VERSION);
                return;
            }
            // Preserve existing area-wide read state when migrating to per-thread cursors.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (user_id,area_id,thread_root_number,last_read_message_number,updated_at) SELECT s.user_id,m.area_id,m.thread_root_number,LEAST(MAX(m.message_number),s.last_read_message_number),UTC_TIMESTAMP() FROM %i s INNER JOIN %i m ON m.area_id=s.area_id AND m.status=\'published\' AND m.message_number IS NOT NULL GROUP BY s.user_id,m.area_id,m.thread_root_number,s.last_read_message_number', $thread_state, $state, $messages)) === false) {
                CM_FIDO_Schema::invalidate(self::DB_VERSION_OPTION, self::DB_VERSION);
                return;
            }
        }
        CM_FIDO_Schema::mark(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    public static function register_routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/echomail/?$', 'index.php?cm_fido_route=echomail-groups');
        CM_FIDO_BBS_URL::addRule('/echomail/([^/]+)/new/?$', 'index.php?cm_fido_route=echomail-compose&cm_fido_echo_area=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/echomail/([^/]+)/thread/([0-9]+)/?$', 'index.php?cm_fido_route=echomail-thread&cm_fido_echo_area=$matches[1]&cm_fido_echo_number=$matches[2]');
        CM_FIDO_BBS_URL::addRule('/echomail/([^/]+)/([0-9]+)/?$', 'index.php?cm_fido_route=echomail-message&cm_fido_echo_area=$matches[1]&cm_fido_echo_number=$matches[2]');
        CM_FIDO_BBS_URL::addRule('/echomail/([^/]+)/?$', 'index.php?cm_fido_route=echomail-area&cm_fido_echo_area=$matches[1]');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = 'cm_fido_echo_area';
        $vars[] = 'cm_fido_echo_number';
        $vars[] = 'cm_fido_echo_page';
        return $vars;
    }

    public static function enqueue_assets(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!in_array($route, ['echomail-groups', 'echomail-area', 'echomail-message', 'echomail-thread', 'echomail-compose'], true)) {
            return;
        }
        if ((string) get_query_var('cm_fido_route') === 'echomail-area') {
            wp_enqueue_script('cm-fido-mark-read', CM_FIDO_URL . 'assets/cm-fido-mark-read.js', [], CM_FIDO_VERSION, true);
        }
        $path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        wp_enqueue_style('cm-fido-netmail', CM_FIDO_URL . 'assets/cm-fido-netmail.css', [], is_file($path) ? (string) filemtime($path) : CM_FIDO_VERSION);
    }

    /** Count echomail areas in a staged packet without importing or changing it. */
    public static function count_packet_areas(string $path): array
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) < 60 || strlen($bytes) > self::MAX_PACKET_BYTES) {
            return [];
        }
        try {
            $records = self::parse_packet($bytes);
        } catch (Throwable $error) {
            return [];
        }
        $counts = [];
        foreach ($records as $record) {
            if (empty($record['is_echo'])) {
                continue;
            }
            $area_tag = self::normalize_area_tag((string) ($record['area_tag'] ?? '')) ?: '(unknown)';
            $counts[$area_tag] = ($counts[$area_tag] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }

    /** Parse and toss echomail from an authenticated, packet-validated Type-2 packet. */
    public static function import_packet(string $path, array $inspection, bool $authenticated, string $auto_add_uplink = ''): array
    {
        if (!$authenticated || (string) ($inspection['status'] ?? '') !== 'validated_pending_toss') {
            return ['status' => 'not_eligible', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'area_counts' => []];
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) < 60 || strlen($bytes) > self::MAX_PACKET_BYTES) {
            return ['status' => 'error', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'area_counts' => [], 'reason' => 'The staged packet could not be read or exceeds the packet limit.'];
        }
        $packet_hash = hash('sha256', $bytes);
        $packet_source = (string) ($inspection['packet_source'] ?? '');
        $packet_destination = (string) ($inspection['packet_destination'] ?? '');
        $zone = (int) ($inspection['network_zone'] ?? 0);
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        if (!self::matches_inbound_network($zone, $packet_source, $packet_destination, $zones)) {
            return ['status' => 'error', 'reason' => 'The validated packet no longer matches its FTN network.'];
        }
        try {
            $records = self::parse_packet($bytes);
        } catch (Throwable $error) {
            return ['status' => 'error', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'area_counts' => [], 'reason' => 'Echomail toss rejected malformed packet framing; the staged packet was retained.'];
        }

        $result = ['status' => 'complete', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'errors' => 0, 'skipped_netmail' => 0, 'sysop_notifications' => 0, 'notification_errors' => 0, 'area_counts' => []];
        $unknown_area_tags = [];
        $result['auto_added_areas'] = [];
        $auto_add_uplink = self::normalize_peer_address($auto_add_uplink) ?: '';
        foreach ($records as $record) {
            if (!$record['is_echo']) {
                $result['skipped_netmail']++;
                continue;
            }
            $area_tag = self::normalize_area_tag((string) ($record['area_tag'] ?? '')) ?: '(unknown)';
            if (!isset($result['area_counts'][$area_tag])) {
                $result['area_counts'][$area_tag] = ['received' => 0, 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'errors' => 0];
            }
            $result['area_counts'][$area_tag]['received']++;
            if ($record['reason'] !== '') {
                if (self::quarantine_message($record, $record['reason'], $packet_hash, $packet_source, $packet_destination, $zone)) {
                    $result['quarantined']++;
                    $result['area_counts'][$area_tag]['quarantined']++;
                } else {
                    $result['errors']++;
                    $result['area_counts'][$area_tag]['errors']++;
                }
                continue;
            }
            $area = self::find_inbound_area($area_tag, $zone, $packet_source);
            if (!$area && $auto_add_uplink !== '') {
                [$area, $created] = $zone === 0 ? self::auto_add_area($area_tag, $auto_add_uplink)
                    : self::auto_add_isolated_area($area_tag, $zone, $packet_source, $auto_add_uplink);
                if ($created) {
                    $result['auto_added_areas'][] = $area_tag;
                }
            }
            if (!$area) {
                if (self::quarantine_message($record, 'unknown_area', $packet_hash, $packet_source, $packet_destination, $zone)) {
                    $result['quarantined']++;
                    $result['area_counts'][$area_tag]['quarantined']++;
                    if ($zone === 0) {
                        $unknown_area_tags[strtoupper((string) $record['area_tag'])] = (string) $record['area_tag'];
                    }
                } else {
                    $result['errors']++;
                    $result['area_counts'][$area_tag]['errors']++;
                }
                continue;
            }
            $saved = self::store_message($record, $area, [
                'status' => 'published',
                'source_type' => 'inbound',
                'packet_sha256' => $packet_hash,
                'packet_source' => $packet_source,
                'packet_destination' => $packet_destination,
            ]);
            if ($saved === 'duplicate') {
                $result['duplicates']++;
                $result['area_counts'][$area_tag]['duplicates']++;
            } elseif ($saved === 'error') {
                if (self::quarantine_message($record, 'storage_error', $packet_hash, $packet_source, $packet_destination, $zone)) {
                    $result['quarantined']++;
                    $result['area_counts'][$area_tag]['quarantined']++;
                } else {
                    $result['errors']++;
                    $result['area_counts'][$area_tag]['errors']++;
                }
            } else {
                $result['imported']++;
                $result['area_counts'][$area_tag]['imported']++;
            }
        }
        foreach ($unknown_area_tags as $area_tag) {
            if (self::refresh_unknown_area_notice($area_tag)) {
                $result['sysop_notifications']++;
            } else {
                $result['notification_errors']++;
            }
        }
        return $result;
    }

    /** Refresh a deduplicated private Sysop notice with the current quarantine count for an unknown tag. */
    private static function refresh_unknown_area_notice(string $area_tag): bool
    {
        global $wpdb;
        $area_tag = self::normalize_area_tag($area_tag);
        if ($area_tag === null || !class_exists('CM_FIDO_Messages')) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $count = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE area_tag=%s AND reason=\'unknown_area\' AND network_zone=0',
            self::quarantine_table(), $area_tag));
        $url = admin_url('admin.php?page=cm-fido-echomail');
        if ($count > 0) {
            /* translators: Echomail area tag. */
            $subject = sprintf(__('Unknown echomail area: %s', 'anything-goes-bbs'), $area_tag);
            $body = sprintf(
                "Warning: %1\$s echomail message(s) for area %2\$s are quarantined.\n\nCreate and enable the area with this exact tag under Settings → Fido Echomail Areas, then retry the messages. To discard them, use the bulk delete for this area on the same page.\n\nReview: %3\$s",
                number_format_i18n($count),
                $area_tag,
                $url
            );
        } else {
            /* translators: Echomail area tag. */
            $subject = sprintf(__('Resolved: echomail area %s', 'anything-goes-bbs'), $area_tag);
            $body = sprintf(
                "No quarantined messages remain for the unknown echomail area %1\$s. This notice will be refreshed if new messages for this tag arrive.\n\nReview areas: %2\$s",
                $area_tag,
                $url
            );
        }
        return CM_FIDO_Messages::upsert_sysop_notice('unknown-echo-area:' . strtoupper($area_tag), $subject, $body);
    }

    /** Parse a complete Type-2 packet into echo and non-echo message records. */
    public static function parse_packet(string $bytes): array
    {
        if (strlen($bytes) < 60 || self::u16le($bytes, 18) !== 2) {
            throw new RuntimeException('Unsupported packet header.');
        }
        $records = [];
        $position = 58;
        $length = strlen($bytes);
        $terminated = false;
        while ($position + 2 <= $length) {
            $type = self::u16le($bytes, $position);
            if ($type === 0) {
                $terminated = ($position === $length - 2);
                break;
            }
            $packed = CM_FIDO_Packed_Message::read($bytes, $position, self::MAX_MESSAGE_BYTES);
            $record = self::parse_message($packed['header'], $packed['body']);
            $record['raw_header'] = base64_encode($packed['raw_header']);
            $record['raw_body'] = base64_encode($packed['body']);
            $records[] = $record;
            if (count($records) > self::MAX_PACKET_MESSAGES) {
                throw new RuntimeException('Packet contains too many messages.');
            }
            $position = $packed['next'];
        }
        if (!$terminated) {
            throw new RuntimeException('Packet terminator is missing or packet has trailing data.');
        }
        return $records;
    }

    /** Parse control information while keeping the display body separate. */
    public static function parse_message(string $header, string $raw_body): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $raw_body) ?: [];
        $area_line_index = null;
        $area_tag = '';
        foreach ($lines as $index => $line) {
            if (preg_match('/^\x01?AREA:/i', $line)) {
                $area_line_index = $index;
                $area_tag = trim(substr($line, stripos($line, 'AREA:') + 5));
                break;
            }
        }
        $is_echo = $area_line_index !== null;
        if (!$is_echo) {
            return ['is_echo' => false, 'area_tag' => '', 'reason' => '', 'record' => []];
        }
        $reason = '';
        if ($area_line_index !== 0) {
            $reason = 'area_line_not_first';
        } elseif (self::normalize_area_tag($area_tag) === null) {
            $reason = 'invalid_area_tag';
        }
        $area_tag = self::normalize_area_tag($area_tag) ?? self::safe_area_tag($area_tag);
        $charset = '';
        foreach ($lines as $line) {
            if (isset($line[0]) && $line[0] === "\x01" && preg_match('/^\x01CHRS:\s*([^\s]+)/i', $line, $matches)) {
                $charset = $matches[1];
                break;
            }
        }
        $kludges = [];
        $seen_by = [];
        $path = [];
        $visible = [];
        $msgid = '';
        $reply_msgid = '';
        $origin_line = '';
        foreach ($lines as $index => $line) {
            if ($index === $area_line_index) {
                continue;
            }
            if ($index === 0 && preg_match('/^\x01?AREA:/i', $line)) {
                continue;
            }
            if (isset($line[0]) && $line[0] === "\x01") {
                $kludges[] = $line;
                $control = trim(substr($line, 1));
                if (preg_match('/^MSGID:\s*(.+)$/i', $control, $matches)) {
                    $msgid = trim($matches[1]);
                } elseif (preg_match('/^REPLY:\s*(.+)$/i', $control, $matches)) {
                    $reply_msgid = trim($matches[1]);
                } elseif (preg_match('/^PATH:?\s*(.*)$/i', $control, $matches)) {
                    $path[] = trim($matches[1]);
                }
                continue;
            }
            if (preg_match('/^\s*SEEN-BY:?\s*(.*)$/i', $line, $matches)) {
                $seen_by[] = trim($matches[1]);
                continue;
            }
            if (preg_match('/^\s*\* Origin:\s*(.*)$/i', $line, $matches)) {
                $origin_line = trim($matches[0]);
            }
            $visible[] = $line;
        }
        if ($reason === '' && (!$seen_by || trim(implode(' ', $seen_by)) === '')) {
            $reason = 'missing_seen_by';
        }
        $charset = self::normalize_charset($charset);
        $from = self::fixed_string($header, 70, 36);
        $subject = self::fixed_string($header, 106, 72);
        $date = self::fixed_string($header, 14, 20);
        $origin_address = '';
        if ($origin_line !== '' && preg_match('/\(([^()]+)\)\s*$/', $origin_line, $matches)) {
            $origin_address = trim($matches[1]);
        }
        $decoded = self::decode_text(implode("\n", $visible), $charset);
        // Retain the historical input to the fallback duplicate fingerprint.
        $body = self::decode_body($decoded);
        $record = [
            'area_tag' => $area_tag,
            'author_name' => self::clean_text(self::decode_text($from, $charset), 72),
            'subject' => self::clean_text(self::decode_text($subject, $charset), 255),
            'body' => $body,
            'ansi_source' => CM_FIDO_ANSI::source($raw_body, $decoded),
            'msgid' => self::clean_text($msgid, 255),
            'reply_msgid' => self::clean_text($reply_msgid, 255),
            'origin_line' => self::clean_text($origin_line, 255),
            'origin_address' => self::clean_text($origin_address, 128),
            'control_data' => wp_json_encode(['kludges' => $kludges, 'seen_by' => $seen_by, 'path' => $path, 'charset' => $charset]),
            'ftn_date' => self::clean_text($date, 20),
            'raw_header' => base64_encode($header),
            'raw_body' => base64_encode($raw_body),
        ];
        return ['is_echo' => true, 'area_tag' => $area_tag, 'reason' => $reason, 'record' => $record] + $record;
    }

    private static function normalize_area_tag(string $tag): ?string
    {
        $tag = strtoupper(trim($tag));
        if ($tag === '' || $tag[0] === '+' || $tag[0] === '-' || preg_match('/[\x00-\x20\x7F]/', $tag) || !preg_match('/^[A-Z0-9_.-]{1,64}$/D', $tag)) {
            return null;
        }
        return $tag;
    }

    /** Normalize an AreaFix tag while allowing printable FTN punctuation used by the published lists. */
    private static function normalize_areafix_area_tag(string $tag): ?string
    {
        $tag = strtoupper(trim($tag));
        if ($tag === '' || strlen($tag) > 64 || preg_match('/[^\x21-\x7E]/', $tag) || in_array($tag[0], ['+', '-', '%'], true)) {
            return null;
        }
        return $tag;
    }

    private static function safe_area_tag(string $tag): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '', strtoupper(trim($tag))) ?? '', 0, 64);
    }

    private static function normalize_charset(string $charset): string
    {
        $charset = strtoupper($charset);
        $aliases = ['IBMPC' => 'CP437', 'IBMPC850' => 'CP850', 'LATIN-1' => 'ISO-8859-1', 'UTF8' => 'UTF-8'];
        return $aliases[$charset] ?? $charset;
    }

    private static function decode_text(string $text, string $charset): string
    {
        $aliases = ['CP437' => 'CP437', 'CP850' => 'CP850', 'CP866' => 'CP866', 'ISO-8859-1' => 'ISO-8859-1', 'WINDOWS-1252' => 'Windows-1252'];
        $source = $aliases[strtoupper($charset)] ?? ($charset === '' ? 'CP437' : '');
        if ($source !== '' && function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//TRANSLIT', $text);
            if (is_string($converted)) {
                return $converted;
            }
        }
        return function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8($text, true) : $text;
    }

    private static function decode_body(string $body): string
    {
        $body = preg_replace('/\x00|[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body) ?? '';
        return function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8($body, true) : $body;
    }

    private static function clean_text(string $value, int $limit): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Standalone packet tools use the native fallback before WordPress loads.
        $value = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value, true) : strip_tags($value);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $limit, 'UTF-8');
        }
        return substr($value, 0, $limit);
    }

    private static function fixed_string(string $bytes, int $offset, int $length): string
    {
        $value = substr($bytes, $offset, $length);
        $nul = strpos($value, "\0");
        return trim($nul === false ? $value : substr($value, 0, $nul));
    }

    private static function u16le(string $bytes, int $offset): int
    {
        if ($offset < 0 || strlen($bytes) < $offset + 2) {
            throw new RuntimeException('Packet ended inside a 16-bit field.');
        }
        return (int) unpack('vvalue', substr($bytes, $offset, 2))['value'];
    }

    /** Create only a missing area. A concurrent creator keeps its chosen uplink. */
    private static function auto_add_area(string $tag, string $uplink): array
    {
        global $wpdb;
        if (self::normalize_area_tag($tag) !== $tag || self::find_area_by_tag($tag)) {
            return [self::find_inbound_area($tag, 0, ''), false];
        }

        $table = self::areas_table();
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (area_tag,display_name,description,enabled,uplink_address,created_at,updated_at)
             VALUES (%s,%s,'',1,%s,%s,%s) ON DUPLICATE KEY UPDATE id=id",
            $table, $tag, $tag, $uplink, $now, $now));
        if ($inserted === false) {
            return [null, false];
        }
        $area = self::find_inbound_area($tag, 0, '');
        if ($inserted === 1 && $area && class_exists('CM_FIDO_QWK_State')) {
            CM_FIDO_QWK_State::register_area('echo', (int) $area->id);
        }
        return [$area, $inserted === 1];
    }

    private static function matches_inbound_network(int $zone, string $source, string $destination, array $zones): bool
    {
        return CM_FIDO_FTN_Networks::scope($source, $zones) === $zone
            && CM_FIDO_FTN_Networks::scope($destination, $zones) === $zone
            && ($zone === 0 || self::normalize_peer_address($destination) === ($zones[$zone] ?? ''));
    }

    private static function find_inbound_area(string $tag, int $zone, string $source): ?object
    {
        if ($zone === 0) {
            $area = self::find_area_by_tag($tag, true);
            return $area && empty($area->network_zone) ? $area : null;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match the current network, wire tag and configured uplink.
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE network_zone=%d AND wire_area_tag=%s AND uplink_address=%s AND enabled=1 LIMIT 1',
            self::areas_table(), $zone, $tag, $source));
    }

    private static function auto_add_isolated_area(string $tag, int $zone, string $source, string $uplink): array
    {
        if ($source !== $uplink || self::normalize_area_tag($tag) !== $tag) {
            return [null, false];
        }
        global $wpdb;
        $local_tag = $zone . '.' . $tag;
        if (strlen($local_tag) > 64) {
            $local_tag = substr($local_tag, 0, 47) . '.' . substr(hash('sha256', $tag), 0, 16);
        }
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uniqueness protects concurrent auto-creation and existing local tags.
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (area_tag,network_zone,wire_area_tag,display_name,description,enabled,uplink_address,created_at,updated_at)
             VALUES (%s,%d,%s,%s,'',1,%s,%s,%s) ON DUPLICATE KEY UPDATE id=id",
            self::areas_table(), $local_tag, $zone, $tag, $tag, $source, $now, $now));
        $area = $inserted === false ? null : self::find_inbound_area($tag, $zone, $source);
        if ($inserted === 1 && $area && class_exists('CM_FIDO_QWK_State')) {
            CM_FIDO_QWK_State::register_area('echo', (int) $area->id);
        }
        return [$area, $inserted === 1];
    }

    private static function find_area_by_tag(string $tag, bool $enabled_only = false)
    {
        global $wpdb;
        $where = $enabled_only ? ' AND enabled=1' : '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The query appends only fixed SQL selected within this method. Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE area_tag=%s' . $where . ' LIMIT 1', self::areas_table(), $tag));
    }

    private static function dedupe_key(array $record, int $zone = 0): string
    {
        $scope = $zone === 0 ? '' : 'zone:' . $zone . ':';
        $msgid = trim((string) ($record['msgid'] ?? ''));
        if ($msgid !== '' && preg_match('/^\S+\s+\S+$/', $msgid)) {
            return hash('sha256', $scope . 'msgid:' . strtoupper((string) ($record['area_tag'] ?? '')) . ':' . strtolower($msgid));
        }
        $parts = [
            strtoupper((string) ($record['area_tag'] ?? '')),
            strtolower(trim((string) ($record['author_name'] ?? ''))),
            strtolower(trim((string) ($record['subject'] ?? ''))),
            trim((string) ($record['ftn_date'] ?? '')),
            trim((string) ($record['origin_address'] ?? '')),
            preg_replace('/\s+/', ' ', trim((string) ($record['body'] ?? ''))),
        ];
        return hash('sha256', $scope . 'fingerprint:' . implode("\0", $parts));
    }

    /** QWKnet is an independent public conference source, not an FTN delivery. */
    public static function import_qwknet(string $tag, string $hub, array $message): string
    {
        $area = self::find_area_by_tag($tag, true);
        if (!$area || !empty($area->network_zone) || (string) $area->uplink_address !== '') {
            return 'error';
        }
        $reply = (string) ($message['reply'] ?? '');
        return self::store_message([
            'area_tag' => $tag, 'author_name' => (string) $message['sender'],
            'subject' => (string) $message['subject'], 'body' => (string) $message['body'],
            'msgid' => 'QWKNET ' . $message['msgid'],
            'reply_msgid' => $reply !== '' && strlen($reply) <= 200 ? 'QWKNET ' . $reply : '',
            'origin_address' => 'QWKNET:' . $hub,
            'control_data' => wp_json_encode(['qwknet_hub' => $hub, 'via' => $message['via']]),
        ], $area, ['source_type' => 'qwknet', 'packet_source' => 'QWKNET:' . $hub]);
    }

    /** Store one message and assign its independent area sequence number. */
    private static function store_message(array $record, $area, array $extra): string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        try {
            $dedupe = self::dedupe_key($record, (int) ($area->network_zone ?? 0));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $exists = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key=%s LIMIT 1', self::messages_table(), $dedupe));
            if ($exists) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                $wpdb->query('COMMIT');
                return 'duplicate';
            }
            $number = self::allocate_message_number((int) $area->id);
            if ($number < 1) {
                throw new RuntimeException('Could not allocate an area message number.');
            }
            $parent_id = $extra['parent_id'] ?? self::find_parent_id((int) $area->id, (string) ($record['reply_msgid'] ?? ''));
            $thread_root = $number;
            if ($parent_id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $parent = $wpdb->get_row($wpdb->prepare('SELECT message_number,thread_root_number FROM %i WHERE id=%d AND area_id=%d LIMIT 1 FOR UPDATE', self::messages_table(), (int) $parent_id, (int) $area->id));
                if ($parent) {
                    $thread_root = (int) ($parent->thread_root_number ?: $parent->message_number);
                } else {
                    $parent_id = null;
                }
            }
            $insert = [
                'area_id' => (int) $area->id,
                'message_number' => $number,
                'parent_id' => $parent_id,
                'thread_root_number' => $thread_root,
                'status' => (string) ($extra['status'] ?? 'published'),
                'source_type' => (string) ($extra['source_type'] ?? 'inbound'),
                'network_status' => in_array(($extra['source_type'] ?? 'inbound'), ['inbound', 'qwknet'], true) ? 'received' : 'local',
                'author_name' => (string) ($record['author_name'] ?? ''),
                'subject' => (string) ($record['subject'] ?? ''),
                'body' => CM_FIDO_ANSI::storageText((string) ($record['body'] ?? ''), $record['ansi_source'] ?? null),
                'ansi_source' => $record['ansi_source'] ?? null,
                'msgid' => (string) ($record['msgid'] ?? ''),
                'reply_msgid' => (string) ($record['reply_msgid'] ?? ''),
                'dedupe_key' => $dedupe,
                'origin_line' => (string) ($record['origin_line'] ?? ''),
                'origin_address' => (string) ($record['origin_address'] ?? ''),
                'control_data' => (string) ($record['control_data'] ?? '{}'),
                'ftn_date' => (string) ($record['ftn_date'] ?? ''),
                'packet_sha256' => (string) ($extra['packet_sha256'] ?? ''),
                'packet_source' => (string) ($extra['packet_source'] ?? ''),
                'packet_destination' => (string) ($extra['packet_destination'] ?? ''),
                'created_by_user_id' => $extra['created_by_user_id'] ?? null,
                'created_by_packet_id' => $extra['created_by_packet_id'] ?? null,
                'created_at' => current_time('mysql', true),
            ];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert(self::messages_table(), $insert);
            if ($inserted === false) {
                if (stripos((string) $wpdb->last_error, 'duplicate') !== false) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                    $wpdb->query('ROLLBACK');
                    return 'duplicate';
                }
                throw new RuntimeException('Echomail row insert failed.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('COMMIT');
            return 'stored';
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return 'error';
        }
    }

    private static function find_parent_id(int $area_id, string $reply_msgid): ?int
    {
        if ($reply_msgid === '') {
            return null;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $parent_id = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE area_id=%d AND msgid=%s AND status=\'published\' LIMIT 1', self::messages_table(), $area_id, $reply_msgid));
        return $parent_id ? (int) $parent_id : null;
    }

    private static function allocate_message_number(int $area_id): int
    {
        global $wpdb;
        $areas = self::areas_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $number = (int) $wpdb->get_var($wpdb->prepare("SELECT next_message_number FROM %i WHERE id=%d FOR UPDATE", $areas, $area_id));
        if ($number < 1) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $updated = $wpdb->update($areas, ['next_message_number' => $number + 1, 'updated_at' => current_time('mysql', true)], ['id' => $area_id]);
        return $updated === false ? 0 : $number;
    }

    private static function quarantine_message(array $record, string $reason, string $packet_hash, string $source, string $destination, int $zone = 0): bool
    {
        global $wpdb;
        $message_key = self::dedupe_key($record, $zone);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $existing = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE message_key=%s LIMIT 1', self::quarantine_table(), $message_key));
        if ($existing) {
            return true;
        }
        $payload = wp_json_encode([
            'area_tag' => (string) ($record['area_tag'] ?? ''),
            'author_name' => (string) ($record['author_name'] ?? ''),
            'subject' => (string) ($record['subject'] ?? ''),
            'body_preview' => substr((string) ($record['body'] ?? ''), 0, 1200),
            'raw_header' => (string) ($record['raw_header'] ?? ''),
            'raw_body' => (string) ($record['raw_body'] ?? ''),
        ]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert(self::quarantine_table(), [
            'area_tag' => (string) ($record['area_tag'] ?? ''),
            'network_zone' => $zone,
            'reason' => $reason,
            'detail' => $reason === 'unknown_area' ? 'Area tag is not configured.' : ($reason === 'storage_error' ? 'Database insert failed.' : 'Echomail control data is malformed.'),
            'message_data' => (string) $payload,
            'packet_sha256' => $packet_hash,
            'message_key' => $message_key,
            'packet_source' => $source,
            'packet_destination' => $destination,
            'received_at' => current_time('mysql', true),
        ]) !== false;
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!in_array($route, ['echomail-groups', 'echomail-area', 'echomail-message', 'echomail-thread', 'echomail-compose'], true)) {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $area = self::terminal_area((string) get_query_var('cm_fido_echo_area'), ['user_id' => get_current_user_id()]);
        $message = null;
        $thread = [];
        $thread_read = 0;
        $message_unread = false;
        $number = absint(get_query_var('cm_fido_echo_number'));
        if ($route !== 'echomail-groups' && !$area) {
            status_header(404);
        } elseif ($route === 'echomail-message' && $area) {
            $message = self::get_published_message((int) $area->id, $number);
            status_header($message ? 200 : 404);
            if ($message) {
                $thread_read = self::thread_last_read((int) $area->id, (int) $message->thread_root_number);
                $message_unread = (int) $message->message_number > $thread_read;
                if ($message_unread && (int) $message->message_number !== (int) $message->thread_root_number) {
                    global $wpdb;
                    // A newer reply can be opened before its parent from a newest-first list.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current area visibility or update unread state in the shared reader tables.
                    $message_unread = $wpdb->query($wpdb->prepare(
                        'INSERT IGNORE INTO %i (user_id,area_id,message_number) VALUES (%d,%d,%d)',
                        self::individual_reads_table(), get_current_user_id(), $area->id, $number)) === 1;
                } elseif ($message_unread) {
                    self::mark_read((int) $area->id, $number, $number);
                }
            }
        } elseif ($route === 'echomail-thread' && $area) {
            $thread = self::get_published_thread((int) $area->id, $number);
            status_header($thread ? 200 : 404);
            if ($thread) {
                $thread_read = self::thread_last_read((int) $area->id, $number);
                self::mark_read((int) $area->id, $number, (int) end($thread)->message_number);
            }
        } else {
            status_header($area || $route === 'echomail-groups' ? 200 : 404);
        }
        if ($route === 'echomail-area' && $area) {
            CM_FIDO_Page_Layout::save_message_filter('echo', self::area_url((string) $area->area_tag));
        }
        nocache_headers();
        CM_FIDO_Page_Layout::header();
        echo '<div class="cm-fido-netmail cm-fido-echomail">';
        if ($route === 'echomail-groups') {
            self::render_groups();
        } elseif (!$area) {
            self::render_not_found();
        } elseif ($route === 'echomail-area') {
            self::render_area($area);
        } elseif ($route === 'echomail-message') {
            self::render_message($area, $message, $message_unread);
        } elseif ($route === 'echomail-thread') {
            self::render_thread($area, $thread, $thread_read);
        } else {
            self::render_compose($area);
        }
        echo '</div>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function render_groups(): void
    {
        global $wpdb;
        $user_id = get_current_user_id();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $network = isset($_GET['network']) && is_string($_GET['network']) ? sanitize_key(wp_unslash($_GET['network'])) : 'all';
        $filter = '';
        if ($network !== 'all') {
            $base = CM_FIDO_BBS_URL::url('echomail/');
            $zones = self::visibleZones($user_id);
            if (!ctype_digit($network) || !in_array((int)$network,$zones,true)) {
                echo wp_kses_post(CM_FIDO_Menu_Standard::back('messaging'));
                echo '<h1>Echomail Areas</h1><nav class="cm-fido-mail-actions" aria-label="Echomail networks">';
                foreach ($zones as $zone) {
                    echo '<a class="cm-fido-mail-button" href="'.esc_url(add_query_arg('network',$zone,$base)).'"><span class="cm-fido-bbs-card-title">'
                        .esc_html(CM_FIDO_Menu_Standard::label($zone)).'</span></a>';
                }
                echo '<a class="cm-fido-mail-button" href="'.esc_url($base).'">All areas</a></nav>';
                return;
            }
            $filter = ' AND ('.self::CATEGORY_ZONE.')='.(int)$network;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The optional predicate is fixed zone SQL plus a validated integer.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $areas = $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, COALESCE(s.subscribed,0) AS subscribed, (SELECT COUNT(*) FROM %i total_messages WHERE total_messages.area_id=a.id AND total_messages.status=\'published\') AS message_count,
             (SELECT COUNT(*) FROM %i m LEFT JOIN %i ts ON ts.user_id=%d AND ts.area_id=m.area_id AND ts.thread_root_number=m.thread_root_number LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number WHERE m.area_id=a.id AND m.status=\'published\' AND m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL) AS unread_count
             FROM %i a LEFT JOIN %i s ON s.area_id=a.id AND s.user_id=%d
             WHERE a.enabled=1 AND (a.sysop_only=0 OR %d=1)'.$filter.' ORDER BY a.area_tag ASC',
            self::messages_table(), self::messages_table(), self::thread_state_table(), $user_id, self::individual_reads_table(), $user_id, self::areas_table(), self::user_state_table(), $user_id,
            (int) self::has_sysop_access($user_id)));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $back = $network === 'all' && isset($_GET['network']) ? CM_FIDO_Menu_Standard::back('tools')
            : '<a class="cm-fido-mail-back" href="'.esc_url(add_query_arg('network','choose',CM_FIDO_BBS_URL::url('echomail/'))).'">← Echomail Areas</a>';
        $title = $network === 'all' ? __('Echomail groups', 'anything-goes-bbs') : CM_FIDO_Menu_Standard::label((int)$network);
        echo '<header class="cm-fido-mail-heading">'.wp_kses_post($back).'<h1>' . esc_html($title) . '</h1><p>' . esc_html__('Browse public discussion areas. Subscribe to post, or select Download to include unread messages in QWK.', 'anything-goes-bbs') . '</p></header>';
        if (!$areas) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No echomail groups are available yet.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $preferences = CM_FIDO_QWK_Web::open_area_preferences('echo', $network==='all' ? null : (int)$network);
        $columns = [
            'area' => __('Area', 'anything-goes-bbs'),
            'description' => __('Description', 'anything-goes-bbs'),
            'unread' => __('Unread', 'anything-goes-bbs'),
            'total' => __('Total', 'anything-goes-bbs'),
        ];
        if ($preferences !== null) {
            $columns['choices'] = __('Preferences', 'anything-goes-bbs');
            echo '<div class="echo-bulk">';
            CM_FIDO_Page_Layout::area_preference_controls();
            echo '</div>';
        }
        CM_FIDO_Page_Layout::open_list(__('Echomail groups', 'anything-goes-bbs'), 'echo-areas', $columns);
        foreach ($areas as $area) {
            $tag = (string) $area->area_tag;
            $title = trim((string) $area->display_name) ?: $tag;
            $unread = (int) $area->unread_count;
            ?>
            <tr class="<?php echo $unread ? 'is-unread' : 'is-read'; ?>">
                <td data-label="<?php echo esc_attr($columns['area']); ?>">
                    <a href="<?php echo esc_url(self::area_url($tag)); ?>"><?php echo esc_html($title); ?></a>
                    <?php if (strcasecmp($tag, $title) !== 0) : ?>
                        <small class="mailbox-detail"><?php echo esc_html($tag); ?></small>
                    <?php endif; ?>
                    <?php if ($area->moderated) : ?>
                        <span class="mailbox-state"><?php esc_html_e('Moderated', 'anything-goes-bbs'); ?></span>
                    <?php endif; ?>
                </td>
                <td data-label="<?php echo esc_attr($columns['description']); ?>"><?php echo esc_html($area->description !== '' ? $area->description : '—'); ?></td>
                <td data-label="<?php echo esc_attr($columns['unread']); ?>"><span class="<?php echo $unread ? 'mailbox-unread' : 'mailbox-state'; ?>"><?php echo esc_html(number_format_i18n($unread)); ?></span></td>
                <td data-label="<?php echo esc_attr($columns['total']); ?>"><?php echo esc_html(number_format_i18n((int) $area->message_count)); ?></td>
                <?php if ($preferences !== null) : ?>
                    <td data-label="<?php echo esc_attr($columns['choices']); ?>">
                        <?php CM_FIDO_QWK_Web::area_preference_checkboxes($preferences[(int) $area->id] ?? null, $tag); ?>
                    </td>
                <?php endif; ?>
            </tr>
            <?php
        }
        CM_FIDO_Page_Layout::close_list();
        if ($preferences !== null) {
            CM_FIDO_QWK_Web::close_area_preferences();
        }
    }

    private static function render_area($area): void
    {
        global $wpdb;
        $page = max(1, absint(get_query_var('cm_fido_echo_page')));
        $thread_view = self::groups_threads((int) $area->id);
        $unread_only = CM_FIDO_Page_Layout::unread_only('echo');
        $grouped = $thread_view && !$unread_only;
        if ($grouped) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT root.id,root.message_number,root.thread_root_number,root.author_name,root.subject,
                    (SELECT last_post.ftn_date FROM %i last_post
                     WHERE last_post.area_id=root.area_id AND last_post.thread_root_number=root.thread_root_number
                       AND last_post.status=\'published\' ORDER BY last_post.message_number DESC LIMIT 1) AS ftn_date,
                    MAX(m.message_number) AS latest_number,COUNT(*) AS message_count,SUM(CASE WHEN m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL THEN 1 ELSE 0 END) AS unread_count
                 FROM %i root INNER JOIN %i m ON m.area_id=root.area_id AND m.thread_root_number=root.thread_root_number AND m.status=\'published\'
                 LEFT JOIN %i ts ON ts.user_id=%d AND ts.area_id=root.area_id AND ts.thread_root_number=root.thread_root_number
                 LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
                 WHERE root.area_id=%d AND root.status=\'published\' AND root.message_number=root.thread_root_number
                 GROUP BY root.id,root.area_id,root.message_number,root.thread_root_number,root.author_name,root.subject
                 ORDER BY MAX(CASE WHEN m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL THEN 1 ELSE 0 END) DESC,MAX(m.message_number) DESC LIMIT %d OFFSET %d',
                self::messages_table(), self::messages_table(), self::messages_table(), self::thread_state_table(), get_current_user_id(), self::individual_reads_table(), get_current_user_id(), (int) $area->id, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT m.id,m.message_number,m.thread_root_number,m.author_name,m.subject,m.ftn_date,CASE WHEN m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL THEN 1 ELSE 0 END AS is_unread FROM %i m LEFT JOIN %i ts ON ts.user_id=%d AND ts.area_id=m.area_id AND ts.thread_root_number=m.thread_root_number LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number WHERE m.area_id=%d AND m.status=\'published\' AND m.message_number IS NOT NULL'
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query appends only fixed SQL selected within this method.
                . ($unread_only ? ' AND m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL' : '') . ' ORDER BY m.message_number DESC LIMIT %d OFFSET %d',
                self::messages_table(), self::thread_state_table(), get_current_user_id(), self::individual_reads_table(), get_current_user_id(), (int) $area->id, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
        }
        $zone = (int)$area->network_zone;
        if (!$zone && preg_match('/^([0-9]{1,5}):/',(string)$area->uplink_address,$match)) $zone=(int)$match[1];
        $base = CM_FIDO_BBS_URL::url('echomail/');
        echo '<a class="cm-fido-mail-back" href="'.esc_url(add_query_arg('network',$zone,$base)).'">← '
            .esc_html(CM_FIDO_Menu_Standard::label($zone)).'</a> · <a href="'.esc_url($base).'">All echomail groups</a>';
        echo '<header class="cm-fido-mail-heading"><div class="cm-fido-mail-title-row"><div><span class="cm-fido-field-label">' . esc_html((string) $area->area_tag) . '</span><h1>' . esc_html($area->display_name !== '' ? $area->display_name : $area->area_tag) . '</h1></div>';
        if (self::can_post($area)) {
            echo '<a class="cm-fido-mail-button cm-fido-mail-primary" href="' . esc_url(self::compose_url((string) $area->area_tag)) . '">' . esc_html__('New message', 'anything-goes-bbs') . '</a>';
        }
        echo '</div>';
        if ($area->description !== '') {
            echo '<p>' . esc_html($area->description) . '</p>';
        }
        self::view_mode_form((int) $area->id, $thread_view);
        self::mark_all_read_form((int) $area->id);
        CM_FIDO_Page_Layout::message_filter(self::area_url((string) $area->area_tag), $unread_only);
        if (!empty($area->moderated)) {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Local posts in this area require moderator approval. Imported network messages remain visible as received.', 'anything-goes-bbs') . '</p>';
        }
        echo '</header>';
        self::render_moderation_queue($area);
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html($unread_only ? __('No unread messages on this page.', 'anything-goes-bbs') : __('There are no published messages on this page.', 'anything-goes-bbs')) . '</div>';
        }
        if ($rows) {
            $columns = [
                'number' => __('Msg #', 'anything-goes-bbs'),
                'author' => $grouped ? __('Started by', 'anything-goes-bbs') : __('From', 'anything-goes-bbs'),
                'subject' => __('Subject', 'anything-goes-bbs'),
                'date' => $grouped ? __('Latest post', 'anything-goes-bbs') : __('Origin date/time', 'anything-goes-bbs'),
            ];
            if ($grouped) {
                $columns['count'] = __('Messages', 'anything-goes-bbs');
            }
            CM_FIDO_Page_Layout::open_list($grouped ? __('Conversations', 'anything-goes-bbs') : __('Messages', 'anything-goes-bbs'), 'echo-messages', $columns);
            foreach ($rows as $row) {
                $url = $grouped ? self::thread_url((string) $area->area_tag, (int) $row->thread_root_number) : self::message_url((string) $area->area_tag, (int) $row->message_number);
                $created = CM_FIDO_Packed_Message::origin_time((string) $row->ftn_date);
                $unread = $grouped ? (int) $row->unread_count > 0 : !empty($row->is_unread);
                ?>
                <tr class="<?php echo $unread ? 'is-unread' : 'is-read'; ?>">
                    <td data-label="<?php echo esc_attr($columns['number']); ?>"><?php echo esc_html(number_format_i18n((int) $row->message_number)); ?></td>
                    <td data-label="<?php echo esc_attr($columns['author']); ?>"><?php echo esc_html($row->author_name); ?></td>
                    <td data-label="<?php echo esc_attr($columns['subject']); ?>">
                        <?php if ($unread) : ?>
                            <span class="mailbox-unread"><?php esc_html_e('Unread', 'anything-goes-bbs'); ?></span>
                        <?php endif; ?>
                        <a href="<?php echo esc_url($url); ?>">
                            <?php if ($grouped) : ?><span class="cm-fido-echo-expand-icon" aria-hidden="true">&#9662;</span><?php endif; ?>
                            <?php echo esc_html($row->subject !== '' ? $row->subject : __('(no subject)', 'anything-goes-bbs')); ?>
                        </a>
                    </td>
                    <td data-label="<?php echo esc_attr($columns['date']); ?>"><time><?php echo esc_html($created); ?></time></td>
                    <?php if ($grouped) : ?>
                        <td data-label="<?php echo esc_attr($columns['count']); ?>"><span class="mailbox-state cm-fido-echo-message-count"><?php echo esc_html(number_format_i18n((int) $row->message_count)); ?></span></td>
                    <?php endif; ?>
                </tr>
                <?php
            }
            CM_FIDO_Page_Layout::close_list();
        }
        if ($page > 1 || count($rows) === self::PAGE_SIZE) {
            echo '<nav class="cm-fido-mail-pagination">';
            if ($page > 1) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_echo_page', $page - 1, self::area_url((string) $area->area_tag))) . '">' . esc_html__('Newer messages', 'anything-goes-bbs') . '</a>';
            }
            if (count($rows) === self::PAGE_SIZE) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_echo_page', $page + 1, self::area_url((string) $area->area_tag))) . '">' . esc_html($grouped ? __('Older conversations', 'anything-goes-bbs') : __('Older messages', 'anything-goes-bbs')) . '</a>';
            }
            echo '</nav>';
        }
    }

    private static function render_message($area, $message, bool $unread = false): void
    {
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url((string) $area->area_tag)) . '">← ' . esc_html__('Back to group', 'anything-goes-bbs') . '</a>';
        if (!$message) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That echomail message is not available.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $navigation = self::unread_navigation($area, (int) $message->message_number);
        self::render_message_navigation(...$navigation);
        /* translators: 1: sender name. 2: message time. */
        echo '<article class="cm-fido-message-view' . ($unread ? ' cm-fido-echo-unread' : '') . '"><header><p class="cm-fido-field-label">' . esc_html($area->area_tag . ' · #' . $message->message_number) . '</p><h1>' . esc_html($message->subject !== '' ? $message->subject : __('(no subject)', 'anything-goes-bbs')) . '</h1><p>' . esc_html(sprintf(__('From %1$s · %2$s', 'anything-goes-bbs'), $message->author_name, CM_FIDO_Packed_Message::origin_time((string) $message->ftn_date))) . '</p></header>';
        CM_FIDO_ANSI_Web::body((string) $message->body, $message->ansi_source ?? null);
        if (self::can_post($area)) {
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('reply_to', (int) $message->id, self::compose_url((string) $area->area_tag))) . '">' . esc_html__('Reply', 'anything-goes-bbs') . '</a></p>';
        } elseif (!self::is_subscribed((int) $area->id)) {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Subscribe to this group from Echomail groups before replying.', 'anything-goes-bbs') . '</p>';
        }
        echo '</article>';
        self::render_message_navigation(...$navigation);
    }

    private static function unread_navigation(object $area, int $number): array
    {
        return [
            (string) $area->area_tag,
            self::adjacent_message_number((int) $area->id, $number, 'previous'),
            self::adjacent_message_number((int) $area->id, $number, 'next'),
        ];
    }

    /** Nearest unread post in area list order, newest to oldest. */
    private static function adjacent_message_number(int $area_id, int $message_number, string $direction): ?int
    {
        global $wpdb;
        if ($direction === 'previous') {
            $operator = '>';
            $order = 'ASC';
        } elseif ($direction === 'next') {
            $operator = '<';
            $order = 'DESC';
        } else {
            return null;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the two navigation directions select the comparison and sort order.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $candidate = $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query appends only fixed SQL selected within this method.
            "SELECT m.message_number FROM %i m
             LEFT JOIN %i ts ON ts.user_id=%d AND ts.area_id=m.area_id AND ts.thread_root_number=m.thread_root_number
             LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
             WHERE m.area_id=%d AND m.status='published' AND m.message_number>COALESCE(ts.last_read_message_number,0)
               AND seen.message_number IS NULL AND m.message_number {$operator} %d ORDER BY m.message_number {$order} LIMIT 1",
            self::messages_table(), self::thread_state_table(), get_current_user_id(),
            self::individual_reads_table(), get_current_user_id(), $area_id, $message_number));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $candidate = (int) $candidate;
        return $candidate > 0 ? $candidate : null;
    }

    /** Render adjacent-message controls; missing neighbors remain visible as disabled controls. */
    private static function render_message_navigation(string $area_tag, ?int $previous, ?int $next): void
    {
        CM_FIDO_Page_Layout::message_navigation(
            $previous === null ? null : self::message_url($area_tag, $previous),
            $next === null ? null : self::message_url($area_tag, $next)
        );
    }

    /** Render one conversation in chronological order, emphasizing messages beyond its saved read cursor. */
    private static function render_thread($area, array $messages, int $last_read): void
    {
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url((string) $area->area_tag)) . '">← ' . esc_html__('Back to group', 'anything-goes-bbs') . '</a>';
        if (!$messages) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That echomail conversation is not available.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $navigation = self::unread_navigation($area, (int) end($messages)->message_number);
        self::render_message_navigation(...$navigation);
        $has_unread = false;
        foreach ($messages as $post) {
            if (!$post->seen && (int) $post->message_number > $last_read) {
                $has_unread = true;
                break;
            }
        }
        /* translators: Number of messages. */
        echo '<header class="cm-fido-mail-heading cm-fido-echo-thread-heading' . ($has_unread ? ' cm-fido-echo-unread' : '') . '"><p class="cm-fido-field-label">' . esc_html($area->area_tag) . ' · ' . esc_html(sprintf(_n('%s message', '%s messages', count($messages), 'anything-goes-bbs'), number_format_i18n(count($messages)))) . '</p><h1>' . esc_html($messages[0]->subject !== '' ? $messages[0]->subject : __('(no subject)', 'anything-goes-bbs')) . '</h1></header>';
        foreach ($messages as $message) {
            $unread = !$message->seen && (int) $message->message_number > $last_read;
            /* translators: 1: sender name. 2: message time. */
            echo '<article class="cm-fido-message-view cm-fido-echo-thread-message' . ($unread ? ' cm-fido-echo-unread' : '') . '"><header><p class="cm-fido-field-label">' . esc_html($area->area_tag . ' · #' . $message->message_number) . '</p><h2>' . esc_html($message->subject !== '' ? $message->subject : __('(no subject)', 'anything-goes-bbs')) . '</h2><p>' . esc_html(sprintf(__('From %1$s · %2$s', 'anything-goes-bbs'), $message->author_name, CM_FIDO_Packed_Message::origin_time((string) $message->ftn_date))) . '</p></header>';
            CM_FIDO_ANSI_Web::body((string) $message->body, $message->ansi_source ?? null);
            if (self::can_post($area)) {
                echo '<p class="cm-fido-echo-reply-link"><a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('reply_to', (int) $message->id, self::compose_url((string) $area->area_tag))) . '">' . esc_html__('Reply', 'anything-goes-bbs') . '</a></p>';
            }
            echo '</article>';
        }
        if (!self::can_post($area) && !self::is_subscribed((int) $area->id)) {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Subscribe to this group from Echomail groups before replying.', 'anything-goes-bbs') . '</p>';
        }
        self::render_message_navigation(...$navigation);
    }

    private static function view_mode_form(int $area_id, bool $grouped): void
    {
        ?>
        <form class="cm-fido-echo-view-mode" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_echo_view_mode" />
            <input type="hidden" name="area_id" value="<?php echo esc_attr((string) $area_id); ?>" />
            <input type="hidden" name="group_threads" value="<?php echo $grouped ? '0' : '1'; ?>" />
            <?php wp_nonce_field('cm_fido_echo_view_mode_' . $area_id); ?>
            <button class="cm-fido-mail-button" type="submit"><?php echo esc_html($grouped ? __('Show all messages', 'anything-goes-bbs') : __('Group replies', 'anything-goes-bbs')); ?></button>
            <span><?php echo esc_html($grouped ? __('Replies are grouped under their original message.', 'anything-goes-bbs') : __('Messages are shown individually.', 'anything-goes-bbs')); ?></span>
        </form>
        <?php
    }

    private static function render_compose($area): void
    {
        if (!self::can_post($area)) {
            echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url((string) $area->area_tag)) . '">← ' . esc_html__('Back to group', 'anything-goes-bbs') . '</a><div class="cm-fido-mail-empty">' . esc_html__('Subscribe to this group from Echomail groups before posting.', 'anything-goes-bbs') . '</div>';
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $reply_id = absint($_GET['reply_to'] ?? 0);
        $original = $reply_id > 0 ? self::get_message_by_id_in_area($reply_id, (int) $area->id) : null;
        if ($reply_id > 0 && !$original) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('The message you selected cannot be replied to.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $subject = $original ? self::reply_subject((string) $original->subject) : '';
        $quoted = $original ? self::quote_body((string) $original->body) : '';
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url((string) $area->area_tag)) . '">← ' . esc_html__('Back to group', 'anything-goes-bbs') . '</a><header class="cm-fido-mail-heading"><h1>' . esc_html($original ? __('Reply to echomail', 'anything-goes-bbs') : __('New echomail message', 'anything-goes-bbs')) . '</h1><p>' . esc_html($area->area_tag) . '</p>';
        if (!empty($area->moderated)) {
            echo '<p>' . esc_html__('Your post will appear after a moderator approves it.', 'anything-goes-bbs') . '</p>';
        }
        echo '</header>';
        ?>
        <form class="cm-fido-compose-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_echo_submit" />
            <input type="hidden" name="area_id" value="<?php echo esc_attr((string) $area->id); ?>" />
            <input type="hidden" name="parent_id" value="<?php echo esc_attr((string) ($original ? $original->id : 0)); ?>" />
            <?php wp_nonce_field('cm_fido_echo_submit_' . (int) $area->id); ?>
            <p><?php echo esc_html(sprintf(/* translators: Current user’s sender name. */ __('From: %s', 'anything-goes-bbs'), CM_FIDO_Messages::sender_name(wp_get_current_user()))); ?></p>
            <label><?php esc_html_e('Subject (up to 72 bytes)', 'anything-goes-bbs'); ?><input type="text" name="subject" maxlength="72" required value="<?php echo esc_attr($subject); ?>" /></label>
            <label><?php esc_html_e('Message', 'anything-goes-bbs'); ?><textarea name="body" rows="12" maxlength="65536" required><?php echo esc_textarea($quoted); ?></textarea></label>
            <button class="cm-fido-mail-button cm-fido-mail-primary" type="submit"><?php esc_html_e('Post message', 'anything-goes-bbs'); ?></button>
        </form>
        <?php
    }

    private static function render_moderation_queue($area): void
    {
        if (!self::can_moderate($area)) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = $wpdb->get_results($wpdb->prepare('SELECT id,author_name,subject,body,ftn_date FROM %i WHERE area_id=%d AND status=\'pending_moderation\' ORDER BY id ASC LIMIT 50', self::messages_table(), (int) $area->id));
        if (!$pending) {
            return;
        }
        echo '<section class="cm-fido-echo-moderation-queue"><h2>' . esc_html__('Posts awaiting approval', 'anything-goes-bbs') . '</h2>';
        $columns = [__('From', 'anything-goes-bbs'), __('Subject', 'anything-goes-bbs'),
            __('Message', 'anything-goes-bbs'), __('Origin date', 'anything-goes-bbs'), __('Actions', 'anything-goes-bbs')];
        CM_FIDO_Page_Layout::open_list(__('Posts awaiting approval', 'anything-goes-bbs'), 'echo-moderation', $columns);
        foreach ($pending as $message) {
            CM_FIDO_Page_Layout::list_row($columns, [
                $message->author_name, $message->subject, $message->body,
                CM_FIDO_Packed_Message::origin_time((string) $message->ftn_date),
                static function () use ($message, $area): void {
                    ?>
                    <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                        <input type="hidden" name="action" value="cm_fido_echo_message_action" />
                        <input type="hidden" name="message_id" value="<?php echo esc_attr((string) $message->id); ?>" />
                        <input type="hidden" name="area_id" value="<?php echo esc_attr((string) $area->id); ?>" />
                        <?php wp_nonce_field('cm_fido_echo_message_' . (int) $message->id); ?>
                        <button class="cm-fido-mail-button cm-fido-mail-primary" name="operation" value="approve" type="submit"><?php esc_html_e('Approve', 'anything-goes-bbs'); ?></button>
                        <button class="cm-fido-mail-button" name="operation" value="reject" type="submit"><?php esc_html_e('Reject', 'anything-goes-bbs'); ?></button>
                    </form>
                    <?php
                },
            ]);
        }
        CM_FIDO_Page_Layout::close_list();
        echo '</section>';
    }

    private static function render_not_found(): void
    {
        echo '<a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_BBS_URL::url('echomail/')) . '">← ' . esc_html__('All echomail groups', 'anything-goes-bbs') . '</a><div class="cm-fido-mail-empty">' . esc_html__('That echomail group is not available.', 'anything-goes-bbs') . '</div>';
    }

    private static function can_post($area): bool
    {
        return is_user_logged_in() && self::can_post_as($area, get_current_user_id());
    }

    private static function can_post_as($area, int $reader_id): bool
    {
        $verified = $reader_id < 0
            ? CM_FIDO_Terminal_Callers::verified(0, -$reader_id)
            : CM_FIDO_Terminal_Callers::verified($reader_id);
        return $verified && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('echo',max(0,$reader_id),max(0,-$reader_id)))
            && self::caller_can_read($area, $reader_id) && self::is_subscribed((int) $area->id, $reader_id);
    }

    public static function has_sysop_access(int $user_id): bool
    {
        return $user_id > 0 && user_can($user_id, 'manage_options');
    }

    private static function caller_can_read(?object $area, int $user_id): bool
    {
        return !empty($area->enabled) && (empty($area->sysop_only) || self::has_sysop_access($user_id));
    }

    private static function can_moderate($area): bool
    {
        return current_user_can('manage_options') || ((int) ($area->moderator_user_id ?? 0) > 0 && (int) $area->moderator_user_id === get_current_user_id());
    }

    private static function is_subscribed(int $area_id, ?int $reader_id = null): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (bool) $wpdb->get_var($wpdb->prepare('SELECT subscribed FROM %i WHERE user_id=%d AND area_id=%d', self::user_state_table(), $reader_id ?? get_current_user_id(), $area_id));
    }

    private static function groups_threads(int $area_id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $value = $wpdb->get_var($wpdb->prepare('SELECT group_threads FROM %i WHERE user_id=%d AND area_id=%d LIMIT 1', self::user_state_table(), get_current_user_id(), $area_id));
        return $value === null ? true : (bool) $value;
    }

    private static function thread_last_read(int $area_id, int $root_number): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT last_read_message_number FROM %i WHERE user_id=%d AND area_id=%d AND thread_root_number=%d LIMIT 1', self::thread_state_table(), get_current_user_id(), $area_id, $root_number));
    }

    private static function mark_read(int $area_id, int $root_number, int $message_number, ?int $reader_id = null): void
    {
        global $wpdb;
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,area_id,thread_root_number,last_read_message_number,updated_at) VALUES (%d,%d,%d,%d,%s) ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)',
            self::thread_state_table(), $reader_id ?? get_current_user_id(), $area_id, $root_number, $message_number, $now));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,updated_at) VALUES (%d,%d,0,%d,%s) ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)',
            self::user_state_table(), $reader_id ?? get_current_user_id(), $area_id, $message_number, $now));
    }

    /** Advance the existing thread and area pointers using the confirmed message IDs. */
    public static function mark_offline_read(array $caller, int $area, array $ids): bool
    {
        global $wpdb;
        $reader = self::reader_id($caller);
        $slots = implode(',', array_fill(0, count($ids), '%d'));
        $messages = self::messages_table();
        $threads = self::thread_state_table();
        $state = self::user_state_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Two prepared reads of the same confirmed IDs advance the thread and area marks.
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (user_id,area_id,thread_root_number,last_read_message_number,updated_at)
             SELECT %d,area_id,thread_root_number,MAX(message_number),UTC_TIMESTAMP() FROM %i
             WHERE area_id=%d AND status='published' AND message_number IS NOT NULL AND id IN ($slots)
             GROUP BY area_id,thread_root_number
             ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(%i.last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)",
            array_merge([$threads, $reader, $messages, $area], $ids, [$threads])
        )) !== false && $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,updated_at)
             SELECT %d,area_id,0,MAX(message_number),UTC_TIMESTAMP() FROM %i
             WHERE area_id=%d AND status='published' AND message_number IS NOT NULL AND id IN ($slots)
             GROUP BY area_id
             ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(%i.last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)",
            array_merge([$state, $reader, $messages, $area], $ids, [$state])
        )) !== false;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    private static function mark_all_read_form(int $area_id): void
    {
        CM_FIDO_Page_Layout::mark_all_read_form('cm_fido_echo_mark_all_read', $area_id,
            __('Mark all published messages in this area as read?', 'anything-goes-bbs'));
    }

    public static function mark_all_read_action(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Use the Mark All Read button in the echomail area.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        $area_id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_mark_all_read_' . $area_id);
        $area = self::get_area_by_id($area_id);
        if (!self::caller_can_read($area, get_current_user_id())) {
            wp_die(esc_html__('That echomail group is not available.', 'anything-goes-bbs'), '', ['response' => 404]);
        }

        global $wpdb;
        $messages = self::messages_table();
        $user_id = get_current_user_id();
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $latest = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(MAX(message_number),0) FROM %i WHERE area_id=%d AND status='published'",
            $messages, $area_id));
        if ($latest === null || ((int) $latest > 0 && !self::save_area_read_state($user_id, $area_id, (int) $latest, $now))) {
            wp_die(esc_html__('The read status could not be saved. Please try again.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        wp_safe_redirect(self::area_url((string) $area->area_tag));
        exit;
    }

    public static function save_area_read_state(int $user_id, int $area_id, int $latest, string $now, bool $manage_transaction = true): bool
    {
        global $wpdb;
        $messages = self::messages_table();
        $threads = self::thread_state_table();
        $state = self::user_state_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($manage_transaction && $wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (user_id,area_id,thread_root_number,last_read_message_number,updated_at)
             SELECT %d,m.area_id,m.thread_root_number,MAX(m.message_number),%s
             FROM %i m WHERE m.area_id=%d AND m.status='published' AND m.message_number<=%d
             GROUP BY m.area_id,m.thread_root_number
             ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(%i.last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)",
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $threads, $user_id, $now, $messages, $area_id, $latest, $threads)) !== false && $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,updated_at)
             VALUES (%d,%d,0,%d,%s)
             ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(last_read_message_number,VALUES(last_read_message_number)),updated_at=VALUES(updated_at)",
            $state, $user_id, $area_id, $latest, $now)) !== false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if (!$manage_transaction) {
            return $saved;
        }
        if (!$saved || $wpdb->query('COMMIT') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return false;
        }
        return true;
    }

    public static function view_mode_action(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $area_id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_view_mode_' . $area_id);
        $area = self::get_area_by_id($area_id);
        if (!self::caller_can_read($area, get_current_user_id())) {
            wp_die(esc_html__('That echomail group is not available.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,group_threads,updated_at) VALUES (%d,%d,0,0,%d,%s) ON DUPLICATE KEY UPDATE group_threads=VALUES(group_threads),updated_at=VALUES(updated_at)',
            self::user_state_table(), get_current_user_id(), $area_id, !empty($_POST['group_threads']) ? 1 : 0, current_time('mysql', true)));
        wp_safe_redirect(self::area_url((string) $area->area_tag));
        exit;
    }

    public static function subscribed_area_ids(int $user): ?array
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare('SELECT area_id FROM %i WHERE user_id=%d AND subscribed=1', // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            self::user_state_table(), $user));
        return $wpdb->last_error === '' ? array_map('intval', $ids) : null;
    }

    /** Apply an explicit area selection while preserving read and display settings. */
    public static function save_offline_subscriptions(array $caller, array $enabled, array $selected): bool
    {
        if (!CM_FIDO_Terminal_Callers::verified($caller['user_id'], $caller['packet_id'])) {
            return false;
        }
        $user = self::reader_id($caller);
        $existing = self::subscribed_area_ids($user);
        if ($existing === null) {
            return false;
        }
        $current = array_fill_keys($existing, true);
        foreach ($enabled as $area) {
            if (isset($current[$area]) !== isset($selected[$area])
                && !self::set_subscription($user, $area, isset($selected[$area]))) {
                return false;
            }
        }
        return true;
    }

    private static function set_subscription(int $reader_id, int $area_id, bool $subscribe): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,updated_at) VALUES (%d,%d,%d,0,%s) ON DUPLICATE KEY UPDATE subscribed=VALUES(subscribed),updated_at=VALUES(updated_at)',
            self::user_state_table(), $reader_id, $area_id, $subscribe ? 1 : 0, current_time('mysql', true))) !== false;
    }

    public static function submit_post(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $area_id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_submit_' . $area_id);
        $area = self::get_area_by_id($area_id);
        if (!$area || !$area->enabled || !self::can_post($area)) {
            wp_die(esc_html__('Verify your BBS account and subscribe to an enabled echomail group before posting.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $result = self::submit_local_post(
            ['user_id' => get_current_user_id(), 'packet_id' => 0],
            $area,
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submission handler validates and normalizes fields for the wire format.
            is_string($_POST['subject'] ?? null) ? wp_unslash($_POST['subject']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submission handler validates and normalizes fields for the wire format.
            is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : '',
            absint($_POST['parent_id'] ?? 0)
        );
        if (is_wp_error($result)) {
            $status = in_array($result->get_error_code(), ['echo_origin', 'echo_storage'], true) ? 500 : 400;
            wp_die(esc_html($result->get_error_message()), '', ['response' => (int) $status]);
        }
        wp_safe_redirect(add_query_arg('echo_notice', $result, self::area_url((string) $area->area_tag)));
        exit;
    }

    private static function submit_local_post(array $owner, object $area, string $subject, string $body, int $parent_id)
    {
        if (!CM_FIDO_Terminal_Callers::verified((int) ($owner['user_id'] ?? 0), (int) ($owner['packet_id'] ?? 0))) {
            return new WP_Error('echo_verification', __('Verify your BBS account before posting echomail. You can still contact SYSOP.', 'anything-goes-bbs'));
        }
        $subject = self::clean_text(sanitize_text_field($subject), 255);
        $body = str_replace("\0", '', sanitize_textarea_field($body));
        if ($subject === '' || strlen($subject) > 72 || trim($body) === '' || strlen($body) > 65536) {
            return new WP_Error('echo_fields', __('Enter a subject of at most 72 bytes and a message of at most 65,536 bytes.', 'anything-goes-bbs'));
        }
        $parent = $parent_id ? self::get_message_by_id_in_area($parent_id, (int) $area->id) : null;
        if ($parent_id && !$parent) {
            return new WP_Error('echo_parent', __('The reply target is not in this group.', 'anything-goes-bbs'));
        }
        if ($parent) {
            $subject = self::limit_utf8_bytes(self::reply_subject($subject), 72);
        }
        $author = CM_FIDO_Messages::terminal_sender_name($owner);
        if ($author === '') {
            return new WP_Error('echo_name', __('A sender name is required.', 'anything-goes-bbs'));
        }
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zone = (int) ($area->network_zone ?? 0);
        $origin = $zone === 0 ? trim((string) ($settings['primary_aka'] ?? ''))
            : (CM_FIDO_FTN_Networks::configured($settings)[$zone] ?? '');
        $bbs_name = self::clean_text((string) ($settings['bbs_name'] ?? ''), 160);
        $msgid = CM_FIDO_BinkP_Client::allocate_msgid($origin);
        if ($msgid === null) {
            return new WP_Error('echo_msgid', __('A valid local FTN address and an available message serial are required before posting.', 'anything-goes-bbs'));
        }
        $origin_line = CM_FIDO_BinkP_Client::echomail_origin_line($bbs_name, $origin);
        $display_body = trim($body . "\n\n--- Anything Goes BBS\n" . $origin_line);
        $reply_msgid = $parent ? (string) $parent->msgid : '';
        $record = [
            'area_tag' => (string) ($area->wire_area_tag ?? $area->area_tag),
            'author_name' => $author,
            'subject' => $subject,
            'body' => $display_body,
            'msgid' => $msgid,
            'reply_msgid' => $reply_msgid,
            'origin_line' => $origin_line,
            'origin_address' => $origin,
            'control_data' => wp_json_encode(['kludges' => ['MSGID: ' . $msgid, $reply_msgid !== '' ? 'REPLY: ' . $reply_msgid : '', 'CHRS: UTF-8 4'], 'seen_by' => [], 'path' => [], 'charset' => 'UTF-8']),
            'ftn_date' => gmdate('d M y  H:i:s'),
        ];
        $status = !empty($area->moderated) ? 'pending_moderation' : 'published';
        $saved = self::store_message($record, $area, ['status' => $status, 'source_type' => 'local', 'parent_id' => $parent ? (int) $parent->id : null, 'created_by_user_id' => $owner['user_id'] ?: null, 'created_by_packet_id' => $owner['packet_id'] ?: null]);
        if ($saved === 'error') {
            return new WP_Error('echo_storage', __('The echomail post could not be stored.', 'anything-goes-bbs'));
        }
        if ($saved === 'stored' && $status === 'published') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $message_id = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE dedupe_key=%s LIMIT 1',
                self::messages_table(), self::dedupe_key($record, $zone)));
            if ($message_id > 0) {
                self::queue_local_delivery($message_id);
            }
        }
        return $saved === 'duplicate' ? 'duplicate' : ($status === 'published' ? 'posted' : 'pending');
    }

    /** Linked users share their WordPress state; negative IDs identify unlinked packet records. */
    private static function reader_id(array $owner): int
    {
        return $owner['user_id'] ?: -$owner['packet_id'];
    }

    /** Preserve packet reading progress when an approved identity gains a WordPress account. */
    public static function adopt_packet_reader(int $packet_id, int $user_id): void
    {
        if ($packet_id < 1 || $user_id < 1) {
            return;
        }
        global $wpdb;
        $state = self::user_state_table();
        $threads = self::thread_state_table();
        $identities = CM_FIDO_BPQ_Import::users_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $linked = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE id=%d AND wordpress_user_id=%d AND approved=1 AND (COALESCE(source_flags,0) & 1)=0 FOR UPDATE",
            $identities, $packet_id, $user_id));
        if ($linked !== $packet_id
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            || $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (user_id,area_id,subscribed,last_read_message_number,group_threads,updated_at)
                 SELECT %d,p.area_id,p.subscribed,p.last_read_message_number,p.group_threads,p.updated_at FROM %i p WHERE p.user_id=%d
                 ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(%i.last_read_message_number,VALUES(last_read_message_number))",
                $state, $user_id, $state, -$packet_id, $state)) === false
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            || $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (user_id,area_id,thread_root_number,last_read_message_number,updated_at)
                 SELECT %d,p.area_id,p.thread_root_number,p.last_read_message_number,p.updated_at FROM %i p WHERE p.user_id=%d
                 ON DUPLICATE KEY UPDATE last_read_message_number=GREATEST(%i.last_read_message_number,VALUES(last_read_message_number))",
                $threads, $user_id, $threads, -$packet_id, $threads)) === false
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            || $wpdb->delete($state, ['user_id' => -$packet_id], ['%d']) === false
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            || $wpdb->delete($threads, ['user_id' => -$packet_id], ['%d']) === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        $wpdb->query('COMMIT');
    }

    // Non-isolated areas may have an unprefixed tag and a zone on their uplink.
    private const CATEGORY_ZONE = "CASE WHEN a.network_zone>0 THEN a.network_zone
        WHEN a.uplink_address REGEXP '^[0-9]{1,5}:' THEN CAST(SUBSTRING_INDEX(a.uplink_address, ':', 1) AS UNSIGNED)
        ELSE 0 END";

    public static function zoneAreaIds(int $user, int $zone): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current area visibility or update unread state in the shared reader tables.
        return array_fill_keys($wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CATEGORY_ZONE is a fixed CASE expression. All variable values are bound.
            "SELECT a.id FROM %i a WHERE a.enabled=1 AND (a.sysop_only=0 OR %d=1) AND (".self::CATEGORY_ZONE.")=%d",
            self::areas_table(), (int)self::has_sysop_access($user), $zone)), true);
    }

    public static function visibleZones(int $user): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current area visibility or update unread state in the shared reader tables.
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CATEGORY_ZONE is a fixed CASE expression. All variable values are bound.
            "SELECT DISTINCT ".self::CATEGORY_ZONE." AS category FROM %i a
             WHERE a.enabled=1 AND (a.sysop_only=0 OR %d=1) ORDER BY category",
            self::areas_table(), (int)self::has_sysop_access($user))));
    }

    public static function terminal_areas(array $owner, string $after, int $limit = 20, bool $counts = false, int $zone = -1): array
    {
        global $wpdb;
        $state = self::user_state_table();
        $areas = self::areas_table();
        $sysop = (int) self::has_sysop_access((int) ($owner['user_id'] ?? 0));
        $filter = $zone < 0 ? "" : " AND (".self::CATEGORY_ZONE.")=".(int)$zone;
        if ($counts) {
            $messages = self::messages_table();
            $reads = self::thread_state_table();
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Filter uses a constant zone expression and an integer.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            return $wpdb->get_results($wpdb->prepare(
                "SELECT a.area_tag, COALESCE(s.subscribed,0) AS subscribed,
                 (SELECT COUNT(*) FROM %i m WHERE m.area_id=a.id AND m.status='published') AS total,
                 (SELECT COUNT(*) FROM %i m LEFT JOIN %i r ON r.user_id=%d AND r.area_id=m.area_id
                  AND r.thread_root_number=m.thread_root_number LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number WHERE m.area_id=a.id AND m.status='published'
                  AND m.message_number>COALESCE(r.last_read_message_number,0) AND seen.message_number IS NULL) AS unread
                 FROM %i a LEFT JOIN %i s ON s.area_id=a.id AND s.user_id=%d
                 WHERE a.enabled=1 AND (a.sysop_only=0 OR %d=1) {$filter} AND a.area_tag>%s ORDER BY a.area_tag LIMIT %d",
                $messages, $messages, $reads, self::reader_id($owner), self::individual_reads_table(), self::reader_id($owner), $areas, $state, self::reader_id($owner), $sysop, $after, max(1, min(21, $limit)))) ?: [];
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Filter uses a constant zone expression and an integer.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.area_tag,a.display_name,COALESCE(s.subscribed,0) AS subscribed
             FROM %i a LEFT JOIN %i s ON s.area_id=a.id AND s.user_id=%d
             WHERE a.enabled=1 AND (a.sysop_only=0 OR %d=1) {$filter} AND a.area_tag>%s ORDER BY a.area_tag LIMIT %d",
            $areas, $state, self::reader_id($owner), $sysop, $after, max(1, min(21, $limit)))) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function terminal_area(string $tag, array $owner = []): ?object
    {
        $tag = self::normalize_area_tag($tag);
        $area = $tag === null ? null : self::find_area_by_tag($tag, true);
        return self::caller_can_read($area, (int) ($owner['user_id'] ?? 0)) ? $area : null;
    }

    public static function terminal_subscribe(array $owner, object $area, bool $subscribe): bool
    {
        $reader_id = self::reader_id($owner);
        return self::caller_can_read($area, $reader_id) && self::set_subscription($reader_id, (int) $area->id, $subscribe);
    }

    public static function terminal_can_post(array $owner, object $area): bool
    {
        return self::can_post_as($area, self::reader_id($owner));
    }

    public static function terminal_messages(array $owner, object $area, int $before): array
    {
        if (!self::caller_can_read($area, self::reader_id($owner))) {
            return [];
        }
        global $wpdb;
        $messages = self::messages_table();
        $state = self::thread_state_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT m.message_number,m.author_name,m.subject,m.ftn_date,m.message_number>COALESCE(s.last_read_message_number,0) AND seen.message_number IS NULL AS unread
             FROM %i m LEFT JOIN %i s ON s.user_id=%d AND s.area_id=m.area_id AND s.thread_root_number=m.thread_root_number LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
             WHERE m.area_id=%d AND m.status='published' AND m.message_number<%d ORDER BY m.message_number DESC LIMIT 20",
            $messages, $state, self::reader_id($owner), self::individual_reads_table(), self::reader_id($owner), (int) $area->id, $before)) ?: [];
    }

    public static function terminal_reader_rows(array $owner, object $area, int $before, bool $unread): array
    {
        if (!self::caller_can_read($area, self::reader_id($owner))) {
            return [];
        }
        global $wpdb;
        $messages = self::messages_table();
        $state = self::thread_state_table();
        $isUnread = 'm.message_number>COALESCE(s.last_read_message_number,0) AND seen.message_number IS NULL';
        $filter = $unread ? " AND {$isUnread}" : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The query expressions come from fixed SQL in this method.
            "SELECT m.message_number AS id,m.author_name AS from_field,m.subject,m.ftn_date,{$isUnread} AS unread
             FROM %i m LEFT JOIN %i s ON s.user_id=%d AND s.area_id=m.area_id AND s.thread_root_number=m.thread_root_number LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
             WHERE m.area_id=%d AND m.status='published' AND m.message_number<%d{$filter}
             ORDER BY m.message_number DESC LIMIT 51", $messages, $state, self::reader_id($owner), self::individual_reads_table(), self::reader_id($owner), (int) $area->id, $before));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function terminal_message(array $owner, object $area, int $number, bool $mark_read): ?object
    {
        if (!self::caller_can_read($area, self::reader_id($owner))) {
            return null;
        }
        $message = self::get_published_message((int) $area->id, $number);
        if ($message && $mark_read) {
            self::mark_read((int) $area->id, (int) $message->thread_root_number, $number, self::reader_id($owner));
        }
        return $message;
    }

    /** NNTP area access is checked by its catalog, independently of web subscriptions. */
    public static function nntp_submit(int $user, int $areaId, string $subject, string $body, int $parentId)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $area = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id=%d AND enabled=1', self::areas_table(), $areaId));
        $owner = user_can($user, 'read') ? CM_FIDO_Messages::mailbox_owner($user, 0) : null;
        if (!$owner || !self::caller_can_read($area, $user)) {
            return new WP_Error('echo_nntp_unavailable', __('Echomail posting is unavailable.', 'anything-goes-bbs'));
        }
        return self::submit_local_post($owner, $area, $subject, $body, $parentId);
    }

    /** Shared public posting entry for terminal drafts and offline replies. */
    public static function submit_area_post(array $owner, string $tag, string $subject, string $body, int $parent_id, int $expected_area_id = 0)
    {
        $area = self::terminal_area($tag, $owner);
        if (!$area || ($expected_area_id && (int) $area->id !== $expected_area_id) || !self::terminal_can_post($owner, $area)) {
            return new WP_Error('echo_subscription', __('Verify your BBS account and subscribe to an enabled echomail group before posting.', 'anything-goes-bbs'));
        }
        return self::submit_local_post($owner, $area, $subject, $body, $parent_id);
    }

    public static function terminal_submit(array $owner, array $draft)
    {
        $result = self::submit_area_post($owner, $draft['echo_area'], $draft['subject'], $draft['body'], (int) ($draft['reply']->id ?? 0));
        if (is_wp_error($result)) {
            return $result;
        }
        return match ($result) {
            'pending' => __('Echomail post submitted for moderation.', 'anything-goes-bbs'),
            'duplicate' => __('This echomail post already exists.', 'anything-goes-bbs'),
            'posted' => __('Echomail post published.', 'anything-goes-bbs'),
        };
    }

    /** Queue a published local post for its area's selected uplink. */
    private static function queue_local_delivery(int $message_id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $message = $wpdb->get_row($wpdb->prepare(
            'SELECT m.id,m.area_id,m.source_type,m.status,a.uplink_address,a.enabled FROM %i m INNER JOIN %i a ON a.id=m.area_id WHERE m.id=%d LIMIT 1',
            self::messages_table(), self::areas_table(), $message_id));
        if (!$message || $message->source_type !== 'local' || $message->status !== 'published' || empty($message->enabled)) {
            return;
        }
        $peer_address = self::normalize_peer_address((string) $message->uplink_address);
        if ($peer_address === null) {
            return;
        }
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (message_id,area_id,peer_address,status,attempts,next_attempt_at,last_error,created_at,updated_at)
             SELECT id,area_id,%s,\'queued\',0,%s,\'\',%s,%s FROM %i WHERE id=%d AND status=\'published\' AND source_type=\'local\'',
            self::deliveries_table(), $peer_address, $now, $now, $now, self::messages_table(), $message_id));
        if ($inserted === false) {
            return;
        }
        if ($inserted === 1) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(self::messages_table(), ['network_status' => 'queued'], ['id' => $message_id], ['%s'], ['%d']);
            self::schedule_outbound_queue();
        } else {
            self::refresh_message_network_status($message_id);
        }
    }

    /** Deliver one queued batch to its configured area uplink. */
    public static function process_outbound_queue(): void
    {
        global $wpdb;
        if (!class_exists('CM_FIDO_BinkP_Client')) {
            return;
        }
        $deliveries = self::deliveries_table();
        $messages_table = self::messages_table();
        $areas = self::areas_table();
        $now = current_time('mysql', true);
        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='queued',next_attempt_at=%s,last_error=%s,updated_at=%s WHERE status='sending' AND updated_at<%s",
            $deliveries, $now, __('Previous BinkP attempt did not finish; retrying with the same message IDs.', 'anything-goes-bbs'), $now, $stale));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i d INNER JOIN %i a ON a.id=d.area_id SET d.status='cancelled',d.last_error=%s,d.updated_at=%s WHERE d.status='queued' AND a.uplink_address<>d.peer_address",
            $deliveries, $areas, __('The area uplink changed before this message was sent.', 'anything-goes-bbs'), $now));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i d INNER JOIN %i m ON m.id=d.message_id SET d.status='cancelled',d.last_error=%s,d.updated_at=%s WHERE d.status='queued' AND (m.status<>'published' OR m.source_type<>'local')",
            $deliveries, $messages_table, __('This message is no longer eligible for outbound echomail.', 'anything-goes-bbs'), $now));
        self::refresh_cancelled_network_statuses();
        $postponed = gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i d INNER JOIN %i a ON a.id=d.area_id SET d.next_attempt_at=%s,d.last_error=%s,d.updated_at=%s WHERE d.status='queued' AND d.next_attempt_at<=%s AND a.enabled=0",
            $deliveries, $areas, $postponed, __('The echomail area is disabled; delivery will resume if it is enabled again.', 'anything-goes-bbs'), $now, $now));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $first = $wpdb->get_row($wpdb->prepare(
            "SELECT d.peer_address FROM %i d INNER JOIN %i m ON m.id=d.message_id INNER JOIN %i a ON a.id=d.area_id WHERE d.status='queued' AND d.next_attempt_at<=%s AND a.enabled=1 AND a.uplink_address=d.peer_address AND m.status='published' AND m.source_type='local' ORDER BY d.created_at ASC,d.id ASC LIMIT 1",
            $deliveries, $messages_table, $areas, $now));
        if (!$first) {
            self::schedule_next_outbound_attempt();
            return;
        }
        $peer_address = self::normalize_peer_address((string) $first->peer_address);
        if ($peer_address === null) {
            self::schedule_next_outbound_attempt();
            return;
        }
        $next_contact = CM_FIDO_BinkP_Client::next_contact_time($peer_address);
        if ($next_contact !== 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update($deliveries, [
                'next_attempt_at' => gmdate('Y-m-d H:i:s', $next_contact ?? time() + HOUR_IN_SECONDS),
                'last_error' => __('Waiting for the remote node’s Zone Mail Hour.', 'anything-goes-bbs'),
                'updated_at' => $now,
            ], ['peer_address' => $peer_address, 'status' => 'queued']);
            self::schedule_next_outbound_attempt();
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id AS delivery_id,d.message_id,d.area_id,d.peer_address,d.attempts,COALESCE(a.wire_area_tag,a.area_tag) AS area_tag,
             a.network_zone,m.origin_address,m.author_name,m.subject,m.body,m.msgid,m.reply_msgid,m.ftn_date
             FROM %i d INNER JOIN %i m ON m.id=d.message_id INNER JOIN %i a ON a.id=d.area_id
             WHERE d.peer_address=%s AND d.status='queued' AND d.next_attempt_at<=%s AND a.enabled=1
             AND a.uplink_address=d.peer_address AND m.status='published' AND m.source_type='local' ORDER BY d.id ASC LIMIT 100",
            $deliveries, $messages_table, $areas, $peer_address, $now));
        if (!$rows) {
            self::schedule_next_outbound_attempt();
            return;
        }

        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zones = CM_FIDO_FTN_Networks::configured($settings);
        $zone = CM_FIDO_FTN_Networks::scope($peer_address, $zones);
        // Use the same network identity as submit_local_post, even if settings changed while queued.
        $origin = $zone === 0 ? CM_FIDO_FTN_Networks::canonical_aka((string) $settings['primary_aka']) : $zones[$zone];
        $claimed = [];
        foreach ($rows as $row) {
            if ((int) $row->network_zone !== $zone
                || $origin === null
                || CM_FIDO_FTN_Networks::canonical_aka((string) $row->origin_address) !== $origin
                || !str_starts_with((string) $row->msgid, CM_FIDO_FTN_Networks::numeric($origin) . ' ')) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hold this delivery before claiming it for BinkP.
                $wpdb->update($deliveries, [
                    'status' => 'failed',
                    'last_error' => __('The stored echomail origin or area does not match the uplink network.', 'anything-goes-bbs'),
                    'updated_at' => $now,
                ], ['id' => (int) $row->delivery_id, 'status' => 'queued']);
                self::refresh_message_network_status((int) $row->message_id);
                continue;
            }
            if (!CM_FIDO_BinkP_Client::valid_msgid((string) $row->msgid)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($deliveries, [
                    'status' => 'failed',
                    'last_error' => __('The stored FTN MSGID does not have an eight-digit hexadecimal serial.', 'anything-goes-bbs'),
                    'updated_at' => $now,
                ], ['id' => (int) $row->delivery_id, 'status' => 'queued']);
                self::refresh_message_network_status((int) $row->message_id);
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='sending',attempts=attempts+1,updated_at=%s WHERE id=%d AND status='queued' AND next_attempt_at<=%s",
                $deliveries, $now, (int) $row->delivery_id, $now));
            if ($updated === 1) {
                $claimed[] = $row;
            }
        }
        if ($claimed === []) {
            self::schedule_next_outbound_attempt();
            return;
        }

        $nodes = self::configured_uplink_nodes(false);
        $node = $nodes[$peer_address] ?? null;
        $settings['packet_origin_aka'] = $origin;
        try {
            if (!is_array($node) || empty($node['enabled'])) {
                throw new RuntimeException('The selected echomail uplink is missing or disabled in remote-node settings.');
            }
            $messages = [];
            foreach ($claimed as $row) {
                $messages[] = [
                    'area_tag' => (string) $row->area_tag,
                    'author_name' => (string) $row->author_name,
                    'subject' => (string) $row->subject,
                    'body' => (string) $row->body,
                    'msgid' => (string) $row->msgid,
                    'reply_msgid' => (string) $row->reply_msgid,
                    'ftn_date' => (string) $row->ftn_date,
                ];
            }
            $packet = CM_FIDO_BinkP_Client::build_echomail_packet($node, $settings, $messages);
            $result = CM_FIDO_BinkP_Client::send_echomail_batch($node, $settings, $messages, $packet);
            foreach ($claimed as $row) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($deliveries, [
                    'status' => 'sent',
                    'last_error' => '',
                    'packet_filename' => (string) $result['packet_filename'],
                    'packet_sha256' => (string) $result['packet_sha256'],
                    'packet_bytes' => (int) $result['packet_bytes'],
                    'sent_at' => current_time('mysql', true),
                    'updated_at' => current_time('mysql', true),
                ], ['id' => (int) $row->delivery_id, 'status' => 'sending'], ['%s','%s','%s','%s','%d','%s','%s'], ['%d','%s']);
                self::refresh_message_network_status((int) $row->message_id);
            }
        } catch (Throwable $error) {
            $reason = self::clean_text($error->getMessage(), 500);
            foreach ($claimed as $row) {
                $attempt = min(7, (int) $row->attempts + 1);
                $delay = min(3600, 60 * (2 ** max(0, $attempt - 1)));
                $next_contact = CM_FIDO_BinkP_Client::next_contact_time($peer_address);
                $retry_after = $next_contact === 0 ? time() + $delay : ($next_contact ?? time() + HOUR_IN_SECONDS);
                $next_attempt = gmdate('Y-m-d H:i:s', $retry_after);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($deliveries, [
                    'status' => 'queued',
                    'next_attempt_at' => $next_attempt,
                    'last_error' => $reason,
                    'updated_at' => current_time('mysql', true),
                ], ['id' => (int) $row->delivery_id, 'status' => 'sending'], ['%s','%s','%s','%s'], ['%d','%s']);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update(self::messages_table(), ['network_status' => 'queued'], ['id' => (int) $row->message_id], ['%s'], ['%d']);
            }
        }
        self::schedule_next_outbound_attempt();
    }

    private static function refresh_message_network_status(int $message_id): void
    {
        global $wpdb;
        $table = self::deliveries_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE message_id=%d AND status IN ('queued','sending')", $table, $message_id));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $sent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE message_id=%d AND status='sent'", $table, $message_id));
        $status = $pending > 0 ? 'queued' : ($sent > 0 ? 'sent' : 'local');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->update(self::messages_table(), ['network_status' => $status], ['id' => $message_id], ['%s'], ['%d']);
    }

    private static function refresh_cancelled_network_statuses(): void
    {
        global $wpdb;
        $messages = self::messages_table();
        $deliveries = self::deliveries_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query(
            $wpdb->prepare("UPDATE %i m SET network_status=CASE
                WHEN EXISTS (SELECT 1 FROM %i d WHERE d.message_id=m.id AND d.status IN ('queued','sending')) THEN 'queued'
                WHEN EXISTS (SELECT 1 FROM %i d WHERE d.message_id=m.id AND d.status='sent') THEN 'sent'
                ELSE 'local' END
             WHERE m.id IN (SELECT message_id FROM %i WHERE status='cancelled')", $messages, $deliveries, $deliveries, $deliveries)
        );
    }

    private static function schedule_outbound_queue(): void
    {
        $existing = wp_next_scheduled(self::OUTBOUND_CRON_HOOK);
        $soon = time() + 5;
        if ($existing && $existing > $soon + 60) {
            wp_unschedule_event($existing, self::OUTBOUND_CRON_HOOK);
            $existing = false;
        }
        if (!$existing) {
            wp_schedule_single_event($soon, self::OUTBOUND_CRON_HOOK);
        }
    }

    private static function schedule_next_outbound_attempt(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $next = $wpdb->get_var($wpdb->prepare("SELECT MIN(next_attempt_at) FROM %i WHERE status='queued'", self::deliveries_table()));
        if (!$next || wp_next_scheduled(self::OUTBOUND_CRON_HOOK)) {
            return;
        }
        $timestamp = strtotime((string) $next . ' UTC');
        wp_schedule_single_event($timestamp !== false && $timestamp > time() ? $timestamp : time() + 5, self::OUTBOUND_CRON_HOOK);
    }

    private static function limit_utf8_bytes(string $value, int $limit): string
    {
        if (strlen($value) <= $limit) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $limit, 'UTF-8');
        }
        $value = substr($value, 0, $limit);
        while ($value !== '' && preg_match('//u', $value) !== 1) {
            $value = substr($value, 0, -1);
        }
        return $value;
    }

    private static function reply_subject(string $subject): string
    {
        return stripos($subject, 'RE:') === 0 ? $subject : 'RE: ' . $subject;
    }

    private static function quote_body(string $body): string
    {
        $lines = preg_split('/\r\n|\n|\r/', CM_FIDO_ANSI::plain($body)) ?: [];
        return implode("\n", array_map(static function (string $line): string {
            return '> ' . $line;
        }, $lines));
    }

    private static function get_published_message(int $area_id, int $number)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE area_id=%d AND message_number=%d AND status=\'published\' LIMIT 1', self::messages_table(), $area_id, $number));
    }

    private static function get_published_thread(int $area_id, int $root_number): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT m.*, seen.message_number IS NOT NULL AS seen FROM %i m
             LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
             WHERE m.area_id=%d AND m.thread_root_number=%d AND m.status='published' ORDER BY m.message_number ASC",
            self::messages_table(), self::individual_reads_table(), get_current_user_id(), $area_id, $root_number)) ?: [];
    }

    private static function get_message_by_id_in_area(int $id, int $area_id)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND area_id=%d AND status=\'published\' LIMIT 1', self::messages_table(), $id, $area_id));
    }

    private static function get_area_by_id(int $id)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d LIMIT 1', self::areas_table(), $id));
    }

    private static function area_url(string $tag): string
    {
        return CM_FIDO_BBS_URL::url('echomail/' . rawurlencode($tag) . '/');
    }

    private static function compose_url(string $tag): string
    {
        return CM_FIDO_BBS_URL::url('echomail/' . rawurlencode($tag) . '/new/');
    }

    private static function message_url(string $tag, int $number): string
    {
        return CM_FIDO_BBS_URL::url('echomail/' . rawurlencode($tag) . '/' . $number . '/');
    }

    private static function thread_url(string $tag, int $root_number): string
    {
        return CM_FIDO_BBS_URL::url('echomail/' . rawurlencode($tag) . '/thread/' . $root_number . '/');
    }

    public static function add_admin_menu(): void
    {
        $areas_hook = add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Fido Echomail Areas', 'anything-goes-bbs'),
            __('Echomail Areas', 'anything-goes-bbs'),
            'manage_options',
            'cm-fido-echomail',
            [self::class, 'render_admin_page'],
            1
        );
        if ($areas_hook !== false) {
            add_action('load-' . $areas_hook, static function (): void {
                wp_enqueue_style('cm-fido-echo-areas-admin', CM_FIDO_URL . 'assets/cm-fido-echo-areas-admin.css', [], CM_FIDO_VERSION);
            });
        }
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('FidoNet Report', 'anything-goes-bbs'),
            __('FidoNet Report', 'anything-goes-bbs'),
            'manage_options',
            'cm-fido-fidonet-report',
            [self::class, 'render_fidonet_report']
        );
    }

    public static function render_fidonet_report(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view FidoNet reports.', 'anything-goes-bbs'), '', ['response' => 403]);
        }

        echo '<div class="wrap"><h1>' . esc_html__('FidoNet Report', 'anything-goes-bbs') . '</h1>';
        if (!CM_FIDO_Report_History::render_navigation('fidonet', 'cm-fido-fidonet-report')) {
            $day = current_datetime()->setTime(0, 0);
            $utc = new DateTimeZone('UTC');
            self::render_fidonet_snapshot(
                $day->setTimezone($utc)->format('Y-m-d H:i:s'),
                $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')
            );
        }
        echo '</div>';
    }

    /** Internal report renderer for the administrator screen and scheduled snapshots. */
    public static function render_fidonet_snapshot(string $start, string $end): void
    {
        global $wpdb;
        $netmail = $wpdb->prefix . 'cm_fido_netmail';
        $outbox = $wpdb->prefix . 'cm_fido_outbox';
        $messages = self::messages_table();
        $areas = self::areas_table();
        $deliveries = self::deliveries_table();
        $quarantine = self::quarantine_table();

        echo '<p>' . esc_html(__('Stored counts include all retained dates. Daily counts cover the report date in the site time zone.', 'anything-goes-bbs')) . '</p>';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $netmail_by_recipient = $wpdb->get_results($wpdb->prepare(
            "SELECT recipient_user_id,recipient_packet_id,recipient_status,COUNT(*) AS stored,
                    COUNT(CASE WHEN received_at >= %s AND received_at < %s THEN 1 END) AS today
             FROM %i GROUP BY recipient_user_id,recipient_packet_id,recipient_status
             ORDER BY today DESC,stored DESC",
            $start, $end, $netmail));
        $rows = [];
        foreach ((array) $netmail_by_recipient as $row) {
            $user = $row->recipient_user_id ? get_userdata((int) $row->recipient_user_id) : false;
            $recipient = $user ? $user->user_login : __('Unassigned', 'anything-goes-bbs');
            if (!$user && $row->recipient_packet_id) {
                /* translators: Packet identity ID. */
                $recipient = sprintf(__('Packet identity #%d', 'anything-goes-bbs'), (int) $row->recipient_packet_id);
            } elseif (!$user && $row->recipient_user_id) {
                /* translators: WordPress user ID. */
                $recipient = sprintf(__('WordPress user #%d', 'anything-goes-bbs'), (int) $row->recipient_user_id);
            }
            $rows[] = [$recipient, $row->recipient_status, $row->stored, $row->today];
        }
        self::fidonet_report_table(__('Received netmail by recipient', 'anything-goes-bbs'), [
            __('Recipient', 'anything-goes-bbs'), __('Mapping', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('Received today', 'anything-goes-bbs'),
        ], $rows, [2, 3]);

        $queue_rows = [];
        foreach ([[__('Netmail', 'anything-goes-bbs'), $outbox], [__('Echomail', 'anything-goes-bbs'), $deliveries]] as [$kind, $table]) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $counts = $wpdb->get_results($wpdb->prepare(
                "SELECT status,COUNT(*) AS stored,
                        COUNT(CASE WHEN updated_at >= %s AND updated_at < %s THEN 1 END) AS updated_today
                 FROM %i GROUP BY status ORDER BY status",
                $start, $end, $table));
            foreach ((array) $counts as $row) {
                $queue_rows[] = [$kind, $row->status, $row->stored, $row->updated_today];
            }
        }
        self::fidonet_report_table(__('Outbound deliveries by current status', 'anything-goes-bbs'), [
            __('Type', 'anything-goes-bbs'), __('Status', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('Updated today', 'anything-goes-bbs'),
        ], $queue_rows, [2, 3]);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $area_counts = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id,a.area_tag,a.enabled,a.uplink_address,COUNT(m.id) AS stored,
                    COUNT(CASE WHEN m.source_type='inbound' AND m.created_at >= %s AND m.created_at < %s THEN 1 END) AS received_today,
                    COUNT(CASE WHEN m.source_type='local' AND m.created_at >= %s AND m.created_at < %s THEN 1 END) AS local_today
             FROM %i a LEFT JOIN %i m ON m.area_id=a.id
             GROUP BY a.id,a.area_tag,a.enabled,a.uplink_address ORDER BY a.area_tag",
            $start, $end, $start, $end, $areas, $messages));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $area_sent = $wpdb->get_results($wpdb->prepare(
            "SELECT area_id,COUNT(*) AS total FROM %i
             WHERE status='sent' AND sent_at >= %s AND sent_at < %s GROUP BY area_id",
            $deliveries, $start, $end), OBJECT_K);
        $rows = [];
        foreach ((array) $area_counts as $row) {
            $rows[] = [$row->area_tag, $row->enabled ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs'),
                $row->uplink_address, $row->stored, $row->received_today, $row->local_today, $area_sent[$row->id]->total ?? 0];
        }
        self::fidonet_report_table(__('Echomail groups', 'anything-goes-bbs'), [
            __('Area', 'anything-goes-bbs'), __('State', 'anything-goes-bbs'), __('Uplink', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'),
            __('Received today', 'anything-goes-bbs'), __('Local posts today', 'anything-goes-bbs'), __('Deliveries sent today', 'anything-goes-bbs'),
        ], $rows, [3, 4, 5, 6]);

        self::render_fidonet_systems($netmail, $outbox, $start, $end);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $quarantined = $wpdb->get_results($wpdb->prepare(
            "SELECT reason,COUNT(*) AS stored,
                    COUNT(CASE WHEN received_at >= %s AND received_at < %s THEN 1 END) AS today,
                    MIN(received_at) AS oldest
             FROM %i GROUP BY reason ORDER BY stored DESC,reason",
            $start, $end, $quarantine));
        $rows = [];
        foreach ((array) $quarantined as $row) {
            $rows[] = [$row->reason, $row->stored, $row->today, get_date_from_gmt($row->oldest)];
        }
        self::fidonet_report_table(__('Echomail quarantine', 'anything-goes-bbs'), [
            __('Reason', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('Received today', 'anything-goes-bbs'), __('Oldest (site time)', 'anything-goes-bbs'),
        ], $rows, [1, 2]);
    }

    private static function render_fidonet_systems(string $netmail, string $outbox, string $start, string $end): void
    {
        global $wpdb;
        $nodes = self::configured_uplink_nodes(false);
        $sources = [
            ['netmail_in', $netmail, 'packet_source', 'received_at', '1=1'],
            ['netmail_out', $outbox, "COALESCE(NULLIF(next_hop_address,''),remote_address)", 'sent_at', "status='sent'"],
            ['echo_in', self::messages_table(), 'packet_source', 'created_at', "source_type='inbound'"],
            ['echo_out', self::deliveries_table(), 'peer_address', 'sent_at', "status='sent'"],
        ];
        $counts = [];
        foreach ($sources as [$key, $table, $peer, $date, $condition]) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $results = $wpdb->get_results($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The query expressions come from fixed SQL in this method.
                "SELECT {$peer} AS peer,COUNT(*) AS total FROM %i
                 WHERE {$condition} AND {$date} >= %s AND {$date} < %s GROUP BY {$peer}",
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $table, $start, $end));
            foreach ((array) $results as $row) {
                $address = self::normalize_peer_address((string) $row->peer) ?? '—';
                $counts[$address][$key] = ($counts[$address][$key] ?? 0) + (int) $row->total;
            }
        }

        [$sessions, $coverage, $issues, $activityAvailable] = self::fidonet_report_sessions($start, $end);
        echo '<h2>' . esc_html__('BinkP activity coverage', 'anything-goes-bbs') . '</h2><p>' . esc_html($coverage) . '</p>';
        $addresses = array_unique(array_merge(array_keys($nodes), array_keys($counts), array_keys($sessions)));
        natcasesort($addresses);
        $rows = [];
        $emptyActivity = $activityAvailable ? 0 : '—';
        foreach ($addresses as $address) {
            $counts_for_peer = $counts[$address] ?? [];
            $activity = $sessions[$address] ?? [];
            $state = isset($nodes[$address])
                ? (!empty($nodes[$address]['enabled']) ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs'))
                : __('Unconfigured or unknown', 'anything-goes-bbs');
            $rows[] = [$address, $state, $counts_for_peer['netmail_in'] ?? 0, $counts_for_peer['netmail_out'] ?? 0,
                $counts_for_peer['echo_in'] ?? 0, $counts_for_peer['echo_out'] ?? 0,
                $activity['inbound'] ?? $emptyActivity, $activity['polls'] ?? $emptyActivity,
                $activity['send_attempts'] ?? $emptyActivity, $activity['failures'] ?? $emptyActivity];
        }
        self::fidonet_report_table(__('FidoNet systems today', 'anything-goes-bbs'), [
            __('System', 'anything-goes-bbs'), __('Configuration', 'anything-goes-bbs'), __('Netmail received', 'anything-goes-bbs'), __('Netmail sent', 'anything-goes-bbs'),
            __('Echomail received', 'anything-goes-bbs'), __('Echomail deliveries sent', 'anything-goes-bbs'),
            __('Inbound sessions', 'anything-goes-bbs'), __('Outbound polls', 'anything-goes-bbs'), __('Direct send attempts', 'anything-goes-bbs'), __('Session failures', 'anything-goes-bbs'),
        ], $rows, range(2, 9));

        arsort($issues);
        $rows = [];
        foreach ($issues as $reason => $count) {
            $rows[] = [$reason, $count];
        }
        self::fidonet_report_table(__('BinkP session and receive failures today', 'anything-goes-bbs'), [
            __('Category or reason', 'anything-goes-bbs'), __('Observed count', 'anything-goes-bbs'),
        ], $rows, [1]);
    }

    private static function fidonet_report_sessions(string $start, string $end): array
    {
        $totals = CM_FIDO_Report_History::totals('fidonet', $start, $end);
        if ($totals === null) {
            return [[], __('Database activity is unavailable.', 'anything-goes-bbs'), [], false];
        }
        $sessions = [];
        $issues = [];
        foreach ($totals as $row) {
            $address = self::normalize_peer_address($row['peer']) ?? '—';
            $metric = $row['metric'];
            $quantity = (int) $row['quantity'];
            if (in_array($metric, ['inbound', 'polls', 'send_attempts'], true)) {
                $sessions[$address][$metric] = ($sessions[$address][$metric] ?? 0) + $quantity;
            }
            if ($metric === 'failure') {
                $sessions[$address]['failures'] = ($sessions[$address]['failures'] ?? 0) + $quantity;
            }
            if ($metric === 'failure' || $metric === 'receive_issue') {
                $reason = $row['reason'];
                $issues[$reason] = ($issues[$reason] ?? 0) + $quantity;
            }
        }
        return [$sessions, CM_FIDO_Report_History::coverage(), $issues, true];
    }

    private static function fidonet_report_table(string $title, array $headings, array $rows, array $countColumns): void
    {
        echo '<h2>' . esc_html($title) . '</h2>';
        if (!$rows) {
            echo '<p>' . esc_html__('No matching records.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $totals = array_fill_keys($countColumns, 0);
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($headings as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            foreach ($countColumns as $column) {
                $count = $row[$column] ?? null;
                $totals[$column] = $totals[$column] !== null && is_numeric($count)
                    ? $totals[$column] + (int) $count
                    : null;
            }
            echo '<tr>';
            foreach ($row as $value) {
                echo '<td>' . esc_html((string) ($value === '' ? '—' : $value)) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody><tfoot><tr><th scope="row">' . esc_html__('Total', 'anything-goes-bbs') . '</th>';
        for ($column = 1; $column < count($headings); $column++) {
            $value = array_key_exists($column, $totals) ? ($totals[$column] ?? '—') : '';
            echo '<td>' . esc_html((string) $value) . '</td>';
        }
        echo '</tr></tfoot></table>';
    }

    public static function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage echomail areas.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $areas = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY area_tag ASC', self::areas_table()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $quarantined = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT 100', self::quarantine_table()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $unknown_area_groups = $wpdb->get_results($wpdb->prepare('SELECT area_tag,COUNT(*) AS message_count FROM %i WHERE reason=\'unknown_area\' AND network_zone=0 GROUP BY area_tag ORDER BY area_tag ASC', self::quarantine_table()));
        $users = array_column(get_users(['fields' => ['ID', 'display_name', 'user_login'], 'number' => 500]), null, 'ID');
        $uplink_nodes = self::configured_uplink_nodes();
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        echo '<div class="wrap"><h1>' . esc_html__('Fido Echomail Areas', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Area management is local to this BBS. Inbound packet messages for configured areas are imported without changing their network content.', 'anything-goes-bbs') . '</p>';
        CM_FIDO_Menu_Standard::zoneForm();
        $areafix_notice_key = 'cm_fido_echomail_areafix_notice_' . (int) get_current_user_id();
        $areafix_notice = get_transient($areafix_notice_key);
        if (is_array($areafix_notice) && !empty($areafix_notice['message'])) {
            $notice_class = ($areafix_notice['type'] ?? '') === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($notice_class) . ' inline"><p>' . esc_html((string) $areafix_notice['message']) . '</p></div>';
            delete_transient($areafix_notice_key);
        }
        $backbone_notice_key = 'cm_fido_echomail_backbone_notice_' . (int) get_current_user_id();
        $backbone_notice = get_transient($backbone_notice_key);
        if (is_array($backbone_notice) && !empty($backbone_notice['message'])) {
            $notice_class = ($backbone_notice['type'] ?? '') === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($notice_class) . ' inline"><p>' . esc_html((string) $backbone_notice['message']) . '</p></div>';
            delete_transient($backbone_notice_key);
        }
        echo '<h2>' . esc_html__('Configured areas', 'anything-goes-bbs') . '</h2>';
        if ($areas) {
            self::render_area_rows($areas, $users, $uplink_nodes);
        } else {
            echo '<p>' . esc_html__('No areas have been configured.', 'anything-goes-bbs') . '</p>';
        }
        echo '<h2>' . esc_html__('Add an area', 'anything-goes-bbs') . '</h2>';
        self::area_editor_form(null, $users, $uplink_nodes, $zones);
        self::render_areafix_panel();
        echo '<h2>' . esc_html__('Inbound messages needing review', 'anything-goes-bbs') . '</h2>';
        if (!$quarantined) {
            echo '<p>' . esc_html__('No echomail messages are quarantined.', 'anything-goes-bbs') . '</p>';
        } else {
            if ($unknown_area_groups) {
                echo '<h3>' . esc_html__('FidoNet unknown-area bulk actions', 'anything-goes-bbs') . '</h3><p>' . esc_html__('Create and enable an area to retry its messages, or permanently delete all FidoNet unknown-area records for that tag. Review isolated-zone records individually.', 'anything-goes-bbs') . '</p><ul>';
                foreach ($unknown_area_groups as $group) {
                    $tag = (string) $group->area_tag;
                    /* translators: Number of quarantined messages. */
                    echo '<li><strong>' . esc_html($tag) . '</strong> · ' . esc_html(sprintf(_n('%s quarantined message', '%s quarantined messages', (int) $group->message_count, 'anything-goes-bbs'), number_format_i18n((int) $group->message_count))) . ' ';
                    ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                        <input type="hidden" name="action" value="cm_fido_echo_quarantine_area_action" /><input type="hidden" name="area_tag" value="<?php echo esc_attr($tag); ?>" />
                        <?php wp_nonce_field('cm_fido_echo_quarantine_area_' . strtoupper($tag)); ?>
                        <button class="button" type="submit"><?php echo esc_html(sprintf(/* translators: Echomail area tag. */ __('Delete all quarantined messages for %s', 'anything-goes-bbs'), $tag)); ?></button>
                    </form>
                    <?php
                    echo '</li>';
                }
                echo '</ul>';
            }
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Area', 'anything-goes-bbs') . '</th><th>' . esc_html__('Reason', 'anything-goes-bbs') . '</th><th>' . esc_html__('Packet source', 'anything-goes-bbs') . '</th><th>' . esc_html__('Received', 'anything-goes-bbs') . '</th><th>' . esc_html__('Action', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
            foreach ($quarantined as $item) {
                $payload = json_decode((string) $item->message_data, true);
                $preview = is_array($payload) ? $payload : [];
                echo '<tr><td>' . esc_html($item->area_tag ?: '—') . '</td><td>' . esc_html($item->detail);
                if ($preview) {
                    /* translators: 1: sender name. 2: message subject. */
                    echo '<br /><small>' . esc_html(sprintf(__('From: %1$s · Subject: %2$s', 'anything-goes-bbs'), (string) ($preview['author_name'] ?? ''), (string) ($preview['subject'] ?? ''))) . '</small>';
                    if (!empty($preview['body_preview'])) {
                        echo '<br /><small>' . esc_html((string) $preview['body_preview']) . '</small>';
                    }
                }
                echo '</td><td>' . esc_html($item->packet_source) . '</td><td>' . esc_html($item->received_at) . '</td><td>';
                ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                    <input type="hidden" name="action" value="cm_fido_echo_quarantine_action" /><input type="hidden" name="quarantine_id" value="<?php echo esc_attr((string) $item->id); ?>" />
                    <?php wp_nonce_field('cm_fido_echo_quarantine_' . (int) $item->id); ?>
                    <?php if ($item->reason === 'unknown_area') : ?><button class="button" name="operation" value="retry" type="submit"><?php esc_html_e('Retry after area setup', 'anything-goes-bbs'); ?></button><?php endif; ?>
                    <button class="button" name="operation" value="delete" type="submit"><?php esc_html_e('Delete quarantine record', 'anything-goes-bbs'); ?></button>
                </form>
                <?php
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    /** Render administrator controls for sending standard AreaFix netmail requests. */
    private static function render_areafix_panel(): void
    {
        $cache = get_option(self::BACKBONE_CACHE_OPTION, []);
        $entries = is_array($cache) && isset($cache['entries']) && is_array($cache['entries']) ? $cache['entries'] : [];
        $fetched_at = is_array($cache) ? (string) ($cache['fetched_at'] ?? '') : '';
        $configured = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
        $nodes = [];
        if (is_array($configured)) {
            foreach ($configured as $node) {
                if (!is_array($node) || empty($node['enabled']) || trim((string) ($node['areafix_password'] ?? '')) === '') {
                    continue;
                }
                $address = trim((string) ($node['address'] ?? ''));
                if ($address !== '') {
                    $nodes[] = [
                        'address' => $address,
                        'name' => trim((string) ($node['areafix_name'] ?? '')) ?: 'AreaFix',
                    ];
                }
            }
        }
        echo '<h2>' . esc_html__('AreaFix requests', 'anything-goes-bbs') . '</h2>';
        echo '<p>' . esc_html__('AreaFix uses private netmail to manage echomail links with a remote hub. The configured AreaFix password is inserted as the request subject when sent and is not shown in the outbox. Replies, including area lists, arrive as private netmail in the Sysop inbox.', 'anything-goes-bbs') . '</p>';
        echo '<p><a href="' . esc_url(self::BACKBONE_SOURCE_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('BACKBONE.NA source', 'anything-goes-bbs') . '</a> · ';
        echo $fetched_at !== ''
            /* translators: 1: cache update time. 2: number of area tags. */
            ? esc_html(sprintf(__('Cached %1$s (%2$d area tags).', 'anything-goes-bbs'), get_date_from_gmt($fetched_at, get_option('date_format') . ' ' . get_option('time_format')), count($entries)))
            : esc_html__('No cached copy yet.', 'anything-goes-bbs');
        echo ' ' . esc_html__('This is an advisory backbone area list; the selected peer’s AreaFix response determines what it offers.', 'anything-goes-bbs') . '</p>';
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:8px 0 14px">
            <input type="hidden" name="action" value="cm_fido_echo_save_backbone_schedule" />
            <?php wp_nonce_field('cm_fido_echo_save_backbone_schedule'); ?>
            <label><input type="checkbox" name="enabled" value="1" <?php checked(self::backbone_schedule_enabled()); ?> /> <?php esc_html_e('Automatically refresh BACKBONE.NA weekly', 'anything-goes-bbs'); ?></label>
            <p class="description"><?php esc_html_e('Downloads the public area catalog from the CSC archive. Disabling the schedule keeps the cached list and manual refresh available.', 'anything-goes-bbs'); ?></p>
            <button class="button" type="submit"><?php esc_html_e('Save BACKBONE.NA schedule', 'anything-goes-bbs'); ?></button>
        </form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:8px 0 14px">
            <input type="hidden" name="action" value="cm_fido_echo_refresh_backbone" />
            <?php wp_nonce_field('cm_fido_echo_refresh_backbone'); ?>
            <button class="button" type="submit"><?php esc_html_e('Refresh BACKBONE.NA now', 'anything-goes-bbs'); ?></button>
        </form>
        <?php
        if ($entries !== []) {
            echo '<datalist id="cm-fido-backbone-area-tags">';
            foreach ($entries as $tag => $description) {
                echo '<option value="' . esc_attr((string) $tag) . '" label="' . esc_attr((string) $description) . '"></option>';
            }
            echo '</datalist>';
        }
        if ($nodes === []) {
            echo '<p class="description">' . esc_html__('No enabled peer has an AreaFix password yet. Configure the peer recipient name and password in Fido Settings → Remote-node credentials.', 'anything-goes-bbs') . '</p>';
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:900px">
            <input type="hidden" name="action" value="cm_fido_echo_areafix_request" />
            <?php wp_nonce_field('cm_fido_echo_areafix_request'); ?>
            <p><label><?php esc_html_e('Remote AreaFix peer', 'anything-goes-bbs'); ?> <select name="peer_address" required>
                <?php foreach ($nodes as $node) : ?>
                    <option value="<?php echo esc_attr($node['address']); ?>"><?php echo esc_html($node['name'] . ' — ' . $node['address']); ?></option>
                <?php endforeach; ?>
            </select></label></p>
            <p><label><?php esc_html_e('Request', 'anything-goes-bbs'); ?> <select name="command" required>
                <option value="list"><?php esc_html_e('List available areas (%LIST)', 'anything-goes-bbs'); ?></option>
                <option value="query"><?php esc_html_e('List my current links (%QUERY)', 'anything-goes-bbs'); ?></option>
                <option value="help"><?php /* translators: %HELP is a literal AreaFix command. */ esc_html_e('Request help (%HELP)', 'anything-goes-bbs'); ?></option>
                <option value="subscribe"><?php esc_html_e('Request an area link (+TAG)', 'anything-goes-bbs'); ?></option>
                <option value="unsubscribe"><?php esc_html_e('Request an area unlink (-TAG)', 'anything-goes-bbs'); ?></option>
            </select></label>
            <label><?php esc_html_e('Area tag for link/unlink', 'anything-goes-bbs'); ?> <input type="text" name="area_tag" maxlength="64" list="cm-fido-backbone-area-tags" placeholder="FIDO_AREA" /></label></p>
            <p><button class="button button-primary" type="submit"><?php esc_html_e('Queue AreaFix request', 'anything-goes-bbs'); ?></button></p>
        </form>
        <?php
    }

    /** Validate and queue one AreaFix command as private netmail. */
    public static function areafix_request(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to send AreaFix requests.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_echo_areafix_request');
        $address = sanitize_text_field((string) wp_unslash($_POST['peer_address'] ?? ''));
        $operation = sanitize_key((string) wp_unslash($_POST['command'] ?? ''));
        $command = '';
        if ($operation === 'list') {
            $command = '%LIST';
        } elseif ($operation === 'query') {
            $command = '%QUERY';
        } elseif ($operation === 'help') {
            $command = '%HELP';
        } elseif (in_array($operation, ['subscribe', 'unsubscribe'], true)) {
            $tag = self::normalize_areafix_area_tag(sanitize_text_field((string) wp_unslash($_POST['area_tag'] ?? '')));
            if ($tag !== null) {
                $command = ($operation === 'subscribe' ? '+' : '-') . $tag;
            }
        }
        if ($command === '' || !class_exists('CM_FIDO_Messages')) {
            $result = ['success' => false, 'message' => __('Enter a valid area tag and select a supported AreaFix request.', 'anything-goes-bbs')];
        } else {
            $result = CM_FIDO_Messages::queue_areafix_request($address, [$command]);
        }
        set_transient('cm_fido_echomail_areafix_notice_' . (int) get_current_user_id(), [
            'type' => !empty($result['success']) ? 'success' : 'error',
            'message' => (string) ($result['message'] ?? __('The AreaFix request could not be queued.', 'anything-goes-bbs')),
        ], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail'));
        exit;
    }

    private static function render_area_rows(array $areas, array $users, array $uplink_nodes): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection of an expanded row.
        $open_area = absint($_GET['echo_area'] ?? 0);
        $headings = [
            'display_name' => __('Area Name', 'anything-goes-bbs'),
            'area_tag' => __('Area Tag', 'anything-goes-bbs'),
            'enabled' => __('Reading / Inbound Import', 'anything-goes-bbs'),
            'moderated' => __('Moderated', 'anything-goes-bbs'),
            'downloadable' => __('Downloadable', 'anything-goes-bbs'),
            'sysop_only' => __('Sysop Only', 'anything-goes-bbs'),
            'uplink_address' => __('Main Uplink', 'anything-goes-bbs'),
        ];
        $yes = __('Yes', 'anything-goes-bbs');
        $no = __('No', 'anything-goes-bbs');
        echo '<div class="cm-fido-echo-admin-areas">';
        ?>
        <form class="cm-fido-echo-admin-columns cm-fido-echo-admin-headings" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="cm_fido_echo_save_bulk" />
            <?php wp_nonce_field('cm_fido_echo_save_bulk'); ?>
            <?php foreach ($headings as $field => $heading) : ?>
                <?php if (in_array($field, self::BULK_AREA_FIELDS, true)) : ?>
                    <label class="cm-fido-echo-admin-bulk-choice">
                        <span><?php echo esc_html($heading); ?></span>
                        <select name="<?php echo esc_attr($field); ?>">
                            <option value=""><?php esc_html_e('No change', 'anything-goes-bbs'); ?></option>
                            <option value="1"><?php esc_html_e('Select all', 'anything-goes-bbs'); ?></option>
                            <option value="0"><?php esc_html_e('Unselect all', 'anything-goes-bbs'); ?></option>
                        </select>
                    </label>
                <?php else : ?>
                    <span class="cm-fido-echo-admin-heading"><?php echo esc_html($heading); ?></span>
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="cm-fido-echo-admin-bulk-save">
                <button class="button" type="submit"><?php esc_html_e('Save bulk changes', 'anything-goes-bbs'); ?></button>
                <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query flag displays a fixed notice. ?>
                <?php if ((sanitize_text_field(wp_unslash($_GET['echo_bulk'] ?? ''))) === 'saved') : ?>
                    <span role="status"><?php esc_html_e('Bulk area settings saved.', 'anything-goes-bbs'); ?></span>
                <?php endif; ?>
            </div>
        </form>
        <?php
        foreach ($areas as $area) {
            $id = (int) $area->id;
            $enabled = !empty($area->enabled);
            $values = [
                'display_name' => $area->display_name ?: $area->area_tag,
                'area_tag' => $area->area_tag,
                'enabled' => $enabled ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs'),
                'moderated' => !empty($area->moderated) ? $yes : $no,
                'downloadable' => !empty($area->downloadable) ? $yes : $no,
                'sysop_only' => !empty($area->sysop_only) ? $yes : $no,
                'uplink_address' => $area->uplink_address ?: __('None', 'anything-goes-bbs'),
            ];
            ?>
            <details class="cm-fido-echo-admin-area" id="cm-fido-echo-area-<?php echo esc_attr((string) $id); ?>" <?php if ($id === $open_area) : ?>open<?php endif; ?>>
                <summary class="cm-fido-echo-admin-columns cm-fido-echo-admin-summary">
                    <?php foreach ($values as $column => $value) : ?>
                        <span class="cm-fido-echo-admin-cell">
                            <span class="cm-fido-echo-admin-label"><?php echo esc_html($headings[$column]); ?></span>
                            <span><?php echo esc_html($value); ?></span>
                        </span>
                    <?php endforeach; ?>
                </summary>
                <div class="cm-fido-echo-admin-editor">
                    <?php self::area_editor_form($area, $users, $uplink_nodes, []); ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="cm_fido_echo_area_action" />
                        <input type="hidden" name="area_id" value="<?php echo esc_attr((string) $id); ?>" />
                        <?php wp_nonce_field('cm_fido_echo_area_' . $id); ?>
                        <button class="button" name="operation" value="<?php echo $enabled ? 'disable' : 'enable'; ?>" type="submit"><?php echo esc_html($enabled ? __('Disable area', 'anything-goes-bbs') : __('Enable area', 'anything-goes-bbs')); ?></button>
                    </form>
                </div>
            </details>
            <?php
        }
        echo '</div>';
    }

    private static function area_admin_url(int $id): string
    {
        $url = admin_url('admin.php?page=cm-fido-echomail&bbs_section=mail');
        return $id > 0 ? add_query_arg('echo_area', $id, $url) . '#cm-fido-echo-area-' . $id : $url;
    }

    private static function area_editor_form($area, array $users, array $uplink_nodes, array $zones): void
    {
        $editing = is_object($area);
        $uplink_address = $editing ? (string) ($area->uplink_address ?? '') : '';
        $moderator = $editing ? (int) $area->moderator_user_id : 0;
        if ($moderator && !isset($users[$moderator])) {
            $users[$moderator] = get_userdata($moderator) ?: (object) [
                'ID' => $moderator, 'display_name' => __('Unavailable configured moderator', 'anything-goes-bbs'), 'user_login' => (string) $moderator,
            ];
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:900px">
            <input type="hidden" name="action" value="cm_fido_echo_save_area" />
            <input type="hidden" name="area_id" value="<?php echo esc_attr($editing ? (string) $area->id : '0'); ?>" />
            <input type="hidden" name="area_access_settings" value="1" />
            <?php wp_nonce_field('cm_fido_echo_save_area_' . ($editing ? (int) $area->id : 0)); ?>
            <p><label><?php esc_html_e('Area tag', 'anything-goes-bbs'); ?> <input class="regular-text" name="area_tag" maxlength="64" required value="<?php echo esc_attr($editing ? (string) $area->area_tag : ''); ?>" <?php disabled($editing); ?> /></label>
            <label><?php esc_html_e('Display name', 'anything-goes-bbs'); ?> <input class="regular-text" name="display_name" maxlength="160" value="<?php echo esc_attr($editing ? (string) $area->display_name : ''); ?>" /></label></p>
            <?php if (!$editing && $zones !== []) : ?>
                <p><label><?php esc_html_e('FTN network', 'anything-goes-bbs'); ?> <select name="network_zone">
                    <option value="0"><?php esc_html_e('FidoNet', 'anything-goes-bbs'); ?></option>
                    <?php foreach ($zones as $zone => $aka) : ?>
                        <option value="<?php echo esc_attr((string) $zone); ?>"><?php echo esc_html($aka); ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label><?php esc_html_e('Separate wire area tag', 'anything-goes-bbs'); ?> <input class="regular-text" name="wire_area_tag" maxlength="64" /></label><br />
                <span class="description"><?php esc_html_e('For an isolated zone, enter the upstream tag if it differs from the local area tag. Select an uplink in that zone. The network and tags are fixed after creating the area.', 'anything-goes-bbs'); ?></span></p>
            <?php elseif ($editing && !empty($area->network_zone)) : ?>
                <p><?php echo esc_html(sprintf(/* translators: 1: FTN network zone. 2: area tag sent to the upstream. */ __('Zone %1$d · Wire area tag %2$s', 'anything-goes-bbs'), (int) $area->network_zone, (string) $area->wire_area_tag)); ?></p>
            <?php endif; ?>
            <p><label><?php esc_html_e('Description', 'anything-goes-bbs'); ?><br /><textarea name="description" rows="3" cols="80"><?php echo esc_textarea($editing ? (string) $area->description : ''); ?></textarea></label></p>
            <p><label><?php esc_html_e('Outbound uplink', 'anything-goes-bbs'); ?> <select name="uplink_address"><option value=""><?php esc_html_e('None — keep new posts local', 'anything-goes-bbs'); ?></option>
                <?php foreach ($uplink_nodes as $address => $node) : ?>
                    <option value="<?php echo esc_attr($address); ?>" <?php selected($uplink_address, $address); ?>><?php echo esc_html((trim((string) ($node['areafix_name'] ?? '')) ?: __('Remote peer', 'anything-goes-bbs')) . ' — ' . $address); ?></option>
                <?php endforeach; ?>
                <?php if ($uplink_address !== '' && !isset($uplink_nodes[$uplink_address])) : ?><option value="<?php echo esc_attr($uplink_address); ?>" selected><?php echo esc_html(sprintf(/* translators: Configured uplink address. */ __('Unavailable configured peer — %s', 'anything-goes-bbs'), $uplink_address)); ?></option><?php endif; ?>
            </select></label><br /><span class="description"><?php esc_html_e('New local posts go to this peer. Isolated areas also receive only from this peer. Selecting an uplink does not send earlier posts.', 'anything-goes-bbs'); ?></span></p>
            <p><label><input type="checkbox" name="moderated" value="1" <?php checked($editing && !empty($area->moderated)); ?> /> <?php esc_html_e('Require approval for local posts in this area', 'anything-goes-bbs'); ?></label>
            <label><?php esc_html_e('Area moderator', 'anything-goes-bbs'); ?> <select name="moderator_user_id"><option value="0"><?php esc_html_e('Administrators', 'anything-goes-bbs'); ?></option>
                <?php foreach ($users as $user) : ?><option value="<?php echo esc_attr((string) $user->ID); ?>" <?php selected($moderator, (int) $user->ID); ?>><?php echo esc_html($user->display_name . ' (' . $user->user_login . ')'); ?></option><?php endforeach; ?>
            </select></label></p>
            <p><label><input type="checkbox" name="enabled" value="1" <?php checked(!$editing || !empty($area->enabled)); ?> /> <?php esc_html_e('Enabled for reading and inbound import', 'anything-goes-bbs'); ?></label></p>
            <p><label><input type="checkbox" name="downloadable" value="1" <?php checked(!$editing || !empty($area->downloadable)); ?> /> <?php esc_html_e('Allow caller QWK downloads', 'anything-goes-bbs'); ?></label><br />
            <label><input type="checkbox" name="sysop_only" value="1" <?php checked($editing && !empty($area->sysop_only)); ?> /> <?php esc_html_e('Restrict local access to sysops', 'anything-goes-bbs'); ?></label></p>
            <p><button class="button button-primary" type="submit"><?php echo esc_html($editing ? __('Save area', 'anything-goes-bbs') : __('Add area', 'anything-goes-bbs')); ?></button></p>
        </form>
        <?php
    }

    public static function save_area(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage echomail areas.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_save_area_' . $id);
        global $wpdb;
        $tag = self::normalize_area_tag(sanitize_text_field((string) wp_unslash($_POST['area_tag'] ?? '')));
        if ($tag === null && $id === 0) {
            wp_die(esc_html__('Enter a valid area tag. Tags cannot contain spaces or control characters or begin with + or -.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $current_area = $id > 0 ? $wpdb->get_row($wpdb->prepare('SELECT id,uplink_address,network_zone FROM %i WHERE id=%d LIMIT 1', self::areas_table(), $id)) : null;
        if ($id > 0 && !$current_area) {
            wp_die(esc_html__('The echomail area no longer exists.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        $raw_uplink = trim(sanitize_text_field((string) wp_unslash($_POST['uplink_address'] ?? '')));
        $uplink_address = $raw_uplink === '' ? '' : self::normalize_peer_address($raw_uplink);
        if ($raw_uplink !== '' && $uplink_address === null) {
            wp_die(esc_html__('Select a valid configured BinkP peer as the area uplink.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $uplink_address = (string) $uplink_address;
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zone = $current_area ? (int) $current_area->network_zone : absint($_POST['network_zone'] ?? 0);
        if (CM_FIDO_FTN_Networks::scope($uplink_address, $zones) !== $zone) {
            wp_die(esc_html__('The area and its uplink must belong to the same FTN network. Select an uplink for an isolated area.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        if ($uplink_address !== '') {
            $nodes = self::configured_uplink_nodes(false);
            $peer = $nodes[$uplink_address] ?? null;
            $unchanged = $current_area && self::normalize_peer_address((string) $current_area->uplink_address) === $uplink_address;
            if ((!is_array($peer) || empty($peer['enabled'])) && !$unchanged) {
                wp_die(esc_html__('The outbound uplink must be an enabled peer in Fido Settings → Remote-node credentials.', 'anything-goes-bbs'), '', ['response' => 400]);
            }
        }
        $data = [
            'display_name' => self::clean_text(sanitize_text_field((string) wp_unslash($_POST['display_name'] ?? '')), 160),
            'description' => sanitize_textarea_field((string) wp_unslash($_POST['description'] ?? '')),
            'moderated' => !empty($_POST['moderated']) ? 1 : 0,
            'uplink_address' => $uplink_address,
            'moderator_user_id' => absint($_POST['moderator_user_id'] ?? 0) ?: null,
            'enabled' => !empty($_POST['enabled']) ? 1 : 0,
            'updated_at' => current_time('mysql', true),
        ];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the exact checkbox value, without coercion.
        if (wp_unslash($_POST['area_access_settings'] ?? '') === '1') {
            $data['downloadable'] = !empty($_POST['downloadable']) ? 1 : 0;
            $data['sysop_only'] = !empty($_POST['sysop_only']) ? 1 : 0;
        }
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $updated = $wpdb->update(self::areas_table(), $data, ['id' => $id]);
            if ($updated === false) {
                wp_die(esc_html__('Area changes could not be saved.', 'anything-goes-bbs'), '', ['response' => 500]);
            }
            $old_uplink = self::normalize_peer_address((string) $current_area->uplink_address) ?: '';
            if ($old_uplink !== $uplink_address) {
                $deliveries = self::deliveries_table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET status='cancelled',last_error=%s,updated_at=%s WHERE area_id=%d AND status='queued' AND peer_address=%s",
                    $deliveries, __('The area uplink changed before this message was sent.', 'anything-goes-bbs'), current_time('mysql', true), $id, $old_uplink));
                self::refresh_cancelled_network_statuses();
            }
        } else {
            $data['area_tag'] = $tag;
            $data['network_zone'] = $zone;
            if ($zone !== 0) {
                $wire_tag = trim(sanitize_text_field((string) wp_unslash($_POST['wire_area_tag'] ?? '')));
                $data['wire_area_tag'] = self::normalize_area_tag($wire_tag !== '' ? $wire_tag : $tag);
                if ($data['wire_area_tag'] === null) {
                    wp_die(esc_html__('Enter a valid upstream wire area tag.', 'anything-goes-bbs'), '', ['response' => 400]);
                }
            }
            $data['created_at'] = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert(self::areas_table(), $data);
            if ($inserted === false) {
                wp_die(esc_html__('Area could not be added. The area tag may already be in use.', 'anything-goes-bbs'), '', ['response' => 400]);
            }
            $id = (int) $wpdb->insert_id;
            if (class_exists('CM_FIDO_QWK_State')) {
                CM_FIDO_QWK_State::register_area('echo', $id);
            }
        }
        wp_safe_redirect(self::area_admin_url($id));
        exit;
    }

    /** Return configured peers keyed by their normalized FTN address. */
    private static function configured_uplink_nodes(bool $enabled_only = true): array
    {
        $configured = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
        $nodes = [];
        if (!is_array($configured)) {
            return $nodes;
        }
        foreach ($configured as $node) {
            if (!is_array($node)) {
                continue;
            }
            $address = self::normalize_peer_address((string) ($node['address'] ?? ''));
            if ($address === null || ($enabled_only && empty($node['enabled']))) {
                continue;
            }
            $node['address'] = $address;
            $nodes[$address] = $node;
        }
        return $nodes;
    }

    private static function normalize_peer_address(string $address): ?string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $matches)) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $index) {
            if (isset($matches[$index]) && $matches[$index] !== '' && (int) $matches[$index] > 65535) {
                return null;
            }
        }
        return (int) $matches[1] . ':' . (int) $matches[2] . '/' . (int) $matches[3]
            . (isset($matches[4]) && $matches[4] !== '' ? '.' . (int) $matches[4] : '')
            . '@' . strtolower(isset($matches[5]) && $matches[5] !== '' ? $matches[5] : 'fidonet');
    }

    public static function save_bulk_area_settings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage echomail areas.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_echo_save_bulk');
        global $wpdb;
        $assignments = $differences = $values = [];
        foreach (self::BULK_AREA_FIELDS as $field) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only literal 0 and 1 are accepted below.
            $value = wp_unslash($_POST[$field] ?? '');
            if (!in_array($value, ['0', '1'], true)) {
                continue;
            }
            $assignments[] = '%i=%d';
            $differences[] = '%i<>%d';
            array_push($values, $field, (int) $value);
        }
        if ($values !== []) {
            $assignments = implode(', ', $assignments);
            $differences = implode(' OR ', $differences);
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only fixed, allowlisted identifier and numeric placeholders are composed.
            $result = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Each allowlisted field contributes an identifier and value to both SET and WHERE.
                "UPDATE %i SET {$assignments}, updated_at=%s WHERE {$differences}",
                array_merge([self::areas_table()], $values, [current_time('mysql', true)], $values)
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ($result === false) {
                wp_die(esc_html__('Bulk area settings could not be saved.', 'anything-goes-bbs'), '', ['response' => 500]);
            }
        }
        wp_safe_redirect(add_query_arg('echo_bulk', 'saved', self::area_admin_url(0)));
        exit;
    }

    public static function area_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage echomail areas.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_area_' . $id);
        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        if ($id > 0 && in_array($operation, ['enable', 'disable'], true)) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(self::areas_table(), ['enabled' => $operation === 'enable' ? 1 : 0, 'updated_at' => current_time('mysql', true)], ['id' => $id]);
            if ($operation === 'enable') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update(self::deliveries_table(), ['next_attempt_at' => current_time('mysql', true)], ['area_id' => $id, 'status' => 'queued'], ['%s'], ['%d', '%s']);
                self::schedule_outbound_queue();
            }
        }
        wp_safe_redirect(self::area_admin_url($id));
        exit;
    }

    public static function message_action(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $id = absint($_POST['message_id'] ?? 0);
        $area_id = absint($_POST['area_id'] ?? 0);
        check_admin_referer('cm_fido_echo_message_' . $id);
        $area = self::get_area_by_id($area_id);
        if (!$area || (!empty($area->sysop_only) && !self::has_sysop_access(get_current_user_id())) || !self::can_moderate($area)) {
            wp_die(esc_html__('You cannot moderate this area.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $message = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND area_id=%d LIMIT 1', self::messages_table(), $id, $area_id));
        if (!$message) {
            wp_die(esc_html__('The echomail message no longer exists.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        if ($operation === 'approve' && $message->status === 'pending_moderation' && $message->source_type === 'local') {
            // Pending local messages were assigned their area number when saved;
            // approval publishes that same number rather than renumbering it.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $updated = $wpdb->update(self::messages_table(), ['status' => 'published'], ['id' => $id]);
            if ($updated !== false) {
                self::queue_local_delivery($id);
            }
        } elseif ($operation === 'reject' && $message->status === 'pending_moderation' && $message->source_type === 'local') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(self::messages_table(), ['status' => 'hidden'], ['id' => $id]);
        }
        wp_safe_redirect(self::area_url((string) $area->area_tag));
        exit;
    }

    public static function quarantine_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to review quarantined echomail.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $id = absint($_POST['quarantine_id'] ?? 0);
        check_admin_referer('cm_fido_echo_quarantine_' . $id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $item = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d LIMIT 1', self::quarantine_table(), $id));
        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        $zone = (int) ($item->network_zone ?? 0);
        $unknown_area_tag = $item && $item->reason === 'unknown_area' && $zone === 0 ? self::normalize_area_tag((string) $item->area_tag) : null;
        if ($item && $operation === 'retry' && $item->reason === 'unknown_area') {
            $payload = json_decode((string) $item->message_data, true);
            $tag = self::normalize_area_tag((string) ($payload['area_tag'] ?? ''));
            $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
            $source = (string) $item->packet_source;
            $area = $tag !== null && self::matches_inbound_network($zone, $source, (string) $item->packet_destination, $zones)
                ? self::find_inbound_area($tag, $zone, $source) : null;
            $header = base64_decode((string) ($payload['raw_header'] ?? ''), true);
            $body = base64_decode((string) ($payload['raw_body'] ?? ''), true);
            if ($area && is_string($header) && is_string($body)) {
                try {
                    $packed = CM_FIDO_Packed_Message::read($header . $body . "\0", 0, self::MAX_MESSAGE_BYTES);
                } catch (RuntimeException $error) {
                    $packed = null;
                }
                // Old quarantine rows contain padded headers. New rows retain the original wire bytes.
                // Keep the entry if the stored header and body boundaries cannot be recovered.
                $record = $packed !== null && $packed['raw_header'] === $header && $packed['body'] === $body
                    ? self::parse_message($packed['header'], $packed['body'])
                    : null;
                if ($record !== null && $record['is_echo'] && $record['reason'] === '') {
                    $saved = self::store_message($record, $area, ['status' => 'published', 'source_type' => 'inbound', 'packet_sha256' => (string) $item->packet_sha256, 'packet_source' => (string) $item->packet_source, 'packet_destination' => (string) $item->packet_destination]);
                    if ($saved === 'stored' || $saved === 'duplicate') {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                        $wpdb->delete(self::quarantine_table(), ['id' => $id]);
                    }
                }
            }
        } elseif ($item && $operation === 'delete') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->delete(self::quarantine_table(), ['id' => $id]);
        }
        if ($unknown_area_tag !== null) {
            self::refresh_unknown_area_notice($unknown_area_tag);
        }
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail'));
        exit;
    }

    public static function quarantine_area_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to delete echomail quarantine records.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $tag = self::normalize_area_tag(sanitize_text_field((string) wp_unslash($_POST['area_tag'] ?? '')));
        if ($tag === null) {
            wp_die(esc_html__('The echomail area tag is invalid.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        check_admin_referer('cm_fido_echo_quarantine_area_' . strtoupper($tag));
        $deleted = self::delete_unknown_area_quarantines($tag);
        if ($deleted < 0) {
            wp_die(esc_html__('Unknown-area quarantine records could not be deleted.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        self::refresh_unknown_area_notice($tag);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail'));
        exit;
    }

    /** Delete only unknown-area quarantine rows for one normalized area tag. */
    private static function delete_unknown_area_quarantines(string $area_tag): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $deleted = $wpdb->delete(self::quarantine_table(), ['area_tag' => $area_tag, 'reason' => 'unknown_area', 'network_zone' => 0], ['%s', '%s', '%d']);
        return $deleted === false ? -1 : (int) $deleted;
    }
}

