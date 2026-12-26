<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-parent-dispatch.php';
if (PHP_SAPI !== 'cli' || $argc !== 4) exit(2);
$directory = $argv[1]; $session = $argv[2]; $mode = $argv[3];
try {
    $store = new CM_FIDO_FBB_File_Send_Intent_Store($directory);
    $dispatch = new CM_FIDO_FBB_Parent_Dispatch('K1ABC-1', $session,
        static function () use ($directory, $mode): bool {
            if ($mode === 'after') file_put_contents($directory . '/send-callback-reached', 'yes');
            if ($mode === 'success') return true;
            if (function_exists('posix_kill')) posix_kill(getmypid(), 9);
            exit(77);
        }, $store);
    $id = '20261226010000-0000000000000001';
    $dispatch->register($id);
    $dispatch->accept(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'seq'=>1,
        'type'=>'send_application','payload'=>'private fixture message']);
    $dispatch->pump();
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, "fixture failed\n");
    exit(1);
}
