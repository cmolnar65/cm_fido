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
