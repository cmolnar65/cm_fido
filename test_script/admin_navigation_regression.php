<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('WP_ADMIN',true);
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/wp-admin/admin.php';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-station-health.php';

function nav_assert(bool $pass,string $label): void
{
    if (!$pass) throw new RuntimeException('FAIL: '.$label);
    if (!getenv('BBS_TEST_HTML')) echo "PASS: $label\n";
}

$admin=(int)(get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]??0);
wp_set_current_user($admin);
nav_assert(current_user_can('manage_options'),'Disposable administrator');
$health=CM_FIDO_Station_Health::assess(['cm-fido-mail.service'=>['active','running']],[],[],
    ['published_at'=>time()],['pending'=>2,'failed'=>0,'unknown'=>false],time());
nav_assert($health['overall']==='ok' && $health['items'][3][2]==='2 pending; 0 failed', 'Disabled radios do not degrade station health');
$health=CM_FIDO_Station_Health::assess(['cm-fido-mail.service'=>['failed','failed']],[],[],
    ['published_at'=>time()-90],['pending'=>2,'failed'=>1,'unknown'=>false],time());
nav_assert($health['overall']==='degraded' && $health['items'][0][1]==='degraded'
    && $health['items'][2][1]==='unknown','Station health reports failures and stale transport separately');
$health=CM_FIDO_Station_Health::assess(['cm-fido-mail.service'=>['inactive','dead']],[],[],
    ['published_at'=>time()],['pending'=>0,'failed'=>0,'unknown'=>false],time());
nav_assert($health['items'][0][1]==='unknown', 'Inactive service is not reported healthy');
$pagenow = 'admin.php';
$parent=CM_FIDO_Settings::PAGE_SLUG;
$enabled = true;
$station = static function () use (&$enabled) {
    return array_replace(CM_FIDO_Settings::defaults(),['bbs_name'=>'TEST BBS','enable_packet_mail'=>(int)$enabled]);
};
add_filter('pre_option_cm_fido_settings',$station);
$writes=[];
add_action('updated_option',static function($name) use (&$writes) {
    if (str_starts_with($name,'cm_fido_')) $writes[]=$name;
});
foreach ([true,false] as $enabled) {
    $menu=$submenu=$admin_page_hooks=$_registered_pages=$_parent_pages=[];
    do_action('admin_menu','');
    $pages=array_column($submenu[$parent],2);
    $legacy=array_values(array_filter($pages,static fn($slug)=>!str_starts_with($slug,'cm-fido-admin-')));
    nav_assert(count($legacy)===($enabled?27:21),'Registered screens with Packet Mail '.($enabled?'on':'off'));
    nav_assert(in_array('cm-fido-database-diagnostics',$legacy,true) && in_array('cm-fido-retention',$legacy,true),
        'Maintenance screens are registered');
    nav_assert(($_parent_pages['cm-fido-qwknet-mail']??'')==='users.php','Ordinary QWKnet user page remains separate');
    foreach ($legacy as $plugin_page) {
        $hook=get_plugin_page_hook($plugin_page,$parent);
        nav_assert($hook && isset($_registered_pages[$hook]) && CM_FIDO_Admin_Navigation::highlight(null)!==null,'Bookmark '.$plugin_page);
    }
    CM_FIDO_Admin_Navigation::sidebar();
    $hubs=array_column($submenu[$parent],2);
    nav_assert($hubs===array_map(static fn($k)=>'cm-fido-admin-'.$k,
        ['dashboard','station','users','ports','mail','content','reports','maintenance']),'Eight ordered sections');
    nav_assert(array_unique(array_column($submenu[$parent],1))===['manage_options'],'Administrator only');
    if (!$enabled) {
        // One request per PHP process in production. Do not repeat callbacks from the first pass.
        $plugin_page=$hubs[1];
        ob_start();
        CM_FIDO_Admin_Navigation::navigation();
        $nav=ob_get_clean();
        nav_assert(str_contains($nav,'Packet Mail is off') && !str_contains($nav,'page=cm-fido-packet-ports'),'Disabled tasks route to enablement');
        continue;
    }
    $stamp=time();
    add_filter('pre_option_cm_fido_packet_forwarding_status',static function () use (&$stamp) {
        return ['published_at'=>$stamp,'axip'=>['spool'=>['files'=>1472],'pending'=>['intent'=>3]],
            'history'=>['K1ABC-15'=>['transferred_at'=>time()-90]],'partners'=>['K2XYZ'=>['state'=>'unmapped']]];
    });
    foreach ($hubs as $plugin_page) {
        set_current_screen($plugin_page);
        CM_FIDO_Admin_Navigation::assets();
        $tab=get_current_screen()->get_help_tab('cm-fido-section');
        nav_assert(str_contains($tab['content']??'','Search all help'),'Contextual help tab '.$plugin_page);
        ob_start();
        CM_FIDO_Admin_Navigation::navigation();
        do_action(get_plugin_page_hook($plugin_page,$parent));
        $html=ob_get_clean();
        nav_assert(str_contains($html,'Help for ') && str_contains($html,'Search all help'),'Inline help '.$plugin_page);
        nav_assert(str_contains($html,'<h1>') && str_contains($html,'bbs-find') && !$wpdb->last_error,'Render '.$plugin_page);
        if ($plugin_page==='cm-fido-admin-dashboard') {
            nav_assert(str_contains($html,'Station health') && str_contains($html,'Delivery queues'), 'Dashboard station health links');
            nav_assert(str_contains($html,'1472 files in total') && str_contains($html,'Blocked sends · 3')
                && str_contains($html,'fbb_peer=K1ABC-15') && str_contains($html,'No enabled MAP'),'Live worker summary and peer link');
            $stamp=time()-90;
            ob_start();
            do_action(get_plugin_page_hook($plugin_page,$parent));
            $stale=ob_get_clean();
            nav_assert(str_contains($stale,'No recent AX/IP heartbeat') && !str_contains($stale,'1472 files'),'Stale snapshots cannot present live counts');
        }
        if (getenv('BBS_TEST_HTML') && $plugin_page==='cm-fido-admin-station') {
            echo $html;
            add_filter('pre_option_cm_fido_packet_mail_config', static fn()=>['port1'=>['paclen'=>128,'retries'=>7]]);
            CM_FIDO_Packet_Mail_Settings::render_ports_page();
            exit;
        }
    }
    $plugin_page='cm-fido-admin-station';
    for ($step=1;$step<=7;$step++) {
        $_GET['bbs_step']=(string)$step;
        ob_start();
        do_action(get_plugin_page_hook($plugin_page,$parent));
        nav_assert(str_contains(ob_get_clean(),"Step $step of 7"),'Setup step '.$step);
    }
    unset($_GET['bbs_step']);
    $plugin_page='cm-fido-settings';
    $_GET['card']='outbound-routes';
    nav_assert(CM_FIDO_Admin_Navigation::highlight(null)==='cm-fido-admin-mail','Old route bookmark selects Mail');
    $_GET=['card'=>'packet-mail','bbs_section'=>'ports'];
    nav_assert(CM_FIDO_Admin_Navigation::highlight(null)==='cm-fido-admin-ports','Shared reporting card keeps its section');
    $_GET=[];
    $plugin_page='cm-fido-admin-ports';
    add_filter('pre_option_cm_fido_kiss_ports',static fn()=>[11=>['portnum'=>11,'driver'=>'js8modem','enabled'=>false,'id'=>'Test radio']]);
    ob_start();
    do_action(get_plugin_page_hook($plugin_page,$parent));
    $ports=ob_get_clean();
    nav_assert(str_contains($ports,'#bbs-port-11') && str_contains($ports,'JS8Modem Test radio') && str_contains($ports,'port=11'),'Configured radio port number controls links');

    $url=CM_FIDO_Radio_Archive_Admin::filterUrl(11,'K1ABC-15');
    parse_str(wp_parse_url($url,PHP_URL_QUERY),$filter);
    nav_assert(wp_verify_nonce($filter['radio_archive_nonce'],'cm_fido_radio_archive') && $filter['port']==='11'
        && $filter['call']==='K1ABC-15','Archive filter includes port, callsign and nonce');
}
nav_assert(!$writes,'No changes to saved BBS settings');
wp_set_current_user(0);
ob_start();
CM_FIDO_Admin_Navigation::navigation();
nav_assert(ob_get_clean()==='' && CM_FIDO_Admin_Navigation::highlight(null)===null,'No navigation for unauthorized callers');
