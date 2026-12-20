<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Apply the shared policy to the actual paths opened by the running workers. */
final class CM_FIDO_File_Retention
{
    public static function policy(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM %i WHERE option_name=%s",
            $wpdb->options, 'cm_fido_settings'
        ));
        return (array) maybe_unserialize($raw);
    }

    private static function with_log_lock(string $path, callable $work, bool $append = false): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local retention preserves advisory locks, permissions, and atomic replacement.
        $lock = @fopen($path . '.retention.lock', 'c+b');
        if ($lock === false) {
            return $append && $work();
        }
        try {
            return flock($lock, LOCK_EX) && $work();
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
            fclose($lock);
        }
    }

    public static function append(string $path, string $line): bool
    {
        return self::with_log_lock($path, static function () use ($path, $line): bool {
            return @file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === strlen($line);
        }, true);
    }

    /** Remove only records with a known timestamp older than the cutoff. */
    public static function prune_log(string $path, int $days, array $date_fields, int $now): bool
    {
        if ($days < 1 || is_link($path) || !is_file($path)) {
            return true;
        }
        $cutoff = $now - $days * 86400;
        return self::with_log_lock($path, static function () use ($path, $date_fields, $cutoff): bool {
            if (is_link($path) || !is_file($path)) {
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local retention preserves advisory locks, permissions, and atomic replacement.
            $input = @fopen($path, 'rb');
            if ($input === false) {
                return false;
            }
            $temporary = dirname($path) . '/.' . basename($path) . '.retention-' . bin2hex(random_bytes(8));
            $output = null;
            try {
                $mode = fstat($input)['mode'] & 0777;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local retention preserves advisory locks, permissions, and atomic replacement.
                $output = @fopen($temporary, 'xb');
                if ($output === false) {
                    return false;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local retention preserves advisory locks, permissions, and atomic replacement.
                @chmod($temporary, $mode & 0660);
                $pruned = false;
                while (($line = fgets($input)) !== false) {
                    $event = json_decode($line, true);
                    $timestamp = false;
                    foreach ($date_fields as $field) {
                        if (is_string($event[$field] ?? null)) {
                            $timestamp = strtotime($event[$field]);
                            if ($timestamp !== false) {
                                break;
                            }
                        }
                    }
                    if ($timestamp !== false && $timestamp < $cutoff) {
                        $pruned = true;
                        continue;
                    }
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local retention preserves advisory locks, permissions, and atomic replacement.
                    if (fwrite($output, $line) !== strlen($line)) {
                        return false;
                    }
                }
                if (!feof($input) || !fflush($output)) {
                    return false;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
                fclose($output);
                $output = null;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local retention preserves advisory locks, permissions, and atomic replacement.
                return !$pruned || @rename($temporary, $path);
            } finally {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
                fclose($input);
                if (is_resource($output)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
                    fclose($output);
                }
                if (is_file($temporary)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local retention preserves advisory locks, permissions, and atomic replacement.
                    @unlink($temporary);
                }
            }
        });
    }

    /** BinkP never resumes these random-name temporary writes across sessions. */
    public static function prune_binkp_partials(string $directory, int $days, int $now): int
    {
        if ($days < 1) {
            return 0;
        }
        $removed = 0;
        foreach (glob($directory . '/{.cm-fido-,inbound-}*.part', GLOB_BRACE) ?: [] as $path) {
            if (!preg_match('/^(?:\.cm-fido-|inbound-)[0-9]{14}-[a-f0-9]{16}\.part$/D', basename($path))
                || is_link($path) || !is_file($path) || (filemtime($path) ?: $now) >= $now - $days * 86400) {
                continue;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local retention preserves advisory locks, permissions, and atomic replacement.
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $opened = fstat($handle);
                $named = @lstat($path);
                if ($opened && $named && $opened['ino'] === $named['ino'] && $opened['dev'] === $named['dev']
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local retention preserves advisory locks, permissions, and atomic replacement.
                    && $opened['mtime'] < $now - $days * 86400 && @unlink($path)) {
                    ++$removed;
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
            fclose($handle);
        }
        return $removed;
    }
}
