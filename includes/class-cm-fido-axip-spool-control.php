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
    public static function unassignedConnect(array $frame,string $node): bool
    {
        $dest=$frame['destination'];
        return $node!==$dest && explode('-',$node,2)[0]===explode('-',$dest,2)[0]
            && $frame['address_count']===2 && ($frame['control'] & 0xef)===0x2f && strlen($frame['frame'])===15;
    }

    /** Diagnose unsupported formats without treating a signature as disposal authority. */
    public static function unusualControl(string $bytes): ?string
    {
        if (strlen($bytes)<36 || $bytes[15]!=="\xcf") return null;
        if ((ord($bytes[35])&15)===6 && strlen($bytes)===37 && $bytes[36]!=="\x00") return 'ack_extra_data';
        if (strlen($bytes)<135 && (substr($bytes,16,6)==="\x98\x66\xa4\xa8\xa8\x40"
            || substr($bytes,23,6)==="\x98\x66\xa4\xa8\xa8\x40")) return 'short_rtt';
        return null;
    }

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
