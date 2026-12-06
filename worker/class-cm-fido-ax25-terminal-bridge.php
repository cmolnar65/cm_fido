<?php
declare(strict_types=1);

require_once __DIR__ . '/class-cm-fido-netrom-terminal-circuit.php';

/** Port 1 end of the private, local terminal link interface. */
final class CM_FIDO_AX25_Terminal_Bridge
{
    private $listener;
    private array $clients = [];
    private array $owners = [];
    private int $lastCircuitId = 0;
    private bool $directKiss;
    private int $connectTimeout;

    public function __construct(string $path, bool $directKiss = false, int $connectTimeout = 45)
    {
        $this->directKiss = $directKiss;
        $this->connectTimeout = $connectTimeout;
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

    private function clock(): float
    {
        return $this->directKiss ? hrtime(true) / 1e9 : time();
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
            $this->clients[$key]['deadline'] = $this->clock() + 5;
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
            $client['deadline'] = $this->clock() + 5;
        } elseif (!$client['connected']) {
            $client['connected'] = true;
            $client['listening'] = false;
            $client['output'] = "OK\n" . $client['output'];
        }
    }

    public function netromCircuit(string $peer, string $bytes): ?CM_FIDO_NETROM_Terminal_Circuit
    {
        foreach ($this->clients as $client) {
            $circuit = $client['netrom'];
            if ($circuit !== null && $circuit->matches($peer, $bytes)) {
                return $circuit;
            }
        }
        return null;
    }

    private function startNetrom(CM_FIDO_AX25_Link_Engine $links, string $target, string $user, array $nodes, string $local, int $index): ?CM_FIDO_NETROM_Terminal_Circuit
    {
        if ($target === $local) {
            return null;
        }
        $peer = $links->isNetromLink($target) && !$this->owns($target) ? $target : '';
        foreach ($nodes as $node) {
            if ($peer !== '' || $node['callsign'] !== $target) {
                continue;
            }
            foreach ($node['neighbours'] as $entry) {
                if ($links->isNetromLink($entry['call']) && !$this->owns($entry['call'])) {
                    $peer = $entry['call'];
                    break;
                }
            }
        }
        if ($peer === '') {
            return null;
        }
        $this->lastCircuitId = ($this->lastCircuitId % 255) + 1;
        return new CM_FIDO_NETROM_Terminal_Circuit($local, $target, $peer, $user, $index, $this->lastCircuitId);
    }

    public function tick(CM_FIDO_AX25_Link_Engine $links, array $peers, array $scheduled, callable $send, callable $log, ?callable $nodes = null, string $local = ''): void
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
                    'connected' => false, 'closing' => false, 'deadline' => $this->clock() + $this->connectTimeout, 'netrom' => null, 'listening' => false,
                ];
            }
        }

        foreach ($this->clients as $key => &$client) {
            $peer = $client['peer'];
            $circuit = $client['netrom'];
            if ($circuit !== null && !$client['closing']) {
                $circuit->tick($links);
                $client['connected'] = $circuit->connected;
                if ($circuit->output !== '') {
                    $client['output'] .= $circuit->output;
                    $circuit->output = '';
                }
                if ($circuit->closed || strlen($client['output']) > 65536) {
                    if (!$client['connected']) {
                        $client['output'] = 'ERR ' . ($circuit->error ?: 'NET/ROM circuit closed') . "\n";
                    }
                    $client['closing'] = true;
                    $client['deadline'] = $this->clock() + 5;
                }
            }
            if ($client['closing'] && $circuit !== null && $circuit->hasCloseReply()) {
                $circuit->tick($links);
            }
            if (!$client['closing'] && !$client['connected'] && $this->clock() >= $client['deadline']) {
                $client['output'] = "ERR Connection timed out\n";
                $client['closing'] = true;
            }
            if (!$client['closing'] && $peer !== '' && isset($scheduled[$peer])) {
                $client['closing'] = true;
                $client['deadline'] = $this->clock() + 5;
            } elseif (!$client['closing'] && $peer !== '' && !$client['listening'] && !$links->isConnected($peer) && !$links->isConnecting($peer)) {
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

            if (!$client['closing'] && ($circuit !== null ? $circuit->ready() : ($peer === '' || ($client['connected'] && $links->terminalQueueReady($peer))))) {
                $bytes = @fread($client['socket'], $circuit !== null ? 159 : ($peer === '' ? 64 : $links->applicationReadLimit()));
                if ($bytes === false || ($bytes === '' && feof($client['socket']))) {
                    $client['closing'] = true;
                    $client['output'] = '';
                } elseif ($bytes !== '' && $circuit !== null) {
                    $circuit->write($bytes);
                } elseif ($bytes !== '' && $peer === '') {
                    $client['input'] .= $bytes;
                    if (strpos($client['input'], "\n") !== false || strlen($client['input']) >= 32) {
                        $request = trim($client['input']);
                        $listen = $this->directKiss && strpos($request, 'LISTEN ') === 0;
                        $parts = preg_split('/ +/', $listen ? trim(substr($request, 7)) : $request, 2);
                        $target = preg_replace('/-0$/D', '', $parts[0]);
                        $user = preg_replace('/-0$/D', '', $parts[1] ?? explode('-', $local, 2)[0]);
                        if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $target)
                            || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $user)) {
                            $client['output'] = "ERR Invalid packet callsign\n";
                            $client['closing'] = true;
                            continue;
                        }
                        $slots = array_column(array_filter(array_column($this->clients, 'netrom')), 'index');
                        $index = 0;
                        while (in_array($index, $slots, true)) {
                            $index++;
                        }
                        $client['netrom'] = !$this->directKiss && $local !== '' ? $this->startNetrom($links, $target, $user, $nodes !== null ? $nodes() : [], $local, $index) : null;
                        if ($client['netrom'] !== null) {
                            continue;
                        }
                        if ((!$this->directKiss && !isset($peers[$target])) || ($this->directKiss && $target === $local)
                            || isset($scheduled[$target]) || isset($this->owners[$target])
                            || $links->isConnected($target) || $links->isConnecting($target)
                            || (!$listen && !$links->connectPeer($target, $send, $log))) {
                            $client['output'] = "ERR Peer unavailable for a terminal connection\n";
                            $client['closing'] = true;
                        } else {
                            $client['peer'] = $target;
                            $client['listening'] = $listen;
                            $this->owners[$target] = $key;
                        }
                    }
                } elseif ($bytes !== '' && !$links->sendApplication($peer, $bytes)) {
                    $client['closing'] = true;
                }
            }

            if ($client['closing'] && (($client['output'] === '' && ($circuit === null || !$circuit->hasCloseReply()))
                || $this->clock() >= $client['deadline'])) {
                if ($circuit !== null) {
                    $circuit->disconnect($links);
                }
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
