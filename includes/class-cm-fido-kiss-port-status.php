<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Read KISS worker state and persistent heard logs without opening a modem connection. */
final class CM_FIDO_KISS_Port_Status
{
    public static function socketDirectory(string $default = '/run/cm-fido-kiss'): string
    {
        return getenv('CM_FIDO_KISS_SOCKET_DIR')
            ?: (defined('CM_FIDO_KISS_SOCKET_DIR') ? (string) CM_FIDO_KISS_SOCKET_DIR : $default);
    }

    public static function socketPath(int $port, string $defaultDirectory = '/run/cm-fido-kiss'): string
    {
        return rtrim(self::socketDirectory($defaultDirectory), '/') . '/port-' . $port . '.sock';
    }

    public static function monitorPath(int $port, ?string $directory = null): string
    {
        return ($directory ?? CM_FIDO_KISS_Port_Settings::stateDirectory()) . '/monitor-port-' . $port . '.json';
    }

    /** Select the directory used by each worker for its port monitor snapshot. */
    public static function monitorPathForDriver(int $port, string $driver): string
    {
        $directory = match ($driver) {
            'vara' => CM_FIDO_KISS_Port_Settings::varaStateDirectory(),
            'js8', 'js8net', 'js8modem' => CM_FIDO_KISS_Port_Settings::js8StateDirectory(),
            default => CM_FIDO_KISS_Port_Settings::stateDirectory(),
        };
        return self::monitorPath($port, $directory);
    }

    public static function monitorSnapshot(string $path): ?array
    {
        $raw = @file_get_contents($path, false, null, 0, 65536);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) && isset($data['generation'], $data['latest']) && is_array($data['events'] ?? null)
            ? $data : null;
    }

    public static function current(array $port, array $snapshot): array
    {
        $running = $snapshot[$port['portnum']] ?? [];
        if (empty($port['enabled'])
            || ($running['driver'] ?? 'kiss') !== ($port['driver'] ?? 'kiss')
            || ($running['host'] ?? null) !== $port['host']
            || ($running['tcpport'] ?? null) !== $port['tcpport']
            || ($running['channel'] ?? null) !== $port['channel']
            || ($running['listen_only'] ?? null) !== !empty($port['listen_only'])) {
            return [];
        }
        return $running;
    }

    public static function stateLabel(array $port, array $running): string
    {
        if (empty($port['enabled'])) {
            return __('Disabled', 'anything-goes-bbs');
        }
        $labels = [
            'waiting' => __('Waiting to retry', 'anything-goes-bbs'),
            'resolving' => __('Resolving hostname', 'anything-goes-bbs'),
            'connecting' => __('Connecting', 'anything-goes-bbs'),
            'connected' => __('Connected', 'anything-goes-bbs'),
        ];
        return $labels[$running['connection_state'] ?? ''] ?? __('Worker unavailable', 'anything-goes-bbs');
    }

    /** Return a bounded latest-per-station view from the persistent MHEARD log. */
    public static function heardRows(int $port, string $pattern = '*', int $limit = 128, bool $js8 = false): array
    {
        $path = ($js8 ? CM_FIDO_KISS_Port_Settings::js8StateDirectory() : CM_FIDO_KISS_Port_Settings::stateDirectory())
            . '/mheard-port-' . $port . '.jsonl';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read only the bounded tail of the local worker status log.
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return [];
        }
        $stat = fstat($file);
        $size = (int) ($stat['size'] ?? 0);
        $offset = max(0, $size - 1048576);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read only the bounded tail of the local worker status log.
        $tail = $size > 0 && fseek($file, $offset) === 0 ? fread($file, $size - $offset) : false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read only the bounded tail of the local worker status log.
        fclose($file);
        if (!is_string($tail)) {
            return [];
        }
        $lines = explode("\n", $tail);
        if ($offset > 0) {
            array_shift($lines);
        }
        $rows = [];
        for ($i = count($lines) - 1; $i >= 0 && count($rows) < $limit; $i--) {
            $entry = json_decode($lines[$i], true);
            $source = $entry['source'] ?? '';
            if (($entry['port'] ?? null) !== $port || !is_string($source) || !fnmatch($pattern, $source)
                || isset($rows[$source]) || !is_string($entry['received_at'] ?? null)) {
                continue;
            }
            $rows[$source] = [
                'callsign' => $source,
                'last_heard' => $entry['received_at'],
                'destination' => (string) ($entry['destination'] ?? ''),
                'digipeaters' => (array) ($entry['digipeaters'] ?? []),
            ];
            if ($js8 && in_array($entry['transport'] ?? '', ['js8','js8net','js8modem'], true)) {
                $rows[$source]['transport'] = strtoupper($entry['transport']);
            }
        }
        return array_values($rows);
    }
}
