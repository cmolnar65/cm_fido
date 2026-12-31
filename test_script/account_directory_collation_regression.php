<?php
declare(strict_types=1);

// Disposable WordPress only. Exercise the actual directory SELECT against isolated fixture tables.
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['SERVER_NAME']=$_SERVER['HTTP_HOST']='localhost';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
global $wpdb;
wp_set_current_user((int)get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0]);
if (!current_user_can('manage_options')) exit(2);
$prefix='directory_test_'.bin2hex(random_bytes(6)).'_';
$tables=[];
$create=static function(string $source,string $columns,string $collation) use ($wpdb,$prefix,&$tables): string {
    $name=$prefix.count($tables);
    // MySQL cannot open a temporary table twice in a UNION.
    if ($wpdb->query("CREATE TABLE `$name` ($columns) COLLATE $collation")===false) throw new RuntimeException($wpdb->last_error);
    $tables["`$source`"]="`$name`";
    return $name;
};
$redirect=null;
try {
    $cards=$create(CM_FIDO_BPQ_Import::users_table(),'id int,wordpress_user_id int,caller_login varchar(32),callsign varchar(32),full_name varchar(128),caller_state varchar(12),approved int,source_flags int','utf8mb4_general_ci');
    $users=$create($wpdb->users,'ID int,user_login varchar(60),display_name varchar(128)','utf8mb4_unicode_ci');
    $profiles=$create($wpdb->prefix.'cm_fido_packet_users','user_id int,callsign varchar(32),requested_callsign varchar(32),approval_status varchar(16),bbs_user int,excluded int','utf8_general_ci');
    $create($wpdb->prefix.'cm_fido_accounts','wp_id int,packet_id int,status varchar(20)','utf8mb4_bin');
    $wpdb->insert($cards,['id'=>1,'caller_login'=>'local','wordpress_user_id'=>1,'full_name'=>'Renée','callsign'=>'K1ABC','caller_state'=>'approved']);
    $wpdb->insert($cards,['id'=>2,'callsign'=>'K2BBS','approved'=>1,'source_flags'=>16]);
    $wpdb->insert($users,['ID'=>1,'user_login'=>'linked','display_name'=>'Linked']);
    $wpdb->insert($users,['ID'=>2,'user_login'=>'webuser','display_name'=>'André']);
    $wpdb->insert($profiles,['user_id'=>2,'callsign'=>'','requested_callsign'=>'K3NEW','approval_status'=>'pending']);
    for ($i=3;$i<=27;$i++) $wpdb->insert($users,['ID'=>$i,'user_login'=>'zz'.$i]);
    $redirect=static fn($sql)=>str_contains($sql,') directory WHERE')?strtr($sql,$tables):$sql;
    add_filter('query',$redirect);
    foreach ([['','users',1,'>local</a>',25],['LINKED','users',1,'Renée',1],['renée','users',1,'K1ABC',1],
              ['k2bbs','users',1,'>K2BBS</a>',1],['André','users',1,'>webuser</a>',1],
              ['','pending',1,'K3NEW',1],['','users',2,'>zz',3]] as [$find,$view,$page,$expected,$count]) {
        $_GET=['view'=>$view,'find'=>$find,'directory'=>$page];
        ob_start();
        CM_FIDO_Accounts::admin();
        $html=ob_get_clean();
        if ($wpdb->last_error || !str_contains($html,$expected) || substr_count($html,'<tr><td>')!==$count) {
            throw new RuntimeException("FAIL $view $find page $page ".$wpdb->last_error);
        }
        echo "PASS mixed collations $view $find page $page\n";
    }
} finally {
    if ($redirect) remove_filter('query',$redirect);
    foreach ($tables as $table) $wpdb->query("DROP TABLE $table");
}
