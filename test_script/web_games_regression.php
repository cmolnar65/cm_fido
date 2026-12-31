<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['HTTPS']='on';
$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REQUEST_URI']='/';
$_SERVER['REQUEST_METHOD']='POST';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
function games_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function games_html(callable $render): string {
    ob_start();
    $render();
    return ob_get_clean();
}
global $wpdb;
$gamesUser = (int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
foreach (['users','callsigns'] as $suffix) {
    $table=$wpdb->prefix.'cm_fido_packet_'.$suffix;
    $schema=$wpdb->get_row("SHOW CREATE TABLE $table",ARRAY_N);
    if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],13))===false) exit(2);
}
$wpdb->insert($wpdb->prefix.'cm_fido_packet_users',['user_id'=>$gamesUser,'callsign'=>'K1ABC','approval_status'=>'approved','updated_at'=>gmdate('Y-m-d H:i:s')]);
$wpdb->insert($table,['user_id'=>$gamesUser,'callsign'=>'K1ABC','callsign_key'=>'K1ABC','claim_status'=>'active','created_at'=>gmdate('Y-m-d H:i:s')]);
$tic='door-1234567890abcdef';
$custom='door-0000000000000001';
$base=['enabled'=>true,'mode'=>'both','driver'=>'stdio','minutes'=>15,'browser_access'=>true,'encoding'=>'UTF8','arguments'=>[]];
$cards=[
    $tic=>['title'=>'Tic-Tac-Toe','program'=>'tic-tac-toe/play.php']+$base,
    'usurper-reborn'=>['title'=>'Usurper Reborn','driver'=>'usurper','program'=>'usurper/game','browser_verified'=>true]+$base,
    $custom=>['title'=>'Space Race','shortname'=>'RACE','program'=>'space/race','browser_verified'=>true,'mode'=>'text']+$base,
    'door-0000000000000002'=>['title'=>'SSH only','program'=>'private/play']+$base,
    'door-0000000000000003'=>['title'=>'Hidden','program'=>'hidden/play','enabled'=>false]+$base,
];
CM_FIDO_Door_Settings::reload(['doors'=>$cards]);
CM_FIDO_Web_Terminal::useWorkerSetting(true);
wp_set_current_user($gamesUser);
$cookie=wp_generate_auth_cookie($gamesUser,time()+180,'logged_in');
$_COOKIE[LOGGED_IN_COOKIE]=$cookie;
try {
    $catalog=games_html([CM_FIDO_Web_Games::class,'render']);
    if (getenv('BBS_GAME_HTML')) { echo $catalog; return; }
    if (getenv('BBS_MENU_HTML')) {
        add_filter('pre_option_cm_fido_files_schema',static fn()=>'5');
        add_filter('pre_option_cm_fido_files_settings',static fn()=>['enabled'=>true]);
        add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1]);
        add_filter('pre_option_cm_fido_packet_mail_config',static fn()=>['chat_enabled'=>true]);
        $pages=[];
        foreach (['home','messaging','mailbox','files','utilities','help','ops','chat'] as $page) {
            $_GET=['bbs_menu'=>$page];
            $pages[$page]=games_html(static fn()=>(new ReflectionMethod(CM_FIDO_Messages::class,'render_bbs_home'))->invoke(null));
        }
        echo json_encode($pages, JSON_THROW_ON_ERROR);
        return;
    }
    $home=games_html(static fn()=>(new ReflectionMethod(CM_FIDO_Messages::class,'render_bbs_home'))->invoke(null));
    games_check(str_contains($home,'>Doors</span>') && !str_contains($home,'>Signal Fleet</span>'),'Home offers Doors');
    $gamesPageId=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Custom test home']);
    $customHome=static fn($value)=>['bbs_home_page'=>$gamesPageId]+(array)$value;
    add_filter('pre_option_'.CM_FIDO_Settings::OPTION_NAME, $customHome);
    try {
        $html=games_html(static fn()=>(new ReflectionMethod(CM_FIDO_Messages::class,'render_bbs_home'))->invoke(null));
        games_check(str_contains($html,'cm-fido-bbs-home-custom') && str_contains($html,'>Doors</span>')
            && !str_contains($html,'>Signal Fleet</span>'),'Custom home offers Doors');
    } finally {
        remove_filter('pre_option_'.CM_FIDO_Settings::OPTION_NAME,$customHome);
        wp_delete_post($gamesPageId,true);
    }
    foreach (['','/%postname%/'] as $structure) {
        $permalinks=static fn()=>$structure;
        add_filter('pre_option_permalink_structure',$permalinks);
        $list=games_html([CM_FIDO_Web_Games::class,'render']);
        games_check(str_contains($list,esc_url(CM_FIDO_Web_Terminal::url())) && str_contains($list,esc_url(CM_FIDO_Fleet_Web::url()))
            && str_contains(CM_FIDO_Web_Games::url(),'games=1'),'Launch targets for '.($structure ?: 'plain URLs'));
        remove_filter('pre_option_permalink_structure',$permalinks);
    }
    games_check(str_contains($catalog,esc_url(CM_FIDO_Fleet_Web::url())) && str_contains($catalog,'Play Signal Fleet'),'Fleet opens its existing lobby');
    games_check(substr_count($catalog,'name="game_door"')===3 && str_contains($catalog,'Play Usurper Reborn')
        && str_contains($catalog,'Play Tic-Tac-Toe') && str_contains($catalog,'Play Space Race'),'Enabled browser games have launch forms');
    games_check(str_contains($catalog,'Telnet or SSH only') && !str_contains($catalog,'Play SSH only')
        && !str_contains($catalog,'private/play') && !str_contains($catalog,'Hidden'),'Unavailable doors and launcher paths stay protected');
    CM_FIDO_Web_Terminal::useWorkerSetting(false);
    $offline=games_html([CM_FIDO_Web_Games::class,'render']);
    games_check(!str_contains($offline,'name="game_door"') && str_contains($offline,'Play Signal Fleet'),'Fleet works independently of Web Terminal');
    CM_FIDO_Web_Terminal::useWorkerSetting(true);
    add_filter('wp_doing_ajax','__return_true');
    add_filter('wp_die_ajax_handler',static fn()=>static function(){ throw new RuntimeException('ajax done'); });
    $issue=static function(string $key): string {
        $_REQUEST=$_POST=['game_door'=>$key,'_game_nonce'=>wp_create_nonce('cm_fido_play_'.$key)];
        if ($key!=='') games_check(CM_FIDO_Web_Terminal::requestedDoor(true)===$key,'Door POST accepted');
        $html=games_html(static fn()=>CM_FIDO_Web_Terminal::render(true,$key));
        preg_match('/data-nonce="([^"]+)"/',$html,$matches);
        $_REQUEST['_ajax_nonce']=$matches[1];
        ob_start();
        try { CM_FIDO_Web_Terminal::issueTicket(); }
        catch (RuntimeException $e) { if ($e->getMessage()!=='ajax done') throw $e; }
        $result=json_decode(ob_get_clean(),true);
        return $result['data']['ticket'];
    };
    foreach (['',$tic,'usurper-reborn',$custom] as $key) {
        $ticket=$issue($key);
        games_check(CM_FIDO_Web_Terminal::useTicket($ticket,$cookie,$door)===$gamesUser && $door===$key,'One-use ticket preserves selection '.$key);
        games_check(CM_FIDO_Web_Terminal::useTicket($ticket,$cookie,$door)===0 && $door==='','Replay refused');
    }
    $ticket=$issue($tic);
    $cards[$tic]['browser_access']=false;
    CM_FIDO_Door_Settings::reload(['doors'=>$cards]);
    games_check(CM_FIDO_Web_Terminal::useTicket($ticket,$cookie,$door)===0,'Revocation before connection blocks launch');
    wp_set_current_user(0);
    games_check(games_html([CM_FIDO_Web_Games::class,'tile'])==='','Guest sees no game launcher');
} finally {
    WP_Session_Tokens::get_instance($gamesUser)->destroy(wp_parse_auth_cookie($cookie,'logged_in')['token']);
}
