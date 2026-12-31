<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Only first-hand, group-addressed RF posts can be repeated. Never reconstruct a post from caller text. */
final class CM_FIDO_JS8_Repost
{
    private const OPTION = 'cm_fido_js8_repost_ledger';
    public const LIMITS = ['age'=>[24,1,168], 'interval'=>[30,1,1440], 'hourly'=>[2,1,20], 'daily'=>[6,1,100]];

    public static function settings(array $input, array $prior = [], ?array &$warnings = null): ?array
    {
        $mode = $input['mode'] ?? 'off';
        if (!in_array($mode, ['off','manual','auto'], true)) {
            if ($warnings === null) {
                return null;
            }
            $warnings[] = __('Choose Off, manual or automatic for microblog redistribution.', 'anything-goes-bbs');
            $mode = $prior['mode'] ?? 'off';
        }
        $text = $input['authors'] ?? '';
        $authors = is_string($text) && strlen($text) <= 2048
            ? preg_split('/[\s,]+/', strtoupper(trim($text)), -1, PREG_SPLIT_NO_EMPTY) : null;
        if ($authors === null || array_filter($authors, static fn($call) => !CM_FIDO_JS8_Received::hearingCall($call))
            || (!$authors && $mode !== 'off')) {
            if ($warnings === null) {
                return null;
            }
            $warnings[] = __('Microblog redistribution requires valid original author callsigns. The author list was not changed.', 'anything-goes-bbs');
            $authors = $prior['authors'] ?? [];
            $mode = $mode === 'off' ? 'off' : ($prior['mode'] ?? 'off');
        }
        $result = compact('mode','authors');
        foreach (self::LIMITS as $name => [$default,$min,$max]) {
            $value = $input[$name] ?? (string) $default;
            if (!is_string($value) || !ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
                if ($warnings === null) {
                    return null;
                }
                /* translators: 1: repost setting, 2: minimum, 3: maximum. */
                $warnings[] = sprintf(__('Microblog repost %1$s must be between %2$d and %3$d.', 'anything-goes-bbs'), $name, $min, $max);
                $value = $prior[$name] ?? $default;
            }
            $result[$name] = (int) $value;
        }
        return $result;
    }

    public static function render(array $policy): void
    {
        echo '<details><summary>' . esc_html__('Microblog redistribution', 'anything-goes-bbs') . '</summary><p><label>'
            . esc_html__('Rebroadcast policy', 'anything-goes-bbs') . ' <select name="kiss_port[js8_repost][mode]">';
        foreach (['off'=>'Off', 'manual'=>'Sysop BLOG REPOST only', 'auto'=>'Automatic new posts and sysop BLOG REPOST'] as $mode => $label) {
            echo '<option value="' . esc_attr($mode) . '"' . selected($policy['mode'] ?? 'off', $mode, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p><p><label>' . esc_html__('Allowed original callsigns (comma separated)', 'anything-goes-bbs')
            . ' <input name="kiss_port[js8_repost][authors]" value="' . esc_attr(implode(',', $policy['authors'] ?? [])) . '"></label></p>';
        foreach (['age'=>'Maximum age (hours)', 'interval'=>'Minimum spacing (minutes)', 'hourly'=>'Attempts per hour', 'daily'=>'Attempts per day'] as $key => $label) {
            [$default,$min,$max] = self::LIMITS[$key];
            echo '<p><label>' . esc_html($label) . ' <input type="number" name="kiss_port[js8_repost][' . esc_attr($key)
                . ']" min="' . (int)$min . '" max="' . (int)$max . '" value="' . (int)($policy[$key] ?? $default) . '"></label></p>';
        }
        echo '<p>' . esc_html__('Requires reception and storage. Only original group posts on this port qualify. Callsigns on RF are unverified. One attempt per author and timestamp across ports. BLOG HOLD suspends reposts.', 'anything-goes-bbs') . '</p></details>';
    }

    private static function eligible(array $card, int $number, string $station, bool $automatic, int $now): ?array
    {
        $policy = $card['js8_repost'] ?? [];
        $port = $card['portnum'] ?? 0;
        $group = CM_FIDO_JS8_Microblog::group($card['js8_microblog_group'] ?? '@BLOG');
        if (!$group || !$station || $number < 1 || !$port || empty($card['enabled']) || !in_array($card['driver'] ?? '', ['js8','js8modem'], true)
            || !in_array($policy['mode'] ?? '', $automatic ? ['auto'] : ['manual','auto'], true)
            || !in_array($card['listen_only'] ?? true, [false,0], true)
            || empty($card['microblog_area_enabled']) || empty($card['js8_microblog_receive'])
            || CM_FIDO_JS8_Microblog::held($port)) {
            return null;
        }
        $row = CM_FIDO_JS8_Microblog::rows(0, '', false, $number)[0] ?? null;
        if (!$row || (int)$row->message_number !== $number || $row->source_map_peer !== ''
            || $row->from_field !== $row->source_bbs || !in_array($row->from_field, $policy['authors'], true)
            || CM_FIDO_JS8_Relay::base($row->from_field) === CM_FIDO_JS8_Relay::base($station)) {
            return null;
        }
        $headers = explode("\r\n", $row->raw_headers);
        foreach (['X-JS8-Port: ' . $port, 'X-JS8-Group: ' . $group, 'X-JS8-Destination: ' . $group,
            'X-JS8-Sender: ' . $row->from_field, 'X-JS8-Author: ' . $row->from_field . ' (unverified RF claim)'] as $header) {
            if (!in_array($header, $headers, true)) {
                return null;
            }
        }
        $time = strtotime($row->message_date_utc . ' UTC');
        $payload = CM_FIDO_JS8_Microblog::payload($row, $station);
        if (!$payload || $time > $now || $time < $now - 3600 * $policy['age']
            || preg_match('/\*DE\*|(?:^| )VIA |>/i', $row->body)) {
            return null;
        }
        return ['destination'=>$group, 'command'=>$payload, 'bid'=>$row->bid_key];
    }

    public static function manual(int $user, int $packet, int $port, int $number): string
    {
        $station = CM_FIDO_JS8_Queries::station();
        if ((class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,$packet)) || !$user || !user_can($user, 'manage_options') || CM_FIDO_JS8_Queries::operator($user, $packet) !== $station) {
            return 'A verified station sysop is required.';
        }
        $card = CM_FIDO_JS8_Queries::ports()[$port] ?? [];
        $card['microblog_area_enabled'] = CM_FIDO_JS8_Microblog::enabled();
        $post = self::eligible($card, $number, $station, false, time());
        if (!$post || !self::reserve($card, $post['bid'], time(), false)) {
            return 'Repost denied. Check original group, author, port, age, hold, duplicates and limits.';
        }
        return CM_FIDO_JS8_Queries::request($user, $packet, $port, $post['destination'], $post['command'],
            true, allowGroup: true, blogNumber: $number, repost: true) ?? 'Repost queued. Watch MON for submission.';
    }

    public static function automatic(array $card, int $number, string $station, int $now): ?array
    {
        $post = self::eligible($card, $number, $station, true, $now);
        if (!$post || !self::reserve($card, $post['bid'], $now, false)) {
            return null;
        }
        return $post + ['kind'=>'blog-repost', 'blog_number'=>$number, 'port'=>$card['portnum'],
            'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card), 'station'=>$station, 'expires'=>$now + 300, 'due'=>$now + 60];
    }

    /** Last check before attempting the socket write. Never retry after an uncertain write. */
    public static function claim(array $card, array $job, string $station, int $now): bool
    {
        $auto = $job['kind'] === 'blog-repost';
        if (!$auto && !empty($job['user'])) {
            // Refresh roles in this long-running worker before checking the sysop capability.
            wp_cache_delete((int)$job['user'], 'user_meta');
        }
        if (($card['station_query_callsign'] ?? '') !== $station || $job['port'] !== ($card['portnum'] ?? 0)
            || $job['endpoint'] !== CM_FIDO_RF_Beacon::endpoint($card) || $job['expires'] < $now
            || ($auto && ($job['station'] !== $station || $job['due'] > $now))
            || (!$auto && (empty($job['user']) || !user_can($job['user'], 'manage_options') || $job['operator'] !== $station))) {
            return false;
        }
        $post = self::eligible($card, (int)$job['blog_number'], $station, $auto, $now);
        return $post && $post['destination'] === $job['destination'] && $post['command'] === $job['command']
            && self::reserve($card, $post['bid'], $now, true);
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Live, bounded compare-and-swap across all workers, bypassing stale option caches.
    private static function reserve(array $card, string $bid, int $now, bool $claim): bool
    {
        global $wpdb;
        $policy = $card['js8_repost'];
        for ($i = 0; $i < 4; ++$i) {
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
            if ($raw === null) {
                if (!$claim) {
                    return true;
                }
                if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,'{}','no')",
                    $wpdb->options, self::OPTION)) === false) {
                    return false;
                }
                continue;
            }
            $rows = json_decode($raw, true, 4);
            if (!is_array($rows)) {
                return false;
            }
            $hour = $day = 0;
            foreach ($rows as $key => $entry) {
                if (!is_int($entry['time'] ?? null) || !is_int($entry['port'] ?? null)) {
                    return false;
                }
                $age = $now - $entry['time'];
                if ($age > 7 * 86400) {
                    unset($rows[$key]);
                    continue;
                }
                if ($key === $bid) {
                    return false;
                }
                if ($entry['port'] === $card['portnum'] && ($age < $policy['interval'] * 60
                    || ($age < 3600 && ++$hour >= $policy['hourly']) || ($age < 86400 && ++$day >= $policy['daily']))) {
                    return false;
                }
            }
            if (count($rows) >= 8192) {
                return false;
            }
            if (!$claim) {
                return true;
            }
            $rows[$bid] = ['time'=>$now, 'port'=>$card['portnum']];
            $json = wp_json_encode($rows);
            if (!$json) {
                return false;
            }
            $written = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s',
                $wpdb->options, $json, self::OPTION, $raw));
            if ($written !== 0) {
                return $written === 1;
            }
        }
        return false;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
}
