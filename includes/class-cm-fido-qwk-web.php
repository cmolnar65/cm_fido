<?php
defined('ABSPATH') || exit;

/** Offline mail forms for WordPress callers and terminal transfer sessions. */
final class CM_FIDO_QWK_Web
{
    private const COOKIE = 'cm_fido_offline';
    private const CSRF_COOKIE = 'cm_fido_offline_form';

    public static function url(): string
    {
        return add_query_arg('offline_mail', '1', home_url('/cm-fido/', 'https'));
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
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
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
            $operation = self::value($_POST, 'offline_operation');
            if (!wp_verify_nonce(self::value($_POST, '_offline_nonce'), $action)) {
                status_header(403);
                $notice = __('This offline mail form expired. Reload the page and try again.', 'cm-fido');
            } elseif ($operation === 'redeem') {
                $session = CM_FIDO_QWK_State::redeem_ticket(strtoupper(trim(self::value($_POST, 'terminal_code'))));
                if ($session !== null && setcookie(self::COOKIE, $session, self::cookie_options(time() + 1800))) {
                    wp_safe_redirect(self::url(), 303);
                    exit;
                }
                $notice = __('The terminal code is invalid, expired, or already used.', 'cm-fido');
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
                    case 'save':
                        $downloads = self::checked_conferences($_POST['downloads'] ?? []);
                        $subscriptions = self::checked_conferences($_POST['subscriptions'] ?? []);
                        $notice = self::value($_POST, 'scan_complete') === '1' && $downloads !== null && $subscriptions !== null
                            && CM_FIDO_QWK_State::save_scan($userId, $packetId, 'selected', $downloads, $subscriptions)
                            ? __('Area preferences saved.', 'cm-fido') : __('Could not save area preferences. Reload the page and try again.', 'cm-fido');
                        break;
                    case 'prepare':
                        $packet = CM_FIDO_QWK_Mail::export($userId, $packetId);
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
                            echo $packet['archive'];
                            exit;
                        }
                        $notice = $packet->get_error_message();
                        break;
                    case 'ack':
                        $notice = CM_FIDO_QWK_State::acknowledge_packet($userId, $packetId, self::value($_POST, 'packet_token'))
                            ? __('Download confirmed. The next packet will scan for new messages.', 'cm-fido')
                            : __('That packet is no longer available to confirm.', 'cm-fido');
                        break;
                    case 'upload':
                        if (!$caller['verified']) {
                            status_header(403);
                            $notice = __('Verify your BBS account before uploading replies.', 'cm-fido');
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
        echo '<main class="cm-fido-bbs-home"><div class="cm-fido-bbs-home-inner"><h1>' . esc_html__('Offline mail', 'cm-fido') . '</h1>';
        self::return_to_bbs();
        if ($notice !== '') {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        if ($caller) {
            self::render_mail($caller, $ticket !== null, $action, $results);
        } else {
            echo '<p><a href="' . esc_url(wp_login_url(self::url())) . '">' . esc_html__('Log in with WordPress', 'cm-fido') . '</a></p>';
        }
        if (!$ticket) {
            self::form('redeem', $action);
            echo '<label>' . esc_html__('Terminal transfer code', 'cm-fido') . ' <input name="terminal_code" type="password" maxlength="32" required autocomplete="off"></label> ';
            self::button(__('Open terminal transfer', 'cm-fido'));
        }
        self::return_to_bbs();
        echo '</div></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function return_to_bbs(): void
    {
        echo '<p><a class="cm-fido-mail-button" href="' . esc_url(home_url('/cm-fido/')) . '">'
            . esc_html__('Return to BBS', 'cm-fido') . '</a></p>';
    }

    private static function upload(int $userId, int $packetId)
    {
        $file = $_FILES['rep_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name']) || ($file['size'] ?? 0) > CM_FIDO_QWK_Codec::MAX_BYTES) {
            return new WP_Error('rep_upload', __('Choose a REP archive no larger than 4 MiB.', 'cm-fido'));
        }
        $archive = file_get_contents($file['tmp_name'], false, null, 0, CM_FIDO_QWK_Codec::MAX_BYTES + 1);
        return is_string($archive) ? CM_FIDO_QWK_Mail::import($userId, $packetId, $archive)
            : new WP_Error('rep_read', __('Could not read the uploaded REP archive.', 'cm-fido'));
    }

    private static function render_mail(array $caller, bool $ticket, string $action, array $results): void
    {
        $name = CM_FIDO_Messages::terminal_sender_name($caller);
        if ($name !== '') {
            echo '<p>' . esc_html($name) . '</p>';
        }
        if ($ticket) {
            self::form('end', $action);
            self::button(__('End terminal transfer session', 'cm-fido'));
        }
        $scan = CM_FIDO_QWK_State::scan($caller['user_id'], $caller['packet_id']);
        if ($scan === null) {
            echo '<p>' . esc_html__('The conference list is unavailable.', 'cm-fido') . '</p>';
            return;
        }
        echo '<h2>' . esc_html__('Download QWK', 'cm-fido') . '</h2>';
        $packet = CM_FIDO_QWK_State::retained_packet($caller['user_id'], $caller['packet_id']);
        if (!$packet || $packet['acknowledged']) {
            self::form('prepare', $action);
            self::button(__('Prepare QWK', 'cm-fido'));
        }
        if ($packet) {
            self::form('download', $action);
            self::button($packet['acknowledged'] ? __('Download the retained packet again', 'cm-fido') : __('Download QWK', 'cm-fido'));
            if (!$packet['acknowledged']) {
                echo '<p>' . esc_html__('After saving or opening the QWK file, confirm the download to advance your offline scan.', 'cm-fido') . '</p>';
                self::form('ack', $action);
                echo '<input type="hidden" name="packet_token" value="' . esc_attr($packet['token']) . '">';
                self::button(__('Confirm saved download', 'cm-fido'));
            }
        }
        echo '<h2>' . esc_html__('Upload REP', 'cm-fido') . '</h2>';
        if ($caller['verified']) {
            self::form('upload', $action, true);
            echo '<label>' . esc_html__('REP file', 'cm-fido') . ' <input type="file" name="rep_file" accept=".rep,.zip" required></label> ';
            self::button(__('Import replies', 'cm-fido'));
        } else {
            echo '<p>' . esc_html__('Verify your BBS account before uploading replies.', 'cm-fido') . '</p>';
        }
        self::render_results($results);
        self::render_scan($scan, $action, $caller['verified']);
    }

    private static function render_results(array $results): void
    {
        if (!$results) {
            return;
        }
        $labels = [
            'posted' => __('Posted', 'cm-fido'), 'pending' => __('Awaiting moderation', 'cm-fido'),
            'duplicate' => __('Duplicate', 'cm-fido'), 'already_imported' => __('Already imported', 'cm-fido'),
            'rejected' => __('Rejected', 'cm-fido'), 'unconfirmed' => __('Unconfirmed', 'cm-fido'),
        ];
        echo '<h3>' . esc_html__('Reply results', 'cm-fido') . '</h3><ol>';
        foreach ($results as $result) {
            $label = $labels[$result['status']];
            if (isset($result['prior_status'])) {
                $label .= ' (' . $labels[$result['prior_status']] . ')';
            }
            echo '<li>' . esc_html(sprintf(__('Conference %1$d — %2$s', 'cm-fido'), $result['conference'], $label));
            if (!empty($result['detail'])) {
                echo ' ' . esc_html($result['detail']);
            }
            echo '</li>';
        }
        echo '</ol>';
    }

    private static function render_scan(array $scan, string $action, bool $verified): void
    {
        echo '<h2>' . esc_html__('Area preferences', 'cm-fido') . '</h2>';
        echo '<p>' . esc_html__('Subscribe saves your area membership. Echomail uses subscriptions to determine where verified callers can post. Download includes unread messages in your QWK packet.', 'cm-fido') . '</p>';
        self::form('save', $action);
        foreach (['packet' => __('Packet bulletins', 'cm-fido'), 'echo' => __('Echomail', 'cm-fido')] as $type => $label) {
            $areas = array_filter($scan['available'], static fn(object $area): bool => $area->network === $type);
            if (!$areas) {
                continue;
            }
            echo '<table class="cm-fido-packet-route-table"><caption>' . esc_html($label) . '</caption><thead><tr>'
                . '<th scope="col">' . esc_html__('Area', 'cm-fido') . '</th><th scope="col">' . esc_html__('Subscribe', 'cm-fido')
                . '</th><th scope="col">' . esc_html__('Download', 'cm-fido') . '</th></tr></thead><tbody>';
            foreach ($areas as $number => $area) {
                $name = $area->display_name && $area->display_name !== $area->area_tag
                    ? $area->area_tag . ' — ' . $area->display_name : $area->area_tag;
                $value = esc_attr((string) $number);
                echo '<tr><th scope="row">' . esc_html($name) . '</th><td><input type="checkbox" name="subscriptions[]" value="' . $value
                    . '" aria-label="' . esc_attr(sprintf(__('Subscribe to %s', 'cm-fido'), $name)) . '"'
                    . checked(isset($scan['subscriptions'][$number]), true, false)
                    . disabled(!$verified && $type === 'echo', true, false) . '></td>'
                    . '<td><input type="checkbox" name="downloads[]" value="' . $value
                    . '" aria-label="' . esc_attr(sprintf(__('Download %s', 'cm-fido'), $name)) . '"'
                    . checked(isset($scan['conferences'][$number]), true, false) . '></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<input type="hidden" name="scan_complete" value="1">';
        self::button(__('Save area preferences', 'cm-fido'));
    }

    private static function checked_conferences($input): ?array
    {
        if (!is_array($input)) {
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
