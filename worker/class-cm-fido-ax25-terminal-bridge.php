<?php
declare(strict_types=1);

/** Port 1 end of the private, local terminal link interface. */
final class CM_FIDO_AX25_Terminal_Bridge
{
    private $listener;
    private array $clients = [];
    private array $owners = [];

    public function __construct(string $path)
    {
        if (is_link($path) || (file_exists($path) && (filetype($path) !== 'socket' || !unlink($path)))) {
            throw new RuntimeException('Cannot replace the Port 1 terminal socket.');
        }
        $mask = umask(0077);
        $this->listener = @stream_socket_server('unix://' . $path, $errno, $error);
        umask($mask);
        if ($this->listener === false) {
            throw new RuntimeException('Cannot open the Port 1 terminal socket: ' . $error);
        }
        stream_set_blocking($this->listener, false);
    }

    public function owns(string $peer): bool
    {
        return isset($this->owners[$peer]);
    }

    public function reservedPeers(): array
    {
        return $this->owners;
    }

    public function information(string $peer, string $bytes): bool
    {
        $key = $this->owners[$peer] ?? null;
        if ($key === null) {
            return false;
        }
        if (strlen($this->clients[$key]['output']) + strlen($bytes) > 65536) {
            $this->clients[$key]['closing'] = true;
            $this->clients[$key]['deadline'] = time() + 5;
        } elseif (!$this->clients[$key]['closing']) {
            $this->clients[$key]['output'] .= $bytes;
        }
        return true;
    }

    public function linkChanged(string $peer, bool $connected, bool $incomingReset = false): void
    {
        $key = $this->owners[$peer] ?? null;
        if ($key === null) {
            return;
        }
        $client = &$this->clients[$key];
        if ($incomingReset || !$connected) {
            if (!$client['connected']) {
                $client['output'] .= "ERR Connection failed\n";
            }
            unset($this->owners[$peer]);
            $client['closing'] = true;
            $client['deadline'] = time() + 5;
        } elseif (!$client['connected']) {
            $client['connected'] = true;
            $client['output'] = "OK\n" . $client['output'];
        }
    }

    public function tick(CM_FIDO_AX25_Link_Engine $links, array $peers, array $scheduled, callable $send, callable $log): void
    {
        $socket = @stream_socket_accept($this->listener, 0);
        if ($socket !== false) {
            stream_set_blocking($socket, false);
            if (count($this->clients) >= 26) {
                @fwrite($socket, "ERR Port 1 terminal capacity reached\n");
                fclose($socket);
            } else {
                $this->clients[(int) $socket] = [
                    'socket' => $socket, 'peer' => '', 'input' => '', 'output' => '',
                    'connected' => false, 'closing' => false, 'deadline' => time() + 45,
                ];
            }
        }

        foreach ($this->clients as $key => &$client) {
            $peer = $client['peer'];
            if (!$client['closing'] && !$client['connected'] && time() >= $client['deadline']) {
                $client['output'] = "ERR Connection timed out\n";
                $client['closing'] = true;
            }
            if (!$client['closing'] && $peer !== '' && isset($scheduled[$peer])) {
                $client['closing'] = true;
                $client['deadline'] = time() + 5;
            } elseif (!$client['closing'] && $peer !== '' && !$links->isConnected($peer) && !$links->isConnecting($peer)) {
                $this->linkChanged($peer, false);
            }
            if (!$client['closing'] && $peer !== '' && !$client['connected']) {
                $earlyInput = @fread($client['socket'], 1);
                if ($earlyInput !== '' || feof($client['socket'])) {
                    $client['output'] = '';
                    $client['closing'] = true;
                }
            }
            if ($client['output'] !== '') {
                $sent = @fwrite($client['socket'], substr($client['output'], 0, 4096));
                if ($sent === false) {
                    $client['closing'] = true;
                    $client['output'] = '';
                } elseif ($sent > 0) {
                    $client['output'] = substr($client['output'], $sent);
                }
            }

            if (!$client['closing'] && ($peer === '' || ($client['connected'] && $links->terminalQueueReady($peer)))) {
                $bytes = @fread($client['socket'], $peer === '' ? 64 : 180);
                if ($bytes === false || ($bytes === '' && feof($client['socket']))) {
                    $client['closing'] = true;
                    $client['output'] = '';
                } elseif ($bytes !== '' && $peer === '') {
                    $client['input'] .= $bytes;
                    if (strpos($client['input'], "\n") !== false || strlen($client['input']) >= 32) {
                        $target = trim($client['input']);
                        if (!isset($peers[$target]) || isset($scheduled[$target]) || isset($this->owners[$target])
                            || $links->isConnected($target) || $links->isConnecting($target)
                            || !$links->connectPeer($target, $send, $log)) {
                            $client['output'] = "ERR Peer unavailable for a terminal connection\n";
                            $client['closing'] = true;
                        } else {
                            $client['peer'] = $target;
                            $this->owners[$target] = $key;
                        }
                    }
                } elseif ($bytes !== '' && !$links->sendApplication($peer, $bytes)) {
                    $client['closing'] = true;
                }
            }

            if ($client['closing'] && ($client['output'] === '' || time() >= $client['deadline'])) {
                if (($this->owners[$peer] ?? null) === $key) {
                    unset($this->owners[$peer]);
                    $links->releaseTerminalPeer($peer, $send, $log);
                }
                fclose($client['socket']);
                unset($this->clients[$key]);
            }
        }
        unset($client);
    }
}
