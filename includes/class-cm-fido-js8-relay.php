<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-routing.php';
require_once __DIR__ . '/class-cm-fido-js8-origin.php';

/** Native path syntax and port policy. A received path never establishes user identity or mailbox rights. */
final class CM_FIDO_JS8_Relay
{
    private const CALL = '~\A(?:[A-Z0-9]{1,4}/)?[A-Z0-9]{1,2}[0-9][A-Z]{1,3}(?:/[A-Z0-9]{1,4})?\z~D';
    private const LIMITS = [
        'hops' => [1, 1, 3], 'interval' => [120, 1, 3600], 'hourly' => [10, 1, 100],
        'duplicates' => [24, 1, 168], 'returns' => [24, 1, 168],
        'text_minutes' => [5, 1, 60], 'query_minutes' => [2, 1, 60],
        'attempts' => [3, 1, 5], 'retry_minutes' => [15, 1, 1440],
        'queue_hours' => [24, 1, 168], 'store_hours' => [72, 1, 168], 'route_minutes' => [60, 1, 1440],
    ];

    private static function switches(): array
    {
        return [
            'automatic' => __('Allow automatic path selection for Console SEND', 'anything-goes-bbs'),
            'via' => __('Allow relays for manual paths and automatic SEND', 'anything-goes-bbs'),
            'from' => __('Assess incoming requests (observe only unless forwarding is enabled)', 'anything-goes-bbs'),
            'forward' => __('Forward eligible incoming requests once over RF', 'anything-goes-bbs'),
            'return_ack' => __('Return a matching destination ACK over the recorded reverse path', 'anything-goes-bbs'),
            'native_off' => __('I have disabled native relaying on this JS8Call profile', 'anything-goes-bbs'),
            'multi' => __('Allow multiple relay stations within the hop limit', 'anything-goes-bbs'),
            'text' => __('Directed text', 'anything-goes-bbs'),
            'query' => __('Station queries', 'anything-goes-bbs'),
            'deposit' => __('Message deposits', 'anything-goes-bbs'),
            'pickup' => __('Mailbox queries and retrieval', 'anything-goes-bbs'),
            'store' => __('Persist outgoing SEND mailbox deposits until a path is available', 'anything-goes-bbs'),
            'delayed' => __('Hold eligible incoming mailbox deposits until the next hop is reachable', 'anything-goes-bbs'),
        ];
    }

    /** Match all portable variants of a blocked call. Invalid edits must not clear prior blocks. */
    public static function blacklist(string $rules, bool $users = false): ?array
    {
        if (strlen($rules) > 16384) {
            return null;
        }
        $blocked = [];
        foreach (preg_split('/\r\n?|\n/', $rules) as $line) {
            $entry = strtoupper(trim($line));
            if ($entry === '') {
                continue;
            }
            if ($users && ctype_digit($entry)) {
                if ((int)$entry < 1 || (string)(int)$entry !== $entry) {
                    return null;
                }
                $blocked[(int)$entry] = true;
            } elseif (preg_match(self::CALL, $entry) || ($users && CM_FIDO_JS8_Received::hearingCall($entry)
                && preg_match('/[A-Z]/', $entry))) {
                $blocked[self::base($entry)] = true;
            } else {
                return null;
            }
        }
        return $blocked;
    }

    public static function blocked(array $policy, string $call): bool
    {
        $base = self::base($call);
        return isset($policy['blocked'][$base]) || ($policy['exclude_operator'] ?? null) === $base;
    }

    public static function blockedPath(array $policy, array $route): bool
    {
        foreach (array_merge($route['path'], [$route['recipient'] ?? '']) as $call) {
            if ($call !== '' && self::blocked($policy, $call)) {
                return true;
            }
        }
        return false;
    }

    private static function labels(): array
    {
        return [
            'hops'=>__('Relay stations', 'anything-goes-bbs'), 'interval'=>__('Minimum seconds apart', 'anything-goes-bbs'),
            'hourly'=>__('Requests per hour', 'anything-goes-bbs'), 'duplicates'=>__('Duplicate hours', 'anything-goes-bbs'),
            'returns'=>__('Return path hours', 'anything-goes-bbs'), 'text_minutes'=>__('Message minutes', 'anything-goes-bbs'),
            'query_minutes'=>__('Query minutes', 'anything-goes-bbs'), 'attempts'=>__('Attempts', 'anything-goes-bbs'),
            'retry_minutes'=>__('Retry minutes', 'anything-goes-bbs'), 'queue_hours'=>__('Queue hours', 'anything-goes-bbs'),
            'store_hours'=>__('Store hours', 'anything-goes-bbs'), 'route_minutes'=>__('Route minutes', 'anything-goes-bbs'),
        ];
    }

    public static function settings(array $input, array $prior = [], ?array &$warnings = null, bool $confirmed = true): ?array
    {
        $errors = [];
        $policy = [];
        foreach (self::switches() as $key => $label) {
            $policy[$key] = ($input[$key] ?? '') === '1';
        }
        foreach (self::LIMITS as $key => [$default, $min, $max]) {
            $value = $input[$key] ?? (string) $default;
            if (!is_string($value) || !ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
                /* translators: 1: relay field name, 2: minimum, 3: maximum. */
                $errors[] = sprintf(__('Relay %1$s must be between %2$d and %3$d.', 'anything-goes-bbs'), self::labels()[$key], $min, $max);
                $value = $prior[$key] ?? $default;
            }
            $policy[$key] = (int) $value;
        }
        $rows = $input['rules'] ?? '';
        $policy['blocked'] = is_string($rows) ? self::blacklist($rows) : null;
        if ($policy['blocked'] === null) {
            $errors[] = __('Invalid relay blacklist. Leave it blank or enter one callsign per line. The list was not changed and new relay roles were not enabled.', 'anything-goes-bbs');
            $policy['blocked'] = $prior['blocked'] ?? [];
            // Never open a new route against an unintended empty blacklist.
            foreach (['automatic','via','from','forward','return_ack','delayed'] as $key) {
                $policy[$key] = $policy[$key] && !empty($prior[$key]);
            }
        }
        // Resolve dependencies in order. Disabling a prerequisite must also stop dependent activity.
        if ($policy['from'] && (!$confirmed || !$policy['native_off'])) {
            if (!$confirmed) {
                $errors[] = __('Incoming assessment is off. Select BBS managed and confirm ownership first.', 'anything-goes-bbs');
            }
            if (!$policy['native_off']) {
                $errors[] = __('Incoming assessment is off. Disable native relaying in JS8Call and confirm it on the port.', 'anything-goes-bbs');
            }
            $policy['from'] = false;
        }
        if ($policy['forward'] && !$policy['from']) {
            $errors[] = __('Forwarding is off because incoming assessment is off.', 'anything-goes-bbs');
            $policy['forward'] = false;
        }
        if ($policy['return_ack'] && !$policy['forward']) {
            $errors[] = __('ACK return is off because forwarding is off.', 'anything-goes-bbs');
            $policy['return_ack'] = false;
        }
        if ($policy['delayed'] && (!$policy['forward'] || !$policy['deposit'])) {
            $errors[] = __('Delayed inbound mail is off. Enable forwarding and message deposits to use it.', 'anything-goes-bbs');
            $policy['delayed'] = false;
        }
        if ($warnings === null) {
            return $errors ? null : $policy;
        }
        array_push($warnings, ...$errors);
        return $policy;
    }

    public static function render(array $policy): void
    {
        echo '<details><summary>' . esc_html__('JS8 relay permissions and limits', 'anything-goes-bbs') . '</summary>';
        echo '<p>' . esc_html__('Both roles default off. Inbound assessment requires confirmed BBS ownership and native relay off. Forwarding and ACK return require separate opt-ins. Existing observation settings stay passive. Group relays are disabled. For a different caller callsign, enable cross-callsign transmissions separately.', 'anything-goes-bbs') . '</p>';
        foreach (self::switches() as $key => $label) {
            echo '<label><input type="checkbox" name="kiss_port[js8_relay][' . esc_attr($key) . ']" value="1" '
                . checked(!empty($policy[$key]), true, false) . '> ' . esc_html($label) . '</label><br>';
        }
        $rows = array_keys($policy['blocked'] ?? []);
        echo '<p><label>' . esc_html__('Relay station blacklist (optional). Enter one blocked callsign per line. Example placeholder XX9XXX.', 'anything-goes-bbs')
            . '<br><textarea name="kiss_port[js8_relay][rules]" rows="5" class="large-text code">' . esc_textarea(implode("\n", $rows)) . '</textarea></label></p>';
        echo '<p>' . esc_html__('Blank permits all stations for enabled roles and traffic. A base callsign block covers portable variants, both directions, automatic SEND paths and deposit recipients. Ordinary direct sends are separate. Queue hours apply to outgoing mail and store hours to incoming mail. Attempts and retry minutes apply before RF submission.', 'anything-goes-bbs') . '</p>';
        $labels = self::labels();
        foreach (self::LIMITS as $key => [$default, $min, $max]) {
            echo '<label>' . esc_html($labels[$key]) . ' <input type="number" name="kiss_port[js8_relay][' . esc_attr($key)
                . ']" min="' . (int) $min . '" max="' . (int) $max . '" value="' . (int) ($policy[$key] ?? $default) . '"></label> ';
        }
        echo '</details>';
    }

    /** Parse the native forward chain and trailing history in transmission order. */
    public static function parse(string $local, string $peer, string $command, bool $incoming, ?string &$payload = null): ?array
    {
        if (!preg_match(self::CALL, $peer) || !preg_match(self::CALL, $local)
            || !str_starts_with($command, '>') || strlen($command) > 512 || preg_match('/[^\x20-\x7e]/', $command)) {
            return null;
        }
        $parts = preg_split('/ +(?:\*DE\*|VIA) +/', strtoupper(trim(substr($command, 1))));
        $body = array_shift($parts);
        if ((!$incoming && $parts) || str_contains($body, '*DE*') || preg_match('/\bVIA\b/', $body)) {
            return null;
        }
        $past = $incoming ? array_merge($parts, [$peer, $local]) : [$local, $peer];
        $path = $past;
        while (preg_match('/\A([^ >]+)(?:>| +)(.*)\z/D', $body, $m) && preg_match(self::CALL, $m[1])) {
            $path[] = $m[1];
            $body = ltrim($m[2]);
        }
        $seen = [];
        foreach ($path as $call) {
            if (!preg_match(self::CALL, $call)) {
                return null;
            }
            $base = self::base($call);
            if (isset($seen[$base])) {
                return null;
            }
            $seen[$base] = true;
        }
        if (preg_match('~^(?:[A-Z0-9]{1,4}/)?[A-Z0-9]{1,2}[0-9](?:/[A-Z0-9]{1,4})? ~', $body)
            || $body === '' || str_contains($body, '>') || str_starts_with($body, '@') || count($path) > 5) {
            return null;
        }
        $kind = match (true) {
            (bool) preg_match('/^MSG(?: |$)/', $body) => 'deposit',
            (bool) preg_match('/^QUERY +MSG/', $body) => 'pickup',
            (bool) preg_match('/^(?:QUERY |[A-Z]+\?|BULL |HEARING |SNR |INFO |GRID |STATUS |HB\b|ACK\b)/', $body),
            str_ends_with($body, '?') => 'query',
            default => 'text',
        };
        if ($body === 'MSG' || ($kind === 'pickup' && !preg_match('/^QUERY +(?:MSGS\??|MSG +[1-9][0-9]{0,18})$/D', $body))) {
            return null;
        }
        $recipient = '';
        if (preg_match('/^MSG +TO:/', $body)) {
            if (!preg_match('/^MSG +TO: *([^ ]+) +.+$/', $body, $match)
                || !preg_match(self::CALL, $match[1]) || isset($seen[self::base($match[1])])) {
                return null;
            }
            $recipient = $match[1];
        }
        $payload = $body;
        $origin = $path[0];
        $final = end($path);
        $reverse = $incoming ? array_reverse(array_slice($past, 0, -1)) : array_reverse(array_slice($path, 0, -1));
        $fingerprint = hash('sha256', implode('|', [self::base($origin), self::base($final), preg_replace('/ +/', ' ', $body)]));
        return compact('origin', 'peer', 'final', 'recipient', 'path', 'reverse', 'kind', 'fingerprint');
    }

    /** Build only the remaining native path. History is always derived from parsed stations. */
    public static function wire(array $route, string $local, string $body): string
    {
        $at = array_search($local, $route['path'], true);
        if ($at === false || $at === 0 || $local === $route['final'] || $body === '') {
            return '';
        }
        $next = array_slice($route['path'], $at + 1);
        $history = array_slice($route['path'], 0, $at);
        $value = implode('>', $next) . '>' . $body . ' *DE* ' . implode(' *DE* ', $history);
        return strlen($value) <= 512 ? $value : '';
    }

    public static function validPending(array $row): bool
    {
        if ($row['stage'] === 'return_waiting') {
            $path = array_reverse($row['path']);
            return isset($row['DESTINATION_ACK']) && $row['pending'] === self::wire(
                ['path'=>$path, 'final'=>$row['origin']], $row['station'], 'ACK');
        }
        $suffix = ' *DE* ' . $row['peer'];
        if ($row['stage'] !== 'waiting' || !str_ends_with($row['pending'], $suffix)) {
            return false;
        }
        $command = '>' . substr($row['pending'], 0, -strlen($suffix));
        $route = self::parse($row['station'], $row['peer'], $command, true, $body);
        return $route && $route['path'] === $row['path'] && $route['fingerprint'] === $row['fingerprint']
            && $route['kind'] === $row['kind'] && $row['pending'] === self::wire($route, $row['station'], $body);
    }

    public static function base(string $call): string
    {
        foreach (explode('/', $call) as $part) {
            if (preg_match(self::CALL, $part)) {
                return $part;
            }
        }
        return $call;
    }

    public static function denied(array $card, ?array $route, string $role, ?string $band): string
    {
        $policy = $card['js8_relay'] ?? [];
        if (empty($policy[$role])) {
            return 'role_disabled';
        }
        if (!$route || empty($policy[$route['kind']])) {
            return $route ? 'traffic_disabled' : 'invalid_path_or_loop';
        }
        if ($role === 'from' && (empty($policy['native_off']) || !empty($card['listen_only'])
            || CM_FIDO_JS8_Response_Ownership::mode($card) !== 'bbs' || !CM_FIDO_JS8_Response_Ownership::confirmed($card))) {
            return 'ownership_or_listen_only';
        }
        $hops = count($route['path']) - 2;
        if ($hops > (empty($policy['multi']) ? 1 : min(3, $policy['hops']))) {
            return 'hop_limit';
        }
        if ($band !== null && !isset(CM_FIDO_JS8_Received::BANDS[$band])) {
            return 'unknown_band';
        }
        if (self::blockedPath($policy, $route)) {
            return 'station_blocked';
        }
        return '';
    }
}
