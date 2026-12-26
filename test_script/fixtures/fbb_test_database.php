<?php
declare(strict_types=1);

// Native helpers must share a disposable WordPress database across processes.
if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = getenv('CM_FIDO_TEST_WP_ROOT');
if (!$wpRoot || !is_file($wpRoot . '/wp-load.php')) {
    fwrite(STDERR, "Set CM_FIDO_TEST_WP_ROOT to a disposable local WordPress installation.\n");
    exit(2);
}
require_once $wpRoot . '/wp-load.php';
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-recovery-db.php';
if (!CM_FIDO_FBB_Recovery_DB::install()) throw new RuntimeException('Recovery schema unavailable');

function fbb_test_peer(int $ssid): string
{
    $peer = 'T' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)) . '-' . $ssid;
    if (CM_FIDO_FBB_Recovery_DB::listPeer($peer)) throw new RuntimeException('Test peer in use');
    return $peer;
}

function fbb_test_cleanup(string ...$peers): void
{
    global $wpdb;
    foreach ($peers as $peer) {
        if ($wpdb->delete(CM_FIDO_FBB_Recovery_DB::table(), ['peer'=>$peer]) === false) {
            throw new RuntimeException('Cannot clean test records');
        }
    }
}
