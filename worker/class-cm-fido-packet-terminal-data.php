<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-packet-sysop.php';
require_once __DIR__ . '/class-cm-fido-packet-sysop-archive.php';

/** Read the same Port 1 snapshot and packet mail stores used by WordPress. */
final class CM_FIDO_Packet_Terminal_Data
{
    private const SYSOP_COMMANDS = [
        'DOHOUSEKEEPING', 'EU', 'EDITUSER', 'EXPORT', 'FWD', 'IMPORT', 'REROUTEMSGS',
        'SETNEXTMESSAGENUMBER', 'SHOWRMSPOLL', 'UH',
    ];

    public static function isSysop(int $user): bool
    {
        return CM_FIDO_Packet_Users::terminal_profile($user) !== null && user_can($user, 'manage_options');
    }

    public static function workerStatus(int $user): string
    {
        if (!self::isSysop($user)) {
            return 'Sysop access required.';
        }
        require_once dirname(__DIR__) . '/includes/class-cm-fido-worker-status.php';
        return CM_FIDO_Worker_Status::terminal_status();
    }

    public static function sysopHelp(): string
    {
        return "Sysop commands:\nFWD HELP - Forwarding controls\nEU callsign [+FLAG -FLAG] - View or edit packet user flags\n"
            . "DOHOUSEKEEPING - Run enabled retention policies\nEXPORT number file - Export a bulletin in the selected AREA\nIMPORT file - Import a bulletin file\nREROUTEMSGS - Run a route refresh\nSETNEXTMESSAGENUMBER [area] number - Advance the area counter\nSHOWRMSPOLL - List imported RMS polling flags\nSYSOP WORKERS - Worker, timer, and host status\nUH ALL or UH queue-ids - Release holds";
    }

    public static function sysop(int $user, string $command, string $argument, string $area = ''): ?string
    {
        if (!in_array($command, self::SYSOP_COMMANDS, true)) {
            return null;
        }
        if (!self::isSysop($user)) {
            return 'Sysop access required.';
        }
        if ($command === 'FWD') {
            return CM_FIDO_Packet_Sysop::forwarding($user, $argument);
        }
        if ($command === 'EU' || $command === 'EDITUSER') {
            [$call, $changes] = array_pad(preg_split('/\s+/', strtoupper(trim($argument)), 2), 2, '');
            $mapping = CM_FIDO_Packet_Users::resolve_personal_recipient($call);
            $target = (int) ($mapping['user_id'] ?? 0);
            $profile = CM_FIDO_Packet_Users::approved_sender_for_user($target)['profile'] ?? null;
            if (!$profile) {
                return 'Use EU callsign for an approved packet caller.';
            }
            $flags = [
                'bbs_user' => 'BBS', 'pms_user' => 'PMS', 'expert' => 'EXPERT',
                'permit_email' => 'EMAIL', 'allow_sending_bulls' => 'BULLETINS',
                'hold_messages' => 'HOLD', 'excluded' => 'EXC', 'rms_express_user' => 'RMS',
                'sysop_user' => 'SYSOP',
            ];
            if ($changes !== '') {
                $fields = array_flip($flags) + ['EXP' => 'expert', 'EXCLUDED' => 'excluded', 'PERSONAL' => 'permit_email'];
                $updates = [];
                foreach (preg_split('/\s+/', $changes) as $change) {
                    if (!preg_match('/^([+-])([A-Z]+)$/D', $change, $parts) || !isset($fields[$parts[2]])) {
                        return 'Use EU callsign [+FLAG -FLAG]. Flags: ' . implode(' ', $flags);
                    }
                    $updates[$fields[$parts[2]]] = (int) ($parts[1] === '+');
                }
                return CM_FIDO_Packet_Users::terminal_change_flags($user, $target, $updates)
                    ? 'Packet user flags updated.' : 'Could not update packet user flags.';
            }
            $enabled = [];
            foreach ($flags as $key => $label) {
                if (!empty($profile->$key)) {
                    $enabled[] = $label;
                }
            }
            $summary = $enabled ? implode(' ', $enabled) : 'No enabled flags shown';
            return $profile->callsign . ': ' . $summary;
        }
        return match ($command) {
            'DOHOUSEKEEPING' => CM_FIDO_Packet_Sysop::housekeeping(),
            'REROUTEMSGS' => CM_FIDO_Packet_Sysop::reroute(),
            'SETNEXTMESSAGENUMBER' => CM_FIDO_Packet_Sysop::nextNumber($area, $argument),
            'SHOWRMSPOLL' => CM_FIDO_Packet_Sysop::rms(),
            'UH' => CM_FIDO_Packet_Sysop::unhold($argument),
            'EXPORT', 'IMPORT' => CM_FIDO_Packet_Sysop_Archive::run($command, $area, $argument),
        };
    }

    private static function status(string $path): ?array
    {
        $path = $path ?: (getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json');
        $json = @file_get_contents($path, false, null, 0, 2097152);
        $status = is_string($json) ? json_decode($json, true) : null;
        $updated = is_array($status) ? strtotime((string) ($status['updated_at'] ?? '')) : false;
        return $updated !== false && time() - $updated <= 120 ? $status : null;
    }

    public static function connectTarget(string $target, string $path = ''): ?string
    {
        $status = self::status($path);
        $peers = (array) ($status['peers'] ?? []);
        if (isset($peers[$target])) {
            return $target;
        }
        $resolved = [];
        foreach ((array) ($status['nodes'] ?? []) as $node) {
            if ($node['callsign'] === $target) {
                return $target;
            }
            if (strcasecmp((string) $node['alias'], $target) === 0) {
                $resolved[$node['callsign']] = true;
            }
        }
        if (count($resolved) > 1) {
            return null;
        }
        return array_key_first($resolved) ?? $target;
    }

    /** Each heard-capable port supplies its own snapshot path and enabled setting. */
    public static function heard(string $command, string $argument, array $ports): string
    {
        if (!preg_match('/^([1-9][0-9]{0,2})(?: +([A-Z0-9*?\/-]{1,30}))?$/iD', trim($argument), $parts)) {
            return 'Use ' . $command . ' port [callsign pattern], for example ' . $command . ' 1.';
        }
        $port = (int) $parts[1];
        if (!array_key_exists($port, $ports)) {
            return "Invalid port $port.";
        }
        if ($ports[$port] === null) {
            return "Port $port does not maintain a heard list.";
        }
        if (empty($ports[$port]['enabled'])) {
            return "MHEARD is disabled on Port $port.";
        }
        $pattern = strtoupper($parts[2] ?? '*');
        if (empty($ports[$port]['js8_log']) && (strlen($pattern) > 12 || str_contains($pattern, '/'))) {
            return 'Use ' . $command . ' port [callsign pattern], for example ' . $command . ' 1.';
        }
        if (!empty($ports[$port]['js8_log'])) {
            $peers = CM_FIDO_KISS_Port_Status::heardRows($port, $pattern, 128, true);
        } elseif (!empty($ports[$port]['kiss_log'])) {
            $peers = CM_FIDO_KISS_Port_Status::heardRows($port, $pattern);
        } elseif (isset($ports[$port]['rows'])) {
            $peers = ($ports[$port]['rows'])();
        } else {
            $status = self::status($ports[$port]['path']);
            if ($status === null) {
                return "Port $port live status is unavailable.";
            }
            $peers = array_merge((array) ($status['peers'] ?? []), (array) ($status['heard'] ?? []));
        }
        uasort($peers, static function (array $a, array $b): int {
            return strcmp((string) ($b['last_heard'] ?? ''), (string) ($a['last_heard'] ?? ''));
        });
        $rows = [];
        $now = time();
        $cutoff = CM_FIDO_Packet_Sysop::heardCutoff($port);
        foreach ($peers as $peer) {
            $heard = strtotime((string) ($peer['last_heard'] ?? ''));
            if ($heard === false || $heard <= $cutoff || !fnmatch($pattern, (string) $peer['callsign'])) {
                continue;
            }
            $elapsed = max(0, $now - $heard);
            $when = $command === 'MHU'
                ? gmdate('M d H:i:s', $heard) . ' UTC'
                : sprintf('%02d:%s', intdiv($elapsed, 86400), gmdate('H:i:s', $elapsed));
            $rows[] = sprintf('%-10s %s%s', $peer['callsign'], $when, isset($peer['transport']) ? '  ' . $peer['transport'] : '');
        }
        $heading = $command === 'MHU' ? 'UTC' : 'elapsed DD:HH:MM:SS';
        $scope = !empty($ports[$port]['kiss_log']) || !empty($ports[$port]['js8_log']) ? 'Recent heard list' : 'Heard list';
        return "$scope for Port $port ($heading)\n" . self::listing($rows, 'No matching stations heard.');
    }

    public static function topology(string $command, string $argument, string $path = ''): string
    {
        $status = self::status($path);
        if ($status === null) {
            return 'Port 1 live status is unavailable.';
        }
        $peers = (array) ($status['peers'] ?? []);
        $nodes = (array) ($status['nodes'] ?? []);
        $target = strtoupper((string) preg_replace('/ +/', ' ', trim($argument)));
        if ($command === 'STATS') {
            return sprintf(
                'Port 1: %d MAP peers, %d connected links, %d known nodes, %d received frames, %d transmitted information frames.',
                count($peers), count(array_filter($peers, static function (array $peer): bool {
                    return ($peer['state'] ?? '') === 'connected';
                })),
                count($nodes), array_sum(array_column($peers, 'accepted_frames_received')),
                array_sum(array_column($peers, 'info_frames_sent'))
            );
        }
        if ($command === 'LINKS') {
            $rows = [];
            foreach ($peers as $peer) {
                if (($peer['state'] ?? '') === 'connected' && ($target === '' || $target === $peer['callsign'] || $target === '1')) {
                    $rows[] = sprintf('1 %-10s %-12s %s', $peer['callsign'], $peer['direction'], $peer['link_type'] ?? '');
                }
            }
            return self::listing($rows, 'No matching links.');
        }
        if ($command === 'ROUTES') {
            $rows = [];
            $verbose = in_array($target, ['V', 'V 1'], true);
            foreach ($peers as $peer) {
                if ($target !== '' && !$verbose && $target !== '1' && $target !== $peer['callsign']) {
                    continue;
                }
                $routes = isset($peer['routed_nodes']) ? (string) $peer['routed_nodes'] : '-';
                $quality = isset($peer['route_quality']) ? (string) $peer['route_quality'] : '-';
                $row = sprintf('1 %-10s quality %-3s nodes %-3s %s', $peer['callsign'], $quality, $routes, $peer['state']);
                if ($verbose) {
                    $row .= ' NODES received ' . (int) ($peer['nodes_broadcasts_received'] ?? 0);
                }
                $rows[] = $row;
            }
            return self::listing($rows, 'No matching neighbour routes.');
        }

        $via = strncmp($target, 'VIA ', 4) === 0 ? trim(substr($target, 4)) : '';
        $byCall = $target === 'C';
        usort($nodes, static function (array $a, array $b) use ($byCall): int {
            if (!$byCall) {
                $alias = strcasecmp($a['alias'] ?: $a['callsign'], $b['alias'] ?: $b['callsign']);
                if ($alias !== 0) {
                    return $alias;
                }
            }
            return strcasecmp($a['callsign'], $b['callsign']);
        });
        $rows = [];
        foreach ($nodes as $node) {
            $neighbours = (array) ($node['neighbours'] ?? []);
            // The snapshot lists neighbours by descending route quality.
            $route = $neighbours[0] ?? [];
            if ($via !== '') {
                $matches = array_column($neighbours, null, 'call');
                if (!isset($matches[$via])) {
                    continue;
                }
                $route = $matches[$via];
            } elseif ($target !== '' && !$byCall && !fnmatch($target, (string) $node['callsign'])
                && !fnmatch($target, strtoupper((string) $node['alias']))) {
                continue;
            }
            $rows[] = sprintf('%-6s %-10s %7s  %s', $node['alias'], $node['callsign'], $route['quality'] ?? $node['quality'] ?? '-', $route['call'] ?? '-');
            if ($target !== '' && !$byCall && $via === '' && strpbrk($target, '*?') === false) {
                foreach ($neighbours as $route) {
                    $rows[] = sprintf('  via %-10s port %d quality %d', $route['call'], $route['port'], $route['quality']);
                }
            }
        }
        return $rows
            ? sprintf('%-6s %-10s %7s  %s', 'ALIAS', 'CALLSIGN', 'QUALITY', 'VIA') . "\n" . self::listing($rows, '')
            : 'No matching nodes.';
    }

    /** Select an enabled bulletin area or return to personal mail with AREA -. */
    public static function area(int $user, string $argument, string &$area, int $caller = 0): string
    {
        if ($caller === 0 && !CM_FIDO_Packet_Users::terminal_profile($user)) {
            return 'Sign in as an approved packet caller.';
        }
        if ($argument === '-') {
            $area = '';
            return 'Personal mail selected.';
        }
        if ($argument === '') {
            return $area === '' ? 'Personal mail selected.' : 'Bulletin area: ' . $area;
        }
        $tag = strtoupper($argument);
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $tag) || !CM_FIDO_Packet_Bulletins::find_enabled_area($tag)) {
            return 'Bulletin area unavailable. Use AREAS to list enabled areas.';
        }
        $area = $tag;
        return 'Bulletin area selected: ' . $area;
    }

    public static function bulletinAreaChoices(int $user, int $caller, string $after): array
    {
        if ($caller > 0 ? !CM_FIDO_BPQ_Import::identity_by_id($caller) : !CM_FIDO_Packet_Users::terminal_profile($user)) {
            return [];
        }
        return CM_FIDO_Packet_Bulletins::terminal_area_choices(CM_FIDO_Packet_Bulletins::reader_id($user, $caller), $after);
    }

    /** Keep message bodies separate from untrusted headings and the local reply hint. */
    public static function mail(int $user, string $command, string $argument, string $area, int $caller = 0, bool $packetMail = false, ?int $radioPort = null): string|array|null
    {
        if (!in_array($command, ['AREAS', 'L', 'LR', 'LL', 'LM', 'LP', 'LMP', 'LB', 'R', 'RP', 'HOMEBBS'], true)) {
            return null;
        }
        $profile = $caller > 0 ? CM_FIDO_BPQ_Import::identity_by_id($caller) : CM_FIDO_Packet_Users::terminal_profile($user);
        if (!$profile) {
            return 'Sign in as an approved packet caller.';
        }
        if ($command === 'HOMEBBS') {
            return $argument === '' ? 'Home BBS: ' . ($profile->home_bbs ?: '(unset)') : 'Set your home BBS in the WordPress packet profile.';
        }
        if ($command === 'AREAS') {
            global $wpdb;
            $table = CM_FIDO_Packet_Bulletins::areas_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
            $rows = (array) $wpdb->get_col($wpdb->prepare("SELECT area_tag FROM %i WHERE enabled=1 ORDER BY area_tag LIMIT 200", $table));
            return $argument === '' ? self::listing($rows, 'No bulletin areas.') . "\nAREA tag selects an area."
                : 'Use AREAS without an argument.';
        }
        $selected = in_array($command, ['LM', 'LP', 'LMP', 'RP'], true) ? '' : $area;
        if ($command === 'LB' && $selected === '') {
            return 'Select a bulletin area with AREA tag. Use AREAS to list enabled areas.';
        }
        if ($command === 'R' || $command === 'RP') {
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $argument)) {
                return 'Use ' . $command . ' message-number. Bulletin numbers refer to the selected AREA.';
            }
            if ($selected !== '') {
                $row = CM_FIDO_Packet_Bulletins::terminal_reader_message(
                    CM_FIDO_Packet_Bulletins::reader_id($user, $caller), $selected, (int) $argument
                );
                $message = $row ? ['subject' => $row->subject, 'body' => $row->body, 'from' => $row->from_field] : [];
            } else {
                $message = self::message($user, $selected, (int) $argument, $caller, $packetMail, $radioPort);
            }
            if (!$message) {
                return 'Message unavailable in this mailbox or area.';
            }
            $sender = $caller ? (CM_FIDO_Terminal_Callers::packetSender($caller)['profile'] ?? null) : $profile;
            $hint = $selected !== '' && !empty($sender->permit_email)
                && CM_FIDO_Packet_Bulletins::reply_callsign($message['from']) !== ''
                ? "\n\nREPLY " . $argument . ' - Reply privately to the sender' : '';
            return [
                'heading' => 'From: ' . $message['from'] . "\nSubject: " . $message['subject'] . "\n",
                'body' => $message['body'], 'hint' => $hint,
            ];
        }

        $first = 1;
        $last = PHP_INT_MAX;
        if ($argument !== '' || $command === 'LL') {
            if (!preg_match('/^([1-9][0-9]{0,9})(?:-([1-9][0-9]{0,9}))?$/D', $argument, $range)) {
                return 'Use ' . $command . ' [message-number or first-last].';
            }
            $first = (int) $range[1];
            $last = (int) ($range[2] ?? $range[1]);
            if ($first > $last) {
                return 'The ending message number must be at least the starting number.';
            }
        }
        $rows = [];
        $oldest = $command === 'LR';
        if ($selected !== '') {
            global $wpdb;
            $areas = CM_FIDO_Packet_Bulletins::areas_table();
            $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
            $order = $oldest ? 'ASC' : 'DESC';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
            $messages = $wpdb->get_results($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
                "SELECT b.message_number AS id,b.from_field,b.subject FROM %i b INNER JOIN %i a ON a.id=b.area_id WHERE a.enabled=1 AND a.area_tag=%s AND b.message_number BETWEEN %d AND %d ORDER BY b.message_number {$order} LIMIT 50",
                $bulletins, $areas, $selected, $first, $last
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ));
            $empty = 'No matching bulletins in ' . $selected . '.';
        } else {
            $messages = $packetMail && $caller ? CM_FIDO_Packet_Users::nativeRows($caller, $first, $last, $oldest, false, 50, $radioPort)
                : ($caller > 0 ? CM_FIDO_Terminal_Callers::mail($caller, 0, $oldest, $first, $last)
                : CM_FIDO_Packet_Users::terminal_personal_inbox($user, $oldest, $first, $last));
            $empty = 'No matching personal messages.';
        }
        foreach ((array) $messages as $message) {
            $rows[] = sprintf('%d %-10s %s', $message->id, $message->from_field, $message->subject);
        }
        return self::listing($rows, $empty);
    }

    /** Prepare a new or reply draft using only the caller's mailbox or selected area. */
    public static function draft(int $user, string $command, string $argument, string $area, int $caller = 0, ?int $radioPort = null)
    {
        $profile = $caller ? (CM_FIDO_Terminal_Callers::packetSender($caller)['profile'] ?? null)
            : CM_FIDO_Packet_Users::terminal_profile($user);
        if (!$profile) {
            return 'Sign in as an approved packet caller.';
        }
        if ($command === 'REPLY') {
            return self::bulletinReply($profile, $argument, $area);
        }
        $selected = in_array($command, ['SP', 'SRP'], true) ? '' : $area;
        if ($command === 'SB' && $selected === '') {
            return 'Select a bulletin area with AREA tag before composing.';
        }
        if ($selected !== '') {
            if (!CM_FIDO_Packet_Bulletins::find_enabled_area($selected)) {
                return 'The selected bulletin area is unavailable.';
            }
            if (!CM_FIDO_Packet_Bulletins::user_can_compose_bulletins($user, $caller)) {
                return 'Your packet profile cannot post bulletins.';
            }
        } elseif (empty($profile->permit_email) && !((in_array($command,['SR','SRP'],true) || ($command==='SP' && strncasecmp(trim($argument),'SMTP:',5)===0))
            && class_exists(CM_FIDO_ISP_Mail::class) && CM_FIDO_ISP_Mail::allowed($user,$caller)!==null)) {
            return 'Your packet profile cannot send personal mail.';
        }

        $draft = ['area' => $selected, 'recipient' => '', 'route' => '', 'subject' => '', 'body' => '', 'stage' => 'subject'];
        if ($command === 'SR' || $command === 'SRP') {
            if (!preg_match('/^([1-9][0-9]{0,9})(?: +@([^\s@]{1,128}))?$/D', $argument, $reply)) {
                return 'Use ' . $command . ' message-number [@route].';
            }
            if ($caller && $selected === '') {
                $draft['personal_parent'] = (int)$reply[1];
                if (!CM_FIDO_Packet_Users::nativeCanReply($caller,(int)$reply[1])) return 'Message unavailable or replies disabled.';
            }
            $message = self::message($user, $selected, (int) $reply[1], $caller, true, $radioPort);
            if (!$message) {
                return 'Message unavailable in this mailbox or area.';
            }
            $draft['route'] = strtoupper($reply[2] ?? '');
            $subject = $message['subject'];
            $draft['subject'] = strncasecmp($subject, 'Re:', 3) === 0 ? $subject : 'Re: ' . $subject;
            $draft['subject'] = wp_check_invalid_utf8(substr($draft['subject'], 0, 255), true) ?: 'Re: packet message';
            $draft['stage'] = 'body';
            if ($selected === '') {
                if (empty($message['isp']) && empty($profile->permit_email)) return 'Your packet profile cannot send personal mail.';
                $address = !empty($message['isp'])
                    ? self::personalAddress($user, 'SMTP:' . $message['from'], $caller)
                    : self::address($message['from'], true);
                if ($address === null) {
                    return 'The original sender has no usable packet callsign. Use SP to address a new message.';
                }
                $draft['recipient'] = $address[0];
                $draft['route'] = $draft['route'] !== '' ? $draft['route'] : $address[1];
            } else {
                $draft['quote'] = CM_FIDO_Packet_Bulletins::quote_bulletin($message['from'], $message['body']);
            }
            return $draft;
        }

        if ($selected !== '') {
            if ($argument !== '' && !preg_match('/^@([^\s@]{1,128})$/D', $argument, $route)) {
                return 'Use ' . $command . ' [@route] to post in the selected area.';
            }
            $draft['route'] = strtoupper($route[1] ?? '');
            return $draft;
        }
        if ($argument === '') {
            $draft['stage'] = 'recipient';
            return $draft;
        }
        $address = self::personalAddress($user, $argument, $caller);
        if ($address === null) {
            return 'Enter a base callsign, optionally followed by @route.';
        }
        [$draft['recipient'], $draft['route']] = $address;
        return $draft;
    }

    private static function bulletinReply(object $profile, string $argument, string $area)
    {
        if (empty($profile->permit_email)) {
            return 'Your packet profile cannot send personal mail.';
        }
        if ($area === '' || !preg_match('/^([1-9][0-9]{0,9})(?: +@([^\s@]{1,128}))?$/D', $argument, $match)) {
            return 'Select a bulletin area, then use REPLY message-number [@route].';
        }
        $reply = CM_FIDO_Packet_Bulletins::personal_reply_fields($area, (int) $match[1]);
        if ($reply === null) {
            return 'The bulletin or its sender is unavailable for reply.';
        }
        return [
            'area' => '', 'recipient' => $reply['recipient'], 'route' => strtoupper($match[2] ?? $reply['route']),
            'subject' => $reply['subject'], 'body' => '', 'quote' => $reply['quote'], 'stage' => 'body',
        ];
    }

    public static function personalAddress(int $user, string $input, int $caller = 0): ?array
    {
        $input = trim($input);
        if (strncasecmp($input, 'SMTP:', 5) === 0) {
            $email = trim(substr($input, 5));
            return class_exists('CM_FIDO_ISP_Mail') && CM_FIDO_ISP_Mail::allowed($user, $caller) !== null && CM_FIDO_ISP_Mail::address($email)
                ? ['SMTP:' . $email, ''] : null;
        }
        return self::address($input);
    }

    public static function address(string $input, bool $reply = false): ?array
    {
        if (!preg_match('/^([A-Z0-9]{1,6})(?:-([0-9]|1[0-5]))?(?:@([^\s@]{1,128}))?$/iD', trim($input), $parts)
            || (!$reply && ($parts[2] ?? '') !== '')) {
            return null;
        }
        return [strtoupper($parts[1]), strtoupper($parts[3] ?? '')];
    }

    public static function submit(int $user, array $draft, int $caller = 0)
    {
        if ($caller && isset($draft['personal_parent']) && !CM_FIDO_Packet_Users::nativeCanReply($caller,$draft['personal_parent'])) {
            return new WP_Error('packet_reply_denied','Message unavailable or replies disabled.');
        }
        if ($caller ? !CM_FIDO_Terminal_Callers::packetSender($caller) : !CM_FIDO_Packet_Users::terminal_profile($user)) {
            return new WP_Error('packet_terminal_sign_in', __('Sign in as an approved packet caller.', 'anything-goes-bbs'));
        }
        $body = $draft['body'];
        if (!empty($draft['quote']) && trim($body) !== '') {
            $body = rtrim($body, "\r\n") . str_replace("\n", "\r\n", $draft['quote']);
        }
        return $draft['area'] === ''
            ? CM_FIDO_Packet_Users::submit_personal($user, $draft['recipient'], $draft['route'], $draft['subject'], $body, false, [], $caller > 0, 0, $caller)
            : CM_FIDO_Packet_Bulletins::submit_bulletin($user, $draft['area'], $draft['route'], $draft['subject'], $body, 0, $caller);
    }

    private static function message(int $user, string $area, int $number, int $caller = 0, bool $packetMail = false, ?int $radioPort = null): array
    {
        if ($area === '') {
            if ($caller && $packetMail) {
                if ($radioPort !== null) {
                    try {
                        (new CM_FIDO_Mailbox(0,$caller,radio:true,accessPort:$radioPort))->open('ip'.$number,true);
                    } catch (RuntimeException $e) {
                        return [];
                    }
                }
                $row = CM_FIDO_Packet_Users::terminal_reader_message(0, $number, $caller);
                return $row ? ['subject'=>$row->subject, 'body'=>$row->body, 'from'=>$row->from_field, 'isp'=>CM_FIDO_ISP_Mail::is_import($row)] : [];
            }
            if ($caller > 0) {
                $row = CM_FIDO_Terminal_Callers::mail($caller, $number);
                return $row ? ['subject' => $row->subject, 'body' => $row->body, 'from' => 'SYSOP'] : [];
            }
            return CM_FIDO_Packet_Users::terminal_personal_message($user, $number);
        }
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
        $message = $wpdb->get_row($wpdb->prepare(
            "SELECT b.subject,b.body,b.from_field FROM %i b INNER JOIN %i a ON a.id=b.area_id WHERE a.enabled=1 AND a.area_tag=%s AND b.message_number=%d LIMIT 1",
            $bulletins, $areas, $area, $number
        ));
        return $message ? ['subject' => (string) $message->subject, 'body' => (string) $message->body, 'from' => (string) $message->from_field] : [];
    }

    private static function listing(array $rows, string $empty): string
    {
        return $rows ? implode("\n", array_slice($rows, 0, 200)) : $empty;
    }
}
