<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_Packet_White_Pages
{
    private const DB_VERSION = '1';
    private const DB_OPTION = 'cm_fido_packet_white_pages_db_version';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_white_pages';
    }

    public static function install(): void
    {
        if (CM_FIDO_Schema::current(self::DB_OPTION, self::DB_VERSION)) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            callsign varchar(6) NOT NULL,
            home_bbs varchar(40) NOT NULL,
            update_date date NOT NULL,
            update_type char(1) NOT NULL,
            postal_code varchar(8) NOT NULL DEFAULT '',
            name varchar(48) NOT NULL DEFAULT '',
            qth varchar(120) NOT NULL DEFAULT '',
            source_peer varchar(16) NOT NULL,
            source_bid varchar(64) NOT NULL,
            candidate_home_bbs varchar(40) NOT NULL DEFAULT '',
            candidate_date date DEFAULT NULL,
            candidate_type char(1) NOT NULL DEFAULT '',
            candidate_peer varchar(16) NOT NULL DEFAULT '',
            candidate_bid varchar(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (callsign)
        ) ENGINE=InnoDB {$collation};", self::DB_OPTION, self::DB_VERSION)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            CM_FIDO_Schema::mark(self::DB_OPTION, self::DB_VERSION);
        }
    }

    /** Parse a complete record independently. Missing optional values are empty strings. */
    public static function parse_record(string $line): ?array
    {
        $line = trim($line);
        if (strlen($line) > 128 || preg_match('//u', $line) !== 1
            || !preg_match('/^On[ \t]+(\d{2})(\d{2})(\d{2})[ \t]+([A-Z0-9]{3,6})(?:\/([A-Z]))?[ \t]+@[ \t]+(#?[A-Z0-9]{1,6}(?:-[0-9]{1,2})?(?:\.#?[A-Z0-9-]+)*)[ \t]+zip[ \t]+([^\s]{1,8})[ \t]+([^\s]{1,12})[ \t]+(.{1,30})$/iuD', $line, $m)
            || strlen($m[6]) > 40 || !checkdate((int) $m[2], (int) $m[3], 2000 + (int) $m[1])
            || !preg_match('/[A-Z]/i', $m[4]) || !preg_match('/[0-9]/', $m[4])
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $line)) {
            return null;
        }
        return [
            'callsign' => strtoupper($m[4]),
            'home_bbs' => strtoupper($m[6]),
            'update_date' => '20' . $m[1] . '-' . $m[2] . '-' . $m[3],
            'update_type' => strtoupper($m[5] ?: 'G'),
            'postal_code' => $m[7] === '?' ? '' : strtoupper($m[7]),
            'name' => $m[8] === '?' ? '' : $m[8],
            'qth' => trim($m[9]) === '?' ? '' : trim($m[9]),
        ];
    }

    /** Apply records within the receiver's existing BID transaction. */
    public static function apply_message(string $body, string $peer, string $bid): array
    {
        global $wpdb;
        $table = self::table();
        $records = [];
        $malformed = 0;
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (!preg_match('/^[ \t]*On[ \t]/i', $line)) {
                continue;
            }
            $record = self::parse_record($line);
            if ($record === null) {
                $malformed++;
            } else {
                $records[$record['callsign']][] = $record;
            }
        }

        // All importers take row locks in the same callsign order.
        ksort($records);
        $accepted = 0;
        foreach ($records as $call => $entries) {
            foreach ($entries as $record) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $current = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE callsign=%s FOR UPDATE", $table, $call), ARRAY_A);
                if ($wpdb->last_error !== '') {
                    throw new RuntimeException('White Pages lookup failed.');
                }
                $changes = self::merge($current, $record, $peer, $bid);
                if ($changes) {
                    $result = $current === null
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                        ? $wpdb->insert($table, $changes)
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                        : $wpdb->update($table, $changes, ['callsign' => $call]);
                    if ($result === false) {
                        throw new RuntimeException('White Pages write failed.');
                    }
                }
                $accepted++;
            }
        }
        return ['valid' => $accepted, 'malformed' => $malformed];
    }

    /** Return only the fields that should be written for this update. */
    public static function merge(?array $current, array $record, string $peer, string $bid): array
    {
        if ($current === null) {
            return $record + ['source_peer' => $peer, 'source_bid' => $bid];
        }
        $date = $record['update_date'];
        if ($date <= $current['update_date']) {
            return [];
        }
        if ($record['update_type'] !== 'U') {
            if ($record['home_bbs'] === $current['home_bbs'] || $date <= ($current['candidate_date'] ?? '')) {
                return [];
            }
            return [
                'candidate_home_bbs' => $record['home_bbs'],
                'candidate_date' => $date,
                'candidate_type' => $record['update_type'],
                'candidate_peer' => $peer,
                'candidate_bid' => $bid,
            ];
        }
        unset($record['callsign']);
        foreach (['postal_code', 'name', 'qth'] as $optional) {
            if ($record[$optional] === '') {
                unset($record[$optional]);
            }
        }
        $changes = $record + ['source_peer' => $peer, 'source_bid' => $bid];
        if ($date >= ($current['candidate_date'] ?? '')) {
            $changes += ['candidate_home_bbs' => '', 'candidate_date' => null, 'candidate_type' => '', 'candidate_peer' => '', 'candidate_bid' => ''];
        }
        return $changes;
    }

    public static function render_directory(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
        $query = isset($_GET['wp_search']) && is_string($_GET['wp_search'])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
            ? sanitize_text_field(wp_unslash($_GET['wp_search'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
        $page = isset($_GET['wp_page']) && is_scalar($_GET['wp_page']) ? max(1, absint($_GET['wp_page'])) : 1;
        $page = min($page, intdiv(PHP_INT_MAX, 50));
        $url = CM_FIDO_BBS_URL::url('packet/white-pages/');
        $table = self::table();
        $offset = ($page - 1) * 50;
        $search = '%' . $wpdb->esc_like($query) . '%';
        $rows = $query === ''
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            ? $wpdb->get_results($wpdb->prepare("SELECT callsign,name,home_bbs FROM %i ORDER BY callsign LIMIT 51 OFFSET %d", $table, $offset), ARRAY_A)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            : $wpdb->get_results($wpdb->prepare(
                "SELECT callsign,name,home_bbs FROM %i WHERE callsign LIKE %s OR name LIKE %s OR home_bbs LIKE %s ORDER BY callsign LIMIT 51 OFFSET %d",
                $table, $search, $search, $search, $offset
            ), ARRAY_A);

        echo '<main class="cm-fido-packet-home cm-fido-packet-white-pages">';
        echo wp_kses_post(CM_FIDO_Menu_Standard::back('utilities'));
        echo '<h1 class="cm-fido-packet-node-heading">' . esc_html__('White Pages', 'anything-goes-bbs') . '</h1>';
        echo '<form action="' . esc_url($url) . '" method="get">';
        echo '<label for="cm-fido-wp-search">' . esc_html__('Callsign, name, or Home BBS', 'anything-goes-bbs') . '</label> ';
        echo '<input type="search" id="cm-fido-wp-search" name="wp_search" maxlength="128" value="' . esc_attr($query) . '" /> ';
        echo '<button type="submit">' . esc_html__('Search', 'anything-goes-bbs') . '</button>';
        if ($query !== '') {
            echo ' <a href="' . esc_url($url) . '">' . esc_html__('Clear search', 'anything-goes-bbs') . '</a>';
        }
        echo '</form>';

        if ($wpdb->last_error !== '') {
            echo '<p role="status">' . esc_html__('The White Pages directory is temporarily unavailable.', 'anything-goes-bbs') . '</p>';
        } elseif (!$rows) {
            $notice = $query !== '' ? __('No matching White Pages entries.', 'anything-goes-bbs')
                : ($page > 1 ? __('No entries on this page.', 'anything-goes-bbs') : __('No White Pages entries have been received yet.', 'anything-goes-bbs'));
            echo '<p role="status">' . esc_html($notice) . '</p>';
        } else {
            echo '<div class="cm-fido-packet-node-neighbours-wrap"><table class="cm-fido-packet-node-neighbours"><thead><tr>';
            foreach ([__('Callsign', 'anything-goes-bbs'), __('Name', 'anything-goes-bbs'), __('Home BBS', 'anything-goes-bbs')] as $label) {
                echo '<th scope="col">' . esc_html($label) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, 50) as $row) {
                echo '<tr><th scope="row">' . esc_html($row['callsign']) . '</th><td>'
                    . esc_html($row['name'] !== '' ? $row['name'] : '—') . '</td><td>' . esc_html($row['home_bbs']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($page > 1 || count((array) $rows) > 50) {
            $args = $query === '' ? [] : ['wp_search' => $query];
            echo '<nav class="cm-fido-packet-node-sort" aria-label="' . esc_attr__('White Pages pagination', 'anything-goes-bbs') . '">';
            if ($page > 1) {
                echo '<a class="cm-fido-packet-node-sort-button" href="' . esc_url(add_query_arg($args + ['wp_page' => $page - 1], $url)) . '">' . esc_html__('Previous', 'anything-goes-bbs') . '</a>';
            }
            if (count((array) $rows) > 50) {
                echo '<a class="cm-fido-packet-node-sort-button" href="' . esc_url(add_query_arg($args + ['wp_page' => $page + 1], $url)) . '">' . esc_html__('Next', 'anything-goes-bbs') . '</a>';
            }
            echo '</nav>';
        }
        echo '<a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_Menu_Standard::url('utilities')) . '">← ' . esc_html__('Utilities', 'anything-goes-bbs') . '</a></main>';
    }

    public static function home_bbs_for_callsign(string $callsign): string
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $route = strtoupper(trim((string) $wpdb->get_var($wpdb->prepare(
            "SELECT home_bbs FROM %i WHERE callsign=%s LIMIT 1",
            $table, $callsign
        ))));
        return strlen($route) <= 128 && preg_match('/^[A-Z0-9#-]+(?:\.[A-Z0-9#-]+)*$/D', $route) ? $route : '';
    }

    /** Search the fields shown in the White Pages directory for a packet terminal. */
    public static function terminal_lookup(string $query): ?array
    {
        global $wpdb;
        $table = self::table();
        $match = '%' . $wpdb->esc_like($query) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT callsign,name,home_bbs FROM %i
             WHERE callsign LIKE %s OR name LIKE %s
             ORDER BY (callsign = %s) DESC, callsign LIMIT 51",
            $table, $match, $match, $query
        ), ARRAY_A);
        return $wpdb->last_error === '' ? ($rows ?: []) : null;
    }

    public static function search_ajax(): void
    {
        check_ajax_referer('cm_fido_packet_white_pages');
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        $sender = CM_FIDO_Packet_Users::approved_sender_for_user(get_current_user_id());
        if (!is_array($settings) || empty($settings['enable_packet_mail']) || !$sender || empty($sender['profile']->permit_email)) {
            wp_send_json_error(null, 403);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
        $query = isset($_POST['callsign']) && is_string($_POST['callsign']) ? strtoupper(trim(wp_unslash($_POST['callsign']))) : '';
        if (!preg_match('/^[A-Z0-9]{1,6}$/D', $query)) {
            wp_send_json_error(null, 400);
        }
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT callsign,home_bbs FROM %i WHERE callsign LIKE %s ORDER BY (callsign=%s) DESC,callsign LIMIT 20",
            $table, $wpdb->esc_like($query) . '%', $query
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            wp_send_json_error(null, 503);
        }
        wp_send_json_success($rows ?: []);
    }
}
