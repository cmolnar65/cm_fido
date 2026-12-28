<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) {
    exit(2);
}

$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'fixture.invalid';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/anythinggoes/packet/bbs-directory/';
parse_str($argv[1] ?? '', $_GET);

require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';
add_filter('pre_option_home', static fn() => 'https://fixture.invalid');
add_filter('pre_option_' . CM_FIDO_Settings::OPTION_NAME, static fn() => [
    'enable_packet_mail' => 1,
    'bbs_url_slug' => 'anythinggoes',
]);
add_filter('pre_option_cm_fido_bbs_directory_initialized', '__return_true');
wp_set_current_user((int) (get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1])[0] ?? 0));

if (!CM_FIDO_BBS_Directory::install() || !is_user_logged_in()) {
    throw new RuntimeException('The disposable WordPress site could not prepare the directory.');
}

global $wpdb;
$table = CM_FIDO_BBS_Directory::table();
$definition = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N)[1];
if ($wpdb->query(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition)) === false) {
    throw new RuntimeException($wpdb->last_error);
}

$rows = [
    'ARGENTINA|LU1DBQ' => [
        'LU1DBQ LU1DBQ.#MOR.BA.ARG.SOAM bbs.example.test 6300 2-6L moron',
        str_repeat('longhost', 7) . '.example.test 8010 5 el palomar',
    ],
];
for ($index = 1; $index <= 50; $index++) {
    $call = sprintf('K1A%02d', $index);
    $rows['UNITED STATES OF AMERICA|' . $call] = [$call . ' Mid-Atlantic'];
}
$rows['UNITED STATES OF AMERICA|K1ZZZ-7'] = ['K1ZZZ-7 Mountain West'];

if ($wpdb->insert($table, [
    'source_id' => 1,
    'bid' => 'FIXTURE_F1OYP',
    'edition' => 202612,
    'snapshot' => wp_json_encode($rows),
    'state' => 'seeded',
]) !== 1) {
    throw new RuntimeException($wpdb->last_error);
}

set_query_var('cm_fido_route', 'packet-bbs-directory');
CM_FIDO_Messages::dispatch_route();
