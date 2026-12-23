<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_APRS_Gateway
{
    public static function defaults(): array
    {
        return [
            'is_enabled' => 0, 'is_host' => 'rotate.aprs2.net', 'is_port' => 14580,
            'is_ipv4_only' => 0, 'is_filter' => '', 'is_uplink' => [], 'is_downlink' => [],
            'is_associated_position' => 0, 'is_downlink_paths' => [],
            'is_beacon_enabled' => 0, 'is_beacon_interval' => 30,
            'is_weather_enabled' => 0, 'is_weather_interval' => 30,
            'mail_notice_port' => 0,
        ];
    }

    public static function sanitize(array $input, array $ports): ?array
    {
        $host = trim((string) ($input['is_host'] ?? self::defaults()['is_host']));
        $port = (int) ($input['is_port'] ?? 14580);
        $filter = trim((string) ($input['is_filter'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D', $host)
            || $port < 1 || $port > 65535 || !preg_match('/^[ -~]{0,200}$/D', $filter)) {
            return null;
        }
        $beaconInterval = filter_var($input['is_beacon_interval'] ?? self::defaults()['is_beacon_interval'],
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 1440]]);
        $weatherInterval = filter_var($input['is_weather_interval'] ?? self::defaults()['is_weather_interval'],
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 1440]]);
        if ($beaconInterval === false || $weatherInterval === false) {
            return null;
        }
        $rf = array_filter($ports, static fn(array $p, int $n): bool => $n >= 3 && $p['enabled'], ARRAY_FILTER_USE_BOTH);
        $writable = array_filter($rf, static fn(array $p): bool => $p['transmit']);
        $notice = (int) ($input['mail_notice_port'] ?? 0);
        $paths = [];
        $submitted = $input['is_downlink_paths'] ?? [];
        if (!is_array($submitted)) {
            return null;
        }
        foreach ($writable as $number => $unused) {
            $path = self::downlinkPath($submitted[$number] ?? '');
            if ($path === null) {
                return null;
            }
            if ($path !== []) {
                $paths[$number] = implode(',', $path);
            }
        }
        return [
            'is_enabled' => (int) !empty($input['is_enabled']), 'is_host' => $host,
            'is_port' => $port, 'is_ipv4_only' => (int) !empty($input['is_ipv4_only']), 'is_filter' => $filter,
            'is_beacon_enabled' => (int) !empty($input['is_beacon_enabled']),
            'is_beacon_interval' => $beaconInterval,
            'is_weather_enabled' => (int) !empty($input['is_weather_enabled']),
            'is_weather_interval' => $weatherInterval,
            'is_uplink' => array_values(array_intersect(array_keys($rf), (array) ($input['is_uplink'] ?? []))),
            'is_downlink' => array_values(array_intersect(array_keys($writable), (array) ($input['is_downlink'] ?? []))),
            'is_associated_position' => (int) !empty($input['is_associated_position']),
            'is_downlink_paths' => $paths,
            'mail_notice_port' => !empty($ports[$notice]['transmit']) ? $notice : 0,
        ];
    }

    /** The RF path is independent of the enclosed Internet packet's path. */
    public static function downlinkPath($value): ?array
    {
        if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            return null;
        }
        $path = strtoupper(trim($value));
        if ($path === '') {
            return [];
        }
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?(?:, *[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?){0,7}$/D', $path)) {
            return null;
        }
        $calls = array_map('trim', explode(',', $path));
        // These are Internet or gating-control tokens, not RF delivery hops.
        return array_intersect($calls, ['TCPIP', 'TCPXX', 'NOGATE', 'RFONLY']) ? null : $calls;
    }

    public static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_aprs_' . $suffix;
    }

    public static function install(string $collate): bool
    {
        $queue = self::table('gateway_queue');
        $heard = self::table('rf_heard');
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$queue} (
            packet_key char(64) NOT NULL,
            port smallint unsigned NOT NULL,
            packet text NOT NULL,
            expires int unsigned NOT NULL,
            claimed tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (packet_key),
            KEY port_due (port,claimed,expires),
            KEY expiration (expires)
        ) {$collate};")) {
            return false;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$heard} (
            callsign varchar(9) NOT NULL,
            port smallint unsigned NOT NULL,
            heard_at int unsigned NOT NULL,
            direct_at int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (callsign,port),
            KEY heard_at (heard_at)
        ) {$collate};")) {
            return false;
        }
        return true;
    }

    public static function render(array $s, array $ports): void
    {
        $name = CM_FIDO_APRS::OPTION_NAME;
        $status = get_option('cm_fido_aprs_is_status', []);
        $state = time() - (int) ($status['time'] ?? 0) < 90 ? ($status['state'] ?? '') : '';
        ?>
        <h2><?php esc_html_e('APRS-IS gateway', 'anything-goes-bbs'); ?></h2>
        <p><?php echo esc_html(sprintf(/* translators: Current APRS-IS worker status. */ __('Worker status: %s', 'anything-goes-bbs'), $state ?: __('Offline or no recent status', 'anything-goes-bbs'))); ?></p>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[is_enabled]" value="1" <?php checked($s['is_enabled']); ?>> <?php esc_html_e('Enable the APRS-IS connection', 'anything-goes-bbs'); ?></label></p>
        <?php foreach (['is_host' => __('Server host', 'anything-goes-bbs'), 'is_port' => __('Server TCP port', 'anything-goes-bbs'), 'is_filter' => __('Server filter', 'anything-goes-bbs')] as $key => $label): ?>
            <p><label><?php echo esc_html($label); ?> <input name="<?php echo esc_attr($name . '[' . $key . ']'); ?>" value="<?php echo esc_attr((string) $s[$key]); ?>"></label></p>
        <?php endforeach; ?>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[is_ipv4_only]" value="1" <?php checked($s['is_ipv4_only']); ?>> <?php esc_html_e('Use IPv4 only for the APRS-IS connection', 'anything-goes-bbs'); ?></label></p>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[is_beacon_enabled]" value="1" <?php checked($s['is_beacon_enabled']); ?>>
            <?php esc_html_e('Send station beacon to APRS-IS', 'anything-goes-bbs'); ?></label></p>
        <p><label><?php esc_html_e('APRS-IS beacon interval (minutes)', 'anything-goes-bbs'); ?>
            <input type="number" name="<?php echo esc_attr($name); ?>[is_beacon_interval]" min="5" max="1440" step="1"
                value="<?php echo esc_attr((string) $s['is_beacon_interval']); ?>"></label></p>
        <p><?php esc_html_e('Uses the coordinates, symbol, and comment under Station beaconing. The APRS-IS worker sends the beacon in the background after a verified APRS-IS login.', 'anything-goes-bbs'); ?></p>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[is_weather_enabled]" value="1" <?php checked($s['is_weather_enabled']); ?>>
            <?php esc_html_e('Send station weather to APRS-IS', 'anything-goes-bbs'); ?></label></p>
        <p><label><?php esc_html_e('APRS-IS weather interval (minutes)', 'anything-goes-bbs'); ?>
            <input type="number" name="<?php echo esc_attr($name); ?>[is_weather_interval]" min="5" max="1440" step="1"
                value="<?php echo esc_attr((string) $s['is_weather_interval']); ?>"></label></p>
        <p><?php esc_html_e('Uses the weather text file and coordinates under Weather transmission. The APRS-IS worker sends weather in the background after a verified APRS-IS login.', 'anything-goes-bbs'); ?></p>
        <p><?php esc_html_e('Set the authorized APRS-IS passcode in the worker environment. Use KISS ports connected to RF for gating.', 'anything-goes-bbs'); ?></p>
        <?php foreach (['is_uplink' => __('Gate RF to APRS-IS', 'anything-goes-bbs'), 'is_downlink' => __('Gate APRS-IS messages to RF', 'anything-goes-bbs')] as $key => $label): ?>
            <fieldset><legend><?php echo esc_html($label); ?></legend>
                <?php foreach ($ports as $number => $port): ?>
                    <?php if ($number < 3 || !$port['enabled'] || ($key === 'is_downlink' && !$port['transmit'])) { continue; } ?>
                    <label><input type="checkbox" name="<?php echo esc_attr($name . '[' . $key . '][]'); ?>" value="<?php echo esc_attr((string) $number); ?>" <?php checked(in_array($number, $s[$key], true)); ?>> <?php echo esc_html($port['label']); ?></label><br>
                <?php endforeach; ?>
            </fieldset>
        <?php endforeach; ?>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name . '[is_associated_position]'); ?>" value="1" <?php checked(!empty($s['is_associated_position'])); ?>>
            <?php esc_html_e('Gate associated sender position after an eligible APRS-IS message', 'anything-goes-bbs'); ?></label></p>
        <p class="description"><?php esc_html_e('Uses a recent station position received from APRS-IS, only after the message is accepted by the RF transport. Unchanged positions are suppressed on that port for 30 minutes. This does not gate standalone Internet positions.', 'anything-goes-bbs'); ?></p>
        <fieldset><legend><?php esc_html_e('APRS-IS RF downlink digipeater paths', 'anything-goes-bbs'); ?></legend>
            <?php foreach ($ports as $number => $port): ?>
                <?php if ($number < 3 || !$port['enabled'] || !$port['transmit']) { continue; } ?>
                <p><label><?php echo esc_html($port['label']); ?>
                    <input type="text" maxlength="87" name="<?php echo esc_attr($name . '[is_downlink_paths][' . $number . ']'); ?>"
                        value="<?php echo esc_attr((string) ($s['is_downlink_paths'][$number] ?? '')); ?>" placeholder="WIDE1-1"></label></p>
            <?php endforeach; ?>
            <p class="description"><?php esc_html_e('Blank means direct. Enter up to eight comma-separated RF digipeater calls or aliases. Applies to gated messages and associated positions, not local beacons, weather or caller messaging. Only enabled downlink ports can transmit.', 'anything-goes-bbs'); ?></p>
        </fieldset>
        <h2><?php esc_html_e('APRS Mail For notifications', 'anything-goes-bbs'); ?></h2>
        <p><label><?php esc_html_e('Notification transmit port', 'anything-goes-bbs'); ?> <select name="<?php echo esc_attr($name); ?>[mail_notice_port]">
            <option value="0"><?php esc_html_e('Disabled', 'anything-goes-bbs'); ?></option>
            <?php foreach ($ports as $number => $port): ?>
                <?php if (!$port['transmit']) { continue; } ?>
                <option value="<?php echo esc_attr((string) $number); ?>" <?php selected($number, $s['mail_notice_port']); ?>><?php echo esc_html($port['label']); ?></option>
            <?php endforeach; ?>
        </select></label></p>
        <?php
    }
}
