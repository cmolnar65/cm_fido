<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-plain-text.php';

require_once __DIR__ . '/class-cm-fido-schema.php';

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
        add_action('admin_post_cm_fido_winlink_queue', [self::class, 'queue']);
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
        if (CM_FIDO_Schema::current(self::SCHEMA, '3') || !current_user_can('manage_options')) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $accounts = self::table('accounts');
        $mail = self::table('messages');
        $collate = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$accounts} (
            owner_key varchar(48) NOT NULL,
            enabled tinyint unsigned NOT NULL DEFAULT 0,
            ssids varchar(48) NOT NULL,
            secret text NOT NULL,
            last_poll_at datetime DEFAULT NULL,
            last_status varchar(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (owner_key)
        ) ENGINE=InnoDB {$collate};", self::SCHEMA, '3')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$mail} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            owner_key varchar(48) NOT NULL,
            mid varchar(12) NOT NULL,
            sender varchar(255) NOT NULL,
            subject varchar(255) NOT NULL,
            envelope longblob NOT NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY mailbox_mid (owner_key,mid)
        ) ENGINE=InnoDB {$collate};", self::SCHEMA, '3')) {
            return;
        }
        $partials = self::table('partials');
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$partials} (
            owner_key varchar(48) NOT NULL,
            endpoint varchar(64) NOT NULL,
            proposal varchar(40) NOT NULL,
            payload longblob NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (owner_key)
        ) ENGINE=InnoDB {$collate};", self::SCHEMA, '3')) {
            return;
        }
        $outbox = self::table('outbox');
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$outbox} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            owner_key varchar(48) NOT NULL,
            mid varchar(12) NOT NULL,
            subject varchar(128) NOT NULL,
            envelope_size int unsigned NOT NULL,
            compressed_payload longblob NOT NULL,
            state varchar(20) NOT NULL DEFAULT 'queued',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY mailbox_mid (owner_key,mid),
            KEY owner_state (owner_key,state,id)
        ) ENGINE=InnoDB {$collate};", self::SCHEMA, '3')) {
            return;
        }
        foreach ([$accounts, $mail, $partials, $outbox] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }
        }
        CM_FIDO_Schema::mark(self::SCHEMA, '3');
    }

    public static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + [
            'poll' => 0, 'outbound' => 0, 'redirect' => 0, 'rms_call' => '', 'host' => '', 'port' => 8772, 'tls' => 0,
            'gateway' => 0, 'gateway_host' => '', 'gateway_port' => 8772, 'gateway_tls' => 0, 'gateway_call' => '', 'gateway_secret' => '',
            'relay_host' => '', 'relay_port' => 8772, 'relay_fallback' => 0,
            'sync' => 0, 'sync_host' => '', 'sync_port' => 8772, 'sync_tls' => 0,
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
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Form handlers check nonces before acting and validate values according to their field, preserving message and secret bytes.
        return is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
    }

    public static function saveSettings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_winlink_settings');
        $settings = self::settings();
        foreach (['poll', 'outbound', 'redirect', 'tls', 'gateway', 'gateway_tls', 'relay_fallback', 'sync', 'sync_tls'] as $key) {
            $settings[$key] = self::field($key) === '1' ? 1 : 0;
        }
        foreach (['host', 'gateway_host', 'relay_host', 'sync_host'] as $key) {
            $value = trim(self::field($key));
            if ($value !== '' && !self::host($value)) {
                wp_die('Enter a DNS name or IPv4 address.', '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$key] = $value;
        }
        foreach (['port', 'gateway_port', 'relay_port', 'sync_port'] as $key) {
            $value = self::field($key);
            if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
                wp_die('Enter a TCP port from 1 to 65535.', '', ['response' => 400, 'back_link' => true]);
            }
            $settings[$key] = (int) $value;
        }
        $rms = strtoupper(trim(self::field('rms_call')));
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $reserved = array_map('strtoupper', [(string) ($packet['nodecall'] ?? ''), (string) ($packet['bbs_appl_call'] ?? ''),
            (string) ($packet['chat_appl_call'] ?? '')]);
        if ($rms !== '' && (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $rms)
            || in_array($rms, $reserved, true))) {
            wp_die('Choose a distinct RMS application callsign.', '', ['response' => 400, 'back_link' => true]);
        }
        $settings['rms_call'] = $rms;
        $gatewayInput = self::field('gateway_call');
        $settings['gateway_call'] = self::call($gatewayInput);
        $settings['gateway_secret'] = self::secret(self::field('secret'), $settings['gateway_secret'], self::field('clear') === '1');
        if ($settings['gateway_secret'] === null || ($gatewayInput !== '' && $settings['gateway_call'] === '')
            || ($settings['poll'] && $settings['host'] === '')
            || ($settings['gateway'] && ($settings['gateway_host'] === '' || $settings['gateway_call'] === '' || $settings['gateway_secret'] === ''))
            || ($settings['relay_fallback'] && $settings['relay_host'] === '')
            || ($settings['sync'] && ($settings['sync_host'] === '' || $settings['gateway_call'] === ''))) {
            wp_die('Check the Winlink endpoint and credentials. Saving a new secret requires sodium and configured WordPress salts.', '', ['response' => 400, 'back_link' => true]);
        }
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    public static function renderSettings(): void
    {
        $settings = self::settings();
        echo '<details id="bbs-winlink" class="postbox" style="padding:1rem"><summary><strong>' . esc_html__('Winlink CMS and RMS', 'anything-goes-bbs') . '</strong></summary>';
        echo '<p>' . esc_html__('Manual mailbox polling reports sanitized proposal and server-notice categories; opt-in receive-only CLI diagnostics report fixed notice indicators and ordered allowlisted labels. Account status shows the general result. Indicators are hints, not authentication confirmation. See the Winlink user and sysop guide.', 'anything-goes-bbs') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_winlink_settings">';
        wp_nonce_field('cm_fido_winlink_settings');
        foreach (['poll' => 'Allow per-account mailbox polling', 'outbound' => 'Allow explicit per-account Winlink submission',
            'redirect' => 'Allow Packet Personal Mail redirection to Winlink', 'gateway' => 'Enable authorized CMS gateway over direct Telnet',
            'tls' => 'Use verified TLS for mailbox polling', 'gateway_tls' => 'Use verified TLS for CMS gateway', 'relay_fallback' => 'Try RMS Relay when the gateway TCP connection fails',
            'sync' => 'Allow explicit Relay SYNC submission', 'sync_tls' => 'Use verified TLS for Relay SYNC'] as $field => $label) {
            echo '<p><label><input type="checkbox" name="' . esc_attr($field) . '" value="1"' . checked($settings[$field], 1, false) . '> ' . esc_html($label) . '</label></p>';
        }
        foreach (['host' => 'Mailbox polling host', 'port' => 'Mailbox polling port',
            'rms_call' => 'AX.25 RMS application callsign', 'gateway_host' => 'CMS gateway host', 'gateway_port' => 'CMS gateway port', 'gateway_call' => 'Gateway callsign',
            'relay_host' => 'RMS Relay host', 'relay_port' => 'RMS Relay port',
            'sync_host' => 'Relay SYNC host', 'sync_port' => 'Relay SYNC port'] as $field => $label) {
            echo '<p><label>' . esc_html($label) . ' <input name="' . esc_attr($field) . '" value="' . esc_attr((string) $settings[$field]) . '"></label></p>';
        }
        self::secretFields($settings['gateway_secret'] !== '', 'CMS gateway secret');
        submit_button('Save Winlink settings');
        echo '</form></details>';
    }

    private static function account(string $call): ?object
    {
        global $wpdb;
        if (!in_array(get_option(self::SCHEMA), ['1', '2', '3'], true)) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE owner_key=%s', self::table('accounts'), self::ownerKey($call))) ?: null;
    }

    public static function saveAccount(): void
    {
        global $wpdb;
        $call = self::call(self::field('callsign'));
        check_admin_referer('cm_fido_winlink_account_' . $call);
        if (!self::owner($call) || !in_array(get_option(self::SCHEMA), ['1', '2', '3'], true)) {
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->query($wpdb->prepare(
            "INSERT INTO %i (owner_key,enabled,ssids,secret) VALUES (%s,%d,%s,%s)
             ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),ssids=VALUES(ssids),secret=VALUES(secret)",
            $table, self::ownerKey($call), (int) $enabled, implode(',', $ssids), $secret
        )) === false) {
            wp_die('Could not save the Winlink account.', '', ['response' => 500, 'back_link' => true]);
        }
        wp_safe_redirect(wp_get_referer() ?: CM_FIDO_BBS_URL::url('packet/profile/'));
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
            if (get_option(self::SCHEMA) === '3' && !empty(self::settings()['outbound'])) {
                self::renderOutbox($call);
            }
        }
        echo '</section>';
    }

    private static function renderOutbox(string $call): void
    {
        global $wpdb;
        $table = self::table('outbox');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT mid,subject,state FROM %i WHERE owner_key=%s ORDER BY id DESC LIMIT 25", $table, self::ownerKey($call)
        ));
        echo '<h4>Winlink outbox</h4>';
        foreach ((array) $rows as $row) {
            echo '<p>' . esc_html($row->mid . ' · ' . $row->subject . ' · ' . $row->state) . '</p>';
        }
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_winlink_queue_' . $call);
        echo '<input type="hidden" name="action" value="cm_fido_winlink_queue"><input type="hidden" name="callsign" value="' . esc_attr($call) . '">';
        echo '<p><label>To (call or email, comma separated) <input name="to" required maxlength="800"></label></p>';
        echo '<p><label>Subject <input name="subject" required maxlength="128"></label></p>';
        echo '<p><label>Message<br><textarea name="body" rows="8" cols="65" required></textarea></label></p>';
        echo '<p><label>Attachment <input type="file" name="attachment"></label></p>';
        submit_button('Queue Winlink message');
        echo '</form>';
    }

    public static function mailboxSend(int $user, string $to, string $subject, string $body): bool
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$user,'Winlink')) return false;
        $call = self::call((string)(CM_FIDO_Packet_Users::terminal_profile($user)->callsign ?? ''));
        if (!$call || self::ownerKey($call) !== 'wp:'.$user.':'.$call || empty(self::account($call)->enabled)
            || empty(self::settings()['outbound']) || get_option(self::SCHEMA) !== '3') return false;
        $address = is_email($to) ? 'SMTP:'.$to : strtoupper($to);
        if (!is_email($to) && !preg_match('/^[A-Z0-9]{1,10}(?:-(?:[1-9]|1[0-5]))?$/D',$address)) return false;
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        return strlen($subject)<=128 && strlen($body)<=65536 && CM_FIDO_Plain_Text::valid($subject,false)
            && CM_FIDO_Plain_Text::valid($body) && self::enqueue($call,[$address],$subject,$body);
    }

    public static function queue(): void
    {
        global $wpdb;
        $call = self::call(self::field('callsign'));
        check_admin_referer('cm_fido_winlink_queue_' . $call);
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',get_current_user_id(),'Winlink')) wp_die('Winlink sending disabled.');
        $account = self::mailboxOwner($call) ? self::account($call) : null;
        if (!$account || empty($account->enabled) || empty(self::settings()['outbound']) || get_option(self::SCHEMA) !== '3') {
            wp_die('Winlink submission is unavailable.', '', ['response' => 403]);
        }
        $recipients = array_map('trim', explode(',', self::field('to')));
        $addresses = [];
        foreach ($recipients as $recipient) {
            if (preg_match('/^[A-Z0-9]{1,10}(?:-(?:[1-9]|1[0-5]))?$/iD', $recipient)) {
                $addresses[] = strtoupper($recipient);
            } elseif (is_email($recipient)) {
                $addresses[] = 'SMTP:' . $recipient;
            } else {
                wp_die('Invalid Winlink recipient.', '', ['response' => 400, 'back_link' => true]);
            }
        }
        $subject = trim(self::field('subject'));
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", self::field('body'));
        if (count($addresses) > 20 || $subject === '' || strlen($subject) > 128
            || preg_match('/[\x00-\x1f\x7f]/', $subject) || !CM_FIDO_Plain_Text::valid($subject, false) || !CM_FIDO_Plain_Text::valid($body) || trim($body) === '' || strlen($body) > 65536) {
            wp_die('Invalid Winlink subject or body.', '', ['response' => 400, 'back_link' => true]);
        }
        $attachment = null;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the uploaded temporary path and file size before reading the attachment.
        $file = $_FILES['attachment'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $path = $file['tmp_name'] ?? '';
            $name = sanitize_file_name($file['name'] ?? '');
            if ($file['error'] !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
                || $name === '' || strlen($name) > 255 || filesize($path) > 900000
                || ($bytes = file_get_contents($path)) === false) {
                wp_die('Attachment could not be read.', '', ['response' => 400, 'back_link' => true]);
            }
            $attachment = ['name' => $name, 'data' => $bytes];
        }
        if (!self::enqueue($call, $addresses, $subject, $body, $attachment)) {
            wp_die('Winlink message could not be queued.', '', ['response' => 500, 'back_link' => true]);
        }
        wp_safe_redirect(wp_get_referer() ?: CM_FIDO_BBS_URL::url('packet/profile/'));
        exit;
    }

    private static function enqueue(string $call, array $addresses, string $subject, string $body, ?array $attachment = null): bool
    {
        global $wpdb;
        $mid = 'CM' . strtoupper(wp_generate_password(10, false, false));
        $headers = ['Mid: ' . $mid, 'Date: ' . gmdate('Y/m/d H:i'), 'Type: Private', 'From: ' . $call];
        foreach (array_unique($addresses) as $address) {
            $headers[] = 'To: ' . $address;
        }
        $headers[] = 'Subject: ' . $subject;
        $headers[] = 'Mbo: ' . $call;
        $headers[] = 'Body: ' . strlen($body);
        $data = $body . "\r\n";
        if ($attachment) {
            $headers[] = 'File: ' . strlen($attachment['data']) . ' ' . $attachment['name'];
            $data .= $attachment['data'] . "\r\n";
        }
        $raw = implode("\r\n", $headers) . "\r\n\r\n" . $data;
        require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-encoder.php';
        $encoded = (new CM_FIDO_FBB_Encoder())->encode($raw, true, true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert(self::table('outbox'), ['owner_key' => self::ownerKey($call), 'mid' => $mid, 'subject' => $subject,
            'envelope_size' => strlen($raw), 'compressed_payload' => $encoded, 'created_at' => gmdate('Y-m-d H:i:s')]) === 1;
    }

    /** A null result leaves the existing Packet routing rules in control. */
    public static function redirectPersonal(string $sender, string $target, string $route, string $subject, string $body)
    {
        $settings = self::settings();
        if (empty($settings['redirect'])) {
            return null;
        }
        $explicit = in_array($route, ['WINLINK.ORG', 'RMS'], true);
        $recipient = $route === '' ? CM_FIDO_Packet_Users::resolve_personal_recipient($target) : [];
        $profile = !empty($recipient['user_id'])
            ? CM_FIDO_Packet_Users::terminal_profile((int) $recipient['user_id']) : null;
        $implicit = $profile && !empty($profile->redirect_to_rms) && empty($profile->dont_add_winlink);
        if (!$explicit && !$implicit) {
            return null;
        }
        $sender = self::call($sender);
        $target = self::call($target);
        $account = $sender === '' ? null : self::account($sender);
        if (empty($settings['poll']) || empty($settings['outbound'])
            || get_option(self::SCHEMA) !== '3' || !$account || empty($account->enabled)
            || $target === '' || strlen($subject) > 128 || strlen($body) > 65536) {
            return new WP_Error('winlink_redirect_unavailable', 'Winlink routing is unavailable for this message.');
        }
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        return self::enqueue($sender, [$target], $subject, $body)
            ? 'Message queued in your Winlink outbox.'
            : new WP_Error('winlink_redirect_failed', 'The Winlink outbox could not save the message.');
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
        if (class_exists('CM_FIDO_Mail_Policy') && !current_user_can('manage_options') && !CM_FIDO_Mail_Policy::allows('receive',get_current_user_id(),'Winlink')) return null;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND owner_key=%s', self::table('messages'), $id, self::ownerKey($call))) ?: null;
    }

    private static function renderMailbox(string $call): void
    {
        global $wpdb;
        if (!in_array(get_option(self::SCHEMA), ['1', '2', '3'], true)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $messages = $wpdb->get_results($wpdb->prepare(
            'SELECT id,mid,sender,subject,received_at FROM %i WHERE owner_key=%s ORDER BY id DESC LIMIT 50', self::table('messages'), self::ownerKey($call)
        ));
        echo '<h4>Winlink inbox</h4>';
        foreach ((array) $messages as $item) {
            $itemId = (int) $item->id;
            $link = add_query_arg(['winlink_message' => $itemId], remove_query_arg('winlink_message'));
            echo '<p><a href="' . esc_url($link) . '">' . esc_html($item->subject ?: $item->mid) . '</a> · ' . esc_html($item->sender . ' · ' . $item->received_at . ' UTC') . '</p>';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The URL value only selects a read-only mailbox view.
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
        $id = absint($_GET['id'] ?? 0);
        check_admin_referer('cm_fido_winlink_attachment_' . $id);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- call validates the complete callsign before selecting the mailbox.
        $call = self::call(is_string($_GET['call'] ?? null) ? wp_unslash($_GET['call']) : '');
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
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authenticated binary download with attachment and nosniff headers.
        echo $file['data'];
        exit;
    }

    public static function poll(string $call, bool $send = false, bool $noticeDiagnostics = false): int
    {
        if ($noticeDiagnostics && (PHP_SAPI !== 'cli' || $send)) {
            throw new RuntimeException('Winlink notice diagnostics are available only for manual receive-only CLI polls.');
        }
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
        if ($send && (empty($settings['outbound']) || get_option(self::SCHEMA) !== '3')) {
            throw new RuntimeException('Winlink outbound submission is disabled.');
        }
        $lock = 'cm-fido-winlink-' . substr(hash('sha256', $wpdb->prefix . ':' . $call), 0, 32);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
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
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE owner_key=%s AND mid=%s", $table, $owner, $mid));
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
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                return $wpdb->insert($table, ['owner_key' => $owner, 'mid' => $mid, 'envelope' => $raw,
                    'sender' => wp_check_invalid_utf8(substr($parsed['headers']['FROM'][0], 0, 255), true),
                    'subject' => wp_check_invalid_utf8(substr($parsed['headers']['SUBJECT'][0] ?? '', 0, 255), true), 'received_at' => gmdate('Y-m-d H:i:s')]) === 1
                    || $exists($mid);
            };
            $checkpoint = null;
            if (get_option(self::SCHEMA) === '3') {
                $endpoint = hash('sha256', wp_json_encode([$settings['host'], $settings['port'], $settings['tls'], $account->ssids]));
                $checkpoint = self::checkpoints($owner, $endpoint);
            }
            $outgoing = null;
            $outcome = null;
            if ($send && !empty($settings['outbound']) && get_option(self::SCHEMA) === '3') {
                $outbox = self::table('outbox');
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM %i WHERE owner_key=%s AND state IN ('queued','deferred') ORDER BY id LIMIT 1", $outbox, $owner
                ));
                if ($row) {
                    $outgoing = ['mid' => $row->mid, 'subject' => $row->subject, 'size' => (int) $row->envelope_size,
                        'payload' => $row->compressed_payload];
                    $outcome = static function (string $state) use ($wpdb, $outbox, $row, $owner): void {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                        if ($wpdb->update($outbox, ['state' => $state], ['id' => (int) $row->id, 'owner_key' => $owner]) === false) {
                            throw new RuntimeException('Winlink outbox outcome could not be saved.');
                        }
                    };
                }
            }
            $count = (new CM_FIDO_Winlink_Poll($stream))->receive(
                $call, $secret, self::ssids($account->ssids) ?? [0], $exists, $store, $checkpoint, $outgoing, $outcome, $noticeDiagnostics
            );
            $result = 'received ' . $count;
            return $count;
        } finally {
            if (is_resource($stream)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the protocol socket opened for this connection.
                fclose($stream);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(self::table('accounts'), ['last_poll_at' => gmdate('Y-m-d H:i:s'), 'last_status' => $result], ['owner_key' => $owner]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function relaySync(string $call): string
    {
        global $wpdb;
        $call = self::call($call);
        $owner = self::ownerKey($call);
        $settings = self::settings();
        $packet = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $account = self::account($call);
        $gateway = self::call((string) $settings['gateway_call']);
        if ($owner === '' || $gateway === '' || !$account || empty($account->enabled)
            || empty($packet['enable_packet_mail']) || empty($settings['outbound']) || empty($settings['sync'])
            || get_option(self::SCHEMA) !== '3') {
            throw new RuntimeException('Relay SYNC submission is unavailable.');
        }
        $lock = 'cm-fido-winlink-' . substr(hash('sha256', $wpdb->prefix . ':' . $call), 0, 32);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            throw new RuntimeException('Winlink account is busy.');
        }
        $stream = null;
        try {
            $table = self::table('outbox');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM %i WHERE owner_key=%s AND state IN ('queued','deferred') ORDER BY id LIMIT 1", $table, $owner
            ));
            if (!$row) {
                return 'nothing_queued';
            }
            require_once dirname(__DIR__) . '/worker/class-cm-fido-winlink-relay-sync.php';
            $raw = (new CM_FIDO_FBB_Decoder())->decode($row->compressed_payload, true, true, (int) $row->envelope_size);
            [$proposal, $payload] = CM_FIDO_Winlink_Relay_Sync::transaction($row->mid, $raw, $gateway);
            $stream = self::connect($settings['sync_host'], (int) $settings['sync_port'], !empty($settings['sync_tls']));
            $state = CM_FIDO_Winlink_Relay_Sync::submit($stream, $gateway, $proposal, $payload);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->update($table, ['state' => $state], ['id' => (int) $row->id, 'owner_key' => $owner]) === false) {
                throw new RuntimeException('Relay outcome could not be stored.');
            }
            return $state;
        } finally {
            if (is_resource($stream)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the protocol socket opened for this connection.
                fclose($stream);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function checkpoints(string $owner, string $endpoint): Closure
    {
        global $wpdb;
        $table = self::table('partials');
        return static function (string $proposal, ?string $bytes) use ($wpdb, $table, $owner, $endpoint): string {
            if ($bytes === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                return (string) $wpdb->get_var($wpdb->prepare(
                    "SELECT payload FROM %i WHERE owner_key=%s AND endpoint=%s AND proposal=%s AND updated_at>%s",
                    $table, $owner, $endpoint, $proposal, gmdate('Y-m-d H:i:s', time() - 86400)
                ));
            }
            if ($bytes === '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->delete($table, ['owner_key' => $owner, 'endpoint' => $endpoint, 'proposal' => $proposal]);
                return '';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (owner_key,endpoint,proposal,payload,updated_at) VALUES (%s,%s,%s,%s,%s)
                 ON DUPLICATE KEY UPDATE endpoint=VALUES(endpoint),proposal=VALUES(proposal),
                 payload=VALUES(payload),updated_at=VALUES(updated_at)",
                $table, $owner, $endpoint, $proposal, $bytes, gmdate('Y-m-d H:i:s')
            ));
            return '';
        };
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
