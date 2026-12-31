<?php
/**
 * Private FTN netmail storage, import, and user-facing inbox.
 *
 * @package CM_Fido
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once __DIR__ . '/class-cm-fido-packed-message.php';
require_once __DIR__ . '/class-cm-fido-ansi.php';
require_once __DIR__ . '/class-cm-fido-ftn-networks.php';

final class CM_FIDO_Messages
{
    private const DB_VERSION = '10';
    private const DB_VERSION_OPTION = 'cm_fido_messages_db_version';
    private const ROUTE_VERSION_OPTION = 'cm_fido_messages_route_version';
    private const OUTBOUND_CRON_HOOK = 'cm_fido_process_outbound_queue';
    private const MAX_BODY_BYTES = 1048576;
    private const MAX_OUTBOUND_BODY_BYTES = 65536;
    private const MAX_OUTBOUND_BATCH_MESSAGES = 100;
    private const AREFIX_SUBJECT_MARKER = '__CM_FIDO_AREFIX_SUBJECT__';
    private const FILEFIX_SUBJECT_MARKER = '__CM_FIDO_FILEFIX_SUBJECT__';

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 100);
        add_action('template_redirect', [self::class, 'dispatch_route']);
        add_action('init', [self::class, 'maybe_install'], 0);
        add_action('admin_post_cm_fido_send_netmail', [self::class, 'submit_outgoing']);
        add_action('admin_post_cm_fido_retry_netmail', [self::class, 'retry_outgoing']);
        add_action('admin_post_cm_fido_delete_netmail', [self::class, 'delete_incoming']);
        add_action('admin_post_cm_fido_delete_outgoing_netmail', [self::class, 'delete_outgoing']);
        add_action(self::OUTBOUND_CRON_HOOK, [self::class, 'process_outbound_queue']);
    }

    public static function activate(): void
    {
        self::install_table();
        self::register_routes();
        flush_rewrite_rules(false);
        update_option(self::ROUTE_VERSION_OPTION, '12', false);
        self::routes_updated();
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules(false);
    }

    public static function maybe_install(): void
    {
        if (!CM_FIDO_Schema::current(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            $previous_version = (string) get_option(self::DB_VERSION_OPTION, '');
            self::install_table();
            if ((int) $previous_version < 7) {
                self::routes_updated();
            }
        }
        if (get_option(self::ROUTE_VERSION_OPTION) !== '12') {
            self::register_routes();
            flush_rewrite_rules(false);
            update_option(self::ROUTE_VERSION_OPTION, '12', false);
            self::routes_updated();
        }
    }

    public static function table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_netmail';
    }

    private static function outbox_table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_outbox';
    }

    /** Create or refresh one private system notice delivered to the mapped Sysop administrator. */
    public static function upsert_sysop_notice(string $notice_key, string $subject, string $body): bool
    {
        global $wpdb;
        $recipient = self::resolve_recipient('Sysop');
        if (($recipient['status'] ?? '') !== 'user' || (int) ($recipient['user_id'] ?? 0) < 1) {
            return false;
        }
        $notice_key = trim($notice_key);
        if ($notice_key === '') {
            return false;
        }
        $dedupe_key = hash('sha256', 'cm-fido-system-notice:' . $notice_key);
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $existing_id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key=%s LIMIT 1', $table, $dedupe_key));
        $now = current_time('mysql', true);
        $subject = self::clean_field($subject, 72);
        $body = sanitize_textarea_field($body);
        $record = [
            'recipient_user_id' => (int) $recipient['user_id'],
            'recipient_status' => 'user',
            'to_name' => 'Sysop',
            'from_name' => 'Anything Goes BBS',
            'subject' => $subject,
            'body' => $body,
            'msgid' => 'CMFIDO-SYSOP-' . substr($dedupe_key, 0, 16),
            'dedupe_key' => $dedupe_key,
            'packet_sha256' => hash('sha256', 'local-system-notice:' . $notice_key),
            'packet_source' => 'Anything Goes BBS',
            'packet_destination' => '',
            'origin_address' => '',
            'destination_address' => '',
            'ftn_date' => gmdate('d M y  H:i:s'),
            'received_at' => $now,
            'is_private' => 1,
            'is_unverified' => 0,
        ];
        if ($existing_id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            return $wpdb->update($table, $record, ['id' => $existing_id]) !== false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert($table, $record) !== false;
    }

    private static function install_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $table = self::table_name();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            recipient_user_id bigint(20) unsigned NULL,
            recipient_packet_id bigint(20) unsigned NULL,
            recipient_status varchar(24) NOT NULL DEFAULT 'unmatched',
            to_name varchar(36) NOT NULL DEFAULT '',
            from_name varchar(36) NOT NULL DEFAULT '',
            subject varchar(72) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            ansi_source longtext NULL,
            msgid varchar(255) NOT NULL DEFAULT '',
            reply_msgid varchar(255) NOT NULL DEFAULT '',
            control_data longtext NULL,
            dedupe_key char(64) NOT NULL,
            packet_sha256 char(64) NOT NULL,
            packet_source varchar(40) NOT NULL DEFAULT '',
            packet_destination varchar(40) NOT NULL DEFAULT '',
            origin_address varchar(40) NOT NULL DEFAULT '',
            destination_address varchar(40) NOT NULL DEFAULT '',
            ftn_date varchar(20) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            is_private tinyint(1) unsigned NOT NULL DEFAULT 1,
            is_unverified tinyint(1) unsigned NOT NULL DEFAULT 0,
            terminal_read tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY recipient_received (recipient_user_id, received_at),
            KEY recipient_packet (recipient_packet_id),
            KEY received_at (received_at),
            KEY packet_sha256 (packet_sha256)
        ) {$collate};";
        if (!CM_FIDO_Schema::apply($sql, self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        $outbox = self::outbox_table_name();
        $outbox_sql = "CREATE TABLE {$outbox} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            sender_user_id bigint(20) unsigned NOT NULL,
            sender_packet_id bigint(20) unsigned NULL,
            recipient_address varchar(128) NOT NULL DEFAULT '',
            origin_aka varchar(128) NOT NULL DEFAULT '',
            next_hop_address varchar(128) NOT NULL DEFAULT '',
            route_id varchar(36) NOT NULL DEFAULT '',
            message_address varchar(128) NOT NULL DEFAULT '',
            delivery_mode varchar(16) NOT NULL DEFAULT 'normal',
            remote_address varchar(128) NOT NULL DEFAULT '',
            to_name varchar(36) NOT NULL,
            from_name varchar(36) NOT NULL,
            subject varchar(72) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'queued',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            last_error text NOT NULL,
            msgid varchar(255) NOT NULL,
            reply_msgid varchar(255) NOT NULL DEFAULT '',
            packet_filename varchar(128) NOT NULL DEFAULT '',
            packet_sha256 char(64) NOT NULL DEFAULT '',
            packet_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            sent_at datetime NULL,
            PRIMARY KEY  (id),
            KEY sender_created (sender_user_id,created_at),
            KEY sender_packet (sender_packet_id),
            KEY msgid (msgid(191)),
            KEY status_updated (status,updated_at),
            KEY next_hop_address (next_hop_address),
            KEY remote_address (remote_address)
        ) {$collate};";
        if (!CM_FIDO_Schema::apply($outbox_sql, self::DB_VERSION_OPTION, self::DB_VERSION)) {
            return;
        }
        if ((int) get_option(self::DB_VERSION_OPTION, 0) < 7
            && CM_FIDO_Schema::needsMigration(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            // Preserve queued and historical rows created before next-hop separation.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET next_hop_address=remote_address WHERE next_hop_address='' AND remote_address<>''", $outbox)) === false) {
                CM_FIDO_Schema::invalidate(self::DB_VERSION_OPTION, self::DB_VERSION);
                return;
            }
        }
        CM_FIDO_Schema::mark(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    public static function register_routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/packet/nodes/([A-Za-z0-9-]+)/?$', 'index.php?cm_fido_route=packet-node&cm_fido_node_call=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/packet/nodes/?$', 'index.php?cm_fido_route=packet-nodes');
        CM_FIDO_BBS_URL::addRule('/packet/mheard/?$', 'index.php?cm_fido_route=packet-mheard');
        CM_FIDO_BBS_URL::addRule('/packet/kiss/?$', 'index.php?cm_fido_route=packet-kiss');
        CM_FIDO_BBS_URL::addRule('/packet/routes/?$', 'index.php?cm_fido_route=packet-routes');
        CM_FIDO_BBS_URL::addRule('/packet/white-pages/?$', 'index.php?cm_fido_route=packet-white-pages');
        CM_FIDO_BBS_URL::addRule('/packet/bbs-directory/?$', 'index.php?cm_fido_route=packet-bbs-directory');
        CM_FIDO_BBS_URL::addRule('/packet/js8map/?$', 'index.php?cm_fido_route=packet-js8-received');
        CM_FIDO_BBS_URL::addRule('/packet/?$', 'index.php?cm_fido_route=packet-home');
        CM_FIDO_BBS_URL::addRule('/?$', 'index.php?cm_fido_route=bbs-home');
        CM_FIDO_BBS_URL::addRule('/terminal/?$', 'index.php?cm_fido_route=web-terminal');
        CM_FIDO_BBS_URL::addRule('/netmail/?$', 'index.php?cm_fido_route=netmail');
        CM_FIDO_BBS_URL::addRule('/netmail/compose/?$', 'index.php?cm_fido_route=netmail-compose');
        CM_FIDO_BBS_URL::addRule('/netmail/outgoing/([0-9]+)/?$', 'index.php?cm_fido_route=netmail-outgoing-message&cm_fido_outgoing_id=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/netmail/([0-9]+)/?$', 'index.php?cm_fido_route=netmail-message&cm_fido_message_id=$matches[1]');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = 'cm_fido_route';
        $vars[] = 'cm_fido_message_id';
        $vars[] = 'cm_fido_outgoing_id';
        $vars[] = 'cm_fido_node_call';
        $vars[] = 'cm_fido_page';
        $vars[] = 'cm_fido_outbox_page';
        $vars[] = 'cm_fido_inbox_view';
        return $vars;
    }

    /** Load netmail styles only on the plugin's front-end routes. */
    public static function enqueue_assets(): void
    {
        if (!in_array((string) get_query_var('cm_fido_route'), ['bbs-help', 'bbs-home', 'packet-home', 'packet-js8-received', 'packet-routes', 'packet-nodes', 'packet-node', 'packet-mheard', 'packet-kiss', 'packet-white-pages', 'packet-bbs-directory', 'packet-chat', 'aprs', 'netmail', 'netmail-message', 'netmail-outgoing-message', 'netmail-compose'], true)) {
            return;
        }
        if (in_array((string) get_query_var('cm_fido_route'), ['packet-routes', 'packet-nodes', 'packet-node'], true)) {
            wp_enqueue_script('cm-fido-packet-refresh', CM_FIDO_URL . 'assets/cm-fido-packet-refresh.js', [], CM_FIDO_VERSION, true);
        }
        $style_path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        $style_version = is_file($style_path) ? (string) filemtime($style_path) : CM_FIDO_VERSION;
        wp_enqueue_style(
            'cm-fido-netmail',
            CM_FIDO_URL . 'assets/cm-fido-netmail.css',
            [],
            $style_version
        );
    }

    /** Import private netmail only; echomail is handled by CM_FIDO_EchoMail. */
    public static function import_packet(string $path, array $inspection, bool $authenticated, bool $accept_unauthenticated_netmail = false): array
    {
        $inspection_status = (string) ($inspection['status'] ?? '');
        $eligible_authenticated = $authenticated && $inspection_status === 'validated_pending_toss';
        $eligible_unverified = $inspection_status === 'quarantined_unverified'
            && (!$authenticated || $accept_unauthenticated_netmail);
        if (!$eligible_authenticated && !$eligible_unverified) {
            return ['status' => 'not_eligible', 'imported' => 0, 'reason' => 'Packet validation did not permit netmail import.'];
        }
        $packet_password_matches = !array_key_exists('packet_password_matches', $inspection) || (bool) $inspection['packet_password_matches'];
        $unverified = !$authenticated || !$packet_password_matches;
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) < 60) {
            return ['status' => 'error', 'imported' => 0, 'reason' => 'Could not read the validated packet.'];
        }
        $packet_hash = hash('sha256', $bytes);
        $packet_source = (string) ($inspection['packet_source'] ?? '');
        $packet_destination = (string) ($inspection['packet_destination'] ?? '');
        $network_zone = (int) ($inspection['network_zone'] ?? 0);
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $position = 58;
        $message_index = 0;
        $counts = ['imported' => 0, 'duplicates' => 0, 'skipped_echo' => 0, 'skipped_unverified' => 0, 'unmatched' => 0];
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        try {
            $length = strlen($bytes);
            while ($position + 2 <= $length) {
                $type = self::u16le($bytes, $position);
                if ($type === 0) {
                    break;
                }
                $packed = CM_FIDO_Packed_Message::read($bytes, $position, self::MAX_BODY_BYTES);
                $header = $packed['header'];
                $raw_body = $packed['body'];
                $attrs = self::u16le($header, 10);
                $to = self::fixed_string($header, 34, 36);
                $from = self::fixed_string($header, 70, 36);
                $subject = self::fixed_string($header, 106, 72);
                $message_index++;
                $position = $packed['next'];

                $parsed = self::parse_body($raw_body);
                if ($parsed['is_echo']) {
                    $counts['skipped_echo']++;
                    continue;
                }
                $is_private = (bool) ($attrs & 0x0001);
                if (!$is_private) {
                    continue;
                }

                $to = self::clean_field(self::decode_text($to, $parsed['charset']), 36);
                $from = self::clean_field(self::decode_text($from, $parsed['charset']), 36);
                $subject = self::clean_field(self::decode_text($subject, $parsed['charset']), 72);
                $origin = self::message_address($parsed['intl_from'], self::address_parts(preg_replace('/@.*$/', '', $packet_source))[0], self::u16le($header, 6), self::u16le($header, 2), $parsed['fmpt']);
                $destination = self::message_address($parsed['intl_to'], self::address_parts(preg_replace('/@.*$/', '', $packet_destination))[0], self::u16le($header, 8), self::u16le($header, 4), $parsed['topt']);
                if (CM_FIDO_FTN_Networks::scope($origin, $zones) !== $network_zone
                    || CM_FIDO_FTN_Networks::scope($destination, $zones) !== $network_zone
                    || ($network_zone !== 0 && CM_FIDO_FTN_Networks::numeric($destination) !== CM_FIDO_FTN_Networks::numeric($packet_destination))) {
                    throw new RuntimeException('Netmail message addresses do not belong to the receiving FTN network.');
                }
                if ($network_zone !== 0) {
                    $domain = explode('@', $packet_source, 2)[1] ?? 'fidonet';
                    $origin = CM_FIDO_FTN_Networks::numeric($origin) . '@' . $domain;
                    $destination = $packet_destination;
                }
                if (strcasecmp($to, 'FileFix') === 0) {
                    // Reserve this service name; never store a password-bearing request in a mailbox.
                    $peer = (string) ($inspection['filefix_peer'] ?? '');
                    $numeric = static fn(string $aka): string => explode('@', CM_FIDO_Files::feed_key($aka), 2)[0];
                    if (!$unverified && $peer !== '' && class_exists('CM_FIDO_Files')
                        && $numeric($origin) === $numeric($peer) && CM_FIDO_Files::feed_key($packet_source) === CM_FIDO_Files::feed_key($peer)
                        && $numeric($destination) === $numeric($packet_destination) && $from !== '') {
                        $owner = self::resolve_recipient('Sysop');
                        if (($owner['status'] ?? '') === 'user' && user_can((int) $owner['user_id'], 'manage_options')) {
                            $request_key = $parsed['msgid'] !== '' ? strtolower(trim($parsed['msgid'])) : $packet_hash . ':' . $message_index;
                            $reply = CM_FIDO_Files::filefix($peer, $subject, self::decode_body($parsed['body'], $parsed['charset']), $request_key);
                            if ($reply !== null) {
                                $local = self::canonical_aka((string) ($packet_destination));
                                $remote = self::canonical_aka($peer);
                                $serial = $local ? CM_FIDO_BinkP_Client::allocate_msgid($local) : null;
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Queue a unique FileFix response directly in the FTN outbox.
                                if (!$serial || !$remote || !$wpdb->insert(self::outbox_table_name(), [
                                    'sender_user_id' => (int) $owner['user_id'], 'recipient_address' => $remote,
                                    'origin_aka' => $network_zone !== 0 ? $local : '',
                                    'next_hop_address' => $remote, 'remote_address' => $remote, 'route_id' => 'filefix-direct',
                                    'message_address' => '', 'delivery_mode' => 'normal', 'to_name' => $from, 'from_name' => 'FileFix',
                                    'subject' => 'FileFix response', 'body' => $reply, 'status' => 'queued', 'attempts' => 0,
                                    'last_error' => '', 'msgid' => $serial, 'created_at' => current_time('mysql', true),
                                    'updated_at' => current_time('mysql', true),
                                ])) { throw new RuntimeException('Could not queue FileFix response.'); }
                            }
                        }
                    }
                    continue;
                }
                $route = self::resolve_recipient($to, $unverified ? '' : $parsed['reply_msgid'], $origin, $destination, true);
                if ($unverified) {
                    if ($accept_unauthenticated_netmail) {
                        if (($route['status'] ?? '') !== 'user' || (int) ($route['user_id'] ?? 0) < 1) {
                            $counts['skipped_unverified']++;
                            continue;
                        }
                    } elseif (strcasecmp(trim($to), 'Sysop') !== 0) {
                        $counts['skipped_unverified']++;
                        continue;
                    }
                }
                if ($route['status'] === 'unmatched' || $route['status'] === 'ambiguous') {
                    $counts['unmatched']++;
                }

                $msgid = self::clean_field($parsed['msgid'], 255);
                $dedupe_key = $msgid !== ''
                    ? hash('sha256', 'msgid:' . strtolower(trim($msgid)))
                    : hash('sha256', 'packet:' . $packet_hash . ':' . $message_index);
                $decoded = self::decode_body($parsed['body'], $parsed['charset'], true);
                $source = CM_FIDO_ANSI::source($raw_body, $decoded);
                $record = [
                    'recipient_user_id' => $route['user_id'],
                    'recipient_packet_id' => $route['packet_id'] ?? null,
                    'recipient_status' => $route['status'],
                    'to_name' => $to,
                    'from_name' => $from,
                    'subject' => $subject,
                    'body' => CM_FIDO_ANSI::storageText(CM_FIDO_ANSI::clean($decoded), $source),
                    'msgid' => $msgid,
                    'dedupe_key' => $dedupe_key,
                    'packet_sha256' => $packet_hash,
                    'packet_source' => $packet_source,
                    'packet_destination' => $packet_destination,
                    'origin_address' => $origin,
                    'destination_address' => $destination,
                    'ftn_date' => self::clean_field(self::fixed_string($header, 14, 20), 20),
                    'received_at' => current_time('mysql', true),
                    'is_private' => 1,
                    'is_unverified' => $unverified ? 1 : 0,
                ];
                $record['ansi_source'] = $source;
                $record['reply_msgid'] = self::clean_field($parsed['reply_msgid'], 255);
                $record['control_data'] = $parsed['control_data'];
                $formats = ['%d','%d','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s'];
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                $inserted = $wpdb->insert($table, $record, $formats);
                if ($inserted === false) {
                    if (stripos((string) $wpdb->last_error, 'duplicate') !== false) {
                        $counts['duplicates']++;
                        continue;
                    }
                    throw new RuntimeException('Database could not store a netmail message.');
                }
                $counts['imported']++;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('COMMIT');
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return ['status' => 'error', 'imported' => 0, 'reason' => 'Netmail import transaction failed; the staged packet was retained.'];
        }
        $counts['status'] = 'complete';
        return $counts;
    }

    /** Queue one private outbound message for a logged-in WordPress user. */
    public static function submit_outgoing(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_send_netmail');
        $user_id = get_current_user_id();
        $owner = ['user_id' => $user_id, 'packet_id' => 0];
        $reply = self::find_message(absint($_POST['reply_to'] ?? 0));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the exact checkbox value permits direct delivery.
        $crash_direct = wp_unslash($_POST['crash_direct'] ?? '') === '1';
        $result = self::queue_netmail($owner, [
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- queue_netmail sanitizes the draft for the wire format.
            'address' => is_string($_POST['recipient_address'] ?? null) ? wp_unslash($_POST['recipient_address']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- queue_netmail sanitizes the draft for the wire format.
            'recipient' => is_string($_POST['to_name'] ?? null) ? wp_unslash($_POST['to_name']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- queue_netmail sanitizes the draft for the wire format.
            'subject' => is_string($_POST['subject'] ?? null) ? wp_unslash($_POST['subject']) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- queue_netmail sanitizes the draft for the wire format.
            'body' => is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : '',
        ], $crash_direct, $reply);
        if (is_wp_error($result)) {
            self::set_compose_notice($result->get_error_message(), 'error');
            self::redirect_to_compose();
        }
        self::set_mail_notice($result, 'success');
        self::redirect_to_inbox();
    }

    /** Queue mail for an already authenticated mailbox owner. */
    public static function queue_netmail(array $owner, array $draft, bool $crash_direct = false, ?object $reply = null)
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',(int)$owner['user_id'],'FTN',0,null,(int)($owner['packet_id']??0))) return new WP_Error('mail_policy','Netmail sending disabled.');
        if (!CM_FIDO_Terminal_Callers::verified((int) ($owner['user_id'] ?? 0), (int) ($owner['packet_id'] ?? 0))) {
            return new WP_Error('netmail_verification', __('Verify your BBS account before sending netmail. You can still contact SYSOP.', 'anything-goes-bbs'));
        }
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zones = CM_FIDO_FTN_Networks::configured($settings);
        $address = CM_FIDO_FTN_Networks::link_aka(sanitize_text_field($draft['address']), $zones);
        $to_name = self::outbound_field($draft['recipient']);
        $subject = self::outbound_field($draft['subject']);
        $body = str_replace("\0", '', sanitize_textarea_field($draft['body']));
        if ($address === null || $to_name === '' || strlen($to_name) > 36 || $subject === '' || strlen($subject) > 72 || trim($body) === '' || strlen($body) > self::MAX_OUTBOUND_BODY_BYTES || in_array($subject, [self::AREFIX_SUBJECT_MARKER, self::FILEFIX_SUBJECT_MARKER], true)) {
            return new WP_Error('invalid_netmail', __('Enter a valid FTN address, recipient name of up to 36 bytes, subject of up to 72 bytes, and body of 1–65,536 bytes.', 'anything-goes-bbs'));
        }
        $from_name = self::terminal_sender_name($owner);
        if ($from_name === '') {
            return new WP_Error('missing_name', __('A sender name is required.', 'anything-goes-bbs'));
        }
        $isolated_origin = $zones[CM_FIDO_FTN_Networks::zone($address)] ?? '';
        $origin = self::canonical_aka($isolated_origin ?: (string) $settings['primary_aka']);
        if ($origin === null) {
            return new WP_Error('missing_origin', __('The site administrator has not configured a valid primary FTN address.', 'anything-goes-bbs'));
        }
        $route = $crash_direct ? self::resolve_direct_peer($address) : self::resolve_outbound_route($address);
        $reply_msgid = $reply && CM_FIDO_FTN_Networks::link_aka((string) $reply->origin_address, $zones) === $address
            && self::normalize_name((string) $reply->from_name) === self::normalize_name($to_name)
            ? self::clean_field((string) $reply->msgid, 255) : '';
        global $wpdb;
        $now = current_time('mysql', true);
        $msgid = CM_FIDO_BinkP_Client::allocate_msgid($origin);
        if ($msgid === null) {
            return new WP_Error('msgid_unavailable', __('An FTN message serial could not be reserved.', 'anything-goes-bbs'));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $inserted = $wpdb->insert(self::outbox_table_name(), [
            'sender_user_id' => $owner['user_id'],
            'sender_packet_id' => $owner['packet_id'] ?: null,
            'recipient_address' => $address,
            'origin_aka' => $isolated_origin,
            'next_hop_address' => $route['next_hop_address'] ?? '',
            'remote_address' => $route['next_hop_address'] ?? '',
            'route_id' => $route['route_id'] ?? '',
            'message_address' => $route['message_address'] ?? '',
            'delivery_mode' => $crash_direct ? 'crash_direct' : 'normal',
            'to_name' => $to_name,
            'from_name' => $from_name,
            'subject' => $subject,
            'body' => $body,
            'status' => $route !== null ? 'queued' : ($crash_direct ? 'awaiting_direct' : 'awaiting_route'),
            'attempts' => 0,
            'last_error' => $route !== null ? '' : ($crash_direct
                ? __('No active exact nodelist node with a BinkP endpoint (IBN and INA) is available for this recipient.', 'anything-goes-bbs')
                : __('No outbound route is configured for this destination. An administrator must add a route before delivery.', 'anything-goes-bbs')),
            'msgid' => $msgid,
            'reply_msgid' => $reply_msgid,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted === false) {
            return new WP_Error('queue_failed', __('The message could not be added to the outgoing queue.', 'anything-goes-bbs'));
        }
        if ($route !== null) {
            self::schedule_outbound_queue();
            return __('Netmail was queued for delivery.', 'anything-goes-bbs');
        }
        return __('Netmail was saved and is awaiting a usable route.', 'anything-goes-bbs');
    }

    /** Queue an administrator-requested AreaFix command without storing its password in the outbox. */
    public static function queue_areafix_request(string $address, array $commands): array
    {
        return self::queue_fix_request($address, $commands, false);
    }

    public static function queue_filefix_request(string $address, array $commands): array
    {
        return self::queue_fix_request($address, $commands, true);
    }

    public static function valid_filefix_command(string $command): bool
    {
        return (bool) preg_match('/^(?:%HELP|%LIST|%QUERY|%RESCAN +[A-Z0-9][A-Z0-9._-]{0,79}(?: +(?:[1-9]|[1-4][0-9]|50))?|[+-][A-Z0-9][A-Z0-9._-]{0,79}|\+[A-Z0-9][A-Z0-9._-]{0,79} +R)$/D', $command);
    }

    private static function queue_fix_request(string $address, array $commands, bool $filefix): array
    {
        if (!current_user_can('manage_options')) {
            return ['success' => false, 'message' => __('Only an administrator can send AreaFix requests.', 'anything-goes-bbs')];
        }
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zones = CM_FIDO_FTN_Networks::configured($settings);
        $address = CM_FIDO_FTN_Networks::link_aka($address, $zones);
        $node = $address !== null ? self::find_enabled_node($address) : null;
        if ($node === null) {
            return ['success' => false, 'message' => __('Select an enabled remote node configured for AreaFix.', 'anything-goes-bbs')];
        }
        $secret = $filefix ? CM_FIDO_Files::outbound_filefix_password((string) $address) : trim((string) ($node['areafix_password'] ?? ''));
        if ($secret === '' || ($filefix && empty($node['binkp_password']))) {
            return ['success' => false, 'message' => $filefix ? __('Configure a separate outbound FileFix password and authenticated BinkP node in File Settings.', 'anything-goes-bbs') : __('Save the AreaFix password for this node under Fido settings before sending a request.', 'anything-goes-bbs')];
        }
        $to_name = $filefix ? 'FileFix' : self::outbound_field((string) ($node['areafix_name'] ?? 'AreaFix'));
        if ($to_name === '') {
            $to_name = 'AreaFix';
        }
        $clean_commands = [];
        foreach ($commands as $command) {
            if (!is_scalar($command)) {
                continue;
            }
            $command = strtoupper(trim((string) $command));
            if ($filefix ? !self::valid_filefix_command($command) : !preg_match('/^(?:%LIST|%QUERY|%HELP|[+-](?![+\-%])[\x21-\x7E]{1,64})$/D', $command)) {
                return ['success' => false, 'message' => __('The AreaFix command is invalid.', 'anything-goes-bbs')];
            }
            $clean_commands[] = $command;
        }
        if ($clean_commands === [] || ($filefix && count($clean_commands) > 50)) {
            return ['success' => false, 'message' => __('Choose an AreaFix command to send.', 'anything-goes-bbs')];
        }
        try {
            $endpoint = CM_FIDO_BinkP_Client::resolve_endpoint($node, $address);
        } catch (Throwable $error) {
            return ['success' => false, 'message' => __('The selected AreaFix peer has no usable BinkP endpoint.', 'anything-goes-bbs')];
        }
        if (empty($endpoint['host'])) {
            return ['success' => false, 'message' => __('The selected AreaFix peer has no usable BinkP endpoint.', 'anything-goes-bbs')];
        }
        $isolated_origin = $zones[CM_FIDO_FTN_Networks::zone($address)] ?? '';
        $origin = self::canonical_aka($isolated_origin ?: (string) ($settings['primary_aka'] ?? ''));
        if ($origin === null) {
            return ['success' => false, 'message' => __('Configure a valid primary FTN address before sending AreaFix requests.', 'anything-goes-bbs')];
        }
        $user = wp_get_current_user();
        $from_name = self::sender_name($user);
        if ($from_name === '') {
            $from_name = 'Sysop';
        }
        global $wpdb;
        $now = current_time('mysql', true);
        $msgid = CM_FIDO_BinkP_Client::allocate_msgid($origin);
        if ($msgid === null) {
            return ['success' => false, 'message' => __('An FTN message serial could not be reserved.', 'anything-goes-bbs')];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $inserted = $wpdb->insert(self::outbox_table_name(), [
            'sender_user_id' => get_current_user_id(),
            'recipient_address' => $address,
            'origin_aka' => $isolated_origin,
            'next_hop_address' => $address,
            'remote_address' => $address,
            'route_id' => $filefix ? 'filefix-direct' : 'areafix-direct',
            'message_address' => '',
            'delivery_mode' => 'normal',
            'to_name' => self::truncate_utf8($to_name, 36),
            'from_name' => $from_name,
            'subject' => $filefix ? self::FILEFIX_SUBJECT_MARKER : self::AREFIX_SUBJECT_MARKER,
            'body' => implode("\n", $clean_commands),
            'status' => 'queued',
            'attempts' => 0,
            'last_error' => '',
            'msgid' => $msgid,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted === false) {
            return ['success' => false, 'message' => __('The AreaFix request could not be added to the outgoing queue.', 'anything-goes-bbs')];
        }
        self::schedule_outbound_queue();
        return ['success' => true, 'message' => $filefix ? __('FileFix request queued as private netmail. Read the reply in the Sysop inbox.', 'anything-goes-bbs') : __('AreaFix request queued as private netmail. Read the reply in the Sysop inbox.', 'anything-goes-bbs')];
    }

    /** Retry a failed outgoing message owned by this user or reviewed by an admin. */
    public static function retry_outgoing(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_retry_netmail');
        $id = absint($_POST['message_id'] ?? 0);
        $outbox_page = max(1, absint($_POST['outbox_page'] ?? 1));
        $inbox_view = sanitize_key((string) ($_POST['inbox_view'] ?? ''));
        global $wpdb;
        $table = self::outbox_table_name();
        $admin = current_user_can('manage_options');
        $where = $admin
            ? $wpdb->prepare('id=%d AND status=%s', $id, 'failed')
            : $wpdb->prepare('id=%d AND status=%s', $id, 'failed') . ' AND ' . self::owner_where('sender', get_current_user_id());
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        $result = $wpdb->query($wpdb->prepare("UPDATE %i SET status='queued',last_error='',updated_at=%s WHERE {$where}", $table, current_time('mysql', true)));
        if ($admin && !empty($_POST['return_to_queues'])) {
            if ($result === 1) self::schedule_outbound_queue();
            wp_safe_redirect(admin_url('admin.php?page=cm-fido-admin-mail&netmail_retry='.($result===1?'queued':'unavailable').'#bbs-delivery-queues'),303);
            exit;
        }
        if ($result === 1) {
            self::schedule_outbound_queue();
            self::set_mail_notice(__('The failed message was queued for another delivery attempt.', 'anything-goes-bbs'), 'success');
            self::redirect_to_inbox($outbox_page, $inbox_view);
        } else {
            self::set_compose_notice(__('That failed outgoing message could not be retried.', 'anything-goes-bbs'), 'error');
        }
        self::redirect_to_compose();
    }

    /** Delete an inbound message owned by the current user, or any message for an admin. */
    public static function delete_incoming(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_delete_netmail');
        $id = absint($_POST['message_id'] ?? 0);
        if ($id < 1) {
            self::set_mail_notice(__('The selected message could not be deleted.', 'anything-goes-bbs'), 'error');
            self::redirect_to_inbox();
        }

        global $wpdb;
        $where = current_user_can('manage_options')
            ? $wpdb->prepare('id=%d', $id)
            : $wpdb->prepare('id=%d', $id) . ' AND ' . self::owner_where('recipient', get_current_user_id());
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$where}", self::table_name()));
        if ($deleted === 1) {
            self::set_mail_notice(__('Netmail message deleted.', 'anything-goes-bbs'), 'success');
        } else {
            self::set_mail_notice(__('The selected message could not be deleted.', 'anything-goes-bbs'), 'error');
        }
        self::redirect_to_inbox();
    }

    /** Delete an outgoing message owned by the current user, or any non-sending row for an admin. */
    public static function delete_outgoing(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_delete_outgoing_netmail');
        $id = absint($_POST['message_id'] ?? 0);
        $outbox_page = max(1, absint($_POST['outbox_page'] ?? 1));
        $inbox_view = sanitize_key((string) ($_POST['inbox_view'] ?? ''));
        if ($id < 1) {
            self::set_mail_notice(__('The selected outgoing message could not be deleted.', 'anything-goes-bbs'), 'error');
            self::redirect_to_inbox($outbox_page, $inbox_view);
        }

        global $wpdb;
        $admin = current_user_can('manage_options');
        $where = $admin
            ? $wpdb->prepare('id=%d AND status<>%s', $id, 'sending')
            : $wpdb->prepare('id=%d AND status<>%s', $id, 'sending') . ' AND ' . self::owner_where('sender', get_current_user_id());
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$where}", self::outbox_table_name()));
        if ($deleted === 1) {
            self::set_mail_notice(__('Outgoing netmail message deleted.', 'anything-goes-bbs'), 'success');
        } else {
            self::set_mail_notice(__('The selected outgoing message could not be deleted. Messages currently being sent cannot be deleted.', 'anything-goes-bbs'), 'error');
        }
        self::redirect_to_inbox($outbox_page, $inbox_view);
    }

    /** Send up to 100 queued messages for the oldest pending node in one BinkP session. */
    public static function process_outbound_queue(): void
    {
        global $wpdb;
        $table = self::outbox_table_name();
        $now = current_time('mysql', true);
        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE status=%s OR (status=%s AND updated_at < %s) ORDER BY id ASC LIMIT 1",
            $table, 'queued',
            'sending',
            $stale
        ));
        if (!$row) {
            return;
        }
        $remote_address = (string) ($row->next_hop_address ?: $row->remote_address);
        $recipient_address = self::canonical_aka((string) ($row->recipient_address ?? ''));
        if ($recipient_address === null) {
            // Rows created before the recipient/next-hop split used remote_address for both.
            $recipient_address = self::canonical_aka($remote_address);
        }
        $delivery_mode = (string) ($row->delivery_mode ?? 'normal') === 'crash_direct' ? 'crash_direct' : 'normal';
        $is_areafix = in_array((string) ($row->route_id ?? ''), ['areafix-direct', 'filefix-direct'], true);
        if ($recipient_address === null) {
            $route = null;
        } elseif ($is_areafix) {
            $peer = self::find_enabled_node($recipient_address);
            $route = $peer === null || ($row->route_id === 'filefix-direct' && empty($peer['binkp_password'])) ? null : [
                'node' => $peer,
                'next_hop_address' => $recipient_address,
                'route_id' => (string) $row->route_id,
                'message_address' => '',
            ];
        } else {
            $route = $delivery_mode === 'crash_direct'
                ? self::resolve_direct_peer($recipient_address)
                : self::resolve_outbound_route($recipient_address);
        }
        if ($route === null) {
            self::finish_outgoing((int) $row->id, $delivery_mode === 'crash_direct' ? 'awaiting_direct' : 'awaiting_route', $delivery_mode === 'crash_direct'
                ? __('No direct BinkP endpoint is currently available for this recipient.', 'anything-goes-bbs')
                : __('No outbound route is currently available for this final recipient.', 'anything-goes-bbs'));
            return;
        }
        $remote_address = $route['next_hop_address'];
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zones = CM_FIDO_FTN_Networks::configured($settings);
        $origin = (string) ($row->origin_aka ?? '');
        if (!CM_FIDO_FTN_Networks::allows_delivery($recipient_address, $remote_address, $route['message_address'], $origin, $zones)) {
            self::finish_outgoing((int) $row->id, 'awaiting_route',
                __('The queued FTN sender does not match the current network and route. Review the message before resending.', 'anything-goes-bbs'));
            return;
        }
        if (
            (string) ($row->next_hop_address ?: $row->remote_address) !== $remote_address ||
            (string) ($row->route_id ?? '') !== $route['route_id'] ||
            (string) ($row->message_address ?? '') !== $route['message_address']
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update($table, [
                'status' => 'queued',
                'next_hop_address' => $remote_address,
                'remote_address' => $remote_address,
                'route_id' => $route['route_id'],
                'message_address' => $route['message_address'],
                'last_error' => '',
                'updated_at' => current_time('mysql', true),
            ], ['id' => (int) $row->id], ['%s','%s','%s','%s','%s','%s','%s'], ['%d']);
            self::schedule_outbound_queue();
            return;
        }
        if (CM_FIDO_BinkP_Client::next_contact_time($remote_address) !== 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='awaiting_zmh',last_error=%s,updated_at=%s
                 WHERE next_hop_address=%s AND (status='queued' OR (status='sending' AND updated_at<%s))",
                $table, __('Waiting for the remote node’s Zone Mail Hour.', 'anything-goes-bbs'), $now, $remote_address, $stale
            ));
            self::schedule_outbound_queue();
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE next_hop_address=%s AND delivery_mode=%s AND (status=%s OR (status=%s AND updated_at < %s)) ORDER BY id ASC LIMIT %d",
            $table, $remote_address,
            $delivery_mode,
            'queued',
            'sending',
            $stale,
            self::MAX_OUTBOUND_BATCH_MESSAGES
        ));
        if (!$candidates) {
            return;
        }

        $claimed_rows = [];
        foreach ($candidates as $candidate) {
            $candidate_recipient = self::canonical_aka((string) ($candidate->recipient_address ?? '')) ?: $remote_address;
            if (!CM_FIDO_FTN_Networks::allows_delivery($candidate_recipient, $remote_address,
                (string) ($candidate->message_address ?? ''), (string) ($candidate->origin_aka ?? ''), $zones)) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='sending',attempts=attempts+1,updated_at=%s WHERE id=%d AND (status='queued' OR (status='sending' AND updated_at < %s))",
                $table, $now,
                (int) $candidate->id,
                $stale
            ));
            if ($claimed === 1) {
                $claimed_rows[] = $candidate;
            }
        }
        if ($claimed_rows === []) {
            return;
        }

        $node = isset($route['node']) && is_array($route['node'])
            ? $route['node']
            : self::find_enabled_node($remote_address);
        if ($node === null) {
            foreach ($claimed_rows as $claimed_row) {
                self::finish_outgoing((int) $claimed_row->id, 'failed', __('The configured remote node is missing or disabled.', 'anything-goes-bbs'));
            }
            return;
        }

        $messages = [];
        $sendable_rows = [];
        foreach ($claimed_rows as $claimed_row) {
            if (!CM_FIDO_BinkP_Client::valid_msgid((string) $claimed_row->msgid)) {
                self::finish_outgoing((int) $claimed_row->id, 'failed', __('The stored FTN MSGID does not have an eight-digit hexadecimal serial.', 'anything-goes-bbs'));
                continue;
            }
            if (!self::mailbox_owner((int) $claimed_row->sender_user_id, (int) ($claimed_row->sender_packet_id ?? 0))) {
                self::finish_outgoing((int) $claimed_row->id, 'failed', __('The sender account is no longer available.', 'anything-goes-bbs'));
                continue;
            }
            $subject = self::outgoing_wire_subject((string) $claimed_row->subject, (string) $claimed_row->recipient_address);
            if ($subject === null) {
                self::finish_outgoing((int) $claimed_row->id, 'failed', __('The saved AreaFix password is no longer available for this peer.', 'anything-goes-bbs'));
                continue;
            }
            $messages[] = [
                'recipient_address' => self::canonical_aka((string) ($claimed_row->recipient_address ?? '')) ?: (string) ($claimed_row->next_hop_address ?: $claimed_row->remote_address),
                'message_address' => (string) ($claimed_row->message_address ?? ''),
                'to_name' => (string) $claimed_row->to_name,
                'from_name' => (string) $claimed_row->from_name,
                'subject' => $subject,
                'body' => (string) $claimed_row->body,
                'msgid' => (string) $claimed_row->msgid,
                'reply_msgid' => (string) ($claimed_row->reply_msgid ?? ''),
                'crash_direct' => (string) ($claimed_row->delivery_mode ?? 'normal') === 'crash_direct',
            ];
            $sendable_rows[] = $claimed_row;
        }
        if ($messages === []) {
            return;
        }

        if ($origin !== '') {
            $settings['packet_origin_aka'] = $origin;
        }
        try {
            $result = CM_FIDO_BinkP_Client::send_batch($node, $settings, $messages);
            foreach ($sendable_rows as $sendable_row) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($table, [
                    'status' => 'sent',
                    'last_error' => '',
                    'packet_filename' => (string) $result['packet_filename'],
                    'packet_sha256' => (string) $result['packet_sha256'],
                    'packet_bytes' => (int) $result['packet_bytes'],
                    'sent_at' => current_time('mysql', true),
                    'updated_at' => current_time('mysql', true),
                ], ['id' => (int) $sendable_row->id], ['%s','%s','%s','%s','%d','%s','%s'], ['%d']);
            }
        } catch (Throwable $error) {
            $reason = self::clean_field($error->getMessage(), 500);
            $status = CM_FIDO_BinkP_Client::next_contact_time($remote_address) === 0 ? 'failed' : 'awaiting_zmh';
            foreach ($sendable_rows as $sendable_row) {
                self::finish_outgoing((int) $sendable_row->id, $status, $reason);
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status='queued'", $table));
        if ($pending > 0 && !wp_next_scheduled(self::OUTBOUND_CRON_HOOK)) {
            wp_schedule_single_event(time(), self::OUTBOUND_CRON_HOOK);
        }
    }

    /** Release deferred outbound mail without counting the wait as a delivery attempt. */
    public static function release_zmh_outbox(): void
    {
        global $wpdb;
        $table = self::outbox_table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $peers = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT next_hop_address FROM %i WHERE status='awaiting_zmh'", $table));
        foreach ((array) $peers as $peer) {
            if (CM_FIDO_BinkP_Client::next_contact_time((string) $peer) !== 0) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='queued',last_error='',updated_at=%s WHERE next_hop_address=%s AND status='awaiting_zmh'",
                $table, current_time('mysql', true), $peer
            ));
            if ($updated > 0) {
                self::schedule_outbound_queue();
            }
        }
    }

    private static function finish_outgoing(int $id, string $status, string $error): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->update(self::outbox_table_name(), [
            'status' => $status,
            'last_error' => self::clean_field($error, 500),
            'updated_at' => current_time('mysql', true),
        ], ['id' => $id], ['%s','%s','%s'], ['%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status='queued'", self::outbox_table_name()));
        if ($pending > 0 && !wp_next_scheduled(self::OUTBOUND_CRON_HOOK)) {
            wp_schedule_single_event(time(), self::OUTBOUND_CRON_HOOK);
        }
    }

    private static function schedule_outbound_queue(): void
    {
        if (!wp_next_scheduled(self::OUTBOUND_CRON_HOOK)) {
            wp_schedule_single_event(time(), self::OUTBOUND_CRON_HOOK);
        }
    }

    private static function set_compose_notice(string $message, string $type): void
    {
        set_transient('cm_fido_compose_notice_' . get_current_user_id(), ['message' => $message, 'type' => $type], MINUTE_IN_SECONDS);
    }

    private static function redirect_to_compose(): void
    {
        wp_safe_redirect(CM_FIDO_BBS_URL::url('netmail/compose/'));
        exit;
    }

    public static function canonical_aka(string $address): ?string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $m)) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $index) {
            if (isset($m[$index]) && $m[$index] !== '' && (int) $m[$index] > 65535) {
                return null;
            }
        }
        return (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3] .
            (isset($m[4]) && $m[4] !== '' ? '.' . (int) $m[4] : '') .
            '@' . strtolower(isset($m[5]) && $m[5] !== '' ? $m[5] : 'fidonet');
    }

    /** Resolve Crash / Direct using only the exact active recipient nodelist entry. */
    public static function resolve_direct_peer(string $recipient_address): ?array
    {
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $recipient = CM_FIDO_FTN_Networks::link_aka($recipient_address, $zones);
        if ($recipient === null) {
            return null;
        }
        if (CM_FIDO_FTN_Networks::scope($recipient, $zones) !== 0) {
            $peer = self::find_enabled_node($recipient);
            if ($peer === null) {
                return null;
            }
            try {
                $endpoint = CM_FIDO_BinkP_Client::resolve_endpoint($peer, $recipient);
            } catch (Throwable $error) {
                return null;
            }
            if ($endpoint['host'] === '') {
                return null;
            }
            return self::direct_route($recipient, $peer);
        }
        if (!class_exists('CM_FIDO_Nodelist')) {
            return null;
        }
        $entry = CM_FIDO_Nodelist::find_by_address($recipient);
        if (!is_array($entry)
            || !in_array((string) ($entry['entry_type'] ?? ''), ['node', 'hub', 'host', 'zone', 'region'], true)
            || strtolower((string) ($entry['status'] ?? '')) !== '') {
            return null;
        }
        $connection = CM_FIDO_Nodelist::connection_details($entry);
        if (empty($connection['binkp']) || trim((string) ($connection['host'] ?? '')) === '') {
            return null;
        }

        // Peer settings can hold secrets for this AKA, but Crash / Direct must
        // always connect to the address and port advertised by this nodelist row.
        $node = [
            'address' => $recipient,
            'enabled' => true,
            'binkp_password' => '',
            'packet_password' => '',
            'endpoint_host' => (string) $connection['host'],
            'endpoint_port' => (int) $connection['port'],
        ];
        $configured_nodes = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
        if (is_array($configured_nodes)) {
            foreach ($configured_nodes as $configured_node) {
                if (!is_array($configured_node)
                    || self::canonical_aka((string) ($configured_node['address'] ?? '')) !== $recipient
                    || empty($configured_node['enabled'])) {
                    continue;
                }
                $node['binkp_password'] = (string) ($configured_node['binkp_password'] ?? '');
                $node += CM_FIDO_BinkP_Client::delivery_options($configured_node);
                $node['packet_password'] = (string) ($configured_node['packet_password'] ?? '');
                break;
            }
        }
        try {
            $endpoint = CM_FIDO_BinkP_Client::resolve_endpoint($node, $recipient);
        } catch (Throwable $error) {
            return null;
        }
        if ($endpoint['host'] === '') {
            return null;
        }
        $node['endpoint_host'] = $endpoint['host'];
        $node['endpoint_port'] = $endpoint['port'];
        return self::direct_route($recipient, $node);
    }

    /** Build the shared route record used for manually configured and nodelist peers. */
    private static function direct_route(string $recipient, array $node): array
    {
        return [
            'node' => $node,
            'next_hop_address' => $recipient,
            'route_id' => 'crash-direct',
            'message_address' => '',
        ];
    }

    /** Resolve a final recipient to an enabled direct peer or explicit route. */
    private static function resolve_outbound_route(string $recipient_address): ?array
    {
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $zones = CM_FIDO_FTN_Networks::configured($settings);
        $recipient = CM_FIDO_FTN_Networks::link_aka($recipient_address, $zones);
        if ($recipient === null) {
            return null;
        }
        $peers = [];
        foreach (self::enabled_nodes($zones) as $node) {
            $peers[(string) $node['address']] = $node;
        }
        $routes = get_option(CM_FIDO_Settings::ROUTES_OPTION_NAME, []);
        $scope = CM_FIDO_FTN_Networks::scope($recipient, $zones);
        $matches = [];
        if (is_array($routes)) {
            [$zone, $net] = self::address_parts((string) preg_replace('/@[^@]+$/', '', $recipient));
            foreach ($routes as $rule) {
                if (!is_array($rule) || empty($rule['enabled'])) {
                    continue;
                }
                $type = (string) ($rule['match_type'] ?? '');
                $value = strtolower((string) ($rule['match_value'] ?? ''));
                $specificity = 0;
                $matches_rule = false;
                if ($type === 'exact' && CM_FIDO_FTN_Networks::link_aka($value, $zones) === $recipient) {
                    $matches_rule = true;
                    $specificity = 4;
                } elseif ($type === 'net' && $value === $zone . ':' . $net) {
                    $matches_rule = true;
                    $specificity = 3;
                } elseif ($type === 'zone' && $value === (string) $zone) {
                    $matches_rule = true;
                    $specificity = 2;
                } elseif ($type === 'default') {
                    $default_peer = CM_FIDO_FTN_Networks::link_aka((string) ($rule['next_hop'] ?? ''), $zones) ?? '';
                    $matches_rule = CM_FIDO_FTN_Networks::scope($default_peer, $zones) === $scope;
                    $specificity = 1;
                }
                if ($matches_rule) {
                    $matches[] = ['specificity' => $specificity, 'rule' => $rule];
                }
            }
        }
        usort($matches, static function (array $left, array $right): int {
            return $right['specificity'] <=> $left['specificity'];
        });

        // Specific administrator rules override implicit direct delivery.
        foreach ($matches as $match) {
            if ($match['specificity'] === 1) {
                continue;
            }
            $rule = $match['rule'];
            $next_hop = CM_FIDO_FTN_Networks::link_aka((string) ($rule['next_hop'] ?? ''), $zones);
            $message_address = CM_FIDO_FTN_Networks::link_aka((string) ($rule['message_address'] ?? ''), $zones) ?? '';
            if ($next_hop === null || !isset($peers[$next_hop]) || !CM_FIDO_FTN_Networks::allows_delivery(
                $recipient, $next_hop, $message_address, $zones[$scope] ?? '', $zones)) {
                return null;
            }
            return [
                'node' => $peers[$next_hop],
                'next_hop_address' => $next_hop,
                'route_id' => (string) ($rule['id'] ?? ''),
                'message_address' => $message_address,
            ];
        }
        if (isset($peers[$recipient])) {
            return [
                'node' => $peers[$recipient],
                'next_hop_address' => $recipient,
                'route_id' => 'direct',
                'message_address' => '',
            ];
        }

        // Use the local-zone Hub segment, then the net Host, only when the
        // nodelist identifies one of those targets and it is a configured peer.
        $local_aka = $zones[$scope] ?? self::canonical_aka((string) ($settings['primary_aka'] ?? ''));
        if ($local_aka !== null && class_exists('CM_FIDO_Nodelist')) {
            [$local_zone] = self::address_parts((string) preg_replace('/@[^@]+$/', '', $local_aka));
            foreach (CM_FIDO_Nodelist::routing_candidates($recipient, $local_zone) as $candidate) {
                $next_hop = self::canonical_aka((string) ($candidate['address'] ?? ''));
                if ($next_hop === null || !isset($peers[$next_hop]) || CM_FIDO_FTN_Networks::scope($next_hop, $zones) !== $scope) {
                    continue;
                }
                return [
                    'node' => $peers[$next_hop],
                    'next_hop_address' => $next_hop,
                    'route_id' => 'nodelist-' . (string) ($candidate['type'] ?? 'host'),
                    'message_address' => '',
                ];
            }
        }

        foreach ($matches as $match) {
            if ($match['specificity'] !== 1) {
                continue;
            }
            $rule = $match['rule'];
            $next_hop = CM_FIDO_FTN_Networks::link_aka((string) ($rule['next_hop'] ?? ''), $zones);
            $message_address = CM_FIDO_FTN_Networks::link_aka((string) ($rule['message_address'] ?? ''), $zones) ?? '';
            if ($next_hop === null || !isset($peers[$next_hop]) || !CM_FIDO_FTN_Networks::allows_delivery(
                $recipient, $next_hop, $message_address, $zones[$scope] ?? '', $zones)) {
                return null;
            }
            return [
                'node' => $peers[$next_hop],
                'next_hop_address' => $next_hop,
                'route_id' => (string) ($rule['id'] ?? ''),
                'message_address' => $message_address,
            ];
        }
        return null;
    }

    /** Return a read-only explanation of the route currently selected for an AKA. */
    public static function preview_outbound_route(string $recipient_address): ?array
    {
        $route = self::resolve_outbound_route($recipient_address);
        if ($route === null) {
            return null;
        }

        $route_id = (string) ($route['route_id'] ?? '');
        $label = __('Configured route', 'anything-goes-bbs');
        if ($route_id === 'direct') {
            $label = __('Direct peer', 'anything-goes-bbs');
        } elseif ($route_id === 'nodelist-hub') {
            $label = __('Nodelist Hub', 'anything-goes-bbs');
        } elseif ($route_id === 'nodelist-host') {
            $label = __('Nodelist net Host', 'anything-goes-bbs');
        } else {
            $routes = get_option(CM_FIDO_Settings::ROUTES_OPTION_NAME, []);
            if (is_array($routes)) {
                foreach ($routes as $rule) {
                    if (!is_array($rule) || (string) ($rule['id'] ?? '') !== $route_id) {
                        continue;
                    }
                    $type = (string) ($rule['match_type'] ?? '');
                    $value = (string) ($rule['match_value'] ?? '');
                    if ($type === 'exact') {
                        /* translators: Exact FTN address. */
                        $label = sprintf(__('Explicit exact-address route (%s)', 'anything-goes-bbs'), $value);
                    } elseif ($type === 'net') {
                        /* translators: FTN net number. */
                        $label = sprintf(__('Explicit net route (%s)', 'anything-goes-bbs'), $value);
                    } elseif ($type === 'zone') {
                        /* translators: FTN zone number. */
                        $label = sprintf(__('Explicit zone route (%s)', 'anything-goes-bbs'), $value);
                    } elseif ($type === 'default') {
                        $label = __('Explicit default route', 'anything-goes-bbs');
                    }
                    break;
                }
            }
        }

        return [
            'label' => $label,
            'next_hop_address' => (string) ($route['next_hop_address'] ?? ''),
            'message_address' => (string) ($route['message_address'] ?? ''),
        ];
    }

    /** Re-resolve messages held for a route and queue those that now have one. */
    public static function routes_updated(?int $directory = null): void
    {
        global $wpdb;
        $table = self::outbox_table_name();
        $queued = 0;
        $last_id = 0;
        $zones = $directory !== null ? CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, [])) : [];
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $waiting = $wpdb->get_results($wpdb->prepare(
                "SELECT id,recipient_address,next_hop_address,remote_address,delivery_mode,route_id,status FROM %i WHERE id>%d AND status IN ('awaiting_route','awaiting_direct','awaiting_zmh','queued') ORDER BY id ASC LIMIT 500",
                $table, $last_id
            ));
            foreach ((array) $waiting as $row) {
                $last_id = (int) $row->id;
                $recipient = self::canonical_aka((string) $row->recipient_address);
                if ($recipient === null) {
                    $recipient = self::canonical_aka((string) ($row->next_hop_address ?: $row->remote_address));
                }
                if ($directory !== null && CM_FIDO_FTN_Networks::scope($recipient ?? '', $zones) !== $directory) {
                    continue;
                }
                $delivery_mode = (string) ($row->delivery_mode ?? 'normal') === 'crash_direct' ? 'crash_direct' : 'normal';
                $is_areafix = in_array((string) ($row->route_id ?? ''), ['areafix-direct', 'filefix-direct'], true);
                if ($recipient === null) {
                    $route = null;
                } elseif ($is_areafix) {
                    $peer = self::find_enabled_node($recipient);
                    $route = $peer === null || ($row->route_id === 'filefix-direct' && empty($peer['binkp_password'])) ? null : [
                        'node' => $peer,
                        'next_hop_address' => $recipient,
                        'route_id' => (string) $row->route_id,
                        'message_address' => '',
                    ];
                } else {
                    $route = $delivery_mode === 'crash_direct'
                        ? self::resolve_direct_peer($recipient)
                        : self::resolve_outbound_route($recipient);
                }
                if ($route === null) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    $wpdb->update($table, [
                        'status' => $delivery_mode === 'crash_direct' ? 'awaiting_direct' : 'awaiting_route',
                        'recipient_address' => $recipient ?? '',
                        'next_hop_address' => '',
                        'remote_address' => '',
                        'route_id' => $is_areafix ? (string) $row->route_id : '',
                        'message_address' => '',
                        'last_error' => $is_areafix
                            ? __('The selected AreaFix peer is missing, disabled, or has no usable BinkP endpoint.', 'anything-goes-bbs')
                            : ($delivery_mode === 'crash_direct'
                                ? __('No active exact nodelist node with a BinkP endpoint (IBN and INA) is available for this recipient.', 'anything-goes-bbs')
                                : __('No outbound route is configured for this destination.', 'anything-goes-bbs')),
                        'updated_at' => current_time('mysql', true),
                    ], ['id' => (int) $row->id, 'status' => (string) $row->status], ['%s','%s','%s','%s','%s','%s','%s','%s'], ['%d','%s']);
                    continue;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $updated = $wpdb->update($table, [
                    'status' => 'queued',
                    'recipient_address' => $recipient,
                    'next_hop_address' => $route['next_hop_address'],
                    'remote_address' => $route['next_hop_address'],
                    'route_id' => $route['route_id'],
                    'message_address' => $route['message_address'],
                    'last_error' => '',
                    'updated_at' => current_time('mysql', true),
                ], ['id' => (int) $row->id, 'status' => (string) $row->status], ['%s','%s','%s','%s','%s','%s','%s','%s'], ['%d','%s']);
                if ($updated !== false) {
                    $queued++;
                }
            }
        } while (count((array) $waiting) === 500);
        if ($queued > 0) {
            self::schedule_outbound_queue();
        }
    }

    private static function find_enabled_node(string $address): ?array
    {
        $zones = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $wanted = CM_FIDO_FTN_Networks::link_aka($address, $zones);
        $nodes = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
        if ($wanted === null || !is_array($nodes)) {
            return null;
        }
        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['enabled'])) {
                continue;
            }
            $candidate = CM_FIDO_FTN_Networks::link_aka((string) ($node['address'] ?? ''), $zones);
            if ($candidate === $wanted) {
                $node['address'] = $candidate;
                return $node;
            }
        }
        return null;
    }

    private static function outbound_field(string $value): string
    {
        $value = wp_strip_all_tags($value, true);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /** Resolve a queued subject for packet generation. Null means it cannot be sent. */
    public static function outgoing_wire_subject(string $subject, string $recipient_address, bool $allow_areafix = true): ?string
    {
        if ($subject === self::FILEFIX_SUBJECT_MARKER) {
            if (!$allow_areafix || !class_exists('CM_FIDO_Files') || self::find_enabled_node($recipient_address) === null) { return null; }
            $password = CM_FIDO_Files::outbound_filefix_password($recipient_address);
            return $password !== '' ? $password : null;
        }
        if ($subject !== self::AREFIX_SUBJECT_MARKER) {
            return $subject;
        }
        if (!$allow_areafix) {
            return null;
        }
        $node = self::find_enabled_node($recipient_address);
        $password = trim((string) ($node['areafix_password'] ?? ''));
        return $password !== '' ? $password : null;
    }

    /** Keep the private AreaFix credential marker readable without exposing the password. */
    private static function display_outgoing_subject(string $subject): string
    {
        return $subject === self::FILEFIX_SUBJECT_MARKER ? __('FileFix request', 'anything-goes-bbs') : ($subject === self::AREFIX_SUBJECT_MARKER ? __('AreaFix request', 'anything-goes-bbs') : $subject);
    }

    private static function truncate_utf8(string $value, int $bytes): string
    {
        if (strlen($value) <= $bytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $bytes, 'UTF-8');
        }
        return substr($value, 0, $bytes);
    }

    private static function u16le(string $bytes, int $offset): int
    {
        $value = unpack('vvalue', substr($bytes, $offset, 2));
        return (int) ($value['value'] ?? 0);
    }

    private static function fixed_string(string $bytes, int $offset, int $length): string
    {
        $value = substr($bytes, $offset, $length);
        $nul = strpos($value, "\0");
        return trim($nul === false ? $value : substr($value, 0, $nul));
    }

    private static function parse_body(string $body): array
    {
        $lines = preg_split('/\r\n?|\n/', $body) ?: [];
        $controls = ['kludges' => [], 'seen_by' => [], 'path' => []];
        $visible = [];
        $meta = ['msgid' => '', 'reply_msgid' => '', 'intl_to' => '', 'intl_from' => '', 'fmpt' => 0, 'topt' => 0, 'charset' => '', 'is_echo' => false];
        foreach ($lines as $line) {
            if (stripos($line, 'AREA:') === 0 || stripos($line, "\x01AREA:") === 0) {
                $meta['is_echo'] = true;
                continue;
            }
            if (isset($line[0]) && $line[0] === "\x01") {
                // Keep the wire line, including SOH, unknown extensions and repeated routing entries.
                $controls['kludges'][] = $line;
                $kludge = trim(substr($line, 1));
                if (preg_match('/^PATH(?:\s*:\s*|\s+|$)(.*)$/i', $kludge, $m)) {
                    $controls['path'][] = trim($m[1]);
                }
                if (preg_match('/^MSGID:\s*(.+)$/i', $kludge, $m)) { $meta['msgid'] = trim($m[1]); }
                elseif (preg_match('/^REPLY:\s*(.+)$/i', $kludge, $m)) { $meta['reply_msgid'] = trim($m[1]); }
                elseif (preg_match('/^INTL\s+(\S+)\s+(\S+)/i', $kludge, $m)) { $meta['intl_to'] = $m[1]; $meta['intl_from'] = $m[2]; }
                elseif (preg_match('/^FMPT\s+(\d+)/i', $kludge, $m)) { $meta['fmpt'] = (int) $m[1]; }
                elseif (preg_match('/^TOPT\s+(\d+)/i', $kludge, $m)) { $meta['topt'] = (int) $m[1]; }
                elseif (preg_match('/^CHRS:\s*([^\s]+)/i', $kludge, $m)) { $meta['charset'] = $m[1]; }
                continue;
            }
            if (preg_match('/^\s*SEEN-BY(?:\s*:\s*|\s+)([0-9].*)$/i', $line, $m)) {
                $controls['seen_by'][] = trim($m[1]);
                $controls['seen_by_lines'][] = $line;
                continue;
            }
            $visible[] = $line;
        }
        $controls['charset'] = $meta['charset'];
        // JSON must be UTF-8. Preserve legacy bytes separately when a line needs substitution.
        foreach (['kludges', 'seen_by_lines'] as $key) {
            foreach ($controls[$key] ?? [] as $index => $line) {
                if (!preg_match('//u', $line)) {
                    $controls['raw_base64'][$key][$index] = base64_encode($line);
                }
            }
        }
        $meta['control_data'] = wp_json_encode($controls, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $meta['body'] = implode("\n", $visible);
        return $meta;
    }

    private static function decode_body(string $body, string $charset, bool $retain_controls = false): string
    {
        $charset = strtoupper($charset);
        $aliases = ['IBMPC' => 'CP437', 'CP437' => 'CP437', 'IBMPC850' => 'CP850', 'CP850' => 'CP850', 'CP866' => 'CP866', 'LATIN-1' => 'ISO-8859-1', 'ISO-8859-1' => 'ISO-8859-1', 'UTF-8' => 'UTF-8', 'UTF8' => 'UTF-8', 'WINDOWS-1252' => 'Windows-1252'];
        $source = $aliases[$charset] ?? ($charset === '' ? 'CP437' : '');
        if ($source !== '' && strtoupper($source) !== 'UTF-8' && function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//TRANSLIT', $body);
            if (is_string($converted)) { $body = $converted; }
        }
        if (function_exists('wp_check_invalid_utf8')) {
            $body = wp_check_invalid_utf8($body, true);
        }
        if ($retain_controls) return $body;
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body) ?? '';
    }

    private static function decode_text(string $text, string $charset): string
    {
        $charset = strtoupper($charset);
        $aliases = ['IBMPC' => 'CP437', 'CP437' => 'CP437', 'IBMPC850' => 'CP850', 'CP850' => 'CP850', 'CP866' => 'CP866', 'LATIN-1' => 'ISO-8859-1', 'ISO-8859-1' => 'ISO-8859-1', 'UTF-8' => 'UTF-8', 'UTF8' => 'UTF-8', 'WINDOWS-1252' => 'Windows-1252'];
        $source = $aliases[$charset] ?? ($charset === '' ? 'CP437' : '');
        if ($source !== '' && strtoupper($source) !== 'UTF-8' && function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//TRANSLIT', $text);
            if (is_string($converted)) { return $converted; }
        }
        return function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8($text, true) : $text;
    }

    private static function clean_field(string $value, int $limit): string
    {
        $value = wp_strip_all_tags($value, true);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if (function_exists('mb_substr')) { return mb_substr($value, 0, $limit, 'UTF-8'); }
        return substr($value, 0, $limit);
    }

    private static function normalize_name(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /** Re-resolve a packet identity so link and approval changes take effect during a session. */
    public static function mailbox_owner(int $user_id, int $packet_id, bool $allowPendingRead = false): ?array
    {
        if ($packet_id > 0) {
            $identity = CM_FIDO_BPQ_Import::identity_by_id($packet_id);
            $pending = $allowPendingRead && ($identity->caller_state ?? '') === 'pending';
            if (!$identity || (empty($identity->approved) && !$pending) || ((int) $identity->source_flags & 1) !== 0) {
                return null;
            }
            $user_id = (int) $identity->wordpress_user_id;
        }
        if ($user_id > 0 && get_userdata($user_id)) {
            return ['user_id' => $user_id, 'packet_id' => 0];
        }
        return $user_id === 0 && $packet_id > 0 ? ['user_id' => 0, 'packet_id' => $packet_id] : null;
    }

    public static function mailbox_predicate(bool $sent, array $owner): string
    {
        return self::owner_where($sent ? 'sender' : 'recipient', $owner['user_id'], $owner['packet_id']);
    }

    private static function owner_where(string $column, int $user_id, int $packet_id = 0): string
    {
        global $wpdb;
        if ($user_id > 0) {
            $identities = CM_FIDO_BPQ_Import::users_table();
            return $wpdb->prepare('(%i=%d OR %i IN (SELECT id FROM %i WHERE wordpress_user_id=%d AND approved=1 AND (COALESCE(source_flags,0) & 1)=0))', $column . '_user_id', $user_id, $column . '_packet_id', $identities, $user_id);
        }
        return $packet_id > 0 ? $wpdb->prepare('%i=%d', $column . '_packet_id', $packet_id) : '1=0';
    }

    /** List terminal sysop delivery metadata. */
    public static function terminal_queue(int $user_id, int $after): ?array
    {
        if ($user_id < 1 || !user_can($user_id, 'manage_options')) {
            return null;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            'SELECT id,recipient_address,status,created_at,last_error FROM %i'
            . " WHERE id>%d AND status IN ('queued','sending','failed','awaiting_route','awaiting_direct','awaiting_zmh') ORDER BY id LIMIT 20",
            self::outbox_table_name(), $after
        )) ?: [];
    }

    public static function terminal_inbox(array $owner, int $before): array
    {
        global $wpdb;
        $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare("SELECT id,from_name,subject,ftn_date FROM %i WHERE {$where} AND id<%d ORDER BY id DESC LIMIT 20", self::table_name(), $before)) ?: [];
    }

    public static function terminal_reader_rows(array $owner, int $before, bool $unread): ?array
    {
        global $wpdb;
        $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
        $filter = $unread ? ' AND terminal_read=0' : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL.
            "SELECT id,from_name AS from_field,subject,ftn_date,terminal_read=0 AS unread FROM %i WHERE {$where} AND id<%d{$filter} ORDER BY id DESC LIMIT 51", self::table_name(), $before
        ));
        return $wpdb->last_error === '' ? (array) $rows : null;
    }

    public static function terminal_reader_message(array $owner, int $id): ?object
    {
        $row = self::terminal_message($owner, $id);
        if ($row && empty($row->terminal_read)) {
            global $wpdb;
            $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL.
                "UPDATE %i SET terminal_read=1 WHERE {$where} AND id=%d AND terminal_read=0", self::table_name(), $id
            ));
        }
        return $row;
    }

    public static function terminal_message(array $owner, int $id): ?object
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('receive',(int)$owner['user_id'],'FTN',0,null,(int)($owner['packet_id']??0))) return null;
        global $wpdb;
        $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE {$where} AND id=%d", self::table_name(), $id));
    }

    /** Offline FTN inbox: use the ordinary owner predicate, never the administrator audit view. */
    public static function offline_netmail_batch(array $owner, int $after, int $limit = 32): ?array
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('receive',(int)$owner['user_id'],'FTN',0,null,(int)($owner['packet_id']??0))) return [];
        global $wpdb;
        $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- owner_where prepares mailbox identifiers and IDs or returns a fixed deny predicate. Always use current read state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- owner_where prepares mailbox identifiers and IDs or returns a fixed deny predicate. Always use current read state.
            "SELECT id,from_name AS sender,to_name AS recipient,subject,ansi_source,LEFT(body,65537) AS body, received_at AS posted_at,origin_address,0 AS reply_number FROM %i WHERE {$where} AND terminal_read=0 AND id>%d ORDER BY id LIMIT %d",
            self::table_name(), $after, $limit));
        return $wpdb->last_error === '' ? (array) $rows : null;
    }

    public static function offline_netmail_mark(array $owner, int $id): bool
    {
        global $wpdb;
        if (!self::terminal_message($owner, $id)) { return false; }
        $where = self::owner_where('recipient', $owner['user_id'], $owner['packet_id']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- owner_where prepares mailbox identifiers and IDs or returns a fixed deny predicate. Always use current read state.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET terminal_read=1 WHERE {$where} AND id=%d",
            self::table_name(), $id)) !== false;
    }

    private static function terminal_audit_where(int $actor, array $mailbox): ?string
    {
        if ($actor < 1 || !user_can($actor, 'manage_options')) {
            return null;
        }
        if ($mailbox === []) {
            return '1=1';
        }
        $owner = self::mailbox_owner($mailbox['user_id'], $mailbox['packet_id']);
        return $owner === $mailbox ? self::owner_where('recipient', $owner['user_id'], $owner['packet_id']) : null;
    }

    /** Read-only terminal view of locally stored netmail. An empty selector includes all recipients. */
    public static function terminal_audit_inbox(int $actor, array $mailbox, int $before): ?array
    {
        global $wpdb;
        $where = self::terminal_audit_where($actor, $mailbox);
        if ($where === null) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL.
            "SELECT id,from_name,to_name,subject,ftn_date FROM %i WHERE {$where} AND id<%d ORDER BY id DESC LIMIT 20",
            self::table_name(), $before
        )) ?: [];
    }

    public static function terminal_audit_message(int $actor, array $mailbox, int $id): ?object
    {
        global $wpdb;
        $where = self::terminal_audit_where($actor, $mailbox);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $where === null ? null : $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL.
            "SELECT * FROM %i WHERE {$where} AND id=%d",
            self::table_name(), $id
        ));
    }

    public static function terminal_sender_name(array $owner): string
    {
        if ($owner['user_id'] > 0) {
            $user = get_userdata($owner['user_id']);
            return $user ? self::sender_name($user) : '';
        }
        $identity = CM_FIDO_BPQ_Import::identity_by_id($owner['packet_id']);
        return $identity ? self::wire_name((string) $identity->full_name) : '';
    }

    public static function save_terminal_sender_name(int $packet_id, string $name): bool
    {
        global $wpdb;
        $name = self::truncate_utf8(self::outbound_field($name), 128);
        if ($name === '' || in_array(self::normalize_name($name), ['sysop', 'areafix'], true)) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET full_name=%s,updated_at=%s WHERE id=%d AND wordpress_user_id IS NULL AND full_name='' AND approved=1 AND (COALESCE(source_flags,0) & 1)=0",
            CM_FIDO_BPQ_Import::users_table(), $name, current_time('mysql', true), $packet_id
        ));
        return $updated === 1;
    }

    public static function sender_name(WP_User $user): string
    {
        $full_name = trim((string) $user->first_name . ' ' . (string) $user->last_name);
        return self::wire_name($full_name ?: ($user->display_name ?: $user->user_login));
    }

    private static function wire_name(string $name): string
    {
        return self::truncate_utf8(self::outbound_field($name), 36);
    }

    /** Resolve explicit mappings and logins first, then match names to distinct mailboxes. */
    private static function resolve_recipient(string $name, string $reply = '', string $origin = '', string $destination = '', bool $include_packet = false): array
    {
        $needle = self::normalize_name($name);
        if ($needle === '') { return ['status' => 'unmatched', 'user_id' => null]; }
        $mappings = get_option(CM_FIDO_Settings::MAPPINGS_OPTION_NAME, []);
        if (is_array($mappings)) {
            foreach ($mappings as $mapping) {
                if (!is_array($mapping) || self::normalize_name((string) ($mapping['ftn_name'] ?? '')) !== $needle) {
                    continue;
                }
                $mapped_user = get_userdata((int) ($mapping['user_id'] ?? 0));
                if ($mapped_user && $needle === self::normalize_name('Sysop') && !user_can($mapped_user, 'manage_options')) {
                    return ['status' => 'sysop', 'user_id' => null];
                }
                return $mapped_user
                    ? ['status' => 'user', 'user_id' => (int) $mapped_user->ID]
                    : ['status' => 'unmatched', 'user_id' => null];
            }
        }
        if (strcasecmp(trim($name), 'Sysop') === 0) { return ['status' => 'sysop', 'user_id' => null]; }
        $users = get_users();
        $matches = [];
        foreach ($users as $user) {
            $id = (int) $user->ID;
            if (self::normalize_name((string) $user->user_login) === $needle) {
                return ['status' => 'user', 'user_id' => $id];
            }
            if (in_array($needle, [self::normalize_name(self::sender_name($user)), self::normalize_name((string) $user->display_name)], true)) {
                $matches['user:' . $id] = ['status' => 'user', 'user_id' => $id];
            }
        }
        global $wpdb;
        if ($include_packet && class_exists('CM_FIDO_BPQ_Import')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $identities = $wpdb->get_results($wpdb->prepare('SELECT id, full_name, wordpress_user_id FROM %i WHERE approved=1 AND (COALESCE(source_flags,0) & 1)=0', CM_FIDO_BPQ_Import::users_table()));
            foreach ($identities as $identity) {
                if (self::normalize_name(self::wire_name((string) $identity->full_name)) !== $needle) {
                    continue;
                }
                $user_id = (int) $identity->wordpress_user_id;
                if ($user_id > 0) {
                    if (get_userdata($user_id)) {
                        $matches['user:' . $user_id] = ['status' => 'user', 'user_id' => $user_id];
                    }
                } else {
                    $matches['packet:' . $identity->id] = ['status' => 'packet', 'user_id' => null, 'packet_id' => (int) $identity->id];
                }
            }
        }
        if (count($matches) === 1) {
            return reset($matches);
        }
        if (count($matches) > 1 && $reply !== '' && strlen($reply) <= 255 && $origin !== '' && $destination !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT sender_user_id,sender_packet_id,recipient_address,from_name,msgid FROM %i WHERE msgid=%s AND status='sent' LIMIT 2",
                self::outbox_table_name(), $reply
            ));
            if (count($rows) === 1) {
                $row = $rows[0];
                $target = self::canonical_aka((string) $row->recipient_address);
                $aka = explode(' ', (string) $row->msgid, 2)[0];
                $owner = self::mailbox_owner((int) $row->sender_user_id, (int) $row->sender_packet_id);
                if ($owner && hash_equals((string) $row->msgid, $reply)
                    && explode('@', (string) $target, 2)[0] === $origin && $aka === $destination
                    && self::normalize_name((string) $row->from_name) === $needle) {
                    $key = $owner['user_id'] ? 'user:' . $owner['user_id'] : 'packet:' . $owner['packet_id'];
                    if (isset($matches[$key])) {
                        return $matches[$key];
                    }
                }
            }
        }
        return ['status' => count($matches) > 1 ? 'ambiguous' : 'unmatched', 'user_id' => null];
    }

    private static function address_parts(string $address): array
    {
        if (preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?$/', trim($address), $m)) {
            return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) ? (int) $m[4] : 0];
        }
        return [0, 0, 0, 0];
    }

    private static function message_address(string $intl, int $zone, int $net, int $node, int $point): string
    {
        if (preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?$/', trim($intl), $m)) {
            $intl_point = isset($m[4]) ? (int) $m[4] : $point;
            return $m[1] . ':' . $m[2] . '/' . $m[3] . ($intl_point > 0 ? '.' . $intl_point : '');
        }
        if ($zone < 1 || $net < 0 || $node < 0) { return ''; }
        return $zone . ':' . $net . '/' . $node . ($point > 0 ? '.' . $point : '');
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a page. The page verifies all form submissions.
        if ($route === 'bbs-home' && isset($_GET['mailbox'])) {
            CM_FIDO_Mailbox_UI::web();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
        if ($route==='bbs-home' && isset($_GET['caller_tour'])) {
            CM_FIDO_First_Login::web();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
        if ($route === 'bbs-home' && isset($_GET['caller_settings'])) {
            CM_FIDO_Caller_Settings::web();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a page. The page verifies all form submissions.
        if ($route === 'bbs-home' && isset($_GET['new_mail'])) {
            CM_FIDO_New_Mail::web();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a page. The page verifies all form submissions.
        if ($route === 'bbs-home' && isset($_GET['offline_mail'])) {
            CM_FIDO_QWK_Web::dispatch();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects the file catalog. Uploads verify their own nonce.
        if ($route === 'bbs-home' && isset($_GET['caller_files'])) {
            CM_FIDO_Files::dispatch();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalog. Launching a door requires a separate POST.
        if ($route === 'bbs-home' && isset($_GET['games'])) {
            CM_FIDO_Web_Games::dispatch();
        }
        if ($route === 'web-terminal') {
            if (!is_ssl()) {
                wp_safe_redirect(CM_FIDO_Web_Terminal::url());
                exit;
            }
            if (!is_user_logged_in()) {
                auth_redirect();
            }
            $available = CM_FIDO_Web_Terminal::enabled() && CM_FIDO_Web_Terminal::callerCanConnect(get_current_user_id());
            $door = CM_FIDO_Web_Terminal::requestedDoor($available);
            status_header($available ? 200 : 403);
            nocache_headers();
            if ($available) {
                CM_FIDO_Web_Terminal::enqueue();
            }
            CM_FIDO_Page_Layout::header();
            CM_FIDO_Web_Terminal::render($available, $door);
            CM_FIDO_Page_Layout::footer();
            exit;
        }
        if (!in_array($route, ['bbs-home', 'packet-home', 'packet-js8-received', 'packet-routes', 'packet-nodes', 'packet-node', 'packet-mheard', 'packet-kiss', 'packet-white-pages', 'packet-bbs-directory', 'netmail', 'netmail-message', 'netmail-outgoing-message', 'netmail-compose'], true)) { return; }
        if (in_array($route, ['packet-js8-received', 'packet-routes', 'packet-nodes', 'packet-node', 'packet-mheard', 'packet-kiss', 'packet-white-pages', 'packet-bbs-directory', 'netmail', 'netmail-message', 'netmail-outgoing-message', 'netmail-compose'], true) && !is_user_logged_in()) {
            auth_redirect();
        }
        if (in_array($route, ['packet-home', 'packet-js8-received', 'packet-routes', 'packet-nodes', 'packet-node', 'packet-mheard', 'packet-kiss', 'packet-white-pages', 'packet-bbs-directory'], true) && empty(get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults())['enable_packet_mail'])) {
            status_header(404);
            nocache_headers();
            CM_FIDO_Page_Layout::header();
            echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content"><section class="cm-fido-packet-pages"><h1>' . esc_html__('Packet station unavailable', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Amateur Radio Packet Mail is currently disabled.', 'anything-goes-bbs') . '</p></section></div></main>';
            CM_FIDO_Page_Layout::footer();
            exit;
        }
        $message = null;
        $outgoing_message = null;
        if ($route === 'netmail-message') {
            $message = self::find_message((int) get_query_var('cm_fido_message_id'));
            if ($message && empty($message->terminal_read) && isset($_GET['view_token'])
                && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['view_token'])), 'cm-netmail-view-' . $message->id)) {
                // The reader checks ownership again, including for administrators.
                self::terminal_reader_message(['user_id'=>get_current_user_id(), 'packet_id'=>0], (int)$message->id);
            }
            status_header($message ? 200 : 404);
        } elseif ($route === 'netmail-outgoing-message') {
            $outgoing_message = self::find_outgoing_message((int) get_query_var('cm_fido_outgoing_id'));
            status_header($outgoing_message ? 200 : 404);
        } else {
            status_header(200);
        }
        if ($route === 'packet-node') {
            $node_call = strtoupper(trim((string) get_query_var('cm_fido_node_call')));
            if (!preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $node_call)) {
                status_header(404);
            } else {
                $node_status_path = '/var/lib/cm-fido-packet/ax25-link-status.json';
                $node_status_contents = is_readable($node_status_path) ? @file_get_contents($node_status_path) : false;
                $node_snapshot = is_string($node_status_contents) ? json_decode($node_status_contents, true) : null;
                $node_updated = is_array($node_snapshot) ? strtotime((string) ($node_snapshot['updated_at'] ?? '')) : false;
                $node_snapshot_fresh = is_array($node_snapshot) && (int) ($node_snapshot['schema_version'] ?? 0) >= 7
                    && $node_updated !== false && (time() - $node_updated) <= 45;
                if ($node_snapshot_fresh && is_array($node_snapshot['nodes'] ?? null)) {
                    $found_node = false;
                    foreach ($node_snapshot['nodes'] as $node_entry) {
                        if (is_array($node_entry) && strtoupper((string) ($node_entry['callsign'] ?? '')) === $node_call) {
                            $found_node = true;
                            break;
                        }
                    }
                    if (!$found_node) {
                        status_header(404);
                    }
                }
            }
        }
        nocache_headers();
        if ($route === 'packet-js8-received') {
            // Same login and Packet Mail gates as the map. Read-only POST keeps
            // the potentially large station version list out of URLs and logs.
            if (sanitize_text_field(wp_unslash($_SERVER['HTTP_X_JS8_REFRESH'] ?? '')) === '1' && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST') {
                $raw = file_get_contents('php://input', false, null, 0, 524289);
                $versions = is_string($raw) && strlen($raw) <= 524288 ? json_decode($raw, true, 3) : [];
                header('Content-Type: text/html; charset=UTF-8');
                CM_FIDO_JS8_Received::render(is_array($versions) ? $versions : []);
                exit;
            }
            CM_FIDO_JS8_Received::enqueue();
        }
        CM_FIDO_Page_Layout::header();
        if ($route === 'packet-js8-received') {
            CM_FIDO_JS8_Received::render();
        } elseif ($route === 'packet-home') {
            self::render_packet_home();
        } elseif ($route === 'packet-routes') {
            self::render_packet_routes();
        } elseif ($route === 'packet-nodes') {
            self::render_packet_nodes();
        } elseif ($route === 'packet-mheard') {
            CM_FIDO_Packet_Heard::render();
        } elseif ($route === 'packet-kiss') {
            self::render_kiss_ports();
        } elseif ($route === 'packet-white-pages') {
            CM_FIDO_Packet_White_Pages::render_directory();
        } elseif ($route === 'packet-bbs-directory') {
            CM_FIDO_BBS_Directory_Web::directory();
        } elseif ($route === 'packet-node') {
            self::render_packet_node_detail((string) get_query_var('cm_fido_node_call'));
        } elseif ($route === 'bbs-home') {
            self::render_bbs_home();
        } else {
            echo $route === 'netmail' ? '<div class="cm-fido-netmail cm-fido-mailbox">' : '<div class="cm-fido-netmail">';
            if ($route === 'netmail-compose') {
                self::render_compose();
            } elseif ($route === 'netmail') {
                self::render_inbox();
            } elseif ($route === 'netmail-outgoing-message') {
                self::render_outgoing_message($outgoing_message);
            } else {
                self::render_message($message);
            }
            echo '</div>';
        }
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    /** Render the public BBS home page or the administrator-selected page content. */
    private static function render_bbs_home(): void
    {
        $settings = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        if (!is_user_logged_in()) {
            $bbs_name = trim((string) ($settings['bbs_name'] ?? ''));
            if ($bbs_name === '') {
                $bbs_name = __('Anything Goes BBS', 'anything-goes-bbs');
            }
            $return_url = CM_FIDO_BBS_URL::url();
            echo '<main class="cm-fido-bbs-home cm-fido-bbs-auth-required">';
            echo '<div class="cm-fido-bbs-home-inner">';
            echo '<p class="cm-fido-bbs-eyebrow">' . esc_html__('FidoNet community BBS', 'anything-goes-bbs') . '</p>';
            echo '<h1 class="cm-fido-bbs-name">' . esc_html($bbs_name) . '</h1>';
            echo '<p class="cm-fido-bbs-welcome">' . esc_html__('Login is required to enter this BBS.', 'anything-goes-bbs') . '</p>';
            echo '<div class="cm-fido-bbs-auth-actions">';
            echo '<a class="cm-fido-bbs-auth-button" href="' . esc_url(CM_FIDO_BBS_URL::url('help/')) . '">' . esc_html__('Help', 'anything-goes-bbs') . '</a>';
            echo '<a class="cm-fido-bbs-auth-button" href="' . esc_url(wp_login_url($return_url)) . '">' . esc_html__('Log in', 'anything-goes-bbs') . '</a>';
            if (get_option('users_can_register')) {
                $register_url = add_query_arg('redirect_to', $return_url, wp_registration_url());
                echo '<a class="cm-fido-bbs-auth-button cm-fido-bbs-auth-register" href="' . esc_url($register_url) . '">' . esc_html__('Create an account', 'anything-goes-bbs') . '</a>';
            } else {
                echo '<p class="cm-fido-bbs-registration-note">' . esc_html__('Account registration is currently disabled. Contact the site administrator if you need an account.', 'anything-goes-bbs') . '</p>';
            }
            echo '</div>';
            $return_note = get_option('users_can_register')
                ? __('After you log in or register, you will return to this BBS page.', 'anything-goes-bbs')
                : __('After you log in, you will return to this BBS page.', 'anything-goes-bbs');
            echo '<p class="cm-fido-bbs-return-note">' . esc_html($return_note) . '</p>';
            echo '</div>';
            echo '</main>';
            return;
        }

        $contactUrl = add_query_arg('contact_sysop', '1', CM_FIDO_BBS_URL::url());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This query parameter selects a view. Sending requires a separate authenticated POST.
        if (isset($_GET['contact_sysop'])) {
            CM_FIDO_Terminal_Callers::renderWebContact();
            return;
        }
        $caller = CM_FIDO_Terminal_Callers::forWordPress(get_current_user_id());
        if ((!$caller && !CM_FIDO_Terminal_Callers::verified(get_current_user_id()))
            || CM_FIDO_Terminal_Callers::active($caller)) {
            echo '<p><a href="' . esc_url($contactUrl) . '">' . esc_html__('Contact Sysop', 'anything-goes-bbs') . '</a></p>';
        }

        CM_FIDO_First_Login::renderInvitation(get_current_user_id());

        $home_page_id = absint($settings['bbs_home_page'] ?? 0);
        $page = $home_page_id > 0 ? get_post($home_page_id) : null;
        if ($page instanceof WP_Post && $page->post_type === 'page' && $page->post_status === 'publish') {
            global $post;
            $previous_post = $post ?? null;
            $post = $page;
            setup_postdata($post);
            echo '<main class="cm-fido-bbs-home cm-fido-bbs-home-custom">';
            echo '<h1 class="cm-fido-custom-home-title">' . esc_html(get_the_title($page)) . '</h1>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Render the saved WordPress page through the standard content pipeline. Use the WordPress core content filter for the configured BBS page.
            echo apply_filters('the_content', $page->post_content);
            echo '<nav class="cm-fido-bbs-links" aria-label="' . esc_attr__('BBS areas', 'anything-goes-bbs') . '">';
            self::render_mail_scan_tiles();
            self::render_caller_settings_tile();
            CM_FIDO_Web_Games::tile();
            self::render_help_tile();
            echo '</nav></main>';
            wp_reset_postdata();
            if ($previous_post instanceof WP_Post) {
                $post = $previous_post;
                setup_postdata($post);
            }
            return;
        }

        $bbs_name = trim((string) ($settings['bbs_name'] ?? ''));
        if ($bbs_name === '') {
            $bbs_name = __('Anything Goes BBS', 'anything-goes-bbs');
        }
        echo '<main class="cm-fido-bbs-home">';
        echo '<div class="cm-fido-bbs-home-inner">';
        echo '<p class="cm-fido-bbs-eyebrow">' . esc_html__('FidoNet community BBS', 'anything-goes-bbs') . '</p>';
        echo '<h1 class="cm-fido-bbs-name">' . esc_html($bbs_name) . '</h1>';
        echo '<p class="cm-fido-bbs-welcome">' . esc_html__('Welcome. Choose a message area to get started.', 'anything-goes-bbs') . '</p>';
        echo '<nav class="cm-fido-bbs-links" aria-label="' . esc_attr__('BBS areas', 'anything-goes-bbs') . '">';
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/')) . '"><span class="cm-fido-bbs-card-icon" aria-hidden="true">✉</span><span class="cm-fido-bbs-card-title">' . esc_html__('Netmail inbox', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">' . esc_html__('Private messages addressed to you.', 'anything-goes-bbs') . '</span></a>';
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_BBS_URL::url('echomail/')) . '"><span class="cm-fido-bbs-card-icon" aria-hidden="true">⌘</span><span class="cm-fido-bbs-card-title">' . esc_html__('Echomail groups', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">' . esc_html__('Read and join public discussion areas.', 'anything-goes-bbs') . '</span></a>';
        if (!empty($settings['enable_packet_mail'])) {
            echo '<a class="cm-fido-bbs-card cm-fido-packet-link-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/')) . '"><span class="cm-fido-bbs-card-icon" aria-hidden="true">⌁</span><span class="cm-fido-bbs-card-title">' . esc_html__('Packet Station', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">' . esc_html__('Amateur radio packet mail station.', 'anything-goes-bbs') . '</span></a>';
        }
        self::render_mail_scan_tiles();
        if (CM_FIDO_APRS::enabled()) {
            echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_APRS::url()) . '"><span class="cm-fido-bbs-card-icon" aria-hidden="true">⌖</span><span class="cm-fido-bbs-card-title">' . esc_html__('APRS', 'anything-goes-bbs') . '</span></a>';
        }
        if (CM_FIDO_Web_Terminal::enabled() && CM_FIDO_Packet_Users::terminal_profile(get_current_user_id()) !== null) {
            echo '<a class="cm-fido-bbs-card" target="_blank" rel="noopener" href="' . esc_url(CM_FIDO_Web_Terminal::url()) . '"><span class="cm-fido-bbs-card-title">' . esc_html__('Terminal', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">' . esc_html__('Open a local packet session in a new tab.', 'anything-goes-bbs') . '</span></a>';
        }
        self::render_caller_settings_tile();
        CM_FIDO_Web_Games::tile();
        self::render_help_tile();
        echo '</nav>';
        echo '</div>';
        echo '</main>';
    }

    private static function render_help_tile(): void
    {
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_BBS_URL::url('help/')) . '"><span class="cm-fido-bbs-card-title">'
            . esc_html__('Help', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">'
            . esc_html__('Browser and terminal user manual.', 'anything-goes-bbs') . '</span></a>';
    }

    private static function render_caller_settings_tile(): void
    {
        echo '<a class="cm-fido-bbs-card cm-fido-bbs-caller-settings" href="' . esc_url(CM_FIDO_Caller_Settings::url()) . '">'
            . '<span class="cm-fido-bbs-card-title">' . esc_html__('Caller Settings', 'anything-goes-bbs') . '</span>'
            . '<span class="cm-fido-bbs-card-description">' . esc_html__('Manage your preferences and see your account access.', 'anything-goes-bbs') . '</span></a>';
    }

    private static function render_mail_scan_tiles(): void
    {
        $summary = 'Inbox and Sent Mail across all modes';
        if (is_user_logged_in()) {
            $notice=CM_FIDO_Caller_Notices::line(get_current_user_id(),0,'web',true);
            if ($notice!=='') $summary=$notice;
        }
        echo '<a class="cm-fido-bbs-card" href="'.esc_url(CM_FIDO_Mailbox_UI::url())
            .'"><span class="cm-fido-bbs-card-title">Personal Mail</span><span class="cm-fido-bbs-card-description">'
            .esc_html($summary).'</span></a>';
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_New_Mail::url()) . '">'
            . '<span class="cm-fido-bbs-card-icon" aria-hidden="true">✉</span><span class="cm-fido-bbs-card-title">'
            . esc_html__('New Mail', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">'
            . esc_html__('Read new messages across your bulletin and echomail areas.', 'anything-goes-bbs') . '</span></a>';
        if (CM_FIDO_Files::enabled()) {
            echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_Files::url()) . '"><span class="cm-fido-bbs-card-title">'
                . esc_html__('Files', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">'
                . esc_html__('Browse and download files from the BBS.', 'anything-goes-bbs') . '</span></a>';
        }
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(CM_FIDO_QWK_Web::url()) . '"><span class="cm-fido-bbs-card-icon" aria-hidden="true">↓</span><span class="cm-fido-bbs-card-title">' . esc_html__('Offline mail (QWK/REP)', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">' . esc_html__('Download a QWK packet or upload REP replies.', 'anything-goes-bbs') . '</span></a>';
    }

    /** Render the read-only AX.25 / NET/ROM route table. */
    private static function render_packet_routes(): void
    {
        $status_path = '/var/lib/cm-fido-packet/ax25-link-status.json';
        $status_contents = is_readable($status_path) ? @file_get_contents($status_path) : false;
        $snapshot = is_string($status_contents) ? json_decode($status_contents, true) : null;
        self::render_packet_routes_snapshot(is_array($snapshot) ? $snapshot : null, time());
    }

    /** Local NET/ROM sends are independent of connected-mode acknowledgments. */
    private static function nodes_tx_details($row, int $now): string
    {
        $states = [
            'waiting' => __('Waiting', 'anything-goes-bbs'),
            'sending' => __('Sending', 'anything-goes-bbs'),
            'retry' => __('Retry pending', 'anything-goes-bbs'),
            'complete' => __('Complete', 'anything-goes-bbs'),
            'interrupted' => __('Interrupted', 'anything-goes-bbs'),
            'disabled' => __('Disabled', 'anything-goes-bbs'),
            'stopped' => __('Stopped', 'anything-goes-bbs'),
        ];
        $state = $row['state'] ?? null;
        if (!is_string($state) || !isset($states[$state])) {
            return esc_html__('Unavailable', 'anything-goes-bbs');
        }
        $utc = static fn($time): string => is_int($time) && $time > 0 ? gmdate('Y-m-d H:i:s', $time) : '—';
        $count = static fn(string $key): int => max(0, (int) ($row[$key] ?? 0));
        $progress = $count('total') ? $count('sent') . '/' . $count('total') : '—';
        $next = $row['next'] ?? null;
        $nextLabel = in_array($state, ['sending', 'retry'], true)
            ? __('Next fragment (UTC)', 'anything-goes-bbs') : __('Next broadcast (UTC)', 'anything-goes-bbs');
        $fields = [
            __('Last NODES sent (UTC)', 'anything-goes-bbs') => $utc($row['last_sent'] ?? null),
            __('Last complete broadcast (UTC)', 'anything-goes-bbs') => $utc($row['last_complete'] ?? null),
            __('Broadcast progress', 'anything-goes-bbs') => $progress,
            __('Remaining fragments', 'anything-goes-bbs') => $count('total') ? max(0, $count('total') - $count('sent')) : '—',
            __('Estimated completion (UTC)', 'anything-goes-bbs') => $utc($row['eta'] ?? null),
            __('Destinations advertised', 'anything-goes-bbs') => $count('destinations'),
            __('Completed broadcasts', 'anything-goes-bbs') => $count('completed'),
            __('Interrupted broadcasts', 'anything-goes-bbs') => $count('interrupted'),
            __('Failed transmissions', 'anything-goes-bbs') => $count('failed'),
            $nextLabel => is_int($next) && $next <= $now ? __('Due', 'anything-goes-bbs') : $utc($next),
        ];
        $summary = $states[$state] . ($count('total') ? ' · ' . $progress : '');
        if (!empty($row['expiry_warning'])) {
            $summary .= ' · ' . __('Route expiry risk', 'anything-goes-bbs');
        }
        $html = '<details class="cm-fido-nodes-tx"><summary>' . esc_html($summary) . '</summary><dl>';
        foreach ($fields as $label => $value) {
            $html .= '<dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
        }
        return $html . '</dl></details>';
    }

    /** Render a single captured worker snapshot; no connection or routing state is changed. */
    private static function render_packet_routes_snapshot(?array $snapshot, int $now): void
    {
        $packet = array_replace_recursive(
            CM_FIDO_Packet_Mail_Settings::defaults(),
            (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, [])
        );
        $port = is_array($packet['port1'] ?? null) ? $packet['port1'] : [];
        $maps = [];
        foreach (($port['maps'] ?? []) as $row) {
            if (!is_array($row) || empty($row['enabled'])) {
                continue;
            }
            $protocol = strtoupper(trim((string) ($row['protocol'] ?? '')));
            if (!in_array($protocol, ['', 'UDP'], true)) {
                continue;
            }
            $callsign = strtoupper(trim((string) ($row['callsign'] ?? '')));
            if ($callsign !== '' && preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign)) {
                $maps[$callsign] = $protocol === 'UDP' ? 'UDP' : __('Raw IP', 'anything-goes-bbs');
            }
        }

        $updated = is_array($snapshot) ? strtotime((string) ($snapshot['updated_at'] ?? '')) : false;
        $fresh = is_array($snapshot) && (int) ($snapshot['schema_version'] ?? 0) >= 6 && $updated !== false && ($now - $updated) <= 45 && $updated <= $now + 45;
        $runtime_peers = $fresh && is_array($snapshot['peers'] ?? null) ? $snapshot['peers'] : [];
        // Rank on accepted inbound activity. Repeated outbound attempts do not establish contact.
        $rank = [];
        $heard_at = [];
        foreach ($maps as $call => $_transport) {
            $live = $runtime_peers[$call] ?? [];
            $stamp = strtotime((string) ($live['last_heard'] ?? ''));
            $heard_at[$call] = $stamp;
            $valid = $stamp !== false && $stamp <= $now;
            $group = match (true) {
                ($live['state'] ?? '') === 'connected' => 0,
                $valid && $now - $stamp <= 1800 => 1,
                $valid => 2,
                default => 3,
            };
            $rank[$call] = [$group, $valid ? -$stamp : 0];
        }
        uksort($maps, static fn($a, $b) => $rank[$a] <=> $rank[$b]);
        $runtime_port = $fresh ? (string) max(1, (int) ($snapshot['port'] ?? 1)) : 'N/A';
        $format_metric = static fn($value): string => $value === null || $value === '' ? 'N/A' : (string) $value;
        $format_rtt = static fn($value): string => $value === null || $value === ''
            ? 'N/A'
            : (string) max(0, (int) $value * 10) . ' ms';

        echo '<main class="cm-fido-packet-home cm-fido-packet-routes">';
        echo '<header class="cm-fido-packet-route-heading"><a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/')) . '">← ' . esc_html__('Packet station', 'anything-goes-bbs') . '</a><p class="cm-fido-packet-section-label">' . esc_html__('Amateur radio · AX.25 / NET/ROM', 'anything-goes-bbs') . '</p><h1>' . esc_html__('Packet routes', 'anything-goes-bbs') . '</h1><p>' . esc_html__('Connected-mode session state and recent activity for enabled UDP and Raw IP MAP peers. Connected peers appear first, then other peers by most recent accepted inbound frame. Recent activity does not guarantee a successful connection.', 'anything-goes-bbs') . '</p></header>';

        if (!$fresh) {
            echo '<p class="cm-fido-packet-route-notice" role="status">' . esc_html__('The AX/IP worker status is unavailable or stale. Confirm that cm-fido-axip is running and the system clocks are correct.', 'anything-goes-bbs') . '</p>';
        } else {
            /* translators: Last status update time in UTC. */
            echo '<p class="cm-fido-packet-route-updated">' . esc_html(sprintf(__('Status updated %s UTC.', 'anything-goes-bbs'), gmdate('Y-m-d H:i:s', $updated))) . '</p>';
        }

        $tx = $fresh && is_array($snapshot['nodes_tx'] ?? null) ? $snapshot['nodes_tx'] : [];
        $pacing = match ($tx['independent'] ?? null) {
            true => __('Enabled', 'anything-goes-bbs'),
            false => __('Disabled', 'anything-goes-bbs'),
            default => __('Unavailable', 'anything-goes-bbs'),
        };
        echo '<p><strong>' . esc_html__('Independent NODES pacing', 'anything-goes-bbs') . '</strong> · ' . esc_html($pacing) . '</p>';
        echo '<p>' . esc_html__('Expand Outbound NODES for local sends since worker startup. Progress and destinations cover the current or most recent broadcast. Completion means all fragments were sent locally. Remote reception is unconfirmed. Next times are the earliest opportunities. Estimated completion assumes no further retries or delays. Route expiry risk appears at 60 minutes of a 75-minute local route lifetime. A dash means no time is available.', 'anything-goes-bbs') . '</p>';

        echo '<div class="cm-fido-packet-route-table-wrap"><table class="cm-fido-packet-route-table"><thead><tr><th>' . esc_html__('Port', 'anything-goes-bbs') . '</th><th>' . esc_html__('Callsign', 'anything-goes-bbs') . '</th><th>' . esc_html__('Transport', 'anything-goes-bbs') . '</th><th>' . esc_html__('Outbound NODES', 'anything-goes-bbs') . '</th><th>' . esc_html__('Connected-mode session', 'anything-goes-bbs') . '</th><th>' . esc_html__('Recent peer activity', 'anything-goes-bbs') . '</th><th>' . esc_html__('Link type', 'anything-goes-bbs') . '</th><th>' . esc_html__('Session direction', 'anything-goes-bbs') . '</th><th>' . esc_html__('NET/ROM evidence', 'anything-goes-bbs') . '</th><th>' . esc_html__('Quality', 'anything-goes-bbs') . '</th><th>' . esc_html__('Node count', 'anything-goes-bbs') . '</th><th>' . esc_html__('Link frames RX', 'anything-goes-bbs') . '</th><th>' . esc_html__('Frames accepted', 'anything-goes-bbs') . '</th><th>' . esc_html__('Retries', 'anything-goes-bbs') . '</th><th>' . esc_html__('Retry %', 'anything-goes-bbs') . '</th><th>' . esc_html__('MAXFRAME', 'anything-goes-bbs') . '</th><th>' . esc_html__('FRACK', 'anything-goes-bbs') . '</th><th>' . esc_html__('Last heard (UTC)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Queued', 'anything-goes-bbs') . '</th><th>' . esc_html__('Remote quality', 'anything-goes-bbs') . '</th><th>' . esc_html__('SRTT (ms)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Remote SRTT (ms)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Last NODES heard (UTC)', 'anything-goes-bbs') . '</th><th>' . esc_html__('Control TX', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
        if ($maps === []) {
            echo '<tr><td colspan="24">' . esc_html__('No enabled UDP or Raw IP MAP peers are configured.', 'anything-goes-bbs') . '</td></tr>';
        } else {
            foreach ($maps as $callsign => $transport) {
                $peer_available = $fresh && is_array($runtime_peers[$callsign] ?? null);
                $peer = $peer_available ? $runtime_peers[$callsign] : [];
                $state = $peer_available ? (string) ($peer['state'] ?? 'unavailable') : 'unavailable';
                $state_labels = [
                    'connected' => __('Connected', 'anything-goes-bbs'),
                    'connecting' => __('Connecting', 'anything-goes-bbs'),
                    'disconnected' => __('Disconnected', 'anything-goes-bbs'),
                    'frame_reject' => __('Frame reject', 'anything-goes-bbs'),
                    'waiting' => __('Not connected', 'anything-goes-bbs'),
                    'unavailable' => __('Unavailable', 'anything-goes-bbs'),
                ];
                $state_label = $state_labels[$state] ?? __('Unknown', 'anything-goes-bbs');
                $link_type = $fresh ? (string) ($peer['link_type'] ?? '') : '';
                if ($link_type === '' && $fresh && $state === 'connected') {
                    $link_type = 'Uplink';
                }
                $direction = $fresh ? (string) ($peer['direction'] ?? '') : '';
                $last_heard = $fresh ? (string) ($peer['last_heard'] ?? '') : '';
                $last_stamp = $heard_at[$callsign];
                $last_display = $last_stamp !== false ? gmdate('Y-m-d H:i:s', $last_stamp) : '—';
                if (!$peer_available) {
                    $activity = __('Unavailable', 'anything-goes-bbs');
                } elseif ($last_heard === '') {
                    $activity = __('Not heard since worker start', 'anything-goes-bbs');
                } elseif ($last_stamp === false || $last_stamp > $now) {
                    $activity = __('Time unavailable', 'anything-goes-bbs');
                } elseif ($now - $last_stamp <= 30 * 60) {
                    $activity = __('Heard within 30 minutes', 'anything-goes-bbs');
                } else {
                    $activity = __('Last heard over 30 minutes ago', 'anything-goes-bbs');
                }
                $direction_display = '—';
                if ($direction !== '') {
                    $direction_label = ucfirst($direction);
                    $direction_display = match ($state) {
                        /* translators: %s: link direction. */
                        'connected' => sprintf(__('Current: %s', 'anything-goes-bbs'), $direction_label),
                        /* translators: %s: link direction. */
                        'connecting' => sprintf(__('Attempt: %s', 'anything-goes-bbs'), $direction_label),
                        /* translators: %s: link direction. */
                        default => sprintf(__('Last: %s', 'anything-goes-bbs'), $direction_label),
                    };
                }
                $evidence = [];
                if ($fresh && !empty($peer['netrom_seen'])) {
                    $evidence[] = __('NET/ROM received', 'anything-goes-bbs');
                }
                if ($fresh && !empty($peer['netrom_outbound_acknowledged'])) {
                    $evidence[] = __('NET/ROM TX acknowledged', 'anything-goes-bbs');
                }
                $evidence_display = $evidence === [] ? '—' : sprintf(
                    $state === 'connected'
                        /* translators: %s: evidence for the current connection. */
                        ? __('Current: %s', 'anything-goes-bbs')
                        /* translators: %s: evidence for the last connection. */
                        : __('Last: %s', 'anything-goes-bbs'),
                    implode('; ', $evidence)
                );
                $last_nodes_heard = $fresh ? (string) ($peer['last_nodes_heard'] ?? '') : '';
                $nodes_stamp = $last_nodes_heard !== '' ? strtotime($last_nodes_heard) : false;
                $nodes_display = $nodes_stamp !== false ? gmdate('Y-m-d H:i:s', $nodes_stamp) : '—';
                $rx = $peer_available ? (string) max(0, (int) ($peer['frames_received'] ?? 0)) : 'N/A';
                $accepted_rx = $peer_available ? (string) max(0, (int) ($peer['accepted_frames_received'] ?? 0)) : 'N/A';
                $route_quality = $fresh && isset($peer['route_quality']) ? (string) max(0, min(255, (int) $peer['route_quality'])) : null;
                $routed_nodes = $fresh && isset($peer['routed_nodes']) ? (string) max(0, (int) $peer['routed_nodes']) : null;
                $remote_quality = $fresh && isset($peer['remote_quality']) ? (string) max(0, min(255, (int) $peer['remote_quality'])) : null;
                $retry_count = $fresh ? ($peer['retries'] ?? null) : null;
                $retry_percent = $fresh ? ($peer['retry_percent'] ?? null) : null;
                $maxframe = $fresh ? ($peer['maxframe'] ?? null) : null;
                $frack = $fresh ? ($peer['frack'] ?? null) : null;
                $queued = $fresh ? ($peer['queue_depth'] ?? null) : null;
                $srtt = $fresh ? ($peer['srtt'] ?? null) : null;
                $remote_srtt = $fresh ? ($peer['remote_srtt'] ?? null) : null;
                $control_tx = $peer_available ? (string) max(0, (int) ($peer['control_frames_sent'] ?? 0)) : 'N/A';
                echo '<tr><td>' . esc_html($runtime_port) . '</td><th scope="row">' . esc_html((string) $callsign) . '</th><td>' . esc_html($transport) . '</td><td>' . wp_kses_post(self::nodes_tx_details($tx['peers'][$callsign] ?? null, $now)) . '</td><td><span class="cm-fido-packet-link-state cm-fido-packet-link-state-' . esc_attr(sanitize_html_class($state)) . '">' . esc_html($state_label) . '</span></td><td>' . esc_html($activity) . '</td><td>' . esc_html($link_type !== '' ? $link_type : '—') . '</td><td>' . esc_html($direction_display) . '</td><td>' . esc_html($evidence_display) . '</td><td>' . esc_html($format_metric($route_quality)) . '</td><td>' . esc_html($format_metric($routed_nodes)) . '</td><td>' . esc_html($rx) . '</td><td>' . esc_html($accepted_rx) . '</td><td>' . esc_html($format_metric($retry_count)) . '</td><td>' . esc_html($format_metric($retry_percent)) . '</td><td>' . esc_html($format_metric($maxframe)) . '</td><td>' . esc_html($format_metric($frack)) . '</td><td>' . esc_html($last_display) . '</td><td>' . esc_html($format_metric($queued)) . '</td><td>' . esc_html($format_metric($remote_quality)) . '</td><td>' . esc_html($format_rtt($srtt)) . '</td><td>' . esc_html($format_rtt($remote_srtt)) . '</td><td>' . esc_html($nodes_display) . '</td><td>' . esc_html($control_tx) . '</td></tr>';
            }
        }
        echo '</tbody></table></div>';
        echo '<p class="cm-fido-packet-route-note">' . esc_html__('Node count is the number of distinct destinations with a usable advertised route through this peer among the best three candidates. Frames accepted counts validated frames successfully queued, including UI ID and NODES broadcasts; Link frames RX counts frames observed on a connected-mode link. Uplink means the AX.25 link is connected but no connected-mode NET/ROM PID 0xCF I-frame has been accepted or acknowledged yet. Node-Node is reported while connected after an incoming NET/ROM PID 0xCF I-frame is accepted or an outgoing NET/ROM frame is acknowledged. Direction and NET/ROM evidence are labeled Current, Attempt or Last; Last describes retained evidence from the prior link, not an active connection. Recent peer activity means an accepted inbound frame was heard within 30 minutes; it can include NODES broadcasts and does not verify two-way reachability. Exact last-heard time remains visible. No recent traffic does not prove a peer is offline. Enable NET/ROM crosslink on an individual MAP entry to send one L3RTT activation I-frame after connection; it is separate from periodic ENABLEINP3 probes. On BPQ, the port must allow a neighbour route (normally nonzero QUALITY; INP3ONLY also permits it but changes port behavior). Automatic link initiation uses SABM on eligible MAP peers. FRACK controls the SABM retry interval, RETRIES controls retries per attempt cycle, and Link retry delay controls the wait before another cycle. MAP KEEPALIVE remains a separate UDP transport keepalive. SRTT values are measured in 10 ms protocol ticks and displayed as milliseconds; local SRTT uses LinBPQ’s 80/20 smoothing. Remote SRTT is learned only from a valid INP3 request. N/A means the value has not been learned or is not calculated. NET/ROM entries age out using BPQ reference defaults (OBSINIT 5 × NODESINTERVAL 15 minutes). ALLOWINP3 accepts and echoes peer requests. The worker does not forward RIFs or expose packet contents. Runtime data resets when the worker restarts.', 'anything-goes-bbs') . '</p>';
        echo '<a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/')) . '">← ' . esc_html__('Return to packet station', 'anything-goes-bbs') . '</a>';
        echo '</main>';
    }

    /** Render the learned NET/ROM node directory with BPQ-style sort choices. */
    private static function render_packet_nodes(): void
    {
        $snapshot_path = '/var/lib/cm-fido-packet/ax25-link-status.json';
        $contents = is_readable($snapshot_path) ? @file_get_contents($snapshot_path) : false;
        $snapshot = is_string($contents) ? json_decode($contents, true) : null;
        $updated = is_array($snapshot) ? strtotime((string) ($snapshot['updated_at'] ?? '')) : false;
        $fresh = is_array($snapshot) && (int) ($snapshot['schema_version'] ?? 0) >= 7
            && $updated !== false && (time() - $updated) <= 45;
        $nodes = $fresh && is_array($snapshot['nodes'] ?? null) ? $snapshot['nodes'] : [];
        $nodes = array_values(array_filter($nodes, 'is_array'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $sort = sanitize_key(wp_unslash($_GET['sort'] ?? 'alias'));
        if (!in_array($sort, ['alias', 'call', 'traffic'], true)) {
            $sort = 'alias';
        }
        if ($sort === 'traffic') {
            $nodes = array_values(array_filter($nodes, static function ($node): bool {
                return is_array($node) && (int) ($node['frames'] ?? 0) > 0;
            }));
            usort($nodes, static function (array $left, array $right): int {
                return ((int) ($right['frames'] ?? 0) <=> (int) ($left['frames'] ?? 0))
                    ?: strnatcasecmp((string) ($left['callsign'] ?? ''), (string) ($right['callsign'] ?? ''));
            });
        } elseif ($sort === 'call') {
            usort($nodes, static function (array $left, array $right): int {
                return strnatcasecmp((string) ($left['callsign'] ?? ''), (string) ($right['callsign'] ?? ''));
            });
        } else {
            usort($nodes, static function (array $left, array $right): int {
                $alias = strnatcasecmp((string) ($left['alias'] ?? ''), (string) ($right['alias'] ?? ''));
                return $alias !== 0 ? $alias : strnatcasecmp((string) ($left['callsign'] ?? ''), (string) ($right['callsign'] ?? ''));
            });
        }

        $base_url = CM_FIDO_BBS_URL::url('packet/nodes/');
        $sort_labels = [
            'alias' => __('Nodes sorted by Alias', 'anything-goes-bbs'),
            'call' => __('Nodes sorted by Call', 'anything-goes-bbs'),
            'traffic' => __('Nodes with traffic', 'anything-goes-bbs'),
        ];
        echo '<main class="cm-fido-packet-home cm-fido-packet-nodes">';
        echo '<nav class="cm-fido-packet-node-sort" aria-label="' . esc_attr__('Sort nodes', 'anything-goes-bbs') . '">';
        foreach ($sort_labels as $key => $label) {
            $class = 'cm-fido-packet-node-sort-button' . ($sort === $key ? ' is-current' : '');
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url(add_query_arg('sort', $key, $base_url)) . '"' . ($sort === $key ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        $heading = $sort === 'call' ? __('Nodes sorted by Call', 'anything-goes-bbs') : ($sort === 'traffic' ? __('Nodes with traffic', 'anything-goes-bbs') : __('Nodes sorted by Alias', 'anything-goes-bbs'));
        echo '<h1 class="cm-fido-packet-node-heading">' . esc_html($heading) . '</h1>';
        if (!$fresh) {
            echo '<p class="cm-fido-packet-route-notice" role="status">' . esc_html__('The NET/ROM node table is unavailable or stale. Confirm that cm-fido-axip is running and restart it after installing the updated plugin.', 'anything-goes-bbs') . '</p>';
        } elseif ($nodes === []) {
            $empty = $sort === 'traffic'
                ? __('No connected-mode NET/ROM traffic has been observed yet.', 'anything-goes-bbs')
                : __('No NET/ROM nodes have been learned yet. Nodes appear after a mapped peer sends a NODES broadcast.', 'anything-goes-bbs');
            echo '<p class="cm-fido-packet-route-notice" role="status">' . esc_html($empty) . '</p>';
        } else {
            echo '<div class="cm-fido-packet-node-grid">';
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $callsign = strtoupper(trim((string) ($node['callsign'] ?? '')));
                if (!preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign)) {
                    continue;
                }
                $alias = trim((string) ($node['alias'] ?? ''));
                $label = ($alias !== '' ? $alias . ':' : '') . $callsign;
                $detail_url = CM_FIDO_BBS_URL::url('packet/nodes/' . rawurlencode($callsign) . '/');
                echo '<a class="cm-fido-packet-node-card" href="' . esc_url($detail_url) . '">' . esc_html($label) . '</a>';
            }
            echo '</div>';
        }
        echo '<a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/')) . '">← ' . esc_html__('Return to packet station', 'anything-goes-bbs') . '</a>';
        echo '</main>';
    }

    /** Render the runtime route details for one learned NET/ROM destination. */
    private static function render_packet_node_detail(string $requested_call): void
    {
        $callsign = strtoupper(trim($requested_call));
        $valid_call = preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign) === 1;
        $snapshot_path = '/var/lib/cm-fido-packet/ax25-link-status.json';
        $contents = is_readable($snapshot_path) ? @file_get_contents($snapshot_path) : false;
        $snapshot = is_string($contents) ? json_decode($contents, true) : null;
        $updated = is_array($snapshot) ? strtotime((string) ($snapshot['updated_at'] ?? '')) : false;
        $fresh = is_array($snapshot) && (int) ($snapshot['schema_version'] ?? 0) >= 7
            && $updated !== false && (time() - $updated) <= 45;
        $node = null;
        if ($valid_call && $fresh && is_array($snapshot['nodes'] ?? null)) {
            foreach ($snapshot['nodes'] as $candidate) {
                if (is_array($candidate) && strtoupper((string) ($candidate['callsign'] ?? '')) === $callsign) {
                    $node = $candidate;
                    break;
                }
            }
        }

        echo '<main class="cm-fido-packet-home cm-fido-packet-node-detail">';
        if (!$fresh) {
            echo '<h1 class="cm-fido-packet-node-heading">' . esc_html__('NET/ROM node details', 'anything-goes-bbs') . '</h1>';
            echo '<p class="cm-fido-packet-route-notice" role="status">' . esc_html__('The NET/ROM node table is unavailable or stale. Confirm that cm-fido-axip is running.', 'anything-goes-bbs') . '</p>';
        } elseif (!is_array($node)) {
            echo '<h1 class="cm-fido-packet-node-heading">' . esc_html__('NET/ROM node details', 'anything-goes-bbs') . '</h1>';
            echo '<p class="cm-fido-packet-route-notice" role="status">' . esc_html__('That node is not present in the current learned route table.', 'anything-goes-bbs') . '</p>';
        } else {
            $alias = trim((string) ($node['alias'] ?? ''));
            $title = 'Info for Node ' . ($alias !== '' ? $alias . ':' : '') . $callsign;
            echo '<h1 class="cm-fido-packet-node-detail-title">' . esc_html($title) . '</h1>';
            echo '<div class="cm-fido-packet-node-summary-wrap"><table class="cm-fido-packet-node-summary"><thead><tr><th>' . esc_html__('Frames', 'anything-goes-bbs') . '</th><th>' . esc_html__('RTT', 'anything-goes-bbs') . '</th><th>' . esc_html__('BPQ?', 'anything-goes-bbs') . '</th><th>' . esc_html__('Hops', 'anything-goes-bbs') . '</th></tr></thead><tbody><tr>';
            echo '<td>' . esc_html((string) max(0, (int) ($node['frames'] ?? 0))) . '</td>';
            echo '<td>' . (isset($node['rtt_10ms']) ? esc_html((string) max(0, (int) $node['rtt_10ms'] * 10) . ' ms') : '<span title="' . esc_attr__('Per-node RTT is not available from the current NODES advertisements.', 'anything-goes-bbs') . '">N/A</span>') . '</td>';
            echo '<td>' . (isset($node['bpq']) ? esc_html((string) $node['bpq']) : '<span title="' . esc_attr__('The software identity is not included in the current NODES advertisements.', 'anything-goes-bbs') . '">N/A</span>') . '</td>';
            echo '<td>' . (isset($node['hops']) ? esc_html((string) max(0, (int) $node['hops'])) : '<span title="' . esc_attr__('Hop count is not included in the current NODES advertisements.', 'anything-goes-bbs') . '">N/A</span>') . '</td>';
            echo '</tr></tbody></table></div>';
            echo '<h2 class="cm-fido-packet-node-neighbours-heading">' . esc_html__('Neighbours', 'anything-goes-bbs') . '</h2>';
            echo '<div class="cm-fido-packet-node-neighbours-wrap"><table class="cm-fido-packet-node-neighbours"><thead><tr><th>' . esc_html__('Qual', 'anything-goes-bbs') . '</th><th>' . esc_html__('Obs', 'anything-goes-bbs') . '</th><th>' . esc_html__('Port', 'anything-goes-bbs') . '</th><th>' . esc_html__('Call', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
            $neighbours = is_array($node['neighbours'] ?? null) ? $node['neighbours'] : [];
            if ($neighbours === []) {
                echo '<tr><td colspan="4">' . esc_html__('No neighbour route is available for this node.', 'anything-goes-bbs') . '</td></tr>';
            } else {
                foreach ($neighbours as $neighbour) {
                    if (!is_array($neighbour)) {
                        continue;
                    }
                    echo '<tr><td>' . esc_html((string) max(0, min(255, (int) ($neighbour['quality'] ?? 0)))) . '</td><td>' . esc_html((string) max(0, (int) ($neighbour['observations'] ?? 0))) . '</td><td>' . esc_html((string) max(1, (int) ($neighbour['port'] ?? 1))) . '</td><td>' . esc_html(strtoupper((string) ($neighbour['call'] ?? 'N/A'))) . '</td></tr>';
                }
            }
            echo '</tbody></table></div>';
            echo '<p class="cm-fido-packet-node-note">' . esc_html__('Frames counts connected-mode NET/ROM I-frames received for this destination while its route remains in the worker cache. Obs counts NODES advertisements received for each neighbour route during that route-cache lifetime. Traffic-only rows age out with the route aging window. RTT, BPQ identification, and hop count are shown only when available from the current protocol data.', 'anything-goes-bbs') . '</p>';
        }
        echo '<a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/nodes/')) . '">← ' . esc_html__('Return to nodes', 'anything-goes-bbs') . '</a>';
        echo '</main>';
    }

    /** Render the amateur-radio packet station landing page. */
    private static function render_kiss_ports(): void
    {
        $ports = CM_FIDO_KISS_Port_Settings::ports();
        $status = CM_FIDO_KISS_Port_Settings::liveStatus();
        $url = CM_FIDO_BBS_URL::url('packet/kiss/');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- The port must match the numeric pattern below. This URL parameter only selects a read-only view.
        $selected = wp_unslash($_GET['port'] ?? '');
        $number = is_string($selected) && preg_match('/^[1-9][0-9]{0,2}$/D', $selected) ? (int) $selected : 0;
        $canMonitor = CM_FIDO_Packet_Users::terminal_profile(get_current_user_id()) !== null;
        ?>
        <main class="cm-fido-packet-home cm-fido-packet-routes">
            <header class="cm-fido-packet-route-heading">
                <a class="cm-fido-packet-back" href="<?php echo esc_url(CM_FIDO_BBS_URL::url('packet/')); ?>"><span aria-hidden="true">←</span> <?php esc_html_e('Back to Packet Station', 'anything-goes-bbs'); ?></a>
                <h1><?php esc_html_e('Radio Ports', 'anything-goes-bbs'); ?></h1>
            </header>
            <?php if ($ports === []): ?>
                <p><?php esc_html_e('No radio ports configured.', 'anything-goes-bbs'); ?></p>
            <?php else: ?>
                <div class="cm-fido-packet-route-table-wrap">
                    <table class="cm-fido-packet-route-table">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Port', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Mode', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Modem', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Received', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Active links', 'anything-goes-bbs'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($ports as $portNumber => $port): ?>
                            <?php $running = CM_FIDO_KISS_Port_Status::current($port, $status); ?>
                            <tr>
                                <th scope="row"><a href="<?php echo esc_url(add_query_arg('port', $portNumber, $url)); ?>">
                                    <?php echo esc_html($portNumber . ' ' . ($port['id'] ?: (($port['driver'] ?? '') === 'vara' ? 'VARA HF' : 'TCP KISS'))); ?>
                                </a></th>
                                <td><?php echo esc_html(!empty($port['listen_only']) ? __('Listen only', 'anything-goes-bbs') : __('Receive and transmit', 'anything-goes-bbs')); ?></td>
                                <td><?php echo esc_html(CM_FIDO_KISS_Port_Status::stateLabel($port, $running)); ?></td>
                                <td><?php
                                    $js8 = in_array($port['driver'] ?? '', ['js8', 'js8modem', 'js8net'], true);
                                    $received = $js8 && (($running['connection_state'] ?? '') !== 'connected'
                                        || empty($running['endpoint_enabled'])) ? '—' : ($running['received_frames'] ?? '—');
                                    echo esc_html((string) $received);
                                ?></td>
                                <td><?php echo esc_html($running === [] ? '—' : (string) count($running['links'] ?? [])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (isset($ports[$number])): ?>
                    <?php if (($ports[$number]['driver'] ?? '') === 'vara'): ?>
                        <p><?php esc_html_e('VARA HF shows modem and session counts. Heard stations and AX.25 frame headers are available for KISS and BPQtoAGW ports.', 'anything-goes-bbs'); ?></p>
                    <?php elseif ($canMonitor): ?>
                        <?php self::render_kiss_observations($ports[$number], CM_FIDO_KISS_Port_Status::current($ports[$number], $status)); ?>
                    <?php else: ?>
                        <p><?php esc_html_e('An approved linked packet profile is required to view heard stations and frame headers.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                <?php elseif ($number !== 0): ?>
                    <p><?php esc_html_e('That radio port is unavailable.', 'anything-goes-bbs'); ?></p>
                <?php else: ?>
                    <p><?php esc_html_e('Choose a port to see heard stations and recent frame headers.', 'anything-goes-bbs'); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <p><a href="<?php echo esc_url($number ? add_query_arg('port', $number, $url) : $url); ?>"><?php esc_html_e('Refresh port status', 'anything-goes-bbs'); ?></a></p>
        </main>
        <?php
    }

    private static function render_kiss_observations(array $port, array $running): void
    {
        $number = $port['portnum'];
        $heard = CM_FIDO_KISS_Port_Status::heardRows($number, '*', 30);
        $snapshot = $running === [] ? null : CM_FIDO_KISS_Port_Status::monitorSnapshot(CM_FIDO_KISS_Port_Status::monitorPath($number));
        $events = array_slice($snapshot['events'] ?? [], -30);
        ?>
        <section class="cm-fido-packet-pages cm-fido-kiss-observations">
            <h2><?php echo esc_html(sprintf(/* translators: Packet port number. */ __('Port %d heard stations', 'anything-goes-bbs'), $number)); ?></h2>
            <?php if ($heard === []): ?>
                <p><?php esc_html_e('No recent stations heard.', 'anything-goes-bbs'); ?></p>
            <?php else: ?>
                <div class="cm-fido-packet-route-table-wrap">
                    <table class="cm-fido-packet-route-table">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Callsign', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Destination', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Digipeaters', 'anything-goes-bbs'); ?></th>
                            <th scope="col"><?php esc_html_e('Last heard (UTC)', 'anything-goes-bbs'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($heard as $row): ?>
                            <tr>
                                <th scope="row"><?php echo esc_html($row['callsign']); ?></th>
                                <td><?php echo esc_html($row['destination']); ?></td>
                                <td><?php echo esc_html(implode(', ', $row['digipeaters'])); ?></td>
                                <td><?php echo esc_html($row['last_heard']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <h2><?php esc_html_e('Recent frame headers', 'anything-goes-bbs'); ?></h2>
            <?php if ($events === []): ?>
                <p><?php esc_html_e('No frame headers in the current monitor snapshot.', 'anything-goes-bbs'); ?></p>
            <?php else: ?>
                <pre><?php
                foreach ($events as $event) {
                    echo esc_html(sprintf('%s %s %s>%s ctl=%02X%s len=%d', gmdate('H:i:s', (int) $event['time']),
                        $event['tx'] ? 'T' : 'R', $event['from'], $event['to'], $event['control'],
                        $event['pid'] >= 0 ? sprintf(' pid=%02X', $event['pid']) : '', $event['length'])) . "\n";
                }
                ?></pre>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function render_packet_home(): void
    {
        $packet = array_replace_recursive(
            CM_FIDO_Packet_Mail_Settings::defaults(),
            (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, [])
        );
        $callsign = trim((string) ($packet['nodecall'] ?? ''));
        $callsign_display = $callsign !== '' ? $callsign : __('Callsign not configured', 'anything-goes-bbs');
        $return_url = CM_FIDO_BBS_URL::url('packet/');
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $bbs_name = trim((string) ($settings['bbs_name'] ?? ''));
        /* translators: %s is the configured BBS name. */
        $bbs_back_label = $bbs_name !== '' ? sprintf(__('Return to %s', 'anything-goes-bbs'), $bbs_name) : __('Return to Fido BBS', 'anything-goes-bbs');
        $bbs_back_link = '<a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url()) . '">← ' . esc_html($bbs_back_label) . '</a>';

        echo '<main class="cm-fido-packet-home">';
        echo '<p>' . wp_kses_post($bbs_back_link) . '</p>';
        echo '<section class="cm-fido-packet-hero" aria-labelledby="cm-fido-packet-title">';
        echo '<div class="cm-fido-packet-hero-copy">';
        echo '<p class="cm-fido-packet-eyebrow">' . esc_html__('Amateur radio · digital packet', 'anything-goes-bbs') . '</p>';
        echo '<h1 id="cm-fido-packet-title"><span>' . esc_html__('Packet Station:', 'anything-goes-bbs') . '</span> <strong>' . esc_html($callsign_display) . '</strong></h1>';
        echo '<p class="cm-fido-packet-intro">' . esc_html__('A home for messages carried over amateur radio.', 'anything-goes-bbs') . '</p>';
        echo '<span class="cm-fido-packet-frequency-tag"><span aria-hidden="true">●</span> ' . esc_html__('RADIO PACKET', 'anything-goes-bbs') . '</span>';
        echo '</div>';
        echo '<svg class="cm-fido-packet-art" viewBox="0 0 480 360" role="img" aria-label="' . esc_attr__('Illustration of a packet radio and antenna mast sending a signal.', 'anything-goes-bbs') . '">';
        echo '<defs><linearGradient id="cm-packet-radio" x1="0" x2="1" y1="0" y2="1"><stop offset="0" stop-color="#e6fbff"/><stop offset="1" stop-color="#9fdce8"/></linearGradient></defs>';
        echo '<circle cx="340" cy="104" r="88" fill="#40d6cb" opacity=".08"/><circle cx="340" cy="104" r="60" fill="none" stroke="#7ce9e0" stroke-width="3" opacity=".38"/>';
        echo '<path d="M284 103a56 56 0 0 1 112 0M300 103a40 40 0 0 1 80 0M316 103a24 24 0 0 1 48 0" fill="none" stroke="#8df2e9" stroke-width="5" stroke-linecap="round"/>';
        echo '<path d="M340 105 283 244M340 105l57 139M283 244h114M292 222h96M301 198h78M311 174h58M320 151h40" fill="none" stroke="#b9eef0" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>';
        echo '<path d="M315 166h50M306 190h68M296 215h88M286 239h108" stroke="#4f9aa9" stroke-width="3" opacity=".8"/>';
        echo '<path d="m340 105-13 20 26 9-26 15 26 10-26 15" fill="none" stroke="#ffb76b" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
        echo '<rect x="70" y="213" width="198" height="112" rx="18" fill="#071d35" stroke="#69c9d2" stroke-width="3"/>';
        echo '<rect x="89" y="231" width="107" height="60" rx="8" fill="url(#cm-packet-radio)"/>';
        echo '<rect x="100" y="242" width="85" height="37" rx="4" fill="#163d54"/>';
        echo '<path d="M110 264h9l6-12 8 20 8-14 7 6h26" fill="none" stroke="#70f2d7" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>';
        echo '<circle cx="222" cy="246" r="11" fill="#ffbd76"/><circle cx="248" cy="246" r="7" fill="#79d7d7"/>';
        echo '<path d="M216 271h37M216 282h25" stroke="#83d6df" stroke-width="4" stroke-linecap="round"/>';
        echo '<path d="M100 308h138" stroke="#3b8190" stroke-width="4" stroke-linecap="round"/>';
        echo '<path d="M54 326h234" stroke="#90dce0" stroke-width="4" stroke-linecap="round" opacity=".65"/>';
        echo '<circle cx="340" cy="105" r="8" fill="#ffe0a6" stroke="#fff2cc" stroke-width="3"/>';
        echo '</svg>';
        echo '</section>';
        echo '<div class="cm-fido-packet-content">';
        if (!is_user_logged_in()) {
            echo '<section class="cm-fido-packet-access"><div><p class="cm-fido-packet-section-label">' . esc_html__('Station access', 'anything-goes-bbs') . '</p><h2>' . esc_html__('Sign in to enter the station', 'anything-goes-bbs') . '</h2><p>' . esc_html__('Packet station pages will be available after you sign in.', 'anything-goes-bbs') . '</p></div><div class="cm-fido-bbs-auth-actions">';
            echo '<a class="cm-fido-bbs-auth-button" href="' . esc_url(wp_login_url($return_url)) . '">' . esc_html__('Log in', 'anything-goes-bbs') . '</a>';
            if (get_option('users_can_register')) {
                $register_url = add_query_arg('redirect_to', $return_url, wp_registration_url());
                echo '<a class="cm-fido-bbs-auth-button cm-fido-bbs-auth-register" href="' . esc_url($register_url) . '">' . esc_html__('Create an account', 'anything-goes-bbs') . '</a>';
            }
            echo '</div></section>';
        } else {
            echo '<section class="cm-fido-packet-pages cm-fido-packet-communications"><div><p class="cm-fido-packet-section-label">' . esc_html__('Packet station', 'anything-goes-bbs') . '</p><h2>' . esc_html__('Communications', 'anything-goes-bbs') . '</h2><p>' . esc_html__('Read bulletins carried over the packet network.', 'anything-goes-bbs') . '</p></div><div class="cm-fido-packet-page-cards">';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/bulletins/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">✉</span><span class="cm-fido-packet-page-title">' . esc_html__('Bulletins', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Browse public packet bulletin areas and messages.', 'anything-goes-bbs') . '</span></a>';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/personal/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">⌑</span><span class="cm-fido-packet-page-title">' . esc_html__('Personal Mail', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Read private packet messages assigned to your approved callsign.', 'anything-goes-bbs') . '</span></a>';
            if (CM_FIDO_Packet_Chat::enabled()) {
                echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/chat/')) . '"><span class="cm-fido-packet-page-title">' . esc_html__('Chat', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Chat with connected packet and web users.', 'anything-goes-bbs') . '</span></a>';
            }
            echo '<div class="cm-fido-packet-page-card cm-fido-packet-coming-card" aria-disabled="true"><span class="cm-fido-packet-page-icon" aria-hidden="true">⌁</span><span class="cm-fido-packet-page-title">' . esc_html__('NTS', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('National Traffic System messages are not available here yet.', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-coming">' . esc_html__('Coming later', 'anything-goes-bbs') . '</span></div>';
            echo '</div></section>';
            echo '<section class="cm-fido-packet-pages"><div><p class="cm-fido-packet-section-label">' . esc_html__('Packet station', 'anything-goes-bbs') . '</p><h2>' . esc_html__('Station pages', 'anything-goes-bbs') . '</h2><p>' . esc_html__('View direct AX.25 links, NET/ROM routes, and learned nodes.', 'anything-goes-bbs') . '</p></div><div class="cm-fido-packet-page-cards">';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/nodes/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">⌘</span><span class="cm-fido-packet-page-title">' . esc_html__('NET/ROM nodes', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Browse learned nodes and their neighbour routes.', 'anything-goes-bbs') . '</span></a>';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/routes/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">⌁</span><span class="cm-fido-packet-page-title">' . esc_html__('Packet routes', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('View live AX.25 links and NET/ROM route metrics.', 'anything-goes-bbs') . '</span></a>';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/mheard/')) . '"><span class="cm-fido-packet-page-title">' . esc_html__('Display MHeard', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Look up heard stations by port and date.', 'anything-goes-bbs') . '</span></a>';
            if (CM_FIDO_JS8_Received::ports() !== []) {
                echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/js8map/')) . '"><span class="cm-fido-packet-page-title">' . esc_html__('JS8 Received Map', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Plot grid squares reported by heard JS8 stations.', 'anything-goes-bbs') . '</span></a>';
            }
            if (CM_FIDO_KISS_Port_Settings::ports() !== []) {
                echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/kiss/')) . '"><span class="cm-fido-packet-page-title">' . esc_html__('Radio Ports', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('View radio port status, heard stations, and recent frame headers.', 'anything-goes-bbs') . '</span></a>';
            }
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/white-pages/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">▤</span><span class="cm-fido-packet-page-title">' . esc_html__('White Pages', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Look up callsigns, names, and Home BBS addresses.', 'anything-goes-bbs') . '</span></a>';
            echo '<a class="cm-fido-packet-page-card" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/bbs-directory/')) . '"><span class="cm-fido-packet-page-icon" aria-hidden="true">⌖</span><span class="cm-fido-packet-page-title">' . esc_html__('World BBS Directory', 'anything-goes-bbs') . '</span><span class="cm-fido-packet-page-description">' . esc_html__('Find stations in the monthly F1OYP listing.', 'anything-goes-bbs') . '</span></a>';
            echo '</div></section>';
        }
        echo '<p class="cm-fido-packet-profile-link"><a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/profile/')) . '">' . esc_html__('Set up or update your packet user profile', 'anything-goes-bbs') . '</a></p>';
        echo wp_kses_post($bbs_back_link);
        echo '</div></main>';
    }

    private static function render_inbox(): void
    {
        global $wpdb;
        $admin = current_user_can('manage_options');
        $table = self::table_name();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $view_all = $admin && sanitize_key(wp_unslash($_GET['cm_fido_inbox_view'] ?? '')) === 'all';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $page = max(1, (int) sanitize_text_field(wp_unslash($_GET['cm_fido_page'] ?? '1')));
        $per_page = 50;
        $where = $view_all ? '1=1' : self::owner_where('recipient', get_current_user_id());
        $inbox_url = CM_FIDO_BBS_URL::url('netmail/');
        if ($view_all) {
            $inbox_url = add_query_arg('cm_fido_inbox_view', 'all', $inbox_url);
        }
        echo '<a href="' . esc_url(CM_FIDO_BBS_URL::url()) . '">BBS home</a><h1>Netmail inbox</h1>';
        echo '<nav aria-label="Inbox view"><a class="cm-fido-mail-button" ' . (!$view_all ? 'aria-current="page" ' : '')
            . 'href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/')) . '">' . esc_html__('My inbox', 'anything-goes-bbs') . '</a>';
        if ($admin) {
            echo '<a class="cm-fido-mail-button" ' . ($view_all ? 'aria-current="page" ' : '')
                . 'href="' . esc_url(add_query_arg('cm_fido_inbox_view', 'all', CM_FIDO_BBS_URL::url('netmail/'))) . '">' . esc_html__('All users’ mail', 'anything-goes-bbs') . '</a>';
        }
        echo '<a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/compose/')) . '">' . esc_html__('Compose netmail', 'anything-goes-bbs') . '</a></nav>';
        if ($admin) {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html($view_all
                ? __('Administrator view: mail addressed to all WordPress users, including unmatched and unverified Sysop netmail.', 'anything-goes-bbs')
                : __('Administrator view: mail addressed to your WordPress account. Use All users’ mail to review other users’ and unmatched mail.', 'anything-goes-bbs')) . '</p>';
        }
        $hidden = $view_all ? ['cm_fido_inbox_view'=>'all'] : [];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only outbox pagination.
        if (isset($_GET['cm_fido_outbox_page'])) $hidden['cm_fido_outbox_page'] = max(1, absint($_GET['cm_fido_outbox_page']));
        [$filter, $direction, $params] = CM_FIDO_Mailbox_UI::inboxFilters(false, $hidden);
        $where .= $filter;
        $inbox_url = add_query_arg($params + $hidden, $inbox_url);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,to_name,from_name,subject,ftn_date,terminal_read,is_unverified,recipient_status FROM %i WHERE {$where} ORDER BY received_at {$direction},id {$direction} LIMIT %d OFFSET %d", $table, $per_page, ($page - 1) * $per_page));
        $notice = get_transient('cm_fido_mail_notice_' . get_current_user_id());
        if (is_array($notice) && isset($notice['message'])) {
            $notice_class = ($notice['type'] ?? '') === 'success' ? 'cm-fido-compose-success' : 'cm-fido-compose-error';
            echo '<div class="' . esc_attr($notice_class) . '" role="status">' . esc_html((string) $notice['message']) . '</div>';
            delete_transient('cm_fido_mail_notice_' . get_current_user_id());
        }
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No netmail messages are available.', 'anything-goes-bbs') . '</div>';
        } else {
            $items = [];
            foreach ($rows as $row) {
                $id = (int)$row->id;
                $url = CM_FIDO_Mailbox_UI::inboxItemUrl(false, $id, $params + $hidden + ['cm_fido_page'=>$page]);
                $detail = '';
                if ($admin && ($view_all || in_array($row->recipient_status, ['unmatched','ambiguous'], true))) {
                    $detail = sprintf(__('To: %1$s · %2$s', 'anything-goes-bbs'), $row->to_name, $row->recipient_status);
                }
                $items[] = [
                    'id'=>$id, 'key'=>'if'.$id, 'mode'=>'FTN', 'port'=>0, 'url'=>$url,
                    'peer'=>$row->from_name !== '' ? $row->from_name : __('Unknown sender', 'anything-goes-bbs'),
                    'subject'=>$row->subject, 'stamp'=>CM_FIDO_Packed_Message::origin_time($row->ftn_date), 'detail'=>$detail,
                    'seen'=>$view_all || $row->terminal_read || get_user_meta(get_current_user_id(), '_cm_fido_box_read_if'.$id, true),
                    'status'=>$row->is_unverified ? 'unverified' : 'received',
                ];
            }
            CM_FIDO_Mailbox_UI::renderTable($items, false, static function (array $item): void {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The form builder escapes its fields and includes a WordPress nonce.
                echo self::delete_form($item['id'], true);
            });
        }
        if ($page > 1 || count($rows) === $per_page) {
            echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('Netmail pages', 'anything-goes-bbs') . '">';
            if ($page > 1) {
                $previous = add_query_arg('cm_fido_page', $page - 1, $inbox_url);
                echo '<a class="cm-fido-mail-button" href="' . esc_url($previous) . '">' . esc_html__('Previous', 'anything-goes-bbs') . '</a>';
            }
            if (count($rows) === $per_page) {
                $next = add_query_arg('cm_fido_page', $page + 1, $inbox_url);
                echo '<a class="cm-fido-mail-button" href="' . esc_url($next) . '">' . esc_html__('Next', 'anything-goes-bbs') . '</a>';
            }
            echo '</nav>';
        }
        self::render_outbox($page);
    }

    private static function render_compose(): void
    {
        $notice_key = 'cm_fido_compose_notice_' . get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice) && isset($notice['message'])) {
            $class = ($notice['type'] ?? '') === 'success' ? 'cm-fido-compose-success' : 'cm-fido-compose-error';
            echo '<div class="' . esc_attr($class) . '" role="status">' . esc_html((string) $notice['message']) . '</div>';
            delete_transient($notice_key);
        }
        $to_name = '';
        $subject = '';
        $body = '';
        $selected_address = '';
        $context_notice = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $reply_id = absint($_GET['reply_to'] ?? 0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $forward_id = absint($_GET['forward'] ?? 0);
        if ($reply_id > 0 || $forward_id > 0) {
            $original = self::find_message($reply_id > 0 ? $reply_id : $forward_id);
            if ($original) {
                if ($reply_id > 0) {
                    $to_name = self::truncate_utf8(self::outbound_field((string) $original->from_name), 36);
                    $selected_address = CM_FIDO_FTN_Networks::canonical_aka((string) $original->origin_address, '') ?? '';
                    $subject = self::reply_subject((string) $original->subject);
                    $context_notice = __('Replying to the original sender. The quoted text is editable before sending.', 'anything-goes-bbs');
                    if ($selected_address === '') {
                        $context_notice = __('The original message did not include a usable FTN address, so a reply cannot be addressed automatically.', 'anything-goes-bbs');
                    }
                    $body = self::quoted_reply_body($original);
                } else {
                    $subject = self::forward_subject((string) $original->subject);
                    $context_notice = __('Forwarding a quoted copy of the original message. Enter the final recipient address and name.', 'anything-goes-bbs');
                    $body = self::quoted_forward_body($original);
                }
            } else {
                $context_notice = __('That message is not available to your account.', 'anything-goes-bbs');
            }
        }
        $user = wp_get_current_user();
        $from = self::sender_name($user);
        echo '<a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/')) . '">← ' . esc_html__('Back to inbox', 'anything-goes-bbs') . '</a>';
        echo '<header class="cm-fido-mail-heading"><h1>' . esc_html__('Compose netmail', 'anything-goes-bbs') . '</h1><p class="cm-fido-mail-admin-note">' . esc_html__('Enter the final recipient’s FTN address. The system will use a direct peer or an administrator-configured route as the BinkP next hop.', 'anything-goes-bbs') . '</p></header>';
        if ($context_notice !== '') {
            echo '<p class="cm-fido-compose-context" role="status">' . esc_html($context_notice) . '</p>';
        }
        ?>
        <form class="cm-fido-compose-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="cm_fido_send_netmail" />
            <?php wp_nonce_field('cm_fido_send_netmail'); ?>
            <input type="hidden" name="reply_to" value="<?php echo (int) $reply_id; ?>" />
            <label>
                <span><?php echo esc_html__('Final recipient FTN address', 'anything-goes-bbs'); ?></span>
                <input type="text" name="recipient_address" maxlength="128" value="<?php echo esc_attr($selected_address); ?>" placeholder="2:451/666" required autocomplete="off" />
                <small><?php echo esc_html__('Use Zone:Net/Node, optionally with .Point or @domain. If you omit the domain, an isolated zone uses its configured domain. Other zones default to fidonet.', 'anything-goes-bbs'); ?></small>
            </label>
            <label class="cm-fido-crash-direct-option">
                <span class="cm-fido-check-option"><input type="checkbox" name="crash_direct" value="1" /><?php echo esc_html__('Crash / Direct: connect directly to the recipient node', 'anything-goes-bbs'); ?></span>
                <small><?php echo esc_html__('Bypasses configured routes and nodelist hubs/hosts, marks the message as Crash, and connects to the exact active recipient node using its nodelist BinkP (IBN) and Internet address (INA). Matching enabled peer settings may supply passwords but cannot change the endpoint.', 'anything-goes-bbs'); ?></small>
            </label>
            <label>
                <span><?php echo esc_html__('Recipient name', 'anything-goes-bbs'); ?></span>
                <input type="text" name="to_name" maxlength="36" value="<?php echo esc_attr($to_name); ?>" required autocomplete="off" />
                <small><?php echo esc_html__('Use the recipient’s name on the destination BBS, up to 36 bytes.', 'anything-goes-bbs'); ?></small>
            </label>
            <label>
                <span><?php echo esc_html__('From', 'anything-goes-bbs'); ?></span>
                <input type="text" value="<?php echo esc_attr($from); ?>" disabled />
                <small><?php echo esc_html__('The sender name comes from your WordPress profile. Mail to an isolated zone uses that zone’s local AKA. Other mail uses the primary FTN address.', 'anything-goes-bbs'); ?></small>
            </label>
            <label>
                <span><?php echo esc_html__('Subject', 'anything-goes-bbs'); ?></span>
                <input type="text" name="subject" maxlength="72" value="<?php echo esc_attr($subject); ?>" required />
                <small><?php echo esc_html__('Maximum 72 bytes.', 'anything-goes-bbs'); ?></small>
            </label>
            <label>
                <span><?php echo esc_html__('Message', 'anything-goes-bbs'); ?></span>
                <textarea name="body" rows="14" maxlength="65536" required><?php echo esc_textarea($body); ?></textarea>
                <small><?php echo esc_html__('Plain text only, up to 65,536 bytes. HTML is removed.', 'anything-goes-bbs'); ?></small>
            </label>
            <div class="cm-fido-compose-actions">
                <button class="cm-fido-mail-button cm-fido-mail-primary" type="submit"><?php echo esc_html__('Queue netmail for delivery', 'anything-goes-bbs'); ?></button>
                <a class="cm-fido-mail-button" href="<?php echo esc_url(CM_FIDO_BBS_URL::url('netmail/')); ?>"><?php echo esc_html__('Cancel', 'anything-goes-bbs'); ?></a>
            </div>
        </form>
        <?php
        self::render_outbox();
    }

    /** Render only the current user's outgoing messages; admins can audit all. */
    private static function render_outbox(int $inbox_page = 0): void
    {
        global $wpdb;
        $table = self::outbox_table_name();
        $admin = current_user_can('manage_options');
        $where = $admin ? '1=1' : self::owner_where('sender', get_current_user_id());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $inbox_view = $admin && sanitize_key(wp_unslash($_GET['cm_fido_inbox_view'] ?? '')) === 'all' ? 'all' : '';
        $outbox_url = CM_FIDO_BBS_URL::url('netmail/');
        if ($inbox_view === 'all') {
            $outbox_url = add_query_arg('cm_fido_inbox_view', 'all', $outbox_url);
        }
        echo '<section class="cm-fido-outbox cm-fido-mailbox" id="netmail-outbox"><h2>' . esc_html__('Sent and queued messages', 'anything-goes-bbs') . '</h2>';
        if ($admin) {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Administrator view: outgoing messages from all WordPress users.', 'anything-goes-bbs') . '</p>';
        } else {
            echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Only you and site administrators can see your outgoing messages.', 'anything-goes-bbs') . '</p>';
        }
        $direction = 'DESC';
        if ($inbox_page > 0) {
            $hidden = ['cm_fido_page'=>$inbox_page];
            if ($inbox_view === 'all') $hidden['cm_fido_inbox_view'] = 'all';
            [$filter, $direction] = CM_FIDO_Mailbox_UI::outboxFilters(false, $hidden);
            $where .= $filter;
            $params = CM_FIDO_Mailbox_UI::listParams(false) + CM_FIDO_Mailbox_UI::listParams(true);
            $outbox_url = add_query_arg($hidden + array_map('rawurlencode', $params), $outbox_url).'#netmail-outbox';
        }
        $per_page = 10;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$where}", $table));
        $total_pages = max(1, (int) ceil($total / $per_page));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects a read-only view.
        $page = min(max(1, absint($_GET['cm_fido_outbox_page'] ?? 1)), $total_pages);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL.
            "SELECT id,sender_user_id,recipient_address,next_hop_address,remote_address,delivery_mode,to_name,subject,status,last_error,created_at,updated_at,sent_at FROM %i WHERE {$where} ORDER BY COALESCE(sent_at,updated_at) {$direction},id {$direction} LIMIT %d OFFSET %d",
            $table, $per_page,
            ($page - 1) * $per_page
        ));
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No matching outgoing messages.', 'anything-goes-bbs') . '</div></section>';
            return;
        }
        $items = [];
        foreach ($rows as $row) {
            $hop = $row->next_hop_address !== '' ? $row->next_hop_address : $row->remote_address;
            $address = $row->recipient_address !== '' ? $row->recipient_address : $hop;
            $sender = $admin ? get_userdata((int)$row->sender_user_id) : false;
            $items[] = [
                'key'=>'sf'.$row->id, 'mode'=>'FTN', 'port'=>0, 'via'=>$hop !== $address ? $hop : '',
                'peer'=>$row->to_name, 'address'=>$address, 'subject'=>self::display_outgoing_subject((string)$row->subject),
                'detail'=>$sender ? $sender->display_name.' ('.$sender->user_login.')' : '',
                'url'=>CM_FIDO_BBS_URL::url('netmail/outgoing/' . (int)$row->id . '/'),
                'stamp'=>$row->status === 'sent' && $row->sent_at ? $row->sent_at : $row->updated_at,
                'status'=>$row->status, 'seen'=>true, 'message'=>$row,
            ];
        }
        CM_FIDO_Mailbox_UI::renderTable($items, true, static function (array $item) use ($page, $inbox_view): void {
            $row = $item['message'];
            if ((string) ($row->delivery_mode ?? 'normal') === 'crash_direct') {
                echo '<span class="cm-fido-mail-badge cm-fido-mail-badge-warning">' . esc_html__('Crash / Direct', 'anything-goes-bbs') . '</span>';
            }
            if ($row->status === 'failed' && $row->last_error !== '') {
                echo '<span class="cm-fido-outbox-error">' . esc_html($row->last_error) . '</span>';
                echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" class="cm-fido-retry-form"><input type="hidden" name="action" value="cm_fido_retry_netmail" /><input type="hidden" name="message_id" value="' . (int) $row->id . '" /><input type="hidden" name="outbox_page" value="' . (int) $page . '" /><input type="hidden" name="inbox_view" value="' . esc_attr($inbox_view) . '" />';
                wp_nonce_field('cm_fido_retry_netmail');
                echo '<button type="submit" class="cm-fido-mail-button">' . esc_html__('Retry delivery', 'anything-goes-bbs') . '</button></form>';
            }
            if ($row->status !== 'sending') {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The form builder escapes its fields and includes a WordPress nonce.
                echo self::delete_outgoing_form((int) $row->id, $page, $inbox_view);
            }
        });
        if ($total_pages > 1) {
            echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('Sent message pages', 'anything-goes-bbs') . '"><div class="cm-fido-pagination-pages">';
            if ($page > 1) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_outbox_page', $page - 1, $outbox_url)) . '">' . esc_html__('Previous', 'anything-goes-bbs') . '</a>';
            }
            $start_page = max(1, $page - 2);
            $end_page = min($total_pages, $page + 2);
            if ($start_page > 1) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_outbox_page', 1, $outbox_url)) . '">1</a>';
                if ($start_page > 2) {
                    echo '<span class="cm-fido-page-ellipsis" aria-hidden="true">…</span>';
                }
            }
            for ($page_number = $start_page; $page_number <= $end_page; $page_number++) {
                if ($page_number === $page) {
                    echo '<span class="cm-fido-mail-button cm-fido-page-current" aria-current="page">' . (int) $page_number . '</span>';
                } else {
                    echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_outbox_page', $page_number, $outbox_url)) . '">' . (int) $page_number . '</a>';
                }
            }
            if ($end_page < $total_pages) {
                if ($end_page < $total_pages - 1) {
                    echo '<span class="cm-fido-page-ellipsis" aria-hidden="true">…</span>';
                }
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_outbox_page', $total_pages, $outbox_url)) . '">' . (int) $total_pages . '</a>';
            }
            if ($page < $total_pages) {
                echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('cm_fido_outbox_page', $page + 1, $outbox_url)) . '">' . esc_html__('Next', 'anything-goes-bbs') . '</a>';
            }
            echo '</div></nav>';
        }
        echo '</section>';
    }

    /** Render a nonce-protected outgoing-message delete action. */
    private static function delete_outgoing_form(int $message_id, int $page, string $inbox_view): string
    {
        ob_start();
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" class="cm-fido-delete-form cm-fido-delete-form-compact" onsubmit="return window.confirm('<?php echo esc_js(__('Delete this outgoing netmail message?', 'anything-goes-bbs')); ?>');">
            <input type="hidden" name="action" value="cm_fido_delete_outgoing_netmail" />
            <input type="hidden" name="message_id" value="<?php echo (int) $message_id; ?>" />
            <input type="hidden" name="outbox_page" value="<?php echo (int) $page; ?>" />
            <input type="hidden" name="inbox_view" value="<?php echo esc_attr($inbox_view); ?>" />
            <?php wp_nonce_field('cm_fido_delete_outgoing_netmail'); ?>
            <button type="submit" class="cm-fido-mail-button cm-fido-mail-danger"><?php echo esc_html__('Delete', 'anything-goes-bbs'); ?></button>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    /** Return enabled nodes with a usable endpoint for the composer. */
    private static function enabled_nodes(array $zones): array
    {
        $nodes = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
        if (!is_array($nodes)) {
            return [];
        }
        $result = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['enabled'])) {
                continue;
            }
            $address = CM_FIDO_FTN_Networks::link_aka((string) ($node['address'] ?? ''), $zones);
            if ($address === null) {
                continue;
            }
            try {
                $endpoint = CM_FIDO_BinkP_Client::resolve_endpoint($node, $address);
            } catch (Throwable $error) {
                continue;
            }
            if ($endpoint['host'] === '') {
                continue;
            }
            $node['address'] = $address;
            $node['endpoint_host'] = $endpoint['host'];
            $node['endpoint_port'] = $endpoint['port'];
            $result[$address] = $node;
        }
        return array_values($result);
    }

    private static function find_message(int $id)
    {
        if ($id < 1) { return null; }
        global $wpdb;
        $table = self::table_name();
        $admin = current_user_can('manage_options');
        if ($admin) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", $table, $id));
        }
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('receive',get_current_user_id(),'FTN')) return null;
        $where = self::owner_where('recipient', get_current_user_id());
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND {$where}", $table, $id));
    }

    /** Return an outgoing message only to its sender or a site administrator. */
    private static function find_outgoing_message(int $id)
    {
        if ($id < 1) { return null; }
        global $wpdb;
        $table = self::outbox_table_name();
        if (current_user_can('manage_options')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", $table, $id));
        }
        $where = self::owner_where('sender', get_current_user_id());
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The mailbox predicate uses prepared owner IDs and identifiers or fixed SQL. Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND {$where}", $table, $id));
    }

    private static function render_message($message): void
    {
        if (!$message) { self::not_found(); return; }
        $admin = current_user_can('manage_options');
        $origin_time = CM_FIDO_Packed_Message::origin_time($message->ftn_date);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only inbox context.
        $audit = $admin && sanitize_key(wp_unslash($_GET['cm_fido_inbox_view'] ?? '')) === 'all';
        [$back, $navigation] = CM_FIDO_Mailbox_UI::inboxReader(false, $message, $audit);
        echo '<a class="cm-fido-mail-back" href="' . esc_url($back) . '"><span aria-hidden="true">←</span> ' . esc_html__('Back to inbox', 'anything-goes-bbs') . '</a>';
        if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
        echo '<article class="cm-fido-message-card">';
        echo '<header class="cm-fido-message-header"><div><p class="cm-fido-message-eyebrow">' . esc_html__('Private netmail', 'anything-goes-bbs') . '</p><h1>' . esc_html($message->subject !== '' ? $message->subject : __('(no subject)', 'anything-goes-bbs')) . '</h1></div>';
        if ($message->is_unverified) { echo '<span class="cm-fido-mail-badge cm-fido-mail-badge-warning">' . esc_html__('Unverified source', 'anything-goes-bbs') . '</span>'; }
        echo '</header>';
        echo '<dl class="cm-fido-message-meta">';
        echo '<div><dt>' . esc_html__('From', 'anything-goes-bbs') . '</dt><dd>' . esc_html($message->from_name !== '' ? $message->from_name : __('Unknown sender', 'anything-goes-bbs')) . '</dd>';
        if ($message->origin_address !== '') { echo '<dd class="cm-fido-message-address">' . esc_html($message->origin_address) . '</dd>'; }
        echo '</div><div><dt>' . esc_html__('To', 'anything-goes-bbs') . '</dt><dd>' . esc_html($message->to_name) . '</dd>';
        if ($message->destination_address !== '') { echo '<dd class="cm-fido-message-address">' . esc_html($message->destination_address) . '</dd>'; }
        echo '</div><div><dt>' . esc_html__('Origin date/time', 'anything-goes-bbs') . '</dt><dd>' . esc_html($origin_time) . '</dd></div>';
        if ($admin) { echo '<div><dt>' . esc_html__('Delivery', 'anything-goes-bbs') . '</dt><dd>' . esc_html($message->recipient_status) . '</dd></div>'; }
        echo '</dl>';
        if ($message->is_unverified) { echo '<p class="cm-fido-message-warning">' . esc_html__('The BinkP session or the FTN packet password could not be verified. Review this message before acting on it.', 'anything-goes-bbs') . '</p>'; }
        CM_FIDO_ANSI_Web::body((string) $message->body, $message->ansi_source ?? null);
        echo '</article>';
        if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
        $reply_url = add_query_arg('reply_to', (int) $message->id, CM_FIDO_BBS_URL::url('netmail/compose/'));
        $forward_url = add_query_arg('forward', (int) $message->id, CM_FIDO_BBS_URL::url('netmail/compose/'));
        echo '<div class="cm-fido-message-actions">';
        if (self::canonical_aka((string) $message->origin_address) !== null) {
            echo '<a class="cm-fido-mail-button cm-fido-mail-primary" href="' . esc_url($reply_url) . '">' . esc_html__('Reply', 'anything-goes-bbs') . '</a>';
        }
        echo '<a class="cm-fido-mail-button" href="' . esc_url($forward_url) . '">' . esc_html__('Forward', 'anything-goes-bbs') . '</a>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The form builder escapes its fields and includes a WordPress nonce.
        echo self::delete_form((int) $message->id, false);
        echo '</div>';
        if (self::canonical_aka((string) $message->origin_address) === null) {
            echo '<p class="cm-fido-message-action-note">' . esc_html__('Reply is unavailable because the original message did not include a usable FTN address.', 'anything-goes-bbs') . '</p>';
        }
    }

    /** Render an outgoing message within its sender/admin access boundary. */
    private static function render_outgoing_message($message): void
    {
        if (!$message) { self::not_found(); return; }
        $admin = current_user_can('manage_options');
        $recipient_address = (string) ($message->recipient_address ?? '');
        $next_hop_address = (string) ($message->next_hop_address ?: $message->remote_address);
        $timestamp = $message->status === 'sent' && $message->sent_at
            ? (string) $message->sent_at
            : (string) $message->created_at;
        $date_label = $message->status === 'sent' ? __('Sent', 'anything-goes-bbs') : __('Created', 'anything-goes-bbs');
        $delivery_label = (string) ($message->delivery_mode ?? 'normal') === 'crash_direct'
            ? __('Crash / Direct', 'anything-goes-bbs')
            : __('Routed', 'anything-goes-bbs');
        $date = get_date_from_gmt($timestamp, get_option('date_format') . ' ' . get_option('time_format'));
        echo '<a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/')) . '"><span aria-hidden="true">←</span> ' . esc_html__('Back to inbox', 'anything-goes-bbs') . '</a>';
        echo '<article class="cm-fido-message-card">';
        $display_subject = self::display_outgoing_subject((string) $message->subject);
        echo '<header class="cm-fido-message-header"><div><p class="cm-fido-message-eyebrow">' . esc_html__('Outgoing netmail', 'anything-goes-bbs') . '</p><h1>' . esc_html($display_subject !== '' ? $display_subject : __('(no subject)', 'anything-goes-bbs')) . '</h1></div>';
        echo '<span class="cm-fido-mail-badge cm-fido-outbox-status-' . esc_attr(sanitize_html_class((string) $message->status)) . '">' . esc_html(ucfirst(str_replace('_', ' ', (string) $message->status))) . '</span></header>';
        echo '<dl class="cm-fido-message-meta">';
        echo '<div><dt>' . esc_html__('From', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->from_name) . '</dd>';
        if ($admin) {
            $sender = get_userdata((int) $message->sender_user_id);
            if ($sender) { echo '<dd class="cm-fido-message-address">' . esc_html($sender->display_name . ' (' . $sender->user_login . ')') . '</dd>'; }
        }
        echo '</div><div><dt>' . esc_html__('To', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) $message->to_name) . '</dd><dd class="cm-fido-message-address">' . esc_html($recipient_address) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Delivery', 'anything-goes-bbs') . '</dt><dd>' . esc_html($delivery_label) . '</dd>';
        if ($next_hop_address !== '' && $next_hop_address !== $recipient_address) {
            /* translators: BinkP next-hop address. */
            echo '<dd class="cm-fido-message-address">' . esc_html(sprintf(__('BinkP next hop: %s', 'anything-goes-bbs'), $next_hop_address)) . '</dd>';
        }
        echo '</div><div><dt>' . esc_html($date_label) . '</dt><dd>' . esc_html($date) . '</dd></div></dl>';
        if ($message->last_error !== '') {
            echo '<p class="cm-fido-message-warning">' . esc_html($message->last_error) . '</p>';
        }
        CM_FIDO_ANSI_Web::body((string) $message->body, $message->ansi_source ?? null);
        echo '</article>';
    }

    /** Render a nonce-protected delete action for an authorized mailbox message. */
    private static function delete_form(int $message_id, bool $compact): string
    {
        ob_start();
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" class="cm-fido-delete-form<?php echo $compact ? ' cm-fido-delete-form-compact' : ''; ?>" onsubmit="return window.confirm('<?php echo esc_js(__('Delete this netmail message?', 'anything-goes-bbs')); ?>');">
            <input type="hidden" name="action" value="cm_fido_delete_netmail" />
            <input type="hidden" name="message_id" value="<?php echo (int) $message_id; ?>" />
            <?php wp_nonce_field('cm_fido_delete_netmail'); ?>
            <button type="submit" class="cm-fido-mail-button cm-fido-mail-danger"><?php echo esc_html__('Delete', 'anything-goes-bbs'); ?></button>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    /** Add a safe reply prefix without repeating common localized prefixes. */
    public static function reply_subject(string $subject): string
    {
        $subject = self::outbound_field($subject);
        if ($subject === '') {
            return 'Re:';
        }
        if (!preg_match('/^(?:re|aw|sv)\s*:/iu', $subject)) {
            $subject = 'Re: ' . $subject;
        }
        return self::truncate_utf8($subject, 72);
    }

    /** Add a forward prefix to the existing subject. */
    private static function forward_subject(string $subject): string
    {
        $subject = self::outbound_field($subject);
        if ($subject === '') {
            return 'Fwd:';
        }
        if (!preg_match('/^(?:fwd|fw)\s*:/iu', $subject)) {
            $subject = 'Fwd: ' . $subject;
        }
        return self::truncate_utf8($subject, 72);
    }

    /** Quote original text line-by-line without exceeding the outbound size limit. */
    public static function quote_body(string $body, string $prefix): string
    {
        $body = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $body);
        $result = $prefix;
        $lines = explode("\n", CM_FIDO_ANSI::plain($body));
        foreach ($lines as $line) {
            $quoted_line = '> ' . $line . "\n";
            $remaining = self::MAX_OUTBOUND_BODY_BYTES - strlen($result);
            $marker = "\n[Quoted text truncated]\n";
            if ($remaining < strlen($marker)) {
                break;
            }
            if (strlen($quoted_line) > $remaining) {
                $result .= self::truncate_utf8($quoted_line, $remaining - strlen($marker)) . $marker;
                break;
            }
            $result .= $quoted_line;
        }
        return $result;
    }

    private static function quoted_reply_body($message): string
    {
        $date = get_date_from_gmt($message->received_at, get_option('date_format') . ' ' . get_option('time_format'));
        /* translators: 1: message date. 2: sender name. */
        $prefix = sprintf(__('On %1$s, %2$s wrote:', 'anything-goes-bbs'), $date, $message->from_name !== '' ? $message->from_name : __('the sender', 'anything-goes-bbs')) . "\n";
        return self::quote_body((string) $message->body, $prefix);
    }

    private static function quoted_forward_body($message): string
    {
        $date = get_date_from_gmt($message->received_at, get_option('date_format') . ' ' . get_option('time_format'));
        $prefix = "---------- Forwarded netmail ----------\n" .
            /* translators: Sender name. */
            sprintf(__('From: %s', 'anything-goes-bbs'), (string) $message->from_name) . "\n" .
            /* translators: Recipient name. */
            sprintf(__('To: %s', 'anything-goes-bbs'), (string) $message->to_name) . "\n" .
            /* translators: Message date. */
            sprintf(__('Date: %s', 'anything-goes-bbs'), $date) . "\n" .
            /* translators: Message subject. */
            sprintf(__('Subject: %s', 'anything-goes-bbs'), (string) $message->subject) . "\n\n";
        return self::quote_body((string) $message->body, $prefix);
    }

    private static function set_mail_notice(string $message, string $type): void
    {
        set_transient('cm_fido_mail_notice_' . get_current_user_id(), ['message' => $message, 'type' => $type], MINUTE_IN_SECONDS);
    }

    private static function redirect_to_inbox(int $outbox_page = 1, string $inbox_view = ''): void
    {
        $url = CM_FIDO_BBS_URL::url('netmail/');
        if ($inbox_view === 'all' && current_user_can('manage_options')) {
            $url = add_query_arg('cm_fido_inbox_view', 'all', $url);
        }
        if ($outbox_page > 1) {
            $url = add_query_arg('cm_fido_outbox_page', $outbox_page, $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    private static function not_found(): void
    {
        status_header(404);
        echo '<div class="cm-fido-mail-empty"><h1>' . esc_html__('Netmail message not found', 'anything-goes-bbs') . '</h1><a href="' . esc_url(CM_FIDO_BBS_URL::url('netmail/')) . '">' . esc_html__('Return to inbox', 'anything-goes-bbs') . '</a></div>';
    }
}

