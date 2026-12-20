<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** A single mailbox calling-station claim, bound to a verified packet peer. */
final class CM_FIDO_FBB_Calling_Station
{
    public static function isCommand(string $line): bool
    {
        return preg_match('/^;FW(?=[:\s]|$)/iD', $line) === 1;
    }

    public static function matches(string $line, string $transportCall): bool
    {
        if (!preg_match('/^;FW:?[ \t]+([A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?)$/iD', $line, $match)) {
            return false;
        }
        $claim = strtoupper($match[1]);
        $transportCall = strtoupper($transportCall);
        // A bare call names the station. An explicit SSID must match the link.
        $transportCall = strpos($claim, '-') === false ? explode('-', $transportCall, 2)[0] : $transportCall;
        return $claim === $transportCall;
    }
}
