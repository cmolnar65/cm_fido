<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-js8-groups.php';

/** Receive-only ham-microblog adapter; the existing bulletin table is authoritative. */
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

    /** Compatible payload formatter for future publishing. No transmit path uses it in milestone A. */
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
        if (($event['type'] ?? '') !== 'RX.DIRECTED' || !is_array($p) || self::group($group) !== $group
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

    /** Return stored/duplicate/conflict/unavailable/error; no outbox, BID routing or ACK is created. */
    public static function store(array $post, int $port, int $now): string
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
                'X-JS8-Author: ' . $post['author'] . ' (unverified RF claim)',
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
                'raw_message'=>$headers . "\r\n\r\n" . $post['body'], 'source_map_peer'=>'',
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
