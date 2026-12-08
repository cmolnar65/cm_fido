<?php

defined('ABSPATH') || exit;

/** Retention of stored mail and packet partner deliveries. File cleanup runs in each worker. */
final class CM_FIDO_Housekeeping
{
    private const HOOK = 'cm_fido_housekeeping';
    private const LAST_RUN = 'cm_fido_housekeeping_last_run';
    private const PREVIEW = 'cm_fido_housekeeping_preview';
    private const BATCH = 100;

    public static function init(): void
    {
        add_action('init', [self::class, 'schedule'], 30);
        add_action(self::HOOK, [self::class, 'run'], 10, 0);
        add_action('admin_post_cm_fido_housekeeping', [self::class, 'handle_admin']);
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public static function schedule(): void
    {
        if (self::enabled() && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
        }
    }

    public static function enabled(bool $fresh = false): bool
    {
        $settings = $fresh ? self::read_option(CM_FIDO_Settings::OPTION_NAME) : (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($settings['housekeeping_enabled']);
    }

    private static function read_option(string $option): array
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $option));
        self::check_read('Could not read the saved retention policy.');
        return (array) maybe_unserialize($raw);
    }

    public static function sanitize_limit($input, int $previous, string $key, string $option): int
    {
        $max = substr($key, -9) === '_messages' ? 1000000 : 36500;
        if (is_scalar($input) && preg_match('/^[0-9]{1,7}$/D', (string) $input) && (int) $input <= $max) {
            return (int) $input;
        }
        add_settings_error($option, 'invalid_' . $key, __('Invalid retention value. The previous value was kept.', 'cm-fido'));
        return $previous;
    }

    /** null means disabled or a run already holds the database lock. */
    public static function run(bool $preview = false): ?array
    {
        global $wpdb;
        try {
            $ftn = self::read_option(CM_FIDO_Settings::OPTION_NAME);
        } catch (RuntimeException $error) {
            return ['at' => gmdate('Y-m-d H:i:s'), 'counts' => [], 'error' => $error->getMessage()];
        }
        if (!$preview && empty($ftn['housekeeping_enabled'])) {
            return null;
        }
        $lock = 'cm_fido_hk_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 32);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return null;
        }
        $now = time();
        $result = ['at' => gmdate('Y-m-d H:i:s', $now), 'counts' => [], 'error' => ''];
        try {
            $packet = self::read_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME);
            if (!empty($ftn['enable_packet_mail'])) {
                self::expire_deliveries($packet, $preview, $now, $result);
                self::prune_packet($packet, $preview, $now, $result);
            }
            self::prune_ftn($ftn, $preview, $now, $result);
        } catch (RuntimeException $error) {
            $result['error'] = $error->getMessage();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        update_option($preview ? self::PREVIEW : self::LAST_RUN, $result, false);
        if (!$preview && class_exists('CM_FIDO_Report_History')) {
            CM_FIDO_Report_History::record_housekeeping($result['counts'], $result['error'] !== '');
        }
        return $result;
    }

    private static function expire_deliveries(array $packet, bool $preview, int $now, array &$result): void
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
        $default = (int) ($packet['delivery_retention_days'] ?? 0);
        $overrides = [];
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(self::read_option(CM_FIDO_Packet_Mail_Settings::FORWARDING_OPTION)) as $card) {
            if (isset($card['delivery_retention_days']) && $card['delivery_retention_days'] !== '') {
                $overrides[strtoupper((string) $card['callsign'])] = (int) $card['delivery_retention_days'];
            }
        }
        if ($default < 1 && !array_filter($overrides)) {
            return;
        }
        $cases = '';
        $args = [];
        foreach ($overrides as $peer => $days) {
            $cases .= ' WHEN %s THEN %s';
            array_push($args, $peer, $days > 0 ? gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS) : '');
        }
        $default_cutoff = $default > 0 ? gmdate('Y-m-d H:i:s', $now - $default * DAY_IN_SECONDS) : '';
        $args[] = $default_cutoff;
        $cutoff = $cases === '' ? '%s' : "(CASE route_peer{$cases} ELSE %s END)";
        $eligible = "state IN ('ready_route','deferred') AND queued_at IS NOT NULL AND queued_at < NULLIF({$cutoff},'')";
        $targets = $wpdb->get_results($wpdb->prepare(
            "SELECT outgoing_id,route_peer,queued_at FROM {$table} WHERE {$eligible} AND EXISTS (SELECT 1 FROM {$outbox} q WHERE q.id={$table}.outgoing_id AND q.message_type='B')
             ORDER BY queued_at,outgoing_id,route_peer LIMIT " . self::BATCH,
            $args
        ), ARRAY_A);
        self::check_read('Could not read bulletin delivery retention candidates.');
        $result['counts']['packet_deliveries_expired'] = 0;
        if ($preview) {
            $result['preview_deliveries'] = $targets;
            $result['counts']['packet_deliveries_expired'] = count($targets);
            return;
        }
        foreach ($targets as $target) {
            $id = (int) $target['outgoing_id'];
            $stamp = gmdate('Y-m-d H:i:s', $now);
            // Use the same lock order as routing reconciliation. The guarded
            // update loses safely to an in-flight claim or acknowledgment.
            self::write('START TRANSACTION');
            try {
                $parent = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$outbox} WHERE id=%d AND message_type='B' FOR UPDATE", $id));
                self::check_read('Could not lock the bulletin outbox.');
                if ($parent === null) {
                    continue;
                }
                $changed = self::write($wpdb->prepare(
                    "UPDATE {$table} SET state='expired',state_detail='queue_age_limit',expired_at=%s,updated_at=%s,claim_token=''
                     WHERE outgoing_id=%d AND route_peer=%s AND state IN ('ready_route','deferred') AND queued_at=%s",
                    $stamp, $stamp, $id, $target['route_peer'], $target['queued_at']
                ));
                if ($changed > 0) {
                    $states = $wpdb->get_col($wpdb->prepare("SELECT state FROM {$table} WHERE outgoing_id=%d FOR UPDATE", $id));
                    self::check_read('Could not read the bulletin delivery summary.');
                    if (!array_diff($states, ['sent', 'expired'])) {
                        self::write($wpdb->prepare(
                            "UPDATE {$outbox} SET state=%s,state_detail='bulletin_deliveries_expired',updated_at=%s,sent_at=NULL WHERE id=%d",
                            in_array('sent', $states, true) ? 'completed' : 'expired', $stamp, $id
                        ));
                    }
                }
                self::write('COMMIT');
                $result['counts']['packet_deliveries_expired'] += $changed;
            } finally {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    private static function prune_packet(array $policy, bool $preview, int $now, array &$result): void
    {
        global $wpdb;
        $count = (int) ($policy['packet_retention_messages'] ?? 0);
        $days = (int) ($policy['packet_retention_days'] ?? 0);
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $incoming = CM_FIDO_Packet_Bulletins::incoming_table();
        $private = CM_FIDO_Packet_Bulletins::deferred_table();
        $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        $bids = CM_FIDO_Packet_Bulletins::bids_table();
        $quarantine = CM_FIDO_Packet_Bulletins::quarantine_table();
        $terminal = "('sent','expired','completed')";
        $result['counts']['packet_bulletins_removed'] = self::prune(
            $bulletins, 'created_at', ['area_id'], '1=1',
            "NOT EXISTS (SELECT 1 FROM {$outbox} q WHERE q.bid_key=m.bid_key AND
                (q.state NOT IN {$terminal} OR EXISTS (SELECT 1 FROM {$deliveries} d WHERE d.outgoing_id=q.id AND d.state NOT IN ('sent','expired'))))",
            $count, $days, $preview, $now,
            static function (array $message) use ($wpdb, $outbox, $deliveries): bool {
                $queue = $wpdb->get_row($wpdb->prepare("SELECT id,state FROM {$outbox} WHERE bid_key=%s FOR UPDATE", $message['bid_key']), ARRAY_A);
                self::check_read('Could not lock the archived bulletin outbox.');
                if ($queue === null) {
                    return true;
                }
                if (!in_array($queue['state'], ['sent', 'expired', 'completed'], true)) {
                    return false;
                }
                $states = $wpdb->get_col($wpdb->prepare("SELECT state FROM {$deliveries} WHERE outgoing_id=%d FOR UPDATE", $queue['id']));
                self::check_read('Could not lock the archived bulletin deliveries.');
                if (array_diff($states, ['sent', 'expired'])) {
                    return false;
                }
                self::write($wpdb->prepare("DELETE FROM {$deliveries} WHERE outgoing_id=%d", $queue['id']));
                self::write($wpdb->prepare("DELETE FROM {$outbox} WHERE id=%d", $queue['id']));
                return true;
            },
            'bid_key'
        );
        $result['counts']['packet_personal_removed'] = self::prune($private, 'received_at', ['recipient_user_id'],
            "m.message_type='P' AND m.recipient_status='approved' AND m.recipient_user_id IS NOT NULL", '1=1', $count, $days, $preview, $now);
        $result['counts']['packet_sent_personal_removed'] = self::prune($outbox, 'sent_at', ['from_user_id'],
            "m.message_type='P' AND m.state='sent' AND m.sent_at IS NOT NULL", '1=1', $count, $days, $preview, $now);

        $nts_days = (int) ($policy['nts_closed_retention_days'] ?? 0);
        $result['counts']['packet_nts_delivered_removed'] = self::prune($private, 'processed_at', ['message_type'],
            "m.message_type='T' AND m.state='delivered' AND m.processed_at IS NOT NULL", '1=1',
            0, $nts_days, $preview, $now);
        $result['counts']['packet_nts_relayed_removed'] = self::prune($outbox, 'sent_at', ['message_type'],
            "m.message_type='T' AND m.state='sent' AND m.state_detail='forwarded' AND m.sent_at IS NOT NULL", '1=1',
            0, $nts_days, $preview, $now,
            static function (array $row) use ($wpdb, $private): bool {
                self::write($wpdb->prepare(
                    "DELETE FROM {$private} WHERE bid_key=%s AND message_type='T' AND state='pending'", $row['bid_key']
                ));
                return true;
            }, 'bid_key');

        $bid_days = (int) ($policy['bid_retention_days'] ?? 0);
        if ($bid_days < 1) {
            return;
        }
        $eligible = "received_at < %s AND state NOT IN ('receiving','pending_toss')
            AND NOT EXISTS (SELECT 1 FROM {$bulletins} m WHERE m.bid_key={$bids}.bid_key)
            AND NOT EXISTS (SELECT 1 FROM {$outbox} m WHERE m.bid_key={$bids}.bid_key)
            AND NOT EXISTS (SELECT 1 FROM {$incoming} m WHERE m.bid_key={$bids}.bid_key)
            AND NOT EXISTS (SELECT 1 FROM {$private} m WHERE m.bid_key={$bids}.bid_key)
            AND NOT EXISTS (SELECT 1 FROM {$quarantine} m WHERE m.bid={$bids}.bid_key)";
        $cutoff = gmdate('Y-m-d H:i:s', $now - $bid_days * DAY_IN_SECONDS);
        if ($preview) {
            $rows = $wpdb->get_col($wpdb->prepare("SELECT bid_key FROM {$bids} WHERE {$eligible} LIMIT " . self::BATCH, $cutoff));
            self::check_read('Could not preview packet BID retention.');
            $result['counts']['packet_bids_removed'] = count($rows);
        } else {
            $result['counts']['packet_bids_removed'] = self::write($wpdb->prepare(
                "DELETE FROM {$bids} WHERE {$eligible} ORDER BY received_at LIMIT " . self::BATCH, $cutoff
            ));
        }
    }

    private static function prune_ftn(array $policy, bool $preview, int $now, array &$result): void
    {
        global $wpdb;
        $count = (int) ($policy['ftn_retention_messages'] ?? 0);
        $days = (int) ($policy['ftn_retention_days'] ?? 0);
        $inbox = $wpdb->prefix . 'cm_fido_netmail';
        $outbox = $wpdb->prefix . 'cm_fido_outbox';
        $echo = $wpdb->prefix . 'cm_fido_echo_messages';
        $deliveries = $wpdb->prefix . 'cm_fido_echo_deliveries';
        $result['counts']['fidonet_netmail_removed'] = self::prune($inbox, 'received_at',
            ['recipient_user_id', 'recipient_packet_id'], '1=1', '1=1', $count, $days, $preview, $now);
        $result['counts']['fidonet_sent_netmail_removed'] = self::prune($outbox, 'sent_at',
            ['sender_user_id', 'sender_packet_id'], "m.status='sent' AND m.sent_at IS NOT NULL", '1=1', $count, $days, $preview, $now);
        $result['counts']['fidonet_echomail_removed'] = self::prune($echo, 'created_at', ['area_id'],
            "m.status IN ('published','hidden')",
            "NOT EXISTS (SELECT 1 FROM {$deliveries} d WHERE d.message_id=m.id AND d.status NOT IN ('sent','cancelled'))
             AND NOT EXISTS (SELECT 1 FROM {$echo} reply WHERE reply.parent_id=m.id)",
            $count, $days, $preview, $now,
            static function (array $message) use ($wpdb, $deliveries): bool {
                $states = $wpdb->get_col($wpdb->prepare("SELECT status FROM {$deliveries} WHERE message_id=%d FOR UPDATE", $message['id']));
                self::check_read('Could not lock the archived echomail deliveries.');
                if (array_diff($states, ['sent', 'cancelled'])) {
                    return false;
                }
                self::write($wpdb->prepare("DELETE FROM {$deliveries} WHERE message_id=%d", $message['id']));
                return true;
            }
        );
    }

    /** A configured age and count each protect a message independently. */
    private static function prune(string $table, string $date, array $group, string $population, string $safety,
        int $count, int $days, bool $preview, int $now, ?callable $related = null, string $related_column = ''): int
    {
        if ($count < 1 && $days < 1) {
            return 0;
        }
        global $wpdb;
        $where = [$population, $safety];
        if ($days > 0) {
            $where[] = $wpdb->prepare("m.{$date} < %s", gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS));
        }
        if ($count > 0) {
            $same = array_map(static function (string $field): string { return "n.{$field} <=> m.{$field}"; }, $group);
            $newer = str_replace('m.', 'n.', $population);
            $scope = implode(' AND ', $same);
            $offset = $count - 1;
            $where[] = "EXISTS (SELECT 1 FROM {$table} n WHERE {$scope} AND {$newer}
                AND (n.{$date} > m.{$date} OR (n.{$date}=m.{$date} AND n.id>m.id)) LIMIT 1 OFFSET {$offset})";
        }
        $columns = $related_column === '' ? 'm.id' : 'm.id,m.' . $related_column;
        $sql = "SELECT {$columns} FROM {$table} m WHERE " . implode(' AND ', $where) . " ORDER BY m.{$date},m.id LIMIT " . self::BATCH;
        if ($preview) {
            $rows = $wpdb->get_results($sql, ARRAY_A);
            self::check_read('Could not preview stored message retention.');
            return count($rows);
        }
        self::write('START TRANSACTION');
        try {
            $rows = $wpdb->get_results($sql . ' FOR UPDATE', ARRAY_A);
            self::check_read('Could not lock stored message retention candidates.');
            $removed = 0;
            foreach ($rows as $row) {
                if ($related === null || $related($row)) {
                    $removed += self::write($wpdb->prepare("DELETE FROM {$table} WHERE id=%d", $row['id']));
                }
            }
            self::write('COMMIT');
            return $removed;
        } finally {
            $wpdb->query('ROLLBACK');
        }
    }

    private static function write(string $sql): int
    {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) {
            throw new RuntimeException('Could not complete a housekeeping database operation.');
        }
        return (int) $result;
    }

    private static function check_read(string $error): void
    {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            throw new RuntimeException($error);
        }
    }

    public static function handle_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'cm-fido'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_housekeeping');
        self::run(($_POST['mode'] ?? '') !== 'run');
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-report'));
        exit;
    }

    public static function render_panel(): void
    {
        echo '<h2>' . esc_html__('Housekeeping', 'cm-fido') . '</h2>';
        foreach ([self::LAST_RUN => __('Last run', 'cm-fido'), self::PREVIEW => __('Last preview (next batch)', 'cm-fido')] as $key => $label) {
            $result = get_option($key, []);
            if (empty($result['at'])) {
                continue;
            }
            echo '<h3>' . esc_html($label . ' · ' . $result['at'] . ' UTC') . '</h3>';
            foreach ((array) $result['counts'] as $metric => $count) {
                echo '<p>' . esc_html(ucfirst(str_replace('_', ' ', $metric)) . ' · ' . (int) $count) . '</p>';
            }
            if (!empty($result['error'])) {
                echo '<p>' . esc_html($result['error']) . '</p>';
            }
            if (!empty($result['preview_deliveries'])) {
                echo '<ul>';
                foreach ((array) $result['preview_deliveries'] as $delivery) {
                    echo '<li>' . esc_html($delivery['route_peer'] . ' · #' . $delivery['outgoing_id'] . ' · ' . $delivery['queued_at'] . ' UTC') . '</li>';
                }
                echo '</ul>';
            }
        }
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!empty($settings['enable_packet_mail'])) {
            global $wpdb;
            $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
            $counts = $wpdb->get_row("SELECT
                COALESCE(SUM(state='sent'),0) AS sent,
                COALESCE(SUM(state='completed'),0) AS partly_expired,
                COALESCE(SUM(state='expired'),0) AS expired
                FROM {$outbox} WHERE message_type='B'", ARRAY_A);
            if ($counts) {
                echo '<p>' . esc_html(sprintf(__('Bulletin queue records · All feeds delivered: %1$d · Partly expired: %2$d · All expired: %3$d', 'cm-fido'),
                    (int) $counts['sent'], (int) $counts['partly_expired'], (int) $counts['expired'])) . '</p>';
            }
        }
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post"><input type="hidden" name="action" value="cm_fido_housekeeping">';
        wp_nonce_field('cm_fido_housekeeping');
        echo '<button class="button" type="submit" name="mode" value="preview">' . esc_html__('Preview saved retention policies', 'cm-fido') . '</button> ';
        if (self::enabled()) {
            echo '<button class="button" type="submit" name="mode" value="run">' . esc_html__('Run housekeeping now', 'cm-fido') . '</button>';
        }
        echo '</form>';
    }
}
