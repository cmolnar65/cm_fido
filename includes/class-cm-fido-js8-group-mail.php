<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Personal subscriptions are independent of modem membership and never change the radio. */
final class CM_FIDO_JS8_Group_Mail
{
    public static function settings(array $input): ?array
    {
        $text = $input['rules'] ?? '';
        if (!is_string($text) || strlen($text) > 16384) {
            return null;
        }
        $groups = [];
        foreach (explode("\n", strtoupper(trim($text))) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) !== 3 || !CM_FIDO_JS8_Groups::subscribable($parts[0]) || isset($groups[$parts[0]])) {
                return null;
            }
            [$group, $senders, $accounts] = $parts;
            $senders = explode(',', $senders);
            foreach ($senders as $call) {
                if (!CM_FIDO_JS8_Received::hearingCall($call)) {
                    return null;
                }
            }
            $members = [];
            foreach (explode(',', $accounts) as $pair) {
                if (!preg_match('/^([1-9][0-9]{0,17}):(.+)$/D', $pair, $m)
                    || !CM_FIDO_JS8_Received::hearingCall($m[2]) || isset($members[$m[1]])
                    || in_array($m[2], $members, true) || count($members) >= 50) {
                    return null;
                }
                $members[$m[1]] = $m[2];
            }
            $groups[$group] = compact('senders','members');
        }
        return ['enabled'=>($input['enabled'] ?? '') === '1', 'rules'=>trim($text), 'groups'=>$groups];
    }

    private static function key(string $group): string
    {
        return '_cm_fido_js8_group_' . $group;
    }

    private static function choices(int $user, string $call): array
    {
        $groups = [];
        foreach (CM_FIDO_JS8_Received::ports() as $card) {
            if (empty($card['js8_mail']) || empty($card['js8_group_mail']['enabled'])) {
                continue;
            }
            foreach ($card['js8_group_mail']['groups'] as $group => $rule) {
                if (($rule['members'][$user] ?? '') === $call) {
                    $groups[$group] = get_user_meta($user, self::key($group), true) === $call;
                }
            }
        }
        return $groups;
    }

    public static function preference(int $user, string $value): string
    {
        $call = CM_FIDO_Packet_Users::approved_sender_for_user($user)['callsign'] ?? '';
        if ($user <= 0 || !$call) {
            return 'Verified linked packet account required.';
        }
        wp_cache_delete($user, 'user_meta');
        $value = strtoupper(trim($value));
        $groups = self::choices($user, $call);
        if ($value !== '') {
            if (!preg_match('/^(\S+) +(ON|OFF)$/D', $value, $m) || !CM_FIDO_JS8_Groups::subscribable($m[1])
                || ($m[2] === 'ON' && !isset($groups[$m[1]]))) {
                return 'Use GROUPMAIL @GROUP ON or OFF for a permitted group.';
            }
            $key = self::key($m[1]);
            if ($m[2] === 'ON') {
                update_user_meta($user, $key, $call);
            } else {
                delete_user_meta($user, $key);
            }
            $groups = self::choices($user, $call);
        }
        $lines = [];
        foreach ($groups as $group => $on) {
            $lines[] = $group . ($on ? ' ON' : ' OFF');
        }
        return $lines ? 'Group mail: ' . implode(', ', $lines) : 'No eligible JS8 mail groups.';
    }

    public static function render(int $user): void
    {
        $call = CM_FIDO_Packet_Users::approved_sender_for_user($user)['callsign'] ?? '';
        $groups = $call ? self::choices($user, $call) : [];
        if (!$groups) {
            return;
        }
        echo '<details><summary>' . esc_html__('JS8 group mail', 'anything-goes-bbs') . '</summary><p>'
            . esc_html__('Receive new group MSG copies here across approved ports. RF sender claims are unverified. Local copies are excluded from RF pickup.', 'anything-goes-bbs') . '</p>';
        foreach ($groups as $group => $on) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_js8_pickup">';
            wp_nonce_field('cm_fido_js8_pickup');
            echo esc_html($group) . ' <button type="submit" name="group_mail" value="' . esc_attr($group . ($on ? ' OFF' : ' ON')) . '">'
                . ($on ? esc_html__('Unsubscribe', 'anything-goes-bbs') : esc_html__('Subscribe', 'anything-goes-bbs')) . '</button></form>';
        }
        echo '</details>';
    }

    public static function deliver(array $card, array $p, string $station, ?array $subscriptions, int $seen, int $now): int
    {
        global $wpdb;
        $group = $p['TO'] ?? null;
        $from = $p['FROM'] ?? null;
        $utc = $p['UTC'] ?? null;
        if (empty($card['js8_group_mail']['enabled']) || empty($card['js8_mail']) || !$station
            || $station !== ($card['station_query_callsign'] ?? '') || !is_string($group)
            || !CM_FIDO_JS8_Groups::subscribable($group) || !in_array($group, $subscriptions ?? [], true)
            || $seen < $now - 90 || $seen > $now || !is_string($from) || $from === $station
            || !is_int($utc) || abs(intdiv($utc, 1000) - $now) > 300 || !is_string($p['CMD'] ?? null)
            || trim($p['CMD']) !== 'MSG' || !is_string($p['TEXT'] ?? null)) {
            return 0;
        }
        $rule = $card['js8_group_mail']['groups'][$group] ?? [];
        if (!in_array($from, $rule['senders'] ?? [], true)
            || !preg_match('~\A' . preg_quote($group, '~') . ' +MSG +([^♢♦]+?) +[♢♦] *\z~uD', $p['TEXT'], $m)) {
            return 0;
        }
        $body = trim($m[1], ' ');
        if (!CM_FIDO_JS8_Mail::fitsRadio($body) || str_contains($body, '..')
            || preg_match('/^TO *:|\*DE\*|(?:^| )VIA |>/i', $body)) {
            return 0;
        }
        $count = 0;
        foreach ($rule['members'] as $user => $call) {
            if ($call === $from) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live opt-in across persistent worker processes.
            $opt = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s LIMIT 1',
                $wpdb->usermeta, $user, self::key($group)));
            if ($opt !== $call) {
                continue;
            }
            $event = ['from'=>$from, 'to'=>$call, 'station'=>$station, 'command'=>'MSG', 'body'=>$body, 'utc'=>$utc,
                'subject'=>'JS8 group ' . $group . ' (RF)', 'group'=>$group];
            $info = null;
            CM_FIDO_JS8_Mail::store($event, $card['portnum'], false, 1, 1, $now, $user, $info);
            if (($info['reason'] ?? '') === 'stored') {
                ++$count;
            }
        }
        return $count;
    }
}
