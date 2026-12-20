<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Public node and Chat telemetry. Runs independently of Port 1 MAP peers. */
final class CM_FIDO_Packet_Map_Reporter
{
    private const CHAT_SERVER = 'udp://chatupdate.g8bpq.net:81';
    private const NODE_API = 'https://nodes.ukpacketradio.network/api/nodedata/';

    private array $settings;
    private string $nodeCall;
    private string $chatCall;
    private array $location;
    private string $chatPosition;
    private $log;
    private int $nextNode;
    private int $nextChatInfo;
    private int $nextChatStatus;
    private int $refreshChatStatus = 0;
    private string $lastChatStatus = '';

    public function __construct(array $settings, string $nodeCall, string $chatCall, callable $log)
    {
        $this->settings = $settings;
        $this->nodeCall = $nodeCall;
        $this->chatCall = $chatCall;
        $position = strtoupper(trim((string) ($settings['locator'] ?? '')));
        $this->location = self::locationPayload($position);
        $this->chatPosition = self::chatPosition($this->location);
        $this->log = $log;
        $now = time();
        $this->nextNode = $now + 120;
        $this->nextChatInfo = $this->nextChatStatus = $now + 10;
    }

    public function tick(int $now, ?CM_FIDO_BPQ_Chat_Link $chat): void
    {
        if (!empty($this->settings['report_packet_nodes_map'] ?? 0)
            && $this->location !== [] && $now >= $this->nextNode) {
            $this->nextNode = $now + 900;
            $this->reportNode();
        }

        if (empty($this->settings['report_bpq_chat_map'] ?? 0) || $this->chatCall === '') {
            return;
        }

        $status = $chat !== null ? $chat->mapStatus() : "\r";
        if ($now >= $this->nextChatStatus && ($status !== $this->lastChatStatus || $now >= $this->refreshChatStatus)) {
            $this->nextChatStatus = $now + 30;
            if ($this->sendChat($status, 'status')) {
                $this->lastChatStatus = $status;
                $this->refreshChatStatus = $now + 3600;
            }
        }
        if ($now >= $this->nextChatInfo) {
            $this->nextChatInfo = $now + 3600;
            if ($this->chatPosition !== '') {
                $comment = str_replace(["|", "\r", "\n"], ' ', (string) ($this->settings['mapcomment'] ?? ''));
                $prefix = 'INFO ' . $this->chatPosition . '|';
                $suffix = "|0|\r";
                $info = $prefix . wp_check_invalid_utf8(substr($comment, 0, 255 - strlen($prefix . $suffix)), true) . $suffix;
                $this->sendChat($info, 'info');
            }
        }
    }

    private static function locationPayload(string $position): array
    {
        if (preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D', $position)) {
            return ['locator' => $position];
        }
        if (preg_match('/^([+-]?\d+(?:\.\d+)?)[,:; ]+([+-]?\d+(?:\.\d+)?)$/D', $position, $match)
            && abs((float) $match[1]) <= 90 && abs((float) $match[2]) <= 180) {
            return ['coords' => ['lat' => (float) $match[1], 'lon' => (float) $match[2]]];
        }
        return [];
    }

    private static function chatPosition(array $location): string
    {
        if ($location === []) {
            return '';
        }
        if (isset($location['coords'])) {
            return sprintf('%.6F,%.6F', $location['coords']['lat'], $location['coords']['lon']);
        }

        $grid = $location['locator'];
        $lon = (ord($grid[0]) - ord('A')) * 20 + (int) $grid[2] * 2 - 180;
        $lat = (ord($grid[1]) - ord('A')) * 10 + (int) $grid[3] - 90;
        $width = 2;
        $height = 1;
        if (strlen($grid) >= 6) {
            $width /= 24;
            $height /= 24;
            $lon += (ord($grid[4]) - ord('A')) * $width;
            $lat += (ord($grid[5]) - ord('A')) * $height;
        }
        if (strlen($grid) === 8) {
            $width /= 10;
            $height /= 10;
            $lon += (int) $grid[6] * $width;
            $lat += (int) $grid[7] * $height;
        }
        return sprintf('%.6F,%.6F', $lat + $height / 2, $lon + $width / 2);
    }

    private function reportNode(): void
    {
        $response = wp_remote_post(self::NODE_API . rawurlencode($this->nodeCall), [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'nodeAlias' => (string) ($this->settings['nodealias'] ?? ''),
                'location' => $this->location,
                'software' => ['name' => 'Anything Goes BBS', 'version' => CM_FIDO_VERSION],
                'source' => 'ReportedByNode',
            ]),
            'timeout' => 2,
            'blocking' => false,
            'redirection' => 0,
        ]);
        ($this->log)([
            'event' => is_wp_error($response) ? 'packet_nodes_map_dispatch_failed' : 'packet_nodes_map_dispatched',
            'callsign' => $this->nodeCall,
        ]);
    }

    private function sendChat(string $payload, string $report): bool
    {
        $destination = cm_fido_axip_encode_address('DUMMY', false, true);
        $source = cm_fido_axip_encode_address($this->chatCall, true);
        if ($source === null) {
            return false;
        }
        $frame = $destination . $source . "\x03\xf0" . $payload;
        $datagram = $frame . pack('v', cm_fido_axip_crc($frame) ^ 0xffff);
        $socket = @stream_socket_client(self::CHAT_SERVER, $errorNumber, $error, 1);
        $sent = false;
        if (is_resource($socket)) {
            stream_set_blocking($socket, false);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send an APRS-independent map-reporting datagram on the UDP socket.
            $sent = @fwrite($socket, $datagram) === strlen($datagram);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the UDP socket after sending the map report.
            fclose($socket);
        }
        ($this->log)([
            'event' => $sent ? 'bpq_chat_map_sent' : 'bpq_chat_map_send_failed',
            'callsign' => $this->chatCall,
            'report' => $report,
        ]);
        return $sent;
    }
}
