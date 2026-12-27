<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Record completed caller-originated JS8 messages without queuing packet forwarding. */
final class CM_FIDO_JS8_Sent_Mail
{
    public static function record(array $job, int $now): bool
    {
        global $wpdb;
        $user = (int) ($job['user'] ?? 0);
        $id = $job['id'] ?? '';
        $station = (string) ($job['ack_station'] ?? '');
        $peer = (string) ($job['destination'] ?? '');
        $operator = (string) ($job['operator'] ?? '');
        $command = (string) ($job['command'] ?? '');
        if ($user < 1 || !is_string($id) || !wp_is_uuid($id, 4)
            || $station === '' || $peer === '' || $operator === ''
            || !empty($job['group_destination']) || !empty($job['blog_number'])) {
            return false;
        }
        if (str_starts_with($command, '>')) {
            // Relayed paths already passed the relay parser at submission.
            $payload = null;
            $route = CM_FIDO_JS8_Relay::parse($station, $peer, $command, false, $payload);
            if (!$route || ($route['kind'] ?? '') !== 'deposit' || !is_string($payload)
                || !preg_match('/\AMSG +(?:TO: *\S+ +)?(.+)\z/D', $payload, $match)) {
                return false;
            }
            $recipient = (string) (($route['recipient'] ?? '') ?: $route['final']);
            $body = $match[1];
        } else {
            // Direct requests use the same message parser as the Console. The
            // relay parser has stricter callsign rules and must not reject a
            // direct message that the Console already accepted.
            $payload = CM_FIDO_JS8_Queries::messageCommand($command);
            if ($payload === null) {
                return false;
            }
            if (preg_match('/\AMSG TO:(\S+) (.+)\z/D', $payload, $match)) {
                $recipient = $match[1];
                $body = $match[2];
            } elseif (preg_match('/\AMSG (.+)\z/D', $payload, $match)) {
                $recipient = $peer;
                $body = $match[1];
            } else {
                return false;
            }
        }
        $bid = 'JS8-' . strtoupper(str_replace('-', '', $id));
        $when = gmdate('Y-m-d H:i:s', $now);
        $subject = 'JS8 message';
        $headers = implode("\r\n", [
            'MID: ' . $bid, 'TO: ' . $recipient, 'FROM: ' . $operator,
            'SUBJECT: ' . $subject, 'DATE: ' . gmdate('d M y H:i:s', $now) . ' UTC',
            'TYPE: PRIVATE', 'BODY: ' . strlen($body),
        ]);
        // A unique BID makes repeated TX events idempotent. This is a historical
        // record: never enqueue it through packet's routing or BID APIs.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->insert(CM_FIDO_Packet_Bulletins::outgoing_table(), [
            'bid_key'=>$bid, 'message_type'=>'P', 'from_user_id'=>$user,
            'from_callsign'=>$operator, 'to_callsign'=>$recipient, 'area_tag'=>'',
            'route_target'=>'', 'authored_route'=>'', 'route_peer'=>'', 'route_lines'=>'',
            'subject'=>$subject, 'raw_headers'=>$headers, 'raw_message'=>$headers . "\r\n\r\n" . $body,
            'recipient_status'=>'', 'state'=>'sent', 'state_detail'=>'js8_tx_completed',
            'last_error'=>'', 'created_at'=>$when, 'updated_at'=>$when, 'sent_at'=>$when,
        ]);
        if ($result === 1) {
            return true;
        }
        // Duplicate completion must not insert another copy. Log failures without
        // exposing message text or triggering another RF transmission.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $existing = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE bid_key=%s AND from_user_id=%d AND state_detail=%s',
            CM_FIDO_Packet_Bulletins::outgoing_table(), $bid, $user, 'js8_tx_completed'));
        if ($existing) {
            return true;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
        error_log('JS8 sent-mail storage failed for request ' . $id);
        return false;
    }
}
