<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$wpRoot || !is_file($wpRoot . '/wp-load.php')) {
    throw new RuntimeException('Set CM_FIDO_TEST_WP_ROOT to a disposable WordPress installation.');
}
require $wpRoot . '/wp-load.php';

function node_credentials_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

final class Node_Credentials_Redirect extends RuntimeException {}

function node_credentials_submit(array $rows): void
{
    $_POST['nodes'] = wp_slash($rows);
    $_REQUEST['_wpnonce'] = wp_create_nonce('cm_fido_save_nodes');
    try {
        CM_FIDO_Settings::save_nodes();
    } catch (Node_Credentials_Redirect $redirect) {
        node_credentials_check(str_contains($redirect->getMessage(), 'card=node-credentials'),
            'credential save returns to the remote-node editor');
    }
}

$admin = (int) (get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0] ?? 0);
node_credentials_check($admin > 0, 'disposable WordPress administrator');
wp_set_current_user($admin);
add_filter('wp_redirect', static function (string $location): string {
    throw new Node_Credentials_Redirect($location);
});

$settings_key = CM_FIDO_Settings::OPTION_NAME;
$nodes_key = CM_FIDO_Settings::NODES_OPTION_NAME;
$original_settings = get_option($settings_key);
$original_nodes = get_option($nodes_key);
$local_akas = "999:300/3@health\n41023:100/3@fixture";
$health = ['address'=>'999:300/2@health', 'enabled'=>true, 'binkp_password'=>'health-session',
    'packet_password'=>'HEALTH', 'areafix_password'=>'health-areafix'];
$same_number = ['address'=>'999:300/2@fidonet', 'enabled'=>true, 'binkp_password'=>'separate-session'];
$legacy_bare = ['address'=>'41023:100/2', 'enabled'=>true, 'binkp_password'=>'legacy-session'];
$submitted = [
    ['address'=>'999:300/2', 'enabled'=>'1'],
    ['address'=>'999:300/2@fidonet', 'enabled'=>'1'],
    ['address'=>'41023:100/2@fixture', 'enabled'=>'1'],
    ['address'=>'41023:100/4', 'enabled'=>'1', 'binkp_password'=>'new-isolated-session'],
    ['address'=>'1:154/10', 'enabled'=>'1', 'binkp_password'=>'ordinary-session'],
];
try {
    update_option($settings_key, array_replace((array) $original_settings, [
        'primary_aka'=>'1:104/125', 'additional_akas'=>$local_akas, 'isolated_ftn_akas'=>$local_akas,
    ]));
    update_option($nodes_key, [$health, $same_number, $legacy_bare], false);
    node_credentials_submit($submitted);
    $saved = get_option($nodes_key, []);
    $saved_health = $saved[$health['address']] ?? [];
    node_credentials_check(array_intersect_key($saved_health, $health) == $health,
        'saving a bare address preserves all of its existing credentials');
    node_credentials_check(($saved[$same_number['address']]['binkp_password'] ?? '') === $same_number['binkp_password'],
        'an explicitly qualified peer with the same numeric address keeps its own credentials');
    node_credentials_check(($saved['41023:100/2@fixture']['binkp_password'] ?? '') === $legacy_bare['binkp_password'],
        'a previously stored bare peer keeps its credentials when qualified');
    node_credentials_check(($saved['41023:100/4@fixture']['binkp_password'] ?? '') === 'new-isolated-session',
        'a new bare peer uses the domain of its own isolated zone');
    node_credentials_check(($saved['1:154/10@fidonet']['binkp_password'] ?? '') === 'ordinary-session',
        'an ordinary bare peer defaults to fidonet');

    $submitted[0]['binkp_password'] = 'uncommitted-change';
    $submitted[] = ['address'=>'999:300/2@HEALTH', 'enabled'=>'1'];
    node_credentials_submit($submitted);
    node_credentials_check(get_option($nodes_key, []) === $saved, 'duplicate bare and qualified peers leave saved credentials intact');
} finally {
    foreach ([$settings_key=>$original_settings, $nodes_key=>$original_nodes] as $key => $value) {
        if ($value === false) {
            delete_option($key);
        } else {
            update_option($key, $value);
        }
    }
    delete_transient('cm_fido_nodes_notice_' . $admin);
}
