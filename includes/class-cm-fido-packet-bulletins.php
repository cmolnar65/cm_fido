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
require_once __DIR__ . '/class-cm-fido-js8-microblog.php';

require_once __DIR__ . '/class-cm-fido-plain-text.php';

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once __DIR__ . '/class-cm-fido-axip-spool-control.php';
require_once __DIR__ . '/class-cm-fido-packet-report.php';

final class CM_FIDO_Packet_Bulletins
{
    private const DB_VERSION = '18';
    private const DB_VERSION_OPTION = 'cm_fido_packet_mail_db_version';
    private const ROUTE_VERSION = '4';
    private const ROUTE_VERSION_OPTION = 'cm_fido_packet_bulletin_route_version';
    private const PAGE_SIZE = 50;
    private const LIST_DATE = 'COALESCE(b.message_date_utc,b.received_at)';
    private const MARK_ALL_READ = 'cm_fido_packet_mark_all_read';
    private const OUTGOING_CRON_HOOK = 'cm_fido_process_packet_outgoing_queue';

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 101);
        add_action('template_redirect', [self::class, 'dispatch_route'], 2);
        add_action('admin_menu', [self::class, 'add_admin_menu']);
        add_action('admin_post_cm_fido_cleanup_axip_spool', [self::class, 'cleanup_axip_spool_admin']);
        add_action('admin_post_' . self::MARK_ALL_READ, [self::class, 'mark_all_read_action']);
        add_action('admin_post_cm_fido_packet_bulletin_send', [self::class, 'send_bulletin']);
        add_action('init', [self::class, 'maybe_install'], 0);
        add_filter('cron_schedules', [self::class, 'register_outgoing_cron_interval']);
        add_action('init', [self::class, 'schedule_outgoing_queue'], 20);
        add_action(self::OUTGOING_CRON_HOOK, [self::class, 'process_outgoing_queue']);
    }

    public static function deactivate(): void
    {
        $timestamp = wp_next_scheduled(self::OUTGOING_CRON_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, self::OUTGOING_CRON_HOOK);
            $timestamp = wp_next_scheduled(self::OUTGOING_CRON_HOOK);
        }
    }

    public static function register_outgoing_cron_interval(array $schedules): array
    {
        $schedules['cm_fido_packet_minute'] = [
            'interval' => 60,
            'display' => __('Every minute for packet outbox processing', 'anything-goes-bbs'),
        ];
        return $schedules;
    }

    public static function schedule_outgoing_queue(): void
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (is_array($settings) && !empty($settings['enable_packet_mail']) && !wp_next_scheduled(self::OUTGOING_CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'cm_fido_packet_minute', self::OUTGOING_CRON_HOOK);
        }
    }

    /** Refresh routes and deliver ready local Personal Mail without network transfer. */
    public static function process_outgoing_queue(bool $all = false): int
    {
        global $wpdb;
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
            return 0;
        }
        self::backfill_bulletin_dates();
        $routes = class_exists('CM_FIDO_Packet_Mail_Settings')
            ? CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes()
            : [];
        if (class_exists('CM_FIDO_Packet_WP_Outbound')) {
            CM_FIDO_Packet_WP_Outbound::publish_due($routes);
        }
        $table = self::outgoing_table();
        $deliveries = self::bulletin_deliveries_table();
        $stale = gmdate('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state='ready_route',state_detail='transfer_claim_expired',claim_token='',updated_at=%s
             WHERE state='in_transfer' AND LEFT(state_detail,5)<>'axip_' AND updated_at<%s",
            $deliveries, current_time('mysql', true), $stale));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state='ready_route' WHERE (message_type='B' OR (message_type='P' AND from_user_id=0
               AND (area_tag='SYSTEM-WP-TRANSIT' OR area_tag LIKE %s)))
               AND state='in_transfer' AND LEFT(state_detail,5)<>'axip_' AND updated_at<%s",
            $table, 'SYSTEM-WP:%', $stale));
        if (!$all) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $ids = (array) $wpdb->get_col(
                $wpdb->prepare("SELECT id FROM %i WHERE state IN ('pending_mapping','ready_local','awaiting_route','ready_route','deferred') ORDER BY updated_at ASC,id ASC LIMIT 50", $table)
            );
            foreach ($ids as $id) {
                self::process_outgoing_message((int) $id, $routes);
            }
            return count($ids);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $last = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM %i", $table));
        $cursor = 0;
        $count = 0;
        while ($cursor < $last) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $ids = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM %i WHERE id>%d AND id<=%d AND state IN ('pending_mapping','ready_local','awaiting_route','ready_route','deferred') ORDER BY id LIMIT 50",
                $table, $cursor, $last));
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                $cursor = (int) $id;
                self::process_outgoing_message($cursor, $routes);
                ++$count;
            }
        }
        return $count;
    }

    /** Process one queue row under a lock; duplicate cron invocations are safe. */
    private static function process_outgoing_message(int $outgoing_id, array $routes): void
    {
        global $wpdb;
        $table = self::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id=%d AND state IN ('pending_mapping','ready_local','awaiting_route','ready_route','deferred') LIMIT 1 FOR UPDATE",
            $table, $outgoing_id));
        if (!is_object($row)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return;
        }

        if ($row->message_type === 'T') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if (!CM_FIDO_Packet_NTS::refreshRoute($row, $routes) || $wpdb->query('COMMIT') === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
            return;
        }

        // Received bulletins have a stored BID and no local author.
        if ($row->message_type === 'B' && (int) $row->from_user_id === 0 && empty($row->from_packet_id)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            if (!self::sync_bulletin_deliveries($row, $routes) || $wpdb->query('COMMIT') === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
            return;
        }

        $profile_table = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $profile = $wpdb->get_row($wpdb->prepare(
            "SELECT callsign,approval_status,permit_email,allow_sending_bulls FROM %i WHERE user_id=%d LIMIT 1",
            $profile_table, (int) $row->from_user_id));
        if (!empty($row->from_packet_id)) {
            $profile = self::callerProfile((int)$row->from_packet_id, $row->from_callsign);
        }
        $current_sender = is_object($profile) ? strtoupper(trim((string) $profile->callsign)) : '';
        $system_notice = $row->message_type === 'P' && (int) $row->from_user_id === 0 && empty($row->from_packet_id)
            && ($row->area_tag === 'SYSTEM-NONDELIVERY' || (class_exists('CM_FIDO_Packet_WP_Outbound')
                && (CM_FIDO_Packet_WP_Outbound::is_publish($row->area_tag) || $row->area_tag === CM_FIDO_Packet_WP_Outbound::TRANSIT)));
        $permission = $system_notice || (is_object($profile)
            && (string) $profile->approval_status === 'approved'
            && $current_sender === strtoupper((string) $row->from_callsign)
            && ((string) $row->message_type === 'P' ? !empty($profile->permit_email) : !empty($profile->allow_sending_bulls)));
        if (!$permission) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $updated = $wpdb->update($table, [
                'state' => 'deferred',
                'state_detail' => 'sender_permission_revoked',
                'updated_at' => current_time('mysql', true),
            ], ['id' => $outgoing_id]);
            if ($updated === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('COMMIT');
            return;
        }

        if ($row->message_type === 'B') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if (!self::sync_bulletin_deliveries($row, $routes) || $wpdb->query('COMMIT') === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
            return;
        }

        $resolution = self::resolve_outgoing_route(
            (string) $row->message_type,
            (string) $row->to_callsign,
            (string) ($row->authored_route ?? $row->route_target),
            (string) $row->route_lines,
            $routes,
            (string) $row->area_tag
        );
        if ((string) $resolution['state'] === 'ready_local' && (string) $row->message_type === 'P') {
            self::deliver_local_personal_message($row, $resolution, $outgoing_id, $table);
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $updated = $wpdb->update($table, [
            'route_target' => (string) $resolution['route_target'],
            'route_peer' => (string) $resolution['route_peer'],
            'recipient_packet_id' => $resolution['recipient_packet_id'] ?? null,
            'recipient_user_id' => (int) $resolution['recipient_user_id'] ?: null,
            'recipient_status' => (string) $resolution['recipient_status'],
            'state' => (string) $resolution['state'],
            'state_detail' => (string) $resolution['reason'],
            'updated_at' => current_time('mysql', true),
        ], ['id' => $outgoing_id]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if ($updated === false || $wpdb->query('COMMIT') === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
        }
    }

    /** Store a local personal delivery in the private inbox and finish its queue row. */
    private static function deliver_local_personal_message(object $row, array $resolution, int $outgoing_id, string $outgoing_table): void
    {
        global $wpdb;
        $deferred = self::deferred_table();
        $bid = strtoupper((string) $row->bid_key);
        $recipient_id = (int) $resolution['recipient_user_id'];
        $packet_id = (int) ($resolution['recipient_packet_id'] ?? 0);
        $recipient_call = strtoupper((string) $row->to_callsign);
        $callsigns_table = $wpdb->prefix . 'cm_fido_packet_callsigns';
        $profiles_table = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $claim = $wpdb->get_row($wpdb->prepare(
            "SELECT user_id,claim_status FROM %i WHERE callsign_key=%s LIMIT 1 FOR UPDATE",
            $callsigns_table, $recipient_call));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $recipient_profile = $wpdb->get_row($wpdb->prepare(
            "SELECT callsign,approval_status FROM %i WHERE user_id=%d LIMIT 1 FOR UPDATE",
            $profiles_table, $recipient_id));
        $recipient_status = is_object($claim)
            && (int) $claim->user_id === $recipient_id
            && (string) $claim->claim_status === 'active'
            && is_object($recipient_profile)
            && (string) $recipient_profile->approval_status === 'approved'
            && strtoupper((string) $recipient_profile->callsign) === $recipient_call
                ? 'approved'
                : 'pending';
        if ($packet_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the locked mailbox owner within this transaction.
            $owner = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE id=%d AND callsign_key=%s FOR UPDATE',
                CM_FIDO_BPQ_Import::users_table(), $packet_id, $recipient_call));
            if (!$owner || $claim || !CM_FIDO_Terminal_Callers::packetSender($packet_id)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the locked mailbox owner within this transaction.
                $wpdb->query('ROLLBACK');
                return;
            }
            $recipient_status = 'approved';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $existing = $wpdb->get_row($wpdb->prepare("SELECT id,message_type,recipient_user_id,recipient_packet_id,recipient_callsign,raw_message FROM %i WHERE bid_key=%s LIMIT 1", $deferred, $bid));
        $was_inserted = false;
        if (is_object($existing)) {
            $same_message = (string) $existing->message_type === 'P'
                && (int) $existing->recipient_user_id === $recipient_id
                && (int) $existing->recipient_packet_id === $packet_id
                && strtoupper((string) $existing->recipient_callsign) === $recipient_call
                && hash_equals(hash('sha256', (string) $existing->raw_message), hash('sha256', (string) $row->raw_message));
            if (!$same_message) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($outgoing_table, ['state' => 'deferred', 'state_detail' => 'local_delivery_conflict', 'updated_at' => current_time('mysql', true)], ['id' => (int) $row->id]);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('COMMIT');
                return;
            }
            $deferred_id = (int) $existing->id;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $recipient_updated = $wpdb->update($deferred, ['recipient_status' => $recipient_status], ['id' => $deferred_id]);
            if ($recipient_updated === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return;
            }
        } else {
            $date = '';
            if (preg_match('/^DATE:\s*(.+)$/mi', (string) $row->raw_headers, $match)) {
                $date = trim((string) $match[1]);
            }
            if ($date === '') {
                $date = gmdate('d M y H:i:s', strtotime((string) $row->created_at . ' UTC')) . ' UTC';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert($deferred, [
                'bid_key' => $bid,
                'message_type' => 'P',
                'from_field' => (string) $row->from_callsign,
                'to_field' => $recipient_call,
                'at_route' => (string) $row->route_target,
                'subject' => (string) $row->subject,
                'message_date' => $date,
                'raw_headers' => (string) $row->raw_headers,
                'raw_message' => (string) $row->raw_message,
                'source_map_peer' => '',
                'source_bbs' => (string) $row->from_callsign,
                'recipient_user_id' => $recipient_id ?: null,
                'recipient_packet_id' => $packet_id ?: null,
                'recipient_callsign' => $recipient_call,
                'recipient_status' => $recipient_status,
                'state' => 'delivered_local',
                'received_at' => current_time('mysql', true),
                'processed_at' => current_time('mysql', true),
            ]);
            if ($inserted !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return;
            }
            $deferred_id = (int) $wpdb->insert_id;
            $was_inserted = true;
        }

        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $queue_updated = $wpdb->update($outgoing_table, [
            'recipient_user_id' => $recipient_id ?: null,
            'recipient_packet_id' => $packet_id ?: null,
            'recipient_status' => $recipient_status,
            'route_target' => '',
            'route_peer' => '',
            'state' => 'sent',
            'state_detail' => 'delivered_local',
            'sent_at' => $now,
            'updated_at' => $now,
        ], ['id' => $outgoing_id]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $bid_updated = $wpdb->update(self::bids_table(), [
            'storage_type' => 'deferred',
            'storage_id' => $deferred_id,
            'state' => 'stored',
            'updated_at' => $now,
        ], ['bid_key' => $bid]);
        if ($queue_updated === false || $bid_updated === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return;
        }
        if ($was_inserted) {
            $users_table = $wpdb->prefix . 'cm_fido_packet_users';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $out_count = !empty($row->from_packet_id) ? 0 : $wpdb->query($wpdb->prepare("UPDATE %i SET messages_out=messages_out+1 WHERE user_id=%d", $users_table, (int) $row->from_user_id));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $in_count = $packet_id ? 0 : $wpdb->query($wpdb->prepare("UPDATE %i SET messages_in=messages_in+1 WHERE user_id=%d", $users_table, $recipient_id));
            if ($out_count === false || $in_count === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if ($wpdb->query('COMMIT') === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
        }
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
        if (!CM_FIDO_Schema::current(self::DB_VERSION_OPTION, self::DB_VERSION)) {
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
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('Packet Report', 'anything-goes-bbs'),
            __('Packet Report', 'anything-goes-bbs'), 'manage_options', 'cm-fido-packet-report',
            [CM_FIDO_Packet_Report::class, 'render']);
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('Trace Bulletin by BID', 'anything-goes-bbs'),
            __('Trace Bulletin by BID', 'anything-goes-bbs'), 'manage_options', 'cm-fido-bulletin-trace',
            [self::class, 'render_bulletin_trace']);
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Anything Goes BBS Bulletin Quarantine', 'anything-goes-bbs'),
            __('Packet Bulletin Quarantine', 'anything-goes-bbs'),
            'manage_options',
            'cm-fido-packet-quarantine',
            [self::class, 'render_quarantine_admin_page'],
            5
        );
    }

    /** Read-only sysop view of recorded evidence and present-day forwarding rules. */
    public static function render_bulletin_trace(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to trace packet bulletins.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only lookup; the unslashed value is validated as a BID before querying and escaped for display.
        $bid = isset($_GET['bid']) && is_string($_GET['bid']) ? strtoupper(trim(wp_unslash($_GET['bid']))) : '';
        $invalid_bid = $bid !== '' && !preg_match('/^[\x21-\x7e]{1,64}$/D', $bid);
        echo '<div class="wrap"><h1>' . esc_html__('Trace Bulletin by BID', 'anything-goes-bbs') . '</h1>';
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="cm-fido-bulletin-trace">'
            . '<label for="cm-fido-trace-bid">' . esc_html__('Bulletin ID (BID)', 'anything-goes-bbs') . '</label> '
            . '<input id="cm-fido-trace-bid" name="bid" type="text" maxlength="64" required value="' . esc_attr($invalid_bid ? '' : $bid) . '"> '
            . '<button class="button button-primary" type="submit">' . esc_html__('Trace', 'anything-goes-bbs') . '</button></form>';
        if ($bid !== '') {
            if ($invalid_bid) {
                echo '<p role="alert">' . esc_html__('Enter a BID of up to 64 printable characters without spaces.', 'anything-goes-bbs') . '</p>';
            } else {
                self::render_bulletin_trace_results($bid);
            }
        }
        echo '</div>';
    }

    private static function render_bulletin_trace_results(string $bid): void
    {
        global $wpdb;
        $failed = false;
        $read = static function (string $query, ...$args) use ($wpdb, &$failed): array {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Read-only sysop lookup; fixed queries use prepared arguments.
            $rows = $wpdb->get_results($wpdb->prepare($query, ...$args));
            $failed = $failed || $wpdb->last_error !== '';
            return (array) $rows;
        };
        $bulletin = $read("SELECT a.area_tag,b.to_area,b.at_route,b.subject,b.from_field,b.source_map_peer,b.source_bbs,b.received_at,b.body
            FROM %i b LEFT JOIN %i a ON a.id=b.area_id WHERE b.bid_key=%s AND b.message_type='B'",
            self::bulletins_table(), self::areas_table(), $bid)[0] ?? null;
        $incoming = $read("SELECT to_field,at_route,subject,from_field,source_map_peer,source_bbs,state,received_at,processed_at
            FROM %i WHERE bid_key=%s AND message_type='B'", self::incoming_table(), $bid)[0] ?? null;
        $registry = $read("SELECT storage_type,state,source_map_peer,source_bbs,received_at,updated_at
            FROM %i WHERE bid_key=%s AND message_type='B'", self::bids_table(), $bid)[0] ?? null;
        $outbox = $read("SELECT id,area_tag,authored_route,route_target,route_peer,route_lines,subject,from_user_id,from_packet_id,from_callsign,
            raw_headers,raw_message,state,state_detail,last_error,created_at,updated_at,sent_at FROM %i WHERE bid_key=%s AND message_type='B'",
            self::outgoing_table(), $bid)[0] ?? null;
        $quarantine = $read("SELECT area_tag,reason,detail,source_map_peer,source_bbs,received_at FROM %i WHERE bid=%s AND message_type='B'
            ORDER BY received_at DESC,id DESC LIMIT 50", self::quarantine_table(), $bid);
        // An FC/B2 offer can omit its type. Only include those refusal records when this BID is known to be a bulletin.
        $knownBulletin = (bool)($bulletin || $incoming || $registry || $outbox || $quarantine);
        $events = $read("SELECT event_type,source_map_peer,source_bbs,detail,occurred_at FROM %i WHERE bid_key=%s
            AND (message_type='B' OR (%d=1 AND message_type='' AND event_type='duplicate_rejected'))
            ORDER BY occurred_at DESC,id DESC LIMIT 50", self::events_table(), $bid, (int)$knownBulletin);
        $duplicates = $read("SELECT source_map_peer,COUNT(*) AS offers,MIN(occurred_at) AS first_seen,MAX(occurred_at) AS last_seen
            FROM %i WHERE bid_key=%s AND event_type='duplicate_rejected' AND (message_type='B' OR (%d=1 AND message_type=''))
            GROUP BY source_map_peer ORDER BY last_seen DESC,source_map_peer LIMIT 100", self::events_table(), $bid, (int)$knownBulletin);
        $deliveries = $outbox ? $read('SELECT route_peer,state,state_detail,queued_at,updated_at,sent_at,expired_at
            FROM %i WHERE outgoing_id=%d ORDER BY route_peer', self::bulletin_deliveries_table(), (int) $outbox->id) : [];
        if ($failed) {
            echo '<p role="alert">' . esc_html__('The bulletin trace could not read all records. Check the database and try again.', 'anything-goes-bbs') . '</p>';
            return;
        }
        if (!$bulletin && !$incoming && !$registry && !$outbox && !$events && !$quarantine) {
            echo '<p>' . esc_html__('No retained Packet bulletin records match this BID.', 'anything-goes-bbs') . '</p>';
            return;
        }

        $area = (string) ($bulletin->area_tag ?? $bulletin->to_area ?? $outbox->area_tag ?? $incoming->to_field ?? $quarantine[0]->area_tag ?? '');
        $distribution = (string) ($bulletin->at_route ?? $outbox->authored_route ?? $incoming->at_route ?? '');
        if (!$bulletin && $outbox && $outbox->authored_route === null
            && preg_match('/^TO:[ \t]*[^@\r\n]+@([^\r\n]+)/mi', (string) $outbox->raw_headers, $match)) {
            $distribution = trim($match[1]);
        }
        $history = self::bulletin_route_history((string) ($outbox->route_lines ?? ''), (string) ($bulletin->body ?? ''));
        $source = (string) ($bulletin->source_map_peer ?? $incoming->source_map_peer ?? $registry->source_map_peer ?? '');
        $sourceBbs = (string) ($bulletin->source_bbs ?? $incoming->source_bbs ?? $registry->source_bbs ?? '');
        $received = $outbox ? (int) $outbox->from_user_id === 0 && empty($outbox->from_packet_id) : ($source !== '' || $sourceBbs !== '');
        $cardHistory = $received
            ? ($outbox ? (string) $outbox->route_lines : $history . "\n" . $source)
            : self::bulletin_route_history((string) ($outbox->route_lines ?? ''), (string) ($outbox->raw_message ?? $bulletin->body ?? ''));
        $summary = [
            [__('BID', 'anything-goes-bbs'), $bid],
            [__('Subject', 'anything-goes-bbs'), $bulletin->subject ?? $outbox->subject ?? $incoming->subject ?? ''],
            [__('From', 'anything-goes-bbs'), $bulletin->from_field ?? $outbox->from_callsign ?? $incoming->from_field ?? ''],
            [__('Area', 'anything-goes-bbs'), $area],
            [__('Distribution', 'anything-goes-bbs'), $distribution],
            [__('Ingress MAP peer', 'anything-goes-bbs'), $source],
            [__('Ingress BBS', 'anything-goes-bbs'), $sourceBbs],
            [__('Received (Mountain time)', 'anything-goes-bbs'), self::trace_time($bulletin->received_at ?? $incoming->received_at ?? $registry->received_at ?? null)],
            [__('Local storage', 'anything-goes-bbs'), $registry->storage_type ?? ($bulletin ? 'bulletin' : '')],
            [__('BID state', 'anything-goes-bbs'), $registry->state ?? ''],
            [__('Toss state', 'anything-goes-bbs'), $incoming->state ?? ''],
            [__('Outbox state', 'anything-goes-bbs'), $outbox->state ?? ''],
            [__('Outbox detail', 'anything-goes-bbs'), trim(($outbox->state_detail ?? '') . ' ' . ($outbox->last_error ?? ''))],
        ];
        self::render_trace_table(__('Bulletin and ingress', 'anything-goes-bbs'), [__('Field', 'anything-goes-bbs'), __('Value', 'anything-goes-bbs')], $summary);
        if ($history !== '') {
            echo '<h2>' . esc_html__('Routing history', 'anything-goes-bbs') . '</h2><pre>' . esc_html($history) . '</pre>';
        }

        // A legacy single-peer queue can predate the independent delivery rows.
        if (!$deliveries && $outbox && $outbox->route_peer !== '') {
            $deliveries[] = (object) [
                'route_peer' => $outbox->route_peer, 'state' => $outbox->state, 'state_detail' => $outbox->state_detail,
                'queued_at' => $outbox->created_at, 'updated_at' => $outbox->updated_at, 'sent_at' => $outbox->sent_at,
            ];
        }
        echo '<p>' . esc_html__('Times below are Mountain time. Only recorded bulletin delivery outcomes appear here. An AX.25 link or mailbox handshake alone is not evidence of delivery.', 'anything-goes-bbs') . '</p>';
        self::render_trace_table(__('Recorded peer deliveries', 'anything-goes-bbs'),
            [__('Peer', 'anything-goes-bbs'), __('Outcome', 'anything-goes-bbs'), __('State', 'anything-goes-bbs'), __('Latest detail', 'anything-goes-bbs'),
                __('Queued', 'anything-goes-bbs'), __('Updated', 'anything-goes-bbs'), __('Acknowledged', 'anything-goes-bbs')],
            array_map(static function (object $row): array {
                $outcome = match (true) {
                    $row->state === 'sent' && $row->state_detail === 'forwarded' => __('Body forwarded', 'anything-goes-bbs'),
                    $row->state === 'sent' && $row->state_detail === 'remote_duplicate' => __('Remote already had BID', 'anything-goes-bbs'),
                    $row->state === 'ready_route' && $row->state_detail !== '' => __('Queued to retry', 'anything-goes-bbs'),
                    $row->state === 'ready_route' => __('Queued', 'anything-goes-bbs'),
                    default => '—',
                };
                return [$row->route_peer, $outcome, $row->state, $row->state_detail,
                    self::trace_time($row->queued_at), self::trace_time($row->updated_at), self::trace_time($row->sent_at)];
            }, $deliveries));

        if ($bulletin || $outbox) {
            self::render_trace_cards($area, $distribution, $cardHistory, $received, $outbox !== null);
        }
        self::render_trace_table(__('Receive events (latest 50)', 'anything-goes-bbs'),
            [__('Time', 'anything-goes-bbs'), __('Event', 'anything-goes-bbs'), __('MAP peer', 'anything-goes-bbs'), __('BBS', 'anything-goes-bbs'), __('Detail', 'anything-goes-bbs')],
            array_map(static fn(object $row): array => [self::trace_time($row->occurred_at), $row->event_type, $row->source_map_peer, $row->source_bbs, $row->detail], $events));
        self::render_trace_table(__('Duplicate proposals by peer (up to 100 peers)', 'anything-goes-bbs'),
            [__('Offering peer', 'anything-goes-bbs'), __('Offers refused', 'anything-goes-bbs'), __('First', 'anything-goes-bbs'), __('Last', 'anything-goes-bbs')],
            array_map(static fn(object $row): array => [$row->source_map_peer, $row->offers, self::trace_time($row->first_seen), self::trace_time($row->last_seen)], $duplicates));
        self::render_trace_table(__('Quarantine records (latest 50)', 'anything-goes-bbs'),
            [__('Time', 'anything-goes-bbs'), __('Area', 'anything-goes-bbs'), __('MAP peer', 'anything-goes-bbs'), __('BBS', 'anything-goes-bbs'), __('Reason', 'anything-goes-bbs'), __('Detail', 'anything-goes-bbs')],
            array_map(static fn(object $row): array => [self::trace_time($row->received_at), $row->area_tag, $row->source_map_peer, $row->source_bbs, $row->reason, $row->detail], $quarantine));
    }

    private static function render_trace_cards(string $area, string $distribution, string $history, bool $received, bool $queued): void
    {
        $rows = [];
        $reasons = [
            'match' => __('Matches current card', 'anything-goes-bbs'),
            'disabled' => __('Card disabled', 'anything-goes-bbs'),
            'blocked_mode_off' => __('FBB blocked mode is off', 'anything-goes-bbs'),
            'personal_only' => __('Personal Mail only', 'anything-goes-bbs'),
            'received_off' => __('Forward received bulletins is off', 'anything-goes-bbs'),
            'area_mismatch' => __('Area does not match', 'anything-goes-bbs'),
            'routing_loop' => __('Peer is in the routing history or is the ingress peer', 'anything-goes-bbs'),
            'distribution_required' => __('An explicit distribution is required', 'anything-goes-bbs'),
            'distribution_mismatch' => __('Distribution does not match', 'anything-goes-bbs'),
        ];
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $card) {
            $decision = self::bulletin_card_decision($area, $distribution, $history, $card, '', $received);
            $rows[] = [(string) ($card['callsign'] ?? ''), $reasons[$decision]];
        }
        echo '<p>' . esc_html($queued
            ? __('Card matching uses the current configuration. Recorded peer deliveries above are the history for this BID.', 'anything-goes-bbs')
            : __('There is no retained outbox row. The card matches below show the current rules and do not establish whether a delivery was previously queued.', 'anything-goes-bbs')) . '</p>';
        self::render_trace_table(__('Current forwarding card matches', 'anything-goes-bbs'), [__('Card', 'anything-goes-bbs'), __('Match result', 'anything-goes-bbs')], $rows);
    }

    private static function trace_time(?string $value): string
    {
        $timestamp = $value ? strtotime($value . ' UTC') : false;
        return $timestamp === false ? '—' : wp_date('Y-m-d H:i:s T', $timestamp, new DateTimeZone('America/Denver'));
    }

    private static function render_trace_table(string $title, array $headings, array $rows): void
    {
        echo '<h2>' . esc_html($title) . '</h2>';
        if (!$rows) {
            echo '<p>' . esc_html__('No records.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($headings as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $value) {
                echo '<td>' . esc_html($value === '' ? '—' : (string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    /** Show quarantined bulletins to administrators without exposing deferred mail. */
    public static function render_quarantine_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to review packet bulletin quarantine.', 'anything-goes-bbs'), '', ['response' => 403]);
        }

        global $wpdb;
        $table = self::quarantine_table();
        $per_page = 25;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $page = max(1, absint($_GET['paged'] ?? 1));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE message_type='B'", $table));
        $pages = max(1, (int) ceil($total / $per_page));
        $page = min($page, $pages);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE message_type=%s ORDER BY id DESC LIMIT %d OFFSET %d",
            $table, 'B', $per_page, ($page - 1) * $per_page));

        echo '<div class="wrap"><h1>' . esc_html__('Anything Goes BBS Bulletin Quarantine', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Review quarantined bulletin messages and their source details. Personal and NTS messages remain in private deferred storage and are not shown here.', 'anything-goes-bbs') . '</p>';
        echo '<p><a class="button" href="#axip-spool">AX/IP inbound spool and bulk actions</a></p>';
        if (!$items) {
            echo '<p>' . esc_html__('No quarantined bulletins are available.', 'anything-goes-bbs') . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('ID', 'anything-goes-bbs') . '</th><th>' . esc_html__('Area', 'anything-goes-bbs') . '</th><th>' . esc_html__('BID', 'anything-goes-bbs') . '</th><th>' . esc_html__('Reason', 'anything-goes-bbs') . '</th><th>' . esc_html__('Source', 'anything-goes-bbs') . '</th><th>' . esc_html__('Received (UTC)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Message review', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
            foreach ($items as $item) {
                $metadata = json_decode((string) $item->message_metadata, true);
                $metadata = is_array($metadata) ? $metadata : [];
                $source = trim((string) $item->source_map_peer);
                if ((string) $item->source_bbs !== '') {
                    $source .= ($source !== '' ? ' · ' : '') . (string) $item->source_bbs;
                }
                echo '<tr><td>' . esc_html((string) $item->id) . '</td><td>' . esc_html((string) $item->area_tag) . '</td><td>' . esc_html((string) $item->bid) . '</td><td><strong>' . esc_html((string) $item->reason) . '</strong><br />' . esc_html((string) $item->detail) . '</td><td>' . esc_html($source !== '' ? $source : '—') . '</td><td>' . esc_html((string) $item->received_at) . '</td><td><details><summary>' . esc_html__('View message', 'anything-goes-bbs') . '</summary>';
                echo '<dl>';
                foreach (['from' => __('From', 'anything-goes-bbs'), 'to' => __('To / area', 'anything-goes-bbs'), 'subject' => __('Subject', 'anything-goes-bbs'), 'at' => __('Route', 'anything-goes-bbs')] as $key => $label) {
                    $value = trim((string) ($metadata[$key] ?? ''));
                    if ($value !== '') {
                        echo '<dt>' . esc_html($label) . '</dt><dd>' . nl2br(esc_html($value), false) . '</dd>';
                    }
                }
                echo '</dl>';
                if ((string) $item->raw_headers !== '') {
                    echo '<h4>' . esc_html__('Routing and control headers', 'anything-goes-bbs') . '</h4><pre>' . esc_html((string) $item->raw_headers) . '</pre>';
                }
                echo '<details><summary>' . esc_html__('Complete received message', 'anything-goes-bbs') . '</summary><pre>' . esc_html((string) $item->raw_message) . '</pre></details>';
                echo '</details></td></tr>';
            }
            echo '</tbody></table>';

            if ($pages > 1) {
                $base_url = add_query_arg('page', 'cm-fido-packet-quarantine', admin_url('admin.php'));
                echo '<nav class="tablenav"><div class="tablenav-pages">';
                if ($page > 1) {
                    echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page - 1, $base_url)) . '">' . esc_html__('Newer quarantined bulletins', 'anything-goes-bbs') . '</a> ';
                }
                /* translators: 1: current page. 2: total pages. */
                echo '<span class="tablenav-pages-text">' . esc_html(sprintf(__('Page %1$d of %2$d', 'anything-goes-bbs'), $page, $pages)) . '</span> ';
                if ($page < $pages) {
                    echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page + 1, $base_url)) . '">' . esc_html__('Older quarantined bulletins', 'anything-goes-bbs') . '</a>';
                }
                echo '</div></nav>';
            }
        }
        self::render_inbound_packet_section();
        echo '</div>';
    }

    public static function spool_url(array $args = []): string
    {
        return add_query_arg(['page' => 'cm-fido-packet-quarantine'] + $args, admin_url('admin.php')) . '#axip-spool';
    }

    private static function render_inbound_packet_section(string $directory = CM_FIDO_AXIP_Inventory::ROOT): void
    {
        echo '<hr><h2 id="axip-spool">AX/IP inbound spool</h2>';
        CM_FIDO_AXIP_Maintenance_Admin::controls();
        echo '<h2>Offline manual controls</h2><p>Preview while the worker runs. Stop the AX/IP worker before moving files or cleaning debug records. Archive preserves the file. Restore returns it for review without replaying it.</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $debug = !empty($_GET['axip_debug']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $archive = !$debug && !empty($_GET['archived']);
        $view = $debug ? ['axip_debug' => 1] : ['archived' => (int) $archive];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $page = max(1, min(100000, absint($_GET['cm_fido_axip_page'] ?? 1)));
        echo '<nav class="subsubsub" style="float:none">';
        foreach (['Pending' => ['archived' => 0], 'Archive' => ['archived' => 1], 'Debug and temporary files' => ['axip_debug' => 1]] as $label => $args) {
            if ($label !== 'Pending') echo ' | ';
            echo '<a href="' . esc_url(self::spool_url($args)) . '"' . ($args === $view ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        if (isset($_GET['moved'])) echo !empty($_GET['moved']) ? '<p>Frame moved.</p>' : '<p>Move refused. Check worker, recovery holds, file changes and permissions.</p>';
        if (!is_dir($directory) || is_link($directory) || !is_readable($directory)) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The default AX/IP inbound spool is unavailable to WordPress. Confirm the worker spool path and directory permissions.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        $resolved_directory = realpath($directory);
        if ($resolved_directory === false) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The AX/IP inbound spool path could not be resolved safely.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        if (isset($_GET['decode_axip']) && is_string($_GET['decode_axip'])) {
            $source = $resolved_directory . ($archive ? '/.quarantine' : '');
            if (is_dir($source) && !is_link($source)) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
                self::render_decoded_axip_record($source, sanitize_text_field(wp_unslash($_GET['decode_axip'])), $view);
            }
        }
        if ($debug) {
            self::render_axip_debug_files($resolved_directory);
            return;
        }
        try {
            $inventory=new CM_FIDO_AXIP_Inventory($resolved_directory);
            $rows=iterator_to_array($inventory->rows($archive,($page-1)*50,51));
        } catch (Throwable $error) {
            echo '<p>Spool unavailable.</p>';
            return;
        }
        CM_FIDO_AXIP_Bulk::controls($archive);
        if (!$rows) echo '<p>No frames on this page.</p>';
        echo '<table class="widefat striped"><thead><tr><th class="column-cb"><input type="checkbox" data-spool-all aria-label="Check eligible files on this page"></th>';
        foreach (['Frame','MAP','From / To','Age','Classification','Recovery','Stored / proposed','Action'] as $label) echo '<th>'.esc_html($label).'</th>';
        echo '</tr></thead><tbody>';
        foreach (array_slice($rows,0,50) as $row) {
            $id=$row['id'];
            echo '<tr><th class="column-cb">';
            if (CM_FIDO_AXIP_Bulk::eligible($row, $archive)) {
                echo '<input type="checkbox" data-spool-frame value="'.esc_attr($id).'" aria-label="Select '.esc_attr($id).'">';
            }
            echo '</th>';
            foreach ([$id,$row['peer'] ?? '',($row['source'] ?? '').' / '.($row['destination'] ?? ''),
                isset($row['age']) ? human_time_diff(time()-$row['age'],time()) : '',$row['kind'] ?? '',
                $row['status'],($row['stored'] ?? 0).' / '.($row['proposals'] ?? 0)] as $value) echo '<td>'.esc_html($value).'</td>';
            echo '<td>';
            $decode = self::spool_url($view + ['cm_fido_axip_page' => $page, 'decode_axip' => $id]);
            echo '<a class="button" href="' . esc_url($decode) . '">Decode Packet</a>';
            if ($row['block']==='') {
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
                foreach (['cm_fido_axip_page'=>$page,'action'=>'cm_fido_spool_move','frame'=>$id,'digest'=>$row['digest'],'operation'=>$archive?'restore':'archive'] as $name=>$value) {
                    echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
                }
                wp_nonce_field('cm_fido_spool_'.$id.$row['digest'].(int)$archive,'_wpnonce',false);
                echo '<button class="button">'.($archive?'Restore':'Archive').'</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        foreach (['Previous'=>$page-1,'Next'=>$page+1] as $label=>$number) {
            if ($number<1 || ($number>$page && count($rows)<=50)) continue;
            echo ' <a href="'.esc_url(self::spool_url($view + ['cm_fido_axip_page' => $number])).'">'.esc_html($label).'</a>';
        }
    }

    private static function render_axip_debug_files(string $resolved_directory): void
    {
        $entries = @scandir($resolved_directory);
        if (!is_array($entries)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('WordPress cannot read the AX/IP inbound spool. Check directory permissions for the web server account.', 'anything-goes-bbs') . '</p></div>';
            return;
        }

        $rows = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || $name === '.fbb-sessions') {
                continue;
            }
            $path = $resolved_directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($path);
            if (!is_array($stat)) {
                continue;
            }
            $is_link = is_link($path);
            $is_regular = !$is_link && (($stat['mode'] & 0170000) === 0100000);
            $record_id = '';
            $state = __('Other entry', 'anything-goes-bbs');
            if (preg_match('/^([0-9]{14}-[a-f0-9]{16})\.json$/D', $name, $matches)) {
                continue; // Pending files are listed only in the recovery-aware inventory.
            } elseif (preg_match('/^([0-9]{14}-[a-f0-9]{16})\.processed\.json$/D', $name, $matches)) {
                $record_id = $matches[1];
                $state = __('Processed debug record', 'anything-goes-bbs');
            } elseif (substr($name, -4) === '.tmp') {
                $state = __('Temporary spool file', 'anything-goes-bbs');
            } elseif ($is_link) {
                $state = __('Symbolic link (not followed)', 'anything-goes-bbs');
            } elseif (($stat['mode'] & 0170000) === 0040000) {
                $state = __('Directory (not opened)', 'anything-goes-bbs');
            }
            $record = $is_regular && $record_id !== '' ? self::read_axip_spool_record($resolved_directory, $name) : null;
            $rows[] = [
                'name' => $name,
                'record_id' => $record_id,
                'state' => $state,
                'record' => $record,
                'size' => $is_regular ? (int) $stat['size'] : null,
                'mtime' => (int) ($stat['mtime'] ?? 0),
            ];
        }
        usort($rows, static function (array $left, array $right): int {
            return ($right['mtime'] <=> $left['mtime']) ?: strcmp((string) $right['name'], (string) $left['name']);
        });

        $per_page = 25;
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per_page));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $page = min(max(1, absint($_GET['cm_fido_axip_page'] ?? 1)), $pages);
        $page_rows = array_slice($rows, ($page - 1) * $per_page, $per_page);
        $base_url = self::spool_url(['axip_debug' => 1]);
        /* translators: Number of bulletin entries. */
        echo '<p><code>' . esc_html($resolved_directory) . '</code> · ' . esc_html(sprintf(_n('%s entry', '%s entries', $total, 'anything-goes-bbs'), number_format_i18n($total))) . '</p>';
        if (!$page_rows) {
            echo '<p>' . esc_html__('The AX/IP inbound spool is empty.', 'anything-goes-bbs') . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Spool record', 'anything-goes-bbs') . '</th><th>' . esc_html__('Packet from', 'anything-goes-bbs') . '</th><th>' . esc_html__('Packet to', 'anything-goes-bbs') . '</th><th>' . esc_html__('AX.25 frame type', 'anything-goes-bbs') . '</th><th>' . esc_html__('Received (UTC)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Peer / path', 'anything-goes-bbs') . '</th><th>' . esc_html__('UDP endpoint', 'anything-goes-bbs') . '</th><th>' . esc_html__('State / size', 'anything-goes-bbs') . '</th><th>' . esc_html__('Action', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
            foreach ($page_rows as $row) {
                $record = is_array($row['record']) ? $row['record'] : [];
                $frame = isset($record['frame_base64']) && is_string($record['frame_base64']) ? base64_decode($record['frame_base64'], true) : false;
                $decoded = is_string($frame) && strlen($frame) <= 4096 ? self::decode_ax25_frame($frame) : null;
                $from = (string) ($record['source'] ?? '—');
                $to = (string) ($record['destination'] ?? '—');
                $type = is_array($decoded) ? (string) $decoded['type'] : (isset($record['frame_base64']) ? __('Undecodable frame', 'anything-goes-bbs') : (empty($row['record_id']) ? (string) $row['state'] : __('Invalid spool record', 'anything-goes-bbs')));
                $received = is_string($record['received_at'] ?? null) ? (string) $record['received_at'] : '—';
                $peer_path = trim((string) ($record['peer_callsign'] ?? ''));
                $digipeaters = is_array($record['digipeaters'] ?? null) ? array_filter($record['digipeaters'], 'is_string') : [];
                if ($digipeaters) {
                    $peer_path .= ($peer_path !== '' ? ' · ' : '') . implode(' → ', $digipeaters);
                }
                $endpoint = trim((string) ($record['remote_address'] ?? ''));
                if (isset($record['remote_port']) && is_scalar($record['remote_port'])) {
                    $endpoint .= ':' . (string) $record['remote_port'];
                }
                $endpoint .= isset($record['listener_port']) && is_scalar($record['listener_port']) ? ' · ' . __('listener', 'anything-goes-bbs') . ' ' . (string) $record['listener_port'] : '';
                $row_state = (string) $row['state'];
                if (isset($record['processing_result']) && is_string($record['processing_result'])) {
                    $row_state .= ' · ' . $record['processing_result'];
                }
                echo '<tr><td><code>' . esc_html((string) $row['name']) . '</code></td><td>' . esc_html($from) . '</td><td>' . esc_html($to) . '</td><td>' . esc_html($type) . (isset($decoded['pid']) ? '<br />PID ' . esc_html(sprintf('0x%02X', (int) $decoded['pid'])) : '') . '</td><td>' . esc_html($received) . '</td><td>' . esc_html($peer_path !== '' ? $peer_path : '—') . '</td><td>' . esc_html($endpoint !== '' ? $endpoint : '—') . '</td><td>' . esc_html($row_state) . '<br />' . esc_html($row['size'] !== null ? size_format((int) $row['size']) : '—') . '</td><td>';
                if ($row['record_id'] !== '' && $row['record'] !== null && (int) $row['size'] <= 65536) {
                    $decode_url = self::spool_url(['axip_debug' => 1, 'cm_fido_axip_page' => $page, 'decode_axip' => $row['record_id']]);
                    echo '<a class="button" href="' . esc_url($decode_url) . '">' . esc_html__('Decode Packet', 'anything-goes-bbs') . '</a>';
                } else {
                    echo '—';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            if ($pages > 1) {
                echo '<nav class="tablenav"><div class="tablenav-pages">';
                if ($page > 1) {
                    echo '<a class="button" href="' . esc_url(add_query_arg('cm_fido_axip_page', $page - 1, $base_url)) . '">' . esc_html__('Newer records', 'anything-goes-bbs') . '</a> ';
                }
                /* translators: 1: current page. 2: total pages. */
                echo '<span class="tablenav-pages-text">' . esc_html(sprintf(__('Page %1$d of %2$d', 'anything-goes-bbs'), $page, $pages)) . '</span> ';
                if ($page < $pages) {
                    echo '<a class="button" href="' . esc_url(add_query_arg('cm_fido_axip_page', $page + 1, $base_url)) . '">' . esc_html__('Older records', 'anything-goes-bbs') . '</a>';
                }
                echo '</div></nav>';
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        if (isset($_GET['axip_cleanup_removed']) || isset($_GET['axip_cleanup_error'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
            if (isset($_GET['axip_cleanup_error'])) {
                echo '<div class="notice notice-error inline"><p>' . esc_html__('The spool cleanup could not run. Stop the worker and check the AX/IP spool directory and permissions.', 'anything-goes-bbs') . '</p></div>';
            } else {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
                $removed = max(0, absint($_GET['axip_cleanup_removed']));
                echo '<div class="notice notice-success inline"><p>' . esc_html(sprintf(
                    /* translators: Number of old spool files removed. */
                    _n('Safe cleanup removed %s old spool file.', 'Safe cleanup removed %s old spool files.', $removed, 'anything-goes-bbs'),
                    number_format_i18n($removed)
                )) . ' ' . esc_html__('Active or ambiguous packet transfers were retained.', 'anything-goes-bbs') . '</p></div>';
            }
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="cm-fido-axip-cleanup-form">';
        wp_nonce_field('cm_fido_cleanup_axip_spool');
        echo '<input type="hidden" name="action" value="cm_fido_cleanup_axip_spool" />';
        echo '<p>' . esc_html__('Permanently remove temporary files older than one hour and handled debug records older than seven days. Pending and archived frames are never deleted.', 'anything-goes-bbs') . '</p>';
        submit_button(__('Clean old debug and temporary files', 'anything-goes-bbs'), 'secondary', 'submit', false);
        echo '</form>';
    }

    /** Run administrator-requested, age-bounded cleanup of safely classified spool files. */
    public static function cleanup_axip_spool_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to clean the AX/IP spool.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_cleanup_axip_spool');
        $result = self::cleanup_safe_axip_spool_records();
        $notice = $result['error'] === '' ? ['axip_cleanup_removed' => $result['removed']] : ['axip_cleanup_error' => 1];
        wp_safe_redirect(self::spool_url(['axip_debug' => 1] + $notice));
        exit;
    }

    /** Delete only expired temporary/processed records. */
    private static function cleanup_safe_axip_spool_records(string $directory = CM_FIDO_AXIP_Inventory::ROOT): array
    {
        $result = ['removed' => 0, 'error' => ''];
        if (!is_dir($directory) || is_link($directory) || !is_readable($directory) || !wp_is_writable($directory)) {
            $result['error'] = 'spool_unavailable';
            return $result;
        }
        $directory = realpath($directory);
        if ($directory === false) {
            $result['error'] = 'spool_unavailable';
            return $result;
        }
        try {
            $lock = CM_FIDO_AXIP_Inventory::lock($directory);
            $claims = CM_FIDO_FBB_Recovery_DB::frameInventory();
        } catch (Throwable $error) {
            $result['error'] = 'inventory_unavailable';
            return $result;
        }
        $session_protection = self::axip_session_protection($directory . '/.fbb-sessions');
        if ($session_protection === null) return ['removed' => 0, 'error' => 'session_unavailable'];
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            $result['error'] = 'spool_unreadable';
            return $result;
        }
        $now = time();
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($path);
            if (!is_array($stat) || is_link($path) || (($stat['mode'] & 0170000) !== 0100000)) {
                continue;
            }
            $id = explode('.', $name, 2)[0];
            if (isset($claims[$id]) || isset($session_protection['queue_ids'][$id])) continue;
            $mtime = (int) ($stat['mtime'] ?? 0);
            $remove = false;
            if (substr($name, -4) === '.tmp') {
                $remove = $mtime > 0 && $now - $mtime >= HOUR_IN_SECONDS;
            } elseif (preg_match('/^([0-9]{14}-[a-f0-9]{16})\.processed\.json$/D', $name)) {
                $record = self::read_axip_spool_record($directory, $name);
                $processed = is_array($record) ? strtotime((string) ($record['processed_at'] ?? '')) : false;
                $remove = is_array($record) && !self::axip_record_is_session_protected($record, $id, $session_protection)
                    && (string) ($record['processing_result'] ?? '') === 'handled'
                    && $processed !== false && $now - $processed >= 7 * DAY_IN_SECONDS;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Count only successful unlinks of validated local spool records.
            if ($remove && @unlink($path)) {
                $result['removed']++;
            }
        }
        return $result;
    }

    /** Load FBB session queue references so cleanup never deletes recoverable frames. */
    public static function axip_session_protection(string $directory): ?array
    {
        if (!is_dir($directory)) {
            return ['queue_ids' => [], 'active_peers' => []];
        }
        if (is_link($directory) || !is_readable($directory)) {
            return null;
        }
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            return null;
        }
        $protection = ['queue_ids' => [], 'active_peers' => []];
        foreach ($entries as $name) {
            if (!preg_match('/^[a-f0-9]{64}\.json$/D', $name)) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($path);
            if (!is_array($stat) || is_link($path) || (($stat['mode'] & 0170000) !== 0100000) || (int) $stat['size'] > 4194304) {
                continue;
            }
            $json = @file_get_contents($path);
            $session = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($session)) {
                continue;
            }
            $peer = strtoupper(trim((string) ($session['peer'] ?? '')));
            foreach ((array) ($session['pending_queue_ids'] ?? []) as $id) {
                if (is_string($id) && preg_match('/^[0-9]{14}-[a-f0-9]{16}$/D', $id)) {
                    $protection['queue_ids'][$id] = true;
                }
            }
            if ($peer !== '' && (!empty($session['active']) || !empty($session['receiving']) || !empty($session['proposals']))) {
                $protection['active_peers'][$peer] = true;
            }
        }
        return $protection;
    }

    private static function axip_record_is_session_protected(array $record, string $id, array $protection): bool
    {
        $peer = strtoupper(trim((string) ($record['peer_callsign'] ?? '')));
        return isset($protection['queue_ids'][$id]) || ($peer !== '' && isset($protection['active_peers'][$peer]));
    }

    /** Read a bounded JSON record with a strict spool filename; never follow symlinks. */
    private static function read_axip_spool_record(string $directory, string $filename): ?array
    {
        if (!preg_match('/^[0-9]{14}-[a-f0-9]{16}(?:\.processed)?\.json$/D', $filename)) {
            return null;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        $stat = @lstat($path);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || is_link($path) || (int) $stat['size'] > 65536) {
            return null;
        }
        $real_path = realpath($path);
        if ($real_path === false || dirname($real_path) !== $directory || !is_readable($real_path)) {
            return null;
        }
        $contents = @file_get_contents($real_path);
        if (!is_string($contents) || strlen($contents) !== (int) $stat['size']) {
            return null;
        }
        $record = json_decode($contents, true);
        if (!is_array($record) || !isset($record['frame_base64']) || !is_string($record['frame_base64'])) {
            return null;
        }
        return $record;
    }

    /** Decode AX.25 addresses, control/PID and information bytes for display only. */
    public static function decode_ax25_frame(string $frame): ?array
    {
        $length = strlen($frame);
        if ($length < 15 || $length > 4096) {
            return null;
        }
        $addresses = [];
        $offset = 0;
        $closed = false;
        while ($offset + 7 <= $length && count($addresses) < 10) {
            $field = substr($frame, $offset, 7);
            $call = '';
            for ($index = 0; $index < 6; $index++) {
                $char = chr(ord($field[$index]) >> 1);
                $call .= preg_match('/^[A-Z0-9 ]$/', $char) ? $char : '?';
            }
            $call = rtrim($call);
            $ssid = (ord($field[6]) >> 1) & 0x0F;
            $addresses[] = $call . ($ssid > 0 ? '-' . $ssid : '');
            $offset += 7;
            if ((ord($field[6]) & 1) === 1) {
                $closed = true;
                break;
            }
        }
        if (!$closed || count($addresses) < 2 || $offset >= $length) {
            return null;
        }
        $control = ord($frame[$offset]);
        $pid = null;
        $payload = '';
        if (($control & 1) === 0) {
            $type = sprintf('I-frame N(S)=%d N(R)=%d', ($control >> 1) & 7, ($control >> 5) & 7);
            if ($offset + 1 < $length) {
                $pid = ord($frame[$offset + 1]);
                $payload = substr($frame, $offset + 2);
            }
        } elseif (($control & 3) === 1) {
            $subtype = $control & 0x0F;
            $type = [1 => 'RR', 5 => 'RNR', 9 => 'REJ', 13 => 'SREJ'][$subtype] ?? sprintf('S-frame 0x%02X', $control);
        } else {
            $u = $control & 0xEF;
            $labels = [0x2F => 'SABM', 0x63 => 'UA', 0x43 => 'DISC', 0x0F => 'DM', 0x87 => 'FRMR', 0x03 => 'UI', 0x6F => 'SABME'];
            $type = $labels[$u] ?? sprintf('U-frame 0x%02X', $control);
            if ($u === 0x03 && $offset + 1 < $length) {
                $pid = ord($frame[$offset + 1]);
                $payload = substr($frame, $offset + 2);
            }
        }
        return [
            'addresses' => $addresses,
            'control' => $control,
            'pid' => $pid,
            'payload' => $payload,
            'type' => $type,
        ];
    }

    private static function render_decoded_axip_record(string $directory, string $record_id, array $view): void
    {
        echo '<h3>' . esc_html__('Decoded AX/IP packet', 'anything-goes-bbs') . '</h3>';
        if (!preg_match('/^[0-9]{14}-[a-f0-9]{16}$/D', $record_id)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('That AX/IP spool record identifier is invalid.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        $record = isset($view['axip_debug']) ? null : self::read_axip_spool_record($directory, $record_id . '.json');
        if ($record === null && empty($view['archived'])) {
            $record = self::read_axip_spool_record($directory, $record_id . '.processed.json');
        }
        if ($record === null) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('That AX/IP spool record is no longer available or is not a valid record.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        $frame = base64_decode((string) $record['frame_base64'], true);
        $decoded = is_string($frame) ? self::decode_ax25_frame($frame) : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $back_url = self::spool_url($view + ['cm_fido_axip_page' => max(1, absint($_GET['cm_fido_axip_page'] ?? 1))]);
        echo '<p><a class="button" href="' . esc_url($back_url) . '">← ' . esc_html__('Back to AX/IP inbound spool', 'anything-goes-bbs') . '</a></p>';
        echo '<dl class="cm-fido-axip-record-summary">';
        foreach ([
            __('Received (UTC)', 'anything-goes-bbs') => (string) ($record['received_at'] ?? '—'),
            __('Packet from', 'anything-goes-bbs') => (string) ($record['source'] ?? '—'),
            __('Packet to', 'anything-goes-bbs') => (string) ($record['destination'] ?? '—'),
            __('Digipeaters', 'anything-goes-bbs') => implode(' → ', array_filter(is_array($record['digipeaters'] ?? null) ? $record['digipeaters'] : [], 'is_string')),
            __('MAP peer', 'anything-goes-bbs') => (string) ($record['peer_callsign'] ?? '—'),
            __('UDP endpoint', 'anything-goes-bbs') => trim((string) ($record['remote_address'] ?? '')) . (isset($record['remote_port']) ? ':' . (string) $record['remote_port'] : ''),
            __('Listener port', 'anything-goes-bbs') => (string) ($record['listener_port'] ?? '—'),
            __('Frame type', 'anything-goes-bbs') => is_array($decoded) ? (string) $decoded['type'] : __('Unable to decode AX.25 frame', 'anything-goes-bbs'),
            __('Frame length', 'anything-goes-bbs') => is_string($frame) ? number_format_i18n(strlen($frame)) . ' ' . __('bytes (without FCS)', 'anything-goes-bbs') : '—',
            __('Processing result', 'anything-goes-bbs') => (string) ($record['processing_result'] ?? __('Still pending or not yet handled', 'anything-goes-bbs')),
            __('Processed at', 'anything-goes-bbs') => (string) ($record['processed_at'] ?? '—'),
        ] as $label => $value) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value !== '' ? $value : '—') . '</dd>';
        }
        if (!is_array($decoded)) {
            echo '</dl><div class="notice notice-warning inline"><p>' . esc_html__('The saved frame bytes could not be decoded as a bounded AX.25 frame.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        echo '<dt>' . esc_html__('AX.25 address fields', 'anything-goes-bbs') . '</dt><dd>' . esc_html(implode(' → ', $decoded['addresses'])) . '</dd>';
        echo '<dt>' . esc_html__('Control byte', 'anything-goes-bbs') . '</dt><dd>' . esc_html(sprintf('0x%02X', (int) $decoded['control'])) . '</dd>';
        if ($decoded['pid'] !== null) {
            echo '<dt>' . esc_html__('PID', 'anything-goes-bbs') . '</dt><dd>' . esc_html(sprintf('0x%02X', (int) $decoded['pid'])) . '</dd>';
        }
        echo '</dl><h4>' . esc_html__('Information payload', 'anything-goes-bbs') . '</h4>';
        if ($decoded['pid'] === null) {
            echo '<p>' . esc_html__('This frame does not contain an information payload.', 'anything-goes-bbs') . '</p>';
        } else {
            $payload = (string) $decoded['payload'];
            $readable = str_replace(["\x01", "\x00"], ['^A', ''], $payload);
            $readable = preg_replace('/[\x02-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $readable) ?? $readable;
            echo '<pre>' . esc_html($readable) . '</pre><details><summary>' . esc_html__('Payload hex', 'anything-goes-bbs') . '</summary><pre>' . esc_html(chunk_split(bin2hex($payload), 2, ' ')) . '</pre></details>';
        }
        echo '<p>' . esc_html__('Decode view only: the spool record was not processed, changed, or removed.', 'anything-goes-bbs') . '</p>';
    }

    public static function register_routes(): void
    {
        add_rewrite_rule('^[bB]/([0-9]+)/?$', 'index.php?cm_fido_route=packet-bulletin-short&cm_fido_bulletin_number=$matches[1]', 'top');
        CM_FIDO_BBS_URL::addRule('/packet/bulletins/([^/]+)/([0-9]+)/?$', 'index.php?cm_fido_route=packet-bulletin-message&cm_fido_bulletin_area=$matches[1]&cm_fido_bulletin_number=$matches[2]');
        CM_FIDO_BBS_URL::addRule('/packet/bulletins/compose/?$', 'index.php?cm_fido_route=packet-bulletin-compose');
        CM_FIDO_BBS_URL::addRule('/packet/bulletins/([^/]+)/?$', 'index.php?cm_fido_route=packet-bulletin-area&cm_fido_bulletin_area=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/packet/bulletins/?$', 'index.php?cm_fido_route=packet-bulletins');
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
        if (!in_array((string) get_query_var('cm_fido_route'), ['packet-bulletins', 'packet-bulletin-area', 'packet-bulletin-message', 'packet-bulletin-compose'], true)) {
            return;
        }
        if ((string) get_query_var('cm_fido_route') === 'packet-bulletin-area') {
            wp_enqueue_script('cm-fido-mark-read', CM_FIDO_URL . 'assets/cm-fido-mark-read.js', [], CM_FIDO_VERSION, true);
        }
        $path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        wp_enqueue_style('cm-fido-netmail', CM_FIDO_URL . 'assets/cm-fido-netmail.css', [], is_file($path) ? (string) filemtime($path) : CM_FIDO_VERSION);
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!in_array($route, ['packet-bulletins', 'packet-bulletin-area', 'packet-bulletin-message', 'packet-bulletin-compose', 'packet-bulletin-short'], true)) {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (empty($settings['enable_packet_mail'])) {
            status_header(404);
            nocache_headers();
            CM_FIDO_Page_Layout::header();
            echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content"><section class="cm-fido-packet-pages"><h1>' . esc_html__('Packet station unavailable', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Amateur Radio Packet Mail is currently disabled.', 'anything-goes-bbs') . '</p></section></div></main>';
            CM_FIDO_Page_Layout::footer();
            exit;
        }

        if ($route === 'packet-bulletin-short') {
            $entry = CM_FIDO_JS8_Bulletins::article(absint(get_query_var('cm_fido_bulletin_number')), false);
            if ($entry !== null) {
                nocache_headers();
                wp_safe_redirect(self::message_url($entry->area_tag, (int) $entry->message_number), 302);
                exit;
            }
            status_header(404);
            nocache_headers();
            CM_FIDO_Page_Layout::header();
            self::render_not_found();
            CM_FIDO_Page_Layout::footer();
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
            if ($message) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $wpdb->query($wpdb->prepare(
                    'INSERT IGNORE INTO %i (user_id,bulletin_id) VALUES (%d,%d)',
                    self::bulletin_reads_table(), get_current_user_id(), (int) $message->id));
            }
        } elseif (in_array($route, ['packet-bulletins', 'packet-bulletin-compose'], true) || $area) {
            status_header(200);
        } else {
            status_header(404);
        }
        if ($route === 'packet-bulletin-area' && $area) {
            CM_FIDO_Page_Layout::save_message_filter('packet', self::area_url((string) $area->area_tag));
        }
        nocache_headers();
        CM_FIDO_Page_Layout::header();
        echo '<div class="cm-fido-netmail cm-fido-echomail cm-fido-packet-bulletins">';
        if ($route === 'packet-bulletin-compose') {
            self::render_bulletin_compose();
        } elseif ($route === 'packet-bulletins') {
            self::render_areas();
        } elseif (!$area) {
            self::render_not_found();
        } elseif ($route === 'packet-bulletin-area') {
            self::render_area($area);
        } else {
            self::render_message($area, $message);
        }
        echo '</div>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function find_enabled_area(string $tag)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare(
            'SELECT id,area_tag,display_name FROM %i WHERE area_tag=%s AND enabled=1 LIMIT 1',
            self::areas_table(), $tag));
    }

    private static function find_bulletin(int $area_id, int $message_number)
    {
        global $wpdb;
        if ($message_number < 1) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE area_id=%d AND message_number=%d LIMIT 1',
            self::bulletins_table(), $area_id, $message_number));
    }

    private static function areas_url(): string
    {
        return CM_FIDO_BBS_URL::url('packet/bulletins/');
    }

    private static function area_url(string $tag): string
    {
        return CM_FIDO_BBS_URL::url('packet/bulletins/' . rawurlencode($tag) . '/');
    }

    private static function message_url(string $tag, int $number): string
    {
        return CM_FIDO_BBS_URL::url('packet/bulletins/' . rawurlencode($tag) . '/' . $number . '/');
    }

    /** Resolve an effective UTC date while preserving the local receipt date. */
    public static function bulletin_date_fields(string $date, string $routingBody, string $received): array
    {
        $utc = new DateTimeZone('UTC');
        $parse = static function (string $format, string $value) use ($utc): ?DateTimeImmutable {
            $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
            return $parsed !== false && $parsed->format($format) === $value ? $parsed : null;
        };

        $date = trim(str_replace("\0", '', $date));
        foreach (['Y/m/d H:i', 'Y/m/d H:i:s', 'd M y H:i:s \U\T\C'] as $format) {
            $posted = $parse($format, $date);
            if ($posted !== null && (int) $posted->format('Y') >= 1000) {
                return ['message_date_utc' => $posted->format('Y-m-d H:i:s'), 'message_date_source' => 'message'];
            }
        }

        $oldest = null;
        $receiptYear = (int) substr($received, 0, 4);
        foreach (preg_split('/\r\n|\n|\r/', ltrim($routingBody, "\r\n")) ?: [] as $line) {
            if (stripos($line, 'R:') !== 0) {
                break;
            }
            if (!preg_match('/^R:\s*(\d{2}|\d{4})(\d{4})\/(\d{4})Z(?=\s|@|$)/i', $line, $match)) {
                continue;
            }
            $year = (int) $match[1];
            if (strlen($match[1]) === 2) {
                $year += intdiv($receiptYear, 100) * 100;
                if ($year > $receiptYear + 1) {
                    $year -= 100;
                }
            }
            $hop = $year >= 1000 ? $parse('Ymd Hi', sprintf('%04d%s %s', $year, $match[2], $match[3])) : null;
            if ($hop !== null && ($oldest === null || $hop < $oldest)) {
                $oldest = $hop;
            }
        }
        return $oldest !== null
            ? ['message_date_utc' => $oldest->format('Y-m-d H:i:s'), 'message_date_source' => 'routing']
            : ['message_date_utc' => $received, 'message_date_source' => 'received'];
    }

    private static function backfill_bulletin_dates(?int $areaId = null): void
    {
        global $wpdb;
        $table = self::bulletins_table();
        $filter = $areaId === null ? '' : $wpdb->prepare(' AND area_id = %d', $areaId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional SQL clauses and sort expressions are fixed in this method.
            $wpdb->prepare("SELECT id, subject, message_date, raw_message, received_at FROM %i
             WHERE message_date_utc IS NULL{$filter} ORDER BY id LIMIT 100", $table),
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );
        foreach ((array) $rows as $row) {
            $raw = ltrim((string) $row['raw_message'], "\r\n");
            $firstLine = substr($raw, 0, strcspn($raw, "\r\n"));
            $headers = preg_split('/\r\n\r\n|\n\n|\r\r/', $raw, 2)[0];
            $isB2 = preg_match('/^MID\s*:/im', $headers) && preg_match('/^TYPE\s*:/im', $headers)
                && preg_match('/^BODY\s*:/im', $headers);
            if (stripos($firstLine, 'R:') !== 0 && trim($firstLine) === (string) $row['subject']) {
                $raw = substr($raw, strlen($firstLine));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update($table, self::bulletin_date_fields(
                (string) $row['message_date'],
                $isB2 ? '' : $raw,
                (string) $row['received_at']
            ), ['id' => (int) $row['id'], 'message_date_utc' => null]);
        }
    }

    private static function bulletin_date_label(string $source): string
    {
        if ($source === 'message') {
            return __('Posted', 'anything-goes-bbs');
        }
        if ($source === 'routing') {
            return __('Earliest routing date', 'anything-goes-bbs');
        }
        return __('Received', 'anything-goes-bbs');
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
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::areas_url()) . '">← ' . esc_html__('All bulletin areas', 'anything-goes-bbs') . '</a>';
        echo '<div class="cm-fido-mail-empty">' . esc_html__('That bulletin area or message is not available.', 'anything-goes-bbs') . '</div>';
    }

    private static function render_areas(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $areas = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id,a.area_tag,a.display_name,COUNT(b.id) AS bulletin_count,
                COUNT(b.id)-COUNT(r.bulletin_id) AS unread_count,MAX(b.received_at) AS latest_received_at
             FROM %i a LEFT JOIN %i b ON b.area_id=a.id
             LEFT JOIN %i r ON r.bulletin_id=b.id AND r.user_id=%d
             WHERE a.enabled=1 GROUP BY a.id,a.area_tag,a.display_name ORDER BY a.area_tag ASC',
            self::areas_table(), self::bulletins_table(), self::bulletin_reads_table(), get_current_user_id()));
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_Menu_Standard::url('messaging')) . '">← ' . esc_html__('Messaging', 'anything-goes-bbs') . '</a><h1>' . esc_html__('Bulletin areas', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Browse public bulletins received over the packet network.', 'anything-goes-bbs') . '</p></header>';
        if ($areas && self::current_user_can_compose_bulletins()) {
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/bulletins/compose/')) . '">' . esc_html__('Compose a bulletin', 'anything-goes-bbs') . '</a></p>';
        }
        if (!$areas) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No bulletin areas are available yet.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $preferences = CM_FIDO_QWK_Web::open_area_preferences('packet');
        $columns = [__('Area', 'anything-goes-bbs'), __('Unread', 'anything-goes-bbs'),
            __('Total', 'anything-goes-bbs'), __('Latest bulletin', 'anything-goes-bbs')];
        if ($preferences !== null) {
            $columns[] = __('Preferences', 'anything-goes-bbs');
            echo '<div class="echo-bulk">';
            CM_FIDO_Page_Layout::area_preference_controls();
            echo '</div>';
        }
        CM_FIDO_Page_Layout::open_list(__('Packet bulletin areas', 'anything-goes-bbs'), 'bulletin-areas', $columns);
        foreach ($areas as $area) {
            $tag = (string) $area->area_tag;
            $unread = (int) $area->unread_count;
            $latest = $area->latest_received_at !== null ? self::format_received((string) $area->latest_received_at) : '';
            $cells = [
                static fn() => CM_FIDO_Page_Layout::area_cell(self::area_url($tag), $tag, (string) $area->display_name),
                static fn() => CM_FIDO_Page_Layout::unread_count($unread),
                number_format_i18n((int) $area->bulletin_count),
                $latest ?: __('No messages yet', 'anything-goes-bbs'),
            ];
            if ($preferences !== null) {
                $cells[] = static fn() => CM_FIDO_QWK_Web::area_preference_checkboxes($preferences[(int) $area->id] ?? null, $tag);
            }
            CM_FIDO_Page_Layout::list_row($columns, $cells, $unread > 0);
        }
        CM_FIDO_Page_Layout::close_list();
        if ($preferences !== null) {
            CM_FIDO_QWK_Web::close_area_preferences();
        }
    }

    private static function render_area($area): void
    {
        global $wpdb;
        $page = max(1, absint(get_query_var('cm_fido_bulletin_page')));
        self::backfill_bulletin_dates((int) $area->id);
        $unread_only = CM_FIDO_Page_Layout::unread_only('packet');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT b.id,b.message_number,b.from_field,b.subject,b.received_at,b.message_date_utc,b.message_date_source,r.bulletin_id IS NULL AS is_unread
             FROM %i b LEFT JOIN %i r ON r.bulletin_id=b.id AND r.user_id=%d
             WHERE b.area_id=%d AND (%d=0 OR r.bulletin_id IS NULL)
             ORDER BY COALESCE(b.message_date_utc,b.received_at) DESC,b.message_number DESC LIMIT %d OFFSET %d',
            self::bulletins_table(), self::bulletin_reads_table(), get_current_user_id(), (int) $area->id, (int) $unread_only, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
        $tag = (string) $area->area_tag;
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::areas_url()) . '">← ' . esc_html__('All bulletin areas', 'anything-goes-bbs') . '</a>';
        echo '<header class="cm-fido-mail-heading"><div class="cm-fido-mail-title-row"><div><span class="cm-fido-field-label">' . esc_html($tag) . '</span><h1>' . esc_html($area->display_name !== '' ? (string) $area->display_name : $tag) . '</h1></div></div><p>' . esc_html__('Public packet bulletins, newest message date first.', 'anything-goes-bbs') . '</p></header>';
        if (self::current_user_can_compose_bulletins()) {
            $compose_url = add_query_arg('area', $tag, CM_FIDO_BBS_URL::url('packet/bulletins/compose/'));
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url($compose_url) . '">' . esc_html__('Compose a bulletin in this area', 'anything-goes-bbs') . '</a></p>';
        }
        CM_FIDO_Page_Layout::message_filter(self::area_url($tag), $unread_only);
        CM_FIDO_Page_Layout::mark_all_read_form(self::MARK_ALL_READ, (int) $area->id,
            __('Mark all bulletins in this area as read?', 'anything-goes-bbs'));
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html($unread_only ? __('No unread bulletins on this page.', 'anything-goes-bbs') : __('There are no bulletins on this page.', 'anything-goes-bbs')) . '</div>';
        }
        if ($rows) {
            $columns = [__('ID', 'anything-goes-bbs'), __('From', 'anything-goes-bbs'),
                __('Subject', 'anything-goes-bbs'), __('Date and time', 'anything-goes-bbs')];
            CM_FIDO_Page_Layout::open_list(__('Packet bulletins', 'anything-goes-bbs'), 'echo-messages', $columns);
            foreach ($rows as $row) {
                $number = (int) $row->message_number;
                $dateUtc = (string) ($row->message_date_utc ?? $row->received_at);
                $date = self::format_received($dateUtc);
                $dateLabel = self::bulletin_date_label((string) ($row->message_date_source ?? ''));
                CM_FIDO_Page_Layout::list_row($columns, [
                    '#' . number_format_i18n($number), $row->from_field,
                    static function () use ($tag, $number, $row): void {
                        echo '<a href="' . esc_url(self::message_url($tag, $number)) . '">' . esc_html(self::display_bulletin_subject((string) $row->subject)) . '</a>';
                        if (!empty($row->is_unread)) echo ' <span class="mailbox-unread">' . esc_html__('Unread', 'anything-goes-bbs') . '</span>';
                    },
                    static function () use ($dateUtc, $dateLabel, $date): void {
                        echo '<time datetime="' . esc_attr(gmdate('c', strtotime($dateUtc . ' UTC'))) . '" title="' . esc_attr($dateLabel) . '">' . esc_html($date) . '</time>';
                    },
                ], !empty($row->is_unread));
            }
            CM_FIDO_Page_Layout::close_list();
        }
        if ($page > 1 || count($rows) === self::PAGE_SIZE) {
            echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('Bulletin pages', 'anything-goes-bbs') . '">';
            if ($page > 1) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_bulletin_page', $page - 1, self::area_url($tag))) . '">' . esc_html__('Newer messages', 'anything-goes-bbs') . '</a>';
            }
            if (count($rows) === self::PAGE_SIZE) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_bulletin_page', $page + 1, self::area_url($tag))) . '">' . esc_html__('Older messages', 'anything-goes-bbs') . '</a>';
            }
            echo '</nav>';
        }
    }

    public static function mark_all_read_action(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Use the Mark All Read button in the bulletin area.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        $area_id = absint($_POST['area_id'] ?? 0);
        check_admin_referer(self::MARK_ALL_READ . '_' . $area_id);
        global $wpdb;
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        $areas = self::areas_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $tag = empty($settings['enable_packet_mail']) ? null : $wpdb->get_var($wpdb->prepare(
            "SELECT area_tag FROM %i WHERE id=%d AND enabled=1",
            $areas, $area_id));
        if ($tag === null) {
            wp_die(esc_html__('That bulletin area is not available.', 'anything-goes-bbs'), '', ['response' => 404]);
        }

        if (!self::mark_area_read_through(get_current_user_id(), $area_id, PHP_INT_MAX)) {
            wp_die(esc_html__('The read status could not be saved. Please try again.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        wp_safe_redirect(self::area_url((string) $tag), 303);
        exit;
    }

    public static function mark_area_read_through(int $reader, int $area, int $latest): bool
    {
        global $wpdb;
        $reads = self::bulletin_reads_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (user_id,bulletin_id)
             SELECT %d,b.id FROM %i b INNER JOIN %i a ON a.id=b.area_id
             LEFT JOIN %i r ON r.user_id=%d AND r.bulletin_id=b.id
             WHERE b.area_id=%d AND a.enabled=1 AND b.message_type='B' AND b.message_number<=%d AND r.bulletin_id IS NULL
             ON DUPLICATE KEY UPDATE bulletin_id=%i.bulletin_id",
            $reads, $reader, self::bulletins_table(), self::areas_table(), $reads, $reader, $area, $latest, $reads)) !== false;
    }

    private static function adjacent_message_url(string $tag, int $area_id, object $message, bool $newer): ?string
    {
        global $wpdb;
        $operator = $newer ? '>' : '<';
        $order = $newer ? 'ASC' : 'DESC';
        $date = self::LIST_DATE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $number = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional SQL clauses and sort expressions are fixed in this method.
            "SELECT b.message_number FROM %i b WHERE b.area_id=%d
             AND ({$date},b.message_number) {$operator} (%s,%d)
             ORDER BY {$date} {$order},b.message_number {$order} LIMIT 1",
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::bulletins_table(), $area_id, (string) ($message->message_date_utc ?? $message->received_at), (int) $message->message_number
        ));
        return $number > 0 ? self::message_url($tag, $number) : null;
    }

    private static function display_bulletin_subject(string $subject): string
    {
        return $subject === '' || preg_match('/^R:\d{6}\/\d{4}/i', $subject)
            ? __('(no subject)', 'anything-goes-bbs')
            : $subject;
    }

    private static function render_message($area, $message): void
    {
        $tag = (string) $area->area_tag;
        echo '<a class="cm-fido-mail-back" href="' . esc_url(self::area_url($tag)) . '">← ' . esc_html__('Back to bulletin area', 'anything-goes-bbs') . '</a>';
        if (!$message) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('That bulletin message is not available.', 'anything-goes-bbs') . '</div>';
            return;
        }
        $previous = self::adjacent_message_url($tag, (int) $area->id, $message, true);
        $next = self::adjacent_message_url($tag, (int) $area->id, $message, false);
        CM_FIDO_Page_Layout::message_navigation($previous, $next);
        $subject = self::display_bulletin_subject((string) $message->subject);
        $reply_urls = self::reply_urls($tag, $message);
        /* translators: Bulletin sender callsign. */
        echo '<article class="cm-fido-message-view"><header><p class="cm-fido-field-label">' . esc_html($tag . ' · #' . (int) $message->message_number) . '</p><h1>' . esc_html($subject) . '</h1><p>' . esc_html(sprintf(__('From %s', 'anything-goes-bbs'), (string) $message->from_field)) . '</p></header>';
        echo '<p><a href="' . esc_url(CM_FIDO_JS8_Bulletins::shortUrl((int) $message->id)) . '">'
            . esc_html__('Short link', 'anything-goes-bbs') . '</a></p>';
        self::render_reply_actions($reply_urls);
        echo '<dl class="cm-fido-message-meta"><div><dt>' . esc_html__('Received', 'anything-goes-bbs') . '</dt><dd>' . esc_html(self::format_received((string) $message->received_at)) . '</dd></div><div><dt>' . esc_html__('Area', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->to_area) . '</dd></div><div><dt>' . esc_html__('BID', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->bid_key) . '</dd></div>';
        if (!empty($message->message_date_utc) && in_array($message->message_date_source, ['message', 'routing'], true)) {
            echo '<div><dt>' . esc_html(self::bulletin_date_label($message->message_date_source))
                . '</dt><dd>' . esc_html(self::format_received($message->message_date_utc)) . '</dd></div>';
        }
        if ((string) $message->source_map_peer !== '') {
            echo '<div><dt>' . esc_html__('Source peer', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->source_map_peer) . '</dd></div>';
        }
        if ((string) $message->at_route !== '') {
            echo '<div><dt>' . esc_html__('Route', 'anything-goes-bbs') . '</dt><dd>' . nl2br(esc_html((string) $message->at_route), false) . '</dd></div>';
        }
        echo '</dl>';
        CM_FIDO_ANSI_Web::body((string) $message->body, $message->ansi_source ?? null);
        if ((string) $message->raw_headers !== '') {
            echo '<details class="cm-fido-bulletin-headers"><summary>' . esc_html__('Message routing and control lines', 'anything-goes-bbs') . '</summary><pre>' . esc_html((string) $message->raw_headers) . '</pre></details>';
        }
        self::render_reply_actions($reply_urls);
        echo '</article>';
        CM_FIDO_Page_Layout::message_navigation($previous, $next);
    }

    private static function reply_urls(string $tag, object $message): array
    {
        $arguments = ['bulletin_area' => $tag, 'bulletin_number' => (int) $message->message_number];
        $urls = [];
        if (self::current_user_can_compose_bulletins()) {
            $urls[__('Reply', 'anything-goes-bbs')] = add_query_arg($arguments, CM_FIDO_BBS_URL::url('packet/bulletins/compose/'));
        }
        $sender = CM_FIDO_Packet_Users::approved_sender_for_user(get_current_user_id());
        if ($sender && !empty($sender['profile']->permit_email) && self::reply_callsign((string) $message->from_field) !== '') {
            $urls[__('Reply to Sender', 'anything-goes-bbs')] = add_query_arg($arguments, CM_FIDO_BBS_URL::url('packet/personal/compose/'));
        }
        return $urls;
    }

    private static function render_reply_actions(array $urls): void
    {
        if (!$urls) {
            return;
        }
        echo '<div class="cm-fido-compose-actions">';
        foreach ($urls as $label => $url) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</div>';
    }

    /** Build a Personal Mail draft from a readable bulletin. */
    public static function personal_reply_fields(string $tag, int $number): ?array
    {
        $tag = strtoupper(trim($tag));
        $message = self::reply_original($tag, $number);
        $callsign = $message ? self::reply_callsign((string) $message->from_field) : '';
        if ($callsign === '') {
            return null;
        }
        return [
            'recipient' => $callsign,
            'route' => self::private_reply_route($callsign, (string) $message->from_field, (string) $message->body),
            'subject' => CM_FIDO_Messages::reply_subject(self::display_bulletin_subject((string) $message->subject)),
            'url' => self::message_url($tag, $number),
            'quote' => self::quote_bulletin((string) $message->from_field, (string) $message->body),
        ];
    }

    public static function quote_bulletin(string $from, string $body): string
    {
        /* translators: Original bulletin sender. */
        $attribution = sprintf(__('%s wrote:', 'anything-goes-bbs'), $from);
        return CM_FIDO_Messages::quote_body($body, "\n\n" . $attribution . "\n");
    }

    private static function reply_original(string $tag, int $number): ?object
    {
        if ($number < 1 || !preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $tag)) {
            return null;
        }
        $area = self::find_enabled_area($tag);
        return $area ? self::find_bulletin((int) $area->id, $number) : null;
    }

    public static function reply_callsign(string $from): string
    {
        $sender = explode('@', trim($from), 2)[0];
        $call = preg_replace('/-(?:[0-9]|1[0-5])$/D', '', strtoupper($sender));
        return strlen($call) <= 128 && preg_match('~^[A-Z0-9]+(?:/[A-Z0-9]+)*$~D', $call) ? $call : '';
    }

    private static function private_reply_route(string $callsign, string $from, string $body): string
    {
        $route = strtoupper(explode('@', trim($from), 2)[1] ?? '');
        if (self::is_reply_bbs_route($route)) {
            return $route;
        }

        // Leave known recipients to the ordinary Personal Mail resolver.
        $local = CM_FIDO_Packet_Users::packetRecipient($callsign);
        if (!empty($local['user_id']) || !empty($local['packet_id'])
            || (class_exists('CM_FIDO_Packet_White_Pages')
                && CM_FIDO_Packet_White_Pages::home_bbs_for_callsign($callsign) !== '')) {
            return '';
        }

        // Forwarders prepend hops. The final line of the leading trace is the origin.
        $origin = '';
        foreach (preg_split('/\r\n|\r|\n/', ltrim($body, "\r\n")) as $line) {
            if (strncasecmp($line, 'R:', 2) !== 0) {
                break;
            }
            $origin = $line;
        }
        if (!preg_match('/^R:(?:[0-9]{6}|[0-9]{8})\/[0-9]{4}Z?[^\r\n@]*@:?([^\s]+)(?:\s|$)/iD', $origin, $match)) {
            return '';
        }
        $route = strtoupper($match[1]);
        return self::is_reply_bbs_route($route) ? $route : '';
    }

    private static function is_reply_bbs_route(string $route): bool
    {
        return strlen($route) <= 40
            && preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?(?:\.[A-Z0-9#-]+)*$/D', $route) === 1;
    }

    private static function current_user_can_compose_bulletins(): bool
    {
        return self::user_can_compose_bulletins(get_current_user_id());
    }

    public static function user_can_compose_bulletins(int $user_id, int $caller = 0): bool
    {
        if (!class_exists('CM_FIDO_Packet_Users')) {
            return false;
        }
        $sender = $caller ? CM_FIDO_Terminal_Callers::packetSender($caller) : CM_FIDO_Packet_Users::approved_sender_for_user($user_id);
        $settings = get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, CM_FIDO_Packet_Mail_Settings::defaults());
        return is_array($sender)
            && !empty($sender['profile']->allow_sending_bulls)
            && is_array($settings)
            && empty($settings['refuse_bulls']);
    }

    private static function render_bulletin_compose(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $areas = $wpdb->get_results($wpdb->prepare('SELECT area_tag,display_name FROM %i WHERE enabled=1 ORDER BY area_tag ASC', self::areas_table()));
        $user_id = get_current_user_id();
        $notice_key = 'cm_fido_packet_bulletin_compose_notice_' . $user_id;
        $notice = get_transient($notice_key);
        if (is_array($notice)) {
            delete_transient($notice_key);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The query parameter only selects a read-only view.
        $selected_area = strtoupper(trim(sanitize_text_field(wp_unslash($_GET['area'] ?? ''))));

        echo '<main class="cm-fido-netmail cm-fido-echomail cm-fido-packet-bulletins">';
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' . esc_url(self::areas_url()) . '">← ' . esc_html__('Back to bulletin areas', 'anything-goes-bbs') . '</a><h1>' . esc_html__('Compose a bulletin', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Post to an existing public packet area.', 'anything-goes-bbs') . '</p></header>';
        if (is_array($notice) && isset($notice['message'])) {
            echo '<p class="' . esc_attr(($notice['type'] ?? '') === 'success' ? 'cm-fido-compose-success' : 'cm-fido-compose-error') . '" role="status">' . esc_html((string) $notice['message']) . '</p>';
        }
        if (!self::current_user_can_compose_bulletins()) {
            echo '<div class="cm-fido-compose-context">' . esc_html__('Bulletin posting requires an approved packet profile with Allow Sending Bulls enabled by an administrator. The system is also unavailable for local posting when Refuse Bulls is enabled.', 'anything-goes-bbs') . '</div>';
            echo '<p><a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/profile/')) . '">' . esc_html__('View packet profile', 'anything-goes-bbs') . '</a></p></main>';
            return;
        }
        if (!$areas) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No enabled bulletin areas are available. Local posts cannot create areas; choose an area after one is established by an incoming bulletin or an administrator.', 'anything-goes-bbs') . '</div></main>';
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reply_original validates the area before loading a readable bulletin.
        $reply_area = is_string($_GET['bulletin_area'] ?? null) ? strtoupper(trim(wp_unslash($_GET['bulletin_area']))) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The number only selects a bulletin for the draft.
        $reply_number = is_scalar($_GET['bulletin_number'] ?? null) ? absint($_GET['bulletin_number']) : 0;
        $original = self::reply_original($reply_area, $reply_number);
        $subject = $route = $body = '';
        if ($original) {
            $selected_area = $reply_area;
            $subject = CM_FIDO_Messages::reply_subject(self::display_bulletin_subject((string) $original->subject));
            $route = (string) $original->at_route;
            $body = self::quote_bulletin((string) $original->from_field, (string) $original->body);
            echo '<p><a class="cm-fido-mail-back" href="' . esc_url(self::message_url($reply_area, $reply_number)) . '">← '
                . esc_html__('Back to original bulletin', 'anything-goes-bbs') . '</a> '
                . esc_html__('This reply will be posted as a public bulletin.', 'anything-goes-bbs') . '</p>';
        } elseif ($reply_area !== '' || $reply_number !== 0) {
            echo '<p role="status">' . esc_html__('The original bulletin is unavailable.', 'anything-goes-bbs') . '</p>';
        }

        echo '<div class="cm-fido-compose-context">' . esc_html__('Your bulletin will appear locally in the selected area. It will remain queued for packet forwarding until forwarding is configured and enabled.', 'anything-goes-bbs') . '</div>';
        echo '<form class="cm-fido-compose-form" action="' . esc_url(admin_url('admin-post.php')) . '" method="post">';
        echo '<input type="hidden" name="action" value="cm_fido_packet_bulletin_send" />';
        wp_nonce_field('cm_fido_packet_bulletin_send');
        echo '<label>' . esc_html__('Bulletin area', 'anything-goes-bbs') . '<select name="area_tag" required><option value="">' . esc_html__('Select an existing area', 'anything-goes-bbs') . '</option>';
        foreach ($areas as $area) {
            $tag = (string) $area->area_tag;
            $label = (string) $area->display_name !== '' ? (string) $area->display_name . ' (' . $tag . ')' : $tag;
            echo '<option value="' . esc_attr($tag) . '"' . selected($selected_area, $tag, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Subject', 'anything-goes-bbs') . '<input type="text" name="subject" value="' . esc_attr($subject) . '" maxlength="255" required /></label>';
        echo '<label>' . esc_html__('Home BBS / @ route (optional)', 'anything-goes-bbs') . '<input type="text" name="at_route" value="' . esc_attr($route) . '" maxlength="128" autocomplete="off" /><small>' . esc_html__('A specific route can be recorded when known. Area forwarding rules will be applied when partner forwarding is configured.', 'anything-goes-bbs') . '</small></label>';
        echo '<label>' . esc_html__('Message', 'anything-goes-bbs') . '<textarea name="body" rows="14" required>' . esc_textarea($body) . '</textarea></label>';
        echo '<div class="cm-fido-compose-actions"><button class="cm-fido-mail-button cm-fido-mail-primary" type="submit">' . esc_html__('Post bulletin', 'anything-goes-bbs') . '</button></div>';
        echo '</form>';
        if (CM_FIDO_JS8_Microblog::enabled()) {
            echo '<h2>' . esc_html__('Publish a microblog post', 'anything-goes-bbs') . '</h2><p>'
                . esc_html__('Save a short public MICROBLOG post, not a packet forwarding entry. An RF announcement is attempted only on one eligible port with your matching verified station callsign.', 'anything-goes-bbs') . '</p>';
            echo '<form class="cm-fido-compose-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="cm_fido_packet_bulletin_send" /><input type="hidden" name="microblog" value="1" />';
            wp_nonce_field('cm_fido_packet_bulletin_send');
            echo '<label>' . esc_html__('Microblog post (120 ASCII characters; converted to uppercase)', 'anything-goes-bbs')
                . '<input type="text" name="body" maxlength="120" required /></label><button class="cm-fido-mail-button" type="submit">'
                . esc_html__('Publish microblog', 'anything-goes-bbs') . '</button></form>';
        }
        echo '</main>';
    }

    public static function send_bulletin(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_packet_bulletin_send');
        $user_id = get_current_user_id();
        $area_tag = is_string($_POST['area_tag'] ?? null) ? sanitize_text_field(wp_unslash($_POST['area_tag'])) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate literal bulletin text immediately below; HTML stripping would alter legitimate wire message text.
        $body = is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : '';
        if (!CM_FIDO_Plain_Text::valid($body)) {
            self::set_bulletin_compose_notice($user_id, 'error', __('Message contains invalid text or control characters.', 'anything-goes-bbs'));
            self::redirect_bulletin_compose('');
            return;
        }
        if (isset($_POST['microblog']) && is_string($_POST['microblog']) && sanitize_text_field(wp_unslash($_POST['microblog'])) === '1') {
            $message = CM_FIDO_JS8_Microblog::publish($user_id, 0, 0, $body);
            self::set_bulletin_compose_notice($user_id, str_starts_with($message, 'Microblog #') || str_starts_with($message, 'Microblog saved') ? 'success' : 'error', $message);
            self::redirect_bulletin_compose(CM_FIDO_JS8_Microblog::AREA);
            return;
        }
        $result = self::submit_bulletin(
            $user_id,
            $area_tag,
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submission handler validates and normalizes fields for the wire format.
            is_string($_POST['at_route'] ?? null) ? wp_unslash($_POST['at_route']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submission handler validates and normalizes fields for the wire format.
            is_string($_POST['subject'] ?? null) ? wp_unslash($_POST['subject']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submission handler validates and normalizes fields for the wire format.
            $body
        );
        self::set_bulletin_compose_notice($user_id, is_wp_error($result) ? 'error' : 'success', is_wp_error($result) ? $result->get_error_message() : $result);
        self::redirect_bulletin_compose(is_wp_error($result) ? '' : strtoupper(trim(sanitize_text_field($area_tag))));
    }

    /** Validate and submit a local bulletin and its private forwarding entry. */
    public static function submit_bulletin(int $user_id, string $area_tag, string $route, string $subject, string $body, int $expected_area_id = 0, int $caller = 0)
    {
        if (!self::user_can_compose_bulletins($user_id, $caller)) {
            return new WP_Error('packet_bulletin_forbidden', __('An approved packet profile with Allow Sending Bulls is required to post.', 'anything-goes-bbs'));
        }
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        if (!is_array($settings) || empty($settings['enable_packet_mail'])) {
            return new WP_Error('packet_mail_disabled', __('Packet mail is currently disabled.', 'anything-goes-bbs'));
        }

        $area_tag = strtoupper(trim(sanitize_text_field($area_tag)));
        $area = preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $area_tag) ? self::find_enabled_area($area_tag) : null;
        $route = strtoupper(trim(sanitize_text_field($route)));
        $route = ltrim($route, '@');
        $subject = sanitize_text_field($subject);
        if (!$area || ($expected_area_id && (int) $area->id !== $expected_area_id) || strlen($route) > 128 || preg_match('/[\\r\\n\\x00]/', $route) || $subject === '' || strlen($subject) > 255 || $body === '' || trim($body) === '' || strpos($body, "\0") !== false) {
            return new WP_Error('packet_bulletin_content', __('Select an existing enabled area, enter a subject and message, and check the optional route.', 'anything-goes-bbs'));
        }

        $sender = $caller ? CM_FIDO_Terminal_Callers::packetSender($caller) : CM_FIDO_Packet_Users::approved_sender_for_user($user_id);
        if (!$sender) {
            return new WP_Error('packet_sender_not_approved', __('An approved packet callsign is required to post.', 'anything-goes-bbs'));
        }
        $bid = self::generate_bulletin_bid();
        if (is_wp_error($bid)) {
            return $bid;
        }
        $message_date = gmdate('d M y H:i:s') . ' UTC';
        $to_header = $area_tag . ($route !== '' ? '@' . $route : '');
        $headers = implode("\r\n", [
            'MID: ' . $bid,
            'TO: ' . $to_header,
            'FROM: ' . (string) $sender['callsign'],
            'SUBJECT: ' . $subject,
            'DATE: ' . $message_date,
            'TYPE: BULLETIN',
            'BODY: ' . strlen($body),
        ]);
        $queued = self::enqueue_outgoing_message([
            'message_type' => 'B',
            'bid' => $bid,
            'from_user_id' => $user_id, 'from_packet_id' => $caller,
            'from_callsign' => (string) $sender['callsign'],
            'area_tag' => $area_tag,
            'route_target' => $route,
            'subject' => $subject,
            'message_date' => $message_date,
            'body' => $body,
            'raw_headers' => $headers,
            'raw_message' => $headers . "\r\n\r\n" . $body,
            'publish_local_bulletin' => true,
        ]);
        if (is_wp_error($queued)) {
            return $queued;
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $number = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT message_number FROM %i WHERE bid_key=%s LIMIT 1',
            self::bulletins_table(), $bid));
        /* translators: 1: bulletin area tag. 2: bulletin message number. */
        return sprintf(__('Bulletin %1$s #%2$s was posted locally and saved in the private forwarding queue.', 'anything-goes-bbs'), $area_tag, number_format_i18n($number));
    }

    private static function generate_bulletin_bid()
    {
        global $wpdb;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $bid = 'CM' . strtoupper(wp_generate_password(10, false, false));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $exists = $wpdb->get_var($wpdb->prepare('SELECT bid_key FROM %i WHERE bid_key=%s LIMIT 1', self::bids_table(), $bid));
            if (!$exists) {
                return $bid;
            }
        }
        return new WP_Error('packet_bulletin_bid_generation_failed', __('A unique packet BID could not be generated. Please try again.', 'anything-goes-bbs'));
    }

    private static function set_bulletin_compose_notice(int $user_id, string $type, string $message): void
    {
        set_transient('cm_fido_packet_bulletin_compose_notice_' . $user_id, ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
    }

    private static function redirect_bulletin_compose(string $area = ''): void
    {
        $url = CM_FIDO_BBS_URL::url('packet/bulletins/compose/');
        if ($area !== '') {
            $url = add_query_arg('area', $area, $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    public static function areas_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletin_areas';
    }

    /** Positive IDs are WordPress users. Negative IDs are unlinked terminal callers. */
    public static function reader_id(int $user, int $caller): int
    {
        return $user > 0 ? $user : -max(0, $caller);
    }

    /** Merge bulletin progress when a terminal account is linked. */
    public static function adopt_packet_reader(int $caller, int $user): void
    {
        if ($caller <= 0 || $user <= 0) {
            return;
        }
        global $wpdb;
        $reads = self::bulletin_reads_table();
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
            'INSERT IGNORE INTO %i (user_id,bulletin_id)
             SELECT %d,bulletin_id FROM %i WHERE user_id=%d', $reads, $user, $reads, -$caller
        ));
    }

    public static function terminal_area_choices(int $user, string $after): array
    {
        global $wpdb;
        $areas = self::areas_table();
        $bulletins = self::bulletins_table();
        $reads = self::bulletin_reads_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.area_tag,
             (SELECT COUNT(*) FROM %i b WHERE b.area_id=a.id) AS total,
             CASE WHEN %d <> 0 THEN (SELECT COUNT(*) FROM %i b LEFT JOIN %i r ON r.bulletin_id=b.id AND r.user_id=%d
             WHERE b.area_id=a.id AND r.bulletin_id IS NULL) ELSE NULL END AS unread
             FROM %i a WHERE a.enabled=1 AND a.area_tag>%s ORDER BY a.area_tag LIMIT 21",
            $bulletins, $user, $bulletins, $reads, $user, $areas, $after));
    }

    public static function terminal_reader_rows(int $user, string $tag, int $before, bool $unread): array
    {
        global $wpdb;
        $area = self::find_enabled_area($tag);
        if (!$area) {
            return [];
        }
        $table = self::bulletins_table();
        $reads = self::bulletin_reads_table();
        $filter = $unread && $user !== 0 ? ' AND r.bulletin_id IS NULL' : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional SQL clauses and sort expressions are fixed in this method.
            "SELECT b.message_number AS id,b.subject,b.from_field,COALESCE(b.message_date_utc,b.received_at) AS sent_at,
             r.bulletin_id IS NULL AND %d <> 0 AS unread FROM %i b
             LEFT JOIN %i r ON r.bulletin_id=b.id AND r.user_id=%d
             WHERE b.area_id=%d AND b.message_number<%d{$filter} ORDER BY b.message_number DESC LIMIT 51",
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $user, $table, $reads, $user, (int) $area->id, $before));
    }

    public static function terminal_reader_message(int $user, string $tag, int $number): ?object
    {
        global $wpdb;
        $area = self::find_enabled_area($tag);
        if (!$area) {
            return null;
        }
        $table = self::bulletins_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,subject,body,from_field,to_area,bid_key,at_route,raw_headers,
             COALESCE(message_date_utc,received_at) AS sent_at
             FROM %i WHERE area_id=%d AND message_number=%d",
            $table, (int) $area->id, $number));
        if ($row && $user !== 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                'INSERT IGNORE INTO %i (user_id,bulletin_id) VALUES (%d,%d)',
                self::bulletin_reads_table(), $user, (int) $row->id));
        }
        return $row;
    }

    /** Mark only the bulletins included in a confirmed offline packet. */
    public static function mark_offline_read(int $user, int $area, array $ids): bool
    {
        if ($user === 0 || !$ids) {
            return true;
        }
        global $wpdb;
        $slots = implode(',', array_fill(0, count($ids), '%d'));
        return $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each confirmed bulletin ID has one generated %d placeholder.
            "INSERT IGNORE INTO %i (user_id,bulletin_id)
             SELECT %d,id FROM %i WHERE area_id=%d AND message_type='B' AND id IN ($slots)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The list contains only generated %d placeholders. IDs are passed separately to prepare().
            self::bulletin_reads_table(), $user, self::bulletins_table(), $area, ...$ids
        )) !== false;
    }

    public static function bulletin_reads_support_terminal(): bool
    {
        global $wpdb;
        $type = $wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i WHERE Field=%s', self::bulletin_reads_table(), 'user_id')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the current plugin table schema.
        return isset($type->Type) && stripos($type->Type, 'unsigned') === false;
    }

    public static function bulletin_reads_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletin_reads';
    }

    public static function js8_requests_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_js8_requests';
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

    /** Only write origin metadata after the schema upgrade succeeds. */
    public static function mailboxPortColumn(): bool
    {
        return get_option(self::DB_VERSION_OPTION) === self::DB_VERSION;
    }

    public static function outgoing_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_outgoing_messages';
    }

    public static function bulletin_deliveries_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletin_deliveries';
    }

    /** Queue lifecycle shared by Personal and bulletin sends. */
    public static function outgoing_states(): array
    {
        return ['pending_mapping', 'ready_local', 'awaiting_route', 'ready_route', 'in_transfer', 'deferred', 'held', 'sent', 'failed'];
    }

    /**
     * Resolve a packet recipient before queueing. A local callsign mapping
     * always wins; remote mail needs an explicit/configured BBS route.
     *
     * @param array<int,array<string,mixed>> $configured_routes Admin BBS routes.
     * @return array<string,mixed>
     */
    public static function resolve_outgoing_route(string $message_type, string $recipient, string $explicit_route = '', string $route_lines = '', array $configured_routes = [], string $area_tag = ''): array
    {
        $message_type = strtoupper(trim($message_type));
        $recipient = strtoupper(trim($recipient));
        $explicit_route = strtoupper(trim(ltrim($explicit_route, '@')));
        $wp_transit = $message_type === 'P' && $recipient === 'WP' && class_exists('CM_FIDO_Packet_WP_Outbound')
            && $area_tag === CM_FIDO_Packet_WP_Outbound::TRANSIT;
        if ($message_type === 'P' && $recipient === 'WP' && class_exists('CM_FIDO_Packet_WP_Outbound')
            && CM_FIDO_Packet_WP_Outbound::is_publish($area_tag)) {
            $peer = CM_FIDO_Packet_WP_Outbound::publication_peer($area_tag, $explicit_route, $configured_routes);
            return [
                'state' => $peer !== '' ? 'ready_route' : 'awaiting_route',
                'route_target' => $explicit_route, 'route_peer' => $peer, 'recipient_user_id' => 0,
                'recipient_status' => 'unmapped', 'reason' => $peer !== '' ? '' : 'wp_partner_unavailable',
            ];
        }
        if ($wp_transit) {
            if (CM_FIDO_Packet_WP_Outbound::is_local($explicit_route)) {
                return ['state' => 'held', 'route_target' => $explicit_route, 'route_peer' => '',
                    'recipient_user_id' => 0, 'recipient_status' => 'unmapped', 'reason' => 'wp_destination_is_local'];
            }
            $configured_routes = array_values(array_filter($configured_routes, static function ($card) use ($route_lines): bool {
                return is_array($card) && !empty($card['fbb_blocked']) && !self::route_contains_system($route_lines, (string) ($card['callsign'] ?? ''));
            }));
            foreach ($configured_routes as &$card) {
                // Directed WP mail follows its BBS address, never a generic TO WP rule.
                $card['to_calls'] = '';
            }
            unset($card);
        }

        $local_bbs = '';
        $local_addresses = [];
        $explicit_bbs = explode('.', $explicit_route, 2)[0];
        if ($message_type === 'P' && class_exists('CM_FIDO_Packet_Mail_Settings')) {
            $config = get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
            $local_bbs = strtoupper(trim((string) ($config['nodecall'] ?? '')));
            $local_addresses = array_filter([
                $local_bbs,
                explode('-', $local_bbs, 2)[0],
                strtoupper(trim((string) ($config['bbs_appl_call'] ?? ''))),
            ]);
        }
        if (!$wp_transit && $message_type === 'P' && $recipient !== '' && class_exists('CM_FIDO_Packet_Users')
            && ($explicit_route === '' || in_array($explicit_bbs, $local_addresses, true))) {
            $local = CM_FIDO_Packet_Users::packetRecipient($recipient);
            if (!empty($local['user_id']) || !empty($local['packet_id'])) {
                return [
                    'state' => 'ready_local',
                    'recipient_user_id' => (int) $local['user_id'],
                    'recipient_packet_id' => $local['packet_id'] ?? null,
                    'recipient_status' => (string) $local['status'],
                    'route_target' => '',
                    'route_peer' => '',
                    'reason' => '',
                ];
            }
        }

        $target = $explicit_route;
        if ($message_type === 'P') {
            if ($target === '' && class_exists('CM_FIDO_Packet_White_Pages')) {
                $target = CM_FIDO_Packet_White_Pages::home_bbs_for_callsign($recipient);
            }
            $peer = self::select_personal_forwarding_partner($recipient, $target, $configured_routes);
            $local_partner = $peer !== '' && self::same_route_system($local_bbs, $peer);
            if ($local_partner && preg_match('/-\d{1,2}$/D', $explicit_bbs)
                && !in_array($explicit_bbs, $local_addresses, true)) {
                // A same-base partner can be a distinct station, but only an
                // exact configured AT rule can override the self-forward guard.
                foreach ($configured_routes as $card) {
                    if (!is_array($card) || empty($card['enabled'])
                        || strtoupper(trim((string) ($card['callsign'] ?? ''))) !== $peer) {
                        continue;
                    }
                    $local_partner = !in_array($explicit_bbs, self::personal_route_entries((string) ($card['at_callsign'] ?? '')), true);
                    break;
                }
            }
            $loop = $local_partner
                || ($target !== '' && self::route_contains_system($route_lines, $wp_transit ? $explicit_bbs : $target))
                || ($peer !== '' && self::route_contains_system($route_lines, $peer));

            $state = 'ready_route';
            $reason = '';
            if ($loop) {
                $state = 'deferred';
                $reason = 'route_loop_prevented';
            } elseif ($peer === '') {
                $state = $target === '' ? 'pending_mapping' : 'awaiting_route';
                $reason = $target === '' ? 'recipient_unmapped_no_route' : 'route_peer_not_configured';
            }

            return [
                'state' => $state,
                'recipient_user_id' => 0,
                'recipient_status' => 'unmapped',
                'route_target' => $target,
                'route_peer' => $peer,
                'reason' => $reason,
            ];
        }

        if ($message_type === 'B') {
            $partners = self::bulletin_forwarding_partners($area_tag, $target, $route_lines, $configured_routes);
            return [
                'state' => $partners ? 'ready_route' : 'awaiting_route',
                'recipient_user_id' => 0,
                'recipient_status' => '',
                'route_target' => $target,
                'route_peer' => '',
                'reason' => $partners ? '' : 'no_eligible_bulletin_partner',
            ];
        }
        if ($target === '') {
            return [
                'state' => 'awaiting_route',
                'recipient_user_id' => 0,
                'recipient_status' => $message_type === 'P' ? 'unmapped' : '',
                'route_target' => '',
                'route_peer' => '',
                'reason' => 'route_not_selected',
            ];
        }

        $peer = '';
        foreach ($configured_routes as $route) {
            if (!is_array($route) || empty($route['enabled'])) {
                continue;
            }
            $callsign = strtoupper(trim((string) ($route['callsign'] ?? '')));
            $direct_match = $callsign !== '' && self::same_route_system($callsign, $target);
            $partner_route_match = false;
            if (!$direct_match) {
                foreach (['at_callsign', 'bbs_ha', 'hr_routes', 'hierarchical_routes'] as $route_field) {
                    $candidates = preg_split('/\r\n|\r|\n/', (string) ($route[$route_field] ?? '')) ?: [];
                    foreach ($candidates as $candidate) {
                        $candidate = trim((string) $candidate);
                        if ($candidate !== '' && (self::same_route_system($candidate, $target) || self::same_route_path($candidate, $target))) {
                            $partner_route_match = true;
                            break 2;
                        }
                    }
                }
            }
            if ($direct_match || $partner_route_match) {
                $peer = $callsign;
                break;
            }
        }

        // A message must never be sent back to a system already named in its
        // routing history. Preserve the original route lines separately.
        if (self::route_contains_system($route_lines, $target) || ($peer !== '' && self::route_contains_system($route_lines, $peer))) {
            return [
                'state' => 'deferred',
                'recipient_user_id' => 0,
                'recipient_status' => $message_type === 'P' ? 'unmapped' : '',
                'route_target' => $target,
                'route_peer' => $peer,
                'reason' => 'route_loop_prevented',
            ];
        }

        return [
            'state' => $peer === '' ? 'awaiting_route' : 'ready_route',
            'recipient_user_id' => 0,
            'recipient_status' => $message_type === 'P' ? 'unmapped' : '',
            'route_target' => $target,
            'route_peer' => $peer,
            'reason' => $peer === '' ? 'route_peer_not_configured' : '',
        ];
    }

    private static function callerProfile(int $id, string $callsign): ?object
    {
        $sender = CM_FIDO_Terminal_Callers::packetSender($id);
        return $sender && $sender['callsign'] === $callsign ? $sender['profile'] : null;
    }

    /**
     * Add one fully composed message to the private packet outbox and reserve
     * its BID globally so a copy returning from a peer is recognized as a
     * duplicate. This is a storage API for the later compose/forward steps.
     *
     * @param array<string,mixed> $message
     * @param array<int,array<string,mixed>> $configured_routes
     * @return int|WP_Error Outbox ID, or a safe error for validation/duplicate.
     */
    public static function enqueue_outgoing_message(array $message, array $configured_routes = [])
    {
        global $wpdb;

        $type = strtoupper(trim((string) ($message['message_type'] ?? '')));
        $bid = strtoupper(trim((string) ($message['bid'] ?? '')));
        $from_user_id = absint($message['from_user_id'] ?? 0);
        $caller = absint($message['from_packet_id'] ?? 0);
        $from_call = strtoupper(trim((string) ($message['from_callsign'] ?? '')));
        $to_call = strtoupper(trim((string) ($message['to_callsign'] ?? '')));
        $route_value = trim((string) ($message['route_target'] ?? ''));
        if ($route_value === '') {
            $route_value = trim((string) ($message['at_route'] ?? ''));
        }
        if ($route_value === '') {
            $route_value = trim((string) ($message['home_bbs'] ?? ''));
        }
        $route = strtoupper(trim(ltrim((string) $route_value, '@')));
        $route_lines = (string) ($message['route_lines'] ?? '');
        if ($type === 'B') {
            $route_lines = self::bulletin_route_history($route_lines, (string) ($message['raw_message'] ?? ''));
            if ($configured_routes === []) {
                $configured_routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes();
            }
        }
        $area_tag = strtoupper(trim((string) ($message['area_tag'] ?? '')));
        $raw_message = (string) ($message['raw_message'] ?? '');
        $publish_local_bulletin = $type === 'B' && !empty($message['publish_local_bulletin']);

        if (!in_array($type, ['P', 'B'], true) || $bid === '' || strlen($bid) > 64 || ($caller ? ($from_user_id || !self::mailboxPortColumn()) : !$from_user_id) || $from_call === '' || $raw_message === '') {
            return new WP_Error('invalid_packet_outgoing_message', __('The packet message is incomplete or invalid.', 'anything-goes-bbs'));
        }
        if (($type === 'P' && $to_call === '') || ($type === 'B' && $area_tag === '')) {
            return new WP_Error('invalid_packet_outgoing_destination', __('A Personal recipient or bulletin area is required.', 'anything-goes-bbs'));
        }
        if ($publish_local_bulletin && (trim((string) ($message['body'] ?? '')) === '' || strpos((string) ($message['body'] ?? ''), "\0") !== false)) {
            return new WP_Error('invalid_packet_bulletin_body', __('A bulletin message body is required.', 'anything-goes-bbs'));
        }

        if ($caller) {
            $profile = self::callerProfile($caller, $from_call);
        } else {
            $sender = CM_FIDO_Packet_Users::resolve_personal_recipient($from_call);
            if ((int) ($sender['user_id'] ?? 0) !== $from_user_id || (string) ($sender['status'] ?? '') !== 'approved') {
                return new WP_Error('packet_sender_not_approved', __('An approved packet callsign is required to send packet messages.', 'anything-goes-bbs'));
            }

            $profile_table = $wpdb->prefix . 'cm_fido_packet_users';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $profile = $wpdb->get_row($wpdb->prepare(
                "SELECT approval_status, permit_email, allow_sending_bulls FROM %i WHERE user_id=%d LIMIT 1",
                $profile_table, $from_user_id));
        }
        $allowed = is_object($profile)
            && (string) $profile->approval_status === 'approved'
            && ($type === 'P' ? !empty($profile->permit_email) : !empty($profile->allow_sending_bulls));
        if (!$allowed) {
            return new WP_Error('packet_sender_not_permitted', __('This packet profile is not approved to send this message type.', 'anything-goes-bbs'));
        }

        $resolution = self::resolve_outgoing_route($type, $to_call, $route, $route_lines, $configured_routes, $area_tag);
        $mailPort=(int)($message['mail_port']??0);
        if ($mailPort && $type==='P') {
            $actual=0;
            require_once dirname(__DIR__).'/worker/cm-fido-ax25-fbb-forwarder.php';
            foreach ($configured_routes as $partner) {
                if (empty($partner['enabled']) || $partner['callsign']!==$resolution['route_peer']) continue;
                $script=CM_FIDO_AX25_FBB_Forwarder::connectSteps((string)($partner['connect_script']??''));
                if ($script!==null) $actual=(int)($script['port']?:1);
                break;
            }
            if (!self::mailboxPortColumn() || $actual!==$mailPort) {
                return new WP_Error('packet_mail_port',__('No matching partner route for the selected packet port.','anything-goes-bbs'));
            }
        }
        $hold_line = (int) ($message['mail_rule_hold_line'] ?? 0);
        if ($type === 'P' && $hold_line > 0) {
            $resolution['state'] = 'held';
            $resolution['reason'] = 'mail_rule_hold_line_' . $hold_line;
            $resolution['route_peer'] = '';
        }
        $now = current_time('mysql', true);
        $outgoing = self::outgoing_table();
        $bids = self::bids_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('packet_outgoing_transaction_failed', __('The packet outbox could not start a storage transaction.', 'anything-goes-bbs'));
        }
        $bulletin_id = 0;
        if ($publish_local_bulletin) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $area = $wpdb->get_row($wpdb->prepare(
                'SELECT id,next_message_number FROM %i WHERE area_tag=%s AND enabled=1 LIMIT 1 FOR UPDATE',
                self::areas_table(), $area_tag));
            if (!is_object($area) || (int) $area->next_message_number < 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('packet_bulletin_area_unavailable', __('The selected bulletin area is not available for posting.', 'anything-goes-bbs'));
            }
            $message_number = (int) $area->next_message_number;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $area_updated = $wpdb->update(self::areas_table(), [
                'next_message_number' => $message_number + 1,
                'updated_at' => $now,
            ], ['id' => (int) $area->id]);
            if ($area_updated !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('packet_bulletin_number_failed', __('A bulletin message number could not be assigned.', 'anything-goes-bbs'));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $bulletin_inserted = $wpdb->insert(self::bulletins_table(), [
                'area_id' => (int) $area->id,
                'message_number' => $message_number,
                'bid_key' => $bid,
                'message_type' => 'B',
                'from_field' => $from_call,
                'to_area' => $area_tag,
                'at_route' => $route,
                'subject' => sanitize_text_field((string) ($message['subject'] ?? '')),
                'message_date' => (string) ($message['message_date'] ?? ''),
                'body' => (string) ($message['body'] ?? ''),
                'raw_headers' => (string) ($message['raw_headers'] ?? ''),
                'raw_message' => $raw_message,
                'source_map_peer' => '',
                'source_bbs' => $from_call,
                'received_at' => $now,
                'created_at' => $now,
            ] + self::bulletin_date_fields((string) ($message['message_date'] ?? ''), '', $now));
            if ($bulletin_inserted !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('packet_bulletin_store_failed', __('The bulletin could not be stored in its area.', 'anything-goes-bbs'));
            }
            $bulletin_id = (int) $wpdb->insert_id;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $inserted = $wpdb->insert($outgoing, ($caller ? ['from_packet_id'=>$caller] : []) + ($mailPort ? ['mail_port'=>$mailPort] : []) + [
            'bid_key' => $bid,
            'message_type' => $type,
            'from_user_id' => $from_user_id,
            'from_callsign' => $from_call,
            'to_callsign' => $to_call,
            'area_tag' => $area_tag,
            'route_target' => (string) $resolution['route_target'],
            'authored_route' => $route,
            'route_peer' => (string) $resolution['route_peer'],
            'route_lines' => $route_lines,
            'subject' => sanitize_text_field((string) ($message['subject'] ?? '')),
            'raw_headers' => (string) ($message['raw_headers'] ?? ''),
            'raw_message' => $raw_message,
            'recipient_packet_id' => $resolution['recipient_packet_id'] ?? null,
            'recipient_user_id' => (int) $resolution['recipient_user_id'] ?: null,
            'recipient_status' => (string) $resolution['recipient_status'],
            'state' => (string) $resolution['state'],
            'state_detail' => (string) $resolution['reason'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted !== 1) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return new WP_Error('packet_outgoing_store_failed', __('The packet message could not be stored in the private outbox.', 'anything-goes-bbs'));
        }
        $outgoing_id = (int) $wpdb->insert_id;
        if ($type === 'B') {
            $bulletin = (object) [
                'id' => $outgoing_id,
                'area_tag' => $area_tag,
                'route_target' => $route,
                'authored_route' => $route,
                'route_lines' => $route_lines,
                'bid_key' => $bid,
            ];
            if (!self::sync_bulletin_deliveries($bulletin, $configured_routes)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('packet_bulletin_delivery_store_failed', __('The bulletin deliveries could not be queued.', 'anything-goes-bbs'));
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $bid_inserted = $wpdb->insert($bids, [
            'bid_key' => $bid,
            'message_type' => $type,
            'storage_type' => $bulletin_id > 0 ? 'bulletin' : 'outgoing',
            'storage_id' => $bulletin_id > 0 ? $bulletin_id : $outgoing_id,
            'state' => $bulletin_id > 0 ? 'stored' : 'queued',
            'source_map_peer' => '',
            'source_bbs' => '',
            'received_at' => $now,
            'updated_at' => $now,
        ]);
        if ($bid_inserted !== 1) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return new WP_Error('packet_bid_already_used', __('That BID is already in use; the message was not queued.', 'anything-goes-bbs'));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if ($wpdb->query('COMMIT') === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return new WP_Error('packet_outgoing_commit_failed', __('The packet message was not committed to the private outbox.', 'anything-goes-bbs'));
        }
        if ((string) $resolution['state'] === 'ready_local') {
            $routes = class_exists('CM_FIDO_Packet_Mail_Settings')
                ? CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes()
                : [];
            self::process_outgoing_message($outgoing_id, $routes);
        }
        return $outgoing_id;
    }

    /** Re-resolve a held message after callsign mapping or partner routes change. */
    public static function refresh_outgoing_resolution(int $outgoing_id, array $configured_routes = [])
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, message_type, to_callsign, route_target, authored_route, area_tag, route_lines, state FROM %i WHERE id=%d LIMIT 1',
            self::outgoing_table(), $outgoing_id));
        if (!is_object($row)) {
            return new WP_Error('packet_outgoing_not_found', __('The packet outbox message was not found.', 'anything-goes-bbs'));
        }
        if (!in_array((string) $row->state, ['pending_mapping', 'ready_local', 'awaiting_route', 'ready_route', 'deferred'], true)) {
            return false;
        }

        if ($row->message_type === 'B') {
            self::process_outgoing_message($outgoing_id, $configured_routes ?: CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes());
            return true;
        }

        $resolution = self::resolve_outgoing_route(
            (string) $row->message_type,
            (string) $row->to_callsign,
            (string) ($row->authored_route ?? $row->route_target),
            (string) $row->route_lines,
            $configured_routes,
            (string) $row->area_tag
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $updated = $wpdb->update(self::outgoing_table(), [
            'recipient_packet_id' => $resolution['recipient_packet_id'] ?? null,
            'recipient_user_id' => (int) $resolution['recipient_user_id'] ?: null,
            'recipient_status' => (string) $resolution['recipient_status'],
            'route_target' => (string) $resolution['route_target'],
            'route_peer' => (string) $resolution['route_peer'],
            'state' => (string) $resolution['state'],
            'state_detail' => (string) $resolution['reason'],
            'updated_at' => current_time('mysql', true),
        ], ['id' => $outgoing_id, 'state' => (string) $row->state]);
        if ($updated === false) {
            return new WP_Error('packet_outgoing_resolution_failed', __('The packet outbox route could not be refreshed.', 'anything-goes-bbs'));
        }
        return $updated === 1;
    }

    private static function select_personal_forwarding_partner(string $recipient, string $target, array $routes): string
    {
        $routes = array_filter($routes, static function ($route): bool {
            return is_array($route) && !empty($route['enabled']) && !empty($route['callsign']);
        });
        foreach ($routes as $route) {
            if (in_array($recipient, self::personal_route_entries($route['to_calls'] ?? ''), true)) {
                return strtoupper(trim((string) $route['callsign']));
            }
        }
        if ($target === '') {
            return '';
        }

        $at = explode('.', $target, 2)[0];
        $hierarchy = explode('.', $target);
        $best_peer = '';
        $best_depth = 0;
        $wildcard_peer = '';
        $wildcard_length = -1;
        foreach ($routes as $route) {
            $call = strtoupper(trim((string) $route['callsign']));
            $at_rules = self::personal_route_entries($route['at_callsign'] ?? '');
            if ($call === $at || in_array($at, $at_rules, true)) {
                return $call;
            }
            foreach (self::personal_route_entries($route['hr_routes'] ?? '') as $rule) {
                $suffix = explode('.', $rule);
                $depth = count($suffix);
                if ($depth > $best_depth && array_slice($hierarchy, -$depth) === $suffix) {
                    $best_peer = $call;
                    $best_depth = $depth;
                }
            }
            foreach ($at_rules as $rule) {
                $length = strpos($rule, '*');
                if ($length !== false && $length > $wildcard_length
                    && substr($at, 0, $length) === substr($rule, 0, $length)) {
                    $wildcard_peer = $call;
                    $wildcard_length = $length;
                }
            }
        }
        return $best_peer !== '' ? $best_peer : $wildcard_peer;
    }

    private static function personal_route_entries(string $value): array
    {
        return preg_split('/[\s|]+/', strtoupper(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Queue an accepted received bulletin under the caller's toss transaction.
     * The stored bulletin and queue share a BID; only the toss owns the BID row.
     */
    public static function queue_received_bulletin(array $message, string $local, array $routes): bool
    {
        global $wpdb;
        $body = $message['body'];
        $area = $message['area'];
        $distribution = strtoupper(trim($message['distribution']));
        $history = self::bulletin_route_history('', $body);
        if (strlen($distribution) > 128 || preg_match('/[\x00-\x20\x7f]/', $distribution)
            || self::bulletin_route_contains_system($history, $local)) {
            return true;
        }
        // Ingress identities are used for loop checks even when the sender
        // supplied no routing trace. They are not written into the wire body.
        $history = $history . "\n" . $message['source_peer'];
        $history = preg_replace('/[^\x20-\x7e\r\n\t]/', '', $history) ?? '';
        if (!self::bulletin_forwarding_partners($area, $distribution, $history, $routes, true)) {
            return true;
        }

        $now = current_time('mysql', true);
        $bid = $message['bid'];
        $subject = sanitize_text_field($message['subject']);
        $from = sanitize_text_field($message['from']);
        $body = 'R:' . gmdate('ymd/Hi') . 'Z @:' . $local . ' $:' . $bid . "\r\n" . $body;
        $headers = $message['b2_headers'];
        if ($headers !== '') {
            // Preserve the original B2 headers, with the body length updated
            // for the local hop. Normalize only envelope line endings.
            $headers = preg_replace('/^[ \t]*BODY[ \t]*:[^\r\n]*/mi', 'Body: ' . strlen($body), $headers) ?? $headers;
            $headers = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $headers));
        } else {
            $headers = implode("\r\n", [
                'MID: ' . $bid,
                'Date: ' . $message['date'],
                'Type: Bulletin',
                'From: ' . $from,
                'To: ' . $area . ($distribution === '' ? '' : '@' . $distribution),
                'Subject: ' . $subject,
                'Body: ' . strlen($body),
            ]);
        }
        $raw = $headers . "\r\n\r\n" . $body;
        $row = [
            'bid_key' => $bid,
            'message_type' => 'B',
            'from_user_id' => 0,
            'from_callsign' => $from,
            'to_callsign' => $area,
            'area_tag' => $area,
            'authored_route' => $distribution,
            'route_target' => $distribution,
            'route_lines' => $history,
            'subject' => $subject,
            'raw_headers' => '',
            'raw_message' => $raw,
            'state' => 'awaiting_route',
            'last_error' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->insert(self::outgoing_table(), $row) !== 1) {
            return false;
        }
        return self::sync_bulletin_deliveries((object) ($row + ['id' => (int) $wpdb->insert_id]), $routes);
    }

    /** Select all cards whose area and optional distribution match. */
    private static function bulletin_forwarding_partners(string $area, string $distribution, string $history, array $routes, bool $received = false): array
    {
        $partners = [];
        foreach ($routes as $route) {
            if (is_array($route) && self::bulletin_matches_partner($area, $distribution, $history, $route, '', $received)) {
                $call = strtoupper(trim((string) $route['callsign']));
                $partners[$call] = $call;
            }
        }
        return array_values($partners);
    }

    public static function bulletin_matches_partner(string $area, string $distribution, string $history, array $route, string $transport_peer = '', bool $received = false): bool
    {
        return self::bulletin_card_decision($area, $distribution, $history, $route, $transport_peer, $received) === 'match';
    }

    private static function bulletin_card_decision(string $area, string $distribution, string $history, array $route, string $transport_peer, bool $received): string
    {
        $call = strtoupper(trim((string) ($route['callsign'] ?? '')));
        $by_distribution = !empty($route['bulletins_by_distribution']);
        if ($call === '' || empty($route['enabled'])) {
            return 'disabled';
        }
        if (empty($route['fbb_blocked'])) {
            return 'blocked_mode_off';
        }
        if (!empty($route['personal_only'])) {
            return 'personal_only';
        }
        if ($received && empty($route['forward_received_bulletins'])) {
            return 'received_off';
        }
        if (!$by_distribution && !in_array(strtoupper(trim($area)), (array) ($route['bulletin_routes'] ?? []), true)) {
            return 'area_mismatch';
        }

        $at = self::personal_route_entries((string) ($route['at_callsign'] ?? ''));
        $bbs = (string) ($route['bbs_ha'] ?? '');
        if ($transport_peer === '' && preg_match('/^\s*(?:C|CONNECT)\s+(?:1\s+)?([A-Z0-9-]+)/i', (string) ($route['connect_script'] ?? ''), $match)) {
            $transport_peer = $match[1];
        }
        foreach (array_merge([$call, $bbs, $transport_peer], $at) as $identity) {
            if ($identity !== '' && self::bulletin_route_contains_system($history, $identity)) {
                return 'routing_loop';
            }
        }

        $distribution = strtoupper(trim(ltrim($distribution, '@'), " .\t"));
        if ($distribution === '') {
            return $by_distribution ? 'distribution_required' : 'match';
        }
        foreach (array_merge([$call, $bbs], $at) as $identity) {
            if (self::same_route_path($identity, $distribution)
                || (strpos($distribution, '.') === false && self::same_route_system($identity, $distribution))) {
                return 'match';
            }
        }
        $rules = self::personal_route_entries(
            (string) ($route['hierarchical_routes'] ?? '') . "\n" . (string) ($route['hr_routes'] ?? '')
        );
        foreach ($rules as $rule) {
            $rule = trim($rule, ' .');
            if ($rule !== '' && ($distribution === $rule || substr($distribution, -strlen($rule) - 1) === '.' . $rule)) {
                return 'match';
            }
        }
        return 'distribution_mismatch';
    }

    private static function bulletin_route_contains_system(string $history, string $identity): bool
    {
        foreach (preg_split('/\r\n|\r|\n/', $history) ?: [] as $line) {
            if (preg_match('/^\s*R:/i', $line)) {
                if (preg_match('/@:?[\t ]*([A-Z0-9-]+)/i', $line, $match)
                    && self::same_route_system($match[1], $identity)) {
                    return true;
                }
            } elseif (self::route_contains_system($line, $identity)) {
                return true;
            }
        }
        return false;
    }

    private static function bulletin_route_history(string $stored, string $body): string
    {
        preg_match_all('/^R:[^\r\n]*/mi', str_replace("\r", "\n", $body), $routing);
        $lines = preg_split('/\r\n|\r|\n/', $stored, -1, PREG_SPLIT_NO_EMPTY);
        return implode("\n", array_unique(array_merge($lines ?: [], $routing[0])));
    }

    /** Reconcile pending deliveries under the caller's transaction and outbox-row lock. */
    private static function sync_bulletin_deliveries(object $row, array $routes): bool
    {
        global $wpdb;
        $outgoing = self::outgoing_table();
        $table = self::bulletin_deliveries_table();
        $id = (int) $row->id;
        $now = current_time('mysql', true);
        $distribution = (string) ($row->authored_route ?? '');
        if (($row->authored_route ?? null) === null
            && preg_match('/^TO:[ \t]*[^@\r\n]+@([^\r\n]+)/mi', (string) ($row->raw_headers ?? ''), $match)) {
            // Older queue rows used route_target for the selected peer. Recover the authored @ from the envelope.
            $distribution = strtoupper(trim($match[1]));
        }
        $received = isset($row->from_user_id) && (int) $row->from_user_id === 0 && empty($row->from_packet_id);
        $history = $received ? (string) $row->route_lines
            : self::bulletin_route_history((string) $row->route_lines, (string) ($row->raw_message ?? ''));
        $peers = self::bulletin_forwarding_partners((string) $row->area_tag, $distribution, $history, $routes, $received);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $existing = $wpdb->get_results($wpdb->prepare(
            "SELECT route_peer,state FROM %i WHERE outgoing_id=%d FOR UPDATE", $table, $id), OBJECT_K);
        if ($wpdb->last_error !== '') {
            return false;
        }
        $states = array_map(static function (object $delivery): string { return (string) $delivery->state; }, (array) $existing);
        foreach ($peers as $peer) {
            $current = $states[$peer] ?? '';
            if ($current === '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                if ($wpdb->insert($table, [
                    'outgoing_id' => $id, 'route_peer' => $peer, 'state' => 'ready_route', 'queued_at' => $now, 'updated_at' => $now,
                ]) !== 1) {
                    return false;
                }
                $states[$peer] = 'ready_route';
            } elseif ($current === 'deferred') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                if ($wpdb->update($table, [
                    'state' => 'ready_route', 'claim_token' => '', 'updated_at' => $now,
                ], ['outgoing_id' => $id, 'route_peer' => $peer, 'state' => 'deferred']) === false) {
                    return false;
                }
                $states[$peer] = 'ready_route';
            }
        }
        $pending = array_diff($states, ['sent', 'expired']);
        $complete = $states && !$pending;
        $ready = (bool) array_intersect($peers, array_keys($pending));
        $expired = in_array('expired', $states, true);
        $state = !$complete ? ($ready ? 'ready_route' : 'awaiting_route')
            : (!$expired ? 'sent' : (in_array('sent', $states, true) ? 'completed' : 'expired'));
        $detail = !$complete ? ($ready ? '' : 'no_eligible_bulletin_partner')
            : (!$expired ? 'bulletin_deliveries_complete' : 'bulletin_deliveries_expired');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->update($outgoing, [
            'authored_route' => $distribution,
            'route_target' => $distribution,
            'route_peer' => '',
            'route_lines' => $history,
            'state' => $state,
            'state_detail' => $detail,
            'sent_at' => $state === 'sent' ? $now : null,
            'updated_at' => $now,
        ], ['id' => $id]) === false) {
            return false;
        }
        return true;
    }

    private static function route_contains_system(string $route_lines, string $system): bool
    {
        foreach (self::route_tokens($route_lines) as $token) {
            if (self::same_route_system($token, $system)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,string> */
    private static function route_tokens(string $route_lines): array
    {
        preg_match_all('/[A-Z0-9]+(?:\\/[A-Z0-9]+)*(?:-[0-9]{1,2})?/', strtoupper($route_lines), $matches);
        return isset($matches[0]) ? array_values(array_unique($matches[0])) : [];
    }

    private static function same_route_system(string $left, string $right): bool
    {
        $normalize = static function (string $value): string {
            $value = strtoupper(trim($value));
            $value = preg_replace('/\\.[A-Z0-9.]+$/', '', $value) ?? $value;
            return preg_replace('/-[0-9]{1,2}$/', '', $value) ?? $value;
        };
        return $normalize($left) !== '' && $normalize($left) === $normalize($right);
    }

    private static function same_route_path(string $left, string $right): bool
    {
        $normalize = static function (string $value): string {
            $value = strtoupper(trim(ltrim($value, '@')));
            $value = preg_replace('/\s+/', '', $value) ?? $value;
            $value = str_replace(',', '.', $value);
            return trim($value, '.');
        };
        $left = $normalize($left);
        $right = $normalize($right);
        return $left !== '' && $left === $right;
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
        $outgoing = self::outgoing_table();
        $js8_requests = self::js8_requests_table();

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$js8_requests} (
            report_day date NOT NULL,
            area_id bigint(20) unsigned NOT NULL DEFAULT 0,
            quantity bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (area_id,report_day)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$areas} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_tag varchar(64) NOT NULL,
            display_name varchar(160) NOT NULL DEFAULT '',
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            js8_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
            next_message_number bigint(20) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_tag (area_tag),
            KEY enabled_tag (enabled,area_tag)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$bulletins} (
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
            message_date_utc datetime DEFAULT NULL,
            message_date_source varchar(8) NOT NULL DEFAULT '',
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
            KEY message_date_backfill (message_date_utc,id),
            KEY area_subject (area_id,subject(100))
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        // FBB receive stores a complete raw message here before bulletin
        // validation/area creation. The toss phase owns this queue.
        $reads = self::bulletin_reads_table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$reads} (
            user_id bigint(20) NOT NULL,
            bulletin_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (user_id,bulletin_id),
            KEY bulletin_id (bulletin_id)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$incoming} (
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
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        // This table arbitrates BID uniqueness across all packet message types.
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$bids} (
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            storage_type varchar(16) NOT NULL,
            storage_id bigint(20) unsigned NULL,
            state varchar(24) NOT NULL DEFAULT 'stored',
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            receiver_session char(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (bid_key),
            KEY state_received (state,received_at),
            KEY source_received (source_map_peer,received_at)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        // Personal messages use P. JS8 guest storage uses G until the recipient verifies.
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$deferred} (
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
            recipient_packet_id bigint(20) unsigned NULL DEFAULT NULL,
            recipient_user_id bigint(20) unsigned NULL DEFAULT NULL,
            packet_read tinyint(1) NOT NULL DEFAULT 0,
            packet_deleted bigint(20) unsigned NOT NULL DEFAULT 0,
            recipient_callsign varchar(128) NOT NULL DEFAULT '',
            recipient_status varchar(16) NOT NULL DEFAULT 'unmapped',
            state varchar(24) NOT NULL DEFAULT 'pending',
            received_at datetime NOT NULL,
            processed_at datetime NULL,
            mail_port smallint unsigned NOT NULL DEFAULT 0,
            js8_port smallint unsigned NOT NULL DEFAULT 0,
            js8_ack tinyint unsigned NOT NULL DEFAULT 0,
            js8_guest_until datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY deferred_bid (bid_key),
            KEY state_received (state,received_at),
            KEY recipient_state (to_field(64),state),
            KEY js8_guest (message_type,recipient_callsign,js8_guest_until),
            KEY js8_guest_expiry (message_type,js8_guest_until),
            KEY js8_ack_queue (js8_port,js8_ack,received_at),
            KEY recipient_packet_status (recipient_packet_id,recipient_status),
            KEY recipient_user_status (recipient_user_id,recipient_status)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        if (!CM_FIDO_Schema::apply("CREATE TABLE {$quarantine} (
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
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        // Store no message content here. This records where duplicate BIDs and
        // other receive outcomes came from for audit and troubleshooting.
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$events} (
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
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        // Outbound packet messages have their own private queue and state
        // machine. The FTN netmail outbox is intentionally not reused here.
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$outgoing} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            from_user_id bigint(20) unsigned NOT NULL,
            from_packet_id bigint(20) unsigned NOT NULL DEFAULT 0,
            from_callsign varchar(128) NOT NULL DEFAULT '',
            to_callsign varchar(128) NOT NULL DEFAULT '',
            area_tag varchar(64) NOT NULL DEFAULT '',
            route_target varchar(128) NOT NULL DEFAULT '',
            authored_route varchar(128) DEFAULT NULL,
            mail_port smallint unsigned NOT NULL DEFAULT 0,
            route_peer varchar(16) NOT NULL DEFAULT '',
            route_lines longtext NOT NULL,
            subject varchar(255) NOT NULL DEFAULT '',
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            recipient_packet_id bigint(20) unsigned NULL DEFAULT NULL,
            recipient_user_id bigint(20) unsigned NULL DEFAULT NULL,
            recipient_status varchar(16) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL DEFAULT 'awaiting_route',
            state_detail varchar(64) NOT NULL DEFAULT '',
            attempts int(10) unsigned NOT NULL DEFAULT 0,
            last_error text NOT NULL,
            non_delivery_notified_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            sent_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY outgoing_bid (bid_key),
            KEY state_created (state,created_at),
            KEY recipient_state (to_callsign(64),state),
            KEY route_state (route_peer,state),
            KEY sender_created (from_user_id,created_at)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }

        $deliveries = self::bulletin_deliveries_table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$deliveries} (
            outgoing_id bigint(20) unsigned NOT NULL,
            route_peer varchar(16) NOT NULL,
            state varchar(24) NOT NULL DEFAULT 'ready_route',
            state_detail varchar(64) NOT NULL DEFAULT '',
            claim_token varchar(36) NOT NULL DEFAULT '',
            queued_at datetime NULL,
            expired_at datetime NULL,
            updated_at datetime NOT NULL,
            sent_at datetime NULL,
            PRIMARY KEY  (outgoing_id,route_peer),
            KEY peer_state (route_peer,state),
            KEY peer_queue_age (route_peer,state,queued_at),
            KEY state_updated (state,updated_at)
        ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($js8_requests))) === $js8_requests
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $deferred, $wpdb->esc_like('js8_ack'))) === 'js8_ack'
            && self::bulletin_reads_support_terminal()
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $outgoing, $wpdb->esc_like('non_delivery_notified_at'))) === 'non_delivery_notified_at'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $deliveries, $wpdb->esc_like('expired_at'))) === 'expired_at'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $deliveries, $wpdb->esc_like('queued_at'))) === 'queued_at'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Check the receive-owner column before marking the schema current.
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $bids, $wpdb->esc_like('receiver_session'))) === 'receiver_session'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            && $wpdb->query($wpdb->prepare("UPDATE %i SET queued_at=%s WHERE queued_at IS NULL", $deliveries, current_time('mysql', true))) !== false) {
            CM_FIDO_Schema::mark(self::DB_VERSION_OPTION, self::DB_VERSION);
        }
    }
}
