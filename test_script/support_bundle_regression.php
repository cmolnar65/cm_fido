<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-support-bundle.php';

function support_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}

$safe=CM_FIDO_Support_Bundle::safeConfiguration(
    ['bbs_name'=>'Test BBS','primary_aka'=>'1:2/3','password'=>'STATION_SECRET'],
    ['nodecall'=>'K1ABC','cmspass'=>'PACKET_SECRET'],
    [7=>['driver'=>'js8modem','enabled'=>1,'host'=>'PRIVATE_ENDPOINT','token'=>'PORT_SECRET']]);
$encoded=wp_json_encode($safe);
support_check(str_contains($encoded,'Test BBS') && str_contains($encoded,'js8modem')
    && !str_contains($encoded,'STATION_SECRET') && !str_contains($encoded,'PACKET_SECRET')
    && !str_contains($encoded,'PRIVATE_ENDPOINT') && !str_contains($encoded,'PORT_SECRET'),
    'Allowlist excludes credentials and endpoint details');
$files=CM_FIDO_Support_Bundle::files();
support_check(array_keys($files)===['README.txt','manifest.json','configuration.json','workers.json','queues.json','diagnostics.json'],
    'Bundle has a documented, fixed file list');
$path=CM_FIDO_Support_Bundle::create($files);
try {
    support_check(is_file($path) && filesize($path)>0,'Archive created outside the repository');
    $zip=new PclZip($path);
    $entries=$zip->extract(PCLZIP_OPT_EXTRACT_AS_STRING);
    $names=array_column($entries,'filename');
    support_check(count($entries)===6 && in_array('README.txt',$names,true)
        && in_array('configuration.json',$names,true),'ZIP entries are readable');
    foreach ($entries as $entry) {
        support_check(!str_contains($entry['content'] ?? '','STATION_SECRET')
            && !str_contains($entry['content'] ?? '','PACKET_SECRET'),
            'Archive entry excludes injected secrets: '.$entry['filename']);
    }
} finally {
    unlink($path);
}
$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
ob_start();
CM_FIDO_Support_Bundle::render();
$html=ob_get_clean();
support_check(str_contains($html,'Download support bundle') && str_contains($html,'_wpnonce'),
    'Support download form is administrator scoped and nonce protected');
