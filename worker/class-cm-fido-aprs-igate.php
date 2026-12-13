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

    public static function downlinkTarget(array $packet, string $gateway): string
    {
        $path = $packet['digipeaters'];
        if ($packet['source'] === $gateway || self::blocked($path, ['NOGATE', 'RFONLY', 'TCPXX', $gateway])
            || !preg_match('/^qA[CRUoOS]$/D', $path[count($path) - 2] ?? '')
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
        $ports = implode(',', array_map('intval', $this->downlink));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $port = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
            "SELECT port FROM %i WHERE callsign=%s AND direct_at >= %d AND port IN ({$ports})
             AND NOT EXISTS (SELECT 1 FROM %i online WHERE online.callsign=%s AND online.port=0 AND online.heard_at >= %d)
             ORDER BY direct_at DESC,port LIMIT 1", $heard, $target, $now - 1800, $heard, $target, $now - 1800
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
        if ($port) {
            $this->enqueue('down', $port, $packet, $now);
        }
    }

    private function enqueue(string $direction, int $port, array $packet, int $now): void
    {
        global $wpdb;
        $queue = CM_FIDO_APRS_Gateway::table('gateway_queue');
        $key = hash('sha256', $direction . self::key($packet));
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
            $payload = '}' . $packet['source'] . '>' . $packet['destination'] . ',TCPIP,' . $gateway . '*:' . $packet['payload'];
            $frame = CM_FIDO_APRS_Transmit::frame($gateway, $payload, $limit);
            if ($frame !== null) {
                $send($frame);
            }
        }, $port, 10);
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
