<?php
declare(strict_types=1);
// Disposable WordPress only. Temporary tables shadow the lab's file catalog for this connection.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';
global $wpdb;
function directory_check(bool $ok, string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException($label . ' ' . $wpdb->last_error);
    echo "PASS: $label\n";
}
wp_set_current_user((int) get_users(["role"=>"administrator","fields"=>"ID","number"=>1])[0]);
CM_FIDO_Files::install();
wp_set_current_user(0);
$areas = $wpdb->prefix . 'cm_fido_file_areas';
$files = $wpdb->prefix . 'cm_fido_file_entries';
foreach ([$areas, $files] as $table) {
    $ddl = $wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N);
    directory_check($ddl && false !== $wpdb->query('CREATE TEMPORARY TABLE ' . substr($ddl[1], 13)), 'Temporary ' . $table);
}
foreach (['Utilities', 'Documents', 'Drop box', 'Hidden', 'Empty'] as $index => $name) {
    $id = $index + 1;
    $wpdb->insert($areas, ['id'=>$id, 'name'=>$name, 'description'=>'Area & notes', 'can_list'=>(int) !in_array($id,[3,4]),
        'can_upload'=>(int) in_array($id,[1,3]), 'can_download'=>(int) ($id === 1)]);
}
foreach (range(1,30) as $i) {
    $wpdb->insert($files, ['id'=>$i, 'area_id'=>$i === 30 ? 1 : max(1,$i-25), 'filename'=>sprintf('Tool%02d.tar',$i),
        'description'=>'Radio & tools', 'directory'=>'', 'object_key'=>hash('sha256',(string)$i), 'byte_count'=>1024,
        'caller_key'=>'tic:test', 'status'=>$i === 30 ? 'pending' : 'published',
        'submitted_at'=>'2026-01-01 00:00:00', 'reviewed_at'=>sprintf('2026-01-%02d 12:00:00',$i === 2 ? 1 : ($i % 30)+1)]);
    if ($wpdb->last_error) throw new RuntimeException($wpdb->last_error);
}
function directory_view(int $id, array $query = [], bool $verified = true): string {
    $_GET = ['caller_files'=>'1','area'=>(string)$id] + $query;
    $area = new ReflectionMethod(CM_FIDO_Files::class, 'area');
    $render = new ReflectionMethod(CM_FIDO_Files::class, 'file_browser');
    if (PHP_VERSION_ID < 80100) { $area->setAccessible(true); $render->setAccessible(true); }
    ob_start();
    $render->invoke(null, $id, $id ? $area->invoke(null,$id) : null, ['key'=>'tic:test','verified'=>$verified],
        ['since'=>'2026-01-26 00:00:00','through'=>'2026-02-01 00:00:00'], '');
    return ob_get_clean();
}
$root = directory_view(0);
directory_check(str_contains($root,'26 files') && str_contains($root,'0 files') && str_contains($root,'Upload only')
    && !preg_match('/Hidden|Tool01|<table|file-search/', $root), 'Folders and visible counts only');
directory_check(!str_contains(directory_view(0,[],false),'Drop box') && !str_contains(directory_view(4),'Hidden'), 'Permissions');
directory_check(str_contains(directory_view(3),'caller_file') && !str_contains(directory_view(3),'<table'), 'Upload only');
directory_check(str_contains(directory_view(5),'This folder is empty.'), 'Empty folder');
directory_check(!str_contains(directory_view(2),'get_file'), 'Listing without download');
$folder = directory_view(1);
directory_check(str_contains($folder,'File Directory') && str_contains($folder,'Browse archive') && !preg_match('/Tool27|file-areas/', $folder), 'Folder navigation');
foreach (['name_asc'=>1,'name_desc'=>26,'date_asc'=>2,'date_desc'=>26,'invalid'=>26] as $sort=>$first) {
    $html = directory_view(1,['file_sort'=>$sort,'file_search'=>'Radio & tools','file_since'=>'2026-01-01']);
    preg_match_all('/<strong>Tool(\d+)\.tar/', $html,$matches);
    directory_check(count($matches[1]) === 25 && (int)$matches[1][0] === $first && str_contains($html,'file_page=2')
        && str_contains($html,'Radio%20%26%20tools'), 'Filtered first page ' . $sort);
}
directory_check(str_contains(directory_view(1,['file_sort'=>'name_asc','file_page'=>'2']),'Tool26'), 'Sort before pagination');
directory_check(str_contains(directory_view(0,['file_list'=>'1']),'Tool27'), 'Global search');
$new = directory_view(0,['file_new'=>'1']);
directory_check(str_contains($new,'Tool25') && !preg_match('/Tool24|Tool28|Tool29|Tool30/', $new), 'New files window and permissions');
directory_check(str_contains(directory_view(0,['my_submissions'=>'1']),'Tool30'), 'Private submissions');
