<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/worker/class-cm-fido-ax25-kiss-window.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-kiss-spool.php';

function rfCheck(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
function rfWindow(): CM_FIDO_AX25_KISS_Window {
    return new CM_FIDO_AX25_KISS_Window(6,80,10,3,5);
}
function rfResponse($window,int $control,float $time): bool {
    return $window->receive(str_repeat("\0",13)."\x81".chr($control),$time,fn()=>null);
}
$tx = [];
$send = static function ($control,$bytes) use (&$tx): bool {
    $tx[] = [$control,$bytes];
    return true;
};
$window = rfWindow();
rfResponse($window,5,0);
rfResponse($window,1,9.8);
$window->queue('DATA');
$window->tick(9.9,$send);
$window->tick(10.01,$send);
rfCheck(count($tx)===1,'RR clears stale RNR timer');
foreach ([0x4d=>3,0x5d=>1] as $control=>$expected) {
    $window = rfWindow();
    $tx = [];
    $window->queue(str_repeat('a',240));
    $window->tick(0,$send);
    rfResponse($window,$control,1);
    $window->tick(1,$send);
    rfCheck($window->pending()===$expected && count($tx)===4 && ($tx[3][0]&14)===4,
        "SREJ control $control retransmits only N(S)=2 and leaves $expected pending");
}
$window = rfWindow();
$data = random_bytes(1048576);
rfCheck($window->queue($data) && !$window->queue(str_repeat('x',2097153)), 'bounded large write admission');
$sent = '';
$seq = 0;
$window->tick(0,fn()=>false);
for ($i=1;$i<=3000 && !$window->drained();++$i) {
    $tx = [];
    $window->tick($i,$send);
    if (!$tx || count($tx)>6) throw new RuntimeException('Invalid transmit window');
    foreach ($tx as [$control,$bytes]) {
        if ((($control>>1)&7)!==$seq || strlen($bytes)>81) throw new RuntimeException('Sequence or PACLEN');
        $sent .= substr($bytes,1);
        $seq = ($seq+1)&7;
    }
    if (!rfResponse($window,($seq<<5)|1,$i+.1)) throw new RuntimeException('ACK refused');
}
rfCheck($window->drained() && $sent===$data && $window->diagnostics()['acked']===13108,
    '1 MiB delivered byte-for-byte across modulo-8 wraps after refusal');
$dir = sys_get_temp_dir().'/kiss-spool-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $peer = 'KO4YAW-15';
    $spool = new CM_FIDO_KISS_Spool($dir,7);
    $id = $spool->stage($peer,'FF',"reverse_receive");
    $spool->retire('KO4YAW',$id);
    rfCheck($spool->status()['pending']===1 && !$spool->move($peer,false),'active ownership and SSID isolation');
    $original = file_get_contents("$dir/$id.json");
    file_put_contents("$dir/$id.json",$original."\n");
    $spool->scan();
    try {
        $spool->retire($peer,$id);
        throw new LogicException('Changed record retired');
    } catch (RuntimeException $error) {
        rfCheck(is_file("$dir/$id.json"),'rescan cannot transfer a receipt to a changed record');
    }
    file_put_contents("$dir/$id.json",$original);
    $spool->begin($peer);
    $spool->retire($peer,$id);
    $spool->end($peer);
    copy("$dir/$id.json","$dir/20250101000000-0000000000000000.json");
    file_put_contents("$dir/invalid.json",'broken');
    $spool = new CM_FIDO_KISS_Spool($dir,7);
    rfCheck($spool->status()['peers'][$peer]['duplicate']===1,'startup identifies exact sequenced copies');
    rfCheck($spool->move($peer,false)===2 && $spool->status()['pending']===1 &&
        $spool->move($peer,true)===2 && is_file("$dir/invalid.json"),'archive and restore preserve unknown records');
    for ($i=0;$i<9997;++$i) touch(sprintf('%s/20250102000000-%016x.json',$dir,$i));
    $spool->scan();
    try {
        $spool->stage($peer,'X','full');
        throw new LogicException('Full spool accepted another frame');
    } catch (RuntimeException $error) {
        rfCheck($spool->status()['pending']===10000,'10,000-file limit includes unclassified records');
    }
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
