<?php
// Standalone CLI probe. Exercise QWK batches and records without a database or archive.
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-ansi.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-qwk-codec.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-qwk-mail.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-caller-settings.php';

function check_qwk(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException($label); }
}

function fixture(bool $ftn): object
{
    $art = "\e[2J\e[31m█π\e[0m\r\nOK";
    $row = (object) [
        'id'=>7, 'message_number'=>7, 'sender'=>'Alice', 'recipient'=>'Bob',
        'subject'=>"Test\e[2J", 'body'=>$art, 'posted_at'=>'2025-01-01', 'reply_number'=>0,
    ];
    if ($ftn) {
        $row->ansi_source = CM_FIDO_ANSI::source("\x01SECRET\r" . $art, $art);
        $row->body = 'stored fallback';
    }
    return $row;
}

class CM_FIDO_Settings { const OPTION_NAME = 'settings'; }
function get_option($key, $default) {
    return $key === 'settings' ? ['enable_packet_mail'=>true] : ['display'=>$GLOBALS['display']];
}
class CM_FIDO_QWK_State {
    static function caller($user, $packet) { return ['key'=>"wp:$user", 'user_id'=>$user, 'packet_id'=>$packet]; }
    static function delivered_ids(...$args) { return []; }
}
class CM_FIDO_Packet_Users {
    static function offline_personal_visible($user, $id) { return $id === 7; }
    static function offline_personal_batch($user, $after) { return [(object) (['private'=>true] + (array) fixture(false))]; }
}
class CM_FIDO_Messages {
    static function terminal_message($caller, $id) { return (object) ['id'=>$id]; }
    static function offline_netmail_batch($caller, $after, $limit) {
        return [(object) (['origin_address'=>'1:2/3'] + (array) fixture(true))];
    }
}
class CM_FIDO_EchoMail {
    static function messages_table() { return 'echo'; }
    static function individual_reads_table() { return 'individual_reads'; }
    static function thread_state_table() { return 'threads'; }
}
class CM_FIDO_Packet_Bulletins {
    static function bulletins_table() { return 'bulletins'; }
    static function bulletin_reads_table() { return 'reads'; }
    static function reader_id($user, $packet) { return $user; }
}
$wpdb = new class {
    public $prefix = 'wp_', $last_error = '';
    function prepare($sql, ...$args) { return $sql; }
    function get_results($sql) {
        $echo = str_contains($sql, 'm.author_name');
        check_qwk(str_contains($sql, 'm.ansi_source') === $echo, 'EchoMail alone projects source');
        return [fixture($echo)];
    }
};

foreach (['ascii', 'cp437', 'utf8', 'auto'] as $display) {
    check_qwk(CM_FIDO_QWK_Mail::prefers_color(4, 0) === ($display !== 'ascii'), $display);
}
$batch = new ReflectionMethod(CM_FIDO_QWK_Mail::class, 'message_batch');
if (PHP_VERSION_ID < 80100) { $batch->setAccessible(true); }
foreach (['personal', 'echo', 'packet'] as $conference => $network) {
    $area = (object) ['network'=>$network, 'area_id'=>1];
    $rows = $batch->invoke(null, $area, $conference, CM_FIDO_QWK_State::caller(4, 0), 0);
    check_qwk(array_column($rows, 'message_number') === ($conference ? [7] : [7, 8000007]), "$network references");
    foreach ($rows as $row) {
        $prefix = $row->message_number === 8000007 ? "FTN sender: Alice @ 1:2/3\xe3" : '';
        foreach ([true, false] as $color) {
            $record = CM_FIDO_QWK_Codec::download_message($conference, $row, 1, $color);
            check_qwk(strlen($record) === 128 * (int) substr($record, 116, 6), 'block count');
            check_qwk($record[0] === ($conference ? ' ' : '*') && !str_contains(substr($record, 0, 128), "\e"), 'header');
            $body = rtrim(substr($record, 128));
            $expected = $color ? "\e[0;31;40m\xdb?\e[0m\xe3\e[0;37;40mOK\e[0m" : "\xdb?\xe3OK";
            check_qwk($body === $prefix . $expected, "$network safe CP437, line breaks and resets");
        }
    }
}

$row = fixture(true);
foreach ([false, true] as $utf8) {
    $record = CM_FIDO_QWK_Codec::network_record(1, $row, 'id', 128, $utf8)['record'];
    check_qwk(rtrim(substr($record, 128)) === '@MSGID: id' . ($utf8 ? "\n" : "\xe3") . $row->body, 'QWKnet');
}
unset($row->ansi_source);
$row->body = "ordinary\r\ntext";
check_qwk(CM_FIDO_QWK_Codec::download_message(1, $row, 1, true) === CM_FIDO_QWK_Codec::message(1, $row, 1), 'ordinary');
// Alternating colors expand beyond the QWK limit even though the canvas fits.
$row->body = str_repeat(str_repeat("\e[31mx\e[32my", 50) . "\n", 61);
$body = rtrim(substr(CM_FIDO_QWK_Codec::download_message(1, $row, 1, true), 128));
check_qwk($body === implode("\xe3", array_fill(0, 61, str_repeat('xy', 50))), 'SGR overflow preserves all text');
$row->body = "\e[31m" . str_repeat('X', 131073);
$body = substr(CM_FIDO_QWK_Codec::download_message(1, $row, 1, true), 128);
check_qwk(strlen($body) === 65536 && str_contains($body, 'XXXXX') && !str_contains($body, "\e")
    && str_ends_with($body, '[Message shortened for offline reading]'), 'limited plain fallback');
echo "ANSI QWK probe passed\n";
