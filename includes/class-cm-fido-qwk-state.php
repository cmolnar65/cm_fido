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
        if (get_option(self::VERSION_OPTION) === '3') {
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

        $receipts = self::table('receipts');
        $tickets = self::table('tickets');
        dbDelta("CREATE TABLE {$receipts} (
            caller_key varchar(32) NOT NULL,
            fingerprint char(64) NOT NULL,
            result varchar(12) NOT NULL DEFAULT '',
            PRIMARY KEY  (caller_key,fingerprint)
        ) ENGINE=InnoDB {$collate};");
        dbDelta("CREATE TABLE {$tickets} (
            token_hash char(64) NOT NULL,
            user_id bigint unsigned NOT NULL,
            packet_id bigint unsigned NOT NULL,
            expires_at bigint unsigned NOT NULL,
            redeemed tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (token_hash),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB {$collate};");

        foreach ([$conferences, $scans, $delivered, $packets, $receipts, $tickets] as $table) {
            if ($wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table)) === false) {
                return;
            }
        }
        // Merge previously acknowledged Packet QWK bulletins into the shared read marks.
        if (!CM_FIDO_Packet_Bulletins::bulletin_reads_support_terminal() || $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (user_id,bulletin_id)
             SELECT CASE WHEN COALESCE(u.wordpress_user_id,0)>0 THEN CAST(u.wordpress_user_id AS SIGNED) ELSE -CAST(u.id AS SIGNED) END,b.id
             FROM %i d JOIN %i c ON c.conference_no=d.conference_no AND c.network='packet'
             JOIN %i u ON d.caller_key=CONCAT('packet:',u.id)
             JOIN %i b ON b.id=d.message_id AND b.area_id=c.area_id AND b.message_type='B'",
            CM_FIDO_Packet_Bulletins::bulletin_reads_table(), $delivered, $conferences,
            CM_FIDO_BPQ_Import::users_table(), CM_FIDO_Packet_Bulletins::bulletins_table()
        )) === false) {
            return;
        }
        if (self::register_area('packet') && self::register_area('echo')) {
            update_option(self::VERSION_OPTION, '3', false);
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
        $mode = $row->scan_mode ?? ($caller['user_id'] > 0 ? 'selected' : 'all');
        $selected = (array) json_decode($row->selected ?? '[]', true);
        $available = self::conferences();
        if ($available === null) {
            return null;
        }
        $conferences = $mode === 'all' ? $available : array_intersect_key($available, array_flip($selected));
        if ($caller['user_id'] > 0) {
            $subscriptions = CM_FIDO_EchoMail::subscribed_area_ids($caller['user_id']);
            if ($subscriptions === null) {
                return null;
            }
            $subscribed = array_fill_keys($subscriptions, true);
            foreach ($available as $number => $area) {
                if ($area->network === 'echo') {
                    unset($conferences[$number]);
                    if (isset($subscribed[(int) $area->area_id])) {
                        $conferences[$number] = $area;
                    }
                }
            }
            ksort($conferences);
        }
        return [
            'mode' => $mode, 'selected' => $selected, 'available' => $available, 'conferences' => $conferences,
        ];
    }

    public static function save_scan(int $userId, int $packetId, string $mode, array $selected, bool $updateEcho = true): bool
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
        $linked = $caller['user_id'] > 0;
        $updateEcho = $updateEcho && $linked && $caller['verified'];
        if ($updateEcho && $wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $saved = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (caller_key,scan_mode,selected) VALUES (%s,%s,%s)
             ON DUPLICATE KEY UPDATE scan_mode=VALUES(scan_mode),selected=VALUES(selected)',
            self::table('scans'), $caller['key'], $mode, wp_json_encode($numbers)
        )) !== false;
        if (!$updateEcho) {
            return $saved && (!$linked || self::discard_staged($userId, $packetId));
        }
        $enabled = $subscribed = [];
        $checked = array_fill_keys($numbers, true);
        foreach ($available as $number => $area) {
            if ($area->network === 'echo') {
                $id = (int) $area->area_id;
                $enabled[] = $id;
                if ($mode === 'all' || isset($checked[$number])) {
                    $subscribed[$id] = true;
                }
            }
        }
        if ($saved && CM_FIDO_EchoMail::save_offline_subscriptions($caller['user_id'], $enabled, $subscribed)
            && self::discard_staged($userId, $packetId) && $wpdb->query('COMMIT') !== false) {
            return true;
        }
        $wpdb->query('ROLLBACK');
        return false;
    }

    public static function discard_staged(int $user, int $packet = 0): bool
    {
        $caller = self::caller($user, $packet);
        if (!$caller) {
            return false;
        }
        global $wpdb;
        return $wpdb->delete(self::table('packets'), ['caller_key' => $caller['key'], 'acknowledged' => 0]) !== false;
    }

    public static function set_packet_subscription(int $user, int $areaId, bool $subscribe): bool
    {
        $scan = self::scan($user);
        if ($scan === null) {
            return false;
        }
        $selected = [];
        $found = false;
        foreach ($scan['available'] as $number => $area) {
            if ($area->network !== 'packet') {
                continue;
            }
            $target = (int) $area->area_id === $areaId;
            $found = $found || $target;
            if ($target ? $subscribe : isset($scan['conferences'][$number])) {
                $selected[] = $number;
            }
        }
        return $found && self::save_scan($user, 0, 'selected', $selected, false);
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
        if ($available !== null && $caller['user_id'] > 0 && !$row->acknowledged) {
            $scan = self::scan($userId, $packetId);
            $available = $scan['conferences'] ?? null;
        }
        if ($available === null) {
            return null;
        }
        if (!is_array($manifest) || !$manifest || array_diff_key($manifest, $available)) {
            if ($row) {
                // Discard an undelivered archive if its areas are no longer selected or available.
                $wpdb->delete(self::table('packets'), ['caller_key' => $caller['key'], 'token' => $row->token]);
            }
            return null;
        }
        return ['token' => $row->token, 'archive' => $row->archive, 'acknowledged' => (bool) $row->acknowledged];
    }

    /** Advance shared read state only after successful transfer. */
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
                    if (!is_array($ids) || !$ids) {
                        return false;
                    }
                    $area = $available[$conference];
                    $marked = $area->network === 'packet'
                        ? CM_FIDO_Packet_Bulletins::mark_offline_read(
                            CM_FIDO_Packet_Bulletins::reader_id($caller['user_id'], $caller['packet_id']), (int) $area->area_id, $ids
                        )
                        : CM_FIDO_EchoMail::mark_offline_read($caller, (int) $area->area_id, $ids);
                    if (!$marked) {
                        return false;
                    }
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

    /** Claim before submission. An interrupted claim stays reserved for sysop review. */
    public static function claim_reply(string $key, string $fingerprint): ?string
    {
        global $wpdb;
        $table = self::table('receipts');
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (caller_key,fingerprint,result) VALUES (%s,%s,'')", $table, $key, $fingerprint
        ));
        if ($inserted === 1) {
            return 'claimed';
        }
        if ($inserted === false) {
            return null;
        }
        return $wpdb->get_var($wpdb->prepare(
            'SELECT result FROM %i WHERE caller_key=%s AND fingerprint=%s', $table, $key, $fingerprint
        ));
    }

    public static function finish_reply(string $key, string $fingerprint, string $result): bool
    {
        global $wpdb;
        $where = ['caller_key' => $key, 'fingerprint' => $fingerprint, 'result' => ''];
        $table = self::table('receipts');
        return ($result === 'rejected' ? $wpdb->delete($table, $where)
            : $wpdb->update($table, ['result' => $result], $where)) === 1;
    }

    public static function issue_ticket(int $userId, int $packetId): ?string
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller) {
            return null;
        }
        global $wpdb;
        $table = self::table('tickets');
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires_at<=%d LIMIT 100', $table, time()));
        $code = strtoupper(bin2hex(random_bytes(16)));
        return $wpdb->insert($table, [
            'token_hash' => hash('sha256', $code), 'user_id' => $caller['user_id'],
            'packet_id' => $caller['packet_id'], 'expires_at' => time() + 300,
        ]) === 1 ? $code : null;
    }

    public static function redeem_ticket(string $code): ?string
    {
        if (!preg_match('/^[A-F0-9]{32}$/D', $code)) {
            return null;
        }
        global $wpdb;
        $secret = bin2hex(random_bytes(32));
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET token_hash=%s,redeemed=1,expires_at=%d WHERE token_hash=%s AND redeemed=0 AND expires_at>%d',
            self::table('tickets'), hash('sha256', $secret), time() + 1800, hash('sha256', $code), time()
        ));
        return $updated === 1 ? $secret : null;
    }

    public static function ticket_caller(string $secret): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            return null;
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT user_id,packet_id FROM %i WHERE token_hash=%s AND redeemed=1 AND expires_at>%d',
            self::table('tickets'), hash('sha256', $secret), time()
        ));
        return $row ? self::caller((int) $row->user_id, (int) $row->packet_id) : null;
    }

    public static function revoke_ticket(string $secret): void
    {
        global $wpdb;
        $wpdb->delete(self::table('tickets'), ['token_hash' => hash('sha256', $secret), 'redeemed' => 1]);
    }
}
