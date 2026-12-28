<?php
declare(strict_types=1);
require __DIR__.'/fixtures/fbb_test_database.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-fbb-encoder.php';

function maintenance_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo "PASS $label\n";
}
$root=sys_get_temp_dir().'/maintenance-'.bin2hex(random_bytes(8));
mkdir($root,0700);
$peer=fbb_test_peer(15);
$bid='T'.strtoupper(bin2hex(random_bytes(5)));
$old=get_option('cm_fido_packet_mail_config',null);
$local='K0ABC-7';
// Restoration history is keyed by frame ID, even across different peers.
$run=bin2hex(random_bytes(6));
$write=static function(int $n,string $data,int $sequence=0) use ($root,$peer,$local,$run) {
    $time=1700000000+$n;
    $id=gmdate('YmdHis',$time).'-'.$run.sprintf('%04x',$n);
    $raw=cm_fido_ax25_encode_address($local,false,true).cm_fido_ax25_encode_address($peer,true)
        .($sequence<0 ? "\x3f" : chr($sequence<<1)."\xf0".$data);
    $record=cm_fido_ax25_inspect_frame($raw);
    unset($record['frame']);
    file_put_contents("$root/$id.json",json_encode($record+['frame_base64'=>base64_encode($raw),
        'peer_callsign'=>$peer,'received_at'=>gmdate('c',$time)],JSON_THROW_ON_ERROR));
    return $id;
};
try {
    update_option('cm_fido_packet_mail_config',['bbs_appl_call'=>$local]);
    $q=new CM_FIDO_AXIP_Maintenance($root);
    $sid=$write(1,"[BPQ-1.0-B1FHIM$]\r>\r");
    $mixed=$write(200,"Welcome to TEST\radditional fragment\r");
    $bad=$write(400,"[BPQ-1.0-B1FHIM$]\r>\rFA B ME WW ALL ABC 10\r");
    $banner=$write(600,"Welcome to TEST\r");
    $j=$q->start(1,'archive',['peer'=>$peer,'min'=>'1']);
    $j=$q->tick();
    maintenance_check($j['total']===2 && $j['scanned']===4 && count(glob("$root/*.json"))===4,'preview preserves mixed text, proposals and SSID');
    $q->command(1,$j['id'],'approve');
    $owner=CM_FIDO_AXIP_Inventory::lock($root);
    maintenance_check($q->tick()['state']==='waiting' && $q->tick($owner,true)['done']===0,'busy parent defers and excludes external writer');
    file_put_contents("$root/$banner.json","\n",FILE_APPEND);
    $usage=['files'=>4,'bytes'=>array_sum(array_map('filesize',glob("$root/*.json")))];
    $result=(new CM_FIDO_AXIP_Maintenance($root))->tick($owner,false,$usage);
    maintenance_check($result['done']===1 && $result['skipped']===1 && $usage['files']===3
        && is_file("$root/.quarantine/$sid.json"),'restart resumes approved manifest and skips changed digest');
    // Simulate a process exit after the database commit and before the progress update.
    $interrupted=$result;
    $interrupted['state']='approved';
    $interrupted['done']=$interrupted['skipped']=$interrupted['in_flight']=0;
    file_put_contents("$root/.maintenance/current",json_encode($interrupted));
    $restarted=$q->tick($owner,false,$usage);
    maintenance_check($restarted['done']===1 && $usage['files']===3,'commit recovered from audit without double counting');
    $q->start(1,'restore',[],'idle',$j['id']);
    $j=$q->tick();
    $q->command(1,$j['id'],'approve');
    maintenance_check($q->tick($owner,false,$usage)['done']===1 && $usage['files']===4,'rollback only restores moved files');
    fclose($owner);
    $j=$q->start(1,'archive');
    maintenance_check($q->tick()['total']===1,'restored evidence excluded from new jobs');
    $q->command(1,$j['id'],'cancel');
    maintenance_check($q->tick()['state']==='cancelled','cancellation survives restart');
    $body="Historical fixture\r";
    $offer="FA P K0XYZ WW TEST $bid ".strlen($body)."\r";
    $offer.=sprintf("F> %02X\r",(-array_sum(unpack('C*',$offer)))&255);
    $payload=(new CM_FIDO_FBB_Encoder())->encode($body,true,true);
    $title="Subject\0"."000000\0";
    $wire="\x01".chr(strlen($title)).$title."\x02".chr(strlen($payload)).$payload."\x04".chr((-array_sum(unpack('C*',$payload)))&255);
    $session=$write(900,'',-1);
    $write(901,$offer);
    $write(902,$wire,2);
    $scan=static fn()=>CM_FIDO_AXIP_History::scan($root)[$session];
    maintenance_check($scan()['decision']==='protected','sequence gap protected');
    $write(902,$wire."x",1);
    maintenance_check($scan()['decision']==='protected','trailing bytes protected');
    $write(902,$wire,1);
    maintenance_check($scan()['decision']==='recover','validated B1 session recoverable');
    $q->start(1,'recover',['session'=>$session]);
    $j=$q->tick();
    $q->command(1,$j['id'],'approve');
    $owner=CM_FIDO_AXIP_Inventory::lock($root);
    maintenance_check($q->tick($owner)['done']===0 && $q->tick()['state']==='waiting','mail import requires stopped worker');
    fclose($owner);
    $j=$q->tick();
    maintenance_check($j['done']===1 && $scan()['reason']==='stored duplicate' && count(glob("$root/*.json"))===7,
        'offline storage preserves originals and confirms exact duplicate');
    $wpdb->update(CM_FIDO_Packet_Bulletins::deferred_table(),['state'=>'delivered_local'],['bid_key'=>$bid]);
    maintenance_check($scan()['reason']==='delivered duplicate','delivery requires matching stored message');
    $wpdb->update(CM_FIDO_Packet_Bulletins::deferred_table(),['to_field'=>'WRONG'],['bid_key'=>$bid]);
    maintenance_check($scan()['reason']==='storage conflict','destination mismatch protected');
    $wpdb->update(CM_FIDO_Packet_Bulletins::deferred_table(),['to_field'=>'TEST','raw_message'=>'wrong'],['bid_key'=>$bid]);
    maintenance_check($scan()['reason']==='storage conflict','content mismatch protected');
    $mid='M'.strtoupper(bin2hex(random_bytes(5)));
    $envelope="MID: $mid\r\nType: Private\r\nFrom: K0XYZ\r\nTo: TEST\r\nSubject: Test\r\nBody: 5\r\n\r\nhello";
    $data=(new CM_FIDO_FBB_Encoder())->encode($envelope,true,true);
    $fc="FC EM $mid ".strlen($envelope).' '.strlen($data)." 0\r";
    $fc.=sprintf("F> %02X\r",(-array_sum(unpack('C*',$fc)))&255);
    $binary="\x01".chr(strlen($title)).$title."\x02".chr(strlen($data)).$data."\x04".chr((-array_sum(unpack('C*',$data)))&255);
    $b2=$write(1200,'',-1);
    $write(1201,$fc);
    $write(1202,$binary,1);
    maintenance_check(CM_FIDO_AXIP_History::scan($root)[$b2]['decision']==='recover','validated B2 envelope');
    $another=$write(1500,'',-1);
    $write(1501,$fc);
    $write(1502,$binary,1);
    $history=CM_FIDO_AXIP_History::scan($root);
    maintenance_check($history[$b2]['decision']==='protected' && $history[$another]['decision']==='protected','competing BID offers protected');
    $q->start(1,'archive');
    $j=$q->tick();
    $q->command(1,$j['id'],'approve');
    $path="$root/.maintenance/current";
    $state=$q->status();
    $state['expires']=time()-1;
    file_put_contents($path,json_encode($state));
    maintenance_check($q->tick()['state']==='expired' && is_file("$root/$banner.json"),'watchdog expires abandoned job without changes');

    $deleteFiles = [$write(2000, "Welcome to TEST\r"), $write(2200, "Welcome to TEST\r")];
    foreach ($deleteFiles as $file) {
        maintenance_check(CM_FIDO_AXIP_Inventory::move($root, $file, hash_file('sha256', "$root/$file.json"), false, 1),
            'prepare an archived file for bulk deletion');
    }
    [$remove, $changed] = $deleteFiles;
    $digest = hash_file('sha256', "$root/.quarantine/$remove.json");
    $q->start(1, 'delete');
    $delete = $q->tick();
    maintenance_check($delete['mode'] === 'idle' && $delete['total'] === 2 && is_file("$root/.quarantine/$remove.json"),
        'delete previews the entire eligible archive without removing files');
    try {
        $q->command(1, $delete['id'], 'approve');
        $refused = false;
    } catch (RuntimeException $error) { $refused = true; }
    maintenance_check($refused && $q->status()['state'] === 'preview', 'delete requires explicit confirmation');
    $q->command(1, $delete['id'], 'approve', true);
    $owner = CM_FIDO_AXIP_Inventory::lock($root);
    maintenance_check($q->tick()['state'] === 'waiting' && $q->tick($owner, true)['done'] === 0,
        'archive deletion waits for the spool owner to become idle');
    file_put_contents("$root/.quarantine/$changed.json", "\n", FILE_APPEND);
    $beforeUsage = $usage;
    $finished = $q->tick($owner, false, $usage);
    if ($finished['state'] !== 'complete') $finished = $q->tick($owner, false, $usage);
    fclose($owner);
    maintenance_check($finished['done'] === 1 && $finished['skipped'] === 1 && is_file("$root/.quarantine/$changed.json")
        && $usage === $beforeUsage && is_file("$root/$banner.json")
        && CM_FIDO_AXIP_Inventory::auditedDeletion($root, $remove, $digest, $delete['id']),
        'delete removes only unchanged archived bytes and retains the authorization audit');
} finally {
    foreach ([CM_FIDO_Packet_Bulletins::deferred_table(),CM_FIDO_Packet_Bulletins::events_table(),CM_FIDO_Packet_Bulletins::bids_table()] as $table)
        $wpdb->delete($table,['bid_key'=>$bid]);
    if ($old===null) delete_option('cm_fido_packet_mail_config');
    else update_option('cm_fido_packet_mail_config',$old);
    fbb_test_cleanup($peer);
    foreach (['/.maintenance','/.quarantine',''] as $sub) {
        foreach (glob($root.$sub.'/*') ?: [] as $file) unlink($file);
        if (is_dir($root.$sub)) rmdir($root.$sub);
    }
}
