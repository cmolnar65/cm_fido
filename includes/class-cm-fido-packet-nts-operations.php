<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** Private operator history and deadline monitoring for NTS traffic. */
final class CM_FIDO_Packet_NTS_Operations
{
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_nts_events';
    }

    public static function install(): void
    {
        global $wpdb;
        if (!current_user_can('manage_options') && !defined('WP_CLI')) {
            return;
        }
        if (CM_FIDO_Schema::current('cm_fido_packet_nts_ops_schema', '1')) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            traffic_id bigint unsigned NOT NULL,
            actor_id bigint unsigned NOT NULL DEFAULT 0,
            kind varchar(32) NOT NULL,
            detail text NOT NULL,
            event_at datetime NOT NULL,
            alert_key varchar(96) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY traffic_kind (traffic_id,kind,id),
            UNIQUE KEY alert_key (alert_key)
        ) {$collate};", 'cm_fido_packet_nts_ops_schema', '1')) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            CM_FIDO_Schema::mark('cm_fido_packet_nts_ops_schema', '1');
        }
    }

    public static function record(int $id, int $actor, string $kind, string $detail, ?string $at = null): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert(self::table(), [
            'traffic_id' => $id, 'actor_id' => $actor, 'kind' => $kind,
            'detail' => $detail, 'event_at' => $at ?? gmdate('Y-m-d H:i:s'),
        ]) === 1;
    }

    public static function history(int $id): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE traffic_id=%d ORDER BY id DESC LIMIT 100', self::table(), $id
        ));
    }

    public static function preamble(string $raw): array
    {
        foreach (preg_split('/\r\n|\r|\n/', CM_FIDO_Packet_NTS::radiogram($raw)) as $line) {
            $line = strtoupper(trim($line));
            if ($line === '' || str_starts_with($line, 'R:')) {
                continue;
            }
            if (!preg_match('/^(?:SVC +)?([1-9][0-9]*) +(EMERGENCY|P|W|C|R) +(.+)$/D', $line, $match)) {
                break;
            }
            $fields = preg_split('/ +/', $match[3]);
            $codes = [];
            while ($fields && preg_match('/^HX([A-Z]+)([0-9]*)$/D', $fields[0], $hx)) {
                array_shift($fields);
                foreach (str_split($hx[1]) as $code) {
                    $codes[$code] = strlen($hx[1]) === 1 ? $hx[2] : '';
                }
            }
            $origin = $fields[0] ?? '';
            return ['number' => $match[1], 'precedence' => $match[2], 'hx' => $codes,
                'origin' => preg_match('/^[A-Z0-9]{1,10}$/D', $origin) ? $origin : ''];
        }
        return [];
    }

    public static function utc(string $value): ?int
    {
        $value = str_replace('T', ' ', trim($value));
        $format = strlen($value) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $time = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        return $time && $time->format($format) === $value ? $time->getTimestamp() : null;
    }

    public static function deadlines(string $precedence, int $received, ?int $filed, ?int $attempt, array $hx): array
    {
        $relay = ['R' => 72, 'C' => 48, 'W' => 24, 'P' => 2, 'EMERGENCY' => 0.5];
        // The published Priority table and its footnote differ. Use the earlier alert.
        $transit = ['R' => 120, 'C' => 48, 'W' => 24, 'P' => 2, 'EMERGENCY' => 0.5];
        if (!isset($relay[$precedence])) {
            return [];
        }
        $due = [];
        if ($attempt === null) {
            $due['relay_due'] = $received + (int) ($relay[$precedence] * 3600);
        }
        if ($filed !== null) {
            $due['transit_due'] = $filed + (int) ($transit[$precedence] * 3600);
            if (isset($hx['B']) && ctype_digit($hx['B']) && (int) $hx['B'] > 0 && (int) $hx['B'] <= 9999) {
                $due['hxb_due'] = $filed + (int) $hx['B'] * 3600;
            }
        }
        return $due;
    }

    public static function guidance(): array
    {
        return [
            'A' => 'Prefer email or text when the precedence permits that delivery method.',
            'B' => 'Verify filing UTC and the specified hours. If the limit has passed without delivery, review cancellation and service the station of origin.',
            'C' => 'Report actual delivery date and time to the station of origin.',
            'D' => 'Report receipt and relay stations and times, or delivery time and method, to the station of origin.',
            'E' => 'Obtain the addressee’s reply. Route the reply to the original signer.',
            'F' => 'Confirm the requested delivery date before delivery. Escalate any conflict with urgent handling.',
            'G' => 'If delivery incurs expense, review cancellation and service the station of origin if cancelled.',
            'I' => 'Handle delivery using the radiogram ICS-213 procedure.',
            'R' => 'Confirm the addressee read the message and report back. Check that the precedence is Emergency, Priority, or Certified.',
            'T' => 'Record the specified traffic-test ID and follow the test instructions.',
        ];
    }

    public static function save(int $id, int $actor, string $action, array $input): bool
    {
        global $wpdb;
        if (!user_can($actor, 'manage_options') || !in_array($action, ['handoff', 'cancel', 'attempt', 'filing', 'service_sent', 'delivered', 'undeliverable'], true)) {
            return false;
        }
        $at = self::utc((string) ($input['occurred'] ?? ''));
        if ($at === null || $at > time() || $at < 0) {
            return false;
        }
        $note = trim(sanitize_textarea_field($input['note'] ?? ''));
        $peer = strtoupper(trim((string) ($input['station'] ?? '')));
        $mode = (string) ($input['mode'] ?? '');
        $net = trim(sanitize_text_field($input['net'] ?? ''));
        if ($action === 'handoff') {
            if (!preg_match('/^[A-Z0-9]{1,10}(?:-[0-9]{1,2})?$/D', $peer)
                || !in_array($mode, ['Voice', 'CW', 'Digital'], true) || $net === '' || strlen($net) > 160) {
                return false;
            }
            $note = $mode . ' / ' . $net . ' / accepted by ' . $peer . ($note === '' ? '' : "\n" . $note);
        } elseif ($action !== 'filing' && $note === '') {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if (strlen($note) > 2000 || $wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND message_type='T' FOR UPDATE", $traffic, $id));
            if (!$row) {
                return false;
            }
            if ($action === 'filing' && $at > (self::utc($row->received_at) ?? 0)) {
                return false;
            }
            if (in_array($action, ['handoff', 'cancel', 'attempt', 'delivered', 'undeliverable'], true)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $queued = $wpdb->get_row($wpdb->prepare(
                    "SELECT id,state FROM %i WHERE bid_key=%s AND message_type='T' FOR UPDATE", $outbox, $row->bid_key
                ));
                if (!in_array($row->state, ['pending', 'local_delivery'], true)
                    || ($queued && !in_array($queued->state, ['awaiting_route', 'ready_route', 'deferred', 'held'], true))
                    || $at < (self::utc($row->received_at) ?? PHP_INT_MAX)) {
                    return false;
                }
                if (in_array($action, ['delivered', 'undeliverable'], true)) {
                    if ($queued || $row->state !== 'local_delivery'
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                        || $wpdb->update($traffic, ['state' => $action, 'processed_at' => gmdate('Y-m-d H:i:s', $at),
                            'recipient_user_id' => $actor], ['id' => $id, 'state' => 'local_delivery']) !== 1) {
                        return false;
                    }
                }
                if (in_array($action, ['handoff', 'cancel'], true)) {
                    $handoff = $action === 'handoff';
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    if ($queued && $wpdb->update($outbox, ['state' => 'cancelled',
                        'state_detail' => $handoff ? 'nts_alternate_net' : 'nts_operator_cancelled',
                        'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $queued->id, 'state' => $queued->state]) !== 1) {
                        return false;
                    }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    if ($wpdb->update($traffic, ['state' => $handoff ? 'relayed_net' : 'cancelled',
                        'processed_at' => gmdate('Y-m-d H:i:s', $at),
                        'recipient_user_id' => $actor], ['id' => $id, 'state' => $row->state]) !== 1) {
                        return false;
                    }
                }
            }
            return self::record($id, $actor, $action, $note, gmdate('Y-m-d H:i:s', $at))
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                && $wpdb->query('COMMIT') !== false;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
        }
    }

    public static function alertBatch(int &$cursor, int $now, callable $log): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM %i WHERE option_name=%s", $wpdb->options, 'cm_fido_packet_nts_ops_schema'
        )) !== '1') {
            return;
        }
        $events = self::table();
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $queue = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id,t.received_at,t.raw_message,q.state AS relay_state,q.state_detail,
                (SELECT event_at FROM %i e WHERE e.traffic_id=t.id AND e.kind='filing' ORDER BY e.id DESC LIMIT 1) AS filed,
                (SELECT id FROM %i e WHERE e.traffic_id=t.id AND e.kind='filing' ORDER BY e.id DESC LIMIT 1) AS filing_id,
                (SELECT event_at FROM %i e WHERE e.traffic_id=t.id AND e.kind='attempt' ORDER BY e.id DESC LIMIT 1) AS attempted
             FROM %i t LEFT JOIN %i q ON q.bid_key=t.bid_key AND q.message_type='T'
             WHERE t.id>%d AND t.message_type='T' AND t.state IN ('pending','local_delivery')
                AND (q.state IS NULL OR q.state<>'sent' OR q.state_detail='remote_duplicate')
             ORDER BY t.id LIMIT 100", $events, $events, $events, $traffic, $queue, $cursor
        ));
        foreach ((array) $rows as $row) {
            $cursor = (int) $row->id;
            $preamble = self::preamble($row->raw_message);
            $precedence = $preamble['precedence'] ?? '';
            $received = self::utc($row->received_at);
            if ($received === null) {
                continue;
            }
            $deadline = self::deadlines($precedence, $received, self::utc((string) $row->filed),
                self::utc((string) $row->attempted), $preamble['hx'] ?? []);
            if (in_array($precedence, ['P', 'EMERGENCY'], true)) {
                $deadline['urgent_review'] = $received;
            }
            if (in_array($row->relay_state, ['awaiting_route', 'held'], true) || $row->state_detail === 'remote_duplicate') {
                $deadline['route_review'] = $received;
            }
            foreach ($deadline as $kind => $due) {
                if ($due > $now) {
                    continue;
                }
                $key = $cursor . ':' . $kind . ':' . $due;
                if (in_array($kind, ['transit_due', 'hxb_due'], true)) {
                    $key .= ':' . (int) $row->filing_id;
                }
                $utc = gmdate('Y-m-d H:i:s', $due);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $inserted = $wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (traffic_id,kind,detail,event_at,alert_key) VALUES (%d,%s,%s,%s,%s)
                     ON DUPLICATE KEY UPDATE id=id", $events, $cursor, $kind, $utc . ' UTC', gmdate('Y-m-d H:i:s', $now), $key
                ));
                if ($inserted === 1) {
                    $log(['event' => 'packet_nts_operator_alert', 'traffic_id' => $cursor, 'reason' => $kind,
                        'precedence' => $precedence, 'due_utc' => $utc]);
                }
            }
        }
        if (count((array) $rows) < 100) {
            $cursor = 0;
        }
    }
    public static function activeAlertCondition(): string
    {
        $events = self::table();
        return "t.state IN ('pending','local_delivery')
            AND (q.state IS NULL OR q.state<>'sent' OR q.state_detail='remote_duplicate')
            AND EXISTS (SELECT 1 FROM {$events} e WHERE e.traffic_id=t.id AND e.alert_key IS NOT NULL
                AND (e.kind<>'relay_due' OR NOT EXISTS (SELECT 1 FROM {$events} a WHERE a.traffic_id=t.id AND a.kind='attempt'))
                AND (e.kind<>'route_review' OR q.state IN ('awaiting_route','held') OR q.state_detail='remote_duplicate')
                AND (e.kind NOT IN ('transit_due','hxb_due') OR NOT EXISTS
                    (SELECT 1 FROM {$events} f WHERE f.traffic_id=t.id AND f.kind='filing' AND f.id>e.id)))";
    }

    public static function notice(): void
    {
        global $wpdb;
        if (!current_user_can('manage_options') || get_option('cm_fido_packet_nts_ops_schema') !== '1') {
            return;
        }
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $queue = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i t
             LEFT JOIN %i q ON q.bid_key=t.bid_key AND q.message_type='T'
             WHERE t.message_type='T' AND " . self::activeAlertCondition(), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Shared predicate uses fixed SQL and the plugin's event table.
            $traffic, $queue
        ));
        if ($count > 0) {
            echo '<div class="notice notice-warning"><p>' . esc_html(sprintf('%d NTS traffic record(s) need operator review.', $count));
            echo ' <a href="' . esc_url(admin_url('admin.php?page=cm-fido-nts&attention=1')) . '">Review NTS alerts</a></p></div>';
        }
    }

    public static function render(object $row): void
    {
        if (get_option('cm_fido_packet_nts_ops_schema') !== '1') {
            echo '<p>NTS operator history is unavailable. Check the database upgrade.</p>';
            return;
        }
        $id = (int) $row->id;
        $preamble = self::preamble($row->raw_message);
        echo '<h2>Handling instructions</h2>';
        if (!$preamble) {
            echo '<p>Review the preamble manually. The station filing time and HX instructions could not be verified.</p>';
        } else {
            echo '<p>' . esc_html('Radiogram ' . $preamble['number'] . ' · Station of origin ' . ($preamble['origin'] ?: 'unverified')) . '</p>';
            foreach ($preamble['hx'] as $letter => $number) {
                echo '<p>' . esc_html('HX' . $letter . $number . ' · ' . (self::guidance()[$letter] ?? 'Verify this instruction with the originating station.')) . '</p>';
            }
            echo '<p><a href="https://radiorelay.org/files/2025/11/Updated-Handling-Instructions-11-16-2025-ARRL-RRI.pdf">ARRL and RRI handling instructions</a></p>';
        }
        $history = self::history($id);
        $filed = $attempt = null;
        echo '<h2>Operator history</h2>';
        if ($history) {
            echo '<ul>';
            foreach ($history as $entry) {
                if ($entry->kind === 'filing') {
                    $filed ??= self::utc($entry->event_at);
                }
                if ($entry->kind === 'attempt') {
                    $attempt ??= self::utc($entry->event_at);
                }
                echo '<li>' . esc_html($entry->event_at . ' UTC · ' . str_replace('_', ' ', $entry->kind)
                    . ($entry->actor_id ? ' · User #' . $entry->actor_id : '') . ($entry->detail !== '' ? ' · ' . $entry->detail : '')) . '</li>';
            }
            echo '</ul>';
        }
        $open = in_array($row->state, ['pending', 'local_delivery'], true)
            && ($row->relay_state !== 'sent' || $row->relay_detail === 'remote_duplicate');
        if ($open && ($received = self::utc($row->received_at)) !== null) {
            foreach (self::deadlines($preamble['precedence'] ?? '', $received, $filed, $attempt, $preamble['hx'] ?? []) as $kind => $due) {
                echo '<p>' . esc_html(str_replace('_', ' ', ucfirst($kind)) . ' · ' . gmdate('Y-m-d H:i:s', $due) . ' UTC'
                    . ($due <= time() ? ' · overdue' : '')) . '</p>';
            }
            if ($filed === null) {
                echo '<p>Enter the verified filing UTC to track the end-to-end and HXB deadlines.</p>';
            }
            self::openForm($id, 'filing', 'Record verified filing UTC');
            self::timeField('Filing date and time (UTC)', '');
            submit_button('Save filing time');
            echo '</form></details>';
        }
        if ($open && in_array($row->relay_state, [null, 'awaiting_route', 'ready_route', 'deferred', 'held'], true)) {
            self::openForm($id, 'attempt', 'Record a delivery attempt');
            self::timeField('Attempt date and time (UTC)', gmdate('Y-m-d\TH:i:s'));
            echo '<p><label>Method and outcome<br><textarea name="note" required maxlength="2000"></textarea></label></p>';
            submit_button('Record attempt');
            echo '</form></details>';
            self::openForm($id, 'handoff', 'Record accepted handoff to another net');
            self::timeField('Handoff date and time (UTC)', gmdate('Y-m-d\TH:i:s'));
            echo '<p><label>Mode <select name="mode"><option>Voice</option><option>CW</option><option>Digital</option></select></label></p>';
            echo '<p><label>Net or circuit <input name="net" required maxlength="160"></label></p>';
            echo '<p><label>Accepting station <input name="station" required maxlength="13"></label></p>';
            echo '<p><label>Handoff notes<br><textarea name="note" maxlength="2000"></textarea></label></p>';
            echo '<p>A recorded handoff closes any waiting FBB relay for this traffic.</p>';
            submit_button('Record handoff');
            echo '</form></details>';
            self::openForm($id, 'cancel', 'Record operator cancellation');
            self::timeField('Cancellation date and time (UTC)', gmdate('Y-m-d\TH:i:s'));
            echo '<p><label>Applicable instruction or delivery exception and reason<br><textarea name="note" required maxlength="2000"></textarea></label></p>';
            echo '<p>Review the need to service the station of origin before closing the incident.</p>';
            submit_button('Record cancellation');
            echo '</form></details>';
        }
        if ($row->state === 'local_delivery' && $row->relay_state === null) {
            foreach (['delivered' => 'Record confirmed delivery', 'undeliverable' => 'Record undeliverable outcome'] as $action => $label) {
                self::openForm($id, $action, $label);
                self::timeField('Outcome date and time (UTC)', gmdate('Y-m-d\TH:i:s'));
                $instruction = $action === 'delivered' ? 'Delivery method and how receipt was confirmed' : 'Reason and attempts made';
                echo '<p><label>' . esc_html($instruction) . '<br><textarea name="note" required maxlength="2000"></textarea></label></p>';
                submit_button($label);
                echo '</form></details>';
            }
        }
        if (!empty($preamble['origin'])) {
            self::openForm($id, 'service_draft', 'Enter a linked service radiogram');
            echo '<p>' . esc_html('Address the service report to ' . $preamble['origin'] . ', use precedence ' . $preamble['precedence']
                . ', and reference radiogram ' . $preamble['number'] . '. Include the actual delivery, relay, delay, or non-delivery details.') . '</p>';
            echo '<p><label>Confirmed digital route <input name="address" required placeholder="Postal-code@NTS-route"></label></p>';
            echo '<p><label>Digital subject <input name="subject" maxlength="30" required></label></p>';
            echo '<p><label>Complete service radiogram with an SVC preamble<br><textarea name="body" rows="10" cols="68" required></textarea></label></p>';
            submit_button('Save service radiogram for review');
            echo '</form></details>';
            self::openForm($id, 'service_sent', 'Record a service report already sent on another circuit');
            self::timeField('Service report date and time (UTC)', gmdate('Y-m-d\TH:i:s'));
            echo '<p><label>Net, station and report reference<br><textarea name="note" required maxlength="2000"></textarea></label></p>';
            submit_button('Record external service report');
            echo '</form></details>';
        }
    }

    private static function openForm(int $id, string $action, string $label): void
    {
        echo '<details><summary>' . esc_html($label) . '</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_nts_action');
        echo '<input type="hidden" name="action" value="cm_fido_nts_action"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
        echo '<input type="hidden" name="operation" value="' . esc_attr($action) . '">';
    }

    private static function timeField(string $label, string $value): void
    {
        echo '<p><label>' . esc_html($label) . ' <input type="datetime-local" name="occurred" step="1" required value="' . esc_attr($value) . '"></label></p>';
    }
}
