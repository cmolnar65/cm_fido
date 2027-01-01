<?php
/** Shared caller and conference state for offline QWK/REP mail. */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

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
        $installed = (int) get_option(self::VERSION_OPTION, 0);
        if (CM_FIDO_Schema::current(self::VERSION_OPTION, '4')) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $conferences = self::table('conferences');
        $scans = self::table('scans');
        $delivered = self::table('delivered');
        $packets = self::table('packets');
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$conferences} (
            conference_no bigint unsigned NOT NULL AUTO_INCREMENT,
            network varchar(8) NOT NULL,
            area_id bigint unsigned NOT NULL,
            PRIMARY KEY  (conference_no),
            UNIQUE KEY source_area (network,area_id)
        ) {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$scans} (
            caller_key varchar(32) NOT NULL,
            scan_mode varchar(8) NOT NULL,
            selected longtext NOT NULL,
            packet_subscriptions longtext NULL,
            PRIMARY KEY  (caller_key)
        ) {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$delivered} (
            caller_key varchar(32) NOT NULL,
            conference_no bigint unsigned NOT NULL,
            message_id bigint unsigned NOT NULL,
            PRIMARY KEY  (caller_key,conference_no,message_id)
        ) {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$packets} (
            caller_key varchar(32) NOT NULL,
            token char(64) NOT NULL,
            manifest longtext NOT NULL,
            archive longblob NOT NULL,
            acknowledged tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (caller_key)
        ) {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }

        $receipts = self::table('receipts');
        $tickets = self::table('tickets');
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$receipts} (
            caller_key varchar(32) NOT NULL,
            fingerprint char(64) NOT NULL,
            result varchar(12) NOT NULL DEFAULT '',
            PRIMARY KEY  (caller_key,fingerprint)
        ) ENGINE=InnoDB {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$tickets} (
            token_hash char(64) NOT NULL,
            user_id bigint unsigned NOT NULL,
            packet_id bigint unsigned NOT NULL,
            expires_at bigint unsigned NOT NULL,
            redeemed tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (token_hash),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB {$collate};", self::VERSION_OPTION, '4')) {
            return;
        }

        foreach ([$conferences, $scans, $delivered, $packets, $receipts, $tickets] as $table) {
            if ($wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table)) === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the current plugin table schema.
                return;
            }
        }
        if ($wpdb->query($wpdb->prepare('SELECT packet_subscriptions FROM %i LIMIT 0', $scans)) === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the current plugin table schema.
            return;
        }
        // Merge previously acknowledged Packet QWK bulletins into the shared read marks.
        if ($installed < 3 && (!CM_FIDO_Packet_Bulletins::bulletin_reads_support_terminal() || $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
            "INSERT IGNORE INTO %i (user_id,bulletin_id)
             SELECT CASE WHEN COALESCE(u.wordpress_user_id,0)>0 THEN CAST(u.wordpress_user_id AS SIGNED) ELSE -CAST(u.id AS SIGNED) END,b.id
             FROM %i d JOIN %i c ON c.conference_no=d.conference_no AND c.network='packet'
             JOIN %i u ON d.caller_key=CONCAT('packet:',u.id)
             JOIN %i b ON b.id=d.message_id AND b.area_id=c.area_id AND b.message_type='B'",
            CM_FIDO_Packet_Bulletins::bulletin_reads_table(), $delivered, $conferences,
            CM_FIDO_BPQ_Import::users_table(), CM_FIDO_Packet_Bulletins::bulletins_table()
        )) === false)) {
            return;
        }
        if (self::register_area('packet') && self::register_area('echo')) {
            CM_FIDO_Schema::mark(self::VERSION_OPTION, '4');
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
        return $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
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
        if (!$packetId && $userId && class_exists(CM_FIDO_Accounts::class) && ($native=CM_FIDO_Accounts::native($userId))) {
            $packetId=$native;
            $userId=0;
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

    /** The classic QWK main-board conference (0) is reserved for opted-in private mail. */
    public static function private_eligible(array $caller): bool
    {
        return $caller['verified'] && ($caller['user_id'] > 0 || CM_FIDO_Terminal_Callers::packetSender($caller['packet_id']));
    }

    public static function private_enabled(array $caller): bool
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('offline',(int)$caller['user_id'],packet:(int)$caller['packet_id'])) return false;
        if (!self::private_eligible($caller)) {
            return false;
        }
        global $wpdb;
        if (!$caller['user_id']) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current offline mail preferences shared with the terminal worker.
            return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
                $wpdb->options, 'cm_fido_qwk_private_packet_'.$caller['packet_id'])) === '1';
        }
        // Workers must see preference changes made in the web session.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the latest per-user transfer state before committing offline mail progress.
        return $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id DESC LIMIT 1',
            $wpdb->usermeta, $caller['user_id'], '_cm_fido_qwk_private')) === '1';
    }

    public static function set_private(int $userId, int $packetId, bool $enabled): bool
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller || ($enabled && !self::private_eligible($caller))) {
            return false;
        }
        $value = $enabled ? '1' : '0';
        if (!$caller['user_id']) {
            $key = 'cm_fido_qwk_private_packet_'.$caller['packet_id'];
            update_option($key, $value, false);
            return (string)get_option($key) === $value && self::discard_staged($userId, $packetId);
        }
        wp_cache_delete($caller['user_id'], 'user_meta');
        update_user_meta($caller['user_id'], '_cm_fido_qwk_private', $value);
        if ((string) get_user_meta($caller['user_id'], '_cm_fido_qwk_private', true) !== $value) {
            return false;
        }
        return self::discard_staged($userId, $packetId);
    }

    private static function private_conference(): object
    {
        return (object) ['conference_no' => 0, 'network' => 'personal', 'area_id' => 0,
            'area_tag' => 'PERSONAL', 'display_name' => 'Personal Mail'];
    }

    /** Current readable public conferences, keyed by their on-wire number. */
    private static function conferences(array $caller): ?array
    {
        global $wpdb;
        $result = [];
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $sysop = CM_FIDO_EchoMail::has_sysop_access($caller['user_id']);
        foreach (['packet', 'echo'] as $network) {
            if ($network === 'packet' && empty($settings['enable_packet_mail'])) {
                continue;
            }
            if (!self::register_area($network)) {
                return null;
            }
            $flags = $network === 'echo' ? 'a.downloadable,a.sysop_only' : '1 AS downloadable,0 AS sysop_only';
            $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The selected columns are fixed SQL for the area type.
                "SELECT c.conference_no,c.network,a.id AS area_id,a.area_tag,a.display_name,{$flags}
                 FROM %i c JOIN %i a ON a.id=c.area_id
                 WHERE c.network=%s AND a.enabled=1 AND c.conference_no BETWEEN 1 AND %d
                 ORDER BY c.conference_no",
                self::table('conferences'), self::area_table($network), $network, self::MAX_CONFERENCE
            ));
            if ($wpdb->last_error !== '') {
                return null;
            }
            foreach ((array) $rows as $row) {
                if (empty($row->sysop_only) || $sysop) {
                    $result[(int) $row->conference_no] = $row;
                }
            }
        }
        ksort($result);
        return $result;
    }

    private static function downloadable_conferences(array $areas): array
    {
        return array_filter($areas, static fn(object $area): bool => !empty($area->downloadable));
    }

    public static function scan(int $userId, int $packetId = 0): ?array
    {
        $caller = self::caller($userId, $packetId);
        if (!$caller) {
            return null;
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT scan_mode,selected,packet_subscriptions FROM %i WHERE caller_key=%s', self::table('scans'), $caller['key']
        ));
        if ($wpdb->last_error !== '') {
            return null;
        }
        $mode = $row->scan_mode ?? ($caller['user_id'] > 0 ? 'selected' : 'all');
        $selected = (array) json_decode($row->selected ?? '[]', true);
        $packetSelection = isset($row->packet_subscriptions)
            ? array_fill_keys((array) json_decode($row->packet_subscriptions, true), true) : null;
        $available = self::conferences($caller);
        $echoIds = CM_FIDO_EchoMail::subscribed_area_ids($caller['user_id'] ?: -$caller['packet_id']);
        if ($available === null || $echoIds === null) {
            return null;
        }
        $echoSelection = array_fill_keys($echoIds, true);
        $conferences = $mode === 'all' || $mode === 'all_new' ? $available : array_intersect_key($available, array_flip($selected));
        $subscriptions = [];
        foreach ($available as $number => $area) {
            if ($area->network === 'echo') {
                $subscribed = isset($echoSelection[(int) $area->area_id]);
                // Preserve pre-upgrade behavior until the caller saves explicit downloads.
                if ($caller['user_id'] > 0 && in_array($mode, ['all', 'selected'], true)) {
                    unset($conferences[$number]);
                    if ($subscribed) {
                        $conferences[$number] = $area;
                    }
                }
            } else {
                $subscribed = isset(($packetSelection ?? ($row ? $conferences : []))[$number]);
            }
            if ($subscribed) {
                $subscriptions[$number] = $area;
            }
        }
        $conferences = self::downloadable_conferences($conferences);
        if (self::private_enabled($caller)) {
            $conferences[0] = self::private_conference();
        }
        ksort($conferences);
        return [
            'mode' => $mode, 'selected' => $selected, 'available' => $available,
            'conferences' => $conferences, 'subscriptions' => $subscriptions,
        ];
    }

    /** Terminal callers change their downloads only. Web callers may save both columns. */
    public static function save_scan(int $userId, int $packetId, string $mode, array $selected, ?array $subscriptions = null, ?string $network = null, ?array $scope = null): bool
    {
        $caller = self::caller($userId, $packetId);
        $scan = $caller ? self::scan($userId, $packetId) : null;
        if (!$scan || !in_array($mode, ['all', 'selected'], true)) {
            return false;
        }
        // A filtered form owns only its displayed zone. Re-read the other selections at save time.
        $outside = static fn(object $area): bool => $area->network !== 'personal' &&
            ($area->network !== $network || ($scope !== null && !isset($scope[$area->area_id])));
        foreach (array_merge($selected, $subscriptions ?? []) as $number) {
            if (!is_int($number) || !isset($scan['available'][$number])
                || ($network !== null && ($scan['available'][$number]->network !== $network || $outside($scan['available'][$number])))) {
                return false;
            }
        }
        if (array_diff_key(array_fill_keys($selected, true), self::downloadable_conferences($scan['available']))) {
            return false;
        }
        if ($network !== null) {
            $selected = array_merge($selected, array_keys(array_filter($scan['conferences'], $outside)));
            $subscriptions = array_merge($subscriptions ?? [], array_keys(array_filter($scan['subscriptions'], $outside)));
        }
        $selected = array_values(array_unique($selected));
        sort($selected);
        $subscribed = array_fill_keys($subscriptions ?? array_keys($scan['subscriptions']), true);
        $packetSubs = $echoAreas = $echoSubs = [];
        foreach ($scan['available'] as $number => $area) {
            if ($area->network === 'packet') {
                if (isset($subscribed[$number])) {
                    $packetSubs[] = $number;
                }
            } else {
                $id = (int) $area->area_id;
                if ($scope !== null && !isset($scope[$id])) continue;
                $echoAreas[] = $id;
                if (isset($subscribed[$number])) {
                    $echoSubs[$id] = true;
                }
            }
        }
        $downloads = $mode === 'all' ? $scan['available'] : array_intersect_key($scan['available'], array_fill_keys($selected, true));
        $downloads = self::downloadable_conferences($downloads);
        if (self::private_enabled($caller)) {
            $downloads[0] = self::private_conference();
            ksort($downloads);
        }
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return false;
        }
        $committed = false;
        try {
            if ($wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
                'INSERT INTO %i (caller_key,scan_mode,selected,packet_subscriptions) VALUES (%s,%s,%s,%s)
                 ON DUPLICATE KEY UPDATE scan_mode=VALUES(scan_mode),selected=VALUES(selected),packet_subscriptions=VALUES(packet_subscriptions)',
                self::table('scans'), $caller['key'], $mode === 'all' ? 'all_new' : 'custom', wp_json_encode($selected), wp_json_encode($packetSubs)
            )) === false) {
                return false;
            }
            if ($subscriptions !== null && $network !== 'packet' && $caller['verified']
                && !CM_FIDO_EchoMail::save_offline_subscriptions($caller, $echoAreas, $echoSubs)) {
                return false;
            }
            if (array_keys($downloads) !== array_keys($scan['conferences']) && !self::discard_staged($userId, $packetId)) {
                return false;
            }
            $committed = $wpdb->query('COMMIT') !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return $committed;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            }
        }
    }

    public static function discard_staged(int $user, int $packet = 0): bool
    {
        $caller = self::caller($user, $packet);
        if (!$caller) {
            return false;
        }
        global $wpdb;
        return $wpdb->delete(self::table('packets'), ['caller_key' => $caller['key'], 'acknowledged' => 0]) !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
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
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each requested message ID has one generated %d placeholder.
            "SELECT message_id FROM %i WHERE caller_key=%s AND conference_no=%d AND message_id IN ({$slots})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The list contains only generated %d placeholders. IDs are passed separately to prepare().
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
                if (!is_int($id) || $id < 1 || ((int) $conference === 0
                    && !CM_FIDO_QWK_Mail::private_visible($caller, $id))) {
                    return null;
                }
            }
        }
        global $wpdb;
        $token = bin2hex(random_bytes(32));
        // Hex encoding gives wpdb ASCII input for the binary archive column.
        $result = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
            'INSERT INTO %i (caller_key,token,manifest,archive,acknowledged)
             VALUES (%s,%s,%s,UNHEX(%s),0) ON DUPLICATE KEY UPDATE
             token=IF(acknowledged,VALUES(token),token),manifest=IF(acknowledged,VALUES(manifest),manifest),
             archive=IF(acknowledged,VALUES(archive),archive),acknowledged=0',
            self::table('packets'), $caller['key'], $token, wp_json_encode($manifest), bin2hex($archive)
        ));
        if ($result === false) {
            return null;
        }
        $stored = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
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
        $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT token,manifest,archive,acknowledged FROM %i WHERE caller_key=%s', self::table('packets'), $caller['key']
        ));
        $manifest = $row ? json_decode($row->manifest, true) : null;
        $available = $row ? self::conferences($caller) : null;
        if ($available !== null) {
            $available = self::downloadable_conferences($available);
        }
        if ($available !== null && !$row->acknowledged) {
            $scan = self::scan($userId, $packetId);
            $available = $scan['conferences'] ?? null;
        }
        if ($available === null) {
            return null;
        }
        if (self::private_enabled($caller)) {
            $available[0] = self::private_conference();
        }
        if (isset($manifest[0])) {
            foreach ((array) $manifest[0] as $id) {
                if (!self::private_enabled($caller) || !CM_FIDO_QWK_Mail::private_visible($caller, (int) $id)) {
                    unset($available[0]);
                    break;
                }
            }
        }
        if (!is_array($manifest) || !$manifest || array_diff_key($manifest, $available)) {
            if ($row) {
                // Discard an undelivered archive if its areas are no longer selected or available.
                $wpdb->delete(self::table('packets'), ['caller_key' => $caller['key'], 'token' => $row->token]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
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
        $available = self::conferences($caller);
        if ($available !== null) {
            $available = self::downloadable_conferences($available);
        }
        if ($available !== null && self::private_enabled($caller)) {
            $available[0] = self::private_conference();
        }
        if ($available === null || $wpdb->query('START TRANSACTION') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return false;
        }
        $committed = false;
        try {
            $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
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
                    if ($area->network === 'personal') {
                        foreach ($ids as $id) {
                            if (!CM_FIDO_QWK_Mail::private_visible($caller, (int) $id)
                                || !CM_FIDO_QWK_Mail::mark_private_read($caller, (int) $id)) {
                                return false;
                            }
                        }
                        $marked = true;
                    } else {
                        $marked = $area->network === 'packet'
                        ? CM_FIDO_Packet_Bulletins::mark_offline_read(
                            CM_FIDO_Packet_Bulletins::reader_id($caller['user_id'], $caller['packet_id']), (int) $area->area_id, $ids
                        )
                        : CM_FIDO_EchoMail::mark_offline_read($caller, (int) $area->area_id, $ids);
                    }
                    if (!$marked) {
                        return false;
                    }
                    foreach ($ids as $id) {
                        $values[] = '(%s,%d,%d)';
                        array_push($args, $caller['key'], $conference, $id);
                    }
                }
                $slots = implode(',', $values);
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The batch interpolates only fixed (%s,%d,%d) placeholder tuples.
                if (!$values || $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The batch contains only generated placeholder tuples. All values are prepared.
                    "INSERT INTO %i (caller_key,conference_no,message_id) VALUES {$slots}
                     ON DUPLICATE KEY UPDATE message_id=VALUES(message_id)", $args
                )) === false || $wpdb->update($packets, ['acknowledged' => 1],
                    ['caller_key' => $caller['key'], 'token' => $token]) !== 1) {
                    return false;
                }
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
            $committed = $wpdb->query('COMMIT') !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return $committed;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            }
        }
    }

    /** Claim before submission. An interrupted claim stays reserved for sysop review. */
    public static function claim_reply(string $key, string $fingerprint): ?string
    {
        global $wpdb;
        $table = self::table('receipts');
        $inserted = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
            "INSERT IGNORE INTO %i (caller_key,fingerprint,result) VALUES (%s,%s,'')", $table, $key, $fingerprint
        ));
        if ($inserted === 1) {
            return 'claimed';
        }
        if ($inserted === false) {
            return null;
        }
        return $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT result FROM %i WHERE caller_key=%s AND fingerprint=%s', $table, $key, $fingerprint
        ));
    }

    public static function finish_reply(string $key, string $fingerprint, string $result): bool
    {
        global $wpdb;
        $where = ['caller_key' => $key, 'fingerprint' => $fingerprint, 'result' => ''];
        $table = self::table('receipts');
        return ($result === 'rejected' ? $wpdb->delete($table, $where) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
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
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires_at<=%d LIMIT 100', $table, time())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
        $code = strtoupper(bin2hex(random_bytes(16)));
        return $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Update live plugin table state shared by web and long-running workers.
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
        $updated = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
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
        $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT user_id,packet_id FROM %i WHERE token_hash=%s AND redeemed=1 AND expires_at>%d',
            self::table('tickets'), hash('sha256', $secret), time()
        ));
        return $row ? self::caller((int) $row->user_id, (int) $row->packet_id) : null;
    }

    public static function revoke_ticket(string $secret): void
    {
        global $wpdb;
        $wpdb->delete(self::table('tickets'), ['token_hash' => hash('sha256', $secret), 'redeemed' => 1]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
    }
}
