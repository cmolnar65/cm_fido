<?php
/** Offline JS8 band, cache, map data and terminal lookup checks. Run with php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
function __($text, $domain = '') { return $text; }
function esc_html($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function esc_attr($v) { return esc_html($v); }
function esc_url($v) { return esc_attr($v); }
function esc_html__($v,$domain='') { return esc_html($v); }
function esc_attr__($v,$domain='') { return esc_attr($v); }
function determine_locale() { return 'en_US'; }
function wp_create_nonce($action) { return 'fixture-nonce'; }
function get_current_user_id() { return 0; }
function current_user_can($cap) { return false; }
function get_option($name,$default=[]) { return ['locator'=>$GLOBALS['fixtureLocator'] ?? 'DM79','nodecall'=>'KO4YAW-7']; }
function wp_json_encode($v) { return json_encode($v); }
require_once __DIR__.'/../includes/class-cm-fido-menu-standard.php';
function add_query_arg($key,$value,$url) { return $url.'?'.http_build_query([$key=>$value]); }
class CM_FIDO_BBS_URL { public static function url($path='') { return '/anythinggoes/'.$path; } }
function number_format_i18n($value, $decimals = 0) { return number_format($value, $decimals, '.', ''); }
function maybe_unserialize($value) { return is_array($value) ? $value : []; }
class CM_FIDO_KISS_Port_Settings {
    public static array $status = [];
    public static string $dir;
    public static function ports(): array { return [7 => ['enabled' => true, 'driver' => 'js8'], 8 => ['enabled' => true, 'driver' => 'js8']]; }
    public static function js8StateDirectory(): string { return self::$dir; }
    public static function liveStatus(): array { return self::$status; }
}
class CM_FIDO_Settings { const OPTION_NAME = 'general'; }
class CM_FIDO_Packet_Mail_Settings { const OPTION_NAME = 'packet'; }
class CM_FIDO_JS8_Queries {
    public static function station(): string { return 'KO4YAW'; }
    public static function stationCall(array $settings): string { return 'KO4YAW'; }
    public static function observe(...$args): void {}
    public static function latest($user): array { return []; }
    public static function operator($user,$packet): string { return ''; }
}
class FixtureDB {
    public string $options = 'options';
    public array $spots = [];
    public function prepare(...$args): string { return 'mock'; }
    public function get_results(...$args): array {
        return [['option_name'=>'general','option_value'=>['enable_packet_mail'=>true,'js8_psk_reporter'=>true]],
            ['option_name'=>'packet','option_value'=>[]],
            ['option_name'=>'cm_fido_js8_psk_reporter_cache','option_value'=>['station'=>'KO4YAW','spots'=>$this->spots]]];
    }
}
$wpdb = new FixtureDB();
require __DIR__ . '/../includes/class-cm-fido-js8-web.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../includes/class-cm-fido-js8-psk-reporter.php';
require __DIR__ . '/../includes/class-cm-fido-js8-reachability.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
require __DIR__ . '/../worker/class-cm-fido-packet-terminal-session.php';
$checks = 0;
function check(bool $ok, string $name): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($name); }
    $checks++;
}
$now = time();
$dir = sys_get_temp_dir() . '/js8-band-' . bin2hex(random_bytes(8));
mkdir($dir);
CM_FIDO_KISS_Port_Settings::$dir = $dir;
try {
    foreach (CM_FIDO_JS8_Received::BANDS as $band => [$lo, $hi]) {
        check(CM_FIDO_JS8_Received::band($lo) === $band && CM_FIDO_JS8_Received::band($hi) === $band, $band . ' boundaries');
    }
    check(CM_FIDO_JS8_Received::band(null) === 'unknown' && CM_FIDO_JS8_Received::band(123) === 'unknown', 'unknown');
    check(CM_FIDO_JS8_Received::bandArgument('20M') === '20m' && CM_FIDO_JS8_Received::bandArgument('') === 'all'
        && CM_FIDO_JS8_Received::bandArgument('garbage') === null, 'command band syntax');
    $make = static fn(int $dial, string $call = 'XX9XXX'): array => ['type'=>'RX.SPOT','params'=>['CALL'=>$call,'GRID'=>'DM79','DIAL'=>$dial,'OFFSET'=>700,'SNR'=>-15]];
    $old = CM_FIDO_JS8_Received::spot($make(14078000), $now - 120);
    $new = CM_FIDO_JS8_Received::spot($make(7078000), $now);
    check($old['frequency'] === 14078700 && $new['dial'] === 7078000, 'record frequencies');
    $worker = new CM_FIDO_JS8_Port(['portnum'=>7,'host'=>'localhost','tcpport'=>2442,'channel'=>0], ['XX9XXX'=>$old]);
    $receive = new ReflectionMethod($worker, 'receive');
    $receive->invoke($worker,json_encode($make(7078000)), $now);
    $receive->invoke($worker,json_encode($make(7078000)), $now+1);
    check(count($worker->stations()) === 2 && $worker->stations()['XX9XXX:20m']['time'] === $now-120, 'band switch preserves 20m and deduplicates 40m');
    file_put_contents(CM_FIDO_JS8_Received::path(7), json_encode($worker->stations()));
    file_put_contents(CM_FIDO_JS8_Received::path(8), json_encode(['XX9XXX'=>$old]));
    check(count(CM_FIDO_JS8_Received::read(7)) === 2 && isset(CM_FIDO_JS8_Received::read(8)['XX9XXX:20m']), 'restart and legacy migration');
    $r = static fn(int $dial, string $call, array $heard): array => ['call'=>$call,'to'=>'KO4YAW','time'=>$now,'heard'=>$heard,'dial'=>$dial];
    file_put_contents(CM_FIDO_JS8_Received::hearingPath(7), json_encode([
        'XX9XXX:20m'=>$r(14078000,'XX9XXX',['KO4YAW']),
        'XX9XXX:40m'=>$r(7078000,'XX9XXX',['KO4YAW']),
        'XX9XXY:40m'=>$r(7078000,'XX9XXY',['XX9XXX'])]));
    check(count(CM_FIDO_JS8_Received::hearingReports($now,'all',true)) === 3, 'multiband hearing retained');
    check(count(CM_FIDO_JS8_Received::hearingReports($now,'20m')) === 1, 'HEARD filter');
    $wpdb->spots = [
        ['call'=>'XX9XXX','frequency'=>14078800,'grid'=>'DM79','time'=>$now-5],
        ['call'=>'XX9XXX','frequency'=>7078700,'grid'=>'DM79','time'=>$now-10],
        ['call'=>'XX9XXX','frequency'=>7078800,'grid'=>'DM79','time'=>$now-20],
        ['call'=>'XX9XXY','frequency'=>7078700,'grid'=>'','time'=>$now-1],
        ['call'=>'XX9XXZ','frequency'=>14078700,'grid'=>'DM78','time'=>$now-86401]];
    $markers = CM_FIDO_JS8_PSK_Reporter::mapMarkers(['spots'=>$wpdb->spots],$now);
    check(count($markers)===2 && array_column($markers,'band')===['20m','40m'], 'PSK same-band collapse, per-band retention, expired and gridless excluded');
    $history = CM_FIDO_JS8_PSK_Reporter::mapHistory(['spots'=>$wpdb->spots], [
        ['call'=>'XX9OLD','frequency'=>7078700,'grid'=>'DM78','time'=>$now-86400],
        ['call'=>'XX9XXX','frequency'=>7078900,'grid'=>'DM79','time'=>$now-2]], $now);
    $cache = ['map_history'=>$history, 'spots'=>[]];
    check(count($history)===4 && $history[1]['time']===$now-2, 'retain latest per band across fetches including gridless, expire past 24 hours');
    check(count(CM_FIDO_JS8_PSK_Reporter::mapMarkers($cache,$now))===3
        && count(CM_FIDO_JS8_PSK_Reporter::mapMarkers($cache,$now+1))===2, '24-hour PSK pin boundary');
    check(isset(CM_FIDO_JS8_Reachability::whoHeard($now, [], $cache, 'KO4YAW', 'all', true)['XX9OLD'])
        && !CM_FIDO_JS8_Reachability::whoHeard($now, [], $cache, 'KO4YAW'), 'map history isolated from terminal and routes');
    $all=implode("\n", CM_FIDO_JS8_Reachability::whoLines($now));
    $hf=implode("\n", CM_FIDO_JS8_Reachability::whoLines($now,'20m'));
    $lf=implode("\n", CM_FIDO_JS8_Reachability::whoLines($now,'40M'));
    check(str_contains($all,'20m') && str_contains($all,'40m') && str_contains($all,'HEARING') && str_contains($all,'PSK Reporter'), 'WHOHEARD all');
    check(str_contains($hf,'20m') && !str_contains($hf,'40m') && !str_contains($hf,'XX9XXY'), 'WHOHEARD 20M');
    check(str_contains($lf,'40m') && !str_contains($lf,'20m') && str_contains($lf,'XX9XXY'), 'WHOHEARD 40M includes gridless');
    check(str_contains(implode(' ',CM_FIDO_JS8_Reachability::whoLines($now,'bogus')),'Use WHOHEARD'), 'invalid band read-only usage');
    check(str_contains(implode(' ',CM_FIDO_JS8_Reachability::routeLines('XX9XXY 40M',$now)), 'KO4YAW -> XX9XXX -> XX9XXY'), 'same-band relay observation');
    check(!str_contains(implode(' ',CM_FIDO_JS8_Reachability::routeLines('XX9XXY 20M',$now)), 'KO4YAW -> XX9XXX -> XX9XXY'), 'no cross-band relay');
    CM_FIDO_KISS_Port_Settings::$status=[7=>['connection_state'=>'connected','dial'=>7078000,'dial_time'=>$now],
        8=>['connection_state'=>'connected','dial'=>14078000,'dial_time'=>$now-90]];
    check(CM_FIDO_JS8_Received::currentBands()===[7=>'40m'], 'fresh current port only');
    check(CM_FIDO_JS8_Received::currentRadios()===[7=>['band'=>'40m','dial'=>7078000]], 'fresh dial frequency only');
    $poll = new ReflectionProperty($worker,'dialPollId');
    $poll->setValue($worker,123);
    $receive->invoke($worker,json_encode(['type'=>'RIG.FREQ','params'=>['_ID'=>122,'DIAL'=>7078000]]),$now);
    check($worker->status()['dial']===null, 'ignore uncorrelated response');
    $receive->invoke($worker,json_encode(['type'=>'RIG.FREQ','params'=>['_ID'=>123,'DIAL'=>7078000]]),$now);
    check($worker->status()['dial']===7078000 && $worker->status()['dial_time']===$now, 'read-only RIG.FREQ correlation');
    if (function_exists('simplexml_load_string')) {
        $xml = '<receptionReports><receptionReport senderCallsign="KO4YAW" receiverCallsign="XX9XXX" receiverLocator="DM79" mode="JS8" frequency="14078700" flowStartSeconds="'.$now.'" sNR="-17"/><receptionReport senderCallsign="KO4YAW" receiverCallsign="XX9XXX" receiverLocator="DM79" mode="JS8" frequency="7078700" flowStartSeconds="'.$now.'"/></receptionReports>';
        $parsed = CM_FIDO_JS8_PSK_Reporter::parse($xml, 'KO4YAW', $now);
        check(count($parsed)===2 && $parsed[0]['snr']===-17, 'PSK XML retains separate band and SNR');
    }
    ob_start();
    CM_FIDO_JS8_Received::render();
    $html = ob_get_clean();
    check(str_contains($html, 'id="cm-fido-js8-window"') && str_contains($html, 'data-heard="')
        && str_contains($html, '<details class="cm-fido-js8-groups" open><summary>'), 'time selector, report timestamps and collapsible groups');
    check(str_contains($html,'data-key="7:XX9XXX:20m"') && str_contains($html,'data-key="7:XX9XXX:40m"') && str_contains($html,'data-key="8:XX9XXX:20m"'), 'map renders separate callsign, band, port');
    check(str_contains($html,'class="cm-fido-js8-current-data"') && str_contains($html,'data-radios=') && str_contains($html,'data-band="40m"') && str_contains($html,'data-band="20m"'), 'current band and report data');
    $session = new CM_FIDO_Packet_Terminal_Session([],false);
    $command = new ReflectionMethod($session,'js8ReachabilityCommand');
    check($command->invoke($session,'WHOHEARD 20M',0) && str_contains($session->output,'20m') && !str_contains($session->output,'40m'), 'Node terminal command filter');
    $session->output='';
    check($command->invoke($session,'WHOHEARD',7) && str_contains($session->output,'40m') && str_contains($session->output,'20m'), 'native console all bands');
    $session->output='';
    check($command->invoke($session,'WHOHEARD INVALID',7) && str_contains($session->output,'Use WHOHEARD'), 'invalid terminal filter consumed, not sent as directed query');
    $ansi = new CM_FIDO_Packet_Terminal_Session([],false,'',false,false,'',0,'ssh');
    check($command->invoke($ansi,'WHOHEARD 40M',7), 'ANSI console command consumed');
    $monitor = (new ReflectionProperty($ansi, 'monitorLines'))->getValue($ansi);
    $displayed = implode(' ', array_column($monitor,0));
    check(str_contains($displayed,'40m') && !str_contains($displayed,'20m'), 'ANSI console displays filtered rows');
    check(!CM_FIDO_JS8_PSK_Reporter::due(['attempted'=>$now-359],$now,1), 'six-minute cache minimum unchanged');
    $local = CM_FIDO_JS8_Received::center('dm79oq75');
    $em52 = CM_FIDO_JS8_Received::center('EM52');
    $en91 = CM_FIDO_JS8_Received::center('EN91');
    check($local !== null && CM_FIDO_JS8_Received::center('DM79oq') !== null && CM_FIDO_JS8_Received::center('DM79') !== null, '4, 6, 8-character locators including lower case');
    $distance = CM_FIDO_JS8_Received::distanceKm($local,$em52);
    check(abs($distance-1624)<2 && abs(CM_FIDO_JS8_Received::distanceKm($local,$en91)-2011)<2, 'known grid distances');
    check(CM_FIDO_JS8_Received::distanceDisplay($local,$em52) === '1009 mi / 1624 km', 'rounded distances in mi and km');
    check(abs($distance-CM_FIDO_JS8_Received::distanceKm($em52,$local))<0.000001, 'symmetric distance');
    check(CM_FIDO_JS8_Received::distanceDisplay($local,$local)==='0 mi / 0 km', 'same center');
    check(abs(CM_FIDO_JS8_Received::distanceKm([0,0],[0,180])-20015.114)<0.01, 'antipodes');
    check(abs(CM_FIDO_JS8_Received::distanceKm([0,179],[0,-179])-222.39)<0.01, 'antimeridian');
    check(CM_FIDO_JS8_Received::center('invalid')===null && CM_FIDO_JS8_Received::distanceDisplay(null,$em52)==='' && CM_FIDO_JS8_Received::distanceDisplay($local,null)==='', 'missing or invalid locator omitted');
    $GLOBALS['fixtureLocator']='DM79oq75';
    file_put_contents(CM_FIDO_JS8_Received::path(7), json_encode(['XX9XXX:40m'=>array_replace($new,['grid'=>'EM52','to'=>'@HB'])]));
    $wpdb->spots[1]['grid']='EM52';
    ob_start(); CM_FIDO_JS8_Received::render(); $html=ob_get_clean();
    preg_match('/<summary class="cm-fido-js8-station-summary cm-fido-js8-has-distance">.*?<\/summary>/s',$html,$summary);
    $labels=['Band','Frequency','Grid','Addressed to','Port','Distance','Local SNR','Received'];
    $pos=-1; $ordered=true;
    foreach($labels as $label) { $next=strpos($summary[0]??'', '<span>'.$label.'</span>'); if($next===false || $next<=$pos) {$ordered=false;break;} $pos=$next; }
    check($ordered && str_contains($summary[0],'@HB') && str_contains($html,'data-distance="Approx. distance: 1009 mi / 1624 km"'), 'card preserves fields in order and popup data');
    $markers=CM_FIDO_JS8_PSK_Reporter::mapMarkers(['spots'=>$wpdb->spots],$now,$local);
    check(count($markers)===2 && $markers[1]['distance']==='Approx. distance: 1009 mi / 1624 km', 'PSK receiver distance and gridless exclusion');
    $GLOBALS['fixtureLocator']='invalid';
    ob_start(); CM_FIDO_JS8_Received::render(); $html=ob_get_clean();
    check(!str_contains($html,'cm-fido-js8-has-distance') && str_contains($html,'data-distance=""'), 'invalid local grid omits distance without hiding stations');
    $markers=CM_FIDO_JS8_PSK_Reporter::mapMarkers(['spots'=>$wpdb->spots],$now);
    check(count($markers)===2 && $markers[1]['distance']==='', 'PSK distance omitted without local grid');
    echo "PASS $checks JS8 band and distance checks\n";
} finally {
    foreach (glob($dir.'/*') ?: [] as $path) unlink($path);
    rmdir($dir);
}
