<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once __DIR__ . '/class-cm-fido-isp-settings.php';

final class CM_FIDO_ISP_Mail
{
    public const MAX_BYTES = 65536;
    public const MAX_ATTACHMENT_BYTES = 1048576;
    public const MAX_ATTACHMENTS = 3;
    public const MAX_WIRE = 2097152;

    /** Normalize an untrusted download name; never use it as a local path. */
    public static function filename(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name);
        return substr(trim((string) $name, ' .'), 0, 120) ?: 'attachment';
    }

    /** The database representation is bounded JSON containing base64, not filesystem paths. */
    public static function pack(array $files): ?string
    {
        if (count($files) > self::MAX_ATTACHMENTS) {
            return null;
        }
        $total = 0;
        $safe = [];
        foreach ($files as $file) {
            if (!is_string($file['name'] ?? null) || !is_string($file['data'] ?? null)) {
                return null;
            }
            $total += strlen($file['data']);
            if ($total > self::MAX_ATTACHMENT_BYTES) {
                return null;
            }
            $safe[] = ['name' => self::filename($file['name']), 'data' => base64_encode($file['data'])];
        }
        $json = json_encode($safe);
        return is_string($json) ? $json : null;
    }

    public static function unpack(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return [];
        }
        if (strlen($json) > self::MAX_WIRE) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== [] && array_keys($data) !== range(0, count($data) - 1)) || count($data) > self::MAX_ATTACHMENTS) {
            return null;
        }
        $files = [];
        foreach ($data as $file) {
            if (!is_string($file['name'] ?? null) || !is_string($file['data'] ?? null)
                || ($bytes = base64_decode($file['data'], true)) === false) {
                return null;
            }
            $files[] = ['name' => self::filename($file['name']), 'data' => $bytes];
        }
        return self::pack($files) !== null ? $files : null;
    }

    /** Caller must already have authorized this exact private message. */
    public static function attachments(object $message): array
    {
        if (!self::is_import($message) || get_option('cm_fido_isp_version') !== '3') {
            return [];
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or conditionally change current mail state shared with the delivery worker.
        $json = $wpdb->get_var($wpdb->prepare(
            'SELECT attachments FROM %i WHERE bid_key=%s AND recipient_id=%d AND recipient_packet_id=%d',
            self::receipts_table(), $message->bid_key, (int) $message->recipient_user_id, (int)($message->recipient_packet_id ?? 0)
        ));
        return self::unpack($json) ?? [];
    }

    public static function attachment_notice(object $message): string
    {
        $files = self::attachments($message);
        return $files ? "\n\n[Internet mail attachments: " . count($files) . "; download in browser Personal Mail or POP3S.]" : '';
    }

    public static function receipt_key(string $host, int $port, string $account, string $uid): string
    {
        return 'ISP-' . substr(hash('sha256', strtolower($host) . ':' . $port . "\0" . $account . "\0" . $uid), 0, 60);
    }

    public static function is_import(object $message): bool
    {
        return $message->source_bbs === 'ISP' && preg_match('/^ISP-[a-fA-F0-9]{60}$/D', $message->bid_key) === 1;
    }

    public static function address(string $value): bool
    {
        return strlen($value) <= 254 && preg_match('/^[!-~]+$/D', $value)
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function allowed(int $user, int $packet = 0): ?string
    {
        $allowed = CM_FIDO_ISP_Settings::senderCalls();
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!is_array($allowed) || !$allowed || empty($settings['enable_packet_mail'])) {
            return null;
        }
        $profile = $packet ? (CM_FIDO_Terminal_Callers::packetSender($packet)['profile'] ?? null) : CM_FIDO_Packet_Users::terminal_profile($user);
        return $profile && (class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('internet',$user,$packet,!empty($profile->permit_email)) : !empty($profile->permit_email)) && in_array($profile->callsign, $allowed, true)
            ? $profile->callsign : null;
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_isp_outbox';
    }

    public static function receipts_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_isp_receipts';
    }

    public static function install(): void
    {
        if (CM_FIDO_Schema::current('cm_fido_isp_version', '3')) {
            return;
        }
        global $wpdb;
        $previous = get_option('cm_fido_isp_version');
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $outbox = self::table();
        $receipts = self::receipts_table();
        $collate = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$outbox} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            packet_id bigint unsigned NOT NULL DEFAULT 0,
            user_id bigint unsigned NOT NULL,
            callsign varchar(16) NOT NULL,
            recipient varchar(254) NOT NULL,
            subject varchar(255) NOT NULL,
            body longtext NOT NULL,
            attachments longtext NULL,
            state varchar(12) NOT NULL DEFAULT 'queued',
            attempts smallint unsigned NOT NULL DEFAULT 0,
            next_attempt bigint unsigned NOT NULL,
            created_at bigint unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY due (state,next_attempt,id),
            KEY by_user (user_id,created_at)
        ) {$collate};", 'cm_fido_isp_version', '3')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$receipts} (
            bid_key varchar(64) NOT NULL,
            recipient_packet_id bigint unsigned NOT NULL DEFAULT 0,
            recipient_id bigint unsigned NOT NULL DEFAULT 0,
            attachments longtext NULL,
            retry_after bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (bid_key)
        ) {$collate};", 'cm_fido_isp_version', '3')) {
            return;
        }
        foreach ([$outbox, $receipts] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }
        }
        // Version 1 recorded attachments and all other unsupported messages as owner zero.
        // Reconsider those retained upstream once using the expanded decoder; successful receipts are untouched.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or conditionally change current mail state shared with the delivery worker.
        if ($previous === '1' && $wpdb->query($wpdb->prepare(
            'UPDATE %i SET retry_after=1 WHERE recipient_id=0 AND retry_after=0', $receipts
        )) === false) {
            return;
        }
        CM_FIDO_Schema::mark('cm_fido_isp_version', '3');
    }

    public static function recent(int $user): array
    {
        global $wpdb;
        if (!in_array(get_option('cm_fido_isp_version'), ['1', '2', '3'], true)) {
            return [];
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT recipient,subject,state,created_at FROM %i WHERE user_id=%d ORDER BY id DESC LIMIT 10", $table, $user
        ));
    }

    public static function queue(int $user, string $recipient, string $subject, string $body, array $files = [], int $packet = 0)
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$user,'Internet',0,null,$packet)) return new WP_Error('mail_policy','Internet mail sending disabled.');
        global $wpdb;
        $call = self::allowed($user, $packet);
        if ($call === null || !self::address($recipient)) {
            return new WP_Error('isp_forbidden', __('ISP mail is unavailable for this sender or address.', 'anything-goes-bbs'));
        }
        if (trim($subject) === '' || strlen($subject) > 255 || trim($body) === '' || strlen($body) > self::MAX_BYTES
            || preg_match('/[\x00-\x1f\x7f]/', $subject) || str_contains($body, "\0") || !preg_match('//u', $subject . $body)) {
            return new WP_Error('isp_content', __('ISP mail requires a valid subject and a plain-text body of up to 64 KiB.', 'anything-goes-bbs'));
        }
        $attachments = self::pack($files);
        if ($attachments === null) {
            return new WP_Error('isp_attachments', __('ISP mail supports up to three attachments totaling 1 MiB.', 'anything-goes-bbs'));
        }
        self::install();
        if (get_option('cm_fido_isp_version') !== '3') {
            return new WP_Error('isp_schema', __('ISP mail tables are not ready.', 'anything-goes-bbs'));
        }
        $table = self::table();
        $now = time();
        $lock = 'cm_isp_submit_' . substr(hash('sha256', $table . ':' . ($user ?: 'packet:'.$packet)), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)', $lock)) !== 1) {
            return new WP_Error('isp_busy', __('The ISP queue is busy. Try again shortly.', 'anything-goes-bbs'));
        }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE user_id=%d AND packet_id=%d AND created_at >= %d",
                $table, $user, $packet, $now - HOUR_IN_SECONDS));
            if ($count === null) {
                return new WP_Error('isp_queue', __('Could not access the ISP mail queue.', 'anything-goes-bbs'));
            }
            if ((int) $count >= 20) {
                return new WP_Error('isp_rate', __('ISP submission limit reached. Try again later.', 'anything-goes-bbs'));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->insert($table, ['user_id' => $user, 'packet_id' => $packet, 'callsign' => $call, 'recipient' => $recipient,
                'subject' => $subject, 'body' => $body, 'attachments' => $attachments, 'next_attempt' => $now, 'created_at' => $now]) !== 1) {
                return new WP_Error('isp_queue', __('Could not queue ISP mail.', 'anything-goes-bbs'));
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return __('Queued for ISP mail delivery.', 'anything-goes-bbs');
    }

    public static function import(string $bid, array $recipient, string $from, string $subject, string $body): bool
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        // The durable mailbox BID makes a repeat POP3 delivery idempotent.
        $now = gmdate('Y-m-d H:i:s');
        $date = gmdate('d M y H:i:s') . ' UTC';
        $headers = "MID: {$bid}\r\nTO: {$recipient['callsign']}\r\nFROM: {$from}\r\nSUBJECT: {$subject}\r\nDATE: {$date}\r\nTYPE: PRIVATE";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (bid_key,message_type,from_field,to_field,subject,message_date,raw_headers,raw_message,
              source_bbs,recipient_user_id,recipient_packet_id,recipient_callsign,recipient_status,state,received_at,processed_at)
             VALUES (%s,'P',%s,%s,%s,%s,%s,%s,'ISP',NULLIF(%d,0),NULLIF(%d,0),%s,'approved','delivered_local',%s,%s)
             ON DUPLICATE KEY UPDATE id=id",
            $table, $bid, strlen($from) <= 128 ? $from : 'ISP', $recipient['callsign'], $subject, $date, $headers, $headers . "\r\n\r\n" . $body, $recipient['user_id'], $recipient['packet_id'] ?? 0, $recipient['callsign'], $now, $now
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $result !== false && (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE bid_key=%s AND source_bbs='ISP' AND message_type='P'
              AND COALESCE(recipient_user_id,0)=%d AND COALESCE(recipient_packet_id,0)=%d",
              $table, $bid, $recipient['user_id'], $recipient['packet_id'] ?? 0
        )) === 1;
    }
}
