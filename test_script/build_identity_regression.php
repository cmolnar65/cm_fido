<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) { exit(2); }
chdir(dirname(__DIR__));
$_SERVER['SERVER_NAME']='localhost';
$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/cm-fido/?mailbox=in';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';

function buildCheck(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException("FAIL: $what");
    echo "PASS: $what\n";
}

$dir = sys_get_temp_dir().'/bbs-build-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
$file = $dir.'/build-info.json';
try {
    buildCheck(CM_FIDO_Build::read($dir) === [], 'Missing metadata is safe');
    $info = ['channel'=>'development','revision'=>'0123456789ab-dirty','id'=>str_repeat('a',64)];
    foreach (['development'=>'dev','release'=>'release','legacy'=>'build'] as $channel=>$label) {
        $info['channel'] = $channel;
        file_put_contents($file,json_encode($info));
        buildCheck(CM_FIDO_Build::label('1.2.3',CM_FIDO_Build::read($dir)) === "1.2.3 $label 0123456789ab-dirty / aaaaaaaaaaaa", $channel);
    }
    $info['revision'] = '<invalid>';
    file_put_contents($file,json_encode($info));
    buildCheck(!CM_FIDO_Build::read($dir),'Malformed revision is ignored');
} finally {
    unlink($file);
    rmdir($dir);
}
$links = apply_filters('plugin_row_meta',[],plugin_basename(CM_FIDO_FILE),[],null);
buildCheck(in_array(esc_html(CM_FIDO_Build::display()),$links,true),'Plugin row identifies the build');
foreach (['admin-navigation.css','admin-navigation.js','leaflet/leaflet.js'] as $name) {
    $filter = str_ends_with($name,'.css') ? 'style_loader_src' : 'script_loader_src';
    $url = CM_FIDO_URL.'assets/'.$name.'?test=1&ver=old';
    $actual = apply_filters($filter,$url,'fixture');
    $build = CM_FIDO_Build::current();
    $key = $build ? $build['revision'].'-'.substr($build['id'],0,16)
        : substr(hash_file('sha256',CM_FIDO_DIR.'assets/'.$name),0,16);
    parse_str(wp_parse_url($actual,PHP_URL_QUERY),$query);
    buildCheck($query['test']==='1' && $query['ver']===CM_FIDO_VERSION.'-'.$key,$name);
}
foreach (['https://example.invalid/assets/admin-navigation.js',CM_FIDO_URL.'assets/../script.js',CM_FIDO_URL.'assets/test.png'] as $other) {
    buildCheck(CM_FIDO_Build::assetUrl($other)===$other,'Unrelated URL unchanged');
}
