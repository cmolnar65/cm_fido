<?php
declare(strict_types=1);
// Disposable WordPress only. All option changes roll back and table copies are connection-local.
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
global $wpdb;
function menu_assert(bool $ok, string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException($label.' '.$wpdb->last_error);
    echo "PASS: $label\n";
}
function menu_html(string $id): string {
    $_GET = ['bbs_menu'=>$id];
    ob_start();
    CM_FIDO_Menu_Standard::web(['enable_packet_mail'=>true], true);
    return ob_get_clean();
}
$admin = (int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
$enable = static fn()=>["enable_packet_mail"=>1,"chat_enabled"=>1];
foreach ([CM_FIDO_Settings::OPTION_NAME,CM_FIDO_Packet_Mail_Settings::OPTION_NAME] as $key) add_filter("pre_option_".$key,$enable);
CM_FIDO_Packet_Chat::install();
foreach ([CM_FIDO_Settings::OPTION_NAME,CM_FIDO_Packet_Mail_Settings::OPTION_NAME] as $key) remove_filter("pre_option_".$key,$enable);
$areas = CM_FIDO_EchoMail::areas_table();
foreach ([$areas,$wpdb->prefix.'cm_fido_chat_messages'] as $table) {
    $ddl = $wpdb->get_row("SHOW CREATE TABLE $table",ARRAY_N);
    menu_assert($ddl && false!==$wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl[1],13)), 'Disposable '.$table);
}
$wpdb->query('START TRANSACTION');
try {
    $settings = get_option('cm_fido_settings',[]);
    $settings['bbs_home_page'] = 123;
    update_option('cm_fido_settings',$settings);
    delete_option(CM_FIDO_Menu_Standard::REVISION);
    update_option('cm_fido_terminal_screens',['_trees'=>['enabled'=>true],'node'=>['custom'=>1]]);
    update_option('cm_fido_terminal_guide',['staff'=>[7=>'editor'],'enabled'=>false]);
    $pref = 'cm_fido_caller_settings_packet_99999';
    update_option($pref,['menus'=>'text','display'=>'ascii','help'=>'expert']);
    CM_FIDO_Menu_Standard::upgrade();
    menu_assert(!get_option('cm_fido_terminal_screens') && !get_option('cm_fido_settings')['bbs_home_page']
        && get_option('cm_fido_terminal_guide')['enabled'] && get_option('cm_fido_terminal_guide')['staff']===[7=>'editor']
        && get_option($pref)===['display'=>'ascii','help'=>'expert'], 'One-time reset keeps staff, display and Expert settings');
    update_option('cm_fido_terminal_screens',['node'=>['custom'=>1]]);
    CM_FIDO_Menu_Standard::upgrade();
    menu_assert(get_option('cm_fido_terminal_screens')['node']['custom']===1,'Later edits survive');
    $legacy = CM_FIDO_Menu_Trees::defaults();
    update_option(CM_FIDO_Menu_Standard::REVISION,1);
    update_option('cm_fido_terminal_screens',['node'=>['custom'=>1],'_trees'=>$legacy,'tree-main'=>['custom'=>1],'files'=>['title'=>'Preserved']]);
    CM_FIDO_Menu_Standard::upgrade();
    menu_assert(get_option('cm_fido_terminal_screens')===['files'=>['title'=>'Preserved']], 'Repair flat editor without clearing other screens');
    $modern = ['_trees'=>CM_FIDO_Terminal_Guide::tree()];
    update_option('cm_fido_terminal_screens',$modern);
    update_option(CM_FIDO_Menu_Standard::REVISION,1);
    CM_FIDO_Menu_Standard::upgrade();
    menu_assert(get_option('cm_fido_terminal_screens')===$modern, 'Keep a saved hierarchical menu');
    update_option('cm_fido_terminal_screens',['_trees'=>$legacy]);
    CM_FIDO_Menu_Standard::upgrade();
    menu_assert(get_option('cm_fido_terminal_screens')===['_trees'=>$legacy], 'Repair runs only once');
    $bulletins = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class,'render_areas');
    $bulletins->setAccessible(true);
    ob_start();
    $bulletins->invoke(null);
    $html = ob_get_clean();
    menu_assert(str_contains($html,'bbs_menu=messaging') && !str_contains($html,'Packet station'), 'Packet Bulletins return to Messaging');
    foreach (['mailbox'=>'messaging','modes'=>'mailbox','tools'=>'messaging','news'=>'utilities'] as $child=>$parent) {
        menu_assert(str_starts_with(menu_html($child),CM_FIDO_Menu_Standard::back($parent)), 'Top parent link on '.$child);
    }
    foreach (['LOCAL'=>[0,'',0],'FIDOTEST'=>[0,'1:123/4',0],'HN'=>[999,'1:1/2',0],
              'OTHER'=>[22,'',0],'PRIVATE'=>[77,'',1]] as $tag=>[$zone,$uplink,$staff]) {
        $now = gmdate('Y-m-d H:i:s');
        menu_assert((bool)$wpdb->insert($areas,['area_tag'=>$tag,'network_zone'=>$zone,'uplink_address'=>$uplink,
            'sysop_only'=>$staff,'description'=>'','created_at'=>$now,'updated_at'=>$now]),'Seed '.$tag);
    }
    menu_assert(CM_FIDO_EchoMail::visibleZones(0)===[0,1,22,999] && in_array(77,CM_FIDO_EchoMail::visibleZones($admin),true),
        'Only authorized networks appear');
    foreach ([0=>'LOCAL',1=>'FIDOTEST',999=>'HN',22=>'OTHER'] as $zone=>$tag) {
        $rows = CM_FIDO_EchoMail::terminal_areas(['user_id'=>0,'packet_id'=>12],'',21,true,$zone);
        menu_assert(array_column($rows,'area_tag')===[$tag], 'Terminal zone '.$zone);
    }
    update_option('cm_fido_echo_zone_names',[22=>'Custom Net']);
    $_GET = ['network'=>'choose'];
    $render = new ReflectionMethod(CM_FIDO_EchoMail::class,'render_groups');
    $render->setAccessible(true);
    ob_start();
    $render->invoke(null);
    $html = ob_get_clean();
    menu_assert(str_starts_with($html,CM_FIDO_Menu_Standard::back('messaging')), 'Network chooser returns to Messaging');
    foreach (['Local/Unassigned','FidoNet','HealthNet','Custom Net'] as $title)
        menu_assert(str_contains($html,$title) && !str_contains($html,'Zone 77'),'Web category '.$title);
    $_GET = ['network'=>'999'];
    ob_start();
    $render->invoke(null);
    $html = ob_get_clean();
    menu_assert(str_contains($html,'network=choose'), 'HealthNet returns to Echomail Areas');
    menu_assert(str_contains($html,'>HN</a>') && !str_contains($html,'FIDOTEST'),'Web area filtering');
    menu_assert(!str_contains(menu_html('ops'),'User management'),'Unauthorized Sysop URL is ignored');
    wp_set_current_user($admin);
    menu_assert(str_contains(menu_html('ops'),'User management'),'Sysop user management');
    menu_assert(str_contains(menu_html('messaging'),'network=choose') && str_contains(menu_html('mailbox'),'mode=JS8'),
        'Messaging links to networks and filtered JS8 mail');
    $actor = str_repeat('a',64);
    menu_assert(CM_FIDO_Packet_Chat::send($actor,'TEST','bbs-local','here')===null
        && CM_FIDO_Packet_Chat::send($actor,'TEST','general','linked')===null
        && array_column(CM_FIDO_Packet_Chat::linkMessages(0),'body')===['linked']
        && array_column(CM_FIDO_Packet_Chat::messages($actor,'bbs-local',0),'body')===['here'],
        'Local chat stays out of the linked stream');
} finally {
    $wpdb->query('ROLLBACK');
}

// save_scan owns a transaction, so isolate every written table before exercising it.
foreach ([$wpdb->prefix.'cm_fido_echo_user_area_state',$wpdb->prefix.'cm_fido_qwk_conferences',
          $wpdb->prefix.'cm_fido_qwk_scans',$wpdb->prefix.'cm_fido_qwk_packets'] as $table) {
    $ddl=$wpdb->get_row("SHOW CREATE TABLE $table",ARRAY_N);
    menu_assert($ddl && false!==$wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl[1],13)), 'Disposable '.$table);
}
foreach ([1=>'FIDO',999=>'HEALTH'] as $zone=>$tag) {
    $wpdb->insert($areas,['area_tag'=>$tag,'network_zone'=>$zone,'description'=>'','created_at'=>$now,'updated_at'=>$now]);
}
$scan=CM_FIDO_QWK_State::scan($admin);
foreach ($scan['available'] as $number=>$area) {
    if ($area->network==='echo') $numbers[$area->area_tag]=$number;
}
$both=[$numbers['FIDO'],$numbers['HEALTH']];
menu_assert(CM_FIDO_QWK_State::save_scan($admin,0,'selected',$both,$both,'echo'),'Select mail in both networks');
$scope=CM_FIDO_EchoMail::zoneAreaIds($admin,999);
menu_assert(!CM_FIDO_QWK_State::save_scan($admin,0,'selected',$both,$both,'echo',$scope),'Reject edits to another network');
menu_assert(CM_FIDO_QWK_State::save_scan($admin,0,'selected',[],[],'echo',$scope),'Clear Health selections');
$scan=CM_FIDO_QWK_State::scan($admin);
foreach (['subscriptions','conferences'] as $field) {
    menu_assert(isset($scan[$field][$numbers['FIDO']]) && !isset($scan[$field][$numbers['HEALTH']]),'Keep FidoNet '.$field);
}
