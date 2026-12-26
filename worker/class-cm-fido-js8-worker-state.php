<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

final class CM_FIDO_JS8_Worker_State
{
    private const FLAGS = [true, false, 0, 1, '0', '1'];

    public static function validCard(mixed $card): bool
    {
        if (!is_array($card) || !is_string($card['driver'] ?? null)) { return false; }
        if (!in_array($card['driver'], ['js8','js8net','js8modem'], true)) { return true; }
        return is_string($card['host'] ?? null) && trim($card['host']) !== ''
            && is_int($card['tcpport'] ?? null) && $card['tcpport'] > 0 && $card['tcpport'] <= 65535
            && is_int($card['channel'] ?? 0) && is_array($card['js8_relay'] ?? [])
            && in_array($card['enabled'] ?? null, self::FLAGS, true)
            && in_array($card['listen_only'] ?? null, self::FLAGS, true);
    }

    /** An unreadable settings snapshot cannot authorize TX or revoke relay work. */
    public static function valid(mixed $settings, mixed $cards, mixed $packet): bool
    {
        if (!is_array($settings) || !in_array($settings['enable_packet_mail'] ?? null, self::FLAGS, true)
            || !is_array($cards) || !is_array($packet) || !is_string($packet['nodecall'] ?? '')) {
            return false;
        }
        foreach ($cards as $card) {
            if (!self::validCard($card)) { return false; }
        }
        return true;
    }

    /** Recreate deleted snapshots even when the port has been idle. */
    public static function monitorChanged(array &$versions, int $number, array $monitor, string $path): bool
    {
        $version = [$monitor['generation'], $monitor['latest']];
        if (($versions[$number] ?? null) === $version) {
            clearstatcache(true, $path);
            if (is_file($path)) { return false; }
        }
        $versions[$number] = $version;
        return true;
    }
}
