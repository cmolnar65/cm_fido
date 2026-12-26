<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function reader_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$dir = sys_get_temp_dir() . '/axip-reader-' . bin2hex(random_bytes(8));
mkdir($dir,0700);
$peer = 'T1'.strtoupper(bin2hex(random_bytes(2))).'-15';
$table = CM_FIDO_Packet_Bulletins::outgoing_table();
$bid = 'RD'.strtoupper(bin2hex(random_bytes(5)));
$partner = explode('-',$peer)[0];
$map = ['enabled'=>true,'callsign'=>$peer,'protocol'=>'UDP','address'=>'127.0.0.1','port'=>10093];
$config = ['nodecall'=>'K0BBS','port1'=>['auto_connect'=>false,'config_enabled'=>true,'udp_ports'=>[['port'=>10093]],'maps'=>[$map]]];
$saved = ['bpq:'.$partner=>['callsign'=>$partner,'enabled'=>true,'fbb_blocked'=>true,'connect_script'=>"C 1 $peer\r\nBBS"]];
file_put_contents("$dir/wp-load.php",'<?php require '.var_export("$wpRoot/wp-load.php",true).';' . <<<'FIXTURE'
add_filter('pre_option_cm_fido_settings',fn()=>['enable_packet_mail'=>true]);
add_filter('pre_option_cm_fido_packet_mail_config',fn()=>json_decode(file_get_contents(__DIR__.'/config.json'),true));
add_filter('query',static function ($sql) {
    global $wpdb;
    if (str_starts_with($sql,'SELECT option_value FROM') && str_contains($sql,'cm_fido_packet_forwarding_partners')) {
        return $wpdb->prepare('SELECT %s',file_get_contents(__DIR__.'/routes'));
    }
    return $sql;
});
FIXTURE);
file_put_contents("$dir/config.json",json_encode($config));
file_put_contents("$dir/routes",serialize($saved));
$refresh = new CM_FIDO_AXIP_Refresh([PHP_BINARY,dirname(__DIR__).'/worker/cm-fido-axip-refresh.php',$dir,'localhost','1',$dir]);
$select = new CM_FIDO_AXIP_Selection($dir,'localhost');
try {
    $read = static function ($time) use ($refresh) {
        for ($i=0;$i<600;$i++) {
            $result=$refresh->tick($time+$i/100);
            if ($result!==null) return $result;
            usleep(10000);
        }
        return [];
    };
    $first=$read(0);
    reader_check(($first['config']['peers'][$peer]['port'] ?? 0)===10093 && is_array($first['queued'])
        && in_array($partner,array_column($first['routes'],'callsign'),true),'fresh WordPress reader returns MAP and forwarding routes');
    $config['port1']['maps'][0]['port']=10094;
    file_put_contents("$dir/config.json",json_encode($config));
    $next=$read(11);
    reader_check(($next['config']['peers'][$peer]['port'] ?? 0)===10094,'second fresh reader sees saved MAP change');
    $routes = $next['routes'];
    reader_check($select->select($partner,$peer,$routes)===false,'scheduled message lookup initially deferred');
    $deadline=microtime(true)+8;
    do {
        $select->tick(hrtime(true)/1e9);
        $result=$select->select($partner,$peer,$routes);
        usleep(10000);
    } while ($result===false && !$select->errors() && microtime(true)<$deadline);
    reader_check($result===null && !$select->errors(),'real database reports an empty outbound queue for the synthetic station');
    $row = ['message_type'=>'P','bid_key'=>$bid,'state'=>'ready_route','route_peer'=>$partner,'route_target'=>$partner,
        'authored_route'=>$partner,'area_tag'=>'SYSTEM-NONDELIVERY','to_callsign'=>$partner,'from_callsign'=>'K0BBS',
        'from_user_id'=>0,'route_lines'=>'','raw_headers'=>'','raw_message'=>"reader\xff\x00test" ,'last_error'=>'',
        'created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')];
    reader_check($wpdb->insert($table,$row)===1,'isolated synthetic outbound message inserted');
    $select->select($partner,$peer,$routes);
    $deadline=microtime(true)+8;
    do {
        $select->tick(hrtime(true)/1e9);
        $result=$select->select($partner,$peer,$routes);
        usleep(10000);
    } while ($result===false && !$select->errors() && microtime(true)<$deadline);
    reader_check(($result->bid_key ?? '')===$bid && $result->raw_message===$row['raw_message'] && $wpdb->get_var($wpdb->prepare(
        "SELECT state FROM %i WHERE bid_key=%s",$table,$bid))==='ready_route','reader selects the message and leaves the claim to the parent');
    file_put_contents("$dir/routes",serialize([]));
    $select->select($partner,$peer,$routes);
    $deadline=microtime(true)+8;
    while (!$select->errors() && microtime(true)<$deadline) {
        $select->tick(hrtime(true)/1e9);
        usleep(10000);
    }
    reader_check($select->errors()===1,'route changed between scheduling and selection fails closed');
} finally {
    $refresh->close();
    $select->close();
    $wpdb->delete($table,['bid_key'=>$bid]);
    foreach (['routes','wp-load.php','config.json'] as $name) unlink("$dir/$name");
    rmdir($dir);
}
