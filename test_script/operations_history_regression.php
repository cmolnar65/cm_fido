<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$directory=sys_get_temp_dir().'/cm-fido-ops-'.bin2hex(random_bytes(8));
if (!mkdir($directory,0700)) throw new RuntimeException('Could not create the history fixture directory.');
define('CM_FIDO_KISS_STATE_DIR',$directory);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-netrom-nodes-stats.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-fbb-activity.php';

function history_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$now=time();
try {
    $ref=CM_FIDO_RF_History::reference();
    CM_FIDO_RF_History::record('packet',3,'kiss','queued','modem-queue-accepted',$ref,$now-2);
    CM_FIDO_RF_History::record('packet',3,'kiss','submitted','modem-socket-written',$ref,$now-1);
    CM_FIDO_RF_History::record('packet',3,'aprs','uncertain','modem-socket-interrupted','aprs-4',$now);
    CM_FIDO_RF_History::record('packet',3,'kiss','completed','packet body should never be stored',$ref,$now);
    CM_FIDO_RF_History::record('packet',1,'kiss','completed','not-an-rf-port',$ref,$now);
    CM_FIDO_RF_History::flush('packet');
    $path=$directory.'/rf-transmissions.jsonl';
    $rows=CM_FIDO_RF_History::read($path,3,'kiss','')['rows'];
    history_check(array_column($rows,'state')===['queued','submitted'] && array_column($rows,'reference')===[$ref,$ref],
        'KISS queue and socket receipts correlate without asserting RF completion');
    $rows=CM_FIDO_RF_History::read($path,3,'aprs','uncertain')['rows'];
    history_check(array_column($rows,'reference')===['aprs-4'] && !str_contains(file_get_contents($path),'packet body'),
        'APRS filtering preserves uncertainty and the journal excludes free-form content');

    $stats=new CM_FIDO_NETROM_Nodes_Stats();
    $snapshot=['peers'=>['K1ABC'=>['state'=>'waiting','remaining'=>0,'next'=>$now-100],
        'K1XYZ'=>['state'=>'complete','remaining'=>0,'next'=>$now+300]]];
    $nodes=[['callsign'=>'K2NET','neighbours'=>[['call'=>'K1ABC','quality'=>130],['call'=>'K1XYZ','quality'=>105]]]];
    $events=$stats->history($snapshot,$nodes,$now);
    history_check(count($events)===4 && $events[0]['delayed'] && !$events[1]['delayed'] && $stats->history($snapshot,$nodes,$now)===[],
        'Independent NODES schedules report delay and stable routes without repeat events');
    unset($nodes[0]['neighbours'][0]);
    $removed=$stats->history($snapshot,$nodes,$now);
    history_check(count($removed)===1 && $removed[0]['change']==='removed' && $removed[0]['peer']==='K1ABC',
        'Removing one route preserves the other peer’s history');

    $journal=$directory.'/axip.jsonl';
    $sampleEvents=[['event'=>'axip_tcp_connect_failed','peer'=>'K1ABC'],['event'=>'ax25_link_initiation_retry','peer'=>'K1ABC'],
        ['event'=>'axip_tcp_connected','peer'=>'K1ABC'], ...$events,...$removed,
        ['event'=>'netrom_nodes_broadcast_sent','peer'=>'K1XYZ','fragment'=>2,'fragments'=>2]];
    foreach ($sampleEvents as $event) file_put_contents($journal,json_encode($event+['time'=>gmdate('c',$now)])."\n",FILE_APPEND);
    $report=CM_FIDO_FBB_Activity::read($journal,15,$now);
    history_check($report['rows']['K1ABC']['AX.25 retries']===1 && $report['rows']['K1ABC']['TCP failed']===1
        && $report['rows']['K1ABC']['TCP connected']===1 && in_array('Table submitted',array_column($report['network'],2),true),
        'Retained partner failures, retries and recovered connections join NET/ROM history');
    history_check(count(CM_FIDO_FBB_Activity::read($journal,15,$now,'K1XYZ')['network'])===3,
        'Partner filter isolates scheduled and completed NODES observations');

    $settings=['queue_depth'=>100,'growth_items'=>6,'age_minutes'=>90,'failed_deliveries'=>3];
    $in=['label'=>'Inbound','target'=>'cm-fido-packet-quarantine#axip-spool'];
    $out=['label'=>'Outbound','target'=>'cm-fido-packet-forwarding'];
    $samples=[['at'=>$now-1800,'rows'=>['in'=>$in+['count'=>1],'out'=>$out+['count'=>3]]],
        ['at'=>$now-900,'rows'=>['in'=>$in+['count'=>4],'out'=>$out+['count'=>7]]],
        ['at'=>$now,'rows'=>['in'=>$in+['count'=>9,'oldest'=>$now-7200],'out'=>$out+['count'=>11,'failures'=>4],
            'recovery'=>['label'=>'FBB recovery','count'=>1,'oldest'=>$now-7200,'target'=>'cm-fido-fbb-recovery','recovery'=>true]]]];
    $alerts=CM_FIDO_Queue_Alerts::findings($samples,$settings,$now);
    history_check(count($alerts)===3 && str_contains($alerts[0]['detail'],'oldest item') && str_contains($alerts[1]['detail'],'growing')
        && str_contains($alerts[1]['detail'],'failures') && str_contains($alerts[2]['detail'],'recovery has not advanced'),
        'Growing inbound and outbound queues, aging files, repeated failures and stalled recovery are distinct');
    history_check(CM_FIDO_Queue_Alerts::findings($samples,$settings,$now+1801)===[], 'Stale samples cannot generate current alerts');
    $samples[]=['at'=>$now+900,'rows'=>['in'=>$in+['count'=>0],'out'=>$out+['count'=>0]]];
    history_check(CM_FIDO_Queue_Alerts::findings($samples,$settings,$now+900)===[], 'Cleared queues stop producing alerts');

    global $wpdb;
    $bids=CM_FIDO_Packet_Bulletins::bids_table();
    $events=CM_FIDO_Packet_Bulletins::events_table();
    foreach ([$events,$bids] as $table) {
        $ddl=$wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$table),ARRAY_N);
        history_check($ddl && $wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl[1],strlen('CREATE TABLE ')))!==false,
            'BID trace uses a disposable fixture table');
    }
    $stamp=gmdate('Y-m-d H:i:s',$now);
    $bid='HIST'.strtoupper(bin2hex(random_bytes(4)));
    $wpdb->insert($bids,['bid_key'=>$bid,'message_type'=>'B','storage_type'=>'bulletin','state'=>'stored',
        'source_map_peer'=>'K1ABC','received_at'=>$stamp,'updated_at'=>$stamp]);
    foreach ([['K1XYZ',''],['K1XYZ','B'],['K2NET','B'],['K9PVT','P']] as [$peer,$type]) {
        $wpdb->insert($events,['bid_key'=>$bid,'message_type'=>$type,'event_type'=>'duplicate_rejected',
            'source_map_peer'=>$peer,'detail'=>'fixture','occurred_at'=>$stamp]);
    }
    $render=new ReflectionMethod(CM_FIDO_Packet_Bulletins::class,'render_bulletin_trace_results');
    $render->setAccessible(true);
    ob_start();
    $render->invoke(null,$bid);
    $html=ob_get_clean();
    history_check(str_contains($html,'K1ABC') && str_contains($html,'<td>K1XYZ</td><td>2</td>')
        && str_contains($html,'<td>K2NET</td><td>1</td>') && !str_contains($html,'K9PVT'),
        'Bulletin trace separates ingress and duplicate peers, includes untyped B2 and excludes private evidence');
} finally {
    foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
    rmdir($directory);
}
