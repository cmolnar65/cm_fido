<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-aprs-gateway.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-igate.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-mail-notice.php';
require_once __DIR__ . '/../includes/class-cm-fido-aprs-messages.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

function packet(string $data, array $path = []): array
{
    return cm_fido_ax25_inspect_frame(CM_FIDO_APRS_Transmit::frame('K1ABC-9', $data, 240, $path));
}

$direct = ':N0XYZ-7  :Hello{123';
$gated = 'K1ABC-9>APRS,TCPIP*,qAC,FIRST:' . $direct;
check(CM_FIDO_APRS_IGate::rfPacket(packet($direct))['source'] === 'K1ABC-9', 'Direct RF APRS message is eligible');
foreach (['TCPIP', 'TCPXX', 'NOGATE', 'RFONLY'] as $token) {
    check(CM_FIDO_APRS_IGate::rfPacket(packet($direct, [$token])) === null, "$token blocks the RF uplink");
}
check(CM_FIDO_APRS_IGate::rfPacket(packet('?APRS?')) === null, 'Generic RF query is suppressed');
check(CM_FIDO_APRS_IGate::rfPacket(packet('}' . $gated)) === null, 'Internet-origin third-party frame cannot loop back');
check(CM_FIDO_APRS_IGate::rfPacket(packet('}N0XYZ-7>APRS:>RF relay'))['source'] === 'N0XYZ-7', 'RF-only third-party wrapper is stripped');
$repeated = packet($direct, ['WIDE1-1']);
$repeated['frame'][20] = chr(ord($repeated['frame'][20]) | 0x80);
check(CM_FIDO_APRS_IGate::rfPacket($repeated)['digipeaters'] === ['WIDE1-1*'], 'Uplink preserves the repeated flag');
check(CM_FIDO_APRS_IGate::parse($gated . "\r\n# forged") === null, 'Multi-line TNC2 injection is rejected');
$fromIs = CM_FIDO_APRS_IGate::parse($gated);
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'OTHER-7') === 'N0XYZ-7', 'Downlink recognizes an addressed station message');
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'FIRST') === '', 'Downlink excludes our own ingress');
$fromIs['payload'] = '>Status';
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'OTHER-7') === '', 'Internet status is excluded from RF');
$settings = CM_FIDO_APRS_Gateway::sanitize(
    ['is_uplink' => [1, 4, 5, 6], 'is_downlink' => [1, 4, 5, 6], 'mail_notice_port' => 4],
    [1 => ['enabled' => true, 'transmit' => true], 4 => ['enabled' => true, 'transmit' => false],
        5 => ['enabled' => true, 'transmit' => true], 6 => ['enabled' => false, 'transmit' => false]]
);
check($settings['is_uplink'] === [4, 5] && $settings['is_downlink'] === [5] && $settings['mail_notice_port'] === 0,
    'Listen-only channels can gate up and cannot transmit');
check(CM_FIDO_APRS_Gateway::sanitize(['is_filter' => "m/25\r\nuser other"], []) === null, 'Login rejects injected commands');
check($settings['is_beacon_enabled'] === 0 && $settings['is_beacon_interval'] === 30,
    'Internet beacon defaults to off and a 30-minute interval');
$beaconSettings = CM_FIDO_APRS_Gateway::sanitize(['is_beacon_enabled' => '1', 'is_beacon_interval' => '5'], []);
check($beaconSettings['is_beacon_enabled'] === 1 && $beaconSettings['is_beacon_interval'] === 5
    && CM_FIDO_APRS_Gateway::sanitize(['is_beacon_interval' => '4'], []) === null
    && CM_FIDO_APRS_Gateway::sanitize(['is_beacon_interval' => '1441'], []) === null,
    'Internet beacon saves independently and validates its interval');
$weatherSettings = CM_FIDO_APRS_Gateway::sanitize(['is_weather_enabled' => '1', 'is_weather_interval' => '15'], []);
check($settings['is_weather_enabled'] === 0 && $settings['is_weather_interval'] === 30
    && $weatherSettings['is_weather_enabled'] === 1 && $weatherSettings['is_weather_interval'] === 15
    && $weatherSettings['is_beacon_enabled'] === 0
    && CM_FIDO_APRS_Gateway::sanitize(['is_weather_interval' => '1441'], []) === null,
    'APRS-IS weather has its own opt-in setting and validated interval');
check(CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '0') === 'K1ABC'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '') === 'K1ABC-9'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '15') === 'K1ABC-15'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '16') === '', 'Notice honors the validated SSID override');

final class CM_FIDO_APRS
{
    public static function settings(): array { return ['mail_notice_port' => 5]; }
    public static function transmit_ports(): array { return [5]; }
    public static function receive_ports(): array { return [4, 5]; }
}

final class CM_FIDO_Packet_Bulletins
{
    public static function deferred_table(): string { return 'wp_packet_mail'; }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public bool $claimed = false;
    public function prepare(string $query, ...$args): string { return $query; }
    public function get_row(string $query): ?object
    {
        check(!preg_match('/\b(raw_message|subject|from_field)\b/', $query), 'Notice lookup selects no private mail content');
        return $this->claimed ? null : (object) ['id' => 12, 'callsign' => 'N0XYZ', 'aprs_mail_for_ssid' => '7',
            'notice_key' => hash('sha256', 'mail:12')];
    }
    public function query(string $query): int
    {
        if (str_starts_with($query, 'INSERT IGNORE')) {
            $this->claimed = true;
            return 1;
        }
        return 0;
    }
    public function delete(string $table, array $where): void { $this->claimed = false; }
};
$notice = new CM_FIDO_APRS_Mail_Notice('K1ABC-9');
$send = static function (string $frame): bool {
    $message = CM_FIDO_APRS_Messages::decode(cm_fido_ax25_inspect_frame($frame));
    check($message['target'] === 'N0XYZ-7' && $message['body'] === 'New packet mail at K1ABC-9'
        && $message['id'] === '', 'Mail notice carries a generic body and requests no acknowledgment');
    return true;
};
check(!$notice->tick(4, 240, $send, 1000), 'Wrong port cannot send a notice');
check(!$notice->tick(5, 240, static fn(string $frame): bool => false, 1000) && !$wpdb->claimed,
    'Failed transport releases the notice for retry');
check($notice->tick(5, 240, $send, 1010) && $wpdb->claimed, 'A successful notice is recorded');
check(!$notice->tick(5, 240, $send, 1020), 'Claimed mail is not announced again');
