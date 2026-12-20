<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Terminal presence and Port 2 heard history shared by both workers. */
final class CM_FIDO_Packet_Terminal_Activity
{
    public static function presence(string $id, string $call, string $transport): bool
    {
        return self::update(static function (array &$state) use ($id, $call, $transport): bool {
            $state[$id] = ['call' => $call, 'transport' => $transport, 'expires' => time() + 45];
            return true;
        }) === true;
    }

    public static function leave(string $id): void
    {
        self::update(static function (array &$state) use ($id): bool {
            if (!isset($state[$id])) {
                return false;
            }
            unset($state[$id]);
            return true;
        });
    }

    public static function users(): array
    {
        $users = [];
        foreach (self::read(self::path()) as $entry) {
            if ($entry['expires'] > time()) {
                $users[] = $entry['call'] . ' ' . $entry['transport'];
            }
        }
        sort($users, SORT_NATURAL | SORT_FLAG_CASE);
        return $users;
    }

    /** Store only the latest authenticated activity per callsign across Port 2 transports. */
    public static function recordHeard(string $call, string $transport, int $heard): bool
    {
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/D', $call)
            || !in_array($transport, ['Telnet', 'SSH', 'BPQTermTCP', 'Web'], true)) {
            return false;
        }
        $result = self::mutate(self::heardPath(), static function (array &$state) use ($call, $transport, $heard): bool {
            $when = gmdate('c', $heard);
            if (($state[$call]['last_heard'] ?? '') >= $when) {
                return false;
            }
            $state[$call] = ['callsign' => $call, 'transport' => $transport, 'last_heard' => $when];
            uasort($state, static fn(array $left, array $right): int => strcmp($right['last_heard'], $left['last_heard']));
            $state = array_slice($state, 0, 128, true);
            return true;
        });
        return $result !== null;
    }

    public static function heardRows(): array
    {
        return self::read(self::heardPath());
    }

    private static function heardPath(): string
    {
        return getenv('CM_FIDO_PORT2_MHEARD') ?: '/var/lib/cm-fido-packet/port2-mheard.json';
    }

    private static function read(string $path): array
    {
        $bytes = @file_get_contents($path, false, null, 0, 32768);
        $state = is_string($bytes) ? json_decode($bytes, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function path(): string
    {
        return getenv('CM_FIDO_TERMINAL_STATE') ?: '/var/lib/cm-fido-packet/terminal-activity.json';
    }

    private static function update(callable $change)
    {
        return self::mutate(self::path(), static function (array &$state) use ($change): bool {
            $now = time();
            $state = array_filter($state, static fn(array $entry): bool => $entry['expires'] > $now);
            return $change($state);
        });
    }

    private static function mutate(string $path, callable $change): ?bool
    {
        $mask = umask(0077);
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a local handle for the cross-worker advisory lock.
            $lock = @fopen($path . '.lock', 'c');
            if ($lock === false) {
                return null;
            }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    return null;
                }
                $state = self::read($path);
                if (!$change($state)) {
                    return false;
                }
                $bytes = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);
                $temporary = $path . '.tmp.' . getmypid();
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish a complete activity snapshot with a same-directory atomic rename.
                if ($bytes === false || @file_put_contents($temporary, $bytes) !== strlen($bytes) || !@rename($temporary, $path)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the exact temporary snapshot after an unsuccessful write.
                    @unlink($temporary);
                    return null;
                }
                return true;
            } finally {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the lock handle after releasing the advisory lock.
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }
}
