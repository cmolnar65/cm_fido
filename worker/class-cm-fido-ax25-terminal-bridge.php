<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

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
    private ?CM_FIDO_KISS_UI $ui;

    public function __construct(string $path, bool $directKiss = false, int $connectTimeout = 45, ?CM_FIDO_KISS_UI $ui = null)
    {
        $this->directKiss = $directKiss;
        $this->connectTimeout = $connectTimeout;
        $this->ui = $ui;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
        if (is_link($path) || (file_exists($path) && (filetype($path) !== 'socket' || !unlink($path)))) {
            throw new RuntimeException('Cannot replace the Port 1 terminal socket.');
        }
        $mask = umask(0077);
        $this->listener = @stream_socket_server('unix://' . $path, $errno, $error);
        umask($mask);
        if ($this->listener === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Socket error is diagnostic text and escaped at any HTML output.
            throw new RuntimeException('Cannot open the Port 1 terminal socket: ' . $error);
        }
        stream_set_blocking($this->listener, false);
    }

    private function clock(): float
    {
        return $this->directKiss ? hrtime(true) / 1e9 : time();
    }

    public function suspendKiss(): void
    {
        if (!$this->directKiss) return;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live AX.25 terminal socket with partial reads and writes.
        foreach ($this->clients as $client) fclose($client['socket']);
        $this->clients = $this->owners = [];
        $socket = @stream_socket_accept($this->listener,0);
        if ($socket) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live AX.25 terminal socket with partial reads and writes.
            @fwrite($socket,"ERR Radio port suspended\n");
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live AX.25 terminal socket with partial reads and writes.
            fclose($socket);
        }
    }

    public function owns(string $peer): bool
    {
        return isset($this->owners[$peer]);
    }

    public function reservedPeers(): array
    {
        $reserved = $this->owners;
        foreach ($this->clients as $client) {
            if ($client['netrom'] !== null && !$client['netrom']->closed) {
                $reserved[$client['netrom']->peer] = true;
            }
        }
        return $reserved;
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

    private function openUi(array &$client, string $requested): void
    {
        $path = $this->ui !== null ? $this->ui->path($requested) : null;
        if ($path === null) {
            $client['output'] = "ERR UNPROTO is disabled or the destination and path are invalid\n";
            $client['closing'] = true;
            return;
        }
        $client['ui_path'] = $path;
        $client['input'] = '';
        $client['connected'] = true;
        $client['output'] = "OK\n";
    }

    private function uiInput(array &$client, string $bytes): void
    {
        $client['input'] .= $bytes;
        while (($end = strpos($client['input'], "\r")) !== false) {
            $line = substr($client['input'], 0, $end);
            $client['input'] = substr($client['input'], $end + 1);
            if ($line !== '') {
                $error = $this->ui->transmit($client['ui_path'], $line);
                if ($error !== null) {
                    $client['output'] .= $error . "\r";
                }
            }
        }
        if (strlen($client['input']) > 255 || strlen($client['output']) >= 16384) {
            $client['output'] = "ERR UNPROTO buffer limit reached\r";
            $client['closing'] = true;
            $client['deadline'] = $this->clock() + 5;
        }
    }

    public function tick(CM_FIDO_AX25_Link_Engine $links, array $peers, array $scheduled, callable $send, callable $log, ?callable $nodes = null, string $local = ''): void
    {
        $socket = @stream_socket_accept($this->listener, 0);
        if ($socket !== false) {
            stream_set_blocking($socket, false);
            if (count($this->clients) >= 26) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                @fwrite($socket, "ERR Port 1 terminal capacity reached\n");
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                fclose($socket);
            } else {
                $this->clients[(int) $socket] = [
                    'socket' => $socket, 'peer' => '', 'input' => '', 'output' => '',
                    'connected' => false, 'closing' => false, 'deadline' => $this->clock() + $this->connectTimeout, 'netrom' => null, 'listening' => false, 'ui_path' => null,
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
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                $earlyInput = @fread($client['socket'], 1);
                if ($earlyInput !== '' || feof($client['socket'])) {
                    $client['output'] = '';
                    $client['closing'] = true;
                }
            }
            if ($client['output'] !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                $sent = @fwrite($client['socket'], substr($client['output'], 0, 4096));
                if ($sent === false) {
                    $client['closing'] = true;
                    $client['output'] = '';
                } elseif ($sent > 0) {
                    $client['output'] = substr($client['output'], $sent);
                }
            }

            if (!$client['closing'] && ($circuit !== null ? $circuit->ready() : ($peer === '' || ($client['connected'] && $links->terminalQueueReady($peer))))) {
                $size = $peer === '' ? ($this->directKiss ? 112 : 64) : $links->applicationReadLimit();
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                $bytes = @fread($client['socket'], $circuit !== null ? $links->netromReadLimit() : $size);
                if ($bytes === false || ($bytes === '' && feof($client['socket']))) {
                    $client['closing'] = true;
                    $client['output'] = '';
                } elseif ($bytes !== '' && $circuit !== null) {
                    $circuit->write($bytes);
                } elseif ($bytes !== '' && $client['ui_path'] !== null) {
                    $this->uiInput($client, $bytes);
                } elseif ($bytes !== '' && $peer === '') {
                    $client['input'] .= $bytes;
                    $lineEnd = strpos($client['input'], "\n");
                    if ($this->directKiss && ($lineEnd === false ? strlen($client['input']) >= 112 : $lineEnd !== strlen($client['input']) - 1)) {
                        $client['output'] = "ERR Send one request line, then wait for OK\n";
                        $client['closing'] = true;
                        continue;
                    }
                    if ($lineEnd !== false || (!$this->directKiss && strlen($client['input']) >= 32)) {
                        $request = trim($client['input']);
                        if ($this->directKiss && ($request === 'UNPROTO' || strpos($request, 'UNPROTO ') === 0)) {
                            $this->openUi($client, trim(substr($request, 7)));
                            continue;
                        }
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
                        if ($this->directKiss && !$listen && $nodes!==null) {
                            $reserved=$this->reservedPeers()+$scheduled;
                            foreach ($nodes() as $node) {
                                if ($node['callsign']!==$target) continue;
                                foreach ($node['neighbours'] as $entry) {
                                    $via=$entry['call'];
                                    if (isset($reserved[$via]) || !$links->connectPeer($via,$send,$log)) continue;
                                    $this->lastCircuitId=($this->lastCircuitId % 255)+1;
                                    $client['netrom']=new CM_FIDO_NETROM_Terminal_Circuit($local,$target,$via,$user,$index,$this->lastCircuitId);
                                    break 2;
                                }
                            }
                        }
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
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The AX.25 terminal bridge uses native Unix socket I/O and cleanup.
                fclose($client['socket']);
                unset($this->clients[$key]);
            }
        }
        unset($client);
    }
}
