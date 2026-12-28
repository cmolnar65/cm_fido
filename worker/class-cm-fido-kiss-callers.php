<?php
declare(strict_types=1);

require_once __DIR__ . '/class-cm-fido-axip-application.php';

/** Run explicitly enabled inbound callers on the same AX.25 link engine as the port. */
final class CM_FIDO_KISS_Callers
{
    private array $active = [];
    private float $nextStart = 0.0;

    public function __construct(
        private CM_FIDO_AX25_Link_Engine $link,
        private array $environment,
        private array $station,
        private Closure $send,
        private Closure $log
    ) {}

    public function peers(): array
    {
        return array_fill_keys(array_keys($this->active), true);
    }

    public function handle(array $frame, string $peer, bool $reserved): bool
    {
        $connect = ($frame['control'] & 0xEF) === 0x2F;
        $current = $this->active[$peer] ?? null;
        if (!$current) {
            if ($reserved || !$connect || $this->link->isConnected($peer) || $this->link->isConnecting($peer)
                || $this->link->isDisconnecting($peer) || count($this->active) >= 2 || microtime(true) < $this->nextStart) {
                return false;
            }
            $this->nextStart = microtime(true) + 2;
            if (empty(CM_FIDO_Radio_Link_Options::configured((int) $this->station['ax25_file_port'], true)['yapp'])) {
                return false;
            }
        } elseif ($connect) {
            $current->end();
            unset($this->active[$peer]);
        }
        if (!$current || $connect) {
            try {
                $this->active[$peer] = new CM_FIDO_AXIP_Terminal($this->environment, $this->station, 'radio', '', $peer);
            } catch (Throwable $error) {
                if ($current) {
                    $this->link->releaseTerminalPeer($peer, $this->send, $this->log);
                }
                ($this->log)(['event' => 'kiss_caller_start_failed', 'peer' => $peer]);
                return true;
            }
        }
        $terminal = $this->active[$peer];
        $this->link->handle($frame, $peer, $this->send, $this->log,
            static function (string $call, string $bytes) use ($terminal): void { $terminal->receive($bytes); });
        if (!$this->link->isConnected($peer) && !$this->link->isDisconnecting($peer)) {
            $this->close($peer);
        }
        return true;
    }

    public function tick(): void
    {
        foreach ($this->active as $peer => $terminal) {
            if ($this->link->isDisconnecting($peer)) {
                continue;
            }
            if (!$this->link->isConnected($peer)) {
                $this->close($peer);
                continue;
            }
            $terminal->tick();
            if ($terminal->output !== '' && $this->link->terminalQueueReady($peer)) {
                $bytes = substr($terminal->output, 0, min(180, (int) $this->station['ax25_file_paclen']));
                if ($this->link->sendApplication($peer, $bytes)) {
                    $terminal->output = substr($terminal->output, strlen($bytes));
                }
            }
            if (time() - $terminal->lastInput >= 900) {
                $this->close($peer);
            } elseif ($terminal->closing && $terminal->output === '') {
                $this->link->disconnectPeer($peer, $this->send, $this->log, true);
            }
        }
    }

    public function reset(): void
    {
        foreach (array_keys($this->active) as $peer) {
            $this->close($peer);
        }
    }

    private function close(string $peer): void
    {
        $this->active[$peer]->end();
        unset($this->active[$peer]);
        $this->link->releaseTerminalPeer($peer, $this->send, $this->log);
        $this->link->forgetTemporaryPeer($peer);
    }
}
