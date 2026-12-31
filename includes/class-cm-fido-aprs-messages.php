<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

require_once dirname(__DIR__) . '/worker/class-cm-fido-aprs-transmit.php';

final class CM_FIDO_APRS_Messages
{
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_aprs_messages';
    }

    public static function install(string $collate): bool
    {
        $table = self::table();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_key char(64) NOT NULL,
            kind varchar(12) NOT NULL,
            packet_id bigint(20) unsigned NOT NULL DEFAULT 0,
            owner_id bigint(20) unsigned NOT NULL,
            source_call varchar(9) NOT NULL,
            target_call varchar(9) NOT NULL,
            wire_id varchar(5) NOT NULL DEFAULT '',
            body varchar(67) NOT NULL DEFAULT '',
            port smallint unsigned NOT NULL,
            map_peer varchar(9) NOT NULL DEFAULT '',
            state varchar(16) NOT NULL,
            attempts tinyint unsigned NOT NULL DEFAULT 0,
            next_attempt bigint unsigned NOT NULL DEFAULT 0,
            expires_at bigint unsigned NOT NULL DEFAULT 0,
            created_at bigint unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY message_key (message_key),
            KEY worker_queue (port,state,next_attempt,id),
            KEY receipts (source_call,target_call,wire_id,state),
            KEY owner_mail (owner_id,kind,id),
            KEY created (created_at,id)
        ) {$collate};")) {
            return false;
        }
        return true;
    }

    public static function decode(array $frame): ?array
    {
        $offset = (int) $frame['address_count'] * 7 + 1;
        if (((int) $frame['control'] & 0xef) !== 0x03 || in_array($frame['destination'], ['MAIL', 'ID', 'NODES'], true)
            || substr($frame['frame'], $offset, 2) !== "\xF0:") {
            return null;
        }
        $payload = rtrim(substr($frame['frame'], $offset + 1), "\r\n");
        if (!preg_match('/^:[A-Z0-9 -]{9}:[\x20-\x7e]{1,74}$/iD', $payload)) {
            return null;
        }
        $target = CM_FIDO_APRS_Transmit::call(substr($payload, 1, 9));
        $source = CM_FIDO_APRS_Transmit::call((string) $frame['source']);
        if ($target === '' || $source === '' || $source === $target) {
            return null;
        }
        $body = substr($payload, 11);
        if (preg_match('/^(ack|rej)([A-Za-z0-9]{1,5})\}?$/D', $body, $match)) {
            return ['source' => $source, 'target' => $target, 'body' => '', 'id' => $match[2], 'receipt' => $match[1]];
        }
        $id = '';
        if (strpos($body, '{') !== false) {
            if (!preg_match('/^([^{}]+)\{([A-Za-z0-9]{1,5})\}?$/D', $body, $match)) {
                return null;
            }
            [, $body, $id] = $match;
        }
        if (strlen($body) > 67 || strpos($body, '}') !== false || trim($body) === '') {
            return null;
        }
        return ['source' => $source, 'target' => $target, 'body' => $body, 'id' => $id, 'receipt' => ''];
    }

    public static function payload(string $target, string $body, string $id = ''): string
    {
        return ':' . str_pad($target, 9) . ':' . $body . ($id === '' ? '' : '{' . $id);
    }

    public static function identity(int $owner, int $packet = 0, bool $transmit = true): string
    {
        $profile = $packet ? (CM_FIDO_Terminal_Callers::packetSender($packet)['profile'] ?? null) : CM_FIDO_Packet_Users::terminal_profile($owner);
        return $profile && (!$transmit || (class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('aprs',$owner,$packet,!empty($profile->permit_email)) : !empty($profile->permit_email))) ? CM_FIDO_APRS_Transmit::call((string) $profile->callsign) : '';
    }

    public static function queue(int $owner, string $target, string $body, int $port, int $packet = 0): bool
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$owner,'APRS',$port,null,$packet)) return false;
        global $wpdb;
        $source = self::identity($owner, $packet);
        $target = CM_FIDO_APRS_Transmit::call($target);
        if ($source === '' || $target === '' || $target === $source || !in_array($port, CM_FIDO_APRS::message_ports(), true)
            || !preg_match('/^[\x20-\x7e]{1,67}$/D', $body) || strpbrk($body, '{}') !== false || trim($body) === '') {
            return false;
        }
        $table = self::table();
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE owner_id=%d AND packet_id=%d AND kind='outbound' AND created_at >= %d", $table, $owner, $packet, $now - 60
        )) >= 5) {
            return false;
        }
        $id = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert($table, [
            'message_key' => hash('sha256', "out:$source:$target:$id"),
            'kind' => 'outbound', 'owner_id' => $owner, 'packet_id' => $packet, 'source_call' => $source, 'target_call' => $target,
            'wire_id' => $id, 'body' => $body, 'port' => $port, 'state' => 'queued',
            'next_attempt' => $now, 'expires_at' => $now + 1800, 'created_at' => $now,
        ]) === 1;
    }

    public static function receive(array $message, int $port, bool $reply, string $mapPeer): void
    {
        global $wpdb;
        $table = self::table();
        $now = time();
        if ($message['receipt'] !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state=%s WHERE kind='outbound' AND state='awaiting_ack' AND expires_at>%d
                 AND source_call=%s AND target_call=%s AND BINARY wire_id=%s",
                $table, $message['receipt'] === 'ack' ? 'delivered' : 'rejected', $now, $message['target'], $message['source'], $message['id']
            ));
            return;
        }
        $profiles = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $owners = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM %i
             WHERE callsign=%s AND approval_status='approved' AND excluded=0 AND user_id>0 LIMIT 2",
            $profiles, $message['target']
        ));
        if (!empty($wpdb->last_error) || count((array)$owners) > 1) return;
        $owner = (int)($owners[0] ?? 0);
        $packet = !$owner ? (int)(CM_FIDO_Packet_Users::packetRecipient($message['target'])['packet_id'] ?? 0) : 0;
        if ((!$owner && !$packet) || self::identity($owner, $packet, false) !== $message['target']) return;
        $key = hash('sha256', implode("\0", ['in', $message['source'], $message['target'], $message['id'], $message['body'], intdiv($now, 3600)]));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE kind='inbound' AND source_call=%s AND target_call=%s AND BINARY wire_id=%s
             AND BINARY body=%s AND created_at >= %d LIMIT 1",
            $table, $message['source'], $message['target'], $message['id'], $message['body'], $now - 3600
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if (!$exists && $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (message_key,kind,owner_id,packet_id,source_call,target_call,wire_id,body,port,state,created_at)
             VALUES (%s,'inbound',%d,%d,%s,%s,%s,%s,%d,'received',%d)",
            $table, $key, $owner, $packet, $message['source'], $message['target'], $message['id'], $message['body'], $port, $now
        )) === false) {
            return;
        }
        if (!$reply || $message['id'] === '' || self::identity($owner,$packet)==='') {
            return;
        }
        $ack = hash('sha256', implode("\0", ['ack', $message['target'], $message['source'], $message['id'], $port, intdiv($now, 30)]));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (message_key,kind,owner_id,packet_id,source_call,target_call,wire_id,body,port,map_peer,state,next_attempt,expires_at,created_at)
             VALUES (%s,'ack',%d,%d,%s,%s,%s,%s,%d,%s,'queued',%d,%d,%d)",
            $table, $ack, $owner, $packet, $message['target'], $message['source'], $message['id'], 'ack' . $message['id'], $port, $mapPeer, $now, $now + 120, $now
        ));
    }
}
