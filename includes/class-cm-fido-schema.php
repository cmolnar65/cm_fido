<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Verify the actual plugin schema rather than trusting dbDelta's change descriptions. */
final class CM_FIDO_Schema
{
    private const CHECK_VERSION = '1';
    private static array $repaired = [];

    private static function key(string $option): string
    {
        return $option . '_verified';
    }

    public static function current(string $option, string $version): bool
    {
        return (string) get_option($option, '') === $version
            && get_option(self::key($option), '') === self::CHECK_VERSION . ':' . $version;
    }

    public static function mark(string $option, string $version): void
    {
        unset(self::$repaired[$option]);
        update_option($option, $version, false);
        // Only certify the version if the option itself was successfully persisted.
        if ((string) get_option($option, '') === $version) {
            update_option(self::key($option), self::CHECK_VERSION . ':' . $version, false);
        }
    }

    public static function invalidate(string $option, string $version): void
    {
        if ($option === '') {
            return;
        }
        delete_option(self::key($option));
        // A previously advertised current schema was found incomplete. Never delete
        // an older version: existing upgrade paths may need it for data migrations.
        if ((string) get_option($option, '') === $version) {
            delete_option($option);
        }
    }

    /** Avoid replaying historical data migrations on a healthy legacy schema. */
    public static function needsMigration(string $option, string $version): bool
    {
        return (string) get_option($option, '') !== $version || !empty(self::$repaired[$option]);
    }

    /** The SQL is developer-authored dbDelta DDL, never request input. */
    public static function apply(string $sql, string $option = '', string $version = ''): bool
    {
        global $wpdb;
        // WordPress may print database errors during activation with WP_DEBUG enabled.
        // Preserve the caller's suppression setting; verify the result independently.
        $previous = $wpdb->suppress_errors(true);
        try {
            if ($option !== '' && (string) get_option($option, '') === $version && self::complete($sql)) {
                return true;
            }
            if ($option !== '') {
                self::$repaired[$option] = true;
            }
            dbDelta($sql);
            $ok = self::complete($sql);
        } finally {
            $wpdb->suppress_errors($previous);
        }
        if (!$ok) {
            self::invalidate($option, $version);
        }
        return $ok;
    }

    /** All declared column names and ordered, appropriately unique keys must exist. */
    public static function complete(string $sql): bool
    {
        global $wpdb;
        if (!preg_match('/\ACREATE TABLE\s+([A-Za-z0-9_]+)\s*\(\s*\n(.*?)\n\s*\)/is', trim($sql), $match)) {
            return false;
        }
        $table = $match[1];
        $columns = [];
        $keys = [];
        foreach (explode("\n", $match[2]) as $line) {
            $line = rtrim(trim($line), ',');
            if (preg_match('/\A(PRIMARY KEY|UNIQUE KEY|KEY)\s*(?:([A-Za-z0-9_]+)\s*)?\((.+)\)\z/i', $line, $key)) {
                $name = strtoupper($key[1]) === 'PRIMARY KEY' ? 'primary' : strtolower($key[2]);
                $parts = [];
                foreach (explode(',', $key[3]) as $part) {
                    if (!preg_match('/\A([A-Za-z0-9_]+)(?:\((\d+)\))?\z/', trim($part), $field)) {
                        return false;
                    }
                    $parts[] = [strtolower($field[1]), isset($field[2]) ? (int) $field[2] : null];
                }
                $keys[$name] = ['unique' => strtoupper($key[1]) !== 'KEY', 'parts' => $parts];
            } elseif (preg_match('/\A([A-Za-z0-9_]+)\s+[A-Za-z]/', $line, $column)) {
                $columns[] = strtolower($column[1]);
            } else {
                return false;
            }
        }
        if ($columns === [] || $keys === []) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect live schema after dbDelta, not cached metadata.
        $actualColumns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($actualColumns)) {
            return false;
        }
        $fields = array_map('strtolower', array_column($actualColumns, 'Field'));
        if (array_diff($columns, $fields) !== []) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect actual indexes, including unique constraints and column order.
        $actualIndexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($actualIndexes)) {
            return false;
        }
        $actual = [];
        foreach ($actualIndexes as $index) {
            $name = strtolower((string) $index['Key_name']);
            $actual[$name]['unique'] = (int) $index['Non_unique'] === 0;
            $actual[$name]['parts'][(int) $index['Seq_in_index']] = [
                strtolower((string) $index['Column_name']), isset($index['Sub_part']) ? (int) $index['Sub_part'] : null,
            ];
        }
        foreach ($keys as $name => $required) {
            if (!isset($actual[$name]) || ($required['unique'] && !$actual[$name]['unique'])) {
                return false;
            }
            $parts = $actual[$name]['parts'];
            ksort($parts);
            $parts = array_values($parts);
            if (count($parts) !== count($required['parts'])) {
                return false;
            }
            foreach ($required['parts'] as $i => [$column, $prefix]) {
                // dbDelta treats existing subparts as equivalent. Accept a longer
                // non-unique prefix or a full index, but not a shorter one.
                $actualPrefix = $parts[$i][1];
                if ($parts[$i][0] !== $column || ($required['unique'] && $actualPrefix !== $prefix)
                    || ($prefix === null && $actualPrefix !== null)
                    || ($prefix !== null && $actualPrefix !== null && $actualPrefix < $prefix)) {
                    return false;
                }
            }
        }
        return true;
    }
}
