<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_ISP_Settings
{
    private const OPTION = 'cm_fido_isp_settings';
    private const STATUS = 'cm_fido_isp_worker_status';
    private const ACTION = 'cm_fido_save_isp_settings';

    public static function init(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    public static function saved(): ?array
    {
        $settings = get_option(self::OPTION, null);
        return is_array($settings) && array_key_exists('enabled', $settings) ? $settings : null;
    }

    public static function senderCalls(): array
    {
        $settings = self::saved();
        if ($settings === null) {
            $legacy = defined('CM_FIDO_ISP_SEND_CALLS') ? CM_FIDO_ISP_SEND_CALLS : [];
            return is_array($legacy) ? $legacy : [];
        }
        return !empty($settings['enabled']) && !empty($settings['smtp']['enabled'])
            ? (array) ($settings['send_calls'] ?? []) : [];
    }

    /** The worker reads one settings snapshot per invocation. */
    public static function workerConfig(): array
    {
        $saved = self::saved();
        if ($saved !== null) {
            foreach (['pop', 'smtp'] as $direction) {
                $saved[$direction]['password'] = self::decrypt((string) ($saved[$direction]['secret'] ?? ''));
            }
            $saved['smtp']['send_calls'] = (array) ($saved['send_calls'] ?? []);
            $saved['smtp']['reply_routes'] = !empty($saved['pop']['enabled']) && !empty($saved['pop']['shared'])
                ? (array) ($saved['pop']['routes'] ?? []) : [];
            return $saved;
        }

        $popHost = (string) getenv('ISP_POP_HOST');
        $smtpHost = (string) getenv('ISP_SMTP_HOST');
        return [
            'enabled' => $popHost !== '' || $smtpHost !== '',
            'pop' => [
                'enabled' => $popHost !== '',
                'host' => $popHost,
                'port' => (string) getenv('ISP_POP_PORT'),
                'user' => (string) getenv('ISP_POP_USER'),
                'password' => (string) getenv('ISP_POP_PASSWORD'),
                'recipient' => strtoupper(trim((string) getenv('ISP_POP_RECIPIENT'))),
                'delete' => getenv('ISP_POP_DELETE') === '1',
            ],
            'smtp' => [
                'enabled' => $smtpHost !== '',
                'host' => $smtpHost,
                'port' => (string) getenv('ISP_SMTP_PORT'),
                'user' => (string) getenv('ISP_SMTP_USER'),
                'password' => (string) getenv('ISP_SMTP_PASSWORD'),
                'from' => (string) getenv('ISP_SMTP_FROM'),
                'tls' => getenv('ISP_SMTP_TLS') ?: 'starttls',
            ],
        ];
    }

    public static function ready(string $direction, array $config): bool
    {
        if (!preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/iD', (string) ($config['host'] ?? ''))
            || ($config['user'] ?? '') === '' || ($config['password'] ?? '') === ''
            || self::port($direction, $config) === false) {
            return false;
        }
        if ($direction === 'smtp') {
            return CM_FIDO_ISP_Mail::address((string) ($config['from'] ?? ''))
                && in_array($config['tls'] ?? '', ['starttls', 'implicit'], true)
                && (!array_key_exists('send_calls', $config) || !empty($config['send_calls']));
        }
        if (!empty($config['shared'])) {
            return in_array($config['delivery_header'] ?? '', ['delivered-to', 'x-original-to', 'envelope-to'], true)
                && !empty($config['routes']);
        }
        return self::recipient((string) ($config['recipient'] ?? '')) !== null;
    }

    public static function recipient(string $call): ?array
    {
        if (!self::validCall($call)) {
            return null;
        }
        $recipient = CM_FIDO_Packet_Users::packetRecipient($call);
        $profile = !empty($recipient['packet_id']) ? (CM_FIDO_Terminal_Callers::packetSender($recipient['packet_id'])['profile'] ?? null)
            : CM_FIDO_Packet_Users::terminal_profile((int) ($recipient['user_id'] ?? 0));
        return ($recipient['status'] ?? '') === 'approved' && $profile
            && !empty($profile->permit_email) && $call === $profile->callsign ? $recipient : null;
    }

    /** One provider-confirmed envelope address per copy. No To/Cc or fallback routing. */
    public static function route(array $config, array $headers): ?array
    {
        if (empty($config['shared'])) {
            return self::recipient((string) ($config['recipient'] ?? ''));
        }
        $header = $config['delivery_header'] ?? '';
        if (!in_array($header, ['delivered-to', 'x-original-to', 'envelope-to'], true)) {
            return null;
        }
        $value = trim((string) ($headers[$header] ?? ''));
        if (preg_match('/^<([^<>]+)>$/D', $value, $m)) {
            $value = $m[1];
        }
        $call = CM_FIDO_ISP_Mail::address($value) ? ($config['routes'][strtolower($value)] ?? '') : '';
        return self::recipient((string) $call);
    }

    /** Reject the entire route list rather than saving a partially ambiguous map. */
    public static function parse_routes(string $raw): ?array
    {
        if (strlen($raw) > 32768) {
            return null;
        }
        $routes = [];
        foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*(\S+)\s+([A-Za-z0-9-]+)\s*$/D', $line, $m)
                || !CM_FIDO_ISP_Mail::address($m[1]) || !self::validCall(strtoupper($m[2]))
                || isset($routes[strtolower($m[1])]) || count($routes) >= 250) {
                return null;
            }
            $routes[strtolower($m[1])] = strtoupper($m[2]);
        }
        return $routes;
    }

    public static function port(string $direction, array $config): int|false
    {
        $value = (string) ($config['port'] ?? '');
        if ($value === '') {
            return $direction === 'pop' ? 995 : (($config['tls'] ?? '') === 'implicit' ? 465 : 587);
        }
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    }

    public static function recordRun(array $results): void
    {
        update_option(self::STATUS, ['time' => time(), 'results' => $results], false);
    }

    private static function key(): ?string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            return null;
        }
        $salts = [];
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT'] as $name) {
            if (!defined($name) || !is_string(constant($name)) || strlen(constant($name)) < 32) {
                return null;
            }
            $salts[] = constant($name);
        }
        return hash_hkdf('sha256', implode("\0", $salts), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'cm-fido-isp-v1');
    }

    private static function decrypt(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        $key = self::key();
        $encoded = base64_decode($secret, true);
        if ($key === null || $encoded === false
            || strlen($encoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }
        $nonce = substr($encoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($encoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        return $plain === false ? '' : $plain;
    }

    private static function validCall(string $value): bool
    {
        return (bool) preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $value);
    }

    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage ISP Mail.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $input = wp_unslash($_POST);
        $old = self::saved() ?? [];
        $settings = ['enabled' => self::field($input, 'enabled') === '1', 'send_calls' => []];
        foreach (['pop', 'smtp'] as $direction) {
            $fields = is_array($input[$direction] ?? null) ? $input[$direction] : [];
            $saved = [
                'enabled' => self::field($fields, 'enabled') === '1',
                'secret' => (string) ($old[$direction]['secret'] ?? ''),
            ];
            foreach (['host' => 253, 'port' => 5, 'user' => 254] as $name => $limit) {
                $saved[$name] = substr(trim(sanitize_text_field(self::field($fields, $name))), 0, $limit);
            }
            $password = self::field($fields, 'password');
            if (self::field($fields, 'clear_password') === '1') {
                $saved['secret'] = '';
            } elseif ($password !== '') {
                $key = self::key();
                if ($key === null || strlen($password) > 512 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
                    wp_die(esc_html__('ISP Mail settings were not saved. Password storage requires PHP sodium, stable WordPress keys and salts, and a single-line password of at most 512 bytes.', 'anything-goes-bbs'), '', ['response' => 400]);
                }
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $saved['secret'] = base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $key));
            }
            $settings[$direction] = $saved;
        }

        $pop = (array) ($input['pop'] ?? []);
        $smtp = (array) ($input['smtp'] ?? []);
        $settings['pop']['recipient'] = strtoupper(trim(self::field($pop, 'recipient')));
        $settings['pop']['delete'] = self::field($pop, 'delete') === '1';
        $settings['pop']['shared'] = self::field($pop, 'shared') === '1';
        $header = self::field($pop, 'delivery_header');
        $routes = self::parse_routes(self::field($pop, 'routes'));
        if ($routes === null || ($settings['pop']['shared'] && (!$routes
            || !in_array($header, ['delivered-to', 'x-original-to', 'envelope-to'], true)))) {
            wp_die(esc_html__('ISP Mail settings were not saved. Enter unique address CALLSIGN mappings and select the trusted provider delivery header for shared mode.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $settings['pop']['delivery_header'] = $header;
        $settings['pop']['routes'] = $routes;
        $settings['smtp']['from'] = sanitize_email(self::field($smtp, 'from'));
        $settings['smtp']['tls'] = self::field($smtp, 'tls') === 'implicit' ? 'implicit' : 'starttls';
        $calls = is_array($input['send_calls'] ?? null) ? $input['send_calls'] : [];
        $settings['send_calls'] = array_values(array_unique(array_filter($calls,
            static fn($call): bool => is_string($call) && self::validCall($call)
        )));

        if (!update_option(self::OPTION, $settings, false) && self::saved() !== $settings) {
            wp_die(esc_html__('Could not save the ISP Mail settings.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        wp_safe_redirect(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::PAGE_SLUG . '&isp_saved=1#cm-fido-isp-mail'));
        exit;
    }

    public static function render(): void
    {
        global $wpdb;
        $saved = self::saved();
        $table = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $approved = (array) $wpdb->get_col(
            $wpdb->prepare("SELECT p.callsign FROM %i p INNER JOIN %i u ON u.ID=p.user_id
             WHERE p.approval_status='approved' AND p.callsign<>'' AND p.excluded=0
             ORDER BY p.callsign", $table, $wpdb->users)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Resolve current native mail senders for the settings screen.
        $native = $wpdb->get_col($wpdb->prepare("SELECT callsign FROM %i WHERE wordpress_user_id IS NULL
            AND approved=1 AND caller_state IN ('','approved') AND (source_flags & 1)=0 AND callsign<>''",
            CM_FIDO_BPQ_Import::users_table()));
        $approved = array_unique(array_merge($approved,(array)$native));
        sort($approved);
        $sendCalls = (array) ($saved['send_calls'] ?? []);
        $status = (array) get_option(self::STATUS, []);
        $labels = [
            'disabled' => __('Disabled', 'anything-goes-bbs'),
            'needs_configuration' => __('Needs configuration', 'anything-goes-bbs'),
            'completed' => __('Completed', 'anything-goes-bbs'),
            'delivery_errors' => __('Completed with delivery errors', 'anything-goes-bbs'),
            'failed' => __('Failed. Check the ISP service journal.', 'anything-goes-bbs'),
        ];
        $directions = ['pop' => __('Incoming POP3S', 'anything-goes-bbs'), 'smtp' => __('Outgoing SMTP', 'anything-goes-bbs')];
        $config = $saved !== null ? self::workerConfig() : [];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The redirect marker only opens the settings card and displays a notice.
        $show_saved_notice = isset($_GET['isp_saved']);
        ?>
        <details id="cm-fido-isp-mail" <?php if ($show_saved_notice) { echo 'open'; } ?>>
            <summary><?php esc_html_e('ISP Mail', 'anything-goes-bbs'); ?></summary>
            <?php if ($show_saved_notice) : ?>
                <p><?php esc_html_e('ISP Mail settings saved.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
            <?php if ($saved === null) : ?>
                <p><?php esc_html_e('Until you save this card, any existing server environment configuration remains in use. Saving this card makes WordPress the source of ISP Mail settings.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
            <?php if (!empty($status['time'])) : ?>
                <p><?php echo esc_html(sprintf(/* translators: Time of the last ISP worker run. */ __('Last worker run %s', 'anything-goes-bbs'), wp_date('Y-m-d H:i:s', (int) $status['time']))); ?></p>
            <?php else : ?>
                <p><?php esc_html_e('The ISP Mail worker has not reported a run. The server operator may need to install or start its timer.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <p><label><input type="checkbox" name="enabled" value="1" <?php checked(!empty($saved['enabled'])); ?>>
                    <?php esc_html_e('Enable ISP Mail', 'anything-goes-bbs'); ?></label></p>
                <?php foreach ($directions as $direction => $label) :
                    $fields = $saved[$direction] ?? [];
                    $result = $status['results'][$direction] ?? '';
                    ?>
                    <fieldset>
                        <legend><strong><?php echo esc_html($label); ?></strong></legend>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($direction . '[enabled]'); ?>" value="1" <?php checked(!empty($fields['enabled'])); ?>>
                            <?php echo esc_html(sprintf(/* translators: Name of the provider mail operation. */ __('Enable %s', 'anything-goes-bbs'), $label)); ?></label></p>
                        <?php if (!empty($saved['enabled']) && !empty($fields['enabled']) && !self::ready($direction, $config[$direction])) : ?>
                            <p><?php echo esc_html($labels['needs_configuration']); ?></p>
                        <?php endif; ?>
                        <?php if (isset($labels[$result])) : ?>
                            <p><?php echo esc_html(sprintf(/* translators: Result of the last worker run. */ __('Last run result — %s', 'anything-goes-bbs'), $labels[$result])); ?></p>
                        <?php endif; ?>
                        <?php self::input($direction, 'host', __('Provider hostname', 'anything-goes-bbs'), $fields); ?>
                        <?php self::input($direction, 'port', __('Provider port (blank uses the TLS default)', 'anything-goes-bbs'), $fields); ?>
                        <?php self::input($direction, 'user', __('Provider account', 'anything-goes-bbs'), $fields); ?>
                        <p><label><?php esc_html_e('Provider password (leave blank to keep saved password)', 'anything-goes-bbs'); ?>
                            <input type="password" autocomplete="new-password" name="<?php echo esc_attr($direction . '[password]'); ?>"></label>
                            <label><input type="checkbox" name="<?php echo esc_attr($direction . '[clear_password]'); ?>" value="1">
                                <?php esc_html_e('Clear saved password', 'anything-goes-bbs'); ?></label></p>
                        <?php if ($direction === 'pop') : ?>
                            <p><label><?php esc_html_e('Approved packet recipient callsign', 'anything-goes-bbs'); ?>
                                <select name="pop[recipient]">
                                    <option value=""><?php esc_html_e('Select a callsign', 'anything-goes-bbs'); ?></option>
                                    <?php self::callOptions($approved, [(string) ($fields['recipient'] ?? '')]); ?>
                                </select></label></p>
                            <p><label><input type="checkbox" name="pop[shared]" value="1" <?php checked(!empty($fields['shared'])); ?>>
                                <?php esc_html_e('Shared inbound mailbox (use mappings instead of the single recipient)', 'anything-goes-bbs'); ?></label></p>
                            <p><label><?php esc_html_e('Trusted provider envelope recipient header', 'anything-goes-bbs'); ?>
                                <select name="pop[delivery_header]">
                                    <?php foreach (['delivered-to', 'x-original-to', 'envelope-to'] as $header) : ?>
                                        <option value="<?php echo esc_attr($header); ?>" <?php selected($fields['delivery_header'] ?? 'delivered-to', $header); ?>><?php echo esc_html($header); ?></option>
                                    <?php endforeach; ?>
                                </select></label></p>
                            <p><?php esc_html_e('Enable shared mode only if your provider supplies exactly one authoritative envelope header per delivered copy and removes sender-supplied versions. To/Cc are never used. Unknown, duplicate or unapproved recipients remain upstream.', 'anything-goes-bbs'); ?></p>
                            <p><label><?php esc_html_e('Shared mailbox routes (one address CALLSIGN per line; case-insensitive addresses)', 'anything-goes-bbs'); ?><br>
                                <textarea name="pop[routes]" rows="6" class="large-text code"><?php
                                    foreach ((array) ($fields['routes'] ?? []) as $address => $call) {
                                        echo esc_textarea($address . ' ' . $call . "\n");
                                    }
                                ?></textarea></label></p>
                            <p><label><input type="checkbox" name="pop[delete]" value="1" <?php checked(!empty($fields['delete'])); ?>>
                                <?php esc_html_e('Delete provider copies after successful import', 'anything-goes-bbs'); ?></label></p>
                        <?php else : ?>
                            <?php self::input($direction, 'from', __('Authorized From address', 'anything-goes-bbs'), $fields); ?>
                            <p><label><?php esc_html_e('SMTP encryption', 'anything-goes-bbs'); ?>
                                <select name="smtp[tls]">
                                    <option value="starttls" <?php selected($fields['tls'] ?? 'starttls', 'starttls'); ?>>STARTTLS</option>
                                    <option value="implicit" <?php selected($fields['tls'] ?? '', 'implicit'); ?>><?php esc_html_e('Implicit TLS', 'anything-goes-bbs'); ?></option>
                                </select></label></p>
                            <p><label><?php esc_html_e('Allowed sender callsigns', 'anything-goes-bbs'); ?><br>
                                <select name="send_calls[]" multiple size="5">
                                    <?php self::callOptions($approved, $sendCalls); ?>
                                </select></label></p>
                        <?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>
                <p><?php esc_html_e('Incoming routes require an approved callsign with Permit Email. For sending, authorize the callsign here and check Internet email on the user record.', 'anything-goes-bbs'); ?></p>
                <?php submit_button(__('Save ISP Mail', 'anything-goes-bbs')); ?>
            </form>
        </details>
        <?php
    }

    private static function callOptions(array $approved, array $selected): void
    {
        foreach (array_unique(array_merge($approved, $selected)) as $call) {
            if (self::validCall($call)) {
                printf('<option value="%s"%s>%s</option>', esc_attr($call),
                    in_array($call, $selected, true) ? ' selected' : '', esc_html($call));
            }
        }
    }

    private static function input(string $direction, string $key, string $label, array $fields): void
    {
        printf('<p><label>%s <input class="regular-text" name="%s" value="%s"></label></p>',
            esc_html($label), esc_attr($direction . '[' . $key . ']'), esc_attr((string) ($fields[$key] ?? '')));
    }
}
