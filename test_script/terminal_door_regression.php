<?php
declare(strict_types=1);

require_once __DIR__ . '/terminal_display_regression.php';
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-door-settings.php';

CM_FIDO_Door_Settings::reload(['enabled' => true]);
$doors = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 0, 'telnet');
$doors->receive("test\rpassword\rDISPLAY ASCII\rDOORS\r");
check(str_contains($doors->output, 'DOORS> ') && str_contains($doors->output, '1  Usurper Reborn'),
    'An authenticated plain terminal can enter Doors');
$doors->output = '';
$doors->receive("L\rLIST\r");
check(substr_count($doors->output, '1  Usurper Reborn') === 2, 'L and LIST list doors inside Doors');
$doors->output = '';
$doors->receive("DISPLAY UTF8\r");
check(str_contains($doors->output, 'Node > Doors') && str_contains($doors->output, '1 Usurper Reborn'),
    'ANSI callers see a numbered Doors menu');
CM_FIDO_Door_Settings::reload(['enabled' => true, 'ansi' => false]);
$doors->output = '';
$doors->receive("PLAY\r");
check(str_contains($doors->output, 'This door is unavailable.'), 'Launch checks the current display restriction');
$doors->receive("NODE\r");
check(str_contains($doors->output, 'Logout'), 'Leaving Doors restores the Node menu');
$browser = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(!str_contains($browser->output, 'Doors'), 'Browser callers do not get the native door launcher');

$path = sys_get_temp_dir() . '/cm-fido-door-test-' . bin2hex(random_bytes(8));
mkdir($path, 0700);
file_put_contents($path . '/UsurperReborn', <<<'SH'
#!/bin/sh
printf 'started:%s\n' "$6"
printf 'art:\304\377\n'
IFS= read -r line
printf 'input:%s\n' "$line"
SH);
chmod($path . '/UsurperReborn', 0700);
$make = static function (int $wp, int $packet, bool $ansi) use ($path): CM_FIDO_Usurper_Door {
    $type = new ReflectionClass(CM_FIDO_Usurper_Door::class);
    $door = $type->newInstanceWithoutConstructor();
    $type->getConstructor()->invoke($door, $wp, $packet, $ansi, 1, $path, $path);
    return $door;
};
$first = $second = null;
try {
    $first = $make(12, 0, false);
    $second = $make(0, 12, true);
    $drop1 = explode("\r\n", file_get_contents($path . '/node-1.door32.sys'));
    $drop2 = explode("\r\n", file_get_contents($path . '/node-2.door32.sys'));
    check($drop1 === ['0', '0', '0', 'Fido For WordPress', '24', 'wp-12', 'wp-12', '10', '1', '0', '1', '']
        && $drop2[4] === '23' && $drop2[6] === 'packet-12' && $drop2[9] === '1' && $drop2[10] === '2'
        && (fileperms($path . '/node-1.door32.sys') & 0777) === 0600,
        'Each caller gets a private 11-line drop file and a unique persistent identity and slot');
    try {
        $duplicate = $make(12, 0, true);
        $duplicate->close();
        $locked = false;
    } catch (RuntimeException $error) {
        $locked = str_contains($error->getMessage(), 'already has a door session');
    }
    check($locked, 'Two sessions cannot play the same account simultaneously');

    $doorProperty = new ReflectionProperty(CM_FIDO_Packet_Terminal_Session::class, 'door');
    $menuProperty = new ReflectionProperty(CM_FIDO_Packet_Terminal_Session::class, 'doorsMenu');
    $doorProperty->setValue($doors, $first);
    $menuProperty->setValue($doors, true);
    $doors->output = '';
    $doors->receive("q\xff\xfd\x03\r");
    $doors->receive("\n");
    $deadline = microtime(true) + 3;
    while (!$first->finished() && microtime(true) < $deadline) {
        $doors->tick();
        usleep(10000);
    }
    check(str_contains($doors->output, "started:--screen-reader\r\n")
        && str_contains($doors->output, "art:─\u{00a0}\r\n")
        && str_contains($doors->output, "input:q\r\n") && str_ends_with($doors->output, 'DOORS> '),
        'The terminal relays input and output, filters Telnet negotiation, and returns to Doors');
    check(!is_file($path . '/node-1.door32.sys') && is_file($path . '/node-2.door32.sys'),
        'Normal exit removes only the finished session drop file');
    $doorProperty->setValue($doors, $second);
    $doors->end();
    check($second->finished() && !is_file($path . '/node-2.door32.sys'),
        'Ending the terminal session stops its child and removes the drop file');
} finally {
    $first?->close();
    $second?->close();
    foreach (glob($path . '/*') as $file) {
        unlink($file);
    }
    rmdir($path);
}
