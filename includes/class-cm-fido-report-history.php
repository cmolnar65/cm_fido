<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** Durable operational events and point-in-time mailbox report snapshots. */
final class CM_FIDO_Report_History
{
    private const SCHEMA = 'cm_fido_report_history_schema';
    private const HOOK = 'cm_fido_save_daily_reports';
    private const INTERVAL = 'cm_fido_report_quarter_hour';

    private static function events(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_report_events';
    }

    private static function snapshots(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_report_snapshots';
    }

    public static function init(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules[self::INTERVAL] = ['interval' => 900, 'display' => __('Every 15 minutes', 'anything-goes-bbs')];
            return $schedules;
        });
        add_action('init', [self::class, 'install'], 20);
        add_action(self::HOOK, [self::class, 'capture']);
    }

    public static function install(): void
    {
        if (!CM_FIDO_Schema::current(self::SCHEMA, '1')) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $events = self::events();
            $snapshots = self::snapshots();
            $collation = $wpdb->get_charset_collate();
            if (!CM_FIDO_Schema::apply("CREATE TABLE {$events} (
                event_key char(64) NOT NULL,
                protocol varchar(12) NOT NULL,
                occurred_at datetime NOT NULL,
                peer varchar(128) NOT NULL DEFAULT '',
                metric varchar(64) NOT NULL,
                reason varchar(96) NOT NULL DEFAULT '',
                quantity int unsigned NOT NULL DEFAULT 1,
                PRIMARY KEY  (event_key),
                KEY protocol_time (protocol,occurred_at),
                KEY occurred_at (occurred_at)
            ) {$collation};", self::SCHEMA, '1')) {
                return;
            }
            if (!CM_FIDO_Schema::apply("CREATE TABLE {$snapshots} (
                protocol varchar(12) NOT NULL,
                report_day date NOT NULL,
                timezone varchar(64) NOT NULL,
                start_utc datetime NOT NULL,
                end_utc datetime NOT NULL,
                sampled_at datetime NULL,
                report_html longtext NOT NULL,
                rolled_up_at datetime NULL,
                activity longtext NOT NULL,
                PRIMARY KEY  (protocol,report_day),
                KEY rollup_due (rolled_up_at,end_utc)
            ) {$collation};", self::SCHEMA, '1')) {
                return;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($events))) !== $events
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($snapshots))) !== $snapshots) {
                return;
            }
            CM_FIDO_Schema::mark(self::SCHEMA, '1');
            add_option('cm_fido_report_history_started_at', gmdate('Y-m-d H:i:s'), '', false);
        }
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 60, self::INTERVAL, self::HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    private static function record(string $protocol, string $metric, string $peer, string $reason, int $quantity, string $key = '', ?int $time = null): void
    {
        if ($quantity < 1 || get_option(self::SCHEMA) !== '1') {
            return;
        }
        global $wpdb;
        $table = self::events();
        $key = hash('sha256', $protocol . ':' . $metric . ':' . ($key !== '' ? $key : wp_generate_uuid4()));
        // Retry of the same logical event keeps the original timestamp and count.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (event_key,protocol,occurred_at,peer,metric,reason,quantity)
             VALUES (%s,%s,%s,%s,%s,%s,%d) ON DUPLICATE KEY UPDATE event_key=event_key",
            $table, $key, $protocol, gmdate('Y-m-d H:i:s', $time ?? time()), substr($peer, 0, 128), $metric, substr($reason, 0, 96), $quantity
        ));
    }

    public static function record_housekeeping(array $counts, bool $failed): void
    {
        self::record('packet', 'housekeeping_runs', '', $failed ? 'failed' : 'completed', 1);
        foreach ($counts as $metric => $quantity) {
            self::record('packet', 'housekeeping_' . $metric, '', '', (int) $quantity);
        }
    }

    public static function record_packet(array $event): void
    {
        $name = (string) ($event['event'] ?? '');
        $peer = strtoupper((string) ($event['peer'] ?? ''));
        $reason = '';
        $count = 1;
        $metrics = [
            'packet_fbb_inbound_mailbox_opened' => 'inbound',
            'packet_fbb_outbound_session_started' => 'outbound',
            'packet_fbb_inbound_message_committed' => 'mail_committed',
            'packet_fbb_bulletin_tossed' => 'bulletin_imported',
            'packet_fbb_outbound_message_accepted' => 'mail_forwarded',
            'packet_fbb_reverse_fq_received' => 'reverse_poll_answered',
        ];
        if ($name === 'ax25_link_connected' && in_array($event['direction'] ?? '', ['inbound', 'outbound'], true)) {
            $metric = 'ax25_' . $event['direction'];
        } elseif ($name === 'frame_rejected') {
            $metric = 'frame_rejected';
            $reason = (string) ($event['transport'] ?? 'AX/IP') . ' | ' . (string) ($event['reason'] ?? $name);
        } elseif ($name === 'rejected_frame_logs_suppressed') {
            $metric = 'rejections_suppressed';
            $count = (int) ($event['count'] ?? 0);
        } elseif (isset($metrics[$name])) {
            $metric = $metrics[$name];
        } elseif (preg_match('/^packet_fbb_.*(?:_failed|_rejected)$/D', $name) && ($event['reason'] ?? '') !== 'duplicate_bid') {
            $metric = 'failure';
            $reason = (string) ($event['reason'] ?? $name);
        } else {
            return;
        }
        self::record('packet', $metric, $peer, $reason, $count);
    }

    public static function record_binkp_session(array $event): void
    {
        $name = (string) ($event['event'] ?? '');
        $type = [
            'binkp_receive_session' => 'inbound',
            'binkp_scheduled_poll' => 'polls',
            'binkp_manual_poll' => 'polls',
        ][$name] ?? '';
        $id = (string) ($event['event_id'] ?? '');
        if ($type === '' || $id === '') {
            return;
        }
        $peer = (string) ($event['remote_node'] ?? '');
        $time = strtotime((string) ($event['completed_at'] ?? '')) ?: time();
        $result = (string) ($event['result'] ?? 'unknown');
        self::record('fidonet', $type, $peer, '', 1, $id, $time);
        if (strpos($result, 'receive_batch_complete_') !== 0 && strpos($result, 'poll_complete_') !== 0) {
            self::record('fidonet', 'failure', $peer, $result, 1, $id, $time);
        }
        foreach ((array) ($event['received_files'] ?? []) as $index => $file) {
            self::record_binkp_file($file, $peer, $id . ':' . $index, $time);
            foreach ((array) ($file['bundle_packets'] ?? []) as $member => $packet) {
                self::record_binkp_file($packet, $peer, $id . ':' . $index . ':' . $member, $time);
            }
        }
        foreach ((array) ($event['sent_files'] ?? []) as $index => $file) {
            if (($file['status'] ?? '') === 'sent') {
                self::record('fidonet', 'netmail_sent', $peer, '', (int) ($file['message_count'] ?? 0), $id . ':' . $index, $time);
            }
        }
    }

    private static function record_binkp_file($file, string $peer, string $key, int $time): void
    {
        if (!is_array($file)) {
            return;
        }
        $status = (string) ($file['status'] ?? '');
        if (strpos($status, 'quarantined_') === 0 || ($file['processing_status'] ?? '') === 'incomplete') {
            $reason = strpos($status, 'quarantined_') === 0 ? $status
                : ($status === 'staged_bundle' ? 'bundle_processing_incomplete' : 'packet_processing_incomplete');
            self::record('fidonet', 'receive_issue', $peer, $reason, 1, $key, $time);
        }
        foreach (['netmail' => 'netmail_import', 'echomail' => 'echomail_import'] as $kind => $field) {
            self::record('fidonet', $kind . '_received', $peer, '', (int) ($file[$field]['imported'] ?? 0), $key, $time);
        }
    }

    public static function record_binkp_send(string $event, array $details): void
    {
        $id = (string) ($details['event_id'] ?? '');
        if ($id === '') {
            return;
        }
        $peer = (string) ($details['peer_address'] ?? '');
        if ($event === 'binkp_outbound_attempt') {
            self::record('fidonet', 'send_attempts', $peer, '', 1, $id);
        } elseif ($event === 'binkp_outbound_failed') {
            self::record('fidonet', 'failure', $peer, (string) ($details['stage'] ?? 'send_failed'), 1, $id);
        } elseif ($event === 'binkp_outbound_complete' && in_array($details['transfer_type'] ?? '', ['netmail', 'echomail'], true)) {
            self::record('fidonet', $details['transfer_type'] . '_sent', $peer, '', (int) ($details['message_count'] ?? 0), $id);
        }
    }

    public static function totals(string $protocol, string $start, string $end): ?array
    {
        if (get_option(self::SCHEMA) !== '1') {
            return null;
        }
        global $wpdb;
        $table = self::events();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT peer,metric,reason,SUM(quantity) AS quantity FROM %i
             WHERE protocol=%s AND occurred_at >= %s AND occurred_at < %s
             GROUP BY peer,metric,reason ORDER BY peer,metric,reason",
            $table, $protocol, $start, $end
        ), ARRAY_A);
        return $wpdb->last_error === '' ? $rows : null;
    }

    public static function coverage(): string
    {
        /* translators: UTC time when collection was enabled. */
        return sprintf(__('Activity uses the database. Collection was enabled at %s UTC. Workers must have been running the updated build to contribute.', 'anything-goes-bbs'),
            (string) get_option('cm_fido_report_history_started_at', '—'));
    }

    public static function capture(): void
    {
        if (get_option(self::SCHEMA) !== '1') {
            return;
        }
        global $wpdb;
        $table = self::snapshots();
        $now = current_datetime();
        $day = $now->setTime(0, 0);
        $utc = new DateTimeZone('UTC');
        $start = $day->setTimezone($utc)->format('Y-m-d H:i:s');
        $end = $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $sample = $now->setTimezone($utc)->format('Y-m-d H:i:s');

        self::register_report_days($day);

        foreach (['packet' => [CM_FIDO_Packet_Report::class, 'render_snapshot'],
                  'fidonet' => [CM_FIDO_EchoMail::class, 'render_fidonet_snapshot']] as $protocol => $render) {
            ob_start();
            try {
                $render($start, $end);
                $html = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (!is_string($html) || $html === '' || time() >= strtotime($end . ' UTC')) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (protocol,report_day,timezone,start_utc,end_utc,sampled_at,report_html,activity)
                 VALUES (%s,%s,%s,%s,%s,%s,%s,'')
                 ON DUPLICATE KEY UPDATE
                    report_html=IF(rolled_up_at IS NULL AND (sampled_at IS NULL OR sampled_at<VALUES(sampled_at)),VALUES(report_html),report_html),
                    sampled_at=IF(rolled_up_at IS NULL AND (sampled_at IS NULL OR sampled_at<VALUES(sampled_at)),VALUES(sampled_at),sampled_at)",
                $table, $protocol, $day->format('Y-m-d'), $day->getTimezone()->getName(), $start, $end, $sample, $html
            ));
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $due = $wpdb->get_results($wpdb->prepare(
            "SELECT protocol,report_day,start_utc,end_utc FROM %i
             WHERE rolled_up_at IS NULL AND end_utc <= %s ORDER BY end_utc LIMIT 60",
            $table, gmdate('Y-m-d H:i:s', time() - 900)
        ));
        foreach ((array) $due as $row) {
            $totals = self::totals($row->protocol, $row->start_utc, $row->end_utc);
            $activity = $totals !== null ? wp_json_encode($totals) : false;
            if (is_string($activity)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET activity=%s,rolled_up_at=%s
                     WHERE protocol=%s AND report_day=%s AND rolled_up_at IS NULL",
                    $table, $activity, $sample, $row->protocol, $row->report_day
                ));
            }
        }
        $retention = max(1, (int) apply_filters('cm_fido_report_event_retention_days', 30));
        $events = self::events();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "DELETE e FROM %i e JOIN %i s
             ON e.protocol=s.protocol AND e.occurred_at>=s.start_utc AND e.occurred_at<s.end_utc
             WHERE s.rolled_up_at IS NOT NULL AND e.occurred_at < %s",
            $events, $table, gmdate('Y-m-d H:i:s', time() - $retention * DAY_IN_SECONDS)
        ));
    }

    /** Register elapsed days even if cron missed their point-in-time snapshot. */
    private static function register_report_days(DateTimeImmutable $today): void
    {
        global $wpdb;
        $table = self::snapshots();
        $utc = new DateTimeZone('UTC');
        $cursor = (string) get_option('cm_fido_report_history_day_cursor', '');
        if ($cursor === '') {
            $installed = new DateTimeImmutable((string) get_option('cm_fido_report_history_started_at', 'now'), $utc);
            $day = $installed->setTimezone($today->getTimezone())->setTime(0, 0);
        } else {
            $day = (new DateTimeImmutable($cursor, $today->getTimezone()))->modify('+1 day');
        }
        for ($days = 0; $days < 60 && $day <= $today; ++$days, $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            foreach (['packet', 'fidonet'] as $protocol) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                if ($wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (protocol,report_day,timezone,start_utc,end_utc,report_html,activity)
                     VALUES (%s,%s,%s,%s,%s,'','')
                     ON DUPLICATE KEY UPDATE report_day=report_day",
                    $table, $protocol, $date, $day->getTimezone()->getName(), $day->setTimezone($utc)->format('Y-m-d H:i:s'), $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')
                )) === false) {
                    return;
                }
            }
            update_option('cm_fido_report_history_day_cursor', $date, false);
        }
    }

    /** Return true when the selected date has been handled by the archive. */
    public static function render_navigation(string $protocol, string $page): bool
    {
        if (!current_user_can('manage_options')) {
            return true;
        }
        $today = current_datetime()->setTime(0, 0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The report selector must round-trip through the date parser below.
        $requested = wp_unslash($_GET['report_date'] ?? '');
        $date = is_string($requested) ? DateTimeImmutable::createFromFormat('!Y-m-d', $requested, $today->getTimezone()) : false;
        $day = $date && $date->format('Y-m-d') === $requested && $date <= $today ? $date : $today;
        $selected = $day->format('Y-m-d');
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><p>';
        echo '<input type="hidden" name="page" value="' . esc_attr($page) . '">';
        echo '<label>' . esc_html__('Report date', 'anything-goes-bbs') . ' <input type="date" name="report_date" value="'
            . esc_attr($selected) . '" max="' . esc_attr($today->format('Y-m-d')) . '"></label> ';
        echo '<button type="submit" class="button">' . esc_html__('View report', 'anything-goes-bbs') . '</button> ';
        $url = add_query_arg('page', $page, admin_url('admin.php'));
        echo '<a class="button" href="' . esc_url(add_query_arg('report_date', $day->modify('-1 day')->format('Y-m-d'), $url))
            . '">' . esc_html__('Previous day', 'anything-goes-bbs') . '</a> ';
        if ($day < $today) {
            echo '<a class="button" href="' . esc_url(add_query_arg('report_date', $day->modify('+1 day')->format('Y-m-d'), $url))
                . '">' . esc_html__('Next day', 'anything-goes-bbs') . '</a> ';
        }
        echo '</p></form>';
        if ($day == $today) {
            return false;
        }

        global $wpdb;
        $table = self::snapshots();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $archive = get_option(self::SCHEMA) === '1' ? $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE protocol=%s AND report_day=%s", $table, $protocol, $selected
        )) : null;
        if (!$archive) {
            echo '<p>' . esc_html__('No report snapshot was captured for this date. Historical backlog and activity totals are unavailable.', 'anything-goes-bbs') . '</p>';
            return true;
        }

        if ($archive->sampled_at) {
            /* translators: 1: UTC snapshot time. 2: report time zone. */
            echo '<p>' . esc_html(sprintf(__('Snapshot captured at %1$s UTC. Report time zone: %2$s. Tables reflect counts at capture time.', 'anything-goes-bbs'),
                $archive->sampled_at, $archive->timezone)) . '</p>';
            echo wp_kses_post($archive->report_html);
        } else {
            echo '<p>' . esc_html__('No point-in-time snapshot was captured. Mailbox inventory and backlog are unavailable for this date.', 'anything-goes-bbs') . '</p>';
        }
        if ($archive->rolled_up_at) {
            self::render_totals((array) json_decode($archive->activity, true));
        } else {
            echo '<p>' . esc_html__('Full-day activity totals are awaiting rollup.', 'anything-goes-bbs') . '</p>';
        }
        return true;
    }

    private static function render_totals(array $rows): void
    {
        echo '<h2>' . esc_html__('Recorded activity for the full day', 'anything-goes-bbs') . '</h2>';
        echo '<p>' . esc_html(self::coverage()) . '</p>';
        if (!$rows) {
            echo '<p>' . esc_html__('No activity records were collected for this day.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Peer', 'anything-goes-bbs'), __('Event', 'anything-goes-bbs'), __('Reason', 'anything-goes-bbs'), __('Count', 'anything-goes-bbs')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach (['peer', 'metric', 'reason', 'quantity'] as $key) {
                echo '<td>' . esc_html((string) ($row[$key] === '' ? '—' : $row[$key])) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody><tfoot><tr><th scope="row">' . esc_html__('Total', 'anything-goes-bbs')
            . '</th><td></td><td></td><td>' . esc_html((string) array_sum(array_column($rows, 'quantity')))
            . '</td></tr></tfoot></table>';
    }
}
