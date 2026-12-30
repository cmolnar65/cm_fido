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
$recovery_peer = 'N0FBB-7';
$recovery_spool = ABSPATH . 'fixture-fbb-spool';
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
        $old_session = str_repeat('a', 32);
        $check(mkdir($recovery_spool, 0700) && CM_FIDO_FBB_Recovery_DB::acquireOwner($recovery_peer),
            'Could not create an old AX/IP receiver fixture');
        $check(CM_FIDO_FBB_Recovery_DB::saveCheckpoint($recovery_peer, [
            'peer'=>$recovery_peer, 'phase'=>'fbb', 'pending_queue_ids'=>['old unmatchable input'],
        ], true) && CM_FIDO_FBB_Recovery_DB::beginIntent($recovery_peer, $old_session, 1, []),
            'Could not seed the old AX/IP recovery barriers');
        CM_FIDO_FBB_Recovery_DB::releaseOwner($recovery_peer);
        $intent = hash('sha256', "intent:$recovery_peer:$old_session:1");
        $check(CM_FIDO_FBB_Recovery_DB::resolve($intent, 1, 'do_not_retry', 'Keep the old reply for review.', get_current_user_id()),
            'Could not seed the old do-not-retry flag');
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
    require_once WP_PLUGIN_DIR . '/anything-goes-bbs/worker/cm-fido-axip-worker.php';
    require_once WP_PLUGIN_DIR . '/anything-goes-bbs/worker/class-cm-fido-fbb-retire-receiver.php';
    $events = [];
    CM_FIDO_FBB_Retire_Receiver::recoverConfiguredReceivers([$recovery_peer], $recovery_spool,
        static function (string $id): bool { throw new RuntimeException('Unexpected spool deletion'); },
        static function (array $event) use (&$events): void { $events[] = $event; });
    $check(array_column($events, 'event') === ['packet_fbb_recovery_held_for_review'],
        'The upgraded AX/IP startup did not isolate the old receive hold');
    $check(CM_FIDO_FBB_Recovery_DB::acquireOwner($recovery_peer), 'A fresh AX/IP receiver cannot claim the peer');
    try {
        CM_FIDO_FBB_Recovery_DB::requireCleanStart($recovery_peer);
        $new_session = str_repeat('b', 32);
        $check(CM_FIDO_FBB_Recovery_DB::beginIntent($recovery_peer, $new_session, 1, [])
            && CM_FIDO_FBB_Recovery_DB::finishIntent($recovery_peer, $new_session, 1, true),
            'The old hold still blocks replies from a fresh AX/IP receiver');
        $held = array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($recovery_peer), static fn(array $row): bool =>
            $row['record_type'] === 'intent' && $row['state'] === 'held' && $row['resolution'] === 'do_not_retry');
        $check(count($held) === 1, 'Upgrade lost the old reply and sysop decision');
    } finally {
        CM_FIDO_FBB_Recovery_DB::releaseOwner($recovery_peer);
    }
} elseif ($stage === 'fleet_lobby') {
    wp_set_current_user((int) get_user_by('login', 'fixture_admin')->ID);
    set_query_var('cm_fido_route', 'fleet');
    CM_FIDO_Fleet_Web::render();
} elseif ($stage === 'reload') {
    $check(is_plugin_active($plugin), 'Plugin not active after reload');
    $root = WP_PLUGIN_DIR . '/anything-goes-bbs/';
    $door = $root . 'doors/signal-fleet/';
    foreach ([CM_FIDO_Fleet::class, CM_FIDO_Fleet_Commands::class, CM_FIDO_Fleet_Web::class] as $class) {
        $file = (new ReflectionClass($class))->getFileName();
        $check(dirname($file) === rtrim($door, '/'), "Wrong installed path for $class");
        $check(!file_exists($root . 'includes/' . basename($file)), "Duplicate installed class $class");
    }
    $check(is_readable($door . 'cm-fido-fleet.css') && !file_exists($root . 'assets/cm-fido-fleet.css'),
        'Signal Fleet stylesheet missing or duplicated');
    $check(has_action('template_redirect', [CM_FIDO_Fleet_Web::class, 'render']) !== false,
        'Signal Fleet web route not registered');
    $check($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table, 'Schema missing after reload');
} else {
    exit(2);
}
echo "PASS: $stage\n";
