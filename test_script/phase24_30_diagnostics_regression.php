<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
function phase_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}
foreach (['CM_FIDO_Help_Registry','CM_FIDO_Mail_Editor','CM_FIDO_NNTP_Settings','CM_FIDO_Radio_Archive_Admin','CM_FIDO_BinkP_Client'] as $feature) {
    phase_check(!class_exists($feature,false) && class_exists($feature),$feature.' loads only on first use');
}
phase_check(has_action('admin_post_cm_fido_nntp_save',[CM_FIDO_NNTP_Settings::class,'save'])!==false
    && has_action('wp_ajax_cm_fido_web_terminal_ticket',[CM_FIDO_Web_Terminal::class,'issueTicket'])!==false,
    'Deferred features preserve their published entry points');
$policy=['enabled'=>true,'minimum_ms'=>1,'sample_every'=>1];
add_filter('pre_option_cm_fido_db_diagnostics',static fn()=>$policy);
add_filter('pre_option_cm_fido_db_diagnostic_samples',static fn()=>[]);
$recorded=[];
add_filter('pre_update_option_cm_fido_db_diagnostic_samples',static function ($new,$old) use (&$recorded) { $recorded=$new; return $old; },10,2);
$at=CM_FIDO_DB_Diagnostics::begin();
$fast=hrtime(true);
CM_FIDO_DB_Diagnostics::finish('invalid-operation',$at);
CM_FIDO_DB_Diagnostics::finish('delivery-list',$fast+1000000);
CM_FIDO_DB_Diagnostics::finish('delivery-count',$at-5000000,true);
CM_FIDO_DB_Diagnostics::flush(true);
phase_check(array_keys($recorded)===['delivery-count'] && $recorded['delivery-count'][0]['failed']
    && array_keys($recorded['delivery-count'][0])===['at','ms','failed'],'Sampled SQL diagnostics retain timing and outcome without query text');
$clock=time();
$events=[];
foreach ([0,1,2] as $i) {
    $worker=['ActiveState'=>'active','MainPID'=>'44','InvocationID'=>'old','MemoryCurrent'=>(string)(20000000+12000000*$i),
        'TasksCurrent'=>(string)(2+2*$i),'CPUUsageNSec'=>(string)(50000000+30000000000*$i)];
    $events[]=['at'=>$clock+900*$i,'rows'=>CM_FIDO_Worker_Resources::rows(['cm-fido-kiss.service'=>$worker],static fn()=>4+4*$i)];
}
$assessment=CM_FIDO_Worker_Resources::assess($events,'cm-fido-kiss.service');
phase_check($assessment===['cpu_percent'=>3.3,'growth'=>['memory','tasks','sockets']], 'Resource trends detect repeated growth and calculate CPU across samples');
$events[2]['rows']['cm-fido-kiss.service']['generation']='new/44';
phase_check(CM_FIDO_Worker_Resources::assess($events,'cm-fido-kiss.service')===['cpu_percent'=>null,'growth'=>[]],
    'Restarted worker counters do not generate false growth or CPU usage');
$monitoring=false;
$monitoringOption=static function () use (&$monitoring): string { return $monitoring ? '1' : '0'; };
add_filter('pre_option_cm_fido_worker_resource_monitoring',$monitoringOption);
do_action(CM_FIDO_Worker_Resources::HOOK);
phase_check(!class_exists(CM_FIDO_Worker_Status::class,false),'Disabled resource sampling skips systemd status loading');
$monitoring=true;
add_filter('pre_option_cm_fido_worker_resources',static fn()=>[['at'=>time(),'rows'=>[]]]);
do_action(CM_FIDO_Worker_Resources::HOOK);
phase_check(class_exists(CM_FIDO_Worker_Status::class,false),'Scheduled resource sampling loads its systemd status provider');
remove_filter('pre_option_cm_fido_worker_resource_monitoring',$monitoringOption);

global $wpdb;
$definition=$wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$wpdb->usermeta),ARRAY_N);
phase_check($definition && $wpdb->query('CREATE TEMPORARY TABLE '.substr($definition[1],strlen('CREATE TABLE ')))!==false,
    'Restore-window checks use isolated metadata');
foreach ([12=>time()-600,13=>time()-7200] as $id=>$at) {
    $wpdb->insert($wpdb->usermeta,['user_id'=>4,'meta_key'=>'_cm_fido_box_deleted_if'.$id,'meta_value'=>'1']);
    $wpdb->insert($wpdb->usermeta,['user_id'=>4,'meta_key'=>'_cm_fido_box_trashed_if'.$id,'meta_value'=>(string)$at]);
}
$cutoff=new ReflectionProperty(CM_FIDO_Housekeeping::class,'restoreCutoff');
$cutoff->setAccessible(true);
$cutoff->setValue(null,time()-3600);
$predicate=new ReflectionMethod(CM_FIDO_Housekeeping::class,'outsideTrash');
$predicate->setAccessible(true);
$filter=$predicate->invoke(null,'recipient_user_id','_cm_fido_box_','if');
$eligible=$wpdb->get_col("SELECT m.id FROM (SELECT 4 AS recipient_user_id,12 AS id UNION ALL SELECT 4,13 UNION ALL SELECT 4,14) m WHERE $filter ORDER BY m.id");
phase_check(array_map('intval',$eligible)===[13,14], 'MariaDB retention excludes restorable FTN trash and allows expired trash and ordinary eligible mail');
