<?php
declare(strict_types=1);

// Production routing, spooling and PHP child processes with in-memory AX.25 links.
// No listeners, external peers, scheduled forwarding or remote mailbox writes.
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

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
$peers = array_map('fbb_test_peer', [15, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
[$direct, $reverse, $net, $inbound, $failed, $uncertain, $blocked, $application, $mbl, $crash, $jnos] = $peers;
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
    static function ($peer, $diagnostic) use (&$forwarder) { $forwarder->failReverse($peer, $diagnostic); });
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $send, $log,
    [$service, 'beginFbbConversation'], [$service, 'stop']);
$handled = [];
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
        && end($sent[$reverse]) === "FF\r", 'outbound prompt and reverse request remain parent-owned');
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
    $openJnos = static function () use (
        $jnos, $node, $jnosHeader, $jnosInput, $forwarder, $links, $sessions, $circuits, &$sent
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
        $previous = count($sent[$jnos] ?? []);
        $jnosInput("\0\0\x05" . '[JNOS-2.0r-rc2-B1FHIM$]' . "\rde TEST>\r");
        live_check($forwarder->isAwaitingReverseSidAck($jnos) && count($sent[$jnos]) === $previous + 1,
            'JNOS receives our B1 SID separately from FF');
        $forwarder->tickNetrom($links, $node);
        $forwarder->receiveNetrom($jnos, $jnosHeader . "\0\x01\x06");
        $forwarder->tickNetrom($links, $node);
        live_check($forwarder->reverseMode($jnos) === 'FA' && end($sent[$jnos]) === "FF\r",
            'JNOS SID acknowledgment opens the FA reverse turn');
    };
    $failuresForJnos = static function () use ($jnos, &$events): array {
        return array_values(array_filter($events, static fn(array $e): bool =>
            $e['event'] === 'packet_fbb_outbound_session_failed' && ($e['peer'] ?? '') === $jnos));
    };
    $openJnos();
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

    $openJnos();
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
    $openJnos();
    $retry = $jnosInput("\x01\x02\x05FF\r");
    $child = $children->getValue($pool->getValue($service))[$jnos]['child'];
    $deadline = microtime(true) + 10;
    while ($child->status()['running'] && microtime(true) < $deadline) usleep(5000);
    live_check(!$child->status()['running'], 'held JNOS receiver exits before its next supervision tick');
    live_wait($service, static fn() => !$service->hasActiveConversation($jnos), 'JNOS recovery refusal');
    $failures = $failuresForJnos();
    live_check(count($failures) === 2 && $failures[1]['reason'] === 'reverse_receiver_failed'
        && $failures[1]['diagnostic'] === 'reconciliation_required' && $forwarder->reverseMode($jnos) === null
        && is_file("$spool/$held.json") && is_file("$spool/$retry.json") && !live_record($jnos, 'claim', $retry),
        'JNOS recovery refusal reports its cause and preserves existing and new frames');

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

    // Drop a live child during a fragmented exchange. The next link must
    // preserve the partial checkpoint rather than treating it as new input.
    $partial = $stage($crash, "BBS\r[BPQ");
    $service->handleInformation($crash, "BBS\r[BPQ", $partial, null);
    live_wait($service, static fn() => (live_record($crash, 'intent')['state'] ?? '') === 'resolved', 'partial checkpoint');
    $transport = $children->getValue($pool->getValue($service))[$crash]['child'];
    live_check($transport->signal(9), 'terminated a supervised receiver during a partial exchange');
    live_wait($service, static fn() => !$service->hasActiveConversation($crash), 'abrupt exit');
    $service->onLinkConnected($crash);
    $fresh = $stage($crash, "BBS\r");
    $service->handleInformation($crash, "BBS\r", $fresh, null);
    live_wait($service, static fn() => !$service->hasActiveConversation($crash), 'recovery gate');
    live_check(is_file("$spool/$partial.json") && is_file("$spool/$fresh.json")
        && count($sent[$crash]) === 1 && live_record($crash, 'claim', $partial)['state'] === 'claimed'
        && CM_FIDO_FBB_Recovery_DB::loadCheckpoint($crash)['pending_queue_ids'] === [$partial],
        'new link cannot overwrite a dead receiver checkpoint or replay its greeting');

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
    CM_FIDO_FBB_Recovery_DB::releaseOwner($blocked);
    fbb_test_cleanup(...$peers);
    foreach (glob($spool . '/*.json') ?: [] as $file) unlink($file);
    foreach (glob($spool . '/.fbb-sessions/*') ?: [] as $file) unlink($file);
    @rmdir($spool . '/.fbb-sessions');
    rmdir($spool);
}
