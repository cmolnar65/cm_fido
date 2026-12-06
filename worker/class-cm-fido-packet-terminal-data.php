<?php
declare(strict_types=1);

/** Read the same Port 1 snapshot and packet mail stores used by WordPress. */
final class CM_FIDO_Packet_Terminal_Data
{
    public static function topology(string $command, string $argument): string
    {
        $path = getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json';
        $json = @file_get_contents($path, false, null, 0, 2097152);
        $status = is_string($json) ? json_decode($json, true) : null;
        $updated = is_array($status) ? strtotime((string) ($status['updated_at'] ?? '')) : false;
        if ($updated === false || time() - $updated > 120) {
            return 'Port 1 live status is unavailable.';
        }
        $rows = [];
        if ($command === 'LINKS') {
            foreach ((array) ($status['peers'] ?? []) as $peer) {
                if (($peer['state'] ?? '') === 'connected') {
                    $rows[] = sprintf('1 %-10s %s', $peer['callsign'], $peer['direction']);
                }
            }
        } else {
            $target = strtoupper($argument);
            foreach ((array) ($status['nodes'] ?? []) as $node) {
                if ($target !== '' && $target !== $node['callsign'] && $target !== strtoupper((string) $node['alias'])) {
                    continue;
                }
                if ($command === 'NODES') {
                    $rows[] = sprintf('%-6s %-10s %s', $node['alias'], $node['callsign'], $node['quality'] ?? '-');
                }
                if ($command === 'ROUTES' || $target !== '') {
                    foreach ((array) ($node['neighbours'] ?? []) as $route) {
                        $rows[] = sprintf('%-10s via %-10s port %d quality %d', $node['callsign'], $route['call'], $route['port'], $route['quality']);
                        if (count($rows) >= 200) {
                            break 2;
                        }
                    }
                }
                if (count($rows) >= 200) {
                    break;
                }
            }
        }
        return self::listing($rows, 'No matching ' . strtolower($command) . '.');
    }

    public static function mail(int $user, string $command, string $argument): ?string
    {
        if (!in_array($command, ['L', 'LR', 'LM', 'LP', 'LMP', 'LB', 'R', 'HOMEBBS'], true)) {
            return null;
        }
        $profile = CM_FIDO_Packet_Users::terminal_profile($user);
        if (!$profile) {
            return 'Use an SSH key assigned to an approved packet user.';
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
        return $rows ? implode("\n", $rows) : $empty;
    }
}
