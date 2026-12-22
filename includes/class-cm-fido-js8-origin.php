<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Delegated Console traffic retains the modem's RF identity. Grants belong to one account and call. */
final class CM_FIDO_JS8_Origin
{
    public static function settings(array $input): ?array
    {
        $rules = $input['rules'] ?? '';
        $limit = $input['hourly'] ?? '5';
        if (!is_string($rules) || strlen($rules) > 16384 || !is_string($limit)
            || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100) {
            return null;
        }
        $users = [];
        foreach (explode("\n", $rules) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $fields = preg_split('/\s+/', trim($line));
            if (count($fields) !== 3) {
                return null;
            }
            [$id, $call, $types] = $fields;
            $call = strtoupper($call);
            $types = explode(',', strtolower($types));
            if ((int) $id < 1 || (string) (int) $id !== $id || isset($users[$id])
                || !CM_FIDO_JS8_Received::hearingCall($call) || in_array($call, array_column($users, 'call'), true)
                || array_diff($types, ['text','deposit','query','relay']) || !array_diff($types, ['relay'])) {
                return null;
            }
            $users[$id] = compact('call', 'types');
        }
        return ['enabled'=>($input['enabled'] ?? '') === '1', 'hourly'=>(int) $limit, 'users'=>$users];
    }

    public static function render(array $policy): void
    {
        $lines = [];
        foreach ($policy['users'] ?? [] as $id => $grant) {
            $lines[] = $id . ' ' . $grant['call'] . ' ' . implode(',', $grant['types']);
        }
        echo '<details><summary>' . esc_html__('JS8 cross-callsign transmissions', 'anything-goes-bbs') . '</summary>';
        echo '<p><label><input type="checkbox" name="kiss_port[js8_origin][enabled]" value="1" '
            . checked(!empty($policy['enabled']), true, false) . '> ' . esc_html__('Permit cross-callsign origination in terminal and web (default off)', 'anything-goes-bbs') . '</label></p>';
        echo '<p><label>' . esc_html__('One WordPress user ID, verified callsign and permission list per line. Example placeholder 42 XX9XXX text,deposit,query,relay', 'anything-goes-bbs')
            . '<textarea class="large-text code" rows="4" name="kiss_port[js8_origin][rules]">' . esc_textarea(implode("\n", $lines)) . '</textarea></label></p>';
        echo '<p><label>' . esc_html__('Maximum attempts per user per hour (1–100)', 'anything-goes-bbs')
            . ' <input type="number" min="1" max="100" name="kiss_port[js8_origin][hourly]" value="' . (int) ($policy['hourly'] ?? 5) . '"></label></p>';
        echo '<p>' . esc_html__('Blank denies all. The account must still own the approved call. Text and deposits include FROM caller AT station. Queries use the station identity. Relay also requires the port and peer grants. Enable JS8 Mail for addressed replies. No group, GET or radio-control rights are granted.', 'anything-goes-bbs') . '</p></details>';
    }

    /** Rebuild the entire attributed command at preflight. Never accept a caller-supplied author or history. */
    public static function prepare(array $card, string $station, string $operator, int $user, string $destination, string $input): ?array
    {
        $policy = $card['js8_origin'] ?? [];
        $grant = $policy['users'][$user] ?? [];
        if (empty($policy['enabled']) || $user < 1 || $operator === $station || ($grant['call'] ?? '') !== $operator
            || CM_FIDO_JS8_Mail::owner($operator) !== $user) {
            return null;
        }
        $via = str_starts_with($input, '>');
        $route = CM_FIDO_JS8_Relay::parse($station, $destination, $via ? $input : '>' . $input, false, $body);
        if (!$route || (!$via && count($route['path']) !== 2)
            || in_array(CM_FIDO_JS8_Relay::base($operator), array_map([CM_FIDO_JS8_Relay::class, 'base'],
                array_merge($route['path'], [$route['recipient']])), true)
            || ($via && !in_array('relay', $grant['types'], true))) {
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
        if (!in_array($type, $grant['types'], true)) {
            return null;
        }
        $command = $via ? '>' . implode('>', array_merge(array_slice($route['path'], 2), [$body])) : $body;
        return ['command'=>$command, 'station'=>$station, 'original'=>$input, 'cross'=>true, 'traffic'=>$type];
    }
}
