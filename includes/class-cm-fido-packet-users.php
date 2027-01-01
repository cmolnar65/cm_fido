<?php
/**
 * Packet user profiles, callsign claims, and administrator approval.
 *
 * @package CM_FIDO
 */
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_Packet_Users
{
    private const DB_VERSION = '3';
    private const DB_VERSION_OPTION = 'cm_fido_packet_users_db_version';
    private const ROUTE_VERSION = '3';
    private const ROUTE_VERSION_OPTION = 'cm_fido_packet_users_route_version';
    private const ROUTE = 'packet-profile';

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes'], 1);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('init', [self::class, 'maybe_install'], 0);
        add_action('template_redirect', [self::class, 'dispatch_route'], 3);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 100);
        add_action('admin_menu', [self::class, 'add_admin_menu']);
        add_action('admin_post_cm_fido_packet_profile_save', [self::class, 'save_profile']);
        add_action('admin_post_cm_fido_packet_personal_delete', [self::class, 'delete_personal']);
        add_action('admin_post_cm_fido_packet_personal_send', [self::class, 'send_personal']);
        add_action('admin_post_cm_fido_isp_attachment', [self::class, 'download_isp_attachment']);
        add_action('admin_post_cm_fido_packet_user_approve', [self::class, 'approve_profile']);
        add_action('admin_post_cm_fido_packet_user_reject', [self::class, 'reject_profile']);
        add_action('admin_post_cm_fido_packet_user_flags', [self::class, 'save_admin_flags']);
    }

    public static function activate(): void
    {
        self::install_tables();
        self::register_routes();
        flush_rewrite_rules(false);
        update_option(self::ROUTE_VERSION_OPTION, self::ROUTE_VERSION, false);
    }

    public static function maybe_install(): void
    {
        if (!CM_FIDO_Schema::current(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            self::install_tables();
        }
        if (get_option(self::ROUTE_VERSION_OPTION) !== self::ROUTE_VERSION) {
            self::register_routes();
            flush_rewrite_rules(false);
            update_option(self::ROUTE_VERSION_OPTION, self::ROUTE_VERSION, false);
        }
    }

    private static function profiles_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_users';
    }

    private static function callsigns_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_callsigns';
    }

    /**
     * Resolve a packet Personal recipient to the account holding that exact
     * base-callsign claim. Pending claims are assigned but remain hidden.
     *
     * @return array{user_id:int,callsign:string,status:string}
     */
    public static function resolve_personal_recipient(string $call): array
    {
        global $wpdb;
        $call = self::clean_call($call);
        if ($call === '') {
            return ['user_id' => 0, 'callsign' => '', 'status' => 'unmapped'];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $claim = $wpdb->get_row($wpdb->prepare(
            'SELECT user_id, callsign, claim_status FROM %i WHERE callsign_key=%s LIMIT 1',
            self::callsigns_table(), $call
        ));
        if (!is_object($claim)) {
            return ['user_id' => 0, 'callsign' => $call, 'status' => 'unmapped'];
        }

        $profile = self::profile_for_user((int) $claim->user_id);
        $approved = (string) $claim->claim_status === 'active'
            && is_object($profile)
            && (string) $profile->approval_status === 'approved';

        return [
            'user_id' => (int) $claim->user_id,
            'callsign' => (string) $claim->callsign,
            'status' => $approved ? 'approved' : 'pending',
        ];
    }

    /** A packet identity is a separate owner namespace. Never use zero as a mailbox. */
    public static function packetRecipient(string $address): array
    {
        $call = strtoupper(trim($address));
        if (preg_match('/^([A-Z0-9]{1,10})(?:@[A-Z0-9.#-]+)?$/D', $call, $parts)) {
            $call = $parts[1];
        }
        $recipient = self::resolve_personal_recipient($call);
        if (!$recipient['user_id'] && isset($parts[1]) && class_exists('CM_FIDO_BPQ_Import')) {
            $identity = CM_FIDO_BPQ_Import::find_identity($call);
            if ($identity && $identity->callsign === $call && CM_FIDO_Terminal_Callers::packetSender((int)$identity->id)) {
                $recipient['packet_id'] = (int)$identity->id;
                $recipient['status'] = 'approved';
            }
        }
        return $recipient;
    }

    /** Return the approved packet identity and profile for an account. */
    public static function approved_sender_for_user(int $user_id): ?array
    {
        $profile = self::profile_for_user($user_id);
        if (!$profile || (string) $profile->approval_status !== 'approved' || (string) $profile->callsign === ''
            || !CM_FIDO_Terminal_Callers::verified($user_id)) {
            return null;
        }
        $mapping = self::resolve_personal_recipient((string) $profile->callsign);
        if ((int) ($mapping['user_id'] ?? 0) !== $user_id || (string) ($mapping['status'] ?? '') !== 'approved') {
            return null;
        }
        return ['profile' => $profile, 'callsign' => (string) $mapping['callsign']];
    }

    private static function install_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $profiles = self::profiles_table();
        $callsigns = self::callsigns_table();

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$profiles} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            callsign varchar(128) NOT NULL DEFAULT '',
            requested_callsign varchar(128) NOT NULL DEFAULT '',
            full_name varchar(128) NOT NULL DEFAULT '',
            city_state varchar(128) NOT NULL DEFAULT '',
            postal_code varchar(32) NOT NULL DEFAULT '',
            home_bbs varchar(128) NOT NULL DEFAULT '',
            qra varchar(16) NOT NULL DEFAULT '',
            approval_status varchar(16) NOT NULL DEFAULT 'pending',
            expert tinyint(1) unsigned NOT NULL DEFAULT 0,
            hold_messages tinyint(1) unsigned NOT NULL DEFAULT 0,
            permit_email tinyint(1) unsigned NOT NULL DEFAULT 0,
            allow_sending_bulls tinyint(1) unsigned NOT NULL DEFAULT 0,
            bbs_user tinyint(1) unsigned NOT NULL DEFAULT 0,
            pms_user tinyint(1) unsigned NOT NULL DEFAULT 0,
            sysop_user tinyint(1) unsigned NOT NULL DEFAULT 0,
            excluded tinyint(1) unsigned NOT NULL DEFAULT 0,
            include_sysop_msgs_lm tinyint(1) unsigned NOT NULL DEFAULT 0,
            redirect_to_rms tinyint(1) unsigned NOT NULL DEFAULT 0,
            send_aprs_mail_for_ssid tinyint(1) unsigned NOT NULL DEFAULT 0,
            aprs_mail_for_ssid varchar(2) NOT NULL DEFAULT '',
            rms_express_user tinyint(1) unsigned NOT NULL DEFAULT 0,
            ssid_1 varchar(2) NOT NULL DEFAULT '',
            ssid_2 varchar(2) NOT NULL DEFAULT '',
            ssid_3 varchar(2) NOT NULL DEFAULT '',
            ssid_4 varchar(2) NOT NULL DEFAULT '',
            dont_add_winlink tinyint(1) unsigned NOT NULL DEFAULT 0,
            nts_mps tinyint(1) unsigned NOT NULL DEFAULT 0,
            connects_in bigint(20) unsigned NOT NULL DEFAULT 0,
            connects_out bigint(20) unsigned NOT NULL DEFAULT 0,
            messages_in bigint(20) unsigned NOT NULL DEFAULT 0,
            messages_out bigint(20) unsigned NOT NULL DEFAULT 0,
            rejects_in bigint(20) unsigned NOT NULL DEFAULT 0,
            rejects_out bigint(20) unsigned NOT NULL DEFAULT 0,
            bytes_in bigint(20) unsigned NOT NULL DEFAULT 0,
            bytes_out bigint(20) unsigned NOT NULL DEFAULT 0,
            last_connect_at datetime NULL,
            last_listed bigint(20) unsigned NOT NULL DEFAULT 0,
            submitted_at datetime NULL,
            approved_at datetime NULL,
            approved_by bigint(20) unsigned NULL,
            rejected_at datetime NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id),
            KEY approval_status (approval_status),
            KEY callsign (callsign),
            KEY requested_callsign (requested_callsign)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$callsigns} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            callsign varchar(128) NOT NULL,
            callsign_key varchar(128) NOT NULL,
            claim_status varchar(16) NOT NULL DEFAULT 'pending',
            claim_reason varchar(32) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY callsign_key (callsign_key),
            UNIQUE KEY user_status (user_id,claim_status),
            KEY claim_status (claim_status)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        CM_FIDO_Schema::mark(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    public static function register_routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/packet/profile/?$', 'index.php?cm_fido_packet_profile=1');
        CM_FIDO_BBS_URL::addRule('/packet/personal/compose/?$', 'index.php?cm_fido_route=packet-personal-compose');
        CM_FIDO_BBS_URL::addRule('/packet/personal/([0-9]+)/?$', 'index.php?cm_fido_route=packet-personal-message&cm_fido_packet_personal_id=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/packet/personal/?$', 'index.php?cm_fido_route=packet-personal');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = 'cm_fido_packet_profile';
        $vars[] = 'cm_fido_packet_personal_id';
        return $vars;
    }

    public static function enqueue_assets(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!get_query_var('cm_fido_packet_profile') && !in_array($route, ['packet-personal', 'packet-personal-message', 'packet-personal-compose'], true)) {
            return;
        }
        $path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        $version = is_file($path) ? (string) filemtime($path) : CM_FIDO_VERSION;
        wp_enqueue_style('cm-fido-netmail', CM_FIDO_URL . 'assets/cm-fido-netmail.css', [], $version);
        if ($route === 'packet-personal-compose') {
            $asset = 'assets/cm-fido-packet-white-pages.js';
            $script_version = is_file(CM_FIDO_DIR . $asset) ? (string) filemtime(CM_FIDO_DIR . $asset) : CM_FIDO_VERSION;
            wp_enqueue_script('cm-fido-packet-white-pages', CM_FIDO_URL . $asset, [], $script_version, true);
        }
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (in_array($route, ['packet-personal', 'packet-personal-message', 'packet-personal-compose'], true)) {
            if (!is_user_logged_in()) {
                auth_redirect();
            }
            $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
            if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
                status_header(404);
                nocache_headers();
                CM_FIDO_Page_Layout::header();
                echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content"><section class="cm-fido-packet-pages"><h1>' . esc_html__('Packet station unavailable', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Amateur Radio Packet Mail is currently disabled.', 'anything-goes-bbs') . '</p></section></div></main>';
                CM_FIDO_Page_Layout::footer();
                exit;
            }
            $show_all_personal = current_user_can('manage_options')
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
                && sanitize_key(wp_unslash($_GET['view'] ?? '')) === 'all';
            $message = $route === 'packet-personal-message'
                ? self::personal_message_for_user(absint(get_query_var('cm_fido_packet_personal_id')), get_current_user_id(), $show_all_personal)
                : null;
            if ($message && self::owns_personal_message($message, get_current_user_id())) {
                self::mark_personal_read(get_current_user_id(), (int) $message->id);
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The URL value only selects a read-only mailbox view.
            $show_all_outgoing = current_user_can('manage_options') && ($_GET['outbox_view'] ?? '') === 'all';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
            $outgoing_page = max(1, absint($_GET['outbox_page'] ?? 1));
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
            $show_outgoing_message = $route === 'packet-personal' && isset($_GET['outgoing']);
            if ($show_outgoing_message) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
                $outgoing_id = is_scalar($_GET['outgoing']) ? absint($_GET['outgoing']) : 0;
                $message = self::outgoing_personal_message($outgoing_id, $show_all_outgoing);
            }
            $show_message = $route === 'packet-personal-message' || $show_outgoing_message;
            status_header($show_message && !$message ? 404 : 200);
            nocache_headers();
            CM_FIDO_Page_Layout::header();
            if ($route === 'packet-personal-message') {
                self::render_personal_message($message, $show_all_personal);
            } elseif ($route === 'packet-personal-compose') {
                self::render_personal_compose();
            } elseif ($show_outgoing_message) {
                self::render_outgoing_personal_message($message, $show_all_personal, $show_all_outgoing, $outgoing_page);
            } else {
                self::render_personal_inbox($show_all_personal, $show_all_outgoing, $outgoing_page);
            }
            CM_FIDO_Page_Layout::footer();
            exit;
        }

        if (!get_query_var('cm_fido_packet_profile')) {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
            status_header(404);
            nocache_headers();
            CM_FIDO_Page_Layout::header();
            echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content"><section class="cm-fido-packet-pages"><h1>' . esc_html__('Packet station unavailable', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Amateur Radio Packet Mail is currently disabled.', 'anything-goes-bbs') . '</p></section></div></main>';
            CM_FIDO_Page_Layout::footer();
            exit;
        }
        status_header(200);
        nocache_headers();
        CM_FIDO_Page_Layout::header();
        self::render_profile();
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function personal_message_for_user(int $message_id, int $user_id, bool $include_admin_all = false): ?object
    {
        global $wpdb;
        if ($include_admin_all && current_user_can('manage_options')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE id=%d AND message_type=%s LIMIT 1',
                CM_FIDO_Packet_Bulletins::deferred_table(), $message_id, 'P'
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE id=%d AND message_type=%s AND recipient_user_id=%d AND recipient_status=%s LIMIT 1',
                CM_FIDO_Packet_Bulletins::deferred_table(), $message_id, 'P', $user_id, 'approved'
            ));
        }
        if ($row && !$include_admin_all && class_exists('CM_FIDO_Mail_Policy')) {
            $mode=!empty($row->js8_port)?'JS8':(CM_FIDO_ISP_Mail::is_import($row)?'Internet':'Packet');
            if (!CM_FIDO_Mail_Policy::allows('receive',$user_id,$mode,(int)(($row->js8_port??0)?:($row->mail_port??0)))) return null;
        }
        return is_object($row) && !get_user_meta($user_id, '_cm_fido_personal_deleted_' . $message_id, true) ? $row : null;
    }

    private static function owns_personal_message(object $message, int $user_id): bool
    {
        return $user_id > 0 && (int) $message->recipient_user_id === $user_id
            && $message->recipient_status === 'approved';
    }

    public static function mark_personal_read(int $user_id, int $message_id): bool
    {
        $key = '_cm_fido_personal_read_' . $message_id;
        return (bool) (update_user_meta($user_id, $key, 1) || get_user_meta($user_id, $key, true));
    }

    /** Mailbox state belongs to the recipient. Keep the stored packet and its BID. */
    public static function without_personal_flag(int $user_id, string $flag): string
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        return $wpdb->prepare(
            "NOT EXISTS (SELECT 1 FROM %i AS mailbox_state
                WHERE mailbox_state.user_id=%d AND mailbox_state.meta_key=CONCAT(%s, %i.id))",
            $wpdb->usermeta, $user_id, '_cm_fido_personal_' . $flag . '_', $table
        );
    }

    public static function delete_personal(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Check the server request method by exact comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        $message_id = absint($_POST['message_id'] ?? 0);
        check_admin_referer('cm_fido_packet_personal_delete_' . $message_id);

        $user_id = get_current_user_id();
        $message = self::personal_message_for_user($message_id, $user_id);
        if (!$message || !self::owns_personal_message($message, $user_id)) {
            wp_die(esc_html__('That Personal Mail message is not available.', 'anything-goes-bbs'), '', ['response' => 404]);
        }

        $deleted_key = '_cm_fido_personal_deleted_' . $message_id;
        if (!update_user_meta($user_id, $deleted_key, 1) && !get_user_meta($user_id, $deleted_key, true)) {
            wp_die(esc_html__('Could not delete the message. Please try again.', 'anything-goes-bbs'), '', ['response' => 500]);
        }

        $url = CM_FIDO_BBS_URL::url('packet/personal/');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the exact supported form value.
        if (($_POST['from_message'] ?? '') === '1') {
            global $wpdb;
            $table = CM_FIDO_Packet_Bulletins::deferred_table();
            $visible = self::without_personal_flag($user_id, 'deleted');
            $unread = self::without_personal_flag($user_id, 'read');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $next_id = (int) $wpdb->get_var($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
                "SELECT id FROM %i WHERE message_type=%s AND recipient_user_id=%d AND recipient_status=%s
                 AND id<>%d AND {$visible} AND {$unread} ORDER BY received_at DESC,id DESC LIMIT 1",
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $table, 'P', $user_id, 'approved', $message_id
            ));
            if ($next_id > 0) {
                wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/personal/' . $next_id . '/'), 303);
                exit;
            }
        } elseif (absint($_POST['paged'] ?? 1) > 1) {
            $url = add_query_arg('paged', absint($_POST['paged']), $url);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the exact supported form value.
        if (current_user_can('manage_options') && ($_POST['view'] ?? '') === 'all') {
            $url = add_query_arg('view', 'all', $url);
        }
        wp_safe_redirect($url, 303);
        exit;
    }

    private static function render_personal_delete(int $message_id, bool $from_message, bool $show_all, int $page = 1): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="cm_fido_packet_personal_delete">';
        echo '<input type="hidden" name="message_id" value="' . esc_attr((string) $message_id) . '">';
        echo '<input type="hidden" name="from_message" value="' . ($from_message ? '1' : '0') . '">';
        echo '<input type="hidden" name="paged" value="' . esc_attr((string) $page) . '">';
        if ($show_all) {
            echo '<input type="hidden" name="view" value="all">';
        }
        wp_nonce_field('cm_fido_packet_personal_delete_' . $message_id, '_wpnonce', false);
        echo '<button type="submit" class="cm-fido-mail-button">' . esc_html__('Delete message', 'anything-goes-bbs') . '</button></form>';
    }

    private static function display_personal_subject(string $subject): string
    {
        // Older classic FBB imports could store the first routing line as the title.
        return $subject === '' || preg_match('/^R:\d{6}\/\d{4}/i', $subject)
            ? __('(no subject)', 'anything-goes-bbs')
            : $subject;
    }

    public static function personal_message_body(string $raw_message): string
    {
        $separator = strpos($raw_message, "\r\n\r\n");
        $separator_length = 4;
        if ($separator === false) {
            $separator = strpos($raw_message, "\n\n");
            $separator_length = 2;
        }
        return $separator === false ? $raw_message : substr($raw_message, $separator + $separator_length);
    }

    /** Resolve a terminal identity without changing WordPress's global current user. */
    public static function terminal_profile(int $user_id): ?object
    {
        if ($user_id < 1 || !get_userdata($user_id) || !user_can($user_id, 'read')) {
            return null;
        }
        $approved = self::approved_sender_for_user($user_id);
        $profile = $approved['profile'] ?? null;
        return $profile && empty($profile->excluded) ? $profile : null;
    }

    public static function terminal_profile_field(int $user, string $field, string $value): string
    {
        $profile = self::terminal_profile($user);
        if (!$profile) {
            return 'Sign in as an approved packet caller.';
        }
        $fields = [
            'NAME' => ['full_name', 128],
            'QTH' => ['city_state', 128],
            'ZIP' => ['postal_code', 20],
            'HOMEBBS' => ['home_bbs', 128],
        ];
        [$column, $limit] = $fields[$field];
        if ($value === '') {
            return $field . ': ' . ($profile->$column ?: '(unset)');
        }
        $value = sanitize_text_field($value);
        if ($field === 'HOMEBBS') {
            $value = strtoupper($value);
        }
        if ($value === '' || strlen($value) > $limit) {
            return "Enter a value of up to $limit bytes.";
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->update(self::profiles_table(), [
            $column => $value, 'updated_at' => current_time('mysql', true),
        ], ['user_id' => $user]) === false ? 'Could not update your packet profile.' : "$field: $value";
    }

    /** Check the live identity before every operation, including stale session and QWK references. */
    public static function nativeOwner(int $caller, ?int $radioPort = null): string
    {
        global $wpdb;
        if ($caller < 1 || !CM_FIDO_Terminal_Callers::packetSender($caller)) return '0=1';
        $access = '';
        $policy = CM_FIDO_Mail_Policy::settings();
        foreach (['Packet','Internet','JS8'] as $mode) {
            if ($radioPort !== null && (!CM_FIDO_Mail_Policy::allows('pickup',0,$mode,$radioPort,$policy,$caller)
                || ($mode === 'Internet' && !CM_FIDO_Mail_Policy::allows('internet_rf',0,'Packet',$radioPort,$policy,$caller)))) {
                $access .= ' AND ' . CM_FIDO_Mailbox::PACKET_INBOX_MODE . $wpdb->prepare('<>%s', $mode);
                continue;
            }
            $default = CM_FIDO_Mail_Policy::allows('receive',0,$mode,0,$policy,$caller);
            $exceptions = [];
            foreach ($policy['rules'] ?? [] as $scope=>$rules) {
                if (preg_match('/^port:([1-9][0-9]*)$/D',$scope,$m)
                    && CM_FIDO_Mail_Policy::allows('receive',0,$mode,(int)$m[1],$policy,$caller) !== $default) {
                    $exceptions[] = (int)$m[1];
                }
            }
            if ($default && !$exceptions) continue;
            $access .= ' AND (' . CM_FIDO_Mailbox::PACKET_INBOX_MODE . $wpdb->prepare('<>%s', $mode);
            if ($exceptions) {
                $access .= ' OR IF(js8_port>0,js8_port,mail_port) '.($default ? 'NOT ' : '').'IN ('.implode(',',$exceptions).')';
            }
            $access .= ')';
        }
        return $wpdb->prepare("message_type='P' AND recipient_packet_id=%d
            AND recipient_user_id IS NULL AND recipient_status='approved'", $caller) . $access;
    }

    public static function nativeRows(int $caller, int $first, int $last, bool $oldest, bool $unread, int $limit = 50, ?int $radioPort = null): array
    {
        global $wpdb;
        $where = self::nativeOwner($caller,$radioPort);
        $order = $oldest ? 'ASC' : 'DESC';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live owner predicate and fixed ASC or DESC ordering.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply live packet ownership and per-port policy to current mailbox rows. SQL fragments are prepared or selected from fixed clauses.
        return (array)$wpdb->get_results($wpdb->prepare(
            "SELECT id,from_field,subject,received_at AS sent_at,packet_read=0 AS unread FROM %i
             WHERE $where AND packet_deleted=0 AND id BETWEEN %d AND %d AND packet_read<=%d
             ORDER BY id $order LIMIT %d", CM_FIDO_Packet_Bulletins::deferred_table(),
             $first, $last, (int)!$unread, $limit));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function nativeMessage(int $caller, int $id): ?object
    {
        global $wpdb;
        $where = self::nativeOwner($caller);
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Apply live packet ownership and per-port policy to current mailbox rows. SQL fragments are prepared or selected from fixed clauses.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE $where AND packet_deleted=0 AND id=%d",
            CM_FIDO_Packet_Bulletins::deferred_table(), $id));
    }

    public static function nativeCanReply(int $caller, int $id): bool
    {
        $row = self::nativeMessage($caller,$id);
        if (!$row) return false;
        $mode = $row->js8_port ? 'JS8' : (CM_FIDO_ISP_Mail::is_import($row) ? 'Internet' : 'Packet');
        return CM_FIDO_Mail_Policy::allows('reply',0,$mode,(int)($row->js8_port ?: $row->mail_port),null,$caller);
    }

    public static function nativeRead(int $caller, int $id): bool
    {
        global $wpdb;
        $where = self::nativeOwner($caller);
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Apply live packet ownership and per-port policy to current mailbox rows. SQL fragments are prepared or selected from fixed clauses.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET packet_read=1 WHERE $where AND packet_deleted=0 AND id=%d",
            CM_FIDO_Packet_Bulletins::deferred_table(), $id)) !== false && self::nativeMessage($caller, $id) !== null;
    }

    public static function nativeDeleted(int $caller, int $id): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply live packet ownership and per-port policy to current mailbox rows.
        return (int)$wpdb->get_var($wpdb->prepare('SELECT packet_deleted FROM %i WHERE recipient_packet_id=%d AND id=%d',
            CM_FIDO_Packet_Bulletins::deferred_table(), $caller, $id));
    }

    public static function nativeTrash(int $caller, int $id, bool $restore = false): int
    {
        global $wpdb;
        $where = self::nativeOwner($caller);
        $where .= $id > 0 ? $wpdb->prepare(' AND id=%d', $id) : ' AND packet_read=1';
        $where .= $restore ? ' AND packet_deleted>0' : ' AND packet_deleted=0';
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Apply live packet ownership and per-port policy to current mailbox rows. SQL fragments are prepared or selected from fixed clauses.
        return (int)$wpdb->query($wpdb->prepare("UPDATE %i SET packet_deleted=%d WHERE $where",
            CM_FIDO_Packet_Bulletins::deferred_table(), $restore ? 0 : time()));
    }

    public static function terminal_kill_personal(int $user, string $argument, bool $readMessages, int $caller = 0): string
    {
        if (!$caller && !self::terminal_profile($user)) {
            return 'Sign in as an approved packet caller.';
        }
        if (!$readMessages) {
            if (!ctype_digit($argument) || (int) $argument < 1) {
                return 'Use K message-number.';
            }
            $id = (int) $argument;
            return ($caller ? self::nativeTrash($caller, $id) : self::pop_delete($user, $id)) ? "Personal message #$id deleted." : 'Personal message unavailable.';
        }
        if ($argument !== '') {
            return 'Use KM to delete your read personal mail.';
        }
        if ($caller) return 'Read personal messages deleted: ' . self::nativeTrash($caller, 0) . '.';
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $visible = self::without_personal_flag($user, 'deleted');
        $read = self::without_personal_flag($user, 'read');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $ids = $wpdb->get_col($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id FROM %i WHERE message_type='P' AND recipient_user_id=%d
             AND recipient_status='approved' AND $visible AND NOT ($read)", $table, $user
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
        $deleted = 0;
        foreach ((array) $ids as $id) {
            $deleted += (int) self::pop_delete($user, (int) $id);
        }
        return "Read personal messages deleted: $deleted.";
    }

    public static function terminal_personal_inbox(int $user_id, bool $oldest_first, int $first = 1, int $last = PHP_INT_MAX): array
    {
        if (!self::terminal_profile($user_id)) {
            return [];
        }
        global $wpdb;
        $order = $oldest_first ? 'ASC' : 'DESC';
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $visible = self::without_personal_flag($user_id, 'deleted');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id,from_field,subject FROM %i WHERE message_type=%s AND recipient_user_id=%d AND recipient_status=%s AND id BETWEEN %d AND %d AND {$visible} ORDER BY received_at {$order},id {$order} LIMIT 50",
            $table, 'P', $user_id, 'approved', $first, $last
        ));
    }

    public static function terminal_reader_rows(int $user, int $before, bool $unread): array
    {
        if (!self::terminal_profile($user)) {
            return [];
        }
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $visible = self::without_personal_flag($user, 'deleted');
        $isUnread = self::without_personal_flag($user, 'read');
        $filter = $unread ? " AND {$isUnread}" : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id,from_field,subject,received_at AS sent_at,{$isUnread} AS unread
             FROM %i WHERE message_type='P' AND recipient_user_id=%d AND recipient_status='approved'
             AND id<%d AND {$visible}{$filter} ORDER BY id DESC LIMIT 51", $table, $user, $before
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
    }

    public static function terminal_reader_message(int $user, int $id, int $caller = 0): ?object
    {
        $row = $caller ? self::nativeMessage($caller, $id) : (self::terminal_profile($user) ? self::personal_message_for_user($id, $user) : null);
        if ($row) {
            if ($caller) self::nativeRead($caller, $id);
            else self::mark_personal_read($user, $id);
            $row->body = self::personal_message_body((string) $row->raw_message) . CM_FIDO_ISP_Mail::attachment_notice($row);
            $row->subject = self::display_personal_subject((string) $row->subject);
            $row->sent_at = $row->received_at;
        }
        return $row;
    }

    public static function terminal_personal_message(int $user_id, int $message_id): array
    {
        $message = self::terminal_profile($user_id) ? self::personal_message_for_user($message_id, $user_id) : null;
        if ($message) {
            self::mark_personal_read($user_id, $message_id);
        }
        return $message ? [
            'subject' => self::display_personal_subject((string) $message->subject),
            'body' => self::personal_message_body((string) $message->raw_message) . CM_FIDO_ISP_Mail::attachment_notice($message),
            'from' => (string) $message->from_field,
            'isp' => CM_FIDO_ISP_Mail::is_import($message),
        ] : [];
    }

    /** QWK reads must not advance online read state before transfer confirmation. */
    public static function offline_personal_batch(int $user, int $after, int $caller = 0): ?array
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        if ($caller) {
            $where = self::nativeOwner($caller) . ' AND packet_deleted=0 AND packet_read=0';
        } else {
            if (!self::terminal_profile($user)) return [];
            $where = $wpdb->prepare("message_type='P' AND recipient_user_id=%d AND recipient_status='approved'", $user)
                . ' AND ' . self::without_personal_flag($user, 'deleted')
                . ' AND ' . self::without_personal_flag($user, 'read');
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owner fragments use prepared IDs and fixed policy clauses.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply live packet ownership and per-port policy to current mailbox rows. SQL fragments are prepared or selected from fixed clauses.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,id AS message_number,from_field AS sender,to_field AS recipient,subject,
             LEFT(raw_message,131072) AS raw_message,received_at AS posted_at,0 AS reply_number
             FROM %i WHERE $where AND id>%d ORDER BY id LIMIT 32", $table, $after));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($wpdb->last_error !== '') {
            return null;
        }
        foreach ((array) $rows as $row) {
            $row->subject = self::display_personal_subject((string) $row->subject);
            $row->body = self::personal_message_body((string) $row->raw_message);
            $row->private = true;
            unset($row->raw_message);
        }
        return (array) $rows;
    }

    public static function offline_personal_visible(int $user, int $id): bool
    {
        if (!self::terminal_profile($user)) {
            return false;
        }
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Offline pickup must see the latest per-user read and deletion flags before confirming transfer.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE id=%d AND message_type='P' AND recipient_user_id=%d
             AND recipient_status='approved'
             AND NOT EXISTS (SELECT 1 FROM %i AS mailbox_state
                 WHERE mailbox_state.user_id=%d AND mailbox_state.meta_key=CONCAT(%s, %i.id))",
            $table, $id, $user,
            $wpdb->usermeta, $user, '_cm_fido_personal_deleted_', $table
        )) === $id && $id > 0;
    }

    /** A private reply is addressed to the original owned message's sender, never the REP header. */
    public static function offline_personal_reply(int $user, int $id, string $subject, string $body, int $caller = 0)
    {
        $row = $caller ? self::nativeMessage($caller, $id) : (self::offline_personal_visible($user, $id) ? self::personal_message_for_user($id, $user) : null);
        if (!$row || ($caller && !self::nativeCanReply($caller,$id))) {
            return new WP_Error('rep_private_parent', __('Reply to an available owned Personal Mail message.', 'anything-goes-bbs'));
        }
        if (CM_FIDO_ISP_Mail::is_import($row)) {
            $result = self::submit_personal($user, 'SMTP:' . trim((string) $row->from_field), '', $subject, $body, false, [], (bool)$caller, 0, $caller);
            return is_wp_error($result) ? $result : 'posted';
        }
        if (!empty($row->js8_port)) {
            if (str_starts_with((string) $row->bid_key, 'JS8GRP-')) {
                return new WP_Error('rep_private_group', __('Use the online reader for group JS8 messages.', 'anything-goes-bbs'));
            }
            $result = self::submit_personal($user, trim((string) $row->from_field) . '@JS8', '', $subject, $body, false, [], (bool)$caller, 0, $caller);
            return is_wp_error($result) ? $result : 'posted';
        }
        $sender = strtoupper(trim((string) $row->from_field));
        if (!preg_match('/^[A-Z0-9]{1,7}$/D', $sender)) {
            return new WP_Error('rep_private_sender', __('The original sender is not a valid Packet reply address.', 'anything-goes-bbs'));
        }
        $result = self::submit_personal($user, $sender, '', $subject, $body, false, [], (bool)$caller, 0, $caller);
        return is_wp_error($result) ? $result : 'posted';
    }

    /** POP3 uses the same owner and visibility rules as the web inbox. */
    public static function pop_ids(int $user_id): ?array
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $visible = self::without_personal_flag($user_id, 'deleted');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $ids = $wpdb->get_col($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id FROM %i WHERE message_type='P' AND recipient_user_id=%d
             AND recipient_status='approved' AND {$visible} ORDER BY id", $table, $user_id
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
        return $wpdb->last_error === '' ? array_map('intval', $ids) : null;
    }

    public static function pop_message(int $user_id, int $id): ?array
    {
        $row = self::personal_message_for_user($id, $user_id);
        return $row ? [
            'from' => (string) $row->from_field,
            'isp' => CM_FIDO_ISP_Mail::is_import($row),
            'subject' => self::display_personal_subject((string) $row->subject),
            'body' => self::personal_message_body((string) $row->raw_message),
            'received_at' => (string) $row->received_at,
            'attachments' => CM_FIDO_ISP_Mail::attachments($row),
        ] : null;
    }

    public static function pop_mark_read(int $user_id, int $id): void
    {
        self::mark_personal_read($user_id, $id);
    }

    public static function pop_delete(int $user_id, int $id): bool
    {
        if (!self::personal_message_for_user($id, $user_id)) {
            return (bool) get_user_meta($user_id, '_cm_fido_personal_deleted_' . $id, true);
        }
        $key = '_cm_fido_personal_deleted_' . $id;
        return (bool) (update_user_meta($user_id, $key, 1) || get_user_meta($user_id, $key, true));
    }

    private static function personal_received_date(string $received_at): string
    {
        if ($received_at === '' || strtotime($received_at . ' UTC') === false) {
            return $received_at;
        }
        return get_date_from_gmt($received_at, get_option('date_format') . ' ' . get_option('time_format'));
    }

    public static function personal_inbox_where(int $user_id, bool $show_all): string
    {
        global $wpdb;
        $where = $show_all
            ? $wpdb->prepare('message_type=%s', 'P')
            : $wpdb->prepare('message_type=%s AND recipient_user_id=%d AND recipient_status=%s', 'P', $user_id, 'approved');
        $where .= ' AND ' . self::without_personal_flag($user_id, 'deleted');
        return $where;
    }

    private static function render_personal_inbox(bool $show_all, bool $show_all_outgoing, int $outgoing_page): void
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $user_id = get_current_user_id();
        $per_page = 50;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
        $page = max(1, absint($_GET['paged'] ?? 1));
        $show_all = $show_all && current_user_can('manage_options');
        $where = self::personal_inbox_where($user_id, $show_all);
        echo '<main class="cm-fido-netmail cm-fido-packet-personal cm-fido-mailbox">';
        echo '<a href="' . esc_url(CM_FIDO_Menu_Standard::url('mailbox')) . '">← ' . esc_html__('Combined Inbox', 'anything-goes-bbs') . '</a><h1>' . esc_html($show_all ? __('All Personal Messages', 'anything-goes-bbs') : __('Personal Mail', 'anything-goes-bbs')) . '</h1><p>' . esc_html($show_all
            ? __('Administrator review of all received Personal messages, including unmapped or pending messages. NTS messages remain private and are not shown here.', 'anything-goes-bbs')
            : __('Private packet messages addressed to your approved callsign.', 'anything-goes-bbs')) . '</p>';
        $view_url = CM_FIDO_BBS_URL::url('packet/personal/');
        echo '<nav aria-label="Personal Mail"><a class="cm-fido-mail-button" ' . (!$show_all ? 'aria-current="page" ' : '')
            . 'href="' . esc_url($view_url) . '">' . esc_html__('My Personal Mail', 'anything-goes-bbs') . '</a>';
        if (current_user_can('manage_options')) {
            echo '<a class="cm-fido-mail-button" ' . ($show_all ? 'aria-current="page" ' : '')
                . 'href="' . esc_url(add_query_arg('view', 'all', $view_url)) . '">' . esc_html__('All Personal Messages', 'anything-goes-bbs') . '</a>';
        }
        $sender = self::approved_sender_for_user($user_id);
        if ($sender && self::canCompose($sender,$user_id)) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/personal/compose/')) . '">' . esc_html__('Compose Personal Mail', 'anything-goes-bbs') . '</a>';
        }
        echo '</nav>';
        if (!$sender || !self::canCompose($sender,$user_id)) {
            echo '<p class="cm-fido-compose-context">' . esc_html__('To send packet Personal Mail, complete your packet profile and wait for administrator approval.', 'anything-goes-bbs') . ' <a href="' . esc_url(CM_FIDO_BBS_URL::url('packet/profile/')) . '">' . esc_html__('Packet profile', 'anything-goes-bbs') . '</a></p>';
        }
        $hidden = [];
        if ($show_all) $hidden['view'] = 'all';
        if ($show_all_outgoing) $hidden['outbox_view'] = 'all';
        if ($outgoing_page > 1) $hidden['outbox_page'] = $outgoing_page;
        [$filter, $direction, $params] = CM_FIDO_Mailbox_UI::inboxFilters(true, $hidden);
        $where .= $filter;
        $mode = CM_FIDO_Mailbox::PACKET_INBOX_MODE;
        $port = CM_FIDO_Packet_Bulletins::mailboxPortColumn() ? 'mail_port' : '0';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Mailbox predicates are prepared or selected from fixed SQL clauses. Use the prepared plugin query against current database state.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$where}", $table));
        $pages = max(1, (int) ceil($total / $per_page));
        $page = min($page, $pages);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id,{$mode} AS mail_mode,IF(js8_port>0,js8_port,{$port}) AS port,source_map_peer,state,from_field,to_field,subject,message_date,received_at,recipient_user_id,recipient_packet_id,recipient_status FROM %i WHERE {$where} ORDER BY received_at {$direction},id {$direction} LIMIT %d OFFSET %d",
            $table, $per_page, ($page - 1) * $per_page
        ));
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No Personal Mail is available in your inbox.', 'anything-goes-bbs') . '</div>';
        } else {
            $items = [];
            foreach ($rows as $row) {
                $subject = self::display_personal_subject((string) $row->subject);
                $id = (int)$row->id;
                $url = CM_FIDO_Mailbox_UI::inboxItemUrl(true, $id, $params + $hidden + ['paged'=>$page]);
                /* translators: %s: packet message recipient. */
                $summary = sprintf(__('To %s', 'anything-goes-bbs'), (string) $row->to_field);
                if (!empty($row->message_date)) $summary .= ' · ' . $row->message_date;
                if ($show_all) {
                    $recipient_id = (int) ($row->recipient_user_id ?? 0);
                    $recipient = $recipient_id > 0 ? get_userdata($recipient_id) : false;
                    $mapping = $recipient ? $recipient->user_login : ($row->recipient_packet_id ? 'Terminal #'.$row->recipient_packet_id : __('Unmapped', 'anything-goes-bbs'));
                    $status = (string) ($row->recipient_status ?? 'unmapped');
                    /* translators: 1: account mapping. 2: mapping status. */
                    $summary .= ' · ' . sprintf(__('Account: %1$s (%2$s)', 'anything-goes-bbs'), $mapping, $status);
                }
                $owned = self::owns_personal_message($row, $user_id);
                $items[] = [
                    'id'=>$id, 'key'=>'ip'.$id, 'mode'=>$row->mail_mode, 'port'=>(int)$row->port,
                    'route'=>(string)$row->source_map_peer, 'peer'=>$row->from_field, 'url'=>$url,
                    'subject'=>$subject, 'stamp'=>$row->received_at, 'status'=>$row->state,
                    'detail'=>$summary, 'owned'=>$owned,
                    'seen'=>!$owned || get_user_meta($user_id, '_cm_fido_personal_read_'.$id, true),
                ];
            }
            CM_FIDO_Mailbox_UI::renderTable($items, false, static function (array $item) use ($show_all, $page): void {
                if ($item['owned']) self::render_personal_delete($item['id'], false, $show_all, $page);
            });
            if ($pages > 1) {
                $base = add_query_arg($params + $hidden, $view_url);
                echo '<nav class="cm-fido-echo-message-navigation" aria-label="' . esc_attr__('Personal Mail pages', 'anything-goes-bbs') . '">';
                if ($page > 1) {
                    $newer_url = add_query_arg('paged', $page - 1, $base);
                    echo '<a class="cm-fido-mail-button" href="' . esc_url($newer_url) . '">' . esc_html__('Previous', 'anything-goes-bbs') . '</a>';
                }
                if ($page < $pages) {
                    $older_url = add_query_arg('paged', $page + 1, $base);
                    echo '<a class="cm-fido-mail-button" href="' . esc_url($older_url) . '">' . esc_html__('Next', 'anything-goes-bbs') . '</a>';
                }
                echo '</nav>';
            }
        }
        if ($sender && !$show_all) {
            CM_FIDO_JS8_Mail::renderPreference($user_id);
            CM_FIDO_JS8_Web::outbox($user_id);
        }
        self::render_personal_outbox($show_all, $show_all_outgoing, $outgoing_page);
        echo '</main>';
    }

    private static function outgoing_personal_scope(bool $show_all): string
    {
        global $wpdb;
        return $show_all && current_user_can('manage_options')
            ? "message_type='P'"
            : $wpdb->prepare("message_type='P' AND from_user_id=%d", get_current_user_id());
    }

    private static function outgoing_personal_message(int $message_id, bool $show_all): ?object
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::outgoing_table();
        $scope = self::outgoing_personal_scope($show_all);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT * FROM %i WHERE {$scope} AND id=%d LIMIT 1",
            $table, $message_id
        ));
    }

    private static function personal_outbox_url(bool $show_all_incoming, bool $show_all_outgoing, int $page = 1): string
    {
        $args = array_map('rawurlencode', CM_FIDO_Mailbox_UI::listParams(false) + CM_FIDO_Mailbox_UI::listParams(true));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only inbox pagination.
        if (isset($_GET['paged'])) $args['paged'] = max(1, absint($_GET['paged']));
        if ($show_all_incoming) {
            $args['view'] = 'all';
        }
        if ($show_all_outgoing) {
            $args['outbox_view'] = 'all';
        }
        if ($page > 1) {
            $args['outbox_page'] = $page;
        }
        return add_query_arg($args, CM_FIDO_BBS_URL::url('packet/personal/'));
    }

    private static function outgoing_personal_status(object $row): string
    {
        $labels = [
            'pending_mapping' => __('Awaiting recipient mapping', 'anything-goes-bbs'),
            'ready_local' => __('Queued for local delivery', 'anything-goes-bbs'),
            'awaiting_route' => __('Awaiting route', 'anything-goes-bbs'),
            'ready_route' => __('Queued for forwarding', 'anything-goes-bbs'),
            'in_transfer' => __('In transfer', 'anything-goes-bbs'),
            'deferred' => __('Deferred', 'anything-goes-bbs'),
            'held' => __('Held', 'anything-goes-bbs'),
            'sent' => __('Sent', 'anything-goes-bbs'),
            'failed' => __('Failed', 'anything-goes-bbs'),
        ];
        if ($row->state === 'sent' && $row->state_detail === 'js8_tx_completed') {
            return __('Sent via JS8 (delivery unconfirmed)', 'anything-goes-bbs');
        }
        if ($row->state === 'sent' && $row->state_detail === 'delivered_local') {
            return __('Delivered locally', 'anything-goes-bbs');
        }
        return $labels[$row->state] ?? (string) $row->state;
    }

    private static function render_personal_outbox(bool $show_all_incoming, bool $show_all, int $page): void
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::outgoing_table();
        $scope = self::outgoing_personal_scope($show_all);
        echo '<section class="cm-fido-outbox" id="packet-personal-outbox"><h2>' . esc_html__('Sent and queued messages', 'anything-goes-bbs') . '</h2>';
        if (current_user_can('manage_options')) {
            $switch_url = self::personal_outbox_url($show_all_incoming, !$show_all);
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url($switch_url . '#packet-personal-outbox') . '">'
                . esc_html($show_all ? __('My outgoing personal mail', 'anything-goes-bbs') : __('See all outgoing personal mail', 'anything-goes-bbs')) . '</a></p>';
        }
        $hidden = [];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only inbox pagination.
        if (isset($_GET['paged'])) $hidden['paged'] = max(1, absint($_GET['paged']));
        if ($show_all_incoming) $hidden['view'] = 'all';
        if ($show_all) $hidden['outbox_view'] = 'all';
        [$filter, $direction] = CM_FIDO_Mailbox_UI::outboxFilters(true, $hidden);
        $scope .= $filter;
        $port = CM_FIDO_Packet_Bulletins::mailboxPortColumn() ? 'mail_port' : '0';
        $per_page = 10;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Mailbox predicates are prepared or selected from fixed SQL clauses. Use the prepared plugin query against current database state.
        $pages = max(1, (int) ceil((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$scope}", $table)) / $per_page));
        $page = min($page, $pages);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Mailbox predicates are prepared or selected from fixed SQL clauses.
            "SELECT id,from_callsign,to_callsign,subject,state,state_detail,created_at,sent_at,bid_key,{$port} AS port,route_peer,route_target
             FROM %i WHERE {$scope} ORDER BY COALESCE(sent_at,created_at) {$direction},id {$direction} LIMIT %d OFFSET %d",
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $table, $per_page, ($page - 1) * $per_page
        ));
        $url = self::personal_outbox_url($show_all_incoming, $show_all, $page);
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No matching outgoing Personal Mail.', 'anything-goes-bbs') . '</div></section>';
            return;
        }
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'key'=>'sp'.$row->id, 'mode'=>str_starts_with((string)$row->bid_key, 'JS8-') ? 'JS8' : 'Packet',
                'port'=>(int)$row->port, 'via'=>$row->route_peer ?: $row->route_target,
                'peer'=>$row->to_callsign, 'subject'=>$row->subject,
                /* translators: %s: sender callsign. */
                'detail'=>$show_all ? sprintf(__('From %s', 'anything-goes-bbs'), $row->from_callsign) : '',
                'url'=>add_query_arg('outgoing', (int)$row->id, $url),
                'stamp'=>$row->sent_at ?: $row->created_at, 'seen'=>true,
                'status'=>$row->state, 'status_label'=>self::outgoing_personal_status($row),
            ];
        }
        CM_FIDO_Mailbox_UI::renderTable($items, true);
        if ($pages > 1) {
            echo '<nav class="cm-fido-echo-message-navigation" aria-label="' . esc_attr__('Outgoing Personal Mail pages', 'anything-goes-bbs') . '">';
            if ($page > 1) {
                $newer_url = self::personal_outbox_url($show_all_incoming, $show_all, $page - 1);
                echo '<a class="cm-fido-mail-button" href="' . esc_url($newer_url . '#packet-personal-outbox') . '">' . esc_html__('← Newer messages', 'anything-goes-bbs') . '</a>';
            }
            if ($page < $pages) {
                $older_url = self::personal_outbox_url($show_all_incoming, $show_all, $page + 1);
                echo '<a class="cm-fido-mail-button" href="' . esc_url($older_url . '#packet-personal-outbox') . '">' . esc_html__('Older messages →', 'anything-goes-bbs') . '</a>';
            }
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function render_outgoing_personal_message(?object $message, bool $show_all_incoming, bool $show_all, int $page): void
    {
        $url = self::personal_outbox_url($show_all_incoming, $show_all, $page);
        echo '<main class="cm-fido-netmail cm-fido-packet-personal"><a class="cm-fido-mail-back" href="'
            . esc_url($url . '#packet-personal-outbox') . '">← ' . esc_html__('Back to sent and queued messages', 'anything-goes-bbs') . '</a>';
        if (!$message) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That Personal Mail message is not available.', 'anything-goes-bbs') . '</div></main>';
            return;
        }
        $subject = $message->subject !== '' ? (string) $message->subject : __('(no subject)', 'anything-goes-bbs');
        echo '<article class="cm-fido-message-card"><header class="cm-fido-message-header"><div><p class="cm-fido-message-eyebrow">'
            . esc_html($message->state_detail === 'js8_tx_completed' ? __('Outgoing JS8 Personal Mail', 'anything-goes-bbs') : __('Outgoing packet Personal Mail', 'anything-goes-bbs')) . '</p><h1>' . esc_html($subject) . '</h1></div>';
        echo '<span class="cm-fido-mail-badge">' . esc_html(self::outgoing_personal_status($message)) . '</span></header>';
        $fields = [
            __('From', 'anything-goes-bbs') => (string) $message->from_callsign,
            __('To', 'anything-goes-bbs') => (string) $message->to_callsign,
            __('Home BBS', 'anything-goes-bbs') => (string) $message->route_target,
            __('Forwarding partner', 'anything-goes-bbs') => (string) $message->route_peer,
            __('Created', 'anything-goes-bbs') => self::personal_received_date((string) $message->created_at),
            __('Sent', 'anything-goes-bbs') => self::personal_received_date((string) $message->sent_at),
        ];
        echo '<dl class="cm-fido-message-meta">';
        foreach ($fields as $label => $value) {
            if ($value !== '') {
                echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd></div>';
            }
        }
        echo '</dl>';
        if ($message->last_error !== '') {
            echo '<p class="cm-fido-outbox-error">' . esc_html((string) $message->last_error) . '</p>';
        }
        CM_FIDO_ANSI_Web::body(self::personal_message_body((string) $message->raw_message), $message->ansi_source ?? null);
        echo '</article></main>';
    }

    private static function render_personal_message(?object $message, bool $show_admin_all = false): void
    {
        $show_admin_all = $show_admin_all && current_user_can('manage_options');
        echo '<main class="cm-fido-netmail cm-fido-packet-personal">';
        [$back_url, $navigation] = CM_FIDO_Mailbox_UI::inboxReader(true, $message, $show_admin_all);
        echo '<a class="cm-fido-mail-back" href="' . esc_url($back_url) . '">← ' . esc_html($show_admin_all ? __('Back to All Personal Messages', 'anything-goes-bbs') : __('Back to Personal Mail', 'anything-goes-bbs')) . '</a>';
        if (!$message) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That Personal Mail message is not available.', 'anything-goes-bbs') . '</div></main>';
            return;
        }
        if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
        $subject = self::display_personal_subject((string) $message->subject);
        echo '<article class="cm-fido-message-card"><header class="cm-fido-message-header"><div><p class="cm-fido-message-eyebrow">' . esc_html__('Private packet Personal Mail', 'anything-goes-bbs') . '</p><h1>' . esc_html($subject) . '</h1></div></header>';
        echo '<dl class="cm-fido-message-meta"><div><dt>' . esc_html__('From', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->from_field) . '</dd></div><div><dt>' . esc_html__('To', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->to_field) . '</dd></div><div><dt>' . esc_html__('Received', 'anything-goes-bbs') . '</dt><dd>' . esc_html(self::personal_received_date((string) $message->received_at)) . '</dd></div><div><dt>' . esc_html__('Message date', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->message_date) . '</dd></div>';
        if ((string) $message->source_map_peer !== '') {
            echo '<div><dt>' . esc_html__('Source peer', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->source_map_peer) . '</dd></div>';
        }
        if ((string) $message->at_route !== '') {
            echo '<div><dt>' . esc_html__('Route', 'anything-goes-bbs') . '</dt><dd>' . nl2br(esc_html((string) $message->at_route), false) . '</dd></div>';
        }
        if ($show_admin_all) {
            $recipient_id = (int) ($message->recipient_user_id ?? 0);
            $recipient = $recipient_id > 0 ? get_userdata($recipient_id) : false;
            echo '<div><dt>' . esc_html__('Mailbox owner', 'anything-goes-bbs') . '</dt><dd>' . esc_html($recipient ? $recipient->user_login : ($message->recipient_packet_id ? 'Terminal #'.$message->recipient_packet_id : __('Unmapped', 'anything-goes-bbs'))) . '</dd></div>';
            echo '<div><dt>' . esc_html__('Mapping status', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($message->recipient_status ?? 'unmapped')) . '</dd></div>';
            echo '<div><dt>' . esc_html__('BID', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($message->bid_key ?? '')) . '</dd></div>';
        }
        echo '</dl>';
        CM_FIDO_ANSI_Web::body(self::personal_message_body((string) $message->raw_message), $message->ansi_source ?? null);
        if (self::owns_personal_message($message, get_current_user_id())) {
            $files = CM_FIDO_ISP_Mail::attachments($message);
            if ($files) {
                echo '<h2>' . esc_html__('Internet mail attachments', 'anything-goes-bbs') . '</h2><ul>';
                foreach ($files as $index => $file) {
                    $url = wp_nonce_url(add_query_arg(['action' => 'cm_fido_isp_attachment',
                        'id' => (int) $message->id, 'part' => $index], admin_url('admin-post.php')),
                        'cm_fido_isp_attachment_' . (int) $message->id);
                    echo '<li><a href="' . esc_url($url) . '">' . esc_html($file['name']) . '</a> (' .
                        esc_html(size_format(strlen($file['data']))) . ')</li>';
                }
                echo '</ul>';
            }
        }
        if ((string) $message->raw_headers !== '') {
            echo '<details class="cm-fido-personal-raw"><summary>' . esc_html__('Message headers', 'anything-goes-bbs') . '</summary><pre>' . esc_html((string) $message->raw_headers) . '</pre></details>';
        }
        if ($show_admin_all) {
            echo '<details class="cm-fido-personal-raw"><summary>' . esc_html__('Complete received message', 'anything-goes-bbs') . '</summary><pre>' . esc_html((string) $message->raw_message) . '</pre></details>';
        }
        if (self::owns_personal_message($message, get_current_user_id())) {
            self::render_personal_delete((int) $message->id, true, $show_admin_all);
        }
        echo '</article>';
        if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
        echo '</main>';
    }

    public static function download_isp_attachment(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
            exit;
        }
        $id = is_scalar($_GET['id'] ?? null) ? absint($_GET['id']) : 0;
        $part = filter_var(wp_unslash($_GET['part'] ?? null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        check_admin_referer('cm_fido_isp_attachment_' . $id);
        $user = get_current_user_id();
        $row = self::terminal_profile($user) ? self::personal_message_for_user($id, $user) : null;
        $files = $row ? CM_FIDO_ISP_Mail::attachments($row) : [];
        if ($part === false || $part === null || !isset($files[$part])) {
            wp_die(esc_html__('Attachment unavailable.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        $file = $files[$part];
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . CM_FIDO_ISP_Mail::filename($file['name']) . '"');
        header('Content-Length: ' . strlen($file['data']));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary attachment or QWK response with a fixed byte length. HTML escaping corrupts the payload.
        echo $file['data'];
        exit;
    }

    private static function isp_uploads(): array|WP_Error
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- send_personal verifies the compose nonce first. Validate upload origin, limits and names below without rewriting PHP temporary paths.
        $input = $_FILES['isp_attachments'] ?? null;
        if ($input === null) {
            return [];
        }
        if (!is_array($input) || !is_array($input['error'] ?? null) || count($input['error']) > CM_FIDO_ISP_Mail::MAX_ATTACHMENTS) {
            return new WP_Error('isp_upload', __('Select at most three Internet mail attachments.', 'anything-goes-bbs'));
        }
        $files = [];
        $remaining = CM_FIDO_ISP_Mail::MAX_ATTACHMENT_BYTES;
        foreach ($input['error'] as $i => $error) {
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (CM_FIDO_ISP_Mail::allowed(get_current_user_id()) === null) {
                return new WP_Error('isp_upload', __('Internet mail attachments require ISP sender authorization.', 'anything-goes-bbs'));
            }
            $tmp = $input['tmp_name'][$i] ?? null;
            $name = $input['name'][$i] ?? null;
            if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_string($name) || !is_uploaded_file($tmp)) {
                return new WP_Error('isp_upload', __('An Internet mail attachment could not be uploaded.', 'anything-goes-bbs'));
            }
            $size = filesize($tmp);
            if ($size === false || $size > $remaining) {
                return new WP_Error('isp_upload', __('Internet mail attachments may total at most 1 MiB.', 'anything-goes-bbs'));
            }
            $bytes = file_get_contents($tmp, false, null, 0, $remaining + 1);
            if ($bytes === false || strlen($bytes) !== $size) {
                return new WP_Error('isp_upload', __('An Internet mail attachment could not be read.', 'anything-goes-bbs'));
            }
            $remaining -= strlen($bytes);
            $files[] = ['name' => $name, 'data' => $bytes];
        }
        return $files;
    }

    private static function render_personal_compose(): void
    {
        $user_id = get_current_user_id();
        $sender = self::approved_sender_for_user($user_id);
        $notice_key = 'cm_fido_packet_compose_notice_' . $user_id;
        $notice = get_transient($notice_key);
        if (is_array($notice)) {
            delete_transient($notice_key);
        }

        echo '<main class="cm-fido-netmail cm-fido-packet-personal">';
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/personal/')) . '">← ' . esc_html__('Back to Personal Mail', 'anything-goes-bbs') . '</a><h1>' . esc_html__('Compose Personal Mail', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Send a private, one-to-one packet message.', 'anything-goes-bbs') . '</p></header>';
        if (is_array($notice) && isset($notice['message'])) {
            echo '<p class="' . esc_attr(($notice['type'] ?? '') === 'success' ? 'cm-fido-compose-success' : 'cm-fido-compose-error') . '" role="status">' . esc_html((string) $notice['message']) . '</p>';
        }
        if (!$sender || !self::canCompose($sender,$user_id)) {
            echo '<div class="cm-fido-compose-context">' . esc_html__('Packet sending requires an approved packet profile with Permit Email enabled by an administrator.', 'anything-goes-bbs') . '</div>';
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/profile/')) . '">' . esc_html__('View packet profile', 'anything-goes-bbs') . '</a></p></main>';
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The area tag is validated before looking up the readable bulletin.
        $reply_area = is_string($_GET['bulletin_area'] ?? null) ? wp_unslash($_GET['bulletin_area']) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This only selects the bulletin used to fill the draft.
        $reply_number = is_scalar($_GET['bulletin_number'] ?? null) ? absint($_GET['bulletin_number']) : 0;
        $reply = CM_FIDO_Packet_Bulletins::personal_reply_fields($reply_area, $reply_number);
        if ($reply) {
            echo '<p><a class="cm-fido-mail-back" href="' . esc_url($reply['url']) . '">← '
                . esc_html__('Back to original bulletin', 'anything-goes-bbs') . '</a></p>';
        } elseif ($reply_area !== '' || $reply_number !== 0) {
            echo '<p role="status">' . esc_html__('The bulletin or its sender is unavailable for reply.', 'anything-goes-bbs') . '</p>';
        }

        echo '<div class="cm-fido-compose-context">' . esc_html__('Messages to a callsign without a local mapping may include a Home BBS route. If there is no route, the message is accepted into a private pending-mapping queue.', 'anything-goes-bbs') . '</div>';
        if (CM_FIDO_ISP_Mail::allowed($user_id) !== null) {
            echo '<p>' . esc_html__('For Internet mail, enter SMTP:address@example.org in the recipient field and leave the Home BBS route blank.', 'anything-goes-bbs') . '</p>';
        }
        echo '<form class="cm-fido-compose-form" action="' . esc_url(admin_url('admin-post.php')) . '" method="post" enctype="multipart/form-data">';
        echo '<input type="hidden" name="action" value="cm_fido_packet_personal_send" />';
        wp_nonce_field('cm_fido_packet_personal_send');
        echo '<label>' . esc_html__('To callsign', 'anything-goes-bbs') . '<input type="text" name="to_callsign" value="' . esc_attr($reply['recipient'] ?? '') . '" maxlength="128" autocomplete="off" required /><small>' . esc_html__('Enter the recipient’s base callsign without an SSID. International callsign formats, including /, are accepted.', 'anything-goes-bbs') . '</small></label>';
        CM_FIDO_JS8_Web::compose($user_id);
        echo '<label><input type="checkbox" name="js8_pickup" value="1" /> ' . esc_html__('Store for JS8 Pickup', 'anything-goes-bbs') . '<small>' . esc_html__('Or add @JS8 to the callsign. Leave Home BBS blank. One line, up to 160 JS8 characters, stored uppercase. No immediate transmission or Packet forwarding.', 'anything-goes-bbs') . '</small></label>';
        echo '<label>' . esc_html__('Home BBS / @ route (optional)', 'anything-goes-bbs') . '<input type="text" name="at_route" value="' . esc_attr($reply['route'] ?? '') . '" maxlength="128" autocomplete="off" /><small>' . esc_html__('Enter a remote Home BBS when known. Leave blank to hold a message for an unmapped callsign until it can be mapped.', 'anything-goes-bbs') . '</small></label>';
        echo '<div data-packet-white-pages data-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="' . esc_attr(wp_create_nonce('cm_fido_packet_white_pages')) . '"';
        echo ' data-empty="' . esc_attr__('No White Pages entries found.', 'anything-goes-bbs') . '" data-error="' . esc_attr__('White Pages lookup failed. Check the callsign and try again.', 'anything-goes-bbs') . '"';
        echo ' data-selected="' . esc_attr__('Home BBS filled in.', 'anything-goes-bbs') . '">';
        echo '<label>' . esc_html__('White Pages callsign', 'anything-goes-bbs') . '<input type="text" data-wp-callsign maxlength="6" autocomplete="off" /></label>';
        echo '<button type="button" class="cm-fido-mail-button" data-wp-search>' . esc_html__('Find Home BBS', 'anything-goes-bbs') . '</button>';
        echo '<p role="status" data-wp-status></p><ul data-wp-results hidden></ul></div>';
        echo '<label>' . esc_html__('Subject', 'anything-goes-bbs') . '<input type="text" name="subject" value="' . esc_attr($reply['subject'] ?? '') . '" maxlength="255" required /></label>';
        echo '<label>' . esc_html__('Message', 'anything-goes-bbs') . '<textarea name="body" rows="14" required>' . esc_textarea($reply['quote'] ?? '') . '</textarea></label>';
        if (CM_FIDO_ISP_Mail::allowed($user_id) !== null) {
            echo '<label>' . esc_html__('Internet mail attachments (SMTP only)', 'anything-goes-bbs')
                . '<input type="file" name="isp_attachments[]" multiple><small>'
                . esc_html__('Up to three files, 1 MiB total. Use SMTP:address and normal delivery; attachments cannot travel by Packet or JS8.', 'anything-goes-bbs') . '</small></label>';
        }
        echo '<div class="cm-fido-compose-actions"><button class="cm-fido-mail-button cm-fido-mail-primary" data-js8-label="' . esc_attr__('Store for JS8 Pickup', 'anything-goes-bbs') . '" type="submit">' . esc_html__('Save to packet outbox', 'anything-goes-bbs') . '</button></div>';
        echo '</form>';
        $isp_outbox = CM_FIDO_ISP_Mail::recent($user_id);
        if ($isp_outbox) {
            $labels = ['queued' => __('Queued', 'anything-goes-bbs'), 'sent' => __('Accepted by provider', 'anything-goes-bbs'),
                'failed' => __('Delivery failed', 'anything-goes-bbs'), 'blocked' => __('Sender permission revoked', 'anything-goes-bbs')];
            echo '<h2>' . esc_html__('Recent ISP mail', 'anything-goes-bbs') . '</h2><ul>';
            foreach ($isp_outbox as $item) {
                echo '<li>' . esc_html($item->recipient . ' · ' . $item->subject . ' · ' . ($labels[$item->state] ?? $item->state)) . '</li>';
            }
            echo '</ul>';
        }
        echo '</main>';
    }

    public static function send_personal(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
            exit;
        }
        check_admin_referer('cm_fido_packet_personal_send');
        $user_id = get_current_user_id();
        $files = self::isp_uploads();
        if (is_wp_error($files)) {
            $result = $files;
        } elseif ($files && ((isset($_POST['js8_delivery']) && $_POST['js8_delivery'] !== 'normal')
            || (!isset($_POST['js8_delivery']) && isset($_POST['js8_port']))
            || isset($_POST['js8_pickup']) || !is_string($_POST['to_callsign'] ?? null)
            || !str_starts_with(strtoupper(sanitize_text_field(wp_unslash($_POST['to_callsign']))), 'SMTP:'))) {
            $result = new WP_Error('isp_attachment_route', __('Attachments require normal SMTP Internet mail delivery.', 'anything-goes-bbs'));
        } elseif ((isset($_POST['js8_delivery']) && $_POST['js8_delivery'] !== 'normal')
            || (!isset($_POST['js8_delivery']) && isset($_POST['js8_port']))) {
            $fields = CM_FIDO_JS8_Queries::fields(['js8_delivery','js8_port','via','mailbox','to_callsign','at_route','body']);
            $result = CM_FIDO_JS8_Web::personal($user_id, $fields['to_callsign'], $fields['at_route'], $fields['body'],
                isset($_POST['js8_pickup']), $fields);
        } else {
            $result = self::submit_personal(
                $user_id,
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
                is_string($_POST['to_callsign'] ?? null) ? wp_unslash($_POST['to_callsign']) : '',
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
                is_string($_POST['at_route'] ?? null) ? wp_unslash($_POST['at_route']) : '',
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
                is_string($_POST['subject'] ?? null) ? wp_unslash($_POST['subject']) : '',
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
                is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : '',
                isset($_POST['js8_pickup']), $files
            );
        }
        self::set_compose_notice($user_id, is_wp_error($result) ? 'error' : 'success', is_wp_error($result) ? $result->get_error_message() : $result);
        self::redirect_personal_compose();
    }

    private static function canCompose(array $sender,int $user): bool
    {
        return !empty($sender['profile']->permit_email) || CM_FIDO_ISP_Mail::allowed($user)!==null
            || (class_exists(CM_FIDO_Services::class) && CM_FIDO_Services::allows('js8',$user,0,false));
    }

    /** Validate and submit personal mail from the web or an authenticated terminal. */
    public static function submit_personal(int $user_id, string $recipient, string $route, string $subject, string $body, bool $js8 = false, array $files = [], bool $packetOnly = false, int $mailPort = 0, int $caller = 0)
    {
        if ($files && ($js8 || !str_starts_with(strtoupper(trim($recipient)), 'SMTP:'))) {
            return new WP_Error('isp_attachment_route', __('Attachments require normal SMTP Internet mail delivery.', 'anything-goes-bbs'));
        }
        $address = trim($recipient, ' ');
        $suffix = str_ends_with(strtoupper($address), '@JS8');
        if ($caller && ($user_id || !$packetOnly)) {
            return new WP_Error('packet_only', 'Use a packet callsign for terminal mail.');
        }
        if ($js8 || ($suffix && !str_starts_with(strtoupper($address), 'SMTP:'))) {
            return CM_FIDO_JS8_Mail::deposit($user_id, $caller, 0, $suffix ? substr($address, 0, -4) : $address,
                $body, sanitize_text_field($subject), $route);
        }
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
            return new WP_Error('packet_mail_disabled', __('Packet mail is currently disabled.', 'anything-goes-bbs'));
        }

        if (str_starts_with(strtoupper(trim($recipient)), 'SMTP:')) {
            if (trim($route) !== '') {
                return new WP_Error('isp_route', __('Leave the Home BBS route blank for an SMTP address.', 'anything-goes-bbs'));
            }
            return CM_FIDO_ISP_Mail::queue($user_id, trim(substr(trim($recipient), 5)), sanitize_text_field($subject), $body, $files, $caller);
        }

        $sender = $caller ? CM_FIDO_Terminal_Callers::packetSender($caller) : self::approved_sender_for_user($user_id);
        if (!$sender || empty($sender['profile']->permit_email)) {
            return new WP_Error('packet_personal_forbidden', __('An approved packet profile with Permit Email enabled is required to send.', 'anything-goes-bbs'));
        }
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$user_id,'Packet',$mailPort,null,$caller)) return new WP_Error('mail_policy','Packet sending disabled.');
        $recipient = strtoupper(trim(sanitize_text_field($recipient)));
        $route = strtoupper(trim(sanitize_text_field($route)));
        $route = ltrim($route, '@');
        $subject = sanitize_text_field($subject);
        if ($recipient === '' || strlen($recipient) > 128 || preg_match('/[\\s@]/', $recipient) || preg_match('/-[0-9]{1,2}$/', $recipient)) {
            return new WP_Error('packet_personal_recipient', __('Enter a valid base callsign without an SSID.', 'anything-goes-bbs'));
        }
        if (strlen($route) > 128 || preg_match('/[\\r\\n\\x00]/', $route) || $subject === '' || $body === '' || trim($body) === '' || strpos($body, "\0") !== false) {
            return new WP_Error('packet_personal_content', __('Enter a subject and message, and check the optional Home BBS route.', 'anything-goes-bbs'));
        }

        $rule = class_exists('CM_FIDO_Packet_Mail_Rules')
            ? CM_FIDO_Packet_Mail_Rules::apply((string) $sender['callsign'], $recipient, $route)
            : ['to' => $recipient, 'route' => $route, 'action' => '', 'line' => 0];
        $recipient = $rule['to'];
        $route = $rule['route'];
        $hold_line = $rule['action'] === 'HOLD' ? $rule['line'] : 0;
        if (!$packetOnly && !$hold_line && class_exists('CM_FIDO_Winlink')) {
            $redirect = CM_FIDO_Winlink::redirectPersonal((string) $sender['callsign'], $recipient, $route, $subject, $body);
            if ($redirect !== null) {
                return $redirect;
            }
        }

        $bid = self::generate_personal_bid();
        if (is_wp_error($bid)) {
            return $bid;
        }
        $message_date = gmdate('d M y H:i:s') . ' UTC';
        $to_header = $recipient . ($route !== '' ? '@' . $route : '');
        $headers = implode("\r\n", [
            'MID: ' . $bid,
            'TO: ' . $to_header,
            'FROM: ' . (string) $sender['callsign'],
            'SUBJECT: ' . $subject,
            'DATE: ' . $message_date,
            'TYPE: PRIVATE',
            'BODY: ' . strlen($body),
        ]);
        $raw_message = $headers . "\r\n\r\n" . $body;
        $queued = CM_FIDO_Packet_Bulletins::enqueue_outgoing_message([
            'message_type' => 'P',
            'bid' => $bid,
            'from_user_id' => $user_id, 'from_packet_id' => $caller,
            'from_callsign' => (string) $sender['callsign'],
            'to_callsign' => $recipient,
            'route_target' => $route,
            'mail_port' => $mailPort,
            'mail_rule_hold_line' => $hold_line,
            'subject' => $subject,
            'message_date' => $message_date,
            'raw_headers' => $headers,
            'raw_message' => $raw_message,
        ], CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes());
        if (is_wp_error($queued)) {
            return $queued;
        }

        if ($hold_line) {
            /* translators: Mail rule line number. */
            return sprintf(__('Message held in the private packet outbox by mail rule on line %d.', 'anything-goes-bbs'), $hold_line);
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $queued_row = $wpdb->get_row($wpdb->prepare(
            'SELECT state,state_detail FROM %i WHERE id=%d LIMIT 1',
            CM_FIDO_Packet_Bulletins::outgoing_table(), (int) $queued
        ));
        $state = is_object($queued_row) ? (string) $queued_row->state : '';
        $notice = $state === 'pending_mapping'
            ? __('Message saved privately and held until the recipient callsign can be mapped.', 'anything-goes-bbs')
            : ($state === 'sent' && (string) ($queued_row->state_detail ?? '') === 'delivered_local'
                ? __('Message delivered to the recipient’s private packet inbox.', 'anything-goes-bbs')
                : ($state === 'ready_local'
                    ? __('Message saved in the private packet outbox for local delivery.', 'anything-goes-bbs')
                    : __('Message saved in the private packet outbox for forwarding.', 'anything-goes-bbs')));
        return $notice;
    }

    private static function generate_personal_bid()
    {
        global $wpdb;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $bid = 'CM' . strtoupper(wp_generate_password(10, false, false));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $exists = $wpdb->get_var($wpdb->prepare(
                'SELECT bid_key FROM %i WHERE bid_key=%s LIMIT 1',
                CM_FIDO_Packet_Bulletins::bids_table(), $bid
            ));
            if (!$exists) {
                return $bid;
            }
        }
        return new WP_Error('packet_bid_generation_failed', __('A unique packet BID could not be generated. Please try again.', 'anything-goes-bbs'));
    }

    private static function set_compose_notice(int $user_id, string $type, string $message): void
    {
        set_transient('cm_fido_packet_compose_notice_' . $user_id, ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
    }

    private static function redirect_personal_compose(): void
    {
        wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/personal/compose/'));
        exit;
    }

    public static function has_approved_profile(int $user_id): bool
    {
        return (self::profile_for_user($user_id)->approval_status ?? '') === 'approved';
    }

    private static function profile_for_user(int $user_id): ?object
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d LIMIT 1', self::profiles_table(), $user_id));
        return is_object($row) ? $row : null;
    }

    private static function claims_for_user(int $user_id): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d ORDER BY id ASC', self::callsigns_table(), $user_id));
        return is_array($rows) ? $rows : [];
    }

    private static function render_profile(): void
    {
        $user_id = get_current_user_id();
        $profile = self::profile_for_user($user_id);
        $callsign_value = $profile
            ? ((string) $profile->requested_callsign !== '' ? (string) $profile->requested_callsign : (string) $profile->callsign)
            : '';
        $status = $profile ? (string) $profile->approval_status : 'incomplete';
        $notice_key = 'cm_fido_packet_profile_notice_' . $user_id;
        $notice = get_transient($notice_key);
        if (is_array($notice)) {
            delete_transient($notice_key);
        }

        echo '<main class="cm-fido-netmail cm-fido-packet-profile">';
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_Menu_Standard::url('utilities')) . '">← ' . esc_html__('Utilities', 'anything-goes-bbs') . '</a><h1>' . esc_html__('Packet user profile', 'anything-goes-bbs') . '</h1>';
        if (is_array($notice) && isset($notice['message'])) {
            echo '<p class="' . esc_attr(($notice['type'] ?? '') === 'success' ? 'cm-fido-compose-success' : 'cm-fido-compose-error') . '" role="status">' . esc_html((string) $notice['message']) . '</p>';
        }
        if ($status === 'approved') {
            echo '<p>' . esc_html__('Your packet profile is approved. You may send when the packet Personal Mail service is available.', 'anything-goes-bbs') . '</p>';
        } elseif ($status === 'pending') {
            echo '<p>' . esc_html__('Your profile is awaiting administrator approval. Packet sending remains unavailable until approval.', 'anything-goes-bbs') . '</p>';
        } elseif ($status === 'rejected') {
            echo '<p>' . esc_html__('Your previous profile request was not approved. Update the information and resubmit it for review.', 'anything-goes-bbs') . '</p>';
        } else {
            echo '<p>' . esc_html__('Complete this profile and submit it for administrator approval before packet sending can be enabled.', 'anything-goes-bbs') . '</p>';
        }
        echo '</header>';
        echo '<form class="cm-fido-compose-form" action="' . esc_url(admin_url('admin-post.php')) . '" method="post">';
        echo '<input type="hidden" name="action" value="cm_fido_packet_profile_save" />';
        wp_nonce_field('cm_fido_packet_profile_save');
        self::render_profile_field('callsign', __('Callsign', 'anything-goes-bbs'), $callsign_value, 128, __('Enter your base callsign only. Do not enter an SSID. International callsign formats, including /, are accepted; letters will be changed to uppercase.', 'anything-goes-bbs'), true);
        self::render_profile_field('full_name', __('Name', 'anything-goes-bbs'), (string) ($profile->full_name ?? ''), 128, '', true);
        self::render_profile_field('city_state', __('City / State', 'anything-goes-bbs'), (string) ($profile->city_state ?? ''), 128, '', true);
        self::render_profile_field('postal_code', __('ZIP / Postal Code', 'anything-goes-bbs'), (string) ($profile->postal_code ?? ''), 32, __('Letters and numbers are accepted.', 'anything-goes-bbs'), true);
        self::render_profile_field('home_bbs', __('Home BBS', 'anything-goes-bbs'), (string) ($profile->home_bbs ?? ''), 128, __('Letters will be changed to uppercase.', 'anything-goes-bbs'), true);
        self::render_profile_field('qra', __('QRA / Grid Locator', 'anything-goes-bbs'), (string) ($profile->qra ?? ''), 16, __('Optional Maidenhead locator.', 'anything-goes-bbs'), false);
        echo '<fieldset><legend>' . esc_html__('User preferences', 'anything-goes-bbs') . '</legend>';
        $expert = !empty($profile->expert);
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::station($user_id,0)) {
            $expert = (CM_FIDO_Caller_Settings::preferences($user_id,0)['help'] ?? 'normal') === 'expert';
        }
        self::render_user_checkbox('expert', __('Expert (menus on request)', 'anything-goes-bbs'), $expert);
        self::render_user_checkbox('hold_messages', __('Hold Messages', 'anything-goes-bbs'), !empty($profile->hold_messages));
        echo '</fieldset>';
        echo '<p><strong>' . esc_html__('Existing packet callsign', 'anything-goes-bbs') . '</strong> ' . esc_html__('To link an existing callsign, enter its packet password or request administrator review. Your WordPress password remains unchanged.', 'anything-goes-bbs') . '</p>';
        echo '<p><label for="cm-fido-bpq-password">' . esc_html__('Packet password', 'anything-goes-bbs') . '</label><br /><input class="regular-text" id="cm-fido-bpq-password" name="bpq_password" type="password" autocomplete="off" maxlength="128" value="" /></p>';
        echo '<p><label><input type="checkbox" name="bpq_password_forgotten" value="1" /> ' . esc_html__('Request administrator review for a forgotten packet password.', 'anything-goes-bbs') . '</label></p>';
        submit_button(__('Save and submit for approval', 'anything-goes-bbs'));
        echo '</form>';
        CM_FIDO_Winlink::renderAccount((string) ($profile->callsign ?? ''));
        echo '<a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_Menu_Standard::url('utilities')) . '">← ' . esc_html__('Utilities', 'anything-goes-bbs') . '</a>';
        echo '</main>';
    }

    private static function render_profile_field(string $key, string $label, string $value, int $max, string $help, bool $required): void
    {
        echo '<p><label for="cm-fido-profile-' . esc_attr($key) . '">' . esc_html($label) . '</label><br />';
        echo '<input class="regular-text" id="cm-fido-profile-' . esc_attr($key) . '" name="' . esc_attr($key) . '" type="text" maxlength="' . esc_attr((string) $max) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . ' />';
        if ($help !== '') {
            echo '<br /><span class="description">' . esc_html($help) . '</span>';
        }
        echo '</p>';
    }

    private static function render_user_checkbox(string $key, string $label, bool $checked): void
    {
        echo '<p><label><input type="checkbox" name="' . esc_attr($key) . '" value="1"' . checked($checked, true, false) . ' /> ' . esc_html($label) . '</label></p>';
    }

    public static function save_profile(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_packet_profile_save');
        $user_id = get_current_user_id();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $call = self::clean_call(is_string($_POST['callsign'] ?? null) ? wp_unslash($_POST['callsign']) : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $name = self::clean_text(is_string($_POST['full_name'] ?? null) ? wp_unslash($_POST['full_name']) : '', 128);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $city_state = self::clean_text(is_string($_POST['city_state'] ?? null) ? wp_unslash($_POST['city_state']) : '', 128);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $postal = self::clean_text(is_string($_POST['postal_code'] ?? null) ? wp_unslash($_POST['postal_code']) : '', 32);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $home_bbs = strtoupper(self::clean_text(is_string($_POST['home_bbs'] ?? null) ? wp_unslash($_POST['home_bbs']) : '', 128));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $qra = strtoupper(self::clean_text(is_string($_POST['qra'] ?? null) ? wp_unslash($_POST['qra']) : '', 16));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the exact bytes of the legacy packet password.
        $bpq_password = is_string($_POST['bpq_password'] ?? null) ? wp_unslash($_POST['bpq_password']) : '';
        $bpq_password_forgotten = !empty($_POST['bpq_password_forgotten']);
        if ($call === '' || $name === '' || $city_state === '' || $postal === '' || $home_bbs === '') {
            self::set_notice($user_id, 'error', __('Please complete all packet profile fields.', 'anything-goes-bbs'));
            self::redirect_profile();
        }

        global $wpdb;
        $profile = self::profile_for_user($user_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $active = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d AND claim_status=%s LIMIT 1', self::callsigns_table(), $user_id, 'active'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d AND claim_status=%s LIMIT 1', self::callsigns_table(), $user_id, 'pending'));
        $same_active = is_object($active) && (string) $active->callsign_key === $call;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $existing_claim = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE callsign_key=%s LIMIT 1', self::callsigns_table(), $call));
        if (is_object($existing_claim) && (int) $existing_claim->user_id !== $user_id) {
            self::set_notice($user_id, 'error', __('That callsign is already claimed by another account or is awaiting review.', 'anything-goes-bbs'));
            self::redirect_profile();
        }

        $imported_identity = class_exists('CM_FIDO_BPQ_Import') ? CM_FIDO_BPQ_Import::find_identity($call) : null;
        $verified_imported_identity = false;
        $manual_bpq_review = false;
        if ($imported_identity) {
            $identity_owner = (int) ($imported_identity->wordpress_user_id ?? 0);
            if ($identity_owner > 0 && $identity_owner !== $user_id) {
                self::set_notice($user_id, 'error', __('That packet callsign is already linked to a WordPress account.', 'anything-goes-bbs'));
                self::redirect_profile();
            }
            if ($identity_owner === $user_id) {
                $verified_imported_identity = true;
            } elseif ($bpq_password_forgotten || $bpq_password === '') {
                $manual_bpq_review = true;
            } else {
                $attempt_key = 'cm_fido_bpq_claim_' . $user_id . '_' . substr(hash('sha256', $call), 0, 20);
                $attempts = (int) get_transient($attempt_key);
                if ($attempts >= 5) {
                    self::set_notice($user_id, 'error', __('Too many BPQ password attempts. Try again later or request administrator review.', 'anything-goes-bbs'));
                    self::redirect_profile();
                }
                if (CM_FIDO_BPQ_Import::verify_identity_password($imported_identity, $bpq_password)) {
                    delete_transient($attempt_key);
                    $verified_imported_identity = true;
                } else {
                    set_transient($attempt_key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
                    self::set_notice($user_id, 'error', __('The BPQ password could not be verified. You may try again or request administrator review.', 'anything-goes-bbs'));
                    self::redirect_profile();
                }
            }
            if ($verified_imported_identity && is_object($active) && !$same_active) {
                // A user has one packet callsign; changing an already linked
                // identity still requires administrator approval.
                $verified_imported_identity = false;
                $manual_bpq_review = true;
            }
        }

        $now = current_time('mysql', true);
        $data = [
            'full_name' => $name,
            'city_state' => $city_state,
            'postal_code' => $postal,
            'home_bbs' => $home_bbs,
            'qra' => $qra !== '' ? $qra : (string) ($imported_identity->qra ?? ''),
            'expert' => !empty($_POST['expert']) ? 1 : 0,
            'hold_messages' => !empty($_POST['hold_messages']) ? 1 : 0,
            'updated_at' => $now,
        ];
        if ($verified_imported_identity && !$profile && class_exists('CM_FIDO_BPQ_Import')) {
            $data = array_merge(CM_FIDO_BPQ_Import::profile_flags($imported_identity->source_flags === null ? null : (int) $imported_identity->source_flags), $data);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        try {
            if ($same_active) {
                if (is_object($pending)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    $wpdb->delete(self::callsigns_table(), ['id' => (int) $pending->id], ['%d']);
                }
                $data['requested_callsign'] = '';
                $data['callsign'] = (string) $active->callsign;
            } else {
                if (is_object($pending) && (string) $pending->callsign_key === $call) {
                    $claim_status = ($verified_imported_identity && !$manual_bpq_review) ? 'active' : 'pending';
                    $claim_reason = $manual_bpq_review ? 'bpq_password_forgotten' : '';
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    $wpdb->update(self::callsigns_table(), ['claim_status' => $claim_status, 'claim_reason' => $claim_reason], ['id' => (int) $pending->id]);
                    $data['requested_callsign'] = $manual_bpq_review ? (string) $pending->callsign : '';
                } else {
                    if (is_object($pending)) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                        $wpdb->delete(self::callsigns_table(), ['id' => (int) $pending->id], ['%d']);
                    }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                    $inserted = $wpdb->insert(self::callsigns_table(), [
                        'user_id' => $user_id,
                        'callsign' => $call,
                        'callsign_key' => $call,
                        'claim_status' => ($verified_imported_identity && !$manual_bpq_review) ? 'active' : 'pending',
                        'claim_reason' => $manual_bpq_review ? 'bpq_password_forgotten' : '',
                        'created_at' => $now,
                    ]);
                    if ($inserted === false) {
                        throw new RuntimeException('Callsign claim could not be saved.');
                    }
                    $data['requested_callsign'] = ($verified_imported_identity && !$manual_bpq_review) ? '' : $call;
                }
                if ($verified_imported_identity && !$manual_bpq_review) {
                    $data['callsign'] = $call;
                    $data['requested_callsign'] = '';
                } elseif (is_object($active)) {
                    $data['callsign'] = (string) $active->callsign;
                } else {
                    $data['callsign'] = '';
                }
            }

            if ($profile) {
                if ($verified_imported_identity && !$manual_bpq_review) {
                    $data['approval_status'] = 'approved';
                    $data['approved_at'] = $now;
                    $data['approved_by'] = null;
                    $data['submitted_at'] = $now;
                    $data['rejected_at'] = null;
                } elseif (!is_object($active)) {
                    $data['approval_status'] = 'pending';
                    $data['submitted_at'] = $now;
                    $data['rejected_at'] = null;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $updated = $wpdb->update(self::profiles_table(), $data, ['user_id' => $user_id]);
                if ($updated === false) {
                    throw new RuntimeException('Packet profile could not be updated.');
                }
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                $inserted = $wpdb->insert(self::profiles_table(), array_merge($data, [
                    'user_id' => $user_id,
                    'approval_status' => ($verified_imported_identity && !$manual_bpq_review) ? 'approved' : 'pending',
                    'submitted_at' => $now,
                    'approved_at' => ($verified_imported_identity && !$manual_bpq_review) ? $now : null,
                ]));
                if ($inserted === false) {
                    throw new RuntimeException('Packet profile could not be created.');
                }
            }
            if ($verified_imported_identity && !$manual_bpq_review && !CM_FIDO_BPQ_Import::link_identity($call, $user_id)) {
                throw new RuntimeException('Imported BPQ identity could not be linked.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('COMMIT');
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            self::set_notice($user_id, 'error', __('The profile could not be saved. Check the callsign and try again.', 'anything-goes-bbs'));
            self::redirect_profile();
        }

        if ($verified_imported_identity && !$manual_bpq_review) {
            CM_FIDO_BPQ_Import::adopt_echo_reader((int) $imported_identity->id, $user_id);
        }
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::station($user_id,0)) {
            CM_FIDO_Caller_Settings::save($user_id,0,['help'=>$data['expert']?'expert':'normal']);
        }
        $success_message = $manual_bpq_review
            ? __('Packet profile saved. Your packet callsign is awaiting administrator review because its password was not verified.', 'anything-goes-bbs')
            : ($verified_imported_identity
                ? __('Packet profile saved and packet callsign linked.', 'anything-goes-bbs')
                : __('Packet profile saved and submitted for review.', 'anything-goes-bbs'));
        self::set_notice($user_id, 'success', $success_message);
        self::redirect_profile();
    }

    private static function clean_call(string $value): string
    {
        $value = sanitize_text_field(trim($value));
        return strtoupper(substr($value, 0, 128));
    }

    private static function clean_text(string $value, int $limit): string
    {
        return substr(sanitize_text_field(trim($value)), 0, $limit);
    }

    private static function set_notice(int $user_id, string $type, string $message): void
    {
        set_transient('cm_fido_packet_profile_notice_' . $user_id, ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
    }

    private static function redirect_profile(): void
    {
        wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/profile/'));
        exit;
    }

    public static function add_admin_menu(): void
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
            return;
        }
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('BBS Users', 'anything-goes-bbs'),
            __('BBS Users', 'anything-goes-bbs'),
            'manage_options',
            'cm-fido-packet-users',
            [self::class, 'render_admin_page'],
            3
        );
    }

    public static function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage packet users.', 'anything-goes-bbs'));
        }
        global $wpdb;
        echo '<div class="wrap">';
        $selected=CM_FIDO_Accounts::admin();
        if (!$selected || !($profile=self::profile_for_user($selected))) { echo '</div>'; return; }
        $profiles=[$profile];
        echo '<h2 id="bbs-profiles">Packet profiles</h2>';
        if (!$profiles) {
            echo '<p>' . esc_html__('No packet user profiles have been submitted.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        foreach ($profiles as $profile) {
            $user = get_userdata((int) $profile->user_id);
            $current_call = (string) $profile->callsign;
            $pending_call = (string) $profile->requested_callsign;
            $title_call = $pending_call !== '' ? $pending_call : $current_call;
            $review_status = (string) $profile->approval_status;
            if ($pending_call !== '' && $current_call !== '') {
                $review_status .= ' · ' . __('Callsign change awaiting approval', 'anything-goes-bbs');
            }
            echo '<section class="postbox" style="padding:1rem;margin:1rem 0"><h2>' . esc_html($title_call !== '' ? $title_call : __('Unassigned callsign', 'anything-goes-bbs')) . ' — ' . esc_html($user ? $user->user_login : __('Deleted WordPress account', 'anything-goes-bbs')) . '</h2>';
            echo '<p><strong>' . esc_html__('Status:', 'anything-goes-bbs') . '</strong> ' . esc_html($review_status) . '</p>';
            if ($user) {
                echo '<p><a href="' . esc_url(add_query_arg(['mailbox'=>'in','owner'=>(int)$user->ID], CM_FIDO_BBS_URL::url())) . '">Review mailbox</a> · '
                    . '<a href="' . esc_url(admin_url('admin.php?page=cm-fido-mail-security&bbs_user='.(int)$user->ID.'#bbs-permissions')) . '">Permissions</a></p>';
            }
            if ($current_call !== '') {
                echo '<p><strong>' . esc_html__('Current approved callsign:', 'anything-goes-bbs') . '</strong> ' . esc_html($current_call) . '</p>';
            }
            if ($pending_call !== '') {
                echo '<p><strong>' . esc_html($current_call !== '' ? __('Requested callsign:', 'anything-goes-bbs') : __('Submitted callsign:', 'anything-goes-bbs')) . '</strong> ' . esc_html($pending_call) . '</p>';
            }
            echo '<p>' . esc_html((string) $profile->full_name) . ' · ' . esc_html((string) $profile->city_state) . ' · ' . esc_html((string) $profile->postal_code) . ' · ' . esc_html((string) $profile->home_bbs) . ' · ' . esc_html((string) ($profile->qra ?? '')) . '</p>';
            if ($pending_call !== '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $pending_claim = $wpdb->get_row($wpdb->prepare(
                    'SELECT claim_reason FROM %i WHERE user_id=%d AND callsign_key=%s AND claim_status=%s LIMIT 1',
                    self::callsigns_table(), (int) $profile->user_id, $pending_call, 'pending'
                ));
                if (is_object($pending_claim) && (string) $pending_claim->claim_reason === 'bpq_password_forgotten') {
                    echo '<p><strong>' . esc_html__('Manual review requested because the packet password could not be verified.', 'anything-goes-bbs') . '</strong></p>';
                }
            }
            /* translators: 1: inbound connections. 2: outbound connections. 3: inbound messages. 4: outbound messages. 5: inbound rejects. 6: outbound rejects. 7: inbound bytes. 8: outbound bytes. 9: last connection time. 10: last listed message number. */
            echo '<p>' . esc_html(sprintf(__('Connects In %1$d · Out %2$d | Messages In %3$d · Out %4$d | Rejects In %5$d · Out %6$d | Bytes In %7$d · Out %8$d | Last Connect %9$s | Last Listed %10$d', 'anything-goes-bbs'),
                (int) $profile->connects_in,(int) $profile->connects_out,(int) $profile->messages_in,(int) $profile->messages_out,(int) $profile->rejects_in,(int) $profile->rejects_out,(int) $profile->bytes_in,(int) $profile->bytes_out,(string) ($profile->last_connect_at ?? '—'),(int) $profile->last_listed
            )) . '</p>';
            if ($profile->approval_status !== 'approved' || $pending_call !== '') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:.5rem">';
                echo '<input type="hidden" name="action" value="cm_fido_packet_user_approve" /><input type="hidden" name="user_id" value="' . esc_attr((string) $profile->user_id) . '" />';
                wp_nonce_field('cm_fido_packet_user_approve_' . (int) $profile->user_id);
                submit_button(__('Approve profile / callsign', 'anything-goes-bbs'), 'primary', 'submit', false);
                echo '</form>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block">';
                echo '<input type="hidden" name="action" value="cm_fido_packet_user_reject" /><input type="hidden" name="user_id" value="' . esc_attr((string) $profile->user_id) . '" />';
                wp_nonce_field('cm_fido_packet_user_reject_' . (int) $profile->user_id);
                submit_button(__('Reject pending request', 'anything-goes-bbs'), 'secondary', 'submit', false);
                echo '</form>';
            }
            self::render_admin_flags($profile);
            CM_FIDO_Winlink::renderAccount((string) $profile->callsign);
            echo '</section>';
        }
        echo '</div>';
    }

    /** Fill only empty fields on an already linked WordPress packet profile. */
    public static function fill_imported_profile_fields(array $record): void
    {
        global $wpdb;
        $call = self::clean_call((string) ($record['callsign'] ?? ''));
        if ($call === '') { return; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $claim = $wpdb->get_row($wpdb->prepare(
            'SELECT user_id FROM %i WHERE callsign_key=%s LIMIT 1',
            self::callsigns_table(), $call
        ));
        if (!is_object($claim)) { return; }
        $profile = self::profile_for_user((int) $claim->user_id);
        if (!$profile) { return; }
        $values = [
            'full_name' => (string) ($record['full_name'] ?? ''),
            'home_bbs' => (string) ($record['home_bbs'] ?? ''),
            'postal_code' => (string) ($record['postal_code'] ?? ''),
            'qra' => (string) ($record['qra'] ?? ''),
        ];
        $updates = [];
        foreach ($values as $field => $value) {
            if ((string) ($profile->{$field} ?? '') === '' && $value !== '') {
                $updates[$field] = $value;
            }
        }
        if ($updates) {
            $updates['updated_at'] = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(self::profiles_table(), $updates, ['user_id' => (int) $claim->user_id]);
        }
    }

    private static function render_admin_flags(object $profile): void
    {
        $boxes = [
            'bbs_user' => __('BBS', 'anything-goes-bbs'),
            'pms_user' => __('PMS', 'anything-goes-bbs'),
            'sysop_user' => __('SYSOP', 'anything-goes-bbs'),
            'expert' => __('Expert', 'anything-goes-bbs'),
            'excluded' => __('Excluded', 'anything-goes-bbs'),
            'include_sysop_msgs_lm' => __('Include SYSOP msgs in LM', 'anything-goes-bbs'),
            'allow_sending_bulls' => __('Post packet bulletins', 'anything-goes-bbs'),
            'redirect_to_rms' => __('Redirect to RMS', 'anything-goes-bbs'),
            'send_aprs_mail_for_ssid' => __('Send APRS Mail For to SSID', 'anything-goes-bbs'),
            'rms_express_user' => __('RMS Express User', 'anything-goes-bbs'),
            'permit_email' => __('Send personal packet mail (Permit Email)', 'anything-goes-bbs'),
            'hold_messages' => __('Hold Messages', 'anything-goes-bbs'),
            'dont_add_winlink' => __('Don’t add @winlink.org', 'anything-goes-bbs'),
            'nts_mps' => __('NTS MPS', 'anything-goes-bbs'),
        ];
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_packet_user_flags" /><input type="hidden" name="user_id" value="' . esc_attr((string) $profile->user_id) . '" />';
        wp_nonce_field('cm_fido_packet_user_flags_' . (int) $profile->user_id);
        echo '<h3>' . esc_html__('Administrative user flags', 'anything-goes-bbs') . '</h3><div style="display:grid;grid-template-columns:repeat(3,minmax(12rem,1fr));gap:.35rem">';
        foreach ($boxes as $key => $label) {
            echo '<label><input type="checkbox" name="' . esc_attr($key) . '" value="1"' . checked(!empty($profile->{$key}), true, false) . ' /> ' . esc_html($label) . '</label>';
        }
        foreach (['ssid_1','ssid_2','ssid_3','ssid_4'] as $key) {
            echo '<label>' . esc_html(strtoupper(str_replace('_', ' ', $key))) . ' <input type="text" name="' . esc_attr($key) . '" maxlength="2" value="' . esc_attr((string) $profile->{$key}) . '" /></label>';
        }
        echo '</div><p><label>' . esc_html__('Send APRS Mail For to SSID', 'anything-goes-bbs') . ' <input type="text" name="aprs_mail_for_ssid" maxlength="2" value="' . esc_attr((string) $profile->aprs_mail_for_ssid) . '" /></label></p>';
        echo '<p class="description">' . esc_html__('Poll RMS and CMS Pass are deferred. Password is the user’s WordPress login password and is not stored here.', 'anything-goes-bbs') . '</p>';
        submit_button(__('Save administrative flags', 'anything-goes-bbs'), 'secondary');
        echo '</form>';
    }

    public static function terminal_change_flags(int $user, int $target, array $flags): bool
    {
        if (!user_can($user, 'manage_options') || !self::terminal_profile($user) || !self::approved_sender_for_user($target)) {
            return false;
        }
        $flags = array_intersect_key($flags, array_flip([
            'bbs_user', 'pms_user', 'expert', 'permit_email', 'hold_messages',
            'allow_sending_bulls', 'excluded', 'rms_express_user', 'sysop_user',
        ]));
        if ($flags === []) {
            return false;
        }
        global $wpdb;
        $flags['updated_at'] = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->update(self::profiles_table(), $flags, ['user_id' => $target]) !== false;
    }

    public static function save_admin_flags(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage packet users.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $user_id = absint($_POST['user_id'] ?? 0);
        check_admin_referer('cm_fido_packet_user_flags_' . $user_id);
        global $wpdb;
        $profile = self::profile_for_user($user_id);
        if (!$profile) {
            wp_die(esc_html__('Packet profile not found.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        $keys = ['bbs_user','pms_user','sysop_user','expert','excluded','include_sysop_msgs_lm','allow_sending_bulls','redirect_to_rms','send_aprs_mail_for_ssid','rms_express_user','permit_email','hold_messages','dont_add_winlink','nts_mps'];
        $data = [];
        foreach ($keys as $key) {
            $data[$key] = !empty($_POST[$key]) ? 1 : 0;
        }
        foreach (['ssid_1','ssid_2','ssid_3','ssid_4'] as $key) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
            $data[$key] = self::clean_text(is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '', 2);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The packet field is validated by the receiving method.
        $data['aprs_mail_for_ssid'] = self::clean_text(is_string($_POST['aprs_mail_for_ssid'] ?? null) ? wp_unslash($_POST['aprs_mail_for_ssid']) : '', 2);
        $data['updated_at'] = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->update(self::profiles_table(), $data, ['user_id' => $user_id]);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-users'));
        exit;
    }

    public static function approve_profile(): void
    {
        self::require_admin();
        $user_id = absint($_POST['user_id'] ?? 0);
        check_admin_referer('cm_fido_packet_user_approve_' . $user_id);
        global $wpdb;
        $profile = self::profile_for_user($user_id);
        if (!$profile) {
            wp_die(esc_html__('Packet profile not found.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d AND claim_status=%s LIMIT 1', self::callsigns_table(), $user_id, 'pending'));
        if (!$pending) {
            wp_die(esc_html__('No pending callsign claim is available for approval.', 'anything-goes-bbs'), '', ['response' => 409]);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->delete(self::callsigns_table(), ['user_id' => $user_id, 'claim_status' => 'active'], ['%d','%s']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $updated_claim = $wpdb->update(self::callsigns_table(), ['claim_status' => 'active', 'claim_reason' => ''], ['id' => (int) $pending->id], ['%s','%s'], ['%d']);
        $first_approval = $profile->approval_status !== 'approved';
        $data = [
            'callsign' => (string) $pending->callsign,
            'requested_callsign' => '',
            'approval_status' => 'approved',
            'approved_at' => current_time('mysql', true),
            'approved_by' => get_current_user_id(),
            'rejected_at' => null,
            'updated_at' => current_time('mysql', true),
        ];
        if ($first_approval) {
            $data['permit_email'] = 1;
            $data['allow_sending_bulls'] = 1;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $updated = $wpdb->update(self::profiles_table(), $data, ['user_id' => $user_id]);
        $released_personal = 0;
        if ($updated_claim !== false && $updated !== false && class_exists('CM_FIDO_Packet_Bulletins')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $released_personal = $wpdb->update(
                CM_FIDO_Packet_Bulletins::deferred_table(),
                ['recipient_status' => 'approved'],
                [
                    'recipient_user_id' => $user_id,
                    'recipient_callsign' => strtoupper((string) $pending->callsign),
                    'recipient_status' => 'pending',
                    'message_type' => 'P',
                ],
                ['%s'],
                ['%d', '%s', '%s', '%s']
            );
        }
        if ($updated_claim === false || $updated === false || $released_personal === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            wp_die(esc_html__('The packet profile could not be approved.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        if (class_exists('CM_FIDO_BPQ_Import')) {
            if (!CM_FIDO_BPQ_Import::unlink_other_identities($user_id, (string) $pending->callsign)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                wp_die(esc_html__('The previous packet identity could not be unlinked.', 'anything-goes-bbs'), '', ['response' => 500]);
            }
            if (CM_FIDO_BPQ_Import::find_identity((string) $pending->callsign)
                && !CM_FIDO_BPQ_Import::link_identity((string) $pending->callsign, $user_id)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                wp_die(esc_html__('That packet identity is already linked to another WordPress account.', 'anything-goes-bbs'), '', ['response' => 409]);
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        $wpdb->query('COMMIT');
        if (class_exists('CM_FIDO_BPQ_Import')) {
            $identity = CM_FIDO_BPQ_Import::find_identity((string) $pending->callsign);
            CM_FIDO_BPQ_Import::adopt_echo_reader((int) ($identity->id ?? 0), $user_id);
        }
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-users'));
        exit;
    }

    public static function reject_profile(): void
    {
        self::require_admin();
        $user_id = absint($_POST['user_id'] ?? 0);
        check_admin_referer('cm_fido_packet_user_reject_' . $user_id);
        global $wpdb;
        $profile = self::profile_for_user($user_id);
        if (!$profile) {
            wp_die(esc_html__('Packet profile not found.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = $wpdb->get_row($wpdb->prepare('SELECT id FROM %i WHERE user_id=%d AND claim_status=%s LIMIT 1', self::callsigns_table(), $user_id, 'pending'));
        if ($pending) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->delete(self::callsigns_table(), ['id' => (int) $pending->id], ['%d']);
        }
        $approved = $profile->approval_status === 'approved' && (string) $profile->callsign !== '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->update(self::profiles_table(), [
            'requested_callsign' => '',
            'approval_status' => $approved ? 'approved' : 'rejected',
            'rejected_at' => $approved ? null : current_time('mysql', true),
            'updated_at' => current_time('mysql', true),
        ], ['user_id' => $user_id]);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-users'));
        exit;
    }

    private static function require_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage packet users.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
    }
}
