<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Private, optional radio activity journal. Adapters pass only observed facts. */
final class CM_FIDO_Radio_Archive
{
    public const DRIVERS = ['js8', 'js8net', 'js8modem'];
    private const MAX_LINE = 262144;
    private array $policy;
    private int $failures = 0;
    private ?int $lastWrite = null;
    private ?string $error = null;

    public function __construct(private int $port, private string $driver, array $card, private string $directory = '')
    {
        $this->policy = self::policy(($card['driver'] ?? '') === $driver ? $card : []);
    }

    public static function directory(): string
    {
        return defined('CM_FIDO_RADIO_ARCHIVE_DIR') ? (string) CM_FIDO_RADIO_ARCHIVE_DIR
            : CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/radio-archive';
    }

    public static function policy(array $card): array
    {
        $supported = in_array($card['driver'] ?? '', self::DRIVERS, true);
        return [
            'radio_log_enabled' => $supported && !empty($card['radio_log_enabled']),
            'radio_log_rx' => !empty($card['radio_log_rx']),
            'radio_log_tx' => !empty($card['radio_log_tx']),
            'radio_log_overheard' => !empty($card['radio_log_overheard']),
            'radio_log_content' => !empty($card['radio_log_content']),
            'radio_log_events' => !empty($card['radio_log_events']),
            'radio_log_days' => max(0, min(3650, (int) ($card['radio_log_days'] ?? 365))),
        ];
    }

    public function configure(array $card, int $now, string $local): void
    {
        $enabled = $this->policy['radio_log_enabled'];
        $next = self::policy(($card['driver'] ?? '') === $this->driver ? $card : []);
        if ($enabled && !$next['radio_log_enabled']) {
            $this->event('EVENT', 'archive.stop', $now, ['local' => $local]);
        }
        $this->policy = $next;
        if (!$enabled && $next['radio_log_enabled']) {
            $this->event('EVENT', 'archive.start', $now, ['local' => $local]);
        }
    }

    public function status(): array
    {
        return ['enabled' => $this->policy['radio_log_enabled'], 'last_write' => $this->lastWrite,
            'failures' => $this->failures, 'error' => $this->error];
    }

    /** Only a narrow, typed set of fields can reach disk; no credentials or raw API JSON. */
    public function event(string $direction, string $kind, int $now, array $data = [], bool $overheard = false): void
    {
        $flag = ['RX' => 'radio_log_rx', 'TX' => 'radio_log_tx', 'EVENT' => 'radio_log_events'][$direction] ?? '';
        if (!$this->policy['radio_log_enabled'] || $flag === '' || !$this->policy[$flag]
            || ($direction === 'RX' && $overheard && !$this->policy['radio_log_overheard'])
            || !in_array($this->driver, self::DRIVERS, true) || $this->port < 3 || $this->port > 255) {
            return;
        }
        $row = ['version' => 1, 'time' => $now, 'port' => $this->port, 'driver' => $this->driver,
            'direction' => $direction, 'kind' => $kind, 'overheard' => $overheard];
        foreach (['local', 'from', 'to', 'grid', 'status', 'origin', 'mode', 'request_id', 'operator', 'dial_source', 'trace_id', 'transaction_id', 'route', 'command', 'reason', 'bid', 'mail_id', 'recipient_user_id', 'recipient', 'ack_pending', 'rf_utc_ms'] as $key) {
            if (is_string($data[$key] ?? null) || is_int($data[$key] ?? null)) {
                $row[$key] = substr((string) $data[$key], 0, 120);
            }
        }
        foreach (['dial', 'frequency', 'offset', 'snr', 'speed', 'power'] as $key) {
            if (is_int($data[$key] ?? null) || (is_float($data[$key] ?? null) && is_finite($data[$key]))) {
                $row[$key] = $data[$key];
            }
        }
        if ($this->policy['radio_log_content'] && is_string($data['text'] ?? null)) {
            $row['text'] = substr($data['text'], 0, 16384);
        }
        try {
            $this->append($row);
            $this->lastWrite = $now;
            $this->error = null;
        } catch (Throwable $e) {
            // Logging must not interrupt radio processing. Never put RF content in diagnostics.
            $this->failures++;
            if ($this->error === null) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface private worker archive failure without recording RF text.
                error_log('Radio activity archive write failed on logical port ' . $this->port);
            }
            $this->error = 'write_failed';
        }
    }

    /** Resolve the storage boundary, including symlinked content and document roots. */
    private static function privateDirectory(string $directory, bool $allowMissing = false): ?string
    {
        if (!str_starts_with($directory, DIRECTORY_SEPARATOR) || strpos($directory, "\0") !== false
            || preg_match('~(?:^|/)\.\.?(?:/|$)~', $directory)) {
            return null;
        }
        $path = rtrim($directory, DIRECTORY_SEPARATOR);
        $candidate = $path;
        $suffix = '';
        while ($allowMissing && !file_exists($candidate) && !is_link($candidate)) {
            $parent = dirname($candidate);
            if ($parent === $candidate) { return null; }
            $suffix = DIRECTORY_SEPARATOR . basename($candidate) . $suffix;
            $candidate = $parent;
        }
        $resolved = realpath($candidate);
        if ($resolved === false || !is_dir($resolved)) { return null; }
        $resolved = rtrim($resolved, DIRECTORY_SEPARATOR) . $suffix;
        if ($resolved === '' || $resolved === DIRECTORY_SEPARATOR) { return null; }
        $roots = [ABSPATH];
        if (defined('WP_CONTENT_DIR')) { $roots[] = WP_CONTENT_DIR; }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the filesystem path exactly; validate it and resolve with realpath below.
        $documentRoot = is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? wp_unslash($_SERVER['DOCUMENT_ROOT']) : '';
        if ($documentRoot !== '') {
            if (strpos($documentRoot, "\0") !== false || !str_starts_with($documentRoot, DIRECTORY_SEPARATOR)) {
                return null;
            }
            $roots[] = $documentRoot;
        }
        foreach ($roots as $root) {
            $public = realpath($root);
            if ($public !== false && ($resolved === $public
                || str_starts_with($resolved, rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                return null;
            }
        }
        return $resolved;
    }

    private function append(array $row): void
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- Local private worker state requires locked, bounded append operations; WP_Filesystem is not a locking API.
        if ($this->directory === '') {
            $this->directory = self::directory();
        }
        if (self::privateDirectory($this->directory, true) === null) {
            throw new RuntimeException('Archive must be outside public web directories');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Archive directory unavailable');
        }
        $resolved = self::privateDirectory($this->directory);
        if ($resolved === null) {
            throw new RuntimeException('Archive must be outside public web directories');
        }
        $path = $resolved . '/port-' . $this->port . '-' . $this->driver . '-' . gmdate('Y-m-d', $row['time']) . '.jsonl';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Archive path is not a regular file');
        }
        $payload = json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $line = json_encode(['sha256' => hash('sha256', $payload), 'record' => $payload], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        $new = !is_file($path);
        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            throw new RuntimeException('Archive unavailable');
        }
        try {
            if ($new && !@chmod($path, 0640)) {
                throw new RuntimeException('Archive permissions unavailable');
            }
            if (!flock($fp, LOCK_EX) || fseek($fp, 0, SEEK_END) !== 0) {
                throw new RuntimeException('Archive lock unavailable');
            }
            $start = ftell($fp);
            // If a crash left an incomplete last record, separate it from the next one.
            if ($start === false) {
                throw new RuntimeException('Archive position unavailable');
            }
            if ($start > 0) {
                fseek($fp, -1, SEEK_END);
                $tail = fread($fp, 1);
                fseek($fp, 0, SEEK_END);
                if ($tail !== "\n") {
                    $line = "\n" . $line;
                }
            }
            if (fwrite($fp, $line) !== strlen($line) || !fflush($fp)) {
                ftruncate($fp, $start);
                throw new RuntimeException('Archive append incomplete');
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }

    /** Returns only recognized daily files, never a path supplied by a request. */
    public static function files(string $directory, int $port = 0, string $from = '', string $to = ''): array
    {
        $files = [];
        $directory = self::privateDirectory($directory);
        if ($directory === null) { return []; }
        foreach (glob($directory . '/port-*-*.jsonl') ?: [] as $path) {
            if (is_link($path) || !is_file($path) || !preg_match('/^port-([0-9]{1,3})-(js8|js8net|js8modem)-(\d{4}-\d{2}-\d{2})\.jsonl$/D', basename($path), $m)
                || (int) $m[1] < 3 || (int) $m[1] > 255 || ($port && $port !== (int) $m[1])
                || ($from !== '' && $m[3] < $from) || ($to !== '' && $m[3] > $to)) {
                continue;
            }
            [$year, $month, $day] = array_map('intval', explode('-', $m[3]));
            if (!checkdate($month, $day, $year)) { continue; }
            $files[] = ['path' => $path, 'port' => (int) $m[1], 'driver' => $m[2], 'date' => $m[3]];
        }
        usort($files, static fn(array $a, array $b): int => ($b['date'] <=> $a['date']) ?: ([$a['port'], $a['driver']] <=> [$b['port'], $b['driver']]));
        return $files;
    }

    public static function storage(string $directory): array
    {
        $totals = [];
        foreach (self::files($directory) as $file) {
            $port = $file['port'];
            $totals[$port] = ($totals[$port] ?? 0) + (int) @filesize($file['path']);
        }
        ksort($totals);
        return $totals;
    }

    /** Retain complete UTC days; disabled/removed ports and indefinite retention are never pruned. */
    public static function maintain(string $directory, array $cards, int $now): int
    {
        $removed = 0;
        foreach (self::expiredFiles($directory,$cards,$now) as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only an expired, recognized private archive day.
            if (@unlink($file['path'])) {
                $removed++;
            } else {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Report retention failure without exposing private RF content.
                error_log('Radio activity archive retention failed on logical port ' . $file['port']);
            }
        }
        return $removed;
    }

    public static function expiredFiles(string $directory,array $cards,int $now): iterable
    {
        foreach (self::files($directory) as $file) {
            $card = $cards[$file['port']] ?? [];
            $policy = self::policy($card);
            if (!$policy['radio_log_enabled'] || empty($card['enabled']) || ($card['driver'] ?? '') !== $file['driver']
                || $policy['radio_log_days'] === 0 || $file['date'] >= gmdate('Y-m-d', $now - $policy['radio_log_days'] * 86400)) {
                continue;
            }
            yield $file;
        }
    }

    /** Stream records. Invalid, unreadable or incomplete data is explicitly reported, not silently accepted. */
    public static function rows(string $directory, array $filters): Generator
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- Stream local private journal under a shared lock.
        foreach (self::files($directory, $filters['port'], $filters['from'], $filters['to']) as $file) {
            $fp = @fopen($file['path'], 'rb');
            if ($fp === false) {
                yield self::invalid($file);
                continue;
            }
            try {
                if (!flock($fp, LOCK_SH)) {
                    yield self::invalid($file);
                    continue;
                }
                try {
                    $snapshot = fstat($fp);
                    $end = (int) ($snapshot['size'] ?? 0);
                } finally {
                    flock($fp, LOCK_UN);
                }
                while (ftell($fp) < $end) {
                    if (!flock($fp, LOCK_SH)) {
                        yield self::invalid($file);
                        break;
                    }
                    try {
                        $line = fgets($fp, min(self::MAX_LINE, $end - ftell($fp) + 1));
                        $complete = $line !== false && str_ends_with($line, "\n");
                        if ($line !== false && !$complete) {
                            // Consume the rest of an oversized or partial record without unbounded memory.
                            while (ftell($fp) < $end && ($part = fgets($fp, min(self::MAX_LINE, $end - ftell($fp) + 1))) !== false && !str_ends_with($part, "\n")) {}
                        }
                    } finally {
                        flock($fp, LOCK_UN);
                    }
                    if ($line === false) {
                        break;
                    }
                    $envelope = json_decode($line, true, 8);
                    $payload = is_array($envelope) ? ($envelope['record'] ?? null) : null;
                    $digest = is_array($envelope) ? ($envelope['sha256'] ?? null) : null;
                    $row = is_string($payload) ? json_decode($payload, true, 8) : null;
                    if (!$complete || !is_string($digest) || !is_string($payload) || !hash_equals(hash('sha256', $payload), $digest)
                        || !is_array($row) || ($row['version'] ?? null) !== 1 || ($row['port'] ?? null) !== $file['port']
                        || ($row['driver'] ?? null) !== $file['driver'] || !is_int($row['time'] ?? null)) {
                        yield self::invalid($file);
                        continue;
                    }
                    if (self::matches($row, $filters)) {
                        yield $row;
                    }
                }
            } finally {
                fclose($fp);
            }
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }

    private static function invalid(array $file): array
    {
        return ['time' => strtotime($file['date'] . ' UTC'), 'port' => $file['port'], 'driver' => $file['driver'],
            'direction' => 'EVENT', 'kind' => 'archive.integrity_error', 'status' => 'invalid_or_unreadable_record'];
    }

    public static function matches(array $row, array $filters): bool
    {
        return ($filters['direction'] === '' || $filters['direction'] === ($row['direction'] ?? ''))
            && ($filters['band'] === '' || $filters['band'] === self::band($row))
            && ($filters['call'] === '' || in_array($filters['call'], array_map('strtoupper', array_map('strval',
                [$row['local'] ?? '', $row['from'] ?? '', $row['to'] ?? ''])), true))
            && ($filters['search'] === '' || stripos((string) ($row['text'] ?? ''), $filters['search']) !== false);
    }

    public static function band(array $row): string
    {
        $frequency = $row['dial'] ?? $row['frequency'] ?? null;
        return CM_FIDO_JS8_Received::band(is_numeric($frequency) ? (int) $frequency : null);
    }

    /** Spreadsheet-safe CSV text (never evaluate an RF message as a spreadsheet formula). */
    public static function csvValue($value): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        return preg_match('/^\s*[=+@-]/u', $value) || preg_match('/^[\x00-\x1f]/', $value) ? "'" . $value : $value;
    }
}
