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
    private static function timestamp(string $line,array $fields): int|false
    {
        $event=json_decode($line,true);
        foreach ($fields as $field) {
            if (is_string($event[$field] ?? null) && ($at=strtotime($event[$field]))!==false) return $at;
        }
        return false;
    }

    /** Metadata-only preview. Large or changing files are marked partial. */
    public static function preview_log(string $path,int $days,array $fields,int $now): ?array
    {
        if ($days<1) return ['count'=>0,'oldest'=>0,'newest'=>0,'partial'=>false];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The local log preview uses a bounded descriptor read in the standalone worker.
        if (is_link($path) || !is_file($path) || !($file=@fopen($path,'rb'))) return null;
        $count=$oldest=$newest=$scanned=0;
        $cutoff=$now-$days*86400;
        try {
            while ($scanned<8388608 && ($line=fgets($file,1048577))!==false) {
                $scanned+=strlen($line);
                if (!str_ends_with($line,"\n") && !feof($file)) break;
                $at=self::timestamp($line,$fields);
                if ($at===false || $at>=$cutoff) continue;
                ++$count;
                $oldest=$oldest ? min($oldest,$at) : $at;
                $newest=max($newest,$at);
            }
            $partial=!feof($file);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the log preview descriptor on every exit.
            fclose($file);
        }
        return compact('count','oldest','newest','partial');
    }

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
                    $timestamp=self::timestamp($line,$date_fields);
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
        return self::binkp_partials($directory,$days,$now,false)['count'];
    }

    public static function binkp_partials(string $directory,int $days,int $now,bool $preview=true): array
    {
        $count=$oldest=$newest=0;
        $partial=false;
        if ($days < 1) {
            return compact('count','oldest','newest','partial');
        }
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
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unlink only the validated local inode while the worker holds its exclusive lock.
                    && $opened['mtime'] < $now - $days * 86400 && ($preview || @unlink($path))) {
                    ++$count;
                    $oldest=$oldest ? min($oldest,$opened['mtime']) : $opened['mtime'];
                    $newest=max($newest,$opened['mtime']);
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local retention preserves advisory locks, permissions, and atomic replacement.
            fclose($handle);
        }
        return compact('count','oldest','newest','partial');
    }
}
