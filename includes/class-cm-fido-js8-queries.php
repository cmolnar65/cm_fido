<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Share caller-initiated station queries between WordPress, terminals, and the JS8 worker. */
final class CM_FIDO_JS8_Queries
{
    private const OPTION = 'cm_fido_js8_station_query';
    private const TTL = 45;
    private const CALL = '~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D';
    public const COMMANDS = ['SNR?', 'INFO?', 'GRID?', 'STATUS?', 'HEARING?', 'QUERY CALL'];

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

    private static function messageCommand(string $input): ?string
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

    public static function request(int $user, int $packet, int $port, string $destination, string $query, bool $fromConsole = false): ?string
    {
        $operator = self::operator($user, $packet);
        if ($operator === '') {
            return __('An approved callsign and a verified account are required to transmit through JS8.', 'anything-goes-bbs');
        }
        if ($operator !== self::station()) {
            return __('JS8 transmissions require your approved callsign to match the station callsign on air.', 'anything-goes-bbs');
        }
        $destination = strtoupper(trim($destination));
        $command = $fromConsole ? self::consoleCommand($query) : self::command($query);
        if (!preg_match(self::CALL, $destination) || $destination === $operator || $command === null) {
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
        $now = time();
        $value = $now . ' ' . wp_json_encode([
            'expires' => $now + self::TTL,
            'port' => $port,
            'endpoint' => CM_FIDO_RF_Beacon::endpoint($ports[$port]),
            'user' => $user,
            'packet' => $packet,
            'operator' => $operator,
            'destination' => $destination,
            'command' => $command,
            'from_console' => $fromConsole,
        ]);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Discard expired commands across processes.
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND CAST(SUBSTRING_INDEX(option_value, ' ', 1) AS UNSIGNED)<%d",
            $wpdb->options, self::OPTION, $now - self::TTL));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique option name prevents overwriting another caller's command.
        $saved = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
            $wpdb->options, self::OPTION, $value));
        if ($saved === 1) {
            return null;
        }
        return $saved === false ? __('Could not queue the JS8 transmission.', 'anything-goes-bbs') : __('A JS8 transmission is already queued. Try again shortly.', 'anything-goes-bbs');
    }

    public static function take(int $now, callable $canAccept): ?array
    {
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
        return $claimed === 1 && $current ? $job : null;
    }

    public static function authorized(array $job, string $station, int $now): bool
    {
        $operator = $job['operator'] ?? '';
        $destination = $job['destination'] ?? '';
        $command = $job['command'] ?? '';
        $normalized = !empty($job['from_console']) ? self::consoleCommand($command)
            : (!empty($job['storage_message']) ? self::messageCommand($command) : self::command($command));
        return ($job['expires'] ?? 0) >= $now && $operator !== '' && $operator === $station
            && preg_match(self::CALL, $destination) && $destination !== $operator
            && $command !== '' && $normalized === $command
            && self::operator((int) $job['user'], (int) $job['packet']) === $operator;
    }

    public static function webSubmit(): void
    {
        check_admin_referer('cm_fido_js8_query');
        $fields = [];
        foreach (['destination', 'command', 'heard_call', 'port'] as $key) {
            $fields[$key] = isset($_POST[$key]) && is_string($_POST[$key])
                ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
        }
        $query = $fields['command'] === 'QUERY CALL' ? 'QUERY CALL ' . $fields['heard_call'] : $fields['command'];
        $user = get_current_user_id();
        $error = self::request($user, 0, absint($fields['port']), $fields['destination'], $query);
        if ($user > 0) {
            set_transient('cm_fido_js8_query_notice_' . $user,
                $error ?? __('JS8 query queued. Watch MON or the station activity for the reply.', 'anything-goes-bbs'), MINUTE_IN_SECONDS);
        }
        wp_safe_redirect(CM_FIDO_BBS_URL::url('packet/js8map/'), 303);
        exit;
    }
}
