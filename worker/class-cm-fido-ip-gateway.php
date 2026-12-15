<?php
/** Port 1 static, connectionless IPv4-over-AX.25. */
final class CM_FIDO_IP_Gateway
{
    public const MAX_PACKET = 256;

    private const INTERFACE = 'cmfidoip';
    private const TUNSETIFF = 0x400454CA;
    private const IFF_TUN_NO_PI = 0x1001;

    private $channel = null;
    private ?FFI $libc = null;
    private int $descriptor = -1;

    public function __construct(private string $local, private array $neighbors)
    {
    }

    public function start(): void
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !extension_loaded('ffi')) {
            throw new RuntimeException('The IPv4 gateway requires Linux CLI PHP with FFI enabled.');
        }

        $libc = FFI::cdef('
            unsigned int if_nametoindex(const char *name);
            int open(const char *path, int flags);
            int ioctl(int fd, unsigned long request, void *arg);
            long read(int fd, void *buf, unsigned long count);
            long write(int fd, const char *buf, unsigned long count);
            int close(int fd);
            int *__errno_location(void);
        ');
        if ($libc->if_nametoindex(self::INTERFACE) === 0) {
            throw new RuntimeException('Create the cmfidoip TUN before enabling the IPv4 gateway.');
        }
        $fd = $libc->open('/dev/net/tun', 2); // O_RDWR
        if ($fd < 0) {
            throw new RuntimeException('Cannot open /dev/net/tun for the IPv4 gateway.');
        }

        $this->libc = $libc;
        $this->descriptor = $fd;
        try {
            // Linux ifreq starts with a 16-byte name and a union containing ifr_flags.
            $request = $libc->new('char[40]');
            $header = pack('a16S', self::INTERFACE, self::IFF_TUN_NO_PI);
            FFI::memcpy($request, $header, strlen($header));
            if ($libc->ioctl($fd, self::TUNSETIFF, $request) < 0) {
                throw new RuntimeException('Cannot attach to cmfidoip. Check the TUN type and ownership.');
            }

            // php://fd duplicates the descriptor for stream_select. The two descriptors
            // share nonblocking status. Use one native read or write per TUN packet.
            $this->channel = @fopen('php://fd/' . $fd, 'r+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Manage the Linux TUN file descriptor as a packet stream.
            if (!is_resource($this->channel) || !stream_set_blocking($this->channel, false)) {
                throw new RuntimeException('Cannot monitor cmfidoip as a nonblocking stream.');
            }
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function stream()
    {
        return $this->channel;
    }

    public function close(): void
    {
        if (is_resource($this->channel)) {
            fclose($this->channel); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage the Linux TUN file descriptor as a packet stream.
        }
        if ($this->descriptor >= 0) {
            $this->libc->close($this->descriptor);
        }
        $this->channel = $this->libc = null;
        $this->descriptor = -1;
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
        if ($this->descriptor < 0 || $verifiedPeer === null || $frame['address_count'] !== 2
            || $frame['source'] !== $verifiedPeer || $frame['destination'] !== $node) {
            return false;
        }
        $packet = substr($frame['frame'], 16);
        $addresses = self::addresses($packet);
        return $addresses !== null && $addresses[1] === $this->local
            && ($this->neighbors[$addresses[0]] ?? null) === $verifiedPeer
            && $this->libc->write($this->descriptor, $packet, strlen($packet)) === strlen($packet);
    }

    /** Consume one TUN message and return the MAP and AX/IP frame when routable. */
    public function outbound(string $node): ?array
    {
        $buffer = $this->libc->new('char[' . (self::MAX_PACKET + 1) . ']');
        $length = $this->libc->read($this->descriptor, $buffer, self::MAX_PACKET + 1);
        if ($length < 0 && in_array($this->libc->__errno_location()[0], [4, 11], true)) {
            return null; // EINTR or EAGAIN
        }
        if ($length <= 0) {
            throw new RuntimeException('Cannot read a packet from cmfidoip.');
        }
        if ($length > self::MAX_PACKET) {
            return null;
        }
        $packet = FFI::string($buffer, $length);
        $addresses = self::addresses($packet);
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
