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

    private static function verifyWeb(object $user,string $password): bool
    {
        if (class_exists('CM_FIDO_Mail_Policy')) {
            $id=(int)$user->ID;
            wp_cache_delete($id,'user_meta');
            $hash=(string)get_user_meta($id,'_cm_fido_terminal_secret',true);
            if ($hash!=='' || CM_FIDO_Mail_Policy::allows('separate_password',$id)) {
                return $hash!=='' && strlen($password)<=72 && password_verify($password,$hash);
            }
        }
        if (class_exists(CM_FIDO_Accounts::class) && !CM_FIDO_Accounts::useWeb((int)$user->ID,
            CM_FIDO_Terminal_Callers::forWordPress((int)$user->ID))) return false;
        $verified=wp_authenticate((string)$user->user_login,$password);
        return $verified instanceof WP_User && (int)$verified->ID===(int)$user->ID;
    }

    /** A legacy identity without a verified local mapping gets user-level menus only. */
    public static function authenticate(string $login, string $password, string $endpoint, bool $interactive=true): ?array
    {
        if (!self::allowAttempt($endpoint) || $login === '' || $password === '') {
            return null;
        }
        $identity = CM_FIDO_BPQ_Import::find_identity($login);
        if (class_exists('CM_FIDO_Terminal_Callers')) {
            $caller = CM_FIDO_Terminal_Callers::byLogin($login);
            $webUser = get_user_by('login', $login);
            $card=$caller?:$identity;
            if ($card && class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::shared($card)) {
                $a=CM_FIDO_Accounts::account((int)$card->id);
                $uid=(int)$a->wp_id;
                if (($caller && $identity && (int)$caller->id!==(int)$identity->id)
                    || ($webUser && $uid!==(int)$webUser->ID)
                    || !CM_FIDO_Accounts::useWeb($uid,$card) || !CM_FIDO_Accounts::webProof($uid,$password)) return null;
                if ($card->caller_login) return self::callerAccount($card);
                $owner=(int)$card->wordpress_user_id;
                if ($owner && !CM_FIDO_Packet_Users::terminal_profile($owner)) return null;
                return ['user_id'=>$owner,'packet_id'=>(int)$card->id,'callsign'=>(string)$card->callsign,'expert'=>false];
            }
            if ($caller && (!$identity || (int) $identity->id === (int) $caller->id)
                && CM_FIDO_Terminal_Callers::active($caller)
                && password_verify($password, (string) $caller->caller_password_hash)) {
                return self::callerAccount($caller);
            }

            // A WordPress-only user can enter the ordinary BBS without claiming a radio identity.
            // Resolve collisions first and never create a mailbox for a failed password attempt.
            if ($interactive && $webUser && !$card && class_exists(CM_FIDO_Accounts::class)) {
                $uid=(int)$webUser->ID;
                $access=CM_FIDO_Accounts::webAccess($uid);
                if ($access==='blocked') return null;
                if ($access==='new') {
                    if (!self::verifyWeb($webUser,$password)) return null;
                    $mailbox=CM_FIDO_Terminal_Callers::connectWordPress($uid);
                    return $mailbox && !$mailbox->caller_login ? self::callerAccount($mailbox) : null;
                }
            }
            $linked = $webUser ? CM_FIDO_Terminal_Callers::forWordPress((int) $webUser->ID) : null;
            if ($linked && user_can((int) $webUser->ID, 'read') && (!$identity || (int) $identity->id === (int) $linked->id)
                && CM_FIDO_Terminal_Callers::active($linked)) {
                return self::verifyWeb($webUser,$password)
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
        $accepted = $identity && (!class_exists(CM_FIDO_Accounts::class) || !CM_FIDO_Accounts::shared($identity))
            && CM_FIDO_BPQ_Import::verify_identity_password($identity, $password);
        if (!$accepted && $profile) {
            $accepted = self::verifyWeb($user,$password);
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
