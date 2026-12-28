<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__.'/cm-fido-ax25-frame.php';

/** One NET/ROM level-4 circuit carried by an existing AX.25 link. */
final class CM_FIDO_NETROM_Terminal_Circuit
{
    public string $peer;
    public string $destination;
    public int $id;
    public int $index;
    public bool $connected = false;
    public bool $closed = false;
    public bool $remoteDisconnect = false;
    public string $output = '';
    public string $error = '';
    private string $local;
    private int $remoteIndex = 0;
    private int $remoteId = 0;
    private int $tx = 0;
    private int $rx = 0;
    private bool $busy = false;
    private bool $ack = false;
    private string $pending;
    private int $retryAt = 0;
    private int $retries = 0;

    public function __construct(string $local, string $destination, string $peer, string $user, int $index, int $id)
    {
        $this->local = $local;
        $this->destination = $destination;
        $this->peer = $peer;
        $this->index = $index;
        $this->id = $id;
        $this->pending = $this->packet($index, $id, 0, 0, 1,
            "\x01" . cm_fido_ax25_encode_address($user, false) . cm_fido_ax25_encode_address($local, false) . pack('v', 15));
    }

    public static function acceptInbound(string $local, string $peer, string $source, int $id, string $request): self
    {
        // Inbound FBB uses its own circuit index, outside the outbound FBB slot.
        $circuit = new self($local, $source, $peer, $local, 27, $id);
        $circuit->remoteIndex = ord($request[15]);
        $circuit->remoteId = ord($request[16]);
        $circuit->connected = true;
        $circuit->pending = '';
        return $circuit;
    }

    public function acknowledgeConnect(CM_FIDO_AX25_Link_Engine $links, string $request): bool
    {
        if ($this->closed || ord($request[15]) !== $this->remoteIndex || ord($request[16]) !== $this->remoteId) {
            return false;
        }
        // A one-frame receive window matches the stop-and-wait circuit.
        return $links->queueTerminalNetrom($this->peer,
            $this->packet($this->remoteIndex, $this->remoteId, $this->index, $this->id, 2, "\x01"));
    }

    public function matches(string $peer, string $bytes): bool
    {
        return $peer === $this->peer && strlen($bytes) >= 20
            && cm_fido_ax25_decode_address(substr($bytes, 0, 7)) === $this->destination
            && cm_fido_ax25_decode_address(substr($bytes, 7, 7)) === $this->local
            && ord($bytes[15]) === $this->index && ord($bytes[16]) === $this->id
            && in_array(ord($bytes[19]) & 0x0F, [2, 3, 4, 5, 6], true);
    }

    public function receive(string $bytes): void
    {
        if ($this->closed) {
            return;
        }
        $flags = ord($bytes[19]);
        $opcode = $flags & 0x0F;
        $tx = ord($bytes[17]);
        $rx = ord($bytes[18]);
        if ($opcode === 2 && !$this->connected) {
            if (($flags & 0x80) !== 0 || strlen($bytes) < 21 || ord($bytes[20]) === 0) {
                $this->fail('Remote NET/ROM node refused the circuit');
                return;
            }
            $this->remoteIndex = $tx;
            $this->remoteId = $rx;
            $this->connected = true;
            $this->pending = '';
            $this->output = "OK\n";
            return;
        }
        if (!$this->connected) {
            return;
        }
        if ($opcode === 3) {
            $this->remoteDisconnect = true;
            $this->ack = false;
            $this->pending = $this->packet($this->remoteIndex, $this->remoteId, 0, 0, 4);
            $this->closed = true;
            $this->retryAt = 0;
            return;
        }
        if ($opcode !== 5 && $opcode !== 6) {
            return;
        }
        $this->busy = ($flags & 0x80) !== 0;
        if ($rx === $this->tx) {
            $this->pending = '';
        } elseif (($flags & 0x40) !== 0 || !$this->busy) {
            $this->retryAt = min($this->retryAt, time() + 2);
        }
        if ($opcode === 5) {
            if (($flags & 0x10) !== 0 || strlen($this->output) + strlen($bytes) > 65536) {
                $this->fail('Unsupported NET/ROM data or terminal output overflow');
                return;
            }
            if ($tx === $this->rx) {
                $this->output .= substr($bytes, 20);
                $this->rx = ($this->rx + 1) & 0xFF;
            }
            $this->ack = true;
        }
    }

    public function ready(): bool
    {
        return $this->connected && !$this->closed && !$this->busy && $this->pending === '';
    }

    public function write(string $bytes): void
    {
        $this->pending = $this->packet($this->remoteIndex, $this->remoteId, $this->tx, $this->rx, 5, $bytes);
        $this->tx = ($this->tx + 1) & 0xFF;
        $this->retryAt = 0;
        $this->retries = 0;
    }

    public function tick(CM_FIDO_AX25_Link_Engine $links): void
    {
        if (!$this->connected && $links->isConnecting($this->peer)) return;
        if (!$links->isConnected($this->peer)) {
            $this->fail('NET/ROM neighbour disconnected');
            return;
        }
        if ($this->ack && $links->queueTerminalNetrom($this->peer, $this->packet($this->remoteIndex, $this->remoteId, 0, $this->rx, 6))) {
            $this->ack = false;
        }
        if ($this->pending === '' || time() < $this->retryAt || ($this->busy && !$this->closed)) {
            return;
        }
        if ($this->retries >= 3) {
            $this->fail('NET/ROM circuit timed out');
        } elseif ($links->queueTerminalNetrom($this->peer, $this->pending)) {
            $this->retryAt = time() + 10;
            $this->retries++;
            if ($this->closed) {
                $this->pending = '';
            }
        }
    }

    public function hasCloseReply(): bool
    {
        return $this->closed && $this->pending !== '';
    }

    public function disconnect(CM_FIDO_AX25_Link_Engine $links): void
    {
        if ($this->connected && !$this->closed) {
            $links->queueTerminalNetrom($this->peer, $this->packet($this->remoteIndex, $this->remoteId, 0, 0, 3));
        } elseif ($this->closed && $this->pending !== '') {
            $this->tick($links);
        }
    }

    private function fail(string $reason): void
    {
        $this->error = $reason;
        $this->closed = true;
        $this->pending = '';
        $this->ack = false;
    }

    private function packet(int $index, int $id, int $tx, int $rx, int $opcode, string $data = ''): string
    {
        return cm_fido_ax25_encode_address($this->local, false)
            . cm_fido_ax25_encode_address($this->destination, false)
            . pack('C6', 16, $index, $id, $tx, $rx, $opcode) . $data;
    }
}
