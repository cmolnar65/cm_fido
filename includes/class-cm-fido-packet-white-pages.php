<?php

defined('ABSPATH') || exit;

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
        if (get_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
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
        ) ENGINE=InnoDB {$collation};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            update_option(self::DB_OPTION, self::DB_VERSION, false);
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
                $current = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE callsign=%s FOR UPDATE", $call), ARRAY_A);
                if ($wpdb->last_error !== '') {
                    throw new RuntimeException('White Pages lookup failed.');
                }
                $changes = self::merge($current, $record, $peer, $bid);
                if ($changes) {
                    $result = $current === null
                        ? $wpdb->insert($table, $changes)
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

    public static function search_ajax(): void
    {
        check_ajax_referer('cm_fido_packet_white_pages');
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        $sender = CM_FIDO_Packet_Users::approved_sender_for_user(get_current_user_id());
        if (!is_array($settings) || empty($settings['enable_packet_mail']) || !$sender || empty($sender['profile']->permit_email)) {
            wp_send_json_error(null, 403);
        }
        $query = isset($_POST['callsign']) && is_string($_POST['callsign']) ? strtoupper(trim(wp_unslash($_POST['callsign']))) : '';
        if (!preg_match('/^[A-Z0-9]{1,6}$/D', $query)) {
            wp_send_json_error(null, 400);
        }
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT callsign,home_bbs FROM {$table} WHERE callsign LIKE %s ORDER BY (callsign=%s) DESC,callsign LIMIT 20",
            $wpdb->esc_like($query) . '%', $query
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            wp_send_json_error(null, 503);
        }
        wp_send_json_success($rows ?: []);
    }
}
