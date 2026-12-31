<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

final class CM_FIDO_APRS_Messenger
{
    private array $receive;
    private array $transmit;
    private array $next = [];

    public function __construct()
    {
        $this->receive = CM_FIDO_APRS::receive_ports();
        $this->transmit = CM_FIDO_APRS::message_ports();
    }

    public function receive(int $port, array $frame, string $mapPeer = ''): bool
    {
        if (!in_array($port, $this->receive, true)) {
            return false;
        }
        $message = CM_FIDO_APRS_Messages::decode($frame);
        if ($message === null) {
            return false;
        }
        CM_FIDO_APRS_Messages::receive($message, $port, in_array($port, $this->transmit, true), $mapPeer);
        return true;
    }

    public function tick(int $port, int $limit, callable $send, int $now): void
    {
        if (!in_array($port, $this->transmit, true) || ($this->next[$port] ?? 0) > $now) {
            return;
        }
        $this->next[$port] = $now + 5;
        global $wpdb;
        $table = CM_FIDO_APRS_Messages::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE port=%d AND state IN ('queued','awaiting_ack')
             AND next_attempt<=%d ORDER BY next_attempt,id LIMIT 1", $table, $port, $now
        ));
        if ($row === null) {
            return;
        }
        $where = ['id' => (int) $row->id, 'state' => $row->state, 'next_attempt' => (int) $row->next_attempt];
        if ((int) $row->expires_at <= $now || (int) $row->attempts >= 4) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live worker state and apply queue changes without an object cache.
            $wpdb->update($table, ['state' => 'expired'], $where);
            return;
        }
        if (CM_FIDO_APRS_Messages::identity((int) $row->owner_id, (int)($row->packet_id ?? 0)) !== $row->source_call) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live worker state and apply queue changes without an object cache.
            $wpdb->update($table, ['state' => 'blocked'], $where);
            return;
        }
        $outbound = $row->kind === 'outbound';
        $payload = CM_FIDO_APRS_Messages::payload($row->target_call, $row->body, $outbound ? $row->wire_id : '');
        $frame = CM_FIDO_APRS_Transmit::frame($row->source_call, $payload, $limit);
        if ($frame === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live worker state and apply queue changes without an object cache.
            $wpdb->update($table, ['state' => 'too_long'], $where);
            return;
        }
        $attempt = (int) $row->attempts + 1;
        $due = $now + (30 << ($attempt - 1));
        $state = $outbound ? 'awaiting_ack' : 'sent';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live worker state and apply queue changes without an object cache.
        if ($wpdb->update($table, ['state' => $state, 'next_attempt' => $due, 'attempts' => $attempt], $where) !== 1) {
            return;
        }
        if (!$send($frame, $row->map_peer, 'aprs-'.$row->id)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live worker state and apply queue changes without an object cache.
            $wpdb->update($table, ['state' => $row->state, 'next_attempt' => $now + 10, 'attempts' => (int) $row->attempts],
                ['id' => (int) $row->id, 'state' => $state, 'next_attempt' => $due]);
        }
    }
}
