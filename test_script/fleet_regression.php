<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$wpRoot || !is_file($wpRoot . '/wp-load.php')) {
    throw new RuntimeException('Set CM_FIDO_TEST_WP_ROOT to a disposable WordPress installation.');
}
require $wpRoot . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-data.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-session.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-js8-port.php';

function fleet_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

$token = strtoupper(bin2hex(random_bytes(4)));
$now = strtotime('2026-12-30T23:59:00Z');
$round = 'R20261230';
$games = $users = [];
$before = get_option(CM_FIDO_Fleet::RF_OPTION, false);
$make = static function (string $player, int $seats, string $suffix) use (&$games, $token, $now): int {
    $id = CM_FIDO_Fleet::create($player, $seats, $token . $suffix, $now);
    $games[] = $id;
    return $id;
};
$profiles = $wpdb->prefix . 'cm_fido_packet_users';
$claims = $wpdb->prefix . 'cm_fido_packet_callsigns';
$call = 'T8' . substr($token, 0, 6);
$radioMessage = static function (string $body) use ($call, $now): array {
    $text = 'TEST1 MSG ' . $body . ' ♢';
    return ['type' => 'RX.DIRECTED', 'value' => $call . ': ' . $text,
        'params' => ['FROM' => $call, 'TO' => 'TEST1', 'CMD' => ' MSG', 'TEXT' => $text, 'UTC' => $now * 1000]];
};
try {
    for ($n = 0; $n < 3; ++$n) {
        $id = wp_insert_user(['user_login' => 'fleet_' . $token . '_' . $n,
            'user_pass' => 'FixtureFleet12', 'role' => 'subscriber']);
        fleet_check(is_int($id), 'created disposable verified-player fixture');
        $users[] = $id;
        $wpdb->insert($profiles, ['user_id' => $id, 'callsign' => $n === 0 ? $call : '', 'approval_status' => 'approved',
            'updated_at' => gmdate('Y-m-d H:i:s', $now)]);
    }
    $wpdb->insert($claims, ['user_id' => $users[0], 'callsign' => $call, 'callsign_key' => $call,
        'claim_status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s', $now)]);
    [$a, $b, $c] = array_map([CM_FIDO_Fleet::class, 'player'], $users);
    fleet_check($a === 'w' . $users[0] && $b && $c && CM_FIDO_Fleet::player(0) === null, 'verified account keys gate all entry points');
    $solo = $make($a, 1, 'SOLO');
    fleet_check(CM_FIDO_Fleet::create($a, 1, $token . 'SOLO', $now) === $solo, 'repeat game-creation request reuses the match');
    $soloView = CM_FIDO_Fleet::access($solo, $a, $now);
    fleet_check(count(array_keys($soloView['boards'][0]['cells'], 'S', true)) === 7
        && count(array_keys($soloView['boards'][1]['cells'], 'S', true)) === 0, 'solo shows only the caller’s seven fleet cells');
    $first = CM_FIDO_Fleet::access($solo, $a, $now, 'fire', [substr($round, 1), null, 0]);
    $duplicate = CM_FIDO_Fleet::access($solo, $a, $now, 'fire', [substr($round, 1), null, 0]);
    fleet_check($first['left'] === 1 && $duplicate['left'] === 1 && $first['ack']['result'] === null,
        'a repeated shot consumes no additional turn and the round keeps results pending');
    $second = CM_FIDO_Fleet::access($solo, $a, $now, 'fire', [substr($round, 1), null, 1]);
    $saved = json_decode($wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE id=%d', CM_FIDO_Fleet::table(), $solo)), true);
    fleet_check($second['left'] === 0 && $second['ack']['result'] !== null && count($saved['shots']) === 4,
        'solo resolves two human and two computer turns together');
    $over = CM_FIDO_Fleet_Commands::run($a, "FIRE $solo $round C1", $now, true);
    fleet_check(str_contains($over['text'], 'Daily turns used'), 'a third shot is refused');
    $newDay = CM_FIDO_Fleet::access($solo, $a, $now + 60);
    fleet_check($newDay['left'] === 2 && $newDay['round'] === '20261231', 'allowance resets at UTC midnight');
    $stale = CM_FIDO_Fleet_Commands::run($a, "FIRE $solo $round C1", $now + 60, true);
    fleet_check(str_contains($stale['text'], 'Round changed'), 'a delayed unused coordinate cannot spend tomorrow’s turn');

    $group = $make($a, 3, 'GROUP');
    $waiting = CM_FIDO_Fleet::access($group, $b, $now, 'join');
    fleet_check($waiting['phase'] === 'lobby' && $waiting['seat'] === 1, 'group remains in the lobby until all seats are filled');
    fleet_check(CM_FIDO_Fleet::access($group, $c, $now, 'join')['phase'] === 'active', 'third caller starts shared group match');
    $noTarget = CM_FIDO_Fleet_Commands::run($a, "FIRE $group $round C1", $now, true);
    fleet_check(str_contains($noTarget['text'], 'Choose an active opponent'), 'group shots require a target seat');
    $realShot = CM_FIDO_Fleet::access($group, $b, $now, 'fire', [substr($round, 1), 0, 1]);
    fleet_check($realShot['ack']['result'] === null && CM_FIDO_Fleet::access($group, $b, $now + 60)['latest'][0]['result'] !== null,
        'UTC rollover resolves submitted shots with absent players');
    $hidden = CM_FIDO_Fleet::access($group, $c, $now + 60);
    fleet_check(!in_array('S', $hidden['boards'][0]['cells'], true) && $hidden['latest'] === [], 'group view hides opposing fleets and private shot history');

    $race = $make($a, 2, 'RACE');
    CM_FIDO_Fleet::access($race, $b, $now, 'join');
    $processes = [];
    foreach (['A1', 'B1', 'C1'] as $coord) {
        $command = "FIRE $race $round $coord";
        $process = proc_open([PHP_BINARY, '-r', 'require getenv("CM_FIDO_TEST_WP_ROOT") . "/wp-load.php";
            echo CM_FIDO_Fleet_Commands::run($argv[1], $argv[2], (int) $argv[3], true)["text"];',
            $a, $command, (string) $now], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes);
        fleet_check(is_resource($process), 'started independent turn submission');
        $processes[] = [$process, $pipes[1]];
    }
    $accepted = 0;
    foreach ($processes as [$process, $output]) {
        $accepted += (int) str_contains(stream_get_contents($output), 'ACCEPTED');
        fclose($output);
        fleet_check(proc_close($process) === 0, 'independent turn submission exited cleanly');
    }
    fleet_check($accepted === 2 && CM_FIDO_Fleet::access($race, $a, $now)['left'] === 0,
        'concurrent processes cannot spend more than two turns');

    $terminalRound = 'R' . gmdate('Ymd');
    $terminalNow = time();
    $terminalGame = CM_FIDO_Fleet::create($a, 1, $token . 'TERM', $terminalNow);
    $games[] = $terminalGame;
    $help = CM_FIDO_Fleet_Commands::run($a, 'HELP', $now)['text'];
    foreach (['', '?'] as $alias) {
        fleet_check(CM_FIDO_Fleet_Commands::run($a, $alias, $now)['text'] === $help, "help alias GAME $alias");
    }
    $radioHelp = CM_FIDO_Fleet_Commands::run($a, 'HELP', $now, true)['text'];
    fleet_check(!str_contains($radioHelp, "\n") && CM_FIDO_JS8_Mail::fitsRadio('GAME-RESULT FLEET ' . $radioHelp),
        'radio help stays compact');
    ob_start();
    (new ReflectionMethod(CM_FIDO_Fleet_Web::class, 'help'))->invoke(null);
    $guide = ob_get_clean();
    fleet_check(str_contains($guide, '<summary>How to play Signal Fleet</summary>')
        && str_contains($guide, '00:00 UTC') && str_contains($guide, 'GAME HELP JS8')
        && !str_contains($guide, '<form'), 'web help explains play without submitting actions');
    $station = ['bbs' => 'TEST1', 'bbs_name' => 'Test', 'callsign' => 'TEST1', 'node' => 'TEST'];
    $dispatch = new ReflectionMethod(CM_FIDO_Packet_Terminal_Session::class, 'dispatch');
    foreach (['telnet', 'ssh', 'web', 'axip', 'packet', 'bpq', 'vara'] as $mode) {
        $session = new CM_FIDO_Packet_Terminal_Session($station, $mode === 'telnet', '',
            in_array($mode, ['axip', 'packet', 'vara'], true), $mode === 'bpq', '', 0, $mode);
        (new ReflectionProperty($session, 'userId'))->setValue($session, $users[0]);
        (new ReflectionProperty($session, 'loginStage'))->setValue($session, '');
        (new ReflectionProperty($session, 'expert'))->setValue($session, true);
        $session->output = '';
        $dispatch->invoke($session, 'GAME');
        fleet_check(str_contains($session->output, 'Signal Fleet') && str_contains($session->output, 'GAME FLEET')
            && !str_contains($session->output, 'GAME NEW SOLO'), "$mode lists games without opening Fleet");
        $session->output = '';
        $dispatch->invoke($session, 'game fleet');
        fleet_check(str_contains($session->output, 'GAME NEW SOLO'), "$mode opens Fleet from the games list");
        if (in_array($mode, ['telnet', 'ssh', 'web'], true)) {
            $dispatch->invoke($session, 'NODE');
        }
        foreach (['GAME FLEET' => 'GAME NEW SOLO', 'GAME ?' => 'GAME NEW SOLO', 'HELP GAME' => 'HELP GAME FLEET', 'HELP GAME FLEET' => 'GAME NEW SOLO', 'help game fleet 2' => 'GAME FIRE', 'GAME HELP' => 'GAME NEW SOLO', 'GAME HELP PLAY' => '00:00 UTC',
            'GAME HELP JS8' => 'MSG GAME FLEET STATUS'] as $command => $expected) {
            $session->output = '';
            $dispatch->invoke($session, $command);
            fleet_check(str_contains($session->output, $expected), "$mode shows $command");
        }
        $session->output = '';
        $dispatch->invoke($session, "GAME FIRE $terminalGame $terminalRound C2");
        fleet_check(str_contains($session->output, '1 LEFT') && str_contains($session->output, 'C2 ACCEPTED'),
            "$mode terminal routes to the same saved shot");
        $session->output = '';
        $dispatch->invoke($session, "GAME FLEET FIRE $terminalGame $terminalRound C2");
        fleet_check(str_contains($session->output, '1 LEFT'), "$mode prefixed retry shares the legacy shot");
    }
    fleet_check(CM_FIDO_Fleet::access($terminalGame, $a, $terminalNow)['left'] === 1, 'all terminal entries shared one allowance');

    update_option(CM_FIDO_Fleet::RF_OPTION, '1', false);
    $radioSolo = $make($a, 1, 'RADIO');
    $body = "GAME FLEET FIRE $radioSolo $round B4";
    $request = CM_FIDO_Fleet_Commands::radioRequest($radioMessage($body), 'TEST1');
    fleet_check($request && CM_FIDO_Fleet_Commands::radioReply($request, $now) === '', 'radio rejects callers without an opt-in');
    fleet_check(str_starts_with(CM_FIDO_Fleet::setRadioPreference($a, true), 'JS8 play enabled'), 'approved linked callsign opts in');
    $card = ['portnum' => 7, 'driver' => 'js8', 'listen_only' => false, 'enabled' => 1,
        'js8_auto_query_reply' => true, 'station_query_callsign' => 'TEST1'];
    $worker = new CM_FIDO_JS8_Port($card, [], [], 'TEST1', 7);
    $set = static fn(string $name, $value) => (new ReflectionProperty($worker, $name))->setValue($worker, $value);
    $get = static fn(string $name) => (new ReflectionProperty($worker, $name))->getValue($worker);
    $receive = new ReflectionMethod($worker, 'receiveGame');
    $complete = new ReflectionMethod($worker, 'completeHeartbeat');
    $set('serviceCard', $card);
    $set('autoQueries', true);
    $socket = fopen('php://temp', 'w+');
    $set('socket', $socket);
    $checks = ['STATION.CONFIG' => ['params' => ['TX_ENABLED' => true, 'HB_TIMER_ACTIVE' => false, 'HBACK' => false, 'AUTO_REPLY' => false]],
        'STATION.CALLSIGN' => ['value' => 'TEST1'], 'RIG.PTT_STATUS' => ['params' => ['PTT' => false]],
        'TX.QUEUE_DEPTH' => ['params' => ['DEPTH' => 0]], 'TX.TEXT' => ['value' => '']];
    fleet_check($receive->invoke($worker, $radioMessage($body), $now) && $get('query')['game'] === 'FLEET',
        'complete directed MSG enters the shared GAME namespace and RF queue');
    $job = $get('query');
    $set('query', null);
    $set('checks', $checks);
    $set('job', $job);
    $complete->invoke($worker, $now, $card);
    rewind($socket);
    $wire = json_decode(trim(stream_get_contents($socket)), true);
    fclose($socket);
    fleet_check(($wire['type'] ?? '') === 'TX.SEND_MESSAGE' && str_starts_with($wire['value'], "$call MSG GAME-RESULT FLEET ")
        && str_contains($wire['value'], 'B4 ACCEPTED'), 'off-air JS8 preflight produces a directed MSG acknowledgement after committing');
    fleet_check(CM_FIDO_Fleet::access($radioSolo, $a, $now)['left'] === 1
        && str_contains(CM_FIDO_Fleet_Commands::radioReply($request, $now), '1 LEFT'), 'RF retry and web status read the same saved shot');
    $ownBoard = CM_FIDO_Fleet_Commands::radioRequest($radioMessage("GAME FLEET BOARD $radioSolo P1"), 'TEST1');
    fleet_check(str_ends_with(CM_FIDO_Fleet_Commands::radioReply($ownBoard, $now), 'ABCDE ...../...../...../...../.....'),
        'RF board recovery keeps even the requesting player’s fleet positions off the air');
    $bad = $radioMessage($body);
    $bad['params']['TEXT'] = str_replace(' ♢', '', $bad['params']['TEXT']);
    fleet_check(CM_FIDO_Fleet_Commands::radioRequest($bad, 'TEST1') === null, 'partial JS8 messages cannot make moves');
    $future = CM_FIDO_Fleet_Commands::radioRequest($radioMessage('GAME CHESS STATUS 42'), 'TEST1');
    fleet_check($future['game'] === 'CHESS' && str_contains(CM_FIDO_Fleet_Commands::radioReply($future, $now), 'UNKNOWN GAME'),
        'another game identifier is parsed separately from Fleet');
    $modem = new CM_FIDO_JS8Modem_API();
    (new ReflectionProperty($modem, 'phase'))->setValue($modem, 'ready');
    $notify = static function (array $integrity) use ($modem, $call, $body, $now): array {
        $payload = ['source' => $call, 'destination' => 'TEST1', 'command' => 'MSG', 'text' => $body,
            'structurally_complete' => true, 'integrity' => $integrity, 'last_slot_utc' => gmdate('Y-m-d\TH:i:s\Z', $now)];
        [, $events] = $modem->accept(wp_json_encode(['version' => 1, 'type' => 'RX.DIRECTED', 'payload' => $payload]), $now, 7078000);
        return $events[0] ?? [];
    };
    $integrity = ['verified' => true, 'status' => 'verified', 'checksum_bits' => 16];
    fleet_check(CM_FIDO_Fleet_Commands::radioRequest($notify($integrity), 'TEST1') === $request,
        'JS8Modem verified MSG is accepted by the same parser as JS8Call');
    fleet_check(CM_FIDO_Fleet_Commands::radioRequest($notify(array_replace($integrity, ['verified' => false])), 'TEST1') === null,
        'a JS8Modem observation without verified message integrity cannot make a move');
    CM_FIDO_Fleet::setRadioPreference($a, false);
    fleet_check(CM_FIDO_Fleet_Commands::radioReply($request, $now) === '', 'RF permission revocation applies before a queued reply is executed');
} finally {
    foreach ($games as $id) {
        $wpdb->delete(CM_FIDO_Fleet::table(), ['id' => $id]);
    }
    foreach ($users as $id) {
        $wpdb->delete($claims, ['user_id' => $id]);
        $wpdb->delete($profiles, ['user_id' => $id]);
        wp_delete_user($id);
    }
    if ($before === false) {
        delete_option(CM_FIDO_Fleet::RF_OPTION);
    } else {
        update_option(CM_FIDO_Fleet::RF_OPTION, $before, false);
    }
}
