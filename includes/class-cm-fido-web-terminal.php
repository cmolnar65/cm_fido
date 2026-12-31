<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Web_Terminal
{
    private const TICKET_PREFIX = 'cm_fido_web_terminal_ticket_';
    private const ACTION = 'cm_fido_web_terminal_ticket';

    public static function init(): void
    {
        add_action('wp_ajax_' . self::ACTION, [self::class, 'issueTicket']);
    }

    private static ?bool $workerEnabled = null;

    public static function useWorkerSetting(bool $enabled): void
    {
        self::$workerEnabled = $enabled;
    }

    public static function enabled(): bool
    {
        if (self::$workerEnabled !== null) {
            return self::$workerEnabled;
        }
        $general = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        return !empty($general['enable_packet_mail']) && !empty($packet['port2']['web_terminal']);
    }

    public static function url(): string
    {
        return get_option('permalink_structure') ? CM_FIDO_BBS_URL::url('terminal/', 'https')
            : home_url('/?cm_fido_route=web-terminal', 'https');
    }

    public static function socketUrl(): string
    {
        // The reverse proxy serves this WebSocket endpoint independently of WordPress routes.
        return home_url('/' . CM_FIDO_BBS_URL::DEFAULT_SLUG . '/terminal/socket/', 'https');
    }

    public static function origin(): string
    {
        $parts = wp_parse_url(self::socketUrl());
        if (empty($parts['host'])) {
            return '';
        }
        return 'https://' . $parts['host'] . (!empty($parts['port']) && (int) $parts['port'] !== 443 ? ':' . $parts['port'] : '');
    }

    public static function callerCanConnect(int $userId): bool
    {
        if ($userId <= 0 || !user_can($userId, 'read')) {
            return false;
        }
        if (class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::native($userId)) return true;
        if (class_exists(CM_FIDO_Accounts::class)) return CM_FIDO_Accounts::webAccess($userId)!=='blocked';
        $identity = CM_FIDO_Terminal_Callers::forWordPress($userId);
        if ($identity && $identity->caller_state !== '') {
            return CM_FIDO_Terminal_Callers::active($identity);
        }
        return CM_FIDO_Packet_Users::terminal_profile($userId) !== null
            && CM_FIDO_Terminal_Callers::verified($userId);
    }

    public static function requestedDoor(bool $available): string
    {
        if (!isset($_POST['game_door'])) return '';
        $id = is_string($_POST['game_door']) ? sanitize_key(wp_unslash($_POST['game_door'])) : '';
        check_admin_referer('cm_fido_play_' . $id, '_game_nonce');
        if (!$available || !self::canPlay($id, get_current_user_id())) {
            wp_die(esc_html__('This game is unavailable in Web Terminal.', 'anything-goes-bbs'), '', ['response'=>403]);
        }
        return $id;
    }

    private static function canPlay(string $id, int $user): bool
    {
        $door = CM_FIDO_Door_Settings::settings()[$id] ?? null;
        return !empty($door['enabled']) && CM_FIDO_Door_Settings::browser_compatible($door)
            && CM_FIDO_Terminal_Callers::verified($user)
            && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('doors',$user));
    }

    private static function ticketAction(string $door): string
    {
        return $door === '' ? self::ACTION : self::ACTION . '_' . $door;
    }

    public static function issueTicket(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the server request method with an exact HTTP verb.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_ssl() || !self::enabled()) {
            wp_send_json_error(__('Web terminal unavailable.', 'anything-goes-bbs'), 403);
        }
        $door = is_string($_POST['game_door'] ?? null) ? sanitize_key(wp_unslash($_POST['game_door'])) : '';
        check_ajax_referer(self::ticketAction($door));
        $user = get_current_user_id();
        $session = wp_get_session_token();
        if (!$user || $session === '' || !self::callerCanConnect($user) || ($door !== '' && !self::canPlay($door, $user))) {
            wp_send_json_error(__('A BBS caller account is required.', 'anything-goes-bbs'), 403);
        }

        global $wpdb;
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name LIKE %s
            AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d",
            $wpdb->options, $wpdb->esc_like(self::TICKET_PREFIX) . '%', $now
        ));
        $ticket = bin2hex(random_bytes(32));
        $key = self::TICKET_PREFIX . hash('sha256', $ticket);
        $record = ($now + 30) . '|' . $user . '|' . hash('sha256', $session);
        if ($door !== '') $record .= '|' . $door;
        // Store outside the Options API cache so the worker can consume the row atomically.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->insert($wpdb->options, ['option_name' => $key, 'option_value' => $record, 'autoload' => 'no']) !== 1) {
            wp_send_json_error(__('Could not start a web terminal session.', 'anything-goes-bbs'), 503);
        }
        wp_send_json_success(['ticket' => $ticket]);
    }

    public static function sessionUser(string $cookie): int
    {
        $parsed = wp_parse_auth_cookie($cookie, 'logged_in');
        if (!$parsed || $cookie === '') {
            return 0;
        }
        $user = get_user_by('login', $parsed['username']);
        if (!$user) {
            return 0;
        }
        // The CLI worker lives across requests. Refresh user and session metadata.
        clean_user_cache($user);
        $id = (int) wp_validate_auth_cookie($cookie, 'logged_in');
        return self::callerCanConnect($id) ? $id : 0;
    }

    public static function useTicket(string $ticket, string $cookie, ?string &$door = null): int
    {
        $door = '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $ticket) || !self::enabled()) {
            return 0;
        }
        global $wpdb;
        $key = self::TICKET_PREFIX . hash('sha256', $ticket);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $record = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s", $wpdb->options, $key));
        if (!is_string($record)) {
            return 0;
        }
        $fields = explode('|', $record);
        $cookieParts = wp_parse_auth_cookie($cookie, 'logged_in');
        if (!in_array(count($fields), [3, 4], true) || (int) $fields[0] < time() || !$cookieParts
            || !hash_equals($fields[2], hash('sha256', $cookieParts['token']))) {
            return 0;
        }
        $user = self::sessionUser($cookie);
        if ($user <= 0 || $user !== (int) $fields[1]
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            || $wpdb->delete($wpdb->options, ['option_name' => $key, 'option_value' => $record], ['%s', '%s']) !== 1) {
            return 0;
        }
        if (isset($fields[3])) {
            if (!self::canPlay($fields[3], $user)) return 0;
            $door = $fields[3];
        }
        return $user;
    }

    public static function enqueue(): void
    {
        foreach (['js', 'css'] as $extension) {
            $path = 'assets/cm-fido-web-terminal.' . $extension;
            $version = (string) filemtime(CM_FIDO_DIR . $path);
            if ($extension === 'js') {
                wp_enqueue_script('cm-fido-web-terminal', CM_FIDO_URL . $path, [], $version, true);
            } else {
                wp_enqueue_style('cm-fido-web-terminal', CM_FIDO_URL . $path, [], $version);
            }
        }
    }

    public static function render(bool $available, string $door = ''): void
    {
        $title = $door !== '' ? (CM_FIDO_Door_Settings::settings()[$door]['title'] ?? '') : '';
        $socket = preg_replace('/^https:/i', 'wss:', self::socketUrl());
        ?>
        <main class="cm-fido-web-terminal">
            <?php if ($door === '') echo wp_kses_post(CM_FIDO_Menu_Standard::back('utilities')); ?>
            <h1><?php echo $title === '' ? esc_html__('Packet Terminal', 'anything-goes-bbs') : esc_html($title); ?></h1>
            <?php if ($door !== '') : ?>
                <a data-games-return href="<?php echo esc_url(CM_FIDO_Web_Games::url()); ?>"><?php esc_html_e('Games', 'anything-goes-bbs'); ?></a> ·
            <?php endif; ?>
            <a target="_blank" rel="noopener" href="<?php echo esc_url(CM_FIDO_BBS_URL::url('help/terminal/')); ?>"><?php esc_html_e('Terminal help (new tab)', 'anything-goes-bbs'); ?></a>
            <?php if ($available): ?>
                <section data-web-terminal data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php', 'https')); ?>"
                    data-socket="<?php echo esc_attr($socket); ?>"
                    data-game-door="<?php echo esc_attr($door); ?>"
                    data-nonce="<?php echo esc_attr(wp_create_nonce(self::ticketAction($door))); ?>">
                    <div class="cm-fido-web-terminal-actions">
                        <p role="status" data-terminal-status></p>
                        <button type="button" data-terminal-connect><?php esc_html_e('Connect', 'anything-goes-bbs'); ?></button>
                        <button type="button" data-terminal-disconnect disabled><?php echo $door !== '' ? esc_html__('Exit to Games', 'anything-goes-bbs') : esc_html__('Disconnect', 'anything-goes-bbs'); ?></button>
                    </div>
                    <pre role="log" tabindex="0" aria-label="<?php esc_attr_e('Terminal output', 'anything-goes-bbs'); ?>" data-terminal-log></pre>
                    <form data-terminal-form>
                        <label for="cm-fido-web-command"><?php esc_html_e('Command', 'anything-goes-bbs'); ?></label>
                        <input id="cm-fido-web-command" maxlength="512" autocomplete="off" spellcheck="false" disabled>
                        <button type="submit" disabled><?php esc_html_e('Send', 'anything-goes-bbs'); ?></button>
                    </form>
                </section>
            <?php else: ?>
                <p><?php esc_html_e('An eligible BBS account and an enabled HTTPS web terminal are required.', 'anything-goes-bbs'); ?></p>
            <?php endif; ?>
        </main>
        <?php
    }
}
