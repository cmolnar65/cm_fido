<?php
declare(strict_types=1);

// Run separately in a Linux network namespace containing only loopback.
// The disposable WordPress installation must use a local database socket.
$interfaces = @file('/proc/net/dev', FILE_IGNORE_NEW_LINES);
if (!$interfaces || count($interfaces)!==3 || !str_starts_with(trim($interfaces[2]),'lo:')) {
    throw new RuntimeException('A loopback-only network namespace is required.');
}
require __DIR__.'/fixtures/fbb_test_database.php';
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';
$peer = fbb_test_peer(15);
$socket = socket_create(AF_INET,SOCK_RAW,93);
if (!$socket || !socket_bind($socket,'127.0.0.2',0)) throw new RuntimeException('Cannot bind protocol 93.');
$udp = stream_socket_server('udp://127.0.0.1:0',$errno,$error,STREAM_SERVER_BIND);
$port = (int)explode(':',stream_socket_get_name($udp,false))[1];
fclose($udp);

$dir = sys_get_temp_dir().'/axip-raw-'.bin2hex(random_bytes(8));
if (!mkdir("$dir/wp",0700,true)) throw new RuntimeException('Cannot create private test directory.');
$config = ['nodecall'=>'K0BBS-7','port1'=>['config_enabled'=>true,'auto_connect'=>false,
    'udp_ports'=>[['port'=>$port]],'maps'=>[['enabled'=>true,'callsign'=>$peer,'protocol'=>'',
        'address'=>'127.0.0.2','port'=>0,'no_update'=>true]]]];
file_put_contents("$dir/wp/wp-load.php","<?php require ".var_export("$wpRoot/wp-load.php",true).";\n".
    "add_filter('pre_option_cm_fido_settings',fn()=>['enable_packet_mail'=>true]);\n".
    "add_filter('pre_option_cm_fido_packet_mail_config',fn()=>".var_export($config,true).");\n");
$worker = proc_open([PHP_BINARY,dirname(__DIR__).'/worker/cm-fido-axip-worker.php',"--wp-path=$dir/wp",
    "--log=$dir/events","--status=$dir/status","--spool=$dir/spool","--no-syslog"],
    [['file','/dev/null','r'],['file',"$dir/out",'a'],['file',"$dir/err",'a']],$pipes);
if (!$worker) throw new RuntimeException('Cannot start test worker.');
echo "Private test logs in $dir\n";
try {
    // WordPress and recovery startup may take longer under concurrent load.
    $deadline=microtime(true)+15;
    while (!str_contains((string)@file_get_contents("$dir/events"),'"raw_ip_listening":true')) {
        if (microtime(true)>=$deadline || !proc_get_status($worker)['running']) {
            throw new RuntimeException('Raw listener did not start.');
        }
        usleep(50000);
    }
    foreach ([0x3f=>'',0x10=>"\xf0BBS\r",0x32=>"\xf0FF\r"] as $control=>$data) {
        $wire = cm_fido_axip_encode_address('K0BBS-7',false,true).cm_fido_axip_encode_address($peer,true).chr($control).$data;
        $wire .= pack('v',~cm_fido_axip_crc($wire)&65535);
        if (socket_sendto($socket,$wire,strlen($wire),0,'127.0.0.1',0)!==strlen($wire)) {
            throw new RuntimeException('Raw send failed.');
        }
        $end = microtime(true)+5;
        do {
            $read = [$socket];
            $write = $except = [];
            if (!socket_select($read,$write,$except,0,100000)) continue;
            socket_recvfrom($socket,$packet,2048,0,$address,$unused);
            $reply = substr($packet,(ord($packet[0])&15)*4);
            if ($address!=='127.0.0.1' || strlen($reply)<17 || cm_fido_axip_crc($reply)!==CM_FIDO_AXIP_FCS_RESIDUE) continue;
            $matched = match ($control) {
                0x3f => (ord($reply[14])&0xef)===0x63,
                0x10 => str_contains($reply,'[BPQ-'),
                0x32 => str_contains($reply,"FQ\r"),
            };
            if ($matched) {
                echo "PASS: protocol 93 response with valid FCS for control $control\n";
                continue 2;
            }
        } while (microtime(true)<$end);
        throw new RuntimeException("No reply for control $control");
    }
    $end = microtime(true)+5;
    do {
        usleep(50000);
        $resolved = [];
        foreach (CM_FIDO_FBB_Recovery_DB::listPeer($peer) as $row) {
            if ($row['state']==='resolved') $resolved[]=$row['record_type'];
        }
        $counts = array_count_values($resolved);
    } while ((($counts['claim'] ?? 0)!==2 || ($counts['intent'] ?? 0)!==2) && microtime(true)<$end);
    if (($counts['claim'] ?? 0)!==2 || ($counts['intent'] ?? 0)!==2) throw new RuntimeException('Incomplete recovery.');
    echo "PASS: two claims and two intents resolved\n";
} finally {
    proc_terminate($worker);
    $exit = proc_close($worker);
    socket_close($socket);
    fbb_test_cleanup($peer);
}
if ($exit!==0 || filesize("$dir/err")) throw new RuntimeException("Worker exited $exit. Check $dir/err");
echo "PASS: clean worker shutdown\n";
