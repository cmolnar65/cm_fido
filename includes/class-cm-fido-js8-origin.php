<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Delegated Console traffic retains the modem's RF identity. Only verified owners can originate. */
final class CM_FIDO_JS8_Origin
{
    public static function settings(array $input, array $prior = [], ?array &$warnings = null): ?array
    {
        $rules = $input['rules'] ?? '';
        $limit = $input['hourly'] ?? '5';
        $enabled = ($input['enabled'] ?? '') === '1';
        if (!is_string($limit) || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100) {
            if ($warnings === null) {
                return null;
            }
            $warnings[] = __('Cross-callsign attempts per user per hour must be between 1 and 100.', 'anything-goes-bbs');
            $limit = $prior['hourly'] ?? 5;
        }
        $blocked = is_string($rules) ? CM_FIDO_JS8_Relay::blacklist($rules, true) : null;
        if ($blocked === null) {
            if ($warnings === null) {
                return null;
            }
            $warnings[] = __('Invalid user blacklist. Leave it blank or enter one WordPress ID or callsign per line. The list was not changed and new access was not enabled.', 'anything-goes-bbs');
            $blocked = $prior['blocked'] ?? [];
            $enabled = $enabled && !empty($prior['enabled']);
        }
        return ['enabled'=>$enabled, 'hourly'=>(int) $limit, 'blocked'=>$blocked];
    }

    public static function eligible(array $policy, int $user, string $operator, int $packet = 0): bool
    {
        return !empty($policy['enabled']) && $operator !== ''
            && !isset($policy['blocked'][$user])
            && !isset($policy['blocked'][CM_FIDO_JS8_Relay::base($operator)])
            && ($user > 0 ? CM_FIDO_JS8_Mail::owner($operator) === $user
                : ($packet > 0 && (CM_FIDO_Terminal_Callers::packetSender($packet)['callsign'] ?? '') === $operator));
    }

    public static function render(array $policy): void
    {
        $lines = array_keys($policy['blocked'] ?? []);
        echo '<details><summary>' . esc_html__('JS8 cross-callsign transmissions', 'anything-goes-bbs') . '</summary>';
        echo '<p><label><input type="checkbox" name="kiss_port[js8_origin][enabled]" value="1" '
            . checked(!empty($policy['enabled']), true, false) . '> ' . esc_html__('Permit cross-callsign origination in terminal and web (default off)', 'anything-goes-bbs') . '</label></p>';
        echo '<p><label>' . esc_html__('User blacklist. Enter one WordPress user ID or callsign per line. Example placeholders are 42 and XX9XXX.', 'anything-goes-bbs')
            . '<textarea class="large-text code" rows="4" name="kiss_port[js8_origin][rules]">' . esc_textarea(implode("\n", $lines)) . '</textarea></label></p>';
        echo '<p><label>' . esc_html__('Maximum attempts per user per hour (1–100)', 'anything-goes-bbs')
            . ' <input type="number" min="1" max="100" name="kiss_port[js8_origin][hourly]" value="' . (int) ($policy['hourly'] ?? 5) . '"></label></p>';
        echo '<p>' . esc_html__('When enabled, a blank list permits every signed-in, approved user with a verified callsign. Either matching ID or base callsign blocks access. Text and deposits include FROM caller AT station. Queries use the station identity. Relay use follows the port’s separate rules. Enable JS8 Mail for addressed replies. No group, GET or radio-control rights are granted.', 'anything-goes-bbs') . '</p></details>';
    }

    /** Rebuild the entire attributed command at preflight. Never accept a caller-supplied author or history. */
    public static function prepare(array $card, string $station, string $operator, int $user, string $destination, string $input, int $packet = 0): ?array
    {
        if ($operator === $station || !self::eligible($card['js8_origin'] ?? [], $user, $operator, $packet)) {
            return null;
        }
        $via = str_starts_with($input, '>');
        $route = CM_FIDO_JS8_Relay::parse($station, $destination, $via ? $input : '>' . $input, false, $body);
        if (!$route || (!$via && count($route['path']) !== 2)
            || in_array(CM_FIDO_JS8_Relay::base($operator), array_map([CM_FIDO_JS8_Relay::class, 'base'],
                array_merge($route['path'], [$route['recipient']])), true)) {
            return null;
        }
        $type = $route['kind'];
        if ($type === 'pickup' || $type === 'query') {
            if (!CM_FIDO_JS8_Queries::command($body) && !in_array($body, ['QUERY MSGS','QUERY MSGS?'], true)) {
                return null;
            }
            $type = 'query';
        } else {
            $prefix = '';
            if ($type === 'deposit') {
                $prefix = $route['recipient'] === '' ? 'MSG ' : 'MSG TO:' . $route['recipient'] . ' ';
                $body = preg_replace('/^MSG +(?:TO: *\S+ +)?/', '', $body);
            }
            if ($body === '' || preg_match('/(?:^| +)(?:FROM|VIA)(?: +|:|$)|\*DE\*|^(?:HEARTBEAT|HB|ACK|QUERY|CMD|APRSIS|MSG)\b/', $body)) {
                return null;
            }
            // Native JS8Call interprets "VIA CALL" and "*DE* CALL" as return-path stations.
            $body = 'FROM ' . $operator . ' AT ' . $station . ' ' . $body;
            if (strlen($body) > 160 || !preg_match('~\A[A-Z0-9 .,/?!@#$%&*()+:=<\'"_-]+\z~D', $body)) {
                return null;
            }
            $body = $prefix . $body;
        }
        $command = $via ? '>' . implode('>', array_merge(array_slice($route['path'], 2), [$body])) : $body;
        return ['command'=>$command, 'station'=>$station, 'original'=>$input, 'cross'=>true, 'traffic'=>$type];
    }
}
