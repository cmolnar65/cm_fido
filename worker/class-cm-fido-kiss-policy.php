<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

/** Read a coherent option snapshot outside the long-running WordPress cache. */
final class CM_FIDO_KISS_Policy
{
    public static function snapshot(): array
    {
        global $wpdb;
        $keys = [CM_FIDO_Settings::OPTION_NAME,CM_FIDO_KISS_Port_Settings::OPTION_NAME,
            CM_FIDO_Packet_Mail_Settings::OPTION_NAME,CM_FIDO_Packet_Mail_Settings::FORWARDING_OPTION,
            CM_FIDO_APRS::OPTION_NAME,'cm_fido_kiss_recovery_request'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The CLI worker must see concurrent option changes and consume recovery requests once.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s,%s,%s,%s,%s)',
            $wpdb->options, $keys[0], $keys[1], $keys[2], $keys[3], $keys[4], $keys[5]),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) return [];
        $raw = array_column($rows,'option_value','option_name');
        $values = [];
        foreach ($keys as $key) {
            $values[] = isset($raw[$key]) ? maybe_unserialize($raw[$key]) : [];
        }
        [$general,$cards,$packet,$partners,$aprs,$command] = $values;
        if (!is_array($general) || !is_array($cards) || !is_array($packet) || !is_array($partners)
            || !is_array($aprs) || !in_array($general['enable_packet_mail'] ?? null,[1,true,'1'],true)) return [];
        return compact('cards','packet','partners','aprs','command');
    }

    public static function restriction(array $port, array $snapshot, array $packet, array $aprs): string
    {
        if (!$snapshot) return 'settings unavailable or packet mail disabled';
        $saved = $snapshot['cards'][$port['portnum']] ?? null;
        if (!is_array($saved) || !in_array($saved['enabled'] ?? null,[1,true,'1'],true)) return 'disabled';
        $saved['driver'] ??= 'kiss';
        foreach (['driver','host','tcpport','channel','portnum'] as $key) {
            if (($saved[$key] ?? null) !== $port[$key]) return 'endpoint changed';
        }
        if (!in_array($saved['listen_only'] ?? null,[0,false,'0'],true)) return 'listen only';
        if (!empty($port['listen_only'])) return 'restart required';
        foreach (['nodecall','bbs_appl_call','beacon_mail_interval','idmsg','idinterval'] as $key) {
            if (($snapshot['packet'][$key] ?? null) !== ($packet[$key] ?? null)) return 'identity or beacon changed';
        }
        if ($snapshot['aprs'] !== $aprs) return 'APRS changed';
        foreach (['listen_only','enabled','id'] as $key) unset($saved[$key],$port[$key]);
        return $port == $saved ? '' : 'port settings changed';
    }

    public static function claim(array $request, array $card): bool
    {
        global $wpdb;
        if (($request['expires'] ?? 0)<time() || ($request['endpoint'] ?? null)!==CM_FIDO_RF_Beacon::endpoint($card)
            || !user_can((int)($request['user'] ?? 0),'manage_options')) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The CLI worker must see concurrent option changes and consume recovery requests once.
        return $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s',
            $wpdb->options,'cm_fido_kiss_recovery_request',maybe_serialize($request)))===1;
    }
}
