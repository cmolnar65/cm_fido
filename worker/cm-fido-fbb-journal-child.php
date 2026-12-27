<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
// phpcs:ignore PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors, Squiz.PHP.DiscouragedFunctions.Discouraged -- Disable display only in this CLI child so PHP diagnostics cannot corrupt framed stdout.
ini_set('display_errors', '0');
require_once __DIR__ . '/wordpress-bootstrap-guard.php';
require_once __DIR__ . '/class-cm-fido-fbb-ipc-codec.php';

// Journal writes use a fresh PHP 8.0 WordPress/database connection. The parent
// process never performs database waits while servicing AX.25 peers.
try {
    if ($argc !== 4 || !preg_match('/\\A--wp-path=(.+)\\z/D', (string) $argv[1], $match)) throw new InvalidArgumentException('Invalid journal child arguments.');
    $root = cm_fido_worker_wp_root($match[1]);
    $peer = strtoupper(trim((string) $argv[2]));
    $channel = (string) $argv[3];
    if ($root === null || !preg_match('/\\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\\z/D', $peer)
        || !preg_match('/\\A[a-f0-9]{32}\\z/D', $channel)) throw new InvalidArgumentException('Invalid journal child configuration.');
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $level = ob_get_level();
    ob_start();
    $finish = cm_fido_guard_wordpress_bootstrap();
    try { require_once $root . '/wp-load.php'; }
    finally { $finish(); while (ob_get_level() > $level) ob_end_clean(); }
    require_once __DIR__ . '/class-cm-fido-fbb-recovery-db.php';
    if (!isset($wpdb) || !($wpdb instanceof wpdb) || !CM_FIDO_FBB_Recovery_DB::install()) throw new RuntimeException('FBB recovery database unavailable.');
    $codec = new CM_FIDO_FBB_IPC_Codec($peer, $channel);
    while (true) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Exchange length-bounded journal records on the supervised CLI pipes.
        $bytes = fread(STDIN, 8192);
        if ($bytes === false) throw new RuntimeException('Journal IPC read failed.');
        if ($bytes === '' && feof(STDIN)) { $codec->finishInput(); exit(0); }
        if ($bytes === '') continue;
        $codec->append($bytes);
        while (($event = $codec->next()) !== null) {
            $payload = $event['payload'];
            $data = is_string($payload) && strlen($payload) <= 16384 ? json_decode($payload, true, 4) : null;
            $intent = $event['type'] === 'intent_prepare' && is_array($data)
                && array_keys($data) === ['session','seq','outstanding'] && is_int($data['seq'] ?? null)
                && is_array($data['outstanding'] ?? null) && array_values($data['outstanding']) === $data['outstanding'];
            $claim = $event['type'] === 'claim_frame' && is_array($data)
                && array_keys($data) === ['session','id'] && is_string($data['id'] ?? null);
            if ((!$intent && !$claim) || json_encode($data, JSON_UNESCAPED_SLASHES) !== $payload
                || !is_string($data['session'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $data['session'])) {
                throw new RuntimeException('Invalid journal request.');
            }
            // The codec verifies the journal channel. Claims and replies belong
            // to the receiver session carried inside that channel.
            $session = $data['session'];
            try {
                if ($intent) $prepared = CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $session, $data['seq'], $data['outstanding']);
                else $prepared = CM_FIDO_FBB_Recovery_DB::claim($peer, $session, $data['id']);
            } catch (Throwable $error) { $prepared = false; }
            $reply = json_encode($intent
                ? ['session'=>$session, 'seq'=>$data['seq'], 'prepared'=>$prepared]
                : ['session'=>$session, 'id'=>$data['id'], 'prepared'=>$prepared], JSON_UNESCAPED_SLASHES);
            if (!is_string($reply)) throw new RuntimeException('Cannot encode journal response.');
            $wire = $codec->encode($intent ? 'intent_result' : 'claim_result', $reply);
            while ($wire !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Exchange length-bounded journal records on the supervised CLI pipes.
                $written = fwrite(STDOUT, $wire);
                if ($written === false || $written === 0) throw new RuntimeException('Journal IPC write failed.');
                $wire = (string) substr($wire, $written);
            }
            if (!fflush(STDOUT)) throw new RuntimeException('Journal IPC flush failed.');
            if (!$prepared) exit(1);
        }
    }
} catch (Throwable $error) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
    fwrite(STDERR, "FBB journal child stopped.\\n");
    exit(1);
}
