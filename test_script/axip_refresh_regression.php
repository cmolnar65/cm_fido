<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function refresh_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$map = ['tcp_mode'=>'','raw'=>false,'host'=>'127.0.0.1','port'=>10093,'persistent_link'=>false,'last_keepalive'=>1];
$config = ['enabled'=>true,'nodecall'=>'K0BBS','peers'=>['N0ONE'=>$map],'listeners'=>[]];
$peers = $config['peers'];
$peers['N0ONE']['resolved'] = ['127.0.0.1'];
$sockets = $changed = [];
$apply = static function ($next,$reserved=[],$restart=true) use (&$config,&$peers,&$sockets,&$changed) {
    return CM_FIDO_AXIP_Refresh::apply($config,$peers,$sockets,$next,$reserved,[],false,$restart,
        static fn()=>true,static function($peer) use (&$changed) { $changed[]=$peer; });
};
$next = $config;
$next['peers']['N0ONE']['last_keepalive']++;
$next['peers']['N0ONE']['persistent_link']=true;
refresh_check($apply($next,['N0ONE'=>true])==='applied' && $peers['N0ONE']['persistent_link']
    && $peers['N0ONE']['resolved']===['127.0.0.1'] && !$changed,'policy updates preserve active endpoint and learned state');
$next['peers']['N0ONE']['host']='127.0.0.2';
$next['peers']['N0TWO']=$map;
refresh_check($apply($next,['N0ONE'=>true])==='pending_peer' && $changed===['N0TWO']
    && $peers['N0ONE']['host']==='127.0.0.1','busy MAP deferred while unrelated MAP added');
$next['peers']['N0ONE']['host']='127.0.0.3';
unset($next['peers']['N0TWO']);
refresh_check($apply($next)==='applied' && !isset($peers['N0TWO']) && $peers['N0ONE']['host']==='127.0.0.3',
    'latest save wins on drain and disabled MAP removed');
$next['nodecall']='K0NEW';
refresh_check($apply($next,[],false)==='restart_required' && $apply($next,['N0ONE'=>true])==='draining'
    && $apply($next)==='restart_ready' && $config['nodecall']==='K0BBS','service replacement gated on supervisor and idle state');
$next = $config;
$bound = socket_create(AF_INET,SOCK_DGRAM,SOL_UDP);
socket_bind($bound,"127.0.0.1",0);
socket_getsockname($bound,$address,$port);
$next['listeners'][]=['port'=>$port,'ipv6'=>false];
$original = stream_socket_server('udp://127.0.0.1:0',$errno,$error,STREAM_SERVER_BIND);
$sockets[] = ['socket'=>$original,'port'=>(int) explode(':',stream_socket_get_name($original,false))[1],'ipv6'=>false];
refresh_check($apply($next)==='bind_failed' && is_resource($original) && !$config['listeners'],'failed bind keeps original listener and configuration');
socket_close($bound);
refresh_check($apply($next)==='applied' && !is_resource($original) && is_resource($sockets[0]['socket']),'replacement listener opened before old one closed');
fclose($sockets[0]['socket']);

$reader = new CM_FIDO_AXIP_Refresh([PHP_BINARY,'-r','usleep(5000000);']);
$reader->tick(0);
$start = hrtime(true);
for ($i=0;$i<100;$i++) $reader->tick(1);
refresh_check(hrtime(true)-$start<500000000,'slow reader does not stall 100 parent polls');
$failure=null;
for ($i=0;$i<100 && !$failure;++$i) { $failure=$reader->tick(16); usleep(10000); }
refresh_check(($failure['error'] ?? '')==='reader_limit','overdue reader terminated and reaped');
$reader->close();

$code = <<<'CHILD'
require 'worker/class-cm-fido-axip-async-resolver.php';
$resolver = new CM_FIDO_AXIP_Async_Resolver(static function(){});
$peers=['K0BBS'=>['host'=>'failed.invalid','resolved'=>['127.0.0.1'],'port'=>10093]];
$resolver->schedule($peers,0);
$resolver->tick($peers,9);
$first=$resolver->health($peers)['K0BBS'];
$resolver->tick($peers,10);
$second=$resolver->health($peers)['K0BBS'];
exit($first['state']==='stale' && $first['retry_at']===10 && $second['retry_at']===30
    && $peers['K0BBS']['resolved']===['127.0.0.1'] ? 0 : 1);
CHILD;
$process = proc_open([PHP_BINARY,'-d','disable_functions=proc_open','-r',$code],[], $pipes,dirname(__DIR__));
refresh_check(proc_close($process)===0,'resolver launch failure retains the last address with increasing retry delay');

$prior = $config;
refresh_check($apply(['enabled'=>true])==='invalid_config' && $config===$prior,'partial configuration cannot drop working maps');
$publisher = new CM_FIDO_AXIP_Refresh([PHP_BINARY,'-r',
    '$data=json_decode(stream_get_contents(STDIN),true);echo json_encode(["requested"=>strlen($data["blob"])===300000]);'],publisher:true);
refresh_check(!$publisher->publish(['blob'=>str_repeat('x',4194305)]) && $publisher->publish(['blob'=>str_repeat('x',300000)]),
    'publisher bounds status payloads');
$deadline = microtime(true)+6;
do {
    $result = $publisher->tick(hrtime(true)/1e9);
    usleep(1000);
} while ($result===null && microtime(true)<$deadline);
$publisher->close();
refresh_check(!empty($result['requested']),'nonblocking status publisher completes partial pipe writes');
