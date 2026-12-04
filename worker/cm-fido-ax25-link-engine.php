<?php
declare(strict_types=1);

/**
 * Minimal inbound AX.25 connected-mode engine for direct AX/IP MAP peers.
 *
 * It handles modulo-8 SABM/UA, DISC, I and supervisory frames. Application
 * information is already durably staged by the AX/IP worker before this class
 * acknowledges an I frame. Read-only NET/ROM route learning is separate.
 */
final class CM_FIDO_AX25_Link_Engine
{
    private $localCall;
    private $portNumber;
    private $statusPath;
    private $startedAt;
    private $links = [];

    public function __construct(string $localCall, int $portNumber, string $statusPath)
    {
        $this->localCall = self::normalizeCall($localCall);
        $this->portNumber = max(1, min(255, $portNumber));
        $this->statusPath = $statusPath;
        $this->startedAt = gmdate('c');
    }

    public function handle(array $frame, string $peerCall, callable $send, callable $log): void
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
        $now = time();

        if ($unmasked === 0x2F) { // SABM: start/reset a modulo-8 link.
            $this->links[$peerCall] = [
                'state' => 'connected',
                'direction' => 'inbound',
                'connected_at' => gmdate('c', $now),
                'last_heard' => gmdate('c', $now),
                'last_heard_unix' => $now,
                'frames_received' => 1,
                'control_frames_sent' => 0,
                'retries' => null,
                'queue_depth' => null,
                'vr' => 0,
                'vs' => 0,
                'va' => 0,
                'remote_busy' => false,
                'modulo' => 8,
            ];
            $this->reply($peerCall, $this->links[$peerCall], 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            $log(['event' => 'ax25_link_connected', 'peer' => $peerCall, 'direction' => 'inbound', 'port' => $this->portNumber]);
            return;
        }

        if (!isset($this->links[$peerCall])) {
            if ($unmasked === 0x6F) { // SABME is not negotiated in this initial modulo-8 stage.
                $link = $this->emptyLink();
                $link['state'] = 'frame_reject';
                $link['frames_received'] = 1;
                $this->links[$peerCall] = $link;
                $this->reply($peerCall, $this->links[$peerCall], 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
                $log(['event' => 'ax25_link_extended_mode_rejected', 'peer' => $peerCall]);
            } elseif ($unmasked === 0x43) {
                $link = $this->emptyLink();
                $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            } elseif (($control & 0x01) === 0 || ($control & 0x03) === 1) {
                $link = $this->emptyLink();
                $this->reply($peerCall, $link, 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
            }
            return;
        }

        $link = &$this->links[$peerCall];
        $link['last_heard'] = gmdate('c', $now);
        $link['last_heard_unix'] = $now;
        $link['frames_received']++;

        if ($unmasked === 0x43) { // DISC
            $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            $link['state'] = 'disconnected';
            $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => 'remote_disc']);
            unset($link);
            return;
        }
        if ($unmasked === 0x0F) { // DM
            $link['state'] = 'disconnected';
            $log(['event' => 'ax25_link_disconnected', 'peer' => $peerCall, 'reason' => 'remote_dm']);
            unset($link);
            return;
        }
        if ($unmasked === 0x87) { // FRMR
            $link['state'] = 'frame_reject';
            $log(['event' => 'ax25_link_frame_reject', 'peer' => $peerCall]);
            unset($link);
            return;
        }
        if ($unmasked === 0x2F) { // Peer re-established the link.
            $link['vr'] = $link['vs'] = $link['va'] = 0;
            $link['remote_busy'] = false;
            $link['state'] = 'connected';
            $this->reply($peerCall, $link, 0x63 | ($pollFinal ? 0x10 : 0), $send, $log);
            unset($link);
            return;
        }

        if (($control & 0x01) === 0) { // I frame, modulo 8.
            $ns = ($control >> 1) & 0x07;
            $nr = ($control >> 5) & 0x07;
            $link['va'] = $nr; // There is no outbound information queue in Stage 1.
            if ($link['state'] !== 'connected') {
                $this->reply($peerCall, $link, 0x0F | ($pollFinal ? 0x10 : 0), $send, $log);
            } elseif ($ns === $link['vr']) {
                // The validated frame has been stored in the worker spool before
                // handle() is called, so it is safe to acknowledge this sequence.
                $link['vr'] = ($link['vr'] + 1) & 0x07;
                $link['remote_busy'] = false;
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x01) | ($pollFinal ? 0x10 : 0), $send, $log);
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
            } elseif ($function === 0x01) {
                $link['remote_busy'] = false;
            }
            if ($pollFinal) {
                $this->reply($peerCall, $link, (($link['vr'] << 5) | 0x01 | 0x10), $send, $log);
            }
        }
        unset($link);
    }

    public function publish(array $peers, array $listenerPorts, array $routeMetrics = []): void
    {
        $rows = [];
        foreach ($peers as $callsign => $peer) {
            $link = $this->links[$callsign] ?? null;
            $rows[$callsign] = [
                'callsign' => $callsign,
                'state' => is_array($link) ? (string) $link['state'] : 'waiting',
                'direction' => is_array($link) ? (string) $link['direction'] : '',
                'connected_at' => is_array($link) ? (string) $link['connected_at'] : '',
                'last_heard' => is_array($link) ? (string) $link['last_heard'] : (isset($peer['last_seen']) && $peer['last_seen'] ? gmdate('c', (int) $peer['last_seen']) : ''),
                'frames_received' => is_array($link) ? (int) $link['frames_received'] : 0,
                'control_frames_sent' => is_array($link) ? (int) $link['control_frames_sent'] : 0,
                'retries' => is_array($link) ? $link['retries'] : null,
                'queue_depth' => is_array($link) ? $link['queue_depth'] : null,
                'retry_percent' => null,
                'maxframe' => null,
                'frack' => null,
                'srtt' => null,
                'remote_srtt' => null,
                'remote_busy' => is_array($link) ? (bool) $link['remote_busy'] : false,
                'modulo' => is_array($link) ? (int) $link['modulo'] : 8,
                'route_quality' => $routeMetrics[$callsign]['route_quality'] ?? null,
                'routed_nodes' => $routeMetrics[$callsign]['routed_nodes'] ?? null,
                'remote_quality' => $routeMetrics[$callsign]['remote_quality'] ?? null,
                'last_nodes_heard' => (string) ($routeMetrics[$callsign]['last_nodes_heard'] ?? ''),
                'nodes_broadcasts_received' => (int) ($routeMetrics[$callsign]['nodes_broadcasts_received'] ?? 0),
            ];
        }
        $snapshot = [
            'schema_version' => 3,
            'updated_at' => gmdate('c'),
            'worker_started_at' => $this->startedAt,
            'nodecall' => $this->localCall,
            'port' => $this->portNumber,
            'listener_ports' => array_values(array_unique(array_map('intval', $listenerPorts))),
            'peers' => $rows,
        ];
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return;
        }
        $temporary = $this->statusPath . '.tmp.' . getmypid();
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false) {
            return;
        }
        @chmod($temporary, 0640);
        if (!@rename($temporary, $this->statusPath)) {
            @unlink($temporary);
            return;
        }
        @chmod($this->statusPath, 0640);
    }

    private function reply(string $peerCall, array &$link, int $control, callable $send, callable $log): void
    {
        $response = $this->buildControlFrame($peerCall, $control);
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
        $fcs = (~cm_fido_axip_crc($body)) & 0xFFFF;
        return $body . chr($fcs & 0xFF) . chr(($fcs >> 8) & 0xFF);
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
            'connected_at' => '',
            'last_heard' => gmdate('c'),
            'last_heard_unix' => time(),
            'frames_received' => 0,
            'control_frames_sent' => 0,
            'retries' => null,
            'queue_depth' => null,
            'vr' => 0,
            'vs' => 0,
            'va' => 0,
            'remote_busy' => false,
            'modulo' => 8,
        ];
    }

    private static function normalizeCall(string $callsign): string
    {
        $callsign = strtoupper(trim($callsign));
        return preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign) ? $callsign : '';
    }
}
