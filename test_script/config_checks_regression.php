<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-config-checks.php';

function config_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$station=['enable_packet_mail'=>1];
$packet=['nodecall'=>'','port2'=>['tcpport'=>8010,'fbbport'=>8010,'sshprt'=>8022],
    'convers_enabled'=>1,'chat_enabled'=>0,'convers_host'=>''];
$ports=[7=>['enabled'=>1,'portnum'=>7,'driver'=>'js8modem','host'=>'127.0.0.1','tcpport'=>18083,'channel'=>'','digiport'=>8],
    8=>['enabled'=>0,'portnum'=>8,'driver'=>'kiss','host'=>'','tcpport'=>0]];
$issues=CM_FIDO_Config_Checks::inspect($station,$packet,$ports,
    ['enabled'=>1,'smtp'=>['enabled'=>1,'host'=>'']],['gateway'=>1,'gateway_host'=>'']);
$codes=array_column($issues,'code');
foreach (['packet_identity','port2_collision','convers_chat','convers_host','radio_digi_7','isp_smtp','winlink_gateway'] as $code) {
    config_check(in_array($code,$codes,true),'Detected '.$code);
}
config_check(CM_FIDO_Config_Checks::inspect([],[],[],[],[])===[], 'Disabled services do not produce setup warnings');
$cleanPacket=['nodecall'=>'K1ABC','port2'=>['tcpport'=>8010,'fbbport'=>8011,'sshprt'=>8022],
    'convers_enabled'=>0,'chat_enabled'=>0];
$cleanPorts=[7=>['enabled'=>1,'portnum'=>7,'driver'=>'js8modem','host'=>'127.0.0.1','tcpport'=>18083,'channel'=>'','digiport'=>0]];
config_check(CM_FIDO_Config_Checks::inspect($station,$cleanPacket,$cleanPorts,[],[])===[], 'Valid saved relationships have no findings');
$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
ob_start();
CM_FIDO_Config_Checks::render();
$html=ob_get_clean();
config_check(str_contains($html,'Configuration consistency') && !str_contains($html,'password'),
    'Admin check view omits credential values');
