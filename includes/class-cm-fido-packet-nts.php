<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-plain-text.php';

/** Packet traffic retains its original BID and has one forwarding destination. */
final class CM_FIDO_Packet_NTS
{
    public static function route(string $to, string $at, string $history, array $routes): ?array
    {
        $best = null;
        $rank = [-1, -1];
        foreach ($routes as $route) {
            if (empty($route['enabled']) || empty($route['fbb_blocked'])
                || empty($route['forward_nts']) || !empty($route['personal_only'])) {
                continue;
            }
            $call = strtoupper((string) ($route['callsign'] ?? ''));
            if ($call === '' || self::visited($history, $call)) {
                continue;
            }
            $postal = self::match($to, (string) ($route['to_calls'] ?? ''));
            $atCall = explode('.', strtoupper($at), 2)[0];
            $rules = (string) ($route['at_callsign'] ?? '');
            $destination = self::match($atCall, $rules);
            $exact = in_array($atCall, preg_split('/[\s,;]+/', strtoupper(trim($rules)), -1, PREG_SPLIT_NO_EMPTY), true);
            $candidate = $postal >= 0 ? [3, $postal]
                : ($destination >= 0 ? [$exact ? 2 : 1, $destination] : [0, -1]);
            if ($candidate[0] && $candidate > $rank) {
                $best = $route;
                $rank = $candidate;
            }
        }
        return $best;
    }

    public static function visited(string $history, string $call): bool
    {
        preg_match_all('/^R:[^\r\n]*?@:? *([A-Z0-9]+)(?=[.\s\-]|$)/im', str_replace("\r", "\n", $history), $matches);
        return in_array(explode('-', $call, 2)[0], array_map('strtoupper', $matches[1]), true);
    }

    private static function match(string $value, string $rules): int
    {
        $value = strtoupper($value);
        if ($value === '') {
            return -1;
        }
        $best = -1;
        foreach (preg_split('/[\s,;]+/', strtoupper(trim($rules)), -1, PREG_SPLIT_NO_EMPTY) as $rule) {
            $exclude = in_array($rule[0], ['!', '-'], true);
            $rule = $exclude ? substr($rule, 1) : $rule;
            $star = strpos($rule, '*');
            $prefix = $star === false ? $rule : substr($rule, 0, $star);
            if ($star === false ? $value === $prefix : strncmp($value, $prefix, strlen($prefix)) === 0) {
                if ($exclude) {
                    return -1;
                }
                $best = max($best, strlen($prefix));
            }
        }
        return $best;
    }
    public static function init(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, 'NTS Traffic', 'NTS Traffic', 'manage_options', 'cm-fido-nts', [self::class, 'page']);
        });
        add_action('admin_init', [CM_FIDO_Packet_NTS_Operations::class, 'install']);
        add_action('admin_notices', [CM_FIDO_Packet_NTS_Operations::class, 'notice']);
        add_action('admin_post_cm_fido_nts_action', [self::class, 'adminAction']);
    }

    public static function rows(int $id = 0, bool $attention = false, int $offset = 0): array
    {
        global $wpdb;
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $queue = CM_FIDO_Packet_Bulletins::outgoing_table();
        $filter = $attention && get_option('cm_fido_packet_nts_ops_schema') === '1'
            ? ' AND ' . CM_FIDO_Packet_NTS_Operations::activeAlertCondition() : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional attention condition comes from activeAlertCondition().
            "SELECT t.*,q.state AS relay_state,q.state_detail AS relay_detail,q.route_peer,q.sent_at
             FROM %i t LEFT JOIN %i q ON q.bid_key=t.bid_key AND q.message_type='T'
             WHERE t.message_type='T' AND (%d=0 OR t.id=%d){$filter}
             ORDER BY t.received_at DESC,t.id DESC LIMIT 100 OFFSET %d", $traffic, $queue, $id, $id, $offset
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ));
    }

    public static function originate(int $actor, string $address, string $subject, string $body, int $serviceFor = 0)
    {
        global $wpdb;
        $profile = CM_FIDO_Packet_Users::terminal_profile($actor);
        $from = (string) ($profile->callsign ?? '');
        if ($from === '' || !user_can($actor, 'manage_options')
            || !preg_match('/^([A-Z0-9]{1,12})@([A-Z0-9.-]{1,40})$/iD', $address, $destination)
            || trim($subject) === '' || strlen($subject) > 30 || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || !preg_match('/\A(?:SVC +)?[1-9][0-9]* +(?:R|C|W|P|EMERGENCY) +[^\r\n]+/i', $body)
            || preg_match_all('/^BT[ \t]*$/m', str_replace("\r", '', $body)) !== 2
            || strlen($body) > 65535 || !CM_FIDO_Plain_Text::valid($body) || !CM_FIDO_Plain_Text::valid($subject, false)) {
            return new WP_Error('invalid_nts', 'Provide a postal routing address, digital subject, and complete radiogram with both BT separators.');
        }
        $bid = 'CM' . strtoupper(wp_generate_password(10, false, false));
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('nts_storage', 'Unable to start traffic storage.');
        }
        if ($serviceFor > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $original = $wpdb->get_row($wpdb->prepare(
                "SELECT raw_message FROM %i WHERE id=%d AND message_type='T' FOR UPDATE",
                CM_FIDO_Packet_Bulletins::deferred_table(), $serviceFor
            ));
            $reference = $original ? CM_FIDO_Packet_NTS_Operations::preamble($original->raw_message) : [];
            $service = CM_FIDO_Packet_NTS_Operations::preamble($body);
            $addressBlock = explode("\nBT", str_replace("\r", '', strtoupper($body)), 2)[0];
            $addressLines = preg_split('/\n/', $addressBlock);
            array_shift($addressLines);
            if (empty($reference['origin']) || !preg_match('/^SVC +/i', $body)
                || ($service['precedence'] ?? '') !== $reference['precedence']
                || !preg_match('/\b' . preg_quote($reference['origin'], '/') . '\b/', implode("\n", $addressLines))) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return new WP_Error('nts_service_invalid', 'Use an SVC preamble with the original precedence and put the original station of origin in the addressee block.');
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $stored = $wpdb->insert(CM_FIDO_Packet_Bulletins::deferred_table(), [
            'bid_key' => $bid, 'message_type' => 'T', 'from_field' => $from,
            'to_field' => strtoupper($destination[1]), 'at_route' => strtoupper($destination[2]), 'subject' => $subject,
            'raw_headers' => '', 'raw_message' => $body, 'state' => 'pending',
            'recipient_user_id' => $actor, 'received_at' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if ($stored !== 1 || $wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), [
            'bid_key' => $bid, 'message_type' => 'T', 'storage_type' => 'deferred', 'storage_id' => $id,
            'state' => 'deferred', 'received_at' => $now, 'updated_at' => $now,
        ]) !== 1 || ($serviceFor > 0 && !CM_FIDO_Packet_NTS_Operations::record(
            $serviceFor, $actor, 'service_draft', 'Service traffic #' . $id . ' · BID ' . $bid
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        )) || $wpdb->query('COMMIT') === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return new WP_Error('nts_storage', 'Traffic could not be stored.');
        }
        return 'NTS traffic #' . $id . ' saved for operator review.';
    }

    public static function disposition(int $id, int $actor, string $state): bool
    {
        global $wpdb;
        if (!user_can($actor, 'manage_options')) {
            return false;
        }
        $prior = ['local_delivery' => 'pending', 'delivered' => 'local_delivery', 'undeliverable' => 'local_delivery'];
        if (!isset($prior[$state])) {
            return false;
        }
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $queue = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->query($wpdb->prepare(
            "UPDATE %i t SET state=%s,recipient_user_id=%d,processed_at=%s
             WHERE id=%d AND message_type='T' AND state=%s
             AND NOT EXISTS (SELECT 1 FROM %i q WHERE q.bid_key=t.bid_key AND q.message_type='T')",
            $traffic, $state, $actor, current_time('mysql', true), $id, $prior[$state], $queue
        )) === 1;
    }

    public static function release(int $id): bool
    {
        global $wpdb;
        $traffic = CM_FIDO_Packet_Bulletins::deferred_table();
        $queue = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id=%d AND message_type='T' AND state='pending' FOR UPDATE", $traffic, $id
        ));
        $settings = get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $local = strtoupper((string) (($settings['bbs_appl_call'] ?? '') ?: ($settings['nodecall'] ?? '')));
        $record = $row ? self::relayRecord($row, $local) : null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if (!$record || $wpdb->insert($queue, $record) !== 1
            || !self::refreshRoute((object) ($record + ['id' => (int) $wpdb->insert_id]), CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes())
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            || $wpdb->query('COMMIT') === false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            return false;
        }
        return true;
    }

    public static function radiogram(string $raw): string
    {
        if (preg_match('/\AMID:/i', $raw)) {
            if (!preg_match('/(?:\r\n|\n){2}/', $raw, $separator, PREG_OFFSET_CAPTURE)) {
                return '';
            }
            $raw = substr($raw, $separator[0][1] + strlen($separator[0][0]));
        }
        return $raw;
    }

    public static function precedence(string $raw): int
    {
        $lines = preg_split('/\r\n|\r|\n/', self::radiogram($raw)) ?: [];
        foreach ($lines as $line) {
            if (trim($line) === '' || stripos($line, 'R:') === 0) {
                continue;
            }
            if (!preg_match('/^(?:SVC +)?[1-9][0-9]* +(EMERGENCY|P|W|C|R)(?: +|$)/i', $line, $match)) {
                return 0;
            }
            return ['EMERGENCY' => 5, 'P' => 4, 'W' => 3, 'C' => 2, 'R' => 1][strtoupper($match[1])];
        }
        return 0;
    }

    public static function relayRecord(object $row, string $local): ?array
    {
        $bid = (string) $row->bid_key;
        $fromAddress = strtoupper((string) $row->from_field);
        $from = explode('@', $fromAddress, 2)[0];
        $to = strtoupper(explode('@', (string) $row->to_field, 2)[0]);
        $at = strtoupper((string) $row->at_route);
        $subject = (string) $row->subject;
        if (!preg_match('/^[A-Z0-9]+(?:-[0-9]+)?$/D', $local)
            || !preg_match('/^[A-Z0-9_-]{1,12}$/iD', $bid)
            || !preg_match('/^[A-Z0-9-]{1,12}(?:@[A-Z0-9.-]{1,64})?$/D', $fromAddress)
            || !preg_match('/^[A-Z0-9]{1,12}$/D', $to)
            || !preg_match('/^[A-Z0-9.-]{1,40}$/D', $at)
            || $subject === '' || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
            return null;
        }

        $body = self::radiogram((string) $row->raw_message);
        // The radiogram remains byte-for-byte intact after the added hop.
        if ($body === '' || self::visited($body, $local)) {
            return null;
        }
        $now = current_time('mysql', true);
        $body = 'R:' . gmdate('ymd/Hi') . 'Z @:' . $local . ' $:' . $bid . "\r\n" . $body;
        $history = str_replace("\r", "\n", $body) . "\nR: @:" . (string) $row->source_map_peer;
        $headers = implode("\r\n", [
            'MID: ' . $bid, 'Date: ' . gmdate('Y/m/d H:i', strtotime($row->received_at . ' UTC') ?: time()),
            'Type: Traffic', 'From: ' . $fromAddress, 'To: ' . $to . '@' . $at,
            'Subject: ' . $subject, 'Mbo: ' . $local,
            'Content-Type: text/plain', 'Content-Transfer-Encoding: 8bit', 'Body: ' . strlen($body),
        ]);
        return [
            'bid_key' => $bid, 'message_type' => 'T', 'from_user_id' => 0,
            'from_callsign' => $from, 'to_callsign' => $to, 'route_target' => $at, 'authored_route' => $at,
            'route_lines' => $history, 'subject' => $subject, 'raw_headers' => $headers,
            'raw_message' => $headers . "\r\n\r\n" . $body,
            'state' => 'awaiting_route', 'last_error' => '', 'created_at' => $now, 'updated_at' => $now,
        ];
    }

    public static function refreshRoute(object $row, array $routes): bool
    {
        global $wpdb;
        $route = self::route($row->to_callsign, $row->route_target, $row->route_lines, $routes);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), [
            'route_peer' => $route ? strtoupper($route['callsign']) : '',
            'state' => $route ? 'ready_route' : 'awaiting_route',
            'state_detail' => $route ? (!empty($route['nts_pickup_only']) ? 'nts_pickup' : 'nts_push') : 'nts_no_route',
            'updated_at' => current_time('mysql', true),
        ], ['id' => (int) $row->id, 'state' => $row->state]) !== false;
    }

    public static function adminAction(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_nts_action');
        $id = absint($_POST['id'] ?? 0);
        $operation = sanitize_key(wp_unslash($_POST['operation'] ?? 'relay'));
        if (in_array($operation, ['originate', 'service_draft'], true)) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- originate validates the routing address and formats the radiogram for transmission.
            $result = self::originate(get_current_user_id(), trim(is_string($_POST['address'] ?? null) ? wp_unslash($_POST['address']) : ''),
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- originate validates the routing address and formats the radiogram for transmission.
                trim(is_string($_POST['subject'] ?? null) ? wp_unslash($_POST['subject']) : ''), (is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : ''), $operation === 'service_draft' ? $id : 0);
            if (is_wp_error($result)) {
                wp_die(esc_html($result->get_error_message()), '', ['response' => 400, 'back_link' => true]);
            }
            $ok = true;
        } elseif (in_array($operation, ['handoff', 'cancel', 'attempt', 'filing', 'service_sent', 'delivered', 'undeliverable'], true)) {
            $fields = [];
            foreach (['occurred', 'note', 'station', 'mode', 'net'] as $field) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The operations handler validates each field according to its type.
                $fields[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? wp_unslash($_POST[$field]) : '';
            }
            $ok = CM_FIDO_Packet_NTS_Operations::save($id, get_current_user_id(), $operation, $fields);
        } else {
            $ok = $operation === 'relay' ? self::release($id) : self::disposition($id, get_current_user_id(), $operation);
        }
        wp_safe_redirect(add_query_arg(['page' => 'cm-fido-nts', 'traffic' => $id, 'queued' => (int) $ok], admin_url('admin.php')));
        exit;
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects the read-only traffic view or its status notice.
        $id = absint($_GET['traffic'] ?? 0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects the read-only traffic view or its status notice.
        $filterAlerts = !$id && !empty($_GET['attention']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects the read-only traffic view or its status notice.
        $page = $id ? 0 : min(1000000, absint($_GET['nts_page'] ?? 0));
        echo '<div class="wrap"><h1>NTS Traffic</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects the read-only traffic view or its status notice.
        if (isset($_GET['queued'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This URL parameter only selects the read-only traffic view or its status notice.
            echo '<p>' . (absint($_GET['queued']) ? 'Traffic updated.' : 'Could not update this traffic. Check the routing address, message, and current state.') . '</p>';
        }
        if (!$id) {
            echo '<details><summary>Enter a radiogram for review</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('cm_fido_nts_action');
            echo '<input type="hidden" name="action" value="cm_fido_nts_action"><input type="hidden" name="operation" value="originate">';
            echo '<p><label>Postal-code@NTS-route <input name="address" required></label></p>';
            echo '<p><label>Digital subject <input name="subject" maxlength="30" required></label></p>';
            echo '<p><label>Complete radiogram<br><textarea name="body" rows="12" cols="72" required></textarea></label></p>';
            submit_button('Save for review');
            echo '</form></details>';
        }
        $rows = self::rows($id, $filterAlerts, $page * 100);
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=cm-fido-nts')) . '">All NTS traffic</a> · ';
        echo '<a href="' . esc_url(admin_url('admin.php?page=cm-fido-nts&attention=1')) . '">Active alerts</a></p>';
        if (!$rows) {
            echo '<p>No traffic records in this view.</p>';
        }
        foreach ($rows as $row) {
            $url = add_query_arg(['page' => 'cm-fido-nts', 'traffic' => (int) $row->id], admin_url('admin.php'));
            echo '<p><a href="' . esc_url($url) . '">' . esc_html('#' . $row->id . ' ' . $row->subject) . '</a> ';
            $precedence = self::precedence((string) $row->raw_message);
            $outcome = $row->relay_state === 'sent'
                ? ($row->relay_detail === 'remote_duplicate' ? 'peer reported duplicate BID' : 'relayed to ' . $row->route_peer)
                : ($row->state === 'relayed_net' ? 'relayed on an alternate net' : ($row->relay_state ?? $row->state));
            $label = [0 => 'Precedence unverified', 1 => 'Routine', 2 => 'Certified', 3 => 'Welfare', 4 => 'Priority', 5 => 'Emergency'][$precedence];
            $destination = explode('@', $row->to_field, 2)[0] . '@' . $row->at_route;
            $attention = in_array($precedence, [4, 5], true) && $row->relay_state !== 'sent'
                && !in_array($row->state, ['delivered', 'undeliverable', 'relayed_net', 'cancelled'], true);
            echo esc_html($destination . ' — ' . $label . ' — ' . $outcome);
            if ($attention) {
                echo ' <strong>Operator attention</strong>';
            }
            echo '</p>';
            if ($id) {
                echo '<p>' . esc_html('Received UTC ' . $row->received_at . ' · BID ' . $row->bid_key) . '</p>';
                if ($row->processed_at && $row->recipient_user_id) {
                    echo '<p>' . esc_html('Last disposition UTC ' . $row->processed_at . ' · WordPress user #' . $row->recipient_user_id) . '</p>';
                }
                echo '<pre style="white-space:pre-wrap">' . esc_html((string) $row->raw_message) . '</pre>';
                $actions = $row->relay_state !== null ? [] : match ($row->state) {
                    'pending' => ['relay' => 'Queue for relay', 'local_delivery' => 'Accept for local delivery'],
                    default => [],
                };
                if ($actions) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                    wp_nonce_field('cm_fido_nts_action');
                    echo '<input type="hidden" name="action" value="cm_fido_nts_action"><input type="hidden" name="id" value="' . (int) $row->id . '">';
                    foreach ($actions as $operation => $label) {
                        echo '<button class="button" name="operation" value="' . esc_attr($operation) . '">' . esc_html($label) . '</button> ';
                    }
                    echo '</form>';
                }
                CM_FIDO_Packet_NTS_Operations::render($row);
            }
        }
        if (!$id) {
            $paging = ['page' => 'cm-fido-nts', 'attention' => (int) $filterAlerts];
            if ($page > 0) {
                echo '<a href="' . esc_url(add_query_arg($paging + ['nts_page' => $page - 1], admin_url('admin.php'))) . '">Newer records</a> ';
            }
            if (count($rows) === 100) {
                echo '<a href="' . esc_url(add_query_arg($paging + ['nts_page' => $page + 1], admin_url('admin.php'))) . '">Older records</a>';
            }
        }
        echo '</div>';
    }
}
