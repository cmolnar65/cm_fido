<?php
declare(strict_types=1);

// Disposable WordPress with a local database only. Never contact a station or URL.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
if (!class_exists('ZipArchive')) throw new RuntimeException('The nodelist archive fixtures require PHP ZIP.');
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/template.php';
global $wpdb;
function source_assert(bool $ok, string $message): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException($message.' '.$wpdb->last_error);
    echo "PASS: $message\n";
}
function nl_call(string $method, ...$args) {
    $ref = new ReflectionMethod(CM_FIDO_Nodelist::class, $method);
    if (PHP_VERSION_ID < 80100) $ref->setAccessible(true);
    return $ref->invoke(null, ...$args);
}
function nl_body(int $zone, int $day, int $year=2024, string $name='Member'): string {
    $rows = "Zone,$zone,Network,Here,Sysop,-Unpublished-,300,CM\r\nHost,100,Host,Here,Sysop,-Unpublished-,300,CM\r\n,10,$name,Here,Sysop,-Unpublished-,300,CM\r\n";
    if ($zone === 1) $rows .= "Zone,2,Network,Here,Sysop,-Unpublished-,300,CM\r\n";
    return ";A Network $year -- Day number $day : ".nl_call('crc16_xmodem',$rows)."\r\n".$rows."\x1a";
}
function nl_zip(array $entries): string {
    $tmp = tmpfile();
    $name = stream_get_meta_data($tmp)['uri'];
    $zip = new ZipArchive();
    $zip->open($name, ZipArchive::OVERWRITE);
    foreach ($entries as $member=>$text) $zip->addFromString($member,$text);
    $zip->close();
    $body = file_get_contents($name);
    fclose($tmp);
    return $body;
}
function nl_deliver(string $peer, string $tag, int $area, string $name, string $data, bool $reverse=false, string $pw='fixture'): array {
    global $directory;
    $policy = ['peer'=>$peer,'link'=>'binkp-'.substr(hash('sha256',$peer),0,24),'from'=>[$peer],
        'to'=>['1:104/125'],'areas'=>[$tag=>$area],'password'=>'fixture','domain'=>explode('@',$peer)[1]];
    $tic = "Area $tag\r\nOrigin $peer\r\nFrom $peer\r\nFile $name\r\nCrc ".hash('crc32b',$data)."\r\nSize ".strlen($data)."\r\nPath $peer 1\r\nSeenby $peer\r\nPw $pw\r\n";
    $path = $directory.'/test';
    $parts = ['test.tic'=>$tic,$name=>$data];
    foreach ($reverse ? array_reverse($parts) : $parts as $wire=>$bytes) {
        file_put_contents($path,$bytes);
        clearstatcache();
        $receipt = CM_FIDO_TIC::stage($policy,$wire,$path);
    }
    return $receipt;
}
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
CM_FIDO_Files::install();
$directory = sys_get_temp_dir().'/nl-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
$nodes = $wpdb->prefix.'cm_fido_nodelist';
$files = $wpdb->prefix.'cm_fido_file_entries';
$areas = $wpdb->prefix.'cm_fido_file_areas';
foreach ([$nodes,$areas,$files] as $table) {
    $schema = $wpdb->get_row("SHOW CREATE TABLE $table",ARRAY_N);
    source_assert($schema && false !== $wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],13)),'Temporary '.$table);
}
foreach ([1=>'NODELIST',2=>'HEALTH',3=>'DIFFZIP'] as $id=>$tag) {
    $wpdb->insert($areas,['id'=>$id,'name'=>$tag,'description'=>'Fixture','can_list'=>1,'can_download'=>1]);
}
$peer = '1:154/10@fidonet';
$health = '999:300/2@health';
$settings = ['primary_aka'=>'1:104/125','isolated_ftn_akas'=>'999:300/3@health'] + CM_FIDO_Settings::defaults();
add_filter('pre_option_cm_fido_settings',static fn()=>$settings);
add_filter('pre_option_cm_fido_nodes',static fn()=>array_map(static fn($address)=>['enabled'=>1,'address'=>$address,'binkp_password'=>'fixture'],[$peer,$health]));
add_filter('pre_option_cm_fido_files_settings',static fn()=>['enabled'=>true,'directory'=>$directory]);
$feeds = [CM_FIDO_Files::feed_key($peer)=>['enabled'=>true,'areas'=>['NODELIST'=>1,'DIFFZIP'=>3]],
    CM_FIDO_Files::feed_key($health)=>['enabled'=>true,'areas'=>['HEALTH'=>2]]];
add_filter('pre_option_cm_fido_file_echo_feeds',static function() use (&$feeds){ return $feeds; });
$requests = 0;
add_filter("http_request_host_is_external", static fn($ok,$host)=>$host==="192.0.2.8",10,2);
add_filter('pre_http_request',static function($pre,$args,$url) use (&$requests){
    if ($url !== 'https://192.0.2.8/list') throw new RuntimeException('Unexpected HTTP request');
    ++$requests;
    return ['response'=>['code'=>200],'body'=>nl_body(999,2,2025)];
},10,3);
$main = CM_FIDO_Nodelist::OPTION_NAME;
$other = $main.'_zone_999';
$saved = [];
foreach (['cron',CM_FIDO_Nodelist::SOURCES,$main,$other,$main.'_history',$other.'_history'] as $key) {
    $saved[$key] = get_option($key,false);
}
try {
    foreach (array_keys($saved) as $key) if ($key !== 'cron') delete_option($key);
    source_assert(nl_call('source',0)['mode']==='legacy' && nl_call('source',999)['mode']==='manual','Preserve FidoNet schedule and isolated opt-in defaults');
    $input = ['mode'=>'tic','feed'=>CM_FIDO_Files::feed_key($peer).'|NODELIST|1','pattern'=>'NODELIST.Z??'];
    $isolated = ['mode'=>'tic','feed'=>CM_FIDO_Files::feed_key($health).'|HEALTH|2','pattern'=>'HEALTH.???'];
    source_assert(is_wp_error(nl_call('save_source',999,$input)), 'Wrong peer or network blocked');
    source_assert(!in_array('DIFFZIP',array_keys(nl_call('feeds',0)),true) && count(nl_call('feeds',0))===1,'Exclude differential feeds');
    nl_deliver($peer,'NODELIST',1,'nodelist.z51',nl_zip(['NODELIST.351'=>nl_body(1,351)]));
    source_assert(!get_option($main),'No automatic import before opt-in');
    source_assert(nl_call('save_source',0,$input)===true,'Enable explicit source');
    $prior = (int) $wpdb->get_var("SELECT id FROM $files WHERE filename='nodelist.z51'");
    source_assert(nl_call('process_tic',0,$prior,true)['changed'],'Reprocess a file received before configuration');
    $wpdb->insert($files,['filename'=>'nodelist.z50','area_id'=>1,'status'=>'published','caller_key'=>'wp:1','description'=>'Untrusted','directory'=>$directory,'object_key'=>hash('sha256','untrusted'),'byte_count'=>1,'submitted_at'=>gmdate('Y-m-d H:i:s')]);
    source_assert(is_wp_error(nl_call('process_tic',0,(int)$wpdb->insert_id,true)),'Ordinary uploads are never eligible');
    $body = nl_body(1,352);
    $payload = nl_zip(['NODELIST.352'=>$body]);
    nl_deliver($peer,'NODELIST',1,'nodelist.z52',$payload,true);
    $file = $wpdb->get_row("SELECT * FROM $files WHERE filename='nodelist.z52'",ARRAY_A);
    $id = (int) $file['id'];
    source_assert($file['status']==='pending' && !$file['forward_pending'] && !CM_FIDO_Files::file_details($id),'Pending delivery stays private');
    source_assert(str_starts_with(get_option($main)['edition'] ?? '','2024-352') && $wpdb->get_var("SELECT COUNT(*) FROM $nodes WHERE zone=2")==1,'ZIP day 352 imported with all FidoNet zones before publication');
    source_assert(!nl_call('process_tic',0,$id,false)['changed'],'Duplicate delivery is a no-op');
    $wpdb->query("DELETE FROM $nodes WHERE zone=2");
    $redirect = static function() { throw new RuntimeException('Intercepted redirect'); };
    add_filter('wp_redirect',$redirect);
    $_POST = $_REQUEST = ['operation'=>'reprocess','zone'=>'0','delivery'=>(string)$id,'_wpnonce'=>wp_create_nonce('cm_fido_nodelist_source')];
    try {
        do_action('admin_post_cm_fido_nodelist_source');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Intercepted redirect') throw $error;
    } finally {
        remove_filter('wp_redirect',$redirect);
        $_POST = $_REQUEST = [];
        delete_transient(CM_FIDO_Nodelist::NOTICE_KEY.get_current_user_id());
    }
    source_assert($wpdb->get_var("SELECT COUNT(*) FROM $nodes WHERE zone=2")==1,'Administrator reprocess action repairs matching edition');
    source_assert($file===$wpdb->get_row("SELECT * FROM $files WHERE id=$id",ARRAY_A),'Reprocess preserves moderation and relay state');
    source_assert(is_wp_error(nl_call('import_source',0,nl_zip(['../NODELIST.352'=>$body]),'test')),'Unsafe member rejected');
    source_assert(is_wp_error(nl_call('import_source',0,nl_zip(['A'=>$body,'B'=>$body]),'test')),'Ambiguous archive rejected');
    source_assert(is_wp_error(nl_call('import_source',0,nl_zip(['A'=>str_repeat('X',2097152)]),'test')),'Expanded size bounded');
    source_assert(is_wp_error(nl_call('import_source',0,$payload,'test',false,'nodelist.z51')),'Filename day checked');
    source_assert(is_wp_error(nl_call('import_source',0,nl_body(1,352,2024,'Conflict'),'test')),'Same-day conflict rejected');
    source_assert(nl_call('save_source',999,$isolated)===true,'Separate isolated feed');
    nl_deliver($health,'HEALTH',2,'health.354',nl_body(999,354),false,'wrong');
    source_assert(!get_option($other),'Invalid TIC password cannot update');
    nl_deliver($health,'HEALTH',2,'health.355',nl_body(1,355));
    source_assert(!get_option($other),'Wrong zone rejected');
    nl_deliver($health,'HEALTH',2,'health.356',str_replace('Member','Bad',nl_body(999,356)));
    source_assert(!get_option($other),'Bad list CRC rejected');
    nl_deliver($health,'HEALTH',2,'health.357',nl_body(999,357));
    source_assert(str_starts_with(get_option($other)['edition'] ?? '','2024-357'),'Isolated text list imported with TIC first');
    $before = get_option($other);
    $block = static function($query) use ($wpdb,$other) {
        return str_starts_with($query, "INSERT INTO `$wpdb->options`") && str_contains($query, $other . "'")
            ? "SELECT * FROM deliberately_missing_fixture_table" : $query;
    };
    $hide = $wpdb->suppress_errors(true);
    add_filter('query',$block);
    try {
        $failed = nl_call('import_source',999,nl_body(999,358,2024,'Changed'),'test');
    } finally {
        remove_filter('query',$block);
        $wpdb->suppress_errors($hide);
    }
    source_assert(is_wp_error($failed) && get_option($other)===$before && $wpdb->get_var("SELECT system_name FROM $nodes WHERE directory_zone=999 AND node=10")==='Member','Metadata failure rolls back directory entries');
    $wpdb->update($files,['status'=>'rejected'],['id'=>$id]);
    source_assert(nl_call('process_tic',0,$id,true)['changed'] && !CM_FIDO_Files::file_details($id),'Retained rejected file remains private on rebuild');
    $wpdb->update($files,['status'=>'published'],['id'=>$id]);
    source_assert(nl_call('process_tic',0,$id,true)['changed'],'Published file can also be reprocessed');
    $feeds[CM_FIDO_Files::feed_key($peer)]['enabled']=false;
    source_assert(is_wp_error(nl_call('process_tic',0,$id,true)),'Revoked feed rejected');
    $feeds[CM_FIDO_Files::feed_key($peer)]['enabled']=true;
    source_assert(nl_call('import_source',0,nl_body(1,1,2025,'Fresh'),'test')['changed'],'Year rollover');
    source_assert(nl_call('process_tic',0,$id,true)->get_error_code()==='older','Reprocess cannot roll back an edition');
    file_put_contents($directory.'/'.$file['object_key'],'tampered');
    source_assert(nl_call('process_tic',0,$id,true)->get_error_code()==='source_integrity','Recheck private payload');
    $isolated['mode']='fallback';
    $isolated['frequency']='weekly';
    $isolated['url']='https://192.0.2.8/list';
    source_assert(nl_call('save_source',999,$isolated)===true && wp_get_schedule(CM_FIDO_Nodelist::SOURCE_HOOK,[999])==='weekly','Independent weekly fallback');
    CM_FIDO_Nodelist::scheduled_source(999);
    source_assert($requests===1 && str_starts_with(get_option($other)['edition'],'2025-002') && str_starts_with(get_option($main)['edition'],'2025-001'),'Mock fallback preserves primary');
    $recent = get_option($other);
    $recent['edition'] = gmdate('Y').'-'.sprintf('%03d',(int)gmdate('z')+1).'-00000';
    update_option($other,$recent,false);
    CM_FIDO_Nodelist::scheduled_source(999);
    source_assert($requests===1,'Recent edition suppresses URL fallback');
    ob_start();
    CM_FIDO_Nodelist::render_admin_panel();
    $html = ob_get_clean();
    source_assert(str_contains($html,'Reprocess') && str_contains($html,'nodelist.z52') && str_contains($html,'View history'),'Admin lists retained delivery and history');
    source_assert(nl_call('save_source',999,['mode'=>'manual'])===true && !wp_next_scheduled(CM_FIDO_Nodelist::SOURCE_HOOK,[999]),'Manual mode cancels only its network schedule');
    source_assert(nl_call('save_source',999,['mode'=>'url','url'=>'http://127.0.0.1/list']) instanceof WP_Error,'Block local URL');
    source_assert(nl_call('save_source',0,['mode'=>'legacy'])===true && nl_call('source',0)['mode']==='legacy','Restore original FidoNet schedule setting');
} finally {
    foreach ($saved as $key=>$value) {
        if ($value===false) delete_option($key); else update_option($key,$value);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}
