<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$wpRoot || !is_file($wpRoot . '/wp-load.php')) {
    throw new RuntimeException('Set CM_FIDO_TEST_WP_ROOT to a disposable WordPress installation.');
}
require $wpRoot . '/wp-load.php';
defined('CM_FIDO_BINKP_LIBRARY_ONLY') || define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
require_once dirname(__DIR__) . '/worker/cm-fido-binkp-worker.php';

function nodelist_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

function nodelist_fixture(array $lines, int $day = 51): string
{
    $data = implode("\r\n", $lines) . "\r\n";
    $crc = new ReflectionMethod(CM_FIDO_Nodelist::class, 'crc16_xmodem');
    $crc->setAccessible(true);
    return sprintf("; A Zone Nodelist 2026 -- Day number %03d : %05d\r\n", $day, $crc->invoke(null, $data)) . $data . "\x1a";
}

global $wpdb;
$table = $wpdb->prefix . 'cm_fido_nodelist';
$state_key = CM_FIDO_Nodelist::OPTION_NAME;
$previous_states = [];
foreach ([$state_key, $state_key . '_zone_999', $state_key . '_zone_41023'] as $key) {
    $previous_states[$key] = get_option($key, false);
}
nodelist_check((string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)) === '0',
    'disposable directory starts empty');

$identity = array_replace(CM_FIDO_Settings::defaults(), [
    'primary_aka'=>'1:104/125','additional_akas'=>"999:100/999@fixture\n41023:100/999",
    'isolated_ftn_akas'=>"999:100/999@fixture\n41023:100/999",
]);
$nodes = [
    ['address'=>'999:100/50@fixture','enabled'=>1,'endpoint_host'=>'','binkp_password'=>'fixture'],
    ['address'=>'999:100/101@fixture','enabled'=>1,'endpoint_host'=>'','binkp_password'=>'fixture'],
    ['address'=>'1:104/2','enabled'=>1,'endpoint_host'=>'','binkp_password'=>'fixture'],
];
add_filter('pre_option_' . CM_FIDO_Settings::OPTION_NAME, static function () use (&$identity): array { return $identity; });
add_filter('pre_option_' . CM_FIDO_Settings::NODES_OPTION_NAME, static function () use ($nodes): array { return $nodes; });
add_filter('pre_option_' . CM_FIDO_Settings::ROUTES_OPTION_NAME, static fn (): array => []);
$normal = [
    'Zone,1,FidoNet,City,Sysop,-Unpublished-,300,CM',
    'Host,104,FidoNet_Host,City,Sysop,-Unpublished-,300,CM',
    ',2,Original_Node,City,Sysop,-Unpublished-,300,INA:fido.example.invalid,IBN,CM',
    ',3,ZMH_Node,City,Sysop,-Unpublished-,300,INA:fido.example.invalid,IBN,ZMH',
];
$isolated = [
    'Zone,999,Isolated,City,Sysop,-Unpublished-,300,CM',
    'Host,100,Isolated_Host,City,Sysop,-Unpublished-,300,CM',
    'Hub,50,Isolated_Hub,City,Sysop,-Unpublished-,300,INA:hub.example.invalid,IBN:25000',
    ',101,Isolated_Node,City,Sysop,-Unpublished-,300,INA:node.example.invalid,IBN:25001',
    ',102,Listed_Recipient,City,Sysop,-Unpublished-,300',
    'Down,103,Unavailable,City,Sysop,-Unpublished-,300,INA:down.example.invalid,IBN:25003',
];
$second = [
    'Zone,41023,Other,City,Sysop,-Unpublished-,300,CM',
    'Region,1,Other_Region,City,Sysop,-Unpublished-,300,CM',
    ',2,Other_Node,City,Sysop,-Unpublished-,300,INA:other.example.invalid,IBN:25002',
];
$primary = new ReflectionMethod(CM_FIDO_Nodelist::class, 'update_directory');
$primary->setAccessible(true);
$search = new ReflectionMethod(CM_FIDO_Nodelist::class, 'search_entries');
$search->setAccessible(true);
$download_fixture = nodelist_fixture(array_merge($normal, [
    'Zone,999,Primary_Overlap,City,Sysop,-Unpublished-,300,CM',
    'Host,100,Primary_Host,City,Sysop,-Unpublished-,300,CM',
    ',101,Primary_Node,City,Sysop,-Unpublished-,300,INA:wrong.example.invalid,IBN:25101,CM',
]));
add_filter('pre_http_request', static function ($preempt, $args, $url) use (&$download_fixture) {
    if ($url !== CM_FIDO_Nodelist::SOURCE_URL) {
        throw new RuntimeException('Unexpected network request in nodelist fixture.');
    }
    return ['response'=>['code'=>200], 'body'=>$download_fixture];
}, 10, 3);
try {
    $first = $primary->invoke(null);
    nodelist_check(!is_wp_error($first) && $first['count'] === 7, 'existing FidoNet import path still accepts the distribution list');
    $fido_state = get_option($state_key);
    nodelist_check(CM_FIDO_Nodelist::find_by_address('1:104/2@fidonet')['system_name'] === 'Original_Node',
        'legacy address resolves from the FidoNet directory');
    nodelist_check(CM_FIDO_Nodelist::find_by_address('999:100/101@fixture') === null,
        'an isolated lookup never falls back to overlapping FidoNet records');

    $upload = nodelist_fixture($isolated);
    $zone999 = CM_FIDO_Nodelist::import_zone(999, $upload);
    $zone41023 = CM_FIDO_Nodelist::import_zone(41023, nodelist_fixture($second));
    nodelist_check(!is_wp_error($zone999) && $zone999['count'] === 6 && !is_wp_error($zone41023) && $zone41023['count'] === 3,
        'two isolated zones can store independent directories');
    nodelist_check(get_option($state_key) === $fido_state, 'zone uploads preserve the FidoNet edition and update metadata');
    nodelist_check(!CM_FIDO_Nodelist::import_zone(999, $upload)['changed'], 'identical upload retains the current directory');
    nodelist_check(CM_FIDO_Nodelist::import_zone(41023, $upload)->get_error_code() === 'nodelist_wrong_zone',
        'upload for the wrong zone is rejected');
    nodelist_check(CM_FIDO_Nodelist::import_zone(999, str_replace('Isolated_Node','Edited_Node',$upload))->get_error_code() === 'nodelist_crc_invalid',
        'corrupt upload is rejected before replacing any rows');
    nodelist_check(CM_FIDO_Nodelist::find_by_address('999:100/101@fixture')['system_name'] === 'Isolated_Node'
        && CM_FIDO_Nodelist::find_by_address('999:100/101@fidonet')['system_name'] === 'Isolated_Node'
        && CM_FIDO_Nodelist::find_by_address('41023:1/2@fidonet')['system_name'] === 'Other_Node',
        'numeric zone selects the isolated directory even when the address has a different suffix');
    $saved_identity = CM_FIDO_Settings::sanitize([
        '_card'=>'identity','primary_aka'=>'1:104/125','additional_akas'=>"999:100/999\n41023:100/999",
        'isolated_ftn_akas'=>"999:100/999@FIXTURE\n41023:100/999",
    ]);
    nodelist_check($saved_identity['isolated_ftn_akas'] === "999:100/999@fixture\n41023:100/999"
        && $saved_identity['additional_akas'] === $saved_identity['isolated_ftn_akas'],
        'saving the isolated domain updates the matching additional AKA and preserves an omitted domain');
    $zones = CM_FIDO_FTN_Networks::configured($identity);
    $peer = $nodes[1];
    $link = [$peer['address'] => $peer];
    nodelist_check(CM_FIDO_FTN_Networks::link_aka('999:100/101', $zones) === $peer['address']
        && cm_fido_binkp_match_peers(['999:100/101'], $link, $zones) === $peer
        && cm_fido_binkp_match_peers(['999:100/101@other', '999:100/101.1@fixture'], $link, $zones) === [],
        'link matching infers only omitted domains and still requires the exact domain and numeric address');
    nodelist_check(count($search->invoke(null,'Isolated_Node',999)) === 1
        && $search->invoke(null,'Isolated_Node',0) === []
        && $search->invoke(null,'Isolated_Node',41023) === [], 'node search is scoped to the chosen network');
    nodelist_check(CM_FIDO_BinkP_Client::resolve_endpoint($nodes[1], '999:100/101@fixture') ===
        ['host'=>'node.example.invalid','port'=>25001],
        'configured peer can use exact INA and IBN from its isolated directory');
    nodelist_check(CM_FIDO_BinkP_Client::resolve_endpoint(['endpoint_host'=>'override.example.invalid','endpoint_port'=>25004], '999:100/101@fixture') ===
        ['host'=>'override.example.invalid','port'=>25004], 'saved endpoint remains authoritative');
    nodelist_check(CM_FIDO_BinkP_Client::resolve_endpoint([], '999:100/103@fixture')['host'] === '',
        'inactive isolated node is not an endpoint fallback');
    nodelist_check(CM_FIDO_Messages::resolve_direct_peer('999:100/101@fixture')['next_hop_address'] === '999:100/101@fixture'
        && CM_FIDO_Messages::resolve_direct_peer('999:100/103@fixture') === null,
        'Crash / Direct still requires an enabled exact peer');
    nodelist_check(CM_FIDO_Messages::preview_outbound_route('999:100/102@fixture')['next_hop_address'] === '999:100/50@fixture',
        'isolated netmail can use an enabled same-network hub from its nodelist');
    nodelist_check(CM_FIDO_BinkP_Client::next_contact_time('41023:1/2') === 0,
        'isolated nodelist flags do not infer a FidoNet Zone Mail Hour restriction');
    nodelist_check(!CM_FIDO_BinkP_Client::nodelist_requires_zmh('999:100/101@fidonet')
        && !CM_FIDO_BinkP_Client::nodelist_requires_zmh('1:104/2')
        && CM_FIDO_BinkP_Client::nodelist_requires_zmh('1:104/3'),
        'isolated directory lookups preserve the normal FidoNet Zone Mail Hour policy');

    $refreshed = $isolated;
    $refreshed[3] = str_replace('25001','25006',$refreshed[3]);
    nodelist_check(CM_FIDO_Nodelist::import_zone(999, nodelist_fixture($refreshed, 52))['changed']
        && CM_FIDO_BinkP_Client::resolve_endpoint($nodes[1], '999:100/101@fixture')['port'] === 25006,
        'new edition replaces its own zone');
    $download_fixture = nodelist_fixture(array_merge($normal, [
        'Zone,3,Another_Zone,City,Sysop,-Unpublished-,300,CM',
    ]), 53);
    nodelist_check($primary->invoke(null)['changed']
        && CM_FIDO_Nodelist::find_by_address('999:100/101@fixture')['system_name'] === 'Isolated_Node'
        && CM_FIDO_Nodelist::find_by_address('41023:1/2')['system_name'] === 'Other_Node',
        'refreshing FidoNet preserves both isolated directories');
} finally {
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE directory_zone IN (0,999,41023)', $table));
    foreach ($previous_states as $key => $value) {
        if ($value === false) delete_option($key);
        else update_option($key, $value, false);
    }
}
