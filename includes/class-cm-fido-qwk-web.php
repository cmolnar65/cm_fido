<?php
defined('ABSPATH') || exit;

/** Offline mail forms for WordPress callers and terminal transfer sessions. */
final class CM_FIDO_QWK_Web
{
    private const COOKIE = 'cm_fido_offline';
    private const CSRF_COOKIE = 'cm_fido_offline_form';

    public static function url(): string
    {
        return add_query_arg('offline_mail', '1', CM_FIDO_BBS_URL::url('', 'https'));
    }

    public static function dispatch(): void
    {
        if (!is_ssl()) {
            wp_safe_redirect(self::url());
            exit;
        }
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        $secret = self::value($_COOKIE, self::COOKIE);
        $ticket = CM_FIDO_QWK_State::ticket_caller($secret);
        $caller = $ticket ?? CM_FIDO_QWK_State::caller(get_current_user_id());
        $post = isset($_SERVER['REQUEST_METHOD']) && 'POST' === sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']));
        $csrf = self::value($_COOKIE, self::CSRF_COOKIE);
        if (!preg_match('/^[a-f0-9]{64}$/D', $csrf)) {
            if ($post && !$ticket && !is_user_logged_in()) {
                status_header(403);
                exit;
            }
            $csrf = bin2hex(random_bytes(32));
            setcookie(self::CSRF_COOKIE, $csrf, self::cookie_options(time() + 1800));
        }
        $action = 'cm_fido_offline_' . ($ticket ? hash('sha256', $secret) : (is_user_logged_in() ? 'web' : $csrf));
        $notice = '';
        $results = [];
        if ($post) {
            if (!wp_verify_nonce(self::value($_POST, '_offline_nonce'), $action)) {
                status_header(403);
                $notice = __('This offline mail form expired. Reload the page and try again.', 'anything-goes-bbs');
            } elseif (($operation = self::value($_POST, 'offline_operation')) === 'redeem') {
                $session = CM_FIDO_QWK_State::redeem_ticket(strtoupper(trim(self::value($_POST, 'terminal_code'))));
                if ($session !== null && setcookie(self::COOKIE, $session, self::cookie_options(time() + 1800))) {
                    wp_safe_redirect(self::url(), 303);
                    exit;
                }
                $notice = __('The terminal code is invalid, expired, or already used.', 'anything-goes-bbs');
            } elseif ($caller) {
                $userId = $caller['user_id'];
                $packetId = $caller['packet_id'];
                switch ($operation) {
                    case 'end':
                        if ($ticket) {
                            CM_FIDO_QWK_State::revoke_ticket($secret);
                            setcookie(self::COOKIE, '', self::cookie_options(time() - 3600));
                        }
                        wp_safe_redirect(self::url(), 303);
                        exit;
                    case 'private':
                        $notice = CM_FIDO_QWK_State::set_private($userId, $packetId, self::value($_POST, 'private_mail') === '1')
                            ? __('Private offline mail preference saved.', 'anything-goes-bbs')
                            : __('Could not save private offline mail preference.', 'anything-goes-bbs');
                        break;
                    case 'prepare':
                        $packet = CM_FIDO_QWK_Mail::export($userId, $packetId, self::value($_POST, 'qwk_color') === '1');
                        if (!is_wp_error($packet)) {
                            wp_safe_redirect(self::url(), 303);
                            exit;
                        }
                        $notice = $packet->get_error_message();
                        break;
                    case 'download':
                        $packet = CM_FIDO_QWK_Mail::recover($userId, $packetId);
                        if (!is_wp_error($packet)) {
                            header('Content-Type: application/octet-stream');
                            header('Content-Disposition: attachment; filename="' . $packet['filename'] . '"');
                            header('Content-Length: ' . strlen($packet['archive']));
                            header('X-Content-Type-Options: nosniff');
                            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The attachment is a binary ZIP. Escaping would corrupt it.
                            echo $packet['archive'];
                            exit;
                        }
                        $notice = $packet->get_error_message();
                        break;
                    case 'ack':
                        $notice = CM_FIDO_QWK_State::acknowledge_packet($userId, $packetId, self::value($_POST, 'packet_token'))
                            ? __('Download confirmed. The next packet will scan for new messages.', 'anything-goes-bbs')
                            : __('That packet is no longer available to confirm.', 'anything-goes-bbs');
                        break;
                    case 'upload':
                        if (!$caller['verified']) {
                            status_header(403);
                            $notice = __('Verify your BBS account before uploading replies.', 'anything-goes-bbs');
                            break;
                        }
                        $results = self::upload($userId, $packetId);
                        if (is_wp_error($results)) {
                            $notice = $results->get_error_message();
                            $results = [];
                        }
                        break;
                }
            }
        }

        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-bbs-home"><div class="cm-fido-bbs-home-inner"><h1>' . esc_html__('Offline mail', 'anything-goes-bbs') . '</h1>';
        self::return_to_bbs();
        if ($notice !== '') {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        if ($caller) {
            self::render_mail($caller, $ticket !== null, $action, $results);
        } else {
            echo '<p><a href="' . esc_url(wp_login_url(self::url())) . '">' . esc_html__('Log in with WordPress', 'anything-goes-bbs') . '</a></p>';
        }
        if (!$ticket) {
            self::form('redeem', $action);
            echo '<label>' . esc_html__('Terminal transfer code', 'anything-goes-bbs') . ' <input name="terminal_code" type="password" maxlength="32" required autocomplete="off"></label> ';
            self::button(__('Open terminal transfer', 'anything-goes-bbs'));
        }
        self::return_to_bbs();
        echo '</div></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function return_to_bbs(): void
    {
        echo '<p><a class="cm-fido-mail-button" href="' . esc_url(CM_FIDO_Menu_Standard::url('messaging')) . '">'
            . esc_html__('Messaging', 'anything-goes-bbs') . '</a></p>';
    }

    private static function upload(int $userId, int $packetId)
    {
        $file = $_FILES['rep_file'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The dispatcher verifies the nonce. Validate PHP upload metadata and the original temporary path below.
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name']) || ($file['size'] ?? 0) > CM_FIDO_QWK_Codec::MAX_BYTES) {
            return new WP_Error('rep_upload', __('Choose a REP archive no larger than 4 MiB.', 'anything-goes-bbs'));
        }
        $archive = file_get_contents($file['tmp_name'], false, null, 0, CM_FIDO_QWK_Codec::MAX_BYTES + 1);
        return is_string($archive) ? CM_FIDO_QWK_Mail::import($userId, $packetId, $archive)
            : new WP_Error('rep_read', __('Could not read the uploaded REP archive.', 'anything-goes-bbs'));
    }

    private static function render_mail(array $caller, bool $ticket, string $action, array $results): void
    {
        $name = CM_FIDO_Messages::terminal_sender_name($caller);
        if ($name !== '') {
            echo '<p>' . esc_html($name) . '</p>';
        }
        if ($ticket) {
            self::form('end', $action);
            self::button(__('End terminal transfer session', 'anything-goes-bbs'));
        }
        echo '<h2>' . esc_html__('Download QWK', 'anything-goes-bbs') . '</h2>';
        if (CM_FIDO_QWK_State::private_eligible($caller)) {
            $enabled = CM_FIDO_QWK_State::private_enabled($caller);
            self::form('private', $action);
            echo '<input type="hidden" name="private_mail" value="' . ($enabled ? '0' : '1') . '">';
            self::button($enabled ? __('Exclude private Personal Mail and NetMail', 'anything-goes-bbs') : __('Include private Personal Mail and NetMail', 'anything-goes-bbs'));
            echo '<p>' . esc_html__('Private mail is off by default. If included, keep your downloaded QWK file private. Private replies use the original owned message reference; confirmed FTN NetMail references select the stored FTN sender and address. For a new private message use conference 0 without a reference: callsign, CALL@route, CALL@JS8, SMTP (first body line TO: email), or FTN (ADDRESS: FTN-address and TO: name on the first two lines). Normal mail permissions apply; JS8 stores for pickup.', 'anything-goes-bbs') . '</p>';
        }
        $packet = CM_FIDO_QWK_State::retained_packet($caller['user_id'], $caller['packet_id']);
        if (!$packet || $packet['acknowledged']) {
            self::form('prepare', $action);
            $color = CM_FIDO_QWK_Mail::prefers_color($caller['user_id'], $caller['packet_id']);
            echo '<label><input type="checkbox" name="qwk_color" value="1" ' . checked($color, true, false) . '> '
                . esc_html__('Include ANSI colors (uncheck for plain text)', 'anything-goes-bbs') . '</label> ';
            self::button(__('Prepare QWK', 'anything-goes-bbs'));
        }
        if ($packet) {
            self::form('download', $action);
            self::button($packet['acknowledged'] ? __('Download the retained packet again', 'anything-goes-bbs') : __('Download QWK', 'anything-goes-bbs'));
            if (!$packet['acknowledged']) {
                echo '<p>' . esc_html__('After saving or opening the QWK file, confirm the download to advance your offline scan.', 'anything-goes-bbs') . '</p>';
                self::form('ack', $action);
                echo '<input type="hidden" name="packet_token" value="' . esc_attr($packet['token']) . '">';
                self::button(__('Confirm saved download', 'anything-goes-bbs'));
            }
        }
        echo '<h2>' . esc_html__('Upload REP', 'anything-goes-bbs') . '</h2>';
        if ($caller['verified']) {
            self::form('upload', $action, true);
            echo '<label>' . esc_html__('REP file', 'anything-goes-bbs') . ' <input type="file" name="rep_file" accept=".rep,.zip" required></label> ';
            self::button(__('Import replies', 'anything-goes-bbs'));
        } else {
            echo '<p>' . esc_html__('Verify your BBS account before uploading replies.', 'anything-goes-bbs') . '</p>';
        }
        self::render_results($results);
    }

    private static function render_results(array $results): void
    {
        if (!$results) {
            return;
        }
        $labels = [
            'posted' => __('Posted', 'anything-goes-bbs'), 'pending' => __('Awaiting moderation', 'anything-goes-bbs'),
            'duplicate' => __('Duplicate', 'anything-goes-bbs'), 'already_imported' => __('Already imported', 'anything-goes-bbs'),
            'rejected' => __('Rejected', 'anything-goes-bbs'), 'unconfirmed' => __('Unconfirmed', 'anything-goes-bbs'),
        ];
        echo '<h3>' . esc_html__('Reply results', 'anything-goes-bbs') . '</h3><ol>';
        foreach ($results as $result) {
            $label = $labels[$result['status']];
            if (isset($result['prior_status'])) {
                $label .= ' (' . $labels[$result['prior_status']] . ')';
            }
            /* translators: 1: QWK conference number. 2: Reply import result. */
            $summary = sprintf(__('Conference %1$d — %2$s', 'anything-goes-bbs'), $result['conference'], $label);
            echo '<li>' . esc_html($summary);
            if (!empty($result['detail'])) {
                echo ' ' . esc_html($result['detail']);
            }
            echo '</li>';
        }
        echo '</ol>';
    }

    public static function init(): void
    {
        add_action('admin_post_cm_fido_area_preferences', [self::class, 'save_area_preferences']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_area_preferences']);
    }

    public static function enqueue_area_preferences(): void
    {
        if (is_user_logged_in() && in_array(get_query_var('cm_fido_route'), ['echomail-groups', 'packet-bulletins'], true)) {
            $script = 'assets/cm-fido-area-preferences.js';
            wp_enqueue_script('cm-fido-area-preferences', CM_FIDO_URL . $script, [],
                (string) filemtime(CM_FIDO_DIR . $script), true);
        }
    }

    public static function save_area_preferences(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $network = self::value($_POST, 'network'); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Select the nonce action from the allowlisted network before handling the form.
        if (!in_array($network, ['echo', 'packet'], true)) {
            wp_die(esc_html__('Invalid area list.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The validated zone selects the nonce action checked before saving.
        $zone = self::value($_POST,'echo_zone');
        if ($zone !== '' && ($network !== 'echo' || !preg_match('/^[0-9]{1,5}$/D',$zone))) wp_die('Invalid network.');
        check_admin_referer('cm_fido_area_preferences_' . $network . ($zone === '' ? '' : '_'.$zone));
        $scope = $zone === '' ? null : CM_FIDO_EchoMail::zoneAreaIds(get_current_user_id(), (int)$zone);
        $downloads = self::checked_conferences($_POST['downloads'] ?? []); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser unslashes and strictly validates conference numbers.
        $subscriptions = self::checked_conferences($_POST['subscriptions'] ?? []); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser unslashes and strictly validates conference numbers.
        $saved = self::value($_POST, 'complete') === '1' && $downloads !== null && $subscriptions !== null
            && CM_FIDO_QWK_State::save_scan(get_current_user_id(), 0, 'selected', $downloads, $subscriptions, $network, $scope);
        $url = CM_FIDO_BBS_URL::url($network === 'echo' ? 'echomail/' : 'packet/bulletins/');
        if ($zone !== '') $url = add_query_arg('network',$zone,$url);
        wp_safe_redirect(add_query_arg('area_preferences', $saved ? 'saved' : 'error', $url), 303);
        exit;
    }

    /** Start the form around one of the existing area lists. */
    public static function open_area_preferences(string $network, ?int $zone = null): ?array
    {
        $user = get_current_user_id();
        $scan = CM_FIDO_QWK_State::scan($user);
        if ($scan === null) {
            return null;
        }
        $status = self::value($_GET, 'area_preferences'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This value only selects a fixed display notice.
        if ($status === 'saved' || $status === 'error') {
            echo '<p role="status">' . esc_html($status === 'saved' ? __('Area preferences saved.', 'anything-goes-bbs')
                : __('Could not save area preferences. Reload the page and try again.', 'anything-goes-bbs')) . '</p>';
        }
        echo '<form class="cm-fido-area-preferences-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_area_preferences_' . $network . ($zone === null ? '' : '_'.$zone));
        if ($zone !== null) echo '<input type="hidden" name="echo_zone" value="'.(int)$zone.'">';
        echo '<input type="hidden" name="action" value="cm_fido_area_preferences">'
            . '<input type="hidden" name="network" value="' . esc_attr($network) . '">';
        $areas = [];
        $canSubscribe = $network !== 'echo' || CM_FIDO_Terminal_Callers::verified($user);
        foreach ($scan['available'] as $number => $area) {
            if ($area->network === $network) {
                $areas[(int) $area->area_id] = [$number, isset($scan['subscriptions'][$number]),
                    isset($scan['conferences'][$number]), $canSubscribe, !empty($area->downloadable)];
            }
        }
        return $areas;
    }

    public static function area_preference_checkboxes(?array $choice, string $area): void
    {
        [$number, $subscribed, $download, $canSubscribe, $canDownload] = $choice ?? [0, false, false, false, false];
        /* translators: %s: Message area name. */
        $subscribeLabel = sprintf(__('Subscribe to %s', 'anything-goes-bbs'), $area);
        /* translators: %s: Message area name. */
        $downloadLabel = sprintf(__('Download %s', 'anything-goes-bbs'), $area);
        echo '<label class="cm-fido-area-choice"><input type="checkbox" name="subscriptions[]" value="' . esc_attr((string) $number)
            . '" aria-label="' . esc_attr($subscribeLabel) . '"'
            . checked($subscribed, true, false) . disabled(!$canSubscribe, true, false) . '>'
            . '<span>' . esc_html__('Subscribe', 'anything-goes-bbs') . '</span></label>';
        echo '<label class="cm-fido-area-choice"><input type="checkbox" name="downloads[]" value="' . esc_attr((string) $number)
            . '" aria-label="' . esc_attr($downloadLabel) . '"'
            . checked($download, true, false) . disabled(!$canDownload, true, false) . '>'
            . '<span>' . esc_html__('Download', 'anything-goes-bbs') . '</span></label>';
    }

    public static function close_area_preferences(): void
    {
        echo '<input type="hidden" name="complete" value="1">';
        echo '<p><button class="cm-fido-mail-button" type="submit">' . esc_html__('Save area preferences', 'anything-goes-bbs')
            . '</button></p></form>';
    }

    private static function checked_conferences($input): ?array
    {
        $input = wp_unslash($input);
        if (is_string($input)) {
            $input = $input === '' ? [] : explode(',', $input);
        }
        if (!is_array($input) || count($input) > 65535) {
            return null;
        }
        foreach ($input as $number) {
            if (!is_string($number) || !preg_match('/^[0-9]{1,5}$/D', $number)) {
                return null;
            }
        }
        return array_map('intval', $input);
    }

    private static function form(string $operation, string $action, bool $upload = false): void
    {
        echo '<form method="post" action="' . esc_url(self::url()) . '"' . ($upload ? ' enctype="multipart/form-data"' : '') . '>';
        wp_nonce_field($action, '_offline_nonce', false);
        echo '<input type="hidden" name="offline_operation" value="' . esc_attr($operation) . '">';
    }

    private static function button(string $label): void
    {
        echo '<button type="submit">' . esc_html($label) . '</button></form>';
    }

    private static function value(array $input, string $name): string
    {
        return is_string($input[$name] ?? null) ? wp_unslash($input[$name]) : '';
    }

    private static function cookie_options(int $expires): array
    {
        return [
            'expires' => $expires, 'path' => wp_parse_url(self::url(), PHP_URL_PATH) ?: '/',
            'secure' => true, 'httponly' => true, 'samesite' => 'Strict',
        ];
    }
}
