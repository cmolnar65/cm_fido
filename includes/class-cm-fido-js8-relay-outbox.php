<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Small shared status index. No message bodies. Only the originating login can track or cancel. */
final class CM_FIDO_JS8_Relay_Outbox
{
    private const OPTION = 'cm_fido_js8_relay_outbox';
    private const QUEUED = ['ROUTE_SELECTED', 'WAITING_RADIO'];

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Cross-process compare-and-swap must bypass option caches.
    private static function change(int $now, callable $edit, bool $create = false): ?string
    {
        global $wpdb;
        for ($i = 0; $i < 4; ++$i) {
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
            if ($raw === null && !$create) {
                $empty = [];
                return $edit($empty);
            }
            if ($raw === null) {
                if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,'[]','no')",
                    $wpdb->options, self::OPTION)) === false) {
                    return null;
                }
                continue;
            }
            $rows = json_decode($raw, true, 8);
            if (!is_array($rows)) {
                return null;
            }
            foreach ($rows as $id => &$row) {
                if ($row['time'] + 86400 <= $now) {
                    unset($rows[$id]);
                } elseif ($row['expires'] <= $now) {
                    if (in_array($row['state'], self::QUEUED, true)) {
                        $row['state'] = 'FAILED';
                        $row['reason'] = 'queue_expired';
                    } elseif (in_array($row['state'], ['SUBMITTING','SUBMITTED'], true)) {
                        $row['state'] = 'UNCONFIRMED';
                    }
                }
            }
            unset($row);
            $result = $edit($rows);
            $json = wp_json_encode($rows);
            if (!is_string($json)) {
                return null;
            }
            if ($raw === $json || $wpdb->query($wpdb->prepare(
                'UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s',
                $wpdb->options, $json, self::OPTION, $raw)) === 1) {
                return $result;
            }
        }
        return null;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery

    public static function add(array $job, array $route, int $now): ?string
    {
        return self::change($now, static function (array &$rows) use ($job, $route, $now): ?string {
            if (count($rows) >= 1024) {
                return null;
            }
            do {
                $number = (string) wp_rand(1000000, 9999999);
            } while (isset($rows[$number]));
            $rows[$number] = array_intersect_key($job, array_flip(['id','user','packet','port','operator','expires']))
                + ['path'=>$route['path'], 'kind'=>$route['kind'], 'time'=>$now, 'state'=>'ROUTE_SELECTED'];
            return $number;
        }, true);
    }

    public static function update(string $id, string $state, int $now, string $reason = '', int $expires = 0): bool
    {
        return self::change($now, static function (array &$rows) use ($id, $state, $reason, $expires): string {
            foreach ($rows as &$row) {
                if ($row['id'] !== $id) {
                    continue;
                }
                $allowed = match ($state) {
                    'FAILED','UNCONFIRMED' => ['ROUTE_SELECTED','WAITING_RADIO','SUBMITTING','SUBMITTED'],
                    'SUBMITTED' => ['SUBMITTING'],
                    'DESTINATION_ACK' => ['SUBMITTED','UNCONFIRMED','RELAY_ACK'],
                    'RELAY_ACK' => ['SUBMITTED','UNCONFIRMED'],
                    default => self::QUEUED,
                };
                if (!in_array($row['state'], $allowed, true)) {
                    return '';
                }
                $row['state'] = $state;
                $row['reason'] = $reason;
                if ($expires > 0) {
                    $row['expires'] = $expires;
                }
                return 'ok';
            }
            return '';
        }) === 'ok';
    }

    public static function console(int $user, int $packet, int $port, string $verb, string $number, int $now): string
    {
        $operator = CM_FIDO_JS8_Queries::operator($user, $packet);
        if ($operator === '' || ($user <= 0 && $packet <= 0)) {
            return 'Verified operator required.';
        }
        $cancelled = '';
        $result = self::change($now, static function (array &$rows) use ($user, $packet, $port, $verb, $number, $operator, &$cancelled): string {
            $cancelled = '';
            $lines = [];
            foreach (array_reverse($rows, true) as $key => $row) {
                if ($row['user'] !== $user || $row['packet'] !== $packet || $row['port'] !== $port
                    || $row['operator'] !== $operator || ($verb !== 'OUTBOX' && (string) $key !== $number)) {
                    continue;
                }
                if ($verb === 'CANCEL') {
                    if (!in_array($row['state'], self::QUEUED, true)) {
                        return '#' . $key . ' cannot be cancelled (' . $row['state'] . ').';
                    }
                    $rows[$key]['state'] = 'CANCELLED';
                    $cancelled = $row['id'];
                    return '#' . $key . ' CANCELLED';
                }
                $lines[] = '#' . $key . ' ' . gmdate('H:i:s', $row['time']) . ' UTC ' . $row['state']
                    . ' ' . implode('>', $row['path']) . ' ' . $row['kind'];
                if ($verb === 'TRACK') {
                    $lines[] = $row['reason'] ?? '';
                    $lines[] = 'ACKs are path observations. Storage and reading are unverified.';
                }
                if (count($lines) >= 10) {
                    break;
                }
            }
            return $lines ? implode("\n", array_filter($lines)) : 'No matching relay on this port.';
        });
        if ($result !== null && $cancelled !== '') {
            CM_FIDO_JS8_Queries::releaseCancelled($cancelled);
        }
        return $result ?? 'Relay tracking unavailable.';
    }

    public static function prune(int $now): void
    {
        self::change($now, static fn(): string => '');
    }
}
