<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_APRS_TX_Settings
{
    public static function defaults(): array
    {
        return ['beacon_enabled' => 0, 'beacon_latitude' => '', 'beacon_longitude' => '',
            'beacon_symbol' => '/>', 'beacon_comment' => '', 'beacon_ports' => [], 'message_ports' => []];
    }

    public static function sanitize(array $input, array $ports): ?array
    {
        $settings = self::defaults();
        $settings['beacon_enabled'] = empty($input['beacon_enabled']) ? 0 : 1;
        foreach (['beacon_latitude' => 90, 'beacon_longitude' => 180] as $field => $max) {
            $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
            if ($value !== '' && (!is_numeric($value) || abs((float) $value) > $max)) {
                return null;
            }
            $settings[$field] = $value;
        }
        $symbol = $input['beacon_symbol'] ?? '/>';
        $comment = $input['beacon_comment'] ?? '';
        if (!is_string($symbol) || !preg_match('~^[\/\\\\0-9A-Z][!-\x7e]$~D', $symbol)
            || !is_string($comment) || strlen($comment) > 43 || preg_match('/[^\x20-\x7e]/', $comment)) {
            return null;
        }
        $settings['beacon_symbol'] = $symbol;
        $settings['beacon_comment'] = $comment;
        $submitted = is_array($input['beacon_ports'] ?? null) ? $input['beacon_ports'] : [];
        $messagePorts = is_array($input['message_ports'] ?? null) ? $input['message_ports'] : [];
        foreach ($ports as $number => $port) {
            $values = $submitted[$number] ?? [];
            if (is_array($values) && !empty($values['enabled']) && $port['transmit']) {
                $interval = filter_var($values['interval'] ?? '', FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 5, 'max_range' => 1440]]);
                $path = is_string($values['path'] ?? null) ? strtoupper(trim($values['path'])) : '';
                if ($interval === false || ($path !== ''
                    && !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?(?:, *[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?){0,7}$/D', $path))) {
                    return null;
                }
                $settings['beacon_ports'][$number] = ['interval' => $interval, 'path' => str_replace(' ', '', $path)];
            }
            if ($port['transmit'] && (in_array((string) $number, $messagePorts, true) || in_array($number, $messagePorts, true))) {
                $settings['message_ports'][] = $number;
            }
        }
        if ($settings['beacon_enabled'] && ($settings['beacon_latitude'] === '' || $settings['beacon_longitude'] === ''
            || !$settings['beacon_ports'])) {
            return null;
        }
        return $settings;
    }

    public static function render(array $settings, array $ports): void
    {
        $name = 'cm_fido_aprs_settings';
        ?>
        <h2><?php esc_html_e('Station beaconing', 'anything-goes-bbs'); ?></h2>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name . '[beacon_enabled]'); ?>" value="1" <?php checked($settings['beacon_enabled']); ?>>
            <?php esc_html_e('Transmit station position beacons', 'anything-goes-bbs'); ?></label></p>
        <?php foreach ([
            'beacon_latitude' => __('Latitude (decimal degrees)', 'anything-goes-bbs'),
            'beacon_longitude' => __('Longitude (decimal degrees)', 'anything-goes-bbs'),
            'beacon_symbol' => __('APRS symbol table and code', 'anything-goes-bbs'),
            'beacon_comment' => __('Beacon comment', 'anything-goes-bbs'),
        ] as $field => $label): ?>
            <p><label for="<?php echo esc_attr($field); ?>"><?php echo esc_html($label); ?></label>
                <input id="<?php echo esc_attr($field); ?>" name="<?php echo esc_attr($name . '[' . $field . ']'); ?>"
                    value="<?php echo esc_attr($settings[$field]); ?>"></p>
        <?php endforeach; ?>
        <table class="widefat">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Port', 'anything-goes-bbs'); ?></th>
                <th scope="col"><?php esc_html_e('Station beacon', 'anything-goes-bbs'); ?></th>
                <th scope="col"><?php esc_html_e('Interval (minutes)', 'anything-goes-bbs'); ?></th>
                <th scope="col"><?php esc_html_e('Digipeater path', 'anything-goes-bbs'); ?></th>
                <th scope="col"><?php esc_html_e('APRS messaging', 'anything-goes-bbs'); ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ($ports as $number => $port):
                    $base = $name . '[beacon_ports][' . $number . ']';
                    $beacon = $settings['beacon_ports'][$number] ?? [];
                    ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($port['label']); ?></th>
                        <td><input type="checkbox" aria-label="<?php echo esc_attr(sprintf(/* translators: Packet port number. */ __('Station beacon on port %d', 'anything-goes-bbs'), $number)); ?>" name="<?php echo esc_attr($base . '[enabled]'); ?>"
                            value="1" <?php checked((bool) $beacon); ?> <?php disabled(!$port['transmit']); ?>></td>
                        <td><input type="number" aria-label="<?php echo esc_attr(sprintf(/* translators: Packet port number. */ __('Beacon interval on port %d', 'anything-goes-bbs'), $number)); ?>" min="5" max="1440" name="<?php echo esc_attr($base . '[interval]'); ?>"
                            value="<?php echo esc_attr((string) ($beacon['interval'] ?? 30)); ?>" <?php disabled(!$port['transmit']); ?>></td>
                        <td><input type="text" aria-label="<?php echo esc_attr(sprintf(/* translators: Packet port number. */ __('Digipeater path on port %d', 'anything-goes-bbs'), $number)); ?>" name="<?php echo esc_attr($base . '[path]'); ?>"
                            value="<?php echo esc_attr((string) ($beacon['path'] ?? '')); ?>" maxlength="87" <?php disabled(!$port['transmit']); ?>></td>
                        <td><input type="checkbox" aria-label="<?php echo esc_attr(sprintf(/* translators: Packet port number. */ __('APRS messaging on port %d', 'anything-goes-bbs'), $number)); ?>" name="<?php echo esc_attr($name . '[message_ports][]'); ?>"
                            value="<?php echo esc_attr((string) $number); ?>" <?php checked(in_array($number, $settings['message_ports'], true)); ?> <?php disabled(!$port['transmit']); ?>></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description"><?php esc_html_e('Leave a beacon path blank for direct transmission. Select each messaging port under Receive ports to receive replies and acknowledgments.', 'anything-goes-bbs'); ?></p>
        <?php
    }
}
