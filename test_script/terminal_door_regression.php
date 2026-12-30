<?php
declare(strict_types=1);

require_once __DIR__ . '/terminal_display_regression.php';
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__); }
require_once __DIR__ . '/../includes/class-cm-fido-door-settings.php';

final class DoorSettingsRedirect extends RuntimeException {}
function current_user_can(string $capability): bool { return $capability === 'manage_options'; }
function check_admin_referer(string $action): void
{
    if ($action !== 'cm_fido_save_doors' || ($_POST['_wpnonce'] ?? '') !== 'test-nonce') {
        throw new RuntimeException('Invalid nonce.');
    }
}
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function wp_html_excerpt(string $value, int $length): string { return substr($value, 0, $length); }
function wp_unslash(array $value): array { return $value; }
function get_option(string $key, $default = false)
{
    return $GLOBALS['doorTestOptions'][$key] ?? $default;
}
function update_option(string $key, $value, bool $autoload): void { $GLOBALS['doorTestOptions'][$key] = $value; }
function admin_url(string $path): string { return 'https://example.test/wp-admin/' . $path; }
function wp_safe_redirect(string $url): void { throw new DoorSettingsRedirect($url); }
function wp_die(string $message, string $title = '', array $options = []): void { throw new RuntimeException($message); }

$storeDoor = static function (array $post): void {
    $_POST = $post + ['_wpnonce' => 'test-nonce'];
    try {
        CM_FIDO_Door_Settings::save();
    } catch (DoorSettingsRedirect $exit) {
        check(str_ends_with($exit->getMessage(), '?page=cm-fido-doors'), 'Door changes return to Door Settings');
    } finally {
        $_POST = [];
    }
};
$option = CM_FIDO_Door_Settings::OPTION;
$doorTestOptions[$option] = ['enabled' => true, 'minutes' => 45];
$storeDoor(['id' => '', 'title' => 'Example', 'shortname' => 'Space-1', 'help' => "Play <b>solo</b>\x1b now", 'mode' => 'text', 'minutes' => '30', 'driver' => 'stdio',
    'program' => 'example/play', 'encoding' => 'UTF8', 'arguments' => '["{dropfile}"]', 'enabled' => '1']);
$created = array_keys($doorTestOptions[$option]['doors'])[1];
check($doorTestOptions[$option]['doors'][$created]['help'] === 'Play solo  now', 'Public help strips markup and terminal escapes');
check($doorTestOptions[$option]['doors']['usurper-reborn']['minutes'] === 45
    && $doorTestOptions[$option]['doors'][$created]['title'] === 'Example',
    'Adding a door retains the migrated Usurper card');
foreach (['SPACE-1', 'FLEET', 'help', 'new', 'fire', 'RF', 'USURPER', 'TICTACTOE', '123', 'BAD NAME', 'a/b', str_repeat('Z', 33)] as $badName) {
    $rejected = false;
    try {
        $storeDoor(['id'=>'', 'shortname'=>$badName, 'arguments'=>'[]'] + $doorTestOptions[$option]['doors'][$created]);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'short name');
    }
    check($rejected, "Reject duplicate, reserved or invalid short name $badName");
}
$storeDoor(['id' => $created, 'title' => 'Updated title', 'mode' => 'ansi', 'minutes' => '10', 'driver' => 'stdio',
    'program' => 'example/play', 'encoding' => 'CP437', 'arguments' => '[]']);
check($doorTestOptions[$option]['doors'][$created]['shortname'] === 'SPACE-1', 'Renaming a door preserves its short name');
check(count($doorTestOptions[$option]['doors']) === 2 && $doorTestOptions[$option]['doors'][$created]['mode'] === 'ansi'
    && !$doorTestOptions[$option]['doors'][$created]['enabled'], 'Editing a card preserves its ID and can disable it');
$storeDoor(['id' => 'usurper-reborn', 'remove' => '1']);
$storeDoor(['id' => $created, 'remove' => '1']);
check($doorTestOptions[$option] === ['doors' => []], 'Removal persists an empty catalog');

CM_FIDO_Door_Settings::reload(['enabled' => true, 'minutes' => 43]);
$preset = CM_FIDO_Door_Settings::settings()['usurper-reborn'];
check($preset['enabled'] && $preset['minutes'] === 43 && $preset['mode'] === 'both'
    && $preset['program'] === 'usurper-reborn/UsurperReborn', 'The legacy option migrates to the default Usurper card');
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

$generic = ['title' => 'Dungeon Test', 'driver' => 'stdio', 'arguments' => ['--drop={dropfile}', '{mode}', '{state}'],
    'program' => 'dungeon/game', 'encoding' => 'UTF8', 'mode' => 'text', 'enabled' => true, 'minutes' => 8];
$id = 'door-0123456789abcdef';
CM_FIDO_Door_Settings::reload(['doors' => [$id => $generic, 'usurper-reborn' => $preset]]);
$doors->output = '';
$doors->receive("DISPLAY ASCII\rGAME\r");
check(str_contains($doors->output, '1  Dungeon Test (GAME DUNGEONTEST)') && str_contains($doors->output, '2  Usurper Reborn'),
    'GAME lists all enabled doors that accept text');
$doors->output = '';
$doors->receive("DISPLAY UTF8\r");
check(!str_contains($doors->output, 'Dungeon Test') && str_contains($doors->output, '1 Usurper Reborn'),
    'ANSI callers only see doors that accept ANSI');
$doors->output = '';
$doors->receive("GAME DUNGEONTEST\r");
check(str_contains($doors->output, 'Game unavailable.'), 'Direct launch respects text-only restriction');
$doors->output = '';
CM_FIDO_Door_Settings::reload(['doors' => [$id => $generic]]);
$doors->receive("1");
check(str_contains($doors->output, 'This door is unavailable.'), 'A stale menu selection does not launch a replacement door');
$doors->receive("NODE\r");
CM_FIDO_Door_Settings::reload(['doors' => []]);
check(CM_FIDO_Door_Settings::settings() === [], 'Deleting every door does not restore Usurper');
$invalid = array_replace($generic, ['program' => '../bin/sh']);
CM_FIDO_Door_Settings::reload(['doors' => [$id => $invalid]]);
check(CM_FIDO_Door_Settings::settings() === [], 'A program path cannot leave the installation directory');
CM_FIDO_Door_Settings::reload(['doors' => [$id => $generic]]);
check(CM_FIDO_Door_Settings::settings() == [$id => $generic + ['shortname'=>'DUNGEONTEST']],
    'The catalog can contain a generic door without Usurper');

$doors->receive("\xff\xfd\x01DISPLAY ASCII\r");
$observe = new ReflectionMethod(CM_FIDO_Packet_Terminal_Session::class, 'observeDoorPrompt');
$echo = new ReflectionMethod(CM_FIDO_Packet_Terminal_Session::class, 'echoDoorInput');
$plain = new ReflectionMethod(CM_FIDO_Packet_Terminal_Session::class, 'plainDoorOutput');
$keys = static function (string $input) use ($echo, $doors): string {
    $doors->output = '';
    foreach (str_split($input) as $byte) {
        $echo->invoke($doors, $byte);
    }
    return $doors->output;
};
$observe->invoke($doors, "\r\n\x1b[37mCharacter name: \x1b[");
$observe->invoke($doors, 's');
check($keys("Avx\x7fe\x1b[A\r\n") === "Avx\x08 \x08e\r\n",
    'Fragmented character-name prompt enables echo, plain backspace and CRLF handling');
check($keys("queued-secret\r") === '', 'Echo ends at the submitted line even for pasted input');
$observe->invoke($doors, "\r\nPassword: \x1b[s");
check($keys("secret\x7f1\r") === '', 'Password input and its edits are never echoed');
$observe->invoke($doors, "\r\nConfirm password: \x1b[s");
check($keys("secret\r") === '', 'Password confirmation stays hidden');
check($plain->invoke($doors, "\x1b[uAv") === '' && $plain->invoke($doors, "e\x1b[KDone\n") === "Done\n",
    'Plain text suppresses the game repaint even when split across reads');
$doors->receive("DISPLAY UTF8\r");
$observe->invoke($doors, "\r\nYour choice: \x1b[s");
check($keys("ab\x7f") === 'ab', 'ANSI echoes text once and leaves backspace redraw to Usurper');
$doors->receive("\xff\xfe\x01");
$observe->invoke($doors, "\r\nYour choice: \x1b[s");
check($keys("1\r") === '', 'Fido never adds a second echo when the client handles local echo');

$doorOutput = new ReflectionMethod(CM_FIDO_Packet_Terminal_Session::class, 'encodeDoorOutput');
$board = "\x1b[31m♠♥♦♣\x1b[0m ◄►╔═";
$doors->receive("\xff\xfd\x00\xff\xfb\x00DISPLAY CP437\r");
check($doorOutput->invoke($doors, $board) === "\x1b[31mSHDC\x1b[0m <>\xc9\xcd",
    'CP437 door output preserves colors and borders and makes card suits and arrows legible');
$doors->receive("DISPLAY UTF8\r");
check($doorOutput->invoke($doors, $board) === $board, 'UTF-8 door output keeps original suits and arrows');

// The final child-pipe boundary filters all non-game C0 bytes, including
// chunks received directly or after terminal encoding conversion.
$inputProbe = (new ReflectionClass(CM_FIDO_Terminal_Door::class))->newInstanceWithoutConstructor();
$inputBuffer = new ReflectionProperty(CM_FIDO_Terminal_Door::class, 'input');
$controls = implode('', array_map('chr', range(0, 31)));
$inputProbe->input($controls);
check($inputBuffer->getValue($inputProbe) === "\x08\t\n\n\x1b",
    'All C0 control bytes except editing, newline and Escape are blocked');
$inputBuffer->setValue($inputProbe, '');
$inputProbe->input("a\x03\x04\x1a\x1c\x1d\x1b[A\x7f\x08\t\xc3\xa9\r");
$inputProbe->input("\x03\0\nb");
check($inputBuffer->getValue($inputProbe) === "a\x1b[A\x7f\x08\t\xc3\xa9\nb",
    'Mixed control bytes, split CRLF, UTF-8 and navigation retain only game input');
$inputProbe->close();
$inputProbe->input('ignored');
check($inputBuffer->getValue($inputProbe) === "a\x1b[A\x7f\x08\t\xc3\xa9\nb",
    'A closed door accepts no more input');

$path = sys_get_temp_dir() . '/cm-fido-door-test-' . bin2hex(random_bytes(8));
mkdir($path, 0700);
file_put_contents($path . '/UsurperReborn', <<<'SH'
#!/bin/sh
printf 'started:%s\n' "$6"
printf 'argument:%s\n' "$9"
if [ -n "$7" ]; then test -f "$7" && printf 'drop:%s\n' "${7##*/}"; fi
printf 'art:\304\377\n'
IFS= read -r line
printf 'input:%s\n' "$line"
SH);
chmod($path . '/UsurperReborn', 0700);
$make = static function (int $wp, int $packet, bool $ansi, array $options = []) use ($path): CM_FIDO_Terminal_Door {
    $type = new ReflectionClass(CM_FIDO_Terminal_Door::class);
    $door = $type->newInstanceWithoutConstructor();
    $type->getConstructor()->invoke($door, $wp, $packet, $ansi, $options + ['driver' => 'usurper', 'minutes' => 1],
        $path . '/UsurperReborn', $path);
    return $door;
};
$first = $second = null;
try {
    $first = $make(12, 0, false);
    $second = $make(0, 12, true);
    [$file1] = glob($path . '/node-1-*/door32.sys');
    [$file2] = glob($path . '/node-2-*/door32.sys');
    $drop1 = explode("\r\n", file_get_contents($file1));
    $drop2 = explode("\r\n", file_get_contents($file2));
    check($drop1 === ['0', '0', '0', 'Anything Goes BBS', '24', 'wp-12', 'wp-12', '10', '1', '0', '1', '']
        && $drop2[4] === '23' && $drop2[6] === 'packet-12' && $drop2[9] === '1' && $drop2[10] === '2'
        && (fileperms($file1) & 0777) === 0600,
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
    $doors->output = 'door output';
    $doors->receive("\x03\x04\x1a\x1c\x1d\xff");
    $doors->receive("\xf4\xff\xf3\xff\xf5");
    check(!$first->finished() && $doors->output === 'door output',
        'Control keys and fragmented Telnet IP, BRK and AO cannot interrupt the door or expose a BBS prompt');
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
    check(!is_file($file1) && is_file($file2),
        'Normal exit removes only the finished session drop file');
    $doorProperty->setValue($doors, $second);
    $doors->end();
    check($second->finished() && !is_file($file2),
        'Ending the terminal session stops its child and removes the drop file');
    $third = $make(12, 0, true, ['driver' => 'stdio', 'arguments' => [
        'one', 'two', 'three', 'four', 'five', '{mode}', '{dropfile}', '{state}', '; false',
    ]]);
    $third->input("q\n");
    $out = '';
    $deadline = microtime(true) + 3;
    while (!$third->finished() && microtime(true) < $deadline) {
        $out .= $third->tick(true);
        usleep(10000);
    }
    $third->close();
    check(str_contains($out, "started:ansi\n") && str_contains($out, "drop:door32.sys\n")
        && str_contains($out, "argument:; false\n"), 'A standard I/O door runs with its configured argument vector and mode token');
} finally {
    $first?->close();
    $second?->close();
    foreach (glob($path . '/*') as $file) {
        unlink($file);
    }
    rmdir($path);
}
