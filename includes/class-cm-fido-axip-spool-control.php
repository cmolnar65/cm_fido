<?php

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Recognize AX.25 control traffic that cannot contain FBB message bytes. */
final class CM_FIDO_AXIP_Spool_Control
{
    public static function is_disposable(string $frame, int $control, int $address_count, string $destination, string $local_call): bool
    {
        if ($address_count !== 2 || strlen($frame) < 15 || ord($frame[14]) !== $control) {
            return false;
        }

        // Match the short NODES request separately from local connected traffic.
        if (strcasecmp($destination, 'NODES') === 0 && ($control & 0xEF) === 0x03) {
            return strlen($frame) === 23 && substr($frame, 15, 2) === "\xCF\xFE"
                && preg_match('/^[A-Z0-9# ]{6}$/D', substr($frame, 17)) === 1;
        }

        if ($local_call === '' || strcasecmp($destination, $local_call) !== 0) {
            return false;
        }

        // XID is link parameter negotiation, independent of FBB delivery.
        if (($control & 0xEF) === 0xAF) {
            return true;
        }

        if (($control & 0x01) !== 0 || strlen($frame) < 36 || ord($frame[15]) !== 0xCF) {
            return false;
        }

        // NET/ROM transport controls have fixed lengths and no mailbox data.
        // AX/IP strips the FCS before saving the frame.
        $opcode = ord($frame[35]);
        $length = strlen($frame);
        switch ($opcode & 0x0F) {
            case 1: // Connect request, optionally with the BPQ timeout.
                return $opcode === 1 && in_array($length, [51, 53], true);
            case 2: // Connect acknowledgment, optionally with the BPQ TTL.
                return ($opcode & 0x7F) === 2 && in_array($length, [37, 38], true);
            case 3: // Disconnect request.
            case 4: // Disconnect acknowledgment.
                return $opcode <= 4 && $length === 36;
            case 6: // Information acknowledgment, with optional transport flags.
                return ($opcode & 0x1F) === 6
                    && ($length === 36 || ($length === 37 && $frame[36] === "\x00"));
        }

        if (!in_array($length, [135, 272], true)) {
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
