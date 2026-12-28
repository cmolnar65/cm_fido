<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
$log=tempnam(sys_get_temp_dir(),'cm-fido-retention-ui-');
if ($log===false) exit(2);
define('CM_FIDO_PORT1_LOG',$log);
register_shutdown_function(static function () use ($log): void { unlink($log); });
$_SERVER['SERVER_NAME']=$_SERVER['HTTP_HOST']='fixture.invalid';
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/wp-admin/admin.php';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
$admin=(int)(get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0] ?? 0);
wp_set_current_user(($argv[1] ?? '')==='sysop' ? $admin : 0);
add_filter('pre_option_siteurl',static fn()=>'https://fixture.invalid');
add_filter('pre_option_cm_fido_settings',static fn()=>['log_retention_days'=>30]);
add_filter('wp_die_handler',static fn()=>static function ($message): void {
    echo 'DENIED '.esc_html((string)$message);
    exit;
});
file_put_contents($log,json_encode(['time'=>gmdate('c',time()-45*86400),'body'=>'private fixture'])."\n");
$_GET['worker_preview']=($argv[2] ?? '')==='1'?'1':'0';
CM_FIDO_Retention_Admin::render();
