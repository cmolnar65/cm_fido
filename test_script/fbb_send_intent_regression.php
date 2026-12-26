<?php
declare(strict_types=1);
require_once __DIR__ . '/../worker/class-cm-fido-fbb-parent-dispatch.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-receiver-coordinator.php';

function intent_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function intent_throws(callable $callback, string $label): void
{
    try { $callback(); } catch (Throwable $e) { intent_check(true, $label); return; }
    intent_check(false, $label);
}
final class FakeIntentStore implements CM_FIDO_FBB_Send_Intent_Store
{
    public array $records = [];
    public bool $fail = false;
    public function begin(string $peer, string $session, int $sequence, array $outstanding): void
    {
        if ($this->fail) throw new RuntimeException('write failure');
        $this->records[] = [$peer, $session, $sequence, $outstanding];
    }
}
$id = '20261226010000-0000000000000001';
$session = str_repeat('a', 32);
$store = new FakeIntentStore();
$available = false; $calls = 0;
$dispatch = new CM_FIDO_FBB_Parent_Dispatch('K1ABC-1', $session, static function () use (&$available, &$calls, $store): bool {
    ++$calls;
    if (count($store->records) !== 1) throw new RuntimeException('send before intent');
    return $available;
}, $store);
$dispatch->register($id);
$dispatch->accept(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'seq'=>1,
    'type'=>'send_application','payload'=>'private message','_intent_recorded'=>true]);
$dispatch->accept(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'seq'=>2,
    'type'=>'frame_durable','payload'=>json_encode([$id])]);
intent_check($dispatch->pump() === 0 && $calls === 1 && count($store->records) === 1, 'intent is recorded before blocked send');
intent_check($store->records[0] === ['K1ABC-1', $session, 1, [$id]], 'intent identifies peer, session, sequence and outstanding frame');
$dispatch->pump();
intent_check($calls === 2 && count($store->records) === 1, 'blocked send retry does not duplicate the intent');
$available = true;
intent_check($dispatch->pump() === 2 && $dispatch->readyForCleanup() === [$id], 'accepted send precedes child durable report');
intent_check(count($store->records) === 1, 'queue acceptance does not erase the intent');
$failure = new FakeIntentStore(); $failure->fail = true; $sent = false;
$broken = new CM_FIDO_FBB_Parent_Dispatch('K2ABC-2', $session, static function () use (&$sent): bool { $sent = true; return true; }, $failure);
$broken->register($id);
$broken->accept(['event'=>'message','peer'=>'K2ABC-2','session'=>$session,'seq'=>1,'type'=>'send_application','payload'=>'x']);
intent_throws(static fn() => $broken->pump(), 'intent write failure stops the channel');
intent_check(!$sent && $broken->outstanding() === [$id], 'failed intent prevents send and preserves staged frame');
$unknown = new FakeIntentStore();
$crash = new CM_FIDO_FBB_Parent_Dispatch('K3ABC-3', $session, static function (): bool { throw new RuntimeException('uncertain'); }, $unknown);
$crash->register($id);
$crash->accept(['event'=>'message','peer'=>'K3ABC-3','session'=>$session,'seq'=>1,'type'=>'send_application','payload'=>'x']);
intent_throws(static fn() => $crash->pump(), 'unknown send outcome stops the channel');
intent_check(count($unknown->records) === 1 && $crash->outstanding() === [$id], 'unknown outcome retains intent and staged frame');

final class IntentFakeChild implements CM_FIDO_FBB_Child_Transport
{
    public string $input = '';
    public function read(int $limit): string|false { $data = substr($this->input, 0, $limit); $this->input = substr($this->input, strlen($data)); return $data; }
    public function write(string $bytes): int|false { return strlen($bytes); }
    public function outputEof(): bool { return false; }
    public function status(): array { return ['running'=>true,'exit_code'=>null,'signal'=>null]; }
    public function closeInput(): void {}
    public function closeOutput(): void {}
    public function signal(int $signal): bool { return true; }
    public function reap(): void {}
}
$child = new IntentFakeChild();
$supervisor = new CM_FIDO_FBB_Child_Supervisor(static fn() => $child, static fn() => str_repeat('c', 24));
$coordinatorStore = new FakeIntentStore(); $coordinatorSends = [];
$coordinator = new CM_FIDO_FBB_Receiver_Coordinator($supervisor, static function ($peer, $bytes) use (&$coordinatorSends): bool {
    $coordinatorSends[] = [$peer, $bytes]; return true;
}, $coordinatorStore);
$childSession = $coordinator->start('K4ABC-4');
$coordinator->submit('K4ABC-4', $id, 'input');
$codec = new CM_FIDO_FBB_IPC_Codec('K4ABC-4', $childSession);
$child->input = $codec->encode('send_application', 'response') . $codec->encode('frame_durable', json_encode([$id]));
$coordinator->tick(1.0);
intent_check($coordinatorSends === [['K4ABC-4', 'response']] && count($coordinatorStore->records) === 1
    && $coordinator->status('K4ABC-4')['outstanding'] === [$id], 'coordinator records send intent and retains its frame');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_close') && function_exists('fsync')) {
    $directory = sys_get_temp_dir() . '/fbb-send-intent-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700, true)) throw new RuntimeException('Cannot create intent fixture directory');
    try {
        $native = new CM_FIDO_FBB_File_Send_Intent_Store($directory);
        $native->begin('K1ABC-1', $session, 5, [$id]);
        $reopened = new CM_FIDO_FBB_File_Send_Intent_Store($directory);
        $records = $reopened->inspect('K1ABC-1');
        intent_check(count($records) === 1 && $records[0]['valid'] && $records[0]['state'] === 'uncertain'
            && $records[0]['outstanding'] === [$id], 'synced intent survives reopening and remains uncertain');
        intent_throws(static fn() => $reopened->begin('K1ABC-1', $session, 5, [$id]), 'duplicate intent cannot overwrite a record');
        intent_throws(static fn() => $reopened->begin('K1ABC-1', str_repeat('b', 32), 1, [$id]), 'earlier session blocks new sends to the same peer');
        $reopened->begin('K1ABC', str_repeat('b', 32), 1, [$id]);
        intent_check(count($reopened->inspect('K1ABC')) === 1 && count($reopened->inspect('K1ABC-1')) === 1,
            'peer and SSID records remain independent');
        $partial = $directory . '/fbb-K1ABC-1--' . $session . '-0000000006.json';
        file_put_contents($partial, '{"v":');
        $records = $reopened->inspect('K1ABC-1');
        intent_check(count($records) === 2 && !$records[1]['valid'] && $records[1]['state'] === 'uncertain', 'partial record remains an uncertain recovery blocker');
        $reopened->resolve('K1ABC-1', $session, 5);
        $reopened->resolve('K1ABC-1', $session, 6);
        foreach (['before','after','success'] as $i => $mode) {
            $childSession = str_repeat((string) ($i + 1), 32);
            $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fbb_send_intent_crash_child.php', $directory, $childSession, $mode],
                [0=>['file','/dev/null','r'], 1=>['file','/dev/null','a'], 2=>['file','/dev/null','a']], $pipes);
            if (!is_resource($process)) throw new RuntimeException('Cannot start intent crash fixture');
            $exit = proc_close($process);
            $records = $reopened->inspect('K1ABC-1');
            intent_check(($mode === 'success' ? $exit === 0 : $exit !== 0)
                && count($records) === 1 && $records[0]['valid'] && $records[0]['state'] === 'uncertain'
                && $records[0]['outstanding'] === [$id], 'native ' . $mode . ' outcome retains a synced uncertain intent');
            intent_throws(static fn() => $reopened->begin('K1ABC-1', str_repeat('e', 32), 1, [$id]),
                'native ' . $mode . ' outcome blocks a replacement session');
            $contents = (string) file_get_contents($directory . '/fbb-K1ABC-1--' . $childSession . '-0000000001.json');
            intent_check(!str_contains($contents, 'private fixture message'), 'native ' . $mode . ' intent omits message payload');
            $reopened->resolve('K1ABC-1', $childSession, 1);
        }
        intent_check(is_file($directory . '/send-callback-reached'), 'native crash fixture reached the send callback');
    } finally {
        foreach ((array) glob($directory . '/*') as $file) @unlink($file);
        foreach ((array) glob($directory . '/.fbb-*.lock') as $file) @unlink($file);
        @rmdir($directory);
    }
} else {
    echo "SKIP: native send-intent checks require CLI PHP, proc functions and fsync\n";
}
echo "PASS: FBB send-intent checks\n";
