<?php

defined('ABSPATH') || exit;

/** Administrator-only operational counts for packet mail and its receive spool. */
final class CM_FIDO_Packet_Report
{
    private const SPOOL = '/var/lib/cm-fido-packet/ax25-inbound';

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view packet reports.', 'anything-goes-bbs'), '', ['response' => 403]);
        }

        echo '<div class="wrap"><h1>' . esc_html__('Packet Report', 'anything-goes-bbs') . '</h1>';
        self::render_port_status();
        require_once __DIR__ . '/class-cm-fido-fbb-activity.php';
        CM_FIDO_FBB_Activity::render();
        CM_FIDO_RF_History::render();
        require_once __DIR__ . "/class-cm-fido-axip-partners.php";
        CM_FIDO_AXIP_Partners::render();
        if (!CM_FIDO_Report_History::render_navigation('packet', 'cm-fido-packet-report')) {
            CM_FIDO_Housekeeping::render_panel();
            $day = current_datetime()->setTime(0, 0);
            $utc = new DateTimeZone('UTC');
            self::render_snapshot(
                $day->setTimezone($utc)->format('Y-m-d H:i:s'),
                $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')
            );
        }
        echo '</div>';
    }

    private static function render_port_status(): void
    {
        echo '<h2>' . esc_html__('Live Packet Port Status', 'anything-goes-bbs') . '</h2>';
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (empty($system['enable_packet_mail'])) {
            echo '<p>' . esc_html__('Packet Mail is disabled.', 'anything-goes-bbs') . '</p>';
            return;
        }

        require_once __DIR__ . '/class-cm-fido-worker-status.php';
        $workers = CM_FIDO_Worker_Status::service_states();
        $packet = array_replace_recursive(CM_FIDO_Packet_Mail_Settings::defaults(),
            (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []));
        $rows = [
            [1, $packet['port1']['port_id'] ?: __('AX/IP/UDP', 'anything-goes-bbs'), 'AX/IP/UDP',
                self::worker_state($workers, 'cm-fido-axip.service'), '—', '—'],
            [2, $packet['port2']['port_id'] ?: __('Terminal', 'anything-goes-bbs'), __('Terminal', 'anything-goes-bbs'),
                self::worker_state($workers, 'cm-fido-telnet.service'), '—', '—'],
        ];

        $snapshot = CM_FIDO_KISS_Port_Settings::liveStatus();
        foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
            if (empty($port['enabled'])) {
                continue;
            }
            $type = $port['driver'] ?? 'kiss';
            [$driver, $service] = match ($type) {
                'vara' => ['VARA HF', 'cm-fido-vara.service'],
                'agw' => ['BPQtoAGW', 'cm-fido-kiss.service'],
                default => ['KISS', 'cm-fido-kiss.service'],
            };
            $live = CM_FIDO_KISS_Port_Status::current($port, $snapshot);
            if ($live === []) {
                $link = isset($snapshot[$number]) ? __('Saved settings differ from live settings', 'anything-goes-bbs')
                    : __('No recent modem status', 'anything-goes-bbs');
            } else {
                $link = CM_FIDO_KISS_Port_Status::stateLabel($port, $live);
                if ($type === 'vara' && !empty($live['busy'])) {
                    $link .= ' · ' . __('Radio busy', 'anything-goes-bbs');
                }
                if (!empty($live['last_error'])) {
                    $link .= ' · ' . $live['last_error'];
                }
            }
            $rows[] = [$number, $port['id'] ?: $driver, $driver, self::worker_state($workers, $service),
                !empty($port['listen_only']) ? __('Listen only', 'anything-goes-bbs') : __('Receive and transmit', 'anything-goes-bbs'), $link];
        }

        self::table([__('Port', 'anything-goes-bbs'), __('Name', 'anything-goes-bbs'), __('Driver', 'anything-goes-bbs'),
            __('Worker status', 'anything-goes-bbs'), __('Mode', 'anything-goes-bbs'), __('Modem status', 'anything-goes-bbs')], $rows, []);
    }

    private static function worker_state(?array $workers, string $name): string
    {
        if ($workers === null) {
            return __('Unavailable', 'anything-goes-bbs');
        }
        if (!isset($workers[$name])) {
            return __('Unit not installed', 'anything-goes-bbs');
        }
        [$state, $substate] = $workers[$name];
        return $state === '' ? __('Unknown', 'anything-goes-bbs')
            : $state . ($substate === '' || $substate === $state ? '' : " ($substate)");
    }

    /** Internal report renderer for the administrator screen and scheduled snapshots. */
    public static function render_snapshot(string $start, string $end): void
    {
        $activity = self::read_activity($start, $end);
        self::render_partners($activity, $start, $end);
        self::render_mail_counts($start, $end);
        self::render_spool($activity);
    }

    private static function render_partners(array $activity, string $start, string $end): void
    {
        global $wpdb;
        $snapshot = get_option('cm_fido_packet_forwarding_status', []);
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $private = CM_FIDO_Packet_Bulletins::deferred_table();
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        $rows = [];
        $failureTotal = 0;

        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $card) {
            if (empty($card['enabled'])) {
                continue;
            }
            $call = strtoupper(trim((string) $card['callsign']));
            $peer = strtoupper((string) ($snapshot['partners'][$call]['peer'] ?? ''));
            $events = $activity['peers'][$peer ?: $call] ?? [];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $received = $wpdb->get_row($wpdb->prepare(
                "SELECT (SELECT COUNT(*) FROM %i WHERE message_type='P' AND source_map_peer IN (%s,%s)
                    AND received_at >= %s AND received_at < %s) AS personal,
                        (SELECT COUNT(*) FROM %i WHERE source_map_peer<>'' AND source_map_peer IN (%s,%s)
                    AND received_at >= %s AND received_at < %s) AS bulletins",
                $private, $peer ?: $call, $call, $start, $end, $bulletins, $peer ?: $call, $call, $start, $end), ARRAY_A);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $sent = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(CASE WHEN message_type='P' THEN 1 END) AS personal,
                        COUNT(CASE WHEN message_type='B' THEN 1 END) +
                        (SELECT COUNT(*) FROM %i WHERE route_peer=%s AND state='sent'
                         AND state_detail='forwarded' AND sent_at >= %s AND sent_at < %s) AS bulletins
                 FROM %i WHERE route_peer=%s AND state='sent' AND state_detail='forwarded'
                   AND sent_at >= %s AND sent_at < %s",
                $deliveries, $call, $start, $end, $outgoing, $call, $start, $end), ARRAY_A);
            $failures = [];
            foreach (($events['failures'] ?? []) as $reason => $count) {
                $failures[] = $reason . ' (' . $count . ')';
                $failureTotal += $count;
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

        echo '<h2>' . esc_html__('Enabled forwarding partners today', 'anything-goes-bbs') . '</h2><p>'
            . esc_html__('AX.25 counts link connections. FBB counts inbound mailbox opens and outbound session attempts. Mail counts use stored inbound messages and acknowledged outbound deliveries.', 'anything-goes-bbs')
            . '</p>';
        echo '<p>' . esc_html($activity['coverage']) . '</p>';
        self::table([
            __('Partner', 'anything-goes-bbs'), __('MAP peer', 'anything-goes-bbs'), __('AX.25 inbound', 'anything-goes-bbs'), __('AX.25 outbound', 'anything-goes-bbs'),
            __('Inbound FBB opens', 'anything-goes-bbs'), __('Outbound FBB attempts', 'anything-goes-bbs'), __('Personal received', 'anything-goes-bbs'), __('Bulletins received', 'anything-goes-bbs'),
            __('Personal sent', 'anything-goes-bbs'), __('Bulletins sent', 'anything-goes-bbs'), __('Failures', 'anything-goes-bbs'),
        ], $rows, range(2, 9), [10 => $activity['available'] ? $failureTotal : null]);
    }

    public static function recordJs8Request(int $area, int $now): void
    {
        global $wpdb;
        // Area 0 is reserved for WX?; bulletin IDs are counted under their actual area.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically increment the report counter.
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (report_day,area_id,quantity) VALUES (%s,%d,1) ON DUPLICATE KEY UPDATE quantity=quantity+1',
            CM_FIDO_Packet_Bulletins::js8_requests_table(), wp_date('Y-m-d', $now), $area
        ));
    }

    private static function render_mail_counts(string $start, string $end): void
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $private = CM_FIDO_Packet_Bulletins::deferred_table();
        $requests = CM_FIDO_Packet_Bulletins::js8_requests_table();
        $day = wp_date('Y-m-d', strtotime($start . ' UTC'));

        echo '<h2>' . esc_html__('Bulletins by area', 'anything-goes-bbs') . '</h2>';
        self::table([__('Area', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('Incoming today', 'anything-goes-bbs'), __('JS8 requests', 'anything-goes-bbs')],
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_results($wpdb->prepare(
                "SELECT a.area_tag, COUNT(b.id),
                        COUNT(CASE WHEN b.source_map_peer<>'' AND b.received_at >= %s AND b.received_at < %s THEN 1 END),
                        COALESCE(MAX(j.quantity),0)
                 FROM %i a LEFT JOIN %i b ON b.area_id=a.id
                 LEFT JOIN %i j ON j.area_id=a.id AND j.report_day=%s
                 GROUP BY a.id,a.area_tag ORDER BY a.area_tag",
                $start, $end, $areas, $bulletins, $requests, $day), ARRAY_N), [1, 2, 3]);

        echo '<h2>' . esc_html__('JS8 weather requests', 'anything-goes-bbs') . '</h2>';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current counters in the plugin report table must reflect writes by the radio worker.
        $weather = $wpdb->get_row($wpdb->prepare(
            'SELECT COALESCE(SUM(CASE WHEN report_day=%s THEN quantity ELSE 0 END),0),
                    COALESCE(SUM(quantity),0) FROM %i WHERE area_id=0',
            $day, $requests
        ), ARRAY_N);
        self::table([__('Report date', 'anything-goes-bbs'), __('Requests on date', 'anything-goes-bbs'),
            __('Total requests', 'anything-goes-bbs')], [[$day, $weather[0] ?? '—', $weather[1] ?? '—']], []);

        echo '<h2 id="bbs-delivery-report">' . esc_html__('Stored private mail by recipient', 'anything-goes-bbs') . '</h2>';
        self::table([__('WordPress user ID', 'anything-goes-bbs'), __('Account', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('New today', 'anything-goes-bbs')],
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_results($wpdb->prepare(
                "SELECT d.recipient_user_id, COALESCE(u.display_name,%s), COUNT(*),
                        COUNT(CASE WHEN d.received_at >= %s AND d.received_at < %s THEN 1 END)
                 FROM %i d LEFT JOIN %i u ON u.ID=d.recipient_user_id
                 WHERE d.message_type='P' AND d.recipient_user_id>0
                 GROUP BY d.recipient_user_id,u.display_name ORDER BY u.display_name,d.recipient_user_id",
                __('Deleted account', 'anything-goes-bbs'), $start, $end, $private, $wpdb->users), ARRAY_N), [2, 3]);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        self::table([__('Terminal ID', 'anything-goes-bbs'), __('Callsign', 'anything-goes-bbs'), __('Stored', 'anything-goes-bbs'), __('New today', 'anything-goes-bbs')],
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Report current counts from the packet queue.
            $wpdb->get_results($wpdb->prepare(
                "SELECT recipient_packet_id,recipient_callsign,COUNT(*),SUM(received_at >= %s AND received_at < %s)
                 FROM %i WHERE message_type='P' AND recipient_packet_id>0
                 GROUP BY recipient_packet_id,recipient_callsign ORDER BY recipient_callsign",
                $start,$end,$private), ARRAY_N), [2,3]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Report current counts from the packet queue.
        $unassigned = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE message_type='P' AND COALESCE(recipient_user_id,0)=0 AND recipient_packet_id IS NULL", $private));
        /* translators: Number of stored private messages without an assigned account. */
        echo '<p>' . esc_html(sprintf(__('Stored private messages awaiting an account assignment: %s', 'anything-goes-bbs'), $unassigned ?? '—')) . '</p>';
    }

    private static function read_activity(string $start, string $end): array
    {
        $totals = CM_FIDO_Report_History::totals('packet', $start, $end);
        $result = ['available' => $totals !== null, 'peers' => [], 'rejections' => [], 'suppressed' => 0,
            'coverage' => $totals !== null ? CM_FIDO_Report_History::coverage() : __('Database activity is unavailable.', 'anything-goes-bbs')];
        foreach ($totals ?? [] as $row) {
            $peer = $row['peer'];
            $metric = $row['metric'];
            $quantity = (int) $row['quantity'];
            $reason = $row['reason'];
            if ($metric === 'frame_rejected') {
                $result['rejections'][$reason] = ($result['rejections'][$reason] ?? 0) + $quantity;
            } elseif ($metric === 'rejections_suppressed') {
                $result['suppressed'] += $quantity;
            } elseif ($metric === 'failure') {
                $result['peers'][$peer]['failures'][$reason] = $quantity;
            } elseif (in_array($metric, ['ax25_inbound', 'ax25_outbound', 'inbound', 'outbound'], true)) {
                $result['peers'][$peer][$metric] = $quantity;
            }
        }
        return $result;
    }

    private static function render_spool(array $activity): void
    {
        global $wpdb;
        echo '<h2>' . esc_html__('AX/IP inbound spool', 'anything-goes-bbs') . '</h2>';
        echo '<p><a href="' . esc_url(CM_FIDO_Packet_Bulletins::spool_url()) . '">' . esc_html__('Review spool and archive', 'anything-goes-bbs') . '</a></p>';
        $directory = @opendir(self::SPOOL);
        if ($directory === false) {
            echo '<p>' . esc_html__('The AX/IP spool directory is unavailable.', 'anything-goes-bbs') . '</p>';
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
                    $key = __('Temporary file', 'anything-goes-bbs');
                } elseif (!preg_match('/^\d{14}-[a-f0-9]{16}(?:\.processed)?\.json$/D', $name)) {
                    $key = __('Unexpected filename', 'anything-goes-bbs');
                } else {
                    $raw = @file_get_contents($path, false, null, 0, 65537);
                    $record = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
                    if (!is_array($record) || !is_string($record['frame_base64'] ?? null)) {
                        $key = __('Unreadable, oversized, or invalid spool record', 'anything-goes-bbs');
                    } else {
                        $frame = base64_decode($record['frame_base64'], true);
                        $decoded = is_string($frame) ? CM_FIDO_Packet_Bulletins::decode_ax25_frame($frame) : null;
                        if ($decoded === null) {
                            $key = __('Invalid AX.25 frame encoding or length', 'anything-goes-bbs');
                        } else {
                            $key = (string) ($record['processing_result'] ?? '');
                            if ($key === '' && !str_ends_with($name, '.processed.json')) {
                                $peer = strtoupper((string) ($record['peer_callsign'] ?? ''));
                                $peer = preg_match('/^[A-Z0-9-]{1,16}$/D', $peer) ? $peer : __('Unknown peer', 'anything-goes-bbs');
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
                                $key = __('Processed debug record', 'anything-goes-bbs');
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
            echo '<h3>' . esc_html__('Pending frames by peer and type', 'anything-goes-bbs') . '</h3><p>'
                . esc_html__('Recovery references count frame IDs in saved FBB sessions. Frame types describe observed traffic and do not determine whether a file can be removed.', 'anything-goes-bbs')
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
            self::table([__('Peer', 'anything-goes-bbs'), __('Frame type', 'anything-goes-bbs'), __('Count', 'anything-goes-bbs'),
                __('Oldest received (UTC)', 'anything-goes-bbs'), __('FBB recovery references', 'anything-goes-bbs')], $rows, [2, 4]);
        }

        echo '<h2>' . esc_html__('Packet rejections logged today', 'anything-goes-bbs') . '</h2>';
        self::count_table($activity['rejections']);
        if ($activity['suppressed'] > 0) {
            /* translators: Number of omitted rate-limited rejection events. */
            echo '<p>' . esc_html(sprintf(__('Additional rate-limited rejection events: %d', 'anything-goes-bbs'), $activity['suppressed'])) . '</p>';
        }

        echo '<h2>' . esc_html__('Stored packet quarantine by reason', 'anything-goes-bbs') . '</h2>';
        self::table([__('Message type', 'anything-goes-bbs'), __('Reason', 'anything-goes-bbs'), __('Count', 'anything-goes-bbs')],
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_results($wpdb->prepare('SELECT message_type,reason,COUNT(*) FROM %i GROUP BY message_type,reason ORDER BY COUNT(*) DESC,message_type,reason', CM_FIDO_Packet_Bulletins::quarantine_table()), ARRAY_N), [2]);
    }

    private static function pending_frame_type(array $frame): string
    {
        $control = $frame['control'];
        $pid = $frame['pid'];
        $payload = $frame['payload'];
        if (($control & 1) !== 0) {
            if (($control & 0xEF) === 0x03 && $pid === 0xCF) {
                if ($payload !== '' && $payload[0] === "\xFF") {
                    return __('NET/ROM NODES broadcast', 'anything-goes-bbs');
                }
                if (strlen($payload) === 7 && $payload[0] === "\xFE") {
                    return __('NET/ROM NODES request', 'anything-goes-bbs');
                }
                return __('NET/ROM UI frame', 'anything-goes-bbs');
            }
            return (string) $frame['type'];
        }
        if ($pid === 0xCF) {
            if (strlen($payload) < 20) {
                return __('Short NET/ROM frame', 'anything-goes-bbs');
            }
            $rtt = "\x98\x66\xA4\xA8\xA8\x40"; // AX.25-shifted L3RTT.
            if (substr($payload, 0, 6) === $rtt || substr($payload, 7, 6) === $rtt) {
                return __('NET/ROM L3RTT probe or echo', 'anything-goes-bbs');
            }
            $opcode = ord($payload[19]) & 0x0F;
            $controls = [
                1 => __('NET/ROM connect request', 'anything-goes-bbs'),
                2 => __('NET/ROM connect acknowledgment', 'anything-goes-bbs'),
                3 => __('NET/ROM disconnect request', 'anything-goes-bbs'),
                4 => __('NET/ROM disconnect acknowledgment', 'anything-goes-bbs'),
                6 => __('NET/ROM information acknowledgment', 'anything-goes-bbs'),
            ];
            if ($opcode !== 5) {
                /* translators: NET/ROM opcode in hexadecimal. */
                return $controls[$opcode] ?? sprintf(__('NET/ROM opcode 0x%X', 'anything-goes-bbs'), $opcode);
            }
            $payload = substr($payload, 20);
            $transport = 'NET/ROM';
        } elseif ($pid === 0xF0) {
            $transport = 'AX.25';
        } else {
            return $pid === null ? __('AX.25 I-frame without PID', 'anything-goes-bbs')
                /* translators: AX.25 protocol ID in hexadecimal. */
                : sprintf(__('AX.25 I-frame PID 0x%02X', 'anything-goes-bbs'), $pid);
        }

        if ($payload === '' || preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $payload)) {
            /* translators: Packet transport name. */
            return sprintf(__('%s information data', 'anything-goes-bbs'), $transport);
        }
        if (preg_match('/(?:^|[\r\n])(?:F[ABCSFQ](?=[ \r\n]|$)|F>)/i', $payload)) {
            /* translators: Packet transport name. */
            return sprintf(__('%s FBB command', 'anything-goes-bbs'), $transport);
        }
        if (preg_match('/^(?:\[BPQChatServer-|ERCHAT\s)/i',$payload)) {
            /* translators: %s: transport name. */
            return sprintf(__('%s Chat traffic', 'anything-goes-bbs'), $transport);
        }
        if (preg_match('/^(?:i|\?|ro)\r$/iD',$payload)) {
            /* translators: %s: transport name. */
            return sprintf(__('%s terminal command or fragment', 'anything-goes-bbs'), $transport);
        }
        if (preg_match('/(?:^|[\r\n])(?:\[[^\]\r\n]+-[A-Z0-9]+\$?\](?=[\r\n]|$)|(?:Welcome|Hello)\b|de [A-Z0-9-]+>)/i', $payload)) {
            /* translators: Packet transport name. */
            return sprintf(__('%s mailbox SID, greeting, or prompt', 'anything-goes-bbs'), $transport);
        }
        /* translators: Packet transport name. */
        return sprintf(__('%s application text', 'anything-goes-bbs'), $transport);
    }

    private static function count_table(array $counts): void
    {
        arsort($counts);
        $rows = [];
        foreach ($counts as $reason => $count) {
            $rows[] = [$reason, $count];
        }
        self::table([__('Category or reason', 'anything-goes-bbs'), __('Count', 'anything-goes-bbs')], $rows, [1]);
    }

    private static function table(array $headers, ?array $rows, array $countColumns, array $totals = []): void
    {
        if ($rows === null) {
            echo '<p>' . esc_html__('Counts are unavailable.', 'anything-goes-bbs') . '</p>';
            return;
        }
        if (!$rows) {
            echo '<p>' . esc_html__('No records in this section.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $totals += array_fill_keys($countColumns, 0);
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($headers as $header) {
            echo '<th scope="col">' . esc_html($header) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            foreach ($countColumns as $column) {
                $count = $row[$column] ?? null;
                $totals[$column] = $totals[$column] !== null && is_numeric($count)
                    ? $totals[$column] + (int) $count
                    : null;
            }
            echo '<tr>';
            foreach ($row as $value) {
                echo '<td>' . esc_html((string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody>';
        if ($countColumns === [] && $totals === []) {
            echo '</table>';
            return;
        }
        echo '<tfoot><tr><th scope="row">' . esc_html__('Total', 'anything-goes-bbs') . '</th>';
        for ($column = 1; $column < count($headers); $column++) {
            $value = array_key_exists($column, $totals) ? ($totals[$column] ?? '—') : '';
            echo '<td>' . esc_html((string) $value) . '</td>';
        }
        echo '</tr></tfoot></table>';
    }
}
