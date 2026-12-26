<?php
declare(strict_types=1);

require __DIR__.'/fixtures/fbb_test_database.php';

function bulk_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

$root = sys_get_temp_dir().'/bulk-'.bin2hex(random_bytes(8));
mkdir($root,0700);
$peer = fbb_test_peer(15);
$actor = 1;
$preview = new ReflectionMethod(CM_FIDO_AXIP_Bulk::class, 'preview');
$apply = new ReflectionMethod(CM_FIDO_AXIP_Bulk::class, 'apply');
if (PHP_VERSION_ID < 80100) {
    $preview->setAccessible(true);
    $apply->setAccessible(true);
}
$id = static fn(int $n): string => '20250101000000-'.sprintf('%016x',$n);
$write = static function (int $n, string $payload) use ($peer,$root,$id): void {
    $raw = cm_fido_ax25_encode_address('K0ABC-7',false,true).cm_fido_ax25_encode_address($peer,true).$payload;
    $frame = cm_fido_ax25_inspect_frame($raw);
    unset($frame['frame']);
    file_put_contents("$root/".$id($n).'.json',json_encode($frame + [
        'peer_callsign'=>$peer, 'frame_base64'=>base64_encode($raw), 'received_at'=>gmdate('c',time()-90000)
    ],JSON_THROW_ON_ERROR));
};
$tickets = [];
$scan = static function (array $filters=[]) use ($preview,$root,$actor,&$tickets): array {
    $input = $filters + ['days'=>'1','scope'=>'all','operation'=>'archive'];
    $summary = ['scanned'=>0,'review'=>0,'protected'=>0,'excluded'=>0,'matched'=>0,'tickets'=>[]];
    do {
        $page = $preview->invoke(null,$root,$actor,$input);
        foreach (['scanned','review','protected','excluded'] as $key) $summary[$key] += $page[$key];
        $summary['matched'] += array_sum($page['counts']);
        $summary['tickets'] = array_merge($summary['tickets'],$page['tickets']);
        $tickets = array_merge($tickets,$page['tickets']);
        $input['cursor'] = $page['next'];
    } while ($input['cursor'] !== '');
    return $summary;
};
$move = static function (array $batch) use ($root,$apply,$actor): int {
    $moved = 0;
    foreach ($batch as $ticket) {
        $result = $apply->invoke(null,$root,$actor,$ticket);
        $moved += $result['moved'];
    }
    return $moved;
};
try {
    for ($n=1;$n<=1400;++$n) $write($n,$n%2 ? "\x3f" : "\x00\xf0Welcome to TEST\r");
    $write(1401,"\x00\xf0FA B TEST WW AREA BID01 10\r");
    file_put_contents("$root/".$id(1402).'.json','broken');
    $one = ['scope'=>'selected','selected'=>[$id(1),$id(2)],'kind'=>'SABM'];
    bulk_check($scan($one + ['days'=>2])['matched']===0 && $scan($one + ['peer'=>'N0XYZ'])['matched']===0,
        'age and MAP filters respected');
    $selection = $scan($one);
    bulk_check($selection['matched']===1 && $selection['excluded']===1,'selected scope and type filter');
    $lock = CM_FIDO_AXIP_Inventory::lock($root,true);
    try {
        $move($selection['tickets']);
        throw new LogicException('Worker lock bypassed');
    } catch (RuntimeException $error) {
        bulk_check(is_file("$root/".$id(1).'.json'),'worker lock prevents bulk moves');
    } finally {
        fclose($lock);
    }
    $all = $scan(['peer'=>strtolower($peer)]);
    bulk_check($all['matched']===1400 && $all['scanned']===1402 && $all['protected']===1 && $all['review']===1
        && !is_dir("$root/.quarantine"),'read-only preview across 28 pages excludes mail and invalid frames');
    $ticket = $all['tickets'][0];
    try {
        $apply->invoke(null,$root,2,$ticket);
        throw new LogicException('Wrong operator accepted');
    } catch (InvalidArgumentException $error) {
        bulk_check(true,'batch belongs to the previewing administrator');
    }
    $write(1,"\x00\xf0Welcome to CHANGED\r");
    $write(1403,"\x3f");
    bulk_check($move($all['tickets'])===1399 && is_file("$root/".$id(1).'.json') && is_file("$root/".$id(1403).'.json'),
        'changed and newly arrived files stay pending');
    try {
        $apply->invoke(null,$root,$actor,$ticket);
        throw new LogicException('Batch accepted twice');
    } catch (InvalidArgumentException $error) {
        bulk_check(true,'completed batch cannot be reused');
    }
    $archive = $scan(['operation'=>'restore','days'=>'0']);
    bulk_check($move($archive['tickets'])===1399 && !glob("$root/.quarantine/*.json"),'restore across all archive pages');
    bulk_check($scan()['matched']===2,'restored evidence cannot be bulk archived again');
    global $wpdb;
    $audits = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE peer=%s AND record_type='audit' AND resolved_by=%d",
        CM_FIDO_FBB_Recovery_DB::table(),$peer,$actor));
    bulk_check((int)$audits===2798,'one actor audit per successful move');
} finally {
    foreach ($tickets as $ticket) delete_transient("cm_axip_{$actor}_$ticket");
    fbb_test_cleanup($peer);
    foreach (["$root/.quarantine",$root] as $dir) {
        foreach (glob("$dir/*.json") ?: [] as $path) unlink($path);
        if (is_dir($dir)) rmdir($dir);
    }
}
