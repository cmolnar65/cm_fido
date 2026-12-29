<?php
declare(strict_types=1);
require __DIR__.'/fixtures/fbb_test_database.php';
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';

function app_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

function app_wait(callable $tick, callable $ready): void
{
    $end = microtime(true)+8;
    do {
        $tick();
        if ($ready()) return;
        usleep(2000);
    } while (microtime(true)<$end);
    throw new RuntimeException('Application did not progress');
}

global $wpdb;
$table = CM_FIDO_Packet_Bulletins::outgoing_table();
$now = gmdate('Y-m-d H:i:s');
$peers = [fbb_test_peer(15),fbb_test_peer(8)];
$appEvents = $ids = $writes = $clean = $turns = [];
$sender = new CM_FIDO_AX25_FBB_Forwarder('K0BBS',static function ($peer,$bytes) use (&$writes) {
    $writes[$peer][]=$bytes;
    return true;
},static function ($event) use (&$appEvents) { $appEvents[]=$event; },static function ($peer) use (&$turns) { $turns[]=$peer; },
    journal:true,environment:[$wpRoot,'localhost'],retireFrame:static function ($id) use (&$clean) { $clean[]=$id; });
$property = new ReflectionProperty($sender,'sessions');
if (PHP_VERSION_ID<80100) $property->setAccessible(true);
$states = [];
try {
    foreach ($peers as $i=>$peer) {
        $bid = strtoupper(bin2hex(random_bytes(5)));
        $row = ['bid_key'=>$bid,'message_type'=>'P','from_user_id'=>0,'route_lines'=>'','raw_headers'=>'',
            'raw_message'=>"MID: $bid\r\nTO: TEST\r\nBODY: 4\r\n\r\n".($i===0 ? random_bytes(180000) : 'test'),
            'route_peer'=>$peer,'route_target'=>'TEST','from_callsign'=>'K0BBS','to_callsign'=>'TEST',
            'subject'=>'test','area_tag'=>'SYSTEM-NONDELIVERY','state'=>'ready_route','last_error'=>'',
            'created_at'=>$now,'updated_at'=>$now];
        app_check($wpdb->insert($table,$row)===1,'disposable outbox row');
        $ids[]=$row['id']=(int)$wpdb->insert_id;
        $states[$peer]=['phase'=>'waiting_prompt','message'=>(object)$row,'remote_sid'=>'','reverse_due'=>$i===1,
            'partner'=>['callsign'=>$peer,'allow_binary'=>true,'use_b1'=>true,'use_b2'=>true],
            'buffer'=>'','sent_payload'=>false];
    }
    [$slow,$fast]=$peers;
    $route = ['callsign'=>$fast, 'enabled'=>1, 'fbb_blocked'=>1, 'connect_script'=>'C 1 '.$fast, 'at_callsign'=>'TEST'];
    $candidate = $sender->selectScheduled($fast, null, [$route], [$fast]);
    app_check((int) ($candidate->id ?? 0)===$ids[1] && $candidate->state==='ready_route',
        'Read-only preview finds the normal queued message through the configured MAP');
    $unmapped = false;
    try {
        $sender->selectScheduled($fast, null, [$route], []);
    } catch (RuntimeException $error) {
        $unmapped = true;
    }
    app_check($unmapped, 'Airtime preview rejects a route without an eligible MAP');
    $property->setValue($sender,$states);
    $wpdb->query('START TRANSACTION');
    $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d FOR UPDATE',$table,$ids[0]));
    foreach ($peers as $i=>$peer) {
        $flags = $i===0 ? 'B2' : 'B1';
        $sender->handleInformation($peer,";FW: $peer\r[TEST-1-{$flags}FHIM$]\r>\r");
    }
    $tick=static fn()=>$sender->pumpApplications();
    app_wait($tick,static function () use (&$writes,$fast) {return isset($writes[$fast][1]);});
    app_check(count($writes[$slow])===1 && str_starts_with($writes[$fast][1],'FA P '),'second station offers B1 while first row is locked');
    app_wait($tick,static fn() => isset($property->getValue($sender)[$fast]['transfer']));
    $offer=$property->getValue($sender)[$fast]['transfer'];
    app_check($offer['bytes']>0 && $offer['queued']===0,'encoded size is available before the mailbox accepts the offer');
    $sender->handleInformation($fast,'FS ','one');
    $sender->handleInformation($fast,"+\r",'two');
    app_check(!$clean,'parent retains staged input while child is busy');
    app_wait($tick,static function () use (&$clean) { return count($clean)===2; });
    app_check($clean===['one','two'] && $writes[$fast][2][0]==="\x01",'fragmented reply retired only after payload receipt');
    $payload=$property->getValue($sender)[$fast]['transfer'];
    app_check($payload['queued']===strlen($writes[$fast][2]),'worker reports exactly the application bytes admitted to its link');
    $last=new ReflectionProperty($sender,'lastTransferProgress');
    $last->setAccessible(true);
    app_check($last->getValue($sender)===[],'queued payload does not count as a mailbox confirmation');
    $sender->handleInformation($fast,"FF\r",'three');
    app_wait($tick,static fn()=>$sender->reverseMode($fast)==='FA');
    app_check($turns===[$fast] && end($writes[$fast])==="FF\r" && count($writes[$slow])===1,'parent starts reverse turn while competing transaction waits');
    app_check($last->getValue($sender)[$fast]['bytes']===$payload['queued'],'FBB confirmation retains the actual transmitted application size');
    $wpdb->query('ROLLBACK');
    app_wait($tick,static function () use (&$writes,$slow) { return isset($writes[$slow][1]); });
    $sender->handleInformation($slow,"FS +\r",'four');
    app_wait($tick,static function () use (&$clean) { return in_array('four',$clean,true); });
    app_check(strlen($writes[$slow][2])>131072,'binary B2 payload survives partial pipe writes');
    $sender->handleInformation($slow,"FF\r",'five');
    app_wait($tick,static fn()=>!$sender->applicationActive($slow));
    app_check(end($writes[$slow])==="FQ\r" && count($clean)===5,'parent finishes direct outbound turn');
    foreach ($ids as $id) app_check($wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d',$table,$id))==='sent','child committed matching delivery');
    $confirmed = array_values(array_filter($appEvents, static fn($e)=>$e['event']==='packet_fbb_outbound_message_finished'));
    app_check(count($confirmed)===2 && $confirmed[0]['result']==='forwarded'
        && $confirmed[0]['bid']===$states[$fast]['message']->bid_key && $confirmed[0]['message_type']==='P'
        && $confirmed[0]['transport']==='ax25', 'only committed deliveries report typed BID and transport');
    $terminal = new CM_FIDO_AXIP_Terminal([$wpRoot,'localhost'],['node'=>'K0BBS','bbs'=>'K0BBS','version'=>CM_FIDO_VERSION,
        'welcome'=>'test','info'=>'','port_id'=>'','port1_id'=>'','mheard'=>false,'port2_mheard'=>false,'status_path'=>'',
        'close_on_disconnect'=>false],'127.0.0.1','',$fast);
    app_wait([$terminal,'tick'],static fn()=>$terminal->output!=='' || $terminal->closing);
    app_check(!$terminal->closing && $terminal->output!=='','terminal greeting returned from separate WordPress process');
    $terminal->end();

    $pickup = new CM_FIDO_AX25_FBB_Forwarder('K0BBS',static function ($call,$bytes) use (&$writes) {
        $writes[$call][]=$bytes;
        return true;
    },static function () {},transport:'pickup',journal:true,environment:[$wpRoot,'localhost']);
    foreach (['FA'=>"FQ\r",'MBL'=>"*** DONE\r"] as $mode=>$quit) {
        $pickup->beginIsolatedPickup($fast,$mode,['callsign'=>$fast,'personal_only'=>true]);
        app_wait(static fn()=>$pickup->pumpApplications(),static fn()=>!$pickup->applicationActive($fast));
        app_check(end($writes[$fast])===$quit,"empty $mode pickup returns control to parent");
    }
    $lookup = new CM_FIDO_AXIP_Application([$wpRoot,'localhost'],
        ['role'=>'beacon','recipients'=>['K0BBS'],'node'=>'K0BBS-7','bbs'=>'K0BBS']);
    $answer = null;
    app_wait(static function () use ($lookup,&$answer) { $answer=$lookup->poll(); },
        static function () use (&$answer) { return $answer!==null; });
    app_check($answer['local']===true,'isolated MAIL lookup recognizes the local station');
    $lookup->close();

    // Sanitized combined response, reverse proposal and already queued continuation.
    foreach (['-'=>'sent','='=>'deferred'] as $reply=>$outcome) {
        $row=(array)$states[$fast]['message'];
        unset($row['id']);
        $row['bid_key']=strtoupper(bin2hex(random_bytes(5)));
        app_check($wpdb->insert($table,$row)===1,'combined-turn outbox row');
        $ids[]=$row['id']=(int)$wpdb->insert_id;
        $state=$states[$fast];
        $state['message']=(object)$row;
        $property->setValue($sender,[$fast=>$state]);
        $writes[$fast]=[];
        $sender->handleInformation($fast,"[TEST-1-B2FHIM$]\r>\r");
        app_wait($tick,static function () use (&$writes,$fast) { return isset($writes[$fast][1]); });
        $proposal="FC EM TESTBID 120 70 0\r";
        $tail=sprintf("F> %02X\r",(-array_sum(unpack('C*',$proposal)))&255);
        $sender->handleInformation($fast,"FS $reply\r".$proposal,'mixed');
        $sender->handleInformation($fast,$tail,'next');
        $received=[];
        $dispatch=static function ($peer,$data,$id,$netrom) use (&$received) { $received[]=[$id,$data,$netrom]; };
        app_wait(static fn()=>$sender->pumpApplications(null,$dispatch),static fn()=>!$sender->applicationActive($fast));
        app_check($received===[['mixed',$proposal,false],['next',$tail,false]] && $sender->reverseMode($fast)==='FC',
            "FS $reply transfers remaining bytes and queued frames in order");
        app_check(!in_array('mixed',$clean,true) && !in_array('next',$clean,true) && count($writes[$fast])===2,
            'receiver owns staged IDs without redundant FF');
        app_check($wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d',$table,$row['id']))===$outcome,
            'outbound result committed independently');
        $sender->onLinkDisconnected($fast,'operator_stopped');
    }

    // BPQ can emit this status and DISC in the same receive batch.
    $row = (array) $states[$fast]['message'];
    unset($row['id']);
    $row['bid_key'] = strtoupper(bin2hex(random_bytes(5)));
    app_check($wpdb->insert($table, $row) === 1, 'disposable pre-payload refusal row');
    $ids[] = $row['id'] = (int) $wpdb->insert_id;
    $state = $states[$fast];
    $state['message'] = (object) $row;
    $property->setValue($sender, [$fast=>$state]);
    $writes[$fast] = [];
    $sender->handleInformation($fast, "[TEST-1-B2FHIM$]\r>\r");
    app_wait($tick, static function () use (&$writes, $fast) { return isset($writes[$fast][1]); });
    $ownedInput = [];
    $sameLog = static function ($event) use (&$appEvents) { $appEvents[] = $event; };
    $unusedReceiver = new CM_FIDO_AX25_FBB_Receiver('K0BBS-7', sys_get_temp_dir(), static fn() => true, $sameLog, maintenanceOnly:true);
    app_check(cm_fido_axip_dispatch_node_fbb($sender, $unusedReceiver, $fast, "Already Connected\r", 'busy', false, $ownedInput, $sameLog),
        'BPQ mailbox busy status is consumed separately from mail');
    $sender->onLinkDisconnected($fast, 'link_disconnected');
    app_wait(static fn() => CM_FIDO_AXIP_Application::reap(), static fn() =>
        $wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d', $table, $row['id'])) === 'ready_route');
    $refused = array_column(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($fast), static fn(array $entry): bool =>
        $entry['record_type'] === 'outbound' && $entry['frame_id'] === $row['bid_key']), 'resolution');
    app_check($refused === ['offer_interrupted'] && count($writes[$fast]) === 2 && !$sender->applicationActive($fast),
        'a mailbox close releases only the proven pre-payload offer and records the outcome');

    // Kill a live sender after payload admission but before the remote FF.
    $row = (array)$states[$slow]['message'];
    unset($row['id']);
    $row['bid_key'] = strtoupper(bin2hex(random_bytes(5)));
    app_check($wpdb->insert($table,$row)===1,'disposable interrupted outbox row');
    $ids[]=$row['id']=(int)$wpdb->insert_id;
    $states[$slow]['message']=(object)$row;
    $property->setValue($sender,[$slow=>$states[$slow]]);
    $writes[$slow]=[];
    $sender->handleInformation($slow,";FW: $slow\r[TEST-1-B2FHIM$]\r>\r");
    app_wait($tick,static function () use (&$writes,$slow) { return isset($writes[$slow][1]); });
    $sender->handleInformation($slow,"FS +\r",'six');
    app_wait($tick,static function () use (&$clean) { return in_array('six',$clean,true); });
    $process = new ReflectionProperty(CM_FIDO_AXIP_Application::class,'process');
    if (PHP_VERSION_ID<80100) $process->setAccessible(true);
    proc_terminate($process->getValue($sender->activePeers()[$slow]['application']),9);
    app_wait($tick,static fn()=>!$sender->applicationActive($slow));
    $state=$wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d',$table,$row['id']));
    app_check($state==='in_transfer' && count($writes[$slow])===3,'lost child cannot replay or confirm an unacknowledged delivery');
    $pickup->beginIsolatedPickup($fast,'FA',['callsign'=>$fast,'personal_only'=>true]);
    $before = $writes[$fast];
    $pickup->onLinkConnected($fast);
    $pickup->pumpApplications();
    app_check(!$pickup->activePeers() && $before===$writes[$fast],'SABM invalidates old application writes');

    $pickup->beginIsolatedPickup($fast,'FA',['callsign'=>$fast,'personal_only'=>true]);
    $deadline = new ReflectionProperty(CM_FIDO_AXIP_Application::class,'deadline');
    if (PHP_VERSION_ID<80100) $deadline->setAccessible(true);
    $deadline->setValue($pickup->activePeers()[$fast]['application'],0.0);
    $pickup->pumpApplications();
    app_check(!$pickup->activePeers() && $before===$writes[$fast],'expired application cannot transmit');
    CM_FIDO_AXIP_Application::reap(true);
    app_check(!CM_FIDO_AXIP_Application::busy() && CM_FIDO_AXIP_Application::count()===0,'all application children reaped');
} finally {
    $wpdb->query('ROLLBACK');
    foreach ($peers as $peer) $sender->onLinkDisconnected($peer,'operator_stopped');
    CM_FIDO_AXIP_Application::reap(true);
    foreach ($ids as $id) $wpdb->delete($table,['id'=>$id]);
    fbb_test_cleanup(...$peers);
}
