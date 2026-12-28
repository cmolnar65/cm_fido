<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Packet terminal maintenance shared by the terminal and Port 1 worker. */
final class CM_FIDO_Packet_Sysop
{
    public const NODE_REQUEST = 'cm_fido_packet_node_request';
    public const NODE_RESULT = 'cm_fido_packet_node_result';
    public const AXIP_RESTART_EXIT = 75;
    private const HEARD_CUTOFFS = 'cm_fido_packet_heard_cutoffs';
    private const CALL = '[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?';

    // The terminal and AX/IP worker can be long-lived processes with separate
    // WordPress option caches. Read these cross-worker controls from the DB.
    private static function read(string $key)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $key));
        return $value === null ? null : maybe_unserialize($value);
    }

    private static function write(string $key, $value, bool $once = false): bool
    {
        global $wpdb;
        $serialized = maybe_serialize($value);
        if ($once) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
            return $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
                $wpdb->options, $key, $serialized
            )) === 1;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')
             ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
            $wpdb->options, $key, $serialized
        )) !== false;
    }

    public static function dashboardAction(string $action, string $peer, int $user): bool
    {
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) return false;
        if ($action === 'restart_axip') {
            if (!self::axipRestartAllowed()) return false;
            $peer = '';
        } elseif (!in_array($action,['forward_now','reverse_poll','startroute','stoproute','refresh_dns','disconnect_idle','connect_idle','recycle_receiver'],true)
            || !preg_match('/^'.self::CALL.'$/D',$peer)) return false;
        return self::write(self::NODE_REQUEST,['action'=>$action,'peer'=>$peer,'user'=>$user,'time'=>time()],true);
    }

    public static function cliReversePoll(array $args): void
    {
        $peer = strtoupper(trim((string) ($args[0] ?? '')));
        $user = get_current_user_id();
        if (!preg_match('/^' . self::CALL . '$/D', $peer)) {
            WP_CLI::error('Specify a valid Port 1 MAP callsign.');
        }
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) {
            WP_CLI::error('Use --user to select a packet sysop with an approved terminal profile.');
        }
        if (!self::dashboardAction('reverse_poll', $peer, $user)) {
            WP_CLI::error('Could not queue the request. Check for a pending Port 1 action.');
        }
        WP_CLI::success("Requested a reverse-only NET/ROM poll for $peer. Check the AX/IP worker journal for the result.");
    }

    public static function pendingNodeAction(): ?array
    {
        $request = self::read(self::NODE_REQUEST);
        return is_array($request) ? $request : null;
    }

    public static function finishNodeAction(array $request, string $message, int $time): void
    {
        global $wpdb;
        self::write(self::NODE_RESULT, ['message' => $message, 'time' => $time]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
            self::NODE_REQUEST, maybe_serialize($request)
        ));
    }

    public static function axipRestartAllowed(): bool
    {
        $settings = self::read(CM_FIDO_Packet_Mail_Settings::OPTION_NAME);
        return !empty($settings['port1']['allow_terminal_restart']);
    }

    public static function beginAxipRestart(array $request, int $time): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $saved = self::write(self::NODE_RESULT, [
            'message' => 'AX/IP worker restart requested. Waiting for the new listener.',
            'time' => $time, 'restart_pid' => getmypid(), 'user' => (int) $request['user'],
        ]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $removed = $saved ? $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
            self::NODE_REQUEST, maybe_serialize($request)
        )) : false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        if ($removed !== 1 || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        return true;
    }

    public static function completeAxipRestart(int $time): ?array
    {
        global $wpdb;
        $previous = self::read(self::NODE_RESULT);
        if (!is_array($previous) || empty($previous['restart_pid']) || (int) $previous['restart_pid'] === getmypid()) {
            return null;
        }
        $result = [
            'message' => 'AX/IP worker restarted and loaded the saved Port 1 configuration.',
            'time' => $time, 'user' => (int) ($previous['user'] ?? 0),
        ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        return $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",
            maybe_serialize($result), self::NODE_RESULT, maybe_serialize($previous)
        )) === 1 ? $result : null;
    }

    public static function heardCutoff(int $port): int
    {
        return (int) self::read(self::HEARD_CUTOFFS . '_' . $port);
    }

    public static function node(int $user, string $command, string $argument, array $station): ?string
    {
        $value = strtoupper(trim($argument));
        if ($command === 'BEACON') {
            if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) {
                return 'Sysop access required.';
            }
            if (!preg_match('/^([1-9][0-9]{0,2})(?: +(ID|POSITION|WEATHER|MAIL))?$/D', $value, $match)) {
                return 'Use BEACON port [ID|POSITION|WEATHER|MAIL].';
            }
            $port = (int) $match[1];
            if (!isset($match[2])) {
                $card = CM_FIDO_KISS_Port_Settings::ports()[$port] ?? [];
                $status = CM_FIDO_KISS_Port_Settings::liveStatus()[$port] ?? [];
                $choices = CM_FIDO_RF_Beacon::choices($card, $status);
                return $choices ? 'Enabled beacon types on Port ' . $port . ': ' . strtoupper(implode(', ', array_keys($choices))) . '.'
                    : 'No enabled beacons are available on that radio port.';
            }
            return CM_FIDO_RF_Beacon::request($port, strtolower($match[2]))
                ?? 'Beacon request queued for the radio worker.';
        }
        if ($command === 'SYSOP') {
            if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) {
                return 'Sysop access required.';
            }
            if ($value === 'STATUS') {
                if (self::pendingNodeAction() !== null) {
                    return 'A Port 1 action is pending.';
                }
                $result = (array) self::read(self::NODE_RESULT);
                return isset($result['message'], $result['time'])
                    ? gmdate('Y-m-d H:i:s', (int) $result['time']) . ' UTC - ' . $result['message']
                    : 'No Port 1 sysop result recorded.';
            }
            return "MHEARD port CLEAR\nLINKS RESET\nNODES ADD [alias:]call quality neighbour 1\nNODES DEL call\nROUTES call 1 quality\nPOLLNODES 1 / SENDNODES 1\nSTARTPORT 1 / STOPPORT 1\nSTARTROUTE 1 call / STOPROUTE 1 call\nQUALITY 1 0-255 / FRACK 1 100-60000 / RETRIES 1 0-20\nBEACON port [ID|POSITION|WEATHER|MAIL] - List or send enabled RF beacons\nRESTART AXIP - Restart the Port 1 worker\nSYSOP STATUS - Last Port 1 action";
        }

        $restart = $command === 'RESTART';
        $clear = $command === 'MHEARD' && preg_match('/^([1-9][0-9]{0,2}) +CLEAR$/D', $value, $match);
        $reset = $command === 'LINKS' && $value === 'RESET';
        $nodes = $command === 'NODES' && preg_match('/^(ADD|DEL)(?: |$)/D', $value);
        $route = $command === 'ROUTES' && str_contains($value, ' ');
        $portControl = in_array($command, ['POLLNODES', 'SENDNODES', 'STARTPORT', 'STOPPORT'], true);
        $routeControl = in_array($command, ['STARTROUTE', 'STOPROUTE'], true);
        $limits = ['QUALITY' => [0, 255], 'FRACK' => [100, 60000], 'RETRIES' => [0, 20]];
        if (!$restart && !$clear && !$reset && !$nodes && !$route && !$portControl && !$routeControl && !isset($limits[$command])) {
            return null;
        }
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) {
            return 'Sysop access required.';
        }
        if ($clear) {
            $port = (int) $match[1];
            $enabled = match ($port) {
                1 => !empty($station['mheard']),
                2 => !empty($station['port2_mheard']),
                default => !empty(CM_FIDO_KISS_Port_Settings::ports()[$port]['enabled']),
            };
            if (!$enabled) {
                return "MHEARD is unavailable on Port $port.";
            }
            $now = time();
            return self::write(self::HEARD_CUTOFFS . '_' . $port, $now)
                ? "Terminal heard list cleared on Port $port." : 'Could not clear the terminal heard list.';
        }

        $call = self::CALL;
        if ($restart && $value === 'AXIP') {
            if (!self::axipRestartAllowed()) {
                return 'AX/IP terminal restart is disabled in Port 1 settings.';
            }
            $request = ['action' => 'restart_axip'];
        } elseif ($portControl && $value === '1') {
            $request = ['action' => strtolower($command)];
        } elseif ($routeControl && preg_match("/^1 +($call)$/D", $value, $parts)) {
            $request = ['action' => strtolower($command), 'peer' => $parts[1]];
        } elseif (isset($limits[$command]) && preg_match('/^1 +([0-9]{1,5})$/D', $value, $parts)
            && (int) $parts[1] >= $limits[$command][0] && (int) $parts[1] <= $limits[$command][1]) {
            $request = ['action' => strtolower($command), 'value' => (int) $parts[1]];
        } elseif ($reset) {
            $request = ['action' => 'reset'];
        } elseif ($nodes && preg_match("/^ADD +(?:([A-Z0-9]{1,6}):)?($call) +([0-9]{1,3}) +($call) +1$/D", $value, $parts)
            && (int) $parts[3] >= 1 && (int) $parts[3] <= 255) {
            $request = ['action' => 'add', 'alias' => $parts[1], 'call' => $parts[2], 'quality' => (int) $parts[3], 'peer' => $parts[4]];
        } elseif ($nodes && preg_match("/^DEL +($call)$/D", $value, $parts)) {
            $request = ['action' => 'delete', 'call' => $parts[1]];
        } elseif ($route && preg_match("/^($call) +1 +([0-9]{1,3})$/D", $value, $parts) && (int) $parts[2] <= 255) {
            $request = ['action' => 'quality', 'peer' => $parts[1], 'quality' => (int) $parts[2]];
        } else {
            return 'Invalid Port 1 command. Use SYSOP for syntax.';
        }

        $request += ['user' => $user, 'time' => time()];
        return self::write(self::NODE_REQUEST, $request, true)
            ? ($restart ? 'AX/IP restart queued. Port 1 sessions will disconnect. Use SYSOP STATUS for the result.'
                : 'Port 1 action queued. Use SYSOP STATUS for the result.')
            : 'A Port 1 action is already pending. Use SYSOP STATUS.';
    }

    public static function retryChat(int $user): string
    {
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($user)) {
            return 'Sysop access required.';
        }
        return self::write(self::NODE_REQUEST, ['action' => 'retry_chat', 'user' => $user, 'time' => time()], true)
            ? 'Outbound Chat retry queued. Use /P to check link status.'
            : 'A Port 1 action is already pending. Use SYSOP STATUS.';
    }

    public static function forwarding(int $user, string $argument): string
    {
        $value = strtoupper(trim($argument));
        if ($value === 'HELP') {
            return "FWD [call] - List partners or show settings\nFWD QUEUE [call] - Show queued counts\n"
                . "FWD call NOW - Request one Port 1 poll (overrides automatic retry cooldown)\nKnown inbound BIDs are rejected; active reservations are deferred. Genuine reservation failures are retryable; see the worker journal.\nFWD call seconds / FWD call REV seconds\n"
                . "FWD call +EN|-EN +RE|-RE +SE|-SE - Change forwarding flags\n"
                . "SYSOP STATUS at the Node prompt shows the last Port 1 worker request.\nScheduled RF uses C port callsign and Allowed times on the forwarding card.";
        }
        $routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(
            CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners());
        [$call, $operation] = array_pad(preg_split('/ +/', $value, 2), 2, '');
        if ($call === 'QUEUE') {
            return $operation === '' || preg_match('/^' . self::CALL . '$/D', $operation)
                ? self::forwardingQueue($operation) : 'Use FWD QUEUE [call].';
        }
        if ($call === '') {
            $lines = [];
            foreach (array_slice($routes, 0, 100) as $route) {
                $lines[] = sprintf('%-10s %s', $route['callsign'], empty($route['enabled']) ? 'Disabled' : 'Enabled');
            }
            return ($lines ? implode("\n", $lines) : 'No forwarding partners.') . "\nUse FWD HELP for controls.";
        }
        $matches = array_values(array_filter($routes, static fn(array $route): bool => $route['callsign'] === $call));
        if (count($matches) !== 1) {
            return 'A unique forwarding partner callsign is required.';
        }
        $route = $matches[0];
        if ($operation === '') {
            return sprintf('%s: forward %d s (%s), reverse %d s (%s), send immediately %s.',
                $call, (int) ($route['interval'] ?? 3600), empty($route['enabled']) ? 'off' : 'on',
                (int) ($route['reverse_interval'] ?? 2400), empty($route['request_reverse']) ? 'off' : 'on',
                empty($route['send_new_without_poll']) ? 'off' : 'on');
        }
        if ($operation === 'NOW') {
            if (empty($route['enabled']) || empty($route['fbb_blocked'])) {
                return 'Enable forwarding and FBB blocked mode for this partner first.';
            }
            require_once __DIR__ . '/cm-fido-ax25-fbb-forwarder.php';
            $steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps((string) ($route['connect_script'] ?? ''));
            if ($steps === null) {
                return 'No active supported connect script; check the forwarding card.';
            }
            if ($steps['port'] > 1) {
                return 'RF forwarding runs on the selected port schedule. FWD NOW is a Port 1 control.';
            }
            $request = ['action' => 'forward_now', 'peer' => $call, 'user' => $user, 'time' => time()];
            return self::write(self::NODE_REQUEST, $request, true)
                ? 'Forwarding poll requested. Use NODE, then SYSOP STATUS for the result.'
                : 'A Port 1 action is already pending. Use NODE, then SYSOP STATUS.';
        }
        $fields = [];
        if (preg_match('/^(?:(REV) +)?([0-9]{1,6})$/D', $operation, $parts)) {
            $seconds = (int) $parts[2];
            if ($seconds < 60 || $seconds > 604800) {
                return 'Use an interval from 60 through 604800 seconds.';
            }
            $fields[$parts[1] === 'REV' ? 'reverse_interval' : 'interval'] = $seconds;
        } elseif (preg_match('/^[+-](?:EN|RE|SE)(?: +[+-](?:EN|RE|SE)){0,2}$/D', $operation)) {
            $keys = ['EN' => 'enabled', 'RE' => 'request_reverse', 'SE' => 'send_new_without_poll'];
            foreach (preg_split('/ +/', $operation) as $flag) {
                $field = $keys[substr($flag, 1)];
                if (isset($fields[$field])) {
                    return 'Specify each flag only once.';
                }
                $fields[$field] = $flag[0] === '+' ? 1 : 0;
            }
        } else {
            return 'Invalid forwarding command. Use FWD HELP.';
        }
        return CM_FIDO_Packet_Mail_Settings::update_forwarding_controls($call, $fields)
            ? "Forwarding settings saved for $call. The worker refreshes them within 60 seconds."
            : "Could not save forwarding settings for $call.";
    }

    private static function forwardingQueue(string $call): string
    {
        global $wpdb;
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT route_peer,state,SUM(total) AS total FROM (
                SELECT route_peer,state,COUNT(*) AS total FROM %i
                WHERE route_peer<>'' AND message_type IN ('P','T')
                    AND state IN ('ready_route','in_transfer','deferred','held')
                    AND (%s='' OR route_peer=%s)
                GROUP BY route_peer,state
                UNION ALL
                SELECT route_peer,state,COUNT(*) AS total FROM %i
                WHERE route_peer<>'' AND state IN ('ready_route','in_transfer','deferred','held')
                    AND (%s='' OR route_peer=%s)
                GROUP BY route_peer,state
             ) counts GROUP BY route_peer,state ORDER BY route_peer,state LIMIT 100",
            $outgoing, $call, $call, $deliveries, $call, $call
        ));
        if (!is_array($rows)) {
            return 'Forwarding queue unavailable.';
        }
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = sprintf('%-10s %-12s %d', $row->route_peer, $row->state, $row->total);
        }
        return $lines ? implode("\n", $lines) : 'No queued forwarding deliveries.';
    }

    public static function housekeeping(): string
    {
        try {
            if (!class_exists('CM_FIDO_Housekeeping') || !CM_FIDO_Housekeeping::enabled(true)) {
                return 'Not Enabled';
            }
        } catch (RuntimeException $error) {
            return 'Housekeeping unavailable: ' . $error->getMessage();
        }
        $result = CM_FIDO_Housekeeping::run();
        if ($result === null) {
            return 'Housekeeping is already running or unavailable.';
        }
        if ($result['error'] !== '') {
            return 'Housekeeping stopped: ' . $result['error'];
        }
        return 'Housekeeping complete. Delivery expirations: ' . ($result['counts']['packet_deliveries_expired'] ?? 0)
            . '. See Packet Report for retention totals.';
    }

    public static function reroute(): string
    {
        $count = CM_FIDO_Packet_Bulletins::process_outgoing_queue(true);
        return sprintf('Routing pass processed %d queued messages.', $count);
    }

    public static function nextNumber(string $area, string $argument): string
    {
        global $wpdb;
        if (!preg_match('/^(?:([A-Z0-9][A-Z0-9_.-]{0,63}) +)?([1-9][0-9]{0,9})$/iD', $argument, $parts)) {
            return 'Use SETNEXTMESSAGENUMBER [area] number.';
        }
        $tag = strtoupper($parts[1] !== '' ? $parts[1] : $area);
        if ($tag === '') {
            return 'Select a bulletin AREA or supply an area tag.';
        }
        $number = (int) $parts[2];
        $table = CM_FIDO_Packet_Bulletins::areas_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET next_message_number=%d,updated_at=%s WHERE area_tag=%s AND enabled=1 AND next_message_number<%d",
            $table, $number, current_time('mysql', true), $tag, $number
        ));
        return $changed === 1 ? "$tag next bulletin number: $number." : 'Use an enabled area and a number above its current next number.';
    }

    public static function rms(): string
    {
        global $wpdb;
        $table = CM_FIDO_BPQ_Import::users_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        $calls = $wpdb->get_col($wpdb->prepare(
            'SELECT callsign_key FROM %i WHERE approved=1 AND (COALESCE(source_flags,0) & 16385)=16384 ORDER BY callsign_key LIMIT 200',
            $table
        ));
        return "Imported Poll RMS flags (CMS polling inactive):\n" . ($calls ? implode(' ', $calls) : 'None.');
    }

    public static function unhold(string $argument): string
    {
        global $wpdb;
        $value = strtoupper(trim($argument));
        if ($value !== 'ALL' && !preg_match('/^[1-9][0-9]{0,9}(?: +[1-9][0-9]{0,9}){0,49}$/D', $value)) {
            return 'Use UH ALL or UH followed by outgoing queue IDs.';
        }
        $ids = $value === 'ALL' ? [0] : array_unique(array_map('intval', preg_split('/ +/', $value)));
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        // Release held work for normal route evaluation. Leave in-flight,
        // completed, expired, and quarantined messages outside this operation.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        if ($wpdb->query('START TRANSACTION') === false) {
            return 'Could not start the hold release.';
        }
        $messages = 0;
        $partners = 0;
        $now = current_time('mysql', true);
        foreach ($ids as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
            $releasedMessages = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state='awaiting_route',state_detail='',updated_at=%s
                 WHERE state='held' AND (%d=0 OR id=%d)",
                $outgoing, $now, $id, $id
            ));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
            $releasedPartners = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state='deferred',state_detail='',claim_token='',updated_at=%s
                 WHERE state='held' AND (%d=0 OR outgoing_id=%d)",
                $deliveries, $now, $id, $id
            ));
            if ($releasedMessages === false || $releasedPartners === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
                $wpdb->query('ROLLBACK');
                return 'Could not release all selected holds.';
            }
            $messages += $releasedMessages;
            $partners += $releasedPartners;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or update shared controls and queue state directly across independent worker processes.
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return 'Could not release all selected holds.';
        }
        if ($messages || $partners) {
            self::reroute();
        }
        return sprintf('Released %d held messages and %d held partner deliveries.', $messages, $partners);
    }
}
