<?php
declare(strict_types=1);

// Production routing, spooling and PHP child processes with in-memory AX.25 links.
// No listeners, external peers, scheduled forwarding or remote mailbox writes.
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-retire-receiver.php';

function live_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

function live_wait(CM_FIDO_AXIP_FBB_Service $service, callable $done, string $label): void
{
    $deadline = microtime(true) + 10;
    do {
        $service->tick();
        if ($done()) return;
        usleep(5000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException("Timeout: $label");
}

function live_record(string $peer, string $type, string $id = ''): array
{
    foreach (CM_FIDO_FBB_Recovery_DB::listPeer($peer) as $row) {
        if ($row['record_type'] === $type && ($id === '' || $row['frame_id'] === $id)) return $row;
    }
    return [];
}

$spool = sys_get_temp_dir() . '/axip-live-' . bin2hex(random_bytes(8));
if (!mkdir($spool, 0700)) throw new RuntimeException('Cannot create fixture spool');
$node = 'KO4YAW-7';
$usage = cm_fido_axip_spool_usage($spool);
$stage = static function (string $peer, string $bytes) use ($node, $spool, &$usage): string {
    return cm_fido_axip_spool($spool, $usage, ['destination'=>$node, 'source'=>$peer, 'control'=>0,
        'digipeaters'=>[], 'frame'=>$bytes], ['callsign'=>$peer], ['127.0.0.1', 1], '1');
};
$failId = null;
$finish = static function (string $id) use ($spool, &$usage, &$failId): bool {
    return $id !== $failId && cm_fido_axip_finish_spool($spool, $usage, $id, false);
};
$links = new CM_FIDO_AX25_Link_Engine($node, 1, '');
$peers = array_map('fbb_test_peer', [15, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
[$direct, $reverse, $net, $inbound, $failed, $uncertain, $blocked, $application, $mbl, $crash, $jnos, $inline] = $peers;
$sendFrame = static fn(): bool => true;
$events = [];
$log = static function (array $e) use (&$events): void { $events[] = $e; };
foreach ($peers as $peer) {
    $links->handle(['source'=>$peer,'destination'=>$node,'address_count'=>2,
        'frame'=>cm_fido_axip_encode_address($node, false) . cm_fido_axip_encode_address($peer, true) . "\x3f"],
        $peer, $sendFrame, $log);
}
$parent = getmypid();
$sent = [];
$paused = true;
$pauseJnosReply = false;
$rejectJnosReply = false;
$send = static function (string $peer, string $bytes) use (
    &$sent, &$paused, &$forwarder, $direct, $links, $parent
): bool {
    if ($peer === $direct && $paused) return false;
    if (getmypid() !== $parent) throw new RuntimeException('Child attempted transport access');
    $sent[$peer][] = $bytes;
    return $forwarder->usesNetrom($peer) ? $forwarder->queueNetromText($peer, $bytes) : $links->sendApplication($peer, $bytes);
};
$service = new CM_FIDO_AXIP_FBB_Service($wpRoot, 'localhost', $spool, $node,
    static function (string $peer, string $bytes, bool $netrom) use (
        $links, &$forwarder, $send, $uncertain, $jnos, &$pauseJnosReply, &$rejectJnosReply
    ): bool {
        if (!$links->isConnected($peer) || $netrom !== $forwarder->usesNetrom($peer)) {
            throw new RuntimeException('FBB transport closed.');
        }
        if ($peer === $jnos && $pauseJnosReply) return false;
        if ($peer === $uncertain) {
            $send($peer, $bytes);
            throw new RuntimeException('Unknown local send result.');
        }
        if ($peer === $jnos && $rejectJnosReply) throw new RuntimeException('Unknown JNOS reply outcome.');
        return $send($peer, $bytes);
    }, $finish, $log,
    static function ($peer) use (&$forwarder) { $forwarder->completeReverse($peer); },
    static function ($peer, $diagnostic) use (&$forwarder) { $forwarder->failReverse($peer, $diagnostic); },
    static function ($peer) use (&$forwarder) { $forwarder->reverseReceiverReady($peer); });
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $send, $log,
    [$service, 'beginFbbConversation'], [$service, 'stop'],
    startReverseReceiver: Closure::fromCallable([$service, 'prepareReverse']));
$handled = [];
$outboxIds = [];
$receivingBid = '';
$jnosBulletinBid = '';
$resendBid = '';
try {
    $id = $stage($direct, "BBS\r");
    cm_fido_axip_dispatch_fbb($forwarder, $service, $direct, "BBS\r", $id, false, $handled);
    live_wait($service, static fn() => live_record($direct, 'intent') !== [], 'intent preparation');
    live_check(!$handled && is_file("$spool/$id.json") && !isset($sent[$direct])
        && !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($direct), 'blocked parent queue retains staged frame and excludes maintenance');

    // Seed an already connected, empty outbound queue. Use the production
    // forwarder to negotiate the SID, send FF and switch to reverse receive.
    $sessions = new ReflectionProperty($forwarder, 'sessions');
    $circuits = new ReflectionProperty($forwarder, 'netrom');
    $pool = new ReflectionProperty($service, 'supervisor');
    $children = new ReflectionProperty(CM_FIDO_FBB_Child_Supervisor::class, 'children');
    if (PHP_VERSION_ID < 80100) {
        foreach ([$sessions, $circuits, $pool, $children] as $property) $property->setAccessible(true);
    }
    $sessions->setValue($forwarder, [$reverse=>[
        'phase'=>'waiting_prompt','partner'=>['callsign'=>explode('-', $reverse)[0],'allow_binary'=>true,'use_b1'=>true],
        'reverse_due'=>true,'message'=>null,'script'=>['commands'=>[]],'remote_sid'=>'','buffer'=>'',
    ]]);
    $prompt = "[BPQ-6.0-B1F$]\rde TEST>\r";
    $promptId = $stage($reverse, $prompt);
    cm_fido_axip_dispatch_fbb($forwarder, $service, $reverse, $prompt, $promptId, false, $handled);
    live_check($handled === [$promptId] && $finish($promptId) && $forwarder->reverseMode($reverse) === 'FA'
        && !in_array("FF\r", $sent[$reverse], true), 'outbound prompt does not request the reverse turn before readiness');
    live_wait($service, static fn() => $forwarder->activePeers()[$reverse]['phase'] === 'reverse_receive', 'direct receiver readiness');
    live_check(end($sent[$reverse]) === "FF\r" && live_record($reverse, 'checkpoint') === [],
        'a ready direct receiver allows FF without making an empty recovery checkpoint');
    $turn = $stage($reverse, "FF\r");
    cm_fido_axip_dispatch_fbb($forwarder, $service, $reverse, "FF\r", $turn, false, $handled);
    live_wait($service, static fn() => !$service->hasActiveConversation($reverse), 'reverse completion');
    live_check(end($sent[$reverse]) === "FQ\r" && count($sent[$reverse]) === 3
        && (live_record($reverse, 'claim', $turn)['resolution'] ?? '') === 'checkpoint_committed',
        'reverse peer completes independently without a second greeting');
    $forwarder->onLinkDisconnected($reverse, 'link_disconnected');
    live_check(in_array('packet_fbb_reverse_completed', array_column($events,'event'), true)
        && !in_array('packet_fbb_outbound_session_failed', array_column($events,'event'), true),
        'checkpointed FF turn followed by disconnect is complete');
    $paused = false;
    live_wait($service, static fn() => (live_record($direct, 'claim', $id)['state'] ?? '') === 'resolved', 'direct completion');
    live_check(count($sent[$direct]) === 1 && str_contains($sent[$direct][0], '[BPQ-')
        && !is_file("$spool/$id.json") && live_record($direct, 'intent')['resolution'] === 'accepted_by_link_queue',
        'direct send retries backpressure once accepted and resolves only local queue acceptance');
    $service->stop($direct);

    $circuit = new CM_FIDO_NETROM_Terminal_Circuit($node, $net, $net, 'KO4YAW', 26, 1);
    $header = cm_fido_axip_encode_address($net, false) . cm_fido_axip_encode_address($node, false) . "\x0f\x1a\x01";
    $circuits->setValue($forwarder, [$net=>['circuit'=>$circuit,'pending'=>'']]);
    $forwarder->receiveNetrom($net, $header . "\x07\x02\x02\x01\x0a");
    $data = $forwarder->receiveNetrom($net, $header . "\0\0\x05FF\r");
    $netId = $stage($net, $data);
    $service->beginFbbConversation($net);
    cm_fido_axip_dispatch_fbb($forwarder, $service, $net, $data, $netId, true, $handled);
    live_wait($service, static fn() => !$service->hasActiveConversation($net), 'NET/ROM response');
    live_check($circuits->getValue($forwarder)[$net]['pending'] === "FQ\r" && !is_file("$spool/$netId.json"),
        'outbound NET/ROM response remains on its parent circuit');

    // Simulate N2NOV's JNOS B1 SID using real NET/ROM frames and a supervised receiver.
    $jnosHeader = cm_fido_axip_encode_address($jnos, false) . cm_fido_axip_encode_address($node, false) . "\x0f\x1a\x01";
    $jnosInput = static function (string $packet) use ($jnos, $jnosHeader, $forwarder, $service, $stage, $finish): string {
        $bytes = $forwarder->receiveNetrom($jnos, $jnosHeader . $packet);
        live_check($bytes !== '', 'matched JNOS NET/ROM information reaches the FBB stream');
        $id = $stage($jnos, $bytes);
        $handled = [];
        cm_fido_axip_dispatch_fbb($forwarder, $service, $jnos, $bytes, $id, true, $handled);
        foreach ($handled as $completed) $finish($completed);
        return $id;
    };
    $negotiateReverseNetrom = static function (string $sid, bool $expectReady = true) use (
        $jnos, $node, $jnosHeader, $jnosInput, $forwarder, $links, $service, &$sent
    ): void {
        $previous = count($sent[$jnos] ?? []);
        $jnosInput("\0\0\x05" . $sid . "\rde TEST>\r");
        live_check($forwarder->isAwaitingReverseSidAck($jnos) && count($sent[$jnos]) === $previous + 1,
            'NET/ROM peer receives our B1 SID separately from FF');
        $forwarder->tickNetrom($links, $node);
        $forwarder->receiveNetrom($jnos, $jnosHeader . "\0\x01\x06");
        $forwarder->tickNetrom($links, $node);
        live_check($forwarder->reverseMode($jnos) === 'FA' && count($sent[$jnos]) === $previous + 1,
            'NET/ROM SID acknowledgment prepares the receiver without sending FF');
        if ($expectReady) {
            live_wait($service, static fn() => ($forwarder->activePeers()[$jnos]['phase'] ?? '') === 'reverse_receive', 'JNOS receiver readiness');
            live_check(end($sent[$jnos]) === "FF\r", 'ready JNOS receiver opens the FA reverse turn');
            $forwarder->tickNetrom($links, $node);
        }
    };
    $openReverseNetrom = static function (string $sid = '[JNOS-2.0r-rc2-B1FHIM$]', bool $expectReady = true) use (
        $jnos, $node, $jnosHeader, $forwarder, $sessions, $circuits, $negotiateReverseNetrom
    ): void {
        $circuit = new CM_FIDO_NETROM_Terminal_Circuit($node, $jnos, $jnos, 'KO4YAW', 26, 1);
        $circuit->receive($jnosHeader . "\x07\x02\x02\x01\x0a");
        $circuit->output = '';
        $circuits->setValue($forwarder, [$jnos=>['circuit'=>$circuit, 'pending'=>'']]);
        $sessions->setValue($forwarder, [$jnos=>[
            'phase'=>'waiting_prompt', 'partner'=>['callsign'=>explode('-', $jnos)[0], 'allow_binary'=>true,
                'use_b1'=>true, 'netrom_mailbox'=>true],
            'reverse_due'=>true, 'message'=>null, 'script'=>['commands'=>[]],
            'remote_sid'=>'', 'buffer'=>'', 'started_at'=>microtime(true),
        ]]);
        $negotiateReverseNetrom($sid, $expectReady);
    };
    $failuresForJnos = static function () use ($jnos, &$events): array {
        return array_values(array_filter($events, static fn(array $e): bool =>
            $e['event'] === 'packet_fbb_outbound_session_failed' && ($e['peer'] ?? '') === $jnos));
    };
    $openReverseNetrom();
    $signon = "[JNOS-2.0r-rc2-B1FHIM$]\r>\r";
    $service->onLinkConnected($jnos);
    $overlap = $stage($jnos, $signon);
    $mixedSignon = $signon . "FA B K0BBS WW TEST TESTBID 15\r";
    $mixedOverlap = $stage($jnos, $mixedSignon);
    $otherLink = [];
    live_check(cm_fido_axip_dispatch_node_fbb($forwarder, $service, $jnos, $signon, $overlap, false, $otherLink, $log)
        && $finish($overlap) && !cm_fido_axip_dispatch_node_fbb($forwarder, $service, $jnos, $mixedSignon, $mixedOverlap, false, $otherLink, $log)
        && is_file("$spool/$mixedOverlap.json") && $otherLink === [] && $forwarder->usesNetrom($jnos)
        && $service->hasActiveConversation($jnos),
        'overlapping node-link JNOS sign-on retires without feeding NET/ROM or discarding possible mail');
    $pauseJnosReply = true;
    $jnosTurn = $jnosInput("\x01\x02\x05FF\r");
    live_wait($service, static fn() => (live_record($jnos, 'intent')['state'] ?? '') === 'uncertain', 'JNOS reply intent');
    $jnosQuit = $jnosInput("\x02\x02\x05FQ\r");
    $forwarder->tickNetrom($links, $node);
    live_check($forwarder->reverseMode($jnos) === 'FA' && $forwarder->usesNetrom($jnos)
        && is_file("$spool/$jnosTurn.json") && is_file("$spool/$jnosQuit.json"),
        'early JNOS FQ leaves the circuit and staged frames with the receiver');
    $pauseJnosReply = false;
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'JNOS durable completion');
    live_check($forwarder->activePeers()[$jnos]['phase'] === 'finished'
        && $circuits->getValue($forwarder)[$jnos]['pending'] === "FQ\r"
        && !is_file("$spool/$jnosTurn.json") && !is_file("$spool/$jnosQuit.json")
        && live_record($jnos, 'intent')['resolution'] === 'accepted_by_link_queue',
        'JNOS completion makes both claims durable and preserves the pending reply');
    $jnosInput("\x03\x02\x05FQ\r");
    $forwarder->tickNetrom($links, $node);
    live_check($forwarder->usesNetrom($jnos) && !$service->hasActiveConversation($jnos),
        'late JNOS FQ cannot close the circuit before acknowledgment of our reply');
    $forwarder->receiveNetrom($jnos, $jnosHeader . "\0\x03\x06");
    $forwarder->tickNetrom($links, $node);
    live_check(!$forwarder->usesNetrom($jnos) && $links->isConnected($jnos) && $failuresForJnos() === [],
        'JNOS reverse closes after the NET/ROM reply drains without losing the AX.25 neighbor');

    $openReverseNetrom();
    $rejectJnosReply = true;
    $held = $jnosInput("\x01\x02\x05FF\r");
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'JNOS receiver dispatch failure');
    $failures = $failuresForJnos();
    live_check(count($failures) === 1 && $failures[0]['reason'] === 'reverse_receiver_failed'
        && $failures[0]['diagnostic'] === 'dispatch_failed' && $forwarder->reverseMode($jnos) === null
        && live_record($jnos, 'claim', $held)['state'] === 'claimed' && is_file("$spool/$held.json"),
        'JNOS dispatch failure ends the poll promptly and retains the uncertain work');
    $forwarder->tickNetrom($links, $node);
    $rejectJnosReply = false;
    $actor = (int) (get_users(['role'=>'administrator', 'number'=>1, 'fields'=>'ID'])[0] ?? 0);
    $heldSession = live_record($jnos, 'claim', $held)['owner_session'];
    $heldIntent = array_values(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($jnos), static fn(array $record): bool =>
        $record['owner_session'] === $heldSession && $record['record_type'] === 'intent' && $record['state'] === 'uncertain'))[0];
    live_check(CM_FIDO_FBB_Recovery_DB::resolve($heldIntent['record_id'], (int) $heldIntent['version'],
        'do_not_retry', 'Explicit operator hold for manual recovery fixture.', $actor), 'record an explicit operator hold');

    // Retire that exact failed receiver while keeping unrelated outbound transfers and inbound BID reservations held.
    $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
    $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
    $outbound = [];
    foreach (['P', 'B'] as $type) {
        $bid = strtoupper(bin2hex(random_bytes(6)));
        $utc = gmdate('Y-m-d H:i:s');
        $message = ['bid_key'=>$bid, 'message_type'=>$type, 'from_user_id'=>0, 'route_lines'=>'', 'raw_headers'=>'',
            'raw_message'=>'isolated recovery fixture', 'route_peer'=>$jnos, 'route_target'=>'TEST', 'state'=>'ready_route',
            'last_error'=>'', 'created_at'=>$utc, 'updated_at'=>$utc];
        live_check($wpdb->insert($outgoing, $message) === 1, "create isolated $type outbox");
        $outboxIds[] = $message['id'] = (int) $wpdb->insert_id;
        if ($type === 'B') {
            live_check($wpdb->insert($deliveries, ['outgoing_id'=>$message['id'], 'route_peer'=>$jnos,
                'state'=>'ready_route', 'updated_at'=>$utc]) === 1, 'create isolated bulletin delivery');
            $message['delivery_peer'] = $jnos;
        }
        $attempt = CM_FIDO_AXIP_Outbound::reserve($jnos, (object) $message);
        live_check($attempt && $attempt->advance('offered', 'payload') && $attempt->advance('payload', 'queued'), "hold isolated $type send after queue acceptance");
        $attempt->release();
        $outbound[$bid] = live_record($jnos, 'outbound', $bid);
    }
    $receivingBid = 'RX' . strtoupper(bin2hex(random_bytes(5)));
    live_check($wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key'=>$receivingBid, 'message_type'=>'B',
        'storage_type'=>'incoming', 'state'=>'receiving', 'source_map_peer'=>$jnos, 'source_bbs'=>'TEST',
        'received_at'=>$utc, 'updated_at'=>$utc]) === 1, 'retain a separate incomplete inbound BID');
    $journal = CM_FIDO_FBB_Recovery_DB::table();
    $checkpoint = $wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND record_type='checkpoint'", $journal, $jnos));
    $originalFrame = file_get_contents("$spool/$held.json");
    $receivedBids = CM_FIDO_FBB_Recovery_DB::listReceivingBids(0, 0, $jnos);
    $retire = static fn(?string $token = null) => CM_FIDO_FBB_Retire_Receiver::run(
        $jnos, substr($held, 0, 15), $spool, $token, 'Off-air receiver retirement fixture', $actor);
    $preview = $retire();
    live_check($preview['action'] === 'preview' && $preview['preserved_frames'] === [$held]
        && $preview['receiving_bids_retained'] === [$receivingBid] && live_record($jnos, 'claim', $held)['state'] === 'claimed',
        'retirement preview chooses the exact hold without changing it');
    $expectRefusal = static function (Closure $command, string $reason): bool {
        try {
            $command();
        } catch (RuntimeException $error) {
            return str_contains($error->getMessage(), $reason);
        }
        return false;
    };
    live_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($jnos), 'fixture holds receiver ownership');
    try {
        live_check($expectRefusal(static fn() => $retire($preview['preview_token']), 'owns this peer'),
            'retirement is refused while a receiver owns the peer');
    } finally {
        CM_FIDO_FBB_Recovery_DB::releaseOwner($jnos);
    }
    file_put_contents("$spool/$held.json", $originalFrame . "\n");
    live_check($expectRefusal(static fn() => $retire($preview['preview_token']), 'records or spool changed')
        && !live_record($jnos, 'rx_retirement'), 'stale evidence cannot clear any hold');
    file_put_contents("$spool/$held.json", $originalFrame);
    $heldClaim = live_record($jnos, 'claim', $held);
    $bulk = CM_FIDO_FBB_Bulk_Recovery_Admin::preview('archive', [$heldClaim['record_id'] . ':' . $heldClaim['version']], $actor, $spool);
    live_check(count($bulk['jobs']) === 1 && $bulk['jobs'][0]['token'] === $preview['preview_token']
        && str_contains(implode(' ', $bulk['messages']), '3 recovery records'),
        'bulk preview groups the JNOS frame, send intent and checkpoint from one selection');
    $applied = CM_FIDO_FBB_Bulk_Recovery_Admin::apply($bulk['jobs'], 'Off-air bulk receiver retirement fixture', $actor, $spool);
    live_check(count($applied) === 1 && str_contains($applied[0], $preview['archive_id']),
        'bulk recovery retires the reviewed session with one note');
    $result = ['action'=>'retired'] + $preview;
    $oldErrors = $wpdb->suppress_errors(true);
    try {
        $reclaimed = CM_FIDO_FBB_Recovery_DB::claim($jnos, str_repeat('a', 32), $held);
    } finally {
        $wpdb->suppress_errors($oldErrors);
    }
    $retiredIntents = array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($jnos), static fn(array $row): bool =>
        $row['record_type'] === 'intent' && $row['owner_session'] === $result['session']
        && $row['resolution'] === 'retired_no_replay');
    live_check($result['action'] === 'retired'
        && live_record($jnos, 'claim', $held)['resolution'] === 'retired_no_replay'
        && count($retiredIntents) === 1
        && isset(CM_FIDO_FBB_Recovery_DB::frameInventory(false)[$held])
        && !$reclaimed,
        'retired intent and claim persist while the old frame is ineligible for replay or cleanup');
    $archive = json_decode($wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE record_id=%s", $journal, $result['archive_id'])), true);
    $archivedCheckpoint = array_values(array_filter($archive['records'], static fn($row) => $row['record_type'] === 'checkpoint'))[0];
    live_check($archivedCheckpoint['payload'] === $checkpoint && base64_decode($archive['frames'][$held], true) === $originalFrame
        && file_get_contents("$spool/$held.json") === $originalFrame,
        'original recovery data and spool bytes are kept intact');
    // Old rows that cannot be assigned to one receiver remain reviewable.
    $ambiguous = $stage($jnos, "FA B TEST WW TEST EXCEPTION 10\r");
    $oldSession = bin2hex(random_bytes(16));
    $otherSession = bin2hex(random_bytes(16));
    $checkpointId = hash('sha256', 'checkpoint:' . $jnos);
    live_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($jnos)
        && CM_FIDO_FBB_Recovery_DB::claim($jnos, $oldSession, $ambiguous, true)
        && CM_FIDO_FBB_Recovery_DB::beginIntent($jnos, $otherSession, 1, [$ambiguous])
        && CM_FIDO_FBB_Recovery_DB::saveCheckpoint($jnos, ['peer'=>$jnos, 'phase'=>'fbb', 'pending_queue_ids'=>[$ambiguous]], true),
        'seed ambiguous old JNOS receive records');
    $oldCheckpoint = $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE record_id=%s', $journal, $checkpointId));
    CM_FIDO_FBB_Recovery_DB::releaseOwner($jnos);
    $forwarder->tickNetrom($links, $node);
    $openReverseNetrom();
    $freshPoll = $jnosInput("\x01\x02\x05FF\r");
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'fresh JNOS reverse poll after retirement');
    live_check(($forwarder->activePeers()[$jnos]['phase'] ?? '') === 'finished'
        && (live_record($jnos, 'claim', $freshPoll)['resolution'] ?? '') === 'checkpoint_committed'
        && json_decode($wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE record_id=%s", $journal, $result['archive_id'])), true) === $archive,
        'fresh JNOS reverse poll completes and leaves the saved checkpoint unchanged');
    live_check(live_record($jnos, 'claim', $ambiguous)['state'] === 'held' && is_file("$spool/$ambiguous.json")
        && $wpdb->get_var($wpdb->prepare("SELECT state FROM %i WHERE owner_session=%s AND record_type='intent'", $journal, $otherSession)) === 'held'
        && $wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND state='held' AND record_type='checkpoint'", $journal, $jnos)) === $oldCheckpoint,
        'new JNOS turn completes while the mismatched claim, reply and original checkpoint stay held');
    $forwarder->tickNetrom($links, $node);
    $forwarder->receiveNetrom($jnos, $jnosHeader . "\0\x03\x06");
    $forwarder->tickNetrom($links, $node);

    // A requested reverse-only poll skips both the forward schedule and eligible mail.
    $jnosPartner = explode('-', $jnos)[0];
    $route = ['callsign'=>$jnosPartner, 'enabled'=>true, 'fbb_blocked'=>true, 'netrom_mailbox'=>true,
        'request_reverse'=>true, 'allow_binary'=>true, 'use_b1'=>true, 'send_new_without_poll'=>true,
        'forward_received_bulletins'=>true, 'bulletin_routes'=>['TEST'], 'connect_script'=>"C 1 $jnos\nSP TEST"];
    $readyBid = strtoupper(bin2hex(random_bytes(6)));
    live_check($wpdb->insert($outgoing, ['bid_key'=>$readyBid, 'message_type'=>'B', 'from_user_id'=>0,
        'area_tag'=>'TEST', 'route_lines'=>'', 'raw_headers'=>'', 'raw_message'=>'eligible fixture bulletin',
        'route_target'=>$jnosPartner, 'state'=>'ready_route', 'last_error'=>'', 'created_at'=>$utc, 'updated_at'=>$utc]) === 1,
        'create an eligible bulletin alongside the two held outbound BIDs');
    $outboxIds[] = $readyId = (int) $wpdb->insert_id;
    live_check($wpdb->insert($deliveries, ['outgoing_id'=>$readyId, 'route_peer'=>$jnosPartner,
        'state'=>'ready_route', 'updated_at'=>$utc]) === 1
        && ($forwarder->selectScheduled($jnosPartner, $jnos, [$route], [$jnos])->bid_key ?? '') === $readyBid,
        'the normal scheduler can select the ready bulletin');
    live_check(str_contains($forwarder->requestPoll($jnos, [array_replace($route, ['netrom_mailbox'=>false])], [$jnos], [], true), 'required')
        && str_contains($forwarder->requestPoll($jnos, [array_replace($route, ['request_reverse'=>false])], [$jnos], [], true), 'disabled'),
        'a reverse-only request requires an enabled NET/ROM reverse route');
    live_check(str_contains($forwarder->requestPoll($jnos, [$route], [$jnos], [], true), 'scheduled')
        && str_contains($forwarder->requestPoll($jnosPartner, [$route], [$jnos], []), 'already pending'),
        'MAP callsign queues one reverse-only request that an ordinary poll cannot replace');
    $selectionCalls = 0;
    $selectMail = static function () use (&$selectionCalls, $forwarder, $jnosPartner, $jnos, $route): ?object {
        ++$selectionCalls;
        return $forwarder->selectScheduled($jnosPartner, $jnos, [$route], [$jnos]);
    };
    $forwarder->tick([$route], $links, [$jnos], $sendFrame, [$jnos=>true], null, false, null, $selectMail);
    live_check(!isset($forwarder->activePeers()[$jnos]) && $selectionCalls === 0, 'link reservation defers the reverse-only request');
    $forwarder->tick([$route], $links, [$jnos], $sendFrame, [], null, false, null, $selectMail);
    $started = end($events);
    live_check($started['event'] === 'packet_fbb_outbound_session_started' && $started['peer'] === $jnos
        && $started['manual_poll'] && $started['reverse_only'] && $started['reverse_poll'] && !$started['forward_poll']
        && !$started['message_queued'] && $selectionCalls === 0 && !isset($forwarder->runtimeSnapshot()[$jnos]['forward']),
        'one-shot JNOS poll starts reverse-only without a forward lookup or schedule update');
    $previous = count($sent[$jnos]);
    $forwarder->tickNetrom($links, $node);
    $connectAck = $jnosHeader . "\x07\x02\x02\x01\x0a";
    live_check($forwarder->matchesNetrom($jnos, $connectAck) && $forwarder->receiveNetrom($jnos, $connectAck) === '',
        'the scheduled NET/ROM circuit accepts the simulated JNOS connection');
    live_check(count($sent[$jnos]) === $previous, 'reverse-only sign-on omits the configured mail command');
    // A previous receiver reserved this BID and stopped before saving a proposal checkpoint.
    $jnosBulletinBid = strtoupper(bin2hex(random_bytes(5)));
    live_check($wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key'=>$jnosBulletinBid, 'message_type'=>'B',
        'storage_type'=>'incoming', 'state'=>'receiving', 'source_map_peer'=>$jnos, 'source_bbs'=>'K0BBS',
        'receiver_session'=>$oldSession, 'received_at'=>$utc, 'updated_at'=>$utc]) === 1, 'seed an orphaned FA reservation');
    $negotiateReverseNetrom('[JNOS-2.0r-rc2-B1FHIM$]');

    // JNOS reoffers the orphaned B1 bulletin, then offers the same BID again.
    $jnosBody = "Isolated JNOS B1 fixture.\r\n";
    // Quarantine a deliberately invalid area in the disposable site.
    $proposal = "FA B K0BBS WW ?TEST $jnosBulletinBid " . strlen($jnosBody) . "\r";
    $proposalBlock = $proposal . sprintf("F> %02X\r", -array_sum(unpack('C*', $proposal)) & 0xff);
    $offerFrame = $jnosInput("\x01\x02\x05" . $proposalBlock);
    $checkpointed = static fn(string $id): bool => (live_record($jnos, 'claim', $id)['resolution'] ?? '') === 'checkpoint_committed';
    $pendingJnos = static fn(): string => $circuits->getValue($forwarder)[$jnos]['pending'] ?? '';
    live_wait($service, static fn() => $pendingJnos() !== '', 'accept live JNOS proposal');
    live_check($pendingJnos() === "FS +\r" && !$checkpointed($offerFrame),
        'JNOS accepts the orphaned FA BID and waits for its payload before sending FF');
    $forwarder->tickNetrom($links, $node);
    $compressed = (new CM_FIDO_FBB_Encoder())->encode($jnosBody, true, true);
    $binaryHeader = "JNOS fixture\0" . "000000\0";
    $binary = "\x01" . chr(strlen($binaryHeader)) . $binaryHeader . "\x02" . chr(strlen($compressed))
        . $compressed . "\x04" . chr(-array_sum(unpack('C*', $compressed)) & 0xff);
    $bodyFrame = $jnosInput("\x02\x03\x05" . $binary);
    live_wait($service, static fn() => $checkpointed($bodyFrame), 'commit live JNOS bulletin');
    $readJnosBid = static fn() => $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE bid_key=%s",
        CM_FIDO_Packet_Bulletins::bids_table(), $jnosBulletinBid), ARRAY_A);
    $storedJnosBid = $readJnosBid();
    live_check(($storedJnosBid['state'] ?? '') === 'quarantined' && $pendingJnos() === "FF\r" && $checkpointed($offerFrame),
        'JNOS payload is durably stored before its normal post-block FF');
    $forwarder->tickNetrom($links, $node);

    $duplicateFrame = $jnosInput("\x03\x04\x05" . $proposalBlock);
    live_wait($service, static fn() => $checkpointed($duplicateFrame), 'reject duplicate in live JNOS exchange');
    live_check($pendingJnos() === "FS -\rFF\r" && $forwarder->reverseMode($jnos) === 'FA',
        'JNOS duplicate-only block receives both its rejection and the FF needed to continue');
    $forwarder->tickNetrom($links, $node);
    $mixedBlock = $proposal . str_replace($jnosBulletinBid, $receivingBid, $proposal);
    $mixedBlock .= sprintf("F> %02X\r", -array_sum(unpack('C*', $mixedBlock)) & 0xff);
    $mixedFrame = $jnosInput("\x04\x05\x05" . $mixedBlock);
    live_wait($service, static fn() => $checkpointed($mixedFrame), 'decline the next live JNOS block');
    live_check($pendingJnos() === "FS -=\rFF\r", 'JNOS keeps a temporary deferral and advances the reverse turn');
    $forwarder->tickNetrom($links, $node);
    $jnosInput("\x05\x06\x05FQ\r");
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'complete JNOS poll after duplicate');
    live_check(($forwarder->activePeers()[$jnos]['phase'] ?? '') === 'finished' && $readJnosBid() === $storedJnosBid,
        'JNOS ends the reverse turn without altering the stored duplicate');
    $forwarder->tickNetrom($links, $node);
    live_check(!$forwarder->usesNetrom($jnos) && $links->isConnected($jnos),
        'NET/ROM closes cleanly after the duplicate-only JNOS block');
    $pollText = array_slice($sent[$jnos], $previous);
    live_check(!preg_match('/(?:\A|\r)(?:FA |FB |FC |SP )/i', implode('', $pollText))
        && ($forwarder->selectScheduled($jnosPartner, $jnos, [$route], [$jnos])->bid_key ?? '') === $readyBid,
        'completed JNOS exchange offered no outbound mail and the eligible bulletin remains ready');

    $openReverseNetrom('[BPQ-6.0-B1FHIM$]');
    $otherDuplicate = $jnosInput("\x01\x02\x05" . $proposalBlock);
    live_wait($service, static fn() => $checkpointed($otherDuplicate), 'reject duplicate for a BPQ peer');
    live_check($pendingJnos() === "FS -\r", 'other B1 peers keep their existing duplicate response');
    $forwarder->tickNetrom($links, $node);
    $jnosInput("\x02\x03\x05FQ\r");
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'complete BPQ control exchange');
    $forwarder->tickNetrom($links, $node);

    $resendBid = strtoupper(bin2hex(random_bytes(5)));
    $retryProposal = str_replace($jnosBulletinBid, $resendBid, $proposal);
    $retryBlock = $retryProposal . sprintf("F> %02X\r", -array_sum(unpack('C*', $retryProposal)) & 0xff);
    $readResendBid = static fn() => $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE bid_key=%s",
        CM_FIDO_Packet_Bulletins::bids_table(), $resendBid), ARRAY_A);
    $openReverseNetrom();
    $rejectJnosReply = true;
    $lostOffer = $jnosInput("\x01\x02\x05" . $retryBlock);
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'interrupted JNOS offer');
    live_check(($readResendBid()['state'] ?? '') === 'receiving'
        && live_record($jnos, 'claim', $lostOffer)['state'] === 'claimed', 'lost JNOS proposal reply leaves an interrupted receive');
    $forwarder->tickNetrom($links, $node);
    $rejectJnosReply = false;
    $openReverseNetrom();
    $lostSession = live_record($jnos, 'claim', $lostOffer)['owner_session'];
    live_wait($service, static fn() => !is_file("$spool/$lostOffer.json"), 'discard interrupted JNOS frame');
    live_check($readResendBid() === null
        && live_record($jnos, 'claim', $lostOffer)['resolution'] === 'receive_failed'
        && $wpdb->get_var($wpdb->prepare("SELECT resolution FROM %i WHERE peer=%s AND owner_session=%s AND record_type='intent'", $journal,
            $jnos, $lostSession)) === 'receive_failed', 'fresh JNOS receiver retires the old reply and releases the abandoned BID');
    $resent = $jnosInput("\x01\x02\x05" . $retryBlock);
    live_wait($service, static fn() => $pendingJnos() !== '', 'accept JNOS reoffer');
    live_check($pendingJnos() === "FS +\r", 'JNOS reoffers the failed transfer with the ordinary B1 reply');
    $forwarder->tickNetrom($links, $node);
    $jnosInput("\x02\x03\x05" . $binary);
    live_wait($service, static fn() => $checkpointed($resent), 'commit the resent B1 bulletin');
    live_check(($readResendBid()['state'] ?? '') === 'quarantined' && $pendingJnos() === "FF\r",
        'the retried JNOS transfer commits and advances the turn');
    $forwarder->tickNetrom($links, $node);
    $jnosInput("\x03\x04\x05FQ\r");
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'complete the retried JNOS turn');
    $forwarder->tickNetrom($links, $node);

    foreach ($outbound as $bid => $row) {
        live_check($row === live_record($jnos, 'outbound', (string) $bid) && $row['state'] === 'queued',
            'recovery and reverse polls leave the separate outbound BID held');
    }
    live_check(CM_FIDO_FBB_Recovery_DB::listReceivingBids(0, 0, $jnos) === $receivedBids,
        'incomplete inbound BID reservation is preserved');

    $open = static function ($destination, $source) use ($spool, $finish, $log, $service): CM_FIDO_AXIP_Inbound_FBB {
        return new CM_FIDO_AXIP_Inbound_FBB($source, $destination, ['allow_binary'=>true,'use_b1'=>true],
            $spool, static fn($frame) => $frame['queue_id'], $finish, $log, $source, 'fixture:', $service);
    };
    $mailboxes = new CM_FIDO_NETROM_Inbound_FBB($node, 'KO4YAW-1');
    $network = cm_fido_axip_encode_address($inbound, false) . cm_fido_axip_encode_address($node, false) . "\x0f";
    $request = $network . "\x07\x02\0\0\x01\x04" . cm_fido_axip_encode_address('KO4YAW', false)
        . cm_fido_axip_encode_address($inbound, false) . pack('v', 15);
    live_check($mailboxes->receive($links, $inbound, $inbound, $request, '', $open) === true, 'verified inbound NET/ROM connect');
    $body = "[BPQ-6-B1F$]\rFF\r";
    $inId = $stage($inbound, $body);
    live_check($mailboxes->receive($links, $inbound, $inbound, $network . "\x1b\x01\0\0\x05" . $body, $inId, $open) === false,
        'inbound NET/ROM data stays staged during processing');
    live_wait($service, static fn() => !$service->hasActiveConversation($inbound), 'inbound mailbox');
    $mailbox = $mailboxes->peers()[$inbound]['mailbox'];
    live_check($mailbox->closing && str_ends_with($mailbox->output, "FQ\r") && !is_file("$spool/$inId.json"),
        'inbound circuit receives the supervised reply before closing');
    $mailboxes->reset($inbound);

    $mailbox = $open($node, $application);
    $fragment = $stage($application, '[BPQ');
    $mailbox->receive('[BPQ', ['queue_id'=>$fragment]);
    $last = $stage($application, "-6-B1F$]\rFF\r");
    $mailbox->receive("-6-B1F$]\rFF\r", ['queue_id'=>$last]);
    live_check(is_file("$spool/$fragment.json"), 'fragmented direct mailbox SID retained before checkpoint');
    $overlap = $stage($application, $signon);
    $otherLink = [];
    live_check($service->ownsMailbox($application)
        && cm_fido_axip_dispatch_node_fbb($forwarder, $service, $application, $signon, $overlap, true, $otherLink, $log)
        && $finish($overlap) && $otherLink === [], 'same-MAP mailbox retains ownership while the separate sign-on is handled');
    $alias = explode('-', $application)[0] . '-4';
    $connect = cm_fido_axip_encode_address('KO4YAW-1', false, true) . cm_fido_axip_encode_address($alias, true) . "\x3f";
    $response = '';
    live_check(cm_fido_axip_decline_mailbox_connect(cm_fido_ax25_inspect_frame($connect), static function (string $call, string $bytes) use ($alias, &$response): bool {
        $response = $bytes;
        return $call === $alias;
    }) && ord($response[14]) === 0x1F && cm_fido_axip_crc($response) === CM_FIDO_AXIP_FCS_RESIDUE
        && cm_fido_axip_decode_address(substr($response, 7, 7)) === 'KO4YAW-1' && $service->ownsMailbox($application),
        'competing alias receives DM on its own address pair while the original mailbox stays owned');
    live_wait($service, static fn() => !$service->hasActiveConversation($application), 'direct mailbox');
    live_check($mailbox->closing && !is_file("$spool/$fragment.json") && !is_file("$spool/$last.json"),
        'direct mailbox completes both fragments after durability');
    $mailbox->end();

    $text = new CM_FIDO_AXIP_Inbound_FBB($mbl, $node,
        ['callsign'=>explode('-', $mbl)[0], 'connect_script'=>"C 1 $mbl\rTEXTFORWARDING"],
        $spool, static fn($frame) => $frame['queue_id'], $finish, $log, $mbl, 'fixture:', $service);
    $textBody = "[BPQ-6-HM$]\rF>\r";
    $textId = $stage($mbl, $textBody);
    $text->receive($textBody, ['queue_id'=>$textId]);
    live_wait($service, static fn() => !$service->hasActiveConversation($mbl), 'MBL pickup');
    live_check($text->closing && str_ends_with($text->output, "*** DONE\r") && !is_file("$spool/$textId.json"),
        'MBL reverse pickup returns to the parent and closes when there is no queued mail');
    $text->end();

    $inlineCheckpoint = hash('sha256', 'checkpoint:' . $inline);
    live_check(CM_FIDO_FBB_Recovery_DB::saveCheckpoint($inline, ['peer'=>$inline, 'phase'=>'receiving',
        'pending_queue_ids'=>['old unmatched frame']]), 'compatibility mailbox has unmatched recovery data');
    $inlineMail = new CM_FIDO_AXIP_Inbound_FBB($inline, $node, ['allow_binary'=>true,'use_b1'=>true],
        $spool, static fn($frame) => $frame['queue_id'], $finish, $log, $inline, durableFallback:true);
    $inlineQuit = "[BPQ-6-B1F$]\rFQ\r";
    $inlineId = $stage($inline, $inlineQuit);
    $inlineMail->receive($inlineQuit, ['queue_id'=>$inlineId]);
    $inlineMail->end();
    $inlineHeld = $wpdb->get_var($wpdb->prepare("SELECT record_id FROM %i WHERE peer=%s AND record_type='checkpoint' AND state='held'",
        $journal, $inline));
    live_check($inlineMail->closing && live_record($inline, 'claim', $inlineId)['resolution'] === 'checkpoint_committed'
        && !is_file("$spool/$inlineId.json") && !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($inline)
        && is_string($inlineHeld) && $inlineHeld !== $inlineCheckpoint, 'compatibility mailbox also completes while the old checkpoint stays held');

    // Drop a live child during a fragmented exchange and open a fresh link.
    $partial = $stage($crash, "BBS\r[BPQ");
    $service->handleInformation($crash, "BBS\r[BPQ", $partial, null);
    live_wait($service, static fn() => (live_record($crash, 'intent')['state'] ?? '') === 'resolved', 'partial checkpoint');
    $transport = $children->getValue($pool->getValue($service))[$crash]['child'];
    live_check($transport->signal(9), 'terminated a supervised receiver during a partial exchange');
    live_wait($service, static fn() => !$service->hasActiveConversation($crash), 'abrupt exit');
    $service->onLinkConnected($crash);
    $fresh = $stage($crash, "BBS\r");
    $service->handleInformation($crash, "BBS\r", $fresh, null);
    live_wait($service, static fn() => !is_file("$spool/$partial.json") && !is_file("$spool/$fresh.json")
        && (live_record($crash, 'claim', $fresh)['resolution'] ?? '') === 'checkpoint_committed', 'recover the fragmented exchange');
    live_check(count($sent[$crash]) === 2 && live_record($crash, 'claim', $partial)['resolution'] === 'receive_failed'
        && live_record($crash, 'claim', $fresh)['resolution'] === 'checkpoint_committed',
        'new link discards the abandoned input and sends only its own greeting');
    $service->stop($crash);

    $failId = $stage($failed, "BBS\r");
    $service->handleInformation($failed, "BBS\r", $failId, null);
    $unknownId = $stage($uncertain, "BBS\r");
    $service->handleInformation($uncertain, "BBS\r", $unknownId, null);
    live_check(CM_FIDO_FBB_Recovery_DB::acquireMaintenance($blocked), 'fixture holds competing peer lock');
    $blockedId = $stage($blocked, "BBS\r");
    $service->handleInformation($blocked, "BBS\r", $blockedId, null);
    live_wait($service, static fn() => !$service->busy(), 'failed receiver cleanup');
    live_check(is_file("$spool/$failId.json") && live_record($failed, 'claim')['state'] === 'claimed',
        'failed spool cleanup leaves the claim unresolved');
    live_check(is_file("$spool/$unknownId.json") && count($sent[$uncertain]) === 1
        && live_record($uncertain, 'intent')['state'] === 'uncertain', 'unknown send is never replayed or cleaned');
    live_check(is_file("$spool/$blockedId.json") && !isset($sent[$blocked]) && !live_record($blocked, 'claim'),
        'competing owner prevents sends and cleanup');
} finally {
    $service->shutdown();
    $runtime = get_option('cm_fido_packet_forwarding_runtime', []);
    if (isset($runtime[$jnos])) {
        unset($runtime[$jnos]);
        update_option('cm_fido_packet_forwarding_runtime', $runtime, false);
    }
    CM_FIDO_FBB_Recovery_DB::releaseOwner($blocked);
    fbb_test_cleanup(...$peers);
    foreach ($outboxIds as $id) {
        $wpdb->delete(CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(), ['outgoing_id'=>$id]);
        $wpdb->delete(CM_FIDO_Packet_Bulletins::outgoing_table(), ['id'=>$id]);
    }
    if ($receivingBid !== '') $wpdb->delete(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key'=>$receivingBid]);
    foreach (array_filter([$jnosBulletinBid, $resendBid]) as $bid) {
        $wpdb->delete(CM_FIDO_Packet_Bulletins::events_table(), ['bid_key'=>$bid]);
        $wpdb->delete(CM_FIDO_Packet_Bulletins::quarantine_table(), ['bid'=>$bid]);
        $wpdb->delete(CM_FIDO_Packet_Bulletins::incoming_table(), ['bid_key'=>$bid]);
        $wpdb->delete(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key'=>$bid]);
    }
    foreach (glob($spool . '/*.json') ?: [] as $file) unlink($file);
    foreach (glob($spool . '/.fbb-sessions/*') ?: [] as $file) unlink($file);
    @rmdir($spool . '/.fbb-sessions');
    rmdir($spool);
}
