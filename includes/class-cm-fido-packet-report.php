<?php

defined('ABSPATH') || exit;

/** Administrator-only operational counts for packet mail and its receive spool. */
final class CM_FIDO_Packet_Report
{
    private const SPOOL = '/var/lib/cm-fido-packet/ax25-inbound';
    private const LOG = '/var/lib/cm-fido-packet/axip.jsonl';
    private const LOG_BYTES = 16777216;

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view packet reports.', 'cm-fido'), '', ['response' => 403]);
        }

        $day = current_datetime()->setTime(0, 0);
        $utc = new DateTimeZone('UTC');
        $start = $day->setTimezone($utc)->format('Y-m-d H:i:s');
        $end = $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $activity = self::read_activity(strtotime($start . ' UTC'), strtotime($end . ' UTC'));

        echo '<div class="wrap"><h1>' . esc_html__('Packet Report', 'cm-fido') . '</h1><p>'
            . esc_html(sprintf(__('Today is %1$s in the site time zone (%2$s). Stored counts include all retained dates.', 'cm-fido'), $day->format('Y-m-d'), wp_timezone_string()))
            . '</p>';

        self::render_partners($activity, $start, $end);
        self::render_mail_counts($start, $end);
        self::render_spool($activity);
        echo '</div>';
    }

    private static function render_partners(array $activity, string $start, string $end): void
    {
        global $wpdb;
        $snapshot = get_option('cm_fido_packet_forwarding_status', []);
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $private = CM_FIDO_Packet_Bulletins::deferred_table();
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        $rows = [];

        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $card) {
            if (empty($card['enabled'])) {
                continue;
            }
            $call = strtoupper(trim((string) $card['callsign']));
            $peer = strtoupper((string) ($snapshot['partners'][$call]['peer'] ?? ''));
            $events = $activity['peers'][$peer ?: $call] ?? [];
            $received = $wpdb->get_row($wpdb->prepare(
                "SELECT (SELECT COUNT(*) FROM {$private} WHERE message_type='P' AND source_map_peer IN (%s,%s)
                    AND received_at >= %s AND received_at < %s) AS personal,
                        (SELECT COUNT(*) FROM {$bulletins} WHERE source_map_peer<>'' AND source_map_peer IN (%s,%s)
                    AND received_at >= %s AND received_at < %s) AS bulletins",
                $peer ?: $call, $call, $start, $end, $peer ?: $call, $call, $start, $end
            ), ARRAY_A);
            $sent = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(CASE WHEN message_type='P' THEN 1 END) AS personal,
                        COUNT(CASE WHEN message_type='B' THEN 1 END) AS bulletins
                 FROM {$outgoing} WHERE route_peer=%s AND state='sent' AND state_detail='forwarded'
                   AND sent_at >= %s AND sent_at < %s",
                $call, $start, $end
            ), ARRAY_A);
            $failures = [];
            foreach (($events['failures'] ?? []) as $reason => $count) {
                $failures[] = $reason . ' (' . $count . ')';
            }
            $rows[] = [
                $call, $peer ?: '—',
                $activity['available'] ? ($events['ax25_inbound'] ?? 0) : '—',
                $activity['available'] ? ($events['ax25_outbound'] ?? 0) : '—',
                $activity['available'] ? ($events['inbound'] ?? 0) : '—',
                $activity['available'] ? ($events['outbound'] ?? 0) : '—',
                $received['personal'] ?? '—', $received['bulletins'] ?? '—',
                $sent['personal'] ?? '—', $sent['bulletins'] ?? '—',
                $failures ? implode(', ', $failures) : '—',
            ];
        }

        echo '<h2>' . esc_html__('Enabled forwarding partners today', 'cm-fido') . '</h2><p>'
            . esc_html__('AX.25 counts link connections. FBB counts inbound mailbox opens and outbound session attempts. Mail counts use stored inbound messages and acknowledged outbound deliveries.', 'cm-fido')
            . '</p>';
        echo '<p>' . esc_html($activity['coverage']) . '</p>';
        self::table([
            __('Partner', 'cm-fido'), __('MAP peer', 'cm-fido'), __('AX.25 inbound', 'cm-fido'), __('AX.25 outbound', 'cm-fido'),
            __('Inbound FBB opens', 'cm-fido'), __('Outbound FBB attempts', 'cm-fido'), __('Personal received', 'cm-fido'), __('Bulletins received', 'cm-fido'),
            __('Personal sent', 'cm-fido'), __('Bulletins sent', 'cm-fido'), __('Failures', 'cm-fido'),
        ], $rows);
    }

    private static function render_mail_counts(string $start, string $end): void
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $private = CM_FIDO_Packet_Bulletins::deferred_table();

        echo '<h2>' . esc_html__('Bulletins by area', 'cm-fido') . '</h2>';
        self::table([__('Area', 'cm-fido'), __('Stored', 'cm-fido'), __('Incoming today', 'cm-fido')],
            $wpdb->get_results($wpdb->prepare(
                "SELECT a.area_tag, COUNT(b.id),
                        COUNT(CASE WHEN b.source_map_peer<>'' AND b.received_at >= %s AND b.received_at < %s THEN 1 END)
                 FROM {$areas} a LEFT JOIN {$bulletins} b ON b.area_id=a.id
                 GROUP BY a.id,a.area_tag ORDER BY a.area_tag",
                $start, $end
            ), ARRAY_N));

        echo '<h2>' . esc_html__('Stored private mail by recipient', 'cm-fido') . '</h2>';
        self::table([__('WordPress user ID', 'cm-fido'), __('Account', 'cm-fido'), __('Stored', 'cm-fido'), __('New today', 'cm-fido')],
            $wpdb->get_results($wpdb->prepare(
                "SELECT d.recipient_user_id, COALESCE(u.display_name,%s), COUNT(*),
                        COUNT(CASE WHEN d.received_at >= %s AND d.received_at < %s THEN 1 END)
                 FROM {$private} d LEFT JOIN {$wpdb->users} u ON u.ID=d.recipient_user_id
                 WHERE d.message_type='P' AND d.recipient_user_id>0
                 GROUP BY d.recipient_user_id,u.display_name ORDER BY u.display_name,d.recipient_user_id",
                __('Deleted account', 'cm-fido'), $start, $end
            ), ARRAY_N));

        $unassigned = $wpdb->get_var("SELECT COUNT(*) FROM {$private} WHERE message_type='P' AND COALESCE(recipient_user_id,0)=0");
        echo '<p>' . esc_html(sprintf(__('Stored private messages awaiting an account assignment: %s', 'cm-fido'), $unassigned ?? '—')) . '</p>';
    }

    private static function read_activity(int $start, int $end): array
    {
        $result = ['available' => false, 'peers' => [], 'rejections' => [], 'suppressed' => 0,
            'coverage' => __('AX/IP activity log unavailable. Connection and rejection counts are unavailable.', 'cm-fido')];
        $handle = @fopen(self::LOG, 'rb');
        if ($handle === false) {
            return $result;
        }
        $size = (int) (fstat($handle)['size'] ?? 0);
        if ($size > self::LOG_BYTES) {
            fseek($handle, $size - self::LOG_BYTES);
            fgets($handle, 65536);
        }
        $result['available'] = true;
        $result['coverage'] = $size > self::LOG_BYTES
            ? __('Activity covers the last 16 MiB of the current AX/IP log. Daily event counts may be partial.', 'cm-fido')
            : __('Activity covers the current AX/IP log. Daily event counts may be partial after log rotation.', 'cm-fido');
        while (($line = fgets($handle, 65536)) !== false) {
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $time = strtotime((string) ($row['time'] ?? ''));
            if ($time === false || $time < $start || $time >= $end) {
                continue;
            }
            $event = (string) ($row['event'] ?? '');
            $peer = strtoupper((string) ($row['peer'] ?? ''));
            $reason = (string) ($row['reason'] ?? $event);
            if ($event === 'frame_rejected') {
                $category = (string) ($row['transport'] ?? 'AX/IP');
                $key = $category . ' | ' . $reason;
                $result['rejections'][$key] = ($result['rejections'][$key] ?? 0) + 1;
            } elseif ($event === 'rejected_frame_logs_suppressed') {
                $result['suppressed'] += (int) ($row['count'] ?? 0);
            }
            if ($peer === '') {
                continue;
            }
            if ($event === 'ax25_link_connected' && in_array($row['direction'] ?? '', ['inbound', 'outbound'], true)) {
                $key = 'ax25_' . $row['direction'];
                $result['peers'][$peer][$key] = ($result['peers'][$peer][$key] ?? 0) + 1;
            } elseif ($event === 'packet_fbb_inbound_mailbox_opened' || $event === 'packet_fbb_outbound_session_started') {
                $key = $event === 'packet_fbb_inbound_mailbox_opened' ? 'inbound' : 'outbound';
                $result['peers'][$peer][$key] = ($result['peers'][$peer][$key] ?? 0) + 1;
            } elseif (preg_match('/^packet_fbb_.*(?:_failed|_rejected)$/D', $event) && $reason !== 'duplicate_bid') {
                $result['peers'][$peer]['failures'][$reason] = ($result['peers'][$peer]['failures'][$reason] ?? 0) + 1;
            }
        }
        fclose($handle);
        return $result;
    }

    private static function render_spool(array $activity): void
    {
        global $wpdb;
        echo '<h2>' . esc_html__('AX/IP inbound spool', 'cm-fido') . '</h2>';
        $directory = @opendir(self::SPOOL);
        if ($directory === false) {
            echo '<p>' . esc_html__('The AX/IP spool directory is unavailable.', 'cm-fido') . '</p>';
        } else {
            $counts = [];
            $pending = [];
            $protection = CM_FIDO_Packet_Bulletins::axip_session_protection(self::SPOOL . '/.fbb-sessions');
            while (($name = readdir($directory)) !== false) {
                $path = self::SPOOL . '/' . $name;
                if (is_link($path) || !is_file($path)) {
                    continue;
                }
                if (substr($name, -4) === '.tmp') {
                    $key = __('Temporary file', 'cm-fido');
                } elseif (!preg_match('/^\d{14}-[a-f0-9]{16}(?:\.processed)?\.json$/D', $name)) {
                    $key = __('Unexpected filename', 'cm-fido');
                } else {
                    $raw = @file_get_contents($path, false, null, 0, 65537);
                    $record = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
                    if (!is_array($record) || !is_string($record['frame_base64'] ?? null)) {
                        $key = __('Unreadable, oversized, or invalid spool record', 'cm-fido');
                    } else {
                        $frame = base64_decode($record['frame_base64'], true);
                        $decoded = is_string($frame) ? CM_FIDO_Packet_Bulletins::decode_ax25_frame($frame) : null;
                        if ($decoded === null) {
                            $key = __('Invalid AX.25 frame encoding or length', 'cm-fido');
                        } else {
                            $key = (string) ($record['processing_result'] ?? '');
                            if ($key === '' && !str_ends_with($name, '.processed.json')) {
                                $peer = strtoupper((string) ($record['peer_callsign'] ?? ''));
                                $peer = preg_match('/^[A-Z0-9-]{1,16}$/D', $peer) ? $peer : __('Unknown peer', 'cm-fido');
                                $type = self::pending_frame_type($decoded);
                                $timestamp = strtotime((string) ($record['received_at'] ?? ''));
                                if ($timestamp === false) {
                                    $fallback = DateTimeImmutable::createFromFormat('!YmdHis', substr($name, 0, 14), new DateTimeZone('UTC'));
                                    $timestamp = $fallback ? $fallback->getTimestamp() : null;
                                }
                                $group = $pending[$peer][$type] ?? ['count' => 0, 'oldest' => null, 'recovery' => 0];
                                ++$group['count'];
                                if ($timestamp !== null && ($group['oldest'] === null || $timestamp < $group['oldest'])) {
                                    $group['oldest'] = $timestamp;
                                }
                                if (isset($protection['queue_ids'][substr($name, 0, -5)])) {
                                    ++$group['recovery'];
                                }
                                $pending[$peer][$type] = $group;
                                continue;
                            }
                            if ($key === '') {
                                $key = __('Processed debug record', 'cm-fido');
                            }
                        }
                    }
                }
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            closedir($directory);
            if ($counts) {
                self::count_table($counts);
            }
            echo '<h3>' . esc_html__('Pending frames by peer and type', 'cm-fido') . '</h3><p>'
                . esc_html__('Recovery references count frame IDs in saved FBB sessions. Frame types describe observed traffic and do not determine whether a file can be removed.', 'cm-fido')
                . '</p>';
            $rows = [];
            ksort($pending);
            foreach ($pending as $peer => $types) {
                uasort($types, static fn(array $left, array $right): int => $right['count'] <=> $left['count']);
                foreach ($types as $type => $group) {
                    $rows[] = [$peer, $type, $group['count'],
                        $group['oldest'] === null ? '—' : gmdate('Y-m-d H:i:s', $group['oldest']),
                        $protection === null ? '—' : $group['recovery']];
                }
            }
            self::table([__('Peer', 'cm-fido'), __('Frame type', 'cm-fido'), __('Count', 'cm-fido'),
                __('Oldest received (UTC)', 'cm-fido'), __('FBB recovery references', 'cm-fido')], $rows);
        }

        echo '<h2>' . esc_html__('Packet rejections logged today', 'cm-fido') . '</h2>';
        self::count_table($activity['rejections']);
        if ($activity['suppressed'] > 0) {
            echo '<p>' . esc_html(sprintf(__('Additional rate-limited rejection events: %d', 'cm-fido'), $activity['suppressed'])) . '</p>';
        }

        echo '<h2>' . esc_html__('Stored packet quarantine by reason', 'cm-fido') . '</h2>';
        self::table([__('Message type', 'cm-fido'), __('Reason', 'cm-fido'), __('Count', 'cm-fido')],
            $wpdb->get_results('SELECT message_type,reason,COUNT(*) FROM ' . CM_FIDO_Packet_Bulletins::quarantine_table()
                . ' GROUP BY message_type,reason ORDER BY COUNT(*) DESC,message_type,reason', ARRAY_N));
    }

    private static function pending_frame_type(array $frame): string
    {
        $control = $frame['control'];
        $pid = $frame['pid'];
        $payload = $frame['payload'];
        if (($control & 1) !== 0) {
            if (($control & 0xEF) === 0x03 && $pid === 0xCF) {
                if ($payload !== '' && $payload[0] === "\xFF") {
                    return __('NET/ROM NODES broadcast', 'cm-fido');
                }
                if (strlen($payload) === 7 && $payload[0] === "\xFE") {
                    return __('NET/ROM NODES request', 'cm-fido');
                }
                return __('NET/ROM UI frame', 'cm-fido');
            }
            return (string) $frame['type'];
        }
        if ($pid === 0xCF) {
            if (strlen($payload) < 20) {
                return __('Short NET/ROM frame', 'cm-fido');
            }
            $rtt = "\x98\x66\xA4\xA8\xA8\x40"; // AX.25-shifted L3RTT.
            if (substr($payload, 0, 6) === $rtt || substr($payload, 7, 6) === $rtt) {
                return __('NET/ROM L3RTT probe or echo', 'cm-fido');
            }
            $opcode = ord($payload[19]) & 0x0F;
            $controls = [
                1 => __('NET/ROM connect request', 'cm-fido'),
                2 => __('NET/ROM connect acknowledgment', 'cm-fido'),
                3 => __('NET/ROM disconnect request', 'cm-fido'),
                4 => __('NET/ROM disconnect acknowledgment', 'cm-fido'),
                6 => __('NET/ROM information acknowledgment', 'cm-fido'),
            ];
            if ($opcode !== 5) {
                return $controls[$opcode] ?? sprintf(__('NET/ROM opcode 0x%X', 'cm-fido'), $opcode);
            }
            $payload = substr($payload, 20);
            $transport = 'NET/ROM';
        } elseif ($pid === 0xF0) {
            $transport = 'AX.25';
        } else {
            return $pid === null ? __('AX.25 I-frame without PID', 'cm-fido')
                : sprintf(__('AX.25 I-frame PID 0x%02X', 'cm-fido'), $pid);
        }

        if ($payload === '' || preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $payload)) {
            return sprintf(__('%s information data', 'cm-fido'), $transport);
        }
        if (preg_match('/(?:^|[\r\n])(?:\[[^\]\r\n]+-[A-Z0-9]+\$?\](?=[\r\n]|$)|(?:Welcome|Hello)\b|de [A-Z0-9-]+>)/i', $payload)) {
            return sprintf(__('%s mailbox SID, greeting, or prompt', 'cm-fido'), $transport);
        }
        if (preg_match('/(?:^|[\r\n])(?:F[ABCSFQ](?=[ \r\n]|$)|F>)/i', $payload)) {
            return sprintf(__('%s FBB command', 'cm-fido'), $transport);
        }
        return sprintf(__('%s application text', 'cm-fido'), $transport);
    }

    private static function count_table(array $counts): void
    {
        arsort($counts);
        $rows = [];
        foreach ($counts as $reason => $count) {
            $rows[] = [$reason, $count];
        }
        self::table([__('Category or reason', 'cm-fido'), __('Count', 'cm-fido')], $rows);
    }

    private static function table(array $headers, ?array $rows): void
    {
        if ($rows === null) {
            echo '<p>' . esc_html__('Counts are unavailable.', 'cm-fido') . '</p>';
            return;
        }
        if (!$rows) {
            echo '<p>' . esc_html__('No records in this section.', 'cm-fido') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($headers as $header) {
            echo '<th scope="col">' . esc_html($header) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $value) {
                echo '<td>' . esc_html((string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}
