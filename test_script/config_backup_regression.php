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
$nodesOption=CM_FIDO_Settings::NODES_OPTION_NAME;
$routesOption=CM_FIDO_Settings::ROUTES_OPTION_NAME;
$radioOption=CM_FIDO_KISS_Port_Settings::OPTION_NAME;
$beforeNodes=get_option($nodesOption,null);
$beforeRoutes=get_option($routesOption,null);
$beforeRadio=get_option($radioOption,null);
$address='1:2/345@fidonet';
try {
    update_option($nodesOption,[$address=>['address'=>$address,'enabled'=>false,'endpoint_host'=>'example.test',
        'endpoint_port'=>24554,'binkp_password'=>'BINKP_SENTINEL']],false);
    $route=['id'=>'backup-route','match_type'=>'zone','match_value'=>'1','next_hop'=>$address,'enabled'=>false];
    update_option($routesOption,[$route],false);
    $portable=json_decode(wp_json_encode(CM_FIDO_Config_Backup::document()),true,24,JSON_THROW_ON_ERROR);
    backup_check(isset($portable['sections']['binkp_nodes'][$address]['endpoint_host'])
        && !str_contains(wp_json_encode($portable),'BINKP_SENTINEL'),'Backup exports BinkP endpoint without credentials');
    $validated=CM_FIDO_Config_Backup::validate($portable);
    backup_check($validated['netmail_routes']===[$route],'Backup JSON exports a populated route list');
    update_option($routesOption,[],false);
    $restoreFingerprint=CM_FIDO_Config_Backup::fingerprint();
    backup_check(CM_FIDO_Config_Backup::apply($validated,['netmail_routes'],expected:$restoreFingerprint)===['netmail_routes']
        && get_option($routesOption)===[$route],'Selective restore round-trips the list through WordPress storage');
    $sparse=$portable;
    $sparse['sections']['netmail_routes']=[1=>$route];
    try {
        CM_FIDO_Config_Backup::validate($sparse);
        throw new LogicException('Sparse route list accepted');
    } catch (RuntimeException $error) {
        backup_check($error->getMessage()==='Invalid settings list.','Restore rejects sparse route lists');
    }
    $radio=['portnum'=>250,'driver'=>'kiss','host'=>'127.0.0.1','tcpport'=>11001,'channel'=>0,'enabled'=>0];
    $changes=CM_FIDO_Config_Backup::apply(['radio_ports'=>[250=>$radio],
        'binkp_nodes'=>[$address=>['poll_minutes'=>60]]],['radio_ports','binkp_nodes']);
    backup_check($changes===['radio_ports','binkp_nodes'] && get_option($radioOption)[250]['tcpport']===11001
        && get_option($nodesOption)[$address]['binkp_password']==='BINKP_SENTINEL',
        'Selective restore adds radio settings and preserves credentials on an existing BinkP node');
    $baseline=CM_FIDO_Config_Backup::fingerprint();
    try {
        CM_FIDO_Config_Backup::apply(['station_identity'=>['bbs_name'=>'Should not apply'],
            'binkp_nodes'=>[$address=>['endpoint_host'=>'different.test']]],['station_identity','binkp_nodes']);
        throw new LogicException('Credentialed endpoint was changed');
    } catch (RuntimeException $error) {
        backup_check(CM_FIDO_Config_Backup::fingerprint()===$baseline,
            'A credentialed endpoint change blocks the entire selected restore');
    }
} finally {
    if ($beforeNodes===null) delete_option($nodesOption); else update_option($nodesOption,$beforeNodes,false);
    if ($beforeRoutes===null) delete_option($routesOption); else update_option($routesOption,$beforeRoutes,false);
    if ($beforeRadio===null) delete_option($radioOption); else update_option($radioOption,$beforeRadio,false);
}
ob_start();
CM_FIDO_Config_Backup::render();
$html=ob_get_clean();
backup_check(str_contains($html,'Preview backup') && str_contains($html,'Download configuration backup')
    && substr_count($html,'_wpnonce')>=2,'Backup forms use nonces');
$token=bin2hex(random_bytes(16));
set_transient('cm_fido_restore_'.$token,['sections'=>$sample['sections'],
    'administrator'=>get_current_user_id(),'before'=>CM_FIDO_Config_Backup::fingerprint(),'created_utc'=>$sample['created_utc']],60);
$_GET['restore_preview']=$token;
ob_start();
CM_FIDO_Config_Backup::render();
$preview=ob_get_clean();
delete_transient('cm_fido_restore_'.$token);
unset($_GET['restore_preview']);
backup_check(str_contains($preview,'Backup comparison') && str_contains($preview,'Apply selected sections')
    && !str_contains($preview,'private_marker'),'Preview shows differences without unrelated secrets');
