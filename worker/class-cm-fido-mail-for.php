<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/cm-fido-ax25-frame.php';

/** BPQ MAIL UI beacons carry callsigns only. */
final class CM_FIDO_Mail_For
{
    private const CALL = '[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?';
    private const PREFIX = 'Mail For:';
    private const MAX_PAYLOAD = 240;

    private static function call(string $value): string
    {
        $value = strtoupper(trim($value));
        return preg_match('/^' . self::CALL . '$/D', $value) ? preg_replace('/-0$/D', '', $value) : '';
    }

    public static function recipients(array $frame): array
    {
        $offset = (int) $frame['address_count'] * 7;
        if ($frame['destination'] !== 'MAIL' || ((int) $frame['control'] & 0xef) !== 0x03
            || substr($frame['frame'], $offset + 1, 1) !== "\xF0") {
            return [];
        }
        $payload = substr($frame['frame'], $offset + 2);
        if (strlen($payload) > self::MAX_PAYLOAD + 8
            || !preg_match('/^Mail For:[ \r\t]*(.*)$/isD', rtrim($payload, " \t\r\n"), $match)
            || strcasecmp(trim($match[1]), 'None') === 0) {
            return [];
        }
        $calls = [];
        foreach (preg_split('/[ \t\r\n]+/', $match[1], -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $call = self::call($token);
            if ($call === '') {
                return [];
            }
            $calls[$call] = $call;
        }
        return array_values($calls);
    }

    public static function frames(string $source, array $recipients, int $payloadLimit = self::MAX_PAYLOAD): array
    {
        $source = self::call($source);
        if ($source === '') {
            return [];
        }
        $limit = min(self::MAX_PAYLOAD, $payloadLimit);
        $header = cm_fido_ax25_encode_address('MAIL', false, true) . cm_fido_ax25_encode_address($source, true) . "\x03\xF0";
        $frames = [];
        $payload = self::PREFIX;
        foreach (array_unique($recipients) as $recipient) {
            $call = self::call((string) $recipient);
            if ($call === '' || strlen(self::PREFIX . ' ' . $call) > $limit) {
                continue;
            }
            if (strlen($payload . ' ' . $call) > $limit) {
                $frames[] = $header . $payload;
                $payload = self::PREFIX;
            }
            $payload .= ' ' . $call;
        }
        if ($payload !== self::PREFIX) {
            $frames[] = $header . $payload;
        }
        return $frames;
    }

    public static function pendingRecipients(): array
    {
        global $wpdb;
        $local = CM_FIDO_Packet_Bulletins::deferred_table();
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        $profiles = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $calls = $wpdb->get_col(
            $wpdb->prepare("SELECT DISTINCT p.callsign FROM %i m INNER JOIN %i p ON p.user_id=m.recipient_user_id
             WHERE m.message_type='P' AND m.recipient_status='approved' AND p.approval_status='approved'
               AND p.excluded=0 AND p.permit_email=1 AND p.callsign=SUBSTRING_INDEX(UPPER(m.to_field),'@',1)
               AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.user_id=m.recipient_user_id
                    AND (s.meta_key IN (CONCAT('_cm_fido_personal_read_',m.id),CONCAT('_cm_fido_personal_deleted_',m.id))
                        OR (s.meta_value='1' AND s.meta_key=CONCAT('_cm_fido_notice_mute_packet_',
                            CASE WHEN m.js8_port>0 THEN 'js8' WHEN m.source_bbs='ISP' AND LEFT(m.bid_key,4)='ISP-' THEN 'internet' ELSE 'packet' END))))
             UNION
             SELECT DISTINCT route_peer FROM %i WHERE message_type='P' AND route_peer<>'' AND state='ready_route'
             ORDER BY 1 LIMIT 500", $local, $profiles, $wpdb->usermeta, $outgoing)
        );
        if (class_exists('CM_FIDO_Caller_Notices')) {
            $calls = array_unique(array_merge((array)$calls,array_column(CM_FIDO_Caller_Notices::packetNotices('packet'),'callsign')));
            sort($calls);
        }
        return is_array($calls) ? array_slice($calls,0,500) : [];
    }

    public static function forStation(array $recipients, string $node, string $bbs): bool
    {
        global $wpdb;
        $local = [];
        foreach ([$node, $bbs] as $call) {
            $call = self::call($call);
            if ($call !== '') {
                $local[$call] = true;
                $local[explode('-', $call, 2)[0]] = true;
            }
        }
        foreach ($recipients as $call) {
            if (isset($local[$call])) {
                return true;
            }
        }
        if (!$recipients || !$local) {
            return false;
        }
        $calls = array_values(array_unique(array_map(static fn(string $call): string => explode('-', $call, 2)[0], $recipients)));
        $profiles = $wpdb->prefix . 'cm_fido_packet_users';
        $whitePages = CM_FIDO_Packet_White_Pages::table();
        $markers = implode(',', array_fill(0, count($calls), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Use the prepared plugin query against current database state. Generated placeholders and replacements are built from the same inputs.
        $rows = $wpdb->get_col($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated IN placeholders match the bound callsign values.
            "SELECT home_bbs FROM %i WHERE callsign IN ({$markers})
                AND approval_status='approved' AND excluded=0 AND permit_email=1
             UNION
             SELECT w.home_bbs FROM %i w WHERE w.callsign IN ({$markers})
               AND NOT EXISTS (SELECT 1 FROM %i p WHERE p.callsign=w.callsign AND p.approval_status='approved')",
            array_merge([$profiles], $calls, [$whitePages], $calls, [$profiles])
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        ));
        foreach ((array) $rows as $home) {
            if (isset($local[self::call(explode('.', (string) $home, 2)[0])])) {
                return true;
            }
        }
        return false;
    }
}
