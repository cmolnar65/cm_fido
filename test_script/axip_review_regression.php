<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-fbb-recovery-admin.php';

function review_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$peer = fbb_test_peer(15);
$dir = sys_get_temp_dir().'/axip-archive-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$id = gmdate('YmdHis').'-'.bin2hex(random_bytes(8));
$file = "$dir/$id.json";
try {
    file_put_contents($file,'corrupt');
    $archive = static fn()=>CM_FIDO_FBB_Recovery_DB::quarantine($dir,$id,$peer,true);
    review_check(!$archive() && isset(CM_FIDO_FBB_Recovery_DB::frameInventory()[$id]),'orphan stays protected for review');
    $row = CM_FIDO_FBB_Recovery_DB::listRecent(1,0,$peer,'',true)[0];
    review_check(CM_FIDO_FBB_Recovery_DB::resolve($row['record_id'],1,'archive_frame','retain evidence',1),'authorize exact file archive');
    file_put_contents($file,'different');
    review_check(!$archive() && file_get_contents($file)==='different','changed contents require another review');
    file_put_contents($file,'corrupt');
    review_check($archive() && file_get_contents("$dir/.quarantine/$id.json")==='corrupt','worker archives matching bytes privately');
    $rows = CM_FIDO_FBB_Recovery_DB::listRecent(3,0,$peer);
    review_check(count($rows)===3 && CM_FIDO_FBB_Recovery_DB::listRecent(1,1,$peer)[0]===$rows[1]
        && !array_key_exists('payload',$rows[0]),'paginated audit summaries exclude payloads');
    foreach (['FA','FC'] as $format) {
        $proposal = ['bid_key'=>'TEST123','b1_crc'=>true,'format'=>$format,'compressed_size'=>25];
        $bytes = "\x01\x02\x00\x00\xff\x80test";
        $checkpoint = ['peer'=>$peer,'phase'=>'fbb','receiving'=>true,'pending_queue_ids'=>[],
            'current_proposal'=>$proposal,'binary_payload_base64'=>base64_encode($bytes)];
        $key = hash('sha256',serialize($proposal));
        $record = hash('sha256','checkpoint:'.$peer);
        review_check(CM_FIDO_FBB_Recovery_DB::saveCheckpoint($peer,$checkpoint),"$format partial payload saved");
        $matches = array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer),static fn($item)=>$item['record_id']===$record);
        $snapshot = reset($matches);
        review_check($snapshot['restart_eligible'] && CM_FIDO_FBB_Recovery_DB::resolve($record,(int)$snapshot['version'],
            'keep_prefix','Verified interrupted transfer',1),"$format operator retains exact prefix");
        CM_FIDO_FBB_Recovery_DB::acquireOwner($peer);
        try {
            review_check(CM_FIDO_FBB_Recovery_DB::restartPrefix($peer,hash('sha256','other'))===''
                && CM_FIDO_FBB_Recovery_DB::restartPrefix($peer,$key)===$bytes
                && CM_FIDO_FBB_Recovery_DB::restartPrefix($peer,$key,true)===$bytes
                && CM_FIDO_FBB_Recovery_DB::restartPrefix($peer,$key)==='',"$format prefix bound to exact proposal and consumed once");
        } finally {
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
        }
    }
    review_check(!CM_FIDO_Packet_Sysop::dashboardAction('refresh_dns',$peer,0),'anonymous operator denied');
    $claimFrame = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $claimSession = bin2hex(random_bytes(16));
    review_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($peer), 'hold fixture peer while preparing recovery records');
    try {
        review_check(CM_FIDO_FBB_Recovery_DB::claim($peer, $claimSession, $claimFrame)
            && CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $claimSession, 1, [$claimFrame]), 'prepare a blocked claim and send intent');
    } finally {
        CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    }
    $pending = array_values(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer), static fn(array $row): bool =>
        $row['owner_session'] === $claimSession && in_array($row['record_type'], ['claim','intent'], true)));
    $tokens = array_map(static fn(array $row): string => $row['record_id'] . ':' . $row['version'], $pending);
    $plan = CM_FIDO_FBB_Bulk_Recovery_Admin::preview('reprocess', $tokens, 1, $dir);
    review_check(count($plan['jobs']) === 2 && $pending === array_values(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer),
        static fn(array $row): bool => $row['owner_session'] === $claimSession && in_array($row['record_type'], ['claim','intent'], true))),
        'bulk reprocess preview does not change either record');
    $bulkNote = 'Review confirmed the receiver reply and storage did not complete.';
    $applied = CM_FIDO_FBB_Bulk_Recovery_Admin::apply($plan['jobs'], $bulkNote, 1, $dir);
    $rows = array_column(CM_FIDO_FBB_Recovery_DB::listPeer($peer), null, 'record_id');
    review_check(count($applied) === 2 && str_contains($applied[0], 'confirmed_not_sent') && str_contains($applied[1], 'retry_authorized')
        && $rows[$pending[0]['record_id']]['resolution_note'] === $bulkNote && $rows[$pending[1]['record_id']]['resolution_note'] === $bulkNote, 'one note covers both ordered recovery decisions');
    review_check(count(array_filter(CM_FIDO_FBB_Bulk_Recovery_Admin::apply($plan['jobs'], $bulkNote, 1, $dir),
        static fn(string $message): bool => str_contains($message, 'Skipped'))) === 2, 'stale bulk decisions cannot be repeated');
    $summary = CM_FIDO_FBB_Recovery_Admin::summary(['axip'=>['memory'=>8192,'stations'=>[$peer=>[]],
        'receiver'=>['active'=>[$peer=>[]]],'reader_ms'=>$peer]]);
    review_check($summary['memory']===8192.0 && !str_contains(json_encode($summary),$peer),'export contains only approved counters');
    wp_set_current_user(0);
    ob_start();
    CM_FIDO_FBB_Recovery_Admin::render();
    review_check(ob_get_clean()==='','unauthorized dashboard reveals nothing');
    wp_set_current_user(1);
    $_GET['peer']=$peer;
    ob_start();
    CM_FIDO_FBB_Recovery_Admin::render();
    $page=ob_get_clean();
    review_check(str_contains($page,'retain evidence') && str_contains($page,'archive_frame')
        && !str_contains($page,hash('sha256','corrupt')),'admin can review filtered history without raw evidence');
} finally {
    fbb_test_cleanup($peer);
    @unlink($file);
    @unlink("$dir/.quarantine/$id.json");
    @rmdir("$dir/.quarantine");
    rmdir($dir);
}
