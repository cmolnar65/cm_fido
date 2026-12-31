<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-relay.php';
require_once __DIR__ . '/class-cm-fido-js8-web.php';
require_once __DIR__ . '/class-cm-fido-js8-tx-queue.php';
require_once __DIR__ . '/class-cm-fido-js8-relay-outbox.php';
require_once __DIR__ . '/class-cm-fido-js8-relay-ledger.php';
require_once __DIR__ . '/class-cm-fido-js8-groups.php';
require_once __DIR__ . '/class-cm-fido-js8-message-log.php';
require_once __DIR__ . '/class-cm-fido-js8-sent-mail.php';

/** Share caller-initiated station queries between WordPress, terminals, and the JS8 worker. */
final class CM_FIDO_JS8_Queries
{
    private const OPTION = 'cm_fido_js8_station_query';
    private const TTL = 180;
    private const STATUS_TTL = 3600;
    private const CALL = '~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D';
    public const COMMANDS = ['SNR?', 'INFO?', 'GRID?', 'STATUS?', 'HEARING?', 'WX?', 'QUERY CALL'];

    public static function operator(int $user, int $packet): string
    {
        $identity = $user > 0 ? CM_FIDO_Terminal_Callers::forWordPress($user)
            : ($packet > 0 ? CM_FIDO_BPQ_Import::identity_by_id($packet) : null);
        if ($identity !== null && (((int) $identity->wordpress_user_id !== $user)
            || ($packet > 0 && (int) $identity->id !== $packet))) {
            return '';
        }
        if (($packet > 0 && $identity === null) || !CM_FIDO_Terminal_Callers::verified($user, $packet)) {
            return '';
        }
        $call = strtoupper(trim((string) ($identity->callsign_key ?? '')));
        if ($call === '' && $user > 0) {
            $sender = CM_FIDO_Packet_Users::approved_sender_for_user($user);
            $call = strtoupper(trim((string) ($sender['callsign'] ?? '')));
        }
        return preg_match(self::CALL, $call) ? $call : '';
    }

    public static function station(): string
    {
        return self::stationCall((array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []));
    }

    public static function stationCall(array $settings): string
    {
        return explode('-', strtoupper(trim((string) ($settings['nodecall'] ?? ''))), 2)[0];
    }

    public static function command(string $query): ?string
    {
        $query = strtoupper(trim($query));
        if (in_array($query, self::COMMANDS, true) && $query !== 'QUERY CALL') {
            return $query;
        }
        if (str_starts_with($query, 'QUERY CALL ')) {
            $call = rtrim(substr($query, 11), '?');
            if (preg_match(self::CALL, $call)) {
                return 'QUERY CALL ' . $call . '?';
            }
        }
        return null;
    }

    /** Normalize a caller's MSG command using the Console's existing rules. */
    public static function messageCommand(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('/[\x00-\x1f\x7f]/', $input)) {
            return null;
        }
        if (preg_match('/\AMSG +TO:/i', $input)) {
            if (!preg_match('/\AMSG +TO: *(\S+) +(.+)\z/iD', $input, $match)) {
                return null;
            }
            $recipient = strtoupper($match[1]);
            $body = ltrim($match[2]);
            return preg_match(self::CALL, $recipient) && $body !== '' ? 'MSG TO:' . $recipient . ' ' . $body : null;
        }
        if (preg_match('/\AMSG +(.+)\z/iD', $input, $match)) {
            return 'MSG ' . ltrim($match[1]);
        }
        return null;
    }

    private static function consoleCommand(string $input): ?string
    {
        $input = trim($input);
        if ($input === '' || preg_match('/[\x00-\x1f\x7f]/', $input)) {
            return null;
        }
        if (str_starts_with($input, '>') && trim(substr($input, 1)) === '') {
            return null;
        }
        if (preg_match('/\AMSG(?: |\z)/iD', $input)) {
            return self::messageCommand($input);
        }
        return self::command($input) ?? $input;
    }

    /** JS8 compound group names have at most nine non-slash characters including @. */
    private static function groupDestination(string $destination, string $command): bool
    {
        return CM_FIDO_JS8_Groups::validAddress($destination)
            && $destination !== '@HB'
            // Keep the native heartbeat request under BBS/sysop control.
            && !preg_match('/\A(?:HB|HEARTBEAT)(?: |\z)/iD', $command)
            && !str_starts_with($command, '>');
    }

    public static function ports(): array
    {
        $general = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (empty($general['enable_packet_mail'])) {
            return [];
        }
        $status = CM_FIDO_KISS_Port_Settings::liveStatus();
        return array_filter(CM_FIDO_JS8_Received::ports(), static fn(array $card, int $number): bool =>
            isset(CM_FIDO_RF_Beacon::choices($card, $status[$number] ?? [])['heartbeat']), ARRAY_FILTER_USE_BOTH);
    }

    /** Only the explicit SEND verb opts in. Direct, group and local pickup calls never enter here. */
    public static function send(int $user, int $packet, int $port, string $target, string $body, bool $personal = false, ?string &$number = null): string
    {
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,$packet)) return 'JS8 transmission disabled for this user.';
        $operator = self::operator($user, $packet);
        $card = self::ports()[$port] ?? [];
        $policy = $card['js8_relay'] ?? [];
        $station = self::station();
        if ($operator === '' || $station === '' || empty($policy['automatic'])) {
            return 'SEND requires a verified caller and automatic routing on this TX port.';
        }
        $target = strtoupper($target);
        $body = self::consoleCommand($body);
        $origin = [];
        if ($operator !== $station) {
            $origin = $body === null || str_starts_with($body, '>') ? null
                : CM_FIDO_JS8_Origin::prepare($card, $station, $operator, $user, $target, $body, $packet);
            if (!$origin) {
                return 'SEND requires enabled cross-callsign access, an unblocked approved caller and a supported message.';
            }
            $body = $origin['command'];
        }
        $route = $body === null ? null : CM_FIDO_JS8_Relay::parse($station, $target, '>' . $body, false);
        if (!$route || count($route['path']) !== 2 || preg_match('/^ACK\b/i', $body)
            || CM_FIDO_JS8_Relay::denied($card, $route, 'automatic', null) !== '') {
            return 'SEND rejected. Check individual destination, traffic permissions and body. Use SEND VIA for explicit paths.';
        }
        $stored = $route['kind'] === 'deposit' && !empty($policy['store']);
        $ttl = $stored ? 3600 * $policy['queue_hours'] : 60 * $policy[in_array($route['kind'], ['query','pickup'], true) ? 'query_minutes' : 'text_minutes'];
        $now = time();
        $job = $origin + compact('user','packet','port','operator','stored','personal') + [
            'id'=>wp_generate_uuid4(), 'expires'=>$now + $ttl, 'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),
            'destination'=>$target, 'command'=>$body, 'from_console'=>true, 'automatic'=>true,
        ];
        $id = CM_FIDO_JS8_Relay_Outbox::add($job, $route, $now);
        $number = $id;
        return $id === null ? 'SEND unavailable or already pending.' : 'SEND #' . $id . ' queued. TRACK ' . $id . ' for status.';
    }

    public static function request(int $user, int $packet, int $port, string $destination, string $query, bool $fromConsole = false, ?string &$queuedId = null, bool $allowGroup = false, int $blogNumber = 0, ?string &$relayNumber = null, bool $terminal = false, bool $web = false, bool $personal = false, bool $repost = false): ?string
    {
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,$packet)) return 'JS8 transmission disabled for this user.';
        $operator = self::operator($user, $packet);
        if ($operator === '') {
            return __('An approved callsign and a verified account are required to transmit through JS8.', 'anything-goes-bbs');
        }
        $station = self::station();
        if ($station === '' || ($operator !== $station && ((!$terminal && !$web) || $blogNumber !== 0))) {
            return __('JS8 transmissions require your approved callsign to match the station callsign on air.', 'anything-goes-bbs');
        }
        $destination = strtoupper(trim($destination));
        $command = $fromConsole ? self::consoleCommand($query) : self::command($query);
        $group = $allowGroup && $fromConsole && $command !== null && self::groupDestination($destination, $command);
        if ($group && !$blogNumber && preg_match('/^POST +[^ ]+ +[A-J]{10} +/i', $command)) {
            return __('Use BLOG POST for publishing or BLOG REPOST for approved redistribution.', 'anything-goes-bbs');
        }
        if (str_starts_with($destination, '@') && !$group) {
            return __('Use a valid group address and single-line message in JS8 Console (up to eight letters/digits after @, with valid JS8 slash positions). Group heartbeat and relay commands are not available.', 'anything-goes-bbs');
        }
        if ((!$group && !preg_match(self::CALL, $destination)) || $destination === $operator || $command === null) {
            return $fromConsole
                ? __('Enter a remote callsign and JS8 text. Use MSG followed by a body, or MSG TO: followed by a recipient callsign and body.', 'anything-goes-bbs')
                : __('Choose a remote callsign and a supported JS8 station query.', 'anything-goes-bbs');
        }
        $ports = self::ports();
        if ($port === 0 && count($ports) === 1) {
            $port = (int) array_key_first($ports);
        }
        if (!isset($ports[$port])) {
            return __('Select an available transmit-enabled JS8 port.', 'anything-goes-bbs');
        }
        $origin = [];
        if ($operator !== $station) {
            $origin = CM_FIDO_JS8_Origin::prepare($ports[$port], $station, $operator, $user, $destination, $command, $packet);
            if (!$origin) {
                return __('Cross-callsign request denied. Check account approval, port blocks, individual destination and message format.', 'anything-goes-bbs');
            }
            $command = $origin['command'];
            $route = CM_FIDO_JS8_Relay::parse($station, $destination, '>' . ltrim($command, '>'), false);
            if (!$route) {
                return __('Invalid attributed JS8 path.', 'anything-goes-bbs');
            }
        }
        if (str_starts_with($command, '>')) {
            $route = CM_FIDO_JS8_Relay::parse($station, $destination, $command, false);
            $reason = CM_FIDO_JS8_Relay::denied($ports[$port], $route, 'via', null);
            if ($reason !== '') {
                /* translators: %s: relay policy reason code. */
                return sprintf(__('JS8 relay rejected (%s). Check the path and port permissions.', 'anything-goes-bbs'), $reason);
            }
        }
        if ($web && !isset($route)) {
            $route = CM_FIDO_JS8_Relay::parse($station, $destination, '>' . $command, false);
            if (!$route || count($route['path']) !== 2) {
                return __('Invalid direct JS8 destination or message.', 'anything-goes-bbs');
            }
            $origin['web_direct'] = true;
        }
        $now = time();
        $id = wp_generate_uuid4();
        $job = $origin + [
            'id' => $id,
            'expires' => $now + self::TTL,
            'port' => $port,
            'endpoint' => CM_FIDO_RF_Beacon::endpoint($ports[$port]),
            'user' => $user,
            'packet' => $packet,
            'operator' => $operator,
            'destination' => $destination,
            'command' => $command,
            'personal' => $personal,
            'from_console' => $fromConsole,
            'group_destination' => $group,
            'blog_number' => $blogNumber,
            'repost' => $repost,
        ];
        // Store payload and tracking metadata in one atomic operation.
        if (!isset($route)) {
            $job['direct_request'] = true;
            $route = ['path'=>[$station, $destination], 'kind'=>!$blogNumber ? 'direct' : ($repost ? 'repost' : 'announcement')];
        }
        $number = CM_FIDO_JS8_Relay_Outbox::add($job, $route, $now);
        if ($number === null) {
            return __('JS8 queue full, tracking unavailable or conflicting request. Nothing queued.', 'anything-goes-bbs');
        }
        $relayNumber = $number;
        $queuedId = $id;
        if ($user > 0) {
            set_transient('cm_fido_js8_last_tx_' . $user, [
                'id' => $id, 'port' => $port, 'destination' => $destination, 'queued' => $now,
            ], self::STATUS_TTL);
        }
        return null;
    }

    /** Release only the exact slot whose outbox entry is already cancelled. */
    public static function releaseCancelled(string $id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live shared slot.
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
        $job = is_string($raw) ? json_decode(explode(' ', $raw, 2)[1] ?? '', true) : null;
        if (isset($job['relay_number']) && ($job['id'] ?? '') === $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Never remove a replacement request.
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND option_value=%s', $wpdb->options, self::OPTION, $raw));
        }
    }

    public static function blogQueue(int $port): string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the live shared command slot without claiming it.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
        $job = is_string($value) ? json_decode(explode(' ', $value, 2)[1] ?? '', true) : null;
        $pending = CM_FIDO_JS8_Relay_Outbox::blogs($port);
        if ($pending !== '') {
            return $pending;
        }
        return is_array($job) && ($job['port'] ?? 0) === $port && ($job['expires'] ?? 0) >= time() && !empty($job['blog_number'])
            ? (!empty($job['repost']) ? 'Pending repost #' : 'Pending announcement #') . (int)$job['blog_number']
            : 'No manual blog request in shared queue. See MON for worker activity.';
    }

    public static function take(int $now, callable $canAccept, bool $recoverIdle = false): ?array
    {
        $next = CM_FIDO_JS8_Relay_Outbox::takeInteractive($now, $canAccept, $recoverIdle);
        if ($next !== null) {
            return $next;
        }
        // Drain a pre-upgrade single-slot request, if any.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the live command from the shared database.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
        if (!is_string($value)) {
            return null;
        }
        $job = json_decode(explode(' ', $value, 2)[1] ?? '', true);
        $current = is_array($job) && is_int($job['port'] ?? null) && ($job['expires'] ?? 0) >= $now;
        if ($current && !$canAccept($job['port'])) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the exact queued command once.
        $claimed = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND option_value=%s', $wpdb->options, self::OPTION, $value));
        if ($claimed === 1 && !$current && is_array($job)) {
            CM_FIDO_JS8_Message_Log::job((int)($job['port'] ?? 0), $job, 'tx.expired', $now, 'shared_queue_expired');
        }
        return $claimed === 1 && $current ? $job : null;
    }

    public static function authorized(array $job, string $station, int $now, array $card = []): bool
    {
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',(int)($job['user']??0),(int)($job['packet']??0))) return false;
        $operator = $job['operator'] ?? '';
        $destination = $job['destination'] ?? '';
        $command = $job['command'] ?? '';
        if (!is_string($operator) || !is_string($destination) || !is_string($command)) {
            return false;
        }
        if (!empty($job['personal'])) {
            $sender = $job['user'] ? CM_FIDO_Packet_Users::approved_sender_for_user((int) $job['user'])
                : CM_FIDO_Terminal_Callers::packetSender((int)$job['packet']);
            if (!$sender || !(class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('js8',(int)$job['user'],(int)$job['packet'],!empty($sender['profile']->permit_email)) : !empty($sender['profile']->permit_email)) || $sender['callsign'] !== $operator) {
                return false;
            }
        }
        $group = !empty($job['from_console']) && ($job['group_destination'] ?? false) === true
            && self::groupDestination($destination, $command);
        if ($group && empty($job['blog_number']) && preg_match('/^POST +[^ ]+ +[A-J]{10} +/i', $command)) {
            return false;
        }
        $normalized = !empty($job['from_console']) ? self::consoleCommand($command)
            : (!empty($job['storage_message']) ? self::messageCommand($command) : self::command($command));
        if (!empty($job['cross'])) {
            if (!is_string($job['original'] ?? null) || empty($job['relay_number']) || !empty($job['blog_number'])
                || $group || $operator === $station || ($job['station'] ?? '') !== $station
                || ($job['port'] ?? 0) !== ($card['portnum'] ?? null)) {
                return false;
            }
            $origin = CM_FIDO_JS8_Origin::prepare($card, $station, $operator, (int) $job['user'], $destination, $job['original'], (int)$job['packet']);
            if (!$origin || $origin['command'] !== $command || $origin['traffic'] !== ($job['traffic'] ?? '')) {
                return false;
            }
        } elseif ($operator !== $station) {
            return false;
        }
        return ($job['expires'] ?? 0) >= $now && $operator !== ''
            && ($group || preg_match(self::CALL, $destination)) && $destination !== $operator
            && $command !== '' && $normalized === $command
            && self::operator((int) $job['user'], (int) $job['packet']) === $operator;
    }

    public static function observe(array $job, string $stage, int $now, string $reason = ''): void
    {
        if (!empty($job['delayed']) && $stage === 'skipped'
            && in_array($reason, ['preflight_timeout','modem_busy_or_tx_unavailable'], true)) {
            CM_FIDO_JS8_Relay_Ledger::delay($job, $now, true);
            return;
        }
        if (!empty($job['automatic']) && $stage === 'skipped'
            && in_array($reason, ['preflight_timeout','modem_busy_or_tx_unavailable'], true)) {
            CM_FIDO_JS8_Relay_Outbox::defer($job, $now, $reason, true);
            return;
        }
        CM_FIDO_JS8_Relay_Ledger::stage($job, $stage, $now);
        $status = match ($stage) {
            'submitted' => 'SUBMITTED',
            'started' => 'TRANSMITTING',
            'ended' => 'TX COMPLETED',
            'skipped' => 'FAILED',
            'interrupted' => 'UNCONFIRMED',
            default => null,
        };
        if (isset($job['relay_number']) && $status !== null) {
            $observation = [];
            if ($stage === 'ended' && empty($job['group_destination'])) {
                $command = strtoupper(trim((string) ($job['command'] ?? '')));
                $kind = preg_match('/\\AMSG(?: |$)/D', $command) ? 'ACK' : match ($command) {
                    'SNR?' => 'SNR', 'HEARING?' => 'HEARING', 'GRID?' => 'GRID',
                    'INFO?' => 'INFO', 'STATUS?' => 'STATUS', default => '',
                };
                if ($kind !== '') {
                    $observation = [
                        'kind'=>$kind, 'station'=>(string) ($job['ack_station'] ?? ''),
                        'peer'=>(string) ($job['destination'] ?? ''), 'endpoint'=>(string) ($job['endpoint'] ?? ''),
                        'seconds'=>(int) ($job['ack_window_seconds'] ?? 180),
                    ];
                }
            }
            $tracked = CM_FIDO_JS8_Relay_Outbox::update($job['id'], $status, $now, $reason, 0, [], $observation);
            if ($stage === 'ended' && $tracked) {
                CM_FIDO_JS8_Sent_Mail::record($job, $now);
            }
        }
        if (in_array($stage, ['skipped','deferred','interrupted'], true)) {
            CM_FIDO_JS8_Message_Log::job((int)($job['port'] ?? 0), $job, 'tx.' . $stage, $now, $reason);
        }
        $id = $job['id'] ?? '';
        if ((int) ($job['user'] ?? 0) <= 0 || !is_string($id) || !wp_is_uuid($id, 4)) {
            return;
        }
        $key = 'cm_fido_js8_tx_' . $id;
        $events = get_transient($key) ?: [];
        $events[$stage] = $now;
        set_transient($key, $events, self::STATUS_TTL);
    }

    /** Show a possible response in the caller's existing transient without retaining message text. */
    public static function observeDirectResponse(string $id, string $kind, int $now): void
    {
        if (!wp_is_uuid($id, 4)) { return; }
        $key = 'cm_fido_js8_tx_' . $id;
        $events = get_transient($key);
        if (!is_array($events)) { return; }
        $events[$kind === 'ACK' ? 'ack' : 'response'] = $now;
        set_transient($key, $events, self::STATUS_TTL);
    }

    public static function latest(int $user): array
    {
        $request = $user > 0 ? get_transient('cm_fido_js8_last_tx_' . $user) : false;
        if (!is_array($request)) {
            return [];
        }
        $events = get_transient('cm_fido_js8_tx_' . $request['id']) ?: [];
        if ($events === [] && time() >= $request['queued'] + self::TTL + 5) {
            $events['expired'] = $request['queued'] + self::TTL;
        }
        $request['events'] = ['queued' => $request['queued']] + $events;
        return $request;
    }

    public static function webSubmit(): void
    {
        check_admin_referer('cm_fido_js8_query');
        $user = get_current_user_id();
        $fields = self::fields(['destination','command','heard_call','port','js8_delivery','via','recipient','message_body','message_mode','cancel']);
        $port = (int) $fields['port'];
        if (isset($_POST['cancel'])) {
            $notice = CM_FIDO_JS8_Relay_Outbox::console($user, 0, $port, 'CANCEL', $fields['cancel'], time());
        } else {
            $query = $fields['command'] === 'QUERY CALL' ? 'QUERY CALL ' . $fields['heard_call'] : $fields['command'];
            $result = CM_FIDO_JS8_Web::queue($user, $port, $fields['destination'], $fields['message_mode'] ?: 'query',
                $fields['message_mode'] ? $fields['message_body'] : $query, $fields['recipient'], $fields['js8_delivery'], $fields['via']);
            $notice = is_wp_error($result) ? $result->get_error_message() : $result;
        }
        set_transient('cm_fido_js8_query_notice_' . $user, $notice, MINUTE_IN_SECONDS);
        wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/js8map/') . '#js8-notice', 303);
        exit;
    }

    /** Called after the map or compose nonce check. Preserve literal radio text for protocol validation. */
    public static function fields(array $keys): array
    {
        $fields = [];
        foreach ($keys as $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by the routing and callsign parsers.
            $fields[$key] = is_string($_POST[$key] ?? null) ? wp_check_invalid_utf8(wp_unslash($_POST[$key])) : '';
        }
        return $fields;
    }
}
