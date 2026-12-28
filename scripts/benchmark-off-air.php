<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);

// Import protocol functions only. The AX/IP worker's guarded entry point cannot run from this script.
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-fbb-encoder.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-fbb-decoder.php';

$options=getopt('',['iterations:','compare:','tolerance:','revision:','help']);
if (isset($options['help'])) {
    echo "php scripts/benchmark-off-air.php [--iterations=200] [--revision=BUILD] [--compare=BASELINE.json --tolerance=0.35]\n";
    exit;
}
$iterations=filter_var($options['iterations'] ?? '200',FILTER_VALIDATE_INT,['options'=>['min_range'=>20,'max_range'=>2000]]);
$tolerance=filter_var($options['tolerance'] ?? '0.35',FILTER_VALIDATE_FLOAT);
if (!$iterations || $tolerance===false || $tolerance<0 || $tolerance>5) {
    fwrite(STDERR,"Use 20 to 2000 iterations and a relative comparison tolerance from 0 to 5.\n");
    exit(2);
}
$spool=sys_get_temp_dir().'/cm-fido-benchmark-'.bin2hex(random_bytes(10));
if (!mkdir($spool,0700)) throw new RuntimeException('Could not create a private fixture spool.');

function benchmark(int $iterations,callable $exercise): array
{
    for ($i=0;$i<5;++$i) $exercise();
    $samples=[];
    $start=hrtime(true);
    for ($i=0;$i<$iterations;++$i) {
        $at=hrtime(true);
        $exercise();
        $samples[]=(hrtime(true)-$at)/1000;
    }
    $elapsed=(hrtime(true)-$start)/1e9;
    sort($samples,SORT_NUMERIC);
    return ['median_us'=>round($samples[intdiv(count($samples)-1,2)],2),
        'p95_us'=>round($samples[(int)ceil(count($samples)*0.95)-1],2),'operations_per_second'=>round($iterations/$elapsed,1)];
}

try {
    $body=cm_fido_ax25_encode_address('K0BBS',false,true).cm_fido_ax25_encode_address('K1LAB',true)."\x00\xF0".str_repeat('0123456789',10);
    $datagram=$body.pack('v',(~cm_fido_axip_crc($body)) & 0xffff);
    $packet=cm_fido_axip_inspect_frame($datagram);
    $usage=cm_fido_axip_spool_usage($spool);
    $routes=new CM_FIDO_NETROM_Route_Engine('K0BBS',192,85,15,5,'LAB');
    $advertiser=new CM_FIDO_NETROM_Route_Engine('K1LAB',192,85,15,5,'PEER');
    for ($i=0;$i<32;++$i) $advertiser->addManualNode('T'.str_pad((string)$i,4,'0',STR_PAD_LEFT),'LAB','K2LAB',180);
    $nodes=array_map('cm_fido_axip_inspect_frame',array_map(static fn(string $payload): string =>
        cm_fido_axip_build_nodes_frame('K1LAB',$payload),$advertiser->nodesBroadcastPayloads()));
    $text=str_repeat("R:250101/1200Z @:BENCH\r\nLorem ipsum packet fixture.\r\n",22);
    $encoder=new CM_FIDO_FBB_Encoder();
    $decoder=new CM_FIDO_FBB_Decoder();
    $results=[];
    $results['axip_datagram_receive']=benchmark($iterations,static function () use ($datagram,$body): void {
        if (cm_fido_axip_inspect_frame($datagram)['frame']!==$body) throw new RuntimeException('AX/IP receive mismatch.');
    });
    $results['kiss_receive_and_transmit_window']=benchmark($iterations,static function () use ($body): void {
        $window=new CM_FIDO_AX25_KISS_Window(3,128,3,0.1,3);
        $received='';
        $valid=$window->receive($body,0,static function (string $payload) use (&$received): void { $received=$payload; });
        $sends=0;
        $window->queue($received);
        $window->tick(1,static function (int $control,string $payload) use (&$sends): bool {
            if ($payload!=='') ++$sends;
            return true; // Hand off to a recorder in memory. There is no modem or socket.
        });
        $ack=substr($body,0,14)."\x21";
        if (!$valid || $received!==substr($body,16) || $sends!==1
            || !$window->receive($ack,2,static function (): void {}) || !$window->drained()) throw new RuntimeException('KISS window mismatch.');
    });
    $results['netrom_learn_and_advertise']=benchmark($iterations,static function () use ($routes,$nodes): void {
        foreach ($nodes as $node) {
            if (!$routes->handle($node,'K1LAB')) throw new RuntimeException('NODES input rejected.');
        }
        if (count($routes->nodesBroadcastPayloads('K3LAB'))!==3 || $routes->rankedNeighbours('T0001')!==['K1LAB']) {
            throw new RuntimeException('NET/ROM fixture routing mismatch.');
        }
    });
    $results['axip_spool_stage_and_retire']=benchmark($iterations,static function () use ($spool,&$usage,$packet): void {
        $id=cm_fido_axip_spool($spool,$usage,$packet,['callsign'=>'K1LAB'],['127.0.0.1',19001],'19000');
        if (!cm_fido_axip_finish_spool($spool,$usage,$id,false) || $usage['files']!==0) throw new RuntimeException('Spool did not drain.');
    });
    $results['fbb_forward_payload_roundtrip']=benchmark($iterations,static function () use ($encoder,$decoder,$text): void {
        if ($decoder->decode($encoder->encode($text,true),true,true,65536)!==$text) throw new RuntimeException('FBB payload mismatch.');
    });
    $result=['fixture'=>1,'mode'=>'off-air, in-memory transport and private temporary spool',
        'iterations'=>$iterations,'system'=>php_uname('s').' '.php_uname('m'),'php'=>PHP_VERSION,
        'revision'=>(string)($options['revision'] ?? ''),'spool_backlog'=>$usage['files'],'paths'=>$results];
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    if (isset($options['compare'])) {
        $raw=@file_get_contents((string)$options['compare'],false,null,0,1048576);
        $baseline=is_string($raw)?json_decode($raw,true):null;
        if (($baseline['fixture'] ?? null)!==1 || ($baseline['iterations'] ?? null)!==$iterations) {
            throw new RuntimeException('Baseline must use fixture version 1 and the same iteration count.');
        }
        $regressed=false;
        foreach ($results as $name=>$sample) {
            $reference=$baseline['paths'][$name] ?? [];
            foreach (['p95_us','operations_per_second'] as $metric) {
                if (!is_numeric($reference[$metric] ?? null) || $reference[$metric]<=0) throw new RuntimeException('Invalid baseline metric: '.$name.' '.$metric);
            }
            if ($sample['p95_us']>$reference['p95_us']*(1+$tolerance)
                || $sample['operations_per_second']<$reference['operations_per_second']*(1-$tolerance)) {
                fwrite(STDERR,'Performance regression: '.$name."\n");
                $regressed=true;
            }
        }
        if ($regressed) $exit=1;
    }
} finally {
    foreach (glob($spool.'/*') ?: [] as $file) unlink($file);
    rmdir($spool);
}
exit($exit ?? 0);
