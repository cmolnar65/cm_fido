<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) { exit(2); }
chdir(dirname(__DIR__));
$_SERVER['SERVER_NAME']='localhost';
$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/cm-fido/?mailbox=in';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
global $wpdb;
$id=(int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
wp_set_current_user(0);
function guide_check(bool $ok,string $description): void {
    if (!$ok) { throw new RuntimeException('FAIL: '.$description); }
    echo "PASS: $description\n";
}
function typed($session,string $line): string {
    $session->output = '';
    $session->receive($line."\r");
    return $session->output;
}
add_filter('pre_option_cm_fido_files_schema',static fn()=>'5');
add_filter('pre_option_cm_fido_files_settings',static fn()=>['enabled'=>true]);
add_filter('pre_option_cm_fido_packet_mail_config',static fn()=>['chat_enabled'=>true]);
add_filter('pre_option_cm_fido_terminal_news',static fn()=>'Fixture news');
add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1]);
add_filter('pre_option_cm_fido_kiss_ports',static fn()=>[7=>['driver'=>'js8','enabled'=>1]]);
add_filter('pre_option_cm_fido_terminal_guide',static fn()=>['staff'=>[]]);
add_filter('pre_option_cm_fido_caller_settings_wp_'.$id,static fn()=>['help'=>'normal','menus'=>'menu']);
add_filter('update_user_metadata',static fn($check,$user,$key)=>$key==='cm_fido_terminal_last'?true:$check,10,3);
CM_FIDO_Terminal_Screens::reload([]);
$gameCard = ['mode'=>'both', 'enabled'=>true, 'minutes'=>20, 'encoding'=>'UTF8', 'arguments'=>[]];
CM_FIDO_Door_Settings::reload(['doors'=>[
    'door-1234567890abcdef'=>['title'=>'Tic-Tac-Toe','browser_access'=>true,'program'=>'tic-tac-toe/play.php','driver'=>'stdio'] + $gameCard,
    'usurper-reborn'=>['title'=>'Usurper Reborn','program'=>'usurper-reborn/UsurperReborn','driver'=>'usurper'] + $gameCard,
]]);
foreach (['',...CM_FIDO_Terminal_Guide::PROFILES] as $role) {
    $tree = CM_FIDO_Terminal_Guide::tree($role);
    guide_check(CM_FIDO_Menu_Trees::validate($tree)!==null,'Navigation validation '.$role);
    guide_check(CM_FIDO_Menu_Trees::root($tree,['transport'=>'rf'])==='','No RF menu '.$role);
}

$table=$wpdb->prefix.'cm_fido_netmail';
$ddl=$wpdb->get_row("SHOW CREATE TABLE $table",ARRAY_N);
if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl[1],13))===false) exit(2);
$wpdb->insert($table,['id'=>32,'recipient_user_id'=>$id,'subject'=>'UNIFIED TOPIC','body'=>'UNIFIED TEXT','from_name'=>'Net user','origin_address'=>'1:2/3','received_at'=>gmdate('Y-m-d H:i:s'),'dedupe_key'=>hash('sha256','fixture'),'packet_sha256'=>hash('sha256','packet')]);

$areas=CM_FIDO_EchoMail::areas_table();
$ddl=$wpdb->get_row("SHOW CREATE TABLE $areas",ARRAY_N);
if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl[1],13))===false) exit(2);
foreach ([1=>'FIDO.TEST',999=>'HN_TEST'] as $zone=>$tag) {
    $now=gmdate('Y-m-d H:i:s');
    $wpdb->insert($areas,['area_tag'=>$tag,'network_zone'=>$zone,'description'=>'','created_at'=>$now,'updated_at'=>$now]);
}
foreach (['users','callsigns'] as $n) {
    $t=$wpdb->prefix.'cm_fido_packet_'.$n;
    $schema=$wpdb->get_row("SHOW CREATE TABLE $t",ARRAY_N);
    if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],13))===false) exit(2);
}
$wpdb->insert($wpdb->prefix.'cm_fido_packet_users',['user_id'=>$id,'callsign'=>'K1ABC','approval_status'=>'approved','updated_at'=>gmdate('Y-m-d H:i:s')]);
$wpdb->insert($t,['user_id'=>$id,'callsign'=>'K1ABC','callsign_key'=>'K1ABC','claim_status'=>'active','created_at'=>gmdate('Y-m-d H:i:s')]);
require_once 'worker/class-cm-fido-packet-terminal-data.php'; require_once 'worker/class-cm-fido-packet-terminal-auth.php';
require 'worker/class-cm-fido-packet-terminal-session.php';
$station=['node'=>'TEST','callsign'=>'TEST','welcome'=>'','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST'];
$class=CM_FIDO_Packet_Terminal_Session::class;
$prop = static fn($name)=>new ReflectionProperty($class,$name);
$plain=new $class($station,false,'',false,false,'',0,'ssh');
$plain->receive("$id 80 25 ASCII\n");
guide_check(str_contains($plain->output,'Messaging') && !str_contains($plain->output,"\x1b"),'Basic SSH terminal gets numbered menu');
$textOnly=static fn()=>['menus'=>'text','menu_revision'=>1];
add_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$textOnly,20);
$plain=new $class($station,false,'',false,false,'',$id,'web');
guide_check(!str_contains($plain->output,'Messaging') && str_contains(typed($plain,'MAIN'),'Messaging'),'Saved text preference keeps menus on request');
remove_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$textOnly,20);
foreach (['web','ssh','telnet'] as $transport) {
    $x=new $class($station,$transport==='telnet','',false,false,'',$transport==='web'?$id:0,$transport);
    if ($transport==='ssh') { $x->receive("$id 80 25\n"); }
    if ($transport!=='telnet') {
        guide_check(str_contains($x->output,'Unread Inbox:') && str_contains($x->output,'Mail notices: FTN'),
            "$transport displays the mailbox summary and mode notice at login");
        if (str_contains($x->output,"\x1b[2J")) {
            guide_check(strrpos($x->output,'Mail notices: FTN')>strrpos($x->output,"\x1b[2J"),
                "$transport displays mode notices after the ANSI menu redraw");
        }
    }
    if ($transport==='telnet') {
        // Inject the authenticated identity without storing or changing any WordPress password.
        $prop('loginStage')->setValue($x,'');
        $prop('userId')->setValue($x,$id);
        $prop('display')->setValue($x,'CP437');
        $prop('binaryInput')->setValue($x,true);
        $prop('binaryOutput')->setValue($x,true);
        $x->receive("DISPLAY ANSI\rMENU\r");
    }
    $labels=array_column($prop('menu')->getValue($x),0);
    guide_check(in_array('Messaging',$labels,true) && in_array('Sysop',$labels,true),"$transport shows caller and sysop menus");
    guide_check(array_slice($labels,0,5)===['File Areas','Messaging','Doors','Chat','Utilities'],"$transport five standard sections");
    $expected ??= $labels;
    guide_check($expected===$labels,"$transport identical actions");
    $games = typed($x, 'GAME');
    guide_check(str_contains($games, 'Tic-Tac-Toe') && str_contains($games, 'Signal Fleet')
        && str_contains($games, 'Usurper Reborn') === ($transport !== 'web'), "$transport GAME respects browser permissions");
    guide_check(str_contains(typed($x, 'HELP GAME'), 'HELP GAME FLEET'), "$transport help from game list");
    guide_check(str_contains(typed($x, 'GAME FLEET'), 'GAME NEW SOLO'), "$transport opens Fleet from game list");
    typed($x, 'NODE');
    guide_check(str_contains(typed($x, 'GAME FLEET'), 'GAME NEW SOLO'), "$transport opens Fleet from Node");
    $settings=typed($x,'SETTINGS');
    guide_check($prop('menu')->getValue($x)[0][0]==='Back to previous menu' && str_contains($settings,'Back to previous menu'),
        "$transport Caller Settings shows Back immediately");
    $x->output='';
    $x->receive("\x1b[");
    $x->receive('D');
    guide_check(str_contains($x->output,'Messaging'),"$transport fragmented CSI Left returns to parent");
    typed($x,'SETTINGS');
    $x->output='';
    $x->receive("\x1bOD");
    guide_check(str_contains($x->output,'Messaging'),"$transport SS3 Left returns to parent");
    typed($x,'SETTINGS');
    $x->output='';
    $x->receive("\x1b");
    $prop('readerEscapeAt')->setValue($x,microtime(true)-1);
    $x->tick();
    guide_check(str_contains($x->output,'Messaging'),"$transport standalone Escape returns to parent");
    typed($x,'SETTINGS');
    guide_check(str_contains(typed($x,'BACK'),'Messaging'),"$transport typed BACK returns to parent");
    guide_check(str_contains(typed($x,'2'),'Inbox'),"$transport personal mail menu");
    $x->output = '';
    $x->receive("\x1b[27~");
    guide_check(str_contains($x->output,'Messaging'),"$transport escape returns to main");
    typed($x,'2');
    $menuHelp=typed($x,'HELP MENU');
    guide_check(str_contains($menuHelp,'0 Back') && str_contains($menuHelp,'Echomail Areas - Open submenu'),"$transport submenu help uses visible names");
    typed($x,'MENU');
    $networks=typed($x,'5');
    guide_check(str_contains($networks,'FidoNet') && str_contains($networks,'HealthNet'),"$transport network list");
    $health=typed($x,'2');
    guide_check(str_contains($health,'HN_TEST') && !str_contains($health,'FIDO.TEST'),"$transport HealthNet is isolated");
    typed($x,'MAIN');
    typed($x,'2');
    guide_check(str_contains(typed($x,'BBS'),'Connected to BBS') && $prop('mail')->getValue($x),"$transport direct BBS from submenu");
    guide_check(str_contains(typed($x,'MAIN'),'Messaging'),"$transport MAIN from packet");
    guide_check(str_contains(typed($x,'SYSOP MENU'),'Forwarding and mail'),"$transport sysop dashboard");
    guide_check(str_contains(typed($x,'BACK'),'Messaging'),"$transport BACK");
    foreach (['VERSION'=>CM_FIDO_Build::display(), 'HELP TOPICS'=>'HELP SEARCH', 'HELP menus'=>'File Areas', 'HELP fidonet'=>'Messaging > Echomail Areas', 'HELP SEARCH @ALLCALL'=>'js8-status', 'HELP mailbox'=>'GUIDE IN',
        'HELP GAME'=>'HELP GAME FLEET', 'HELP GAME TICTACTOE'=>'squares', 'HELP GAME USURPER'=>'character',
         'HELP GAME FLEET'=>'GAME NEW SOLO', 'HELP GAME FLEET 2'=>'GAME FIRE', 'HELP SEARCH Signal Fleet'=>'game fleet - Signal Fleet',
        'HELP access'=>'Service and mail access', 'HELP operations'=>'Forwarding, RF and spool diagnostics',
        'MAIL HELP'=>'MAIL MODES', 'HELP sysop'=>'GUIDE USER', 'HELP js8-status'=>'RIG.GET_HEALTH'] as $request=>$match) {
        guide_check(str_contains(typed($x,$request),$match),"$transport $request");
    }
    guide_check(str_contains(typed($x,'GUIDE IN'),'Unread Inbox:'),"$transport guided mail shows shared unread indicator");
}
$x=new $class($station,false,'',false,false,'',$id,'web');
$reader = ['kind'=>'bulletin','area'=>'TEST','rows'=>[],'unread'=>false,'index'=>0,'message'=>null,'notice'=>''];
foreach (['Traffic','Field day'] as $index=>$subject) {
    $reader['rows'][] = (object)['id'=>$index+1,'subject'=>$subject,'from_field'=>'K1ABC','sent_at'=>'','unread'=>true];
}
$prop('reader')->setValue($x,$reader);
typed($x,'FIND field');
guide_check($prop('reader')->getValue($x)['index']===1,'Find selects a loaded subject without opening mail');
typed($x,'MAIN');
guide_check($prop('reader')->getValue($x)===null,'MAIN releases reader input');
guide_check(str_contains(typed($x,'5').' '.typed($x,'7'),'Fixture news'),'News reachable by menu');
typed($x,'MAIN'); typed($x,'2'); typed($x,'1');
guide_check(str_contains(typed($x,'1'),'UNIFIED TOPIC'),'Inbox lists fixture by menu');
guide_check(str_contains(typed($x,'1'),'UNIFIED TEXT'),'Reader opens by number');
typed($x,'R');
guide_check(str_contains(typed($x,''),'[FTN]'),'Reply keeps original transport');
typed($x,'/ABORT');
typed($x,'GUIDE WRITE');
foreach (['','FTN','Person@1:2/3','Subject'] as $line) { typed($x,$line); }
$queries = $wpdb->num_queries;
typed($x,'First line');
typed($x,'BBS');
guide_check($wpdb->num_queries === $queries,'Draft body entry avoids mailbox queries');
$out = typed($x,'/EX');
guide_check(str_contains($out,'type SEND') && !$prop('mail')->getValue($x),'Draft keeps command text and requires explicit confirmation');
guide_check(str_contains(typed($x,'no'),'Cancelled.'),'Cancel without queueing');
typed($x,'GUIDE REVIEW');
typed($x,(string)$id);
guide_check(str_contains(typed($x,'1'),'review only'),'Oversight is read only');
guide_check(!str_contains(typed($x,'F'),'Port number') && get_current_user_id()===0,'No reviewer forward or actor leak');
typed($x,'/ABORT');
$limit = static function ($caps) { unset($caps['manage_options']); return $caps; };
add_filter('user_has_cap',$limit);
guide_check(str_contains(typed($x,'HELP sysop'),'Unknown topic'),'Help rechecks sysop access');
guide_check(str_contains(typed($x,'HELP SEARCH OUTREVIEW'),'No matches'),'Caller search hides sysop commands');
guide_check(str_contains(typed($x,'GUIDE REVIEW'),'Access denied.'),'Typed review denied after sysop permission removal');
$delegate = static fn()=>['staff'=>[$id=>'observer']];
add_filter('pre_option_cm_fido_terminal_guide',$delegate,20);
guide_check(!str_contains(typed($x,'GUIDE HEALTH'),'Access denied.'),'Observer sees health');
guide_check(str_contains(typed($x,'GUIDE PUBLISH'),'Access denied.'),'Observer cannot publish');
guide_check(str_contains(typed($x,'GUIDE FLAGS'),'Access denied.'),'Observer cannot edit flags');
remove_filter('pre_option_cm_fido_terminal_guide',$delegate,20);
remove_filter('user_has_cap',$limit);
guide_check(!CM_FIDO_Terminal_Guide::grants('coordinator','review') && !CM_FIDO_Terminal_Guide::grants('observer','publish'),'Staff boundaries');
$wpdb->update($wpdb->prefix.'cm_fido_packet_users',['expert'=>1],['user_id'=>$id]);
$legacySettings=static fn()=>['menus'=>'text','help'=>'expert','display'=>'ascii','theme'=>'green'];
add_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$legacySettings,20);
$x=new $class($station,false,'',false,false,'',$id,'web');
guide_check(str_contains($x->output,'Messaging') && !$prop('expert')->getValue($x)
    && CM_FIDO_Caller_Settings::preferences($id)['theme']==='green','Legacy expert and menu settings reset without changing theme');
remove_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$legacySettings,20);
$expertSettings=static fn()=>['menus'=>'menu','help'=>'expert','menu_revision'=>1];
add_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$expertSettings,20);
$x=new $class($station,false,'',false,false,'',$id,'web');
guide_check(!str_contains($x->output,'Messaging') && !str_contains($x->output,'GUIDE TOUR')
    && !str_contains($x->output,"\x1b"),'Expert prompt has no menu or first-login invitation');
guide_check(str_contains(typed($x,'BBS'),'Connected to BBS') && !str_contains($x->output,'Bulletin areas'),'Expert BBS directly without menu');
guide_check(str_contains(typed($x,'MAIN'),'Messaging'),'Expert explicitly requests menus');
remove_filter('pre_option_cm_fido_caller_settings_wp_'.$id,$expertSettings,20);
$wpdb->update($wpdb->prefix.'cm_fido_packet_users',['expert'=>0,'bbs_user'=>1],['user_id'=>$id]);
foreach (['web','ssh','telnet'] as $transport) {
    $x=new $class($station,$transport==='telnet','',false,false,'',$transport==='web'?$id:0,$transport);
    if ($transport==='ssh') { $x->receive("$id 80 25\n"); }
    if ($transport==='telnet') {
        $prop('loginStage')->setValue($x,'');
        $prop('userId')->setValue($x,$id);
        $prop('display')->setValue($x,'CP437');
        $x->output='';
        (new ReflectionMethod($class,'greet'))->invoke($x);
    }
    guide_check(trim($x->output)==='TEST}',"$transport BBS flag alone overrides Normal help and automatic menus");
    $out=typed($x,'BBS');
    guide_check(str_contains($out,'Connected to BBS') && str_contains($out,'de TEST>') && !str_contains($out,'Bulletin areas'),"$transport BBS flag preserves scripted entry");
    guide_check(str_contains(typed($x,'MAIN'),'Messaging'),"$transport BBS caller can request menus");
}
$identities=CM_FIDO_BPQ_Import::users_table();
$schema=$wpdb->get_row("SHOW CREATE TABLE $identities",ARRAY_N);
if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],13))===false) exit(2);
$now=gmdate('Y-m-d H:i:s');
$wpdb->insert($identities,['callsign'=>'K2BBS','callsign_key'=>'K2BBS','source_flags'=>0x10,'imported_at'=>$now,'updated_at'=>$now]);
$x=new $class($station,true,'',false,false,'',0,'telnet');
$prop('packetId')->setValue($x,(int)$wpdb->insert_id);
(new ReflectionMethod($class,'loadDisplayPreference'))->invoke($x);
guide_check($prop('expert')->getValue($x) && !$prop('menuMode')->getValue($x),'Unlinked imported BPQ BBS bit selects prompts');
// A first-time Telnet caller has no WP identity, callsign or saved settings.
$wpdb->insert($identities,['caller_login'=>'freshcaller','caller_state'=>'pending','approved'=>0,
    'caller_password_hash'=>password_hash('fixture-login',PASSWORD_DEFAULT),'callsign'=>'','callsign_key'=>'CALLER:FRESHCALLER',
    'source_flags'=>0x40000,'imported_at'=>$now,'updated_at'=>$now]);
$freshId=(int)$wpdb->insert_id;
guide_check($freshId>0,'Created temporary pending caller');
add_filter('pre_option_cm_fido_terminal_last_packet_'.$freshId,static fn()=>0);
add_filter('pre_update_option_cm_fido_terminal_last_packet_'.$freshId,static fn($value,$old)=>$old,10,2);
$x=new $class($station,true,'fixture-first',false,false,'',0,'telnet');
$x->receive("freshcaller\rfixture-login\r");
guide_check(str_contains($x->output,'Application status') && !str_contains($x->output,"\x1b"),'First login with default screens and no terminal reply gets a text menu');
guide_check(str_contains(typed($x,'APRS'),'APRS '),'Pending callers can request APRS stations');
guide_check(str_contains(typed($x,'JS8 CONSOLE 7'),'JS8 Console 7'),'Pending callers can listen to JS8');
$x->monitor(['generation'=>'listen','latest'=>1,'events'=>[['seq'=>1,'time'=>time(),'js8'=>'RX PASSIVE TEST']]],7);
guide_check(str_contains($x->output,'RX PASSIVE TEST'),'Pending callers receive decoded JS8 traffic');
guide_check(str_contains(typed($x,'SEND K1ABC TEST'),'receive only'),'Pending callers cannot transmit from JS8 console');
typed($x,'EXIT');
CM_FIDO_Terminal_Screens::reload(['node'=>['custom'=>true,'enabled'=>true,'native'=>false]]);
$x=new $class($station,true,'fixture-graphic',false,false,'',0,'telnet');
$x->receive("freshcaller\rfixture-login\r");
guide_check(str_contains($x->output,'Application status'),'Graphical-only node screen cannot suppress the text guide');
$custom=CM_FIDO_Menu_Trees::defaults();
$custom['enabled']=true;
$custom['rules'][0]['access']='approved';
$custom['menus']['main']['title']='Members only';
$custom['menus']['main']['entries'][0]['label']='Members link';
guide_check(CM_FIDO_Menu_Trees::validate($custom)!==null,'Approved-only custom menu fixture');
CM_FIDO_Terminal_Screens::reload(['_trees'=>$custom]);
foreach ([''=>'ASCII','DUMB'=>'ASCII','ANSI-BBS'=>'CP437','XTERM-256COLOR'=>'UTF8','VT100'=>'UTF8','ANSI-UTF8'=>'UTF8'] as $type=>$mode) {
    $x=new $class($station,true,'fixture-'.$type,false,false,'',0,'telnet');
    if ($type!=='') {
        $x->receive("\xff\xfb\x18\xff\xfa\x18\x00".$type."\xff\xf0\xff\xfb\x00\xff\xfd\x00");
    }
    if ($type==='VT100') {
        guide_check(str_contains($x->output,"\xff\xfb\x2a"),'Offers Telnet CHARSET for an ambiguous ANSI client');
        $x->receive("\xff\xfd\x2a");
        guide_check(str_contains($x->output,"\xff\xfa\x2a\x01;UTF-8\xff\xf0"),'Requests UTF-8');
        $x->receive("\xff\xfa\x2a\x02UTF-8\xff\xf0");
    }
    $x->output='';
    $x->receive("freshcaller\rfixture-login\r");
    guide_check(str_contains($x->output,'Application status') && !str_contains($x->output,'Members link')
        && !str_contains($x->output,'Messaging'),"Pending $type caller sees permitted menu at login");
    guide_check((new ReflectionMethod($class,'effectiveDisplay'))->invoke($x)===$mode
        && str_contains($x->output,"\x1b")===($mode!=='ASCII'),"$type selects $mode");
    guide_check(str_contains(typed($x,'1'),'application pending'),"Pending $type menu works by number");
}
$x=new $class($station,true,'fixture-reject',false,false,'',0,'telnet');
$x->receive("\xff\xfb\x18\xff\xfa\x18\x00VT100\xff\xf0\xff\xfd\x2a\xff\xfa\x2a\x03\xff\xf0");
$x->receive("freshcaller\rfixture-login\r");
guide_check(str_contains($x->output,'Application status') && !str_contains($x->output,"\x1b"),'Rejected UTF-8 keeps numbered ASCII menu');
$wpdb->update($identities,['caller_state'=>'approved','approved'=>1],['id'=>$freshId]);
$x=new $class($station,true,'fixture-approved',false,false,'',0,'telnet');
$x->receive("freshcaller\rfixture-login\r");
guide_check(str_contains($x->output,'Members link'),'Approved caller keeps matched custom root');
CM_FIDO_Terminal_Screens::reload([]);
foreach ([[true,false],[false,true]] as [$packet,$bpq]) {
    $x=new $class($station,false,'',$packet,$bpq,'',0,'telnet');
    $prop('loginStage')->setValue($x,'');
    $prop('userId')->setValue($x,$id);
    $out=typed($x,'BBS');
    guide_check(str_contains($out,'Connected to BBS') && str_contains($out,'de TEST>') && !str_contains($out,'Main Menu'),'Scripted BBS enters packet mail without guided output');
}

wp_set_current_user($id);
require_once ABSPATH.'wp-admin/includes/template.php';
ob_start();
CM_FIDO_Terminal_Guide::admin();
CM_FIDO_Menu_Trees::admin();
$html = ob_get_clean();
guide_check(str_contains($html,'Built-in navigation preview') && str_contains($html,'data-guide-template'),'Admin preview and editable template render');
