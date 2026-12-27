<?php
declare(strict_types=1);
// CLI only. Usage: php axip-partner-report.php WP_ROOT SERVER_NAME [CALL ...]
if (PHP_SAPI !== 'cli') exit;
// The standard worker installer supplies both values in a systemd drop-in.
if ($argc === 1 && function_exists('exec')) {
    $lines = [];
    exec('systemctl show cm-fido-axip.service --property=Environment --value', $lines, $status);
    if ($status === 0) {
        $environment = implode(' ', $lines);
        if (preg_match('/(?:^| )WP_ROOT=(\/[^\s"]+)/', $environment, $root)
            && preg_match('/(?:^| )WP_SERVER_NAME=([a-zA-Z0-9.-]+)/', $environment, $host)) {
            $argv = [$argv[0], $root[1], $host[1]];
        }
        unset($lines, $environment);
    }
}
if (count($argv) < 3 || !is_file($argv[1].'/wp-load.php')) {
    fwrite(STDERR, "Usage: php axip-partner-report.php WP_ROOT SERVER_NAME [CALL ...]\n");
    exit(2);
}
$targets = array_slice($argv, 3) ?: ['N5CTS-11','N2MH-7','KE0GB-7','KC2NJV-8','KO4YAW-15'];
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = $argv[2];
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTPS'] = 'on';
// Avoid scheduling cron during a diagnostic bootstrap.
if (!defined('DOING_CRON')) define('DOING_CRON', true);
ob_start();
require $argv[1].'/wp-load.php';
ob_end_clean();
if (!class_exists('CM_FIDO_Packet_Mail_Settings')) {
    fwrite(STDERR, "Anything Goes BBS must be active.\n");
    exit(1);
}
$library = 'includes/class-cm-fido-axip-partners.php';
foreach ([dirname(__DIR__),getcwd(),defined('CM_FIDO_DIR') ? CM_FIDO_DIR : null] as $base) {
    if (class_exists('CM_FIDO_AXIP_Partners')) break;
    if ($base && is_file($base.'/'.$library)) {
        require_once $base.'/'.$library;
        break;
    }
}
if (!class_exists('CM_FIDO_AXIP_Partners')) {
    fwrite(STDERR, "Run from the repository root or use the matching installed plugin.\n");
    exit(2);
}
try {
    $report = CM_FIDO_AXIP_Partners::collect($targets);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(2);
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
