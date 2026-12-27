<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', sys_get_temp_dir() . '/agb-js8-fixture-' . bin2hex(random_bytes(8)));
function wp_generate_uuid4(): string { static $i = 0; return sprintf('00000000-0000-4000-8000-%012d', ++$i); }
function get_transient($key) { return false; }
function set_transient($key, $value, $ttl): bool { return true; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function __(string $s, string $domain = ''): string { return $s; }
final class CM_FIDO_Packet_Report { public static function recordJs8Request(...$args): void {} }
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../includes/class-cm-fido-js8-bulletins.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';

$count = 0;
function fixture_check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    ++$GLOBALS['count']; echo 'PASS: ' . $label . "\n";
}
function fixture_reply(CM_FIDO_JS8Modem_API $api, string $id, array $payload, int $now): void {
    $api->accept(json_encode(['version'=>1,'type'=>'RESPONSE','id'=>$id,'payload'=>$payload], JSON_THROW_ON_ERROR), $now, 7078000);
}
function fixture_events(CM_FIDO_JS8Modem_API $api, string $type, array $payload, int $now): array {
    return $api->accept(json_encode(['version'=>1,'type'=>$type,'payload'=>$payload], JSON_THROW_ON_ERROR), $now, 7078000)[1];
}
function fixture_payload(int $now, string $cmd, int $id, string $text, ?int $reported = null): array {
    $frames = [['classification'=>'directed','snr_db'=>-12,'packed'=>'header','first'=>true,'last'=>$text === '' ]];
    if ($text !== '') { $frames[] = ['classification'=>'data','first'=>false,'last'=>true,'packed'=>'data']; }
    return ['source'=>'XX9XXX','destination'=>'KO4YAW','command'=>$cmd,'command_id'=>$id,
        'text'=>$text,'reported_snr_db'=>$reported,'mode'=>0,'offset_hz'=>1500,
        'first_slot_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now-15), 'last_slot_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now),
        'frame_count'=>count($frames),'frames'=>$frames,'structurally_complete'=>true,
        'command_form'=>'checksumless_command','reason'=>'integrity_not_available',
        'integrity'=>['status'=>'unverified','verified'=>false]];
}
function fixture_action(array $events, string $type): ?array {
    foreach ($events as $event) { if (($event['type'] ?? '') === $type) { return $event; } }
    return null;
}
$now=time(); $api=new CM_FIDO_JS8Modem_API();
$api->begin('fixture-token-not-a-secret',$now);
fixture_reply($api,'auth',['authenticated'=>true],$now);
$events=['RX.FRAME','RX.DIRECTED','RX.INCOMPLETE','RX.BUFFER','TX.QUEUED','TX.START','TX.FRAME','TX.END','TX.CANCEL','TX.ERROR'];
fixture_reply($api,'capabilities',['api_versions'=>[1],'directed_assembly'=>true,'transmission'=>true,'events'=>$events,'mode_speeds'=>['A','B','E']],$now);
fixture_reply($api,'check-receive-modes',['speeds'=>['A','B','E']],$now);
fixture_reply($api,'subscribe',['events'=>$events],$now);
fixture_check($api->ready(),'authenticated fixture adapter is ready');
$card=['portnum'=>7,'driver'=>'js8modem','enabled'=>1,'host'=>'127.0.0.1','tcpport'=>18083,'channel'=>0,
    'station_query_callsign'=>'KO4YAW','listen_only'=>false,'js8_mail'=>true];
$worker=new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',7);
$set=static fn(string $name,$value)=>(new ReflectionProperty($worker,$name))->setValue($worker,$value);
$get=static fn(string $name)=>(new ReflectionProperty($worker,$name))->getValue($worker);
$set('modem',$api); $set('endpointEnabled',true); $set('serviceCard',$card);
$set('stationFields',['STATION.CALLSIGN'=>['value'=>'KO4YAW']]);
$set('autoPickup',true); $set('listenOnly',false); $set('mailEnabled',true); $set('mailCall','KO4YAW'); $set('mailCallTime',$now);
$receive=new ReflectionMethod($worker,'handleModemCommand');
$offer=fixture_payload($now,'HEARTBEAT SNR',29,'-12 MSG ID 42',-12);
$observed=fixture_events($api,'RX.INCOMPLETE',$offer,$now);
$event=fixture_action($observed,'JS8MODEM.COMMAND');
fixture_check($event !== null && ($observed[0]['params']['REASON'] ?? '') === 'complete, unverified', 'heartbeat mail offer remains unverified and is recognized');
$receive->invoke($worker,$event,$now);
$pickup=$get('pickup');
fixture_check(($pickup['destination'] ?? '')==='XX9XXX' && ($pickup['command'] ?? '')==='QUERY MSG 42', 'enabled automatic pickup queues the advertised message ID');
$receive->invoke($worker,$event,$now);
fixture_check($get('pickup')===$pickup, 'duplicate heartbeat event does not queue another pickup');
$set('pickup',null); $set('decodedCommands',[]); $set('autoPickup',false);
$receive->invoke($worker,$event,$now);
fixture_check($get('pickup')===null,'disabled automatic pickup does not queue a request');
$set('autoPickup',true); $set('decodedCommands',[]);
$wrong=$event; $wrong['params']['TO']='ZZ9ZZZ';
$receive->invoke($worker,$wrong,$now);
fixture_check($get('pickup')===null,'offer to another station does not queue a request');
foreach ([['reason'=>'missing_slot'],['reason'=>'checksum_mismatch'],['structurally_complete'=>false],
    ['reported_snr_db'=>-11],['source'=>'INVALID'],['last_slot_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now-100)]] as $change) {
    $events=fixture_events($api,'RX.INCOMPLETE',array_replace($offer,$change),$now);
    fixture_check(fixture_action($events,'JS8MODEM.COMMAND')===null,'malformed, stale or incomplete offer cannot trigger pickup');
}
$set('decodedCommands',[]);
$request=['destination'=>'XX9XXX','operator'=>'KO4YAW','stage'=>'ended','id'=>'fixture-request',
    'command'=>'QUERY MSGS','kind'=>'station-query','observed_at'=>$now];
$set('observedTx',$request);
$yes=fixture_action(fixture_events($api,'RX.INCOMPLETE',fixture_payload($now,'YES',27,'MSG ID 42 +1'),$now),'JS8MODEM.COMMAND');
fixture_check($yes!==null,'complete checksum-less YES offer is recognized');
$receive->invoke($worker,$yes,$now);
$monitor=$worker->monitor()['events']; $last=end($monitor);
fixture_check(($last['js8_mailbox']['kind'] ?? '')==='offer' && ($last['js8_mailbox']['id'] ?? '')==='42', 'YES is correlated to the outstanding mailbox query');
$set('decodedCommands',[]); $set('pickup',null); $set('observedTx',null);
$set('pickupAwaiting',array_replace($request,['kind'=>'auto-pickup','pickup_key'=>'fixture-pickup']));
$receive->invoke($worker,$yes,$now);
fixture_check(($get('pickup')['command'] ?? '')==='QUERY MSG 42', 'automatic mailbox listing queues the offered message ID');
$set('pickup',null); $set('pickupAwaiting',null);
$set('decodedCommands',[]); $set('observedTx',$request);
$no=fixture_action(fixture_events($api,'RX.INCOMPLETE',fixture_payload($now,'NO',26,''),$now),'JS8MODEM.COMMAND');
fixture_check($no!==null,'complete checksum-less NO is recognized');
$receive->invoke($worker,$no,$now);
$monitor=$worker->monitor()['events']; $last=end($monitor);
fixture_check(($last['js8_mailbox']['kind'] ?? '')==='no','NO is correlated to the outstanding mailbox query');
$verified=fixture_payload($now,'QUERY CALL',13,'YY9YYY');
$verified['integrity']=['status'=>'verified','verified'=>true,'checksum_bits'=>16];
$verifiedEvents=fixture_events($api,'RX.DIRECTED',$verified,$now);
fixture_check(fixture_action($verifiedEvents,'RX.DIRECTED')!==null,'verified QUERY CALL reaches the directed parser');
$set('autoQueries',true);
$set('heard',['YY9YYY:40m'=>['call'=>'YY9YYY','band'=>'40m','time'=>$now,'snr'=>-9]]);
$queryEvent=fixture_action($verifiedEvents,'RX.DIRECTED');
(new ReflectionMethod($worker,'receiveQuery'))->invoke($worker,$queryEvent,$queryEvent['params'],$now);
$query=$get('query');
fixture_check(($query['command'] ?? '')==='QUERY CALL' && ($query['text'] ?? '')==='YY9YYY', 'QUERY CALL extracts the verified target');
fixture_check(CM_FIDO_JS8_Port::formatQuery($query,$now,$card,'KO4YAW',$get('heard'),[],null)==='XX9XXX YES -09 (0M)', 'QUERY CALL uses the selected band heard list');
$bad=fixture_events($api,'RX.INCOMPLETE',fixture_payload($now,'QUERY CALL',13,'YY9YYY'),$now);
fixture_check(fixture_action($bad,'JS8MODEM.COMMAND')===null,'checksum-less QUERY CALL cannot invoke a command');
foreach (['WX?','BULL?','POST?','POST ABCDEFGHIJ HELLO'] as $text) {
    $candidate=fixture_payload($now,'',31,$text);
    $events=fixture_events($api,'RX.INCOMPLETE',$candidate,$now);
    fixture_check(fixture_action($events,'JS8MODEM.COMPLETE_TEXT')!==null,'complete permitted service text recognized: '.$text);
    $candidate['reason']='missing_slot'; $candidate['structurally_complete']=false;
    fixture_check(fixture_action(fixture_events($api,'RX.INCOMPLETE',$candidate,$now),'JS8MODEM.COMPLETE_TEXT')===null,'incomplete service text rejected: '.$text);
}
$candidate=fixture_payload($now,'',31,'WX?');
foreach ([['reason'=>'checksum_mismatch'],['command_form'=>''],['frame_count'=>7],['destination'=>'INVALID']] as $change) {
    fixture_check(fixture_action(fixture_events($api,'RX.INCOMPLETE',array_replace($candidate,$change),$now),'JS8MODEM.COMPLETE_TEXT')===null, 'invalid service envelope cannot reach application handlers');
}
$set('decodedCommands',[]); $set('query',null); $set('autoWeather',true);
$weather=fixture_action(fixture_events($api,'RX.INCOMPLETE',fixture_payload($now,'',31,'WX?'),$now),'JS8MODEM.COMPLETE_TEXT');
(new ReflectionMethod($worker,'handleModemText'))->invoke($worker,$weather,$now);
fixture_check(($get('query')['command'] ?? '')==='WX?', 'enabled weather service queues the complete observed request');
$set('decodedCommands',[]); $set('query',null); $set('autoWeather',false);
(new ReflectionMethod($worker,'handleModemText'))->invoke($worker,$weather,$now);
fixture_check($get('query')===null, 'disabled weather service does not queue a reply');
$postQuery=fixture_action(fixture_events($api,'RX.INCOMPLETE',fixture_payload($now,'',31,'POST?'),$now),'JS8MODEM.COMPLETE_TEXT');
$blog=CM_FIDO_JS8_Microblog::queryEvent($postQuery,'@BLOG','KO4YAW');
fixture_check(($blog['call'] ?? '')==='XX9XXX' && ($blog['author'] ?? '')==='KO4YAW', 'complete observed POST? reaches the scoped microblog parser');
$js8CallQuery = $postQuery; $js8CallQuery['type'] = 'RX.DIRECTED';
fixture_check((CM_FIDO_JS8_Microblog::queryEvent($js8CallQuery, '@BLOG', 'KO4YAW')['call'] ?? '') === 'XX9XXX', 'JS8Call directed POST? remains supported');
$wrongType = $postQuery; $wrongType['type'] = 'JS8MODEM.OBSERVATION';
fixture_check(CM_FIDO_JS8_Microblog::queryEvent($wrongType, '@BLOG', 'KO4YAW') === null, 'raw modem observation cannot trigger microblog query');
$wrongDestination = $postQuery; $wrongDestination['params']['TO'] = 'YY9YYY';
fixture_check(CM_FIDO_JS8_Microblog::queryEvent($wrongDestination, '@BLOG', 'KO4YAW') === null, 'microblog query for another station is rejected');
$set('microblogGroup','@BLOG'); $set('decodedCommands',[]); $set('blogQuery',null);
$blogCard = array_replace($card, ['js8_response_owner'=>'bbs','microblog_area_enabled'=>true,'js8_microblog_receive'=>true,'js8_microblog_direct_reply'=>true,'js8_microblog_group'=>'@BLOG']);
$set('serviceCard',$blogCard);
$wpdb = new class { public string $options = 'options'; public function prepare(...$args) { return $args; } public function get_var($query) { return null; } };
(new ReflectionMethod($worker,'handleModemText'))->invoke($worker,$postQuery,$now);
fixture_check(($get('blogQuery')['call'] ?? '')==='XX9XXX', 'complete modem POST? reaches the worker reply queue');

fixture_check(CM_FIDO_JS8_Port::formatQuery(['call'=>'XX9XXX','command'=>'INFO?'],$now,$card,'KO4YAW',[],[],null)==='XX9XXX INFO ANYTHING GOES BBS', 'JS8Modem INFO fallback is available');
fixture_check(CM_FIDO_JS8_Port::formatQuery(['call'=>'XX9XXX','command'=>'STATUS?'],$now,$card,'KO4YAW',[],[],null)==='XX9XXX STATUS ONLINE', 'JS8Modem STATUS fallback is available');
$buffer=fixture_payload($now,'HEARING?',3,'');
$buffer['frame_count']=2;
$progress=fixture_events($api,'RX.BUFFER',$buffer,$now);
(new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$progress[0],$now);
fixture_check($worker->status()['received_frames']===0, 'buffer progress does not count as a received frame');
$frame=fixture_events($api,'RX.FRAME',$buffer,$now);
foreach ($frame as $event) { (new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$event,$now); }
fixture_check($worker->status()['received_frames']===1, 'one modem frame observation counts once');
$buffers=$worker->status()['tx_queue']['buffers'];
fixture_check(count($buffers)===1 && ($buffers[0][4] ?? null)===2 && ($buffers[0][5] ?? '')==='frames observed', 'modem buffer progress is reported in frames');
$incomplete=$buffer; $incomplete['reason']='missing_slot'; $incomplete['structurally_complete']=false;
$closed=fixture_events($api,'RX.INCOMPLETE',$incomplete,$now);
(new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$closed[0],$now);
fixture_check($worker->status()['tx_queue']['buffers']===[], 'incomplete event clears corresponding modem progress');
echo "PASS $count focused JS8Modem receive and mailbox checks\n";
