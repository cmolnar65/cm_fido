<?php
declare(strict_types=1);

define('WP_ADMIN', true);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

function quarantine_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 0));
quarantine_check(current_user_can('manage_options'), 'Disposable administrator available');
$menu = $submenu = $admin_page_hooks = $_registered_pages = $_parent_pages = [];
$pagenow = 'admin.php';
do_action('admin_menu', '');
foreach (['cm-fido-packet-quarantine', 'cm-fido-fbb-recovery'] as $slug) {
    quarantine_check(($_parent_pages[$slug] ?? '') === CM_FIDO_Settings::PAGE_SLUG &&
        !in_array($slug, array_column($submenu['tools.php'] ?? [], 2), true), "$slug under BBS only");
}
quarantine_check(!isset($_parent_pages['cm-fido-axip-spool']), 'No duplicate spool page');
$pagenow = 'tools.php';
add_filter('wp_redirect', static function (string $url): void {
    throw new RuntimeException($url, 302);
});
foreach ([
    [['page'=>'cm-fido-axip-spool','paged'=>'3','archived'=>'1'],
        ['page'=>'cm-fido-packet-quarantine','cm_fido_axip_page'=>'3','archived'=>'1']],
    [['page'=>'cm-fido-fbb-recovery','peer'=>'KO4YAW-15','pending'=>'1','paged'=>'2'],
        ['page'=>'cm-fido-fbb-recovery','peer'=>'KO4YAW-15','pending'=>'1','paged'=>'2']],
] as [$old, $expected]) {
    $_GET = $old + ['unexpected'=>'ignore'];
    try {
        CM_FIDO_FBB_Recovery_Admin::menu();
        throw new RuntimeException('Missing redirect');
    } catch (RuntimeException $redirect) {
        $url = $redirect->getMessage();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $args);
        quarantine_check($redirect->getCode() === 302 && str_ends_with(parse_url($url, PHP_URL_PATH), '/admin.php')
            && $args == $expected, 'Preserve bookmark for '.$old['page']);
    }
}

$pagenow = 'admin.php';
$root = sys_get_temp_dir().'/quarantine-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir("$root/.quarantine", 0700);
$render = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'render_inbound_packet_section');
$cleanup = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'cleanup_safe_axip_spool_records');
if (PHP_VERSION_ID < 80100) {
    $render->setAccessible(true);
    $cleanup->setAccessible(true);
}
$view = static function (array $args) use ($render, $root): string {
    $_GET = $args;
    ob_start();
    $render->invoke(null, $root);
    return ob_get_clean();
};
try {
    $peer = fbb_test_peer(15);
    $raw = cm_fido_ax25_encode_address('K0ABC-7', false, true).cm_fido_ax25_encode_address($peer, true)."\x2f";
    $frame = cm_fido_ax25_inspect_frame($raw);
    unset($frame['frame']);
    $record = json_encode($frame + ['peer_callsign'=>$peer, 'frame_base64'=>base64_encode($raw),
        'received_at'=>gmdate('c', time()-90000)], JSON_THROW_ON_ERROR);
    for ($i=1; $i<=51; ++$i) {
        $id = sprintf('20250101000000-%016x', $i);
        file_put_contents("$root/$id.json", $record);
    }
    file_put_contents("$root/.quarantine/$id.json", $record);
    $html = $view(['paged'=>2]);
    quarantine_check(str_contains($html, 'Bulk spool actions') && str_contains($html, 'Bulk archive')
        && str_contains($html, 'Delete from archive') && str_contains($html, 'Reprocess verified messages')
        && str_contains($html, 'cm_fido_axip_page=2') && substr_count($html, 'Decode Packet') === 50
        && !str_contains($html, 'tools.php?'), 'Pending controls and independent spool pagination');
    $html = $view(['cm_fido_axip_page'=>2, 'decode_axip'=>$id]);
    quarantine_check(substr_count($html, 'Decode Packet') === 1 && str_contains($html, 'Decoded AX/IP packet')
        && str_contains($html, $peer), 'Decode and review second page');
    $html = $view(['archived'=>1, 'decode_axip'=>$id]);
    quarantine_check(str_contains($html, 'Bulk restore') && str_contains($html, 'Decoded AX/IP packet'),
        'Archive restore and packet decoding');
    file_put_contents("$root/old.tmp", 'test');
    touch("$root/old.tmp", time()-7200);
    $worker = CM_FIDO_AXIP_Inventory::lock($root, true);
    quarantine_check($cleanup->invoke(null, $root)['error'] !== '' && is_file("$root/old.tmp"),
        'Cleanup refused while worker holds spool');
    fclose($worker);
    quarantine_check($cleanup->invoke(null, $root)['removed'] === 1 && !is_file("$root/old.tmp")
        && count(glob("$root/*.json")) === 51 && is_file("$root/.quarantine/$id.json"),
        'Cleanup preserves pending and archived frames');
} finally {
    foreach (array_merge(glob("$root/.quarantine/*"), glob("$root/*")) as $file) unlink($file);
    rmdir("$root/.quarantine");
    rmdir($root);
}
