<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';

function outbound_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

global $wpdb;
if (($argv[1] ?? '') === '--attempt') {
    [,,$peer,$id,$boundary] = $argv;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND route_peer=%s',
        CM_FIDO_Packet_Bulletins::outgoing_table(),$id,$peer));
    $attempt = CM_FIDO_AXIP_Outbound::reserve($peer,$row);
    if (!$attempt) exit(2);
    $state = 'offered';
    foreach (['payload','queued','link_ack'] as $next) {
        if ($state === $boundary) break;
        if (!$attempt->advance($state,$next)) exit(3);
        $state = $next;
    }
    echo $state . "\n";
    fflush(STDOUT);
    sleep(30);
    exit;
}
$peer = fbb_test_peer(15);
$restartPeer = fbb_test_peer(7);
$pollPeer = fbb_test_peer(8);
$out = CM_FIDO_Packet_Bulletins::outgoing_table();
$deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
$ids = [];
try {
    foreach (['P','B','T'] as $type) {
        $bid = strtoupper(bin2hex(random_bytes(5)));
        $now = gmdate('Y-m-d H:i:s');
        $row = ['bid_key'=>$bid,'message_type'=>$type,'from_user_id'=>0,'route_lines'=>'','raw_headers'=>'',
            'raw_message'=>'test','route_peer'=>$peer,'route_target'=>'TEST','state'=>'ready_route',
            'last_error'=>'','created_at'=>$now,'updated_at'=>$now];
        outbound_check($wpdb->insert($out,$row) === 1,"$type isolated outbox");
        $ids[] = $row['id'] = (int)$wpdb->insert_id;
        if ($type === 'B') {
            $row['delivery_peer'] = $peer;
            outbound_check($wpdb->insert($deliveries,['outgoing_id'=>$row['id'],'route_peer'=>$peer,
                'state'=>'ready_route','updated_at'=>$now]) === 1,'per-partner bulletin delivery');
        }
        $attempt = CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row);
        outbound_check($attempt && !CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row),"$type exclusive reservation");
        if ($type==='B') {
            $attempt->release();
            $journal=CM_FIDO_FBB_Recovery_DB::table();
            $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE peer=%s AND frame_id=%s",$journal,$peer,$bid),ARRAY_A);
            $target=json_decode($old['payload'],true);
            unset($target['transport']);
            $wpdb->update($journal,['payload'=>json_encode($target),'updated_at'=>gmdate('Y-m-d H:i:s',time()-600)],['record_id'=>$old['record_id']]);
            outbound_check(!CM_FIDO_AXIP_Outbound::recoverOffers() && !CM_FIDO_AXIP_Outbound::recoverOffers([$peer=>'K0BAD']),
                'legacy bulletin requires explicit matching MAP');
            $released=CM_FIDO_AXIP_Outbound::recoverOffers([$peer=>$peer]);
            $attempt=CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row);
            outbound_check($attempt && ($released[0]['bid'] ?? '')===$bid,'legacy bulletin delivery token released for its partner');
        }
        outbound_check($attempt->advance('offered','payload') && $attempt->advance('payload','queued')
            && $attempt->advance('queued','link_ack'),"$type local queue and link ACK recorded");
        $item = CM_FIDO_FBB_Recovery_DB::listRecent(1,0,$peer,$bid,true)[0];
        $review = static fn($choice) => CM_FIDO_FBB_Recovery_DB::resolve($item['record_id'],(int)$item['version'],$choice,'fixture',1);
        outbound_check($item['state'] === 'link_ack' && !$review('retry_authorized'),"$type no live override");
        $attempt->release();
        outbound_check(!CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row),"$type interrupted transfer cannot be offered again");
        outbound_check($review('retry_authorized') && !$review('confirmed_delivered'),"$type explicit retry and stale review rejected");
        $attempt = CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row);
        outbound_check($attempt && $attempt->finish('sent','remote_duplicate') && !CM_FIDO_AXIP_Outbound::reserve($peer,(object)$row),
            "$type duplicate closes only this delivery");
    }
    foreach (['B1','B2','lost','refused','lock_loss','db_failure'] as $case) {
        $bid = strtoupper(bin2hex(random_bytes(5)));
        $row = ['bid_key'=>$bid,'message_type'=>'P','from_user_id'=>0,'route_lines'=>'','raw_headers'=>'',
            'raw_message'=>"MID: $bid\r\nTO: TEST\r\nBODY: 4\r\n\r\ntest",'route_peer'=>$peer,'route_target'=>'TEST',
            'from_callsign'=>'K0BBS','to_callsign'=>'TEST','subject'=>'test','area_tag'=>'SYSTEM-NONDELIVERY',
            'state'=>'ready_route','last_error'=>'','created_at'=>$now,'updated_at'=>$now];
        if ($wpdb->insert($out,$row)!==1) throw new RuntimeException('fixture insert failed');
        $ids[] = $id = $row['id'] = (int)$wpdb->insert_id;
        $writes = [];
        $forwarder = new CM_FIDO_AX25_FBB_Forwarder('K0BBS',static function ($peer,$bytes) use (&$writes,$case) {
            if ($case==='refused' && $bytes[0]==="\x01") return false;
            $writes[]=$bytes;
            return true;
        },static function () {},journal:true);
        $sessions = new ReflectionProperty($forwarder,'sessions');
        if (PHP_VERSION_ID < 80100) $sessions->setAccessible(true);
        $sessions->setValue($forwarder,[$peer=>['phase'=>'waiting_prompt','message'=>(object)$row,'remote_sid'=>'',
            'partner'=>['allow_binary'=>true,'use_b1'=>true,'use_b2'=>true,'retry_cooldown'=>777],
            'buffer'=>'','sent_payload'=>false]]);
        $flags = $case==='B1' ? 'B1' : 'B2';
        $forwarder->handleInformation($peer,";FW: $peer\r[TEST-1-{$flags}FHIM$]\r>\r");
        $state = static fn()=>$wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d',$out,$id));
        outbound_check($state()==='in_transfer' && count($writes)===2
            && str_starts_with($writes[1],$flags==='B1' ? 'FA P ' : 'FC EM '),"$case reserve before offer");
        if ($case==='lock_loss') $sessions->getValue($forwarder)[$peer]['message']->attempt->release();
        $forwarder->handleInformation($peer,"FS +\r");
        if ($case==='refused') {
            outbound_check($state()==='ready_route' && count($writes)===2,'atomic refusal permits retry');
        } elseif ($case==='lock_loss') {
            outbound_check($state()==='in_transfer' && count($writes)===2,'lost ownership blocks payload');
        } elseif ($case==='lost') {
            $forwarder->onLinkDisconnected($peer,'link_disconnected');
            outbound_check($state()==='in_transfer' && $forwarder->automaticRetryAfter($peer)>=time()+770,
                'lost remote acceptance holds payload and applies partner cooldown');
        } else {
            outbound_check($state()==='in_transfer' && $writes[2][0]==="\x01","$case payload waits for remote acceptance");
            if ($case==='db_failure') {
                $prior = $wpdb->get_var($wpdb->prepare('SELECT state_detail FROM %i WHERE id=%d',$out,$id));
                $wpdb->update($out,['state_detail'=>'changed'],['id'=>$id]);
            }
            $forwarder->handleInformation($peer,"FF\r");
            outbound_check($state()===($case==='db_failure' ? 'in_transfer' : 'sent'),"$case final receipt checks claim token");
            if ($case==='db_failure') {
                outbound_check(CM_FIDO_AXIP_Outbound::recover()===0,'remote ACK cannot overwrite a different token');
                $wpdb->update($out,['state_detail'=>$prior],['id'=>$id]);
                outbound_check(CM_FIDO_AXIP_Outbound::recover()===1 && $state()==='sent' && CM_FIDO_AXIP_Outbound::recover()===0,
                    'remote ACK completes once after interrupted WordPress update');
            }
        }
    }
    // Stop a real sender process with a live connection lock at each durable boundary.
    foreach (['offered','payload','queued','link_ack'] as $boundary) {
        $row['bid_key'] = strtoupper(bin2hex(random_bytes(5)));
        unset($row['id']);
        if ($wpdb->insert($out,$row)!==1) throw new RuntimeException('crash fixture insert failed');
        $ids[] = $id = (int)$wpdb->insert_id;
        $process = proc_open([PHP_BINARY,__FILE__,'--attempt',$peer,(string)$id,$boundary],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!$process) throw new RuntimeException('sender process unavailable');
        try {
            stream_set_timeout($pipes[1],10);
            outbound_check(trim((string)fgets($pipes[1]))===$boundary,"sender reached $boundary");
            $record = CM_FIDO_FBB_Recovery_DB::listRecent(1,0,$peer,$row['bid_key'],true)[0];
            $decide = static fn()=>CM_FIDO_FBB_Recovery_DB::resolve($record['record_id'],(int)$record['version'],
                'retry_authorized','Verified by offline fixture',1);
            $wpdb->update(CM_FIDO_FBB_Recovery_DB::table(),['updated_at'=>gmdate('Y-m-d H:i:s',time()-600)],
                ['record_id'=>$record['record_id']]);
            outbound_check(!CM_FIDO_AXIP_Outbound::recoverOffers(),"live owner blocks automatic release at $boundary");
            outbound_check(!$decide(),"competing operator blocked at $boundary");
        } finally {
            proc_terminate($process,9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        outbound_check(!$wpdb->last_error && $record['state']===$boundary && !CM_FIDO_AXIP_Outbound::reserve($peer,(object)(['id'=>$id]+$row)),
            "process loss at $boundary retains reservation");
        if ($boundary === 'offered') {
            CM_FIDO_FBB_Recovery_DB::acquireOwner($peer);
            outbound_check(!CM_FIDO_AXIP_Outbound::recoverOffers(),'peer owner blocks automatic recovery');
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
            $wpdb->update($out,['raw_message'=>'replaced'],['id'=>$id]);
            outbound_check(!CM_FIDO_AXIP_Outbound::recoverOffers(),'changed payload blocks automatic recovery');
            $wpdb->update($out,['raw_message'=>$row['raw_message']],['id'=>$id]);
            $released = CM_FIDO_AXIP_Outbound::recoverOffers();
            outbound_check(($released[0]['bid'] ?? '')===$row['bid_key'] && !$decide()
                && !CM_FIDO_AXIP_Outbound::recoverOffers(), 'abandoned offer released once, stale review blocked');
            outbound_check($wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d',$out,$id))==='ready_route',
                'route scheduling retains control of pre-payload retry');
            continue;
        }
        outbound_check(!CM_FIDO_AXIP_Outbound::recoverOffers(),"no automatic release at $boundary");
        outbound_check($decide(),"operator unlocks interrupted $boundary after owner exit");
    }

    $restartRows = [];
    foreach (['offered'=>'P','payload'=>'P','queued'=>'B','link_ack'=>'B','kiss'=>'P','remote_ack'=>'P'] as $boundary=>$type) {
        $bid = strtoupper(bin2hex(random_bytes(6)));
        $row = ['bid_key'=>$bid,'message_type'=>$type,'from_user_id'=>0,'route_lines'=>'','raw_headers'=>'',
            'raw_message'=>'startup fixture','route_peer'=>$restartPeer,'route_target'=>'TEST','state'=>'ready_route',
            'last_error'=>'','created_at'=>$now,'updated_at'=>$now];
        outbound_check($wpdb->insert($out, $row) === 1, "create $boundary outbound restart fixture");
        $ids[] = $row['id'] = (int) $wpdb->insert_id;
        if ($type === 'B') {
            $row['delivery_peer'] = $restartPeer;
            outbound_check($wpdb->insert($deliveries, ['outgoing_id'=>$row['id'],'route_peer'=>$restartPeer,
                'state'=>'ready_route','updated_at'=>$now]) === 1, 'track the bulletin delivery independently');
        }
        $attempt = CM_FIDO_AXIP_Outbound::reserve($restartPeer, (object) $row, $boundary === 'kiss' ? 'kiss' : 'ax25');
        if (!$attempt) throw new RuntimeException('Cannot reserve restart fixture');
        $stage = 'offered';
        foreach (['payload','queued','link_ack'] as $next) {
            if ($stage === $boundary) break;
            outbound_check($attempt->advance($stage, $next), "commit $next for $boundary restart fixture");
            $stage = $next;
        }
        $attempt->release();
        if ($boundary === 'remote_ack') {
            $receipt = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE peer=%s AND frame_id=%s',
                CM_FIDO_FBB_Recovery_DB::table(), $restartPeer, $bid), ARRAY_A);
            $payload = json_decode($receipt['payload'], true) + ['receipt'=>'remote_duplicate'];
            $wpdb->update(CM_FIDO_FBB_Recovery_DB::table(), ['state'=>'remote_ack','payload'=>json_encode($payload)], ['record_id'=>$receipt['record_id']]);
        }
        $restartRows[$boundary] = $bid;
    }
    $events = [];
    $logger = static function (array $event) use (&$events): void { $events[$event['previous_state']] = $event['bid']; };
    outbound_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($restartPeer), 'simulate an occupied restart MAP');
    try {
        outbound_check(CM_FIDO_AXIP_Outbound::recoverInterrupted([$restartPeer], [], $logger) === 0,
            'startup retry respects an active peer owner');
    } finally {
        CM_FIDO_FBB_Recovery_DB::releaseOwner($restartPeer);
    }
    outbound_check(CM_FIDO_AXIP_Outbound::recoverInterrupted([$restartPeer], [], $logger) === 4
        && $events == array_intersect_key($restartRows, array_flip(['offered','payload','queued','link_ack']))
        && CM_FIDO_AXIP_Outbound::recoverInterrupted([$restartPeer], [], $logger) === 0,
        'startup releases exactly the interrupted AX/IP BIDs once');
    foreach ($restartRows as $boundary=>$bid) {
        $actual = CM_FIDO_FBB_Recovery_DB::listRecent(1, 0, $restartPeer, $bid)[0];
        $expected = match ($boundary) { 'kiss'=>'link_ack', 'remote_ack'=>'remote_ack', default=>'resolved' };
        outbound_check($actual['state'] === $expected && ($expected !== 'resolved' || $actual['resolution'] === 'startup_retry'),
            "$boundary keeps the correct durable restart outcome");
    }
    outbound_check(CM_FIDO_AXIP_Outbound::recover() >= 1 &&
        CM_FIDO_FBB_Recovery_DB::listRecent(1, 0, $restartPeer, $restartRows['remote_ack'])[0]['resolution'] === 'remote_duplicate',
        'recorded remote receipt remains resolved without retry');

    $route = ['callsign'=>$pollPeer, 'enabled'=>1, 'fbb_blocked'=>1, 'connect_script'=>'C 1 ' . $pollPeer, 'at_callsign'=>'TEST'];
    $offered = $writes = [];
    $sender = new CM_FIDO_AX25_FBB_Forwarder('K0BBS',
        static function (string $peer, string $bytes) use (&$writes): bool { $writes[] = $bytes; return true; },
        static function (array $event) use (&$offered): void { $offered[] = $event; }, journal:true);
    $session = new ReflectionProperty($sender, 'sessions');
    if (PHP_VERSION_ID < 80100) $session->setAccessible(true);
    foreach (['B1'=>'FA P ', 'B2'=>'FC EM '] as $mode => $prefix) {
        $bid = strtoupper(bin2hex(random_bytes(5)));
        $row = ['bid_key'=>$bid,'message_type'=>'P','from_user_id'=>0,'route_lines'=>'','raw_headers'=>'',
            'raw_message'=>"MID: $bid\r\nTO: TEST\r\nBODY: 4\r\n\r\ntest",'route_peer'=>$pollPeer,'route_target'=>'TEST',
            'from_callsign'=>'K0BBS','to_callsign'=>'TEST','subject'=>'test','area_tag'=>'SYSTEM-NONDELIVERY',
            'state'=>'ready_route','last_error'=>'','created_at'=>$now,'updated_at'=>$now];
        outbound_check($wpdb->insert($out, $row) === 1, "create $mode scheduled retry fixture");
        $ids[] = $row['id'] = (int) $wpdb->insert_id;
        $old = CM_FIDO_AXIP_Outbound::reserve($pollPeer, (object) $row);
        outbound_check($old && $old->advance('offered','payload') && $old->advance('payload','queued')
            && $old->advance('queued','link_ack'), "interrupt $mode after link acknowledgement");
        outbound_check($sender->selectScheduled($pollPeer, $pollPeer, [$route], [$pollPeer], true) === null,
            "scheduled selection respects the live $mode sender lock");
        $old->release();
        $wpdb->update($out, ['raw_message'=>'changed'], ['id'=>$row['id']]);
        outbound_check($sender->selectScheduled($pollPeer, $pollPeer, [$route], [$pollPeer], true) === null,
            "scheduled selection preserves the changed $mode attempt");
        $wpdb->update($out, ['raw_message'=>$row['raw_message']], ['id'=>$row['id']]);
        outbound_check($sender->selectScheduled($pollPeer, $pollPeer, [$route], [$pollPeer]) === null,
            "read-only $mode lookup leaves recovery alone");
        $candidate = $sender->selectScheduled($pollPeer, $pollPeer, [$route], [$pollPeer], true);
        outbound_check(($candidate->bid_key ?? '') === $bid && end($offered)['bid'] === $bid
            && end($offered)['previous_state'] === 'link_ack', "next scheduled $mode poll selects the same BID without a restart");
        $session->setValue($sender, [$pollPeer=>['phase'=>'waiting_prompt','message'=>$candidate,'remote_sid'=>'',
            'partner'=>['allow_binary'=>true,'use_b1'=>true,'use_b2'=>true], 'buffer'=>'','sent_payload'=>false]]);
        $sender->handleInformation($pollPeer, ";FW: $pollPeer\r[TEST-1-{$mode}FHIM$]\r>\r");
        outbound_check(str_starts_with(end($writes), $prefix) && str_contains(end($writes), ' ' . $bid . ' '),
            "$mode offers the exact BID after recovery");
        $sender->handleInformation($pollPeer, "FS -\r");
        $durable = $wpdb->get_var($wpdb->prepare('SELECT state_detail FROM %i WHERE id=%d', $out, $row['id']));
        outbound_check($durable === 'remote_duplicate', "$mode remote duplicate completes the retry");
    }
} finally {
    foreach ($ids as $id) {
        $wpdb->delete($deliveries,['outgoing_id'=>$id]);
        $wpdb->delete($out,['id'=>$id]);
    }
    fbb_test_cleanup($peer, $restartPeer, $pollPeer);
}
