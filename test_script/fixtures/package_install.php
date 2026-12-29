<?php
/** Isolated WordPress install/upgrade assertions; invoked by package_install_regression.py. */
if (PHP_SAPI !== 'cli' || !preg_match('/^cmfido_it_[a-f0-9]{12}_$/', $argv[2] ?? '')) {
    exit(2);
}
$stage = $argv[1] ?? '';
if ($stage === 'fresh' || $stage === 'upgrade_before' || $stage === 'cleanup') {
    define('WP_INSTALLING', true);
}
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
require __DIR__ . '/../../wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
add_filter('pre_wp_mail', '__return_true');
global $wpdb;
$plugin = 'anything-goes-bbs/anything-goes-bbs.php';
$table = $wpdb->prefix . 'cm_fido_netmail';
$expected_revision = $argv[3] ?? '';
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
if ($stage === 'cleanup') {
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%'));
    foreach ($tables as $owned_table) {
        $check(str_starts_with($owned_table, $wpdb->prefix), 'Refusing to drop an unrelated table');
        $wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '``', $owned_table) . '`');
    }
    echo "PASS: cleanup\n";
    exit;
}
if ($stage === 'fresh' || $stage === 'upgrade_before') {
    $check(!is_blog_installed(), 'Test prefix already contains WordPress');
    wp_install('Package fixture', 'fixture_admin', 'fixture@example.invalid', false, '', bin2hex(random_bytes(24)));
    wp_set_current_user((int) get_user_by('login', 'fixture_admin')->ID);
    $error = activate_plugin($plugin);
    $check(!is_wp_error($error), 'Plugin activation failed: ' . (is_wp_error($error) ? $error->get_error_message() : ''));
    $check(is_plugin_active($plugin), 'Plugin was not activated');
    if ($stage === 'fresh') {
        $check($expected_revision !== '' && str_contains(CM_FIDO_Build::display(), $expected_revision), 'Installed build identification is wrong');
        $check(!wp_next_scheduled(CM_FIDO_Queue_Schedule::HOOK, ['spool'])
            && !wp_next_scheduled(CM_FIDO_Queue_Schedule::HOOK, ['fbb']), 'Queue schedules must default off');
    }
    $check($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table, 'Netmail table missing');
    $check(get_option('cm_fido_messages_db_version') !== false, 'Schema marker missing');
    if ($stage === 'upgrade_before') {
        update_option('cm_fido_terminal_news', 'Preserve this setting', false);
        $dedupe = hash('sha256', 'package-fixture');
        $check($wpdb->insert($table, [
            'recipient_status'=>'user', 'to_name'=>'SYSOP', 'from_name'=>'N0CALL',
            'subject'=>'Upgrade sample', 'body'=>'Preserved body',
            'msgid'=>'PACKAGE-FIXTURE', 'dedupe_key'=>$dedupe,
            'packet_sha256'=>hash('sha256', 'package-fixture-packet'),
            'packet_source'=>'N0CALL', 'received_at'=>gmdate('Y-m-d H:i:s'),
        ]) !== false, 'Could not create upgrade sample');
    }
} elseif ($stage === 'upgrade_after') {
    $check(is_plugin_active($plugin), 'Upgrade lost plugin activation');
    $check($expected_revision !== '' && str_contains(CM_FIDO_Build::display(), $expected_revision), 'Upgraded build identification is wrong');
    $check(get_option('cm_fido_terminal_news') === 'Preserve this setting', 'Upgrade lost settings');
    $check($wpdb->get_var($wpdb->prepare('SELECT body FROM %i WHERE dedupe_key=%s', $table, hash('sha256', 'package-fixture'))) === 'Preserved body', 'Upgrade lost message or dedupe key');
    delete_option('cm_fido_messages_db_version');
    CM_FIDO_Messages::maybe_install();
    $check(get_option('cm_fido_messages_db_version') !== false, 'Schema verification did not repair marker');
    $check((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE dedupe_key=%s', $table, hash('sha256', 'package-fixture'))) === 1, 'Schema check changed message');
} elseif ($stage === 'reload') {
    $check(is_plugin_active($plugin), 'Plugin not active after reload');
    $check($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table, 'Schema missing after reload');
} else {
    exit(2);
}
echo "PASS: $stage\n";
