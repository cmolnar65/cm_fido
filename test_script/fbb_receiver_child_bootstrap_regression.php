<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-supervisor.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-parent-dispatch.php';

function bootstrap_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

if (PHP_SAPI !== 'cli' || !function_exists('proc_open') || !function_exists('proc_get_status')
    || !function_exists('proc_terminate') || !function_exists('proc_close')) {
    echo "SKIP: native receiver bootstrap requires CLI PHP and enabled proc functions\n";
    exit(0);
}
$base = sys_get_temp_dir() . '/fbb-bootstrap-' . bin2hex(random_bytes(8));
$root = $base . '/wp';
$spool = $base . '/spool';
if (!mkdir($root, 0700, true) || !mkdir($spool, 0700, true)) throw new RuntimeException('Cannot create fixture directories');
$wpStub = <<<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
define('FBB_TEST_FIXTURE_ROOT', __FBB_FIXTURE_ROOT__);
class wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare($query, ...$args) { return $query; }
    public function get_col($query): array {
        if (strpos($query, 'SHOW COLUMNS') === false) return [];
        return ['record_id','record_type','peer','owner_session','sequence_no','frame_id','state','payload',
            'version','resolution','resolution_note','resolved_by','created_at','updated_at'];
    }
    public function esc_like($text): string { return $text; }
    public function get_var($query) {
        if (strpos($query, 'SHOW TABLES') !== false) return 'wp_cm_fido_fbb_recovery';
        if (strpos($query, 'GET_LOCK') !== false || strpos($query, 'IS_USED_LOCK') !== false) return 1;
        return null;
    }
    public function get_row($query, $output = null) { return null; }
    public function get_results($query, $output = null): array { return []; }
    public function insert($table, $data, $format = null): int {
        $recordType = (string) ($data['record_type'] ?? 'unknown');
        $failCheckpoint = $recordType === 'checkpoint' && is_file(FBB_TEST_FIXTURE_ROOT . '/fail-checkpoint');
        file_put_contents(FBB_TEST_FIXTURE_ROOT . '/db-insert-events.log', $recordType . ':' . ($failCheckpoint ? 'reject' : 'accept') . "\\n", FILE_APPEND);
        return $failCheckpoint ? 0 : 1;
    }
    public function query($query) { return 1; }
}
class CM_FIDO_Packet_Bulletins {
    public static function incoming_table(): string { return 'fixture_incoming'; }
}
function get_option($name, $default = false) { return $name === 'cm_fido_fbb_recovery_schema' ? '1' : $default; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
$wpdb = new wpdb();
file_put_contents(FBB_TEST_FIXTURE_ROOT . '/startup.json', json_encode(['pid'=>getmypid(), 'server'=>$_SERVER['SERVER_NAME'], 'fixture_root'=>FBB_TEST_FIXTURE_ROOT, 'fail_marker'=>is_file(FBB_TEST_FIXTURE_ROOT . '/fail-checkpoint')]));
echo "WordPress plugin startup output must not enter IPC\n";
PHP;
$wpStub = str_replace('__FBB_FIXTURE_ROOT__', var_export($root, true), $wpStub);
if (file_put_contents($root . '/wp-load.php', $wpStub) === false) throw new RuntimeException('Cannot write bootstrap fixture');
$peer = 'K1ABC-1';
$id = '20261226010000-0000000000000001';
$sent = [];
$supervisor = new CM_FIDO_FBB_Child_Supervisor(static function (string $call, string $token) use ($root, $spool): CM_FIDO_FBB_Child_Transport {
    return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
        '--wp-path=' . $root, '--spool=' . $spool, '--local-call=KO4YAW-7', '--server-name=fixture.example'], $call, $token);
});
try {
    $session = $supervisor->start($peer);
    $parent = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static function ($call, $bytes) use (&$sent): bool {
        $sent[] = [$call, $bytes];
        return true;
    });
    $payload = json_encode(['id'=>$id, 'bytes'=>base64_encode("BBS\r"), 'reverse'=>null], JSON_UNESCAPED_SLASHES);
    bootstrap_check($parent->canRegister($id) && $supervisor->enqueue($peer, 'frame_input', $payload), 'receiver child accepts staged frame');
    $parent->register($id);
    $deadline = microtime(true) + 10;
    $failures = [];
    while ($parent->readyForCleanup() === [] && microtime(true) < $deadline) {
        foreach ($supervisor->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'message') $parent->accept($event);
            elseif (in_array($event['event'], ['child_exited','protocol_error','transport_error'], true)) $failures[] = $event['event'];
        }
        $parent->pump();
        usleep(10000);
    }
    bootstrap_check($failures === [] && count($sent) === 1 && $sent[0][0] === $peer
        && str_contains($sent[0][1], '[BPQ-0.1.1.0-B2F]'), 'fresh child loads WordPress fixture and emits actual receiver greeting');
    bootstrap_check($parent->readyForCleanup() === [$id] && $parent->outstanding() === [$id], 'child reports durable ID without deleting parent spool');
    $info = json_decode((string) file_get_contents($root . '/startup.json'), true);
    bootstrap_check(is_array($info) && (int) ($info['pid'] ?? 0) > 0 && (int) $info['pid'] !== getmypid()
        && ($info['server'] ?? '') === 'fixture.example', 'WordPress bootstrap runs in a fresh process with configured server name');
    bootstrap_check($parent->readyForCleanup() === [$id], 'successful checkpoint write permits durable frame acknowledgment');
} finally {
    $supervisor->stopAll(hrtime(true) / 1e9);
    $deadline = microtime(true) + 10;
    while ($supervisor->hasPeer($peer) && microtime(true) < $deadline) { $supervisor->tick(hrtime(true) / 1e9); usleep(10000); }
}
bootstrap_check(!$supervisor->hasPeer($peer), 'receiver child shuts down and is reaped');

$failedPeer = 'K1ABC-2';
$failedId = '20261226010001-0000000000000002';
if (file_put_contents($root . '/fail-checkpoint', '1') === false) throw new RuntimeException('Cannot configure failed-checkpoint fixture');
$failedSent = [];
$failedSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function (string $call, string $token) use ($root, $spool): CM_FIDO_FBB_Child_Transport {
    return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
        '--wp-path=' . $root, '--spool=' . $spool, '--local-call=KO4YAW-7', '--server-name=fixture.example'], $call, $token);
});
try {
    $failedSession = $failedSupervisor->start($failedPeer);
    $failedParent = new CM_FIDO_FBB_Parent_Dispatch($failedPeer, $failedSession, static function ($call, $bytes) use (&$failedSent): bool {
        $failedSent[] = [$call, $bytes];
        return true;
    });
    $failedPayload = json_encode(['id'=>$failedId, 'bytes'=>base64_encode("BBS\r"), 'reverse'=>null], JSON_UNESCAPED_SLASHES);
    bootstrap_check($failedParent->canRegister($failedId) && $failedSupervisor->enqueue($failedPeer, 'frame_input', $failedPayload), 'failed-checkpoint child accepts staged frame');
    $failedParent->register($failedId);
    $deadline = microtime(true) + 2;
    $failures = [];
    while (count($failedSent) === 0 && microtime(true) < $deadline) {
        foreach ($failedSupervisor->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'message') $failedParent->accept($event);
            elseif (in_array($event['event'], ['child_exited','protocol_error','transport_error'], true)) $failures[] = $event['event'];
        }
        $failedParent->pump();
        usleep(10000);
    }
    $deadline = microtime(true) + 0.25;
    while ($failedParent->readyForCleanup() === [] && microtime(true) < $deadline) {
        foreach ($failedSupervisor->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'message') $failedParent->accept($event);
            elseif (in_array($event['event'], ['child_exited','protocol_error','transport_error'], true)) $failures[] = $event['event'];
        }
        $failedParent->pump();
        usleep(10000);
    }
    $ready = $failedParent->readyForCleanup();
    $outstanding = $failedParent->outstanding();
    $insertEvents = is_file($root . '/db-insert-events.log') ? trim((string) file_get_contents($root . '/db-insert-events.log')) : '(none)';
    $failedStartup = json_decode((string) file_get_contents($root . '/startup.json'), true);
    $failedCheck = $failures === [] && count($failedSent) === 1 && str_contains($failedSent[0][1], '[BPQ-0.1.1.0-B2F]')
        && $ready === [] && $outstanding === [$failedId];
    if (!$failedCheck) fwrite(STDERR, 'Checkpoint regression diagnostics: events=' . json_encode($insertEvents)
        . ' failure_events=' . json_encode($failures) . ' sent_count=' . count($failedSent)
        . ' ready=' . json_encode($ready) . ' outstanding=' . json_encode($outstanding)
        . ' marker=' . (is_file($root . '/fail-checkpoint') ? 'present' : 'missing')
        . ' child_marker=' . (!empty($failedStartup['fail_marker']) ? 'present' : 'missing')
        . ' child_root=' . (string) ($failedStartup['fixture_root'] ?? '(unknown)') . "\\n");
    bootstrap_check($failedCheck, 'failed database checkpoint leaves the staged frame unacknowledged');
} finally {
    $failedSupervisor->stopAll(hrtime(true) / 1e9);
    $deadline = microtime(true) + 10;
    while ($failedSupervisor->hasPeer($failedPeer) && microtime(true) < $deadline) { $failedSupervisor->tick(hrtime(true) / 1e9); usleep(10000); }
}
bootstrap_check(!$failedSupervisor->hasPeer($failedPeer), 'failed-checkpoint child is reaped');

$bad = new CM_FIDO_FBB_Child_Supervisor(static function (string $call, string $token) use ($base, $spool): CM_FIDO_FBB_Child_Transport {
    return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
        '--wp-path=' . $base . '/missing', '--spool=' . $spool, '--local-call=KO4YAW-7'], $call, $token);
});
$bad->start('K2ABC-2');
$exit = null;
$deadline = microtime(true) + 10;
while ($exit === null && microtime(true) < $deadline) {
    foreach ($bad->tick(hrtime(true) / 1e9) as $event) if ($event['event'] === 'child_exited') $exit = $event;
    usleep(10000);
}
bootstrap_check(is_array($exit) && ($exit['exit_code'] ?? null) === 1 && !$bad->hasPeer('K2ABC-2'), 'invalid WordPress path fails child startup');
foreach ((array) glob($spool . '/.fbb-sessions/*') as $file) @unlink($file);
@rmdir($spool . '/.fbb-sessions');
@unlink($root . '/startup.json');
@unlink($root . '/db-insert-events.log');
@unlink($root . '/wp-load.php');
@rmdir($root); @rmdir($spool); @rmdir($base);
echo "PASS: FBB receiver child bootstrap checks\n";
