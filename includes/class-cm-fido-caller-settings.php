<?php

defined('ABSPATH') || exit;

/** Self-service preferences, keyed the same way as the caller's offline mail. */
final class CM_FIDO_Caller_Settings
{
    private const OPTIONS = [
        'newmail' => ['subscribed', 'all'],
        'reader' => ['all', 'unread'],
        'display' => ['auto', 'ascii', 'cp437', 'utf8'],
        'theme' => ['default', 'classic', 'amber', 'green'],
        'menus' => ['menu', 'text'],
        'help' => ['normal', 'expert'],
        'protocol' => ['zmodem', 'ymodem'],
        'quote' => ['on', 'off'],
    ];

    /** Run after all three identity tables are installed. Never change archived cards. */
    public static function resetLegacyExpert(): void
    {
        global $wpdb;
        $marker='cm_fido_expert_reset_v1';
        if (get_option($marker)) return;
        $cards=CM_FIDO_BPQ_Import::users_table();
        $profiles=$wpdb->prefix.'cm_fido_packet_users';
        $accounts=$wpdb->prefix.'cm_fido_accounts';
        $lock='cm_fido_menus_'.md5(DB_NAME.$wpdb->prefix);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the one-time Expert reset across processes under a database lock.
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)',$lock))!==1) return;
        try {
            // A concurrent request may have finished while this request waited.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the one-time Expert reset across processes under a database lock.
            if ($wpdb->get_var($wpdb->prepare('SELECT option_id FROM %i WHERE option_name=%s',$wpdb->options,$marker)) || $wpdb->last_error) return;
            // Either station flag protects both sides of an identity, including managed links.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the one-time Expert reset across processes under a database lock.
            if ($wpdb->query($wpdb->prepare(
                'UPDATE %i p LEFT JOIN %i a ON a.packet_id=p.id
                 LEFT JOIN %i u ON u.user_id=COALESCE(NULLIF(p.wordpress_user_id,0),a.wp_id)
                 SET p.source_flags=p.source_flags & ~4
                 WHERE (p.source_flags & 20)=4 AND COALESCE(u.bbs_user,0)=0',
                $cards,$accounts,$profiles
            ))===false) return;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the one-time Expert reset across processes under a database lock.
            if ($wpdb->query($wpdb->prepare(
                'UPDATE %i u LEFT JOIN %i a ON a.wp_id=u.user_id
                 LEFT JOIN %i p ON p.wordpress_user_id=u.user_id
                 LEFT JOIN %i m ON m.id=a.packet_id
                 SET u.expert=0 WHERE u.expert<>0 AND u.bbs_user=0
                 AND (COALESCE(p.source_flags,0) & 16)=0 AND (COALESCE(m.source_flags,0) & 16)=0',
                $profiles,$accounts,$cards,$cards
            ))===false) return;
            update_option($marker,1,false);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate the one-time Expert reset across processes under a database lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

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
        // Old settings are upgraded lazily. Never rewrite station records or preferences during analysis.
        if ($caller && class_exists(CM_FIDO_Services::class) && empty($saved['menu_revision'])
            && !CM_FIDO_Services::station((int)$caller['user_id'],(int)$caller['packet_id'])) {
            $saved=array_replace((array)$saved,['menus'=>'menu','display'=>'auto','help'=>'normal','menu_revision'=>1]);
            update_option(self::option_key($caller),$saved,false);
        }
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
        if ($old === $new) return true;
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::station($user,$packet)) $new['menu_revision']=1;
        return update_option($key, $new, false);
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
        $native = !$caller['user_id'] && $identity ? (int)$identity->id : 0;
        if ($native) $sender = CM_FIDO_Terminal_Callers::packetSender($native);
        $profile = $sender['profile'] ?? null;
        $account=class_exists(CM_FIDO_Accounts::class)?CM_FIDO_Accounts::account((int)$caller['packet_id'],(int)$caller['user_id']):null;
        return [
            __('BBS verification', 'anything-goes-bbs') => $caller['verified'] ? __('Verified', 'anything-goes-bbs') : __('Awaiting verification', 'anything-goes-bbs'),
            __('Account type', 'anything-goes-bbs') => ($caller['user_id'] && $caller['packet_id']) || ($account && $account->status==='active') ? __('Linked WordPress and terminal identity', 'anything-goes-bbs')
                : ($caller['user_id'] ? __('WordPress', 'anything-goes-bbs') : __('Terminal only', 'anything-goes-bbs')),
            __('Approved callsign', 'anything-goes-bbs') => ($sender['callsign'] ?? (!empty($identity->approved) ? $identity->callsign : '')) ?: __('None', 'anything-goes-bbs'),
            __('Echomail posting', 'anything-goes-bbs') => $caller['verified'] && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('echo',$user,$packet)) ? __('Subscribed groups, subject to area rules', 'anything-goes-bbs') : __('Read only', 'anything-goes-bbs'),
            __('Packet Personal Mail (Permit Email)', 'anything-goes-bbs') => $profile && !empty($profile->permit_email)
                ? __('Granted', 'anything-goes-bbs') : __('Sending requires an approved callsign and Permit Email', 'anything-goes-bbs'),
            __('Packet bulletin posting', 'anything-goes-bbs') => ($caller['user_id'] || $native) && CM_FIDO_Packet_Bulletins::user_can_compose_bulletins($caller['user_id'], $native)
                ? __('Allowed in enabled areas', 'anything-goes-bbs') : __('Requires an approved callsign, Allow Sending Bulls, and station permission', 'anything-goes-bbs'),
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
            wp_die(esc_html__('Caller settings are unavailable for this account.', 'anything-goes-bbs'), '', ['response' => 403]);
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
                ? __('Caller settings saved.', 'anything-goes-bbs') : __('Could not save caller settings.', 'anything-goes-bbs');
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller_Notices::save checks each known preference and normalizes switches.
            $notices = is_array($_POST['notices'] ?? null) ? wp_unslash($_POST['notices']) : [];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The same save method checks the allowed RF notice preferences.
            $radio = is_array($_POST['rf_notices'] ?? null) ? wp_unslash($_POST['rf_notices']) : [];
            try {
                if ($notices || $radio) CM_FIDO_Caller_Notices::save($user,0,$notices,$radio);
            } catch (RuntimeException $error) {
                $notice .= ' '.$error->getMessage();
            }
        }
        $saved = self::preferences($user);
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail"><header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="'
            . esc_url(CM_FIDO_Menu_Standard::url('home')) . '">' . esc_html__('Main Menu', 'anything-goes-bbs') . '</a><h1>'
            . esc_html__('Caller Settings', 'anything-goes-bbs') . '</h1></header>';
        if ($notice !== '') {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        echo '<h2>' . esc_html__('Account and access', 'anything-goes-bbs') . '</h2><dl>';
        foreach ($account as $label => $value) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd>';
        }
        echo '</dl><p>';
        $links = [
            CM_FIDO_First_Login::url() => __('First-login tour', 'anything-goes-bbs'),
            CM_FIDO_BBS_URL::url('packet/profile/') => __('Edit Packet profile or request a callsign', 'anything-goes-bbs'),
            CM_FIDO_BBS_URL::url('echomail/') => __('Echomail subscriptions', 'anything-goes-bbs'),
            CM_FIDO_BBS_URL::url('packet/bulletins/') => __('Packet area preferences', 'anything-goes-bbs'),
            add_query_arg('contact_sysop', '1', CM_FIDO_BBS_URL::url()) => __('Contact Sysop', 'anything-goes-bbs'),
            wp_lostpassword_url(self::url()) => __('Reset WordPress password', 'anything-goes-bbs'),
        ];
        foreach ($links as $url => $label) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url($url) . '">' . esc_html($label) . '</a> ';
        }
        echo '</p><h2>' . esc_html__('Preferences', 'anything-goes-bbs') . '</h2><form method="post" action="' . esc_url(self::url()) . '">';
        wp_nonce_field('cm_fido_save_caller_settings');
        $labels = [
            'newmail' => [__('Default New Mail view', 'anything-goes-bbs'), [__('Subscribed areas', 'anything-goes-bbs'), __('All readable areas', 'anything-goes-bbs')]],
            'reader' => [__('Default reader view', 'anything-goes-bbs'), [__('All messages', 'anything-goes-bbs'), __('Unread only', 'anything-goes-bbs')]],
            'display' => [__('Default terminal display', 'anything-goes-bbs'), [__('Automatic terminal detection', 'anything-goes-bbs'), 'ASCII', 'CP437', 'UTF-8']],
            'theme' => [__('Terminal theme', 'anything-goes-bbs'), [__('Station default', 'anything-goes-bbs'), __('Classic', 'anything-goes-bbs'), __('Amber', 'anything-goes-bbs'), __('Green', 'anything-goes-bbs')]],
            'menus' => [__('Terminal navigation', 'anything-goes-bbs'), [__('Menus when available', 'anything-goes-bbs'), __('Text commands', 'anything-goes-bbs')]],
            'help' => [__('Terminal help', 'anything-goes-bbs'), [__('Normal (automatic menus)', 'anything-goes-bbs'), __('Expert (menus on request)', 'anything-goes-bbs')]],
            'protocol' => [__('QWK Telnet download protocol', 'anything-goes-bbs'), ['ZMODEM', 'YMODEM']],
            'quote' => [__('Quote bulletin replies in the terminal', 'anything-goes-bbs'), [__('On', 'anything-goes-bbs'), __('Off', 'anything-goes-bbs')]],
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
        CM_FIDO_Caller_Notices::form($user);
        echo '<button class="cm-fido-mail-button" type="submit">' . esc_html__('Save caller settings', 'anything-goes-bbs')
            . '</button></form></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
