<?php
declare(strict_types=1);
require_once __DIR__ . '/../worker/class-cm-fido-fbb-async-intent-store.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-receiver-coordinator.php';

function claim_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function claim_throws(callable $f, string $label): void
{
    try { $f(); } catch (Throwable $e) { claim_check(true, $label); return; }
    claim_check(false, $label);
}
final class ClaimFakeChild implements CM_FIDO_FBB_Child_Transport
{
    public string $input = '';
    public string $written = '';
    public bool $running = true;
    public bool $eof = false;
    public function read(int $limit): string|false { $s = substr($this->input, 0, $limit); $this->input = substr($this->input, strlen($s)); return $s; }
    public function write(string $bytes): int|false { $this->written .= $bytes; return strlen($bytes); }
    public function outputEof(): bool { return $this->eof && $this->input === ''; }
    public function status(): array { return ['running'=>$this->running,'exit_code'=>$this->running ? null : 0,'signal'=>null]; }
    public function closeInput(): void {}
    public function closeOutput(): void { $this->eof = true; $this->input = ''; }
    public function signal(int $signal): bool { if ($signal === 9) { $this->running = false; $this->eof = true; } return true; }
    public function reap(): void {}
}
$receivers = []; $journals = []; $journalChannels = [];
$receiverSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $session) use (&$receivers): CM_FIDO_FBB_Child_Transport {
    return $receivers[$peer] = new ClaimFakeChild();
}, static fn() => str_repeat('a',24));
$journalSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $session) use (&$journals, &$journalChannels): CM_FIDO_FBB_Child_Transport {
    $journalChannels[$peer] = $session; return $journals[$peer] = new ClaimFakeChild();
}, static fn() => str_repeat('b',24));
$journal = new CM_FIDO_FBB_Process_Intent_Store($journalSupervisor);
$coordinator = new CM_FIDO_FBB_Receiver_Coordinator($receiverSupervisor, static fn() => true, $journal, $journal);
$peer = 'K1ABC-1'; $id = '20261226010000-0000000000000001';
$session = $coordinator->start($peer);
claim_check(!$coordinator->submit($peer, $id, 'frame'), 'frame waits while durable claim is pending');
claim_check($coordinator->status($peer)['outstanding'] === [$id], 'pending claim retains staged ID');
$coordinator->start('K2ABC-2');
claim_throws(static fn() => $coordinator->submit('K2ABC-2', $id, 'frame'), 'pending ID is reserved across peers');
claim_throws(static fn() => $coordinator->submit($peer, $id, 'changed'), 'frame content cannot change while claim is pending');
$coordinator->tick(1.0);
claim_check($receivers[$peer]->written === '', 'receiver child receives nothing before claim succeeds');
$codec = new CM_FIDO_FBB_IPC_Codec($peer, $journalChannels[$peer]);
$journals[$peer]->input = $codec->encode('claim_result', json_encode(['session'=>$session,'id'=>$id,'prepared'=>true], JSON_UNESCAPED_SLASHES));
$coordinator->tick(2.0);
claim_check($coordinator->submit($peer, $id, 'frame'), 'claimed frame can be submitted to receiver child');
$coordinator->tick(3.0);
claim_check($receivers[$peer]->written !== '' && $coordinator->status($peer)['outstanding'] === [$id], 'claim precedes actual receiver input and spool stays staged');

$id2 = '20261226010000-0000000000000002';
$session2 = $coordinator->start('K3ABC-3');
claim_check(!$coordinator->submit('K3ABC-3', $id2, 'frame'), 'second peer starts independent claim');
$codec2 = new CM_FIDO_FBB_IPC_Codec('K3ABC-3', $journalChannels['K3ABC-3']);
$journals['K3ABC-3']->input = $codec2->encode('claim_result', json_encode(['session'=>$session2,'id'=>$id2,'prepared'=>false], JSON_UNESCAPED_SLASHES));
$coordinator->tick(4.0);
claim_check($coordinator->status('K3ABC-3')['reason'] === 'claim_failed'
    && $coordinator->status('K3ABC-3')['outstanding'] === [$id2], 'failed claim stops that peer and retains staged frame');
claim_check($coordinator->status($peer)['state'] === 'running', 'failed claim does not stop another peer');
$id3 = '20261226010000-0000000000000006';
$session3 = $coordinator->start('K9ABC-9');
claim_check(!$coordinator->submit('K9ABC-9', $id3, 'frame'), 'another peer starts a claim');
$codec3 = new CM_FIDO_FBB_IPC_Codec('K9ABC-9', $journalChannels['K9ABC-9']);
$journals['K9ABC-9']->input = $codec3->encode('claim_result', json_encode(['session'=>$session,'id'=>$id3,'prepared'=>true], JSON_UNESCAPED_SLASHES));
$coordinator->tick(5.0);
claim_check($coordinator->status('K9ABC-9')['reason'] === 'claim_failed'
    && $coordinator->status('K9ABC-9')['outstanding'] === [$id3], 'stale-session claim reply fails closed');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close') && function_exists('fsync')) {
    $base = sys_get_temp_dir() . '/fbb-frame-claim-' . bin2hex(random_bytes(8));
    $dir = $base . '/journal'; $root = $base . '/wp'; $spool = $base . '/spool';
    if (!mkdir($dir, 0700, true) || !mkdir($root, 0700, true) || !mkdir($spool, 0700, true)) throw new RuntimeException('Cannot create claim fixture directories');
    $wpStub = <<<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
class wpdb { public function prepare($query, ...$args) { return $query; } public function get_col($query): array { return []; } }
class CM_FIDO_Packet_Bulletins { public static function incoming_table(): string { return 'fixture_incoming'; } }
function get_option($name, $default = false) { return $default; }
$wpdb = new wpdb();
PHP;
    file_put_contents($root . '/wp-load.php', $wpStub);
    $native = CM_FIDO_FBB_Process_Intent_Store::native($dir);
    $a = str_repeat('c',32); $b = str_repeat('d',32);
    try {
        claim_check($native->requestClaim('K4ABC-4', $a, $id) && $native->requestClaim('K5ABC-5', $b, $id), 'native peers concurrently request one frame');
        $ra = null; $rb = null; $deadline = microtime(true) + 10;
        while (($ra === null || $rb === null) && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9);
            if ($ra === null) $ra = $native->claimResult('K4ABC-4', $a, $id);
            if ($rb === null) $rb = $native->claimResult('K5ABC-5', $b, $id);
            usleep(10000);
        }
        claim_check(($ra === true && $rb === false) || ($ra === false && $rb === true), 'exactly one native peer obtains a durable claim');
        $store = new CM_FIDO_FBB_File_Frame_Claim_Store($dir);
        $record = $store->inspect($id);
        $owner = $ra ? 'K4ABC-4' : 'K5ABC-5'; $ownerSession = $ra ? $a : $b;
        claim_check($record !== null && $record['valid'] && $record['peer'] === $owner && $record['session'] === $ownerSession, 'fresh process discovers the durable owner');
        claim_throws(static fn() => $store->release('K9ABC-9', $a, $id), 'wrong owner cannot release a claim');
        $now = hrtime(true) / 1e9;
        $native->stopPeer('K4ABC-4', $now); $native->stopPeer('K5ABC-5', $now);
        $deadline = microtime(true) + 10;
        while (($native->hasPeer('K4ABC-4') || $native->hasPeer('K5ABC-5')) && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9); usleep(10000);
        }
        claim_check(!$native->hasPeer('K4ABC-4') && !$native->hasPeer('K5ABC-5'), 'claim helpers are reaped before reconciliation');
        $store->release($owner, $ownerSession, $id);
        claim_check($store->inspect($id) === null, 'explicit owner reconciliation releases claim');

        $crashId = '20261226010000-0000000000000003';
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fbb_frame_claim_crash_child.php', $dir, 'K6ABC-6', $a, $crashId],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start claim crash fixture');
        $exit = proc_close($process);
        claim_check($exit !== 0 && ($store->inspect($crashId)['valid'] ?? false), 'claim survives abrupt owner process exit');
        claim_throws(static fn() => $store->claim('K7ABC-7', $b, $crashId), 'replacement owner cannot reuse unresolved claim');
        $store->release('K6ABC-6', $a, $crashId);
        $corruptId = '20261226010000-0000000000000004';
        file_put_contents($dir . '/claim-' . $corruptId . '.json', '{');
        claim_check($store->inspect($corruptId)['valid'] === false, 'partial claim is retained as invalid');
        claim_throws(static fn() => $store->claim('K7ABC-7', $b, $corruptId), 'partial claim blocks new owner');
        claim_throws(static fn() => $store->release('K7ABC-7', $b, $corruptId), 'invalid claim cannot be automatically released');

        $liveId = '20261226010000-0000000000000005';
        file_put_contents($spool . '/' . $liveId . '.json', '{"fixture":true}');
        $receiverSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($call, $token) use ($root, $spool): CM_FIDO_FBB_Child_Transport {
            return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
                '--wp-path=' . $root, '--spool=' . $spool, '--local-call=KO4YAW-7'], $call, $token);
        });
        $journal = CM_FIDO_FBB_Process_Intent_Store::native($dir);
        $sent = [];
        $nativeCoordinator = new CM_FIDO_FBB_Receiver_Coordinator($receiverSupervisor, static function ($peer, $bytes) use (&$sent): bool {
            $sent[] = [$peer,$bytes]; return true;
        }, $journal, $journal);
        $livePeer = 'K8ABC-8';
        try {
            $liveSession = $nativeCoordinator->start($livePeer);
            $submitted = $nativeCoordinator->submit($livePeer, $liveId, "BBS\r");
            $deadline = microtime(true) + 10;
            while (!$submitted && microtime(true) < $deadline) {
                $nativeCoordinator->tick(hrtime(true) / 1e9);
                $submitted = $nativeCoordinator->submit($livePeer, $liveId, "BBS\r");
                usleep(10000);
            }
            claim_check($submitted && ($store->inspect($liveId)['session'] ?? '') === $liveSession, 'native coordinator claims before receiver submission');
            $deadline = microtime(true) + 10;
            while ($nativeCoordinator->status($livePeer)['reported_durable'] === [] && microtime(true) < $deadline) {
                $nativeCoordinator->tick(hrtime(true) / 1e9); usleep(10000);
            }
            claim_check(count($sent) === 1 && str_contains($sent[0][1], '[BPQ-0.1.1.0-B2F]')
                && $nativeCoordinator->status($livePeer)['reported_durable'] === [$liveId], 'native claimed frame reaches real receiver and returns greeting');
            claim_check(is_file($spool . '/' . $liveId . '.json') && $store->inspect($liveId) !== null, 'frame and durable claim remain until explicit reconciliation');
        } finally {
            $nativeCoordinator->stop($livePeer, hrtime(true) / 1e9);
            $deadline = microtime(true) + 10;
            while (($receiverSupervisor->hasPeer($livePeer) || $journal->hasPeer($livePeer)) && microtime(true) < $deadline) {
                $nativeCoordinator->tick(hrtime(true) / 1e9); usleep(10000);
            }
        }
        claim_check(!$receiverSupervisor->hasPeer($livePeer) && !$journal->hasPeer($livePeer), 'native receiver and journal helpers are reaped');
        $nativeCoordinator->retire($livePeer);
    } finally {
        foreach (['K4ABC-4','K5ABC-5'] as $call) $native->stopPeer($call, hrtime(true) / 1e9);
        $deadline = microtime(true) + 10;
        while (($native->hasPeer('K4ABC-4') || $native->hasPeer('K5ABC-5')) && microtime(true) < $deadline) { $native->tick(hrtime(true) / 1e9); usleep(10000); }
        foreach ((array) glob($dir . '/*') as $file) @unlink($file);
        foreach ((array) glob($dir . '/.*.lock') as $file) @unlink($file);
        foreach ((array) glob($spool . '/.fbb-sessions/*') as $file) @unlink($file);
        foreach ((array) glob($spool . '/*.json') as $file) @unlink($file);
        @rmdir($spool . '/.fbb-sessions'); @unlink($root . '/wp-load.php'); @rmdir($dir); @rmdir($spool); @rmdir($root); @rmdir($base);
    }
} else {
    echo "SKIP: native frame-claim checks require CLI PHP, proc functions and fsync\n";
}
echo "PASS: FBB frame claim checks\n";
