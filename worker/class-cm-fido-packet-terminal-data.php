<?php
declare(strict_types=1);

/** Read the same Port 1 snapshot and packet mail stores used by WordPress. */
final class CM_FIDO_Packet_Terminal_Data
{
    private const SYSOP_COMMANDS = [
        'DOHOUSEKEEPING', 'EU', 'EXPORT', 'FWD', 'IMPORT', 'REROUTEMSGS',
        'SETNEXTMESSAGENUMBER', 'SHOWRMSPOLL', 'UH',
    ];

    public static function isSysop(int $user): bool
    {
        return CM_FIDO_Packet_Users::terminal_profile($user) !== null && user_can($user, 'manage_options');
    }

    public static function sysopHelp(): string
    {
        return "Sysop commands:\nFWD - Review forwarding partners\nEU callsign - Review packet user flags\n"
            . "DOHOUSEKEEPING EXPORT IMPORT REROUTEMSGS SETNEXTMESSAGENUMBER SHOWRMSPOLL UH - no terminal handler";
    }

    public static function sysop(int $user, string $command, string $argument): ?string
    {
        if (!in_array($command, self::SYSOP_COMMANDS, true) || !self::isSysop($user)) {
            return null;
        }
        if ($command === 'FWD') {
            $rows = [];
            foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $partner) {
                $rows[] = sprintf('%-10s %s', $partner['callsign'], empty($partner['enabled']) ? 'Disabled' : 'Enabled');
            }
            return self::listing(array_slice($rows, 0, 100), 'No forwarding partners.') . "\nChange forwarding settings in WordPress.";
        }
        if ($command === 'EU') {
            $mapping = CM_FIDO_Packet_Users::resolve_personal_recipient(strtoupper($argument));
            $profile = CM_FIDO_Packet_Users::terminal_profile((int) ($mapping['user_id'] ?? 0));
            if (!$profile) {
                return 'Use EU callsign for an approved linked packet user.';
            }
            $flags = [
                'bbs_user' => 'BBS', 'pms_user' => 'PMS', 'expert' => 'EXPERT',
                'permit_email' => 'PERSONAL', 'allow_sending_bulls' => 'BULLETINS',
            ];
            $enabled = [];
            foreach ($flags as $key => $label) {
                if (!empty($profile->$key)) {
                    $enabled[] = $label;
                }
            }
            $summary = $enabled ? implode(' ', $enabled) : 'No enabled flags shown';
            return $profile->callsign . ': ' . $summary . "\nChange user flags in WordPress.";
        }
        return 'This Sysop command has no terminal handler.';
    }

    private static function status(string $path): ?array
    {
        $path = $path ?: (getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json');
        $json = @file_get_contents($path, false, null, 0, 2097152);
        $status = is_string($json) ? json_decode($json, true) : null;
        $updated = is_array($status) ? strtotime((string) ($status['updated_at'] ?? '')) : false;
        return $updated !== false && time() - $updated <= 120 ? $status : null;
    }

    public static function connectTarget(string $target, string $path = ''): string
    {
        $status = self::status($path);
        $peers = (array) ($status['peers'] ?? []);
        if (isset($peers[$target])) {
            return $target;
        }
        $resolved = [];
        foreach ((array) ($status['nodes'] ?? []) as $node) {
            if (strcasecmp((string) $node['alias'], $target) === 0 && isset($peers[$node['callsign']])) {
                $resolved[$node['callsign']] = true;
            }
        }
        return count($resolved) === 1 ? (string) array_key_first($resolved) : $target;
    }

    /** Each heard-capable port supplies its own snapshot path and enabled setting. */
    public static function heard(string $command, string $argument, array $ports): string
    {
        if (!preg_match('/^([1-9][0-9]{0,2})(?: +([A-Z0-9*?-]{1,12}))?$/iD', trim($argument), $parts)) {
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
        $status = self::status($ports[$port]['path']);
        if ($status === null) {
            return "Port $port live status is unavailable.";
        }
        $pattern = strtoupper($parts[2] ?? '*');
        $peers = (array) ($status['peers'] ?? []);
        uasort($peers, static function (array $a, array $b): int {
            return strcmp((string) ($b['last_heard'] ?? ''), (string) ($a['last_heard'] ?? ''));
        });
        $rows = [];
        $now = time();
        foreach ($peers as $peer) {
            $heard = strtotime((string) ($peer['last_heard'] ?? ''));
            if ($heard === false || !fnmatch($pattern, (string) $peer['callsign'])) {
                continue;
            }
            $elapsed = max(0, $now - $heard);
            $when = $command === 'MHU'
                ? gmdate('M d H:i:s', $heard) . ' UTC'
                : sprintf('%02d:%s', intdiv($elapsed, 86400), gmdate('H:i:s', $elapsed));
            $rows[] = sprintf('%-10s %s', $peer['callsign'], $when);
        }
        $heading = $command === 'MHU' ? 'UTC' : 'elapsed DD:HH:MM:SS';
        return "Heard list for Port $port ($heading)\n" . self::listing($rows, 'No matching stations heard.');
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
            if ($via !== '') {
                if (!in_array($via, array_column($neighbours, 'call'), true)) {
                    continue;
                }
            } elseif ($target !== '' && !$byCall && !fnmatch($target, (string) $node['callsign'])
                && !fnmatch($target, strtoupper((string) $node['alias']))) {
                continue;
            }
            $rows[] = sprintf('%-6s %-10s %s', $node['alias'], $node['callsign'], $node['quality'] ?? '-');
            if ($target !== '' && !$byCall && $via === '' && strpbrk($target, '*?') === false) {
                foreach ($neighbours as $route) {
                    $rows[] = sprintf('  via %-10s port %d quality %d', $route['call'], $route['port'], $route['quality']);
                }
            }
        }
        return self::listing($rows, 'No matching nodes.');
    }

    public static function mail(int $user, string $command, string $argument): ?string
    {
        if (!in_array($command, ['L', 'LR', 'LM', 'LP', 'LMP', 'LB', 'R', 'HOMEBBS'], true)) {
            return null;
        }
        $profile = CM_FIDO_Packet_Users::terminal_profile($user);
        if (!$profile) {
            return 'Sign in as an approved linked packet user.';
        }
        if ($command === 'HOMEBBS') {
            return $argument === '' ? 'Home BBS: ' . ($profile->home_bbs ?: '(unset)') : 'Set your home BBS in the WordPress packet profile.';
        }
        if ($command === 'LB') {
            return self::bulletins($argument);
        }
        if ($command === 'R') {
            if (preg_match('/^([A-Z0-9][A-Z0-9_.-]{0,63}) +([1-9][0-9]{0,9})$/iD', $argument, $parts)) {
                return self::bulletins($parts[1], (int) $parts[2]);
            }
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $argument)) {
                return 'R number reads personal mail. R area number reads a bulletin.';
            }
            $message = CM_FIDO_Packet_Users::terminal_personal_message($user, (int) $argument);
            return $message ? $message[0] . "\n\n" . substr($message[1], 0, 16000) : 'Personal message unavailable.';
        }
        if ($argument !== '') {
            return 'Use L, LR, LM or LP without arguments to list personal mail.';
        }
        $rows = [];
        foreach (CM_FIDO_Packet_Users::terminal_personal_inbox($user, $command === 'LR') as $message) {
            $rows[] = sprintf('%d %-10s %s', $message->id, $message->from_field, $message->subject);
        }
        return self::listing($rows, 'No personal mail.');
    }

    private static function bulletins(string $area, int $number = 0): string
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        if ($area === '') {
            $rows = (array) $wpdb->get_col("SELECT area_tag FROM {$areas} WHERE enabled=1 ORDER BY area_tag LIMIT 200");
            return self::listing($rows, 'No bulletin areas.') . "\nLB area lists messages.";
        }
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/iD', $area)) {
            return 'Invalid bulletin area.';
        }
        if ($number > 0) {
            $message = $wpdb->get_row($wpdb->prepare(
                "SELECT b.subject,b.body FROM {$bulletins} b INNER JOIN {$areas} a ON a.id=b.area_id WHERE a.enabled=1 AND a.area_tag=%s AND b.message_number=%d LIMIT 1",
                strtoupper($area), $number
            ));
            return $message ? (string) $message->subject . "\n\n" . substr((string) $message->body, 0, 16000) : 'Bulletin unavailable.';
        }
        $rows = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT b.message_number,b.subject FROM {$bulletins} b INNER JOIN {$areas} a ON a.id=b.area_id WHERE a.enabled=1 AND a.area_tag=%s ORDER BY b.message_number DESC LIMIT 50",
            strtoupper($area)
        )) as $message) {
            $rows[] = sprintf('%d %s', $message->message_number, $message->subject);
        }
        return self::listing($rows, 'No bulletins in that area.');
    }

    private static function listing(array $rows, string $empty): string
    {
        return $rows ? implode("\n", array_slice($rows, 0, 200)) : $empty;
    }
}
