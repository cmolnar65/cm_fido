<?php

defined('ABSPATH') || exit;

/** Private file-echo inbox. The transport supplies the authenticated link policy. */
final class CM_FIDO_TIC
{
    private const MAX_TIC = 65536;
    private const MAX_PAYLOAD = 10485760;
    private const RETENTION = 604800;
    private const MAX_RECORDS = 250;
    private const MAX_BYTES = 104857600;
    private const MAX_LINK_RECORDS = 125;
    private const MAX_LINK_BYTES = 52428800;

    public static function cli(array $args, array $options): void
    {
        if (!current_user_can('manage_options')) {
            WP_CLI::error('Run as a WordPress administrator using --user.');
        }
        if (count($args) !== 1 || !isset($options['link'], $options['from'], $options['to'], $options['map'])) {
            WP_CLI::error('Usage: wp cm-fido tic-stage <path> --link=<name> --from=<AKA> --to=<AKA> --map=<TAG:area-id> [--wire=<filename>]');
        }
        $areas = [];
        foreach (explode(',', (string) $options['map']) as $mapping) {
            if (!preg_match('/^([a-z0-9][a-z0-9._-]{0,79}):([1-9]\d*)$/iD', $mapping, $m)) {
                WP_CLI::error('Invalid file echo mapping.');
            }
            $areas[strtoupper($m[1])] = (int) $m[2];
        }
        try {
            $result = self::stage([
                'link' => strtolower((string) $options['link']),
                'from' => explode(',', (string) $options['from']),
                'to' => explode(',', (string) $options['to']),
                'areas' => $areas,
                'password' => getenv('CM_FIDO_TIC_PASSWORD') ?: '',
            ], (string) ($options['wire'] ?? basename($args[0])), $args[0]);
        } catch (Throwable $error) {
            WP_CLI::error($error->getMessage());
        }
        WP_CLI::log($result['status'] . ($result['duplicate_offer'] ? ' (repeat offer)' : ''));
    }

    private static function address(string $value, string $domain = ''): string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([a-z0-9._-]{1,64}))?$/iD', $value, $m)) {
            throw new InvalidArgumentException('Invalid FTN address.');
        }
        foreach ([1, 2, 3, 4] as $index) {
            if ((int) ($m[$index] ?? 0) > 65535) {
                throw new InvalidArgumentException('Invalid FTN address.');
            }
        }
        $address = (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3] . '.' . (int) ($m[4] ?? 0);
        $domain = strtolower($m[5] ?? $domain);
        return $domain === '' ? $address : $address . '@' . $domain;
    }

    private static function filename(string $value): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._ -]{0,127}$/iD', $value)
            || str_ends_with($value, '.') || str_ends_with($value, ' ')
            || preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:[. ]|$)/i', $value)) {
            throw new InvalidArgumentException('Unsafe file name.');
        }
        return strtolower($value);
    }

    /**
     * FTS-5006 fields needed at ingest. Unknown keywords and the link password
     * are deliberately excluded from the persistent receipt.
     */
    public static function parse(string $text, array $policy): array
    {
        if ($text === '' || strlen($text) > self::MAX_TIC || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Invalid TIC text.');
        }
        $fields = [];
        $repeated = ['desc', 'ldesc', 'path', 'seenby'];
        $single = ['area', 'origin', 'from', 'to', 'file', 'lfile', 'size', 'crc', 'pw', 'replaces', 'areadesc'];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (strlen($line) > 2048 || !preg_match('/^([a-z][a-z0-9_-]*)[ \t]+(.+)$/iD', trim($line), $m)) {
                throw new InvalidArgumentException('Malformed TIC line.');
            }
            $key = strtolower($m[1]);
            $key = $key === 'fullname' ? 'lfile' : $key;
            if (in_array($key, $repeated, true)) {
                $fields[$key][] = trim($m[2]);
            } elseif (in_array($key, $single, true)) {
                if (isset($fields[$key])) {
                    throw new InvalidArgumentException('Repeated TIC field.');
                }
                $fields[$key] = trim($m[2]);
            }
        }
        foreach (['area', 'origin', 'from', 'file', 'crc', 'path', 'seenby'] as $required) {
            if (empty($fields[$required])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field is a fixed literal key from the list above, not TIC input.
                throw new InvalidArgumentException('Missing TIC field ' . strtoupper($required) . '.');
            }
        }
        $tag = strtoupper($fields['area']);
        if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,79}$/D', $tag)) {
            throw new InvalidArgumentException('Invalid file echo tag.');
        }
        $domain = (string) ($policy['domain'] ?? '');
        $link_address = static fn(string $aka): string => self::address($aka, $domain);
        $from = $link_address($fields['from']);
        if (!in_array($from, array_map($link_address, $policy['from']), true)) {
            throw new InvalidArgumentException('TIC From is outside the authenticated link.');
        }
        if (isset($fields['to']) && !in_array($link_address($fields['to']), array_map($link_address, $policy['to']), true)) {
            throw new InvalidArgumentException('TIC To is outside the local link.');
        }
        $password = (string) ($policy['password'] ?? '');
        if ($password !== '' && !hash_equals(strtolower($password), strtolower($fields['pw'] ?? ''))) {
            throw new InvalidArgumentException('TIC password mismatch.');
        }
        $wire = self::filename($fields['file']);
        if (!preg_match('/^[a-z0-9_-]{1,8}(?:\.[a-z0-9_-]{1,3})?$/D', $wire)) {
            throw new InvalidArgumentException('TIC File must use an 8.3 name.');
        }
        $name = $fields['lfile'] ?? $fields['file'];
        $long = self::filename($name);
        $crc = strtolower($fields['crc']);
        if (!preg_match('/^[a-f0-9]{8}$/D', $crc)
            || (isset($fields['size']) && (!preg_match('/^\d{1,10}$/D', $fields['size']) || (int) $fields['size'] > self::MAX_PAYLOAD))) {
            throw new InvalidArgumentException('Invalid TIC CRC or size.');
        }
        foreach ($fields['path'] as $hop) {
            if (!preg_match('/^(\S+)\s+\d{1,12}(?:\s.*)?$/D', $hop, $m)) {
                throw new InvalidArgumentException('Invalid TIC Path.');
            }
            self::address($m[1]);
        }
        $seen = array_map([self::class, 'address'], $fields['seenby']);
        $description = implode("\n", array_merge($fields['desc'] ?? [], $fields['ldesc'] ?? []));
        if (function_exists('wp_check_invalid_utf8') && wp_check_invalid_utf8($description) === '' && $description !== '') {
            $description = function_exists('iconv') ? (iconv('CP437', 'UTF-8', $description) ?: '') : '';
        }
        return [
            'tag' => $tag, 'area' => (int) ($policy['areas'][$tag] ?? 0), 'from' => $from,
            'origin' => self::address($fields['origin']), 'names' => array_values(array_unique([$wire, $long])),
            'name' => $name, 'crc' => $crc, 'size' => isset($fields['size']) ? (int) $fields['size'] : null,
            'description' => function_exists('mb_strcut') ? mb_strcut($description, 0, 1800, 'UTF-8') : substr($description, 0, 1800), 'path' => $fields['path'], 'seenby' => $seen,
            'replaces' => $fields['replaces'] ?? '', 'area_description' => $fields['areadesc'] ?? '',
        ];
    }

    /** Admit one complete local object. Call only for a trusted, authorized feed. */
    public static function stage(array $policy, string $wire_name, string $source, ?callable $acknowledge = null): array
    {
        $link = (string) ($policy['link'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $link) || empty($policy['from']) || !isset($policy['to'], $policy['areas'])) {
            throw new InvalidArgumentException('Incomplete file echo link policy.');
        }
        $wire = self::filename($wire_name);
        $is_tic = str_ends_with($wire, '.tic');
        $size = is_file($source) && !is_link($source) ? filesize($source) : false;
        if (!$size || $size > ($is_tic ? self::MAX_TIC : self::MAX_PAYLOAD)) {
            throw new InvalidArgumentException('Object is empty, unavailable, or over its size limit.');
        }
        $root = self::root();
        if ($root === null) {
            throw new RuntimeException('Private file storage is unavailable.');
        }
        $lock_path = $root . '/inbox.lock';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a local stream for locking or bounded transfer in private storage.
        $lock = @fopen($lock_path, 'c');
        if ($lock && self::shared($root)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce local private or shared-group permissions.
            @chmod($lock_path, 0660);
        }
        if (!$lock || !flock($lock, LOCK_EX)) {
            if ($lock) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
                fclose($lock);
            }
            throw new RuntimeException('Could not lock the TIC inbox.');
        }
        $accepted = [];
        try {
            $records = self::records($root);
            self::expire($root, $records);
            $entry = ['link' => $link, 'wire' => $wire, 'type' => $is_tic ? 'tic' : 'payload',
                'status' => $is_tic ? 'waiting_payload' : 'waiting_tic', 'time' => time(),
                'peer' => (string) ($policy['peer'] ?? '')];
            if ($is_tic) {
                $text = file_get_contents($source, false, null, 0, self::MAX_TIC + 1);
                try {
                    $entry['tic'] = self::parse((string) $text, $policy);
                    if (!$entry['tic']['area'] && empty($policy['auto_create'])) {
                        $entry['status'] = 'quarantined';
                        $entry['reason'] = 'File echo is unmapped or unauthorized for this link.';
                    }
                } catch (InvalidArgumentException $error) {
                    $entry['status'] = 'invalid';
                    $entry['reason'] = $error->getMessage();
                }
            } else {
                $entry['bytes'] = $size;
                $entry['sha'] = hash_file('sha256', $source);
                $entry['crc'] = hash_file('crc32b', $source);
                if (!$entry['sha'] || !$entry['crc']) {
                    throw new RuntimeException('Could not read the payload.');
                }
            }
            $identity = $entry;
            unset($identity['time']);
            // Malformed receipts contain no TIC text or password-derived fingerprint.
            $id = hash('sha256', json_encode($identity, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            $duplicate = isset($records[$id]) && $records[$id]['status'] !== 'expired';
            if (!$duplicate) {
                $link_records = array_filter($records, static fn(array $record): bool => $record['link'] === $link);
                if (!isset($records[$id])
                    && (count($records) >= self::MAX_RECORDS || count($link_records) >= self::MAX_LINK_RECORDS)) {
                    throw new RuntimeException('TIC inbox receipt limit reached.');
                }
                if (!$is_tic) {
                    if (array_sum(array_column($records, 'bytes')) + $size > self::MAX_BYTES
                        || array_sum(array_column($link_records, 'bytes')) + $size > self::MAX_LINK_BYTES) {
                        throw new RuntimeException('TIC inbox byte limit reached.');
                    }
                    $blob = $root . '/' . $id . '.blob';
                    self::write_payload($source, $blob, $entry['sha'], $size);
                }
                self::save($root, $id, $entry);
                $records[$id] = $entry;
            }
            if ($acknowledge !== null) {
                $acknowledge();
            }
            try {
                self::pair($root, $records, $policy, $accepted);
            } catch (Throwable $error) {
                if ($acknowledge === null) {
                    throw $error;
                }
                return ['id' => $id, 'duplicate_offer' => $duplicate,
                    'processing_error' => 'Pairing could not finish. Staged objects are available for retry.'] + $records[$id];
            }
            return ['id' => $id, 'duplicate_offer' => $duplicate] + $records[$id];
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
            fclose($lock);
            // Processing a directory must never change the receipt or hold the inbox lock.
            foreach ($accepted as $file_id) {
                if (class_exists('CM_FIDO_Nodelist')) {
                    CM_FIDO_Nodelist::accepted_tic($file_id);
                }
            }
        }
    }

    private static function write_payload(string $source, string $blob, string $sha, int $bytes): void
    {
        $temporary = $blob . '.part';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a local stream for locking or bounded transfer in private storage.
        $input = fopen($source, 'rb');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a local stream for locking or bounded transfer in private storage.
        $output = fopen($temporary, 'wb');
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce local private or shared-group permissions.
            if (!$input || !$output || !chmod($temporary, self::shared(dirname($blob)) ? 0640 : 0600)
                || stream_copy_to_stream($input, $output, $bytes + 1) !== $bytes || !fflush($output)
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically publish the verified local staging file.
                || hash_file('sha256', $temporary) !== $sha || !rename($temporary, $blob)) {
                throw new RuntimeException('Could not persist a complete payload.');
            }
        } finally {
            if ($input) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
                fclose($input);
            }
            if ($output) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
                fclose($output);
            }
            if (is_file($temporary)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local staging and preserve the deletion result.
                unlink($temporary);
            }
        }
    }

    private static function pair(string $root, array &$records, array $policy, array &$accepted): void
    {
        $link = $policy['link'];
        foreach ($records as $id => $entry) {
            if ($entry['link'] !== $link || $entry['type'] !== 'tic'
                || !in_array($entry['status'], ['waiting_payload', 'mismatch', 'ambiguous'], true)) {
                continue;
            }
            $tic = $entry['tic'];
            // Apply the current link's routing rules when the counterpart arrives.
            $tic['area'] = (int) ($policy['areas'][$tic['tag']] ?? 0);
            $tic['auto_create'] = !empty($policy['auto_create']);
            if (!$tic['area'] && !$tic['auto_create']) {
                $entry['status'] = 'quarantined';
                $entry['reason'] = 'File echo is unmapped or unauthorized for this link.';
                self::save($root, $id, $entry);
                $records[$id] = $entry;
                continue;
            }
            $candidates = [];
            $matched_name = false;
            foreach ($records as $payload_id => $payload) {
                if ($payload['link'] !== $link || $payload['type'] !== 'payload'
                    || $payload['status'] === 'expired' || !in_array($payload['wire'], $tic['names'], true)
                    || !is_file($root . '/' . $payload_id . '.blob')) {
                    continue;
                }
                $matched_name = true;
                if ($payload['crc'] === $tic['crc'] && ($tic['size'] === null || $payload['bytes'] === $tic['size'])) {
                    $candidates[$payload['sha']] = $payload_id;
                }
            }
            if (count($candidates) === 1) {
                $payload_id = reset($candidates);
                $payload = $records[$payload_id];
                $result = CM_FIDO_Files::queue_tic($tic, $root . '/' . $payload_id . '.blob', $payload);
                $entry['status'] = $result['status'];
                $entry['file_id'] = $result['file_id'];
                if (in_array($entry['status'], ['pending_review', 'duplicate', 'transit'], true)) {
                    $payload['status'] = 'paired';
                    self::save($root, $payload_id, $payload);
                    $records[$payload_id] = $payload;
                }
            } else {
                $entry['status'] = $candidates ? 'ambiguous' : ($matched_name ? 'mismatch' : 'waiting_payload');
            }
            self::save($root, $id, $entry);
            $records[$id] = $entry;
            if (!empty($policy['peer']) && !empty($entry['file_id'])
                && in_array($entry['status'], ['pending_review', 'duplicate', 'transit'], true)) {
                $accepted[(int) $entry['file_id']] = (int) $entry['file_id'];
            }
        }
    }

    private static function shared(string $directory): bool
    {
        return ((fileperms($directory) ?: 0) & 02000) !== 0;
    }

    private static function root(bool $create = true): ?string
    {
        $storage = CM_FIDO_Files::tic_storage();
        if (!$storage) {
            return null;
        }
        $root = $storage . '/tic-inbox';
        if (is_link($root)) {
            return null;
        }
        if (!is_dir($root)) {
            $mode = self::shared($storage) ? 02770 : 0700;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the local private spool with explicit permissions.
            if (!$create || (!@mkdir($root, $mode) && !is_dir($root))) {
                return null;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce local private or shared-group permissions.
            @chmod($root, $mode);
        }
        return $root;
    }

    private static function records(string $root): array
    {
        $records = [];
        foreach (glob($root . '/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            if (preg_match('/^[a-f0-9]{64}$/D', $id) && !is_link($path)) {
                $entry = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
                $records[$id] = $entry;
            }
        }
        return $records;
    }

    private static function save(string $root, string $id, array $record): void
    {
        $path = $root . '/' . $id . '.json';
        $temp = $path . '.part';
        $json = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.rename_rename -- Enforce local private or shared-group permissions. Atomically publish the verified local staging file.
        if (file_put_contents($temp, $json) !== strlen($json) || !chmod($temp, self::shared($root) ? 0640 : 0600) || !rename($temp, $path)) {
            throw new RuntimeException('Could not persist the TIC receipt.');
        }
    }

    private static function expire(string $root, array &$records): void
    {
        $now = time();
        foreach ($records as $id => $entry) {
            $age = $now - $entry['time'];
            if ($age < self::RETENTION) {
                continue;
            }
            if ($entry['type'] === 'payload') {
                $blob = $root . '/' . $id . '.blob';
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local staging and preserve the deletion result.
                if (is_file($blob) && !unlink($blob)) {
                    continue;
                }
                unset($entry['bytes']);
            }
            if ($age >= self::RETENTION * 2) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local staging and preserve the deletion result.
                if (unlink($root . '/' . $id . '.json')) {
                    unset($records[$id]);
                }
                continue;
            }
            if (in_array($entry['status'], ['waiting_tic', 'waiting_payload', 'ambiguous', 'mismatch'], true)) {
                $entry['status'] = 'expired';
            } elseif ($entry['type'] === 'payload') {
                $entry['status'] = 'expired';
            }
            self::save($root, $id, $entry);
            $records[$id] = $entry;
        }
    }

    public static function review(): array
    {
        $root = self::root(false);
        if (!$root || !is_readable($root)) {
            return [];
        }
        $records = self::records($root);
        uasort($records, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
        return $records;
    }
}
