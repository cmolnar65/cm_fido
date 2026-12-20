<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** Batch authoritative local White Pages records and relay received Personal updates. */
final class CM_FIDO_Packet_WP_Outbound
{
    public const PUBLISH = 'SYSTEM-WP:';
    public const TRANSIT = 'SYSTEM-WP-TRANSIT';

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_wp_published';
    }

    private static function install(): void
    {
        $option = 'cm_fido_wp_published_schema';
        if (CM_FIDO_Schema::current($option, '1')) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            peer varchar(16) NOT NULL,
            destination varchar(40) NOT NULL,
            callsign varchar(6) NOT NULL,
            home_bbs varchar(40) NOT NULL,
            published_on date NOT NULL,
            PRIMARY KEY  (peer,destination,callsign)
        ) ENGINE=InnoDB {$collate};", $option, '1')) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            CM_FIDO_Schema::mark($option, '1');
        }
    }

    public static function destination(string $value): string
    {
        $route = str_starts_with($value, 'WP@') ? substr($value, 3) : '';
        return strlen($route) <= 40 && preg_match('/^[A-Z0-9]{1,6}(?:-\d{1,2})?(?:\.#?[A-Z0-9-]+)*$/D', $route) ? $route : '';
    }

    public static function callsigns(string $value): ?array
    {
        $calls = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        if (count($calls) > 100) {
            return null;
        }
        foreach ($calls as $call) {
            if (!preg_match('/^(?=[A-Z0-9]*[0-9])(?=[A-Z0-9]*[A-Z])[A-Z0-9]{3,6}$/D', $call)) {
                return null;
            }
        }
        return array_values(array_unique($calls));
    }

    public static function is_publish(string $tag): bool
    {
        return str_starts_with($tag, self::PUBLISH);
    }

    private static function local_calls(): array
    {
        $settings = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $node = strtoupper(trim((string) ($settings['nodecall'] ?? '')));
        $bbs = strtoupper(trim((string) ($settings['bbs_appl_call'] ?? '')));
        return array_filter([explode('-', $node, 2)[0], $node, $bbs]);
    }

    public static function is_local(string $route): bool
    {
        return $route === '' || in_array(explode('.', $route, 2)[0], self::local_calls(), true);
    }

    public static function publication_peer(string $tag, string $destination, array $routes): string
    {
        $peer = substr($tag, strlen(self::PUBLISH));
        if ($peer === '' || self::is_local($destination)) {
            return '';
        }
        foreach ($routes as $route) {
            if (strtoupper((string) ($route['callsign'] ?? '')) === $peer && !empty($route['enabled'])
                && !empty($route['fbb_blocked']) && !empty($route['wp_send'])
                && self::destination((string) ($route['wp_destination'] ?? '')) === $destination) {
                return $peer;
            }
        }
        return '';
    }

    /** Daily-format records carry only an explicitly authorized callsign and Home BBS. */
    public static function record(string $date, string $call, string $home): ?string
    {
        $line = "On {$date} {$call}/U @ {$home} zip ? ? ?";
        return CM_FIDO_Packet_White_Pages::parse_record($line) === null ? null : $line;
    }

    private static function pending(array $partner): array
    {
        global $wpdb;
        $calls = self::callsigns((string) ($partner['wp_callsigns'] ?? ''));
        $destination = self::destination((string) ($partner['wp_destination'] ?? ''));
        if (!$calls || $destination === '' || self::is_local($destination)) {
            return [];
        }
        $users = $wpdb->prefix . 'cm_fido_packet_users';
        $claims = $wpdb->prefix . 'cm_fido_packet_callsigns';
        $table = self::table();
        $slots = implode(',', array_fill(0, count($calls), '%s'));
        $today = gmdate('Y-m-d');
        $previous = get_option('cm_fido_wp_published_schema') === '1';
        $join = $previous ? " LEFT JOIN %i s ON s.callsign=u.callsign AND s.peer=%s AND s.destination=%s" : '';
        $filter = $previous ? ' AND (s.callsign IS NULL OR (s.home_bbs<>UPPER(u.home_bbs) AND s.published_on<%s))' : '';
        $args = $previous
            ? array_merge([$users, $claims, $table, $partner['callsign'], $destination], $calls, [$today])
            : array_merge([$users, $claims], $calls);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Use the prepared plugin query against current database state. Generated placeholders and replacements are built from the same inputs.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated IN placeholders match the bound callsign values.
            "SELECT u.callsign,u.home_bbs FROM %i u
             INNER JOIN %i c ON c.user_id=u.user_id AND c.callsign_key=u.callsign AND c.claim_status='active'{$join}
             WHERE u.approval_status='approved' AND u.excluded=0 AND u.callsign IN ({$slots}){$filter}
             ORDER BY u.callsign", $args
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        ));
        $records = [];
        foreach ((array) $rows as $row) {
            $home = strtoupper(trim($row->home_bbs));
            $wire = self::record(gmdate('ymd'), $row->callsign, $home);
            if ($wire !== null) {
                $records[$row->callsign] = ['home' => $home, 'wire' => $wire];
            }
        }
        return $records;
    }

    public static function render_preview(array $partner): void
    {
        if (empty($partner['wp_destination'])) {
            return;
        }
        $pending = self::pending($partner);
        echo '<tr><th scope="row">' . esc_html__('White Pages preview', 'anything-goes-bbs') . '</th><td><details><summary>'
            /* translators: 1: pending record count. 2: remote node. 3: route. */
            . esc_html(sprintf(__('%1$d pending records for %2$s via %3$s (saved settings)', 'anything-goes-bbs'),
                count($pending), $partner['wp_destination'], $partner['callsign'])) . '</summary>';
        if ($pending) {
            echo '<pre>' . esc_html(implode("\n", array_column($pending, 'wire'))) . '</pre>';
        }
        echo '</details>';
        global $wpdb;
        $outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $latest = $wpdb->get_row($wpdb->prepare(
            "SELECT bid_key,state,state_detail FROM %i WHERE from_user_id=0 AND area_tag=%s AND authored_route=%s
             ORDER BY id DESC LIMIT 1", $outbox, self::PUBLISH . $partner['callsign'], self::destination($partner['wp_destination'])
        ));
        if ($latest) {
            /* translators: 1: time of the latest batch. 2: batch status. */
            echo '<p class="description">' . esc_html(sprintf(__('Latest batch %1$s · %2$s', 'anything-goes-bbs'),
                $latest->bid_key, $latest->state . ($latest->state_detail !== '' ? ' · ' . $latest->state_detail : ''))) . '</p>';
        }
        echo '</td></tr>';
    }

    public static function publish_due(array $routes): void
    {
        global $wpdb;
        $active = array_filter($routes, static fn(array $route): bool => !empty($route['enabled'])
            && !empty($route['fbb_blocked']) && !empty($route['wp_send']));
        $origin = array_values(self::local_calls())[0] ?? '';
        if (!$active || !preg_match('/^[A-Z0-9]{3,6}$/D', $origin)) {
            return;
        }
        self::install();
        if (get_option('cm_fido_wp_published_schema') !== '1') {
            return;
        }
        $lock = 'cm_wp_publish_' . substr(hash('sha256', self::table()), 0, 36);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
            return;
        }
        try {
            foreach ($active as $route) {
                $pending = self::pending($route);
                if ($pending) {
                    self::queue_batch($route, $origin, $pending);
                }
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function envelope(string $bid, string $from, string $at, string $subject, string $body): string
    {
        return implode("\r\n", [
            'MID: ' . $bid, 'TO: WP@' . $at, 'FROM: ' . $from, 'SUBJECT: ' . $subject,
            'DATE: ' . gmdate('d M y H:i:s') . ' UTC', 'TYPE: PRIVATE', 'BODY: ' . strlen($body),
        ]) . "\r\n\r\n" . $body;
    }

    private static function queue_batch(array $route, string $origin, array $pending): void
    {
        global $wpdb;
        $peer = strtoupper((string) $route['callsign']);
        $destination = self::destination($route['wp_destination']);
        $tag = self::PUBLISH . $peer;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if (self::publication_peer($tag, $destination, [$route]) === '' || $wpdb->query('START TRANSACTION') === false) {
            return;
        }
        $stamp = gmdate('Y-m-d H:i:s');
        $today = substr($stamp, 0, 10);
        $body = self::hop() . "\r\n" . implode("\r\n", array_column($pending, 'wire')) . "\r\n";
        $bid = 'WP' . strtoupper(substr(hash('sha256', $origin . random_bytes(16)), 0, 10));
        $raw = self::envelope($bid, $origin, $destination, 'WP Update', $body);
        try {
            $id = self::insert_outgoing($bid, $origin, $destination, 'WP Update', $raw, $tag, '', $peer);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $stored = $id > 0 && $wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), [
                'bid_key' => $bid, 'message_type' => 'P', 'storage_type' => 'outgoing', 'storage_id' => $id,
                'state' => 'queued', 'received_at' => $stamp, 'updated_at' => $stamp,
            ]) === 1;
            if ($stored) {
                foreach ($pending as $call => $record) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    if ($wpdb->replace(self::table(), ['peer' => $peer, 'destination' => $destination,
                        'callsign' => $call, 'home_bbs' => $record['home'], 'published_on' => $today]) === false) {
                        $stored = false;
                        break;
                    }
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if (!$stored || $wpdb->query('COMMIT') === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    private static function hop(): string
    {
        $settings = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $calls = array_values(self::local_calls());
        $origin = $calls[0] ?? '';
        $hierarchy = strtoupper(trim((string) ($settings['h_route'] ?? '')));
        $address = $origin;
        if ($hierarchy !== '' && self::destination('WP@' . $origin . '.' . $hierarchy) !== '') {
            $address .= '.' . $hierarchy;
        }
        return $address !== '' ? 'R:' . gmdate('ymd/Hi') . 'Z @:' . $address : '';
    }

    /** Called within the inbound transaction, keeping the original BID and source history. */
    public static function queue_transit(string $bid, string $from, string $destination, string $subject, string $body, string $source, string $raw = ''): int
    {
        $from = strtoupper(explode('-', explode('@', $from, 2)[0], 2)[0]);
        if (!preg_match('/^[A-Z0-9]{1,6}$/D', $from) || !preg_match('/^[!-~]{1,12}$/D', $bid)
            || self::destination('WP@' . $destination) === '' || self::is_local($destination)) {
            return 0;
        }
        preg_match_all('/^R:[^\r\n]+/im', str_replace("\r", "\n", $body), $path);
        $history = implode("\n", array_merge([$source], $path[0]));
        $hop = self::hop();
        $relayed = $hop === '' ? $body : $hop . "\r\n" . ltrim($body, "\r\n");
        if ($raw === '') {
            $subject = str_replace(["\r", "\n", "\0"], '', $subject);
            $raw = self::envelope($bid, $from, $destination, $subject, $relayed);
        } elseif ($hop !== '') {
            $parts = preg_split('/\r?\n\r?\n/', $raw, 2);
            if (count($parts) === 2) {
                $headers = preg_replace('/^BODY:[ \t]*[0-9]+(?=\r?$)/im', 'BODY: ' . strlen($relayed), $parts[0], 1);
                $raw = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $headers) . "\r\n\r\n" . $relayed;
            }
        }
        return self::insert_outgoing($bid, $from, $destination, $subject, $raw, self::TRANSIT, $history, '');
    }

    private static function insert_outgoing(string $bid, string $from, string $destination, string $subject, string $raw, string $tag, string $history, string $peer): int
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $split = explode("\r\n\r\n", $raw, 2);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert(CM_FIDO_Packet_Bulletins::outgoing_table(), [
            'bid_key' => $bid, 'message_type' => 'P', 'from_user_id' => 0, 'from_callsign' => $from,
            'to_callsign' => 'WP', 'area_tag' => $tag, 'authored_route' => $destination, 'route_target' => $destination,
            'route_peer' => $peer, 'route_lines' => $history, 'subject' => $subject, 'raw_headers' => $split[0],
            'raw_message' => $raw, 'state' => $peer !== '' ? 'ready_route' : 'awaiting_route',
            'last_error' => '', 'created_at' => $now, 'updated_at' => $now,
        ]) === 1 ? (int) $wpdb->insert_id : -1;
    }
}
