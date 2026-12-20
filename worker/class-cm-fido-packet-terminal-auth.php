<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

final class CM_FIDO_Packet_Terminal_Auth
{
    private static array $attempts = [];

    /** Count attempts across reconnects within each worker. */
    private static function allowAttempt(string $endpoint): bool
    {
        $now = time();
        foreach (self::$attempts as $key => $record) {
            if ($record['expires'] <= $now) {
                unset(self::$attempts[$key]);
            }
        }
        if (!isset(self::$attempts[$endpoint])) {
            if (count(self::$attempts) >= 1024) {
                return false;
            }
            self::$attempts[$endpoint] = ['expires' => $now + 60, 'count' => 0];
        }
        return ++self::$attempts[$endpoint]['count'] <= 8;
    }

    /** A legacy identity without a verified local mapping gets user-level menus only. */
    public static function authenticate(string $login, string $password, string $endpoint): ?array
    {
        if (!self::allowAttempt($endpoint) || $login === '' || $password === '') {
            return null;
        }
        $identity = CM_FIDO_BPQ_Import::find_identity($login);
        if (class_exists('CM_FIDO_Terminal_Callers')) {
            $caller = CM_FIDO_Terminal_Callers::byLogin($login);
            $webUser = get_user_by('login', $login);
            if ($caller && (!$identity || (int) $identity->id === (int) $caller->id)
                && CM_FIDO_Terminal_Callers::active($caller)
                && password_verify($password, (string) $caller->caller_password_hash)) {
                return self::callerAccount($caller);
            }

            $linked = $webUser ? CM_FIDO_Terminal_Callers::forWordPress((int) $webUser->ID) : null;
            if ($linked && user_can((int) $webUser->ID, 'read') && (!$identity || (int) $identity->id === (int) $linked->id)
                && CM_FIDO_Terminal_Callers::active($linked)) {
                $verified = wp_authenticate((string) $webUser->user_login, $password);
                return $verified instanceof WP_User && (int) $verified->ID === (int) $webUser->ID
                    ? self::callerAccount($linked) : null;
            }
            if (($caller && !$webUser) || ($linked && !empty($linked->caller_state)) || ($identity && !empty($identity->caller_state))) {
                return null;
            }
        }
        $user = null;
        if ($identity) {
            if (empty($identity->approved) || ((int) $identity->source_flags & 1) !== 0) {
                return null;
            }
            $userId = (int) $identity->wordpress_user_id;
            $user = $userId > 0 ? get_userdata($userId) : null;
        } else {
            $user = get_user_by('login', $login);
            $profile = $user ? CM_FIDO_Packet_Users::terminal_profile((int) $user->ID) : null;
            if (!$profile) {
                return null;
            }
            $identity = CM_FIDO_BPQ_Import::find_identity((string) $profile->callsign);
            if ($identity && ((int) $identity->wordpress_user_id !== (int) $user->ID
                || empty($identity->approved) || ((int) $identity->source_flags & 1) !== 0)) {
                return null;
            }
        }

        $userId = $user ? (int) $user->ID : 0;
        $profile = $userId > 0 ? CM_FIDO_Packet_Users::terminal_profile($userId) : null;
        if (($userId > 0 && !$profile) || ($identity && (int) $identity->wordpress_user_id > 0 && !$user)) {
            return null;
        }
        if ($profile && $identity && strcasecmp((string) $profile->callsign, (string) $identity->callsign_key) !== 0) {
            return null;
        }
        $accepted = $identity && CM_FIDO_BPQ_Import::verify_identity_password($identity, $password);
        if (!$accepted && $profile) {
            $verified = wp_authenticate((string) $user->user_login, $password);
            $accepted = $verified instanceof WP_User && (int) $verified->ID === $userId;
        }
        if (!$accepted) {
            return null;
        }
        return [
            'user_id' => $userId,
            'packet_id' => (int) ($identity->id ?? 0),
            'callsign' => (string) ($profile->callsign ?? $identity->callsign_key ?? ''),
            'expert' => $profile ? !empty($profile->expert) : false,
        ];
    }
    private static function callerAccount(object $caller): array
    {
        $userId = (int) $caller->wordpress_user_id;
        return [
            'user_id' => $userId, 'packet_id' => (int) $caller->id, 'callsign' => (string) $caller->callsign,
            'expert' => false, 'terminal_caller' => true,
        ];
    }
}
