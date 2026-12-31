<?php
/**
 * Administrator settings for Anything Goes BBS.
 *
 * @package CM_FIDO
 */

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-ftn-networks.php';

/**
 * Registers and renders the system identity settings.
 */
final class CM_FIDO_Settings
{
    const OPTION_NAME = 'cm_fido_settings';
    const NODES_OPTION_NAME = 'cm_fido_nodes';
    const ROUTES_OPTION_NAME = 'cm_fido_routes';
    const MAPPINGS_OPTION_NAME = 'cm_fido_user_mappings';
    const OPTION_GROUP = 'cm_fido_settings_group';
    const DEFAULT_BINKP_SESSION_FILES = 10;
    const MAX_BINKP_SESSION_FILES = 100;
    const PAGE_SLUG = 'cm-fido-settings';
    private static string $admin_page_hook = '';
    private const POLL_CRON_HOOK = 'cm_fido_scheduled_binkp_poll';

    /**
     * Attach WordPress hooks.
     *
     * @return void
     */
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
        add_action('admin_init', [self::class, 'redirect_legacy_admin_page']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_post_cm_fido_save_nodes', [self::class, 'save_nodes']);
        add_action('admin_post_cm_fido_save_routes', [self::class, 'save_routes']);
        add_action('admin_post_cm_fido_save_user_mappings', [self::class, 'save_user_mappings']);
        add_action('admin_post_cm_fido_poll_node', [self::class, 'poll_nodelist_node']);
        add_filter('cron_schedules', [self::class, 'poll_cron_schedule']);
        add_action('init', [self::class, 'ensure_poll_cron']);
        add_action(self::POLL_CRON_HOOK, [self::class, 'scheduled_polls']);
    }

    /**
     * Default option values. The primary AKA intentionally starts blank so a
     * test address cannot accidentally be used as the production identity.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'bbs_name' => '',
            'bbs_home_page' => 0,
            'bbs_url_slug' => CM_FIDO_BBS_URL::DEFAULT_SLUG,
            'sysop_name' => '',
            'primary_aka' => '',
            'additional_akas' => '',
            'isolated_ftn_akas' => '',
            'location_city' => '',
            'location_state' => '',
            'location_country' => '',
            'binkp_hostname' => '',
            'binkp_port' => 24554,
            'binkp_session_files' => self::DEFAULT_BINKP_SESSION_FILES,
            'receive_directory' => '/var/lib/cm-fido/inbound',
            'binkp_debug_until' => 0,
            'accept_unauthenticated_netmail' => 0,
            'enable_packet_mail' => 0,
            'js8_psk_reporter' => 0,
            'js8_psk_interval' => 6,
            'ip_gateway_enabled' => 0,
            'ip_gateway_address' => '',
            'ip_gateway_neighbors' => '',
            'ftn_retention_messages' => 0,
            'ftn_retention_days' => 0,
            'housekeeping_enabled' => 0,
            'log_retention_days' => 0,
            'spool_retention_days' => 0,
            'binkp_phn' => '',
            'ndl_capabilities' => '115200,TCP,BINKP',
        ];
    }

    /**
     * Add an administrator-only page below Settings.
     *
     * @return void
     */
    public static function add_menu(): void
    {
        self::$admin_page_hook = add_menu_page(
            __('Anything Goes BBS', 'anything-goes-bbs'),
            __('Anything Goes BBS', 'anything-goes-bbs'),
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render_page'],
            'dashicons-networking'
        );
        add_submenu_page(
            self::PAGE_SLUG,
            __('Anything Goes BBS', 'anything-goes-bbs'),
            __('General Settings', 'anything-goes-bbs'),
            'manage_options',
            self::PAGE_SLUG
        );
        add_submenu_page(
            self::PAGE_SLUG,
            __('Worker Status', 'anything-goes-bbs'),
            __('Worker Status', 'anything-goes-bbs'),
            'manage_options',
            'cm-fido-worker-status',
            static function (): void {
                require_once __DIR__ . '/class-cm-fido-worker-status.php';
                CM_FIDO_Worker_Status::render();
            }
        );
    }

    public static function admin_page_hook(): string
    {
        return self::$admin_page_hook;
    }

    /** Route bookmarks for the former Settings submenu to the same plugin screen. */
    public static function redirect_legacy_admin_page(): void
    {
        global $pagenow;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This parameter selects a read-only view or administrative redirect.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? wp_unslash($_GET['page']) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the server request method with an exact HTTP verb.
        if ($pagenow !== 'options-general.php' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || !current_user_can('manage_options') || !in_array($page, [
                self::PAGE_SLUG,
                'cm-fido-echomail',
                CM_FIDO_Packet_Mail_Settings::PAGE_SLUG,
                'cm-fido-packet-users',
                CM_FIDO_Packet_Mail_Settings::FORWARDING_PAGE_SLUG,
                'cm-fido-packet-quarantine',
            ], true)) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
        $args = map_deep(wp_unslash($_GET), 'sanitize_text_field');
        wp_safe_redirect(add_query_arg(urlencode_deep($args), admin_url('admin.php')));
        exit;
    }

    /**
     * Register settings and fields through the WordPress Settings API.
     *
     * @return void
     */
    public static function register_settings(): void
    {
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_NAME,
            [
                'type' => 'array',
                'default' => self::defaults(),
                'sanitize_callback' => [self::class, 'sanitize'],
                'show_in_rest' => false,
            ]
        );

        add_settings_section(
            'cm_fido_identity',
            __('System identity', 'anything-goes-bbs'),
            [self::class, 'identity_intro'],
            self::PAGE_SLUG
        );
        self::add_field('bbs_name', __('BBS name', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 80);
        self::add_field('bbs_url_slug', __('BBS URL Slug', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 64);
        self::add_field('bbs_home_page', __('BBS Home Page', 'anything-goes-bbs'), 'page', 'cm_fido_identity');
        self::add_field('sysop_name', __('Sysop name', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 80);
        self::add_field('primary_aka', __('Primary FTN address (AKA)', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 64);
        self::add_field('additional_akas', __('Additional local AKAs', 'anything-goes-bbs'), 'textarea', 'cm_fido_identity');
        self::add_field('isolated_ftn_akas', __('Local AKAs for isolated FTN zones', 'anything-goes-bbs'), 'textarea', 'cm_fido_identity');
        self::add_field('location_city', __('City', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 80);
        self::add_field('location_state', __('State / province', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 80);
        self::add_field('location_country', __('Country', 'anything-goes-bbs'), 'text', 'cm_fido_identity', 80);

        add_settings_section(
            'cm_fido_binkp',
            __('BinkP advertisement', 'anything-goes-bbs'),
            [self::class, 'binkp_intro'],
            self::PAGE_SLUG
        );
        self::add_field('binkp_hostname', __('Inbound BinkP hostname', 'anything-goes-bbs'), 'text', 'cm_fido_binkp', 253);
        self::add_field('binkp_port', __('Inbound BinkP port', 'anything-goes-bbs'), 'number', 'cm_fido_binkp');
        self::add_field('binkp_session_files', __('BinkP files per session', 'anything-goes-bbs'), 'binkp-session-files', 'cm_fido_binkp');
        self::add_field('receive_directory', __('Inbound packet directory', 'anything-goes-bbs'), 'path', 'cm_fido_binkp', 500);
        self::add_field('binkp_debug_until', __('Outbound packet debug', 'anything-goes-bbs'), 'checkbox', 'cm_fido_binkp');
        self::add_field('accept_unauthenticated_netmail', __('Accept unauthenticated netmail', 'anything-goes-bbs'), 'checkbox', 'cm_fido_binkp');
        self::add_field('binkp_phn', __('PHN contact value (optional)', 'anything-goes-bbs'), 'text', 'cm_fido_binkp', 120);
        self::add_field('ndl_capabilities', __('NDL capability string', 'anything-goes-bbs'), 'text', 'cm_fido_binkp', 120);

        add_settings_section('cm_fido_ip_gateway', __('BPQ IPv4 gateway', 'anything-goes-bbs'), '__return_empty_string', self::PAGE_SLUG);
        self::add_field('ip_gateway_enabled', __('Enable IPv4 gateway', 'anything-goes-bbs'), 'checkbox', 'cm_fido_ip_gateway');
        self::add_field('ip_gateway_address', __('Local IPv4 address', 'anything-goes-bbs'), 'text', 'cm_fido_ip_gateway', 15);
        self::add_field('ip_gateway_neighbors', __('Static IPv4 neighbors', 'anything-goes-bbs'), 'textarea', 'cm_fido_ip_gateway');

        add_settings_section('cm_fido_ftn_retention', __('FidoNet message retention', 'anything-goes-bbs'), '__return_empty_string', self::PAGE_SLUG);
        self::add_field('ftn_retention_messages', __('Max messages to keep per mailbox or echomail area', 'anything-goes-bbs'), 'retention', 'cm_fido_ftn_retention');
        self::add_field('ftn_retention_days', __('Max message age in days', 'anything-goes-bbs'), 'retention', 'cm_fido_ftn_retention');

        add_settings_section('cm_fido_shared_retention', __('Shared log and spool retention', 'anything-goes-bbs'), '__return_empty_string', self::PAGE_SLUG);
        self::add_field('housekeeping_enabled', __('Enable scheduled and manual housekeeping', 'anything-goes-bbs'), 'checkbox', 'cm_fido_shared_retention');
        self::add_field('log_retention_days', __('Packet and BinkP file log retention (days)', 'anything-goes-bbs'), 'retention', 'cm_fido_shared_retention');
        self::add_field('spool_retention_days', __('Packet and BinkP safe spool retention (days)', 'anything-goes-bbs'), 'retention', 'cm_fido_shared_retention');

        add_settings_section(
            'cm_fido_packet_mail',
            __('Amateur radio packet mail', 'anything-goes-bbs'),
            [self::class, 'packet_mail_intro'],
            self::PAGE_SLUG
        );
        self::add_field('enable_packet_mail', __('Enable Amateur Radio Packet Mail', 'anything-goes-bbs'), 'checkbox', 'cm_fido_packet_mail');
        self::add_field('js8_psk_reporter', __('PSK Reporter for JS8', 'anything-goes-bbs'), 'checkbox', 'cm_fido_packet_mail');
        self::add_field('js8_psk_interval', __('PSK Reporter refresh interval (minutes)', 'anything-goes-bbs'), 'psk-interval', 'cm_fido_packet_mail');
    }

    /**
     * Add one Settings API field.
     *
     * @param string $key       Option key.
     * @param string $label     Human-readable label.
     * @param string $type      Field type.
     * @param string $section   Settings section ID.
     * @param int    $max_length Optional maximum length.
     * @return void
     */
    private static function add_field(string $key, string $label, string $type, string $section, int $max_length = 0): void
    {
        add_settings_field(
            'cm_fido_' . $key,
            $label,
            [self::class, 'render_field'],
            self::PAGE_SLUG,
            $section,
            [
                'label_for' => 'cm_fido_' . $key,
                'key' => $key,
                'type' => $type,
                'max_length' => $max_length,
            ]
        );
    }

    /**
     * Sanitize and validate submitted settings.
     *
     * @param mixed $input Submitted option value.
     * @return array<string, mixed>
     */
    public static function sanitize($input): array
    {
        $old = get_option(self::OPTION_NAME, self::defaults());
        if (!is_array($old)) {
            $old = self::defaults();
        }
        $clean = array_merge(self::defaults(), $old);
        if (!is_array($input)) {
            add_settings_error(self::OPTION_NAME, 'invalid_settings', __('Settings were not saved because the submitted data was invalid.', 'anything-goes-bbs'));
            return $clean;
        }

        $card = $input['_card'] ?? '';
        if (!in_array($card, ['', 'identity', 'binkp', 'packet-mail', 'ip-gateway', 'ftn-retention', 'shared-retention'], true)) {
            add_settings_error(self::OPTION_NAME, 'invalid_section', __('The settings section was not recognized.', 'anything-goes-bbs'));
            return $clean;
        }
        if ($card === '' || $card === 'identity') {
            $clean = self::sanitize_identity($input, $clean);
        }
        if ($card === '' || $card === 'binkp') {
            $clean = self::sanitize_binkp($input, $clean);
        }
        if ($card === '' || $card === 'packet-mail') {
            $enable = $input['enable_packet_mail'] ?? null;
            $clean['enable_packet_mail'] = is_scalar($enable) && (string) $enable === '1' ? 1 : 0;
            if ($card === 'packet-mail' || isset($input['js8_psk_interval'])) {
                $clean['js8_psk_reporter'] = (int) in_array($input['js8_psk_reporter'] ?? null, [1, '1'], true);
                $clean['js8_psk_interval'] = CM_FIDO_JS8_PSK_Reporter::interval($input['js8_psk_interval'] ?? null);
            }
        }
        if ($card === 'ip-gateway') {
            $enabled = in_array($input['ip_gateway_enabled'] ?? null, ['1', 1], true);
            $address = is_string($input['ip_gateway_address'] ?? null) ? trim($input['ip_gateway_address']) : '';
            $neighbors = is_string($input['ip_gateway_neighbors'] ?? null) ? trim($input['ip_gateway_neighbors']) : '';
            require_once __DIR__ . '/class-cm-fido-ip-gateway-settings.php';
            $validated = CM_FIDO_IP_Gateway_Settings::validate($address, $neighbors);
            if (!$enabled) {
                $clean['ip_gateway_enabled'] = 0;
            }
            if ($validated === null || ($enabled && ($address === '' || $neighbors === ''))) {
                add_settings_error(self::OPTION_NAME, 'invalid_ip_gateway', __('Enter a local IPv4 address and one unique IPv4 address and Port 1 MAP callsign per line. Previous addresses were kept.', 'anything-goes-bbs'));
            } else {
                $clean['ip_gateway_enabled'] = (int) $enabled;
                $clean['ip_gateway_address'] = $address;
                $clean['ip_gateway_neighbors'] = $neighbors;
            }
        }
        if ($card === 'shared-retention' || ($card === '' && array_key_exists('housekeeping_enabled', $input))) {
            $clean['housekeeping_enabled'] = ($input['housekeeping_enabled'] ?? '') === '1' || ($input['housekeeping_enabled'] ?? 0) === 1 ? 1 : 0;
        }
        foreach (['ftn-retention' => ['ftn_retention_messages', 'ftn_retention_days'], 'shared-retention' => ['log_retention_days', 'spool_retention_days']] as $section => $keys) {
            if ($card !== '' && $card !== $section) {
                continue;
            }
            foreach ($keys as $key) {
                if (array_key_exists($key, $input)) {
                    $clean[$key] = CM_FIDO_Housekeeping::sanitize_limit($input[$key], (int) $clean[$key], $key, self::OPTION_NAME);
                }
            }
        }
        return $clean;
    }

    private static function sanitize_identity(array $input, array $clean): array
    {
        $previous_identity = array_intersect_key($clean, array_flip(['primary_aka', 'additional_akas', 'isolated_ftn_akas']));
        foreach (['bbs_name', 'sysop_name', 'location_city', 'location_state', 'location_country'] as $key) {
            $clean[$key] = sanitize_text_field((string) ($input[$key] ?? ''));
        }

        if (array_key_exists('bbs_url_slug', $input)) {
            $slug = CM_FIDO_BBS_URL::validateSlug($input['bbs_url_slug']);
            if ($slug === null) {
                add_settings_error(self::OPTION_NAME, 'invalid_bbs_url_slug', __('Choose an unused BBS URL slug using only letters, digits and hyphens. The previous slug was kept.', 'anything-goes-bbs'));
            } else {
                $clean['bbs_url_slug'] = $slug;
            }
        }

        $home_page_id = isset($input['bbs_home_page']) && is_scalar($input['bbs_home_page'])
            ? absint($input['bbs_home_page'])
            : 0;
        if ($home_page_id === 0) {
            $clean['bbs_home_page'] = 0;
        } elseif (get_post_type($home_page_id) === 'page' && get_post_status($home_page_id) === 'publish') {
            $clean['bbs_home_page'] = $home_page_id;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_bbs_home_page', __('BBS Home Page must be a published WordPress page; the previous selection was kept.', 'anything-goes-bbs'));
        }

        $primary = self::normalize_aka((string) ($input['primary_aka'] ?? ''));
        if ($primary === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_primary_aka', __('Primary FTN address must use Zone:Net/Node, optionally followed by .Point and @domain. Invalid value was not saved.', 'anything-goes-bbs'));
        } else {
            $clean['primary_aka'] = $primary;
        }

        $additional = [];
        $raw_additional = (string) ($input['additional_akas'] ?? '');
        foreach (preg_split('/\r\n|\n|\r/', $raw_additional) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $aka = self::normalize_aka($line);
            if ($aka === null) {
                add_settings_error(self::OPTION_NAME, 'invalid_additional_aka', sprintf(
                    /* translators: %s is a malformed FTN address. */
                    __('Additional AKA “%s” was skipped because it is not a valid FTN address.', 'anything-goes-bbs'),
                    esc_html($line)
                ));
                continue;
            }
            if ($aka !== $clean['primary_aka'] && !in_array($aka, $additional, true)) {
                $additional[] = $aka;
            }
        }
        $clean['additional_akas'] = implode("\n", $additional);
        $clean['isolated_ftn_akas'] = is_string($input['isolated_ftn_akas'] ?? null)
            ? $input['isolated_ftn_akas'] : $clean['isolated_ftn_akas'];
        $isolated_akas = CM_FIDO_FTN_Networks::validate($clean);
        if ($isolated_akas === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_isolated_ftn_akas',
                __('Select one additional local AKA per isolated zone, with a zone different from the primary AKA. The previous FTN addresses were kept.', 'anything-goes-bbs'));
            return array_replace($clean, $previous_identity);
        }
        $clean['isolated_ftn_akas'] = $isolated_akas;
        foreach (explode("\n", $isolated_akas) as $aka) {
            if ($aka === '' || in_array($aka, $additional, true)) {
                continue;
            }
            foreach ($additional as $index => $extra) {
                if (CM_FIDO_FTN_Networks::numeric($extra) === CM_FIDO_FTN_Networks::numeric($aka)) {
                    $additional[$index] = $aka;
                    break;
                }
            }
        }
        $clean['additional_akas'] = implode("\n", $additional);
        return $clean;
    }

    /** @return int|false A valid file limit, or false for invalid input. */
    public static function validate_binkp_session_files($value)
    {
        return filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_BINKP_SESSION_FILES],
        ]);
    }

    private static function sanitize_binkp(array $input, array $clean): array
    {
        $until = (int) ($clean['binkp_debug_until'] ?? 0);
        $clean['binkp_debug_until'] = in_array($input['binkp_debug_until'] ?? null, [1, '1'], true)
            ? ($until > time() ? $until : time() + HOUR_IN_SECONDS) : 0;
        $accept_unauthenticated_netmail = $input['accept_unauthenticated_netmail'] ?? null;
        $clean['accept_unauthenticated_netmail'] = is_scalar($accept_unauthenticated_netmail)
            && (string) $accept_unauthenticated_netmail === '1' ? 1 : 0;

        $hostname = strtolower(trim((string) ($input['binkp_hostname'] ?? '')));
        if ($hostname === '' || self::is_valid_hostname($hostname)) {
            $clean['binkp_hostname'] = $hostname;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_binkp_hostname', __('Inbound hostname must be a DNS name or IP address; the previous value was kept.', 'anything-goes-bbs'));
        }

        $port = filter_var($input['binkp_port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port !== false) {
            $clean['binkp_port'] = (int) $port;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_binkp_port', __('BinkP port must be between 1 and 65535; the previous value was kept.', 'anything-goes-bbs'));
        }

        $session_files = self::validate_binkp_session_files($input['binkp_session_files'] ?? $clean['binkp_session_files']);
        if ($session_files !== false) {
            $clean['binkp_session_files'] = $session_files;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_binkp_session_files', __('BinkP files per session must be a whole number from 1 to 100. The previous value was kept.', 'anything-goes-bbs'));
        }

        $raw_receive_directory = $input['receive_directory'] ?? $clean['receive_directory'];
        $receive_directory = is_scalar($raw_receive_directory)
            ? trim(wp_normalize_path((string) $raw_receive_directory))
            : '';
        $web_root = realpath(ABSPATH);
        $web_root = $web_root !== false ? untrailingslashit(wp_normalize_path($web_root)) : untrailingslashit(wp_normalize_path(ABSPATH));
        $is_inside_web_root = $receive_directory === $web_root || strpos($receive_directory, trailingslashit($web_root)) === 0;
        if (
            strlen($receive_directory) <= 500 &&
            isset($receive_directory[0]) && $receive_directory[0] === '/' &&
            !preg_match('#(^|/)\.\.?(/|$)#', $receive_directory) &&
            !$is_inside_web_root
        ) {
            $clean['receive_directory'] = $receive_directory;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_receive_directory', __('Inbound packet directory must be an absolute path outside the WordPress web root and may not contain . or .. path segments; the previous value was kept.', 'anything-goes-bbs'));
        }

        $phn = sanitize_text_field((string) ($input['binkp_phn'] ?? ''));
        if (strlen($phn) <= 120) {
            $clean['binkp_phn'] = $phn;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_binkp_phn', __('The PHN value is too long; the previous value was kept.', 'anything-goes-bbs'));
        }

        $ndl = sanitize_text_field((string) ($input['ndl_capabilities'] ?? ''));
        if (strlen($ndl) <= 120) {
            $clean['ndl_capabilities'] = $ndl;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_ndl', __('The NDL capability string is too long; the previous value was kept.', 'anything-goes-bbs'));
        }

        return $clean;
    }

    /**
     * Validate and normalize an FTN AKA.
     *
     * @param string $value Submitted address.
     * @return string|null
     */
    private static function normalize_aka(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (!preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?(?:@([A-Za-z0-9._-]+))?$/', $value, $matches)) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $index) {
            if (isset($matches[$index]) && $matches[$index] !== '' && (int) $matches[$index] > 65535) {
                return null;
            }
        }
        $address = (int) $matches[1] . ':' . (int) $matches[2] . '/' . (int) $matches[3];
        if (isset($matches[4]) && $matches[4] !== '') {
            $address .= '.' . (int) $matches[4];
        }
        if (isset($matches[5]) && $matches[5] !== '') {
            $address .= '@' . strtolower($matches[5]);
        }
        return $address;
    }

    /**
     * Validate a host name or IP address without accepting a URL or port.
     *
     * @param string $hostname Candidate hostname.
     * @return bool
     */
    private static function is_valid_hostname(string $hostname): bool
    {
        if (filter_var($hostname, FILTER_VALIDATE_IP)) {
            return true;
        }
        if (strlen($hostname) > 253 || strpos($hostname, '.') === false) {
            return false;
        }
        return (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $hostname);
    }

    /**
     * Introductory copy for system identity fields.
     *
     * @return void
     */
    public static function identity_intro(): void
    {
        echo '<p>' . esc_html__('These values identify this BBS in BinkP session greetings, packet origin addresses, and echomail origin lines. Enter only addresses assigned to this system.', 'anything-goes-bbs') . '</p>';
    }

    /**
     * Introductory copy for BinkP advertisement fields.
     *
     * @return void
     */
    public static function binkp_intro(): void
    {
        echo '<p>' . esc_html__('The hostname and port describe an inbound BinkP mailer if one is available. WordPress itself does not open a TCP listener; an external mailer or service will be needed for inbound sessions.', 'anything-goes-bbs') . '</p>';
    }

    /** Introductory copy for the optional packet mail settings page. */
    public static function packet_mail_intro(): void
    {
        echo '<p>' . esc_html__('Enable this option to add a separate administrator-only Packet Mail Settings page. It stores configuration only and does not change BinkP mail handling.', 'anything-goes-bbs') . '</p>';
    }

    /**
     * Render one settings field.
     *
     * @param array<string, mixed> $args Field metadata.
     * @return void
     */
    public static function render_field(array $args): void
    {
        $defaults = self::defaults();
        $settings = get_option(self::OPTION_NAME, $defaults);
        if (!is_array($settings)) {
            $settings = $defaults;
        }
        $key = (string) $args['key'];
        $value = $settings[$key] ?? $defaults[$key] ?? '';
        $name = self::OPTION_NAME . '[' . $key . ']';
        $id = 'cm_fido_' . $key;
        $maxlength = !empty($args['max_length']) ? ' maxlength="' . (int) $args['max_length'] . '"' : '';

        if ($args['type'] === 'textarea') {
            printf(
                '<textarea id="%1$s" name="%2$s" rows="4" class="large-text code" aria-describedby="%1$s-description">%3$s</textarea>',
                esc_attr($id),
                esc_attr($name),
                esc_textarea((string) $value)
            );
            $description = $key === 'ip_gateway_neighbors'
                ? __('One remote IPv4 address and enabled raw AX/IP MAP callsign per line, separated by whitespace. Restart the AX/IP worker to apply changes.', 'anything-goes-bbs')
                : __('One complete FTN address per line. Leave blank if this system has only one AKA.', 'anything-goes-bbs');
            if ($key === 'isolated_ftn_akas') {
                $description = __('Enter one of your additional local AKAs per separate zone. Set the agreed @domain here or on the matching additional AKA. The zone number selects the nodelist. Restart the BinkP listener after changing FTN identities.', 'anything-goes-bbs');
            }
            echo '<p id="' . esc_attr($id) . '-description" class="description">' . esc_html($description) . '</p>';
            return;
        }

        if ($args['type'] === 'retention') {
            $max = substr($key, -9) === '_messages' ? 1000000 : 36500;
            printf('<input id="%s" name="%s" type="number" min="0" max="%d" value="%d" />', esc_attr($id), esc_attr($name), (int) $max, (int) $value);
            echo '<p class="description">' . esc_html(strpos($key, 'ftn_') === 0
                ? __('Use 0 to leave this limit unset. A message is kept if either configured limit protects it.', 'anything-goes-bbs')
                : __('Use 0 to leave the existing file cleanup policy in effect.', 'anything-goes-bbs')) . '</p>';
            return;
        }

        if ($args['type'] === 'binkp-session-files') {
            printf(
                '<input id="%1$s" name="%2$s" type="number" class="small-text" min="1" max="%3$d" value="%4$d" required aria-describedby="%1$s-description" />',
                esc_attr($id),
                esc_attr($name),
                (int) self::MAX_BINKP_SESSION_FILES,
                (int) $value
            );
            printf(
                '<p id="%1$s-description" class="description">%2$s</p>',
                esc_attr($id),
                esc_html__('Limits received files per session and packets per outbound batch. The default is 10. Byte limits still apply. Restart the BinkP listener after saving.', 'anything-goes-bbs')
            );
            return;
        }

        if ($args['type'] === 'number') {
            printf(
                '<input id="%1$s" name="%2$s" type="number" class="small-text" min="1" max="65535" value="%3$s" />',
                esc_attr($id),
                esc_attr($name),
                esc_attr((string) $value)
            );
            echo '<p class="description">' . esc_html__('Default BinkP TCP port is 24554. This setting is descriptive; a separate mailer must listen on this port for inbound calls.', 'anything-goes-bbs') . '</p>';
            return;
        }

        if ($args['type'] === 'path') {
            printf(
                '<input id="%1$s" name="%2$s" type="text" class="regular-text code" value="%3$s" maxlength="%4$d" />',
                esc_attr($id),
                esc_attr($name),
                esc_attr((string) $value),
                (int) $args['max_length']
            );
            echo '<p class="description">' . esc_html__('Absolute server path outside the web root. The BinkP service account must be able to write here. The directory is created on worker startup if needed. Packets are deleted after all eligible netmail and echomail imports complete; packets that fail validation or import remain staged for recovery. Default: /var/lib/cm-fido/inbound.', 'anything-goes-bbs') . '</p>';
            return;
        }

        if ($args['type'] === 'psk-interval') {
            echo '<input id="' . esc_attr($id) . '" name="' . esc_attr($name)
                . '" type="number" min="6" max="1440" step="1" value="'
                . esc_attr((string) CM_FIDO_JS8_PSK_Reporter::interval($value)) . '" />';
            echo '<p class="description">' . esc_html__('Minimum 6 minutes. Applies to the shared cache for this BBS.', 'anything-goes-bbs') . '</p>';
            return;
        }

        if ($args['type'] === 'checkbox') {
            if ($key === 'binkp_debug_until') {
                $active = (int) $value > time();
                echo '<label><input type="checkbox" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="1"'
                    . checked($active, true, false) . '> ' . esc_html__('Save outbound FTN packets and BinkP acknowledgments for one hour', 'anything-goes-bbs') . '</label>';
                if ($active) echo ' (' . esc_html(gmdate('Y-m-d H:i:s', (int) $value)) . ' UTC)';
                echo '<p class="description">' . esc_html__('All links except those set to Never. Files contain private mail and passwords. Keep them private and remove them after diagnosis. Stopping capture leaves existing files in place. Folder beside the inbound directory:', 'anything-goes-bbs')
                    . ' <code>' . esc_html(dirname((string) ($settings['receive_directory'] ?? $defaults['receive_directory'])) . '/outbound-debug') . '</code></p>';
                return;
            }
            if ($key === 'js8_psk_reporter') {
                echo '<input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" type="checkbox" value="1"'
                    . checked(!empty($value), true, false) . '> '
                    . esc_html__('Retrieve public JS8 reception spots for this station. Off by default.', 'anything-goes-bbs');
                return;
            }
            if ($key === 'housekeeping_enabled') {
                echo '<input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked(!empty($value), true, false) . '> ' . esc_html__('Enable database retention after reviewing the preview in Packet Report. File retention uses its own day limits.', 'anything-goes-bbs');
                return;
            }
            if ($key === 'ip_gateway_enabled') {
                echo '<label><input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" type="checkbox" value="1"' . checked(!empty($value), true, false) . ' /> ' . esc_html__('Enable static IPv4-over-AX.25 on Port 1. Requires the Linux cmfidoip TUN interface.', 'anything-goes-bbs') . '</label>';
                return;
            }
            $description = $key === 'enable_packet_mail'
                ? __('Show the separate Packet Mail Settings page. This setting is off by default.', 'anything-goes-bbs')
                : __('Accept private netmail without a BinkP and/or packet password when the sender omits a credential. Messages are marked unverified and may be delivered to any resolved WordPress recipient. A supplied incorrect password is still rejected; echomail is never imported from an unverified packet.', 'anything-goes-bbs');
            echo '<label><input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" type="checkbox" value="1"' . checked(!empty($value), true, false) . ' /> ' . esc_html($description) . '</label>';
            return;
        }

        if ($args['type'] === 'page') {
            $pages = get_pages([
                'post_status' => 'publish',
                'sort_column' => 'post_title',
                'sort_order' => 'ASC',
            ]);
            echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
            echo '<option value="0"' . selected((int) $value, 0, false) . '>' . esc_html__('Use the built-in Anything Goes BBS landing page', 'anything-goes-bbs') . '</option>';
            foreach ($pages as $page) {
                echo '<option value="' . (int) $page->ID . '"' . selected((int) $value, (int) $page->ID, false) . '>' . esc_html($page->post_title) . '</option>';
            }
            echo '</select>';
            echo '<p class="description">' . esc_html__('Optional. The selected published page’s content replaces the built-in landing page at the BBS URL.', 'anything-goes-bbs') . '</p>';
            return;
        }

        printf(
            '<input id="%1$s" name="%2$s" type="text" class="regular-text" value="%3$s"%4$s />',
            esc_attr($id),
            esc_attr($name),
            esc_attr((string) $value),
            (int) $maxlength
        );

        if ($key === 'bbs_url_slug') {
            echo '<p class="description">' . esc_html__('One URL segment for all public BBS pages. Leave blank to restore the default.', 'anything-goes-bbs') . ' <code>'
                . esc_html(CM_FIDO_BBS_URL::DEFAULT_SLUG) . '</code></p>';
        } elseif ($key === 'primary_aka') {
            echo '<p class="description">' . esc_html__('Use Zone:Net/Node, for example 1:999/999. A point and FTN domain are optional. This field is blank until you set your actual address.', 'anything-goes-bbs') . '</p>';
        } elseif ($key === 'binkp_hostname') {
            echo '<p class="description">' . esc_html__('Optional public DNS name or IP address; do not include a scheme or port.', 'anything-goes-bbs') . '</p>';
        } elseif ($key === 'binkp_phn') {
            echo '<p class="description">' . esc_html__('Optional BinkP PHN greeting value, such as a public contact number. Leave blank if you do not publish one.', 'anything-goes-bbs') . '</p>';
        } elseif ($key === 'ndl_capabilities') {
            echo '<p class="description">' . esc_html__('Sent as the BinkP NDL session value. The default is a common TCP BinkP description; only advertise capabilities your mailer supports.', 'anything-goes-bbs') . '</p>';
        }
    }

    /**
     * Save remote-node credentials from the separate administrator form.
     * Password inputs are never pre-populated; blank inputs preserve a saved
     * value unless the corresponding clear checkbox is selected.
     *
     * @return void
     */
    public static function save_nodes(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Anything Goes BBS node credentials.', 'anything-goes-bbs'));
        }
        check_admin_referer('cm_fido_save_nodes');

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
        $submitted = isset($_POST['nodes']) && is_array($_POST['nodes']) ? wp_unslash($_POST['nodes']) : [];
        $messages = [];
        // Additional controls increase the risk of truncation at PHP max_input_vars.
        if (isset($_POST['nodes_begin']) && !isset($_POST['nodes_end'])) {
            $messages[] = __('Incomplete node form. Check PHP max_input_vars. No changes were saved.', 'anything-goes-bbs');
        }
        if (count($submitted) > 250) {
            $messages[] = __('A maximum of 250 remote nodes can be saved at once.', 'anything-goes-bbs');
        }

        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(self::OPTION_NAME, []));
        $current = get_option(self::NODES_OPTION_NAME, []);
        $current_by_address = [];
        if (is_array($current)) {
            foreach ($current as $record) {
                if (!is_array($record) || empty($record['address'])) {
                    continue;
                }
                $address = CM_FIDO_FTN_Networks::canonical_aka((string) $record['address'], '');
                if ($address !== null) {
                    $current_by_address[$address] = $record;
                }
            }
        }

        $clean = [];
        $seen = [];
        foreach ($submitted as $row) {
            if (!is_array($row) || !empty($row['remove'])) {
                continue;
            }
            $raw_address = trim(sanitize_text_field((string) ($row['address'] ?? '')));
            if ($raw_address === '') {
                continue;
            }
            $entered_address = CM_FIDO_FTN_Networks::canonical_aka($raw_address, '');
            if ($entered_address === null) {
                $messages[] = __('A node address is invalid. Use Zone:Net/Node, optionally followed by .Point and @domain.', 'anything-goes-bbs');
                continue;
            }
            $address = CM_FIDO_FTN_Networks::link_aka($entered_address, $zones);
            if (isset($seen[$address])) {
                $messages[] = __('Each remote node address can appear only once.', 'anything-goes-bbs');
                continue;
            }
            $seen[$address] = true;
            $previous = $current_by_address[$entered_address] ?? $current_by_address[$address] ?? [];
            if ($previous === []) {
                // A previously stored bare address belongs only to its resolved domain.
                $numeric = CM_FIDO_FTN_Networks::numeric($address);
                if (CM_FIDO_FTN_Networks::link_aka($numeric, $zones) === $address) {
                    $previous = $current_by_address[$numeric] ?? [];
                }
            }

            $session_input = trim((string) ($row['binkp_password'] ?? ''));
            $clear_session = !empty($row['clear_binkp_password']);
            if ($clear_session && $session_input !== '') {
                $messages[] = __('For a BinkP password, enter a new value or select Clear, not both.', 'anything-goes-bbs');
                continue;
            }
            if ($clear_session) {
                $session_password = '';
            } elseif ($session_input === '') {
                $session_password = (string) ($previous['binkp_password'] ?? '');
            } elseif (strlen($session_input) > 255 || preg_match('/[^\x20-\x7E]/', $session_input)) {
                $messages[] = __('BinkP session passwords must be at most 255 printable ASCII characters.', 'anything-goes-bbs');
                continue;
            } else {
                $session_password = $session_input;
            }

            $packet_input = strtoupper(trim((string) ($row['packet_password'] ?? '')));
            $clear_packet = !empty($row['clear_packet_password']);
            if ($clear_packet && $packet_input !== '') {
                $messages[] = __('For a packet password, enter a new value or select Clear, not both.', 'anything-goes-bbs');
                continue;
            }
            if ($clear_packet) {
                $packet_password = '';
            } elseif ($packet_input === '') {
                $packet_password = (string) ($previous['packet_password'] ?? '');
            } elseif (strlen($packet_input) > 8 || !preg_match('/^[A-Z0-9]{1,8}$/', $packet_input)) {
                $messages[] = __('FTN packet passwords must be 1–8 letters or digits; they are saved in uppercase.', 'anything-goes-bbs');
                continue;
            } else {
                $packet_password = $packet_input;
            }

            $areafix_name = trim(sanitize_text_field((string) ($row['areafix_name'] ?? '')));
            if ($areafix_name === '') {
                $areafix_name = (string) ($previous['areafix_name'] ?? 'AreaFix');
            }
            if (strlen($areafix_name) > 36 || preg_match('/[\x00-\x1F\x7F]/', $areafix_name)) {
                $messages[] = __('AreaFix recipient names must be at most 36 bytes and cannot contain control characters.', 'anything-goes-bbs');
                continue;
            }
            $areafix_input = trim((string) ($row['areafix_password'] ?? ''));
            $clear_areafix = !empty($row['clear_areafix_password']);
            if ($clear_areafix && $areafix_input !== '') {
                $messages[] = __('For an AreaFix password, enter a new value or select Clear, not both.', 'anything-goes-bbs');
                continue;
            }
            if ($clear_areafix) {
                $areafix_password = '';
            } elseif ($areafix_input === '') {
                $areafix_password = (string) ($previous['areafix_password'] ?? '');
            } elseif (strlen($areafix_input) > 72 || preg_match('/[^\x20-\x7E]/', $areafix_input)) {
                $messages[] = __('AreaFix passwords must be at most 72 printable ASCII characters.', 'anything-goes-bbs');
                continue;
            } else {
                $areafix_password = $areafix_input;
            }

            $endpoint_host = strtolower(trim((string) ($row['endpoint_host'] ?? '')));
            if ($endpoint_host !== '' && !self::is_valid_hostname($endpoint_host)) {
                $messages[] = __('A remote BinkP endpoint must be a DNS name or IP address without a scheme or port.', 'anything-goes-bbs');
                continue;
            }
            $endpoint_port = filter_var($row['endpoint_port'] ?? 24554, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 65535],
            ]);
            if ($endpoint_port === false) {
                $messages[] = __('A remote BinkP port must be between 1 and 65535.', 'anything-goes-bbs');
                continue;
            }

            $poll_input = trim((string) ($row['poll_minutes'] ?? ''));
            $poll_minutes = $poll_input === '' ? 0 : filter_var($poll_input, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 525600],
            ]);
            if ($poll_minutes === false) {
                $messages[] = __('Poll Node must be blank or a whole number from 1 to 525,600 minutes.', 'anything-goes-bbs');
                continue;
            }

            $delivery = [];
            $debug_until = (int) ($previous['packet_debug_until'] ?? 0);
            foreach (self::delivery_fields() as $key => [$label, $choices]) {
                $choice = $row[$key] ?? ($previous[$key] ?? array_key_first($choices));
                if (!is_string($choice) || !isset($choices[$choice])) {
                    $messages[] = __('Invalid outbound FTN packaging option.', 'anything-goes-bbs');
                    continue 2;
                }
                if ($key === 'packet_debug') {
                    $delivery['packet_debug_until'] = match ($choice) {
                        'hour' => time() + 3600,
                        'never' => -1,
                        'inherit' => 0,
                        default => $debug_until,
                    };
                } else {
                    $delivery[$key] = $choice;
                }
            }
            if ($delivery['packet_compression'] === 'zip' && !function_exists('gzdeflate')) {
                $messages[] = __('Outbound ZIP requires PHP zlib.', 'anything-goes-bbs');
                continue;
            }

            $clean[$address] = $delivery + [
                'poll_minutes' => $poll_minutes,
                'zmh_only' => !empty($row['zmh_only']) || (CM_FIDO_BinkP_Client::nodelist_requires_zmh($address) && !empty($previous['zmh_only'])),
                'address' => $address,
                'enabled' => isset($row['enabled']) && (string) $row['enabled'] === '1',
                'binkp_password' => $session_password,
                'packet_password' => $packet_password,
                'auto_add_echo_areas' => isset($row['auto_add_echo_areas']) && (string) $row['auto_add_echo_areas'] === '1',
                'areafix_name' => $areafix_name,
                'areafix_password' => $areafix_password,
                'endpoint_host' => $endpoint_host,
                'endpoint_port' => (int) $endpoint_port,
            ];
        }

        if ($messages !== []) {
            self::set_nodes_notice('error', $messages);
        } else {
            update_option(self::NODES_OPTION_NAME, $clean, false);
            self::set_nodes_notice('success', [__('Remote-node credentials saved. Password fields remain blank when you return to this page.', 'anything-goes-bbs')]);
            if (class_exists('CM_FIDO_Messages')) {
                CM_FIDO_Messages::routes_updated();
            }
        }

        wp_safe_redirect(self::card_url('node-credentials'));
        exit;
    }

    private static function delivery_fields(): array
    {
        return [
            'packet_compression' => [__('Compression', 'anything-goes-bbs'), [
                'none' => __('None', 'anything-goes-bbs'), 'zip' => 'ZIP',
            ]],
            'packet_name' => [__('Packet filename', 'anything-goes-bbs'), [
                'extended' => __('Extended', 'anything-goes-bbs'), 'short' => __('DOS 8.3', 'anything-goes-bbs'),
            ]],
            'bundle_name' => [__('Bundle name (ZIP only)', 'anything-goes-bbs'), [
                'zip' => '.zip', 'weekday' => __('ArcMail weekday (UTC)', 'anything-goes-bbs'),
            ]],
            'packet_debug' => [__('Debug capture', 'anything-goes-bbs'), [
                'keep' => __('Keep current setting', 'anything-goes-bbs'),
                'hour' => __('Enable for one hour', 'anything-goes-bbs'),
                'inherit' => __('Follow global debug', 'anything-goes-bbs'),
                'never' => __('Never', 'anything-goes-bbs'),
            ]],
        ];
    }

    /** Save explicit outbound route rules. Each rule points to an enabled BinkP peer. */
    public static function save_routes(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Anything Goes BBS routes.', 'anything-goes-bbs'));
        }
        check_admin_referer('cm_fido_save_routes');

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
        $submitted = isset($_POST['routes']) && is_array($_POST['routes']) ? wp_unslash($_POST['routes']) : [];
        $current = get_option(self::ROUTES_OPTION_NAME, []);
        $current_by_id = [];
        if (is_array($current)) {
            foreach ($current as $record) {
                if (is_array($record) && !empty($record['id'])) {
                    $current_by_id[(string) $record['id']] = $record;
                }
            }
        }

        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(self::OPTION_NAME, []));
        $enabled_nodes = [];
        $nodes = get_option(self::NODES_OPTION_NAME, []);
        if (is_array($nodes)) {
            foreach ($nodes as $node) {
                if (!is_array($node) || empty($node['enabled'])) {
                    continue;
                }
                $address = CM_FIDO_FTN_Networks::link_aka((string) ($node['address'] ?? ''), $zones);
                if ($address !== null) {
                    $enabled_nodes[$address] = $node;
                }
            }
        }

        $messages = [];
        $clean = [];
        $seen = [];
        if (count($submitted) > 250) {
            $messages[] = __('A maximum of 250 outbound routes can be saved at once.', 'anything-goes-bbs');
        }
        foreach (array_slice($submitted, 0, 250) as $row) {
            if (!is_array($row) || !empty($row['remove'])) {
                continue;
            }
            $type = sanitize_key((string) ($row['match_type'] ?? ''));
            $raw_match = trim(sanitize_text_field((string) ($row['match_value'] ?? '')));
            $next_hop = CM_FIDO_FTN_Networks::link_aka((string) ($row['next_hop'] ?? ''), $zones);
            $id = sanitize_text_field((string) ($row['id'] ?? ''));
            $previous = $current_by_id[$id] ?? [];
            if ($type === '' && $raw_match === '' && trim((string) ($row['next_hop'] ?? '')) === '') {
                continue;
            }
            if (!in_array($type, ['exact', 'net', 'zone', 'default'], true)) {
                $messages[] = __('A route must match an exact address, net, zone, or the default destination.', 'anything-goes-bbs');
                continue;
            }
            if ($type === 'exact') {
                $match = CM_FIDO_FTN_Networks::link_aka($raw_match, $zones);
                if ($match === null) {
                    $messages[] = __('An exact route requires a valid Zone:Net/Node address.', 'anything-goes-bbs');
                    continue;
                }
                $raw_match = $match;
            } elseif ($type === 'net') {
                if (!preg_match('/^(\d{1,5}):(\d{1,5})$/', $raw_match, $parts) || (int) $parts[1] > 65535 || (int) $parts[2] > 65535) {
                    $messages[] = __('A net route must use Zone:Net, such as 2:451.', 'anything-goes-bbs');
                    continue;
                }
                $raw_match = (int) $parts[1] . ':' . (int) $parts[2];
            } elseif ($type === 'zone') {
                if (!preg_match('/^\d{1,5}$/', $raw_match) || (int) $raw_match > 65535) {
                    $messages[] = __('A zone route must use a numeric zone, such as 2.', 'anything-goes-bbs');
                    continue;
                }
                $raw_match = (string) (int) $raw_match;
            } else {
                $raw_match = '';
            }
            if ($next_hop === null || !isset($enabled_nodes[$next_hop])) {
                $messages[] = __('Every route must point to an enabled remote node. Configure and enable that BinkP peer first.', 'anything-goes-bbs');
                continue;
            }
            try {
                $endpoint = CM_FIDO_BinkP_Client::resolve_endpoint($enabled_nodes[$next_hop], $next_hop);
            } catch (Throwable $error) {
                $endpoint = ['host' => ''];
            }
            if (empty($endpoint['host'])) {
                $messages[] = sprintf(
                    /* translators: %s is an FTN address. */
                    __('The selected next hop %s has no usable BinkP endpoint.', 'anything-goes-bbs'),
                    $next_hop
                );
                continue;
            }
            $key = $type . ':' . strtolower($raw_match);
            if (isset($seen[$key])) {
                $messages[] = __('Each route match can appear only once.', 'anything-goes-bbs');
                continue;
            }
            $seen[$key] = true;

            $message_address = '';
            $raw_message_address = trim(sanitize_text_field((string) ($row['message_address'] ?? '')));
            if ($raw_message_address !== '') {
                $message_address = CM_FIDO_FTN_Networks::link_aka($raw_message_address, $zones);
                if ($message_address === null) {
                    $messages[] = __('A message routing AKA must be a valid Zone:Net/Node address or left blank.', 'anything-goes-bbs');
                    continue;
                }
            }
            $clean[] = [
                'id' => $id !== '' ? $id : wp_generate_uuid4(),
                'match_type' => $type,
                'match_value' => $raw_match,
                'next_hop' => $next_hop,
                'message_address' => $message_address,
                'enabled' => true,
            ];
        }

        if ($messages !== []) {
            self::set_routes_notice('error', $messages);
        } else {
            update_option(self::ROUTES_OPTION_NAME, $clean, false);
            self::set_routes_notice('success', [__('Outbound routes saved.', 'anything-goes-bbs')]);
            if (class_exists('CM_FIDO_Messages')) {
                CM_FIDO_Messages::routes_updated();
            }
        }
        wp_safe_redirect(self::card_url('outbound-routes'));
        exit;
    }

    private static function set_routes_notice(string $type, array $messages): void
    {
        set_transient(
            'cm_fido_routes_notice_' . (int) get_current_user_id(),
            ['type' => $type, 'messages' => $messages],
            MINUTE_IN_SECONDS
        );
    }

    /** Render the explicit destination-to-next-hop routing table. */
    private static function render_routes_editor(): void
    {
        $routes = get_option(self::ROUTES_OPTION_NAME, []);
        $routes = is_array($routes) ? array_values(array_filter($routes, 'is_array')) : [];
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(self::OPTION_NAME, []));
        $nodes = get_option(self::NODES_OPTION_NAME, []);
        $nodes = is_array($nodes) ? array_values(array_filter($nodes, static function ($node): bool {
            return is_array($node) && !empty($node['enabled']) && !empty($node['address']);
        })) : [];
        $notice_key = 'cm_fido_routes_notice_' . (int) get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && !empty($notice['messages']) && is_array($notice['messages'])) {
            $class = isset($notice['type']) && $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($class) . ' inline"><ul>';
            foreach ($notice['messages'] as $message) {
                echo '<li>' . esc_html((string) $message) . '</li>';
            }
            echo '</ul></div>';
            delete_transient($notice_key);
        }
        $row_count = max(3, count($routes) + 1);
        ?>
        <p><?php echo esc_html__('A route maps the final recipient address to a configured BinkP next hop. Rules are checked from most specific to least specific: exact address, net, zone, then default. A matching explicit rule takes precedence over direct delivery. Without a matching rule, an enabled peer whose AKA equals the recipient can be used directly. If the recipient is listed in your local zone, the plugin can then select its Hub or net Host from the nodelist when that system is an enabled peer.', 'anything-goes-bbs'); ?></p>
        <p><?php echo esc_html__('For a zone gateway, set Message routing AKA to the gateway address when that system expects the message header to be routed to the gate. Leave it blank for ordinary routing; INTL always retains the final destination and local origin.', 'anything-goes-bbs'); ?></p>
        <?php if ($nodes === []) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html__('Add and enable at least one remote BinkP peer before configuring routes.', 'anything-goes-bbs'); ?></p></div>
        <?php endif; ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_save_routes" />
            <?php wp_nonce_field('cm_fido_save_routes'); ?>
            <table class="widefat striped" style="max-width: 1200px">
                <thead><tr>
                    <th><?php echo esc_html__('Match', 'anything-goes-bbs'); ?></th>
                    <th><?php echo esc_html__('Match value', 'anything-goes-bbs'); ?></th>
                    <th><?php echo esc_html__('BinkP next hop', 'anything-goes-bbs'); ?></th>
                    <th><?php echo esc_html__('Message routing AKA (optional)', 'anything-goes-bbs'); ?></th>
                    <th><?php echo esc_html__('Remove', 'anything-goes-bbs'); ?></th>
                </tr></thead>
                <tbody>
                    <?php for ($index = 0; $index < $row_count; $index++) : ?>
                        <?php $route = $routes[$index] ?? []; ?>
                        <tr>
                            <td>
                                <input type="hidden" name="routes[<?php echo (int) $index; ?>][id]" value="<?php echo esc_attr((string) ($route['id'] ?? '')); ?>" />
                                <select name="routes[<?php echo (int) $index; ?>][match_type]">
                                    <option value="" <?php selected((string) ($route['match_type'] ?? ''), ''); ?>><?php echo esc_html__('Choose match type', 'anything-goes-bbs'); ?></option>
                                    <?php foreach (['exact' => __('Exact address', 'anything-goes-bbs'), 'net' => __('Net', 'anything-goes-bbs'), 'zone' => __('Zone', 'anything-goes-bbs'), 'default' => __('Default', 'anything-goes-bbs')] as $value => $label) : ?>
                                        <option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($route['match_type'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="text" class="regular-text" maxlength="128" name="routes[<?php echo (int) $index; ?>][match_value]" value="<?php echo esc_attr((string) ($route['match_value'] ?? '')); ?>" placeholder="2:451/666, 2:451, or 2" /></td>
                            <td><select name="routes[<?php echo (int) $index; ?>][next_hop]">
                                <option value=""><?php echo esc_html__('Choose enabled peer', 'anything-goes-bbs'); ?></option>
                                <?php foreach ($nodes as $node) : $peer = CM_FIDO_FTN_Networks::link_aka((string) $node['address'], $zones); if ($peer === null) { continue; } ?>
                                    <option value="<?php echo esc_attr($peer); ?>" <?php selected(CM_FIDO_FTN_Networks::link_aka((string) ($route['next_hop'] ?? ''), $zones), $peer); ?>><?php echo esc_html($peer); ?></option>
                                <?php endforeach; ?>
                            </select></td>
                            <td><input type="text" class="regular-text" maxlength="128" name="routes[<?php echo (int) $index; ?>][message_address]" value="<?php echo esc_attr((string) ($route['message_address'] ?? '')); ?>" placeholder="Leave blank to address final node" /></td>
                            <td><?php if (!empty($route['id'])) : ?><label><input type="checkbox" name="routes[<?php echo (int) $index; ?>][remove]" value="1" /> <?php echo esc_html__('Remove route', 'anything-goes-bbs'); ?></label><?php endif; ?></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
            <p class="description"><?php echo esc_html__('A net uses Zone:Net (for example 2:451); a zone uses its number (for example 2); a default rule has no match value. Routes can target only enabled remote peers with saved BinkP endpoints.', 'anything-goes-bbs'); ?></p>
            <?php submit_button(__('Save outbound routes', 'anything-goes-bbs')); ?>
        </form>
        <?php
    }
    /** Save a one-time node settings notice for the current administrator. */
    private static function set_nodes_notice(string $type, array $messages): void
    {
        set_transient(
            'cm_fido_nodes_notice_' . (int) get_current_user_id(),
            ['type' => $type, 'messages' => $messages],
            MINUTE_IN_SECONDS
        );
    }

    /**
     * Render the per-node credential editor.
     *
     * @return void
     */
    private static function render_nodes_editor(): void
    {
        $nodes = get_option(self::NODES_OPTION_NAME, []);
        if (!is_array($nodes)) {
            $nodes = [];
        }
        $nodes = array_values(array_filter($nodes, 'is_array'));
        $notice_key = 'cm_fido_nodes_notice_' . (int) get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && !empty($notice['messages']) && is_array($notice['messages'])) {
            $notice_class = isset($notice['type']) && $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($notice_class) . ' inline"><ul>';
            foreach ($notice['messages'] as $message) {
                echo '<li>' . esc_html((string) $message) . '</li>';
            }
            echo '</ul></div>';
            delete_transient($notice_key);
        }

        $row_count = max(3, count($nodes) + 1);
        ?>
        <p><?php echo esc_html__('Add each remote FTN peer address, connection endpoint, and its independent BinkP, packet, and AreaFix credentials. This supports private/test nodes that are not in the public nodelist. If the endpoint is left blank, the plugin uses the listed BinkP endpoint when available. Enabled peers can be used for direct delivery or selected as next hops in Outbound netmail routes.', 'anything-goes-bbs'); ?></p>
        <p class="description"><?php echo esc_html__('Password values are stored in a non-autoloaded WordPress option and never displayed after saving. Leave a password field blank to keep its current value. Use Clear to remove a saved value. The listener uses BinkP session passwords for CRAM-MD5; packet passwords are reserved for packet exchange. AreaFix passwords are sent only in the subject of AreaFix netmail requests.', 'anything-goes-bbs'); ?></p>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_save_nodes" />
            <?php wp_nonce_field('cm_fido_save_nodes'); ?>
            <input type="hidden" name="nodes_begin" value="1" />
            <table class="widefat striped" style="max-width: 1200px">
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__('Enabled', 'anything-goes-bbs'); ?></th>
                        <th scope="col"><?php echo esc_html__('Remote FTN address and BinkP endpoint', 'anything-goes-bbs'); ?></th>
                        <th scope="col"><?php echo esc_html__('BinkP session password', 'anything-goes-bbs'); ?></th>
                        <th scope="col"><?php echo esc_html__('FTN packet password and delivery', 'anything-goes-bbs'); ?></th>
                        <th scope="col"><?php echo esc_html__('AreaFix recipient and password', 'anything-goes-bbs'); ?></th>
                        <th scope="col"><?php echo esc_html__('Remove', 'anything-goes-bbs'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php for ($index = 0; $index < $row_count; $index++) : ?>
                        <?php
                        $node = $nodes[$index] ?? [];
                        $address = (string) ($node['address'] ?? '');
                        $is_saved = $address !== '';
                        $has_session_password = !empty($node['binkp_password']);
                        $has_packet_password = !empty($node['packet_password']);
                        $has_areafix_password = !empty($node['areafix_password']);
                        $list_zmh = $is_saved && CM_FIDO_BinkP_Client::nodelist_requires_zmh($address);
                        ?>
                        <tr>
                            <td>
                                <label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][enabled]" value="1" <?php checked(!$is_saved || !empty($node['enabled'])); ?> /> <?php echo esc_html__('Enabled', 'anything-goes-bbs'); ?></label>
                            </td>
                            <td>
                                <input type="text" class="regular-text cm-fido-peer-address" maxlength="128" name="nodes[<?php echo (int) $index; ?>][address]" value="<?php echo esc_attr($address); ?>" placeholder="1:999/998" />
                                <p><label><?php esc_html_e('Poll Node', 'anything-goes-bbs'); ?>
                                    <input type="number" min="1" max="525600" step="1" name="nodes[<?php echo (int) $index; ?>][poll_minutes]" value="<?php echo esc_attr(!empty($node['poll_minutes']) ? (string) $node['poll_minutes'] : ''); ?>" style="width:7em" />
                                    <?php esc_html_e('minutes', 'anything-goes-bbs'); ?>
                                </label></p>
                                <p><label><input class="cm-fido-peer-zmh" type="checkbox" name="nodes[<?php echo (int) $index; ?>][zmh_only]" value="1" data-manual="<?php echo !empty($node['zmh_only']) ? '1' : '0'; ?>" <?php checked($list_zmh || !empty($node['zmh_only'])); ?> <?php disabled($list_zmh); ?> />
                                    <?php esc_html_e('ZMH (Zone Mail Hour only)', 'anything-goes-bbs'); ?>
                                </label></p>
                                <p class="description"><?php esc_html_e('Leave the poll interval blank to disable scheduled polling. The nodelist can enforce ZMH automatically.', 'anything-goes-bbs'); ?></p>
                                <p style="margin: 6px 0 2px"><label><?php echo esc_html__('DNS name or IP', 'anything-goes-bbs'); ?><br /><input type="text" class="regular-text cm-fido-peer-host" maxlength="253" name="nodes[<?php echo (int) $index; ?>][endpoint_host]" value="<?php echo esc_attr((string) ($node['endpoint_host'] ?? '')); ?>" placeholder="ko4yaw.duckdns.org" /></label></p>
                                <label><?php echo esc_html__('BinkP port', 'anything-goes-bbs'); ?> <input type="number" class="small-text cm-fido-peer-port" min="1" max="65535" name="nodes[<?php echo (int) $index; ?>][endpoint_port]" value="<?php echo esc_attr((string) ($node['endpoint_port'] ?? 24554)); ?>" /></label>
                                <div class="cm-fido-node-lookup" style="margin-top: 6px; max-width: 520px">
                                    <?php CM_FIDO_Nodelist::render_directory_selector(true, CM_FIDO_FTN_Networks::zone($address)); ?>
                                    <label class="screen-reader-text" for="cm-fido-node-lookup-<?php echo (int) $index; ?>"><?php echo esc_html__('Find a node in the nodelist', 'anything-goes-bbs'); ?></label>
                                    <input id="cm-fido-node-lookup-<?php echo (int) $index; ?>" type="search" class="regular-text cm-fido-node-lookup-search" placeholder="<?php echo esc_attr__('Search nodelist by address, system, location, or sysop', 'anything-goes-bbs'); ?>" autocomplete="off" />
                                    <button type="button" class="button button-small cm-fido-node-lookup-submit"><?php echo esc_html__('Search nodelist', 'anything-goes-bbs'); ?></button>
                                    <div class="cm-fido-node-lookup-results" role="listbox" aria-live="polite"></div>
                                    <div class="cm-fido-node-lookup-details" aria-live="polite">
                                        <?php self::render_node_directory_details($address); ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <input type="password" class="regular-text" maxlength="255" name="nodes[<?php echo (int) $index; ?>][binkp_password]" value="" autocomplete="new-password" placeholder="<?php echo $has_session_password ? esc_attr__('Saved; leave blank to keep', 'anything-goes-bbs') : esc_attr__('Not set', 'anything-goes-bbs'); ?>" />
                                <label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][clear_binkp_password]" value="1" /> <?php echo esc_html__('Clear', 'anything-goes-bbs'); ?></label>
                            </td>
                            <td>
                                <input type="password" class="small-text" maxlength="8" name="nodes[<?php echo (int) $index; ?>][packet_password]" value="" autocomplete="new-password" placeholder="<?php echo $has_packet_password ? esc_attr__('Saved; leave blank to keep', 'anything-goes-bbs') : esc_attr__('Not set', 'anything-goes-bbs'); ?>" />
                                <label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][clear_packet_password]" value="1" /> <?php echo esc_html__('Clear', 'anything-goes-bbs'); ?></label>
                                <details>
                                    <summary><?php echo esc_html__('Outbound Netmail and Echomail', 'anything-goes-bbs'); ?></summary>
                                    <?php foreach (self::delivery_fields() as $key => [$label, $choices]) : ?>
                                        <p><label><?php echo esc_html($label); ?><br />
                                            <select name="nodes[<?php echo (int) $index; ?>][<?php echo esc_attr($key); ?>]">
                                                <?php foreach ($choices as $value => $text) : ?>
                                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($node[$key] ?? array_key_first($choices), $value); ?>><?php echo esc_html($text); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label></p>
                                    <?php endforeach; ?>
                                    <?php $until = (int) ($node['packet_debug_until'] ?? 0); ?>
                                    <p class="description"><?php
                                    echo esc_html($until < 0 ? __('Never', 'anything-goes-bbs') :
                                        ($until > time() ? __('Capture until', 'anything-goes-bbs') . ' ' . gmdate('Y-m-d H:i:s', $until) . ' UTC'
                                        : __('Following global debug', 'anything-goes-bbs')));
                                    ?></p>
                                    <p class="description"><?php echo esc_html__('Capture saves the packet, any ZIP bundle and the acknowledgment log. Files can contain private mail and passwords. Remove after testing.', 'anything-goes-bbs'); ?></p>
                                </details>
                            </td>
                            <td>
                                <label><?php echo esc_html__('Netmail recipient', 'anything-goes-bbs'); ?><br /><input type="text" class="regular-text" maxlength="36" name="nodes[<?php echo (int) $index; ?>][areafix_name]" value="<?php echo esc_attr((string) ($node['areafix_name'] ?? 'AreaFix')); ?>" /></label>
                                <label><?php echo esc_html__('AreaFix password', 'anything-goes-bbs'); ?><br /><input type="password" class="regular-text" maxlength="72" name="nodes[<?php echo (int) $index; ?>][areafix_password]" value="" autocomplete="new-password" placeholder="<?php echo $has_areafix_password ? esc_attr__('Saved; leave blank to keep', 'anything-goes-bbs') : esc_attr__('Not set', 'anything-goes-bbs'); ?>" /></label>
                                <label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][clear_areafix_password]" value="1" /> <?php echo esc_html__('Clear', 'anything-goes-bbs'); ?></label>
                                <p><label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][auto_add_echo_areas]" value="1" <?php checked(!empty($node['auto_add_echo_areas'])); ?> /> <?php echo esc_html__('Auto-add echomail areas', 'anything-goes-bbs'); ?></label></p>
                                <p class="description"><?php echo esc_html__('Create missing areas from verified echomail and use this peer as their uplink.', 'anything-goes-bbs'); ?></p>
                            </td>
                            <td><?php if ($is_saved) : ?><label><input type="checkbox" name="nodes[<?php echo (int) $index; ?>][remove]" value="1" /> <?php echo esc_html__('Remove node', 'anything-goes-bbs'); ?></label><?php endif; ?></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        <p class="description" style="max-width: 1200px"><?php echo esc_html__('If you omit the address domain, the form uses the configured domain for an isolated zone and fidonet for other zones. Use the exact BinkP session secret configured by the peer. Packet passwords are limited to eight letters or digits and are stored in uppercase. An empty endpoint uses the current nodelist INA/IBN values; enter a host and port for private or unlisted nodes. Blank rows are ignored; three new rows are shown each time.', 'anything-goes-bbs'); ?></p>
            <input type="hidden" name="nodes_end" value="1" />
            <?php submit_button(__('Save node credentials', 'anything-goes-bbs')); ?>
        </form>
        <?php
    }

    /** Save administrator-controlled FTN recipient aliases. */
    public static function save_user_mappings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Anything Goes BBS user mappings.', 'anything-goes-bbs'));
        }
        check_admin_referer('cm_fido_save_user_mappings');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
        $submitted = isset($_POST['mappings']) && is_array($_POST['mappings']) ? wp_unslash($_POST['mappings']) : [];
        $messages = [];
        if (count($submitted) > 250) {
            $messages[] = __('A maximum of 250 FTN recipient mappings can be saved at once.', 'anything-goes-bbs');
        }

        $clean = [];
        $seen = [];
        foreach ($submitted as $row) {
            if (!is_array($row) || !empty($row['remove'])) {
                continue;
            }
            $raw_name = $row['ftn_name'] ?? '';
            $raw_user_id = $row['user_id'] ?? 0;
            $ftn_name = is_scalar($raw_name) ? sanitize_text_field(trim((string) $raw_name)) : '';
            $user_id = is_scalar($raw_user_id) ? absint($raw_user_id) : 0;
            if ($ftn_name === '' && $user_id === 0) {
                continue;
            }
            if ($ftn_name === '' || strlen($ftn_name) > 36 || preg_match('/[\x00-\x1F\x7F]/', $ftn_name)) {
                $messages[] = __('Each FTN recipient name must be 1–36 bytes and cannot contain control characters.', 'anything-goes-bbs');
                continue;
            }
            $user = get_userdata($user_id);
            if (!$user) {
                /* translators: FTN recipient name. */
                $messages[] = sprintf(__('No WordPress user was selected for FTN recipient %s.', 'anything-goes-bbs'), $ftn_name);
                continue;
            }
            if (strcasecmp($ftn_name, 'Sysop') === 0 && !user_can($user, 'manage_options')) {
                $messages[] = __('The reserved FTN name Sysop can only be mapped to a WordPress administrator.', 'anything-goes-bbs');
                continue;
            }
            $key = self::normalize_mapping_name($ftn_name);
            if (isset($seen[$key])) {
                /* translators: FTN recipient name. */
                $messages[] = sprintf(__('FTN recipient name %s appears more than once; each name can map to only one WordPress user.', 'anything-goes-bbs'), $ftn_name);
                continue;
            }
            $seen[$key] = true;
            $clean[] = ['ftn_name' => $ftn_name, 'user_id' => (int) $user->ID];
        }

        if ($messages !== []) {
            self::set_mapping_notice('error', $messages);
        } else {
            update_option(self::MAPPINGS_OPTION_NAME, $clean, false);
            self::set_mapping_notice('success', [__('FTN recipient mappings saved.', 'anything-goes-bbs')]);
        }
        wp_safe_redirect(self::card_url('recipient-mappings'));
        exit;
    }

    private static function normalize_mapping_name(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    private static function set_mapping_notice(string $type, array $messages): void
    {
        set_transient(
            'cm_fido_mapping_notice_' . (int) get_current_user_id(),
            ['type' => $type, 'messages' => $messages],
            MINUTE_IN_SECONDS
        );
    }

    /** Render configurable FTN recipient name to WordPress account mappings. */
    private static function render_user_mappings(): void
    {
        $mappings = get_option(self::MAPPINGS_OPTION_NAME, []);
        if (!is_array($mappings)) { $mappings = []; }
        $mappings = array_values(array_filter($mappings, 'is_array'));
        $users = get_users(['fields' => ['ID', 'user_login', 'display_name'], 'orderby' => 'display_name', 'order' => 'ASC', 'number' => 0]);
        $notice_key = 'cm_fido_mapping_notice_' . (int) get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && !empty($notice['messages']) && is_array($notice['messages'])) {
            $notice_class = isset($notice['type']) && $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($notice_class) . ' inline"><ul>';
            foreach ($notice['messages'] as $message) { echo '<li>' . esc_html((string) $message) . '</li>'; }
            echo '</ul></div>';
            delete_transient($notice_key);
        }
        $row_count = max(4, count($mappings) + 2);
        ?>
        <p><?php echo esc_html__('Map the name in an incoming FTN To field to one WordPress account. Explicit mappings take precedence over username or unique display-name matching. Add Sysop here to deliver Sysop mail to the administrator account you choose; Sysop may only be mapped to an administrator. Without that mapping, Sysop mail remains visible to administrators only.', 'anything-goes-bbs'); ?></p>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_save_user_mappings" />
            <?php wp_nonce_field('cm_fido_save_user_mappings'); ?>
            <table class="widefat striped" style="max-width: 1000px">
                <thead><tr>
                    <th scope="col"><?php echo esc_html__('FTN recipient name (To)', 'anything-goes-bbs'); ?></th>
                    <th scope="col"><?php echo esc_html__('WordPress user', 'anything-goes-bbs'); ?></th>
                    <th scope="col"><?php echo esc_html__('Remove', 'anything-goes-bbs'); ?></th>
                </tr></thead>
                <tbody>
                    <?php for ($index = 0; $index < $row_count; $index++) : ?>
                        <?php $mapping = $mappings[$index] ?? []; $selected_user = (int) ($mapping['user_id'] ?? 0); $ftn_name = (string) ($mapping['ftn_name'] ?? ''); ?>
                        <tr>
                            <td><input type="text" class="regular-text" maxlength="36" name="mappings[<?php echo (int) $index; ?>][ftn_name]" value="<?php echo esc_attr($ftn_name); ?>" placeholder="<?php echo esc_attr__('For example: Sysop', 'anything-goes-bbs'); ?>" /></td>
                            <td>
                                <select name="mappings[<?php echo (int) $index; ?>][user_id]">
                                    <option value="0"><?php echo esc_html__('— Select a WordPress user —', 'anything-goes-bbs'); ?></option>
                                    <?php foreach ($users as $user) : ?>
                                        <option value="<?php echo (int) $user->ID; ?>" <?php selected($selected_user, (int) $user->ID); ?>><?php echo esc_html($user->display_name . ' (' . $user->user_login . ')'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><?php if ($ftn_name !== '') : ?><label><input type="checkbox" name="mappings[<?php echo (int) $index; ?>][remove]" value="1" /> <?php echo esc_html__('Remove mapping', 'anything-goes-bbs'); ?></label><?php endif; ?></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
            <p class="description" style="max-width: 1000px"><?php echo esc_html__('Names are matched without regard to case and with surrounding/repeated spaces normalized. Each FTN name maps to one WordPress account. Unmapped names retain the existing username/unique display-name matching behavior; unresolved or ambiguous messages stay administrator-only.', 'anything-goes-bbs'); ?></p>
            <?php submit_button(__('Save recipient mappings', 'anything-goes-bbs')); ?>
        </form>
        <?php
    }

    /** Render the current public directory details for a saved peer address. */
    private static function render_node_directory_details(string $address): void
    {
        if ($address === '') {
            echo '<p class="description">' . esc_html__('Directory lookup is optional. You may enter and save any valid FTN address, including test addresses not in the nodelist.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $entry = CM_FIDO_Nodelist::find_by_address($address);
        if ($entry === null) {
            echo '<p class="description">' . esc_html__('This address is not in the current nodelist. It can still be used for a manually configured or test peer.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $endpoint = CM_FIDO_Nodelist::connection_details($entry);
        $public_details = array_filter([
            (string) ($entry['system_name'] ?? ''),
            (string) ($entry['location'] ?? ''),
            !empty($entry['sysop']) ? sprintf(
                /* translators: %s is the listed sysop name. */
                __('Sysop: %s', 'anything-goes-bbs'),
                (string) $entry['sysop']
            ) : '',
        ]);
        echo '<p class="description">' . esc_html(implode(' · ', $public_details));
        if (!empty($endpoint['binkp']) && $endpoint['host'] !== '') {
            echo '<br />' . esc_html(sprintf(
                /* translators: 1: host name, 2: TCP port number. */
                __('BinkP endpoint: %1$s:%2$d', 'anything-goes-bbs'),
                $endpoint['host'],
                $endpoint['port']
            ));
        } elseif (!empty($endpoint['binkp'])) {
            echo '<br />' . esc_html__('BinkP is listed, but this entry does not advertise an INA hostname.', 'anything-goes-bbs');
        } else {
            echo '<br />' . esc_html__('No BinkP endpoint is advertised in this nodelist entry.', 'anything-goes-bbs');
        }
        if (!empty($entry['status'])) {
            echo '<br />' . esc_html(sprintf(
                /* translators: %s is the nodelist node status. */
                __('Nodelist status: %s', 'anything-goes-bbs'),
                (string) $entry['status']
            ));
        }
        echo '</p>';
    }

    /**
     * Render the administrator settings page.
     *
     * @return void
     */
    public static function card_url(string $card): string
    {
        return add_query_arg(['page' => self::PAGE_SLUG, 'card' => $card], admin_url('admin.php')) . '#cm-fido-' . $card;
    }

    private static function open_card(string $card, string $label, string $active): void
    {
        echo '<details class="postbox" id="cm-fido-' . esc_attr($card) . '"' . ($card === $active ? ' open' : '') . '>';
        echo '<summary class="inside" style="cursor:pointer;font-weight:600;padding:8px 0">' . esc_html($label) . '</summary><div class="inside">';
    }

    private static function render_setting_card(string $card, string $section, string $active): void
    {
        global $wp_settings_sections;
        $definition = $wp_settings_sections[self::PAGE_SLUG][$section];
        self::open_card($card, $definition['title'], $active);
        if ($active === $card) {
            settings_errors();
        }
        echo '<form action="options.php" method="post">';
        echo '<input type="hidden" name="option_page" value="' . esc_attr(self::OPTION_GROUP) . '" />';
        echo '<input type="hidden" name="action" value="update" />';
        echo '<input type="hidden" name="_wp_http_referer" value="' . esc_url(self::card_url($card)) . '" />';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::OPTION_GROUP . '-options')) . '" />';
        echo '<input type="hidden" name="' . esc_attr(self::OPTION_NAME . '[_card]') . '" value="' . esc_attr($card) . '" />';
        call_user_func($definition['callback'], $definition);
        echo '<table class="form-table" role="presentation">';
        do_settings_fields(self::PAGE_SLUG, $section);
        echo '</table>';
        submit_button(__('Save this section', 'anything-goes-bbs'), 'primary', 'save-' . $card);
        echo '</form></div></details>';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Anything Goes BBS settings.', 'anything-goes-bbs'));
        }
        $settings = array_merge(self::defaults(), (array) get_option(self::OPTION_NAME, []));
        $location = implode(', ', array_filter([
            $settings['location_city'],
            $settings['location_state'],
            $settings['location_country'],
        ]));
        $aka_list = array_filter(array_merge(
            [$settings['primary_aka']],
            preg_split('/\r\n|\n|\r/', (string) $settings['additional_akas'])
        ));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
        $active_card = isset($_GET['card']) && is_string($_GET['card']) ? sanitize_key(wp_unslash($_GET['card'])) : 'identity';
        $ready = $settings['bbs_name'] !== '' && $settings['sysop_name'] !== '' && $settings['primary_aka'] !== '' &&
            $settings['location_city'] !== '' && $settings['location_state'] !== '' && $settings['location_country'] !== '';
        ?>
        <div class="wrap cm-fido-settings">
            <h1><?php echo esc_html__('Anything Goes BBS', 'anything-goes-bbs'); ?></h1>
            <p><?php echo esc_html__('Save each section separately. Complete the FidoNet fields only if you use that network.', 'anything-goes-bbs'); ?></p>
            <div class="notice <?php echo $ready ? 'notice-success' : 'notice-info'; ?> inline">
                <p><strong><?php echo $ready ? esc_html__('System identity is ready for protocol work.', 'anything-goes-bbs') : esc_html__('Complete the required identity fields before using this system for FTN traffic.', 'anything-goes-bbs'); ?></strong></p>
            </div>
            <?php
            self::render_setting_card('identity', 'cm_fido_identity', $active_card);
            self::render_setting_card('binkp', 'cm_fido_binkp', $active_card);
            self::render_setting_card('ftn-retention', 'cm_fido_ftn_retention', $active_card);
            self::render_setting_card('shared-retention', 'cm_fido_shared_retention', $active_card);
            self::render_setting_card('packet-mail', 'cm_fido_packet_mail', $active_card);
            self::render_setting_card('ip-gateway', 'cm_fido_ip_gateway', $active_card);
            foreach ([
                'recipient-mappings' => [__('FTN recipient to WordPress user mappings', 'anything-goes-bbs'), [self::class, 'render_user_mappings']],
                'node-credentials' => [__('Remote-node credentials', 'anything-goes-bbs'), [self::class, 'render_nodes_editor']],
                'outbound-routes' => [__('Outbound netmail routes', 'anything-goes-bbs'), [self::class, 'render_routes_editor']],
                'nodelist' => [__('FidoNet nodelist', 'anything-goes-bbs'), [CM_FIDO_Nodelist::class, 'render_admin_panel']],
                'nodelist-poll' => [__('Poll a nodelist node', 'anything-goes-bbs'), [self::class, 'render_nodelist_poll_panel']],
            ] as $card => [$label, $render]) {
                self::open_card($card, $label, $active_card);
                $render();
                echo '</div></details>';
            }
            self::open_card('protocol-values', __('Generated protocol values', 'anything-goes-bbs'), $active_card);
            ?>
            <table class="widefat striped" style="max-width: 900px">
                <tbody>
                    <tr><th scope="row"><?php echo esc_html__('LOC', 'anything-goes-bbs'); ?></th><td><?php echo esc_html($location !== '' ? $location : __('Not configured', 'anything-goes-bbs')); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('M_ADR', 'anything-goes-bbs'); ?></th><td><?php echo esc_html($aka_list ? implode(', ', $aka_list) : __('Not configured', 'anything-goes-bbs')); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('PHN', 'anything-goes-bbs'); ?></th><td><?php echo esc_html($settings['binkp_phn'] !== '' ? $settings['binkp_phn'] : __('Not published', 'anything-goes-bbs')); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('VER', 'anything-goes-bbs'); ?></th><td><?php echo esc_html('Anything Goes BBS/' . CM_FIDO_VERSION . ' binkp/1.0'); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('TIME zone', 'anything-goes-bbs'); ?></th><td><?php echo esc_html(wp_timezone_string() ?: 'UTC'); ?> <span class="description"><?php echo esc_html__('Uses the WordPress site timezone.', 'anything-goes-bbs'); ?></span></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('Packet format', 'anything-goes-bbs'); ?></th><td><?php echo esc_html__('Outbound private netmail is generated as an FTN Type-2+ packet.', 'anything-goes-bbs'); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('Echomail origin', 'anything-goes-bbs'); ?></th><td><?php echo esc_html(($settings['bbs_name'] ?: __('BBS name', 'anything-goes-bbs')) . ' (' . ($settings['primary_aka'] ?: __('primary AKA', 'anything-goes-bbs')) . ')'); ?></td></tr>
                    <tr><th scope="row"><?php echo esc_html__('Peer passwords', 'anything-goes-bbs'); ?></th><td><?php echo esc_html__('Stored per remote node in the credential table above; no global password is used.', 'anything-goes-bbs'); ?></td></tr>
                </tbody>
            </table>
            <p class="description" style="max-width: 900px"><?php echo esc_html__('BinkP SYS, ZYZ, LOC, NDL, TIME, VER, and ADR values come from these settings. Outbound routes map final recipients to enabled BinkP peers; connection and packet passwords remain per peer. Echo area tags, SEEN-BY, and PATH remain area- and message-specific.', 'anything-goes-bbs'); ?></p>
            </div></details>
        </div>
        <?php
    }

    /** Render the administrator-only manual BinkP poll control. */
    private static function render_nodelist_poll_panel(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $notice_key = 'cm_fido_poll_notice_' . (int) get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && !empty($notice['message'])) {
            $class = !empty($notice['success']) ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($class) . ' inline"><p>' . esc_html((string) $notice['message']) . '</p>';
            if (!empty($notice['details']) && is_array($notice['details'])) {
                echo '<ul>';
                foreach ($notice['details'] as $detail) {
                    echo '<li>' . esc_html((string) $detail) . '</li>';
                }
                echo '</ul>';
            }
            echo '</div>';
            delete_transient($notice_key);
        }
        ?>
        <section class="cm-fido-nodelist-poll">
            <p><?php echo esc_html__('Connect to an exact active node using its current nodelist IBN and INA values. An isolated-zone poll uses the local AKA for that zone. Other polls announce the primary and additional AKAs. The connection uses IPv4.', 'anything-goes-bbs'); ?></p>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                <input type="hidden" name="action" value="cm_fido_poll_node" />
                <?php wp_nonce_field('cm_fido_poll_node'); ?>
                <label for="cm-fido-poll-address"><?php echo esc_html__('FTN node address', 'anything-goes-bbs'); ?></label>
                <input id="cm-fido-poll-address" name="node_address" type="text" class="regular-text" maxlength="128" placeholder="1:104/115" required />
                <?php submit_button(__('Poll node now', 'anything-goes-bbs'), 'secondary', 'submit', false); ?>
            </form>
            <p class="description"><?php echo esc_html__('The node must exist as an active exact node in the current nodelist and advertise both IBN and INA. Saved peer credentials are used when present; otherwise the poll uses an unauthenticated BinkP session. For unauthenticated inbound sessions, only queued mail addressed exactly to an AKA announced by the peer is offered.', 'anything-goes-bbs'); ?></p>
        </section>
        <?php
    }

    /** Poll one exact nodelist node and report the receive/send result to the administrator. */
    public static function poll_cron_schedule(array $schedules): array
    {
        $schedules['cm_fido_minutely'] = ['interval' => MINUTE_IN_SECONDS, 'display' => __('Every minute (Fido)', 'anything-goes-bbs')];
        return $schedules;
    }

    public static function ensure_poll_cron(): void
    {
        if (!wp_next_scheduled(self::POLL_CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'cm_fido_minutely', self::POLL_CRON_HOOK);
        }
    }

    public static function scheduled_polls(): void
    {
        global $wpdb;
        CM_FIDO_Messages::release_zmh_outbox();
        $lock = 'cm_fido_poll_' . md5(DB_NAME . ':' . $wpdb->prefix);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return;
        }
        try {
            $last = (array) get_option('cm_fido_binkp_poll_attempts', []);
            $nodes = (array) get_option(self::NODES_OPTION_NAME, []);
            $due = [];
            $now = time();
            foreach ($nodes as $node) {
                if (!is_array($node) || empty($node['enabled']) || empty($node['poll_minutes'])) {
                    continue;
                }
                $address = self::normalize_aka((string) ($node['address'] ?? ''));
                if ($address === null) {
                    continue;
                }
                $at = (int) ($last[$address] ?? 0) + (int) $node['poll_minutes'] * MINUTE_IN_SECONDS;
                if ($at <= $now) {
                    $due[$address] = $at;
                }
            }
            asort($due, SORT_NUMERIC);
            foreach ($due as $address => $at) {
                if (time() - $now >= 20) {
                    break;
                }
                if (CM_FIDO_BinkP_Client::next_contact_time($address) !== 0) {
                    continue;
                }
                if (!defined('CM_FIDO_BINKP_LIBRARY_ONLY')) {
                    define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
                }
                require_once CM_FIDO_DIR . 'worker/cm-fido-binkp-worker.php';
                $last[$address] = time();
                update_option('cm_fido_binkp_poll_attempts', $last, false);
                try {
                    cm_fido_binkp_poll_nodelist_node($address, true);
                } catch (Throwable $error) {
                    CM_FIDO_BinkP_Client::log_syslog_event('binkp_scheduled_poll_failed', ['peer_address' => $address, 'result' => 'failed']);
                }
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function poll_nodelist_node(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to poll BinkP nodes.', 'anything-goes-bbs'));
        }
        check_admin_referer('cm_fido_poll_node');
        if (function_exists('set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Allow the bounded sysop-triggered BinkP poll to complete.
            @set_time_limit(120);
        }
        $address = sanitize_text_field((string) wp_unslash($_POST['node_address'] ?? ''));
        try {
            if (!defined('CM_FIDO_BINKP_LIBRARY_ONLY')) {
                define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
            }
            require_once CM_FIDO_DIR . 'worker/cm-fido-binkp-worker.php';
            $result = cm_fido_binkp_poll_nodelist_node($address);
            $received = is_array($result['received_files'] ?? null) ? $result['received_files'] : [];
            $sent = is_array($result['sent_files'] ?? null) ? $result['sent_files'] : [];
            if ($received === []) {
                $message = __('Poll completed; nothing was waiting for pickup.', 'anything-goes-bbs');
            } else {
                $message = sprintf(
                    /* translators: %d is the number of received BinkP packet files. */
                    __('Poll completed; received %d packet file(s).', 'anything-goes-bbs'),
                    count($received)
                );
            }
            $details = [];
            foreach ($received as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $detail = (string) ($file['stored_filename'] ?? $file['remote_filename'] ?? 'Packet');
                $detail .= ' — ' . (string) ($file['status'] ?? 'received');
                if (!empty($file['reason'])) {
                    $detail .= ': ' . (string) $file['reason'];
                }
                $details[] = $detail;
            }
            $sent_count = count(array_filter($sent, static function ($file): bool {
                return is_array($file) && (string) ($file['status'] ?? '') === 'sent';
            }));
            if ($sent_count > 0) {
                $message .= ' ' . sprintf(
                    /* translators: %d is the number of outbound packets acknowledged by the peer. */
                    __('Sent %d queued packet(s) to the node.', 'anything-goes-bbs'),
                    $sent_count
                );
            }
            set_transient('cm_fido_poll_notice_' . (int) get_current_user_id(), [
                'success' => true,
                'message' => $message,
                'details' => $details,
            ], MINUTE_IN_SECONDS);
        } catch (Throwable $error) {
            set_transient('cm_fido_poll_notice_' . (int) get_current_user_id(), [
                'success' => false,
                /* translators: BinkP poll error message. */
                'message' => sprintf(__('BinkP poll failed: %s', 'anything-goes-bbs'), sanitize_text_field($error->getMessage())),
                'details' => [],
            ], MINUTE_IN_SECONDS);
        }
        wp_safe_redirect(self::card_url('nodelist-poll'));
        exit;
    }

}

