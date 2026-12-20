<?php

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Static IPv4 neighbors for the Port 1 gateway. */
final class CM_FIDO_IP_Gateway_Settings
{
    private static function isUnicast(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $first = (int) explode('.', $address, 2)[0];
        return $first > 0 && $first < 224 && $first !== 127;
    }

    /** Return an address-to-MAP table, or null for an invalid configuration. */
    public static function validate(string $local, string $lines): ?array
    {
        if (($local !== '' && !self::isUnicast($local)) || strlen($lines) > 8192) {
            return null;
        }
        $neighbors = [];
        foreach (preg_split('/\R/', $lines) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^([0-9.]+)[ \t]+([A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?)$/iD', $line, $matches)) {
                return null;
            }
            [, $address, $call] = $matches;
            if (!self::isUnicast($address) || $address === $local || isset($neighbors[$address])) {
                return null;
            }
            $neighbors[$address] = strtoupper($call);
        }
        return $neighbors;
    }
}
