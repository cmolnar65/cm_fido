<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-support-bundle.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-config-backup.php';

function backup_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$doc=CM_FIDO_Config_Backup::document();
backup_check(isset($doc['sections']['station_identity'],$doc['sections']['packet_identity'],
    $doc['sections']['terminal_appearance'],$doc['sections']['operational_alerts'])
    && !str_contains(wp_json_encode($doc),'cmspass'), 'Export contains only documented restorable sections');
CM_FIDO_Config_Backup::validate($doc);
backup_check(true,'Export validates for import');
$sample=['format'=>$doc['format'],'created_utc'=>gmdate('c'),'sections'=>[
    'station_identity'=>['bbs_name'=>'Recovered BBS'],
    'packet_identity'=>['nodecall'=>'K1ABC'],
    'terminal_appearance'=>['tcpport'=>8010,'fbbport'=>8011,'sshprt'=>8022,
        'terminal_colors'=>CM_FIDO_Terminal_Colors::DEFAULTS],
    'operational_alerts'=>['enabled'=>false,'queue_depth'=>100,'failed_deliveries'=>5,'repeat_minutes'=>60],
]];
backup_check(CM_FIDO_Config_Backup::validate($sample)===$sample['sections'],'Valid backup fields retain exact values');
foreach ([
    ['station_identity'=>['password'=>'SECRET']],
    ['terminal_appearance'=>['tcpport'=>8010,'fbbport'=>8010]],
    ['station_identity'=>['bbs_name'=>'<script>alert(1)</script>']],
] as $bad) {
    $candidate=$sample;
    $candidate['sections']=$bad;
    try { CM_FIDO_Config_Backup::validate($candidate); throw new LogicException('Unsafe import accepted'); }
    catch (RuntimeException $e) { backup_check(true,'Unsafe or conflicting import rejected'); }
}
$merged=CM_FIDO_Config_Backup::merge(['bbs_name'=>'Old','credential'=>'SECRET'],['bbs_name'=>'New']);
backup_check($merged===['bbs_name'=>'New','credential'=>'SECRET'],'Merge preserves unrelated credentials');
$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
$stationOption=CM_FIDO_Settings::OPTION_NAME;
$packetOption=CM_FIDO_Packet_Mail_Settings::OPTION_NAME;
$beforeStation=get_option($stationOption,null);
$beforePacket=get_option($packetOption,null);
$fingerprintBefore=CM_FIDO_Config_Backup::fingerprint();
try {
    update_option($stationOption,array_replace((array)$beforeStation,['bbs_name'=>'Before','private_marker'=>'SECRET']),false);
    update_option($packetOption,array_replace((array)$beforePacket,['nodecall'=>'K1OLD','js8_station_revision'=>4,'private_marker'=>'SECRET']),false);
    $changed=CM_FIDO_Config_Backup::apply($sample['sections'],['station_identity','packet_identity']);
    $station=(array)get_option($stationOption,[]);
    $packet=(array)get_option($packetOption,[]);
    backup_check($changed===['station_identity','packet_identity'] && $station['bbs_name']==='Recovered BBS'
        && $station['private_marker']==='SECRET' && $packet['nodecall']==='K1ABC'
        && $packet['private_marker']==='SECRET' && $packet['js8_station_revision']===5,
        'Selected restore preserves unrelated fields and invalidates old JS8 station approval');
    backup_check(CM_FIDO_Config_Backup::fingerprint()!==$fingerprintBefore,
        'Preview fingerprint detects a concurrent settings change');
} finally {
    if ($beforeStation===null) delete_option($stationOption); else update_option($stationOption,$beforeStation,false);
    if ($beforePacket===null) delete_option($packetOption); else update_option($packetOption,$beforePacket,false);
}
ob_start();
CM_FIDO_Config_Backup::render();
$html=ob_get_clean();
backup_check(str_contains($html,'Preview backup') && str_contains($html,'Download configuration backup')
    && substr_count($html,'_wpnonce')>=2,'Backup forms use nonces');
$token=bin2hex(random_bytes(16));
set_transient('cm_fido_restore_'.$token,['sections'=>$sample['sections'],
    'before'=>CM_FIDO_Config_Backup::fingerprint(),'created_utc'=>$sample['created_utc']],60);
$_GET['restore_preview']=$token;
ob_start();
CM_FIDO_Config_Backup::render();
$preview=ob_get_clean();
delete_transient('cm_fido_restore_'.$token);
unset($_GET['restore_preview']);
backup_check(str_contains($preview,'Backup comparison') && str_contains($preview,'Apply selected sections')
    && !str_contains($preview,'private_marker'),'Preview shows differences without unrelated secrets');
