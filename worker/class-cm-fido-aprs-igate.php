<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-aprs-transmit.php';
require_once __DIR__ . '/class-cm-fido-aprs-decoder.php';

final class CM_FIDO_APRS_IGate
{
    private array $receive;
    private array $downlink;
    private array $uplink;
    private array $next = [];
    private int $nextCleanup = 0;
    private const POSITION_MAX_AGE = 1800;
    private const POSITION_REPEAT = 1800;

    public function __construct(private array $settings)
    {
        $this->receive = CM_FIDO_APRS::receive_ports();
        $this->uplink = $this->settings['is_enabled'] ? array_intersect($this->receive, $settings['is_uplink']) : [];
        $this->downlink = $this->settings['is_enabled'] ? array_intersect($this->receive, CM_FIDO_APRS::transmit_ports(), $settings['is_downlink']) : [];
    }

    public static function parse(string $line): ?array
    {
        if (strlen($line) > 510 || !preg_match('/^([A-Z0-9-]{1,9})>([A-Z0-9-]{1,9})((?:,[A-Za-z0-9-]{1,12}\*?){0,16}):([^\x00\r\n]+)$/D', $line, $m)
            || CM_FIDO_APRS_Transmit::call($m[1]) !== $m[1] || CM_FIDO_APRS_Transmit::call($m[2]) !== $m[2]) {
            return null;
        }
        return ['source' => $m[1], 'destination' => $m[2], 'digipeaters' => $m[3] === '' ? [] : explode(',', substr($m[3], 1)), 'payload' => $m[4]];
    }

    public static function rfPacket(array $frame): ?array
    {
        $data = CM_FIDO_APRS_Decoder::decode($frame);
        if ($data === null || $data['type'] === 'malformed'
            || $data['raw'][0] === '?'
            || preg_match('/[\x00\r\n]/', $data['raw'])) {
            return null;
        }
        $path = [];
        foreach ($frame['digipeaters'] as $index => $call) {
            $path[] = $call . ((ord($frame['frame'][20 + 7 * $index]) & 0x80) ? '*' : '');
        }
        $packet = ['source' => $frame['source'], 'destination' => $frame['destination'], 'digipeaters' => $path, 'payload' => $data['raw']];
        if (self::blocked($path, ['TCPIP', 'TCPXX', 'NOGATE', 'RFONLY'])) {
            return null;
        }
        if ($packet['payload'][0] === '}') {
            $packet = self::parse(substr($packet['payload'], 1));
            if ($packet === null || self::blocked($packet['digipeaters'], ['TCPIP', 'TCPXX', 'NOGATE', 'RFONLY'])
                || strpbrk($packet['payload'][0], '}?') !== false
                || preg_grep('/^qA/i', $packet['digipeaters'])) {
                return null;
            }
        }
        return $packet;
    }

    private static function blocked(array $path, array $tokens): bool
    {
        return (bool) array_intersect($tokens, array_map(static fn(string $call): string => strtoupper(rtrim($call, '*')), $path));
    }

    private static function key(array $packet): string
    {
        return hash('sha256', $packet['source'] . '>' . $packet['destination'] . ':' . $packet['payload']);
    }

    public function hear(int $port, array $frame): void
    {
        if ((!$this->uplink && !$this->downlink) || !in_array($port, $this->receive, true)) {
            return;
        }
        $packet = self::rfPacket($frame);
        if ($packet === null) {
            return;
        }
        $now = time();
        if ($now >= $this->nextCleanup) {
            self::cleanup($now);
            $this->nextCleanup = $now + 30;
        }
        $direct = $packet['source'] === $frame['source'] && !str_starts_with(substr($frame['frame'], $frame['address_count'] * 7 + 2), '}')
            && !preg_grep('/\*$/D', $packet['digipeaters']);
        self::recordHeard($packet['source'], $port, $now, $direct);
        if (in_array($port, $this->uplink, true)) {
            $this->enqueue('up', $port + 256, $packet, $now);
        }
    }

    private static function recordHeard(string $source, int $port, int $now, bool $direct): void
    {
        global $wpdb;
        $heard = CM_FIDO_APRS_Gateway::table('rf_heard');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (callsign,port,heard_at,direct_at) VALUES (%s,%d,%d,%d)
             ON DUPLICATE KEY UPDATE heard_at=GREATEST(heard_at,VALUES(heard_at)),direct_at=GREATEST(direct_at,VALUES(direct_at))",
            $heard, $source, $port, $now, $direct ? $now : 0
        ));
    }

    private static function internetAllowed(array $packet, string $gateway): bool
    {
        $path = $packet['digipeaters'];
        return $packet['source'] !== $gateway && !self::blocked($path, ['NOGATE', 'RFONLY', 'TCPXX', $gateway])
            && preg_match('/^qA[CRUoOS]$/D', $path[count($path) - 2] ?? '') === 1;
    }

    public static function downlinkTarget(array $packet, string $gateway): string
    {
        if (!self::internetAllowed($packet, $gateway)
            || !preg_match('/^:([A-Z0-9-]{1,9} *):([ -~]{1,74})$/D', $packet['payload'], $m)
            || strlen($m[1]) !== 9 || str_starts_with($m[2], '?')) {
            return '';
        }
        return CM_FIDO_APRS_Transmit::call(rtrim($m[1]));
    }

    public function fromInternet(array $packet, string $gateway, int $now): void
    {
        if (!$this->downlink) {
            return;
        }
        $path = $packet['digipeaters'];
        if (($path[count($path) - 2] ?? '') === 'qAC' && ($path[0] ?? '') === 'TCPIP*') {
            self::recordHeard($packet['source'], 0, $now, true);
        }
        $target = self::downlinkTarget($packet, $gateway);
        if ($target === '' || $target === $gateway) {
            return;
        }
        global $wpdb;
        $heard = CM_FIDO_APRS_Gateway::table('rf_heard');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE callsign=%s AND port<>0 AND heard_at >= %d LIMIT 1", $heard, $packet['source'], $now - 1800)) !== null
            || $wpdb->last_error !== '') {
            return;
        }
        $port = $this->eligiblePort($target, $now);
        if ($port) {
            $this->enqueue('down', $port, $packet, $now);
        }
    }

    private function eligiblePort(string $target, int $now): int
    {
        global $wpdb;
        $heard = CM_FIDO_APRS_Gateway::table('rf_heard');
        $ports = implode(',', array_map('intval', $this->downlink));
        if ($ports === '') {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $port = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
            "SELECT port FROM %i WHERE callsign=%s AND direct_at >= %d AND port IN ({$ports})
             AND NOT EXISTS (SELECT 1 FROM %i online WHERE online.callsign=%s AND online.port=0 AND online.heard_at >= %d)
             ORDER BY direct_at DESC,port LIMIT 1", $heard, $target, $now - 1800, $heard, $target, $now - 1800
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
        return $wpdb->last_error === '' ? $port : 0;
    }

    private function enqueue(string $direction, int $port, array $packet, int $now): void
    {
        global $wpdb;
        $queue = CM_FIDO_APRS_Gateway::table('gateway_queue');
        $key = hash('sha256', $direction . ($direction === 'position_lookup' ? ':' . $port . ':' : '') . self::key($packet));
        $data = wp_json_encode($packet, JSON_INVALID_UTF8_SUBSTITUTE);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (packet_key,port,packet,expires) VALUES (%s,%d,%s,%d)",
            $queue, $key, $port, $data, $now + 30
        ));
    }

    public function tickRf(int $port, int $limit, callable $send, int $now, string $gateway): void
    {
        if (!in_array($port, $this->downlink, true) || $gateway === '') {
            return;
        }
        $this->claim([$port], $now, function (array $packet) use ($port, $limit, $send, $gateway, $now): void {
            global $wpdb;
            $heard = CM_FIDO_APRS_Gateway::table('rf_heard');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE callsign=%s AND port<>0 AND heard_at >= %d LIMIT 1", $heard, $packet['source'], $now - 1800)) !== null
                || $wpdb->last_error !== '') {
                return;
            }
            $path = CM_FIDO_APRS_Gateway::downlinkPath($this->settings['is_downlink_paths'][$port] ?? '');
            if ($path === null) {
                return; // Do not transmit on an invalid stored path.
            }
            if (($packet['kind'] ?? '') === 'position_lookup') {
                if (!empty($this->settings['is_associated_position'])) {
                    $this->sendAssociatedPosition($packet, $port, $limit, $send, $now, $gateway, $path);
                }
                return;
            }
            $frame = self::downlinkFrame($packet, $gateway, $limit, $path);
            if ($frame !== null && $send($frame) && !empty($this->settings['is_associated_position'])
                && self::downlinkTarget($packet, $gateway) !== '') {
                // A second, normal queue slot considers a position only after
                // successful message submission, at the existing RF rate limit.
                // Looking up the position then also permits an arriving companion
                // APRS-IS position to be received shortly after the message.
                $packet['kind'] = 'position_lookup';
                $this->enqueue('position_lookup', $port, $packet, $now);
            }
        }, $port, 10);
    }

    public static function downlinkFrame(array $packet, string $gateway, int $limit, array $path = []): ?string
    {
        $payload = '}' . $packet['source'] . '>' . $packet['destination'] . ',TCPIP,' . $gateway . '*:' . $packet['payload'];
        return CM_FIDO_APRS_Transmit::frame($gateway, $payload, $limit, $path);
    }

    /** Decode and validate the exact stored APRS-IS station position, never an object. */
    public static function associatedPosition(array $row, string $source, string $gateway, int $now): ?array
    {
        $date = (string) ($row['received_at'] ?? '');
        $received = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date) ? strtotime($date . ' UTC') : false;
        $path = (string) ($row['digipeater_path'] ?? '');
        if ($received === false || $received > $now || $received < $now - self::POSITION_MAX_AGE
            || strlen($path) >= 80 || ($row['source_call'] ?? '') !== $source) {
            return null;
        }
        $packet = self::parse($source . '>' . ($row['destination_call'] ?? '')
            . ($path === '' ? '' : ',' . $path) . ':' . ($row['raw_payload'] ?? ''));
        if ($packet === null || !self::internetAllowed($packet, $gateway)) {
            return null;
        }
        $decoded = CM_FIDO_APRS_Decoder::payload($packet['destination'], $packet['payload']);
        $fields = $decoded['fields'] ?? [];
        if (!in_array($decoded['type'] ?? '', ['position', 'weather'], true)
            || !isset($fields['latitude'], $fields['longitude'], $fields['symbol_table'], $fields['symbol_code'])
            || !self::freshPositionTimestamp((string) ($fields['timestamp'] ?? ''), $now)) {
            return null;
        }
        // Ignore comment and timestamp changes at an unchanged reported position.
        $packet['position_key'] = hash('sha256', implode('|', [$source, $fields['latitude'], $fields['longitude'],
            $fields['symbol_table'], $fields['symbol_code'], $fields['ambiguity'] ?? 0]));
        return $packet;
    }

    private static function freshPositionTimestamp(string $stamp, int $now): bool
    {
        if ($stamp === '') {
            return true; // Unstamped positions use the recorded reception age.
        }
        $kind = substr($stamp, -1);
        if ($kind === 'h') {
            $midnight = $now - ($now % 86400);
            $seconds = (int) substr($stamp, 0, 2) * 3600 + (int) substr($stamp, 2, 2) * 60 + (int) substr($stamp, 4, 2);
            $candidates = [$midnight + $seconds, $midnight + $seconds - 86400, $midnight + $seconds + 86400];
        } elseif ($kind === 'z') {
            $candidates = [];
            $day = (int) substr($stamp, 0, 2);
            foreach ([-1, 0, 1] as $offset) {
                $monthStart = gmmktime(0, 0, 0, (int) gmdate('n', $now) + $offset, 1, (int) gmdate('Y', $now));
                $month = (int) gmdate('n', $monthStart);
                $year = (int) gmdate('Y', $monthStart);
                if (checkdate($month, $day, $year)) {
                    $candidates[] = gmmktime((int) substr($stamp, 2, 2), (int) substr($stamp, 4, 2), 0, $month, $day, $year);
                }
            }
        } else {
            return false; // A sender-local timestamp cannot be aged reliably.
        }
        foreach ($candidates as $time) {
            if ($time >= $now - self::POSITION_MAX_AGE && $time <= $now + 120) {
                return true;
            }
        }
        return false;
    }

    private function sendAssociatedPosition(array $message, int $port, int $limit, callable $send, int $now, string $gateway, array $path): void
    {
        $target = self::downlinkTarget($message, $gateway);
        if ($target === '' || $target === $gateway || $this->eligiblePort($target, $now) !== $port) {
            return;
        }
        global $wpdb;
        // Reuse the APRS receive history and its indexed entity history; no
        // separate position store or background Internet query is required.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current gateway reception history.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.source_call,p.destination_call,p.digipeater_path,p.raw_payload,p.received_at
             FROM %i s INNER JOIN %i p ON p.entity_id=s.id
             WHERE s.entity_type='station' AND s.source_call=%s AND s.object_name=''
             AND p.port=0 AND p.packet_type IN ('position','weather') AND p.latitude IS NOT NULL AND p.received_at >= %s
             ORDER BY p.received_at DESC,p.id DESC LIMIT 1",
            CM_FIDO_APRS::station_table(), CM_FIDO_APRS::packet_table(), $message['source'], gmdate('Y-m-d H:i:s', $now - self::POSITION_MAX_AGE)
        ), ARRAY_A);
        if (!is_array($row) || $wpdb->last_error !== '') {
            return;
        }
        $position = self::associatedPosition($row, $message['source'], $gateway, $now);
        if ($position === null) {
            return;
        }
        $frame = self::downlinkFrame($position, $gateway, $limit, $path);
        if ($frame === null) {
            return;
        }
        // Atomically reserve a per-port position fingerprint for 30 minutes.
        // Claimed rows are never transmitted by the queue, and existing queue
        // cleanup expires the reservation. A failed submission releases it.
        $queue = CM_FIDO_APRS_Gateway::table('gateway_queue');
        $key = hash('sha256', 'position_sent:' . $port . ':' . $position['position_key']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use the shared queue's atomic duplicate reservation.
        if ($wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (packet_key,port,packet,expires,claimed) VALUES (%s,%d,%s,%d,1)",
            $queue, $key, $port, '{}', $now + self::POSITION_REPEAT
        )) !== 1) {
            return;
        }
        if (!$send($frame)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only this unsuccessful position reservation.
            $wpdb->delete($queue, ['packet_key' => $key, 'claimed' => 1]);
        }
    }

    public function tickInternet(int $now, callable $send): void
    {
        $this->claim(array_map(static fn(int $port): int => $port + 256, $this->uplink), $now, $send, 0, 0);
    }

    private function claim(array $ports, int $now, callable $send, int $channel, int $interval): void
    {
        if (!$ports || ($this->next[$channel] ?? 0) > $now) {
            return;
        }
        global $wpdb;
        $queue = CM_FIDO_APRS_Gateway::table('gateway_queue');
        $selected = implode(',', array_map('intval', $ports));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The query uses an internal SQL predicate or bounded numeric port list.
            "SELECT packet_key,packet FROM %i WHERE port IN ({$selected}) AND claimed=0 AND expires>%d ORDER BY expires LIMIT 1", $queue, $now
        ));
        $this->next[$channel] = $now + ($row ? $interval : 1);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        if ($row && $wpdb->update($queue, ['claimed' => 1], ['packet_key' => $row->packet_key, 'claimed' => 0]) === 1) {
            $packet = json_decode($row->packet, true);
            if (is_array($packet)) {
                $send($packet);
            }
        }
    }

    public static function cleanup(int $now): void
    {
        global $wpdb;
        foreach (['gateway_queue' => ['expires', $now], 'rf_heard' => ['heard_at', $now - 1800]] as $suffix => [$column, $cutoff]) {
            $table = CM_FIDO_APRS_Gateway::table($suffix);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE %i<=%d LIMIT 1000", $table, $column, $cutoff));
        }
    }
}
