<?php
/** Offline queue/authorization and actual worker API-wire regression. No RF or external services. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
function __($text, $domain = '') { return $text; }
function get_option($name, $default = []) { return $GLOBALS['settings'][$name] ?? $default; }
function wp_generate_uuid4() { static $n = 0; return sprintf('aaaaaaaa-bbbb-4ccc-8ddd-%012d', ++$n); }
function wp_is_uuid($id, $version = 4) { return preg_match('/^aaaaaaaa-bbbb-4ccc-8ddd-[0-9]{12}$/D', $id) === 1; }
function wp_rand($min, $max) { static $n = 0; return $min + $n++; }
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', sys_get_temp_dir() . '/js8-group-console-' . bin2hex(random_bytes(8)));
register_shutdown_function(static function (): void {
    foreach (glob(CM_FIDO_JS8_MESSAGE_LOG_DIR . '/*') ?: [] as $file) { unlink($file); }
    if (is_dir(CM_FIDO_JS8_MESSAGE_LOG_DIR)) { rmdir(CM_FIDO_JS8_MESSAGE_LOG_DIR); }
});
function wp_json_encode($data) { return json_encode($data); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
$_SERVER['DOCUMENT_ROOT'] = '';
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
class CM_FIDO_Settings { const OPTION_NAME = 'general'; }
class CM_FIDO_Packet_Mail_Settings { const OPTION_NAME = 'mail'; }
class CM_FIDO_Terminal_Callers {
    static function forWordPress($user) { return (object)['wordpress_user_id'=>$user,'id'=>10,'callsign_key'=>$user===1?'KO4YAW':'N0ABC']; }
    static function verified($user, $packet) { return !empty($GLOBALS['verified']) && $user>0; }
}
class CM_FIDO_KISS_Port_Settings {
    static function liveStatus() { return [7 => ['connected'=>true]]; }
    static function js8StateDirectory() { return CM_FIDO_JS8_MESSAGE_LOG_DIR; }
    static function ports() { return [7 => $GLOBALS['card']]; }
}
class CM_FIDO_RF_Beacon {
    static function choices($card,$status) { return empty($card['listen_only']) && !empty($status['connected']) ? ['heartbeat'=>true] : []; }
    static function endpoint($card) { return $card['host'].':'.$card['tcpport']; }
}
class GroupQueueFixture {
    public string $options='options';
    public array $rows=[];
    function prepare($sql,...$args) { return [$sql,$args]; }
    function get_var($prepared) { return $this->rows[$prepared[1][1]] ?? null; }
    function query($prepared) {
        [$sql,$args]=$prepared;
        if (str_starts_with($sql,'INSERT IGNORE')) {
            if (isset($this->rows[$args[1]])) { return 0; }
            $this->rows[$args[1]]='[]'; return 1;
        }
        if (str_starts_with($sql,'UPDATE') && ($this->rows[$args[2]] ?? null)===$args[3]) {
            $this->rows[$args[2]]=$args[1]; return 1;
        }
        if (str_starts_with($sql,'DELETE') && ($this->rows[$args[1]] ?? null)===$args[2]) {
            unset($this->rows[$args[1]]); return 1;
        }
        return 0;
    }
}
require __DIR__.'/../includes/class-cm-fido-js8-origin.php';
require __DIR__.'/../includes/class-cm-fido-js8-queries.php';
require __DIR__.'/../includes/class-cm-fido-js8-received.php';
require __DIR__.'/../worker/class-cm-fido-js8-port.php';
$GLOBALS['wpdb']=new GroupQueueFixture;
$GLOBALS['verified']=true;
$GLOBALS['settings']=['general'=>['enable_packet_mail'=>true],'mail'=>['nodecall'=>'KO4YAW-7']];
$GLOBALS['card']=['portnum'=>7,'enabled'=>true,'driver'=>'js8','host'=>'localhost','tcpport'=>2442,'listen_only'=>false,'station_query_callsign'=>'KO4YAW','radio_log_enabled'=>false];
$count=0;
function check($condition,$label) { if (!$condition) { throw new RuntimeException($label); } ++$GLOBALS['count']; }
function queue($dest,$command,$allow=true,$console=true,$user=1) {
    $id=null;
    $error=CM_FIDO_JS8_Queries::request($user,10,7,$dest,$command,$console,$id,$allow);
    return [$error,$id];
}
function takeJob() { return CM_FIDO_JS8_Queries::take(time(),static fn($port)=>$port===7); }
function field($worker,$name,$value) { (new ReflectionProperty($worker,$name))->setValue($worker,$value); }
$now=time();
foreach ([['@mygroup','snr?','@MYGROUP','SNR?'],['@MYGROUP','MSG message to group','@MYGROUP','MSG message to group'],
    ['@ALLCALL','Hello all','@ALLCALL','Hello all'],['@GROUP/1','INFO?','@GROUP/1','INFO?'],
    ['@AB/CDE/FGH','GRID?','@AB/CDE/FGH','GRID?'],['@ABCDEFGH','QUERY CALL XX9XXX?','@ABCDEFGH','QUERY CALL XX9XXX?'],
    ['XX9XXX','MSG hello','XX9XXX','MSG hello']] as [$dest,$input,$expectedDest,$expectedCmd]) {
    [$error,$id]=queue($dest,$input);
    check($error===null && $id!==null,'standard caller queues '.$dest.' '.$input);
    $job=takeJob();
    check($job['destination']===$expectedDest && $job['command']===$expectedCmd,'literal group addressing and command normalization');
    check(CM_FIDO_JS8_Queries::authorized($job,'KO4YAW',$now),'worker reauthorizes');
    check(takeJob()===null,'exact queue consumed once');
    $worker=new CM_FIDO_JS8_Port($GLOBALS['card'],[],[],'KO4YAW',7);
    $socket=fopen('php://temp','w+'); field($worker,'socket',$socket); field($worker,'listenOnly',false);
    field($worker,'job',['kind'=>'station-query']+$job);
    field($worker,'checks',['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
        'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
        'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']]);
    (new ReflectionMethod($worker,'completeHeartbeat'))->invoke($worker,$now,$GLOBALS['card']);
    rewind($socket); $wire=json_decode(stream_get_contents($socket),true);
    check($wire['type']==='TX.SEND_MESSAGE' && $wire['value']===$expectedDest.' '.$expectedCmd,'one native API submission with exact destination and command');
    fclose($socket);
}
$log = CM_FIDO_JS8_MESSAGE_LOG_DIR . '/port-7-js8-' . gmdate('Y-m-d',$now) . '.jsonl';
check(is_file($log),'private message diagnostic archive was created');
$submitted = [];
foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $envelope = json_decode($line,true,512,JSON_THROW_ON_ERROR);
    check(hash('sha256',$envelope['record'])===$envelope['sha256'],'archive record integrity');
    $row = json_decode($envelope['record'],true,512,JSON_THROW_ON_ERROR);
    if ($row['kind']==='tx.submitted' && $row['direction']==='TX') {
        check($row['status']==='api_submitted_rf_unconfirmed','archive distinguishes submission from RF delivery');
        if (isset($row['text'])) {
            $submitted[$row['to']] = $row['text'];
        }
    }
}
check(($submitted['@MYGROUP']??null)==='@MYGROUP MSG message to group'
    && ($submitted['XX9XXX']??null)==='XX9XXX MSG hello','group and individual message submissions recorded in private archive');
foreach ([['@GROUPNAME','SNR?'],['@','SNR?'],['@A//B','SNR?'],['@ABCD/EF','SNR?'],['@A-B','SNR?'],['@HB','HEARTBEAT DM79'],
    ['@ALLCALL','HB DM79'],['@ALLCALL','heartbeat DM79'],['@MYGROUP','>XX9XXX TEST'],['@MYGROUP','MSG'],['@MYGROUP',"TEXT\nHB"]] as [$dest,$cmd]) {
    check(queue($dest,$cmd)[0]!==null && takeJob()===null,'reject invalid/reserved '.$dest.' '.$cmd);
}
check(queue('@MYGROUP','SNR?',false)[0]!==null,'web/free-text and mailbox helper cannot queue group without explicit console permission');
check(queue('@MYGROUP','SNR?',true,false)[0]!==null,'node query cannot queue group');
check(queue('@MYGROUP','SNR?',true,true,2)[0]!==null,'callsign mismatch denied');
$GLOBALS['verified']=false; check(queue('@MYGROUP','SNR?')[0]!==null,'unverified caller denied'); $GLOBALS['verified']=true;
$GLOBALS['card']['listen_only']=true; check(queue('@MYGROUP','SNR?')[0]!==null,'Listen only denies group'); $GLOBALS['card']['listen_only']=false;
check(queue('@MYGROUP','SNR?')[0]===null,'group queue available');
check(queue('@ALLCALL','HELLO')[0]===null,'second request occupies a separate queue entry');
for ($i=2; $i<16; ++$i) { check(queue('@MYGROUP','SNR?')[0]===null,'bounded interactive queue accepts slot'); }
check(queue('@MYGROUP','SNR?')[0]!==null,'seventeenth pending request cannot overwrite queued work');
$job=takeJob();
check($job['destination']==='@MYGROUP' && takeJob()['destination']==='@ALLCALL','separate queued entries preserve order');
for ($i=2; $i<16; ++$i) { check(takeJob()!==null,'remaining request claimed once'); }
check(takeJob()===null,'queue fully drained');
foreach ([['group_destination'=>false],['from_console'=>false],['destination'=>'@HB'],['command'=>'HB DM79'],['expires'=>$now-1],['operator'=>'N0ABC'],['destination'=>[]]] as $override) {
    check(!CM_FIDO_JS8_Queries::authorized(array_replace($job,$override),'KO4YAW',$now),'invalidated group job denied');
}
$GLOBALS['verified']=false;
check(!CM_FIDO_JS8_Queries::authorized($job,'KO4YAW',$now),'changed caller authorization denied at worker');
echo "PASS: $count group console checks\n";
