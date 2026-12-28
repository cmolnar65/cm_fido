<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-kiss-netrom.php';

function netrom_check(bool $ok,string $case): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$case);
    echo "PASS: $case\n";
}

$local='K0BBS';
$card=['quality'=>192,'netrom_peers'=>['K1LAB','K2LAB'],'paclen'=>80,'maxframe'=>2,'frack'=>3000,'resptime'=>100,'retries'=>3];
$log=static function (): void {};
$left=new CM_FIDO_KISS_NETROM($local,3,$card,'TEST',$log);
$right=new CM_FIDO_KISS_NETROM($local,5,$card,'TEST',$log);
$source=new CM_FIDO_NETROM_Route_Engine('K2LAB',192,85,15,5,'OTHER');
$source->addManualNode('K3LAB','TARGET','K4LAB',180);
$nodes=$source->nodesBroadcastPayloads()[0];
$frame=static fn(string $source,int $control,string $data=''): array => cm_fido_ax25_inspect_frame(
    cm_fido_ax25_encode_address('K0BBS',false,true).cm_fido_ax25_encode_address($source,true).chr($control).$data);
netrom_check(!$left->receiveNodes($frame('K9LAB',3,"\xCF".$nodes)) && $left->receiveNodes($frame('K2LAB',3,"\xCF".$nodes)),
    'Only configured KISS neighbours can advertise routes');
$target=array_values(array_filter($left->nodes(),static fn($node)=>$node['callsign']==='K3LAB'))[0];
netrom_check($target['neighbours'][0]['port']===3 && $right->nodes()===[], 'Learned NET/ROM routes stay on their KISS port');
$links=new CM_FIDO_AX25_Link_Engine($local,3,'',kiss:$card);
$sent=[];
$send=static function (string $peer,string $wire) use (&$sent): bool { $sent[]=[$peer,$wire]; return true; };
foreach ($card['netrom_peers'] as $peer) $links->handle($frame($peer,0x2f),$peer,$send,$log);
$packet=cm_fido_ax25_encode_address('K1LAB',false).cm_fido_ax25_encode_address('K3LAB',false)."\x04\0\0\0\0\x05test";
$ordinary=[];
$links->handle($frame('K1LAB',0,"\xCF".$packet),'K1LAB',$send,$log,
    static function ($peer,$text) use (&$ordinary): void { $ordinary[]=$text; },[$left,'receiveData']);
$left->tick(100,time(),$links,[],[],$send);
$links->tick($send,$log);
$wire=end($sent);
netrom_check($ordinary===[] && $wire[0]==='K2LAB' && ord($wire[1][15])===0xcf && ord($wire[1][30])===3,
    'Transit over the learned route preserves PID and reduces TTL using the native KISS window');
$links->handle($frame('K2LAB',0x21),'K2LAB',$send,$log);
$sent=[];
$wall=time();
$left->tick(200,$wall,$links,[],[],$send);
$left->tick(201,$wall+1,$links,[],[],$send);
netrom_check(count($sent)===1 && in_array($sent[0][0],$card['netrom_peers'],true) && substr($sent[0][1],14,3)==="\x03\xCF\xFF",
    'NODES exchange is directed and paced outside the data window');
$left->tick(300,$wall+9001,$links,[],[],$send);
netrom_check($left->nodes()===[], 'KISS NET/ROM learned routes expire without affecting AX/IP');

$bounded=new CM_FIDO_KISS_NETROM($local,3,$card,'TEST',$log);
$engine=new CM_FIDO_NETROM_Route_Engine('K2LAB',192,85,15,5,'NEAR');
for ($i=0;$i<32;++$i) $engine->addManualNode('T'.str_pad((string)$i,4,'0',STR_PAD_LEFT),'TEST','K4LAB',140+$i*3);
foreach ($engine->nodesBroadcastPayloads() as $payload) $bounded->receiveNodes($frame('K2LAB',3,"\xCF".$payload));
$sent=[];
for ($offset=0;$offset<240;$offset+=15) $bounded->tick((float)$offset,$wall+$offset,$links,[],[],$send);
$advertised=[];
foreach ($sent as [$peer,$bytes]) {
    if ($peer!=='K1LAB') continue;
    netrom_check(substr($bytes,16,7)==="\xFFTEST  ", 'The station identity is kept in each NODES header');
    for ($i=23;$i<strlen($bytes);$i+=21) $advertised[]=cm_fido_ax25_decode_address(substr($bytes,$i,7));
}
netrom_check(count($advertised)===25 && $advertised[0]==='K2LAB' && in_array('T0031',$advertised,true)
    && !in_array('T0000',$advertised,true) && count($bounded->nodes())===33,
    'NODES caps each update at the best 25 eligible routes while retaining the full routing table');
$homeOnly=new CM_FIDO_KISS_NETROM($local,3,$card+['netrom_advertise'=>0],'TEST',$log);
$homeOnly->receiveNodes($frame('K2LAB',3,"\xCF".$nodes));
$sent=[];
for ($offset=0;$offset<=30;$offset+=15) $homeOnly->tick((float)$offset,$wall+$offset,$links,[],[],$send);
netrom_check(count($sent)===2 && strlen($sent[0][1])===23 && strlen($sent[1][1])===23,
    'Zero learned routes sends only the home station announcement to each neighbour');
