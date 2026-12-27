<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-delivery-overview.php';

function queue_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$groups=CM_FIDO_Delivery_Overview::aggregate([
    'queued'=>2,'sending'=>1,'awaiting_route'=>3,'retry_backoff'=>4,'failed'=>5,'delivered'=>6,'new_state'=>7,
]);
queue_check($groups===['pending'=>2,'active'=>1,'deferred'=>7,'failed'=>5,'completed'=>6,'other'=>7],
    'Transport states normalize without losing unknown states');
queue_check(CM_FIDO_Delivery_Overview::group('WAITING_RADIO')==='pending', 'JS8 radio wait remains queued work');
$totals=CM_FIDO_Delivery_Overview::totals([
    'Packet'=>['groups'=>$groups,'unavailable'=>false],
    'Winlink'=>['groups'=>[],'unavailable'=>true],
]);
queue_check($totals===['pending'=>10,'failed'=>5,'unknown'=>true], 'Shared queue totals include pending work and unavailable storage');
$fbb=CM_FIDO_Delivery_Overview::fbbRow(['published_at'=>time(),'axip'=>['pending'=>['claim'=>2,'intent'=>3]]],time());
queue_check(!$fbb['unavailable'] && $fbb['groups']['deferred']===5
    && CM_FIDO_Delivery_Overview::fbbRow(['published_at'=>time()-90],time())['unavailable'],
    'FBB recovery uses only fresh worker snapshots');
$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
$_GET['queue_transport']='Packet (RF/AX/IP)';
$_GET['queue_group']='failed';
ob_start();
CM_FIDO_Delivery_Overview::render();
$html=ob_get_clean();
queue_check(str_contains($html,'Delivery and forwarding queues') && str_contains($html,'Open controls')
    && str_contains($html,'queue_transport') && str_contains($html,'queue_group'), 'Filtered queue view links to native controls');
queue_check(!str_contains($html,'raw_message') && !str_contains($html,'compressed_payload'), 'Overview contains no message payloads');
global $wpdb;
$table = $wpdb->prefix.'cm_fido_outbox';
$schema = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$table),ARRAY_N);
$wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],strlen('CREATE TABLE ')));
$now = gmdate('Y-m-d H:i:s');
$earlier = gmdate('Y-m-d H:i:s',time()-86400);
foreach (range(1,27) as $index) {
    $state = $index===27?'sent':'failed';
    $wpdb->insert($table,['sender_user_id'=>1,'to_name'=>'test','from_name'=>'test',
        'status'=>$state,'remote_address'=>'1:2/3','body'=>'private fixture',
        'last_error'=>'private fixture','msgid'=>(string)$index,'created_at'=>$now,'updated_at'=>$index===1?$earlier:$now]);
}
$snapshot = CM_FIDO_Delivery_Overview::snapshot();
$rows = CM_FIDO_Delivery_Overview::records($snapshot,'FTN netmail','failed',1);
$next = CM_FIDO_Delivery_Overview::records($snapshot,'FTN netmail','failed',2);
queue_check(!$wpdb->last_error && count($rows)===26 && count($next)===1
    && count(array_unique(array_column(array_merge(array_slice($rows,0,25),$next),'id')))===26
    && !array_key_exists('body',$rows[0]),'Database records filter and paginate without bodies');
queue_check(CM_FIDO_Delivery_Overview::recentFailures($snapshot,time()-600)['FTN netmail']===25,
    'Recent failure counts exclude old failures and successful deliveries');
$_GET['queue_transport']='FTN netmail';
ob_start();
CM_FIDO_Delivery_Overview::render();
$recordsHtml=ob_get_clean();
queue_check(str_contains($recordsHtml,'Retry netmail') && str_contains($recordsHtml,'message_id')
    && str_contains($recordsHtml,'Next records') && !str_contains($recordsHtml,'private fixture'),
    'A filtered failed record links to the existing retry handler without exposing message content');
