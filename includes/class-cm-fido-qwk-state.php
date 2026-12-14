<?php
/** Shared caller and conference state for offline QWK/REP mail. */

defined('ABSPATH') || exit;

final class CM_FIDO_QWK_State
{
    private const VERSION_OPTION = 'cm_fido_qwk_state_version';
    private const MAX_CONFERENCE = 65535;
    private const MAX_PACKET_BYTES = 4194304;
    private const MAX_PACKET_MESSAGES = 3000;

    public static function init(): void
    {
        add_action('init', [self::class, 'maybe_install'], 5);
    }

    private static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_qwk_' . $name;
    }

    public static function maybe_install(): void
    {
        if (get_option(self::VERSION_OPTION) === '1') {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $conferences = self::table('conferences');
        $scans = self::table('scans');
        $delivered = self::table('delivered');
        $packets = self::table('packets');
        dbDelta("CREATE TABLE {$conferences} (
            conference_no bigint unsigned NOT NULL AUTO_INCREMENT,
            network varchar(8) NOT NULL,
            area_id bigint unsigned NOT NULL,
            PRIMARY KEY  (conference_no),
            UNIQUE KEY source_area (network,area_id)
        ) {$collate};");
        dbDelta("CREATE TABLE {$scans} (
            caller_key varchar(32) NOT NULL,
            scan_mode varchar(8) NOT NULL,
            selected longtext NOT NULL,
            PRIMARY KEY  (caller_key)
        ) {$collate};");
        dbDelta("CREATE TABLE {$delivered} (
            caller_key varchar(32) NOT NULL,
            conference_no bigint unsigned NOT NULL,
            message_id bigint unsigned NOT NULL,
            PRIMARY KEY  (caller_key,conference_no,message_id)
        ) {$collate};");
        dbDelta("CREATE TABLE {$packets} (
            caller_key varchar(32) NOT NULL,
            token char(64) NOT NULL,
            manifest longtext NOT NULL,
            archive longblob NOT NULL,
            acknowledged tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (caller_key)
        ) {$collate};");

        foreach ([$conferences, $scans, $delivered, $packets] as $table) {
            if ($wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table)) === false) {
                return;
            }
        }
        if (self::register_area('packet') && self::register_area('echo')) {
            update_option(self::VERSION_OPTION, '1', false);
        }
    }

    private static function area_table(string $network): ?string
    {
        return match ($network) {
            'packet' => CM_FIDO_Packet_Bulletins::areas_table(),
            'echo' => CM_FIDO_EchoMail::areas_table(),
            default => null,
        };
    }

    /** Allocate once per area row, including disabled areas. Removed mappings are retained. */
    public static function register_area(string $network, int $areaId = 0): bool
    {
        global $wpdb;
        $areas = self::area_table($network);
        if ($areas === null || $areaId < 0) {
            return false;
        }
        $registry = self::table('conferences');
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (network,area_id)
             SELECT %s,a.id FROM %i a LEFT JOIN %i c ON c.network=%s AND c.area_id=a.id
             WHERE c.conference_no IS NULL AND (%d=0 OR a.id=%d)
             ORDER BY a.id ON DUPLICATE KEY UPDATE area_id=VALUES(area_id)',
            $registry, $network, $areas, $registry, $network, $areaId, $areaId
        )) !== false;
    }

    /**
     * Use IDs supplied by the authenticated session. Pending callers may scan
     * public conferences, but may not submit REP posts.
     */
    public static function caller(int $userId, int $packetId = 0): ?array
    {
        if (($userId <= 0 && $packetId <= 0) || $userId < 0 || $packetId < 0) {
            return null;
        }
        $identity = $packetId > 0 ? CM_FIDO_BPQ_Import::identity_by_id($packetId)
            : CM_FIDO_Terminal_Callers::forWordPress($userId);
        if ($packetId > 0 && (!$identity || ($userId > 0 && (int) $identity->wordpress_user_id !== $userId))) {
            return null;
        }
        if ($identity) {
            $userId = (int) $identity->wordpress_user_id;
            $managed = $identity->caller_state !== '';
            if ($managed ? !CM_FIDO_Terminal_Callers::active($identity)
                : (empty($identity->approved) || ((int) $identity->source_flags & 1) !== 0)) {
                return null;
            }
            $packetId = (int) $identity->id;
        }
        if ($userId > 0 && !user_can($userId, 'read')) {
            return null;
        }
        // Native and legacy terminal accounts keep their key when linked.
        $packetKey = $identity && (!empty($identity->caller_login) || $userId === 0 || $identity->caller_state === '');
        return [
            'key' => $packetKey ? 'packet:' . $packetId : 'wp:' . $userId,
            'user_id' => $userId,
            'packet_id' => $packetId,
            'verified' => CM_FIDO_Terminal_Callers::verified($userId, $packetId),
        ];
    }

    /** Current readable public conferences, keyed by their on-wire number. */
    private static function conferences(): ?array
    {
        global $wpdb;
        $result = [];
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
        foreach (['packet', 'echo'] as $network) {
            if ($network === 'packet' && empty($settings['enable_packet_mail'])) {
                continue;
            }
            if (!self::register_area($network)) {
                return null;
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT c.conference_no,c.network,a.id AS area_id,a.area_tag,a.display_name
                 FROM %i c JOIN %i a ON a.id=c.area_id
                 WHERE c.network=%s AND a.enabled=1 AND c.conference_no BETWEEN 1 AND %d
                 ORDER BY c.conference_no',
                self::table('conferences'), self::area_table($network), $network, self::MAX_CONFERENCE
            ));
            if ($wpdb->last_error !== '') {
                return null;
            }
            foreach ((array) $rows as $row) {
                $result[(int) $row->conference_no] = $row;
            }
        }
        ksort($result);
        return $result;
    }

    public static function scan(int $userId, int $packetId = 0): ?array
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller) {
            return null;
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT scan_mode,selected FROM %i WHERE caller_key=%s', self::table('scans'), $caller['key']
        ));
        $mode = $row->scan_mode ?? 'all';
        $selected = (array) json_decode($row->selected ?? '[]', true);
        $available = self::conferences();
        if ($available === null) {
            return null;
        }
        return [
            'mode' => $mode, 'selected' => $selected, 'available' => $available,
            'conferences' => $mode === 'all' ? $available : array_intersect_key($available, array_flip($selected)),
        ];
    }

    public static function save_scan(int $userId, int $packetId, string $mode, array $selected): bool
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller || !in_array($mode, ['all', 'selected'], true)) {
            return false;
        }
        $available = self::conferences();
        if ($available === null) {
            return false;
        }
        $numbers = [];
        foreach ($selected as $number) {
            if (!is_int($number) || !isset($available[$number])) {
                return false;
            }
            $numbers[$number] = $number;
        }
        sort($numbers);
        global $wpdb;
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (caller_key,scan_mode,selected) VALUES (%s,%s,%s)
             ON DUPLICATE KEY UPDATE scan_mode=VALUES(scan_mode),selected=VALUES(selected)',
            self::table('scans'), $caller['key'], $mode, wp_json_encode($numbers)
        )) !== false;
    }

    /** Exact receipts preserve late-approved posts even if lower numbers were skipped. */
    public static function delivered_ids(int $userId, int $packetId, int $conference, array $ids): array
    {
        $caller = self::caller($userId, $packetId);
        $ids = array_values(array_unique(array_filter($ids, static fn($id) => is_int($id) && $id > 0)));
        if (!$caller || !$ids || count($ids) > self::MAX_PACKET_MESSAGES) {
            return [];
        }
        global $wpdb;
        $slots = implode(',', array_fill(0, count($ids), '%d'));
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT message_id FROM %i WHERE caller_key=%s AND conference_no=%d AND message_id IN ({$slots})",
            self::table('delivered'), $caller['key'], $conference, ...$ids
        )));
    }

    /** Stage a future export; only one unacknowledged archive may exist per caller. */
    public static function stage_packet(int $userId, int $packetId, string $archive, array $manifest): ?string
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller || $archive === '' || strlen($archive) > self::MAX_PACKET_BYTES || !$manifest) {
            return null;
        }
        $scan = self::scan($userId, $packetId);
        if ($scan === null) {
            return null;
        }
        $count = 0;
        foreach ($manifest as $conference => $ids) {
            if (!isset($scan['conferences'][$conference]) || !is_array($ids) || !$ids) {
                return null;
            }
            $count += count($ids);
            if ($count > self::MAX_PACKET_MESSAGES) {
                return null;
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    return null;
                }
            }
        }
        global $wpdb;
        $token = bin2hex(random_bytes(32));
        // Hex encoding gives wpdb ASCII input for the binary archive column.
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (caller_key,token,manifest,archive,acknowledged)
             VALUES (%s,%s,%s,UNHEX(%s),0) ON DUPLICATE KEY UPDATE
             token=IF(acknowledged,VALUES(token),token),manifest=IF(acknowledged,VALUES(manifest),manifest),
             archive=IF(acknowledged,VALUES(archive),archive),acknowledged=0',
            self::table('packets'), $caller['key'], $token, wp_json_encode($manifest), bin2hex($archive)
        ));
        if ($result === false) {
            return null;
        }
        $stored = $wpdb->get_var($wpdb->prepare(
            'SELECT token FROM %i WHERE caller_key=%s', self::table('packets'), $caller['key']
        ));
        return $stored === $token ? $token : null;
    }

    /** Fetch the retained archive only while the caller can still read every included area. */
    public static function retained_packet(int $userId, int $packetId = 0): ?array
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller) {
            return null;
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT token,manifest,archive,acknowledged FROM %i WHERE caller_key=%s', self::table('packets'), $caller['key']
        ));
        $manifest = $row ? json_decode($row->manifest, true) : null;
        $available = $row ? self::conferences() : null;
        if ($available === null) {
            return null;
        }
        if (!is_array($manifest) || !$manifest || array_diff_key($manifest, $available)) {
            if ($row) {
                // A disabled or removed area invalidates the archive, regardless of scan preference.
                $wpdb->delete(self::table('packets'), ['caller_key' => $caller['key'], 'token' => $row->token]);
            }
            return null;
        }
        return ['token' => $row->token, 'archive' => $row->archive, 'acknowledged' => (bool) $row->acknowledged];
    }

    /** Advance only after successful transfer, independently of web/terminal read marks. */
    public static function acknowledge_packet(int $userId, int $packetId, string $token): bool
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }
        global $wpdb;
        $packets = self::table('packets');
        $available = self::conferences();
        if ($available === null || $wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $committed = false;
        try {
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT manifest,acknowledged FROM %i WHERE caller_key=%s AND token=%s FOR UPDATE',
                $packets, $caller['key'], $token
            ));
            $manifest = $row ? json_decode($row->manifest, true) : null;
            if (!is_array($manifest) || !$manifest || array_diff_key($manifest, $available)) {
                return false;
            }
            if (!$row->acknowledged) {
                $values = [];
                $args = [self::table('delivered')];
                foreach ($manifest as $conference => $ids) {
                    foreach ($ids as $id) {
                        $values[] = '(%s,%d,%d)';
                        array_push($args, $caller['key'], $conference, $id);
                    }
                }
                $slots = implode(',', $values);
                if (!$values || $wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (caller_key,conference_no,message_id) VALUES {$slots}
                     ON DUPLICATE KEY UPDATE message_id=VALUES(message_id)", $args
                )) === false || $wpdb->update($packets, ['acknowledged' => 1],
                    ['caller_key' => $caller['key'], 'token' => $token]) !== 1) {
                    return false;
                }
            }
            $committed = $wpdb->query('COMMIT') !== false;
            return $committed;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }
}
