<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-aprs-decoder.php';

/** Record APRS receptions from enabled receive ports. This component never transmits. */
final class CM_FIDO_APRS_Receiver
{
    private array $ports;
    private int $lastError = 0;
    private Closure $log;

    public function __construct(callable $log)
    {
        $this->ports = array_fill_keys(CM_FIDO_APRS::receive_ports(), true);
        $this->log = Closure::fromCallable($log);
    }

    public function receive(int $port, array $frame): bool
    {
        if (!isset($this->ports[$port])) {
            return false;
        }
        $decoded = CM_FIDO_APRS_Decoder::decode($frame);
        // An IGate third-party message can contain a private, addressed payload.
        if ($decoded !== null && str_starts_with($decoded['raw'], '}')) {
            return true;
        }
        return $this->receiveDecoded($port, $frame, $decoded);
    }

    public function internet(array $packet): bool
    {
        // Direct messages stay out of the public packet history.
        $payload = $packet['payload'];
        if (str_starts_with($payload, ':') || str_starts_with($payload, '}')) {
            return false;
        }
        return $this->receiveDecoded(0, $packet, CM_FIDO_APRS_Decoder::payload($packet['destination'], $payload));
    }

    private function receiveDecoded(int $port, array $frame, ?array $decoded): bool
    {
        if ($decoded === null) {
            return false;
        }
        try {
            $this->store($port, $frame, $decoded);
            return true;
        } catch (Throwable $error) {
            if ($this->lastError + 60 <= time()) {
                $this->lastError = time();
                ($this->log)(['event' => 'packet_aprs_storage_failed', 'port' => $port]);
            }
            return false;
        }
    }

    private function store(int $port, array $frame, array $decoded): void
    {
        global $wpdb;
        $packets = CM_FIDO_APRS::packet_table();
        $stations = CM_FIDO_APRS::station_table();
        $now = time();
        $received = gmdate('Y-m-d H:i:s', $now);
        $fields = $decoded['fields'];
        // Paths differ when the same packet arrives through multiple digipeaters.
        $hash = hash('sha256', $frame['source'] . "\0" . $frame['destination'] . "\0" . $decoded['raw']);
        $updatesStation = !in_array($decoded['type'], ['unsupported', 'malformed'], true);
        $entity = null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('Could not start APRS transaction.');
        }
        try {
            if ($updatesStation) {
                $kind = $decoded['type'] === 'object' ? 'object' : 'station';
                $name = (string) ($fields['object_name'] ?? '');
                // A unique entity row serializes overlapping receptions from separate workers.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                if ($wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (entity_type,source_call,object_name,last_port,last_heard_at)
                     VALUES (%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=id",
                    $stations, $kind, $frame['source'], $name, $port, $received
                )) === false) {
                    throw new RuntimeException('Could not lock APRS station.');
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $entity = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM %i WHERE entity_type=%s AND source_call=%s AND object_name=%s",
                    $stations, $kind, $frame['source'], $name
                ));
                if ($entity < 1) {
                    throw new RuntimeException('APRS station is unavailable.');
                }
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $overlap = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS heard, COALESCE(MAX(port=%d),0) AS same_port
                 FROM %i WHERE packet_hash=%s AND received_at >= %s",
                $port, $packets, $hash, gmdate('Y-m-d H:i:s', $now - 30)
            ), ARRAY_A);
            if (!is_array($overlap)) {
                throw new RuntimeException('Could not check APRS receptions.');
            }
            $duplicate = (int) $overlap['heard'] > 0;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            if (empty($overlap['same_port']) && $wpdb->insert($packets, [
                'entity_id' => $entity,
                'source_call' => $frame['source'],
                'destination_call' => $frame['destination'],
                'port' => $port,
                'digipeater_path' => substr(implode(',', $frame['digipeaters']), 0, 80),
                'packet_type' => $decoded['type'],
                'packet_hash' => $hash,
                'raw_payload' => $decoded['raw'],
                'decoded_fields' => wp_json_encode($fields, JSON_INVALID_UTF8_SUBSTITUTE),
                'is_duplicate' => (int) $duplicate,
                'latitude' => $fields['latitude'] ?? null,
                'longitude' => $fields['longitude'] ?? null,
                'received_at' => $received,
            ]) !== 1) {
                throw new RuntimeException('Could not record APRS packet.');
            }

            if ($entity !== null) {
                $changes = [];
                if (!$duplicate) {
                    if (isset($fields['latitude'])) {
                        foreach (['latitude', 'longitude', 'symbol_table', 'symbol_code'] as $field) {
                            $changes[$field] = $fields[$field];
                        }
                        $changes['comment'] = wp_check_invalid_utf8($fields['comment'], true);
                        $changes['position_at'] = $received;
                    }
                    if (isset($fields['status'])) {
                        $changes['status_text'] = wp_check_invalid_utf8($fields['status'], true);
                        $changes['status_at'] = $received;
                    }
                    if (!empty($fields['weather'])) {
                        $changes['weather_json'] = wp_json_encode($fields['weather']);
                        $changes['weather_at'] = $received;
                    }
                    if (isset($fields['active'])) {
                        $changes['is_active'] = (int) $fields['active'];
                    }
                }
                $changes += ['last_port' => $port, 'last_heard_at' => $received];
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                if ($wpdb->update($stations, $changes, ['id' => $entity]) === false) {
                    throw new RuntimeException('Could not update APRS station.');
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Could not commit APRS reception.');
            }
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }
}
