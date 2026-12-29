<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-ax25-kiss-window.php';
require_once __DIR__ . '/class-cm-fido-axip-pressure.php';

/**
 * AX.25 connected-mode engine for direct AX/IP and TCP KISS circuits.
 *
 * It handles modulo-8 SABM/UA, DISC, I and supervisory frames, plus a bounded
 * stop-and-wait path for opt-in INP3 RTT control messages. Application
 * information is already durably staged by the AX/IP worker before this class
 * acknowledges an I frame. NET/ROM route learning remains separate.
 */
final class CM_FIDO_AX25_Link_Engine
{
    private $localCall;
    private $portNumber;
    private $statusPath;
    private $startedAt;
    private $links = [];
    private $allowInp3;
    private $enableInp3;
    private $nodeAlias;
    private $probeInterval;
    private $autoConnect;
    private $frackMilliseconds;
    private $maxConnectRetries;
    private $reconnectDelay;
    private $netromCrosslinkPeers;
    private array $kiss;

    public function __construct(string $localCall, int $portNumber, string $statusPath, bool $allowInp3 = false, bool $enableInp3 = false, string $nodeAlias = '', int $probeInterval = 240, bool $autoConnect = false, int $frackMilliseconds = 5000, int $maxConnectRetries = 5, int $reconnectDelay = 300, array $netromCrosslinkPeers = [], array $kiss = [])
    {
        $this->kiss = $kiss;
        $this->localCall = self::normalizeCall($localCall);
        $this->portNumber = max(1, min(255, $portNumber));
        $this->statusPath = $statusPath;
        $this->startedAt = gmdate('c');
        $this->allowInp3 = $allowInp3;
        $this->enableInp3 = $enableInp3;
        $this->nodeAlias = substr(trim($nodeAlias), 0, 6);
        $this->probeInterval = max(60, min(3600, $probeInterval));
        $this->autoConnect = $autoConnect;
        $this->frackMilliseconds = $kiss !== [] ? (int) $kiss['frack'] : max(100, min(60000, $frackMilliseconds));
        $this->maxConnectRetries = $kiss !== [] ? (int) $kiss['retries'] : max(0, min(20, $maxConnectRetries));
        $this->reconnectDelay = max(10, min(86400, $reconnectDelay));
        $this->netromCrosslinkPeers = array_values(array_unique(array_filter(array_map(
            static function ($peer): string { return self::normalizeCall((string) $peer); },
            $netromCrosslinkPeers
        ))));
    }

    public function handle(array $frame, string $peerCall, callable $send, callable $log, ?callable $onInformation = null, ?callable $onNetrom = null): void
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || $this->localCall === '' || $peerCall === $this->localCall) {
            return;
        }
        if (($frame['destination'] ?? '') !== $this->localCall || (int) ($frame['address_count'] ?? 0) !== 2) {
            return;
        }

        $raw = (string) ($frame['frame'] ?? '');
        $controlOffset = 14;
        if (strlen($raw) <= $controlOffset) {
            return;
        }
        $control = ord($raw[$controlOffset]);
        $pollFinal = ($control & 0x10) !== 0;
        $unmasked = $control & 0xEF;
        $remoteAx25Call = self::normalizeCall((string) ($frame['source'] ?? ''));
        if ($remoteAx25Call === '') {
            $remoteAx25Call = $peerCall;
        }
        $now = time();

        if ($unmasked === 0x2F) { // SABM: start/reset a modulo-8 link.
            $simultaneous = isset($this->links[$peerCall]) && ($this->links[$peerCall]['state'] ?? '') === 'connecting';
            $this->links[$peerCall] = $this->connectedLink(
                $this->links[$peerCall] ?? [],
                $simultaneous ? 'simultaneous' : 'inbound',
                $now
            );
            $this->links[$peerCall]['remote_ax25_call'] = $remoteAx25Call;
            $this->reply($peerCall, $this->links[$peerCall], 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            $log(['event' => 'ax25_link_connected', 'peer' => $peerCall, 'direction' => $simultaneous ? 'simultaneous' : 'inbound', 'port' => $this->portNumber]);
            return;
        }

        if (!isset($this->links[$peerCall])) {
            if ($unmasked === 0x6F) { // SABME is not negotiated in this initial modulo-8 stage.
                $link = $this->emptyLink();
                $link['remote_ax25_call'] = $remoteAx25Call;
                $link['state'] = 'frame_reject';
                $link['frames_received'] = 1;
                $this->links[$peerCall] = $link;
                $this->reply($peerCall, $this->links[$peerCall], 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
                $log(['event' => 'ax25_link_extended_mode_rejected', 'peer' => $peerCall]);
            } elseif ($unmasked === 0x43) {
                $link = $this->emptyLink();
                $link['remote_ax25_call'] = $remoteAx25Call;
                $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            } elseif (($control & 0x01) === 0 || ($control & 0x03) === 1) {
                $link = $this->emptyLink();
                $link['remote_ax25_call'] = $remoteAx25Call;
                $this->reply($peerCall, $link, 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
            }
            return;
        }

        $link = &$this->links[$peerCall];
        $link['last_heard'] = gmdate('c', $now);
        $link['last_heard_unix'] = $now;
        $link['last_link_activity'] = microtime(true);
        $link['frames_received']++;

        if ($link['state'] === 'disconnecting' && $unmasked === 0x63 && $pollFinal) {
            $link['state'] = 'disconnected';
            $link['next_connect_at'] = microtime(true) + $this->reconnectDelay;
            $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => (string) ($link['disconnect_reason'] ?? 'local_forwarding_complete')]);
            unset($link);
            return;
        }

        if ($unmasked === 0x63 && $link['state'] === 'connecting') { // UA completes an outbound SABM attempt.
            $link['remote_ax25_call'] = $remoteAx25Call;
            $link['state'] = 'connected';
            $link['direction'] = 'outbound';
            $link['connected_at'] = gmdate('c', $now);
            $link['vr'] = $link['vs'] = $link['va'] = 0;
            $link['remote_busy'] = false;
            $link['modulo'] = 8;
            $link['connect_sent_at'] = null;
            $link['next_connect_at'] = null;
            $link['persistent_next_connect_at'] = null;
            $link['last_link_activity'] = microtime(true);
            $link['idle_poll_sent_at'] = null;
            $link['idle_poll_retries'] = 0;
            $link['next_inp3_probe'] = microtime(true) + 2.0;
            $link['next_crosslink_probe'] = microtime(true) + 2.0;
            $link['crosslink_probe_sent'] = false;
            $link['netrom_seen'] = false;
            $link['netrom_seen_at'] = '';
            $link['netrom_outbound_acknowledged'] = false;
            $link['netrom_outbound_acknowledged_at'] = '';
            $link['pending_i_netrom'] = false;
            $link['netrom_frames_received'] = 0;
            if ($this->kiss !== []) {
                $link['kiss_window'] = $this->newKissWindow();
            }
            $log(['event' => 'ax25_link_connected', 'peer' => $peerCall, 'direction' => 'outbound', 'port' => $this->portNumber]);
            unset($link);
            return;
        }

        if ($unmasked === 0x43) { // DISC
            $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            $link['state'] = 'disconnected';
            $link['connect_sent_at'] = null;
            $link['next_connect_at'] = microtime(true) + $this->reconnectDelay;
            $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => 'remote_disc']);
            unset($link);
            return;
        }
        if ($unmasked === 0x0F) { // DM
            $link['state'] = 'disconnected';
            $link['connect_sent_at'] = null;
            $link['next_connect_at'] = microtime(true) + $this->reconnectDelay;
            $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => 'remote_dm']);
            unset($link);
            return;
        }
        if ($unmasked === 0x87) { // FRMR
            $link['state'] = 'frame_reject';
            $link['connect_sent_at'] = null;
            $link['next_connect_at'] = microtime(true) + $this->reconnectDelay;
            $log(['event' => 'ax25_link_frame_reject', 'peer' => $peerCall]);
            unset($link);
            return;
        }
        if ($unmasked === 0x2F) { // Peer re-established the link.
            $link['vr'] = $link['vs'] = $link['va'] = 0;
            $link['remote_busy'] = false;
            $link['state'] = 'connected';
            $link['pending_i_frame'] = null;
            $link['pending_i_sent_at'] = null;
            $link['pending_i_ns'] = null;
            $link['pending_i_netrom'] = false;
            $link['pending_i_retries'] = 0;
            $link['pending_rtt_id'] = null;
            $link['pending_rtt_sent_at'] = null;
            $link['crosslink_probe_sent'] = false;
            $link['next_crosslink_probe'] = microtime(true) + 2.0;
            $link['netrom_seen'] = false;
            $link['netrom_seen_at'] = '';
            $link['netrom_outbound_acknowledged'] = false;
            $link['netrom_outbound_acknowledged_at'] = '';
            $link['pending_i_netrom'] = false;
            $link['netrom_frames_received'] = 0;
            $link['queued_information'] = null;
            $link['application_queue'] = [];
            $link['application_bytes'] = 0;
            $link['srtt'] = null;
            $link['inp3_rtt_at'] = 0;
            $link['remote_srtt'] = null;
            $link['last_rtt'] = null;
            $link['next_inp3_probe'] = microtime(true) + 2.0;
            $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            unset($link);
            return;
        }

        if ($this->kiss !== [] && ($link['kiss_window'] ?? null) !== null && $link['state'] === 'connected') {
            if (($control & 1) === 0 || ($control & 3) === 1) {
                $valid = $link['kiss_window']->receive($raw, $this->clock(),
                    static function (string $bytes) use ($onInformation, $peerCall): void {
                        if ($onInformation !== null) {
                            $onInformation($peerCall, $bytes);
                        }
                    }, $onNetrom === null ? null : static fn(string $bytes) => $onNetrom($peerCall,$bytes));
                if (!$valid) {
                    $this->releaseTerminalPeer($peerCall, $send, $log);
                    $log(['event' => 'kiss_invalid_ack', 'peer' => $peerCall]);
                }
            }
            return;
        }

        // A poll can finish with RR/RNR/REJ(F) or an in-sequence I(F).
        // Only a response with valid sequence numbers satisfies our poll.
        $isInformation = ($control & 0x01) === 0;
        $supervisory = ($control & 0x03) === 1 && in_array($control & 0x0F, [0x01, 0x05, 0x09], true);
        $ns = ($control >> 1) & 7;
        $validInformation = $isInformation && ($ns === (int) $link['vr'] || $ns === (((int) $link['vr'] + 7) & 7));
        $isResponse = (ord($raw[6]) & 0x80) === 0 && (ord($raw[13]) & 0x80) !== 0;
        if ($pollFinal && $isResponse && ($supervisory || $validInformation)
            && $link['idle_poll_sent_at'] !== null && (($control >> 5) & 7) === ((int) $link['vs'] & 7)) {
            $link['idle_poll_sent_at'] = null;
            $link['idle_poll_retries'] = 0;
            $log(['event' => 'ax25_idle_validation_acknowledged', 'peer' => $peerCall]);
        }

        if (($control & 0x01) === 0) { // I frame, modulo 8.
            $ns = ($control >> 1) & 0x07;
            $nr = ($control >> 5) & 0x07;
            $this->acknowledgeInformation($peerCall, $link, $nr, $log);
            if (empty($link['pending_i_frame'])) {
                $link['va'] = $nr;
            }
            if ($link['state'] === 'connected') {
                // Identify NET/ROM crosslinks even when this I frame arrives
                // outside the current AX.25 receive sequence window.
                $this->recordNetromFrame($peerCall, $link, $raw, $log);
            }
            if ($link['state'] !== 'connected') {
                $this->reply($peerCall, $link, 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
            } elseif ($ns === $link['vr']) {
                // The validated frame has been stored in the worker spool before
                // handle() is called, so it is safe to acknowledge this sequence.
                $link['vr'] = ($link['vr'] + 1) & 0x07;
                if ($link['remote_busy_poll_at'] === null) {
                    $link['remote_busy'] = false;
                }
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x01) | ($pollFinal ? 0x10 : 0), $send, $log);
                if (empty($link['direct_forwarding'])) {
                    $this->handleNetromInformation($peerCall, $link, $raw, $send, $log);
                }
                if ($onInformation !== null && strlen($raw) >= 16 && ord($raw[15]) === 0xF0) {
                    $onInformation($peerCall, substr($raw, 16));
                } elseif (empty($link['direct_forwarding']) && $onNetrom !== null && strlen($raw) >= 17 && ord($raw[15]) === 0xCF) {
                    $onNetrom($peerCall, substr($raw, 16));
                }
            } elseif ($ns === (($link['vr'] + 7) & 0x07)) {
                // Duplicate retransmission: acknowledge the last accepted frame again.
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x01) | ($pollFinal ? 0x10 : 0), $send, $log);
            } else {
                // Out of sequence: request the missing I frame.
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x09) | ($pollFinal ? 0x10 : 0), $send, $log);
            }
            unset($link);
            return;
        }

        if (($control & 0x03) === 1) { // Supervisory frame: RR, RNR, or REJ.
            $function = $control & 0x0F;
            if ($function === 0x05) {
                $link['remote_busy'] = true;
                if ($link['state'] === 'connected' && (!empty($link['direct_forwarding']) || $link['remote_busy_poll_at'] !== null)) {
                    // RNR can acknowledge our last I frame. Keep a separate
                    // timer so receiving that ACK cannot stop readiness polls.
                    $answered = $pollFinal && $isResponse && $link['remote_busy_polls'] > 0;
                    if ($link['remote_busy_poll_at'] === null || $answered) {
                        $link['remote_busy_poll_at'] = microtime(true) + $this->frackMilliseconds / 1000;
                        $link['remote_busy_polls'] = 0;
                    }
                }
            } elseif ($function === 0x01 || ($function === 0x09 && $link['remote_busy_poll_at'] !== null)) {
                $link['remote_busy'] = false;
                if ($link['remote_busy_poll_at'] !== null) {
                    $log(['event' => 'ax25_remote_ready', 'peer' => $peerCall]);
                }
                $link['remote_busy_poll_at'] = null;
                $link['remote_busy_polls'] = 0;
            }
            $this->acknowledgeInformation($peerCall, $link, ($control >> 5) & 0x07, $log);
            $command = (ord($raw[6]) & 0x80) !== 0 && (ord($raw[13]) & 0x80) === 0;
            if ($pollFinal && $command) {
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x01 | 0x10), $send, $log);
            } elseif ($pollFinal && !empty($link['direct_forwarding']) && !empty($link['direct_recovery_poll'])
                && !empty($link['pending_i_frame']) && empty($link['remote_busy'])) {
                $pending = (string) $link['pending_i_frame'];
                $control = ($link['vr'] << 5) | ((int) $link['pending_i_ns'] << 1) | 0x10;
                $frame = $this->addFcs(substr($pending, 0, 14) . chr($control) . substr($pending, 15, -2));
                if ($send($peerCall, $frame)) {
                    $link['pending_i_frame'] = $frame;
                    $link['pending_i_sent_at'] = microtime(true);
                    $link['direct_recovery_poll'] = false;
                }
            }
        }
        unset($link);
    }

    public function publish(array $peers, array $listenerPorts, array $routeMetrics = [], array $nodes = [], array $heard = [], array $chatPeers = [], array $nodesTx = []): void
    {
        $rows = [];
        foreach ($peers as $callsign => $peer) {
            $link = $this->links[$callsign] ?? null;
            $crosslinkEnabled = in_array((string) $callsign, $this->netromCrosslinkPeers, true);
            $crosslinkProbeState = '';
            if ($crosslinkEnabled) {
                if (!is_array($link) || ($link['state'] ?? '') !== 'connected') {
                    $crosslinkProbeState = 'awaiting_ax25_connection';
                } elseif (!empty($link['netrom_seen'])) {
                    $crosslinkProbeState = 'pid_cf_received';
                } elseif (!empty($link['netrom_outbound_acknowledged'])) {
                    $crosslinkProbeState = 'pid_cf_acknowledged';
                } elseif (!empty($link['crosslink_probe_sent'])) {
                    $crosslinkProbeState = 'probe_sent_waiting_for_pid_cf';
                } elseif (!empty($link['pending_i_frame'])) {
                    $crosslinkProbeState = 'waiting_for_ax25_ack';
                } elseif (!empty($link['queued_information'])) {
                    $crosslinkProbeState = 'waiting_for_transmit_queue';
                } elseif (!empty($link['remote_busy'])) {
                    $crosslinkProbeState = 'remote_busy';
                } elseif (microtime(true) < (float) ($link['next_crosslink_probe'] ?? 0)) {
                    $crosslinkProbeState = 'connection_settle_delay';
                } else {
                    $crosslinkProbeState = 'probe_ready';
                }
            }
            $rows[$callsign] = [
                'callsign' => $callsign,
                'state' => is_array($link) ? (string) $link['state'] : 'waiting',
                'direction' => is_array($link) ? (string) $link['direction'] : '',
                'connected_at' => is_array($link) ? (string) $link['connected_at'] : '',
                'last_heard' => !empty($peer['last_seen']) ? gmdate('c', (int) $peer['last_seen']) : (is_array($link) ? (string) $link['last_heard'] : ''),
                'frames_received' => is_array($link) ? (int) $link['frames_received'] : 0,
                'accepted_frames_received' => (int) ($peer['accepted_frames_received'] ?? 0),
                'control_frames_sent' => is_array($link) ? (int) $link['control_frames_sent'] : 0,
                'retries' => is_array($link) ? $link['retries'] : null,
                'queue_depth' => is_array($link) ? ((!empty($link['pending_i_frame']) || !empty($link['queued_information'])) ? 1 : 0) + count((array) ($link['application_queue'] ?? [])) : null,
                'retry_percent' => null,
                'maxframe' => null,
                'frack' => $this->frackMilliseconds,
                'srtt' => is_array($link) ? $link['srtt'] : null,
                'remote_srtt' => is_array($link) ? $link['remote_srtt'] : null,
                'last_rtt' => is_array($link) ? $link['last_rtt'] : null,
                'info_frames_sent' => is_array($link) ? (int) $link['info_frames_sent'] : 0,
                'rtt_replies_received' => is_array($link) ? (int) $link['rtt_replies_received'] : 0,
                'remote_busy' => is_array($link) ? (bool) $link['remote_busy'] : false,
                'modulo' => is_array($link) ? (int) $link['modulo'] : 8,
                'persistent_link_configured' => !empty($peer['persistent_link']),
                'idle_validation_pending' => is_array($link) && $link['idle_poll_sent_at'] !== null,
                'route_quality' => $routeMetrics[$callsign]['route_quality'] ?? null,
                'routed_nodes' => $routeMetrics[$callsign]['routed_nodes'] ?? null,
                'remote_quality' => $routeMetrics[$callsign]['remote_quality'] ?? null,
                'last_nodes_heard' => (string) ($routeMetrics[$callsign]['last_nodes_heard'] ?? ''),
                'nodes_broadcasts_received' => (int) ($routeMetrics[$callsign]['nodes_broadcasts_received'] ?? 0),
                'netrom_crosslink_enabled' => $crosslinkEnabled,
                'netrom_crosslink_probe_sent' => is_array($link) && !empty($link['crosslink_probe_sent']),
                'netrom_crosslink_probe_state' => $crosslinkProbeState,
                'netrom_frames_received' => is_array($link) ? (int) ($link['netrom_frames_received'] ?? 0) : 0,
                'netrom_seen_at' => is_array($link) ? (string) ($link['netrom_seen_at'] ?? '') : '',
                'netrom_seen' => is_array($link) && !empty($link['netrom_seen']),
                'netrom_outbound_acknowledged' => is_array($link) && !empty($link['netrom_outbound_acknowledged']),
                'netrom_outbound_acknowledged_at' => is_array($link) ? (string) ($link['netrom_outbound_acknowledged_at'] ?? '') : '',
                'link_type' => is_array($link) && ($link['state'] ?? '') === 'connected'
                    ? ((!empty($link['netrom_seen']) || !empty($link['netrom_outbound_acknowledged'])) ? 'Node-Node' : 'Uplink')
                    : '',
            ];
        }
        $snapshot = [
            'schema_version' => 8,
            'updated_at' => gmdate('c'),
            'worker_started_at' => $this->startedAt,
            'nodecall' => $this->localCall,
            'port' => $this->portNumber,
            'listener_ports' => array_values(array_unique(array_map('intval', $listenerPorts))),
            'peers' => $rows,
            'heard' => $heard,
            'chat_peers' => $chatPeers,
            'nodes' => array_values($nodes),
        ];
        if ($nodesTx !== []) {
            $snapshot['nodes_tx'] = $nodesTx;
        }
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return;
        }
        if ($this->portNumber === 1 && function_exists('cm_fido_axip_atomic_write')) {
            if (!cm_fido_axip_atomic_write($this->statusPath, $json . "\n")) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
                error_log('AX/IP status publication failed.');
            }
            return;
        }
        $temporary = $this->statusPath . '.tmp.' . getmypid();
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keep atomic publication and permissions on the local AX.25 link snapshot.
        @chmod($temporary, 0640);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep atomic publication and permissions on the local AX.25 link snapshot.
        if (!@rename($temporary, $this->statusPath)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep atomic publication and permissions on the local AX.25 link snapshot.
            @unlink($temporary);
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keep atomic publication and permissions on the local AX.25 link snapshot.
        @chmod($this->statusPath, 0640);
    }

    public function isConnected(string $peerCall): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        return $peerCall !== '' && ($this->links[$peerCall]['state'] ?? '') === 'connected';
    }

    public function isConnecting(string $peerCall): bool
    {
        return ($this->links[self::normalizeCall($peerCall)]['state'] ?? '') === 'connecting';
    }

    public function isNetromLink(string $peerCall): bool
    {
        $link = $this->links[self::normalizeCall($peerCall)] ?? [];
        return ($link['state'] ?? '') === 'connected'
            && (!empty($link['netrom_seen']) || !empty($link['netrom_outbound_acknowledged']));
    }

    /** Use an idle AX.25 transmit window without competing with queued mail or terminal data. */
    public function sendTransitNetrom(string $peer, string $packet, callable $send, callable $log): bool
    {
        if (strlen($packet) > 256 || !$this->transitWindowReady($peer)) {
            return false;
        }
        if ($this->kiss !== []) return $this->links[$peer]['kiss_window']->queue($packet,0xCF);
        return $this->sendInformation($peer, $this->links[$peer], "\xCF" . $packet, $send, $log, true);
    }

    public function transitWindowReady(string $peer): bool
    {
        $link = $this->links[$peer] ?? [];
        if (isset($link['kiss_window'])) {
            return $this->isConnected($peer) && $link['kiss_window']->drained() && !$link['kiss_window']->diagnostics()['remote_busy'];
        }
        return $this->isConnected($peer) && empty($link['application_queue'])
            && empty($link['queued_information']) && empty($link['pending_i_frame']) && empty($link['remote_busy']);
    }

    public function inp3NeighbourCost(string $peer): ?int
    {
        $link = $this->links[$peer] ?? [];
        if (!$this->isConnected($peer) || time() - (int) ($link['inp3_rtt_at'] ?? 0) > $this->probeInterval + 180) {
            return null;
        }
        return max(1, intdiv((int) $link['srtt'], 2));
    }

    public function queueTerminalNetrom(string $peerCall, string $packet): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        if (!$this->terminalQueueReady($peerCall) || strlen($packet) > 179) {
            return false;
        }
        if ($this->kiss !== []) return $this->links[$peerCall]['kiss_window']->queue($packet,0xCF);
        if (!$this->links[$peerCall]['application_queue']) $this->links[$peerCall]['queue_since'] = time();
        $this->links[$peerCall]['application_bytes'] += strlen($packet)+1;
        $this->links[$peerCall]['application_queue'][] = "\xCF" . $packet;
        return true;
    }

    public function netromReadLimit(): int
    {
        return $this->kiss === [] ? 159 : max(1,min(159,(int)$this->kiss['paclen']-20));
    }

    public function terminalQueueReady(string $peerCall): bool
    {
        $link = $this->links[self::normalizeCall($peerCall)] ?? [];
        if ($this->kiss !== []) {
            return ($link['state'] ?? '') === 'connected' && isset($link['kiss_window']) && $link['kiss_window']->ready();
        }
        return ($link['state'] ?? '') === 'connected' && count($link['application_queue'] ?? []) < 16;
    }

    /** Cancel a terminal-owned link, including an outstanding connection attempt. */
    public function releaseTerminalPeer(string $peerCall, callable $send, callable $log): void
    {
        $peerCall = self::normalizeCall($peerCall);
        if (!$this->isConnected($peerCall) && !$this->isConnecting($peerCall)) {
            return;
        }
        $send($peerCall, $this->buildCommandFrame($peerCall, 0x53));
        $this->links[$peerCall]['state'] = 'disconnected';
        $this->links[$peerCall]['connect_sent_at'] = null;
        $this->links[$peerCall]['next_connect_at'] = microtime(true) + $this->reconnectDelay;
        $this->links[$peerCall]['application_queue'] = [];
        $this->links[$peerCall]['application_bytes'] = 0;
        $log(['event' => 'ax25_terminal_link_released', 'peer' => $peerCall]);
    }

    public function isDisconnecting(string $peerCall): bool
    {
        return ($this->links[self::normalizeCall($peerCall)]['state'] ?? '') === 'disconnecting';
    }

    /** Start an on-demand AX.25 connection for an enabled MAP peer. */
    public function connectPeer(string $peerCall, callable $send, callable $log, bool $directForwarding = false): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || $peerCall === $this->localCall) {
            return false;
        }
        $link = $this->links[$peerCall] ?? null;
        if (is_array($link) && in_array(($link['state'] ?? ''), ['connecting', 'connected'], true)) {
            return true;
        }
        if (($link['state'] ?? '') === 'disconnecting') {
            return false;
        }
        $this->startConnection($peerCall, $this->clock(), $send, $log);
        if (isset($this->links[$peerCall])) {
            $this->links[$peerCall]['direct_forwarding'] = $directForwarding;
        }
        return ($this->links[$peerCall]['state'] ?? '') === 'connecting';
    }

    private ?CM_FIDO_AXIP_Pressure $pressure = null;

    public function setPressure(CM_FIDO_AXIP_Pressure $pressure): void { $this->pressure = $pressure; }

    public function pendingBytes(): array
    {
        return array_map(static fn($link) => $link['application_bytes'] ?? 0, $this->links);
    }

    /** Application bytes still queued or awaiting acknowledgment on this direct link. */
    public function unacknowledgedApplicationBytes(string $peer): ?int
    {
        $link = $this->links[$peer] ?? [];
        if (($link['state'] ?? '') !== 'connected') {
            return null;
        }
        if (isset($link['kiss_window'])) {
            return $link['kiss_window']->unacknowledgedBytes();
        }
        $pending = $link['pending_i_frame'] ?? '';
        return max(0, strlen($pending) - 18) + $link['application_bytes'] - count($link['application_queue']);
    }

    public function diagnostics(string $peer): array
    {
        $link = $this->links[$peer] ?? [];
        return array_intersect_key($link,array_flip(['state','vs','va','vr','remote_busy','application_bytes']))
            + ['ack_pending'=>!empty($link['pending_i_frame']),
                'queue_age'=>empty($link['application_queue']) ? 0 : time()-($link['queue_since'] ?? time())];
    }

    /** Queue PID 0xF0 application bytes on an established AX.25 link. */
    public function sendApplication(string $peerCall, string $bytes): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || $bytes === '' || ($this->links[$peerCall]['state'] ?? '') !== 'connected') {
            return false;
        }
        if ($this->kiss !== []) {
            return $this->links[$peerCall]['kiss_window']->queue($bytes);
        }
        $size = strlen($bytes) + (int)ceil(strlen($bytes)/180);
        if ($this->pressure && !$this->pressure->admit($peerCall,$size)) return false;
        if (!$this->links[$peerCall]['application_queue']) $this->links[$peerCall]['queue_since'] = time();
        $this->links[$peerCall]['application_bytes'] += $size;
        foreach (str_split($bytes, 180) as $chunk) {
            $this->links[$peerCall]['application_queue'][] = "\xF0" . $chunk;
        }
        return true;
    }

    /** Discard retired temporary peer state rather than retaining it in the engine. */
    public function forgetTemporaryPeer(string $peerCall): void
    {
        unset($this->links[$peerCall]);
    }

    /** Drop sequence and application state when its underlying TCP stream closes. */
    public function transportClosed(string $peerCall, callable $log, string $reason = 'tcp_transport_closed'): void
    {
        if (!isset($this->links[$peerCall])) {
            return;
        }
        $previous = $this->links[$peerCall];
        $link = $this->emptyLink();
        $link['last_heard'] = $previous['last_heard'];
        $link['last_heard_unix'] = $previous['last_heard_unix'];
        $link['next_connect_at'] = microtime(true);
        $this->links[$peerCall] = $link;
        $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => $reason]);
    }

    /** Close an application-managed forwarding session after its FBB exchange. */
    public function disconnectPeer(string $peerCall, callable $send, callable $log, bool $waitForDelivery = false): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || ($this->links[$peerCall]['state'] ?? '') !== 'connected') {
            return false;
        }
        if ($waitForDelivery) {
            $link = $this->links[$peerCall];
            if ($this->kiss !== [] ? !$link['kiss_window']->drained()
                : (!empty($link['application_queue']) || !empty($link['pending_i_frame']))) {
                return false;
            }
        }
        if (!$send($peerCall, $this->buildCommandFrame($peerCall, 0x53))) {
            $log(['event' => 'ax25_link_disconnect_send_failed', 'peer' => $peerCall]);
            return false;
        }
        $this->links[$peerCall]['state'] = 'disconnecting';
        $this->links[$peerCall]['disconnect_sent_at'] = $this->clock();
        $this->links[$peerCall]['disconnect_attempts'] = 1;
        $log(['event' => 'ax25_link_disconnect_sent', 'peer' => $peerCall]);
        return true;
    }

    public function tunePort1(int $frackMilliseconds, int $retries): void
    {
        $this->frackMilliseconds = max(100, min(60000, $frackMilliseconds));
        $this->maxConnectRetries = max(0, min(20, $retries));
    }

    /** Run connection and link timers and, when enabled, originate an INP3 probe. */
    public function tick(callable $send, callable $log, array $peerCalls = [], array $scheduledPeers = [], array $directForwardingPeers = [], array $persistentPeers = [], array $idleValidationBlockedPeers = [], array $unavailablePeers = []): void
    {
        if ($this->kiss !== []) {
            $this->tickKiss($send, $log);
            return;
        }
        $now = microtime(true);
        if ($this->autoConnect) {
            foreach ($peerCalls as $configuredCall) {
                $peerCall = self::normalizeCall((string) $configuredCall);
                if ($peerCall === '' || $peerCall === $this->localCall || isset($unavailablePeers[$peerCall])) {
                    continue;
                }
                $link = $this->links[$peerCall] ?? null;
                if (!is_array($link)) {
                    if (!isset($scheduledPeers[$peerCall])) {
                        $this->startConnection($peerCall, $now, $send, $log);
                    }
                    continue;
                }
                if (($link['state'] ?? '') === 'connecting') {
                    if ($now - (float) ($link['connect_sent_at'] ?? $now) < ($this->frackMilliseconds / 1000)) {
                        continue;
                    }
                    if ((int) ($link['connect_retries'] ?? 0) < $this->maxConnectRetries) {
                        $link['connect_retries'] = (int) ($link['connect_retries'] ?? 0) + 1;
                        $link['connect_attempts'] = (int) ($link['connect_attempts'] ?? 1) + 1;
                        $link['retries'] = (int) ($link['retries'] ?? 0) + 1;
                        $link['connect_sent_at'] = $now;
                        if ($send($peerCall, $this->buildCommandFrame($peerCall, 0x3F))) {
                            $link['control_frames_sent']++;
                            $log(['event' => 'ax25_link_initiation_retry', 'peer' => $peerCall, 'retry' => $link['connect_retries']]);
                        } else {
                            $log(['event' => 'ax25_link_initiation_send_failed', 'peer' => $peerCall, 'retry' => $link['connect_retries']]);
                        }
                        $this->links[$peerCall] = $link;
                    } else {
                        $link['state'] = 'disconnected';
                        $link['connect_sent_at'] = null;
                        $link['next_connect_at'] = $now + $this->reconnectDelay;
                        $this->links[$peerCall] = $link;
                        $log(['event' => 'ax25_link_initiation_exhausted', 'peer' => $peerCall, 'attempts' => (int) ($link['connect_attempts'] ?? 1), 'retry_delay' => $this->reconnectDelay]);
                    }
                    continue;
                }
                if (in_array(($link['state'] ?? ''), ['disconnected', 'frame_reject'], true)) {
                    $retryAt = (float) ($link['next_connect_at'] ?? 0);
                    if (!empty($persistentPeers[$peerCall])) {
                        if ($link['persistent_next_connect_at'] === null) {
                            $link['persistent_next_connect_at'] = $now + min(30, $this->reconnectDelay);
                            $this->links[$peerCall] = $link;
                        }
                        if ($retryAt > 0) {
                            $retryAt = min($retryAt, (float) $link['persistent_next_connect_at']);
                        }
                    }
                    if (!isset($scheduledPeers[$peerCall]) && $now >= $retryAt) {
                        $this->startConnection($peerCall, $now, $send, $log);
                    }
                }
            }
        }

        foreach ($this->links as $peerCall => &$link) {
            if ($link['state'] === 'disconnecting') {
                if ($now - $link['disconnect_sent_at'] >= $this->frackMilliseconds / 1000) {
                    if ($link['disconnect_attempts'] < max(1, $this->maxConnectRetries)) {
                        $send((string) $peerCall, $this->buildCommandFrame((string) $peerCall, 0x53));
                        $link['disconnect_attempts']++;
                        $link['disconnect_sent_at'] = $now;
                    } else {
                        $link['state'] = 'disconnected';
                        $link['next_connect_at'] = $now + $this->reconnectDelay;
                        $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => 'disconnect_timeout']);
                    }
                }
                continue;
            }
            if (($link['state'] ?? '') !== 'connected') {
                continue;
            }
            $link['direct_forwarding'] = isset($directForwardingPeers[$peerCall]);
            if (empty($persistentPeers[$peerCall]) || $link['direct_forwarding'] || isset($idleValidationBlockedPeers[$peerCall])
                || !empty($link['pending_i_frame']) || !empty($link['application_queue']) || !empty($link['queued_information'])) {
                $link['idle_poll_sent_at'] = null;
                $link['idle_poll_retries'] = 0;
            }
            if ($link['direct_forwarding'] && (!empty($link['netrom_seen']) || !empty($link['netrom_outbound_acknowledged']) || !empty($link['crosslink_probe_sent']))) {
                $this->disconnectPeer((string) $peerCall, $send, $log);
                continue;
            }
            if ($link['remote_busy_poll_at'] !== null) {
                if ($now < $link['remote_busy_poll_at']) {
                    continue;
                }
                if ($link['remote_busy_polls'] >= max(1, $this->maxConnectRetries)) {
                    $log(['event' => 'ax25_remote_busy_timeout', 'peer' => (string) $peerCall]);
                    if ($this->disconnectPeer((string) $peerCall, $send, $log)) {
                        $link['disconnect_reason'] = 'remote_busy_timeout';
                    } else {
                        $this->transportClosed((string) $peerCall, $log, 'remote_busy_timeout');
                    }
                    continue;
                }
                if ($this->sendDirectPoll((string) $peerCall, $link, $send) && !empty($link['pending_i_frame'])) {
                    $link['direct_recovery_poll'] = true;
                }
                $link['remote_busy_polls']++;
                $link['remote_busy_poll_at'] = $now + $this->frackMilliseconds / 1000;
                continue;
            }
            if ($link['direct_forwarding'] && !empty($link['pending_i_frame'])
                && $now - (float) $link['pending_i_sent_at'] >= $this->frackMilliseconds / 1000) {
                if ((int) $link['pending_i_retries'] + 1 >= max(1, $this->maxConnectRetries)) {
                    $log(['event' => 'ax25_information_timeout', 'peer' => $peerCall]);
                    $this->disconnectPeer((string) $peerCall, $send, $log);
                } else {
                    if ($this->sendDirectPoll((string) $peerCall, $link, $send)) {
                        $link['direct_recovery_poll'] = true;
                    }
                    $link['pending_i_sent_at'] = $now;
                    $link['pending_i_retries']++;
                }
                continue;
            }
            if (empty($link['direct_forwarding']) && !empty($link['pending_i_frame']) && $now - (float) $link['pending_i_sent_at'] >= 5.0) {
                if ((int) $link['pending_i_retries'] < 2) {
                    $link['pending_i_retries']++;
                    $link['retries'] = (int) ($link['retries'] ?? 0) + 1;
                    $link['pending_i_sent_at'] = $now;
                    if ($send((string) $peerCall, (string) $link['pending_i_frame'])) {
                        $log(['event' => 'ax25_information_retry', 'peer' => $peerCall, 'retry' => $link['pending_i_retries']]);
                    }
                } else {
                    $log(['event' => 'ax25_information_timeout', 'peer' => $peerCall]);
                    // Do not discard an unacknowledged sequence number while
                    // continuing the connection. Reset the link instead.
                    if ($this->disconnectPeer((string) $peerCall, $send, $log)) {
                        $link['disconnect_reason'] = 'information_timeout';
                    } else {
                        $this->transportClosed((string) $peerCall, $log, 'information_timeout');
                    }
                    continue;
                }
            }
            if (!empty($persistentPeers[$peerCall]) && !$link['direct_forwarding'] && !isset($idleValidationBlockedPeers[$peerCall])
                && empty($link['pending_i_frame']) && empty($link['application_queue']) && empty($link['queued_information'])) {
                $sentAt = $link['idle_poll_sent_at'];
                $due = $sentAt === null
                    ? $now - (float) $link['last_link_activity'] >= 60.0
                    : $now - (float) $sentAt >= $this->frackMilliseconds / 1000;
                if ($due && $sentAt !== null && (int) $link['idle_poll_retries'] >= $this->maxConnectRetries) {
                    $log(['event' => 'ax25_idle_validation_timeout', 'peer' => (string) $peerCall]);
                    if ($this->disconnectPeer((string) $peerCall, $send, $log)) {
                        $link['disconnect_reason'] = 'idle_validation_timeout';
                    } else {
                        $this->transportClosed((string) $peerCall, $log, 'idle_validation_timeout');
                    }
                    continue;
                }
                if ($due) {
                    $remoteCall = self::normalizeCall((string) ($link['remote_ax25_call'] ?? '')) ?: (string) $peerCall;
                    $control = (((int) $link['vr'] & 7) << 5) | 0x11;
                    $sent = $send((string) $peerCall, $this->buildCommandFrame($remoteCall, $control));
                    if ($sentAt !== null) {
                        $link['idle_poll_retries']++;
                    }
                    $link['idle_poll_sent_at'] = $now;
                    $log(['event' => $sent ? 'ax25_idle_validation_poll' : 'ax25_idle_validation_send_failed',
                        'peer' => (string) $peerCall, 'retry' => (int) $link['idle_poll_retries']]);
                }
            }
            if (!empty($link['queued_information']) && empty($link['pending_i_frame']) && empty($link['remote_busy'])) {
                $queued = (string) $link['queued_information'];
                $link['queued_information'] = null;
                if (!$this->sendInformation((string) $peerCall, $link, $queued, $send, $log)) {
                    $link['queued_information'] = $queued;
                }
            }
            if (!empty($link['application_queue']) && empty($link['pending_i_frame']) && empty($link['remote_busy'])) {
                $queuedApplication = (string) array_shift($link['application_queue']);
                if (!$this->sendInformation((string) $peerCall, $link, $queuedApplication, $send, $log)) {
                    array_unshift($link['application_queue'], $queuedApplication);
                } else {
                    $link['application_bytes'] -= strlen($queuedApplication);
                }
            }
            // Keep node discovery traffic off a direct BBS forwarding link.
            if (isset($directForwardingPeers[$peerCall])) {
                continue;
            }
            if (in_array((string) $peerCall, $this->netromCrosslinkPeers, true)
                && empty($link['netrom_seen'])
                && empty($link['crosslink_probe_sent'])
                && empty($link['pending_i_frame'])
                && empty($link['queued_information'])
                && empty($link['remote_busy'])
                && $now >= (float) ($link['next_crosslink_probe'] ?? 0)) {
                if ($this->sendRttRequest((string) $peerCall, $link, $now, $send, $log, true)) {
                    $link['crosslink_probe_sent'] = true;
                }
            }
            if ($this->enableInp3 && empty($link['pending_i_frame']) && empty($link['queued_information']) && empty($link['remote_busy']) && $now >= (float) ($link['next_inp3_probe'] ?? 0)) {
                $this->sendRttRequest((string) $peerCall, $link, $now, $send, $log);
            }
        }
        unset($link);
    }

    private function clock(): float
    {
        return $this->kiss === [] ? microtime(true) : hrtime(true) / 1e9;
    }

    private function newKissWindow(): CM_FIDO_AX25_KISS_Window
    {
        return new CM_FIDO_AX25_KISS_Window((int) $this->kiss['maxframe'], (int) $this->kiss['paclen'],
            $this->frackMilliseconds / 1000, (int) $this->kiss['resptime'] / 1000, $this->maxConnectRetries);
    }

    private function kissSender(string $peer, callable $send): callable
    {
        return function (int $control, string $payload, bool $command) use ($peer, $send): bool {
            $header = self::encodeAddress($peer, false, $command) . self::encodeAddress($this->localCall, true, !$command);
            return $send($peer, $header . chr($control) . $payload);
        };
    }

    private function addFcs(string $body): string
    {
        if ($this->kiss !== []) {
            return $body;
        }
        $fcs = (~cm_fido_axip_crc($body)) & 0xFFFF;
        return $body . chr($fcs & 0xFF) . chr(($fcs >> 8) & 0xFF);
    }

    public function applicationReadLimit(): int
    {
        return $this->kiss === [] ? 180 : min(180, (int) $this->kiss['paclen'] * 4);
    }

    public function resetKissTransport(): void
    {
        if ($this->kiss !== []) {
            $this->links = [];
        }
    }

    public function kissHasTraffic(string $peer): bool
    {
        return isset($this->links[$peer]['kiss_window']) && $this->links[$peer]['kiss_window']->hadInformation();
    }

    public function kissLinkStatus(): array
    {
        $rows = [];
        foreach ($this->links as $peer => $link) {
            $rows[] = [
                'peer' => (string) $peer, 'state' => $link['state'], 'direction' => $link['direction'],
                'outstanding' => isset($link['kiss_window']) ? $link['kiss_window']->pending() : 0,
                'queued' => isset($link['kiss_window']) ? $link['kiss_window']->queued() : 0,
            ] + (isset($link['kiss_window']) ? $link['kiss_window']->diagnostics() : []);
        }
        return $rows;
    }

    private function tickKiss(callable $send, callable $log): void
    {
        $now = $this->clock();
        foreach ($this->links as $call => &$link) {
            $peer = (string) $call;
            if ($link['state'] === 'connecting') {
                if ($now - $link['connect_sent_at'] >= $this->frackMilliseconds / 1000) {
                    if ($link['connect_retries'] >= $this->maxConnectRetries) {
                        $log(['event' => 'ax25_link_initiation_exhausted', 'peer' => $peer]);
                        unset($this->links[$call]);
                    } elseif ($send($peer, $this->buildCommandFrame($peer, 0x3F))) {
                        $link['connect_retries']++;
                        $link['connect_sent_at'] = $now;
                    }
                }
            } elseif ($link['state'] === 'connected') {
                if (!$link['kiss_window']->tick($now, $this->kissSender($peer, $send))) {
                    $log(['event' => 'ax25_information_timeout', 'peer' => $peer]);
                    $this->releaseTerminalPeer($peer, $send, $log);
                }
            } else {
                unset($this->links[$call]);
            }
        }
        unset($link);
    }

    private function startConnection(string $peerCall, float $now, callable $send, callable $log): void
    {
        $link = $this->emptyLink();
        $link['state'] = 'connecting';
        $link['direction'] = 'outbound';
        $link['last_heard'] = '';
        $link['last_heard_unix'] = 0;
        $link['retries'] = 0;
        $link['connect_attempts'] = 1;
        $link['connect_retries'] = 0;
        $link['connect_sent_at'] = $now;
        $link['next_connect_at'] = null;
        $frame = $this->buildCommandFrame($peerCall, 0x3F); // SABM command with P bit set.
        if ($send($peerCall, $frame)) {
            $link['control_frames_sent'] = 1;
            $log(['event' => 'ax25_link_initiation_sent', 'peer' => $peerCall, 'port' => $this->portNumber]);
        } else {
            $log(['event' => 'ax25_link_initiation_send_failed', 'peer' => $peerCall, 'retry' => 0]);
            if ($this->kiss !== []) {
                return;
            }
        }
        $this->links[$peerCall] = $link;
    }

    private function connectedLink(array $previous, string $direction, int $now): array
    {
        $link = array_merge($this->emptyLink(), $previous);
        $wasConnecting = ($previous['state'] ?? '') === 'connecting';
        $link['state'] = 'connected';
        $link['direction'] = $direction;
        unset($link['disconnect_reason']);
        $link['connected_at'] = gmdate('c', $now);
        $link['persistent_next_connect_at'] = null;
        $link['last_heard'] = gmdate('c', $now);
        $link['last_heard_unix'] = $now;
        $link['last_link_activity'] = microtime(true);
        $link['idle_poll_sent_at'] = null;
        $link['idle_poll_retries'] = 0;
        $counterSource = $wasConnecting ? $previous : [];
        $link['frames_received'] = (int) ($counterSource['frames_received'] ?? 0) + 1;
        $link['control_frames_sent'] = (int) ($counterSource['control_frames_sent'] ?? 0);
        $link['retries'] = $wasConnecting ? (int) ($previous['retries'] ?? 0) : 0;
        $link['queue_depth'] = 0;
        $link['vr'] = $link['vs'] = $link['va'] = 0;
        $link['remote_busy'] = false;
        $link['remote_busy_poll_at'] = null;
        $link['remote_busy_polls'] = 0;
        $link['direct_recovery_poll'] = false;
        $link['modulo'] = 8;
        $link['info_frames_sent'] = 0;
        $link['rtt_replies_received'] = 0;
        $link['srtt'] = null;
        $link['inp3_rtt_at'] = 0;
        $link['remote_srtt'] = null;
        $link['last_rtt'] = null;
        $link['next_inp3_probe'] = microtime(true) + 2.0;
        $link['next_crosslink_probe'] = microtime(true) + 2.0;
        $link['crosslink_probe_sent'] = false;
        $link['netrom_seen'] = false;
        $link['netrom_seen_at'] = '';
        $link['netrom_outbound_acknowledged'] = false;
        $link['netrom_outbound_acknowledged_at'] = '';
        $link['pending_i_netrom'] = false;
        $link['netrom_frames_received'] = 0;
        $link['pending_rtt_id'] = null;
        $link['pending_rtt_sent_at'] = null;
        $link['pending_i_frame'] = null;
        $link['pending_i_sent_at'] = null;
        $link['pending_i_ns'] = null;
        $link['pending_i_netrom'] = false;
        $link['pending_i_retries'] = 0;
        $link['queued_information'] = null;
        $link['application_queue'] = [];
        $link['application_bytes'] = 0;
        $link['connect_sent_at'] = null;
        $link['next_connect_at'] = null;
        if ($this->kiss !== []) {
            $link['kiss_window'] = $this->newKissWindow();
        }
        return $link;
    }

    private function acknowledgeInformation(string $peerCall, array &$link, int $nr, callable $log): void
    {
        if (empty($link['pending_i_frame'])) {
            return;
        }
        $expected = (((int) ($link['pending_i_ns'] ?? 0)) + 1) & 0x07;
        if (($nr & 0x07) !== $expected) {
            return;
        }
        $pendingNs = (int) ($link['pending_i_ns'] ?? 0);
        $pendingNetrom = !empty($link['pending_i_netrom']);
        if (!empty($link['direct_forwarding']) && strcasecmp(substr($link['pending_i_frame'], 15, -2), "\xf0BBS\r") === 0) {
            $log(['event' => 'packet_fbb_outbound_bbs_link_acknowledged', 'peer' => $peerCall,
                'remote_busy' => $link['remote_busy']]);
        }
        $link['va'] = $expected;
        $link['pending_i_frame'] = null;
        $link['pending_i_sent_at'] = null;
        $link['pending_i_ns'] = null;
        $link['pending_i_netrom'] = false;
        $link['pending_i_retries'] = 0;
        $link['direct_recovery_poll'] = false;
        if ($pendingNetrom) {
            $link['netrom_outbound_acknowledged'] = true;
            $link['netrom_outbound_acknowledged_at'] = gmdate('c');
            $log([
                'event' => 'netrom_information_acknowledged',
                'peer' => $peerCall,
                'port' => $this->portNumber,
                'pid' => '0xCF',
                'ax25_ns' => $pendingNs,
                'ax25_nr' => $expected,
            ]);
        }
    }

    private function recordNetromFrame(string $peerCall, array &$link, string $raw, callable $log): void
    {
        // NET/ROM I frames have PID 0xCF followed by a 15-byte network header
        // and a 5-byte transport header. Classify them before AX.25 sequence
        // acceptance so an out-of-window frame still identifies the link type.
        if (strlen($raw) < 36 || ord($raw[15]) !== 0xCF) {
            return;
        }
        $netromDestination = self::decodeNetromCall(substr($raw, 16, 7));
        $netromSource = self::decodeNetromCall(substr($raw, 23, 7));
        if ($netromDestination === null || $netromSource === null) {
            return;
        }
        $control = ord($raw[14]);
        $receivedNs = ($control >> 1) & 0x07;
        $expectedNs = (int) ($link['vr'] ?? 0);
        $link['netrom_frames_received'] = (int) ($link['netrom_frames_received'] ?? 0) + 1;
        $link['netrom_seen_at'] = gmdate('c');
        if (empty($link['netrom_seen'])) {
            $link['netrom_seen'] = true;
            $log([
                'event' => 'netrom_crosslink_seen',
                'peer' => $peerCall,
                'port' => $this->portNumber,
                'pid' => '0xCF',
                'ax25_control' => sprintf('0x%02X', $control),
                'ax25_ns' => $receivedNs,
                'ax25_nr' => ($control >> 5) & 0x07,
                'ax25_expected_ns' => $expectedNs,
                'ax25_sequence_match' => $receivedNs === $expectedNs,
                'netrom_l3_destination' => $netromDestination,
                'netrom_l3_source' => $netromSource,
                'netrom_ttl' => ord($raw[30]) & 0x0F,
                'netrom_transport_opcode' => sprintf('0x%02X', ord($raw[35])),
                'netrom_frame_bytes' => strlen($raw),
            ]);
        }
    }

    private function handleNetromInformation(string $peerCall, array &$link, string $raw, callable $send, callable $log): void
    {
        if (strlen($raw) < 17 || ord($raw[15]) !== 0xCF || (!$this->allowInp3 && !$this->enableInp3)) {
            return;
        }
        // The L3RTT handler below requires the complete fixed-size L3 message.
        if (strlen($raw) < 16 + 256) {
            return;
        }
        $l3 = substr($raw, 16, 256);
        $destination = self::decodeNetromCall(substr($l3, 0, 7));
        $source = self::decodeNetromCall(substr($l3, 7, 7));
        if ($destination !== 'L3RTT' || $source === null || ord($l3[14]) < 1) {
            return;
        }
        $data = substr($l3, 20, 236);
        if (strlen($data) !== 236 || substr($l3, 15, 5) !== "\x00\x00\x00\x00\x05" || substr($data, 0, 7) !== 'L3RTT: ' || $data[6] !== ' ' || $data[17] !== ' ' || $data[28] !== ' ' || $data[39] !== ' ' || $data[50] !== ' ') {
            $log(['event' => 'inp3_rtt_rejected', 'peer' => $peerCall, 'reason' => 'invalid_rtt_message']);
            return;
        }

        if ($source === $this->localCall) {
            $rttId = trim(substr($data, 40, 10));
            $sentAt = $link['pending_rtt_sent_at'] ?? null;
            if ($rttId === '' || $rttId !== (string) ($link['pending_rtt_id'] ?? '') || !is_numeric($sentAt)) {
                return;
            }
            $elapsedTicks = max(1, (int) round((microtime(true) - (float) $sentAt) * 100));
            if ($elapsedTicks > 60000) {
                return;
            }
            $link['last_rtt'] = $elapsedTicks;
            $link['inp3_rtt_at'] = time();
            $link['srtt'] = $link['srtt'] === null ? $elapsedTicks : (int) floor(((int) $link['srtt'] * 80 + $elapsedTicks * 20) / 100);
            $link['rtt_replies_received']++;
            $link['pending_rtt_id'] = null;
            $link['pending_rtt_sent_at'] = null;
            $link['next_inp3_probe'] = microtime(true) + $this->probeInterval;
            $log(['event' => 'inp3_rtt_reply', 'peer' => $peerCall, 'rtt_10ms' => $elapsedTicks, 'srtt_10ms' => $link['srtt']]);
            return;
        }

        if ($source !== $peerCall) {
            return;
        }

        if (!$this->allowInp3 || ord($l3[14]) < 2) {
            return;
        }
        $remoteSrttText = trim(substr($data, 18, 10));
        if ($remoteSrttText !== '' && preg_match('/^\d+$/', $remoteSrttText) && (int) $remoteSrttText < 60000) {
            $link['remote_srtt'] = (int) $remoteSrttText;
        }
        $l3[14] = chr(ord($l3[14]) - 1);
        $echo = "\xCF" . $l3;
        if (!empty($link['pending_i_frame']) || !empty($link['remote_busy'])) {
            $link['queued_information'] = $echo;
        } elseif (!$this->sendInformation($peerCall, $link, $echo, $send, $log)) {
            $link['queued_information'] = $echo;
        }
        $log(['event' => 'inp3_rtt_request_echoed', 'peer' => $peerCall, 'remote_srtt_10ms' => $link['remote_srtt']]);
    }

    private function sendRttRequest(string $peerCall, array &$link, float $now, callable $send, callable $log, bool $crosslinkProbe = false): bool
    {
        $link['next_rtt_id'] = (int) ($link['next_rtt_id'] ?? 0) + 1;
        $rttId = (string) $link['next_rtt_id'];
        $stamp = sprintf('%10d %10d %10d %10d ', (int) ((hrtime(true) / 10000000) % 4294967296), (int) ($link['srtt'] ?? 0), (int) ($link['last_rtt'] ?? 0), (int) $rttId);
        $data = str_pad('L3RTT: ' . $stamp, 236, ' ');
        $data = substr_replace($data, str_pad(substr($this->nodeAlias, 0, 6), 7), 51, 7);
        $data = substr_replace($data, str_pad('LEVEL3_V2.1', 12), 58, 12);
        $data = substr_replace($data, str_pad(substr('CMFIDO001', 0, 9), 9), 70, 9);
        $data = substr_replace($data, str_pad('$M9000 $N $H20', 20), 79, 20);
        $l3 = self::encodeNetromCall('L3RTT', true) . self::encodeNetromCall($this->localCall) . chr(2) . "\x00\x00\x00\x00\x05" . $data;
        if (strlen($l3) !== 256) {
            $link['next_inp3_probe'] = $now + 60.0;
            $link['next_crosslink_probe'] = $now + 60.0;
            if ($crosslinkProbe) {
                $log(['event' => 'netrom_crosslink_probe_send_failed', 'peer' => $peerCall, 'port' => $this->portNumber, 'reason' => 'invalid_probe_length', 'l3_frame_bytes' => strlen($l3)]);
            }
            return false;
        }
        if (!$this->sendInformation($peerCall, $link, "\xCF" . $l3, $send, $log, true)) {
            $link['next_inp3_probe'] = $now + 60.0;
            $link['next_crosslink_probe'] = $now + 60.0;
            if ($crosslinkProbe) {
                $log(['event' => 'netrom_crosslink_probe_send_failed', 'peer' => $peerCall, 'port' => $this->portNumber, 'reason' => 'ax25_send_failed']);
            }
            return false;
        }
        $link['pending_rtt_id'] = $rttId;
        $link['pending_rtt_sent_at'] = microtime(true);
        $link['next_inp3_probe'] = $now + 60.0;
        $probeFrame = (string) ($link['pending_i_frame'] ?? '');
        $probeControl = strlen($probeFrame) > 14 ? ord($probeFrame[14]) : 0;
        if ($crosslinkProbe) {
            $link['next_crosslink_probe'] = $now + 60.0;
            $log([
                'event' => 'netrom_crosslink_probe_sent',
                'peer' => $peerCall,
                'port' => $this->portNumber,
                'pid' => '0xCF',
                'ax25_address_role' => 'command',
                'ax25_destination_c' => 1,
                'ax25_source_c' => 0,
                'ax25_control' => sprintf('0x%02X', $probeControl),
                'ax25_ns' => ($probeControl >> 1) & 7,
                'ax25_nr' => ($probeControl >> 5) & 7,
                'netrom_l3_destination' => 'L3RTT',
                'netrom_l3_source' => $this->localCall,
                'netrom_ttl' => 2,
                'netrom_transport_opcode' => '0x05',
                'ax25_frame_bytes' => max(0, strlen($probeFrame) - 2),
                'udp_datagram_bytes' => strlen($probeFrame),
            ]);
        } else {
            $log([
                'event' => 'inp3_rtt_request_sent',
                'peer' => $peerCall,
                'port' => $this->portNumber,
                'pid' => '0xCF',
                'ax25_address_role' => 'command',
                'ax25_destination_c' => 1,
                'ax25_source_c' => 0,
                'ax25_control' => sprintf('0x%02X', $probeControl),
                'ax25_ns' => ($probeControl >> 1) & 7,
                'ax25_nr' => ($probeControl >> 5) & 7,
                'ax25_frame_bytes' => max(0, strlen($probeFrame) - 2),
                'udp_datagram_bytes' => strlen($probeFrame),
            ]);
        }
        return true;
    }

    private function sendDirectPoll(string $peer, array $link, callable $send): bool
    {
        $address = self::normalizeCall((string) ($link['remote_ax25_call'] ?? '')) ?: $peer;
        $control = ((int) $link['vr'] << 5) | 0x11;
        return $send($peer, $this->buildCommandFrame($address, $control));
    }

    private function sendInformation(string $peerCall, array &$link, string $payload, callable $send, callable $log, bool $command = false): bool
    {
        if (!empty($link['pending_i_frame']) || !empty($link['remote_busy'])) {
            return false;
        }
        $ns = (int) $link['vs'];
        $nr = (int) $link['vr'];
        $direct = !empty($link['direct_forwarding']);
        $command = $command || $direct;
        $control = (($nr & 7) << 5) | (($ns & 7) << 1) | ($direct ? 0x10 : 0);
        $remoteCall = self::normalizeCall((string) ($link['remote_ax25_call'] ?? '')) ?: $peerCall;
        $body = self::encodeAddress($remoteCall, false, $command) . self::encodeAddress($this->localCall, true, !$command) . chr($control) . $payload;
        $fcs = (~cm_fido_axip_crc($body)) & 0xFFFF;
        $frame = $body . chr($fcs & 0xFF) . chr(($fcs >> 8) & 0xFF);
        if (!$send($peerCall, $frame)) {
            $log(['event' => 'ax25_information_send_failed', 'peer' => $peerCall]);
            return false;
        }
        $link['pending_i_frame'] = $frame;
        $link['pending_i_ns'] = $ns;
        $link['pending_i_netrom'] = $payload !== '' && ord($payload[0]) === 0xCF;
        $link['pending_i_sent_at'] = microtime(true);
        $link['pending_i_retries'] = 0;
        $link['vs'] = ($ns + 1) & 7;
        $link['info_frames_sent']++;
        if ($direct && strcasecmp($payload, "\xf0BBS\r") === 0) {
            $log(['event' => 'packet_fbb_outbound_bbs_link_sent', 'peer' => $peerCall]);
        }
        return true;
    }

    private static function encodeNetromCall(string $callsign, bool $special = false): string
    {
        $parts = explode('-', strtoupper($callsign), 2);
        $base = $parts[0] ?? '';
        $ssid = isset($parts[1]) ? (int) $parts[1] : 0;
        $encoded = '';
        foreach (str_split(str_pad(substr($base, 0, 6), 6, ' ')) as $character) {
            $encoded .= chr(ord($character) << 1);
        }
        return $encoded . chr(($special ? 0xE0 : 0x60) | (($ssid & 0x0F) << 1));
    }

    private static function decodeNetromCall(string $field): ?string
    {
        if (strlen($field) !== 7) {
            return null;
        }
        $call = '';
        for ($index = 0; $index < 6; $index++) {
            $character = chr(ord($field[$index]) >> 1);
            if (!preg_match('/^[A-Z0-9 ]$/', $character)) {
                return null;
            }
            $call .= $character;
        }
        $base = rtrim($call);
        if ($base === '' || !preg_match('/^[A-Z0-9]{1,6}$/', $base)) {
            return null;
        }
        $ssid = (ord($field[6]) >> 1) & 0x0F;
        return $base . ($ssid > 0 ? '-' . $ssid : '');
    }

    private function reply(string $peerCall, array &$link, int $control, callable $send, callable $log): void
    {
        $remoteCall = self::normalizeCall((string) ($link['remote_ax25_call'] ?? '')) ?: $peerCall;
        $response = $this->buildControlFrame($remoteCall, $control);
        $sent = $send($peerCall, $response);
        if ($sent) {
            $link['control_frames_sent']++;
        } else {
            $log(['event' => 'ax25_control_response_failed', 'peer' => $peerCall, 'control' => $control]);
        }
    }

    private function buildControlFrame(string $peerCall, int $control): string
    {
        $destination = self::encodeAddress($peerCall, false, false);
        $source = self::encodeAddress($this->localCall, true, true);
        $body = $destination . $source . chr($control & 0xFF);
        return $this->addFcs($body);
    }

    private function buildCommandFrame(string $peerCall, int $control): string
    {
        $destination = self::encodeAddress($peerCall, false, true);
        $source = self::encodeAddress($this->localCall, true, false);
        $body = $destination . $source . chr($control & 0xFF);
        return $this->addFcs($body);
    }

    private static function encodeAddress(string $callsign, bool $last, bool $command): string
    {
        $parts = explode('-', strtoupper($callsign), 2);
        $base = $parts[0] ?? '';
        $ssid = isset($parts[1]) ? (int) $parts[1] : 0;
        $encoded = '';
        foreach (str_split(str_pad(substr($base, 0, 6), 6, ' ')) as $character) {
            $encoded .= chr(ord($character) << 1);
        }
        $ssidByte = 0x60 | (($ssid & 0x0F) << 1) | ($last ? 1 : 0);
        if ($command) {
            $ssidByte |= 0x80;
        }
        return $encoded . chr($ssidByte);
    }

    private function emptyLink(): array
    {
        return [
            'state' => 'disconnected',
            'direction' => 'inbound',
            'remote_ax25_call' => '',
            'connected_at' => '',
            'last_heard' => gmdate('c'),
            'last_heard_unix' => time(),
            'last_link_activity' => microtime(true),
            'idle_poll_sent_at' => null,
            'idle_poll_retries' => 0,
            'frames_received' => 0,
            'control_frames_sent' => 0,
            'retries' => null,
            'queue_depth' => null,
            'vr' => 0,
            'vs' => 0,
            'va' => 0,
            'remote_busy' => false,
            'remote_busy_poll_at' => null,
            'remote_busy_polls' => 0,
            'direct_recovery_poll' => false,
            'modulo' => 8,
            'info_frames_sent' => 0,
            'rtt_replies_received' => 0,
            'srtt' => null,
            'remote_srtt' => null,
            'last_rtt' => null,
            'next_inp3_probe' => 0.0,
            'next_crosslink_probe' => 0.0,
            'crosslink_probe_sent' => false,
            'netrom_seen' => false,
            'netrom_seen_at' => '',
            'netrom_outbound_acknowledged' => false,
            'netrom_outbound_acknowledged_at' => '',
            'pending_i_netrom' => false,
            'netrom_frames_received' => 0,
            'next_rtt_id' => 0,
            'pending_rtt_id' => null,
            'pending_rtt_sent_at' => null,
            'pending_i_frame' => null,
            'pending_i_sent_at' => null,
            'pending_i_ns' => null,
            'pending_i_retries' => 0,
            'queued_information' => null,
            'application_queue' => [], 'application_bytes'=>0,
            'connect_attempts' => 0,
            'connect_retries' => 0,
            'connect_sent_at' => null,
            'next_connect_at' => null,
            'persistent_next_connect_at' => null,
        ];
    }

    private static function normalizeCall(string $callsign): string
    {
        $callsign = strtoupper(trim($callsign));
        return preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign) ? $callsign : '';
    }
}
