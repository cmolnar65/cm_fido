<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** One short-lived request shared by web and terminal sysops and the RF worker. */
final class CM_FIDO_RF_Beacon
{
    private const OPTION = 'cm_fido_rf_beacon_request';
    private const JS8_OPTION = 'cm_fido_js8_heartbeat_request';
    private const TTL = 10;

    public static function labels(): array
    {
        return [
            'heartbeat' => __('JS8 Heartbeat', 'anything-goes-bbs'),
            'id' => __('Station ID (IDMSG)', 'anything-goes-bbs'),
            'position' => __('APRS position', 'anything-goes-bbs'),
            'weather' => __('APRS weather', 'anything-goes-bbs'),
            'mail' => __('Packet Mail For', 'anything-goes-bbs'),
        ];
    }

    public static function choices(array $port, array $status): array
    {
        if (empty($port['enabled']) || !empty($port['listen_only'])
            || ($status['driver'] ?? '') !== ($port['driver'] ?? 'kiss')
            || ($status['host'] ?? '') !== $port['host'] || ($status['tcpport'] ?? null) !== $port['tcpport']
            || ($status['channel'] ?? null) !== $port['channel'] || ($status['listen_only'] ?? true)
            || ($status['connection_state'] ?? '') !== 'connected') {
            return [];
        }
        $types = array_fill_keys((array) ($status['beacon_types'] ?? []), true);
        if (empty($port['beacon_id'])) {
            unset($types['id']);
        }
        return array_intersect_key(self::labels(), $types);
    }

    public static function request(int $port, string $type): ?string
    {
        $card = CM_FIDO_KISS_Port_Settings::ports()[$port] ?? [];
        $status = CM_FIDO_KISS_Port_Settings::liveStatus()[$port] ?? [];
        if (!isset(self::choices($card, $status)[$type])) {
            return __('That beacon is unavailable on the selected radio port.', 'anything-goes-bbs');
        }
        global $wpdb;
        $now = time();
        $option = $type === 'heartbeat' ? self::JS8_OPTION : self::OPTION;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A command must be visible across WordPress and CLI processes.
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND CAST(SUBSTRING_INDEX(option_value, ' ', 1) AS UNSIGNED)<%d",
            $wpdb->options, $option, $now - self::TTL));
        $value = $now . ' ' . $port . ' ' . $type . ' ' . self::endpoint($status);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique option name prevents simultaneous requests from replacing one another.
        $saved = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
            $wpdb->options, $option, $value));
        return $saved === 1 ? null : ($saved === false
            ? __('Could not queue the beacon request.', 'anything-goes-bbs')
            : __('A beacon request is already pending.', 'anything-goes-bbs'));
    }

    public static function endpoint(array $port): string
    {
        return hash('sha256', implode('|', [$port['driver'] ?? 'kiss', $port['host'], $port['tcpport'], $port['channel']]));
    }

    public static function take(int $now, bool $js8 = false): ?array
    {
        global $wpdb;
        $option = $js8 ? self::JS8_OPTION : self::OPTION;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the shared option directly so worker caches cannot hide a request.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option));
        if (!is_string($value)) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim exactly the request read above before queuing any RF frame.
        $taken = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND option_value=%s', $wpdb->options, $option, $value));
        if ($taken !== 1 || !preg_match('/^([0-9]+) ([0-9]{1,3}) (id|position|weather|mail|heartbeat) ([a-f0-9]{64})$/D', $value, $fields)
            || (($fields[3] === 'heartbeat') !== $js8) || (int) $fields[1] < $now - self::TTL || (int) $fields[1] > $now) {
            return null;
        }
        return ['port' => (int) $fields[2], 'type' => $fields[3], 'endpoint' => $fields[4]];
    }
}
