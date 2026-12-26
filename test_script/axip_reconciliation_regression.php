<?php
declare(strict_types=1);
// Only run against a disposable local WordPress installation.
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function reconcile_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$dir = sys_get_temp_dir() . '/axip-review-' . bin2hex(random_bytes(8));
mkdir($dir,0700);
$usage = cm_fido_axip_spool_usage($dir);
$peers = [];
$sent = [];
$stage = static function (string $peer) use ($dir,&$usage): string {
    return cm_fido_axip_spool($dir,$usage,['destination'=>'K0BBS','source'=>$peer,'digipeaters'=>[],
        'control'=>0,'frame'=>"BBS\r"],['callsign'=>$peer],['127.0.0.1',10093],'10093');
};
$finish = static function (string $id) use ($dir,&$usage): bool {
    return cm_fido_axip_finish_spool($dir,$usage,$id,false);
};
$bid = 'AUTO' . strtoupper(bin2hex(random_bytes(6)));
$bids = CM_FIDO_Packet_Bulletins::bids_table();
$quarantine = CM_FIDO_Packet_Bulletins::quarantine_table();
try {
    $receiver = new CM_FIDO_AX25_FBB_Receiver('K0BBS',$dir,
        static function ($call,$bytes) use (&$sent) { $sent[$call][] = $bytes; return true; },
        static function () {},'',null,true,bin2hex(random_bytes(16)),true);
    foreach (['before','after','corrupt','unknown','partial'] as $index=>$case) {
        $peer = $peers[$case] = fbb_test_peer(15-$index);
        $receiver->onLinkConnected($peer);
        reconcile_check(!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer),'idle link releases ownership ' . $case);
        $id = $ids[$case] = $stage($peer);
        $safe = $receiver->handleInformation($peer,"BBS\r",$id);
        reconcile_check($safe === [$id] && CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer),'fallback claims and checkpoints ' . $case);
        if ($case !== 'partial') reconcile_check($receiver->prepareCleanup($id,$dir),'cleanup proof ' . $case);
        if ($case === 'after') reconcile_check($finish($id),'simulate interrupted completion after unlink');
        if ($case === 'unknown') reconcile_check(CM_FIDO_FBB_Recovery_DB::beginIntent($peer,bin2hex(random_bytes(16)),1,[$id]),'simulate lost receipt');
        if ($case === 'corrupt') file_put_contents("$dir/$id.json", '{}');
        $receiver->disconnectFallback($peer);
    }
    $peer = $peers['before'];
    $row = ['message_type'=>'B','source_map_peer'=>$peer,'source_bbs'=>'TEST','received_at'=>gmdate('Y-m-d H:i:s')];
    reconcile_check($wpdb->insert($bids,$row+['bid_key'=>$bid,'state'=>'receiving','storage_type'=>'incoming',
        'storage_id'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')]) === 1,'interrupted BID created');
    reconcile_check($wpdb->insert($quarantine,$row+['bid'=>$bid,'reason'=>'test','detail'=>'fixture',
        'message_metadata'=>'{}','raw_headers'=>'','raw_message'=>'test']) === 1,'verified storage exists');
    $before = $sent;
    $result = CM_FIDO_FBB_Recovery_DB::reconcile($dir,$finish);
    reconcile_check($result['claims_repaired']===2 && $result['bids_repaired']===1 && $result['corrupt']>=1,
        'both crash windows and existing storage reconciled');
    foreach ($ids as $case=>$id) {
        $safe = in_array($case,['before','after'],true);
        reconcile_check(is_file("$dir/$id.json") !== $safe && !isset(CM_FIDO_FBB_Recovery_DB::frameInventory()[$id]) === $safe,
            'correct spool and claim result ' . $case);
    }
    reconcile_check(CM_FIDO_FBB_Recovery_DB::reconcile($dir,$finish)['claims_repaired']===0 && $sent===$before,
        'repeated recovery is idempotent with no network sends');
    $blocked = false;
    try { $receiver->onLinkConnected($peers['unknown']); } catch (RuntimeException $e) { $blocked = true; }
    reconcile_check($blocked && !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peers['unknown']),'failed fallback startup releases owner');
    $receiver->beginFbbConversation($peer);
    reconcile_check(CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer),'reverse negotiation owns checkpoint');
    $receiver->disconnectFallback($peer);
    $refusing = new CM_FIDO_AX25_FBB_Receiver('K0BBS',$dir,static fn()=>false,static function () {},
        '',null,true,bin2hex(random_bytes(16)),true);
    $refusedId = $stage($peer);
    $stopped = false;
    try { $refusing->handleInformation($peer,"BBS\r",$refusedId); }
    catch (RuntimeException $error) { $stopped = true; }
    reconcile_check($stopped && !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)
        && isset(CM_FIDO_FBB_Recovery_DB::frameInventory()[$refusedId]) && file_exists("$dir/$refusedId.json"),
        'fallback queue refusal retains staged data and releases ownership');
    $quota = ['files'=>CM_FIDO_AXIP_MAX_QUEUED_FILES,'bytes'=>0];
    $sparse = "$dir/quota.json";
    $fp = fopen($sparse,'wb');
    ftruncate($fp,CM_FIDO_AXIP_MAX_QUEUED_BYTES);
    fclose($fp);
    $refused = false;
    try {
        cm_fido_axip_spool($dir,$quota,['destination'=>'K0BBS','source'=>$peer,'control'=>0,
            'digipeaters'=>[],'frame'=>'test'],['callsign'=>$peer],['127.0.0.1',1],'1');
    } catch (RuntimeException $error) { $refused = true; }
    reconcile_check($refused && filesize($sparse)===CM_FIDO_AXIP_MAX_QUEUED_BYTES,'full spool refuses input without eviction');
    reconcile_check(!cm_fido_axip_atomic_write("$dir/missing/record",'data'),'failed staging never reports success');
    reconcile_check(!cm_fido_axip_atomic_write($dir,'data') && is_dir($dir),'failed rename preserves destination');
} finally {
    foreach ($peers as $peer) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    fbb_test_cleanup(...array_values($peers));
    $wpdb->delete($bids,['bid_key'=>$bid]);
    $wpdb->delete($quarantine,['bid'=>$bid]);
    foreach (glob("$dir/*") ?: [] as $path) if (is_file($path)) unlink($path);
    @rmdir("$dir/.fbb-sessions");
    rmdir($dir);
}
