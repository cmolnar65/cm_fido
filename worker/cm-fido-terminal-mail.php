<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    exit(1);
}
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compare the canonical CLI script path exactly before loading WordPress.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__ || $argc !== 3) exit(1);

// Only the email address and one-time code cross the private pipe. Never log either.
require_once __DIR__.'/cm-fido-telnet-worker.php';
try {
    $reply = fopen('php://fd/3','wb');
    if (!$reply) exit(1);
    [$address,$code] = json_decode(stream_get_contents(STDIN,1024),true,4,JSON_THROW_ON_ERROR);
    if (!is_string($address) || !is_string($code) || !preg_match('/^[A-F0-9]{20}$/D',$code)) exit(1);
    cm_fido_telnet_load_wordpress($argv[1],$argv[2]);
    if (!is_email($address)) exit(1);
    $configure = [CM_FIDO_Accounts::class, 'terminalMailer'];
    // Preserve native local mail on unrestricted installations. If Linux hides procfs,
    // avoid leaving a retrying sendmail process behind after a timeout.
    $status = PHP_OS_FAMILY === 'Linux' ? @file_get_contents('/proc/self/status') : '';
    $restricted = $status === false || preg_match('/^NoNewPrivs:[ \t]+1$/m', $status);
    if ($restricted) add_action('phpmailer_init', $configure, PHP_INT_MAX);
    try {
        $sent = CM_FIDO_Accounts::deliverCode($address,$code);
    } finally {
        if ($restricted) remove_action('phpmailer_init', $configure, PHP_INT_MAX);
    }
    if (!$sent) exit(1);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write only the status token to the private parent pipe.
    fwrite($reply,'sent');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Write only the status token to the private parent pipe.
    fclose($reply);
} catch (Throwable $error) {
    exit(1);
}
