<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-kiss-port-status.php';
require_once __DIR__ . '/class-cm-fido-rf-beacon.php';

/** Persistent configuration for TCP radio ports. */
final class CM_FIDO_KISS_Port_Settings
{
    public const OPTION_NAME = 'cm_fido_kiss_ports';
    private const ACTION = 'cm_fido_save_kiss_port';

    public static function init(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_action('admin_post_cm_fido_rf_beacon', [self::class, 'send_beacon']);
    }

    public static function ports(): array
    {
        $ports = get_option(self::OPTION_NAME, []);
        if (!is_array($ports)) {
            return [];
        }
        ksort($ports, SORT_NUMERIC);
        return $ports;
    }

    public static function stateDirectory(): string
    {
        return defined('CM_FIDO_KISS_STATE_DIR') ? (string) CM_FIDO_KISS_STATE_DIR : '/var/lib/cm-fido-kiss';
    }

    public static function liveStatus(): array
    {
        $path = self::stateDirectory() . '/status.json';
        $contents = @file_get_contents($path, false, null, 0, 524288);
        $snapshot = is_string($contents) ? json_decode($contents, true) : null;
        $updated = is_array($snapshot) && is_string($snapshot['updated_at'] ?? null) ? strtotime($snapshot['updated_at']) : false;
        if ($updated === false || $updated < time() - 10 || empty($snapshot['running']) || !is_array($snapshot['ports'] ?? null)) {
            return [];
        }
        return array_column(array_filter($snapshot['ports'], 'is_array'), null, 'port');
    }

    private static function numberFields(): array
    {
        return [
            'portnum' => ['PORTNUM', 3, 255, 3, 1, __('Unique logical packet port. Ports 1 and 2 are reserved.', 'cm-fido')],
            'tcpport' => ['TCPPORT', 1, 65535, 8001, 1, __('TCP listener for the selected driver.', 'cm-fido')],
            'channel' => ['CHANNEL', 0, 15, 0, 1, __('Zero-based channel on the selected listener. KISS A=0, B=1, C=2. For AGWPE, use the radio port index.', 'cm-fido')],
            'paclen' => ['PACLEN', 1, 255, 80, 1, __('AX.25 information payload size in bytes.', 'cm-fido')],
            'maxframe' => ['MAXFRAME', 1, 7, 6, 1, __('Outstanding I-frames in a modulo-8 link.', 'cm-fido')],
            'frack' => ['FRACK', 1, 6553500, 10000, 1, __('AX.25 acknowledgment timeout in milliseconds.', 'cm-fido')],
            'resptime' => ['RESPTIME', 0, 6553500, 3000, 1, __('AX.25 delayed acknowledgment interval in milliseconds. Zero means immediate.', 'cm-fido')],
            'retries' => ['RETRIES', 0, 255, 5, 1, __('AX.25 retransmission limit.', 'cm-fido')],
            'txdelay' => ['TXDELAY', 0, 2550, 100, 10, __('Radio key-up lead time in milliseconds.', 'cm-fido')],
            'txtail' => ['TXTAIL', 0, 2550, 100, 10, __('Radio transmit tail in milliseconds.', 'cm-fido')],
            'slottime' => ['SLOTTIME', 0, 2550, 100, 10, __('Channel access slot interval in milliseconds.', 'cm-fido')],
            'persist' => ['PERSIST', 0, 255, 64, 1, __('Radio channel access persistence byte.', 'cm-fido')],
            'quality' => ['QUALITY', 0, 255, 0, 1, __('Reserved for NET/ROM support. Zero disables NET/ROM on this port.', 'cm-fido')],
            'digiport' => ['DIGIPORT', 0, 255, 0, 1, __('Zero uses the receiving radio port. Otherwise select another enabled transmit-capable radio port.', 'cm-fido')],
        ];
    }

    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
    }

    private static function integer($value, int $min, int $max): ?int
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value)) {
            return null;
        }
        $number = (int) $value;
        return $number >= $min && $number <= $max ? $number : null;
    }

    private static function endpoint(string $value): ?string
    {
        if (substr($value, 0, 1) === '[' && substr($value, -1) === ']') {
            $address = substr($value, 1, -1);
            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? null : inet_ntop(inet_pton($address));
        }
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return inet_ntop(inet_pton($value));
        }
        $hostname = strtolower(substr($value, -1) === '.' ? substr($value, 0, -1) : $value);
        if ($hostname === '' || strlen($hostname) > 253 || preg_match('/^[0-9.]+$/D', $hostname)) {
            return null;
        }
        return filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false ? null : $hostname;
    }

    /** @return array|WP_Error */
    private static function sanitize(array $input)
    {
        $driver = $input['driver'] ?? 'kiss';
        if (!in_array($driver, ['kiss', 'agw'], true)) {
            return new WP_Error('bad_driver', __('Select a supported radio port driver.', 'cm-fido'));
        }
        $port = ['mheard' => 1, 'driver' => $driver];
        foreach (self::numberFields() as $key => [$label, $min, $max, $default, $step]) {
            $value = self::integer($input[$key] ?? null, $min, $max);
            if ($value === null || $value % $step !== 0) {
                return new WP_Error('bad_number', sprintf(
                    /* translators: 1: field name. 2: minimum. 3: maximum. 4: increment. */
                    __('%1$s must be between %2$d and %3$d in increments of %4$d.', 'cm-fido'),
                    $label, $min, $max, $step
                ));
            }
            $port[$key] = $value;
        }
        $address = self::endpoint(self::text($input, 'host'));
        if ($address === null) {
            return new WP_Error('bad_host', __('Enter a DNS hostname, IPv4 address, or IPv6 address for the modem.', 'cm-fido'));
        }
        $port['host'] = $address;
        $label = sanitize_text_field(self::text($input, 'id'));
        $port['id'] = wp_html_excerpt($label, 80);

        foreach (['enabled', 'listen_only', 'apply_kiss_settings', 'fulldup', 'enable_unproto', 'enable_digipeating', 'beacon_mail'] as $key) {
            $port[$key] = self::text($input, $key) === '1' ? 1 : 0;
        }
        $digiflag = self::text($input, 'digiflag');
        if (!in_array($digiflag, ['0', '1', '-1'], true) || $port['digiport'] === 2 || $port['digiport'] === $port['portnum']
            || ($port['enable_digipeating'] && $port['digiport'] === 1)) {
            return new WP_Error('bad_digipeat', __('Use a valid digipeating mode and DIGIPORT 0 for this port or another radio port.', 'cm-fido'));
        }
        $port['digiflag'] = (int) $digiflag;

        $path = self::parseUnproto(self::text($input, 'unproto'));
        if ($path === null) {
            return new WP_Error('bad_unproto', __('UNPROTO accepts a destination callsign and up to eight comma-separated digipeater callsigns.', 'cm-fido'));
        }
        $port['unproto'] = implode(',', $path);
        return $port;
    }

    public static function parseUnproto(string $text): ?array
    {
        $text = strtoupper(trim($text));
        $path = $text === '' ? [] : array_map('trim', explode(',', $text));
        if (count($path) > 9 || preg_grep('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $path, PREG_GREP_INVERT)) {
            return null;
        }
        return array_map(static fn(string $call): string => preg_replace('/-0$/D', '', $call), $path);
    }

    public static function save(): void
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!current_user_can('manage_options') || empty($system['enable_packet_mail'])) {
            wp_die(esc_html__('You do not have permission to configure radio ports.', 'cm-fido'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The existing port must pass the bounded integer validator.
        $original = self::integer($_POST['original_port'] ?? null, 0, 255);
        $ports = self::ports();
        $previous = $ports;
        if ($original === null || ($original !== 0 && !isset($ports[$original]))) {
            self::redirect(__('This radio port is no longer available. Reload the settings and try again.', 'cm-fido'));
        }
        if (isset($_POST['remove_kiss_port']) && $original !== 0) {
            unset($ports[$original]);
        } else {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
            $input = isset($_POST['kiss_port']) && is_array($_POST['kiss_port']) ? wp_unslash($_POST['kiss_port']) : [];
            $port = self::sanitize($input);
            if (is_wp_error($port)) {
                self::redirect($port->get_error_message());
            }
            $number = $port['portnum'];
            unset($ports[$original]);
            if (isset($ports[$number])) {
                self::redirect(__('That logical port number is already in use.', 'cm-fido'));
            }
            foreach ($ports as $existing) {
                if (($existing['driver'] ?? 'kiss') === $port['driver'] && $existing['host'] === $port['host']
                    && $existing['tcpport'] === $port['tcpport'] && $existing['channel'] === $port['channel']) {
                    self::redirect(__('That hostname, TCP port, and channel for this driver already belong to another logical port.', 'cm-fido'));
                }
            }
            $ports[$number] = $port;
        }
        ksort($ports, SORT_NUMERIC);
        if ($ports !== $previous && !update_option(self::OPTION_NAME, $ports, false)) {
            self::redirect(__('The Radio port settings could not be saved.', 'cm-fido'));
        }
        self::redirect();
    }

    private static function redirect(string $error = ''): void
    {
        set_transient('cm_fido_kiss_notice_' . get_current_user_id(), ['error' => $error], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PAGE_SLUG . '#cm-fido-kiss-ports'));
        exit;
    }

    public static function send_beacon(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'cm-fido'), '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_rf_beacon');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Port numbers use the bounded integer parser.
        $port = self::integer($_POST['beacon_port'] ?? null, 3, 255) ?? 0;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The selected value is validated as an available beacon type.
        $type = is_string($_POST['beacon_type'] ?? null) ? sanitize_key(wp_unslash($_POST['beacon_type'])) : '';
        $error = CM_FIDO_RF_Beacon::request($port, $type);
        set_transient('cm_fido_rf_beacon_notice_' . get_current_user_id(),
            ['error' => $error !== null, 'message' => $error ?? __('Beacon request queued for the radio worker.', 'cm-fido')],
            MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PAGE_SLUG . '#cm-fido-kiss-ports'));
        exit;
    }

    public static function render(): void
    {
        $noticeKey = 'cm_fido_kiss_notice_' . get_current_user_id();
        $notice = get_transient($noticeKey);
        if (is_array($notice)) {
            delete_transient($noticeKey);
        }
        $beacon_key = 'cm_fido_rf_beacon_notice_' . get_current_user_id();
        $beacon_notice = get_transient($beacon_key);
        if (is_array($beacon_notice)) {
            delete_transient($beacon_key);
        }
        $ports = self::ports();
        ?>
        <style>
            #cm-fido-kiss-ports form:has(.cm-fido-radio-driver option[value="agw"]:checked) .cm-fido-kiss-modem-settings,
            #cm-fido-kiss-ports form:has(.cm-fido-radio-driver option[value="kiss"]:checked) .cm-fido-agw-help {
                display: none;
            }
        </style>
        <section id="cm-fido-kiss-ports">
            <h2><?php esc_html_e('Radio Ports', 'cm-fido'); ?></h2>
            <?php if (is_array($notice)): ?>
                <div class="notice inline <?php echo $notice['error'] === '' ? 'notice-success' : 'notice-error'; ?>">
                    <p><?php echo esc_html($notice['error'] !== '' ? $notice['error'] : __('Radio port settings saved.', 'cm-fido')); ?></p>
                </div>
            <?php endif; ?>
            <?php if (is_array($beacon_notice)): ?>
                <div class="notice inline <?php echo !empty($beacon_notice['error']) ? 'notice-error' : 'notice-success'; ?>"><p><?php echo esc_html($beacon_notice['message']); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Configure each KISS or BPQtoAGW channel as a logical Port 3 or higher. The cm-fido-kiss worker loads saved cards when it starts.', 'cm-fido'); ?></p>
            <?php
            $status = self::liveStatus();
            foreach ($ports as $port) {
                self::renderCard($port, false, $status[$port['portnum']] ?? []);
            }
            for ($next = 3; $next <= 255 && isset($ports[$next]); $next++) {
                // Select the first unassigned logical port.
            }
            if ($next <= 255) {
                self::renderCard(['portnum' => $next], true);
            }
            ?>
        </section>
        <?php
    }

    private static function renderCard(array $port, bool $new = false, array $status = []): void
    {
        $original = $new ? 0 : (int) $port['portnum'];
        $prefix = 'cm-fido-kiss-' . $original . '-';
        $driver = $port['driver'] ?? 'kiss';
        $driverName = $driver === 'agw' ? __('BPQtoAGW', 'cm-fido') : __('TCP KISS', 'cm-fido');
        /* translators: 1: logical port number. 2: radio port driver. */
        $heading = $new ? __('Add radio port', 'cm-fido') : sprintf(__('Port %1$d: %2$s', 'cm-fido'), $original, $driverName);
        if (!$new && $port['id'] !== '') {
            $heading .= ' — ' . $port['id'];
        }
        ?>
        <details class="postbox">
            <summary class="inside"><?php echo esc_html($heading); ?></summary>
            <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="original_port" value="<?php echo esc_attr((string) $original); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <p><label><input type="checkbox" name="kiss_port[enabled]" value="1" <?php checked(!empty($port['enabled'])); ?>> <?php esc_html_e('Enable this radio port', 'cm-fido'); ?></label></p>

                <p><label><input type="checkbox" name="kiss_port[listen_only]" value="1" <?php checked(!empty($port['listen_only'])); ?>> <?php esc_html_e('Listen only', 'cm-fido'); ?></label></p>
                <p class="description"><?php esc_html_e('Receive and log AX.25 traffic while suppressing outbound radio frames and modem commands on this channel.', 'cm-fido'); ?></p>

                <h3><?php esc_html_e('Connection', 'cm-fido'); ?></h3>
                <p><label for="<?php echo esc_attr($prefix . 'driver'); ?>"><?php esc_html_e('Driver', 'cm-fido'); ?></label>
                    <select class="cm-fido-radio-driver" id="<?php echo esc_attr($prefix . 'driver'); ?>" name="kiss_port[driver]">
                        <option value="kiss" <?php selected($driver, 'kiss'); ?>><?php esc_html_e('KISS', 'cm-fido'); ?></option>
                        <option value="agw" <?php selected($driver, 'agw'); ?>><?php esc_html_e('BPQtoAGW (AGWPE TCP)', 'cm-fido'); ?></option>
                    </select></p>
                <p class="description cm-fido-agw-help"><?php esc_html_e('Enter the AGWPE TCP listener and configure modem timing on the AGWPE server.', 'cm-fido'); ?></p>
                <?php self::renderNumber($prefix, 'portnum', $port); ?>
                <p><label for="<?php echo esc_attr($prefix . 'id'); ?>"><?php esc_html_e('Port label (ID)', 'cm-fido'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'id'); ?>" name="kiss_port[id]" value="<?php echo esc_attr($port['id'] ?? ''); ?>" maxlength="80"></p>
                <p><label for="<?php echo esc_attr($prefix . 'host'); ?>"><?php esc_html_e('Modem hostname or IP address', 'cm-fido'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'host'); ?>" name="kiss_port[host]" value="<?php echo esc_attr($port['host'] ?? ''); ?>" maxlength="253" required></p>
                <?php
                self::renderNumber($prefix, 'tcpport', $port);
                self::renderNumber($prefix, 'channel', $port);
                ?>
                <?php if (!$new) {
                    self::renderStatus($port, $status);
                } ?>
                <p><strong><?php esc_html_e('MHEARD', 'cm-fido'); ?></strong> <?php esc_html_e('Persistent heard logging is enabled for every radio port.', 'cm-fido'); ?></p>

                <h3><?php esc_html_e('AX.25 link and timing', 'cm-fido'); ?></h3>
                <?php foreach (['paclen', 'maxframe', 'frack', 'resptime', 'retries'] as $key) {
                    self::renderNumber($prefix, $key, $port);
                } ?>

                <div class="cm-fido-kiss-modem-settings">
                    <h3><?php esc_html_e('Modem transmit settings', 'cm-fido'); ?></h3>
                    <p><label><input type="checkbox" name="kiss_port[apply_kiss_settings]" value="1" <?php checked(!empty($port['apply_kiss_settings'])); ?>> <?php esc_html_e('Apply these KISS parameters on each connection. Leave unchecked to use Dire Wolf settings.', 'cm-fido'); ?></label></p>
                    <?php foreach (['txdelay', 'txtail', 'slottime', 'persist'] as $key) {
                        self::renderNumber($prefix, $key, $port);
                    } ?>
                    <p><label><input type="checkbox" name="kiss_port[fulldup]" value="1" <?php checked(!empty($port['fulldup'])); ?>> <?php esc_html_e('Full duplex (FULLDUP)', 'cm-fido'); ?></label></p>
                </div>

                <h3><?php esc_html_e('RF features', 'cm-fido'); ?></h3>
                <?php self::renderNumber($prefix, 'quality', $port); ?>
                <p><label><input type="checkbox" name="kiss_port[enable_digipeating]" value="1" <?php checked(!empty($port['enable_digipeating'])); ?>> <?php esc_html_e('Enable explicit-path digipeating', 'cm-fido'); ?></label></p>
                <p><label for="<?php echo esc_attr($prefix . 'digiflag'); ?>"><?php esc_html_e('DIGIFLAG', 'cm-fido'); ?></label>
                    <select id="<?php echo esc_attr($prefix . 'digiflag'); ?>" name="kiss_port[digiflag]">
                        <option value="0" <?php selected($port['digiflag'] ?? 0, 0); ?>><?php esc_html_e('Off', 'cm-fido'); ?></option>
                        <option value="1" <?php selected($port['digiflag'] ?? 0, 1); ?>><?php esc_html_e('Enabled', 'cm-fido'); ?></option>
                        <option value="-1" <?php selected($port['digiflag'] ?? 0, -1); ?>><?php esc_html_e('UI frames only', 'cm-fido'); ?></option>
                    </select></p>
                <?php self::renderNumber($prefix, 'digiport', $port); ?>
                <p><label><input type="checkbox" name="kiss_port[beacon_mail]" value="1" <?php checked(!empty($port['beacon_mail'])); ?>> <?php esc_html_e('Send Mail For beacons', 'cm-fido'); ?></label></p>
                <p><label><input type="checkbox" name="kiss_port[enable_unproto]" value="1" <?php checked(!empty($port['enable_unproto'])); ?>> <?php esc_html_e('Allow UNPROTO transmission', 'cm-fido'); ?></label></p>
                <p><label for="<?php echo esc_attr($prefix . 'unproto'); ?>"><?php esc_html_e('UNPROTO destination and path', 'cm-fido'); ?></label>
                    <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . 'unproto'); ?>" name="kiss_port[unproto]" value="<?php echo esc_attr($port['unproto'] ?? ''); ?>" maxlength="89"></p>

                <p>
                    <?php submit_button($new ? __('Add port', 'cm-fido') : __('Save port', 'cm-fido'), 'primary', 'submit', false); ?>
                    <?php if (!$new): ?>
                        <button type="submit" class="button button-link-delete" name="remove_kiss_port" value="1" formnovalidate><?php esc_html_e('Remove port', 'cm-fido'); ?></button>
                    <?php endif; ?>
                </p>
            </form>
            <?php if (!$new):
                $choices = CM_FIDO_RF_Beacon::choices($port, $status); ?>
                <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="cm_fido_rf_beacon">
                    <input type="hidden" name="beacon_port" value="<?php echo esc_attr((string) $original); ?>">
                    <?php wp_nonce_field('cm_fido_rf_beacon'); ?>
                    <?php if ($choices): ?>
                        <label><?php esc_html_e('Beacon type', 'cm-fido'); ?>
                            <select name="beacon_type" required>
                                <option value=""><?php esc_html_e('Select a beacon', 'cm-fido'); ?></option>
                                <?php foreach ($choices as $key => $label): ?>
                                    <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                    <button type="submit" class="button" <?php disabled(!$choices); ?>><?php esc_html_e('Send Beacon Now', 'cm-fido'); ?></button>
                    <?php if (!$choices): ?>
                        <p class="description"><?php esc_html_e('Requires a connected transmit-enabled port with an enabled beacon.', 'cm-fido'); ?></p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </details>
        <?php
    }

    private static function renderStatus(array $port, array $status): void
    {
        if ($status !== [] && (($status['driver'] ?? 'kiss') !== ($port['driver'] ?? 'kiss')
            || ($status['host'] ?? '') !== $port['host']
            || ($status['tcpport'] ?? null) !== $port['tcpport'] || ($status['channel'] ?? null) !== $port['channel']
            || ($status['listen_only'] ?? null) !== !empty($port['listen_only']) || empty($port['enabled']))) {
            echo '<p>' . esc_html__('The worker is still using an earlier configuration for this port. Restart the KISS worker.', 'cm-fido') . '</p>';
            return;
        }
        $states = [
            'waiting' => __('Waiting to retry', 'cm-fido'),
            'resolving' => __('Resolving hostname', 'cm-fido'),
            'connecting' => __('Connecting', 'cm-fido'),
            'connected' => __('Connected', 'cm-fido'),
        ];
        $state = empty($port['enabled']) ? __('Disabled', 'cm-fido')
            : ($states[$status['connection_state'] ?? ''] ?? __('No recent worker status', 'cm-fido'));
        ?>
        <p><strong><?php esc_html_e('Connection status', 'cm-fido'); ?></strong> <?php echo esc_html($state); ?></p>
        <?php if (!empty($status['resolved_address'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: Resolved endpoint address. */ __('Resolved address: %s', 'cm-fido'), $status['resolved_address'])); ?></p>
        <?php endif; ?>
        <?php if (isset($status['retry_in_seconds'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: Seconds until the next retry. */ __('Next retry in %d seconds at the time of the snapshot.', 'cm-fido'), $status['retry_in_seconds'])); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['last_error'])): ?>
            <p><?php echo esc_html($status['last_error']); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['last_heard']['source'])): ?>
            <p><?php echo esc_html(sprintf(/* translators: 1: last-heard callsign. 2: reception time. */ __('Last heard: %1$s at %2$s', 'cm-fido'), $status['last_heard']['source'], $status['last_heard']['received_at'])); ?></p>
        <?php endif; ?>
        <?php if (!empty($status['mheard_error'])): ?>
            <p><?php echo esc_html($status['mheard_error']); ?></p>
        <?php endif;
    }

    private static function renderNumber(string $prefix, string $key, array $port): void
    {
        [$label, $min, $max, $default, $step, $description] = self::numberFields()[$key];
        $id = $prefix . $key;
        ?>
        <p>
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <input type="number" class="small-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr('kiss_port[' . $key . ']'); ?>"
                min="<?php echo esc_attr((string) $min); ?>" max="<?php echo esc_attr((string) $max); ?>"
                step="<?php echo esc_attr((string) $step); ?>" value="<?php echo esc_attr((string) ($port[$key] ?? $default)); ?>"
                aria-describedby="<?php echo esc_attr($id . '-description'); ?>" required>
            <span class="description" id="<?php echo esc_attr($id . '-description'); ?>"><?php echo esc_html($description); ?></span>
        </p>
        <?php
    }
}
