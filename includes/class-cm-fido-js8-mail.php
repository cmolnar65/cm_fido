<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-group-mail.php';

/** Store guest and verified JS8 mail under the same stable message IDs. */
final class CM_FIDO_JS8_Mail
{
    private const PREFERENCE = '_cm_fido_js8_pickup';
    private const BODY_LIMIT = 160;
    private const ACK_TTL = 120;
    private const CALL = '~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D';

    public static function event(array $event, string $station, bool $retrieved = false): ?array
    {
        $params = $event['params'] ?? null;
        if (($event['type'] ?? '') !== 'RX.DIRECTED' || !is_array($params)
            || ($params['TO'] ?? null) !== $station || !preg_match(self::CALL, $station)) {
            return null;
        }
        $from = $params['FROM'] ?? null;
        $command = $params['CMD'] ?? null;
        $text = $params['TEXT'] ?? null;
        $utc = $params['UTC'] ?? null;
        if (!is_string($from) || $from === $station || !preg_match(self::CALL, $from)
            || !is_string($command) || !is_string($text) || !is_int($utc) || $utc <= 0) {
            return null;
        }
        $command = trim($command);
        if (!in_array($command, ['MSG', 'MSG TO:', 'QUERY', 'QUERY MSGS', 'QUERY MSGS?'], true)) {
            return null;
        }
        // The pinned TCP API prefixes TEXT with TO/CMD and appends the configured EOT.
        $prefix = $station . ' ' . $command;
        if (!str_starts_with($text, $prefix)
            || ($command !== 'MSG TO:' && !preg_match('/\A(?:\s|$)/', substr($text, strlen($prefix))))
            || !preg_match('/\s+♢\s*\z/u', $text, $end, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $body = trim(substr($text, strlen($prefix), $end[0][1] - strlen($prefix)));
        if (in_array($command, ['QUERY MSGS', 'QUERY MSGS?'], true) && $body === '') {
            return ['from' => $from, 'kind' => 'list'];
        }
        if ($command === 'QUERY' && preg_match('/\AMSG ([1-9][0-9]{0,18})\z/D', $body, $id)
            && (string) (int) $id[1] === $id[1]) {
            return ['from' => $from, 'kind' => 'get', 'id' => (int) $id[1]];
        }
        $recipient = $station;
        if ($command === 'MSG TO:') {
            $parts = preg_split('/\s+/', $body, 2);
            [$recipient, $body] = [$parts[0] ?? '', $parts[1] ?? ''];
        } elseif ($command !== 'MSG') {
            return null;
        }
        if (!preg_match(self::CALL, $recipient)
            || ($retrieved ? ($command !== 'MSG' || $body === '') : !self::fitsRadio($body))) {
            return null;
        }
        return ['from' => $from, 'kind' => 'store', 'to' => $recipient, 'body' => $body,
            'utc' => $utc, 'station' => $station, 'command' => $command];
    }

    public static function fitsRadio(string $body): bool
    {
        return strlen($body) <= self::BODY_LIMIT
            && preg_match('~\A[A-Z0-9 .,/?!@#$%&*()+:=<>\'"_-]+\z~D', $body) === 1
            && !preg_match('/(?:^| )\*DE\*(?: |$)/', $body);
    }

    public static function owner(string $call): int
    {
        $mapped = CM_FIDO_Packet_Users::resolve_personal_recipient($call);
        $user = (int) $mapped['user_id'];
        return $mapped['status'] === 'approved'
            && (CM_FIDO_Packet_Users::approved_sender_for_user($user)['callsign'] ?? '') === $call ? $user : 0;
    }

    /** A leading MSG TO: is local. Leave station-prefixed lines to the modem command parser. */
    public static function consoleDeposit(string $line, int $user, int $packet, int $port): ?string
    {
        if (!preg_match('/\AMSG +TO:/i', $line)) {
            return null;
        }
        preg_match('/\AMSG +TO: *(\S+) +(.+)\z/iD', $line, $parts);
        $result = self::deposit($user, $packet, $port, $parts[1] ?? '', $parts[2] ?? '');
        return is_wp_error($result) ? $result->get_error_message() : $result;
    }

    /** Write directly to the existing JS8 inbox. Never create an outbox, ACK or modem job. */
    public static function deposit(int $user, int $packet, int $port, string $to, string $body, string $subject = 'JS8 message', string $route = '')
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$user,'JS8',$port,null,$packet)) return new WP_Error('mail_policy','JS8 sending disabled.');
        $web = $port === 0;
        $available = CM_FIDO_JS8_Received::ports();
        $ports = array_filter($available, static fn(array $card): bool => !empty($card['js8_mail']));
        if ($web && $available) {
            // When mail is disabled, retain a real port for the rejection log only.
            $port = min(array_keys($ports ?: $available));
        }
        $now = time();
        $station = CM_FIDO_JS8_Queries::station();
        $sender = $web ? ($user ? CM_FIDO_Packet_Users::approved_sender_for_user($user)
            : CM_FIDO_Terminal_Callers::packetSender($packet)) : null;
        $from = $web ? (string) ($sender['callsign'] ?? '') : CM_FIDO_JS8_Queries::operator($user, $packet);
        $to = strtoupper(trim($to, ' '));
        $body = strtoupper(trim($body, ' '));
        $trace = ['origin'=>$web ? 'web-js8-pickup' : 'console-js8-pickup', 'from'=>$from,
            'local'=>$station, 'to'=>$to, 'command'=>'MSG TO:', 'trace_id'=>wp_generate_uuid4()];
        $general = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!preg_match(self::CALL, $from) || ($web && !$sender) || (!$web && $from !== $station) || !(class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('js8',$user,$packet,$web ? !empty($sender['profile']->permit_email) : null) : (!$web || !empty($sender['profile']->permit_email)))) {
            $error = new WP_Error('js8_permission', __('You are not authorized to store JS8 mail.', 'anything-goes-bbs'));
        } elseif (empty($general['enable_packet_mail']) || !isset($ports[$port]) || !preg_match(self::CALL, $station)) {
            $error = new WP_Error('js8_disabled', __('JS8 Mail and RF Pickup is unavailable. Nothing was sent.', 'anything-goes-bbs'));
        } elseif (trim($route) !== '' || !preg_match(self::CALL, $to) || $subject === '' || strlen($subject) > 255 || !self::fitsRadio($body)) {
            $error = new WP_Error('js8_input', __('Use a base callsign, no Packet route and 1–160 JS8 characters on one line. Console: MSG TO:CALLSIGN MESSAGE', 'anything-goes-bbs'));
        } else {
            $card = $ports[$port];
            $event = ['station'=>$station, 'from'=>$from, 'to'=>$to, 'body'=>$body, 'subject'=>$subject,
                'command'=>'MSG TO:', 'utc'=>(int) (microtime(true) * 1000), 'deposit_id'=>$trace['trace_id']];
            $id = self::store($event, $port, false, max(1, min(30, (int) ($card['js8_guest_days'] ?? 7))),
                max(1, min(100, (int) ($card['js8_guest_limit'] ?? 20))), $now, 0, $diagnostic);
            CM_FIDO_JS8_Message_Log::write($port, 'EVENT', 'mail.local', $now, $trace + $diagnostic + ['text'=>$body]);
            if ($id > 0) {
                /* translators: 1: recipient callsign, 2: stored message ID. */
                return sprintf(__('Stored locally for JS8 pickup by %1$s. Message ID %2$d. No transmission or Packet forwarding.', 'anything-goes-bbs'), $to, $id);
            }
            return new WP_Error('js8_storage', __('JS8 storage failed. Check the guest limit and mailbox log. Nothing was sent.', 'anything-goes-bbs'));
        }
        CM_FIDO_JS8_Message_Log::write($port, 'EVENT', 'mail.local', $now, $trace + ['reason'=>$error->get_error_code(), 'status'=>'rejected']);
        return $error;
    }

    public static function store(array $event, int $port, bool $ack, int $guestDays, int $guestLimit, int $now, int $retrievalOwner = 0, ?array &$diagnostic = null): int
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $recipient = $event['to'];
        $user = self::owner($recipient);
        $packet = !$user && class_exists('CM_FIDO_BPQ_Import')
            ? (int)(CM_FIDO_Packet_Users::packetRecipient($recipient)['packet_id'] ?? 0) : 0;
        $wantDiagnostic = func_num_args() >= 8;
        $diagnostic = ['recipient'=>$recipient, 'recipient_user_id'=>$user, 'recipient_packet_id'=>$packet, 'status'=>($user || $packet) ? 'approved' : 'guest'];
        if ($retrievalOwner > 0 && $user !== $retrievalOwner) {
            $diagnostic['reason'] = 'retrieval_owner_mismatch';
            return 0;
        }
        // The web, terminal and RF workers can now admit guests concurrently.
        if (!$user && !$packet) {
            $lock = 'cm_js8_' . hash('sha224', $table . ':' . $recipient);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize the live guest count and insert across connections.
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== 1) {
                $diagnostic['reason'] = 'guest_busy';
                return 0;
            }
        }
        try {
            return self::insertMail($event, $port, $ack, $guestDays, $guestLimit, $now, $retrievalOwner, $diagnostic, $wantDiagnostic);
        } finally {
            if (isset($lock)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this connection's guest admission lock.
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    private static function insertMail(array $event, int $port, bool $ack, int $guestDays, int $guestLimit, int $now, int $retrievalOwner, array &$diagnostic, bool $wantDiagnostic): int
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        $recipient = $event['to'];
        $user = $diagnostic['recipient_user_id'];
        $packet = $diagnostic['recipient_packet_id'];
        $owned = $user || $packet;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        if (!$owned && class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('guest_store',0,'JS8',$port)) {
            $diagnostic['reason']='guest_storage_disabled';
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the live unexpired guest queue before applying the mailbox limit.
        $guestCount = !$owned ? $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE message_type='G' AND recipient_callsign=%s AND js8_guest_until >= %s",
            $table, $recipient, gmdate('Y-m-d H:i:s', $now)
        )) : 0;
        if ($guestCount === null || (int) $guestCount >= $guestLimit) {
            $diagnostic['reason'] = 'guest_limit';
            return 0;
        }
        $bid = 'JS8-' . hash('sha224', serialize([$event['station'], $event['from'], $recipient,
            $event['deposit_id'] ?? $event['command'], $event['body'], $event['utc']]));
        if (isset($event['group'])) {
            // The unique BID handles concurrent copies. Also check yesterday across the UTC boundary.
            $day = intdiv($now, 86400);
            $identity = [$event['group'], $event['from'], $user ?: 'packet:'.$packet, preg_replace('/ +/', ' ', $event['body'])];
            $bid = 'JS8GRP-' . hash('sha224', serialize([$identity, $day]));
            $previous = 'JS8GRP-' . hash('sha224', serialize([$identity, $day - 1]));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live indexed duplicate check across ports.
            $recent = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE bid_key=%s AND received_at>%s',
                $table, $previous, gmdate('Y-m-d H:i:s', $now - 86400)));
            if ($recent === null || (int)$recent !== 0) {
                $diagnostic['reason'] = $recent === null ? 'database_read_failed' : 'duplicate';
                return 0;
            }
        }
        $diagnostic['bid'] = $bid;
        $date = gmdate('Y-m-d H:i:s', $now);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $written = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (bid_key,message_type,from_field,to_field,subject,message_date,raw_headers,raw_message,
             at_route,source_bbs,recipient_user_id,recipient_packet_id,recipient_callsign,recipient_status,state,received_at,processed_at,js8_port,js8_ack,js8_guest_until)
             VALUES (%s,%s,%s,%s,%s,%s,'',%s,%s,%s,NULLIF(%d,0),NULLIF(%d,0),%s,%s,%s,%s,%s,%d,%d,NULLIF(%s,''))
             ON DUPLICATE KEY UPDATE id=id",
            $table, $bid, $owned ? 'P' : 'G', $event['from'], $recipient, $event['subject'] ?? 'JS8 message',
            gmdate('Y-m-d H:i:s', intdiv($event['utc'], 1000)), "\r\n\r\n" . $event['body'],
            $event['station'], $event['from'], $user, $packet, $recipient, $owned ? 'approved' : 'js8_guest',
            $owned ? 'delivered_local' : 'js8_guest', $date, $date, $port, (int) $ack,
            $owned ? '' : gmdate('Y-m-d H:i:s', $now + $guestDays * 86400)
        ));
        if ($written === false) {
            $diagnostic['reason'] = 'database_write_failed';
            return 0;
        }
        $diagnostic['reason'] = $written === 1 ? 'stored' : 'duplicate';
        $diagnostic['ack_pending'] = $written === 1 && $ack ? 'yes' : 'not_newly_queued';
        $diagnostic['mail_id'] = (int) $wpdb->insert_id;
        if ($written === 1 || $retrievalOwner === 0) {
            $originalId = (int) $wpdb->insert_id;
            if ($wantDiagnostic && $written !== 1 && $originalId === 0) {
                try {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Correlate an existing duplicate with its live mailbox row; never change the delivery/ACK result.
                    $diagnostic['mail_id'] = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE bid_key=%s', $table, $bid));
                } catch (Throwable $error) {
                    // A failed diagnostic lookup must not change the existing storage result.
                }
            }
            return $originalId;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE bid_key=%s AND recipient_user_id=%d AND recipient_status='approved' AND message_type='P'",
            $table, $bid, $retrievalOwner
        ));
        $diagnostic['mail_id'] = $existing;
        return $existing;
    }

    private static function promote(string $call, int $user, int $now): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET message_type='P',recipient_user_id=%d,recipient_status='approved',state='delivered_local',js8_guest_until=NULL
             WHERE message_type='G' AND recipient_callsign=%s AND js8_guest_until >= %s",
            CM_FIDO_Packet_Bulletins::deferred_table(), $user, $call, gmdate('Y-m-d H:i:s', $now)
        ));
    }

    public static function maintain(int $now): void
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE message_type='G' AND js8_guest_until < %s LIMIT 200",
            $table, gmdate('Y-m-d H:i:s', $now)));
        // Scan only guest recipients with an active packet callsign claim.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $calls = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT guest.recipient_callsign FROM %i guest JOIN %i claim
             ON claim.callsign_key=guest.recipient_callsign AND claim.claim_status='active'
             WHERE guest.message_type='G'",
            $table, $wpdb->prefix . 'cm_fido_packet_callsigns'
        ));
        foreach ((array) $calls as $call) {
            $user = self::owner($call);
            if ($user > 0) {
                self::promote($call, $user, $now);
            }
        }
    }

    public static function queuedAcks(int $port, string $station, int $now): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live pending ACK metadata only.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT received_at FROM %i WHERE js8_port=%d AND at_route=%s AND js8_ack=1 AND received_at >= %s ORDER BY id',
            CM_FIDO_Packet_Bulletins::deferred_table(), $port, $station, gmdate('Y-m-d H:i:s', $now - self::ACK_TTL)
        ));
        $pending = [];
        foreach ($rows ?? [] as $row) {
            if (isset($row->received_at) && ($time = strtotime($row->received_at . ' UTC'))) {
                $pending[] = ['type'=>'mail ACK', 'time'=>$time, 'expires'=>$time + self::ACK_TTL];
            }
        }
        return $pending;
    }

    public static function pendingAck(int $port, string $station, int $now, string $sender = ''): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE js8_port=%d AND at_route=%s AND js8_ack=1 AND received_at >= %s AND (%s='' OR from_field=%s) ORDER BY id LIMIT 1",
            CM_FIDO_Packet_Bulletins::deferred_table(), $port, $station, gmdate('Y-m-d H:i:s', $now - self::ACK_TTL), $sender, $sender
        ));
    }

    /** Claim before the socket write, which may fail after JS8Call receives it. */
    public static function claimAck(int $id, int $port, string $station, int $now): string
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $from = $wpdb->get_var($wpdb->prepare('SELECT from_field FROM %i WHERE id=%d AND js8_port=%d',
            $table, $id, $port));
        if (!is_string($from) || !preg_match(self::CALL, $from)) {
            return '';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $claimed = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET js8_ack=2 WHERE id=%d AND js8_port=%d AND at_route=%s AND js8_ack=1 AND received_at >= %s',
            $table, $id, $port, $station, gmdate('Y-m-d H:i:s', $now - self::ACK_TTL)
        ));
        return $claimed === 1 ? $from . ' ACK' : '';
    }

    public static function query(array $job, int $now, int $port = 0): string
    {
        $call = $job['from'];
        [$user, $mode, $internet, $read] = self::pickupContext($call, $now, $port);
        if ($mode === 'off') {
            return $call . ' NO';
        }
        if ($job['kind'] === 'list') {
            $summary = self::summary($user, $call, $mode, $now, 0, $internet);
            return self::offer($call, (int) ($summary->first_id ?? 0), (int) ($summary->total ?? 0));
        }

        $row = self::message($user, $call, $mode, $now, (int) $job['id'], $internet, $read);
        if (!$row) {
            return $call . ' NO';
        }
        $body = strtoupper(trim((string) preg_replace('/[\t\r\n]+/', ' ',
            CM_FIDO_Packet_Users::personal_message_body((string) $row->raw_message))));
        if (!self::fitsRadio($body)) {
            // A hostname survives JS8 uppercase conversion. The inbox requires login.
            $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            return $call . ' MSG LONG MESSAGE HTTPS://' . strtoupper($host) . '/ OPEN PERSONAL MAIL';
        }
        $from = preg_match(self::CALL, (string) $row->from_field) ? ' FROM ' . $row->from_field : '';
        $next = self::summary($user, $call, $mode, $now, (int) $job['id'], $internet);
        $ahead = self::offer('', (int) ($next->first_id ?? 0), (int) ($next->total ?? 0));
        return $call . ' MSG ' . $body . $from . ($ahead === ' NO' ? '' : ' NEXT' . substr($ahead, 4));
    }

    /** Reuse QUERY MSGS eligibility, including guest promotion and fresh pickup preferences. */
    private static function pickupContext(string $call, int $now, int $port): array
    {
        $user = self::owner($call);
        $mode = 'js8';
        if ($user > 0) {
            self::promote($call, $user, $now);
            $mode = self::preference($user);
        }
        if (!class_exists('CM_FIDO_Mail_Policy')) return [$user,$mode,false,true];
        $s = CM_FIDO_Mail_Policy::settings();
        $allowed = static fn(string $rule): bool => CM_FIDO_Mail_Policy::allows($rule,$user,'JS8',$port,$s);
        if (!$allowed('pickup') || (!$user && !$allowed('guest_pickup')) || !$allowed('receive')) $mode='off';
        return [$user,$mode,$allowed('internet_rf'),$allowed('read_pickup')];
    }

    /** Offer only the oldest eligible waiting ID, without marking it read or claiming it. */
    public static function heartbeatOfferId(string $call, int $now, int $port = 0): int
    {
        if (!preg_match(self::CALL, $call)) {
            return 0;
        }
        [$user, $mode, $internet, $read] = self::pickupContext($call, $now, $port);
        if ($mode === 'off') {
            return 0;
        }
        $summary = self::summary($user, $call, $mode, $now, 0, $internet);
        return max(0, (int) ($summary->first_id ?? 0));
    }

    /** Keep recipient, pickup mode, and personal read/deleted flags inside prepared SQL. */
    private static function summary(int $user, string $call, string $mode, int $now, int $after, bool $internet): ?object
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        if ($user === 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
            return $wpdb->get_row($wpdb->prepare(
                "SELECT MIN(id) AS first_id, COUNT(*) AS total FROM %i
                 WHERE message_type='G' AND recipient_callsign=%s AND js8_guest_until >= %s AND id>%d",
                $table, $call, gmdate('Y-m-d H:i:s', $now), $after
            ));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT MIN(mail.id) AS first_id, COUNT(*) AS total FROM %i AS mail
             WHERE mail.message_type='P' AND mail.recipient_user_id=%d AND mail.recipient_status='approved'
             AND LEFT(mail.bid_key,7)<>'JS8GRP-' AND (%d=0 OR mail.js8_port>0) AND mail.id>%d
             AND (%d=1 OR SUBSTR(mail.bid_key,1,4)<>'ISP-')
             AND NOT EXISTS (SELECT 1 FROM %i AS mailbox_state WHERE mailbox_state.user_id=%d
                AND mailbox_state.meta_key IN (CONCAT(%s, mail.id), CONCAT(%s, mail.id)))",
            $table, $user, (int) ($mode === 'js8'), $after, (int)$internet, $wpdb->usermeta, $user,
            '_cm_fido_personal_deleted_', '_cm_fido_personal_read_'
        ));
    }

    private static function message(int $user, string $call, string $mode, int $now, int $id, bool $internet, bool $read): ?object
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::deferred_table();
        if ($user === 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
            return $wpdb->get_row($wpdb->prepare(
                "SELECT raw_message,from_field FROM %i
                 WHERE message_type='G' AND recipient_callsign=%s AND js8_guest_until >= %s AND id=%d",
                $table, $call, gmdate('Y-m-d H:i:s', $now), $id
            ));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT mail.raw_message,mail.from_field FROM %i AS mail
             WHERE mail.message_type='P' AND mail.recipient_user_id=%d AND mail.recipient_status='approved'
             AND LEFT(mail.bid_key,7)<>'JS8GRP-' AND (%d=0 OR mail.js8_port>0) AND mail.id=%d
             AND (%d=1 OR SUBSTR(mail.bid_key,1,4)<>'ISP-')
             AND NOT EXISTS (SELECT 1 FROM %i AS mailbox_state WHERE mailbox_state.user_id=%d
                AND (mailbox_state.meta_key=CONCAT(%s, mail.id)
                     OR (%d=0 AND mailbox_state.meta_key=CONCAT(%s, mail.id))))",
            $table, $user, (int) ($mode === 'js8'), $id, (int)$internet, $wpdb->usermeta, $user, '_cm_fido_personal_deleted_', (int)$read, '_cm_fido_personal_read_'
        ));
    }

    private static function offer(string $call, int $id, int $total): string
    {
        return $id > 0 ? $call . ' YES MSG ID ' . $id . ($total > 1 ? ' +' . ($total - 1) : '') : $call . ' NO';
    }

    private static function preference(int $user): string
    {
        global $wpdb;
        // Read across processes so disabled pickup takes effect in the running worker.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live cross-process mail and pickup state; caching could expose stale permission, read/deleted, guest or ACK state.
        $value = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id LIMIT 1',
            $wpdb->usermeta, $user, self::PREFERENCE));
        return in_array($value, ['all', 'off'], true) ? $value : 'js8';
    }

    private static function modes(): array
    {
        return ['js8' => __('JS8-origin messages only', 'anything-goes-bbs'),
            'all' => __('All eligible Personal Messages', 'anything-goes-bbs'),
            'off' => __('Off', 'anything-goes-bbs')];
    }

    public static function terminalPreference(int $user, string $value): string
    {
        if (!CM_FIDO_Packet_Users::approved_sender_for_user($user)) {
            return 'Sign in as a verified linked packet user.';
        }
        $mode = strtolower(trim($value));
        if ($mode !== '') {
            if (!isset(self::modes()[$mode])) {
                return 'Use JS8 PICKUP JS8, ALL, or OFF.';
            }
            update_user_meta($user, self::PREFERENCE, $mode);
        }
        return 'JS8 RF pickup: ' . self::modes()[self::preference($user)];
    }

    public static function renderPreference(int $user): void
    {
        CM_FIDO_JS8_Group_Mail::render($user);
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="cm_fido_js8_pickup">';
        wp_nonce_field('cm_fido_js8_pickup');
        echo '<label>' . esc_html__('JS8 RF pickup', 'anything-goes-bbs') . ' <select name="pickup">';
        $mode = self::preference($user);
        foreach (self::modes() as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($mode, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label> <button type="submit">' . esc_html__('Save', 'anything-goes-bbs') . '</button>';
        echo '<p>' . esc_html__('RF callsigns can be impersonated. All eligible Personal Messages can include short messages received outside JS8.', 'anything-goes-bbs') . '</p></form>';
    }

    public static function webPreference(): void
    {
        check_admin_referer('cm_fido_js8_pickup');
        $mode = isset($_POST['pickup']) && is_string($_POST['pickup']) ? sanitize_key(wp_unslash($_POST['pickup'])) : '';
        $user = get_current_user_id();
        if (isset($_POST['group_mail']) && is_string($_POST['group_mail'])) {
            CM_FIDO_JS8_Group_Mail::preference($user, sanitize_text_field(wp_unslash($_POST['group_mail'])));
        } elseif (isset(self::modes()[$mode]) && CM_FIDO_Packet_Users::approved_sender_for_user($user)) {
            update_user_meta($user, self::PREFERENCE, $mode);
        }
        wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/personal/'));
        exit;
    }
}
