<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Bounded status index. Only unclaimed automatic requests retain their payload. Only the originating login can track or cancel. */
final class CM_FIDO_JS8_Relay_Outbox
{
    private const OPTION = 'cm_fido_js8_relay_outbox';
    private const QUEUED = ['ROUTE_SELECTED', 'WAITING_RADIO', 'WAITING_ROUTE'];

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
                if (($row['retain'] ?? $row['time'] + 86400) <= $now) {
                    unset($rows[$id]);
                } elseif ($row['expires'] <= $now) {
                    if (in_array($row['state'], self::QUEUED, true)) {
                        $row['state'] = 'FAILED';
                        $row['reason'] = 'queue_expired';
                        unset($row['auto_job']);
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
            if (!empty($job['cross'])) {
                foreach ($rows as $other) {
                    if (!empty($other['cross']) && $other['port'] === $job['port'] && $other['expires'] > $now
                        && $other['remote'] === $route['final'] && !in_array($other['state'], ['FAILED','CANCELLED','REPLIED'], true)) {
                        return null; // Native replies do not carry transaction IDs.
                    }
                }
            }
            if (!empty($job['automatic'])) {
                foreach ($rows as $existing) {
                    if (isset($existing['auto_job']) && $existing['fingerprint'] === $route['fingerprint']) {
                        return null;
                    }
                }
            }
            do {
                $number = (string) wp_rand(1000000, 9999999);
            } while (isset($rows[$number]));
            $rows[$number] = array_intersect_key($job, array_flip(['id','user','packet','port','operator','expires']))
                + ['path'=>$route['path'], 'kind'=>$route['kind'], 'time'=>$now, 'state'=>'ROUTE_SELECTED'];
            if (!empty($job['cross'])) {
                $rows[$number] += ['cross'=>true, 'station'=>$job['station'], 'endpoint'=>$job['endpoint'],
                    'remote'=>$route['final'], 'recipient'=>$route['recipient'], 'traffic'=>$job['traffic']];
            }
            if (!empty($job['automatic'])) {
                $rows[$number]['state'] = 'WAITING_ROUTE';
                $rows[$number] += ['auto_job'=>$job, 'attempts'=>0, 'due'=>$now,
                    'retain'=>$job['expires'] + 86400, 'fingerprint'=>$route['fingerprint']];
            }
            return $number;
        }, true);
    }

    /** Peeking is safe across workers. The final compare-and-swap still owns submission. */
    public static function next(int $port, int $now): ?array
    {
        $job = null;
        $result = self::change($now, static function (array &$rows) use ($port, $now, &$job): string {
            $job = null;
            foreach ($rows as $number => $row) {
                if ($row['port'] === $port && isset($row['auto_job']) && $row['due'] <= $now) {
                    $job = $row['auto_job'] + ['kind'=>'station-query', 'relay_number'=>(string) $number,
                        'attempts'=>$row['attempts'], 'queued'=>$row['time']];
                    break;
                }
            }
            return 'ok';
        });
        return $result === 'ok' ? $job : null;
    }

    public static function defer(array $job, int $now, string $reason, bool $attempt): void
    {
        self::change($now, static function (array &$rows) use ($job, $now, $reason, $attempt): string {
            $key = $job['relay_number'];
            if (!isset($rows[$key]['auto_job']) || $rows[$key]['id'] !== $job['id']) {
                return '';
            }
            $row = &$rows[$key];
            $row['reason'] = $reason;
            $row['state'] = $attempt ? 'WAITING_RADIO' : 'WAITING_ROUTE';
            if ($attempt && ++$row['attempts'] >= $job['max_attempts']) {
                $row['state'] = 'FAILED';
                unset($row['auto_job']);
            } else {
                $row['due'] = $now + $job['retry_delay'];
            }
            return '';
        });
    }

    public static function update(string $id, string $state, int $now, string $reason = '', int $expires = 0, array $path = []): bool
    {
        return self::change($now, static function (array &$rows) use ($id, $state, $reason, $expires, $path, $now): string {
            foreach ($rows as &$row) {
                if ($row['id'] !== $id) {
                    continue;
                }
                $allowed = match ($state) {
                    'FAILED','UNCONFIRMED' => array_merge(self::QUEUED, ['SUBMITTING','SUBMITTED']),
                    'SUBMITTED' => ['SUBMITTING'],
                    'DESTINATION_ACK' => ['SUBMITTED','UNCONFIRMED','RELAY_ACK'],
                    'RELAY_ACK','POSSIBLE_ACK' => ['SUBMITTED','UNCONFIRMED'],
                    default => self::QUEUED,
                };
                if (!in_array($row['state'], $allowed, true)) {
                    return '';
                }
                if (isset($row['auto_job']) && !in_array($state, self::QUEUED, true)) {
                    unset($row['auto_job']);
                    $row['retain'] = $now + 86400;
                    if ($state === 'SUBMITTING') {
                        ++$row['attempts'];
                        $row['path'] = $path;
                    }
                }
                if ($state === 'SUBMITTED' && !empty($row['cross'])) {
                    $row['submitted'] = $now;
                    $row['retain'] = $now + 86400;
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

    /** Link an already delivered, explicitly addressed deposit. Never choose a mailbox from an RF path. */
    public static function reply(array $card, array $event, int $owner, int $mailId, int $now): void
    {
        if ($owner <= 0 || $mailId <= 0 || ($event['command'] ?? '') !== 'MSG TO:'
            || empty($card['js8_origin']['enabled']) || ($card['js8_origin']['users'][$owner]['call'] ?? '') !== $event['to']) {
            return;
        }
        self::change($now, static function (array &$rows) use ($card, $event, $owner, $mailId, $now): string {
            $matches = [];
            foreach ($rows as $key => $row) {
                if (isset($row['submitted']) && $row['user'] === $owner && $row['operator'] === $event['to']
                    && $row['port'] === $card['portnum'] && $row['station'] === $event['station']
                    && $row['endpoint'] === CM_FIDO_RF_Beacon::endpoint($card)
                    && ($row['recipient'] ?: $row['remote']) === $event['from']
                    && $row['submitted'] <= $now && $row['submitted'] + 86400 > $now
                    && $event['utc'] >= $row['submitted'] * 1000 && $event['utc'] <= ($now + 5) * 1000) {
                    $matches[] = $key;
                }
            }
            if (count($matches) === 1) {
                $key = $matches[0];
                $rows[$key]['reply'] ??= $mailId;
                $rows[$key]['state'] = 'REPLIED';
            }
            return '';
        });
    }

    /** Return metadata only. The browser never needs auto_job, endpoints or message content. */
    public static function summary(int $user, string $operator, bool $admin = false): array
    {
        if ($admin ? !current_user_can('manage_options') : ($user < 1 || $operator === '' || $user !== get_current_user_id()
            || CM_FIDO_JS8_Queries::operator($user, 0) !== $operator)) {
            return [];
        }
        $result = [];
        $ok = self::change(time(), static function (array &$rows) use ($admin, $user, $operator, &$result): string {
            $result = [];
            foreach (array_reverse($rows, true) as $id => $row) {
                if (!$admin && ($row['user'] !== $user || $row['operator'] !== $operator)) {
                    continue;
                }
                $result[$id] = ['number'=>$id, 'cancel'=>in_array($row['state'], self::QUEUED, true)]
                    + array_intersect_key($row, array_flip(['port','time','operator','path','kind','state','reason','attempts','due','expires','reply']));
            }
            return 'ok';
        });
        return $ok === 'ok' ? $result : [];
    }

    public static function console(int $user, int $packet, int $port, string $verb, string $number, int $now): string
    {
        $operator = CM_FIDO_JS8_Queries::operator($user, $packet);
        if ($operator === '' || ($user <= 0 && $packet <= 0)) {
            return 'Verified operator required.';
        }
        $cancelled = '';
        $result = self::change($now, static function (array &$rows) use ($user, $packet, $port, $verb, $number, $operator, $now, &$cancelled): string {
            $cancelled = '';
            $lines = [];
            foreach (array_reverse($rows, true) as $key => $row) {
                if ($row['user'] !== $user || ($user === 0 && $row['packet'] !== $packet) || $row['port'] !== $port
                    || $row['operator'] !== $operator || ($verb !== 'OUTBOX' && (string) $key !== $number)) {
                    continue;
                }
                if ($verb === 'CANCEL') {
                    if (!in_array($row['state'], self::QUEUED, true)) {
                        return '#' . $key . ' cannot be cancelled (' . $row['state'] . ').';
                    }
                    unset($rows[$key]['auto_job']);
                    $rows[$key]['state'] = 'CANCELLED';
                    $cancelled = $row['id'];
                    return '#' . $key . ' CANCELLED';
                }
                if ($verb === 'OUTBOX' && !isset($row['auto_job']) && $row['time'] + 86400 <= $now) {
                    continue;
                }
                $lines[] = '#' . $key . ' ' . gmdate('H:i:s', $row['time']) . ' UTC ' . $row['state']
                    . ' ' . implode('>', $row['path']) . ' ' . $row['kind'];
                if ($verb === 'TRACK') {
                    if (!empty($row['cross'])) {
                        $lines[] = 'Caller ' . $row['operator'] . ' / RF station ' . $row['station']
                            . ($row['recipient'] !== '' ? ' / recipient ' . $row['recipient'] : '');
                        if (isset($row['reply'])) {
                            $lines[] = 'Addressed reply in Personal Mail #' . $row['reply'];
                        }
                    }
                    if (isset($row['attempts'])) {
                        $lines[] = 'Automatic / attempts ' . $row['attempts'] . (isset($row['auto_job'])
                            ? ' / check ' . gmdate('H:i:s', $row['due']) . ' UTC / expires ' . gmdate('m-d H:i', $row['expires']) . ' UTC' : '');
                    }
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
