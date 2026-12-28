<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/fbb_test_database.php';
require_once __DIR__ . '/../worker/cm-fido-axip-worker.php';
require_once __DIR__ . '/../worker/class-cm-fido-terminal-yapp.php';
require_once __DIR__ . '/../worker/class-cm-fido-kiss-callers.php';
require_once __DIR__ . '/../worker/class-cm-fido-ax25-link-trace.php';

function radioCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function sendYapp(CM_FIDO_Terminal_Yapp $transfer, string $input): string
{
    foreach (str_split($input) as $byte) {
        $transfer->input($byte, 10);
    }
    return $transfer->output();
}

$file = fopen('php://temp', 'w+b');
fwrite($file, "A\0\xffC");
rewind($file);
$sender = new CM_FIDO_Terminal_Yapp($file, 'test.bin', 4, 8, 10);
$sender->tick(10);
radioCheck($sender->output() === "\x05\x01" && sendYapp($sender, "\x06") === '', 'YAPP sends SI and accepts a split ready response');
$header = sendYapp($sender, "\x01");
radioCheck(preg_match('/^\x01.\x74est\.bin\x004\x00[0-9A-F]{8}\x00$/sD', $header) === 1, 'YAPP-C header contains the original length and date');
sendYapp($sender, "\x15\x06R\x001\x00C\x00");
$sender->tick(11);
radioCheck($sender->output() === "\x02\x03\0\xffC\x42\x03\x01", 'YAPP-C resumes at the requested offset with a block checksum');
radioCheck(sendYapp($sender, "\x06\x03") === "\x04\x01" && $sender->result() === null, 'EOF acknowledgment alone cannot complete the download');
sendYapp($sender, "\x06\x04");
radioCheck($sender->result() === true, 'Final YAPP acknowledgment completes the transfer');
$file = fopen('php://temp', 'w+b');
$sender = new CM_FIDO_Terminal_Yapp($file, 'empty.bin', 0, 8, 10);
$sender->tick(10);
$sender->output();
radioCheck(sendYapp($sender, "\x18\x03bye") === "\x06\x05" && $sender->result() === false, 'Remote cancellation acknowledges without declaring completion');

$folder = sys_get_temp_dir() . '/cm-fido-link-tools-' . bin2hex(random_bytes(7));
mkdir($folder, 0700);
$path = $folder . '/monitor.json';
$object = str_repeat('a', 64);
$payload = "A\0\xffB";
file_put_contents($folder . '/' . $object, $payload);
$wire = static fn(string $source, string $dest, int $control, string $bytes = ''): array => cm_fido_ax25_inspect_frame(
    cm_fido_ax25_encode_address($dest, false, true) . cm_fido_ax25_encode_address($source, true) . chr($control) . $bytes
);

try {
    $monitor = new CM_FIDO_AXIP_Monitor($path);
    $monitor->record($wire('K0BBS', 'K1ABC', 0, "\xF0secret"), true);
    $monitor->capture(['trace_peer' => 'K1ABC', 'trace_until' => time() + 600], ['K0BBS']);
    $monitor->record($wire('K2LAB', 'K1ABC', 0, "\xF0outside"), false);
    $monitor->record($wire('K0BBS', 'K1ABC', 0, "\xF0" . str_repeat('x', 48)), true);
    $monitor->publish();
    $rows = json_decode(file_get_contents($path), true)['events'];
    radioCheck(!isset($rows[0]['payload_hex'], $rows[1]['payload_hex'])
        && $rows[2]['payload_hex'] === str_repeat('78', 32), 'Only the explicitly selected local link captures a bounded payload prefix');
    $trace = new CM_FIDO_AX25_Link_Trace('K1ABC', ['K0BBS'], true);
    radioCheck($trace->line($rows[1], 3, true) === null, 'Trace excludes other stations using the same port and peer');
    radioCheck(!str_contains($trace->line($rows[2], 3, false), 'Payload')
        && str_contains($trace->line($rows[2], 3, true), 'repeated sequence'), 'Trace identifies an outstanding repeated sequence and hides payload by default');
    foreach ([0x2F => 'SABM', 0x63 => 'connected', 0x09 => 'REJ', 0x43 => 'DISC'] as $control => $label) {
        radioCheck(str_contains($trace->line(['from' => 'K1ABC', 'to' => 'K0BBS', 'control' => $control,
            'time' => time(), 'length' => 15], 3, false), $label), 'Trace describes ' . $label);
    }

    global $wpdb;
    $admin = (int) get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1])[0];
    wp_set_current_user($admin);
    CM_FIDO_Files::install();
    foreach (['file_areas','file_entries','file_receipts','packet_users','packet_callsigns'] as $suffix) {
        $name = $wpdb->prefix . 'cm_fido_' . $suffix;
        $ddl = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $name), ARRAY_N);
        if (!$ddl || $wpdb->query('CREATE TEMPORARY TABLE ' . substr($ddl[1], 13)) === false) {
            throw new RuntimeException('Could not isolate fixture table ' . $suffix);
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    $wpdb->insert($wpdb->prefix . 'cm_fido_packet_users', [
        'user_id' => $admin, 'callsign' => 'K1ABC', 'approval_status' => 'approved', 'updated_at' => $now,
    ]);
    $wpdb->insert($wpdb->prefix . 'cm_fido_packet_callsigns', [
        'user_id' => $admin, 'callsign' => 'K1ABC', 'callsign_key' => 'K1ABC', 'claim_status' => 'active', 'created_at' => $now,
    ]);
    $wpdb->insert($wpdb->prefix . 'cm_fido_file_areas', [
        'id' => 1, 'name' => 'Approved', 'description' => 'Test', 'can_list' => 1, 'can_download' => 1,
    ]);
    $wpdb->insert($wpdb->prefix . 'cm_fido_file_entries', [
        'id' => 1, 'area_id' => 1, 'caller_key' => 'wp:' . $admin, 'filename' => 'test.bin', 'description' => 'Fixture',
        'directory' => $folder, 'object_key' => $object, 'byte_count' => strlen($payload), 'status' => 'published',
        'submitted_at' => $now, 'reviewed_at' => $now,
    ]);
    add_filter('pre_option_cm_fido_files_settings', static fn() => ['enabled' => true]);
    add_filter('pre_option_cm_fido_packet_mail_config', static fn() => ['nodecall' => 'K0BBS']);
    $policy = ['rate' => 1200, 'yapp' => true, 'max_bytes' => 3, 'max_seconds' => 60];
    add_filter('pre_option_cm_fido_radio_link_options_3', static function () use (&$policy) { return $policy; });
    $station = ['node' => 'K0BBS', 'bbs' => 'K0BBS', 'ax25_file_port' => 3, 'ax25_file_paclen' => 80];
    $session = new CM_FIDO_Packet_Terminal_Session($station, false, 'fixture', true);
    $property = static function (string $key, $value) use (&$session): void {
        $field = new ReflectionProperty($session, $key);
        $field->setAccessible(true);
        $field->setValue($session, $value);
    };
    $property('loginStage', '');
    $property('callsign', 'K1ABC');
    $session->output = '';
    $session->receive("FILES\r");
    radioCheck(!str_contains($session->output, 'test.bin'), 'Unauthenticated packet caller cannot open the catalog');
    $property('userId', $admin);
    $session->receive("FILES\r");
    $session->output = '';
    $session->receive("GET 1 YAPP\r\n");
    radioCheck(str_contains($session->output, 'exceeds') && !$session->sendingYapp(), 'Packet catalog enforces the configured byte limit');
    $policy['max_bytes'] = 1024;
    $session->output = '';
    $session->receive("GET 1\r\n");
    radioCheck($session->sendingYapp() && str_contains($session->output, 'Start YAPP'), 'Authenticated packet caller starts YAPP from FILES');
    $session->output = '';
    $session->tick();
    radioCheck($session->output === "\x05\x01", 'YAPP initialization leaves the session as a standalone binary record');
    $session->output = '';
    $session->receive("\x06\x01");
    $session->output = '';
    $session->receive("\x06\x02");
    $session->tick();
    radioCheck($session->output === "\x02\x04" . $payload . "\x03\x01", 'AX.25 terminal transports NUL and 0xff without Telnet escaping');
    $session->output = '';
    $session->receive("\x06\x03");
    $receipts = $wpdb->prefix . 'cm_fido_file_receipts';
    radioCheck((int) $wpdb->get_var("SELECT COUNT(*) FROM $receipts") === 0, 'No catalog receipt before the client confirms the transfer');
    $session->receive("\x06\x04");
    radioCheck($wpdb->get_var("SELECT protocol FROM $receipts") === 'yapp' && !$session->sendingYapp(), 'Final client acknowledgment records one catalog receipt');
    $session->end();

    add_filter('pre_option_cm_fido_kiss_ports', static fn() => [3 => ['driver' => 'kiss', 'enabled' => 1]]);
    $session = new CM_FIDO_Packet_Terminal_Session($station, true, 'fixture', false, false, '', 0, 'telnet');
    $property('loginStage', '');
    $property('userId', $admin);
    $session->output = '';
    $session->receive("MON TRACE 3 K1ABC PAYLOAD\r");
    $session->monitor(['generation' => 'fixture', 'latest' => 3, 'events' => $rows], 3);
    radioCheck(str_contains($session->output, 'Link trace for K1ABC')
        && !str_contains($session->output, 'Payload prefix:'), 'Normal terminal entry starts a sysop trace with capture still off');
    $policy += ['trace_peer' => 'K1ABC', 'trace_until' => time() + 600];
    $rows[2]['seq'] = 4;
    $session->monitor(['generation' => 'fixture', 'latest' => 4, 'events' => $rows], 3);
    radioCheck(str_contains($session->output, 'Payload prefix:'), 'Explicit payload trace shows the armed peer prefix');
    add_filter('user_has_cap', $withoutSysop = static function (array $caps): array {
        $caps['manage_options'] = false;
        return $caps;
    });
    $session->output = '';
    $session->receive("MON TRACE 3 K1ABC\r");
    radioCheck(str_contains($session->output, 'Sysop access required'), 'Linked callers without sysop capability cannot start a trace');
    $session->monitor(['generation' => 'fixture', 'latest' => 4, 'events' => $rows], 3);
    radioCheck($session->monitorPorts() === [], 'Revoking sysop access closes the existing trace');
    remove_filter('user_has_cap', $withoutSysop);
    $session->end();

    $engine = new CM_FIDO_AX25_Link_Engine('K0BBS', 3, '', kiss: ['paclen' => 80,'maxframe' => 2,'frack' => 1000,'resptime' => 100,'retries' => 3]);
    $sent = [];
    $send = static function (string $peer, string $bytes) use (&$sent): bool { $sent[] = $bytes; return true; };
    $log = static function (): void {};
    $calls = new CM_FIDO_KISS_Callers($engine, [$wpRoot, 'localhost'], $station, $send, $log);
    $connect = $wire('K1ABC', 'K0BBS', 0x3f);
    radioCheck(!$calls->handle($connect, 'K1ABC', true) && $sent === [], 'KISS caller leaves an owned forwarding or terminal link alone');
    radioCheck($calls->handle($connect, 'K1ABC', false) && $engine->isConnected('K1ABC'), 'Enabled KISS accepts an inbound caller on the existing link engine');
    $until = microtime(true) + 8;
    while (count($sent) < 2 && microtime(true) < $until) {
        $calls->tick();
        $engine->tick($send, $log);
        usleep(5000);
    }
    radioCheck(isset($sent[1]) && str_contains(implode('', $sent), 'Login:'), 'KISS caller receives the isolated application login prompt off-air');
    radioCheck($engine->unacknowledgedApplicationBytes('K1ABC') === strlen($sent[1]) - 16,
        'KISS retains information bytes as unacknowledged after submitting the frame');
    $calls->handle($wire('K1ABC', 'K0BBS', 0x21), 'K1ABC', false);
    radioCheck($engine->unacknowledgedApplicationBytes('K1ABC') === 0, 'AX.25 RR drains the acknowledged bytes');
    $calls->reset();
    CM_FIDO_AXIP_Application::reap(true);
    radioCheck(CM_FIDO_Radio_Link_Options::airtime(1200, 1200, 120) === 10
        && CM_FIDO_Radio_Link_Options::airtime(1200, 0) === null, 'Airtime includes packet framing and leaves unconfigured rates unknown');
} finally {
    if (isset($calls)) {
        $calls->reset();
        CM_FIDO_AXIP_Application::reap(true);
    }
    if (is_file($path)) {
        unlink($path);
    }
    unlink($folder . '/' . $object);
    rmdir($folder);
}
