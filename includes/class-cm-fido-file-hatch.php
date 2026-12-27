<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** Durable per-link delivery state for sysop-originated file echoes. */
final class CM_FIDO_File_Hatch
{
    public const MAX_BYTES = 10485760;
    private const CLAIM_SECONDS = 3600;
    private const RETRY_SECONDS = 300;

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_file_hatches';
    }

    public static function install(string $collation): bool
    {
        global $wpdb;
        $table = self::table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            identity_key char(64) NOT NULL,
            file_id bigint unsigned NOT NULL,
            area_id bigint unsigned NOT NULL,
            peer varchar(96) NOT NULL,
            area_tag varchar(80) NOT NULL,
            delivery_kind varchar(12) NOT NULL DEFAULT 'hatch',
            payload_name varchar(12) NOT NULL,
            payload_bytes bigint unsigned NOT NULL,
            payload_sha char(64) NOT NULL,
            tic_name varchar(12) NOT NULL,
            tic_body blob NOT NULL,
            wire_time bigint unsigned NOT NULL,
            payload_sent tinyint NOT NULL DEFAULT 0,
            tic_sent tinyint NOT NULL DEFAULT 0,
            claim_token char(32) NOT NULL DEFAULT '',
            claim_until bigint unsigned NOT NULL DEFAULT 0,
            retry_after bigint unsigned NOT NULL DEFAULT 0,
            last_error varchar(200) NOT NULL DEFAULT '',
            cancelled tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY identity_key (identity_key),
            UNIQUE KEY tic_name (tic_name),
            KEY peer_queue (peer,cancelled,tic_sent,id)
        ) $collation;")) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check schema installation.
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    public static function ready(): bool
    {
        return in_array(get_option('cm_fido_files_schema'), ['4', '5'], true);
    }

    /** Create immutable wire metadata once, before any network session can claim it. */
    public static function prepare(array $file, array $route, string $bytes, string $wire_name, int $now): array
    {
        $size = strlen($bytes);
        if (!$size || $size > self::MAX_BYTES || $size !== (int) $file['byte_count']) {
            throw new InvalidArgumentException('The approved file must be nonempty and at most 10 MiB.');
        }
        $name = strtoupper(trim($wire_name));
        if ($name === '') {
            $original = strtoupper($file['filename']);
            $extension = pathinfo($original, PATHINFO_EXTENSION);
            $extension = preg_match('/^[A-Z0-9]{1,3}$/D', $extension) ? '.' . $extension : '.BIN';
            $name = preg_match('/^[A-Z0-9][A-Z0-9_-]{0,7}(?:\.[A-Z0-9]{1,3})?$/D', $original)
                ? $original : 'F' . strtoupper(substr(hash('sha256', $original . ':' . $file['id']), 0, 7)) . $extension;
        }
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,7}(?:\.[A-Z0-9]{1,3})?$/D', $name)
            || preg_match('/\.(?:TIC|PKT|(?:MO|TU|WE|TH|FR|SA|SU)[A-Z0-9])$/D', $name)
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/D', $name)) {
            throw new InvalidArgumentException('Choose a safe 8.3 payload name. TIC, PKT and weekday mail bundle extensions are reserved.');
        }
        $fields = [
            'Area ' . $route['tag'],
            'Origin ' . $route['local'],
            'From ' . $route['local'],
            'To ' . $route['peer'],
            'File ' . $name,
            'Size ' . $size,
            'Crc ' . strtoupper(hash('crc32b', $bytes)),
            'Date ' . $now,
        ];
        if (strcasecmp($name, $file['filename']) !== 0) {
            $fields[] = 'Lfile ' . $file['filename'];
        }
        $description = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $file['description']) ?: $file['filename'];
        if (preg_match('/[^\x20-\x7e]/', $description)) {
            $cp437 = function_exists('iconv') ? @iconv('UTF-8', 'CP437//TRANSLIT', $description) : false;
            $description = $cp437 ?: preg_replace('/[^\x20-\x7e]/', '?', $description);
        }
        $fields[] = 'Desc ' . substr(trim($description), 0, 255);
        $fields[] = 'Created Anything Goes BBS';
        $fields[] = 'Path ' . $route['local'] . ' ' . $now;
        $fields[] = 'Seenby ' . $route['local'];
        $fields[] = 'Seenby ' . $route['peer'];
        if ($route['password'] !== '') {
            $fields[] = 'Pw ' . $route['password'];
        }
        return [
            'identity_key' => hash('sha256', $file['id'] . ':' . $route['peer'] . ':' . $route['tag']),
            'file_id' => (int) $file['id'], 'area_id' => (int) $file['area_id'],
            'peer' => $route['peer'], 'area_tag' => $route['tag'],
            'payload_name' => $name, 'payload_bytes' => $size, 'payload_sha' => hash('sha256', $bytes),
            'tic_name' => strtoupper(bin2hex(random_bytes(4))) . '.TIC',
            'tic_body' => implode("\r\n", $fields) . "\r\n", 'wire_time' => $now,
        ];
    }

    /** Preserve incoming provenance; only the immediate sender, receiver and password change. */
    public static function relay(array $file, array $route, string $bytes, array $tic, int $now, string $rescan = ''): array
    {
        if (strtolower((string) ($tic['crc'] ?? '')) !== hash('crc32b', $bytes)
            || (isset($tic['sha']) && !hash_equals((string) $tic['sha'], hash('sha256', $bytes)))
            || (isset($tic['size']) && (int) $tic['size'] !== strlen($bytes))) { throw new InvalidArgumentException('Retained file does not match incoming TIC.'); }
        $job = self::prepare($file, $route, $bytes, $tic['names'][0], $now);
        $seen = array_values(array_unique(array_merge($tic['seenby'], [$tic['from'], $route['local'], $route['peer']])));
        $lines = preg_split('/\r\n/', trim($job['tic_body']));
        $lines = array_values(array_filter($lines, static fn(string $line): bool => !preg_match('/^(Origin|Path|Seenby|Pw) /i', $line)));
        $lines[] = 'Origin ' . $tic['origin'];
        foreach ($tic['path'] as $hop) { $lines[] = 'Path ' . $hop; }
        $lines[] = 'Path ' . $route['local'] . ' ' . $now;
        foreach ($seen as $aka) { $lines[] = 'Seenby ' . $aka; }
        if (!empty($tic['approved_replaces'])) { $lines[] = 'Replaces ' . $tic['approved_replaces']; }
        if ($route['password'] !== '') { $lines[] = 'Pw ' . $route['password']; }
        $job['tic_body'] = implode("\r\n", $lines) . "\r\n";
        if (strlen($job['tic_body']) > 65536) { throw new InvalidArgumentException('Relayed TIC exceeds the size limit.'); }
        $job['delivery_kind'] = 'relay';
        $job['identity_key'] = hash('sha256', 'relay:' . $job['identity_key'] . ':' . $rescan);
        return $job;
    }

    public static function enqueue(array $job): bool
    {
        global $wpdb;
        // A second click or another admin queues no second copy of this published file.

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue each hatch identity only once.
        $kind = $job['delivery_kind'] ?? 'hatch';
        // Legacy installations can still queue a manual hatch until the new schema is installed.
        if (get_option('cm_fido_files_schema') !== '5') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the live per-peer delivery queue with concurrent transfer workers.
            return $kind === 'hatch' && 1 === $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (identity_key,file_id,area_id,peer,area_tag,payload_name,payload_bytes,payload_sha,tic_name,tic_body,wire_time) VALUES (%s,%d,%d,%s,%s,%s,%d,%s,%s,%s,%d) ON DUPLICATE KEY UPDATE id=id',
                self::table(), $job['identity_key'], $job['file_id'], $job['area_id'], $job['peer'], $job['area_tag'], $job['payload_name'], $job['payload_bytes'], $job['payload_sha'], $job['tic_name'], $job['tic_body'], $job['wire_time']));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the live per-peer delivery queue with concurrent transfer workers.
        return 1 === $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (identity_key,file_id,area_id,peer,area_tag,payload_name,payload_bytes,payload_sha,tic_name,tic_body,wire_time,delivery_kind)
            VALUES (%s,%d,%d,%s,%s,%s,%d,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id = id',
            self::table(), $job['identity_key'], $job['file_id'], $job['area_id'], $job['peer'], $job['area_tag'],
            $job['payload_name'], $job['payload_bytes'], $job['payload_sha'], $job['tic_name'], $job['tic_body'], $job['wire_time'], $kind
        ));
    }

    public static function ensure(array $job): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the live per-peer delivery queue with concurrent transfer workers.
        return self::enqueue($job) || (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE identity_key=%s', self::table(), $job['identity_key']));
    }

    public static function claim(string $peer, array $areas, int $slots, array $downstream = []): array
    {
        if (!$slots || (!$areas && !$downstream) || !self::ready()) {
            return [];
        }
        global $wpdb;
        $now = time();
        $job = null;
        $policies = get_option('cm_fido_files_schema') === '5' ? ['hatch' => $areas, 'relay' => $downstream] : ['' => $areas];
        foreach ($policies as $kind => $mappings) {
            foreach ($mappings as $tag => $area) {
                if ($kind === '') {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current file delivery claims and retry deadlines before selecting work.
                    $candidate = $wpdb->get_row($wpdb->prepare(
                        "SELECT queue.* FROM %i queue WHERE peer = %s AND cancelled = 0 AND (payload_sent = 0 OR tic_sent = 0)
                        AND retry_after <= %d AND claim_until <= %d
                        AND NOT EXISTS (SELECT 1 FROM %i active WHERE active.peer = queue.peer AND active.claim_until > %d)
                        AND area_tag = %s AND area_id = %d ORDER BY id LIMIT 1",
                        self::table(), $peer, $now, $now, self::table(), $now, $tag, $area
                    ), ARRAY_A);
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current file delivery claims and retry deadlines before selecting work.
                    $candidate = $wpdb->get_row($wpdb->prepare(
                        "SELECT queue.* FROM %i queue WHERE peer = %s AND cancelled = 0 AND (payload_sent = 0 OR tic_sent = 0)
                        AND retry_after <= %d AND claim_until <= %d
                        AND NOT EXISTS (SELECT 1 FROM %i active WHERE active.peer = queue.peer AND active.claim_until > %d)
                        AND area_tag = %s AND area_id = %d AND delivery_kind = %s ORDER BY id LIMIT 1",
                        self::table(), $peer, $now, $now, self::table(), $now, $tag, $area, $kind
                    ), ARRAY_A);
                }
            if ($candidate && (!$job || (int) $candidate['id'] < (int) $job['id'])) {
                $job = $candidate;
            }
        }
        }
        if (!$job) {
            return [];
        }
        $claim = bin2hex(random_bytes(16));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically claim this delivery across workers.
        if (1 !== $wpdb->query($wpdb->prepare(
            'UPDATE %i SET claim_token = %s, claim_until = %d WHERE id = %d AND claim_until <= %d AND cancelled = 0 AND (payload_sent = 0 OR tic_sent = 0)',
            self::table(), $claim, $now + self::CLAIM_SECONDS, $job['id'], $now
        ))) {
            return [];
        }
        $job['claim_token'] = $claim;
        try {
            $offers = [];
            $base = ['hatch_id' => (int) $job['id'], 'claim' => $claim, 'address' => $peer,
                'mtime' => (int) $job['wire_time'], 'acknowledged' => false, 'resume_requests' => 0, 'status' => 'sending'];
            if (empty($job['payload_sent'])) {
                $bytes = CM_FIDO_Files::hatch_payload((int) $job['file_id'], ($job['delivery_kind'] ?? '') === 'relay');
                if (!is_string($bytes) || strlen($bytes) !== (int) $job['payload_bytes'] || hash('sha256', $bytes) !== $job['payload_sha']) {
                    throw new RuntimeException('Approved payload is unavailable or changed.');
                }
                $offers[] = $base + ['filename' => $job['payload_name'], 'bytes' => $bytes, 'kind' => 'file_echo_payload'];
            }
            if (empty($job['tic_sent']) && $slots > count($offers)) {
                $offers[] = $base + ['filename' => $job['tic_name'], 'bytes' => $job['tic_body'], 'kind' => 'file_echo_tic'];
            }
            return $offers;
        } catch (Throwable $error) {
            self::release((int) $job['id'], $claim, 'Approved payload is unavailable or changed.');
            return [];
        }
    }

    public static function acknowledge(array $offer): void
    {
        global $wpdb;
        $field = $offer['kind'] === 'file_echo_tic' ? 'tic_sent' : 'payload_sent';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update the live claim after the peer acknowledges it.
        if (1 !== $wpdb->update(self::table(), [$field => 1], ['id' => $offer['hatch_id'], 'claim_token' => $offer['claim']])) {
            throw new RuntimeException('Could not record the file echo acknowledgment.');
        }
    }

    public static function release(int $id, string $claim, string $error): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release or defer the live claim.
        $wpdb->update(self::table(), [
            'claim_token' => '', 'claim_until' => 0, 'retry_after' => $error === '' ? 0 : time() + self::RETRY_SECONDS,
            'last_error' => $error,
        ], ['id' => $id, 'claim_token' => $claim]);
    }

    public static function cancel(int $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cancel only an inactive delivery.
        return 1 === $wpdb->query($wpdb->prepare(
            'UPDATE %i SET cancelled = 1 WHERE id = %d AND claim_until <= %d AND cancelled = 0
            AND (payload_sent = 0 OR tic_sent = 0)', self::table(), $id, time()
        ));
    }

    public static function recent(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live delivery state across workers.
        return $wpdb->get_results($wpdb->prepare(
            'SELECT id, file_id, peer, area_tag, payload_name, payload_sent, tic_sent, last_error, cancelled, claim_until
            FROM %i ORDER BY id DESC LIMIT 50', self::table()
        ), ARRAY_A) ?: [];
    }
}
