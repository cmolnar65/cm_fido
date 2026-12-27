<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-allcall.php';

/** Decide who may answer overlapping requests. Never change the modem's AUTO state. */
final class CM_FIDO_JS8_Response_Ownership
{
    public static function mode(array $card): string
    {
        if (($card['driver'] ?? '') === 'js8modem') { return 'bbs'; }
        $mode = $card['js8_response_owner'] ?? 'conservative';
        return in_array($mode, ['conservative', 'bbs', 'native'], true) ? $mode : 'invalid';
    }

    /** A sysop attestation is valid only for this logical port, modem and station. */
    public static function binding(array $card, string $station, int $revision): string
    {
        if (($card['driver'] ?? '') !== 'js8' || empty($card['portnum']) || empty($card['host']) || empty($card['tcpport'])
            || !preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $station)) {
            return '';
        }
        return hash('sha256', implode('|', [$card['portnum'], $card['host'], $card['tcpport'],
            $card['channel'] ?? 0, $station, $revision]));
    }

    public static function confirmed(array $card): bool
    {
        if (($card['driver'] ?? '') === 'js8modem') { return in_array($card['host'] ?? '', ['127.0.0.1','::1'], true); }
        $binding = self::binding($card, $card['station_query_callsign'] ?? '', (int) ($card['js8_station_revision'] ?? 0));
        return $binding !== '' && ($card['js8_response_confirmation'] ?? '') === $binding;
    }

    /** Empty means ownership permits a reply. Ordinary TX and per-feature gates still apply. */
    public static function blockReason(array $card, string $local, string $modem, array $config): string
    {
        $mode = self::mode($card);
        if ($mode === 'native') {
            return 'JS8Call manages automatic responses';
        }
        if ($mode === 'invalid') {
            return 'invalid response ownership setting';
        }
        if ($local === '' || $modem !== $local || ($card['station_query_callsign'] ?? $local) !== $local) {
            return 'modem or configured station callsign differs from worker identity';
        }
        if ($mode === 'bbs' && !self::confirmed($card)) {
            return 'BBS ownership confirmation required for this station and endpoint';
        }
        if (!is_bool($config['AUTO_REPLY'] ?? null)) {
            return 'native AUTO state unknown';
        }
        if ($config['AUTO_REPLY'] && $mode !== 'bbs') {
            return 'native AUTO enabled without BBS ownership';
        }
        if (($config['HB_TIMER_ACTIVE'] ?? null) !== false) {
            return 'native heartbeat timer enabled or unknown';
        }
        if (($config['HBACK'] ?? null) !== false) {
            return 'native heartbeat acknowledgments enabled or unknown';
        }
        return '';
    }

    public static function status(array $card, string $local, string $modem, array $config): string
    {
        $mode = self::mode($card);
        $controls = ' | BBS AUTO ' . (CM_FIDO_JS8_Allcall::enabled($card) ? 'ON' : 'OFF')
            . ', @ALLCALL ' . (CM_FIDO_JS8_Allcall::enabled($card, 'js8_allcall') ? 'ON' : 'OFF')
            . ', cooldown ' . CM_FIDO_JS8_Allcall::minutes($card, 'js8_allcall_cooldown') . ' min';
        if (($card['driver'] ?? '') === 'js8modem') { return 'Response ownership: BBS managed (JS8Modem) | Station ' . ($modem ?: 'unknown') . ' | Ownership check: ' . (self::blockReason($card,$local,$modem,$config) ?: 'passed') . $controls; }
        $flag = static fn($value): string => match ($value) { true => 'ON', false => 'OFF', default => 'unknown' };
        $reason = self::blockReason($card, $local, $modem, $config);
        $mail = !empty($card['js8_mail']);
        return 'Response ownership: ' . (['bbs'=>'BBS managed', 'native'=>'JS8Call managed'][$mode] ?? $mode)
            . ' | Station ' . ($modem ?: 'unknown') . ' | Native AUTO ' . $flag($config['AUTO_REPLY'] ?? null)
            . ' HB ' . $flag($config['HB_TIMER_ACTIVE'] ?? null) . ' HBACK ' . $flag($config['HBACK'] ?? null)
            . ' | Allowlist: ' . (self::confirmed($card) ? 'sysop confirmed' : ($mode === 'bbs' ? 'confirmation required' : 'not confirmed'))
            . ' (API check unavailable) | Ownership check: ' . ($reason ?: 'passed')
            . ' | Configured: Listen only ' . $flag((bool) ($card['listen_only'] ?? true))
            . ', mail/RF pickup ' . $flag($mail) . ', ACK ' . $flag($mail && !empty($card['js8_mail_ack']))
            . ', HB offers ' . $flag($mail && !empty($card['js8_auto_reply']))
            . ', query replies ' . $flag(!empty($card['js8_auto_query_reply'])) . $controls;
    }
}
