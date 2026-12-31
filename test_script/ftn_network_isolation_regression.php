<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = realpath(getenv('CM_FIDO_TEST_WP_ROOT') ?: '.');
if (!$wpRoot || !is_file($wpRoot . '/wp-load.php')) {
    throw new RuntimeException('Set CM_FIDO_TEST_WP_ROOT to a disposable WordPress installation.');
}
require $wpRoot . '/wp-load.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-binkp-client.php';
defined('CM_FIDO_BINKP_LIBRARY_ONLY') || define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
require_once dirname(__DIR__) . '/worker/cm-fido-binkp-worker.php';

function ftn_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

/** Use the existing standalone peer to verify a complete, authenticated loopback transfer. */
function ftn_exchange(string $root, array &$node, string $origin, callable $send): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) throw new RuntimeException('Cannot reserve a loopback port.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $node['endpoint_port'] = $port;
    $directory = $root . '/' . bin2hex(random_bytes(5));
    mkdir($directory, 0700);
    $log = $directory . '/sessions.jsonl';
    $env = getenv();
    $zip = ($node['packet_compression'] ?? '') === 'zip';
    $env['CM_FIDO_TEST_EXPECT_ZIP'] = $zip ? '1' : '0';
    $env['CM_FIDO_ISOLATION_FIXTURE_PASSWORD'] = $node['binkp_password'];
    $env['CM_FIDO_ISOLATION_FIXTURE_PACKET_PASSWORD'] = $node['packet_password'];
    $process = proc_open([
        PHP_BINARY, __DIR__ . '/ftn_binkp_test_receiver.php', '--once', '--timeout=5',
        '--listen=127.0.0.1', '--port=' . $port, '--local=' . $node['address'], '--peer=' . $origin,
        '--password-env=CM_FIDO_ISOLATION_FIXTURE_PASSWORD', '--packet-password-env=CM_FIDO_ISOLATION_FIXTURE_PACKET_PASSWORD',
        '--inbound=' . $directory . '/incoming', '--log=' . $log,
    ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    if (!is_resource($process)) throw new RuntimeException('Could not start the loopback BinkP receiver.');
    try {
        stream_set_timeout($pipes[1], 5);
        $ready = fgets($pipes[1]);
        if (!is_string($ready) || !str_contains($ready, 'listening on 127.0.0.1:')) {
            throw new RuntimeException('The loopback receiver did not start.');
        }
        $send();
        $record = '';
        for ($attempt = 0; $attempt < 50 && !str_ends_with($record, "\n"); ++$attempt) {
            usleep(20000);
            $record = (string) @file_get_contents($log);
        }
        if ($record === '') throw new RuntimeException('The loopback peer recorded no exchange.');
        $event = json_decode(trim($record), true, 32, JSON_THROW_ON_ERROR);
        if ($zip) {
            $file = $event['received_files'][0];
            $name = $file['remote_filename'];
            $suffix = $node['bundle_name'] === 'weekday'
                ? strtolower(substr(gmdate('D', $file['remote_mtime']), 0, 2)) . '0' : 'zip';
            ftn_check((bool) preg_match('/^[a-f0-9]{8}\.' . $suffix . '$/D', $name), 'receiver got expected DOS bundle name');
            $path = $directory . '/incoming/' . $file['stored_filename'];
            $archive = new ZipArchive();
            ftn_check($archive->open($path, ZipArchive::CHECKCONS) === true && $archive->numFiles === 1
                && $archive->statIndex(0)['comp_method'] === ZipArchive::CM_DEFLATE
                && preg_match('/^[a-f0-9]{8}\.pkt$/D', $archive->getNameIndex(0)), 'one deflated DOS packet in valid ZIP');
            $packet = $archive->getFromIndex(0);
            $debug = $root . '/outbound-debug/';
            ftn_check(file_get_contents($debug . $archive->getNameIndex(0)) === $packet
                && hash_file('sha256', $debug . $name) === $file['sha256'], 'private copies match both received bundle and extracted packet');
            $archive->close();
            $events = array_column(array_map(static fn($line)=>json_decode($line,true), file($debug . $name . '.jsonl')),null,'command');
            ftn_check(isset($events['M_EOB']) && $events['M_GOT']['filename'] === $name
                && $events['M_GOT']['bytes'] === filesize($path) && $events['M_FILE']['sha256'] === $file['sha256'],
                'acknowledgment and hash refer to the actual bundle');
            return [$event, $packet];
        }
        $files = glob($directory . '/incoming/*.pkt');
        if (count($files) !== 1) throw new RuntimeException('The receiver did not store exactly one packet.');
        return [$event, file_get_contents($files[0])];
    } finally {
        proc_terminate($process);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($process);
    }
}

global $wpdb;
$administrator = get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0] ?? 0;
ftn_check((int) $administrator > 0, 'disposable WordPress administrator');
$owner = ['user_id'=>(int) $administrator, 'packet_id'=>0];
$token = strtoupper(bin2hex(random_bytes(5)));
$zone = 41023;
$primary = '1:104/125';
$local = "$zone:100/999@zonefixture";
$hub = "$zone:100/100@zonefixture";
$second_local = '41024:100/999@secondfixture';
$second_hub = '41024:100/100@secondfixture';
$fidonet_hub = '1:154/10@fidonet';
$final = "$zone:100/101@zonefixture";
$wire_tag = 'FIXTURE.' . $token;
$local_tag = $zone . '.' . $wire_tag;
$root = sys_get_temp_dir() . '/cm-fido-networks-' . $token;
mkdir($root, 0700);
$settings = array_replace(CM_FIDO_Settings::defaults(), [
    'primary_aka'=>$primary,'additional_akas'=>"$local\n$second_local",'isolated_ftn_akas'=>"$local\n$second_local",
    'bbs_name'=>'FTN regression','receive_directory'=>$root . '/worker',
]);
$nodes = [
    ['address'=>$fidonet_hub,'enabled'=>1,'endpoint_host'=>'127.0.0.1','endpoint_port'=>9,'binkp_password'=>'test-fido','packet_password'=>'FIXTURE1'],
    ['address'=>$hub,'enabled'=>1,'endpoint_host'=>'127.0.0.1','endpoint_port'=>9,'binkp_password'=>'test-isolated','packet_password'=>'FIXTURE2','areafix_password'=>'test-areafix'],
    ['address'=>$second_hub,'enabled'=>1,'endpoint_host'=>'127.0.0.1','endpoint_port'=>9],
];
$routes = [
    ['id'=>'legacy-test-default','enabled'=>1,'match_type'=>'default','next_hop'=>$fidonet_hub],
    ['id'=>'isolated-test-zone','enabled'=>1,'match_type'=>'zone','match_value'=>(string) $zone,'next_hop'=>$hub],
];
add_filter('pre_option_' . CM_FIDO_Settings::OPTION_NAME, static function () use (&$settings): array { return $settings; });
add_filter('pre_option_' . CM_FIDO_Settings::NODES_OPTION_NAME, static function () use (&$nodes): array { return $nodes; });
add_filter('pre_option_' . CM_FIDO_Settings::ROUTES_OPTION_NAME, static function () use (&$routes): array { return $routes; });
$areas_table = CM_FIDO_EchoMail::areas_table();
$messages_table = CM_FIDO_EchoMail::messages_table();
$deliveries_table = $wpdb->prefix . 'cm_fido_echo_deliveries';
$quarantine_table = $wpdb->prefix . 'cm_fido_echo_quarantine';
$outbox = $wpdb->prefix . 'cm_fido_outbox';
$fido_area = $isolation_area = 0;
$now = current_time('mysql', true);
$draft = ['address'=>CM_FIDO_FTN_Networks::numeric($final),'recipient'=>'Fixture Recipient','subject'=>$token,'body'=>'A private test message.'];
$areafix_command = '+FIXTURE.' . $token;
$second_subject = 'Second zone ' . $token;
try {
    ftn_check(CM_FIDO_FTN_Networks::validate($settings) === "$local\n$second_local", 'each arbitrary configured zone selects its assigned AKA');
    ftn_check(CM_FIDO_FTN_Networks::validate(array_replace($settings, ['additional_akas'=>''])) === null,
        'isolated AKA must be an additional address');
    ftn_check(CM_FIDO_FTN_Networks::validate(array_replace($settings, ['isolated_ftn_akas'=>"$local\n$local"])) === null,
        'ambiguous isolated zone is rejected');
    $system = cm_fido_binkp_load_system(['wp_path'=>$wpRoot,'server_name'=>'localhost','port'=>null]);
    $expected_akas = [$primary . '@fidonet', $local, $second_local];
    ftn_check($system['akas'] === $expected_akas, 'BinkP startup retains the primary-first AKA list');
    $isolated_peer = $system['peers'][$hub];
    $other_peer = $system['peers'][$fidonet_hub];
    ftn_check(CM_FIDO_Messages::preview_outbound_route($final)['next_hop_address'] === $hub, 'zone route selects its own hub');
    ftn_check((CM_FIDO_Messages::preview_outbound_route("$zone:100/100")['next_hop_address'] ?? '') === $hub
        && (CM_FIDO_Messages::preview_outbound_route('41024:100/100')['next_hop_address'] ?? '') === $second_hub,
        'bare destinations select the exact peer in each isolated domain');
    ftn_check(CM_FIDO_Messages::preview_outbound_route('41024:100/100@fidonet') === null,
        'an explicit domain is kept when resolving an outbound route');
    $routes[] = ['id'=>'exact-second-zone','enabled'=>1,'match_type'=>'exact','match_value'=>'41024:100/101',
        'next_hop'=>'41024:100/100','message_address'=>'41024:100/100'];
    $exact_route = CM_FIDO_Messages::preview_outbound_route('41024:100/101');
    ftn_check(($exact_route['next_hop_address'] ?? '') === $second_hub && $exact_route['message_address'] === $second_hub,
        'bare exact-route addresses use the configured domain of their zone');
    array_pop($routes);
    ftn_check(CM_FIDO_Messages::preview_outbound_route('1:120/123')['next_hop_address'] === $fidonet_hub,
        'existing FidoNet default route is preserved');
    $isolated_route = array_pop($routes);
    ftn_check(CM_FIDO_Messages::preview_outbound_route($final) === null, 'isolated netmail cannot fall back to FidoNet');
    $routes[] = $isolated_route + ['message_address'=>'1:154/10@fidonet'];
    ftn_check(CM_FIDO_Messages::preview_outbound_route($final) === null, 'cross-network message routing AKA is blocked');
    array_pop($routes);
    $routes[] = $isolated_route;
    ftn_check(CM_FIDO_Messages::resolve_direct_peer($final) === null
        && CM_FIDO_Messages::resolve_direct_peer("$zone:100/100")['next_hop_address'] === $hub,
        'isolated Crash / Direct requires an exact saved endpoint');

    $area = ['area_tag'=>$wire_tag,'display_name'=>$wire_tag,'description'=>'','enabled'=>1,
        'uplink_address'=>$fidonet_hub,'created_at'=>$now,'updated_at'=>$now];
    ftn_check($wpdb->insert($areas_table,$area) === 1, 'legacy area retains its normal local area tag');
    $fido_area = (int) $wpdb->insert_id;
    $area = array_replace($area,['network_zone'=>$zone,'area_tag'=>$local_tag,'wire_area_tag'=>$wire_tag,'uplink_address'=>$hub]);
    ftn_check($wpdb->insert($areas_table,$area) === 1, 'same wire tag is available in the isolated network');
    $isolation_area = (int) $wpdb->insert_id;

    $incoming_message = ['area_tag'=>$wire_tag,'author_name'=>'Fixture','subject'=>'Inbound ' . $token,
        'body'=>"Fixture body\n\n--- Fixture\n" . CM_FIDO_BinkP_Client::echomail_origin_line('Upstream',$hub),
        'msgid'=>"$zone:100/100 A1B2C3D4"];
    $incoming_path = $root . '/received.pkt';
    $prepare = static function (string $source, string $destination, array $peer, array $announced, bool $authenticated = true, ?string $tag = null)
        use ($incoming_message, $incoming_path, $system): array {
        $message = $tag === null ? $incoming_message : array_replace($incoming_message, ['area_tag'=>$tag]);
        file_put_contents($incoming_path, CM_FIDO_BinkP_Client::build_echomail_packet(
            ['address'=>$destination,'packet_password'=>$peer['packet_password']],
            ['primary_aka'=>$source], [$message]));
        return cm_fido_binkp_inspect_packet($incoming_path, $system, $announced, $peer, $authenticated);
    };
    $private_id = "$zone:100/100 " . substr($token,0,8);
    $reply_id = "$zone:100/999 6B35B705";
    file_put_contents($incoming_path, CM_FIDO_BinkP_Client::build_packet(
        ['address'=>$local,'packet_password'=>$isolated_peer['packet_password']],
        ['primary_aka'=>$hub], [['to_name'=>'Sysop','from_name'=>'AreaFix','subject'=>$token,
        'body'=>"Fixture response\r\x01Via node A\r\x01Via node B",'msgid'=>$private_id,'reply_msgid'=>$reply_id]]));
    $private_inspection = cm_fido_binkp_inspect_packet($incoming_path, $system, [$hub], $isolated_peer, true);
    ftn_check(CM_FIDO_Messages::import_packet($incoming_path,$private_inspection,true)['imported'] === 1,
        'private reply imported through the authenticated isolated link');
    $private_row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE msgid=%s AND subject=%s',
        $wpdb->prefix . 'cm_fido_netmail', $private_id, $token));
    $controls = json_decode($private_row->control_data,true,32,JSON_THROW_ON_ERROR);
    ftn_check($private_row->reply_msgid === $reply_id && trim($private_row->body) === 'Fixture response'
        && in_array("\x01REPLY: $reply_id",$controls['kludges'],true)
        && array_slice($controls['kludges'],-2) === ["\x01Via node A","\x01Via node B"],
        'SQL round trip preserves reply metadata without leaking controls into the message');
    ftn_check(CM_FIDO_Messages::import_packet($incoming_path,$private_inspection,true)['duplicates'] === 1,
        'duplicate private reply retains original record');
    $inspection = $prepare($hub,$local,$isolated_peer,[$hub]);
    ftn_check($inspection['status'] === 'validated_pending_toss' && $inspection['packet_source'] === $hub
        && $inspection['packet_destination'] === $local, 'authenticated packet resolves the isolated link domain');
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$inspection,true)['imported'] === 1,
        'incoming isolated echo imports under the matching network');
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$inspection,true)['duplicates'] === 1,
        'reoffered isolated echo is deduplicated');
    $legacy = $prepare($fidonet_hub,$primary,$other_peer,[$fidonet_hub]);
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$legacy,true)['imported'] === 1,
        'same wire tag and MSGID are independent across the two networks');
    $counts = $wpdb->get_col($wpdb->prepare('SELECT area_id FROM %i WHERE subject=%s ORDER BY area_id',
        $messages_table,$incoming_message['subject']));
    ftn_check(array_map('intval',$counts) === [$fido_area,$isolation_area], 'each network stores one message in its own area');
    ftn_check($prepare($hub,$primary,$isolated_peer,[$hub])['status'] === 'quarantined_wrong_destination',
        'isolated packet cannot target the FidoNet AKA');
    ftn_check($prepare($fidonet_hub,$local,$other_peer,[$fidonet_hub])['status'] === 'quarantined_wrong_destination',
        'FidoNet link cannot target the isolated AKA');
    ftn_check($prepare($hub,$local,$isolated_peer,[$hub],false)['status'] !== 'validated_pending_toss',
        'isolated packet requires its authenticated configured peer');
    ftn_check($prepare($hub,$local,$other_peer,[$fidonet_hub,$hub])['status'] !== 'validated_pending_toss',
        'an announced AKA does not authorize a cross-network packet');
    $legacy_to_isolated_tag = $prepare($fidonet_hub,$primary,$other_peer,[$fidonet_hub],true,$local_tag);
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$legacy_to_isolated_tag,true,$fidonet_hub)['quarantined'] === 1,
        'legacy auto-add cannot use an isolated area through its local tag');
    $unknown_tag = 'NEW.' . $token;
    $unknown = $prepare($hub,$local,$isolated_peer,[$hub],true,$unknown_tag);
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$unknown,true)['quarantined'] === 1,
        'unmapped isolated echo is quarantined');
    ftn_check(CM_FIDO_EchoMail::import_packet($incoming_path,$unknown,true,$hub)['imported'] === 1,
        'isolated auto-add uses the source network and a separate local tag');

    ftn_check(!is_wp_error(CM_FIDO_Messages::queue_netmail($owner,$draft)), 'isolated netmail queues via the normal entry point');
    ftn_check(!is_wp_error(CM_FIDO_Messages::queue_netmail($owner, array_replace($draft, [
        'address'=>'41024:100/100','subject'=>$second_subject,
    ]), true)), 'a second isolated zone supports Crash / Direct from a bare destination');
    $second = $wpdb->get_row($wpdb->prepare('SELECT recipient_address,origin_aka,next_hop_address FROM %i WHERE subject=%s',
        $outbox, $second_subject), ARRAY_A);
    ftn_check($second === ['recipient_address'=>$second_hub,'origin_aka'=>$second_local,'next_hop_address'=>$second_hub],
        'a second isolated zone queues its own recipient, sender and next hop');
    $wpdb->delete($outbox,['subject'=>$second_subject]);
    $draft['address'] = '1:120/123';
    ftn_check(!is_wp_error(CM_FIDO_Messages::queue_netmail($owner,$draft)), 'legacy netmail queues via the normal entry point');
    $queued = $wpdb->get_results($wpdb->prepare('SELECT recipient_address,origin_aka,msgid FROM %i WHERE subject=%s ORDER BY id', $outbox, $token),ARRAY_A);
    ftn_check(count($queued) === 2 && $queued[0]['recipient_address'] === $final && $queued[0]['origin_aka'] === $local
        && str_starts_with($queued[0]['msgid'],"$zone:100/999 ")
        && $queued[1]['recipient_address'] === '1:120/123@fidonet' && $queued[1]['origin_aka'] === ''
        && str_starts_with($queued[1]['msgid'], $primary . ' '),
        'netmail persists the isolated sender and retains the legacy message ID format');
    $pickup = cm_fido_binkp_claim_outbound_packets([$hub,$fidonet_hub],$system,$isolated_peer,true);
    ftn_check(count($pickup) === 1 && $pickup[0]['message_count'] === 1 && $pickup[0]['address'] === $hub
        && cm_fido_binkp_u16le($pickup[0]['bytes'],46) === $zone
        && str_contains($pickup[0]['bytes'],"\x01INTL $zone:100/101 $zone:100/999\r"),
        'hub pickup emits only its network mail with the isolated FTN sender');
    cm_fido_binkp_finish_outbound_packet($pickup[0],'queued');
    if (getenv('CM_FIDO_TEST_ZIP') === '1') {
        // Simulate a changed node option in the listener's uncached read, without modifying real credentials.
        $changed = $nodes[1] + ['packet_compression'=>'zip','packet_name'=>'short','bundle_name'=>'weekday'];
        $refresh = static function (string $sql) use ($wpdb, $changed): string {
            if (str_starts_with($sql, 'SELECT option_value FROM ') && str_contains($sql, "'cm_fido_nodes'")) {
                return $wpdb->prepare('SELECT %s AS option_value', serialize([$changed]));
            }
            return $sql;
        };
        add_filter('query', $refresh);
        try {
            $bundles = cm_fido_binkp_claim_outbound_packets([$hub,$fidonet_hub],$system,$isolated_peer,true);
        } finally {
            remove_filter('query', $refresh);
        }
        ftn_check(count($bundles) === 1 && preg_match('/^[a-f0-9]{8}\.[a-z]{2}0$/D',$bundles[0]['filename'])
            && str_starts_with($bundles[0]['bytes'], "PK\x03\x04")
            && hash('sha256',$bundles[0]['bytes']) === $bundles[0]['sha256']
            && str_contains($bundles[0]['packet'],"\x01INTL $zone:100/101 $zone:100/999\r"),
            'listener pickup refreshes the transport uplink settings and hashes the ZIP');
        cm_fido_binkp_finish_outbound_packet($bundles[0],'queued');
    }
    $retry_message = ['recipient_address'=>$final,'msgid'=>$queued[0]['msgid']];
    $wrong_packet = CM_FIDO_BinkP_Client::build_packet($nodes[1],$settings,[$retry_message]);
    $rejected = false;
    try {
        CM_FIDO_BinkP_Client::send_batch($nodes[1],$settings + ['packet_origin_aka'=>$local],[$retry_message],$wrong_packet);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'prebuilt FTN packet does not match');
    }
    ftn_check($rejected, 'saved packet with the legacy source cannot be resent on the isolated link');

    $debug = $root . '/outbound-debug';
    $enabled = CM_FIDO_Settings::sanitize(['_card'=>'binkp','binkp_debug_until'=>'1','binkp_port'=>24554]);
    ftn_check($enabled['binkp_debug_until'] > time() && $enabled['binkp_debug_until'] <= time()+3600,
        'BinkP debug expires in one hour');
    $check_debug = static function (string $wire) use ($debug): void {
        $files = array_filter(glob($debug.'/*.pkt'), static fn($path)=>file_get_contents($path)===$wire);
        ftn_check(count($files) === 1, 'one debug copy matches the exact bytes received by the loopback peer');
        $file = reset($files);
        $log = $file.'.jsonl';
        $events = array_map(static fn($line)=>json_decode($line,true,32,JSON_THROW_ON_ERROR),file($log));
        $by_command = array_column($events,null,'command');
        ftn_check(isset($by_command['M_FILE'],$by_command['M_GOT'],$by_command['M_EOB'])
            && $by_command['M_FILE']['sha256'] === hash_file('sha256',$file)
            && $by_command['M_GOT']['filename'] === basename($file)
            && $by_command['M_GOT']['mtime'] === $by_command['M_FILE']['mtime']
            && $by_command['M_GOT']['bytes'] === strlen($wire), 'verified BinkP acknowledgment matches saved packet');
        ftn_check((fileperms($file)&0777)===0600 && (fileperms($log)&0777)===0600
            && (fileperms($debug)&0777)===0700 && !str_contains(file_get_contents($log),'test-areafix'),
            'private files and no AreaFix password in acknowledgment log');
    };
    $settings['binkp_debug_until'] = $enabled['binkp_debug_until'];
    $unassigned = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status=%s AND subject<>%s', $outbox,'queued',$token));
    ftn_check((int) $unassigned === 0, 'disposable outbox contains only the controlled netmail deliveries');
    [$event,$packet] = ftn_exchange($root,$nodes[1],$local,[CM_FIDO_Messages::class,'process_outbound_queue']);
    ftn_check($event['remote_akas'] === $expected_akas
        && str_contains($packet,"\x01INTL $zone:100/101 $zone:100/999\r"),
        'isolated netmail completes normal BinkP with both advertised AKAs and its own packet sender');
    $check_debug($packet);
    $settings['binkp_debug_until'] = time()-1;
    [$event,$packet] = ftn_exchange($root,$nodes[0],$primary,[CM_FIDO_Messages::class,'process_outbound_queue']);
    ftn_check($event['remote_akas'] === $expected_akas
        && str_contains($packet,"\x01INTL 1:120/123 $primary\r"),
        'legacy netmail completes normal BinkP with the original sender');
    ftn_check(count(glob($debug.'/*.pkt'))===1,'expired debug stops capture and retains previous packet');
    $settings['binkp_debug_until'] = $enabled['binkp_debug_until'];
    $statuses = $wpdb->get_col($wpdb->prepare('SELECT status FROM %i WHERE subject=%s ORDER BY id',$outbox,$token));
    ftn_check($statuses === ['sent','sent'], 'the normal M_GOT marks both netmail deliveries sent');

    wp_set_current_user((int) $administrator);
    ftn_check(CM_FIDO_Messages::queue_areafix_request("$zone:100/100", [$areafix_command])['success'],
        'AreaFix accepts a bare isolated-zone peer address');
    $request = $wpdb->get_row($wpdb->prepare('SELECT recipient_address,origin_aka,next_hop_address FROM %i WHERE body=%s',
        $outbox, $areafix_command), ARRAY_A);
    ftn_check($request === ['recipient_address'=>$hub,'origin_aka'=>$local,'next_hop_address'=>$hub],
        'AreaFix queues both the isolated destination and sender');
    [$event,$packet] = ftn_exchange($root,$nodes[1],$local,[CM_FIDO_Messages::class,'process_outbound_queue']);
    ftn_check($event['remote_akas'] === $expected_akas && str_contains($packet,"\x01INTL $zone:100/100 $zone:100/999\r")
        && str_contains($packet, $areafix_command), 'AreaFix completes over BinkP with the isolated sender and recipient');

    $check_debug($packet);
    $disabled = CM_FIDO_Settings::sanitize(['_card'=>'binkp','binkp_port'=>24554]);
    ftn_check($disabled['binkp_debug_until'] === 0, 'unchecking outbound debug disables it immediately');
    $settings['binkp_debug_until'] = 0;

    ob_start();
    (new ReflectionMethod(CM_FIDO_EchoMail::class, 'render_areafix_panel'))->invoke(null);
    $panel = ob_get_clean();
    ftn_check(str_contains($panel, 'value="help"') && str_contains($panel, '%HELP') && !str_contains($panel, 'test-areafix'),
        'Remote AreaFix offers help without displaying the password');
    $saved_post = $_POST;
    $saved_request = $_REQUEST;
    $redirect = new RuntimeException('Intercept the admin redirect');
    $stop = static fn() => throw $redirect;
    add_filter('wp_redirect', $stop);
    try {
        $_POST = $_REQUEST = ['_wpnonce'=>wp_create_nonce('cm_fido_echo_areafix_request'),
            'peer_address'=>$hub, 'command'=>'help', 'area_tag'=>''];
        CM_FIDO_EchoMail::areafix_request();
    } catch (RuntimeException $error) {
        if ($error !== $redirect) {
            throw $error;
        }
    } finally {
        remove_filter('wp_redirect', $stop);
        $_POST = $saved_post;
        $_REQUEST = $saved_request;
        delete_transient('cm_fido_echomail_areafix_notice_' . $administrator);
    }
    $help = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE recipient_address=%s AND body=%s AND status=%s',
        $outbox,$hub,'%HELP','queued'));
    ftn_check($help && $help->origin_aka === $local && $help->next_hop_address === $hub
        && $help->route_id === 'areafix-direct' && $help->to_name === 'AreaFix' && $help->subject !== 'test-areafix',
        'Help queues directly to the selected peer without an area tag or stored plaintext password');
    $test_zip = getenv('CM_FIDO_TEST_ZIP') === '1';
    if ($test_zip) {
        $nodes[1] += ['packet_compression'=>'zip','packet_name'=>'short','bundle_name'=>'zip','packet_debug_until'=>time()+300];
    }
    [$event,$packet] = ftn_exchange($root,$nodes[1],$local,[CM_FIDO_Messages::class,'process_outbound_queue']);
    ftn_check(str_contains($packet,"test-areafix\0\x01INTL $zone:100/100 $zone:100/999\r")
        && str_ends_with($packet,"\r%HELP\r\0\0\0"), 'AreaFix sends the saved password and just %HELP on its own line');

    ftn_check(!is_wp_error(CM_FIDO_EchoMail::nntp_submit((int) $administrator,$isolation_area,'Outbound ' . $token,'A local echomail post.',0)),
        'local echomail composer queues the isolated area');
    ftn_check((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status=%s AND area_id<>%d',
        $deliveries_table,'queued',$isolation_area)) === 0, 'disposable echo queue contains only the controlled delivery');
    if ($test_zip) $nodes[1]['bundle_name'] = 'weekday';
    [$event,$packet] = ftn_exchange($root,$nodes[1],$local,static function () use ($wpdb,$deliveries_table,$isolation_area): void {
        CM_FIDO_EchoMail::process_outbound_queue();
        $result = $wpdb->get_row($wpdb->prepare('SELECT status,last_error FROM %i WHERE area_id=%d',
            $deliveries_table,$isolation_area));
        if (($result->status ?? '') !== 'sent') {
            throw new RuntimeException('Echomail delivery did not complete: ' . ($result->last_error ?? 'no queue row'));
        }
    });
    ftn_check($event['remote_akas'] === $expected_akas && str_contains($packet,"AREA:$wire_tag\r")
        && str_contains($packet,"($zone:100/999)\r") && str_contains($packet,"\x01MSGID: $zone:100/999 ")
        && str_contains($packet,"\x01PATH: 100/999\r"), 'isolated echomail completes normal BinkP with its wire tag, Origin, MSGID and PATH');
    ftn_check($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE area_id=%d',$deliveries_table,$isolation_area)) === 'sent',
        'the normal M_GOT marks the isolated echomail delivery sent');
    ftn_check(count(glob($debug.'/*.pkt'))===($test_zip ? 4 : 2), 'disabling debug leaves existing packets untouched');
    $settings['binkp_debug_until'] = $enabled['binkp_debug_until'];
    mkdir($root.'/blocked',0700);
    file_put_contents($root.'/blocked/outbound-debug','fixture');
    $settings['receive_directory'] = $root.'/blocked/inbound';
    $controls = "\x01TZUTC: 0000\r\x01TID: Anything Goes BBS " . CM_FIDO_VERSION . "\r";
    ftn_check(str_contains($packet, $controls) && str_contains($packet, "SEEN-BY: 100/999 100/100\r")
        && !str_contains($packet, $primary), 'isolated export has UTC and TID, unchanged SEEN-BY and no primary address');

    ftn_check(!is_wp_error(CM_FIDO_EchoMail::nntp_submit((int) $administrator,$fido_area,'Primary ' . $token,'Primary post.',0)),
        'local echomail composer queues the primary area');
    [$event,$packet] = ftn_exchange($root,$nodes[0],$primary,[CM_FIDO_EchoMail::class,'process_outbound_queue']);
    ftn_check(file_get_contents($root.'/blocked/outbound-debug') === 'fixture'
        && count(glob($debug.'/*.pkt'))===($test_zip ? 4 : 2), 'debug write failure neither blocks delivery nor overwrites an existing file');
    ftn_check(str_contains($packet, $controls) && str_contains($packet, "AREA:$wire_tag\r\x01MSGID: $primary ")
        && str_contains($packet, "($primary)\rSEEN-BY: 104/125 154/10\r\x01PATH: 104/125\r")
        && !str_contains($packet, "$zone:100/999"), 'same wire tag on FidoNet uses primary identity, UTC and TID');

    ftn_check(!is_wp_error(CM_FIDO_EchoMail::nntp_submit((int) $administrator,$fido_area,'Before change ' . $token,'Queued before AKA change.',0)),
        'queue a primary post before changing the local address');
    $settings['primary_aka'] = '1:104/126';
    CM_FIDO_EchoMail::process_outbound_queue();
    ftn_check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE area_id=%d AND status='failed' AND attempts=0",
        $deliveries_table,$fido_area)) === 1, 'stale primary origin is blocked before a connection attempt');
} finally {
    $auto_area = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE area_tag=%s', $areas_table,$zone . '.NEW.' . $token));
    foreach (array_filter([$auto_area,$fido_area,$isolation_area]) as $area_id) {
        $wpdb->delete($deliveries_table,['area_id'=>$area_id]);
        $wpdb->delete($messages_table,['area_id'=>$area_id]);
        $wpdb->delete($areas_table,['id'=>$area_id]);
    }
    foreach ([$wire_tag,$local_tag,'NEW.' . $token] as $tag) {
        $wpdb->delete($quarantine_table,['area_tag'=>$tag]);
    }
    if (isset($private_id)) $wpdb->delete($wpdb->prefix . 'cm_fido_netmail',['msgid'=>$private_id,'subject'=>$token]);
    $wpdb->delete($outbox,['subject'=>$token]);
    $wpdb->delete($outbox,['subject'=>$second_subject]);
    $wpdb->delete($outbox,['body'=>$areafix_command]);
    if (isset($help->id)) { $wpdb->delete($outbox, ['id'=>$help->id]); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($root);
}
