<?php
/**
 * Administrator-only importer for LinBPQ packet users and forwarding blocks.
 *
 * @package CM_FIDO
 */
defined('ABSPATH') || exit;

final class CM_FIDO_BPQ_Import
{
    private const DB_VERSION = '3';
    private const DB_VERSION_OPTION = 'cm_fido_bpq_import_db_version';
    private const FORWARDING_OPTION = 'cm_fido_packet_forwarding_partners';
    private const FORWARDING_MIGRATION_OPTION = 'cm_fido_bpq_forwarding_migrated';
    private const MAX_FILE_BYTES = 5242880;

    public static function init(): void
    {
        add_action('init', [self::class, 'maybe_install'], 0);
        add_action('admin_post_cm_fido_bpq_import_users', [self::class, 'import_users']);
        add_action('admin_post_cm_fido_bpq_import_forwarding', [self::class, 'import_forwarding']);
    }

    public static function maybe_install(): void
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();
            $users = self::users_table();
            dbDelta("CREATE TABLE {$users} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                callsign varchar(128) NOT NULL,
                callsign_key varchar(128) NOT NULL,
                full_name varchar(128) NOT NULL DEFAULT '',
                home_bbs varchar(128) NOT NULL DEFAULT '',
                qra varchar(16) NOT NULL DEFAULT '',
                postal_code varchar(32) NOT NULL DEFAULT '',
                bpq_password_cipher longtext NULL,
                source_flags bigint(20) unsigned NULL,
                approved tinyint(1) unsigned NOT NULL DEFAULT 1,
                stats_total text NULL,
                stats_last text NULL,
                wordpress_user_id bigint(20) unsigned NULL,
                imported_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY callsign_key (callsign_key),
                UNIQUE KEY wordpress_user_id (wordpress_user_id)
            ) {$collate};");
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
        }
        self::migrate_legacy_forwarding_table();
    }

    private static function users_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_bpq_users';
    }

    private static function legacy_forwarding_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_bpq_forwarding';
    }

    /** Move older imported forwarding rows into the active partner option. */
    private static function migrate_legacy_forwarding_table(): void
    {
        if (get_option(self::FORWARDING_MIGRATION_OPTION)) {
            return;
        }
        global $wpdb;
        $table = self::legacy_forwarding_table();
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            update_option(self::FORWARDING_MIGRATION_OPTION, 1, false);
            return;
        }
        $rows = $wpdb->get_results("SELECT callsign,settings_json,raw_block,enabled,imported_at,updated_at FROM {$table} ORDER BY callsign_key ASC");
        if (!is_array($rows)) {
            return;
        }
        $partners = get_option(self::FORWARDING_OPTION, []);
        $partners = is_array($partners) ? $partners : [];
        $expected = [];
        foreach ($rows as $row) {
            $call = strtoupper(trim((string) ($row->callsign ?? '')));
            if (!self::valid_call($call)) {
                continue;
            }
            $key = 'bpq:' . $call;
            if (!isset($partners[$key]) || !is_array($partners[$key])) {
                $settings = json_decode((string) ($row->settings_json ?? ''), true);
                $settings = is_array($settings) ? $settings : [];
                $partners[$key] = self::forwarding_partner_from_bpq(
                    $call,
                    $settings,
                    (string) ($row->raw_block ?? ''),
                    (int) ($row->enabled ?? 0),
                    (string) ($row->imported_at ?? ''),
                    (string) ($row->updated_at ?? '')
                );
            }
            $expected[$key] = $partners[$key];
        }
        update_option(self::FORWARDING_OPTION, $partners, false);
        $saved = get_option(self::FORWARDING_OPTION, []);
        foreach ($expected as $key => $record) {
            if (!isset($saved[$key]) || !is_array($saved[$key])
                || (string) ($saved[$key]['source_raw_block'] ?? '') !== (string) ($record['source_raw_block'] ?? '')) {
                return;
            }
        }
        if ($wpdb->query("DROP TABLE {$table}") === false) {
            return;
        }
        update_option(self::FORWARDING_MIGRATION_OPTION, 1, false);
    }

    /** Keep every BPQ field while adding the normalized fields used by forwarding. */
    private static function forwarding_partner_from_bpq(string $call, array $settings, string $raw_block, int $source_enabled, string $imported_at, string $updated_at): array
    {
        $normalized = [];
        foreach ($settings as $name => $value) {
            $normalized[strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $name))] = $value;
        }
        $value = static function (array $aliases, $default = '') use ($normalized) {
            foreach ($aliases as $alias) {
                $key = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $alias));
                if (array_key_exists($key, $normalized)) {
                    return $normalized[$key];
                }
            }
            return $default;
        };
        $text = static function ($candidate, string $default = ''): string {
            return is_scalar($candidate) ? trim((string) $candidate) : $default;
        };
        $integer = static function ($candidate, int $default, int $minimum, int $maximum): int {
            if (!is_scalar($candidate) || !preg_match('/^-?\d+$/', (string) $candidate)) { return $default; }
            $number = (int) $candidate;
            return $number >= $minimum && $number <= $maximum ? $number : $default;
        };
        $flag = static function ($candidate, int $default = 0): int {
            if (is_bool($candidate)) { return $candidate ? 1 : 0; }
            if (!is_scalar($candidate)) { return $default; }
            return in_array(strtolower(trim((string) $candidate)), ['1','yes','true','on'], true) ? 1 : 0;
        };
        $source_enabled = $flag($value(['Enabled'], $source_enabled), $source_enabled ? 1 : 0);
        return [
            'partner_type' => 'linbpq',
            'callsign' => $call,
            'to_call' => $call,
            'enabled' => 0,
            'source_enabled' => $source_enabled,
            'at_callsign' => strtoupper($text($value(['ATCalls','ATCall','AT']))),
            'times' => $text($value(['Times','FWDTimes','ForwardingTimes'], '0100-2359')),
            'connect_script' => $text($value(['ConnectScript','Connect'])) ,
            'bulletin_areas' => strtoupper($text($value(['HierarchicalRoutes','HRoutes','FloodBullRoutes','BullRoutes']))),
            'hierarchical_routes' => strtoupper($text($value(['HierarchicalRoutes','HRoutes','FloodBullRoutes','BullRoutes']))),
            'hr_routes' => strtoupper($text($value(['HR','HRRoute','HRRoutes','PersonalRoutes']))),
            'bbs_ha' => strtoupper($text($value(['BBSHA','BBS_HA']))),
            'interval' => $integer($value(['Interval','ForwardingInterval','FWDInterval']), 3600, 60, 604800),
            'request_reverse' => $flag($value(['RequestReverse','RequestReverseForwarding','ReverseRequest'])),
            'reverse_interval' => $integer($value(['ReverseInterval','RequestReverseInterval','RevFwdInterval']), 2400, 60, 604800),
            'send_new_without_poll' => $flag($value(['SendNewWithoutPoll','SendNewMsgs','SendNewMessages']), 1),
            'fbb_blocked' => $flag($value(['FBBBlocked','BlockedMode']), 1),
            'max_block' => $integer($value(['MaxBlock','MaxBlockSize']), 1000, 1, 65535),
            'personal_only' => $flag($value(['PersonalOnly','SendPersonalOnly','SendPersonalMailOnly'])),
            'allow_binary' => $flag($value(['AllowBinary']), 1),
            'use_b1' => $flag($value(['UseB1','B1']), 1),
            'use_b2' => $flag($value(['UseB2','B2']), 1),
            'ctrl_z' => $flag($value(['CtrlZ','SendCtrlZ'])),
            'incoming_timeout' => $integer($value(['IncomingTimeout','IncomingConnectTimeout']), 120, 1, 3600),
            'source_settings' => $settings,
            'source_raw_block' => $raw_block,
            'imported_at' => $imported_at,
            'source_updated_at' => $updated_at,
        ];
    }

    public static function find_identity(string $call): ?object
    {
        global $wpdb;
        $call = strtoupper(trim($call));
        if ($call === '') { return null; }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::users_table() . ' WHERE callsign_key=%s LIMIT 1', $call));
        return is_object($row) ? $row : null;
    }

    public static function verify_identity_password(object $identity, string $password): bool
    {
        if ($password === '' || (string) ($identity->bpq_password_cipher ?? '') === '') { return false; }
        $stored = self::decrypt_password((string) $identity->bpq_password_cipher);
        return is_string($stored) && hash_equals($stored, $password);
    }

    public static function link_identity(string $call, int $user_id): bool
    {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::users_table() . ' SET wordpress_user_id=%d, updated_at=%s WHERE callsign_key=%s AND (wordpress_user_id IS NULL OR wordpress_user_id=%d)',
            $user_id, current_time('mysql', true), strtoupper($call), $user_id
        ));
        return $updated === 1 || ($updated === 0 && self::identity_is_linked_to($call, $user_id));
    }

    private static function identity_is_linked_to(string $call, int $user_id): bool
    {
        $identity = self::find_identity($call);
        return $identity && (int) ($identity->wordpress_user_id ?? 0) === $user_id;
    }

    public static function unlink_other_identities(int $user_id, string $keep_call): bool
    {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::users_table() . ' SET wordpress_user_id=NULL,updated_at=%s WHERE wordpress_user_id=%d AND callsign_key<>%s',
            current_time('mysql', true), $user_id, strtoupper($keep_call)
        ));
        return $updated !== false;
    }

    /** Convert LinBPQ user flags with direct packet-profile equivalents. */
    public static function profile_flags(?int $flags): array
    {
        $flags = max(0, (int) $flags);
        return [
            'excluded' => ($flags & 0x00001) ? 1 : 0,
            'expert' => ($flags & 0x00004) ? 1 : 0,
            'sysop_user' => ($flags & 0x00008) ? 1 : 0,
            'bbs_user' => ($flags & 0x00010) ? 1 : 0,
            'redirect_to_rms' => ($flags & 0x00020) ? 1 : 0,
            'pms_user' => ($flags & 0x00800) ? 1 : 0,
            'permit_email' => ($flags & 0x01000) ? 1 : 0,
            'hold_messages' => ($flags & 0x02000) ? 1 : 0,
            'include_sysop_msgs_lm' => ($flags & 0x08000) ? 1 : 0,
            'dont_add_winlink' => ($flags & 0x20000) ? 1 : 0,
            'allow_sending_bulls' => ($flags & 0x40000) ? 0 : 1,
            'nts_mps' => ($flags & 0x80000) ? 1 : 0,
        ];
    }

    public static function render_admin_panel(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $result_key = 'cm_fido_bpq_import_result_' . get_current_user_id();
        $result = get_transient($result_key);
        if (is_array($result)) {
            delete_transient($result_key);
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(
                __('BPQ import finished: %1$d added, %2$d updated with blank fields, %3$d unchanged, %4$d skipped.', 'cm-fido'),
                (int) $result['added'], (int) $result['updated'], (int) $result['unchanged'], (int) $result['skipped']
            )) . '</p></div>';
        }
        global $wpdb;
        $user_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::users_table());
        $partners = get_option(self::FORWARDING_OPTION, []);
        $forward_count = 0;
        foreach (is_array($partners) ? $partners : [] as $partner_key => $partner) {
            if (strpos((string) $partner_key, 'bpq:') === 0 && is_array($partner)) { $forward_count++; }
        }
        echo '<section class="postbox" style="padding:1rem;margin:1rem 0"><h2>' . esc_html__('Import LinBPQ Users and Forwarding', 'cm-fido') . '</h2>';
        echo '<p>' . esc_html(sprintf(__('Stored packet identities: %1$d · Forwarding configurations: %2$d', 'cm-fido'), $user_count, $forward_count)) . '</p>';
        echo '<p>' . esc_html__('Choose the LinBPQ linmail.cfg file. User and forwarding imports are separate so you can review the users before importing forwarding. Existing values are filled only when blank; imported settings are not activated by this import.', 'cm-fido') . '</p>';
        echo '<p>' . esc_html__('Imported BPQ passwords are encrypted using the WordPress AUTH_KEY, SECURE_AUTH_KEY, AUTH_SALT, SECURE_AUTH_SALT, and NONCE_SALT constants. Keep those values stable or existing imported passwords cannot be decrypted. Plaintext passwords are not shown or logged.', 'cm-fido') . '</p>';
        self::render_upload_form('cm_fido_bpq_import_users', __('Import Users', 'cm-fido'));
        self::render_upload_form('cm_fido_bpq_import_forwarding', __('Import Forwarding', 'cm-fido'));
        echo '</section>';
        if ($user_count > 0) {
            $identities = $wpdb->get_results('SELECT callsign,full_name,home_bbs,qra,postal_code,source_flags,approved,stats_total,stats_last,wordpress_user_id,imported_at,updated_at FROM ' . self::users_table() . ' ORDER BY callsign_key ASC LIMIT 5000');
            echo '<h2>' . esc_html__('Imported BPQ Packet Identities', 'cm-fido') . '</h2><table class="widefat striped"><thead><tr>';
            foreach (['Callsign','Name','Home BBS','QRA','ZIP / Postal Code','BPQ Flags','WordPress Account','Details'] as $heading) {
                echo '<th>' . esc_html__($heading, 'cm-fido') . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($identities as $identity) {
                $linked = (int) ($identity->wordpress_user_id ?? 0);
                $account = $linked > 0 ? get_userdata($linked) : false;
                $flag_labels = [
                    'excluded' => __('Excluded', 'cm-fido'), 'expert' => __('Expert', 'cm-fido'),
                    'sysop_user' => __('SYSOP', 'cm-fido'), 'bbs_user' => __('BBS', 'cm-fido'),
                    'redirect_to_rms' => __('Redirect to RMS', 'cm-fido'), 'pms_user' => __('PMS', 'cm-fido'),
                    'permit_email' => __('Permit Email', 'cm-fido'), 'hold_messages' => __('Hold Messages', 'cm-fido'),
                    'include_sysop_msgs_lm' => __('Include SYSOP messages in LM', 'cm-fido'),
                    'dont_add_winlink' => __('Do not add Winlink flag', 'cm-fido'),
                    'allow_sending_bulls' => __('Allow sending bulletins', 'cm-fido'), 'nts_mps' => __('NTS MPS', 'cm-fido'),
                ];
                $active_flags = [];
                foreach (self::profile_flags($identity->source_flags === null ? null : (int) $identity->source_flags) as $key => $enabled) {
                    if ($enabled && isset($flag_labels[$key])) { $active_flags[] = $flag_labels[$key]; }
                }
                echo '<tr><td>' . esc_html((string) $identity->callsign) . '</td><td>' . esc_html((string) $identity->full_name) . '</td><td>' . esc_html((string) $identity->home_bbs) . '</td><td>' . esc_html((string) $identity->qra) . '</td><td>' . esc_html((string) $identity->postal_code) . '</td><td>' . esc_html($identity->source_flags === null ? '—' : (string) $identity->source_flags) . '</td><td>';
                if ($account) {
                    echo '<a href="' . esc_url(get_edit_user_link($linked)) . '">' . esc_html($account->user_login) . '</a>';
                } else {
                    echo esc_html($linked ? __('Deleted account', 'cm-fido') : __('Unlinked', 'cm-fido'));
                }
                echo '</td><td><details><summary>' . esc_html__('View details', 'cm-fido') . '</summary><dl>';
                echo '<dt>' . esc_html__('BPQ approval', 'cm-fido') . '</dt><dd>' . esc_html(!empty($identity->approved) ? __('Approved imported identity', 'cm-fido') : __('Not approved', 'cm-fido')) . '</dd>';
                echo '<dt>' . esc_html__('Decoded BPQ flags', 'cm-fido') . '</dt><dd>' . esc_html($active_flags ? implode(', ', $active_flags) : __('No flags set', 'cm-fido')) . '</dd>';
                echo '<dt>' . esc_html__('Total statistics', 'cm-fido') . '</dt><dd>' . esc_html((string) ($identity->stats_total ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Last session statistics', 'cm-fido') . '</dt><dd>' . esc_html((string) ($identity->stats_last ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Imported', 'cm-fido') . '</dt><dd>' . esc_html((string) ($identity->imported_at ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Last updated', 'cm-fido') . '</dt><dd>' . esc_html((string) ($identity->updated_at ?? '')) . '</dd>';
                echo '</dl><p class="description">' . esc_html__('The encrypted BPQ password is intentionally not displayed.', 'cm-fido') . '</p></details></td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    private static function render_upload_form(string $action, string $label): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data" style="margin:.75rem 0">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        wp_nonce_field($action);
        echo '<label>' . esc_html__('linmail.cfg file', 'cm-fido') . ' <input type="file" name="linmail_cfg" accept=".cfg,.txt" required /></label> ';
        submit_button($label, 'secondary', 'submit', false);
        echo '</form>';
    }

    public static function import_users(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_bpq_import_users');
        $source = self::uploaded_config();
        $key = self::encryption_key();
        if ($key === null) {
            wp_die(esc_html__('BPQ password import requires Sodium and all five WordPress authentication/salt constants. No data was imported.', 'cm-fido'), '', ['response' => 500]);
        }
        $section = self::extract_section($source, 'BBSUsers');
        if ($section === null) {
            wp_die(esc_html__('The uploaded file does not contain a readable BBSUsers section.', 'cm-fido'), '', ['response' => 400]);
        }
        $records = self::parse_users($section);
        if (!$records) {
            wp_die(esc_html__('No valid packet user records were found. No data was imported.', 'cm-fido'), '', ['response' => 400]);
        }
        $result = self::store_users($records, $key);
        self::finish($result);
    }

    public static function import_forwarding(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_bpq_import_forwarding');
        $source = self::uploaded_config();
        $section = self::extract_section($source, 'BBSForwarding');
        if ($section === null) {
            wp_die(esc_html__('The uploaded file does not contain a readable BBSForwarding section.', 'cm-fido'), '', ['response' => 400]);
        }
        $records = self::parse_forwarding($section);
        if (!$records) {
            wp_die(esc_html__('No forwarding blocks were found. No data was imported.', 'cm-fido'), '', ['response' => 400]);
        }
        $result = self::store_forwarding($records);
        self::finish($result);
    }

    private static function uploaded_config(): string
    {
        if (empty($_FILES['linmail_cfg']) || !is_array($_FILES['linmail_cfg'])) {
            wp_die(esc_html__('Choose a LinBPQ configuration file.', 'cm-fido'), '', ['response' => 400]);
        }
        $file = $_FILES['linmail_cfg'];
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) < 1 || (int) $file['size'] > self::MAX_FILE_BYTES) {
            wp_die(esc_html__('The uploaded file is empty, too large, or could not be read. The maximum size is 5 MB.', 'cm-fido'), '', ['response' => 400]);
        }
        $source = file_get_contents((string) $file['tmp_name']);
        if (!is_string($source) || $source === '' || strpos($source, "\0") !== false) {
            wp_die(esc_html__('The uploaded configuration file could not be read as text.', 'cm-fido'), '', ['response' => 400]);
        }
        return $source;
    }

    private static function extract_section(string $source, string $section): ?string
    {
        if (!preg_match('/(?:^|\n)\s*' . preg_quote($section, '/') . '\s*:/i', $source, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $match[0][1] + strlen($match[0][0]);
        $open = strpos($source, '{', $start);
        if ($open === false) {
            return null;
        }
        $close = self::matching_brace($source, $open);
        return $close === null ? null : substr($source, $open + 1, $close - $open - 1);
    }

    private static function matching_brace(string $source, int $open): ?int
    {
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $line_comment = false;
        $block_comment = false;
        $length = strlen($source);
        for ($i = $open; $i < $length; $i++) {
            $char = $source[$i];
            $next = $i + 1 < $length ? $source[$i + 1] : '';
            if ($line_comment) {
                if ($char === "\n") { $line_comment = false; }
                continue;
            }
            if ($block_comment) {
                if ($char === '*' && $next === '/') { $block_comment = false; $i++; }
                continue;
            }
            if ($quoted) {
                if ($escaped) { $escaped = false; continue; }
                if ($char === '\\') { $escaped = true; continue; }
                if ($char === '"') { $quoted = false; }
                continue;
            }
            if ($char === '"') { $quoted = true; continue; }
            if ($char === '/' && $next === '/') { $line_comment = true; $i++; continue; }
            if ($char === '/' && $next === '*') { $block_comment = true; $i++; continue; }
            if ($char === '#') { $line_comment = true; continue; }
            if ($char === '{') { $depth++; continue; }
            if ($char === '}' && --$depth === 0) { return $i; }
        }
        return null;
    }

    private static function parse_users(string $section): array
    {
        $records = [];
        if (!preg_match_all('/^\s*(\*?[A-Za-z0-9][A-Za-z0-9_\/.+-]{0,127})\s*=\s*"((?:\\\\.|[^"\\\\])*)"\s*;?\s*$/m', $section, $matches, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($matches as $match) {
            $parts = explode('^', stripcslashes($match[2]));
            if (count($parts) < 16) { continue; }
            $call = strtoupper(ltrim(trim($match[1]), '*'));
            if (!self::valid_call($call)) { continue; }
            $flags = is_numeric($parts[8]) ? max(0, (int) $parts[8]) : null;
            $records[$call] = [
                'callsign' => $call,
                'callsign_key' => $call,
                'full_name' => self::limit_text($parts[0], 128),
                'home_bbs' => strtoupper(self::limit_text($parts[2], 128)),
                'qra' => strtoupper(self::limit_text($parts[3], 16)),
                'postal_code' => self::limit_text($parts[5], 32),
                'password' => (string) $parts[4],
                'source_flags' => $flags,
                'stats_total' => self::limit_text($parts[14], 255),
                'stats_last' => self::limit_text($parts[15], 255),
            ];
        }
        return array_values($records);
    }

    private static function parse_forwarding(string $section): array
    {
        $records = [];
        if (!preg_match_all('/(?:^|\n)\s*([A-Za-z0-9][A-Za-z0-9_\/.+-]{0,127})\s*:\s*\{/m', $section, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($matches as $match) {
            $call = strtoupper($match[1][0]);
            if (!self::valid_call($call)) { continue; }
            $open = strpos($section, '{', $match[0][1]);
            $close = $open === false ? null : self::matching_brace($section, $open);
            if ($close === null) { continue; }
            $raw = substr($section, $open + 1, $close - $open - 1);
            $settings = [];
            if (preg_match_all('/^\s*([A-Za-z][A-Za-z0-9_]*)\s*=\s*(?:"((?:\\\\.|[^"\\\\])*)"|(-?[0-9]+))\s*;?\s*$/m', $raw, $fields, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
                foreach ($fields as $field) {
                    $settings[$field[1]] = $field[2] !== null
                        ? stripcslashes($field[2])
                        : (int) ($field[3] ?? 0);
                }
            }
            if (!$settings) { continue; }
            $records[$call] = [
                'callsign' => $call,
                'callsign_key' => $call,
                'settings_json' => wp_json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'raw_block' => $raw,
                'enabled' => !empty($settings['Enabled']) ? 1 : 0,
            ];
        }
        return array_values($records);
    }

    private static function store_users(array $records, string $key): array
    {
        global $wpdb;
        $table = self::users_table();
        $counts = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
        $wpdb->query('START TRANSACTION');
        try {
            foreach ($records as $record) {
                $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE callsign_key=%s FOR UPDATE", $record['callsign_key']));
                $password_cipher = $record['password'] === '' ? null : self::encrypt_password($record['password'], $key);
                unset($record['password']);
                if (!$existing) {
                    $now = current_time('mysql', true);
                    $insert = $record + ['bpq_password_cipher' => $password_cipher, 'imported_at' => $now, 'updated_at' => $now];
                    if ($wpdb->insert($table, $insert) === false) { $counts['skipped']++; continue; }
                    $counts['added']++;
                    self::fill_linked_profile($record);
                    continue;
                }
                $fill = [];
                foreach (['full_name','home_bbs','qra','postal_code','stats_total','stats_last'] as $column) {
                    if ((string) $existing->{$column} === '' && (string) $record[$column] !== '') { $fill[$column] = $record[$column]; }
                }
                if ($existing->source_flags === null && $record['source_flags'] !== null) { $fill['source_flags'] = $record['source_flags']; }
                if ((string) ($existing->bpq_password_cipher ?? '') === '' && $password_cipher !== null) { $fill['bpq_password_cipher'] = $password_cipher; }
                if ($fill) {
                    $fill['updated_at'] = current_time('mysql', true);
                    if ($wpdb->update($table, $fill, ['id' => (int) $existing->id]) === false) { $counts['skipped']++; continue; }
                    $counts['updated']++;
                    self::fill_linked_profile(array_merge((array) $existing, $record));
                } else {
                    $counts['unchanged']++;
                }
            }
            $wpdb->query('COMMIT');
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            wp_die(esc_html__('The BPQ user import failed. No partial import was retained.', 'cm-fido'), '', ['response' => 500]);
        }
        return $counts;
    }

    private static function fill_linked_profile(array $record): void
    {
        if (!class_exists('CM_FIDO_Packet_Users')) { return; }
        CM_FIDO_Packet_Users::fill_imported_profile_fields($record);
    }

    private static function store_forwarding(array $records): array
    {
        $partners = get_option(self::FORWARDING_OPTION, []);
        $partners = is_array($partners) ? $partners : [];
        $counts = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
        foreach ($records as $record) {
            $call = strtoupper((string) ($record['callsign'] ?? ''));
            if (!self::valid_call($call)) { $counts['skipped']++; continue; }
            $key = 'bpq:' . $call;
            if (isset($partners[$key]) && is_array($partners[$key])) {
                $counts['unchanged']++;
                continue;
            }
            $now = current_time('mysql', true);
            $settings = json_decode((string) ($record['settings_json'] ?? ''), true);
            $settings = is_array($settings) ? $settings : [];
            $partners[$key] = self::forwarding_partner_from_bpq(
                $call,
                $settings,
                (string) ($record['raw_block'] ?? ''),
                (int) ($record['enabled'] ?? 0),
                $now,
                $now
            );
            $counts['added']++;
        }
        if (update_option(self::FORWARDING_OPTION, $partners, false) === false
            && get_option(self::FORWARDING_OPTION, []) !== $partners) {
            wp_die(esc_html__('The BPQ forwarding import could not be saved. The previous forwarding settings were retained.', 'cm-fido'), '', ['response' => 500]);
        }
        return $counts;
    }

    private static function encryption_key(): ?string
    {
        if (!function_exists('sodium_crypto_secretbox') || !function_exists('hash_hkdf')) { return null; }
        $names = ['AUTH_KEY','SECURE_AUTH_KEY','AUTH_SALT','SECURE_AUTH_SALT','NONCE_SALT'];
        $parts = [];
        foreach ($names as $name) {
            if (!defined($name) || !is_string(constant($name)) || strlen((string) constant($name)) < 32) { return null; }
            $parts[] = (string) constant($name);
        }
        return hash_hkdf('sha256', implode("\0", $parts), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'cm-fido-bpq-passwords-v1', 'cm-fido');
    }

    private static function encrypt_password(string $password, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $key));
    }

    public static function decrypt_password(string $ciphertext): ?string
    {
        if (strpos($ciphertext, 'v1:') !== 0) { return null; }
        $key = self::encryption_key();
        $encoded = base64_decode(substr($ciphertext, 3), true);
        if ($key === null || !is_string($encoded) || strlen($encoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) { return null; }
        $nonce = substr($encoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($encoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        return is_string($plain) ? $plain : null;
    }

    private static function valid_call(string $call): bool
    {
        return $call !== '' && strlen($call) <= 128 && preg_match('/^[A-Z0-9][A-Z0-9_\/.+-]*$/', $call) === 1;
    }

    private static function limit_text(string $value, int $limit): string
    {
        return substr(trim(sanitize_text_field($value)), 0, $limit);
    }

    private static function finish(array $result): void
    {
        set_transient('cm_fido_bpq_import_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('options-general.php?page=cm-fido-packet-users'));
        exit;
    }

    private static function require_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to import BPQ users.', 'cm-fido'), '', ['response' => 403]);
        }
    }
}
