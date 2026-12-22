<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Worker-only reservations. Serialize across all ports so a changed path cannot bypass deduplication. */
final class CM_FIDO_JS8_Relay_Ledger
{
    private const MAX_ROWS = 4096;
    private static int $sweep = 0;

    public static function reserve(array $card, array $route, string $role, string $band, int $now, array $job = [], bool $checkOnly = false): string
    {
        $p = $card['js8_relay'];
        $id = $job['id'] ?? wp_generate_uuid4();
        $minutes = $p[in_array($route['kind'], ['query','pickup'], true) ? 'query_minutes' : 'text_minutes'];
        $record = $route + [
            'role'=>$role, 'port'=>$card['portnum'], 'band'=>$band, 'time'=>$now,
            'user'=>$job['user'] ?? 0, 'packet'=>$job['packet'] ?? 0, 'operator'=>$job['operator'] ?? '',
            'station'=>$card['station_query_callsign'], 'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),
            'stage'=>$role === 'via' ? 'reserved' : 'observed', 'expires'=>min($now, $job['received'] ?? $now) + $minutes * 60,
            'dedup_until'=>$now + 3600 * $p['duplicates'], 'return_until'=>$now + 3600 * $p['returns'],
        ];
        if ($role === 'from' && isset($job['wire'])) {
            $record['pending'] = $job['wire'];
            $record['stage'] = 'waiting';
            if (!empty($job['stored'])) {
                $record['stored'] = true;
                $record['attempts'] = 0;
                $record['expires'] = $now + 3600 * $p['store_hours'];
                $record['return_until'] = max($record['expires'], $record['return_until']);
            }
        }
        return self::change($now, static function (array &$rows) use ($record, $id, $p, $now, $checkOnly, $job, $card): string {
            $recent = $personal = 0;
            foreach ($rows as $key => $old) {
                if ($key === $id || ($old['fingerprint'] === $record['fingerprint'] && ($old['dedup_until'] > $now || isset($old['pending'])))) {
                    return 'duplicate';
                }
                if ($old['port'] === $record['port'] && $old['role'] === $record['role'] && $old['time'] > $now - 3600) {
                    if (!empty($job['cross']) && $old['user'] === $record['user']
                        && ++$personal >= ($card['js8_origin']['hourly'] ?? 1)) {
                        return 'rate_limit';
                    }
                    if ($old['time'] > $now - $p['interval'] || ++$recent >= $p['hourly']) {
                        return 'rate_limit';
                    }
                }
            }
            if (count($rows) >= self::MAX_ROWS) {
                return 'ledger_full';
            }
            if (!$checkOnly) {
                $rows[$id] = $record;
            }
            return '';
        });
    }

    /** ACK has no transaction ID. Only one compatible submitted path can own a return. */
    public static function ack(array $card, array $route, string $band, int $utc, int $now): string
    {
        $match = null;
        $result = self::change($now, static function (array &$rows) use ($card, $route, $band, $utc, $now, &$match): string {
            $matches = [];
            foreach ($rows as $id => $row) {
                if ($row['port'] !== $card['portnum'] || $row['band'] !== $band
                    || $row['station'] !== $card['station_query_callsign'] || $row['endpoint'] !== CM_FIDO_RF_Beacon::endpoint($card)
                    || $row['return_until'] <= $now || $row['time'] > $utc || !isset($row['submitted'])) {
                    continue;
                }
                $reverse = array_reverse($row['path']);
                $partial = $row['role'] === 'via' && count($reverse) > 2 && $route['path'] === [$row['peer'], $row['station']];
                if ($partial || $reverse === $route['path']) {
                    $matches[$id] = $partial ? 'RELAY_ACK' : 'DESTINATION_ACK';
                }
            }
            if (count($matches) !== 1) {
                return 'unmatched_or_ambiguous_ack';
            }
            $id = array_key_first($matches);
            $row = &$rows[$id];
            $state = $matches[$id];
            if (isset($row[$state]) || isset($row['DESTINATION_ACK']) || $utc < $row['submitted']) {
                return 'duplicate_or_stale_ack';
            }
            $row[$state] = $now;
            if ($row['role'] === 'via') {
                $match = [$id, $state];
            } elseif (!empty($card['js8_relay']['return_ack']) && !empty($card['js8_relay']['forward'])
                && CM_FIDO_JS8_Relay::denied($card, $row, 'from', $band) === '') {
                $wire = CM_FIDO_JS8_Relay::wire($route, $row['station'], 'ACK');
                if ($wire !== '') {
                    $row['pending'] = $wire;
                    $row['stage'] = 'return_waiting';
                    $row['expires'] = min($row['return_until'], $now + 60 * $card['js8_relay']['query_minutes']);
                    unset($row['expired']);
                    return 'return_queued';
                }
            }
            return $state;
        });
        if ($match && $result === $match[1]) {
            CM_FIDO_JS8_Relay_Outbox::update($match[0], $match[1], $now);
        }
        return $result;
    }

    /** Read only eligible work. A reservation is consumed before the first socket write. */
    public static function next(int $port, int $now): ?array
    {
        $job = null;
        if (!is_file(CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/relay.json')) {
            return null;
        }
        $result = self::change($now, static function (array &$rows) use (&$job, $port, $now): string {
            foreach ($rows as $id => $row) {
                if ($row['port'] === $port && isset($row['pending']) && $row['expires'] > $now && ($row['due'] ?? 0) <= $now) {
                    $job = ['id'=>$id, 'kind'=>'relay', 'record'=>$row, 'destination'=>explode('>', $row['pending'], 2)[0]];
                    break;
                }
            }
            return '';
        });
        return $result === '' ? $job : null;
    }

    public static function delayedLimit(array $card, int $now): bool
    {
        return self::change($now, static function (array &$rows) use ($card, $now): string {
            $count = 0;
            foreach ($rows as $row) {
                if ($row['port'] === $card['portnum'] && $row['role'] === 'from' && ($row['submitted'] ?? 0) > $now - 3600
                    && ($row['submitted'] > $now - $card['js8_relay']['interval'] || ++$count >= $card['js8_relay']['hourly'])) {
                    return 'rate_limit';
                }
            }
            return '';
        }) !== '';
    }

    /** Waiting for evidence does not consume a radio attempt. Never restore a claimed line. */
    public static function delay(array $job, int $now, bool $attempt): void
    {
        self::change($now, static function (array &$rows) use ($job, $now, $attempt): string {
            $id = $job['id'];
            if (isset($rows[$id]['pending']) && $rows[$id] === $job['record']) {
                if ($attempt && ++$rows[$id]['attempts'] >= $job['max_attempts']) {
                    unset($rows[$id]['pending']);
                    $rows[$id]['stage'] = 'failed';
                } else {
                    $rows[$id]['due'] = $now + $job['retry_delay'];
                }
            }
            return '';
        });
    }

    public static function discard(int $port, bool $returnsOnly, int $now): void
    {
        if (!is_file(CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/relay.json')) {
            return;
        }
        self::change($now, static function (array &$rows) use ($port, $returnsOnly): string {
            foreach ($rows as &$row) {
                if ($row['port'] === $port && isset($row['pending']) && (!$returnsOnly || $row['stage'] === 'return_waiting')) {
                    unset($row['pending']);
                    $row['stage'] = 'cancelled';
                }
            }
            return '';
        });
    }

    public static function claim(array $job, int $now, bool $send): bool
    {
        return self::change($now, static function (array &$rows) use ($job, $now, $send): string {
            $id = $job['id'];
            if (!isset($rows[$id]['pending']) || $rows[$id] !== $job['record'] || $rows[$id]['expires'] <= $now) {
                return 'stale';
            }
            unset($rows[$id]['pending']);
            $rows[$id]['stage'] = $send ? 'submitting' : 'rejected';
            if ($send && !empty($job['delayed'])) {
                $rows[$id]['return_until'] = $now + $job['return_seconds'];
                $rows[$id]['dedup_until'] = $now + $job['duplicate_seconds'];
                $rows[$id]['expires'] = $now + $job['message_seconds'];
            }
            return '';
        }) === '';
    }

    public static function stage(array $job, string $stage, int $now): void
    {
        if (!isset($job['id']) || (empty($job['automatic']) && empty($job['cross']) && ($job['kind'] ?? '') !== 'relay' && !str_starts_with($job['command'] ?? '', '>'))
            || !in_array($stage, ['submitted','started','ended','interrupted'], true)) {
            return;
        }
        self::change($now, static function (array &$rows) use ($job, $stage, $now): string {
            $id = $job['id'];
            if (isset($rows[$id]) && $rows[$id]['expires'] > $now) {
                $returning = ($job['record']['stage'] ?? '') === 'return_waiting';
                if (!$returning && isset($rows[$id]['DESTINATION_ACK'])) {
                    return '';
                }
                if ($stage === 'submitted' && !$returning) {
                    $rows[$id]['submitted'] = $now;
                }
                $rows[$id]['stage'] = ($returning ? 'return_' : '') . $stage;
                $rows[$id]['updated'] = $now;
            }
            return '';
        });
    }

    public static function sweep(int $now): void
    {
        if ($now >= self::$sweep) {
            self::$sweep = $now + 60;
            CM_FIDO_JS8_Relay_Outbox::prune($now);
            if (is_file(CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/relay.json')) {
                self::change($now, static fn(): string => '');
            }
        }
    }

    // phpcs:disable WordPress.WP.AlternativeFunctions -- Private service state requires local locking and atomic replacement.
    private static function change(int $now, callable $update): string
    {
        $file = CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/relay.json';
        $error = 'ledger_unavailable';
        if (is_link($file . '.lock') || !($lock = @fopen($file . '.lock', 'c'))) {
            return $error;
        }
        $temp = '';
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB) || is_link($file)) {
                return $error;
            }
            clearstatcache(true, $file);
            $raw = file_exists($file) ? @file_get_contents($file, false, null, 0, 8388609) : '[]';
            if (!is_string($raw) || strlen($raw) > 8388608) {
                return $error;
            }
            $rows = json_decode($raw, true, 8);
            if (!is_array($rows)) {
                return $error;
            }
            $before = $rows;
            foreach ($rows as $id => $row) {
                if (!is_array($row) || !isset($row['fingerprint'], $row['role'], $row['port'], $row['time'],
                    $row['expires'], $row['dedup_until'], $row['return_until'])) {
                    return $error;
                }
                if (max($row['expires'], $row['dedup_until'], $row['return_until'], $row['time'] + 3600) <= $now) {
                    unset($rows[$id]);
                } else {
                    if ($row['expires'] <= $now) {
                        $rows[$id]['expired'] = true;
                        unset($rows[$id]['pending']);
                    }
                    if ($row['return_until'] <= $now) {
                        unset($rows[$id]['reverse']);
                    }
                }
            }
            $result = $update($rows);
            if ($before === $rows) {
                return $result;
            }
            $json = wp_json_encode($rows);
            $name = $file . '.' . wp_generate_uuid4();
            if (!is_string($json) || strlen($json) > 8388608 || !($out = @fopen($name, 'xb'))) {
                return $error;
            }
            $temp = $name;
            $ok = chmod($name, 0600) && fwrite($out, $json) === strlen($json) && fflush($out);
            fclose($out);
            if (!$ok || !rename($name, $file)) {
                return $error;
            }
            $temp = '';
            return $result;
        } finally {
            if ($temp !== '') {
                @unlink($temp);
            }
            fclose($lock);
        }
    }
    // phpcs:enable WordPress.WP.AlternativeFunctions
}
