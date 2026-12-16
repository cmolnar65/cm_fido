<?php

defined('ABSPATH') || exit;

/** Self-service preferences, keyed the same way as the caller's offline mail. */
final class CM_FIDO_Caller_Settings
{
    private const OPTIONS = [
        'newmail' => ['subscribed', 'all'],
        'reader' => ['all', 'unread'],
        'display' => ['auto', 'ascii', 'cp437', 'utf8'],
        'menus' => ['menu', 'text'],
        'help' => ['normal', 'expert'],
        'protocol' => ['zmodem', 'ymodem'],
        'quote' => ['on', 'off'],
    ];

    public static function url(): string
    {
        return add_query_arg('caller_settings', '1', CM_FIDO_BBS_URL::url());
    }

    private static function option_key(array $caller): string
    {
        return 'cm_fido_caller_settings_' . str_replace(':', '_', $caller['key']);
    }

    public static function preferences(int $user, int $packet = 0): array
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        $saved = $caller ? get_option(self::option_key($caller), []) : [];
        $preferences = [];
        foreach (self::OPTIONS as $field => $choices) {
            if (in_array($saved[$field] ?? null, $choices, true)) {
                $preferences[$field] = $saved[$field];
            }
        }
        return $preferences;
    }

    public static function save(int $user, int $packet, array $changes): bool
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        if (!$caller || !$changes) {
            return false;
        }
        foreach ($changes as $field => $value) {
            if (!in_array($value, self::OPTIONS[$field] ?? [], true)) {
                return false;
            }
        }
        $key = self::option_key($caller);
        $old = self::preferences($user, $packet);
        $new = array_replace($old, $changes);
        return $old === $new || update_option($key, $new, false);
    }

    /** Uses actual account data and posting checks. No permissions are editable here. */
    public static function account(int $user, int $packet): ?array
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        if (!$caller) {
            return null;
        }
        $identity = $caller['packet_id'] ? CM_FIDO_BPQ_Import::identity_by_id($caller['packet_id']) : null;
        $sender = $caller['user_id'] ? CM_FIDO_Packet_Users::approved_sender_for_user($caller['user_id']) : null;
        $profile = $sender['profile'] ?? null;
        return [
            __('BBS verification', 'cm-fido') => $caller['verified'] ? __('Verified', 'cm-fido') : __('Awaiting verification', 'cm-fido'),
            __('Account type', 'cm-fido') => $caller['user_id'] && $caller['packet_id'] ? __('Linked WordPress and terminal identity', 'cm-fido')
                : ($caller['user_id'] ? __('WordPress', 'cm-fido') : __('Terminal only', 'cm-fido')),
            __('Approved callsign', 'cm-fido') => ($sender['callsign'] ?? (!empty($identity->approved) ? $identity->callsign : '')) ?: __('None', 'cm-fido'),
            __('Echomail posting', 'cm-fido') => $caller['verified'] ? __('Subscribed groups, subject to area rules', 'cm-fido') : __('Read only', 'cm-fido'),
            __('Packet Personal Mail (Permit Email)', 'cm-fido') => $profile && !empty($profile->permit_email)
                ? __('Granted', 'cm-fido') : __('Requires an approved Packet profile and Permit Email', 'cm-fido'),
            __('Packet bulletin posting', 'cm-fido') => $caller['user_id'] && CM_FIDO_Packet_Bulletins::user_can_compose_bulletins($caller['user_id'])
                ? __('Allowed in enabled areas', 'cm-fido') : __('Requires an approved callsign, Allow Sending Bulls, and station permission', 'cm-fido'),
        ];
    }

    public static function terminal_profile(int $user, int $packet, string $field, string $value): string
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        if (!$caller || !in_array($field, ['NAME', 'QTH', 'ZIP', 'HOMEBBS'], true)) {
            return 'Use SETTINGS PROFILE NAME, QTH, ZIP, or HOMEBBS, optionally followed by a new value.';
        }
        if ($caller['user_id'] > 0) {
            return CM_FIDO_Packet_Users::terminal_profile($caller['user_id'])
                ? CM_FIDO_Packet_Users::terminal_profile_field($caller['user_id'], $field, $value)
                : 'Open your Packet profile on the web to edit these fields.';
        }
        $identity = CM_FIDO_BPQ_Import::identity_by_id($caller['packet_id']);
        if (!$identity) {
            return 'Caller profile unavailable.';
        }
        [$column, $limit] = [
            'NAME' => ['full_name', 128], 'QTH' => ['caller_qth', 128],
            'ZIP' => ['postal_code', 32], 'HOMEBBS' => ['home_bbs', 128],
        ][$field];
        if ($value === '') {
            return $field . ': ' . (($identity->$column ?? '') ?: '(unset)');
        }
        $value = sanitize_text_field($value);
        if ($value === '' || strlen($value) > $limit) {
            return 'Invalid profile value.';
        }
        if ($field === 'HOMEBBS') {
            $value = strtoupper($value);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update only the authenticated terminal identity and a fixed profile column.
        $saved = $wpdb->update(CM_FIDO_BPQ_Import::users_table(), [$column => $value, 'updated_at' => current_time('mysql', true)],
            ['id' => $caller['packet_id'], 'wordpress_user_id' => $identity->wordpress_user_id]);
        return $saved === false ? 'Could not update your profile.' : $field . ': ' . $value;
    }

    public static function web(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
            exit;
        }
        nocache_headers();
        $user = get_current_user_id();
        $account = self::account($user, 0);
        if ($account === null) {
            wp_die(esc_html__('Caller settings are unavailable for this account.', 'cm-fido'), '', ['response' => 403]);
        }
        $notice = '';
        if (isset($_SERVER['REQUEST_METHOD']) && 'POST' === sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) {
            check_admin_referer('cm_fido_save_caller_settings');
            $changes = [];
            foreach (self::OPTIONS as $field => $choices) {
                $changes[$field] = isset($_POST[$field]) && is_string($_POST[$field])
                    ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
            }
            $notice = self::save($user, 0, $changes)
                ? __('Caller settings saved.', 'cm-fido') : __('Could not save caller settings.', 'cm-fido');
        }
        $saved = self::preferences($user);
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail"><header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="'
            . esc_url(CM_FIDO_BBS_URL::url()) . '">' . esc_html__('Return to BBS', 'cm-fido') . '</a><h1>'
            . esc_html__('Caller Settings', 'cm-fido') . '</h1></header>';
        if ($notice !== '') {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        echo '<h2>' . esc_html__('Account and access', 'cm-fido') . '</h2><dl>';
        foreach ($account as $label => $value) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd>';
        }
        echo '</dl><p>';
        $links = [
            CM_FIDO_BBS_URL::url('packet/profile/') => __('Edit Packet profile or request a callsign', 'cm-fido'),
            CM_FIDO_BBS_URL::url('echomail/') => __('Echomail subscriptions', 'cm-fido'),
            CM_FIDO_BBS_URL::url('packet/bulletins/') => __('Packet area preferences', 'cm-fido'),
            add_query_arg('contact_sysop', '1', CM_FIDO_BBS_URL::url()) => __('Contact Sysop', 'cm-fido'),
            wp_lostpassword_url(self::url()) => __('Reset WordPress password', 'cm-fido'),
        ];
        foreach ($links as $url => $label) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url($url) . '">' . esc_html($label) . '</a> ';
        }
        echo '</p><h2>' . esc_html__('Preferences', 'cm-fido') . '</h2><form method="post" action="' . esc_url(self::url()) . '">';
        wp_nonce_field('cm_fido_save_caller_settings');
        $labels = [
            'newmail' => [__('Default New Mail view', 'cm-fido'), [__('Subscribed areas', 'cm-fido'), __('All readable areas', 'cm-fido')]],
            'reader' => [__('Default reader view', 'cm-fido'), [__('All messages', 'cm-fido'), __('Unread only', 'cm-fido')]],
            'display' => [__('Default terminal display', 'cm-fido'), [__('Automatic / existing terminal preference', 'cm-fido'), 'ASCII', 'CP437', 'UTF-8']],
            'menus' => [__('Terminal navigation', 'cm-fido'), [__('Menus when available', 'cm-fido'), __('Text commands', 'cm-fido')]],
            'help' => [__('Terminal help', 'cm-fido'), [__('Normal', 'cm-fido'), __('Expert', 'cm-fido')]],
            'protocol' => [__('QWK Telnet download protocol', 'cm-fido'), ['ZMODEM', 'YMODEM']],
            'quote' => [__('Quote bulletin replies in the terminal', 'cm-fido'), [__('On', 'cm-fido'), __('Off', 'cm-fido')]],
        ];
        foreach (self::OPTIONS as $field => $choices) {
            [$label, $values] = $labels[$field];
            echo '<p><label>' . esc_html($label) . ' <select name="' . esc_attr($field) . '">';
            foreach ($choices as $i => $value) {
                echo '<option value="' . esc_attr($value) . '"' . selected($saved[$field] ?? $choices[0], $value, false)
                    . '>' . esc_html($values[$i]) . '</option>';
            }
            echo '</select></label></p>';
        }
        echo '<button class="cm-fido-mail-button" type="submit">' . esc_html__('Save caller settings', 'cm-fido')
            . '</button></form></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
