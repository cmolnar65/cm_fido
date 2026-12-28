<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Temporary AX.25 links for interactive callers outside the configured MAP table. */
final class CM_FIDO_AXIP_Login
{
    private array $sessions = [];
    private string $localCall;
    private array $station;
    private string $application;

    public function __construct(string $localCall, array $station, string $application = '', private ?array $environment = null)
    {
        $this->localCall = $localCall;
        $this->station = $station;
        $this->application = $application;
    }

    private function terminal(string $address, string $call): object
    {
        $station = $this->station + ['ax25_file_port' => 1, 'ax25_file_paclen' => 180];
        if ($this->environment) {
            return new CM_FIDO_AXIP_Terminal($this->environment,$station,$address,$this->application,$call);
        }
        return new CM_FIDO_Packet_Terminal_Session($station,false,$address,true,false,$this->application);
    }

    public function handle(array $frame, array $maps, $socket, string $remote, string $address, bool $verifiedBaseAlias = false, ?callable $reply = null, ?callable $openForwarding = null): bool
    {
        $call = (string) $frame['source'];
        if ($frame['destination'] !== $this->localCall || (int) $frame['address_count'] !== 2 || $call === $this->localCall) {
            return false;
        }
        $base = explode('-', $call, 2)[0];
        foreach (array_keys($maps) as $configured) {
            if ($configured === $call || (!$verifiedBaseAlias && explode('-', $configured, 2)[0] === $base)) {
                return false;
            }
        }
        $sabm = (((int) $frame['control'] & 0xEF) === 0x2F);
        if (!isset($this->sessions[$call])) {
            if (!$sabm || count($this->sessions) >= 26 || $address === '' || $remote === '') {
                return false;
            }
            $atAddress = 0;
            foreach ($this->sessions as $session) {
                if ($session['address'] === $address) {
                    $atAddress++;
                }
            }
            if ($atAddress >= 4) {
                return false;
            }
            $send = $reply ?? static function (string $peer, string $datagram) use ($socket, $remote): bool {
                return @stream_socket_sendto($socket, $datagram, 0, $remote) === strlen($datagram);
            };
            $terminal = ($openForwarding !== null ? $openForwarding() : $this->terminal($address,$call));
            $this->sessions[$call] = [
                'remote' => $remote, 'socket' => $socket, 'address' => $address, 'send' => $send,
                'link' => new CM_FIDO_AX25_Link_Engine($this->localCall, 1, ''),
                'terminal' => $terminal,
                'close_by' => null,
            ];
        }
        $session = &$this->sessions[$call];
        if ($session['remote'] !== $remote || $session['socket'] !== $socket) {
            return false;
        }
        if ($sabm && $session['link']->isConnected($call)) {
            if ($session['terminal'] instanceof CM_FIDO_AXIP_Inbound_FBB && $openForwarding === null) {
                return false;
            }
            $session['terminal']->end();
            $session['terminal'] = ($openForwarding !== null ? $openForwarding() : $this->terminal($address,$call));
            $session['close_by'] = null;
        }
        $terminal = $session['terminal'];
        $session['link']->handle($frame, $call, $session['send'], [self::class, 'discardLog'],
            static function (string $peer, string $bytes) use ($terminal, $frame): void {
                if ($terminal instanceof CM_FIDO_AXIP_Inbound_FBB) {
                    $terminal->receive($bytes, $frame);
                } else {
                    $terminal->receive($bytes);
                }
            }
        );
        if (!$session['link']->isConnected($call)) {
            $terminal->end();
            unset($this->sessions[$call]);
        }
        return true;
    }

    public function busy(): bool
    {
        return $this->sessions !== [];
    }

    public function forwardingPeers(): array
    {
        $peers = [];
        foreach ($this->sessions as $source => $session) {
            if ($session['terminal'] instanceof CM_FIDO_AXIP_Inbound_FBB) {
                $peers[$session['terminal']->peer] = $source;
            }
        }
        return $peers;
    }

    public function transportClosed(string $remote): void
    {
        foreach ($this->sessions as $call => $session) {
            if ($session['remote'] === $remote) {
                $session['terminal']->end();
                unset($this->sessions[$call]);
            }
        }
    }

    public function closeSource(?string $source): void
    {
        foreach ($this->sessions as $call => $session) {
            if ($source === null || $call === $source) {
                $session['terminal']->end();
                unset($this->sessions[$call]);
            }
        }
    }

    public function tick(): void
    {
        foreach ($this->sessions as $call => &$session) {
            $terminal = $session['terminal'];
            $link = $session['link'];
            $terminal->tick();
            if (time() - $terminal->lastInput >= 900) {
                $terminal->closing = true;
            }
            if ($terminal->output !== '' && $link->terminalQueueReady($call)) {
                $chunk = substr($terminal->output, 0, 180);
                if ($link->sendApplication($call, $chunk)) {
                    $terminal->output = substr($terminal->output, strlen($chunk));
                }
            }
            $link->tick($session['send'], [self::class, 'discardLog']);
            if ($terminal->closing && $session['close_by'] === null) {
                $session['close_by'] = time() + 15;
            }
            if (!$link->isConnected($call)
                || ($terminal->closing && $terminal->output === '' && $link->disconnectPeer($call, $session['send'], [self::class, 'discardLog'], true))
                || ($session['close_by'] !== null && time() >= $session['close_by'])) {
                $link->releaseTerminalPeer($call, $session['send'], [self::class, 'discardLog']);
                $terminal->end();
                unset($this->sessions[$call]);
            }
        }
        unset($session);
    }

    public static function discardLog(array $event): void
    {
        // The temporary login transport never logs or spools terminal traffic.
    }
}
