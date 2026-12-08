<?php
defined('ABSPATH') || exit;

/** Winlink account configuration and private mailbox storage. */
final class CM_FIDO_Winlink
{
    private const OPTION = 'cm_fido_winlink';
    private const SCHEMA = 'cm_fido_winlink_schema';

    public static function init(): void
    {
        add_action('admin_init', [self::class, 'install']);
        add_action('admin_post_cm_fido_winlink_settings', [self::class, 'saveSettings']);
        add_action('admin_post_cm_fido_winlink_account', [self::class, 'saveAccount']);
        add_action('admin_post_cm_fido_winlink_attachment', [self::class, 'download']);
    }

    private static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_winlink_' . $suffix;
    }

    public static function install(): void
    {
        global $wpdb;
        if (get_option(self::SCHEMA) === '1' || !current_user_can('manage_options')) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $accounts = self::table('accounts');
        $mail = self::table('messages');
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$accounts} (
            owner_key varchar(48) NOT NULL,
            enabled tinyint unsigned NOT NULL DEFAULT 0,
            ssids varchar(48) NOT NULL,
            secret text NOT NULL,
            last_poll_at datetime DEFAULT NULL,
            last_status varchar(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (owner_key)
        ) ENGINE=InnoDB {$collate};");
        dbDelta("CREATE TABLE {$mail} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            owner_key varchar(48) NOT NULL,
            mid varchar(12) NOT NULL,
            sender varchar(255) NOT NULL,
            subject varchar(255) NOT NULL,
            envelope longblob NOT NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY mailbox_mid (owner_key,mid)
        ) ENGINE=InnoDB {$collate};");
        foreach ([$accounts, $mail] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }
        }
        update_option(self::SCHEMA, '1', false);
    }

    public static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + [
            'poll' => 0, 'host' => '', 'port' => 8772, 'tls' => 0,
            'gateway' => 0, 'gateway_host' => '', 'gateway_port' => 8772, 'gateway_tls' => 0, 'gateway_call' => '', 'gateway_secret' => '',
            'relay_host' => '', 'relay_port' => 8772, 'relay_fallback' => 0,
        ];
    }

    public static function host(string $value): bool
    {
        return strlen($value) <= 253 && (bool) preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $value);
    }

    private static function call(string $value): string
    {
        $call = strtoupper(trim($value));
        return preg_match('/^[A-Z0-9]{1,10}$/D', $call) ? $call : '';
    }

    private static function ownerKey(string $call): string
    {
        $resolved = CM_FIDO_Packet_Users::resolve_personal_recipient($call);
        if (($resolved['status'] ?? '') === 'approved') {
            $id = (int) $resolved['user_id'];
            $profile = CM_FIDO_Packet_Users::terminal_profile($id);
            return $profile && self::call($profile->callsign) === $call ? 'wp:' . $id . ':' . $call : '';
        }
        if (($resolved['status'] ?? '') !== 'unmapped') {
            return '';
        }
        $identity = CM_FIDO_BPQ_Import::find_identity($call);
        if (!$identity || empty($identity->approved) || !empty($identity->wordpress_user_id)
            || !empty(CM_FIDO_BPQ_Import::profile_flags((int) $identity->source_flags)['excluded'])) {
            return '';
        }
        return 'bpq:' . (int) $identity->id . ':' . $call;
    }

    private static function owner(string $call): bool
    {
        if (!is_user_logged_in() || $call === '') {
            return false;
        }
        if (current_user_can('manage_options')) {
            return self::ownerKey($call) !== '';
        }
        $profile = CM_FIDO_Packet_Users::terminal_profile(get_current_user_id());
        return $profile && self::call($profile->callsign) === $call;
    }

    private static function mailboxOwner(string $call): bool
    {
        if (!self::owner($call)) {
            return false;
        }
        $key = self::ownerKey($call);
        return str_starts_with($key, 'bpq:') ? current_user_can('manage_options')
            : str_starts_with($key, 'wp:' . get_current_user_id() . ':');
    }

    private static function key(): ?string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            return null;
        }
        $parts = [];
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT'] as $name) {
            if (!defined($name) || !is_string(constant($name)) || strlen(constant($name)) < 32) {
                return null;
            }
            $parts[] = constant($name);
        }
        return hash_hkdf('sha256', implode("\0", $parts), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'cm-fido-winlink-v1');
    }

    private static function secret(string $submitted, string $stored, bool $clear): ?string
    {
        if ($clear) {
            return '';
        }
        if ($submitted === '') {
            return $stored;
        }
        $key = self::key();
        if ($key === null || !preg_match('/^[!-~]{1,128}$/D', $submitted)) {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($submitted, $nonce, $key));
    }

    public static function decrypt(string $cipher): ?string
    {
        $key = self::key();
        $bytes = base64_decode($cipher, true);
        if ($key === null || !is_string($bytes) || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        return $plain === false ? null : $plain;
    }

    private static function field(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
    }

    public static function saveSettings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_winlink_settings');
        $settings = self::settings();
        foreach (['poll', 'tls', 'gateway', 'gateway_tls', 'relay_fallback'] as $key) {
            $settings[$key] = self::field($key) === '1' ? 1 : 0;
        }
        foreach (['host', 'gateway_host', 'relay_host'] as $key) {
            $value = trim(self::field($key));
            if ($value !== '' && !self::host($value)) {
                wp_die('Enter a DNS name or IPv4 address.', '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$key] = $value;
        }
        foreach (['port', 'gateway_port', 'relay_port'] as $key) {
            $value = self::field($key);
            if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
                wp_die('Enter a TCP port from 1 to 65535.', '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$key] = (int) $value;
        }
        $gatewayInput = self::field('gateway_call');
        $settings['gateway_call'] = self::call($gatewayInput);
        $settings['gateway_secret'] = self::secret(self::field('secret'), $settings['gateway_secret'], self::field('clear') === '1');
        if ($settings['gateway_secret'] === null || ($gatewayInput !== '' && $settings['gateway_call'] === '')
            || ($settings['poll'] && $settings['host'] === '')
            || ($settings['gateway'] && ($settings['gateway_host'] === '' || $settings['gateway_call'] === '' || $settings['gateway_secret'] === ''))
            || ($settings['relay_fallback'] && $settings['relay_host'] === '')) {
            wp_die('Check the Winlink endpoint and credentials. Saving a new secret requires sodium and configured WordPress salts.', '', ['response' => 400, 'back_link' => true]);
        }
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    public static function renderSettings(): void
    {
        $settings = self::settings();
        echo '<section class="postbox" style="padding:1rem"><h2>Winlink CMS and RMS</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_winlink_settings">';
        wp_nonce_field('cm_fido_winlink_settings');
        foreach (['poll' => 'Allow per-account receive-only polling', 'gateway' => 'Enable authorized CMS gateway over direct Telnet',
            'tls' => 'Use verified TLS for mailbox polling', 'gateway_tls' => 'Use verified TLS for CMS gateway', 'relay_fallback' => 'Try RMS Relay when the gateway TCP connection fails'] as $field => $label) {
            echo '<p><label><input type="checkbox" name="' . esc_attr($field) . '" value="1"' . checked($settings[$field], 1, false) . '> ' . esc_html($label) . '</label></p>';
        }
        foreach (['host' => 'Mailbox polling host', 'port' => 'Mailbox polling port',
            'gateway_host' => 'CMS gateway host', 'gateway_port' => 'CMS gateway port', 'gateway_call' => 'Gateway callsign',
            'relay_host' => 'RMS Relay host', 'relay_port' => 'RMS Relay port'] as $field => $label) {
            echo '<p><label>' . esc_html($label) . ' <input name="' . esc_attr($field) . '" value="' . esc_attr((string) $settings[$field]) . '"></label></p>';
        }
        self::secretFields($settings['gateway_secret'] !== '', 'CMS gateway secret');
        submit_button('Save Winlink settings');
        echo '</form></section>';
    }

    private static function account(string $call): ?object
    {
        global $wpdb;
        if (get_option(self::SCHEMA) !== '1') {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('accounts') . ' WHERE owner_key=%s', self::ownerKey($call))) ?: null;
    }

    public static function saveAccount(): void
    {
        global $wpdb;
        $call = self::call(self::field('callsign'));
        check_admin_referer('cm_fido_winlink_account_' . $call);
        if (!self::owner($call) || get_option(self::SCHEMA) !== '1') {
            wp_die('Winlink account unavailable.', '', ['response' => 403]);
        }
        $ssids = self::ssids(self::field('ssids'));
        $account = self::account($call);
        $secret = self::secret(self::field('secret'), (string) ($account->secret ?? ''), self::field('clear') === '1');
        $enabled = self::field('enabled') === '1' && self::field('clear') !== '1';
        if ($ssids === null || $secret === null || ($enabled && $secret === '')) {
            wp_die('Enter SSIDs from 0 to 15 and a valid account secret before enabling polling.', '', ['response' => 400, 'back_link' => true]);
        }
        $table = self::table('accounts');
        if ($wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (owner_key,enabled,ssids,secret) VALUES (%s,%d,%s,%s)
             ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),ssids=VALUES(ssids),secret=VALUES(secret)",
            self::ownerKey($call), (int) $enabled, implode(',', $ssids), $secret
        )) === false) {
            wp_die('Could not save the Winlink account.', '', ['response' => 500, 'back_link' => true]);
        }
        wp_safe_redirect(wp_get_referer() ?: home_url('/cm-fido/packet/profile/'));
        exit;
    }

    public static function ssids(string $raw): ?array
    {
        $list = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        $ssids = [0];
        foreach ($list as $part) {
            if (!preg_match('/^(?:[0-9]|1[0-5])$/D', $part)) {
                return null;
            }
            $ssids[] = (int) $part;
        }
        return array_values(array_unique($ssids));
    }

    private static function secretFields(bool $saved, string $label): void
    {
        echo '<p><label>' . esc_html($label) . ' <input type="password" name="secret" maxlength="128" autocomplete="new-password"></label> ';
        echo esc_html($saved ? 'A secret is stored. Leave blank to keep it.' : 'No secret stored.') . '</p>';
        echo '<p><label><input type="checkbox" name="clear" value="1"> Clear stored secret</label></p>';
    }

    public static function renderAccount(string $call): void
    {
        $call = self::call($call);
        if (!self::owner($call)) {
            return;
        }
        $account = self::account($call);
        echo '<section><h3>Winlink account</h3><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="cm_fido_winlink_account"><input type="hidden" name="callsign" value="' . esc_attr($call) . '">';
        wp_nonce_field('cm_fido_winlink_account_' . $call);
        echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked(!empty($account->enabled), true, false) . '> Opt in to RMS polling for ' . esc_html($call) . '</label></p>';
        echo '<p><label>Additional SSIDs, separated by commas <input name="ssids" value="' . esc_attr((string) ($account->ssids ?? '0')) . '"></label></p>';
        self::secretFields(!empty($account->secret), 'Winlink account password');
        submit_button('Save Winlink account');
        echo '</form>';
        if ($account && $account->last_poll_at) {
            echo '<p>' . esc_html($account->last_poll_at . ' UTC · ' . $account->last_status) . '</p>';
        }
        if (self::mailboxOwner($call)) {
            self::renderMailbox($call);
        }
        echo '</section>';
    }

    public static function pollStatus(string $call): string
    {
        $call = self::call($call);
        $account = $call !== '' ? self::account($call) : null;
        return !$account || !$account->enabled ? 'RMS polling is disabled for this account.'
            : 'RMS polling enabled for ' . $call . '. Last result: ' . ($account->last_status ?: 'No poll recorded.');
    }

    private static function message(string $call, int $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('messages') . ' WHERE id=%d AND owner_key=%s', $id, self::ownerKey($call))) ?: null;
    }

    private static function renderMailbox(string $call): void
    {
        global $wpdb;
        if (get_option(self::SCHEMA) !== '1') {
            return;
        }
        $messages = $wpdb->get_results($wpdb->prepare(
            'SELECT id,mid,sender,subject,received_at FROM ' . self::table('messages') . ' WHERE owner_key=%s ORDER BY id DESC LIMIT 50', self::ownerKey($call)
        ));
        echo '<h4>Winlink inbox</h4>';
        foreach ((array) $messages as $item) {
            $itemId = (int) $item->id;
            $link = add_query_arg(['winlink_message' => $itemId], remove_query_arg('winlink_message'));
            echo '<p><a href="' . esc_url($link) . '">' . esc_html($item->subject ?: $item->mid) . '</a> · ' . esc_html($item->sender . ' · ' . $item->received_at . ' UTC') . '</p>';
            if (absint($_GET['winlink_message'] ?? 0) !== $itemId) {
                continue;
            }
            require_once dirname(__DIR__) . '/worker/class-cm-fido-winlink-b2.php';
            $message = self::message($call, $itemId);
            if (!$message) {
                continue;
            }
            $parsed = CM_FIDO_Winlink_B2::envelope($message->envelope, $message->mid);
            echo '<pre style="white-space:pre-wrap">' . esc_html($parsed['body']) . '</pre>';
            foreach ($parsed['files'] as $index => $file) {
                $url = wp_nonce_url(add_query_arg(['action' => 'cm_fido_winlink_attachment', 'call' => $call, 'id' => $itemId,
                    'part' => $index], admin_url('admin-post.php')), 'cm_fido_winlink_attachment_' . $itemId);
                echo '<p><a href="' . esc_url($url) . '">' . esc_html($file['name']) . '</a></p>';
            }
        }
    }

    public static function download(): void
    {
        $call = self::call(is_string($_GET['call'] ?? null) ? $_GET['call'] : '');
        $id = absint($_GET['id'] ?? 0);
        check_admin_referer('cm_fido_winlink_attachment_' . $id);
        $message = self::mailboxOwner($call) ? self::message($call, $id) : null;
        require_once dirname(__DIR__) . '/worker/class-cm-fido-winlink-b2.php';
        $parsed = $message ? CM_FIDO_Winlink_B2::envelope($message->envelope, $message->mid) : [];
        $file = $parsed['files'][absint($_GET['part'] ?? 0)] ?? null;
        if (!$file) {
            wp_die('Attachment unavailable.', '', ['response' => 404]);
        }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . (preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']) ?: 'attachment') . '"');
        echo $file['data'];
        exit;
    }

    public static function poll(string $call): int
    {
        global $wpdb;
        $call = self::call($call);
        $settings = self::settings();
        $packet = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $owner = self::ownerKey($call);
        $account = self::account($call);
        $secret = $account ? self::decrypt((string) $account->secret) : null;
        if (empty($packet['enable_packet_mail']) || empty($settings['poll']) || !self::host((string) $settings['host'])
            || $call === '' || !$account || !$account->enabled || $secret === null || $owner === '') {
            throw new RuntimeException('Winlink polling is disabled or this account is unavailable.');
        }
        $lock = 'cm-fido-winlink-' . substr(hash('sha256', $wpdb->prefix . ':' . $call), 0, 32);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            throw new RuntimeException('Winlink account is already polling or the database is unavailable.');
        }
        $stream = null;
        $result = 'poll failed';
        try {
            $stream = self::connect($settings['host'], (int) $settings['port'], !empty($settings['tls']));
            require_once dirname(__DIR__) . '/worker/class-cm-fido-winlink-b2.php';
            $table = self::table('messages');
            $exists = static function (string $mid) use ($wpdb, $table, $owner): bool {
                return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE owner_key=%s AND mid=%s", $owner, $mid));
            };
            $store = static function (string $mid, string $raw, array $parsed) use ($wpdb, $table, $call, $owner, $exists, $account): bool {
                $current = self::account($call);
                if (self::ownerKey($call) !== $owner || !$current || empty($current->enabled)
                    || $current->secret !== $account->secret || $current->ssids !== $account->ssids
                    || !CM_FIDO_Winlink_B2::addressedTo(
                        $parsed['headers'], $call, self::ssids($account->ssids) ?? [0]
                    )) {
                    return false;
                }
                return $wpdb->insert($table, ['owner_key' => $owner, 'mid' => $mid, 'envelope' => $raw,
                    'sender' => wp_check_invalid_utf8(substr($parsed['headers']['FROM'][0], 0, 255), true),
                    'subject' => wp_check_invalid_utf8(substr($parsed['headers']['SUBJECT'][0] ?? '', 0, 255), true), 'received_at' => gmdate('Y-m-d H:i:s')]) === 1
                    || $exists($mid);
            };
            $count = (new CM_FIDO_Winlink_Poll($stream))->receive($call, $secret, self::ssids($account->ssids) ?? [0], $exists, $store);
            $result = 'received ' . $count;
            return $count;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $wpdb->update(self::table('accounts'), ['last_poll_at' => gmdate('Y-m-d H:i:s'), 'last_status' => $result], ['owner_key' => $owner]);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function gateway(string $call): CM_FIDO_Winlink_Gateway
    {
        $settings = self::settings();
        $call = self::call($call);
        $packet = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $secret = self::decrypt((string) $settings['gateway_secret']);
        $gatewayCall = self::call((string) $settings['gateway_call']);
        if (empty($packet['enable_packet_mail']) || empty($settings['gateway'])
            || $call === '' || self::ownerKey($call) === '' || $secret === null || $gatewayCall === '') {
            throw new RuntimeException('Winlink CMS gateway is unavailable.');
        }
        $relay = false;
        try {
            $stream = self::connect($settings['gateway_host'], (int) $settings['gateway_port'], !empty($settings['gateway_tls']));
        } catch (RuntimeException $error) {
            if (empty($settings['relay_fallback']) || !empty($settings['gateway_tls'])) {
                throw $error;
            }
            $stream = self::connect($settings['relay_host'], (int) $settings['relay_port'], false);
            $relay = true;
        }
        require_once dirname(__DIR__) . '/worker/class-cm-fido-winlink-gateway.php';
        return new CM_FIDO_Winlink_Gateway($stream, $call, $gatewayCall, $secret, $relay);
    }

    public static function connect(string $host, int $port, bool $tls)
    {
        if (!self::host($host) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid Winlink endpoint.');
        }
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $stream = @stream_socket_client(($tls ? 'tls://' : 'tcp://') . $host . ':' . $port,
            $code, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if (!$stream) {
            throw new RuntimeException('Winlink TCP connection failed.');
        }
        return $stream;
    }
}
