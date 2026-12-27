<?php
declare(strict_types=1);

// Standalone supervised child; STDOUT is reserved exclusively for framed IPC.
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
// phpcs:ignore PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors, Squiz.PHP.DiscouragedFunctions.Discouraged -- Disable display only in this CLI child so PHP diagnostics cannot corrupt framed stdout.
ini_set('display_errors', '0');
require_once __DIR__ . '/wordpress-bootstrap-guard.php';

$ownerLocked = false;
try {
    if ($argc < 6) throw new InvalidArgumentException('Missing child arguments.');
    $peer = (string) $argv[$argc - 2];
    $session = (string) $argv[$argc - 1];
    $options = ['wp-path' => null, 'spool' => null, 'local-call' => null, 'server-name' => 'localhost', 'live' => null];
    $seen = [];
    for ($i = 1; $i < $argc - 2; ++$i) {
        if (!preg_match('/\A--(wp-path|spool|local-call|server-name|live)=(.+)\z/D', (string) $argv[$i], $match)
            || isset($seen[$match[1]])) throw new InvalidArgumentException('Invalid child option.');
        $seen[$match[1]] = true;
        $options[$match[1]] = $match[2];
    }
    if (!is_string($options['wp-path']) || !is_string($options['spool']) || !is_string($options['local-call'])
        || !preg_match('/\A[A-Za-z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
        || !preg_match('/\A[a-f0-9]{32}\z/D', $session)
        || !preg_match('/\A[A-Za-z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $options['local-call'])
        || !preg_match('/\A[A-Za-z0-9.:-]{1,253}\z/D', $options['server-name'])) {
        throw new InvalidArgumentException('Invalid child configuration.');
    }
    $root = cm_fido_worker_wp_root($options['wp-path']);
    $spool = realpath($options['spool']);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Use the framed CLI channel without buffering or mixing diagnostics into protocol output.
    if ($root === null || $spool === false || !is_dir($spool) || !is_writable($spool)) {
        throw new RuntimeException('Child WordPress or spool path is unavailable.');
    }
    $_SERVER['SERVER_NAME'] = $options['server-name'];
    $_SERVER['HTTP_HOST'] = $options['server-name'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTPS'] = 'on';
    $bufferLevel = ob_get_level();
    ob_start();
    $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
    try {
        require_once $root . '/wp-load.php';
    } finally {
        $finishBootstrap();
        while (ob_get_level() > $bufferLevel) ob_end_clean();
    }
    if (!function_exists('get_option') || !class_exists('wpdb') || !isset($wpdb) || !($wpdb instanceof wpdb)
        || !class_exists('CM_FIDO_Packet_Bulletins')) {
        throw new RuntimeException('Child WordPress packet environment is unavailable.');
    }
    require_once __DIR__ . '/class-cm-fido-fbb-recovery-db.php';
    if (!CM_FIDO_FBB_Recovery_DB::install() || !CM_FIDO_FBB_Recovery_DB::acquireOwner($peer)) {
        throw new RuntimeException('FBB peer is already owned or the recovery database is unavailable.');
    }
    $ownerLocked = true;
    $log = static function (array $event) use ($peer): void {
        $name = $event['event'] ?? '';
        if (is_string($name) && preg_match('/\A[a-z0-9_]{1,80}\z/D', $name)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
            error_log('FBB receiver child ' . strtoupper($peer) . ' ' . $name);
        }
    };
    if ($options['live'] !== null) {
        require_once __DIR__ . '/class-cm-fido-fbb-live-child.php';
        (new CM_FIDO_FBB_Live_Child($peer, $session))->run($options['local-call'], $spool, $options['live']);
        CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
        exit(0);
    }
    require_once __DIR__ . '/class-cm-fido-fbb-child-runtime.php';
    require_once __DIR__ . '/class-cm-fido-fbb-child-receiver.php';
    $bridge = new CM_FIDO_FBB_Child_Receiver($peer, $options['local-call'], $spool, $log, $session);
    $runtime = new CM_FIDO_FBB_Child_Runtime($peer, $session, [$bridge, 'receive'],
        [$bridge, 'nextTransmission'], [$bridge, 'transmissionQueued']);
    while (true) {
        do {
            if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB peer ownership was lost.');
            $processed = $runtime->pump();
            while (($bytes = $runtime->output(8192)) !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the framed CLI channel without buffering or mixing diagnostics into protocol output.
                $written = fwrite(STDOUT, $bytes);
                if ($written === false || $written === 0) throw new RuntimeException('IPC write failed.');
                $runtime->consumeOutput($written);
            }
            if (!fflush(STDOUT)) throw new RuntimeException('IPC flush failed.');
        } while ($processed > 0);
        if ($runtime->finished()) {
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
            $ownerLocked = false;
            exit(0);
        }
        $limit = min(8192, $runtime->availableInput());
        if ($limit <= 0) throw new RuntimeException('IPC input limit reached.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use the framed CLI channel without buffering or mixing diagnostics into protocol output.
        $bytes = fread(STDIN, $limit);
        if ($bytes === false) throw new RuntimeException('IPC read failed.');
        if ($bytes === '' && feof(STDIN)) $runtime->endInput();
        elseif ($bytes !== '') $runtime->append($bytes);
    }
} catch (Throwable $error) {
    if ($ownerLocked) {
        try { CM_FIDO_FBB_Recovery_DB::releaseOwner($peer); } catch (Throwable $ignored) {}
    }
    // Avoid exposing payloads, exception chains, paths, or credentials in logs.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
    fwrite(STDERR, "FBB receiver child stopped.\n");
    exit(1);
}
