<?php

/** Recognize AX.25 control traffic that cannot contain FBB message bytes. */
final class CM_FIDO_AXIP_Spool_Control
{
    public static function is_disposable(string $frame, int $control, int $address_count, string $destination, string $local_call): bool
    {
        if ($local_call === '' || strcasecmp($destination, $local_call) !== 0
            || $address_count !== 2 || strlen($frame) < 15 || ord($frame[14]) !== $control) {
            return false;
        }

        // XID is link parameter negotiation, independent of FBB delivery.
        if (($control & 0xEF) === 0xAF) {
            return true;
        }

        if (($control & 0x01) !== 0 || strlen($frame) !== 272 || ord($frame[15]) !== 0xCF) {
            return false;
        }

        // Match the fixed-size L3RTT probe/echo signature, not arbitrary NET/ROM data.
        $rtt_call = '';
        foreach (str_split('L3RTT ') as $letter) {
            $rtt_call .= chr(ord($letter) << 1);
        }
        return (substr($frame, 16, 6) === $rtt_call || substr($frame, 23, 6) === $rtt_call)
            && ord($frame[30]) > 0
            && substr($frame, 31, 5) === "\x00\x00\x00\x00\x05"
            && substr($frame, 36, 7) === 'L3RTT: ';
    }
}
