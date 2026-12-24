<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
final class CM_FIDO_KISS_Port_Settings
{
    public static function stateDirectory(): string { return '/tmp/kiss'; }
    public static function js8StateDirectory(): string { return '/tmp/js8'; }
    public static function varaStateDirectory(): string { return '/tmp/vara'; }
}
require_once __DIR__ . '/../includes/class-cm-fido-kiss-port-status.php';
foreach (['js8'=>'/tmp/js8', 'js8net'=>'/tmp/js8', 'js8modem'=>'/tmp/js8',
          'vara'=>'/tmp/vara', 'kiss'=>'/tmp/kiss', 'agw'=>'/tmp/kiss'] as $driver => $directory) {
    $actual = CM_FIDO_KISS_Port_Status::monitorPathForDriver(7, $driver);
    if ($actual !== $directory . '/monitor-port-7.json') {
        throw new RuntimeException("Wrong monitor path for $driver: $actual");
    }
    echo "PASS: $driver monitor path\n";
}
