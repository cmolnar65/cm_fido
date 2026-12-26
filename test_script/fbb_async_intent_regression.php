<?php
declare(strict_types=1);
require_once __DIR__ . '/../worker/class-cm-fido-fbb-async-intent-store.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-parent-dispatch.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-receiver-coordinator.php';

function async_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function async_throws(callable $f, string $label): void
{
    try { $f(); } catch (Throwable $e) { async_check(true, $label); return; }
    async_check(false, $label);
}
final class AsyncFakeChild implements CM_FIDO_FBB_Child_Transport
{
    public string $input = '';
    public bool $running = true;
    public bool $eof = false;
    public bool $stalled = false;
    public function read(int $limit): string|false { $s = substr($this->input, 0, $limit); $this->input = substr($this->input, strlen($s)); return $s; }
    public function write(string $bytes): int|false { return $this->stalled ? 0 : strlen($bytes); }
    public function outputEof(): bool { return $this->eof && $this->input === ''; }
    public function status(): array { return ['running'=>$this->running,'exit_code'=>$this->running ? null : 1,'signal'=>null]; }
    public function closeInput(): void {}
    public function closeOutput(): void { $this->eof = true; $this->input = ''; }
    public function signal(int $signal): bool { if ($signal === 9) { $this->running = false; $this->eof = true; } return true; }
    public function reap(): void {}
}
function result_event(string $channelPeer, string $channel, string $session, int $seq, bool $ok): string
{
    $codec = new CM_FIDO_FBB_IPC_Codec($channelPeer, $channel);
    return $codec->encode('intent_result', json_encode(['session'=>$session,'seq'=>$seq,'prepared'=>$ok], JSON_UNESCAPED_SLASHES));
}
$children = []; $channels = [];
$supervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $session) use (&$children, &$channels): CM_FIDO_FBB_Child_Transport {
    $children[$peer] = new AsyncFakeChild(); $channels[$peer] = $session; return $children[$peer];
}, static fn() => str_repeat('a', 24));
$service = new CM_FIDO_FBB_Process_Intent_Store($supervisor);
$sessionA = str_repeat('b', 32); $sessionB = str_repeat('c', 32);
$idA = '20261226010000-0000000000000001'; $idB = '20261226010000-0000000000000002';
$sent = [];
$send = static function ($peer, $bytes) use (&$sent): bool { $sent[] = [$peer, $bytes]; return true; };
$a = new CM_FIDO_FBB_Parent_Dispatch('K1ABC-1', $sessionA, $send, $service);
$b = new CM_FIDO_FBB_Parent_Dispatch('K2ABC-2', $sessionB, $send, $service);
foreach ([[$a,'K1ABC-1',$sessionA,$idA],[$b,'K2ABC-2',$sessionB,$idB]] as [$dispatcher,$peer,$session,$id]) {
    $dispatcher->register($id);
    $dispatcher->accept(['event'=>'message','peer'=>$peer,'session'=>$session,'seq'=>1,'type'=>'send_application','payload'=>'reply']);
    $dispatcher->accept(['event'=>'message','peer'=>$peer,'session'=>$session,'seq'=>2,'type'=>'frame_durable','payload'=>json_encode([$id])]);
    async_check($dispatcher->pump() === 0, 'peer waits for journal result ' . $peer);
}
$children['K1ABC-1']->stalled = true;
$children['K2ABC-2']->input = result_event('K2ABC-2', $channels['K2ABC-2'], $sessionB, 1, true);
$service->tick(1.0);
async_check($b->pump() === 2 && $sent === [['K2ABC-2','reply']], 'another peer sends while first journal child stalls');
async_check($a->pump() === 0 && $a->readyForCleanup() === [], 'stalled peer cannot send or report durable');
$service->tick(32.0);
async_throws(static fn() => $a->pump(), 'stalled journal request times out');
async_check($a->outstanding() === [$idA] && $b->readyForCleanup() === [$idB], 'timeout retains its frame and leaves other peer intact');

$badChildren = []; $badChannels = [];
$badSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $channel) use (&$badChildren, &$badChannels): CM_FIDO_FBB_Child_Transport {
    $badChildren[$peer] = new AsyncFakeChild(); $badChannels[$peer] = $channel; return $badChildren[$peer];
}, static fn() => str_repeat('d', 24));
$bad = new CM_FIDO_FBB_Process_Intent_Store($badSupervisor);
$bad->request('K3ABC-3', $sessionA, 1, [$idA]);
$codec = new CM_FIDO_FBB_IPC_Codec('K3ABC-3', $badChannels['K3ABC-3']);
$reply = json_encode(['session'=>$sessionA,'seq'=>1,'prepared'=>true], JSON_UNESCAPED_SLASHES);
$badChildren['K3ABC-3']->input = $codec->encode('intent_result', $reply) . $codec->encode('intent_result', $reply);
$bad->tick(1.0);
async_check($bad->result('K3ABC-3', $sessionA, 1) === false, 'duplicate helper reply fails closed');
$bad->request('K6ABC-6', $sessionA, 2, [$idA]);
$badChildren['K6ABC-6']->running = false;
$badChildren['K6ABC-6']->eof = true;
$bad->tick(2.0);
async_check($bad->result('K6ABC-6', $sessionA, 2) === false, 'helper exit before a reply fails the request');
$bad->request('K7ABC-7', $sessionA, 3, [$idA]);
$badChildren['K7ABC-7']->input = result_event('K7ABC-7', $badChannels['K7ABC-7'], $sessionB, 3, true);
$bad->tick(3.0);
async_check($bad->result('K7ABC-7', $sessionA, 3) === false, 'stale receiver-session reply fails closed');

// Exercise coordinator ticking the independent journal supervisor.
$receivers = []; $receiverChannels = []; $journals = []; $journalChannels = [];
$receiverSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $channel) use (&$receivers, &$receiverChannels): CM_FIDO_FBB_Child_Transport {
    $receivers[$peer] = new AsyncFakeChild(); $receiverChannels[$peer] = $channel; return $receivers[$peer];
}, static fn() => str_repeat('e', 24));
$journalSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $channel) use (&$journals, &$journalChannels): CM_FIDO_FBB_Child_Transport {
    $journals[$peer] = new AsyncFakeChild(); $journalChannels[$peer] = $channel; return $journals[$peer];
}, static fn() => str_repeat('f', 24));
$journal = new CM_FIDO_FBB_Process_Intent_Store($journalSupervisor);
$coordinatorSent = [];
$coordinator = new CM_FIDO_FBB_Receiver_Coordinator($receiverSupervisor, static function ($peer, $bytes) use (&$coordinatorSent): bool {
    $coordinatorSent[] = [$peer,$bytes]; return true;
}, $journal);
$receiverSession = $coordinator->start('K4ABC-4');
$coordinator->submit('K4ABC-4', $idA, 'input');
$receiverCodec = new CM_FIDO_FBB_IPC_Codec('K4ABC-4', $receiverSession);
$receivers['K4ABC-4']->input = $receiverCodec->encode('send_application', 'receiver reply')
    . $receiverCodec->encode('frame_durable', json_encode([$idA]));
$coordinator->tick(1.0);
async_check($coordinatorSent === [] && $coordinator->status('K4ABC-4')['reported_durable'] === [], 'coordinator waits for helper before sending');
$journals['K4ABC-4']->input = result_event('K4ABC-4', $journalChannels['K4ABC-4'], $receiverSession, 1, true);
$coordinator->tick(2.0);
async_check($coordinatorSent === [['K4ABC-4','receiver reply']]
    && $coordinator->status('K4ABC-4')['reported_durable'] === [$idA], 'coordinator pumps helper and sends only after preparation');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close')) {
    require __DIR__ . '/fixtures/fbb_test_database.php';
    $fastPeer = fbb_test_peer(15);
    $factoryPeer = fbb_test_peer(8);
    $nativeSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $channel) use ($wpRoot): CM_FIDO_FBB_Child_Transport {
        return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/fixtures/fbb_slow_journal_child.php', '--wp-path=' . $wpRoot], $peer, $channel);
    });
    $native = new CM_FIDO_FBB_Process_Intent_Store($nativeSupervisor);
    try {
        async_check($native->request('K1ABC-1', $sessionA, 1, [$idA]) && $native->request($fastPeer, $sessionB, 1, [$idB]), 'native helpers accept independent requests');
        $result = null; $deadline = microtime(true) + 6;
        while ($result === null && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9);
            $result = $native->result($fastPeer, $sessionB, 1);
            usleep(10000);
        }
        async_check($result === true && $native->result('K1ABC-1', $sessionA, 1) === null, 'native slow journal child does not delay another peer');
        $records = CM_FIDO_FBB_Recovery_DB::listPeer($fastPeer);
        async_check(count($records) === 1 && $records[0]['record_type'] === 'intent'
            && $records[0]['owner_session'] === $sessionB && $records[0]['intent_frame_count'] === 1
            && $records[0]['state'] === 'uncertain', 'native helper persists an uncertain receiver-session intent');
        $newSession = str_repeat('d', 32);
        async_check($native->request($fastPeer, $newSession, 1, [$idB]), 'replacement session can request a journal check');
        $result = null; $deadline = microtime(true) + 6;
        while ($result === null && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9);
            $result = $native->result($fastPeer, $newSession, 1);
            usleep(10000);
        }
        async_check($result === false, 'native helper blocks earlier unresolved session');
        $factory = CM_FIDO_FBB_Process_Intent_Store::native($wpRoot);
        try {
            async_check($factory->request($factoryPeer, $sessionA, 1, [$idA]), 'native factory starts production journal child');
            $result = null; $deadline = microtime(true) + 6;
            while ($result === null && microtime(true) < $deadline) {
                $factory->tick(hrtime(true) / 1e9);
                $result = $factory->result($factoryPeer, $sessionA, 1);
                usleep(10000);
            }
            async_check($result === true && (CM_FIDO_FBB_Recovery_DB::listPeer($factoryPeer)[0]['owner_session'] ?? '') === $sessionA, 'production journal child persists the receiver intent');
        } finally {
            $factory->stopPeer($factoryPeer, hrtime(true) / 1e9);
            $deadline = microtime(true) + 10;
            while ($factory->hasPeer($factoryPeer) && microtime(true) < $deadline) { $factory->tick(hrtime(true) / 1e9); usleep(10000); }
        }
        async_check(!$factory->hasPeer($factoryPeer), 'production journal child is reaped');
    } finally {
        $now = hrtime(true) / 1e9;
        $native->stopPeer('K1ABC-1', $now);
        $native->stopPeer($fastPeer, $now);
        $deadline = microtime(true) + 10;
        while (($nativeSupervisor->hasPeer('K1ABC-1') || $nativeSupervisor->hasPeer($fastPeer)) && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9); usleep(10000);
        }
        fbb_test_cleanup($fastPeer, $factoryPeer);
    }
    async_check(!$nativeSupervisor->hasPeer('K1ABC-1') && !$nativeSupervisor->hasPeer($fastPeer), 'native journal helpers are reaped');
} else {
    echo "SKIP: native asynchronous journal checks require CLI PHP, proc functions\n";
}
echo "PASS: FBB asynchronous intent checks\n";
