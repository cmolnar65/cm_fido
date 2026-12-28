<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Monthly F1OYP snapshots. Directory decisions are independent of packet routing. */
final class CM_FIDO_BBS_Directory
{
    public const HOOK = 'cm_fido_bbs_directory_scan';
    private const SCHEMA = 'cm_fido_bbs_directory_schema';
    private const INITIALIZED = 'cm_fido_bbs_directory_initialized';
    private const MONTHS = [
        'JAN' => 1, 'JANUARY' => 1, 'FEB' => 2, 'FEBRUARY' => 2, 'MAR' => 3, 'MARCH' => 3,
        'APR' => 4, 'APRIL' => 4, 'MAY' => 5, 'JUN' => 6, 'JUNE' => 6, 'JUL' => 7, 'JULY' => 7,
        'AUG' => 8, 'AUGUST' => 8, 'SEP' => 9, 'SEPT' => 9, 'SEPTEMBER' => 9,
        'OCT' => 10, 'OCTOBER' => 10, 'NOV' => 11, 'NOVEMBER' => 11, 'DEC' => 12, 'DECEMBER' => 12,
    ];
    private const CALL = '(?=[A-Z0-9]{3,6}(?:[^A-Z0-9]|$))(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]+(?:-(?:1[0-5]|[0-9]))?';

    public static function init(): void
    {
        add_action('init', [self::class, 'schedule'], 20);
        add_action(self::HOOK, [self::class, 'scan']);
        add_action('admin_init', [self::class, 'seedIfNeeded']);
    }

    public static function enabled(): bool
    {
        return !empty(get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults())['enable_packet_mail']);
    }

    public static function schedule(): void
    {
        if (self::enabled() && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), 'hourly', self::HOOK);
        }
    }

    public static function seedIfNeeded(): void
    {
        if (self::enabled() && !get_option(self::INITIALIZED)) {
            self::scan();
        }
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_bbs_directory_issues';
    }

    public static function install(): bool
    {
        global $wpdb;
        if (CM_FIDO_Schema::current(self::SCHEMA, '1')) {
            return true;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            source_id bigint(20) unsigned NOT NULL,
            bid varchar(64) NOT NULL,
            edition int unsigned NOT NULL,
            fingerprint char(64) DEFAULT NULL,
            snapshot longtext NOT NULL,
            state varchar(12) NOT NULL,
            decided_at datetime DEFAULT NULL,
            decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (source_id),
            UNIQUE KEY issue_content (edition,fingerprint),
            KEY state_edition (state,edition,source_id)
        ) {$collate};", self::SCHEMA, '1')) {
            return false;
        }
        CM_FIDO_Schema::mark(self::SCHEMA, '1');
        return true;
    }

    public static function edition(string $subject): int
    {
        if (!preg_match('/\AWORLD\h+BBS\h+LISTING\h+([A-Z]+)[.\h]*(\d{4})\z/i', trim($subject), $parts)) {
            return 0;
        }
        $month = self::MONTHS[strtoupper($parts[1])] ?? 0;
        return $month && (int) $parts[2] > 0 ? (int) $parts[2] * 100 + $month : 0;
    }

    /** Retain the issuer's details as text, including alternate advertised access lines. */
    public static function parse(string $body, int $edition): array
    {
        $body = wp_check_invalid_utf8(str_replace(["\r\n", "\r"], "\n", $body), true);
        if (!preg_match('/^\h*CALLS\h+OF\h+WORLD\h+PACKET[-\h]+RADIO\h+BBS\h*$/im', $body, $heading, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $body = substr($body, $heading[0][1] + strlen($heading[0][0]));
        if (!preg_match('/^\h*(?:Vy\h+)?73\h+de\h+[^\n]*\bF1OYP\b/im', $body, $closing, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $body = substr($body, 0, $closing[0][1]);
        if (preg_match('/^\h*In this BBS update\h*:\h*([A-Z]+)\h+\d{1,2},?\h+(\d{4})/im', $body, $date)
            && self::edition('WORLD BBS LISTING ' . $date[1] . ' ' . $date[2]) !== $edition) {
            return [];
        }

        $columns = false;
        $country = '';
        $previous = '';
        $rows = [];
        foreach (explode("\n", $body) as $line) {
            $line = trim(preg_replace('/[^\P{C}\t]/u', '', $line) ?? '');
            if (preg_match('/\ACall\h+\*?\h*(?:WP-)?Hroute\b/i', $line)) {
                $columns = true;
                continue;
            }
            if (preg_match('/\ATo continue to feed and update this bbs listing\b/i', $line)) {
                break;
            }
            if ($line === '' || str_starts_with($line, '--')) {
                $previous = '';
                if (str_starts_with($line, '--')) {
                    $country = '';
                }
                continue;
            }
            if (preg_match("/\\A([A-Z][A-Z .()'\\/-]+)\\h*:\\h*\\d+\\b.*\\z/i", $line, $section)) {
                $country = strtoupper(trim($section[1]));
                $previous = '';
                continue;
            }
            if (!$columns || $country === '') {
                continue;
            }
            if (preg_match('/\A-?(' . self::CALL . ')(?=\h|\*|$)/i', $line, $station)
                || preg_match('/\A([A-Z]{3,6})\h+' . self::CALL . '\.[#A-Z0-9]/', $line, $station)) {
                $previous = $country . '|' . strtoupper($station[1]);
            } elseif ($previous === '' || !preg_match('/\A(?:\d{1,3}(?:\.\d{1,3}){3}|[A-Z0-9-]+(?:\.[#A-Z0-9-]+)+)(?:\h|$)/i', $line)) {
                $previous = '';
                continue;
            }
            $rows[$previous][] = preg_replace('/\h+/u', ' ', $line);
        }

        ksort($rows, SORT_STRING);
        foreach ($rows as &$lines) {
            $lines = array_values(array_unique($lines));
            sort($lines, SORT_STRING);
        }
        return $rows;
    }

    /** All consumers read the most recent published snapshot from this table alone. */
    public static function active(): ?array
    {
        global $wpdb;
        // Terminal workers can receive a search before the upgrade has installed the table.
        $previous = $wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current published issue shared by browser and terminal callers.
            return $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM %i WHERE state IN ('seeded','approved') ORDER BY edition DESC,source_id DESC LIMIT 1",
                self::table()
            ), ARRAY_A);
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    public static function rows(?array $issue): array
    {
        return json_decode($issue['snapshot'] ?? '', true) ?? [];
    }

    public static function search(array $issue, string $query, bool $include_details = false): array
    {
        $rows = self::rows($issue);
        if ($query === '') {
            return $rows;
        }
        return array_filter($rows, static fn(array $lines, string $key): bool =>
            stripos($include_details ? $key . ' ' . implode(' ', $lines) : $key, $query) !== false, ARRAY_FILTER_USE_BOTH);
    }

    /** Project the published text into display fields, including snapshots saved before these columns existed. */
    public static function accessEntries(string $callsign, array $lines): array
    {
        $entries = [];
        foreach ($lines as $line) {
            $entry = self::accessEntry($callsign, $line);
            if (array_filter($entry, static fn(string $value): bool => $value !== '')) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    private static function accessEntry(string $callsign, string $line): array
    {
        $fields = ['route' => '', 'host' => '', 'port' => '', 'software' => '', 'city' => ''];
        $listing = preg_replace('/\A-?' . preg_quote($callsign, '/') . '(?=\h|\*|$)\h*\*?\h*/i', '', trim($line));
        $tokens = preg_split('/\h+/', $listing, -1, PREG_SPLIT_NO_EMPTY);

        // The published snapshot collapses empty columns and whitespace. Recognize the leading
        // fields by their syntax so a missing address or port does not shift later values.
        $address = $tokens[0] ?? '';
        if (preg_match('/\A[A-Z0-9-]{3,9}(?:#[A-Z0-9-]+)?(?:\.+(?:#|#?[A-Z0-9-]+))+\z/i', $address)
            && (str_contains($address, '#')
                || preg_match('/\.(?:AF|AS|ASIA|AUNZ|CARB|CEAM|EU|EURO|NA|NOAM|OC|SA|SOAM|ZA)\z/i', $address))) {
            $fields['route'] = array_shift($tokens);
        }
        $hadPlaceholder = ($tokens[0] ?? '') === '-';
        self::skipMissing($tokens);

        $address = $tokens[0] ?? '';
        $host = $address;
        $port = '';
        if (preg_match('/\A(?:\[([0-9a-f:.]+)\]|([^:]+)):(\d{1,5})\z/i', $address, $endpoint)
            && (int) $endpoint[3] >= 1 && (int) $endpoint[3] <= 65535) {
            $host = $endpoint[1] ?: $endpoint[2];
            $port = $endpoint[3];
        }
        // A lone dotted place name after the software placeholder is city text.
        $canBeHostname = !$hadPlaceholder || $fields['route'] === '' || count($tokens) > 1 || $port !== '';
        if (filter_var($host, FILTER_VALIDATE_IP)
            || ($canBeHostname && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*\.?\z/i', $host))) {
            array_shift($tokens);
            $fields['host'] = $host;
            $fields['port'] = $port;
        }

        // The bulletin uses standalone numbers 1 through 12 as software codes.
        // A low numbered port can still be shown when explicitly attached to an address.
        $next = $tokens[1] ?? '';
        $canBePort = !$hadPlaceholder || $fields['host'] !== '' || $next === '-' || self::isSoftwareCode($next);
        if ($fields['port'] === '' && $canBePort && preg_match('/\A\d{1,5}\z/', $tokens[0] ?? '')
            && (int) $tokens[0] > 12 && (int) $tokens[0] <= 65535) {
            $fields['port'] = array_shift($tokens);
        }
        self::skipMissing($tokens);
        if (self::isSoftwareCode($tokens[0] ?? '')) {
            $fields['software'] = array_shift($tokens);
        }
        self::skipMissing($tokens);
        $fields['city'] = implode(' ', $tokens);
        return $fields;
    }

    private static function isSoftwareCode(string $value): bool
    {
        return preg_match('/\A(?:1[0-2]|[1-9])[LR]?(?:-(?:1[0-2]|[1-9])[LR]?)*\z/i', $value) === 1;
    }

    private static function skipMissing(array &$tokens): void
    {
        while (($tokens[0] ?? '') === '-') {
            array_shift($tokens);
        }
    }

    public static function newer(array $issue, ?array $active): bool
    {
        return $active === null || [(int) $issue['edition'], (int) $issue['source_id']]
            > [(int) $active['edition'], (int) $active['source_id']];
    }

    private static function lock(): string
    {
        global $wpdb;
        return 'cm-fido-directory-' . substr(md5(DB_NAME . ':' . $wpdb->prefix), 0, 32);
    }

    public static function scan(): void
    {
        global $wpdb;
        if (!self::enabled() || !self::install()
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
            || (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock())) !== '1') {
            return;
        }
        try {
            self::scanLocked();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock()));
        }
    }

    private static function scanLocked(): void
    {
        global $wpdb;
        $active = self::active();
        if ($wpdb->last_error) {
            return;
        }
        $initial = !get_option(self::INITIALIZED);
        $seed = $initial && $active === null;
        // On upgrade, order all stored candidates by issue date before reading any bodies.
        // Subsequent scans process bounded batches. The anti-join catches late commits as well.
        $query = $wpdb->prepare(
            "SELECT b.id AS source_id,b.bid_key AS bid,b.subject,b.from_field
                FROM %i b JOIN %i a ON a.id=b.area_id LEFT JOIN %i d ON d.source_id=b.id
                WHERE a.area_tag='BBS' AND b.message_type='B' AND b.source_map_peer<>''
                  AND b.subject LIKE %s AND d.source_id IS NULL ORDER BY b.id",
            CM_FIDO_Packet_Bulletins::bulletins_table(), CM_FIDO_Packet_Bulletins::areas_table(), self::table(),
            '%WORLD%BBS%LISTING%'
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The identifiers and pattern are prepared above. The only appended fragment is a literal limit, and each scan must see current bulletins.
        $candidates = $wpdb->get_results($query . ($seed ? '' : ' LIMIT 20'), ARRAY_A);
        if ($wpdb->last_error) {
            return;
        }
        foreach ($candidates as &$issue) {
            $issue['edition'] = preg_match('/\AF1OYP(?:@[A-Z0-9.#-]+)?\z/i', trim($issue['from_field']))
                ? self::edition($issue['subject']) : 0;
        }
        unset($issue);
        if ($seed) {
            usort($candidates, static fn(array $a, array $b): int =>
                [$b['edition'], (int) $b['source_id']] <=> [$a['edition'], (int) $a['source_id']]);
        }
        foreach ($candidates as $issue) {
            $body = null;
            if ($issue['edition'] && self::newer($issue, $active)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the corresponding received bulletin inside the current scan.
                $body = $wpdb->get_var($wpdb->prepare('SELECT body FROM %i WHERE id=%d',
                    CM_FIDO_Packet_Bulletins::bulletins_table(), $issue['source_id']));
                if ($wpdb->last_error) {
                    return;
                }
            }
            $rows = $body !== null ? self::parse($body, $issue['edition']) : [];
            if (!self::store($issue, $rows, $seed)) {
                return;
            }
            if ($seed && $rows !== []) {
                break;
            }
        }
        if ($initial) {
            update_option(self::INITIALIZED, true, false);
        }
    }

    private static function store(array $issue, array $rows, bool $seed): bool
    {
        global $wpdb;
        $snapshot = $rows ? wp_json_encode($rows) : '';
        if ($snapshot === false) {
            return false;
        }
        $fingerprint = $snapshot !== '' ? hash('sha256', $snapshot) : null;
        if ($fingerprint !== null && !$seed) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the current issue fingerprint while holding the directory lock.
            $duplicate = $wpdb->get_var($wpdb->prepare('SELECT source_id FROM %i WHERE edition=%d AND fingerprint=%s',
                self::table(), $issue['edition'], $fingerprint));
            if ($wpdb->last_error) {
                return false;
            }
            if ($duplicate !== null) {
                $snapshot = '';
                $fingerprint = null;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Store the reviewed issue in the plugin table before releasing the directory lock.
        return $wpdb->insert(self::table(), [
            'source_id' => $issue['source_id'],
            'bid' => $issue['bid'],
            'edition' => $issue['edition'],
            'snapshot' => $snapshot,
            'fingerprint' => $fingerprint,
            'state' => !$fingerprint ? 'ignored' : ($seed ? 'seeded' : 'pending'),
            'decided_at' => $seed && $fingerprint ? current_time('mysql', true) : null,
        ]) === 1;
    }

    public static function pending(?array $active): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the pending issues against the current published baseline.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT source_id,edition,bid FROM %i WHERE state='pending'
                AND (edition>%d OR (edition=%d AND source_id>%d)) ORDER BY edition DESC,source_id DESC",
            self::table(), $active['edition'] ?? 0, $active['edition'] ?? 0, $active['source_id'] ?? 0
        ), ARRAY_A) ?? [];
    }

    public static function issue(int $source_id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current issue record used by the locked review.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE source_id=%d', self::table(), $source_id), ARRAY_A);
    }

    public static function decide(int $source_id, int $baseline, string $decision): string
    {
        global $wpdb;
        if (!current_user_can('manage_options') || !self::enabled()
            || !in_array($decision, ['approved', 'declined'], true)) {
            return 'invalid';
        }
        if (!self::install()
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
            || (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock())) !== '1') {
            return 'retry';
        }
        try {
            $active = self::active();
            if ($wpdb->last_error) {
                return 'retry';
            }
            $issue = self::issue($source_id);
            if ($wpdb->last_error) {
                return 'retry';
            }
            if (!$issue || $issue['state'] !== 'pending' || (int) ($active['source_id'] ?? 0) !== $baseline
                || !self::newer($issue, $active)) {
                return 'stale';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply a guarded state change to the current pending record.
            $updated = $wpdb->update(self::table(), [
                'state' => $decision,
                'decided_at' => current_time('mysql', true),
                'decided_by' => get_current_user_id(),
            ], ['source_id' => $source_id, 'state' => 'pending']);
            return $updated === 1 ? $decision : 'retry';
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock()));
        }
    }

    public static function diff(array $before, array $after): array
    {
        return [
            'added' => array_diff_key($after, $before),
            'changed' => array_filter(array_intersect_key($after, $before),
                static fn(array $lines, string $key): bool => $lines !== $before[$key], ARRAY_FILTER_USE_BOTH),
            'removed' => array_diff_key($before, $after),
        ];
    }
}
