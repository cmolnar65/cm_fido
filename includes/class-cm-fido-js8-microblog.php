<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-js8-groups.php';
require_once __DIR__ . '/class-cm-fido-js8-repost.php';

/** Ham-microblog adapter; the existing bulletin table is authoritative. */
final class CM_FIDO_JS8_Microblog
{
    public const OPTION = 'cm_fido_js8_microblog_receive';
    public const AREA = 'MICROBLOG';
    public const GROUP = '@BLOG';
    private const CALL = '~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D';
    private const DIGITS = '1234567890';
    private const LETTERS = 'ABCDEFGHIJ';
    private const MAX_BODY = 1024;

    public static function group(string $value): ?string
    {
        $group = strtoupper(trim($value));
        return CM_FIDO_JS8_Groups::subscribable($group) ? $group : null;
    }

    public static function encodeTime(int $time): ?string
    {
        $digits = (string) $time;
        return preg_match('/\A[1-9][0-9]{9}\z/D', $digits) ? strtr($digits, self::DIGITS, self::LETTERS) : null;
    }

    public static function decodeTime(string $code, int $now): ?int
    {
        if (!preg_match('/\A[A-I][A-J]{9}\z/D', $code)) {
            return null;
        }
        $digits = strtr($code, self::LETTERS, self::DIGITS);
        $epoch = (int) $digits;
        return (string) $epoch === $digits && $epoch <= $now + 300 ? $epoch : null;
    }

    private static function validBody(string $body): bool
    {
        return $body !== '' && strlen($body) <= self::MAX_BODY && !str_contains($body, '..')
            && preg_match('/\A[\x20-\x7e]+\z/D', $body) === 1;
    }

    /** Compatible payload formatter for publishing and replies. */
    public static function encodePost(string $author, string $sender, int $time, string $body): ?string
    {
        $code = self::encodeTime($time);
        if ($code === null || !preg_match(self::CALL, $author) || !preg_match(self::CALL, $sender)
            || !self::validBody($body) || trim($body) !== $body) {
            return null;
        }
        return 'POST ' . ($sender === $author ? '' : $author . ' ') . $code . ' ' . $body;
    }

    /** Parse only complete free-text POST envelopes, never POST? or partial activity. */
    public static function event(array $event, string $group, string $local, int $now): ?array
    {
        $p = $event['params'] ?? null;
        if (!in_array($event['type'] ?? '', ['RX.DIRECTED','JS8MODEM.COMPLETE_TEXT'], true) || !is_array($p) || self::group($group) !== $group
            || !preg_match(self::CALL, $local)) {
            return null;
        }
        $from = $p['FROM'] ?? null;
        $to = $p['TO'] ?? null;
        $text = $p['TEXT'] ?? null;
        if (!is_string($from) || !preg_match(self::CALL, $from) || $from === $local
            || ($to !== $group && $to !== $local) || !is_string($text)
            || !is_string($p['CMD'] ?? null) || !in_array(trim($p['CMD']), ['', 'POST'], true)
            || strlen($text) > self::MAX_BODY + 128) {
            return null;
        }
        // The pinned JS8Call TCP format prefixes the destination and appends its EOT marker.
        $prefix = preg_quote($to, '~');
        if (!preg_match('~\A' . $prefix . ' +POST +([^♢]+?) +♢ *\z~uD', $text, $match)) {
            return null;
        }
        $payload = $match[1];
        if (str_contains($payload, '..') || preg_match('/[^\x20-\x7e]/', $payload)) {
            return null;
        }
        // The reference emits extra spaces in directed third-party replies.
        if (preg_match('/\A([A-J]{10}) +(.+)\z/D', $payload, $parts)) {
            $author = $from;
            [, $code, $body] = $parts;
        } elseif (preg_match('/\A([^ ]+) +([A-J]{10}) +(.+)\z/D', $payload, $parts)) {
            [, $author, $code, $body] = $parts;
        } else {
            return null;
        }
        $time = self::decodeTime($code, $now);
        $body = trim($body);
        if ($time === null || !preg_match(self::CALL, $author) || !self::validBody($body)) {
            return null;
        }
        $dial = $p['DIAL'] ?? null;
        $offset = $p['OFFSET'] ?? null;
        $frequency = $p['FREQ'] ?? null;
        return ['author'=>$author, 'sender'=>$from, 'destination'=>$to, 'group'=>$group, 'time'=>$time, 'code'=>$code,
            'body'=>$body, 'dial'=>is_int($dial) && $dial > 0 ? $dial : null,
            'offset'=>is_int($offset) && $offset >= 0 && $offset <= 10000 ? $offset : null,
            'frequency'=>is_int($frequency) && $frequency > 0 ? $frequency : null];
    }

    /** Original author and original timestamp identify a post across ports, bands and relays. */
    public static function bid(array $post): string
    {
        return 'JS8BLOG-' . hash('sha224', $post['author'] . ':' . $post['time']);
    }

    /** Called by the authorized settings handler; never create an area in response to RF. */
    public static function ensureArea(): bool
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $now = gmdate('Y-m-d H:i:s');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned area registry; INSERT IGNORE preserves existing area settings and numbering.
        $created = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (area_tag,display_name,enabled,js8_enabled,next_message_number,created_at,updated_at) VALUES (%s,%s,1,0,1,%s,%s)',
            $areas, self::AREA, __('Microblog Posts', 'anything-goes-bbs'), $now, $now
        ));
        if ($created === false) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the dedicated area is enabled; do not override an existing disabled area.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE area_tag=%s AND enabled=1', $areas, self::AREA)) > 0;
    }

    public const MAX_LOCAL_BODY = 120;
    private const LOCAL_MARK = '@LOCALBLOG';

    public static function enabled(): bool
    {
        return get_option(self::OPTION, '0') === '1';
    }

    /** The bulletin area number is the caller-facing post ID. */
    public static function rows(int $reader, string $author = '', bool $unread = false, int $number = 0, bool $local = false): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current bulletin rows and per-caller read markers; all selectors are prepared.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT b.*, r.bulletin_id IS NULL AS unread FROM %i b JOIN %i a ON a.id=b.area_id
             LEFT JOIN %i r ON r.bulletin_id=b.id AND r.user_id=%d
             WHERE a.area_tag=%s AND a.enabled=1 AND b.bid_key LIKE %s AND b.raw_headers LIKE %s
             AND (%s=\'\' OR b.from_field=%s) AND (%d=0 OR r.bulletin_id IS NULL)
             AND (%d=0 OR b.message_number=%d) AND (%d=0 OR b.source_map_peer=%s)
             ORDER BY b.message_date_utc DESC,b.message_number DESC LIMIT 30',
            CM_FIDO_Packet_Bulletins::bulletins_table(), CM_FIDO_Packet_Bulletins::areas_table(),
            CM_FIDO_Packet_Bulletins::bulletin_reads_table(), $reader, self::AREA, 'JS8BLOG-%', '%X-JS8-Microblog: POST%',
            $author, $author, (int)$unread, $number, $number, (int)$local, self::LOCAL_MARK
        ));
        return array_values(array_filter($rows, static function ($row): bool {
            $time = strtotime($row->message_date_utc . ' UTC');
            return $time !== false && preg_match(self::CALL, $row->from_field)
                && preg_match(self::CALL, $row->source_bbs) && self::validBody($row->body)
                && $row->bid_key === self::bid(['author'=>$row->from_field,'time'=>$time])
                && in_array($row->source_map_peer, ['', self::LOCAL_MARK], true);
        }));
    }

    public static function held(int $port): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the sysop hold across persistent worker processes without stale option-cache values.
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options, 'cm_fido_js8_blog_hold_' . $port)) === '1';
    }

    public static function hold(int $user, int $port, bool $hold): bool
    {
        if (!user_can($user, 'manage_options') || !isset(CM_FIDO_JS8_Received::ports()[$port])) {
            return false;
        }
        $key = 'cm_fido_js8_blog_hold_' . $port;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        update_option($key, $hold ? '1' : '0', false);
        return self::held($port) === $hold;
    }

    public static function rfAllowed(array $card, int $port, string $flag): bool
    {
        if (($card['driver'] ?? '') === 'js8modem' && ($card['listen_only'] ?? null) === 0) {
            $card['listen_only'] = false;
        }
        return !empty($card['microblog_area_enabled']) && !empty($card['js8_microblog_receive'])
            && !empty($card[$flag]) && ($card['listen_only'] ?? true) === false && !self::held($port);
    }

    public static function publish(int $user, int $packet, int $port, string $body): string
    {
        $author = (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,$packet)) ? '' : CM_FIDO_JS8_Queries::operator($user, $packet);
        if (!self::enabled() || $user <= 0 || !CM_FIDO_Packet_Bulletins::user_can_compose_bulletins($user)
            || empty(get_option(CM_FIDO_Settings::OPTION_NAME, [])['enable_packet_mail']) || $author === '') {
            return 'Microblog publishing requires an enabled area and an approved, verified bulletin sender.';
        }
        $body = strtoupper(trim($body, ' '));
        if (!self::validBody($body) || strlen($body) > self::MAX_LOCAL_BODY) {
            return 'Use 1–120 printable ASCII characters, one line, without "..".';
        }
        $now = time();
        $post = ['author'=>$author, 'sender'=>$author, 'destination'=>self::AREA, 'group'=>self::GROUP,
            'time'=>$now, 'code'=>self::encodeTime($now), 'body'=>$body, 'dial'=>null, 'frequency'=>null, 'offset'=>null];
        if (self::store($post, 0, $now, $user) !== 'stored') {
            return 'Microblog not saved (area unavailable, duplicate timestamp or storage error).';
        }
        $rows = self::rows($user, $author, false, 0, true);
        $row = $rows[0] ?? null;
        if (!$row || $row->bid_key !== self::bid($post)) {
            return 'Microblog saved locally; announcement not queued.';
        }
        if ($port === 0) {
            $eligible = array_filter(CM_FIDO_JS8_Queries::ports(), static fn($card) =>
                !empty($card['js8_microblog_announce']) && !empty($card['js8_microblog_receive']));
            $port = count($eligible) === 1 ? (int)array_key_first($eligible) : 0;
        }
        return 'Microblog #' . $row->message_number . ' saved locally. ' . self::announce($user, $packet, $port, (int)$row->message_number);
    }

    public static function payload(object $row, string $station): ?string
    {
        $time = strtotime($row->message_date_utc . ' UTC');
        if ($time === false || $row->bid_key !== self::bid(['author'=>$row->from_field,'time'=>$time])
            || strlen($row->body) > self::MAX_LOCAL_BODY) {
            return null;
        }
        return self::encodePost($row->from_field, $station, $time, $row->body);
    }

    public static function announcementAllowed(array $card, int $port, int $number, string $station, string $destination, string $command): bool
    {
        if ($number <= 0 || !self::rfAllowed($card, $port, 'js8_microblog_announce')
            || self::group($card['js8_microblog_group'] ?? self::GROUP) !== $destination) {
            return false;
        }
        $row = self::rows(0, $station, false, $number, true)[0] ?? null;
        return $row !== null && self::payload($row, $station) === $command;
    }

    public static function announce(int $user, int $packet, int $port, int $number): string
    {
        $station = CM_FIDO_JS8_Queries::station();
        $card = CM_FIDO_JS8_Queries::ports()[$port] ?? [];
        $card['microblog_area_enabled'] = self::enabled();
        $row = self::rows(0, $station, false, $number, true)[0] ?? null;
        $destination = self::group($card['js8_microblog_group'] ?? self::GROUP);
        $payload = $row ? self::payload($row, $station) : null;
        if (!$row || $payload === null || $destination === null || $port <= 0
            || !self::announcementAllowed($card, $port, $number, $station, $destination, $payload)) {
            return 'Announcement not queued: requires a locally authored station post and an enabled, unheld transmit port.';
        }
        $id = null;
        return CM_FIDO_JS8_Queries::request($user, $packet, $port, $destination, $payload, true, $id, true, $number)
            ?? 'RF announcement queued (not RF confirmation).';
    }

    public static function queryEvent(array $event, string $group, string $station): ?array
    {
        $p = $event['params'] ?? [];
        if (!is_array($p)) {
            return null;
        }
        $from = $p['FROM'] ?? '';
        $to = $p['TO'] ?? '';
        if (!in_array($event['type'] ?? '', ['RX.DIRECTED','JS8MODEM.COMPLETE_TEXT'], true) || !is_string($from) || !preg_match(self::CALL, $from)
            || $from === $station || !in_array($to, [$group, $station], true)
            || !is_string($p['CMD'] ?? null) || !in_array(trim($p['CMD']), ['', 'POST?'], true) || !is_string($p['TEXT'] ?? null)
            || !preg_match('~\A' . preg_quote($to, '~') . ' +POST\?(?: +([^ ]+))? +♢ *\z~uD', $p['TEXT'], $m)) {
            return null;
        }
        $author = $m[1] ?? $station;
        return preg_match(self::CALL, $author) ? ['call'=>$from, 'author'=>$author, 'group_query'=>$to === $group, 'group'=>$group] : null;
    }

    public static function replyAllowed(array $card, int $port, array $job, string $station): bool
    {
        // The port form persists unchecked Listen only as integer zero. Normalize
        // only for opt-in BBS replies, leaving announcement permissions unchanged.
        if (($card['js8_response_owner'] ?? '') === 'bbs' && ($card['listen_only'] ?? null) === 0) {
            $card['listen_only'] = false;
        }
        return self::rfAllowed($card, $port, !empty($job['group_query']) ? 'js8_microblog_group_reply' : 'js8_microblog_direct_reply')
            && self::group($card['js8_microblog_group'] ?? self::GROUP) === ($job['group'] ?? '')
            && (($job['author'] ?? '') === $station || !empty($card['js8_microblog_share_other']));
    }

    public static function reply(array $job, string $station): string
    {
        $row = self::rows(0, $job['author'], false, 0, $job['author'] === $station)[0] ?? null;
        $payload = $row ? self::payload($row, $station) : null;
        return $payload === null ? '' : $job['call'] . ' ' . $payload;
    }

    /** Return stored/duplicate/conflict/unavailable/error; no outbox, BID routing or ACK is created. */
    public static function store(array $post, int $port, int $now, int $localUser = 0, ?int &$storedNumber = null): string
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $table = CM_FIDO_Packet_Bulletins::bulletins_table();
        $bid = self::bid($post);
        $received = gmdate('Y-m-d H:i:s', $now);
        $date = gmdate('Y/m/d H:i:s', $post['time']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the area counter and bulletin insert in one storage transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return 'error';
        }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the existing area numbering row before checking duplicates and allocating a number.
            $area = $wpdb->get_row($wpdb->prepare('SELECT id,next_message_number FROM %i WHERE area_tag=%s AND enabled=1 FOR UPDATE', $areas, self::AREA));
            if (!$area || (int) $area->next_message_number < 1) {
                return 'unavailable';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique builtin bulletin BID is the cross-transport post identity.
            $existing = $wpdb->get_row($wpdb->prepare('SELECT area_id,body FROM %i WHERE bid_key=%s LIMIT 1', $table, $bid));
            if ($existing) {
                return (int) $existing->area_id === (int) $area->id && $existing->body === $post['body'] ? 'duplicate' : 'conflict';
            }
            $number = (int) $area->next_message_number;
            $subject = 'JS8 microblog from ' . $post['author'];
            if ($post['sender'] !== $post['author']) {
                $subject .= ' (via ' . $post['sender'] . ')';
            }
            $headers = implode("\r\n", [
                'MID: ' . $bid, 'TO: ' . self::AREA, 'FROM: ' . $post['author'],
                'SUBJECT: ' . $subject, 'DATE: ' . $date, 'TYPE: BULLETIN',
                'BODY: ' . strlen($post['body']), 'X-JS8-Microblog: POST',
                'X-JS8-Author: ' . $post['author'] . ($localUser > 0 ? ' (verified local account)' : ' (unverified RF claim)'),
                'X-JS8-Sender: ' . $post['sender'], 'X-JS8-Destination: ' . $post['destination'],
                'X-JS8-Group: ' . $post['group'], 'X-JS8-Port: ' . $port,
                'X-JS8-Timecode: ' . $post['code'],
                'X-JS8-Band: ' . CM_FIDO_JS8_Received::band($post['dial'] ?? $post['frequency']),
                'X-JS8-Dial-Hz: ' . ($post['dial'] ?? 'unknown'),
                'X-JS8-Frequency-Hz: ' . ($post['frequency'] ?? 'unknown'),
                'X-JS8-Offset-Hz: ' . ($post['offset'] ?? 'unknown'),
            ]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic allocation under the area row lock.
            if ($wpdb->update($areas, ['next_message_number'=>$number + 1, 'updated_at'=>$received], ['id'=>(int) $area->id]) !== 1) {
                return 'error';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Store the post directly as a regular local bulletin, not a forwarding proposal.
            $written = $wpdb->insert($table, [
                'area_id'=>(int) $area->id, 'message_number'=>$number, 'bid_key'=>$bid, 'message_type'=>'B',
                'from_field'=>$post['author'], 'to_area'=>self::AREA, 'at_route'=>'',
                'subject'=>$subject, 'message_date'=>$date, 'message_date_utc'=>gmdate('Y-m-d H:i:s', $post['time']),
                'message_date_source'=>'message', 'body'=>$post['body'], 'raw_headers'=>$headers,
                'raw_message'=>$headers . "\r\n\r\n" . $post['body'], 'source_map_peer'=>$localUser > 0 ? self::LOCAL_MARK : '',
                'source_bbs'=>$post['sender'], 'received_at'=>$received, 'created_at'=>$received,
            ]);
            if ($written !== 1) {
                return 'error';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit the allocated number and bulletin together.
            if ($wpdb->query('COMMIT') === false) {
                return 'error';
            }
            $committed = true;
            $storedNumber = $number;
            return 'stored';
        } catch (Throwable $error) {
            return 'error';
        } finally {
            if (empty($committed)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Do not consume an area number on duplicate or failed insertion.
                $wpdb->query('ROLLBACK');
            }
        }
    }
}
