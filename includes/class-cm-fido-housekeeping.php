<?php

defined('ABSPATH') || exit;

/** Retention of stored mail and packet partner deliveries. File cleanup runs in each worker. */
final class CM_FIDO_Housekeeping
{
    private const HOOK = 'cm_fido_housekeeping';
    private const LAST_RUN = 'cm_fido_housekeeping_last_run';
    private const PREVIEW = 'cm_fido_housekeeping_preview';
    private const BATCH = 100;
    private static array $ages=[];
    private static int $restoreCutoff=0;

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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name=%s", $wpdb->options, $option));
        self::check_read('Could not read the saved retention policy.');
        return (array) maybe_unserialize($raw);
    }

    public static function sanitize_limit($input, int $previous, string $key, string $option): int
    {
        $max = substr($key, -9) === '_messages' ? 1000000 : 36500;
        if (is_scalar($input) && preg_match('/^[0-9]{1,7}$/D', (string) $input) && (int) $input <= $max) {
            return (int) $input;
        }
        add_settings_error($option, 'invalid_' . $key, __('Invalid retention value. The previous value was kept.', 'anything-goes-bbs'));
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return null;
        }
        $now = time();
        self::$ages=[];
        $result = ['at' => gmdate('Y-m-d H:i:s', $now), 'counts' => [], 'error' => ''];
        try {
            $packet = self::read_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME);
            $restoreDays=(int)(self::read_option(CM_FIDO_Mail_Policy::OPTION)['retention'] ?? 0);
            self::$restoreCutoff=$restoreDays>0 ? max(0,$now-$restoreDays*DAY_IN_SECONDS) : 0;
            if (!empty($ftn['enable_packet_mail'])) {
                self::expire_deliveries($packet, $preview, $now, $result);
                self::prune_packet($packet, $preview, $now, $result);
                self::packet_non_delivery($packet, $preview, $now, $result);
            }
            self::prune_ftn($ftn, $preview, $now, $result);
        } catch (RuntimeException $error) {
            $result['error'] = $error->getMessage();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if ($preview) {
            $result['ages']=self::$ages;
            $result['policy']=CM_FIDO_Retention_Admin::signature();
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Use the prepared plugin query against current database state. Generated placeholders and replacements are built from the same inputs.
        $targets = $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Retention predicates are fixed SQL with prepared values or matching placeholders.
            "SELECT outgoing_id,route_peer,queued_at FROM %i WHERE {$eligible} AND EXISTS (SELECT 1 FROM %i q WHERE q.id=%i.outgoing_id AND q.message_type='B')
             ORDER BY queued_at,outgoing_id,route_peer LIMIT %d",
            array_merge([$table], $args, [$outbox, $table, self::BATCH])
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        ), ARRAY_A);
        self::check_read('Could not read bulletin delivery retention candidates.');
        $result['counts']['packet_deliveries_expired'] = 0;
        if ($preview) {
            $result['preview_deliveries'] = $targets;
            $result['counts']['packet_deliveries_expired'] = count($targets);
            self::recordAges('packet_deliveries_expired',array_column($targets,'queued_at'));
            return;
        }
        foreach ($targets as $target) {
            $id = (int) $target['outgoing_id'];
            $stamp = gmdate('Y-m-d H:i:s', $now);
            // Use the same lock order as routing reconciliation. The guarded
            // update loses safely to an in-flight claim or acknowledgment.
            self::write('START TRANSACTION');
            try {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $parent = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND message_type='B' FOR UPDATE", $outbox, $id));
                self::check_read('Could not lock the bulletin outbox.');
                if ($parent === null) {
                    continue;
                }
                $changed = self::write($wpdb->prepare(
                    "UPDATE %i SET state='expired',state_detail='queue_age_limit',expired_at=%s,updated_at=%s,claim_token=''
                     WHERE outgoing_id=%d AND route_peer=%s AND state IN ('ready_route','deferred') AND queued_at=%s",
                    $table, $stamp, $stamp, $id, $target['route_peer'], $target['queued_at']
                ));
                if ($changed > 0) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                    $states = $wpdb->get_col($wpdb->prepare("SELECT state FROM %i WHERE outgoing_id=%d FOR UPDATE", $table, $id));
                    self::check_read('Could not read the bulletin delivery summary.');
                    if (!array_diff($states, ['sent', 'expired'])) {
                        self::write($wpdb->prepare(
                            "UPDATE %i SET state=%s,state_detail='bulletin_deliveries_expired',updated_at=%s,sent_at=NULL WHERE id=%d",
                            $outbox, in_array('sent', $states, true) ? 'completed' : 'expired', $stamp, $id
                        ));
                    }
                }
                self::write('COMMIT');
                $result['counts']['packet_deliveries_expired'] += $changed;
            } finally {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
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
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $queue = $wpdb->get_row($wpdb->prepare("SELECT id,state FROM %i WHERE bid_key=%s FOR UPDATE", $outbox, $message['bid_key']), ARRAY_A);
                self::check_read('Could not lock the archived bulletin outbox.');
                if ($queue === null) {
                    return true;
                }
                if (!in_array($queue['state'], ['sent', 'expired', 'completed'], true)) {
                    return false;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $states = $wpdb->get_col($wpdb->prepare("SELECT state FROM %i WHERE outgoing_id=%d FOR UPDATE", $deliveries, $queue['id']));
                self::check_read('Could not lock the archived bulletin deliveries.');
                if (array_diff($states, ['sent', 'expired'])) {
                    return false;
                }
                self::write($wpdb->prepare("DELETE FROM %i WHERE outgoing_id=%d", $deliveries, $queue['id']));
                self::write($wpdb->prepare("DELETE FROM %i WHERE id=%d", $outbox, $queue['id']));
                return true;
            },
            'bid_key', 'packet_bulletins_removed'
        );
        $result['counts']['packet_personal_removed'] = self::prune($private, 'received_at', ['recipient_user_id'],
            "m.message_type='P' AND m.recipient_status='approved' AND m.recipient_user_id IS NOT NULL",
            self::outsideTrash('recipient_user_id','_cm_fido_personal_'), $count, $days, $preview, $now,category:'packet_personal_removed');
        $result['counts']['packet_sent_personal_removed'] = self::prune($outbox, 'sent_at', ['from_user_id'],
            "m.message_type='P' AND m.state='sent' AND m.sent_at IS NOT NULL",
            self::outsideTrash('from_user_id','_cm_fido_box_','sp'), $count, $days, $preview, $now,category:'packet_sent_personal_removed');

        $nts_days = (int) ($policy['nts_closed_retention_days'] ?? 0);
        $result['counts']['packet_nts_delivered_removed'] = self::prune($private, 'processed_at', ['message_type'],
            "m.message_type='T' AND m.state='delivered' AND m.processed_at IS NOT NULL", '1=1',
            0, $nts_days, $preview, $now,category:'packet_nts_delivered_removed');
        $result['counts']['packet_nts_relayed_removed'] = self::prune($outbox, 'sent_at', ['message_type'],
            "m.message_type='T' AND m.state='sent' AND m.state_detail='forwarded' AND m.sent_at IS NOT NULL", '1=1',
            0, $nts_days, $preview, $now,
            static function (array $row) use ($wpdb, $private): bool {
                self::write($wpdb->prepare(
                    "DELETE FROM %i WHERE bid_key=%s AND message_type='T' AND state='pending'", $private, $row['bid_key']
                ));
                return true;
            }, 'bid_key','packet_nts_relayed_removed');

        $bid_days = (int) ($policy['bid_retention_days'] ?? 0);
        if ($bid_days < 1) {
            return;
        }
        $cutoff = gmdate('Y-m-d H:i:s', $now - $bid_days * DAY_IN_SECONDS);
        $eligible = $wpdb->prepare(
            "received_at < %s AND state NOT IN ('receiving','pending_toss')
            AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid_key=%i.bid_key)
            AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid_key=%i.bid_key)
            AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid_key=%i.bid_key)
            AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid_key=%i.bid_key)
            AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid=%i.bid_key)",
            $cutoff, $bulletins, $bids, $outbox, $bids, $incoming, $bids, $private, $bids, $quarantine, $bids
        );
        if ($preview) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Retention predicates are fixed SQL with prepared values or matching placeholders.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $rows = $wpdb->get_col($wpdb->prepare("SELECT received_at FROM %i WHERE {$eligible} ORDER BY received_at LIMIT %d", $bids, self::BATCH));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            self::check_read('Could not preview packet BID retention.');
            $result['counts']['packet_bids_removed'] = count($rows);
            self::recordAges('packet_bids_removed',$rows);
        } else {
            $result['counts']['packet_bids_removed'] = self::write($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Retention predicates are fixed SQL with prepared values or matching placeholders.
                "DELETE FROM %i WHERE {$eligible} ORDER BY received_at LIMIT %d", $bids, self::BATCH
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            ));
        }
    }

    private static function packet_non_delivery(array $policy, bool $preview, int $now, array &$result): void
    {
        global $wpdb;
        $nts_days = (int) ($policy['nts_unresolved_retention_days'] ?? 0);
        $wait = (int) ($policy['packet_non_delivery_wait_days'] ?? 0);
        if ($nts_days < 1 && $wait < 1) {
            return;
        }
        $private = CM_FIDO_Packet_Bulletins::deferred_table();
        $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
        $routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($nts_days > 0) {
            $condition = "t.message_type='T' AND t.state IN ('pending','local_delivery','undeliverable')
                AND t.received_at<=%s AND NOT EXISTS (SELECT 1 FROM %i q WHERE q.bid_key=t.bid_key
                    AND q.message_type='T' AND q.state IN ('in_transfer','sent','cancelled'))";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Use the prepared plugin query against current database state. Generated placeholders and replacements are built from the same inputs.
            $candidates = $wpdb->get_results($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Retention predicates are fixed SQL with prepared values or matching placeholders.
                "SELECT t.id,t.received_at FROM %i t WHERE {$condition} ORDER BY t.received_at,t.id LIMIT %d",
                $private, gmdate('Y-m-d H:i:s', $now - $nts_days * DAY_IN_SECONDS), $outbox, self::BATCH
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            ),ARRAY_A);
            self::check_read('Could not find expired unresolved NTS traffic.');
            $ids=array_column($candidates,'id');
            if ($preview) self::recordAges('packet_nts_unresolved_removed',array_column($candidates,'received_at'));
            $result['counts']['packet_nts_unresolved_removed'] = $preview ? count($ids) : 0;
            $result['counts']['packet_nts_sender_notices_queued'] = 0;
            $result['counts']['packet_nts_notice_blocked'] = 0;
            if (!$preview) {
                foreach ($ids as $id) {
                    self::write('START TRANSACTION');
                    try {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                        $row = $wpdb->get_row($wpdb->prepare(
                            "SELECT * FROM %i WHERE id=%d AND message_type='T'
                            AND state IN ('pending','local_delivery','undeliverable') FOR UPDATE", $private, $id
                        ));
                        self::check_read('Could not lock expired NTS traffic.');
                        if (!$row) {
                            continue;
                        }
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                        $queue = $wpdb->get_row($wpdb->prepare(
                            "SELECT id,state FROM %i WHERE bid_key=%s AND message_type='T' FOR UPDATE", $outbox, $row->bid_key
                        ));
                        self::check_read('Could not lock expired NTS forwarding state.');
                        if ($queue && in_array($queue->state, ['in_transfer', 'sent', 'cancelled'], true)) {
                            continue;
                        }
                        $notify = !empty($policy['nts_notify_sender']);
                        if ($notify) {
                            [$recipient, $route] = array_pad(explode('@', strtoupper(trim($row->from_field)), 2), 2, '');
                            if ($route === '' && $row->source_map_peer !== '') {
                                $route = explode('-', strtoupper($row->source_map_peer), 2)[0];
                            }
                            $body = CM_FIDO_Packet_NTS::radiogram($row->raw_message);
                            if (!self::queue_sender_notice($recipient, $route, $row->bid_key, $body, $policy, $routes, $stamp, true)) {
                                ++$result['counts']['packet_nts_notice_blocked'];
                                continue;
                            }
                        }
                        if ($queue) {
                            self::write($wpdb->prepare("DELETE FROM %i WHERE id=%d", $outbox, $queue->id));
                        }
                        self::write($wpdb->prepare("DELETE FROM %i WHERE id=%d", $private, $id));
                        self::write('COMMIT');
                        ++$result['counts']['packet_nts_unresolved_removed'];
                        if ($notify) {
                            ++$result['counts']['packet_nts_sender_notices_queued'];
                        }
                    } finally {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                        $wpdb->query('ROLLBACK');
                    }
                }
            }
        }

        if ($wait < 1) {
            return;
        }
        $pending = "message_type='P' AND from_user_id>0 AND non_delivery_notified_at IS NULL
            AND state IN ('pending_mapping','ready_local','awaiting_route','ready_route','deferred','held','failed')";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $ids = $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Retention predicates are fixed SQL with prepared values or matching placeholders.
            "SELECT id FROM %i WHERE {$pending} AND created_at<=%s ORDER BY created_at,id LIMIT %d",
            $outbox, gmdate('Y-m-d H:i:s', $now - $wait * DAY_IN_SECONDS), self::BATCH
        ));
        self::check_read('Could not find overdue Packet Personal Mail.');
        $result['counts']['packet_personal_sender_notices_queued'] = $preview ? count($ids) : 0;
        if ($preview) {
            return;
        }
        foreach ($ids as $id) {
            self::write('START TRANSACTION');
            try {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Retention predicates are fixed SQL with prepared values or matching placeholders. Use the prepared plugin query against current database state.
                $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND {$pending} FOR UPDATE", $outbox, $id));
                self::check_read('Could not lock overdue Packet Personal Mail.');
                if (!$row) {
                    continue;
                }
                $owner = CM_FIDO_Packet_Users::resolve_personal_recipient($row->from_callsign);
                if (($owner['status'] ?? '') !== 'approved' || (int) $owner['user_id'] !== (int) $row->from_user_id
                    || !self::queue_sender_notice($row->from_callsign, '', $row->bid_key, '', $policy, $routes, $stamp, false)) {
                    continue;
                }
                self::write($wpdb->prepare("UPDATE %i SET non_delivery_notified_at=%s WHERE id=%d", $outbox, $stamp, $id));
                self::write('COMMIT');
                ++$result['counts']['packet_personal_sender_notices_queued'];
            } finally {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
        }
    }

    private static function queue_sender_notice(string $to, string $route, string $original, string $message,
        array $policy, array $routes, string $stamp, bool $nts): bool
    {
        global $wpdb;
        $from = explode('-', strtoupper((string) ($policy['nodecall'] ?? '')), 2)[0];
        if (!preg_match('/^[A-Z0-9]{1,6}$/D', $from) || !preg_match('/^[A-Z0-9]{1,6}$/D', $to)
            || ($route !== '' && !preg_match('/^[A-Z0-9.-]{1,40}$/D', $route))
            || ($nts && $message === '') || strlen($message) > 1040000) {
            return false;
        }
        $resolution = CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P', $to, $route, '', $routes);
        if (($resolution['state'] === 'ready_local' && $resolution['recipient_status'] !== 'approved')
            || !in_array($resolution['state'], ['ready_local', 'ready_route'], true)) {
            return false;
        }
        $bid = 'D' . strtoupper(substr(hash('sha256', ($nts ? 'NTS:' : 'PERSONAL:') . $original), 0, 11));
        $subject = $nts ? 'Undeliverable NTS traffic' : 'Packet Personal Mail undelivered';
        $body = $nts ? "NTS traffic {$original} expired without delivery.\r\n\r\nOriginal radiogram follows.\r\n\r\n" . $message
            : "Packet Personal Mail {$original} has not been delivered yet. It remains in your outbox.\r\n";
        $headers = implode("\r\n", ['MID: ' . $bid, 'To: ' . $to . ($route === '' ? '' : '@' . $route),
            'From: ' . $from, 'Subject: ' . $subject, 'Date: ' . gmdate('Y/m/d H:i', strtotime($stamp . ' UTC')),
            'Type: Private', 'Body: ' . strlen($body)]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), [
            'bid_key' => $bid, 'message_type' => 'P', 'storage_type' => 'outgoing',
            'state' => 'stored', 'received_at' => $stamp, 'updated_at' => $stamp,
        ]) !== 1) {
            self::check_read('Could not reserve Packet non-delivery notice BID.');
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->insert(CM_FIDO_Packet_Bulletins::outgoing_table(), [
            'bid_key' => $bid, 'message_type' => 'P', 'from_user_id' => 0, 'from_callsign' => $from,
            'to_callsign' => $to, 'area_tag' => 'SYSTEM-NONDELIVERY', 'authored_route' => $route,
            'route_target' => $resolution['route_target'], 'route_peer' => $resolution['route_peer'],
            'route_lines' => '', 'subject' => $subject, 'raw_headers' => $headers,
            'raw_message' => $headers . "\r\n\r\n" . $body, 'state' => $resolution['state'],
            'last_error' => '', 'created_at' => $stamp, 'updated_at' => $stamp,
        ]) !== 1) {
            self::check_read('Could not store Packet non-delivery notice.');
            return false;
        }
        return true;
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
            ['recipient_user_id', 'recipient_packet_id'], '1=1', self::outsideTrash('recipient_user_id','_cm_fido_box_','if'), $count, $days, $preview, $now,category:'fidonet_netmail_removed');
        $result['counts']['fidonet_sent_netmail_removed'] = self::prune($outbox, 'sent_at',
            ['sender_user_id', 'sender_packet_id'], "m.status='sent' AND m.sent_at IS NOT NULL",
            self::outsideTrash('sender_user_id','_cm_fido_box_','sf'), $count, $days, $preview, $now,category:'fidonet_sent_netmail_removed');
        $result['counts']['fidonet_echomail_removed'] = self::prune($echo, 'created_at', ['area_id'],
            "m.status IN ('published','hidden')",
            "NOT EXISTS (SELECT 1 FROM {$deliveries} d WHERE d.message_id=m.id AND d.status NOT IN ('sent','cancelled'))
             AND NOT EXISTS (SELECT 1 FROM {$echo} reply WHERE reply.parent_id=m.id)",
            $count, $days, $preview, $now,
            static function (array $message) use ($wpdb, $deliveries): bool {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $states = $wpdb->get_col($wpdb->prepare("SELECT status FROM %i WHERE message_id=%d FOR UPDATE", $deliveries, $message['id']));
                self::check_read('Could not lock the archived echomail deliveries.');
                if (array_diff($states, ['sent', 'cancelled'])) {
                    return false;
                }
                self::write($wpdb->prepare("DELETE FROM %i WHERE message_id=%d", $deliveries, $message['id']));
                return true;
            },category:'fidonet_echomail_removed'
        );
    }

    private static function outsideTrash(string $owner,string $prefix,string $key=''): string
    {
        global $wpdb;
        return $wpdb->prepare("NOT EXISTS (SELECT 1 FROM %i trash LEFT JOIN %i stamp ON stamp.user_id=trash.user_id
            AND stamp.meta_key=CONCAT(%s,m.id) WHERE trash.user_id=m.%i AND trash.meta_key=CONCAT(%s,m.id)
            AND trash.meta_value='1' AND (%d=0 OR COALESCE(CAST(stamp.meta_value AS UNSIGNED),0)=0 OR CAST(stamp.meta_value AS UNSIGNED)>%d))",
            $wpdb->usermeta,$wpdb->usermeta,$prefix.'trashed_'.$key,$owner,$prefix.'deleted_'.$key,self::$restoreCutoff,self::$restoreCutoff);
    }

    /** A configured age and count each protect a message independently. */
    private static function prune(string $table, string $date, array $group, string $population, string $safety,
        int $count, int $days, bool $preview, int $now, ?callable $related = null, string $related_column = '', string $category=''): int
    {
        if ($count < 1 && $days < 1) {
            return 0;
        }
        global $wpdb;
        $where = [$population, $safety];
        if ($days > 0) {
            $where[] = $wpdb->prepare('m.%i < %s', $date, gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS));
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
        if ($preview) $columns.=',m.'.$date.' AS age_at';
        $sql = "SELECT {$columns} FROM {$table} m WHERE " . implode(' AND ', $where) . " ORDER BY m.{$date},m.id LIMIT " . self::BATCH;
        if ($preview) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Execute the retention query assembled from internal table and column names and prepared cutoffs. Use the prepared plugin query against current database state.
            $started=CM_FIDO_DB_Diagnostics::begin();
            $rows = $wpdb->get_results($sql, ARRAY_A);
            CM_FIDO_DB_Diagnostics::finish('retention-preview',$started,$wpdb->last_error!=='');
            self::check_read('Could not preview stored message retention.');
            self::recordAges($category,array_column($rows,'age_at'));
            return count($rows);
        }
        self::write('START TRANSACTION');
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Execute the retention query assembled from internal table and column names and prepared cutoffs. Use the prepared plugin query against current database state.
            $rows = $wpdb->get_results($sql . ' FOR UPDATE', ARRAY_A);
            self::check_read('Could not lock stored message retention candidates.');
            $removed = 0;
            foreach ($rows as $row) {
                if ($related === null || $related($row)) {
                    $removed += self::write($wpdb->prepare("DELETE FROM %i WHERE id=%d", $table, $row['id']));
                }
            }
            self::write('COMMIT');
            return $removed;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
        }
    }

    private static function write(string $sql): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Run fixed transaction commands and statements prepared by housekeeping. Use the prepared plugin query against current database state.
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
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is handled as a database diagnostic.
            throw new RuntimeException($error);
        }
    }

    private static function recordAges(string $category,array $dates): void
    {
        $dates=array_filter($dates);
        if ($dates) self::$ages[$category]=[min($dates),max($dates)];
    }

    private static function previewCurrent(array $preview): bool
    {
        $at=strtotime(($preview['at'] ?? '').' UTC');
        return $at && $at>=time()-900 && empty($preview['error']) && !empty($preview['policy'])
            && $preview['policy']===CM_FIDO_Retention_Admin::signature();
    }

    public static function handle_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_housekeeping');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only the exact supported form value.
        if (($_POST['mode'] ?? '') === 'run' && self::previewCurrent((array)get_option(self::PREVIEW,[]))) self::run();
        else self::run(true);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-retention'));
        exit;
    }

    public static function render_panel(): void
    {
        echo '<h2 id="bbs-housekeeping">' . esc_html__('Housekeeping', 'anything-goes-bbs') . '</h2>';
        foreach ([self::LAST_RUN => __('Last run', 'anything-goes-bbs'), self::PREVIEW => __('Last preview (next batch)', 'anything-goes-bbs')] as $key => $label) {
            $result = get_option($key, []);
            if (empty($result['at'])) {
                continue;
            }
            echo '<h3>' . esc_html($label . ' · ' . $result['at'] . ' UTC') . '</h3>';
            foreach ((array) $result['counts'] as $metric => $count) {
                $range=$result['ages'][$metric] ?? [];
                echo '<p>' . esc_html(ucfirst(str_replace('_', ' ', $metric)) . ' · ' . (int)$count
                    . ($range ? ' · oldest '.$range[0].' UTC · newest '.$range[1].' UTC' : '')) . '</p>';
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
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $counts = $wpdb->get_row($wpdb->prepare("SELECT
                COALESCE(SUM(state='sent'),0) AS sent,
                COALESCE(SUM(state='completed'),0) AS partly_expired,
                COALESCE(SUM(state='expired'),0) AS expired
                FROM %i WHERE message_type='B'", $outbox), ARRAY_A);
            if ($counts) {
                /* translators: 1: records delivered to all feeds. 2: records partly expired. 3: records expired on all feeds. */
                echo '<p>' . esc_html(sprintf(__('Bulletin queue records · All feeds delivered: %1$d · Partly expired: %2$d · All expired: %3$d', 'anything-goes-bbs'),
                    (int) $counts['sent'], (int) $counts['partly_expired'], (int) $counts['expired'])) . '</p>';
            }
        }
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post"><input type="hidden" name="action" value="cm_fido_housekeeping">';
        wp_nonce_field('cm_fido_housekeeping');
        echo '<button class="button" type="submit" name="mode" value="preview">' . esc_html__('Preview saved retention policies', 'anything-goes-bbs') . '</button> ';
        if (self::enabled() && self::previewCurrent((array)get_option(self::PREVIEW,[]))) {
            echo '<button class="button" type="submit" name="mode" value="run">' . esc_html__('Run housekeeping now', 'anything-goes-bbs') . '</button>';
        }
        echo '</form>';
    }
}
