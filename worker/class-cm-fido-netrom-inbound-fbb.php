<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-netrom-terminal-circuit.php';
require_once __DIR__ . '/class-cm-fido-axip-inbound-fbb.php';

/** Inbound FBB mailboxes carried over an admitted AX.25 link. */
final class CM_FIDO_NETROM_Inbound_FBB
{
    private array $sessions = [];
    private int $lastId = 0;

    public function __construct(private string $nodeCall, private string $bbsCall)
    {
    }

    public function peers(): array
    {
        return $this->sessions;
    }

    /** Null leaves dispatch to transit. False preserves the frame for FBB recovery. */
    public function receive(
        CM_FIDO_AX25_Link_Engine $links,
        string $peer,
        string $verifiedSource,
        string $packet,
        string $queueId,
        callable $open
    ): ?bool {
        if (strlen($packet) < 20 || strlen($packet) > 256 || ord($packet[14]) === 0) {
            return null;
        }
        $entry = $this->sessions[$peer] ?? null;
        $opcode = ord($packet[19]);
        $destination = cm_fido_axip_decode_address(substr($packet, 7, 7));
        if ($opcode === 1 && ($destination === $this->nodeCall || ($this->bbsCall !== '' && $destination === $this->bbsCall))) {
            // Require the network origin and originating node to be the verified
            // immediate neighbour. A routed caller cannot inherit its MAP trust.
            if ($verifiedSource === '' || strlen($packet) < 35 || ord($packet[20]) === 0
                || cm_fido_axip_decode_address(substr($packet, 0, 7)) !== $verifiedSource
                || cm_fido_axip_decode_address(substr($packet, 28, 7)) !== $verifiedSource
                || cm_fido_axip_decode_address(substr($packet, 21, 7)) === null) {
                return true;
            }
            if ($entry !== null) {
                if ($entry['circuit']->destination === $verifiedSource && $entry['destination'] === $destination) {
                    $entry['circuit']->acknowledgeConnect($links, $packet);
                }
                return true;
            }
            if (!$links->isConnected($peer) || !$links->terminalQueueReady($peer)) {
                return true;
            }
            $mailbox = $open($destination, $verifiedSource);
            if ($mailbox === null) {
                return null;
            }
            $this->lastId = $this->lastId % 255 + 1;
            $circuit = CM_FIDO_NETROM_Terminal_Circuit::acceptInbound($destination, $peer, $verifiedSource, $this->lastId, $packet);
            if ($circuit->acknowledgeConnect($links, $packet)) {
                $this->sessions[$peer] = ['circuit' => $circuit, 'mailbox' => $mailbox, 'destination' => $destination];
            } else {
                $mailbox->end();
            }
            return true;
        }
        if ($entry === null || !$entry['circuit']->matches($peer, $packet)) {
            return null;
        }
        $circuit = $entry['circuit'];
        if ($verifiedSource !== $circuit->destination) {
            return true;
        }
        $circuit->receive($packet);
        $bytes = $circuit->output;
        $circuit->output = '';
        if ($bytes !== '' && !$entry['mailbox']->closing) {
            // FBB owns the staged frame until its existing durability rules
            // classify it as safe to remove.
            $entry['mailbox']->receive($bytes, ['queue_id' => $queueId]);
            return false;
        }
        return true;
    }

    public function tick(CM_FIDO_AX25_Link_Engine $links): void
    {
        foreach ($this->sessions as $peer => ['circuit' => $circuit, 'mailbox' => $mailbox]) {
            if (!$links->isConnected($peer)) {
                $this->reset($peer);
                continue;
            }
            $mailbox->tick();
            if (!$circuit->closed && $circuit->ready() && $mailbox->output !== '') {
                $circuit->write(substr($mailbox->output, 0, 159));
                $mailbox->output = substr($mailbox->output, 159);
            }
            $circuit->tick($links);
            if ($circuit->closed && !$circuit->hasCloseReply()) {
                $this->reset($peer);
            } elseif ($mailbox->closing && time() - $mailbox->lastInput > $mailbox->inactivityTimeout() + 30) {
                $circuit->disconnect($links);
                $this->reset($peer);
            } elseif ($mailbox->closing && $mailbox->output === '' && $circuit->ready() && $links->terminalQueueReady($peer)) {
                $circuit->disconnect($links);
                $this->reset($peer);
            }
        }
    }

    public function reset(string $peer): void
    {
        if (isset($this->sessions[$peer])) {
            $this->sessions[$peer]['mailbox']->end();
            unset($this->sessions[$peer]);
        }
    }
}
