<?php
declare(strict_types=1);

// Disposable WordPress only. Real receiver and journal children, local send sink.
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-async-intent-store.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-receiver-coordinator.php';

function restart_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

function restart_wait(CM_FIDO_FBB_Receiver_Coordinator $coordinator, callable $ready, string $label): void
{
    $deadline = microtime(true) + 12;
    do {
        $coordinator->tick(hrtime(true) / 1e9);
        if ($ready()) return;
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Timed out: ' . $label);
}

function restart_frame(): string
{
    return gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
}

$spool = sys_get_temp_dir() . '/fbb-restart-' . bin2hex(random_bytes(8));
if (!mkdir($spool, 0700)) throw new RuntimeException('Cannot create spool');
$first = fbb_test_peer(15);
$second = fbb_test_peer(7);
$children = [];
$supervisor = new CM_FIDO_FBB_Child_Supervisor(
    static function (string $peer, string $session) use (&$children, $wpRoot, $spool): CM_FIDO_FBB_Child_Transport {
        return $children[$peer] = CM_FIDO_FBB_Native_Child::launch([
            PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
            '--wp-path=' . $wpRoot, '--spool=' . $spool, '--local-call=KO4YAW-7',
        ], $peer, $session);
    }
);
$journal = CM_FIDO_FBB_Process_Intent_Store::native($wpRoot);
$sent = [];
$coordinator = new CM_FIDO_FBB_Receiver_Coordinator($supervisor,
    static function (string $peer, string $bytes) use (&$sent): bool {
        $sent[$peer][] = $bytes;
        return true;
    }, $journal, $journal);

try {
    $frames = [$first=>restart_frame(), $second=>restart_frame()];
    foreach ($frames as $peer=>$frame) {
        $sessions[$peer] = $coordinator->start($peer);
        if (!file_put_contents("$spool/$frame.json", json_encode(['id'=>$frame]))) throw new RuntimeException('Cannot stage frame');
    }
    $pending = $frames;
    restart_wait($coordinator, static function () use ($coordinator, &$pending, $frames): bool {
        foreach ($pending as $peer=>$frame) {
            if ($coordinator->submit($peer, $frame, "BBS\r")) unset($pending[$peer]);
        }
        foreach ($frames as $peer=>$frame) {
            if ($coordinator->status($peer)['reported_durable'] !== [$frame]) return false;
        }
        return true;
    }, 'concurrent BBS frames');
    foreach ($frames as $peer=>$frame) {
        restart_check(count($sent[$peer] ?? []) === 1 && str_contains($sent[$peer][0], '[BPQ-0.1.1.0-B2F]'),
            'peer received one greeting via parent');
        $rows = array_column(CM_FIDO_FBB_Recovery_DB::listPeer($peer), null, 'record_type');
        restart_check($rows['claim']['frame_id'] === $frame && $rows['claim']['owner_session'] === $sessions[$peer]
            && $rows['intent']['owner_session'] === $sessions[$peer] && $rows['intent']['state'] === 'uncertain'
            && $rows['checkpoint']['checkpoint_active'], 'claim, checkpoint and uncertain intent persisted for this peer');
        restart_check(!CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer), 'active receiver excludes a second owner');
    }
    restart_check($children[$first]->signal(9), 'terminated one receiver with SIGKILL');
    restart_wait($coordinator, static fn() => !$supervisor->hasPeer($first) && !$journal->hasPeer($first), 'child reaping');
    $old = $coordinator->retire($first);
    restart_check($old['reason'] === 'child_exited' && $old['outstanding'] === [$frames[$first]]
        && is_file($spool . '/' . $frames[$first] . '.json'), 'abrupt exit retains the staged frame');
    restart_check($supervisor->hasPeer($second) && !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($second),
        'other peer retains ownership');
    // Force the fresh child to recover from MariaDB without the local parser file.
    $path = $spool . '/.fbb-sessions/' . hash('sha256', $first) . '.json';
    if (!unlink($path)) throw new RuntimeException('Cannot remove fixture parser cache');
    $replacement = $coordinator->start($first);
    restart_check($replacement !== $sessions[$first] && !CM_FIDO_FBB_Recovery_DB::claim($first, $replacement, $frames[$first]),
        'fresh session cannot take the unresolved claim');
    restart_check(!CM_FIDO_FBB_Recovery_DB::beginIntent($first, $replacement, 1, [$frames[$first]]),
        'uncertain prior send blocks replay after restart');
    foreach ([$second, $first] as $peer) {
        $id = restart_frame();
        restart_wait($coordinator, static fn() => $coordinator->submit($peer, $id, "[BPQ-6.0-B2F]\r"), 'SID submission');
        restart_wait($coordinator, static fn() => in_array($id, $coordinator->status($peer)['reported_durable'], true), 'SID checkpoint');
        $state = CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer);
        restart_check(($state['remote_sid'] ?? '') === 'BPQ-6.0-B2F' && count($sent[$peer]) === 1,
            'peer accepted SID without another greeting');
    }
} finally {
    foreach ([$first, $second] as $peer) $coordinator->stop($peer, hrtime(true) / 1e9);
    restart_wait($coordinator, static fn() => !$supervisor->hasPeer($first) && !$supervisor->hasPeer($second)
        && !$journal->hasPeer($first) && !$journal->hasPeer($second), 'final child shutdown');
    fbb_test_cleanup($first, $second);
    foreach (glob($spool . '/.fbb-sessions/*.json') ?: [] as $file) unlink($file);
    foreach (glob($spool . '/*.json') ?: [] as $file) unlink($file);
    @rmdir($spool . '/.fbb-sessions');
    rmdir($spool);
}
echo "PASS: FBB concurrent receiver restart checks\n";
