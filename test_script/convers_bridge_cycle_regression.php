<?php
declare(strict_types=1);

/* Offline: real Convers worker and BPQ parser share a file-backed fake Chat store. */
if (!function_exists('proc_open')) {
    fwrite(STDERR, "FAIL: proc_open is required for the offline bridge fixture.\n");
    exit(1);
}
define('ABSPATH', __DIR__);
final class CM_FIDO_AX25_Link_Engine
{
    private bool $connected = false;
    public function __construct(...$args) {}
    public function isConnecting($peer): bool { return !$this->connected; }
    public function isConnected($peer): bool { return $this->connected; }
    public function handle($frame, $peer, $send, $log, $receive, $netrom): void
    {
        $this->connected = true;
        $receive($peer, $frame['data'] ?? '');
    }
    public function tick(...$args): void {}
    public function terminalQueueReady($peer): bool { return true; }
    public function sendApplication($peer, $bytes): bool { return true; }
    public function releaseTerminalPeer(...$args): void { $this->connected = false; }
    public function forgetTemporaryPeer(...$args): void {}
}
$root = sys_get_temp_dir() . '/agb-convers-cycle-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    fwrite(STDERR, "FAIL: cannot create fixture directory.\n");
    exit(1);
}
$server = $peer = $process = null;
$failure = null;
$count = 0;
function cycle_check(bool $ok, string $label): void
{
    global $count;
    if (!$ok) { throw new RuntimeException($label); }
    $count++;
    echo "PASS: $label\n";
}
function cycle_wait(callable $condition, float $seconds = 8.0): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        if ($condition()) { return true; }
        usleep(20000);
    } while (microtime(true) < $deadline);
    return false;
}
function cycle_receive(CM_FIDO_BPQ_Chat_Link $link, string $data, int $control = 0): void
{
    $link->handle(['address_count' => 2, 'control' => $control, 'data' => $data], 'N0ONE-2');
}
function cycle_sync(CM_FIDO_BPQ_Chat_Circuit $circuit): string
{
    (new ReflectionMethod($circuit, 'sync'))->invoke($circuit);
    $prop = new ReflectionProperty($circuit, 'output');
    $wire = (string) $prop->getValue($circuit);
    $prop->setValue($circuit, '');
    return $wire;
}
function cycle_count(string $body): int
{
    return fixture_shared(static function (array &$s) use ($body): int {
        return count(array_filter($s['messages'] ?? [], static fn(array $m): bool => $m['body'] === $body));
    });
}
function cycle_has_actor(string $actor): bool
{
    return fixture_shared(static function (array &$s) use ($actor): bool {
        foreach ($s['presence'] ?? [] as $p) { if ($p['actor'] === $actor) { return true; } }
        return false;
    });
}
try {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    cycle_check(is_resource($server), 'Loopback-only Convers peer starts');
    $address = stream_socket_get_name($server, false);
    $port = (int) substr(strrchr($address, ':'), 1);
    stream_set_blocking($server, false);
    putenv('AGB_SHARED_DIR=' . $root);
    putenv('AGB_SHARED_PORT=' . $port);
    $support = realpath(__DIR__ . '/convers_shared_fixture.php');
    cycle_check(is_string($support), 'Shared fixture support is present');
    putenv('AGB_SHARED_SUPPORT=' . $support);
    require $support;
    require_once __DIR__ . '/../worker/class-cm-fido-bpq-chat-link.php';
    fixture_shared(static function (array &$s): void {
        $s = ['config' => ['convers_enabled' => 1, 'convers_bridge_bpq' => 1,
            'convers_host' => 'fixture', 'convers_peers' => 'fixture', 'convers_channels' => 'fixture'],
            'presence' => [], 'messages' => [], 'fingerprints' => [], 'next' => 0, 'clock' => 1000000];
    });
    file_put_contents($root . '/wp-load.php', "<?php require getenv('AGB_SHARED_SUPPORT');\n");
    $environment = array_replace(getenv(), ['AGB_SHARED_DIR' => $root, 'AGB_SHARED_PORT' => (string) $port,
        'AGB_SHARED_SUPPORT' => $support, 'CM_FIDO_CONVERS_STATUS' => $root . '/status.json',
        'WP_SERVER_NAME' => 'localhost']);
    $worker = realpath(__DIR__ . '/../worker/cm-fido-convers-worker.php');
    cycle_check(is_string($worker), 'Convers worker is available');
    $process = proc_open([PHP_BINARY, $worker, '--wp-path=' . $root], [0 => ['pipe', 'r'],
        1 => ['file', $root . '/stdout', 'a'], 2 => ['file', $root . '/stderr', 'a']], $pipes, null, $environment);
    cycle_check(is_resource($process), 'Worker starts with isolated shared state');
    fclose($pipes[0]);
    $connected = cycle_wait(function () use ($server, &$peer): bool {
        $new = @stream_socket_accept($server, 0);
        if ($new === false) { return false; }
        $peer = $new;
        stream_set_blocking($peer, false);
        return true;
    });
    cycle_check($connected, 'Worker connects to simulated Convers peer');
    $wire = '';
    $read = static function () use (&$wire, &$peer): void {
        $data = @fread($peer, 8192);
        if (is_string($data)) { $wire .= $data; }
    };
    $prefix = "/\xff\x80";
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return str_contains($wire, $prefix . "HOST fixture ANYGO up\n");
    }), 'Convers host handshake starts');
    fwrite($peer, $prefix . "HOST remote JNOS2 up\n");
    $bpq = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ONE-2' => 'IN'],
        static function (): bool { return true; }, static function (): void {});
    cycle_receive($bpq, '', 0x2f);
    cycle_receive($bpq, "*RTL\r");
    $circuit = $bpq->route('N0ONE-2');
    cycle_check($circuit instanceof CM_FIDO_BPQ_Chat_Circuit, 'Simulated BPQ peer links');
    cycle_sync($circuit);
    cycle_receive($bpq, "\x01JN0ONE-2 N0REM Remote User\r\x01TN0ONE-2 N0REM general\r");
    $bpqActor = hash('sha256', 'bpq-chat:N0ONE-2:N0REM');
    cycle_check(cycle_wait(fn(): bool => cycle_has_actor($bpqActor)), 'BPQ remote presence enters shared Chat');
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return str_contains($wire, $prefix . "USER n0rem fixture 0 -1 100\n");
    }), 'BPQ presence is advertised to Convers');
    cycle_receive($bpq, "\x01DN0ONE-2 N0REM From BPQ\r");
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return str_contains($wire, $prefix . "CMSG n0rem 100 From BPQ\n");
    }), 'BPQ public message crosses to Convers');
    cycle_check(cycle_count('From BPQ') === 1, 'Original BPQ message is stored once');
    fwrite($peer, $prefix . "USER n0rem remote 0 -1 100\n" . $prefix . "CMSG n0rem 100 From BPQ\n" . $prefix . "PING -1\n");
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return substr_count($wire, $prefix . "PONG -1\n") >= 1;
    }), 'Convers reflection sequence is processed');
    cycle_check(cycle_count('From BPQ') === 1, 'BPQ to Convers reflection does not re-enter Chat');
    fwrite($peer, $prefix . "USER xx9xxx remote 0 -1 100\n" . $prefix . "CMSG xx9xxx 100 From Convers\n");
    cycle_check(cycle_wait(fn(): bool => cycle_count('From Convers') === 1), 'Convers public message enters shared Chat');
    $bpqWire = '';
    cycle_check(cycle_wait(function () use ($circuit, &$bpqWire): bool {
        $bpqWire .= cycle_sync($circuit);
        return str_contains($bpqWire, "\x01DN0HUB-2 XX9XXX From Convers\r");
    }), 'Convers public message crosses to BPQ');
    cycle_receive($bpq, "\x01JN0ONE-2 XX9XXX Remote User\r\x01TN0ONE-2 XX9XXX general\r"
        . "\x01DN0ONE-2 XX9XXX From Convers\r");
    cycle_check(cycle_count('From Convers') === 1, 'Convers to BPQ reflection does not re-enter Chat');
    fwrite($peer, $prefix . "CMSG xx9xxx 100 From Convers\n" . $prefix . "PING -1\n");
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return substr_count($wire, $prefix . "PONG -1\n") >= 2;
    }), 'Repeated message within suppression window is processed');
    cycle_check(cycle_count('From Convers') === 1, 'Identical repeat is suppressed within ten minutes');
    fixture_shared(static function (array &$s): void { $s['clock'] += 601; });
    fwrite($peer, $prefix . "CMSG xx9xxx 100 From Convers\n");
    cycle_check(cycle_wait(fn(): bool => cycle_count('From Convers') === 2), 'Identical repeat is accepted after fingerprint expiry');
    $bpqWire .= cycle_sync($circuit);
    cycle_receive($bpq, "\x01SN0ONE-2 N0REM XX9XXX BPQ direct\r");
    cycle_check(cycle_wait(function () use (&$wire, $read, $prefix): bool {
        $read(); return str_contains($wire, $prefix . "UMSG n0rem xx9xxx BPQ direct\n");
    }), 'BPQ directed message reaches the intended Convers user');
    // The reflection above also advertised N0REM on Convers. BPQ must fail closed
    // until that duplicate presence has left the channel.
    fwrite($peer, $prefix . "UMSG xx9xxx n0rem Ambiguous direct\n");
    cycle_check(cycle_wait(fn(): bool => cycle_count('Ambiguous direct') === 1), 'Ambiguous direct reaches shared Chat');
    $bpqWire .= cycle_sync($circuit);
    cycle_check(!str_contains($bpqWire, 'Ambiguous direct'), 'Duplicate N0REM blocks BPQ delivery');
    fwrite($peer, $prefix . "USER n0rem remote 0 100 -1\n");
    cycle_check(cycle_wait(static function (): bool {
        $matches = array_filter(CM_FIDO_Packet_Chat::presence(), static fn(array $p): bool => $p['label'] === 'N0REM');
        return count($matches) === 1 && reset($matches)['remote_node'] === 'N0ONE-2';
    }), 'Only the BPQ identity remains online for N0REM');
    fwrite($peer, $prefix . "UMSG xx9xxx n0rem Convers direct\n");
    cycle_check(cycle_wait(fn(): bool => cycle_count('Convers direct') === 1), 'Convers directed message enters shared Chat');
    cycle_check(cycle_wait(function () use ($circuit, &$bpqWire): bool {
        $bpqWire .= cycle_sync($circuit);
        return str_contains($bpqWire, "\x01SN0HUB-2 XX9XXX N0REM Convers direct\r");
    }), 'Convers directed message reaches the intended BPQ user');
    echo "PASS $count shared-state Convers bridge cycle checks\n";
} catch (Throwable $e) {
    $failure = $e->getMessage();
    $stderr = @file_get_contents($root . '/stderr');
    if (is_string($stderr) && $stderr !== '') { fwrite(STDERR, "Worker diagnostic:\n" . $stderr); }
} finally {
    if (is_resource($peer)) { fclose($peer); }
    if (is_resource($server)) { fclose($server); }
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    foreach (glob($root . '/*') ?: [] as $file) { @unlink($file); }
    @rmdir($root);
}
if ($failure !== null) {
    fwrite(STDERR, "FAIL: $failure\n");
    exit(1);
}
