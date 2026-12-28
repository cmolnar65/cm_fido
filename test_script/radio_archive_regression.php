<?php
/** Offline archive regression; no network, database, actual modem or WordPress required. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('ABSPATH', __DIR__);
define('CM_FIDO_RADIO_ARCHIVE_DIR', sys_get_temp_dir() . '/radio-archive-fixture-' . bin2hex(random_bytes(8)));
define('CM_FIDO_JS8_STATE_DIR', CM_FIDO_RADIO_ARCHIVE_DIR . '/state');
function get_option($name, $default = false) { return $default; }
class CM_FIDO_Packet_Mail_Settings { const OPTION_NAME = 'packet'; }
function __($s, $domain = '') { return $s; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_html__($s, $domain = '') { return esc_html($s); }
function current_user_can($cap) { return !empty($GLOBALS['admin']); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_attr($s); }
function esc_html_e($s,$d='') { echo esc_html($s); }
function wp_unslash($v) { return $v; }
function wp_html_excerpt($s,$n) { return substr($s,0,$n); }
function wp_create_nonce($s) { return 'nonce'; }
function wp_nonce_field(...$args) { echo '<input name="radio_archive_nonce" value="nonce">'; }
function check_admin_referer($action,$key) { if (($_GET[$key]??'')!=='nonce') throw new RuntimeException('nonce rejected'); }
function admin_url($s) { return '/wp-admin/'.$s; }
function add_query_arg($args,$url) { return $url.'?'.http_build_query($args); }
function selected($a,$b,$echo=true) { $v=$a===$b?'selected':'';if($echo) echo $v;return $v; }
function size_format($n) { return (string)$n.' B'; }
class WP_Error { public function __construct(public $code,public $message) {} }

function wp_die($message, $title = '', $args = []) { throw new RuntimeException('denied'); }
function wp_timezone() { return new DateTimeZone('America/Denver'); }
class CM_FIDO_JS8_Queries {
    public static function observe(...$args): void {}
    public static function stationCall(array $settings): string { return explode('-', strtoupper(trim((string) ($settings['nodecall'] ?? ''))), 2)[0]; }
}
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../includes/class-cm-fido-js8-origin.php';
require __DIR__ . '/../includes/class-cm-fido-kiss-port-settings.php';
require __DIR__ . '/../includes/class-cm-fido-radio-archive.php';
require __DIR__ . '/../includes/class-cm-fido-radio-archive-admin.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
require __DIR__ . '/../worker/class-cm-fido-js8net-port.php';

$count = 0;
function check(bool $ok, string $label): void {
    global $count;
    if (!$ok) { throw new RuntimeException($label); }
    $count++;
}
function setField(object $object, string $name, $value): void {
    (new ReflectionProperty($object, $name))->setValue($object, $value);
}
$dir = CM_FIDO_RADIO_ARCHIVE_DIR;
$now = time();
$day = gmdate('Y-m-d', $now);
$card = ['portnum'=>7, 'driver'=>'js8', 'enabled'=>1, 'host'=>'localhost', 'tcpport'=>2442, 'channel'=>0,
    'radio_log_enabled'=>true, 'radio_log_rx'=>true, 'radio_log_tx'=>true, 'radio_log_events'=>true,
    'radio_log_days'=>365, 'radio_log_content'=>false, 'radio_log_overheard'=>false];
$f = CM_FIDO_Radio_Archive_Admin::filters(['from'=>$day,'to'=>$day], $now);
$rows = static fn(array $filters = []) => iterator_to_array(CM_FIDO_Radio_Archive::rows($dir, array_replace($f,$filters)), false);
try {
    $sanitize = new ReflectionMethod(CM_FIDO_KISS_Port_Settings::class,'sanitize');
    $kissForm=['driver'=>'kiss','host'=>'localhost','id'=>'RF','portnum'=>'7','enabled'=>'1','digiflag'=>'0']
        + array_map(static fn(array $field): string => (string)$field[3],CM_FIDO_KISS_Port_Settings::numberFields());
    $kiss=$sanitize->invoke(null,$kissForm);
    check(is_array($kiss) && $kiss['netrom_advertise']===25 && !$kiss['netrom_peers'],
        'A KISS form without NET/ROM fields keeps the default cap and remains opt-in');
    $kiss=$sanitize->invoke(null,$kissForm+['netrom_peers'=>'K1LAB','netrom_advertise'=>'0']);
    check(is_array($kiss) && $kiss['netrom_advertise']===0 && $kiss['netrom_peers']===['K1LAB'],
        'KISS configuration accepts the home-station-only cap');
    $kiss=$sanitize->invoke(null,$kissForm+['netrom_advertise'=>'26']);
    check($kiss instanceof WP_Error && $kiss->code==='bad_netrom_limit','KISS configuration rejects more than 25 advertised routes');
    $form=['driver'=>'js8','host'=>'localhost','id'=>'RF','portnum'=>'7','js8_tcpport'=>'2442','enabled'=>'1'];
    $saved=$sanitize->invoke(null,$form);
    check(is_array($saved) && !$saved['radio_log_enabled'] && $saved['radio_log_days']===365,'existing/new port archive off default');
    check($saved['js8_rx_protection'] && $saved['js8_rx_protection_slots']===6,'receive protection defaults enabled, six slots');
    $rx=$sanitize->invoke(null,$form+['js8_rx_protection'=>'0','js8_rx_protection_slots'=>'12']);
    check(!$rx['js8_rx_protection'] && $rx['js8_rx_protection_slots']===12,'explicit disabled protection and custom slots saved');
    $warnings=[];
    $invalid=$sanitize->invokeArgs(null,[$form+['js8_rx_protection_slots'=>'13','radio_log_enabled'=>'1'],$rx,&$warnings]);
    check(is_array($invalid) && $invalid['js8_rx_protection_slots']===12 && $invalid['radio_log_enabled']
        && in_array('Receive protection must be 1–12 slots.',$warnings,true),'out of range receive slots retain prior value and preserve valid changes');
    $warnings=[];
    $invalid=$sanitize->invokeArgs(null,[$form+['js8_rx_protection_slots'=>'0'],[],&$warnings]);
    check(is_array($invalid) && $invalid['js8_rx_protection_slots']===6
        && in_array('Receive protection must be 1–12 slots.',$warnings,true),'zero receive slots use default and identify invalid field');
    $saved=$sanitize->invoke(null,$form+['radio_log_enabled'=>'1','radio_log_rx'=>'1','radio_log_content'=>'1','radio_log_days'=>'0']);
    check($saved['radio_log_enabled'] && $saved['radio_log_rx'] && $saved['radio_log_content'] && !$saved['radio_log_tx'] && $saved['radio_log_days']===0,'actual port settings saved independently');
    $warnings=[];
    $invalid=$sanitize->invokeArgs(null,[$form+['radio_log_days'=>'3651','radio_log_tx'=>'1'],$saved,&$warnings]);
    check(is_array($invalid) && $invalid['radio_log_days']===0 && $invalid['radio_log_tx']
        && in_array('Enter 0 to 3650 archive retention days (0 for indefinite retention).',$warnings,true),
        'invalid retention retains prior value, saves valid changes and identifies invalid field');
    check(!$sanitize->invoke(null,$form+['radio_log_enabled'=>['1']])['radio_log_enabled'],'malformed checkbox rejected');
    $netForm=array_replace($form,['driver'=>'js8net','js8net_tcpport'=>'2443','radio_log_enabled'=>'1','radio_log_rx'=>'1']);
    check($sanitize->invoke(null,$netForm)['radio_log_enabled'],'JS8Net archive option saved');
    $disabled = new CM_FIDO_Radio_Archive(7,'js8', ['driver'=>'js8'], $dir);
    $disabled->event('RX','RX.DIRECTED',$now,['text'=>'not recorded']);
    check(!is_dir($dir),'disabled default creates no directory');
    $unsupported = new CM_FIDO_Radio_Archive(7,'axip',array_replace($card,['driver'=>'axip']),$dir);
    $unsupported->event('TX','TX.START',$now);
    check(!is_dir($dir),'non-RF driver not accepted');
    $a = new CM_FIDO_Radio_Archive(7,'js8',$card,$dir);
    $a->event('RX','RX.DIRECTED',$now,['from'=>'XX9XXX','to'=>'KO4YAW','local'=>'KO4YAW','dial'=>14078000,'text'=>'private']);
    $a->event('RX','RX.ACTIVITY',$now,['text'=>'overheard'],true);
    $a->event('TX','TX.SEND_MESSAGE',$now,['status'=>'requested_unconfirmed','text'=>'secret']);
    $a->event('TX','TX.START',$now,['status'=>'api_tx_started']);
    check(count($rows())===3,'RX/TX and overheard exclusion');
    check(!isset($rows()[0]['text']) && !isset($rows()[1]['text']),'content off excludes text all directions');
    check($rows()[1]['status']==='requested_unconfirmed' && $rows()[2]['status']==='api_tx_started','requests and observed TX separated');
    check(count($rows(['band'=>'20m']))===1 && count($rows(['call'=>'XX9XXX']))===1,'band callsign filters');
    check(count($rows(['direction'=>'TX']))===2,'direction filter');
    check(count($rows(['port'=>8]))===0,'port filter');
    check($a->status()['last_write']===$now && $a->status()['failures']===0,'status');
    $full = array_replace($card,['radio_log_content'=>true,'radio_log_overheard'=>true]);
    $a->configure($full,$now,'KO4YAW');
    $a->event('RX','RX.ACTIVITY',$now,['text'=>'=HYPERLINK("x")'],true);
    check(count($rows(['search'=>'hyperlink']))===1 && $rows()[3]['overheard']===true,'content and overheard explicit opt-in');
    $b = new CM_FIDO_Radio_Archive(8,'js8',array_replace($card,['radio_log_rx'=>false]),$dir);
    $b->event('RX','RX.DIRECTED',$now);
    $b->event('TX','TX.END',$now,['status'=>'api_tx_ended']);
    check(count($rows(['port'=>8]))===1,'second port independent direction policy');
    $a->configure([], $now,'KO4YAW');
    $n=count($rows());
    $a->event('TX','TX.END',$now);
    check(count($rows())===$n && !$a->status()['enabled'],'disable takes effect without deleting archive');
    $a = new CM_FIDO_Radio_Archive(7,'js8',$full,$dir);
    $a->event('RX','RX.DIRECTED',$now,['text'=>'after restart','dial'=>7078000]);
    check(count($rows())===$n+1 && count($rows(['band'=>'40m']))===1,'restart appends to existing archive');
    $file = $dir . '/port-7-js8-' . $day . '.jsonl';
    file_put_contents($file, '{"bad":1}', FILE_APPEND);
    $a->event('EVENT','api.connected',$now);
    check(count(array_filter($rows(),static fn($r)=>$r['kind']==='archive.integrity_error'))===1,'partial line detected and next append recovered');
    check(count($rows(['port'=>7,'search'=>'after restart']))===2,'integrity warning retained even under search');
    $a->event('EVENT','old',$now-400*86400);
    $old = $dir . '/port-7-js8-' . gmdate('Y-m-d',$now-400*86400) . '.jsonl';
    check(is_file($old),'old day file');
    check(CM_FIDO_Radio_Archive::maintain($dir,[7=>array_replace($full,['radio_log_enabled'=>false])],$now)===0 && is_file($old),'disable preserves history');
    check(CM_FIDO_Radio_Archive::maintain($dir,[7=>array_replace($full,['radio_log_days'=>0])],$now)===0,'infinite retention');
    check(CM_FIDO_Radio_Archive::maintain($dir,[7=>$full],$now)===1 && !is_file($old),'expired UTC day pruned');
    check(CM_FIDO_Radio_Archive::storage($dir)[7]>0 && CM_FIDO_Radio_Archive::storage($dir)[8]>0,'byte usage by port');
    $fail = new CM_FIDO_Radio_Archive(7,'js8',$full,$file . '/unavailable');
    $fail->event('RX','RX.DIRECTED',$now);
    check($fail->status()['failures']===1 && $fail->status()['error']==='write_failed','failure visible and does not throw');
    $export = fopen('php://temp','w+');
    CM_FIDO_Radio_Archive_Admin::writeCsv($export,$dir,array_replace($f,['zone'=>'Asia/Kolkata']));
    rewind($export);$csv=stream_get_contents($export);fclose($export);
    check(str_contains($csv,"'=HYPERLINK") && str_contains($csv,'+05:30') && str_contains($csv,'archive.integrity_error'),'CSV sanitized, timezone, integrity warning');
    check(CM_FIDO_Radio_Archive::csvValue("+cmd")==="'+cmd" && CM_FIDO_Radio_Archive::csvValue("ok")==='ok','CSV injection protection');
    try { CM_FIDO_Radio_Archive_Admin::filters(['from'=>'2020-01-01','to'=>$day],$now);check(false,'range rejected'); } catch(InvalidArgumentException $e) {check(true,'range validated');}
    check(CM_FIDO_Radio_Archive_Admin::filters(['port'=>'../7','direction'=>'bad','band'=>'bad','call'=>'<bad>','zone'=>'bad'],$now)['port']===0,'unsafe filter rejected');
    try { CM_FIDO_Radio_Archive_Admin::render();check(false,'admin view allowed'); } catch(RuntimeException $e) {check($e->getMessage()==='denied','admin view denies unauthorized');}
    try { CM_FIDO_Radio_Archive_Admin::export();check(false,'export allowed'); } catch(RuntimeException $e) {check($e->getMessage()==='denied','export denies unauthorized');}
    $GLOBALS['admin']=true;
    $_GET=['radio_archive_filter'=>'1','radio_archive_nonce'=>'bad'];
    try { CM_FIDO_Radio_Archive_Admin::render();check(false,'nonce accepted'); } catch(RuntimeException $e) {check($e->getMessage()==='nonce rejected','invalid filter nonce rejected');}
    $a->event('RX','RX.DIRECTED',$now,['text'=>'<script>alert(1)</script>','local'=>'KO4YAW']);
    $_GET=['radio_archive_filter'=>'1','radio_archive_nonce'=>'nonce','port'=>'7','from'=>$day,'to'=>$day];
    ob_start(); CM_FIDO_Radio_Archive_Admin::render(); $html=ob_get_clean();
    check(str_contains($html,'Radio Activity Log') && str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html,'<script>alert(1)</script>'),'authorized log viewer escapes RF data');
    check(str_contains($html,'Export filtered CSV') && str_contains($html,'archive.integrity_error'),'viewer export link and integrity warning');
    unset($GLOBALS['admin']); $_GET=[];
    // Actual adapter: exercise receive event ingestion, not merely the storage class.
    $worker=new CM_FIDO_JS8_Port(array_replace($full,['portnum'=>9]),[],[],'KO4YAW',9);
    $method=new ReflectionMethod($worker,'receive');
    $method->invoke($worker,json_encode(['type'=>'RX.DIRECTED','value'=>'KO4YAW TEST','params'=>['FROM'=>'XX9XXX','TO'=>'KO4YAW','DIAL'=>7078000,'OFFSET'=>700,'SNR'=>-17]]),$now);
    $method->invoke($worker,json_encode(['type'=>'RX.ACTIVITY','value'=>'unidentified','params'=>['SNR'=>-20]]),$now);
    $method->invoke($worker,json_encode(['type'=>'RX.ACTIVITY','value'=>'XX9XXX: HELLO ','params'=>['BITS'=>1,'DIAL'=>7078000,'OFFSET'=>700,'SPEED'=>1]]),$now);
    $method->invoke($worker,json_encode(['type'=>'RX.ACTIVITY','value'=>'WORLD','params'=>['BITS'=>2,'DIAL'=>7078000,'OFFSET'=>700,'SPEED'=>1]]),$now);
    $method->invoke($worker,json_encode(['type'=>'TX.START','params'=>[]]),$now);
    $method->invoke($worker,json_encode(['type'=>'TX.FRAME','value'=>'actual frame','params'=>['DIAL'=>7078000]]),$now);
    $method->invoke($worker,json_encode(['type'=>'TX.END','params'=>[]]),$now);
    setField($worker,'dialPollId',123);
    $method->invoke($worker,json_encode(['type'=>'RIG.FREQ','params'=>['_ID'=>123,'DIAL'=>14078000]]),$now);
    $w=$rows(['port'=>9]);
    check(count(array_filter($w,static fn($r)=>$r['direction']==='RX'))===5,'adapter receives directed, unknown and assembled frames');
    check(count(array_filter($w,static fn($r)=>$r['kind']==='RX.ASSEMBLED' && $r['text']==='XX9XXX: HELLO WORLD'))===1,'assembled text logged as separate observation');
    check(count(array_filter($w,static fn($r)=>$r['kind']==='TX.FRAME' && ($r['text']??'')==='actual frame'))===1,'native TX frame content when exposed');
    check(count(array_filter($w,static fn($r)=>$r['kind']==='rig.frequency' && $r['dial']===14078000))===1,'correlated band change logged');
    check(count(array_filter($w,static fn($r)=>$r['kind']==='RX.DIRECTED' && $r['frequency']===7078700))===1,'actual RX frequency metadata');
    // Simulate a preflight-approved heartbeat with a memory-only API stream.
    // Archive-specific test: disable the independent RX guard after observing directed traffic.
    (new ReflectionProperty($worker, 'rxProtection'))->getValue($worker)->configure(['js8_rx_protection'=>false]);
    $socket=fopen('php://temp','w+');setField($worker,'socket',$socket);setField($worker,'listenOnly',false);
    setField($worker,'job',['kind'=>'manual']);
    setField($worker,'checks',['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
        'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
        'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']]);
    (new ReflectionMethod($worker,'completeHeartbeat'))->invoke($worker,$now,$full);
    rewind($socket);$command=json_decode(stream_get_contents($socket),true);fclose($socket);
    check($command['type']==='STATION.SEND_HB','memory-only transmit request created');
    check(count(array_filter($rows(['port'=>9]),static fn($r)=>$r['kind']==='STATION.SEND_HB' && $r['status']==='requested_unconfirmed'))===1,'actual worker request never marked transmitted');
    $worker->archiveStop($now);
    check(count(array_filter($rows(['port'=>9]),static fn($r)=>$r['kind']==='worker.stop'))===1,'worker stop event');
    $net=new CM_FIDO_JS8Net_Port(array_replace($full,['portnum'=>10,'driver'=>'js8net']));
    $netReceive=new ReflectionMethod($net,'receive');
    $netReceive->invoke($net,json_encode(['type'=>'hello','callsign'=>'KO4YAW','rig'=>['online'=>true]]),(float)$now);
    $netReceive->invoke($net,json_encode(['type'=>'decoded','text'=>'not supported']),(float)$now);
    check(count(array_filter($rows(['port'=>10]),static fn($r)=>$r['kind']==='decoded'))===0,'invalid JS8Net frame rejected');
    $netReceive->invoke($net,json_encode(['type'=>'decoded','data'=>'XX9XXX: KO4YAW TEST','frame_type'=>1,
        'utc'=>(int)gmdate('His',$now),'frequency'=>700,'mode'=>0,'snr'=>-12]),(float)$now);
    check(count(array_filter($rows(['port'=>10]),static fn($r)=>$r['kind']==='decoded' && ($r['text']??'')==='XX9XXX: KO4YAW TEST'
        && $r['status']==='api_frame_observed'))===1,'JS8Net current frame metadata and opt-in content, no verified message claim');
    echo "PASS $count radio archive checks\n";
} finally {
    foreach(glob($dir.'/*')?:[] as $path) { unlink($path); }
    if(is_dir($dir)) { rmdir($dir); }
}
