<?php
/** Port 1 static, connectionless IPv4-over-AX.25. */
final class CM_FIDO_IP_Gateway
{
    public const MAX_PACKET = 256;

    private $channel = null;
    private $process = null;
    private bool $ready = false;

    public function __construct(private string $local, private array $neighbors)
    {
    }

    public function start(): bool
    {
        if (!function_exists('proc_open') || !is_executable('/usr/bin/python3')) {
            return false;
        }
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            return false;
        }
        [$channel, $child] = $pair;
        $process = @proc_open(['/usr/bin/python3', __DIR__ . '/cm-fido-ip-gateway-tun.py'], [3 => $child], $pipes);
        fclose($child);
        if (!is_resource($process)) {
            fclose($channel);
            return false;
        }
        stream_set_blocking($channel, false);
        $this->channel = $channel;
        $this->process = $process;
        return true;
    }

    public function stream()
    {
        return $this->channel;
    }

    public function ready(): bool
    {
        return $this->ready;
    }

    public function running(): bool
    {
        return is_resource($this->process) && proc_get_status($this->process)['running'];
    }

    public function close(): void
    {
        if (is_resource($this->channel)) {
            fclose($this->channel);
        }
        if (is_resource($this->process)) {
            if ($this->running()) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
        }
        $this->channel = $this->process = null;
        $this->ready = false;
    }

    public function __destruct()
    {
        $this->close();
    }

    public static function isDatagram(array $frame): bool
    {
        $offset = 7 * (int) $frame['address_count'];
        $raw = $frame['frame'];
        return strlen($raw) > $offset + 1 && (ord($raw[$offset]) & 0xEF) === 3
            && ord($raw[$offset + 1]) === 0xCC;
    }

    /** Return the addresses of a complete, unfragmented IPv4 datagram. */
    public static function addresses(string $packet): ?array
    {
        $length = strlen($packet);
        if ($length < 20 || $length > self::MAX_PACKET || ord($packet[0]) !== 0x45 || ord($packet[8]) === 0) {
            return null;
        }
        $header = unpack('n10', substr($packet, 0, 20));
        if ($header[2] !== $length || ($header[4] & 0xBFFF) !== 0) {
            return null;
        }
        $sum = array_sum($header);
        while ($sum > 0xFFFF) {
            $sum = ($sum & 0xFFFF) + ($sum >> 16);
        }
        return $sum === 0xFFFF ? [inet_ntop(substr($packet, 12, 4)), inet_ntop(substr($packet, 16, 4))] : null;
    }

    public function receive(array $frame, string $node, ?string $verifiedPeer): bool
    {
        if (!$this->ready || $verifiedPeer === null || $frame['address_count'] !== 2
            || $frame['source'] !== $verifiedPeer || $frame['destination'] !== $node) {
            return false;
        }
        $packet = substr($frame['frame'], 16);
        $addresses = self::addresses($packet);
        return $addresses !== null && $addresses[1] === $this->local
            && ($this->neighbors[$addresses[0]] ?? null) === $verifiedPeer
            && @stream_socket_sendto($this->channel, $packet) === strlen($packet);
    }

    /** Consume one TUN message and return the MAP and AX/IP frame when routable. */
    public function outbound(string $node): ?array
    {
        $packet = @stream_socket_recvfrom($this->channel, self::MAX_PACKET + 1);
        if ($packet === 'ready') {
            $this->ready = true;
            return null;
        }
        $addresses = $this->ready && is_string($packet) ? self::addresses($packet) : null;
        if ($addresses === null || $addresses[0] !== $this->local || !isset($this->neighbors[$addresses[1]])) {
            return null;
        }
        $peer = $this->neighbors[$addresses[1]];
        $destination = cm_fido_axip_encode_address($peer, false, true);
        $source = cm_fido_axip_encode_address($node, true);
        if ($destination === null || $source === null) {
            return null;
        }
        $body = $destination . $source . "\x03\xCC" . $packet;
        return [$peer, $body . pack('v', (~cm_fido_axip_crc($body)) & 0xFFFF)];
    }
}
