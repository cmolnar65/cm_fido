<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';

function alert_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$settings=CM_FIDO_Station_Alerts::validate(['enabled'=>'1','queue_depth'=>'0','failed_deliveries'=>'999999','repeat_minutes'=>'2']);
alert_check($settings===['enabled'=>true,'queue_depth'=>1,'failed_deliveries'=>10000,'repeat_minutes'=>15,'failure_window_minutes'=>60,
    'monitor_spool'=>false,'growth_items'=>10,'age_minutes'=>120],
    'Thresholds and repeat interval are bounded');
$now=time();
$alerts=CM_FIDO_Station_Alerts::detect(['cm-fido-mail.service'=>['failed','failed']],[],[],
    ['pending'=>101,'failed'=>50,'recent_failures'=>['Internet'=>6],'unknown'=>false],['published_at'=>$now-90],
    ['queue_depth'=>100,'failed_deliveries'=>5],$now);
alert_check(count($alerts)===4 && in_array('Worker failed: cm-fido-mail.service',$alerts,true)
    && in_array('Delivery queue depth: 101',$alerts,true)
    && in_array('Internet failed deliveries in the configured window: 6',$alerts,true)
    && in_array('AX/IP transport heartbeat stale or missing',$alerts,true),'Recent per-transport failures, queue and stale transport alerts');
$alerts=CM_FIDO_Station_Alerts::detect(['cm-fido-mail.service'=>['active','running']],[],[],
    ['pending'=>1,'failed'=>99,'unknown'=>false],['published_at'=>$now],
    ['queue_depth'=>100,'failed_deliveries'=>5],$now);
alert_check($alerts===[],'Old failed rows do not trigger repeat failure alerts');
alert_check(!CM_FIDO_Station_Alerts::due(['sent_at'=>$now-600],15,$now)
    && CM_FIDO_Station_Alerts::due(['sent_at'=>$now-901],15,$now),
    'Changing alert details cannot bypass the minimum email interval');
require_once dirname(__DIR__).'/includes/class-cm-fido-station-health.php';
$errors=CM_FIDO_Station_Health::transportFailures(
    ['published_at'=>$now,'partners'=>['K1ABC'=>['state'=>'retry_backoff']]],
    ['results'=>['smtp'=>'failed','pop'=>'completed']],$now);
alert_check(count($errors['isp'])===1 && count($errors['axip'])===1,'SMTP and partner recovery produce separate transport conditions');
$alerts=CM_FIDO_Station_Alerts::detect(null,[],[],['pending'=>0,'failed'=>0,'unknown'=>true],[],
    ['queue_depth'=>100,'failed_deliveries'=>5],$now);
alert_check(in_array('Local worker status unavailable',$alerts,true)
    && in_array('Delivery queue status unavailable',$alerts,true),'Unavailable sources are explicit');
$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
ob_start();
CM_FIDO_Station_Alerts::render();
$html=ob_get_clean();
alert_check(str_contains($html,'Save alert settings') && str_contains($html,'_wpnonce'), 'Administrator alert form has a nonce');
