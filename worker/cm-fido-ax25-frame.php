<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

function cm_fido_ax25_decode_address(string $field): ?string
{
    if (strlen($field) !== 7) {
        return null;
    }
    $call = '';
    for ($index = 0; $index < 6; $index++) {
        $character = chr(ord($field[$index]) >> 1);
        if (!preg_match('/^[A-Z0-9 ]$/', $character)) {
            return null;
        }
        $call .= $character;
    }
    $call = rtrim($call);
    if ($call === '' || !preg_match('/^[A-Z0-9]{1,6}$/', $call)) {
        return null;
    }
    $ssid = (ord($field[6]) >> 1) & 0x0F;
    return $call . ($ssid > 0 ? '-' . $ssid : '');
}

/** Inspect the address and control fields of an AX.25 frame without its link FCS. */
function cm_fido_ax25_inspect_frame(string $frame, int $maxAddresses = 10): array
{
    $offset = 0;
    $addresses = [];
    $extension = false;
    while (!$extension && count($addresses) < $maxAddresses) {
        if (strlen($frame) < $offset + 7) {
            throw new RuntimeException('AX.25 address chain is truncated.');
        }
        $field = substr($frame, $offset, 7);
        $address = cm_fido_ax25_decode_address($field);
        if ($address === null) {
            throw new RuntimeException('AX.25 address field is invalid.');
        }
        $addresses[] = $address;
        $extension = (ord($field[6]) & 1) === 1;
        $offset += 7;
    }
    if (!$extension || count($addresses) < 2 || strlen($frame) <= $offset) {
        throw new RuntimeException('AX.25 frame has an incomplete address or control field.');
    }
    return [
        'frame' => $frame,
        'frame_bytes' => strlen($frame),
        'destination' => $addresses[0],
        'source' => $addresses[1],
        'digipeaters' => array_slice($addresses, 2),
        'control' => ord($frame[$offset]),
        'address_count' => count($addresses),
    ];
}

/** Encode a previously validated AX.25 address. */
function cm_fido_ax25_encode_address(string $call, bool $last, bool $command = false): string
{
    [$base, $ssid] = array_pad(explode('-', $call, 2), 2, '0');
    $field = '';
    foreach (str_split(str_pad($base, 6)) as $character) {
        $field .= chr(ord($character) << 1);
    }
    return $field . chr(0x60 | ((int) $ssid << 1) | ($last ? 1 : 0) | ($command ? 0x80 : 0));
}
