<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-aprs-transmit.php';

final class CM_FIDO_APRS_Mail_Notice
{
    private int $next = 0;
    private int $port;

    public function __construct(private string $source)
    {
        $this->port = (int) CM_FIDO_APRS::settings()['mail_notice_port'];
        if (!in_array($this->port, CM_FIDO_APRS::transmit_ports(), true)) {
            $this->port = 0;
        }
    }

    public static function target(string $call, string $ssid): string
    {
        if ($ssid === '') {
            return CM_FIDO_APRS_Transmit::call($call);
        }
        if (!preg_match('/^(?:[0-9]|1[0-5])$/D', $ssid)) {
            return '';
        }
        return CM_FIDO_APRS_Transmit::call(explode('-', $call, 2)[0] . '-' . $ssid);
    }

    public function tick(int $port, int $limit, callable $send, int $now): bool
    {
        if ($this->port !== $port || $this->next > $now || $this->source === '') {
            return false;
        }
        $this->next = $now + 10;
        global $wpdb;
        $queue = CM_FIDO_APRS_Gateway::table('gateway_queue');
        // Also runs on stations that enable notices without installing the APRS-IS worker.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE port=0 AND expires<=%d LIMIT 500", $queue, $now));
        $mail = CM_FIDO_Packet_Bulletins::deferred_table();
        $profiles = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT m.id,p.callsign,p.aprs_mail_for_ssid,SHA2(CONCAT('mail:',m.id),256) AS notice_key
             FROM %i m JOIN %i p ON p.user_id=m.recipient_user_id
             WHERE m.received_at >= %s AND m.message_type='P' AND m.recipient_status='approved'
               AND p.approval_status='approved' AND p.excluded=0 AND p.permit_email=1 AND p.send_aprs_mail_for_ssid=1
               AND p.callsign=m.recipient_callsign
               AND (p.aprs_mail_for_ssid='' OR p.aprs_mail_for_ssid REGEXP '^([0-9]|1[0-5])$')
               AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.user_id=m.recipient_user_id
                   AND (s.meta_key IN (CONCAT('_cm_fido_personal_read_',m.id),CONCAT('_cm_fido_personal_deleted_',m.id))
                       OR (s.meta_value='1' AND s.meta_key=CONCAT('_cm_fido_notice_mute_aprs_',
                           CASE WHEN m.js8_port>0 THEN 'js8' WHEN m.source_bbs='ISP' AND LEFT(m.bid_key,4)='ISP-' THEN 'internet' ELSE 'packet' END))))
               AND NOT EXISTS (SELECT 1 FROM %i q WHERE q.packet_key=SHA2(CONCAT('mail:',m.id),256))
             ORDER BY m.received_at,m.id LIMIT 1",
            $mail, $profiles, gmdate('Y-m-d H:i:s', $now - 300), $wpdb->usermeta, $queue
        ));
        if (!$row && class_exists('CM_FIDO_Caller_Notices')) {
            $row = CM_FIDO_Caller_Notices::packetNotices('aprs',$now)[0] ?? null;
        }
        if (!$row) {
            return false;
        }
        $target = self::target($row->callsign, $row->aprs_mail_for_ssid);
        $frame = $target === '' ? null : CM_FIDO_APRS_Transmit::frame($this->source,
            CM_FIDO_APRS_Messages::payload($target, 'New packet mail at ' . $this->source), $limit);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($frame === null || $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (packet_key,port,packet,expires,claimed) VALUES (%s,0,'',%d,1)",
            $queue, $row->notice_key, $now + 600
        )) !== 1) {
            return false;
        }
        if (!$send($frame)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->delete($queue, ['packet_key' => $row->notice_key]);
            return false;
        }
        return true;
    }
}
