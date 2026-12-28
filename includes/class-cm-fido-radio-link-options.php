<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

final class CM_FIDO_Radio_Link_Options
{
    private const OPTION = 'cm_fido_radio_link_options';

    public static function airtime(int $bytes, int $bitsPerSecond, int $packetLength = 128, bool $packet = true): ?int
    {
        if ($bitsPerSecond < 1 || $bytes < 1) {
            return null;
        }
        $frames = $packet ? (int) ceil($bytes / max(1, $packetLength)) : 0;
        return max(1, (int) ceil(($bytes + 24 * $frames) * 8 / $bitsPerSecond));
    }

    private static function ports(): array
    {
        return [1 => ['id' => 'AX/IP', 'driver' => 'axip']] + array_filter(
            CM_FIDO_KISS_Port_Settings::ports(),
            static fn(array $card): bool => !empty($card['enabled']) && in_array($card['driver'] ?? 'kiss', ['kiss', 'agw', 'vara'], true)
        );
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options') || empty(get_option(CM_FIDO_Settings::OPTION_NAME, [])['enable_packet_mail'])) {
            wp_die('Sysop access required.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_radio_link_options');
        $port = isset($_POST['port']) ? filter_var(wp_unslash($_POST['port']), FILTER_VALIDATE_INT) : false;
        $card = self::ports()[$port] ?? null;
        if (!$card) {
            wp_die('Unknown or disabled port.', '', ['response' => 400]);
        }
        $number = static function (string $key, int $min, int $max): int {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This local closure runs only after the save action's nonce check.
            $value = isset($_POST[$key]) ? filter_var(wp_unslash($_POST[$key]), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;
            if ($value === false) {
                wp_die('Enter a value within the displayed limits.', '', ['response' => 400]);
            }
            return $value;
        };
        $driver = $card['driver'] ?? 'kiss';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The complete callsign is checked against the AX.25 syntax below.
        $peer = is_string($_POST['trace_peer'] ?? null) ? strtoupper(trim(wp_unslash($_POST['trace_peer']))) : '';
        $peer = preg_replace('/-0$/D', '', $peer);
        if ($peer !== '' && ($driver === 'vara' || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $peer))) {
            wp_die('Enter a valid AX.25 peer callsign.', '', ['response' => 400]);
        }
        $rate = $number('rate', 0, 1000000);
        $enabled = in_array($driver, ['axip', 'kiss', 'agw'], true) && isset($_POST['yapp']);
        if ($enabled && $rate < 1) {
            wp_die('Set a link bit rate before enabling YAPP.', '', ['response' => 400]);
        }
        update_option(self::OPTION . '_' . $port, [
            'rate' => $rate, 'yapp' => $enabled, 'max_bytes' => $driver === 'vara' ? 0 : $number('max_bytes', 1, 262144),
            'max_seconds' => $driver === 'vara' ? 0 : $number('max_seconds', 1, 300), 'trace_peer' => $peer,
            'trace_until' => $peer === '' ? 0 : time() + 600,
        ], false);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-forwarding#bbs-radio-links'));
        exit;
    }

    public static function configured(int $port, bool $refresh = false): array
    {
        if ($refresh) {
            wp_cache_delete(self::OPTION . '_' . $port, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        return (array) get_option(self::OPTION . '_' . $port, []);
    }

    public static function render(): void
    {
        echo '<details id="bbs-radio-links"><summary>Link bit rates, YAPP and trace capture</summary>';
        echo '<p>Use the actual or conservative effective link bit rate. Zero leaves airtime unknown. YAPP is opt-in, uses the existing caller login, and requires a worker restart to enable a new radio listener. Payload capture lasts ten minutes for a single peer. Leave the field blank to disable it.</p>';
        foreach (self::ports() as $port => $card) {
            $options = self::configured((int) $port);
            $packet = ($card['driver'] ?? 'kiss') !== 'vara';
            $capturing = $packet && (int) ($options['trace_until'] ?? 0) > time();
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><fieldset><legend>'
                . esc_html('Port ' . $port . ' · ' . ($card['id'] ?? 'Radio')) . '</legend>';
            echo '<input type="hidden" name="action" value="cm_fido_radio_link_options"><input type="hidden" name="port" value="' . (int) $port . '">';
            wp_nonce_field('cm_fido_radio_link_options');
            echo '<label>Link bit rate <input type="number" name="rate" min="0" max="1000000" required value="' . (int) ($options['rate'] ?? 0) . '"></label> ';
            if ($packet) {
                echo '<label><input type="checkbox" name="yapp" ' . checked(!empty($options['yapp']), true, false) . '> Enable YAPP downloads</label> ';
                echo '<label>YAPP file limit (bytes) <input type="number" name="max_bytes" min="1" max="262144" required value="' . (int) (($options['max_bytes'] ?? 0) ?: 16384) . '"></label> ';
                echo '<label>YAPP estimated airtime limit (seconds) <input type="number" name="max_seconds" min="1" max="300" required value="' . (int) (($options['max_seconds'] ?? 0) ?: 120) . '"></label> ';
                echo '<label>Trace payload peer <input name="trace_peer" maxlength="9" value="' . esc_attr($capturing ? $options['trace_peer'] : '') . '"></label> ';
                if ($capturing) {
                    echo esc_html('Capture until ' . gmdate('H:i:s', (int) $options['trace_until']) . ' UTC') . ' ';
                }
            }
            echo '<button class="button" type="submit">Save port link options</button></fieldset></form>';
        }
        echo '</details>';
    }
}
