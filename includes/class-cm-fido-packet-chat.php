<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_Packet_Chat
{
    private const WEB_IDLE_SECONDS = 900;
    private const PRESENCE_SECONDS = 60;
    private const SCHEMA = 'cm_fido_packet_chat_schema';
    private const IDENTITIES = 'cm_fido_chat_identities_v1';
    private const CLEANUP = 'cm_fido_packet_chat_cleanup';

    public static function init(): void
    {
        add_action('init', [self::class, 'routes']);
        add_action('wp_loaded', [self::class, 'install']);
        add_action('wp_loaded', [self::class, 'migrateIdentities'], 20);
        add_action('template_redirect', [self::class, 'page'], 8);
        add_action('wp_ajax_cm_fido_packet_chat', [self::class, 'ajax']);
        add_action(self::CLEANUP, [self::class, 'cleanup']);
    }

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/packet/chat/?$', 'index.php?cm_fido_route=packet-chat');
    }

    public static function enabled(): bool
    {
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        return !empty($system['enable_packet_mail']) && !empty($packet['chat_enabled']);
    }

    private static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_chat_' . $suffix;
    }

    public static function install(): void
    {
        if (!self::enabled() || CM_FIDO_Schema::current(self::SCHEMA, '3')) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $sessions = self::table('sessions');
        $messages = self::table('messages');
        $profiles = self::table('profiles');
        if (!CM_FIDO_Schema::apply("CREATE TABLE $profiles (
            actor char(64) NOT NULL,
            name varchar(48) NOT NULL DEFAULT '',
            qth varchar(96) NOT NULL DEFAULT '',
            PRIMARY KEY  (actor)
        ) $charset;", self::SCHEMA, '3')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE $sessions (
            session_id char(64) NOT NULL,
            actor char(64) NOT NULL,
            remote_node varchar(9) NOT NULL DEFAULT '',
            remote_identity varchar(180) NOT NULL DEFAULT '',
            label varchar(100) NOT NULL,
            topic varchar(32) NOT NULL,
            seen bigint unsigned NOT NULL,
            PRIMARY KEY  (session_id),
            KEY seen (seen)
        ) $charset;", self::SCHEMA, '3')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE $messages (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            sender char(64) NOT NULL,
            recipient char(64) NOT NULL DEFAULT '',
            label varchar(100) NOT NULL,
            topic varchar(32) NOT NULL,
            body varchar(400) NOT NULL,
            sent bigint unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY topic_id (topic,id),
            KEY sender_sent (sender,sent),
            KEY recipient_id (recipient,id),
            KEY sent (sent)
        ) $charset;", self::SCHEMA, '3')) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sessions))) !== $sessions
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($messages))) !== $messages
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($profiles))) !== $profiles
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            || $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i WHERE Field = 'remote_identity'", $sessions)) !== 'remote_identity') {
            return;
        }
        if (!wp_next_scheduled(self::CLEANUP)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP);
        }
        flush_rewrite_rules(false);
        CM_FIDO_Schema::mark(self::SCHEMA, '3');
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CLEANUP);
        delete_option(self::SCHEMA);
    }

    public static function cleanup(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE seen < %d', self::table('sessions'), time() - 60));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE sent < %d', self::table('messages'), time() - HOUR_IN_SECONDS));
    }

    public static function topic(string $value): ?string
    {
        $value = trim($value);
        if (!preg_match('/^[^\p{C}]{1,32}$/uD', $value)) {
            return null;
        }
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public static function label(string $value): string
    {
        return wp_html_excerpt(trim(preg_replace('/\p{Cc}/u', '', wp_strip_all_tags(wp_check_invalid_utf8($value)))), 90);
    }

    /**
     * Preserve the opaque identifiers already in use; never persist the WP salt.
     * One atomic option publication also makes concurrent worker startup safe.
     */
    public static function migrateIdentities(): bool
    {
        if (self::identityConfig() !== null) {
            return true;
        }
        global $wpdb;
        $actors = [];
        foreach (['profiles' => ['actor'], 'sessions' => ['actor'], 'messages' => ['sender', 'recipient']] as $suffix => $columns) {
            $table = self::table($suffix);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check actual chat table existence before the one-time identity migration; cached schema could miss data.
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($wpdb->last_error !== '') {
                return false;
            }
            if ($exists !== $table) {
                continue;
            }
            foreach ($columns as $column) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read all live opaque chat actors from the plugin table; a stale cache could orphan identities.
                $values = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT %i FROM %i', $column, $table));
                if ($wpdb->last_error !== '') {
                    return false;
                }
                foreach ($values as $value) {
                    if (is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value)) {
                        $actors[$value] = true;
                    }
                }
            }
        }
        $key = bin2hex(random_bytes(32));
        $legacy = [];
        if ($actors) {
            $salt = wp_salt('auth');
            // Enumerate known local identities, not remote chat actors. Use bounded
            // batches and the global WP users table so multisite profiles survive.
            foreach (['wp:' => [$wpdb->users, 'ID'], 'bpq:' => [CM_FIDO_BPQ_Import::users_table(), 'id']] as $prefix => [$table, $column]) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the global WP/BPQ identity table on this site before the one-time scan.
                $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                if ($wpdb->last_error !== '') {
                    return false;
                }
                if ($exists !== $table) {
                    continue;
                }
                $last = 0;
                do {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded live scan across the WP/BPQ identity tables, including users outside the current multisite blog.
                    $ids = $wpdb->get_col($wpdb->prepare('SELECT %i FROM %i WHERE %i > %d ORDER BY %i LIMIT 1000', $column, $table, $column, $last, $column));
                    if ($wpdb->last_error !== '') {
                        return false;
                    }
                    foreach ($ids as $id) {
                        $last = (int) $id;
                        $identity = $prefix . $last;
                        $old = hash_hmac('sha256', $identity, $salt);
                        if (isset($actors[$old])) {
                            $legacy[hash_hmac('sha256', $identity, $key)] = $old;
                        }
                    }
                } while (count($ids) === 1000);
            }
        }
        // Do not replace a concurrent migration or overwrite a malformed option.
        add_option(self::IDENTITIES, ['key' => $key, 'legacy' => $legacy], '', false);
        return self::identityConfig() !== null;
    }

    private static function identityConfig(): ?array
    {
        $config = get_option(self::IDENTITIES, null);
        return is_array($config) && is_string($config['key'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/D', $config['key']) && is_array($config['legacy'] ?? null)
            ? $config : null;
    }

    public static function actor(int $userId, int $packetId = 0): string
    {
        $config = self::identityConfig();
        if ($config === null && self::migrateIdentities()) {
            $config = self::identityConfig();
        }
        if ($config === null) {
            throw new RuntimeException('Chat identity migration could not be completed.');
        }
        $actor = hash_hmac('sha256', $userId > 0 ? 'wp:' . $userId : 'bpq:' . $packetId, $config['key']);
        return $config['legacy'][$actor] ?? $actor;
    }

    public static function linkStatus(string $path = ''): ?array
    {
        $path = $path ?: (getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json');
        $json = @file_get_contents($path, false, null, 0, 2097152);
        $status = is_string($json) ? json_decode($json, true) : null;
        $updated = strtotime((string) ($status['updated_at'] ?? ''));
        $links = $updated !== false && time() - $updated <= 120 && is_array($status['chat_peers'] ?? null)
            ? $status['chat_peers'] : null;
        $config = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        if (!empty($config['convers_enabled'])) {
            $conversPath = getenv('CM_FIDO_CONVERS_STATUS') ?: '/var/lib/cm-fido-convers/status.json';
            $conversJson = @file_get_contents($conversPath, false, null, 0, 65536);
            $convers = is_string($conversJson) ? json_decode($conversJson, true) : null;
            $seen = strtotime((string) ($convers['updated_at'] ?? ''));
            $links ??= [];
            if ($seen !== false && time() - $seen <= 45 && is_array($convers['peers'] ?? null)) {
                foreach ($convers['peers'] as $peer => $state) {
                    $links['Convers ' . $peer] = ['direction' => 'OUT', 'transport' => 'TCP', 'stage' => (string) ($state['state'] ?? 'unknown'),
                        'last_failure' => (string) ($state['last_failure'] ?? ''), 'nodes' => []];
                }
            } else {
                $links['Convers worker'] = ['direction' => 'OUT', 'transport' => 'TCP', 'stage' => 'Status unavailable', 'last_failure' => '', 'nodes' => []];
            }
        }
        return $links;
    }

    public static function profile(string $actor): array
    {
        global $wpdb;
        $table = self::table('profiles');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return $wpdb->get_row($wpdb->prepare('SELECT name, qth FROM %i WHERE actor = %s', $table, $actor), ARRAY_A)
            ?: ['name' => '', 'qth' => ''];
    }

    public static function setProfileField(string $actor, string $field, string $value): bool
    {
        global $wpdb;
        if (!in_array($field, ['name', 'qth'], true)
            || strlen($value) > ($field === 'name' ? 48 : 96)
            || !preg_match('/^[^\p{C}]*$/uD', $value)
            || ($field === 'name' && str_contains($value, ' '))) {
            return false;
        }
        $table = self::table('profiles');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (actor, %i) VALUES (%s, %s)
             ON DUPLICATE KEY UPDATE %i = VALUES(%i)',
            $table, $field, $actor, $value, $field, $field
        )) !== false;
    }

    public static function wireIdentity(array $profile, string $call): string
    {
        return (($profile['name'] ?? '') ?: $call) . ' ' . (($profile['qth'] ?? '') ?: '-');
    }

    public static function touch(string $session, string $actor, string $label, string $topic, string $remoteNode = '', string $remoteIdentity = '', ?int $seen = null): bool
    {
        global $wpdb;
        if ($remoteNode !== '' && $topic === 'bbs-local') return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Publish session presence to other processes immediately.
        return $wpdb->replace(self::table('sessions'), [
            'session_id' => $session, 'actor' => $actor, 'label' => $label, 'topic' => $topic,
            'remote_node' => $remoteNode, 'remote_identity' => $remoteIdentity, 'seen' => $seen ?? time(),
        ], ['%s', '%s', '%s', '%s', '%s', '%s', '%d']) !== false;
    }

    public static function leave(string $session): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->delete(self::table('sessions'), ['session_id' => $session], ['%s']);
    }

    public static function presence(bool $localOnly = false): array
    {
        global $wpdb;
        $sessions = self::table('sessions');
        $profiles = self::table('profiles');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT s.topic, s.label, s.actor, s.remote_node, s.remote_identity, p.name, p.qth
             FROM %i s LEFT JOIN %i p ON p.actor = s.actor
             WHERE s.seen >= %d AND (%d = 0 OR s.remote_node = '') ORDER BY s.topic, s.label LIMIT 500",
            $sessions, $profiles, time() - self::PRESENCE_SECONDS, (int) $localOnly
        ), ARRAY_A) ?: [];
    }

    public static function send(string $sender, string $label, string $topic, string $body, string $recipient = ''): ?string
    {
        global $wpdb;
        $body = trim($body);
        if ($body === '' || strlen($body) > 400 || !preg_match('//u', $body) || preg_match('/\p{Cc}/u', $body)) {
            return __('Enter a single line of chat text up to 400 bytes.', 'anything-goes-bbs');
        }
        if ($topic === 'bbs-local' && $recipient !== '') {
            return 'Local Chat is a room only. Switch to Packet Chat for private messages.';
        }
        if ($recipient !== '' && ($recipient === $sender || !in_array($recipient, array_column(self::presence(), 'actor'), true))) {
            return __('Choose a different, online chat recipient.', 'anything-goes-bbs');
        }
        $table = self::table('messages');
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE sender = %s AND sent >= %d', $table, $sender, $now - 10)) >= 8) {
            return __('Please wait before sending another message.', 'anything-goes-bbs');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if (!$wpdb->insert($table, compact('sender', 'recipient', 'label', 'topic', 'body') + ['sent' => $now], ['%s', '%s', '%s', '%s', '%s', '%d'])) {
            return __('The message could not be sent.', 'anything-goes-bbs');
        }
        return null;
    }

    public static function messages(string $actor, string $topic, int $after, bool $recent = false, int $historyMinutes = 0): array
    {
        global $wpdb;
        $table = self::table('messages');
        $newestFirst = $recent || $historyMinutes > 0;
        $order = $newestFirst ? 'DESC' : 'ASC';
        $limit = $historyMinutes > 0 ? 150 : ($recent ? 25 : 50);
        $since = time() - ($historyMinutes > 0 ? min(60, $historyMinutes) * 60 : HOUR_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, sender, sent, label, body, IF(recipient = '', 0, 1) AS direct FROM %i
            WHERE id > %d AND sent >= %d AND ((recipient = '' AND topic = %s)
                OR (%s <> 'bbs-local' AND recipient <> '' AND (sender = %s OR recipient = %s))) ORDER BY id $order LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direction is the ASC or DESC literal above.
            $table, $after, $since, $topic, $topic, $actor, $actor, $limit
        ), ARRAY_A) ?: [];
        return $newestFirst ? array_reverse($rows) : $rows;
    }

    /** Suppress recent echoes at the optional BPQ/Convers network boundary. */
    public static function bridgeFingerprint(string $from, string $topic, string $body, string $to = ''): string
    {
        return 'cm_fido_cb_' . substr(hash('sha256', strtolower($from) . "\0" . strtolower($topic)
            . "\0" . $body . "\0" . strtolower($to)), 0, 35);
    }

    public static function bridgeSeen(string $from, string $topic, string $body, string $to = ''): bool
    {
        return get_transient(self::bridgeFingerprint($from, $topic, $body, $to)) !== false;
    }

    public static function bridgeMark(string $from, string $topic, string $body, string $to = ''): void
    {
        set_transient(self::bridgeFingerprint($from, $topic, $body, $to), 1, 600);
    }

    public static function linkCursor(): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', self::table('messages')));
    }

    public static function linkMessages(int $after): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, sender, recipient, topic, body FROM %i WHERE id > %d AND topic <> 'bbs-local' ORDER BY id LIMIT 50",
            self::table('messages'), $after
        ), ARRAY_A) ?: [];
    }

    public static function ajax(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The unslashed method is accepted only by exact comparison with POST; do not normalize malformed methods.
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? wp_unslash($_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'POST' || !is_user_logged_in() || !self::enabled() || (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('chat',get_current_user_id()))) {
            wp_send_json_error(__('Chat is unavailable.', 'anything-goes-bbs'), 403);
        }
        check_ajax_referer('cm_fido_packet_chat');
        $post = static function (string $key): string {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler verifies the nonce before this reader; each field is validated by its consumer.
            return is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
        };
        $tab = $post('tab');
        $topic = self::topic($post('topic'));
        if (!preg_match('/^[a-f0-9]{32}$/D', $tab) || $topic === null) {
            wp_send_json_error(__('Choose a valid topic.', 'anything-goes-bbs'), 400);
        }
        $user = wp_get_current_user();
        $profile = CM_FIDO_Packet_Users::terminal_profile((int) $user->ID);
        $label = $profile ? (string) $profile->callsign : self::label($user->display_name . ' (Web)');
        $session = hash('sha256', $user->ID . ':' . wp_get_session_token() . ':' . $tab);
        if ($post('leave') === '1') {
            self::leave($session);
            wp_send_json_success();
        }
        $idle = $post('idle_seconds');
        if (!preg_match('/^[0-9]{1,5}$/D', $idle)) {
            self::leave($session);
            wp_send_json_error(__('Reload the page to rejoin Chat.', 'anything-goes-bbs'), 400);
        }
        if ((int) $idle >= self::WEB_IDLE_SECONDS) {
            self::leave($session);
            wp_send_json_error(__('Chat disconnected after 15 minutes of inactivity.', 'anything-goes-bbs'), 409);
        }

        $actor = self::actor((int) $user->ID);
        // If the browser stops polling just before timeout, let the existing
        // presence lease expire at the idle deadline instead of a minute later.
        $seen = time() - max(0, (int) $idle - self::WEB_IDLE_SECONDS + self::PRESENCE_SECONDS + 1);
        if (!self::touch($session, $actor, $label, $topic, '', '', $seen)) {
            wp_send_json_error(__('Chat is temporarily unavailable.', 'anything-goes-bbs'), 503);
        }
        if ($post('send') === '1') {
            $error = self::send($actor, $label, $topic, $post('body'), $post('recipient'));
            if ($error !== null) {
                wp_send_json_error($error, 400);
            }
        }
        $after = max(0, (int) $post('after'));
        $messages = self::messages($actor, $topic, $after, $post('recent') === '1');
        foreach ($messages as &$message) {
            unset($message['sender'], $message['sent']);
        }
        unset($message);
        wp_send_json_success([
            'actor' => $actor,
            'messages' => $messages,
            'presence' => $topic === 'bbs-local'
                ? array_values(array_filter(self::presence(true),static fn($row)=>$row['topic']==='bbs-local'))
                : self::presence(),
            'links' => self::linkStatus(),
        ]);
    }

    public static function page(): void
    {
        if (get_query_var('cm_fido_route') !== 'packet-chat') {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $enabled = self::enabled() && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('chat',get_current_user_id()));
        status_header($enabled ? 200 : 404);
        nocache_headers();
        if ($enabled) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only initial room, accept only the exact local room name.
            $local = wp_unslash($_GET['room'] ?? '') === 'bbs-local';
            $asset = 'assets/cm-fido-packet-chat.js';
            wp_enqueue_script('cm-fido-packet-chat', CM_FIDO_URL . $asset, [], (string) filemtime(CM_FIDO_DIR . $asset), true);
            $style = 'assets/cm-fido-packet-chat.css';
            wp_enqueue_style('cm-fido-packet-chat', CM_FIDO_URL . $style, [], (string) filemtime(CM_FIDO_DIR . $style));
        }
        CM_FIDO_Page_Layout::header();
        ?>
        <main class="cm-fido-packet-home">
            <a href="<?php echo esc_url(CM_FIDO_Menu_Standard::url('chat')); ?>"><?php esc_html_e('Chat', 'anything-goes-bbs'); ?></a>
            <h1><?php esc_html_e('Packet Chat', 'anything-goes-bbs'); ?></h1>
            <?php if ($enabled): ?>
            <section data-packet-chat data-room="<?php echo $local ? 'bbs-local' : 'general'; ?>" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                data-nonce="<?php echo esc_attr(wp_create_nonce('cm_fido_packet_chat')); ?>"
                data-tab="<?php echo esc_attr(bin2hex(random_bytes(16))); ?>"
                data-idle-seconds="<?php echo esc_attr((string) self::WEB_IDLE_SECONDS); ?>">
                <form data-topic-form>
                    <label><?php esc_html_e('Topic', 'anything-goes-bbs'); ?>
                        <input name="topic" value="General" maxlength="32" list="cm-fido-chat-topics" required>
                    </label>
                    <datalist id="cm-fido-chat-topics"></datalist>
                    <button><?php esc_html_e('Join', 'anything-goes-bbs'); ?></button>
                </form>
                <h2 id="cm-fido-chat-topic-heading" data-topic-heading>General</h2>
                <p data-chat-status role="status"></p>
                <button type="button" data-chat-rejoin hidden><?php esc_html_e('Rejoin Chat', 'anything-goes-bbs'); ?></button>
                <ul class="cm-fido-chat-conversation" data-messages role="log" aria-labelledby="cm-fido-chat-topic-heading" tabindex="0"></ul>
                <details data-chat-links>
                    <summary><?php esc_html_e('Chat links', 'anything-goes-bbs'); ?></summary>
                    <ul data-chat-link-list></ul>
                </details>
                <form data-message-form>
                    <label><?php esc_html_e('Send to', 'anything-goes-bbs'); ?>
                        <select name="recipient"><option value=""><?php esc_html_e('Current topic', 'anything-goes-bbs'); ?></option></select>
                    </label>
                    <div class="cm-fido-chat-compose">
                        <label for="cm-fido-chat-message"><?php esc_html_e('Message', 'anything-goes-bbs'); ?></label>
                        <input id="cm-fido-chat-message" name="message" maxlength="400" autocomplete="off"
                            placeholder="<?php esc_attr_e('Type your message…', 'anything-goes-bbs'); ?>" required>
                        <button type="submit"><?php esc_html_e('Send', 'anything-goes-bbs'); ?></button>
                    </div>
                </form>
                <h2><?php esc_html_e('Online in this topic', 'anything-goes-bbs'); ?></h2>
                <ul data-users></ul>
            </section>
            <?php else: ?>
                <p><?php esc_html_e('Packet Chat is currently unavailable.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
        </main>
        <?php
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
