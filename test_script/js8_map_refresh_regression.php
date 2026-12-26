<?php
declare(strict_types=1);
// Run with the same disposable WordPress root as the FBB database tests.
if (PHP_SAPI !== 'cli') { exit(1); }
$root = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "Set CM_FIDO_TEST_WP_ROOT to a disposable local WordPress installation.\n");
    exit(2);
}
define('CM_FIDO_JS8_STATE_DIR', sys_get_temp_dir() . '/js8-map-' . bin2hex(random_bytes(8)));
require $root . '/wp-load.php';
wp_set_current_user(1);
add_filter('pre_option_' . CM_FIDO_KISS_Port_Settings::OPTION_NAME, static fn() => [
    7=>['driver'=>'js8', 'portnum'=>7, 'enabled'=>1, 'listen_only'=>1, 'host'=>'127.0.0.1','tcpport'=>2442,'channel'=>0]]);
function fragment(array $versions): string {
    ob_start();
    CM_FIDO_JS8_Received::render($versions);
    return ob_get_clean();
}
function check_map(bool $ok, string $name): void {
    if (!$ok) { throw new RuntimeException($name); }
    echo "PASS: $name\n";
}
mkdir(CM_FIDO_JS8_STATE_DIR, 0700);
$path = CM_FIDO_JS8_Received::path(7);
$activity = CM_FIDO_JS8_Received::activityPath(7);
try {
    $row = ['time'=>time(), 'call'=>'XX9XXX', 'grid'=>'DM79', 'to'=>'', 'dial'=>7078000];
    file_put_contents($path, json_encode([$row]));
    $html = fragment([]);
    check_map(!str_contains($html, '<main') && preg_match('/data-version="([a-f0-9]+)"[^>]*data-key="([^"]+)"/', $html, $match) === 1, 'live fragment has versioned station without page layout');
    $versions = [$match[2]=>$match[1]];
    $same = fragment($versions);
    check_map(str_contains($same, '<template data-js8-card=') && strlen($same) < strlen($html), 'unchanged station omitted');
    file_put_contents($activity, json_encode([['text'=>'CHANGED ACTIVITY'] + $row]));
    check_map(str_contains(fragment($versions), 'CHANGED ACTIVITY'), 'new activity invalidates station');
    file_put_contents($path, '[]');
    file_put_contents($activity, '[]');
    check_map(!str_contains(fragment($versions), 'XX9XXX'), 'removed station disappears');
} finally {
    foreach ([$activity, $path] as $file) { if (is_file($file)) { unlink($file); } }
    rmdir(CM_FIDO_JS8_STATE_DIR);
}
