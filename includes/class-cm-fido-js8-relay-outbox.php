<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Bounded status index. Only pending work retains payloads. Owner tracking and sysop controls are separate. */
final class CM_FIDO_JS8_Relay_Outbox
{
    private const OPTION = 'cm_fido_js8_relay_outbox';
    private const QUEUED = ['ROUTE_SELECTED', 'WAITING_RADIO', 'WAITING_ROUTE'];

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Cross-process compare-and-swap must bypass option caches.
    // Only the process holding worker.lock consumes interactive jobs. A new
    // process may take over preflight, never a SUBMITTING or later request.
    private static ?string $owner = null;
    private static ?string $snapshot = null;
    private static array $decoded = [];
    private static array $nextDue = [];
    private static int $nextExpiry = 0;
    private static bool $hasInteractive = false;

    private static function change(int $now, callable $edit, bool $create = false): ?string
    {
        global $wpdb;
        for ($i = 0; $i < 4; ++$i) {
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
            if ($raw === null && !empty($wpdb->last_error)) {
                return null;
            }
            if ($raw === null) {
                self::$snapshot = null;
                self::$nextDue = [];
            }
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
            // Always read the live option. Reuse decoding only on exact equality,
            // including after a concurrent writer wins a compare-and-swap.
            if ($raw !== self::$snapshot) {
                $decoded = json_decode($raw, true, 8);
                if (!is_array($decoded)) { return null; }
                self::$snapshot = $raw;
                self::$decoded = $decoded;
                self::$nextExpiry = 0;
                self::$hasInteractive = str_contains($raw, '"interactive_job"');
                self::$nextDue = [];
            }
            $rows = self::$decoded;
            if ($now >= self::$nextExpiry) {
                $next = PHP_INT_MAX;
                foreach ($rows as $id => &$row) {
                    $next = min($next, $row['retain'] ?? $row['time'] + 86400);
                    if ($row['expires'] > $now) { $next = min($next, $row['expires']); }
                    if (($row['retain'] ?? $row['time'] + 86400) <= $now) {
                        unset($rows[$id]);
                    } elseif ($row['expires'] <= $now) {
                        if (in_array($row['state'], self::QUEUED, true)) {
                            $row['state'] = 'FAILED';
                            $row['reason'] = 'queue_expired';
                            $row['tx']['FAILED'] = $row['expires'];
                            unset($row['auto_job'], $row['interactive_job'], $row['owner']);
                        } elseif ($row['state'] === 'RELAY_ACK') {
                            $row['tx']['UNCONFIRMED'] ??= $row['expires'];
                        } elseif (in_array($row['state'], ['SUBMITTING','SUBMITTED'], true)) {
                            // Only the feedback deadline moves. Never extend routing or retry permissions.
                            $deadline = max($row['expires'], $row['observe_until'] ?? 0);
                            if ($deadline > $now) { $next = min($next, $deadline); }
                            if ($now >= $deadline) {
                                $row['state'] = 'UNCONFIRMED';
                                $row['tx']['UNCONFIRMED'] = $deadline;
                            }
                        }
                    }
                }
                unset($row);
                // A failed write must retry expiration against the same raw value.
                if ($rows === self::$decoded) { self::$nextExpiry = $next; }
            }
            $result = $edit($rows);
            if ($rows === self::$decoded) { return $result; }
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
            // Keep the expected response, never the message body, after submission.
            $rows[$number]['expects_ack'] = $route['kind'] === 'deposit'
                || (empty($job['group_destination']) && preg_match('/\AMSG(?: |$)/iD', $job['command'] ?? ''));
            if (!empty($job['cross'])) {
                $rows[$number] += ['cross'=>true, 'station'=>$job['station'], 'endpoint'=>$job['endpoint'],
                    'remote'=>$route['final'], 'recipient'=>$route['recipient'], 'traffic'=>$job['traffic']];
            }
            if (!empty($job['automatic'])) {
                $rows[$number]['state'] = 'WAITING_ROUTE';
                $rows[$number] += ['auto_job'=>$job, 'attempts'=>0, 'due'=>$now,
                    'retain'=>$job['expires'] + 86400, 'fingerprint'=>$route['fingerprint']];
            } else {
                $count = 0;
                foreach ($rows as $row) {
                    if (isset($row['interactive_job']) && $row['port'] === $job['port'] && ++$count >= 16) {
                        return null;
                    }
                }
                $rows[$number]['interactive_job'] = $job + ['relay_number'=>$number];
            }
            return $number;
        }, true);
    }

    /** Only the locked worker may recover its own abandoned claim, after its
     * callback verifies there is no active preflight or staged query on the port. */
    public static function takeInteractive(int $now, callable $accept, bool $recoverIdle = false): ?array
    {
        $job = null;
        self::$owner ??= bin2hex(random_bytes(16));
        $ok = self::change($now, static function (array &$rows) use ($accept, &$job, $recoverIdle): string {
            $job = null;
            if (!self::$hasInteractive) { return 'ok'; }
            $selected = null;
            $available = [];
            foreach ($rows as $key => $row) {
                if (!isset($row['interactive_job']) || (!$recoverIdle && ($row['owner'] ?? null) === self::$owner)) {
                    continue;
                }
                $port = $row['port'];
                $available[$port] ??= $accept($port);
                if (!$available[$port]) {
                    continue;
                }
                $selected ??= $key;
                // Continue an offered mailbox retrieval first, without reordering other ports.
                if ($rows[$selected]['port'] === $port
                    && preg_match('/\AQUERY MSG +[1-9][0-9]{0,18}\z/iD', $row['interactive_job']['command'])) {
                    $selected = $key;
                    break;
                }
            }
            if ($selected !== null) {
                $job = $rows[$selected]['interactive_job'];
                $rows[$selected]['owner'] = self::$owner;
                $rows[$selected]['state'] = 'WAITING_RADIO';
                $rows[$selected]['reason'] = 'worker_preflight';
                $job['claim_owner'] = self::$owner;
            }
            return 'ok';
        });
        return $ok === 'ok' ? $job : null;
    }

    public static function releaseInteractive(array $job, int $now): void
    {
        self::change($now, static function (array &$rows) use ($job): string {
            $key = $job['relay_number'];
            if (isset($rows[$key]['interactive_job']) && $rows[$key]['id'] === $job['id']
                && ($rows[$key]['owner'] ?? null) === self::$owner && self::$owner !== null) {
                unset($rows[$key]['owner']);
                $rows[$key]['reason'] = 'waiting_for_connection';
            }
            return 'ok';
        });
    }

    /** A modem stop cancels waiting interactive work. Queue HOLD never calls this. */
    public static function stopInteractive(int $port, int $now): void
    {
        self::change($now, static function (array &$rows) use ($port): string {
            foreach ($rows as &$row) {
                if ($row['port'] === $port && isset($row['interactive_job'])) {
                    unset($row['interactive_job'], $row['owner']);
                    $row['state'] = 'CANCELLED';
                    $row['reason'] = 'radio_stop';
                }
            }
            return 'ok';
        });
    }

    public static function blogs(int $port): string
    {
        return self::change(time(), static function (array &$rows) use ($port): string {
            $lines = [];
            foreach ($rows as $row) {
                $job = $row['interactive_job'] ?? [];
                if ($row['port'] === $port && !empty($job['blog_number'])) {
                    $lines[] = (!empty($job['repost']) ? 'Pending repost #' : 'Pending announcement #') . (int)$job['blog_number'];
                }
            }
            return implode(', ', $lines);
        }) ?? '';
    }

    public static function cancelPending(int $user, int $port, string $number): bool
    {
        if (!user_can($user, 'manage_options')) {
            return false;
        }
        $id = self::change(time(), static function (array &$rows) use ($port, $number): string {
            if (($rows[$number]['port'] ?? null) !== $port || !in_array($rows[$number]['state'], self::QUEUED, true)) {
                return '';
            }
            unset($rows[$number]['interactive_job'], $rows[$number]['auto_job'], $rows[$number]['owner']);
            $rows[$number]['state'] = 'CANCELLED';
            $rows[$number]['reason'] = 'sysop_cancelled';
            return $rows[$number]['id'];
        });
        if (!$id) {
            return false;
        }
        CM_FIDO_JS8_Queries::releaseCancelled($id);
        return true;
    }

    /** Peeking is safe across workers. The final compare-and-swap still owns submission. */
    public static function next(int $port, int $now): ?array
    {
        $job = null;
        $result = self::change($now, static function (array &$rows) use ($port, $now, &$job): string {
            $job = null;
            if ((self::$nextDue[$port] ?? 0) > $now) { return 'ok'; }
            $due = PHP_INT_MAX;
            foreach ($rows as $number => $row) {
                if ($row['port'] !== $port || !isset($row['auto_job'])) { continue; }
                $due = min($due, $row['due']);
                if ($row['due'] <= $now) {
                    $job = $row['auto_job'] + ['kind'=>'station-query', 'relay_number'=>(string) $number,
                        'attempts'=>$row['attempts'], 'queued'=>$row['time']];
                    break;
                }
            }
            self::$nextDue[$port] = $due;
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
                $row['tx']['FAILED'] = $now;
                unset($row['auto_job']);
            } else {
                $row['due'] = $now + $job['retry_delay'];
            }
            return '';
        });
    }

    public static function update(string $id, string $state, int $now, string $reason = '', int $expires = 0, array $path = [], array $observation = []): bool
    {
        return self::change($now, static function (array &$rows) use ($id, $state, $reason, $expires, $path, $observation, $now): string {
            foreach ($rows as &$row) {
                if ($row['id'] !== $id) {
                    continue;
                }
                if (isset($row['owner']) && $row['owner'] !== self::$owner) { return ''; }
                // Modem observations are independent of delivery and cancellation state.
                if (in_array($state, ['TRANSMITTING','TX_ACTIVE','TX COMPLETED'], true)) {
                    $previous = $state === 'TRANSMITTING' ? 'SUBMITTED' : 'TRANSMITTING';
                    if (!isset($row['tx'][$previous]) || isset($row['tx'][$state])
                        || isset($row['tx']['TX COMPLETED']) || $now < $row['tx'][$previous]) {
                        return '';
                    }
                    if ($state !== 'TX_ACTIVE') {
                        $row['tx'][$state] = $now;
                    }
                    // Allow the end event to arrive before reporting a timeout.
                    if ($state === 'TX COMPLETED') {
                        $row['observe_until'] = $now + (!empty($row['expects_ack']) ? 60 : 0);
                        // Only a completed direct request receives a fresh response window.
                        if (count($row['path'] ?? []) === 2
                            && in_array($observation['kind'] ?? '', ['ACK','SNR','HEARING','GRID','INFO','STATUS'], true)
                            && is_string($observation['station'] ?? null) && $observation['station'] !== ''
                            && is_string($observation['peer'] ?? null) && $observation['peer'] !== ''
                            && is_string($observation['endpoint'] ?? null) && $observation['endpoint'] !== '') {
                            $window = max(60, min(3600, (int) ($observation['seconds'] ?? 180)));
                            $row['observation'] = [
                                'kind'=>$observation['kind'], 'station'=>$observation['station'],
                                'peer'=>$observation['peer'], 'endpoint'=>$observation['endpoint'],
                                'start'=>$now, 'until'=>$now + $window, 'ambiguous'=>false,
                            ];
                            $row['observe_until'] = $row['expires'] = $now + $window;
                            if ($row['state'] === 'UNCONFIRMED') {
                                $row['state'] = 'SUBMITTED';
                                unset($row['tx']['UNCONFIRMED']);
                            }
                            // Overlapping indistinguishable responses must never be assigned arbitrarily.
                            foreach ($rows as &$other) {
                                $candidate = $other['observation'] ?? null;
                                if (($other['id'] ?? '') !== $id && ($other['port'] ?? null) === ($row['port'] ?? null)
                                    && in_array($other['state'] ?? '', ['SUBMITTED','UNCONFIRMED'], true)
                                    && is_array($candidate) && ($candidate['kind'] ?? '') === $observation['kind']
                                    && ($candidate['station'] ?? '') === $observation['station']
                                    && ($candidate['peer'] ?? '') === $observation['peer']
                                    && ($candidate['endpoint'] ?? '') === $observation['endpoint']
                                    && ($candidate['until'] ?? 0) > $now) {
                                    $row['observation']['ambiguous'] = true;
                                    $other['observation']['ambiguous'] = true;
                                }
                            }
                            unset($other);
                        }
                    } else {
                        // The worker accepts events through the 180th second of inactivity.
                        $row['observe_until'] = $now + 181;
                    }
                    return 'ok';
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
                if (!in_array($state, self::QUEUED, true)) {
                    unset($row['interactive_job'], $row['owner']);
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
                if (in_array($state, ['SUBMITTED','POSSIBLE_ACK','RELAY_ACK','DESTINATION_ACK','FAILED','UNCONFIRMED'], true)) {
                    $row['tx'][$state] ??= $now;
                }
                $row['state'] = $state;
                $row['reason'] = $reason;
                if ($expires > 0) {
                    $row['expires'] = $expires;
                    if (isset($row['interactive_job']) && $reason === 'receive_protection') {
                        $row['interactive_job']['rx_deadline'] = $expires;
                        $row['interactive_job']['expires'] = $expires;
                    }
                }
                return 'ok';
            }
            return '';
        }) === 'ok';
    }

    /** Latest active direct-message ACK deadline; null means the store is unavailable. */
    public static function pendingAckDeadline(int $port, string $endpoint, int $now): ?int
    {
        $deadline = 0;
        $result = self::change($now, static function (array &$rows) use ($port, $endpoint, $now, &$deadline): string {
            $deadline = 0;
            foreach ($rows as $row) {
                $o = $row['observation'] ?? null;
                if (($row['port'] ?? null) === $port && is_array($o)
                    && ($o['kind'] ?? '') === 'ACK' && ($o['endpoint'] ?? '') === $endpoint
                    && in_array($row['state'] ?? '', ['SUBMITTED','UNCONFIRMED'], true)
                    && ($o['until'] ?? 0) > $now) {
                    $deadline = max($deadline, (int) $o['until']);
                }
            }
            return 'ok';
        });
        return $result === 'ok' ? $deadline : null;
    }

    /** Match a response only to a unique, active direct request; no message text is retained. */
    public static function observeResponse(int $port, string $endpoint, string $station, string $peer,
        string $kind, int $observedAt, int $now, bool $unverified): string
    {
        if ($station === '' || $peer === '' || $station === $peer || $observedAt > $now + 5
            || $observedAt < $now - 120
            || !in_array($kind, ['ACK','SNR','HEARING','GRID','INFO','STATUS'], true)) {
            return 'ignored';
        }
        $outcome = 'ignored';
        $result = self::change($now, static function (array &$rows) use ($port, $endpoint, $station, $peer,
            $kind, $observedAt, $now, $unverified, &$outcome): string {
            $outcome = 'ignored';
            $matches = [];
            foreach ($rows as $key => $row) {
                $o = $row['observation'] ?? null;
                if (($row['port'] ?? null) === $port && is_array($o)
                    && ($o['kind'] ?? '') === $kind && ($o['endpoint'] ?? '') === $endpoint
                    && ($o['station'] ?? '') === $station && ($o['peer'] ?? '') === $peer
                    && $observedAt >= ($o['start'] ?? PHP_INT_MAX) && $observedAt <= ($o['until'] ?? 0)
                    && in_array($row['state'] ?? '', ['SUBMITTED','UNCONFIRMED'], true)) {
                    $matches[] = $key;
                }
            }
            if ($matches === []) { return 'ok'; }
            if (count($matches) !== 1 || !empty($rows[$matches[0]]['observation']['ambiguous'])) {
                foreach ($matches as $key) {
                    $rows[$key]['tx']['AMBIGUOUS_RESPONSE'] ??= $now;
                }
                $outcome = 'ambiguous';
                return 'ok';
            }
            $key = $matches[0];
            $state = $kind === 'ACK' ? 'POSSIBLE_ACK' : 'RESPONSE_OBSERVED';
            $rows[$key]['state'] = $state;
            $rows[$key]['tx'][$state] = $now;
            $rows[$key]['reason'] = $unverified ? 'unverified_observation' : 'observed_response';
            $outcome = 'matched:' . (string) ($rows[$key]['id'] ?? '');
            return 'ok';
        });
        return $result === 'ok' ? $outcome : 'unavailable';
    }

    /** Link an already delivered, explicitly addressed deposit. Never choose a mailbox from an RF path. */
    public static function reply(array $card, array $event, int $owner, int $mailId, int $now): void
    {
        if ($owner <= 0 || $mailId <= 0 || ($event['command'] ?? '') !== 'MSG TO:'
            || !CM_FIDO_JS8_Origin::eligible($card['js8_origin'] ?? [], $owner, $event['to'] ?? '')) {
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
                $rows[$key]['tx']['REPLIED'] = $now;
            }
            return '';
        });
    }

    /** Return metadata only. The browser never needs auto_job, endpoints or message content. */
    /** Read a snapshot only. Looking at Sent must not claim or expire a radio job. */
    public static function mailboxPending(int $user, int $packet = 0): array
    {
        global $wpdb;
        if ($user < 1 && !$packet) return [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current persisted outbox shared by workers and WordPress.
        $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,self::OPTION));
        $result=[];
        foreach ((array) json_decode((string)$raw,true,8) as $id=>$row) {
            if (($row['user']??0)!==$user || (!$user && ($row['packet']??0)!==$packet) || empty($row['expects_ack']) || !empty($row['tx']['TX COMPLETED'])) continue;
            $result[]=['key'=>'#'.$id,'peer'=>implode(' > ',(array)($row['path']??[])),
                'mode'=>'JS8','port'=>$row['port'],'seen'=>true,'subject'=>'JS8 request',
                'status'=>$row['state'],'stamp'=>gmdate('Y-m-d H:i:s',(int)$row['time'])];
        }
        return $result;
    }

    public static function summary(int $user, string $operator, bool $admin = false, int $sysop = 0): array
    {
        if ($admin ? !($sysop ? user_can($sysop, 'manage_options') : current_user_can('manage_options')) : ($user < 1 || $operator === '' || $user !== get_current_user_id()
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

    /** Modem events carry no request ID. Never infer delivery from a local TX. */
    private static function timeline(array $row): array
    {
        $events = [];
        foreach ($row['tx'] ?? [] as $stage => $when) {
            $elapsed = $when - ($row['tx']['TRANSMITTING'] ?? $when);
            $label = match ($stage) {
                'SUBMITTED' => (($row['port'] ?? 0) && (CM_FIDO_KISS_Port_Settings::ports()[$row['port']]['driver'] ?? '') === 'js8modem') ? 'SUBMITTED to JS8Modem' : 'SUBMITTED to JS8Call',
                'TRANSMITTING' => 'TRANSMITTING (TX started)',
                'TX COMPLETED' => sprintf('TX COMPLETED (%dm %02ds)', intdiv($elapsed, 60), $elapsed % 60)
                    . (!empty($row['expects_ack']) && $row['state'] === 'SUBMITTED' ? ' - awaiting ACK' : ''),
                'POSSIBLE_ACK' => 'ACK RECEIVED (possible direct match, no ID)',
                'RESPONSE_OBSERVED' => 'RESPONSE OBSERVED (possible match, no ID)',
                'AMBIGUOUS_RESPONSE' => 'RESPONSE OBSERVED (ambiguous; not assigned)',
                'RELAY_ACK' => 'ACK RECEIVED (first hop only)',
                'DESTINATION_ACK' => 'ACK RECEIVED (destination path)',
                'UNCONFIRMED' => 'DELIVERY UNCONFIRMED',
                'REPLIED' => 'REPLIED - check Personal Mail',
                default => $stage,
            };
            if (in_array($stage, ['FAILED','UNCONFIRMED'], true) && !empty($row['reason']) && $row['state'] === $stage) {
                $label .= ' - ' . $row['reason'];
            }
            $events[$stage] = [$when, $label];
        }
        return $events;
    }

    private static function owns(array $row, int $user, int $packet, int $port, string $operator): bool
    {
        return $row['user'] === $user && ($user > 0 || $row['packet'] === $packet)
            && $row['port'] === $port && $row['operator'] === $operator;
    }

    /** One read for all requests watched in this Console, even on quiet ports. */
    public static function feedback(int $user, int $packet, int $port, array &$watch, int $now): array
    {
        $operator = CM_FIDO_JS8_Queries::operator($user, $packet);
        if ($operator === '' || ($user <= 0 && $packet <= 0)) {
            $watch = [];
            return [];
        }
        $next = $events = [];
        $ok = self::change($now, static function (array &$rows) use ($watch, $user, $packet, $port, $operator, $now, &$next, &$events): string {
            $next = $events = [];
            foreach ($watch as $number => $seen) {
                $row = $rows[$number] ?? null;
                if (!$row || !self::owns($row, $user, $packet, $port, $operator)) {
                    continue;
                }
                $timeline = self::timeline($row);
                foreach (array_diff_key($timeline, $seen) as $stage => [$when, $label]) {
                    $events[] = [$when, '#' . $number . ' ' . $label];
                    $seen[$stage] = true;
                }
                if ($row['state'] === 'CANCELLED') {
                    $events[] = [$now, '#' . $number . ' CANCELLED' . (empty($row['reason']) ? '' : ' - ' . $row['reason'])];
                } elseif (in_array($row['state'], self::QUEUED, true)
                    || in_array($row['state'], ['SUBMITTING','SUBMITTED'], true)
                    || ($row['state'] === 'RELAY_ACK' && $row['expires'] > $now)
                    || ($row['state'] === 'UNCONFIRMED' && !empty($row['expects_ack'])
                        && ($row['observe_until'] ?? (($row['tx']['TX COMPLETED'] ?? 0) + 180)) >= $now)) {
                    $next[$number] = $seen;
                }
            }
            return 'ok';
        });
        if ($ok !== 'ok') {
            return [];
        }
        $watch = $next;
        usort($events, static fn($a, $b) => $a[0] <=> $b[0]);
        return $events;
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
                if (!self::owns($row, $user, $packet, $port, $operator) || ($verb !== 'OUTBOX' && (string) $key !== $number)) {
                    continue;
                }
                if ($verb === 'CANCEL') {
                    if (!in_array($row['state'], self::QUEUED, true)) {
                        return '#' . $key . ' cannot be cancelled (' . $row['state'] . ').';
                    }
                    unset($rows[$key]['auto_job'], $rows[$key]['interactive_job'], $rows[$key]['owner']);
                    $rows[$key]['state'] = 'CANCELLED';
                    $cancelled = $row['id'];
                    return '#' . $key . ' CANCELLED';
                }
                if ($verb === 'OUTBOX' && !isset($row['auto_job']) && $row['time'] + 86400 <= $now) {
                    continue;
                }
                $state = $row['state'];
                if ($verb === 'TRACK' && in_array($state, self::QUEUED, true)) {
                    $state = 'QUEUED / ' . $state;
                } elseif ($state === 'SUBMITTED' && isset($row['tx']['TRANSMITTING'])) {
                    $state = isset($row['tx']['TX COMPLETED']) ? 'TX COMPLETED' : 'TRANSMITTING';
                }
                $clock = gmdate('H:i:s', $row['time']) . ' UTC ';
                $lines[] = '#' . $key . ' ' . ($verb === 'OUTBOX' ? $clock : '') . $state
                    . ' ' . implode('>', $row['path']) . ' ' . $row['kind'];
                if ($verb === 'TRACK') {
                    $lines[] = $clock . 'QUEUED';
                    foreach (self::timeline($row) as [$when, $label]) {
                        $lines[] = gmdate('H:i:s', $when) . ' UTC ' . $label;
                    }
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
                    if (!isset($row['tx'][$row['state']])) {
                        $lines[] = $row['reason'] ?? '';
                    }
                    $lines[] = 'Modem events are inferred. ACKs do not prove storage or reading.';
                }
                if (count($lines) >= 10) {
                    break;
                }
            }
            return $lines ? implode("\n", array_filter($lines)) : 'No matching request on this port.';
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
