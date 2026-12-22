<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Worker-only reservations. Serialize across all ports so a changed path cannot bypass deduplication. */
final class CM_FIDO_JS8_Relay_Ledger
{
    private const MAX_ROWS = 4096;
    private static int $sweep = 0;

    public static function reserve(array $card, array $route, string $role, string $band, int $now, array $job = []): string
    {
        $p = $card['js8_relay'];
        $id = $job['id'] ?? wp_generate_uuid4();
        $minutes = $p[in_array($route['kind'], ['query','pickup'], true) ? 'query_minutes' : 'text_minutes'];
        $record = $route + [
            'role'=>$role, 'port'=>$card['portnum'], 'band'=>$band, 'time'=>$now,
            'user'=>$job['user'] ?? 0, 'packet'=>$job['packet'] ?? 0, 'operator'=>$job['operator'] ?? '',
            'station'=>$card['station_query_callsign'], 'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),
            'stage'=>$role === 'via' ? 'reserved' : 'observed', 'expires'=>$now + $minutes * 60,
            'dedup_until'=>$now + 3600 * $p['duplicates'], 'return_until'=>$now + 3600 * $p['returns'],
        ];
        return self::change($now, static function (array &$rows) use ($record, $id, $p, $now): string {
            $recent = 0;
            foreach ($rows as $key => $old) {
                if ($key === $id || ($old['fingerprint'] === $record['fingerprint'] && $old['dedup_until'] > $now)) {
                    return 'duplicate';
                }
                if ($old['port'] === $record['port'] && $old['role'] === $record['role'] && $old['time'] > $now - 3600) {
                    if ($old['time'] > $now - $p['interval'] || ++$recent >= $p['hourly']) {
                        return 'rate_limit';
                    }
                }
            }
            if (count($rows) >= self::MAX_ROWS) {
                return 'ledger_full';
            }
            $rows[$id] = $record;
            return '';
        });
    }

    public static function stage(array $job, string $stage, int $now): void
    {
        if (!isset($job['id']) || !str_starts_with($job['command'] ?? '', '>')
            || !in_array($stage, ['submitted','started','ended','interrupted'], true)) {
            return;
        }
        self::change($now, static function (array &$rows) use ($job, $stage, $now): string {
            $id = $job['id'];
            if (isset($rows[$id]) && $rows[$id]['expires'] > $now) {
                $rows[$id]['stage'] = $stage;
                $rows[$id]['updated'] = $now;
            }
            return '';
        });
    }

    public static function sweep(int $now): void
    {
        if ($now >= self::$sweep) {
            self::$sweep = $now + 60;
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
