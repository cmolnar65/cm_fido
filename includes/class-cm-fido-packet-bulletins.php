<?php
/**
 * Packet bulletin, BID, quarantine, and deferred-message storage.
 *
 * Packet mail is stored independently from FTN netmail and echomail. This
 * class installs the schema used by the AX.25 FBB receiver and later toss
 * and display phases.
 *
 * @package CM_Fido
 */

defined('ABSPATH') || exit;

final class CM_FIDO_Packet_Bulletins
{
    private const DB_VERSION = '2';
    private const DB_VERSION_OPTION = 'cm_fido_packet_mail_db_version';
    private const ROUTE_VERSION = '1';
    private const ROUTE_VERSION_OPTION = 'cm_fido_packet_bulletin_route_version';
    private const PAGE_SIZE = 50;

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 101);
        add_action('template_redirect', [self::class, 'dispatch_route'], 2);
        add_action('admin_menu', [self::class, 'add_admin_menu']);
        add_action('init', [self::class, 'maybe_install'], 0);
    }

    public static function activate(): void
    {
        self::install_tables();
        self::register_routes();
        flush_rewrite_rules(false);
        update_option(self::ROUTE_VERSION_OPTION, self::ROUTE_VERSION, false);
    }

    /** Install newly added packet-mail tables without changing existing mail data. */
    public static function maybe_install(): void
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::install_tables();
        }
        if (get_option(self::ROUTE_VERSION_OPTION) !== self::ROUTE_VERSION) {
            self::register_routes();
            flush_rewrite_rules(false);
            update_option(self::ROUTE_VERSION_OPTION, self::ROUTE_VERSION, false);
        }
    }

    public static function add_admin_menu(): void
    {
        add_options_page(
            __('Fido Packet Bulletin Quarantine', 'cm-fido'),
            __('Packet Bulletin Quarantine', 'cm-fido'),
            'manage_options',
            'cm-fido-packet-quarantine',
            [self::class, 'render_quarantine_admin_page']
        );
    }

    /** Show quarantined bulletins to administrators without exposing deferred mail. */
    public static function render_quarantine_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to review packet bulletin quarantine.', 'cm-fido'), '', ['response' => 403]);
        }

        global $wpdb;
        $table = self::quarantine_table();
        $per_page = 25;
        $page = max(1, absint($_GET['paged'] ?? 1));
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE message_type='B'");
        $pages = max(1, (int) ceil($total / $per_page));
        $page = min($page, $pages);
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE message_type=%s ORDER BY id DESC LIMIT %d OFFSET %d",
            'B',
            $per_page,
            ($page - 1) * $per_page
        ));

        echo '<div class="wrap"><h1>' . esc_html__('Fido Packet Bulletin Quarantine', 'cm-fido') . '</h1><p>' . esc_html__('Review quarantined bulletin messages and their source details. Personal and NTS messages remain in private deferred storage and are not shown here.', 'cm-fido') . '</p>';
        if (!$items) {
            echo '<p>' . esc_html__('No quarantined bulletins are available.', 'cm-fido') . '</p></div>';
            return;
        }

        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('ID', 'cm-fido') . '</th><th>' . esc_html__('Area', 'cm-fido') . '</th><th>' . esc_html__('BID', 'cm-fido') . '</th><th>' . esc_html__('Reason', 'cm-fido') . '</th><th>' . esc_html__('Source', 'cm-fido') . '</th><th>' . esc_html__('Received (UTC)', 'cm-fido') . '</th><th>' . esc_html__('Message review', 'cm-fido') . '</th></tr></thead><tbody>';
        foreach ($items as $item) {
            $metadata = json_decode((string) $item->message_metadata, true);
            $metadata = is_array($metadata) ? $metadata : [];
            $source = trim((string) $item->source_map_peer);
            if ((string) $item->source_bbs !== '') {
                $source .= ($source !== '' ? ' · ' : '') . (string) $item->source_bbs;
            }
            echo '<tr><td>' . esc_html((string) $item->id) . '</td><td>' . esc_html((string) $item->area_tag) . '</td><td>' . esc_html((string) $item->bid) . '</td><td><strong>' . esc_html((string) $item->reason) . '</strong><br />' . esc_html((string) $item->detail) . '</td><td>' . esc_html($source !== '' ? $source : '—') . '</td><td>' . esc_html((string) $item->received_at) . '</td><td><details><summary>' . esc_html__('View message', 'cm-fido') . '</summary>';
            echo '<dl>';
            foreach (['from' => __('From', 'cm-fido'), 'to' => __('To / area', 'cm-fido'), 'subject' => __('Subject', 'cm-fido'), 'at' => __('Route', 'cm-fido')] as $key => $label) {
                $value = trim((string) ($metadata[$key] ?? ''));
                if ($value !== '') {
                    echo '<dt>' . esc_html($label) . '</dt><dd>' . nl2br(esc_html($value), false) . '</dd>';
                }
            }
            echo '</dl>';
            if ((string) $item->raw_headers !== '') {
                echo '<h4>' . esc_html__('Routing and control headers', 'cm-fido') . '</h4><pre>' . esc_html((string) $item->raw_headers) . '</pre>';
            }
            echo '<details><summary>' . esc_html__('Complete received message', 'cm-fido') . '</summary><pre>' . esc_html((string) $item->raw_message) . '</pre></details>';
            echo '</details></td></tr>';
        }
        echo '</tbody></table>';

        if ($pages > 1) {
            $base_url = add_query_arg('page', 'cm-fido-packet-quarantine', admin_url('options-general.php'));
            echo '<nav class="tablenav"><div class="tablenav-pages">';
            if ($page > 1) {
                echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page - 1, $base_url)) . '">' . esc_html__('Newer quarantined bulletins', 'cm-fido') . '</a> ';
            }
            echo '<span class="tablenav-pages-text">' . esc_html(sprintf(__('Page %1$d of %2$d', 'cm-fido'), $page, $pages)) . '</span> ';
            if ($page < $pages) {
                echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page + 1, $base_url)) . '">' . esc_html__('Older quarantined bulletins', 'cm-fido') . '</a>';
            }
            echo '</div></nav>';
        }
        echo '</div>';
    }

    public static function register_routes(): void
    {
        add_rewrite_rule('^cm-fido/packet/bulletins/([^/]+)/([0-9]+)/?$', 'index.php?cm_fido_route=packet-bulletin-message&cm_fido_bulletin_area=$matches[1]&cm_fido_bulletin_number=$matches[2]', 'top');
        add_rewrite_rule('^cm-fido/packet/bulletins/([^/]+)/?$', 'index.php?cm_fido_route=packet-bulletin-area&cm_fido_bulletin_area=$matches[1]', 'top');
        add_rewrite_rule('^cm-fido/packet/bulletins/?$', 'index.php?cm_fido_route=packet-bulletins', 'top');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = 'cm_fido_bulletin_area';
        $vars[] = 'cm_fido_bulletin_number';
        $vars[] = 'cm_fido_bulletin_page';
        return $vars;
    }

    public static function enqueue_assets(): void
    {
        if (!in_array((string) get_query_var('cm_fido_route'), ['packet-bulletins', 'packet-bulletin-area', 'packet-bulletin-message'], true)) {
            return;
        }
        $path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        wp_enqueue_style('cm-fido-netmail', CM_FIDO_URL . 'assets/cm-fido-netmail.css', [], is_file($path) ? (string) filemtime($path) : CM_FIDO_VERSION);
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!in_array($route, ['packet-bulletins', 'packet-bulletin-area', 'packet-bulletin-message'], true)) {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (empty($settings['enable_packet_mail'])) {
            status_header(404);
            nocache_headers();
            get_header();
            echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content"><section class="cm-fido-packet-pages"><h1>' . esc_html__('Packet station unavailable', 'cm-fido') . '</h1><p>' . esc_html__('Amateur Radio Packet Mail is currently disabled.', 'cm-fido') . '</p></section></div></main>';
            get_footer();
            exit;
        }

        $area = null;
        $message = null;
        if ($route !== 'packet-bulletins') {
            $tag = strtoupper(trim(sanitize_text_field((string) get_query_var('cm_fido_bulletin_area'))));
            if (preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $tag)) {
                $area = self::find_enabled_area($tag);
            }
        }
        if ($route === 'packet-bulletin-message' && $area) {
            $message = self::find_bulletin((int) $area->id, absint(get_query_var('cm_fido_bulletin_number')));
            status_header($message ? 200 : 404);
        } elseif ($route === 'packet-bulletins' || $area) {
            status_header(200);
        } else {
            status_header(404);
        }
        nocache_headers();
        get_header();
        echo '<div class="cm-fido-netmail cm-fido-echomail cm-fido-packet-bulletins">';
        if ($route === 'packet-bulletins') {
            self::render_areas();
        } elseif (!$area) {
            self::render_not_found();
        } elseif ($route === 'packet-bulletin-area') {
            self::render_area($area);
        } else {
            self::render_message($area, $message);
        }
        echo '</div>';
        get_footer();
        exit;
    }

    private static function find_enabled_area(string $tag)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT id,area_tag,display_name FROM ' . self::areas_table() . ' WHERE area_tag=%s AND enabled=1 LIMIT 1',
            $tag
        ));
    }

    private static function find_bulletin(int $area_id, int $message_number)
    {
        global $wpdb;
        if ($message_number < 1) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::bulletins_table() . ' WHERE area_id=%d AND message_number=%d LIMIT 1',
            $area_id,
            $message_number
        ));
    }

    private static function areas_url(): string
    {
        return home_url('/cm-fido/packet/bulletins/');
    }

    private static function area_url(string $tag): string
    {
        return home_url('/cm-fido/packet/bulletins/' . rawurlencode($tag) . '/');
    }

    private static function message_url(string $tag, int $number): string
    {
        return home_url('/cm-fido/packet/bulletins/' . rawurlencode($tag) . '/' . $number . '/');
    }

    private static function format_received(string $received_at): string
    {
        if ($received_at === '' || strtotime($received_at . ' UTC') === false) {
            return $received_at;
        }
        return get_date_from_gmt($received_at, get_option('date_format') . ' ' . get_option('time_format'));
    }

    private static function render_not_found(): void
    {
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::areas_url()) . '">← ' . esc_html__('All bulletin areas', 'cm-fido') . '</a>';
        echo '<div class="cm-fido-mail-empty">' . esc_html__('That bulletin area or message is not available.', 'cm-fido') . '</div>';
    }

    private static function render_areas(): void
    {
        global $wpdb;
        $areas = $wpdb->get_results(
            'SELECT a.id,a.area_tag,a.display_name,COUNT(b.id) AS bulletin_count,MAX(b.received_at) AS latest_received_at
             FROM ' . self::areas_table() . ' a LEFT JOIN ' . self::bulletins_table() . ' b ON b.area_id=a.id
             WHERE a.enabled=1 GROUP BY a.id,a.area_tag,a.display_name ORDER BY a.area_tag ASC'
        );
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' . esc_url(home_url('/cm-fido/packet/')) . '">← ' . esc_html__('Packet station', 'cm-fido') . '</a><h1>' . esc_html__('Bulletin areas', 'cm-fido') . '</h1><p>' . esc_html__('Browse public bulletins received over the packet network.', 'cm-fido') . '</p></header>';
        if (!$areas) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No bulletin areas are available yet.', 'cm-fido') . '</div>';
            return;
        }
        echo '<ul class="cm-fido-message-list cm-fido-echo-area-list">';
        foreach ($areas as $area) {
            $tag = (string) $area->area_tag;
            $count = (int) $area->bulletin_count;
            $latest = $area->latest_received_at !== null ? self::format_received((string) $area->latest_received_at) : '';
            echo '<li class="cm-fido-message-row"><div class="cm-fido-message-summary"><span class="cm-fido-field-label">' . esc_html($tag) . '</span><a class="cm-fido-message-subject" href="' . esc_url(self::area_url($tag)) . '">' . esc_html($area->display_name !== '' ? (string) $area->display_name : $tag) . '</a><p>' . esc_html(sprintf(_n('%s bulletin', '%s bulletins', $count, 'cm-fido'), number_format_i18n($count))) . '</p></div><div class="cm-fido-message-date">' . ($latest !== '' ? esc_html($latest) : esc_html__('No messages yet', 'cm-fido')) . '</div></li>';
        }
        echo '</ul>';
    }

    private static function render_area($area): void
    {
        global $wpdb;
        $page = max(1, absint(get_query_var('cm_fido_bulletin_page')));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id,message_number,from_field,subject,received_at FROM ' . self::bulletins_table() . ' WHERE area_id=%d ORDER BY message_number DESC LIMIT %d OFFSET %d',
            (int) $area->id,
            self::PAGE_SIZE,
            ($page - 1) * self::PAGE_SIZE
        ));
        $tag = (string) $area->area_tag;
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::areas_url()) . '">← ' . esc_html__('All bulletin areas', 'cm-fido') . '</a>';
        echo '<header class="cm-fido-mail-heading"><div class="cm-fido-mail-title-row"><div><span class="cm-fido-field-label">' . esc_html($tag) . '</span><h1>' . esc_html($area->display_name !== '' ? (string) $area->display_name : $tag) . '</h1></div></div><p>' . esc_html__('Public packet bulletins, newest first.', 'cm-fido') . '</p></header>';
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('There are no bulletins in this area yet.', 'cm-fido') . '</div>';
            return;
        }
        echo '<ul class="cm-fido-message-list">';
        foreach ($rows as $row) {
            $number = (int) $row->message_number;
            $date = self::format_received((string) $row->received_at);
            echo '<li class="cm-fido-message-row cm-fido-echo-list-row cm-fido-echo-single-row"><span class="cm-fido-echo-message-number">' . esc_html(sprintf(__('Msg #%s', 'cm-fido'), number_format_i18n($number))) . '</span><a class="cm-fido-message-subject" href="' . esc_url(self::message_url($tag, $number)) . '"><span class="cm-fido-echo-subject-text">' . esc_html($row->subject !== '' ? (string) $row->subject : __('(no subject)', 'cm-fido')) . '</span></a><time class="cm-fido-message-date" datetime="' . esc_attr(gmdate('c', strtotime((string) $row->received_at . ' UTC'))) . '">' . esc_html($date) . '</time><span class="cm-fido-echo-sender" title="' . esc_attr((string) $row->from_field) . '">' . esc_html((string) $row->from_field) . '</span></li>';
        }
        echo '</ul>';
        if ($page > 1 || count($rows) === self::PAGE_SIZE) {
            echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('Bulletin pages', 'cm-fido') . '">';
            if ($page > 1) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_bulletin_page', $page - 1, self::area_url($tag))) . '">' . esc_html__('Newer messages', 'cm-fido') . '</a>';
            }
            if (count($rows) === self::PAGE_SIZE) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_bulletin_page', $page + 1, self::area_url($tag))) . '">' . esc_html__('Older messages', 'cm-fido') . '</a>';
            }
            echo '</nav>';
        }
    }

    private static function render_message($area, $message): void
    {
        $tag = (string) $area->area_tag;
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url($tag)) . '">← ' . esc_html__('Back to bulletin area', 'cm-fido') . '</a>';
        if (!$message) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That bulletin message is not available.', 'cm-fido') . '</div>';
            return;
        }
        $subject = (string) $message->subject !== '' ? (string) $message->subject : __('(no subject)', 'cm-fido');
        echo '<article class="cm-fido-message-view"><header><p class="cm-fido-field-label">' . esc_html($tag . ' · #' . (int) $message->message_number) . '</p><h1>' . esc_html($subject) . '</h1><p>' . esc_html(sprintf(__('From %1$s · %2$s', 'cm-fido'), (string) $message->from_field, (string) $message->message_date)) . '</p></header>';
        echo '<dl class="cm-fido-message-meta"><div><dt>' . esc_html__('Received', 'cm-fido') . '</dt><dd>' . esc_html(self::format_received((string) $message->received_at)) . '</dd></div><div><dt>' . esc_html__('Area', 'cm-fido') . '</dt><dd>' . esc_html((string) $message->to_area) . '</dd></div><div><dt>' . esc_html__('BID', 'cm-fido') . '</dt><dd>' . esc_html((string) $message->bid_key) . '</dd></div>';
        if ((string) $message->source_map_peer !== '') {
            echo '<div><dt>' . esc_html__('Source peer', 'cm-fido') . '</dt><dd>' . esc_html((string) $message->source_map_peer) . '</dd></div>';
        }
        if ((string) $message->at_route !== '') {
            echo '<div><dt>' . esc_html__('Route', 'cm-fido') . '</dt><dd>' . nl2br(esc_html((string) $message->at_route), false) . '</dd></div>';
        }
        echo '</dl><div class="cm-fido-message-body">' . nl2br(esc_html((string) $message->body), false) . '</div>';
        if ((string) $message->raw_headers !== '') {
            echo '<details class="cm-fido-bulletin-headers"><summary>' . esc_html__('Message routing and control lines', 'cm-fido') . '</summary><pre>' . esc_html((string) $message->raw_headers) . '</pre></details>';
        }
        echo '</article>';
    }

    public static function areas_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletin_areas';
    }

    public static function bulletins_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletins';
    }

    /** Raw uncompressed FBB bulletins awaiting Step 3 validation and toss. */
    public static function incoming_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_incoming_messages';
    }

    /** One canonical BID namespace shared by bulletins and deferred P/T mail. */
    public static function bids_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_bids';
    }

    /** Private holding storage for Personal and NTS messages awaiting handlers. */
    public static function deferred_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_deferred_messages';
    }

    public static function quarantine_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_quarantine';
    }

    /** Redacted receipt and duplicate audit events, including source MAP peer. */
    public static function events_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_events';
    }

    private static function install_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $areas = self::areas_table();
        $bulletins = self::bulletins_table();
        $incoming = self::incoming_table();
        $bids = self::bids_table();
        $deferred = self::deferred_table();
        $quarantine = self::quarantine_table();
        $events = self::events_table();

        dbDelta("CREATE TABLE {$areas} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_tag varchar(64) NOT NULL,
            display_name varchar(160) NOT NULL DEFAULT '',
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            next_message_number bigint(20) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_tag (area_tag),
            KEY enabled_tag (enabled,area_tag)
        ) {$collate};");

        dbDelta("CREATE TABLE {$bulletins} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_id bigint(20) unsigned NOT NULL,
            message_number bigint(20) unsigned NOT NULL,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL DEFAULT 'B',
            from_field varchar(128) NOT NULL DEFAULT '',
            to_area varchar(64) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            message_date varchar(64) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_message_number (area_id,message_number),
            UNIQUE KEY bulletin_bid (bid_key),
            KEY area_received (area_id,received_at),
            KEY area_subject (area_id,subject(100))
        ) {$collate};");

        // FBB receive stores a complete raw message here before bulletin
        // validation/area creation. The toss phase owns this queue.
        dbDelta("CREATE TABLE {$incoming} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            from_field varchar(128) NOT NULL DEFAULT '',
            to_field varchar(128) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            proposal_size bigint(20) unsigned NOT NULL DEFAULT 0,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL DEFAULT 'pending_toss',
            received_at datetime NOT NULL,
            processed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY incoming_bid (bid_key),
            KEY state_received (state,received_at),
            KEY source_received (source_map_peer,received_at)
        ) {$collate};");

        // This table arbitrates BID uniqueness across all packet message types.
        dbDelta("CREATE TABLE {$bids} (
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            storage_type varchar(16) NOT NULL,
            storage_id bigint(20) unsigned NULL,
            state varchar(24) NOT NULL DEFAULT 'stored',
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (bid_key),
            KEY state_received (state,received_at),
            KEY source_received (source_map_peer,received_at)
        ) {$collate};");

        // No portal or account delivery reads this table; handlers can claim
        // these records later without requiring the remote BBS to resend them.
        dbDelta("CREATE TABLE {$deferred} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            from_field varchar(128) NOT NULL DEFAULT '',
            to_field varchar(128) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            message_date varchar(64) NOT NULL DEFAULT '',
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL DEFAULT 'pending',
            received_at datetime NOT NULL,
            processed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY deferred_bid (bid_key),
            KEY state_received (state,received_at),
            KEY recipient_state (to_field(64),state)
        ) {$collate};");

        dbDelta("CREATE TABLE {$quarantine} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_type char(1) NOT NULL DEFAULT '',
            bid varchar(64) NOT NULL DEFAULT '',
            area_tag varchar(64) NOT NULL DEFAULT '',
            reason varchar(64) NOT NULL,
            detail text NOT NULL,
            message_metadata longtext NOT NULL,
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY area_received (area_tag,received_at),
            KEY bid_received (bid,received_at),
            KEY source_received (source_map_peer,received_at),
            KEY reason_received (reason,received_at)
        ) {$collate};");

        // Store no message content here. This records where duplicate BIDs and
        // other receive outcomes came from for audit and troubleshooting.
        dbDelta("CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL DEFAULT '',
            message_type char(1) NOT NULL DEFAULT '',
            event_type varchar(32) NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            detail text NOT NULL,
            occurred_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY bid_occurred (bid_key,occurred_at),
            KEY source_occurred (source_map_peer,occurred_at),
            KEY event_occurred (event_type,occurred_at)
        ) {$collate};");

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }
}
