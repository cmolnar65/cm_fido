<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Bounded, passive, per-port group observations, independent of grid and RF archive. */
final class CM_FIDO_JS8_Groups
{
    public const MAX_ROWS = 1024;

    public static function validAddress(string $group): bool
    {
        return (bool) (preg_match('~\A@[A-Z0-9]{1,8}\z~D', $group)
            || preg_match('~\A@[A-Z0-9]{2}/(?:[A-Z0-9]{1,6}|[A-Z0-9]{3}/[A-Z0-9]{1,3})\z~D', $group)
            || preg_match('~\A@[A-Z0-9]{5}/[A-Z0-9]{1,3}\z~D', $group)
            || preg_match('~\A@(?:DX/(?:NA|SA|EU|AS|AF|OC|AN)|REGION/[123]|GROUP/[0-9]|RESERVE/[0-4])\z~D', $group));
    }

    public static function discoverable(string $group): bool
    {
        return self::validAddress($group) && !in_array($group, ['@HB','@ALLCALL'], true);
    }

    public static function subscribable(string $group): bool
    {
        return self::discoverable($group) && !in_array($group, ['@APRSIS','@JS8NET'], true);
    }

    /** Fail closed on incomplete or malformed modem configuration; never replace an unknown list. */
    public static function subscriptions($value): ?array
    {
        if (!is_array($value) || array_values($value) !== $value || count($value) > 256) {
            return null;
        }
        foreach ($value as $group) {
            if (!is_string($group) || !self::validAddress($group)) {
                return null;
            }
        }
        return array_values(array_unique($value));
    }

    public static function endpoint(array $card): array
    {
        $endpoint = [$card['host'] ?? '', $card['tcpport'] ?? null, $card['channel'] ?? 0];
        if (in_array($card['driver'] ?? '', ['js8net','js8modem'], true)) { $endpoint[] = $card['driver']; }
        return $endpoint;
    }

    public static function path(int $port): string
    {
        return CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/groups-port-' . $port . '.json';
    }

    public static function read(int $port, array $card, int $now): array
    {
        $path = self::path($port);
        if (!is_file($path) || is_link($path)) { return []; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read bounded private local worker snapshot.
        $raw = @file_get_contents($path, false, null, 0, 524288);
        $snapshot = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($snapshot) && ($snapshot['endpoint'] ?? null) === self::endpoint($card)
            && is_array($snapshot['rows'] ?? null)
            ? self::normalize($snapshot['rows'], CM_FIDO_JS8_Received::activityCutoff($card, $now), $now) : [];
    }

    public static function observation(array $message, int $now, string $local): ?array
    {
        $p = $message['params'] ?? null;
        if (($message['type'] ?? '') !== 'RX.DIRECTED' || !is_array($p) || !is_string($p['FROM'] ?? null)
            || !is_string($p['TO'] ?? null)) { return null; }
        $group = strtoupper(trim($p['TO']));
        $call = strtoupper(trim($p['FROM']));
        if (!self::discoverable($group) || !CM_FIDO_JS8_Received::hearingCall($call) || $call === $local) { return null; }
        $dial = $p['DIAL'] ?? null;
        $freq = $p['FREQ'] ?? null;
        return ['group'=>$group,'call'=>$call,'first'=>$now,'time'=>$now,
            'dial'=>is_int($dial) && $dial > 0 ? $dial : null,
            'frequency'=>is_int($freq) && $freq > 0 ? $freq : null];
    }

    public static function key(array $row): string
    {
        return $row['group'] . ':' . CM_FIDO_JS8_Received::band($row['dial'] ?? $row['frequency'] ?? null) . ':' . $row['call'];
    }

    public static function normalize(array $rows, int $cutoff, int $now): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['group'] ?? null) || !self::discoverable($row['group'])
                || !is_string($row['call'] ?? null) || !CM_FIDO_JS8_Received::hearingCall($row['call'])
                || !is_int($row['time'] ?? null) || !is_int($row['first'] ?? null)
                || $row['time'] < $cutoff || $row['time'] > $now || $row['first'] > $row['time']) { continue; }
            foreach (['dial','frequency'] as $field) {
                $row[$field] = is_int($row[$field] ?? null) && $row[$field] > 0 ? $row[$field] : null;
            }
            $key = self::key($row);
            if ($row['time'] >= ($result[$key]['time'] ?? 0)) { $result[$key] = $row; }
        }
        uasort($result, static fn(array $a,array $b): int=>$a['time'] <=> $b['time']);
        return array_slice($result, -self::MAX_ROWS, null, true);
    }

    public static function subscriptionStatus(array $card, array $status, int $now): ?array
    {
        if (($status['driver'] ?? '') !== 'js8' || ($status['connection_state'] ?? '') !== 'connected'
            || self::endpoint($card) !== self::endpoint($status)
            || !is_int($status['groups_time'] ?? null) || $status['groups_time'] < $now - 90
            || $status['groups_time'] > $now) { return null; }
        return self::subscriptions($status['groups'] ?? null);
    }

    /** One row per group, band and receiving port; sender count is not membership. */
    public static function summaries(int $now, string $band = 'all', ?int $onlyPort = null, string $group = ''): array
    {
        $result = [];
        $statuses = CM_FIDO_KISS_Port_Settings::liveStatus();
        foreach (CM_FIDO_JS8_Received::receivePorts() as $port=>$card) {
            if ($onlyPort !== null && $onlyPort !== (int) $port) { continue; }
            $sub = self::subscriptionStatus($card, $statuses[$port] ?? [], $now);
            foreach (self::read((int) $port, $card, $now) as $row) {
                $b = CM_FIDO_JS8_Received::band($row['dial'] ?? $row['frequency']);
                if (($band !== 'all' && $b !== $band) || ($group !== '' && $row['group'] !== $group)) { continue; }
                $key = $port . ':' . $row['group'] . ':' . $b;
                $entry = $result[$key] ?? ['group'=>$row['group'],'band'=>$b,'port'=>(int) $port,
                    'first'=>$row['first'],'time'=>0,'senders'=>[],'subscribed'=>$sub === null ? null : in_array($row['group'],$sub,true)];
                $entry['first'] = min($entry['first'],$row['first']);
                $entry['senders'][$row['call']] = $row['time'];
                if ($row['time'] >= $entry['time']) {
                    $entry['time'] = $row['time'];
                    $entry['dial'] = $row['dial'];
                    $entry['frequency'] = $row['frequency'];
                    $entry['last_sender'] = $row['call'];
                }
                $result[$key] = $entry;
            }
        }
        uasort($result, static fn(array $a,array $b): int=>$b['time'] <=> $a['time']);
        return array_values($result);
    }

    public static function consoleLines(string $line, int $now, bool $local = false): array
    {
        $parts = preg_split('/ +/', strtoupper(trim($line)));
        $detail = $parts[0] === 'HEARDGROUP';
        $group = $detail ? ($parts[1] ?? '') : '';
        $band = CM_FIDO_JS8_Received::bandArgument($parts[$detail ? 2 : 1] ?? '');
        if ($band === null || count($parts) > ($detail ? 3 : 2) || ($detail && !self::discoverable($group))) {
            return ['Use HEARDGROUPS [BAND] or HEARDGROUP @GROUP [BAND].'];
        }
        $rows = self::summaries($now,$band,null,$group);
        if (!$rows) { return ['No matching heard groups in retained observations.']; }
        $format = static fn(int $t): string => $local ? wp_date('m-d H:i:s', $t) : gmdate('m-d H:i:s', $t);
        $lines = ['Heard groups (' . ($local ? 'site local time' : 'UTC') . '; senders observed, not membership):'];
        foreach (array_slice($rows,0,40) as $row) {
            $sub = $row['subscribed'] === null ? '?' : ($row['subscribed'] ? 'yes' : 'no');
            $hz = $row['dial'] ?? $row['frequency'] ?? null;
            $lines[] = $row['group'].' '.$row['band'].' port '.$row['port'].' '.($hz === null ? '? MHz' : sprintf('%.6f MHz',$hz/1000000))
                .' senders '.count($row['senders']).' subscribed '.$sub.' last '.$format($row['time']);
            if ($detail) {
                arsort($row['senders']);
                foreach (array_slice($row['senders'],0,40,true) as $call=>$time) { $lines[] = '  '.$call.' last '.$format($time); }
                if (count($row['senders']) > 40) { $lines[] = '  More senders on the JS8 Map.'; }
            }
        }
        if (count($rows)>40) { $lines[] = 'More results on the JS8 Map; narrow by group or band.'; }
        return $lines;
    }
}
