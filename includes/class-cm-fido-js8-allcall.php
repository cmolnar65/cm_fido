<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Reserved broadcast address. Never admit this through ordinary group subscriptions. */
final class CM_FIDO_JS8_Allcall
{
    public const SWITCHES = [
        'js8_auto_enabled' => 'AUTO — allow BBS automatic responses',
        'js8_allcall' => 'Respond to @ALLCALL events',
        'js8_allcall_call' => 'Answer @ALLCALL QUERY CALL for recently heard stations',
        'js8_allcall_msgs' => 'Answer @ALLCALL QUERY MSGS when JS8 mail is available',
    ];
    public const MINUTES = [
        'js8_allcall_cooldown' => 'Per-requester reply cooldown (minutes)',
        'js8_allcall_age' => 'Heard station expiration (minutes)',
    ];

    public static function minutes(array $card, string $key): int
    {
        return filter_var($card[$key] ?? 30, FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1, 'max_range'=>1440, 'default'=>30]]);
    }

    public static function enabled(array $card, string $key = 'js8_auto_enabled'): bool
    {
        return !array_key_exists($key, $card) || in_array($card[$key], [true, 1, '1'], true);
    }

    public static function allows(array $card, string $command): bool
    {
        return self::enabled($card) && self::enabled($card, 'js8_allcall')
            && match ($command) {
                'QUERY CALL' => self::enabled($card, 'js8_allcall_call'),
                'QUERY MSGS' => self::enabled($card, 'js8_allcall_msgs') && !empty($card['js8_mail']),
                default => false,
            };
    }

    /** The adapter validates the one header-only exception before emitting COMMAND. */
    public static function parse(string $type, array $p, int $now): ?array
    {
        $from = $p['FROM'] ?? null;
        $text = $p['TEXT'] ?? null;
        $utc = $p['UTC'] ?? null;
        if (($p['TO'] ?? '') !== '@ALLCALL' || !is_string($from) || !CM_FIDO_JS8_Received::hearingCall($from)
            || !is_string($text) || !is_int($utc) || $utc < ($now-90)*1000 || $utc > ($now+5)*1000) return null;
        if (!is_string($p['CMD'] ?? null)) return null;
        $cmd = trim($p['CMD']);
        $text = rtrim($text, ' ');
        if ($type === 'JS8MODEM.COMMAND' && ($p['COMMAND_FORM'] ?? '') === 'bare_query_msgs'
            && in_array($cmd, ['QUERY MSGS','QUERY MSGS?'], true) && $text === '@ALLCALL ' . $cmd) {
            return ['command'=>'QUERY MSGS', 'call'=>$from];
        }
        if ($type !== 'RX.DIRECTED') return null;
        // Original JS8Call includes the sender in TEXT. Improved and the
        // modem adapter supply FROM separately. Never strip a different sender.
        if (str_starts_with($text, $from . ': ')) {
            $text = substr($text, strlen($from) + 2);
        }
        if ($cmd === 'QUERY CALL' && preg_match('~\A@ALLCALL +QUERY CALL +([A-Z0-9/]+)\?? +♢ *\z~uD', $text, $m)
            && CM_FIDO_JS8_Received::hearingCall($m[1])) {
            return ['command'=>$cmd, 'call'=>$from, 'text'=>$m[1]];
        }
        if (in_array($cmd, ['QUERY MSGS','QUERY MSGS?'], true) && $text === '@ALLCALL ' . $cmd . ' ♢') {
            return ['command'=>'QUERY MSGS', 'call'=>$from];
        }
        return null;
    }
}
