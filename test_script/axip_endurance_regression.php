<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function endurance_check(bool $ok,string $name): void
{
    if (!$ok) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

$dir = sys_get_temp_dir() . '/axip-load-' . bin2hex(random_bytes(8));
mkdir($dir,0700);
$peers = [];
$width = min(32,max(8,(int)getenv('CM_FIDO_AXIP_LOAD_PEERS')));
for ($i=0;$i<$width;$i++) $peers[]=fbb_test_peer(15-($i%16));
$usage = cm_fido_axip_spool_usage($dir);
$counts = [];
$blocked = true;
$cycles = min(100000,max(3,(int)getenv('CM_FIDO_AXIP_LOAD_CYCLES')));
$service = new CM_FIDO_AXIP_FBB_Service($wpRoot,'localhost',$dir,'K0BBS',
    static function ($peer,$bytes) use (&$blocked,&$counts,$peers) {
        if ($blocked && $peer===$peers[0]) return false;
        $counts[$peer] = ($counts[$peer] ?? 0)+1;
        return true;
    },
    static function ($id) use ($dir,&$usage) { return cm_fido_axip_finish_spool($dir,$usage,$id,false); },
    static function ($event) {});
$peak=0;
$start=microtime(true);
try {
    for ($round=0;$round<$cycles;$round++) {
        if ($round && $round%10===0) echo "completed_rounds=$round\n";
        $counts = [];
        $blocked = true;
        foreach ($peers as $peer) {
            $service->onLinkConnected($peer);
            foreach (["BBS\r","FF\r"] as $bytes) {
                $id = cm_fido_axip_spool($dir,$usage,['destination'=>'K0BBS','source'=>$peer,
                    'control'=>0,'digipeaters'=>[],'frame'=>$bytes],['callsign'=>$peer],['127.0.0.1',1],'1');
                $service->handleInformation($peer,$bytes,$id,null);
            }
        }
        $deadline = microtime(true)+15;
        while ($service->busy() && microtime(true)<$deadline) {
            $begin = hrtime(true);
            $service->tick();
            $peak = max($peak,hrtime(true)-$begin);
            if ($blocked && count($counts)===$width-1 && min($counts)>=2) {
                if (isset($counts[$peers[0]])) throw new RuntimeException('Unexpected blocked peer send');
                $blocked=false;
            }
            usleep(3000);
        }
        if ($service->busy() || $blocked || count($counts)!==$width || min($counts)!==2 || max($counts)!==2
            || $usage['files'] || $usage['bytes'] || $service->health()['failures']) {
            throw new RuntimeException('Receiver cycle failed at round ' . $round);
        }
    }
    endurance_check($service->health()['starts']===$width*$cycles,'concurrent peers, one backpressured each round, all receivers reaped');
    foreach ($peers as $peer) {
        if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('Owner retained');
        foreach (CM_FIDO_FBB_Recovery_DB::listPeer($peer) as $row) {
            if ($row['record_type']!=='checkpoint' && $row['state']!=='resolved') throw new RuntimeException('Pending record');
        }
    }
    endurance_check(!glob("$dir/*.json"),'all staged records retired without pending sends or claims');
    printf("cycles=%d receivers=%d frames=%d peak_parent_tick_ms=%.3f elapsed_seconds=%.3f\n",
        $cycles,$width*$cycles,2*$width*$cycles,$peak/1e6,microtime(true)-$start);
} finally {
    $service->shutdown();
    fbb_test_cleanup(...$peers);
    foreach (glob("$dir/*.json") ?: [] as $file) unlink($file);
    @rmdir("$dir/.fbb-sessions");
    rmdir($dir);
}
