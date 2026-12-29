<?php
declare(strict_types=1);

// Disposable WordPress, real receiver children and AX.25 frames in memory only.
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-retire-receiver.php';

function check_b2_retry(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$node = 'KO4YAW-7';
$peer = 'KC2NJV-8';
$bid = '21305_KC2NJV';
$duplicates = ['32682_LU9DCE', '19459_VA2OPS', '32684_LU9DCE', '29383_N4SD'];
$table = CM_FIDO_Packet_Bulletins::bids_table();
$reservation = static fn(?string $key = null) => $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE bid_key=%s', $table, $key ?? $bid), ARRAY_A);
if (CM_FIDO_FBB_Recovery_DB::listPeer($peer) || array_filter(array_map($reservation, [$bid, ...$duplicates]))) {
    throw new RuntimeException('The disposable site already has data for this exact fixture.');
}
$spool = sys_get_temp_dir() . '/axip-b2-retry-' . bin2hex(random_bytes(8));
if (!mkdir($spool, 0700)) throw new RuntimeException('Cannot create fixture spool.');
$usage = cm_fido_axip_spool_usage($spool);
$links = new CM_FIDO_AX25_Link_Engine($node, 1, '');
$header = cm_fido_axip_encode_address($node, false) . cm_fido_axip_encode_address($peer, true);
$wire = $events = [];
$ack = null;
$log = static function (array $event) use (&$events): void { $events[] = $event; };
$sendFrame = static function (string $destination, string $frame) use ($peer, &$wire, &$ack): bool {
    if ($destination !== $peer) throw new RuntimeException('Unexpected fixture peer.');
    $control = ord($frame[14]);
    if (($control & 1) === 0 && ($frame[15] ?? null) === "\xf0") {
        $wire[] = substr($frame, 16, -2);
        $ack = (((($control >> 1) & 7) + 1) & 7) << 5;
    }
    return true;
};
$receive = static function (string $frame) use ($peer, $node, $links, $sendFrame, $log): void {
    $links->handle(['source'=>$peer, 'destination'=>$node, 'address_count'=>2, 'frame'=>$frame],
        $peer, $sendFrame, $log);
};
$sendText = static function (string $destination, string $bytes) use ($links, &$forwarder): bool {
    return $forwarder->queueDirectAxipText($destination, $bytes, $links);
};
$finish = static function (string $id) use ($spool, &$usage): bool {
    return cm_fido_axip_finish_spool($spool, $usage, $id, false);
};
$service = new CM_FIDO_AXIP_FBB_Service($wpRoot, 'localhost', $spool, $node, $sendText, $finish, $log,
    static function (string $call) use (&$forwarder): void { $forwarder->completeReverse($call); },
    static function (string $call, string $reason) use (&$forwarder): void { $forwarder->failReverse($call, $reason); },
    static function (string $call) use (&$forwarder): void { $forwarder->reverseReceiverReady($call); });
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $sendText, $log, abandonIncoming: [$service, 'stop'],
    journal: true, environment: [$wpRoot, 'localhost'], retireFrame: $finish,
    startReverseReceiver: Closure::fromCallable([$service, 'prepareReverse']));
$session = new ReflectionProperty($forwarder, 'sessions');
$entries = new ReflectionProperty($service, 'peers');
if (PHP_VERSION_ID < 80100) {
    $session->setAccessible(true);
    $entries->setAccessible(true);
}
$wait = static function (callable $done, string $label) use ($forwarder, $service, $links, $peer, $header, $sendFrame, $receive, $log, &$ack): void {
    $end = microtime(true) + 8;
    do {
        $forwarder->pumpApplications($links, static function (string $call, string $data, string $id, bool $netrom) use ($forwarder, $service): void {
            $handled = [];
            cm_fido_axip_dispatch_fbb($forwarder, $service, $call, $data, $id, $netrom, $handled);
        });
        $service->tick();
        $links->tick($sendFrame, $log, [$peer]);
        if ($ack !== null) {
            $receive($header . chr($ack | 1));
            $ack = null;
        }
        if ($done()) return;
        usleep(5000);
    } while (microtime(true) < $end);
    throw new RuntimeException("Timeout: $label");
};
$ingest = static function (string $text) use ($peer, $node, $header, $spool, &$usage, $links, $sendFrame, $log, $forwarder, $service, $finish): string {
    $link = $links->diagnostics($peer);
    $control = ($link['vs'] << 5) | ($link['vr'] << 1);
    $frame = ['destination'=>$node, 'source'=>$peer, 'control'=>$control, 'address_count'=>2,
        'digipeaters'=>[], 'frame'=>$header . chr($control) . "\xf0" . $text];
    $id = cm_fido_axip_spool($spool, $usage, $frame, ['callsign'=>$peer], ['127.0.0.1', 1], '1');
    $links->handle($frame, $peer, $sendFrame, $log, static function (string $call, string $bytes) use ($id, $forwarder, $service, $finish): void {
        $handled = [];
        cm_fido_axip_dispatch_fbb($forwarder, $service, $call, $bytes, $id, false, $handled);
        foreach (array_unique($handled) as $finished) $finish($finished);
    });
    return $id;
};
$open = static function (?object $message = null, bool $reverseDue = true) use ($receive, $header, $session, $peer, $forwarder, $ingest, $wait, &$wire): void {
    $receive($header . "\x3f");
    $session->setValue($forwarder, [$peer=>['phase'=>'waiting_prompt', 'reverse_due'=>$reverseDue, 'message'=>$message,
        'partner'=>['callsign'=>'KC2NJV', 'request_reverse'=>true, 'allow_binary'=>true, 'use_b2'=>true, 'reverse_timeout'=>180], 'script'=>['commands'=>[]],
        'remote_sid'=>'', 'buffer'=>'', 'started_at'=>microtime(true)]]);
    $before = count($wire);
    $ingest("[BPQ-6.0.26.1-B2FWIHJM$]\rde KC2NJV>\r");
    $wait(static function () use (&$wire, $before): bool { return count($wire) >= $before + 2; }, 'B2 reverse sign-on');
    if ($message === null) {
        check_b2_retry(end($wire) === "FF\r", 'ready receiver requests a B2 reverse turn');
    } else {
        check_b2_retry(str_starts_with(end($wire), 'FC EM ' . $message->bid_key . ' '), 'local fixture offers one message before the combined reply');
    }
};
$offer = static function (string $block, string $reply) use ($ingest, $wait, &$wire): string {
    $before = count($wire);
    $id = $ingest($block);
    $wait(static function () use (&$wire, $before): bool { return count($wire) > $before; }, 'proposal reply on AX.25');
    check_b2_retry($wire[$before] === $reply, 'AX.25 transmits ' . trim($reply));
    return $id;
};
$stop = static function () use ($service, $peer, $wait, $forwarder): void {
    $service->stop($peer);
    $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'old receiver exits and releases ownership');
    $forwarder->onLinkDisconnected($peer, 'link_disconnected');
};

// The exact proposal bytes occur both alone and after "FS -" in the supplied spool capture.
$block = "FC EM 21305_KC2NJV 726 491 0\rF> C3\r";
$partialBid = 'B2' . strtoupper(bin2hex(random_bytes(4)));
$secondBid = 'B2' . strtoupper(bin2hex(random_bytes(4)));
$outbox = CM_FIDO_Packet_Bulletins::outgoing_table();
$outIds = [];
$storedDuplicates = [];
$quarantine = CM_FIDO_Packet_Bulletins::quarantine_table();
$utc = gmdate('Y-m-d H:i:s');
$seedOutbound = static function () use ($wpdb, $outbox, $utc, &$outIds): object {
    $outBid = strtoupper(bin2hex(random_bytes(5)));
    $queued = ['bid_key'=>$outBid, 'message_type'=>'P', 'from_user_id'=>0, 'route_lines'=>'', 'raw_headers'=>'',
        'raw_message'=>"MID: $outBid\r\nTO: TEST\r\nBODY: 4\r\n\r\ntest", 'route_peer'=>'KC2NJV', 'route_target'=>'TEST',
        'from_callsign'=>'KO4YAW', 'to_callsign'=>'TEST', 'subject'=>'Off-air duplicate fixture', 'state'=>'ready_route',
        'last_error'=>'', 'created_at'=>$utc, 'updated_at'=>$utc];
    check_b2_retry($wpdb->insert($outbox, $queued) === 1, 'seed the disposable outbound duplicate');
    $queued['id'] = (int) $wpdb->insert_id;
    $outIds[] = $queued['id'];
    return (object) $queued;
};
try {
    $originalOffer = $seedOutbound();
    $open($originalOffer);
    $original = $offer("FS -\r" . $block, "FS +\r");
    $turn = array_values(array_filter($events, static fn(array $event): bool => $event['event'] === 'packet_fbb_reverse_requested'));
    check_b2_retry(($turn[0]['request_sent'] ?? null) === false && $wpdb->get_var($wpdb->prepare(
        'SELECT state_detail FROM %i WHERE id=%d', $outbox, $originalOffer->id)) === 'remote_duplicate',
        'the combined captured reply skips the local duplicate and accepts the peer-initiated B2 turn without FF');
    $row = $reservation();
    check_b2_retry(($row['state'] ?? '') === 'receiving' && is_file("$spool/$original.json"),
        'the captured offer reserves the BID and retains its frame before payload');
    $stop();

    $admins = get_users(['role'=>'administrator', 'fields'=>'ID', 'number'=>1]);
    $actor = (int) ($admins[0] ?? 0);
    $preview = CM_FIDO_FBB_Retire_Receiver::run($peer, $original, $spool, null, '', $actor);
    CM_FIDO_FBB_Retire_Receiver::run($peer, $original, $spool, $preview['preview_token'], 'Off-air pre-update archive.', $actor);
    check_b2_retry($reservation() === $row, 'the operator archive leaves the exact reservation in place');

    $open();
    $different = "FC EM $bid 727 491 0\r";
    $offer($different . sprintf("F> %02X\r", -array_sum(unpack('C*', $different)) & 0xff), "FS =\r");
    $continued = $offer($block, "FS +\r");
    $continuedRow = $reservation();
    check_b2_retry($continuedRow['state'] === 'receiving' && $continuedRow['received_at'] === $row['received_at']
        && $continuedRow['receiver_session'] !== $row['receiver_session'], 'the matching offer renews the reservation for the new owner');
    $wait(static fn(): bool => $entries->getValue($service)[$peer]['current'] === null, 'proposal checkpoint and local reply receipt');
    $aged = $entries->getValue($service);
    $aged[$peer]['last'] -= 121;
    $entries->setValue($service, $aged);
    $service->tick();
    check_b2_retry($service->hasActiveConversation($peer) && $reservation() === $continuedRow,
        'the supervised receiver honors the configured reverse timeout beyond 120 seconds');
    $aged[$peer]['last'] -= 60;
    $entries->setValue($service, $aged);
    $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'idle receiver exits after the body fails to arrive');
    check_b2_retry(in_array('receiver_idle_timeout', array_column($events, 'diagnostic'), true),
        'an accepted proposal with no body reports the reverse receiver idle timeout');

    $open();
    $retired = array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer), static fn(array $record): bool =>
        $record['frame_id'] === $continued && $record['resolution'] === 'receive_failed');
    $wait(static fn(): bool => !is_file("$spool/$continued.json"), 'discard the old offer frame');
    check_b2_retry($retired !== [] && $reservation() === null, 'a proposal-only failure releases its reservation and starts a fresh turn');
    $offer($block, "FS +\r");

    // The capture ends after the proposal. Generate a valid independent B2 message of the advertised sizes.
    $entropy = '';
    for ($i = 0; $i < 9; ++$i) $entropy .= base64_encode(hash('sha256', 'KC2NJV B2 fixture ' . $i, true));
    $body = substr($entropy, 0, 393) . str_repeat(' ', 202) . "\r\n";
    $message = "MID: $bid\r\nDate: 2026/12/29 02:15\r\nType: Bulletin\r\nFrom: KC2NJV\r\nTo: ?TEST@WW\r\nSubject: Off-air B2 fixture\r\nBody: 597\r\n\r\n" . $body;
    $compressed = (new CM_FIDO_FBB_Encoder())->encode($message, true, true);
    check_b2_retry(strlen($message) === 726 && strlen($compressed) === 491, 'synthetic payload matches both captured sizes');
    $binaryHeader = "Off-air B2 fixture\0" . "000000\0";
    $data = "\x01" . chr(strlen($binaryHeader)) . $binaryHeader;
    foreach (str_split($compressed, 240) as $chunk) $data .= "\x02" . chr(strlen($chunk)) . $chunk;
    $data .= "\x04" . chr(-array_sum(unpack('C*', $compressed)) & 0xff);
    foreach (str_split($data, 171) as $part) $ingest($part);
    $wait(static fn(): bool => ($reservation()['state'] ?? '') === 'quarantined', 'B2 message committed to the fixture quarantine');
    $wait(static function () use (&$wire): bool { return end($wire) === "FF\r"; }, 'post-payload FF');
    $committed = $reservation();
    check_b2_retry($committed['storage_id'] !== null, 'the peer reoffers the BID and the fresh transfer is stored');

    // Model LinBPQ 6.0.26.1: after an all-rejected FS, it waits for FF before offering more or sending FQ.
    $duplicateLines = '';
    foreach ($duplicates as $duplicate) {
        if ($wpdb->insert($table, ['bid_key'=>$duplicate, 'message_type'=>'B', 'state'=>'stored',
            'storage_type'=>'bulletin', 'source_map_peer'=>$peer, 'received_at'=>$utc, 'updated_at'=>$utc]) !== 1) {
            throw new RuntimeException('Cannot seed an already received bulletin BID.');
        }
        $storedDuplicates[$duplicate] = $reservation($duplicate);
        $duplicateLines .= "FC EM $duplicate 726 491 0\r";
    }
    $before = count($wire);
    $ingest($duplicateLines . sprintf("F> %02X\r", -array_sum(unpack('C*', $duplicateLines)) & 0xff));
    $wait(static function () use (&$wire, $before): bool { return count($wire) > $before; }, 'four-duplicate proposal reply');
    if ($wire[$before] === "FS ----\r") {
        $wait(static fn(): bool => $entries->getValue($service)[$peer]['current'] === null, 'duplicate reply reaches the idle receiver');
        $aged = $entries->getValue($service);
        $aged[$peer]['last'] -= 181;
        $entries->setValue($service, $aged);
        $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'duplicate-only receiver shuts down');
        check_b2_retry(!in_array('receiver_idle_timeout', array_column($events, 'diagnostic'), true),
            'duplicate-only B2 reply must advance the turn before receiver_idle_timeout');
    }
    check_b2_retry($wire[$before] === "FS ----\rFF\r", 'all four duplicate marks and the next turn go out in a single AX.25 write');
    $ingest("FQ\r");
    $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'B2 receiver finishes after peer quit');
    check_b2_retry(in_array('packet_fbb_reverse_completed', array_column($events, 'event'), true)
        && $reservation() === $committed, 'the reverse poll completes and the committed personal BID stays unchanged');
    foreach ($storedDuplicates as $duplicate => $stored) {
        check_b2_retry($reservation($duplicate) === $stored, "duplicate $duplicate stays unchanged");
    }

    foreach ([true, false] as $reverseDue) {
        $open($seedOutbound(), $reverseDue);
        $before = count($wire);
        $replyId = $ingest("FS -\r\r");
        $paddingId = $ingest("\n\t ");
        $wait(static function () use (&$wire, $before): bool { return count($wire) > $before; }, 'turn after a padded duplicate refusal');
        check_b2_retry(!is_file("$spool/$replyId.json") && !is_file("$spool/$paddingId.json"),
            'retire the consumed duplicate reply and its blank padding');
        check_b2_retry($wire[$before] === ($reverseDue ? "FF\r" : "FQ\r"),
            $reverseDue ? 'padding does not suppress a due reverse turn' : 'padding does not start an unscheduled reverse turn');
        if ($reverseDue) {
            $ingest("FQ\r");
            $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'padded reply followed by peer quit');
        }
        $stop();
    }

    $open($seedOutbound(), false);
    $before = count($wire);
    $ingest("FS -\rFC");
    $ingest(" ");
    $ingest(substr($block, 3));
    $wait(static function () use (&$wire, $before): bool { return count($wire) > $before; }, 'fragmented peer-initiated offer');
    check_b2_retry($wire[$before] === "FS -\rFF\r" && $reservation() === $committed,
        'fragmented FC with a separate space reaches the reverse receiver intact');
    $ingest("FQ\r");
    $wait(static fn(): bool => !$service->hasActiveConversation($peer), 'fragmented offer followed by peer quit');
    $stop();

    $open();
    $partialOffer = "FC EM $bid 726 491 0\rFC EM $partialBid 726 491 0\rFC EM $secondBid 726 491 0\r";
    $partialBlock = $partialOffer . sprintf("F> %02X\r", -array_sum(unpack('C*', $partialOffer)) & 0xff);
    $partial = $offer($partialBlock, "FS -++\r");
    $partialBody = $ingest("\x01" . chr(strlen($binaryHeader)) . $binaryHeader . "\x02\x08abc");
    $wait(static fn(): bool => !empty(CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer)['record_buffer_base64']), 'partial binary data checkpoint');
    $stop();
    $open();
    $wait(static fn(): bool => !is_file("$spool/$partial.json") && !is_file("$spool/$partialBody.json"), 'discard interrupted B2 frames');
    check_b2_retry($reservation($partialBid) === null && $reservation($secondBid) === null
        && $reservation() === $committed, 'interrupted B2 block releases both unfinished offers and preserves the committed duplicate');
    $offer($partialBlock, "FS -++\r");
    check_b2_retry(($reservation($partialBid)['state'] ?? null) === 'receiving'
        && ($reservation($secondBid)['state'] ?? null) === 'receiving', 'BPQ can immediately reoffer both BIDs without a restart offset');
    $storedCopy = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', $quarantine, $committed['storage_id']), ARRAY_A);
    unset($storedCopy['id']);
    $storedCopy['bid'] = $secondBid;
    check_b2_retry($wpdb->insert($quarantine, $storedCopy) === 1, 'model stored mail with an interrupted ledger update');
    $storedCopyId = (int) $wpdb->insert_id;
    $stop();
    $open();
    check_b2_retry($reservation($partialBid) === null && ($reservation($secondBid)['state'] ?? null) === 'stored'
        && (int) $reservation($secondBid)['storage_id'] === $storedCopyId, 'verified existing storage remains a duplicate and only the empty BID is released');
    $stop();
    $journal = CM_FIDO_FBB_Recovery_DB::table();
    $checkpointId = hash('sha256', 'checkpoint:' . $peer);
    $broken = '{"incomplete":';
    check_b2_retry($wpdb->update($journal, ['payload'=>$broken, 'state'=>'current'], ['record_id'=>$checkpointId]) === 1,
        'seed a corrupt B2 recovery checkpoint');
    $orphan = $wpdb->insert($table, ['bid_key'=>$partialBid, 'message_type'=>'', 'storage_type'=>'incoming',
        'state'=>'receiving', 'source_map_peer'=>$peer, 'receiver_session'=>bin2hex(random_bytes(16)),
        'received_at'=>$utc, 'updated_at'=>$utc]);
    check_b2_retry($orphan === 1, 'seed an FC reservation from before an interrupted checkpoint write');
    $open();
    $offer($partialBlock, "FS -+-\r");
    check_b2_retry($wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND record_type='checkpoint' AND state='held'",
        $journal, $peer)) === $broken && $reservation($partialBid)['receiver_session'] !== '',
        'FC accepts the orphaned BID while the old raw checkpoint remains held');
} finally {
    $service->shutdown();
    CM_FIDO_AXIP_Application::reap(true);
    $wpdb->delete($quarantine, ['bid'=>$bid]);
    $wpdb->delete($quarantine, ['bid'=>$secondBid]);
    $wpdb->delete(CM_FIDO_Packet_Bulletins::incoming_table(), ['bid_key'=>$bid]);
    $wpdb->delete(CM_FIDO_Packet_Bulletins::events_table(), ['bid_key'=>$bid]);
    $wpdb->delete($table, ['bid_key'=>$bid]);
    $wpdb->delete($table, ['bid_key'=>$partialBid]);
    $wpdb->delete($table, ['bid_key'=>$secondBid]);
    foreach (array_keys($storedDuplicates) as $duplicate) {
        $wpdb->delete(CM_FIDO_Packet_Bulletins::events_table(), ['bid_key'=>$duplicate]);
        $wpdb->delete($table, ['bid_key'=>$duplicate]);
    }
    foreach ($outIds as $outId) $wpdb->delete($outbox, ['id'=>$outId]);
    fbb_test_cleanup($peer);
    foreach (glob("$spool/*.json") as $file) unlink($file);
    if (is_dir("$spool/.fbb-sessions")) rmdir("$spool/.fbb-sessions");
    rmdir($spool);
}
