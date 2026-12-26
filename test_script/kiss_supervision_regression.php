<?php
declare(strict_types=1);
// Requires a disposable WP database. No hardware, socket or external peer.
$root = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$root) throw new RuntimeException('Set CM_FIDO_TEST_WP_ROOT for disposable WordPress.');
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';
cm_fido_axip_load_wordpress($root,'localhost');
require_once dirname(__DIR__).'/worker/class-cm-fido-kiss-mail-poll.php';
function verifyKiss(bool $value, string $description): void {
    if (!$value) throw new RuntimeException($description);
    echo "PASS $description\n";
}
$tmp = sys_get_temp_dir().'/rf-'.bin2hex(random_bytes(10));
mkdir($tmp,0700);
$log = static function(array $event): void {
    if (isset($event['reason'])) echo json_encode($event)."\n";
};
try {
    foreach ([false,true] as $split) {
        $rfFrames = [];
        $rfSend = static function (string $call, string $frame) use (&$rfFrames): bool {
            $rfFrames[] = [$call, $frame];
            return true;
        };
        $rfLink = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 4, '', false, false, '', 240, false,
            1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
        $rf = new CM_FIDO_KISS_Mail_Poll('KO4YAW-7', 'KO4YAW-1', $tmp, $rfLink, $rfSend, $log, 0, "kiss", [$root,"localhost"]);
        $radio = 'K0ABC-2';
        $rfRoutes = [['callsign' => 'K0ABC', 'enabled' => true, 'fbb_blocked' => true, 'request_reverse' => true, 'allow_binary' => true, 'use_b1' => true]];
        $rf->hear($radio, ['KO4YAW-1'], $rfRoutes);
        $rf->tick($rfRoutes, []);
        $remote = static function (int $control, string $text = '') use ($radio): array {
            $raw = cm_fido_ax25_encode_address('KO4YAW-7', false) . cm_fido_ax25_encode_address($radio, true, true)
                . chr($control) . ($text === '' ? '' : "\xF0" . $text);
            return cm_fido_ax25_inspect_frame($raw);
        };
        $rf->handle($remote(0x73), $radio);
        $bid = 'K'.strtoupper(bin2hex(random_bytes(5)));
        $offer = "FA B K0ABC WW TEST $bid 20\r";
        $block = $offer.sprintf("F> %02X\r",-array_sum(unpack('C*',$offer)) & 255);
        $sid = "[BPQ-6.0.26.1-B1FHM$]\r";
        if ($split) {
            $rf->handle($remote(0,$sid),$radio);
            verifyKiss($rf->diagnostics()['spool']['pending']===1,'partial sign-on remains staged');
        }
        $rf->handle($remote($split ? 2 : 0,($split ? '' : $sid)."de K0ABC>\r".$block),$radio);
        $accepted = false;
        for ($i=0;$i<500 && !$accepted;++$i) {
            $rf->tick($rfRoutes,[]);
            $rfLink->tick($rfSend,$log);
            $accepted = str_contains(implode('',array_column($rfFrames,1)),"FS +\r");
            usleep(10000);
        }
        for ($i=0;$i<50 && CM_FIDO_AXIP_Application::busy();++$i) { $rf->tick($rfRoutes,[]); usleep(10000); }
        verifyKiss($accepted,'combined prompt and offer reach supervised receiver');
        verifyKiss($rf->diagnostics()['receiver']===$radio && count(glob($tmp.'/*.json'))===1,
            'parent holds proposal while transfer is incomplete');
        $rf->reset();
        CM_FIDO_AXIP_Application::reap(true);
        $spool = new CM_FIDO_KISS_Spool($tmp,0);
        verifyKiss($spool->move($radio,false)===0 && $spool->status()['pending']===1,
            'interrupted checkpoint survives disconnect and cannot be archived');
        $receiver = new CM_FIDO_AX25_FBB_Receiver('KO4YAW-7',$tmp,fn()=>false,$log,'kiss-pickup:');
        $spool->startup($receiver);
        verifyKiss($spool->status()['pending']===1 && $spool->move($radio,false)===1,
            'startup preserves unresolved bytes and releases abandoned checkpoint');
    }
    require_once dirname(__DIR__).'/worker/class-cm-fido-kiss-policy.php';
    $card = ['host'=>'127.0.0.1','driver'=>'kiss','channel'=>0,'tcpport'=>8001,'portnum'=>7,'enabled'=>1,'listen_only'=>0];
    $policy = ['cards'=>[7=>$card],'packet'=>[],'aprs'=>[]];
    verifyKiss(CM_FIDO_KISS_Policy::restriction($card,$policy,[],[])==='', 'matching card can transmit');
    $policy['cards'][7]['host'] = 'localhost';
    verifyKiss(CM_FIDO_KISS_Policy::restriction($card,$policy,[],[])==='endpoint changed','endpoint change suspends transmission');
    $method = new ReflectionMethod(CM_FIDO_KISS_Port_Settings::class,'renderRecovery');
    $method->setAccessible(true);
    ob_start();
    $method->invoke(null,7,['restriction'=>'<test>','fbb'=>$rf->diagnostics()]);
    $html = ob_get_clean();
    verifyKiss(str_contains($html,'&lt;test&gt;') && str_contains($html,'cm_fido_kiss_recovery')
        && !str_contains($html,$bid),'WordPress recovery form escapes status and omits proposal content');
} finally {
    if (isset($rf)) $rf->reset();
    CM_FIDO_AXIP_Application::reap(true);
    if (isset($radio)) {
        $receiver = new CM_FIDO_AX25_FBB_Receiver('KO4YAW-7',$tmp,fn()=>false,$log,'kiss-pickup:');
        $receiver->onLinkConnected($radio);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($tmp);
}
