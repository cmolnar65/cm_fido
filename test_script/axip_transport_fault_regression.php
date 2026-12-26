<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function fault_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

$local = 'K0BBS-7';
$peer = 'KO4YAW-15';
$wire = static function (int $control, string $data='') use ($local,$peer) {
    $frame = cm_fido_axip_encode_address($local,false,true).cm_fido_axip_encode_address($peer,true).chr($control).$data;
    return $frame.pack('v',~cm_fido_axip_crc($frame)&65535);
};
$log = static function () {};
$links = new CM_FIDO_AX25_Link_Engine($local,1,'');
$send = static fn()=>true;
$frames = [];
foreach ([0x3f,2,0,0,2,2,6,4,6] as $n) {
    $data = $wire($n,$n===0x3f ? '' : "\xf0".chr($n));
    $links->handle(cm_fido_axip_inspect_frame($data),$peer,$send,$log,
        static function ($call,$bytes) use (&$frames) { $frames[] = ord($bytes); });
}
fault_check($frames===[0,2,4,6],'missing, delayed and repeated I frames reach application once in order');
$bad = $wire(0,"\xf0test");
$bad[16] = 'X';
$failed = false;
try { cm_fido_axip_inspect_frame($bad); } catch (RuntimeException $e) { $failed=true; }
fault_check($failed,'corrupt frame fails FCS');
$map = [$peer=>['resolved'=>['127.0.0.1'],'raw'=>true]];
fault_check(cm_fido_axip_match_map_peer($map,$peer,'127.0.0.1',0,true)===$peer
    && !cm_fido_axip_match_map_peer($map,$peer,'127.0.0.2',0,true)
    && !cm_fido_axip_match_map_peer($map,$peer,'127.0.0.1',0,false),'raw MAP checks source IP and transport');
$circuits = [];
for ($i=1;$i<=32;$i++) {
    $circuits[$i] = CM_FIDO_NETROM_Terminal_Circuit::acceptInbound($local,$peer,$peer,$i,str_repeat("\0",20));
}
foreach ([1,0,0,1,3,2,3] as $sequence) {
    foreach ($circuits as $i=>$circuit) {
        $data = cm_fido_axip_encode_address($peer,false).cm_fido_axip_encode_address($local,true)
            .pack('C*',7,27,$i,$sequence,0,5,$i,$sequence);
        if (!$circuit->matches($peer,$data) || $circuits[1+$i%32]->matches($peer,$data)) throw new RuntimeException('circuit identity');
        $circuit->receive($data);
    }
}
foreach ($circuits as $i=>$circuit) {
    if ($circuit->output!==pack('C*',$i,0,$i,1,$i,2,$i,3)) throw new RuntimeException('circuit ordering');
}
echo "PASS: 32 NET/ROM circuits retain independent ordered data\n";

$server = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)explode(':',stream_socket_get_name($server,false))[1];
$peers = [$peer=>['resolved'=>['127.0.0.1'],'port'=>$port,'tcp_mode'=>'master']];
$tcp = new CM_FIDO_AXIP_TCP($peers,1024,$log);
$pump = static function () use ($tcp,$peers) {
    $r=$w=$x=[];
    $tcp->addSelectStreams($r,$w);
    stream_select($r,$w,$x,1);
    return $tcp->service($r,$w,$peers,microtime(true));
};
try {
    $tcp->connectDue($peers,microtime(true));
    $socket = stream_socket_accept($server,2);
    $pump();
    $packet = $wire(0,"\xf0\xc0\xdb");
    $encoded = "\xc0".strtr($packet,["\xc0"=>"\xdb\xdc","\xdb"=>"\xdb\xdd"])."\xc0";
    fwrite($socket,substr($encoded,0,-4));
    fault_check(!$pump(),'fragmented AX/TCP bytes stay buffered');
    fwrite($socket,substr($encoded,-4)."\xc0\xdb\x01\xc0".$encoded);
    $result=$pump();
    fault_check(array_column($result,'datagram')===[$packet,$packet],'escaped AX/TCP records survive malformed neighbor record');
    fclose($socket);
    $pump();
    fault_check($tcp->takeClosed()===[$peer],'TCP disconnect reported to parent');
} finally {
    $tcp->close();
    fclose($server);
}

// Advance link timers in 60-second increments. One four-minute cycle comprises
// three idle validations, loss of one response, then link replacement.
$engine = new CM_FIDO_AX25_Link_Engine($local,1,'');
$state = new ReflectionProperty($engine,'links');
if (PHP_VERSION_ID < 80100) $state->setAccessible(true);
$maps = [];
for ($n=0;$n<32;$n++) $maps['T'.sprintf('%04d',$n).'-15'] = ['persistent_link'=>true];
$connect = static function ($call,$control) use ($engine,$send,$log,$local) {
    $raw = str_repeat("\0",14);
    $raw[$control===0x3f ? 6 : 13] = "\x80";
    $engine->handle(['source'=>$call,'destination'=>$local,'address_count'=>2,'frame'=>$raw.chr($control)],
        $call,$send,$log);
};
foreach ($maps as $call=>$_) $connect($call,0x3f);
$reconnects = $polls = 0;
for ($minute=1;$minute<=1440;$minute++) {
    $links = $state->getValue($engine);
    foreach ($links as &$link) {
        $link['last_link_activity'] -= 60;
        if ($link['idle_poll_sent_at'] !== null) $link['idle_poll_sent_at'] -= 60;
    }
    unset($link);
    $state->setValue($engine,$links);
    $engine->tick($send,$log,persistentPeers:$maps);
    foreach ($state->getValue($engine) as $call=>$link) {
        if ($link['idle_poll_sent_at']===null) throw new RuntimeException("Missing poll at minute $minute");
        ++$polls;
        if ($minute%4===0) {
            $engine->transportClosed($call,$log);
            $connect($call,0x3f);
            ++$reconnects;
        } elseif ($minute%4!==3) {
            $connect($call,0x11);
        }
        if (!$engine->isConnected($call)) throw new RuntimeException("Disconnected $call");
    }
}
fault_check($polls===46080 && $reconnects===11520,'24 simulated hours across 32 links, 46080 polls and 11520 reconnects');
