<?php
declare(strict_types=1);

/** Short-lived node presence shared by the Port 1 and Port 2 workers. */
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
        foreach (self::read() as $entry) {
            if ($entry['expires'] > time()) {
                $users[] = $entry['call'] . ' ' . $entry['transport'];
            }
        }
        sort($users, SORT_NATURAL | SORT_FLAG_CASE);
        return $users;
    }

    private static function read(): array
    {
        $bytes = @file_get_contents(self::path(), false, null, 0, 32768);
        $state = is_string($bytes) ? json_decode($bytes, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function path(): string
    {
        return getenv('CM_FIDO_TERMINAL_STATE') ?: '/var/lib/cm-fido-packet/terminal-activity.json';
    }

    private static function update(callable $change)
    {
        $path = self::path();
        $mask = umask(0077);
        try {
            $lock = @fopen($path . '.lock', 'c');
            if ($lock === false) {
                return null;
            }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    return null;
                }
                $state = self::read();
                $now = time();
                $state = array_filter($state, static function (array $entry) use ($now): bool {
                    return $entry['expires'] > $now;
                });
                if (!$change($state)) {
                    return false;
                }
                $bytes = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);
                $temporary = $path . '.tmp.' . getmypid();
                if ($bytes === false || @file_put_contents($temporary, $bytes) !== strlen($bytes) || !@rename($temporary, $path)) {
                    @unlink($temporary);
                    return null;
                }
                return true;
            } finally {
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }
}
