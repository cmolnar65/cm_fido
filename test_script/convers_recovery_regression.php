<?php
declare(strict_types=1);

/* Runs the actual worker against a loopback-only synthetic peer and fake WordPress. */
if (!function_exists('proc_open')) {
    fwrite(STDERR, "FAIL: proc_open is required for the offline worker fixture.\n");
    exit(1);
}
$root = sys_get_temp_dir() . '/agb-convers-recovery-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    fwrite(STDERR, "FAIL: could not create private fixture directory.\n");
    exit(1);
}
$server = $peer = $server2 = $peer2 = null;
$process = null;
$failure = null;
$count = 0;
function worker_check(bool $ok, string $label): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $count++;
    echo "PASS: $label\n";
}
function fixture_state(string $root, array $state): void
{
    $temp = $root . '/state.tmp';
    file_put_contents($temp, json_encode($state), LOCK_EX);
    rename($temp, $root . '/state.json');
}
function fixture_wait(callable $condition, float $seconds = 8.0): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        if ($condition()) {
            return true;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    return false;
}
function fixture_events(string $root): array
{
    $lines = @file($root . '/events.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return array_values(array_filter(array_map(static fn(string $line) => json_decode($line, true), $lines), 'is_array'));
}
function fixture_event_seen(string $root, string $type, string $contains): bool
{
    foreach (fixture_events($root) as $event) {
        if (($event['type'] ?? '') === $type && str_contains(json_encode($event), $contains)) {
            return true;
        }
    }
    return false;
}

try {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    worker_check(is_resource($server), 'Loopback-only simulated Convers peer starts');
    $address = stream_socket_get_name($server, false);
    $port = (int) substr(strrchr($address, ':'), 1);
    stream_set_blocking($server, false);
    $server2 = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    worker_check(is_resource($server2), 'Second loopback-only peer starts');
    $address2 = stream_socket_get_name($server2, false);
    $port2 = (int) substr(strrchr($address2, ':'), 1);
    stream_set_blocking($server2, false);

    $bootstrap = <<<'BOOT'
<?php
function fixture_data(): array {
    return json_decode((string) @file_get_contents(getenv('AGB_FIXTURE_DIR') . '/state.json'), true) ?: [];
}
function fixture_log(string $type, array $args): void {
    file_put_contents(getenv('AGB_FIXTURE_DIR') . '/events.jsonl', json_encode(['type' => $type, 'args' => $args]) . "\n", FILE_APPEND | LOCK_EX);
}
function get_option(string $key, $default = false) {
    return $key === CM_FIDO_Packet_Mail_Settings::OPTION_NAME ? fixture_data()['config'] : $default;
}
final class CM_FIDO_Packet_Mail_Settings {
    public const OPTION_NAME = 'fixture';
    public static function defaults(): array { return []; }
    public static function convers_peers(string $unused): ?array {
        $port = (int) getenv('AGB_FIXTURE_PORT');
        $port2 = (int) getenv('AGB_FIXTURE_PORT2');
        return ['127.0.0.1:' . $port => ['host' => '127.0.0.1', 'port' => $port],
            '127.0.0.1:' . $port2 => ['host' => '127.0.0.1', 'port' => $port2]];
    }
    public static function convers_channels(string $unused): ?array { return [100 => 'general']; }
}
final class CM_FIDO_Packet_Chat {
    public static function enabled(): bool { return true; }
    public static function linkCursor(): int { return 0; }
    public static function linkMessages(int $after): array {
        return array_values(array_filter(fixture_data()['messages'] ?? [], static fn(array $m): bool => $m['id'] > $after));
    }
    public static function presence(bool $localOnly = false): array {
        return array_values(array_filter(fixture_data()['presence'] ?? [], static fn(array $p): bool => !$localOnly || $p['remote_node'] === ''));
    }
    public static function touch(...$args): bool { fixture_log('touch', $args); return true; }
    public static function leave(...$args): void { fixture_log('leave', $args); }
    public static function send(...$args): ?string { fixture_log('send', $args); return null; }
    public static function bridgeSeen(...$args): bool { return !empty(fixture_data()['suppress']); }
    public static function bridgeMark(...$args): void { fixture_log('mark', $args); }
}
BOOT;
    file_put_contents($root . '/wp-load.php', $bootstrap);
    $localActor = str_repeat('a', 64);
    $bpqActor = str_repeat('b', 64);
    $state = [
        'config' => ['convers_enabled' => 1, 'convers_bridge_bpq' => 1, 'convers_host' => 'fixture',
            'convers_peers' => 'fixture', 'convers_channels' => 'fixture'],
        'presence' => [
            ['actor' => $localActor, 'label' => 'KO4YAW', 'topic' => 'general', 'remote_node' => ''],
            ['actor' => $bpqActor, 'label' => 'N0REM', 'topic' => 'general', 'remote_node' => 'N0NODE'],
        ],
        'messages' => [], 'suppress' => false,
    ];
    fixture_state($root, $state);
    $environment = array_replace(getenv(), [
        'AGB_FIXTURE_DIR' => $root,
        'AGB_FIXTURE_PORT' => (string) $port,
        'AGB_FIXTURE_PORT2' => (string) $port2,
        'CM_FIDO_CONVERS_STATUS' => $root . '/status.json',
        'WP_SERVER_NAME' => 'localhost',
    ]);
    $worker = realpath(__DIR__ . '/../worker/cm-fido-convers-worker.php');
    worker_check(is_string($worker), 'Convers worker entry point exists');
    $process = proc_open([PHP_BINARY, $worker, '--wp-path=' . $root], [
        0 => ['pipe', 'r'], 1 => ['file', $root . '/stdout', 'a'], 2 => ['file', $root . '/stderr', 'a'],
    ], $pipes, null, $environment);
    worker_check(is_resource($process), 'Worker starts against fake WordPress');
    fclose($pipes[0]);
    $connected = fixture_wait(function () use ($server, &$peer): bool {
        $candidate = @stream_socket_accept($server, 0);
        if ($candidate === false) { return false; }
        $peer = $candidate;
        stream_set_blocking($peer, false);
        return true;
    });
    worker_check($connected, 'Worker connects to loopback peer');
    $wire = '';
    $collect = static function () use (&$wire, &$peer): void {
        $bytes = @fread($peer, 8192);
        if (is_string($bytes)) { $wire .= $bytes; }
    };
    $prefix = "/\xff\x80";
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "HOST fixture ANYGO up\n");
    }), 'Worker sends JNOS host handshake');
    fwrite($peer, $prefix . "HOST remote JNOS2 up\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "USER ko4yaw fixture 0 -1 100\n")
            && str_contains($wire, $prefix . "USER n0rem fixture 0 -1 100\n");
    }), 'Worker advertises local and enabled-bridge BPQ presence');
    fwrite($peer, $prefix . "USER xx9xxx remote 0 -1 100\n");
    worker_check(fixture_wait(fn(): bool => fixture_event_seen($root, 'touch', 'xx9xxx@remote')),
        'Remote USER is added to Chat presence');
    $touches = array_values(array_filter(fixture_events($root), static fn(array $e): bool => ($e['type'] ?? '') === 'touch'
        && ($e['args'][5] ?? '') === 'xx9xxx@remote'));
    $conversActor = (string) ($touches[0]['args'][1] ?? '');
    worker_check(str_starts_with($conversActor, 'c:'), 'Remote user gets a Convers-scoped actor');
    fwrite($peer, $prefix . "CMSG xx9xxx 100 Hello local\n"
        . $prefix . "UMSG xx9xxx ko4yaw Private hello\n");
    worker_check(fixture_wait(fn(): bool => fixture_event_seen($root, 'send', 'Hello local')
        && fixture_event_seen($root, 'send', 'Private hello')), 'Public and directed Convers messages enter Chat');
    $events = fixture_events($root);
    $direct = array_values(array_filter($events, static fn(array $e): bool => ($e['type'] ?? '') === 'send'
        && ($e['args'][3] ?? '') === 'Private hello'));
    worker_check(count($direct) === 1 && ($direct[0]['args'][4] ?? '') === $localActor,
        'Directed Convers message resolves to the intended local actor');
    $state['messages'] = [
        ['id' => 1, 'sender' => $localActor, 'recipient' => '', 'topic' => 'general', 'body' => 'Local hello'],
        ['id' => 2, 'sender' => $bpqActor, 'recipient' => '', 'topic' => 'general', 'body' => 'BPQ hello'],
        ['id' => 3, 'sender' => $bpqActor, 'recipient' => $conversActor, 'topic' => 'general', 'body' => 'BPQ direct'],
    ];
    fixture_state($root, $state);
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "CMSG ko4yaw 100 Local hello\n")
            && str_contains($wire, $prefix . "CMSG n0rem 100 BPQ hello\n")
            && str_contains($wire, $prefix . "UMSG n0rem xx9xxx BPQ direct\n");
    }), 'Local and BPQ public and directed messages reach the simulated Convers peer');
    worker_check(fixture_wait(fn(): bool => fixture_event_seen($root, 'mark', 'BPQ hello')),
        'BPQ-to-Convers export records an echo mark');
    $state['suppress'] = true;
    fixture_state($root, $state);
    fwrite($peer, $prefix . "CMSG xx9xxx 100 Suppressed reflection\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "PONG -1\n");
    }), 'Worker acknowledges the peer after processing the reflected message');
    worker_check(!fixture_event_seen($root, 'send', 'Suppressed reflection'), 'Marked reflected message is not inserted into Chat');
    $state['suppress'] = false;
    fixture_state($root, $state);
    fwrite($peer, $prefix . "USER xx9xxx remote2 0 -1 100\n"
        . $prefix . "CMSG xx9xxx 100 Ambiguous sender\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return substr_count($wire, $prefix . "PONG -1\n") >= 2;
    }), 'Worker processes the ambiguous-sender sequence');
    worker_check(!fixture_event_seen($root, 'send', 'Ambiguous sender'), 'Ambiguous Convers sender is not routed');
    fwrite($peer, $prefix . "USER xx9xxy remote 0 -1 200\n"
        . $prefix . "CMSG xx9xxy 200 Unmapped topic\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return substr_count($wire, $prefix . "PONG -1\n") >= 3;
    }), 'Worker processes the unmapped-channel sequence');
    worker_check(!fixture_event_seen($root, 'send', 'Unmapped topic'), 'Unmapped channel is not inserted into Chat');
    $connected2 = fixture_wait(function () use ($server2, &$peer2): bool {
        $candidate = @stream_socket_accept($server2, 0);
        if ($candidate === false) { return false; }
        $peer2 = $candidate;
        stream_set_blocking($peer2, false);
        return true;
    });
    worker_check($connected2, 'Second configured peer connects independently');
    $wire2 = '';
    worker_check(fixture_wait(function () use (&$wire2, $peer2, $prefix): bool {
        $bytes = @fread($peer2, 8192);
        if (is_string($bytes)) { $wire2 .= $bytes; }
        return str_contains($wire2, $prefix . "HOST fixture ANYGO up\n");
    }), 'Second peer receives its own host handshake');
    fwrite($peer2, $prefix . "HOST other JNOS2 up\n"
        . $prefix . "USER yy9yyy remote 0 -1 100\n");
    worker_check(fixture_wait(function () use ($peer2): bool {
        @fread($peer2, 8192);
        return feof($peer2);
    }), 'Duplicate remote host route disconnects the second peer');
    fwrite($peer, $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return substr_count($wire, $prefix . "PONG -1\n") >= 4;
    }), 'Duplicate route on second peer leaves first peer usable');
    fclose($peer2);
    $peer2 = null;
    fclose($server2);
    $server2 = null;

    $state['presence'][] = ['actor' => str_repeat('d', 64), 'label' => 'KO4YAW',
        'topic' => 'general', 'remote_node' => 'N0OTHER'];
    fixture_state($root, $state);
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "USER ko4yaw fixture 0 100 -1\n");
    }), 'Ambiguous local and BPQ recipient is withdrawn');
    fwrite($peer, $prefix . "USER xx9xxz remote 0 -1 100\n"
        . $prefix . "UMSG xx9xxz ko4yaw Ambiguous recipient\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return substr_count($wire, $prefix . "PONG -1\n") >= 5;
    }), 'Worker processes ambiguous-recipient sequence');
    worker_check(!fixture_event_seen($root, 'send', 'Ambiguous recipient'),
        'Ambiguous directed recipient is not routed');

    fwrite($peer, $prefix . "USER xx9xxz remote 0 100 -1\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return substr_count($wire, $prefix . "PONG -1\n") >= 6;
    }), 'Worker processes remote departure');
    $leaveBefore = count(array_filter(fixture_events($root), static fn(array $e): bool => ($e['type'] ?? '') === 'leave'));
    $departureSession = hash('sha256', 'convers:127.0.0.1:' . $port . ':xx9xxz@remote');
    worker_check(fixture_event_seen($root, 'leave', $departureSession), 'Remote departure removes its Chat presence');
    fwrite($peer, $prefix . "LOOP fixture remote host\n");
    worker_check(fixture_wait(function () use ($root, $leaveBefore): bool {
        return count(array_filter(fixture_events($root), static fn(array $e): bool => ($e['type'] ?? '') === 'leave')) > $leaveBefore;
    }), 'Lost peer removes remaining remote presence');
    fclose($peer);
    $peer = null;
    $state['messages'] = [];
    fixture_state($root, $state);
    echo "Waiting up to 40 seconds for the actual automatic retry...\n";
    $reconnected = fixture_wait(function () use ($server, &$peer): bool {
        $candidate = @stream_socket_accept($server, 0);
        if ($candidate === false) { return false; }
        $peer = $candidate;
        stream_set_blocking($peer, false);
        return true;
    }, 40.0);
    worker_check($reconnected, 'Worker automatically reconnects after its retry delay');
    $wire = '';
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "HOST fixture ANYGO up\n");
    }), 'Reconnected link repeats the host handshake');
    fwrite($peer, $prefix . "HOST remote JNOS2 up\n" . $prefix . "PING -1\n");
    worker_check(fixture_wait(function () use (&$wire, $collect, $prefix): bool {
        $collect();
        return str_contains($wire, $prefix . "PONG -1\n");
    }), 'Reconnected peer processes records normally');
    echo "PASS $count Convers recovery and peer checks\n";
} catch (Throwable $e) {
    $failure = $e->getMessage();
    $stderr = @file_get_contents($root . '/stderr');
    if (is_string($stderr) && $stderr !== '') {
        fwrite(STDERR, "Worker diagnostic:\n" . $stderr);
    }
} finally {
    if (is_resource($peer)) { fclose($peer); }
    if (is_resource($peer2)) { fclose($peer2); }
    if (is_resource($server)) { fclose($server); }
    if (is_resource($server2)) { fclose($server2); }
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach (glob($root . '/*') ?: [] as $file) { @unlink($file); }
    @rmdir($root);
}
if ($failure !== null) {
    fwrite(STDERR, "FAIL: $failure\n");
    exit(1);
}
