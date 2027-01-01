<?php
/**
 * Administrator-only importer for LinBPQ packet users and forwarding blocks.
 *
 * @package CM_FIDO
 */
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_BPQ_Import
{
    private const DB_VERSION = '6';
    private const DB_VERSION_OPTION = 'cm_fido_bpq_import_db_version';
    private const FORWARDING_OPTION = 'cm_fido_packet_forwarding_partners';
    private const FORWARDING_MIGRATION_OPTION = 'cm_fido_bpq_forwarding_migrated';
    private const MAX_FILE_BYTES = 5242880;

    public static function init(): void
    {
        add_action('init', [self::class, 'maybe_install'], 0);
        add_action('admin_post_cm_fido_bpq_import_users', [self::class, 'import_users']);
        add_action('admin_post_cm_fido_bpq_import_forwarding', [self::class, 'import_forwarding']);
        add_action('admin_post_cm_fido_bpq_save_identity', [self::class, 'save_identity']);
        add_action('admin_post_cm_fido_create_packet_user', [self::class, 'create_identity']);
    }

    public static function maybe_install(): void
    {
        if (!CM_FIDO_Schema::current(self::DB_VERSION_OPTION, self::DB_VERSION)) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();
            $users = self::users_table();
            if (!CM_FIDO_Schema::apply("CREATE TABLE {$users} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                caller_login varchar(254) NULL,
                caller_state varchar(12) NOT NULL DEFAULT '',
                caller_password_hash varchar(255) NOT NULL DEFAULT '',
                caller_email varchar(254) NOT NULL DEFAULT '',
                caller_qth varchar(128) NOT NULL DEFAULT '',
                caller_requested_call varchar(6) NOT NULL DEFAULT '',
                caller_reviewed_by bigint(20) unsigned NOT NULL DEFAULT 0,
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
                UNIQUE KEY caller_login (caller_login),
                UNIQUE KEY wordpress_user_id (wordpress_user_id)
            ) {$collate};", self::DB_VERSION_OPTION, self::DB_VERSION)) {
                return;
            }
            $callerMail = CM_FIDO_Terminal_Callers::mailTable();
            if (!CM_FIDO_Schema::apply("CREATE TABLE $callerMail (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                caller_id bigint(20) unsigned NOT NULL,
                from_sysop tinyint(1) unsigned NOT NULL DEFAULT 0,
                sysop_id bigint(20) unsigned NOT NULL DEFAULT 0,
                subject varchar(255) NOT NULL,
                body text NOT NULL,
                read_at datetime NULL DEFAULT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY caller_mail (caller_id,from_sysop,id)
            ) $collate;", self::DB_VERSION_OPTION, self::DB_VERSION)) {
                return;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($callerMail))) !== $callerMail
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                || $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $users, $wpdb->esc_like('caller_login'))) !== 'caller_login'
                || $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $callerMail, 'read_at')) !== 'read_at') {
                return;
            }
            // Schema::complete checks column names and keys, not widths.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the live schema or update the matching caller atomically.
            $loginColumn=$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s',$users,$wpdb->esc_like('caller_login')));
            if (strtolower($loginColumn->Type??'')!=='varchar(254)') return;
            CM_FIDO_Schema::mark(self::DB_VERSION_OPTION, self::DB_VERSION);
        }
        self::migrate_legacy_forwarding_table();
    }

    public static function users_table(): string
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            update_option(self::FORWARDING_MIGRATION_OPTION, 1, false);
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT callsign,settings_json,raw_block,enabled,imported_at,updated_at FROM %i ORDER BY callsign_key ASC", $table));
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Remove the obsolete plugin table after its rows are migrated.
        if ($wpdb->query($wpdb->prepare("DROP TABLE %i", $table)) === false) {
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
        $route_text = static function ($candidate) use ($text): string {
            $route = $text($candidate);
            return $route === '0' ? '' : $route;
        };
        $source_enabled = $flag($value(['Enabled'], $source_enabled), $source_enabled ? 1 : 0);
        return [
            'partner_type' => 'linbpq',
            'callsign' => $call,
            'to_call' => $call,
            'to_calls' => strtoupper($route_text($value(['TOCalls']))),
            'enabled' => 0,
            'source_enabled' => $source_enabled,
            'at_callsign' => strtoupper($route_text($value(['ATCalls','ATCall','AT']))),
            'times' => $text($value(['Times','FWDTimes','ForwardingTimes'], '0100-2359')),
            'connect_script' => $text($value(['ConnectScript','Connect'])) ,
            'bulletin_areas' => strtoupper($route_text($value(['BulletinAreas','FwdAreas','ForwardingAreas','Areas']))),
            'hierarchical_routes' => strtoupper($route_text($value(['HierarchicalRoutes','HRoutes','FloodBullRoutes','BullRoutes']))),
            'hr_routes' => strtoupper($route_text($value(['HRoutesP','HR','HRRoute','HRRoutesP','PersonalRoutes']))),
            'bbs_ha' => strtoupper($text($value(['BBSHA','BBS_HA']))),
            'interval' => $integer($value(['Interval','ForwardingInterval','FwdInterval']), 3600, 60, 604800),
            'request_reverse' => $flag($value(['RequestReverse','RequestReverseForwarding','ReverseRequest'])),
            'reverse_interval' => $integer($value(['ReverseInterval','RequestReverseInterval','RevFwdInterval']), 2400, 60, 604800),
            'send_new_without_poll' => $flag($value(['SendNewWithoutPoll','SendNewMsgs','SendNewMessages','FWDNewImmediately']), 1),
            'fbb_blocked' => $flag($value(['FBBBlocked','BlockedMode','AllowBlocked']), 1),
            'max_block' => $integer($value(['MaxBlock','MaxBlockSize','MaxFBBBlock']), 1000, 1, 65535),
            'personal_only' => $flag($value(['PersonalOnly','SendPersonalOnly','SendPersonalMailOnly','FWDPersonalsOnly'])),
            'allow_binary' => $flag($value(['AllowBinary','AllowCompressed']), 1),
            'use_b1' => $flag($value(['UseB1','UseB1Protocol','B1']), 1),
            'use_b2' => $flag($value(['UseB2','UseB2Protocol','B2']), 1),
            'ctrl_z' => $flag($value(['CtrlZ','SendCtrlZ'])),
            'incoming_timeout' => $integer($value(['IncomingTimeout','IncomingConnectTimeout','ConTimeout']), 120, 1, 3600),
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE callsign_key=%s LIMIT 1', self::users_table(), $call));
        return is_object($row) ? $row : null;
    }

    public static function replaceTerminalPassword(object $row,string $new): bool
    {
        global $wpdb;
        if ($row->caller_login) {
            $data=['caller_password_hash'=>password_hash($new,PASSWORD_DEFAULT)];
        } else {
            $key=self::encryption_key();
            if (!$key) return false;
            $data=['bpq_password_cipher'=>self::encrypt_password($new,$key)];
        }
        $data['updated_at']=gmdate('Y-m-d H:i:s');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the live schema or update the matching caller atomically.
        return 1===$wpdb->update(self::users_table(),$data,['id'=>$row->id,'approved'=>(int)$row->approved,'caller_state'=>$row->caller_state,'wordpress_user_id'=>$row->wordpress_user_id,
            'caller_password_hash'=>$row->caller_password_hash,'bpq_password_cipher'=>$row->bpq_password_cipher]);
    }

    public static function verify_identity_password(object $identity, string $password): bool
    {
        if (($identity->caller_password_hash??'')==='!shared') return false;
        if ($password === '' || (string) ($identity->bpq_password_cipher ?? '') === '') { return false; }
        $stored = self::decrypt_password((string) $identity->bpq_password_cipher);
        return is_string($stored) && hash_equals($stored, $password);
    }

    public static function link_identity(string $call, int $user_id): bool
    {
        global $wpdb;
        if (class_exists(CM_FIDO_Accounts::class) && (get_user_meta($user_id,'_cm_fido_owner',true)
            || CM_FIDO_Accounts::managed((int)(self::find_identity($call)->id??0)))) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET wordpress_user_id=%d, updated_at=%s WHERE callsign_key=%s AND caller_login IS NULL AND (wordpress_user_id IS NULL OR wordpress_user_id=%d)',
            self::users_table(), $user_id, current_time('mysql', true), strtoupper($call), $user_id));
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET wordpress_user_id=NULL,updated_at=%s WHERE wordpress_user_id=%d AND callsign_key<>%s AND caller_state=''",
            self::users_table(), current_time('mysql', true), $user_id, strtoupper($keep_call)));
        return $updated !== false;
    }

    /** Convert LinPacket permissions with direct packet-profile equivalents. */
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

    /** Whether the Packet Users screen is currently showing one imported record. */
    public static function is_editing_identity(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        return current_user_can('manage_options') && absint($_GET['edit_bpq'] ?? 0) > 0;
    }

    public static function render_admin_panel(bool $toolsOnly=false): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $result_key = 'cm_fido_bpq_import_result_' . get_current_user_id();
        $result = get_transient($result_key);
        if (is_array($result)) {
            delete_transient($result_key);
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(
                /* translators: 1: records added. 2: records updated. 3: records unchanged. 4: records skipped. */
                __('BPQ import finished: %1$d added, %2$d updated with blank fields, %3$d unchanged, %4$d skipped.', 'anything-goes-bbs'),
                (int) $result['added'], (int) $result['updated'], (int) $result['unchanged'], (int) $result['skipped']
            )) . '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $edit_id = absint($_GET['edit_bpq'] ?? 0);
        if ($edit_id > 0) {
            self::render_identity_editor($edit_id);
            return;
        }
        self::render_new_identity();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $user_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE caller_login IS NULL', self::users_table()));
        $partners = get_option(self::FORWARDING_OPTION, []);
        $forward_count = 0;
        foreach (is_array($partners) ? $partners : [] as $partner_key => $partner) {
            if (strpos((string) $partner_key, 'bpq:') === 0 && is_array($partner)) { $forward_count++; }
        }
        echo '<section class="postbox" style="padding:1rem;margin:1rem 0"><h2 id="bbs-import">' . esc_html__('Import LinBPQ Users and Forwarding', 'anything-goes-bbs') . '</h2>';
        /* translators: 1: number of packet identities. 2: number of forwarding configurations. */
        echo '<p>' . esc_html(sprintf(__('Stored packet identities: %1$d · Forwarding configurations: %2$d', 'anything-goes-bbs'), $user_count, $forward_count)) . '</p>';
        echo '<p>' . esc_html__('Choose the LinBPQ linmail.cfg file. User and forwarding imports are separate so you can review the users before importing forwarding. Existing values are filled only when blank; imported settings are not activated by this import.', 'anything-goes-bbs') . '</p>';
        echo '<p>' . esc_html__('Imported BPQ passwords are encrypted using the WordPress AUTH_KEY, SECURE_AUTH_KEY, AUTH_SALT, SECURE_AUTH_SALT, and NONCE_SALT constants. Keep those values stable or existing imported passwords cannot be decrypted. Plaintext passwords are not shown or logged.', 'anything-goes-bbs') . '</p>';
        self::render_upload_form('cm_fido_bpq_import_users', __('Import Users', 'anything-goes-bbs'));
        self::render_upload_form('cm_fido_bpq_import_forwarding', __('Import Forwarding', 'anything-goes-bbs'));
        echo '</section>';
        if (!$toolsOnly && $user_count > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $identities = $wpdb->get_results($wpdb->prepare('SELECT id,callsign,full_name,home_bbs,qra,postal_code,source_flags,approved,stats_total,stats_last,wordpress_user_id,imported_at,updated_at FROM %i WHERE caller_login IS NULL ORDER BY callsign_key ASC LIMIT 5000', self::users_table()));
            echo '<h2>' . esc_html__('Packet-only and imported BPQ identities', 'anything-goes-bbs') . '</h2><table class="widefat striped"><thead><tr>';
            $headings = [
                __('Callsign', 'anything-goes-bbs'), __('Name', 'anything-goes-bbs'), __('Home BBS', 'anything-goes-bbs'), __('QRA', 'anything-goes-bbs'),
                __('ZIP / Postal Code', 'anything-goes-bbs'), __('BPQ Flags', 'anything-goes-bbs'), __('WordPress Account', 'anything-goes-bbs'), __('Details', 'anything-goes-bbs'),
            ];
            foreach ($headings as $heading) {
                echo '<th>' . esc_html($heading) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($identities as $identity) {
                $linked = (int) ($identity->wordpress_user_id ?? 0);
                $account = $linked > 0 ? get_userdata($linked) : false;
                $flag_labels = self::imported_flag_fields();
                $active_flags = [];
                $word = self::low_flag_word($identity->source_flags === null ? null : (string) $identity->source_flags);
                foreach ($flag_labels as [$bit, $label, $inverted]) {
                    $enabled = (($word & $bit) !== 0) !== $inverted;
                    if ($enabled) { $active_flags[] = $label; }
                }
                $edit_url = add_query_arg(['page' => 'cm-fido-packet-users', 'edit_bpq' => (int) $identity->id], admin_url('admin.php'));
                echo '<tr><td><strong>' . esc_html((string) $identity->callsign) . '</strong><br /><a href="' . esc_url($edit_url) . '">' . esc_html__('Edit packet identity', 'anything-goes-bbs') . '</a></td><td>' . esc_html((string) $identity->full_name) . '</td><td>' . esc_html((string) $identity->home_bbs) . '</td><td>' . esc_html((string) $identity->qra) . '</td><td>' . esc_html((string) $identity->postal_code) . '</td><td>' . esc_html($identity->source_flags === null ? '—' : (string) $identity->source_flags) . '</td><td>';
                if ($account) {
                    echo '<a href="' . esc_url(get_edit_user_link($linked)) . '">' . esc_html($account->user_login) . '</a>';
                } else {
                    echo esc_html($linked ? __('Deleted account', 'anything-goes-bbs') : __('Unlinked', 'anything-goes-bbs'));
                }
                echo '</td><td><details><summary>' . esc_html__('View details', 'anything-goes-bbs') . '</summary><dl>';
                echo '<dt>' . esc_html__('Packet identity approval', 'anything-goes-bbs') . '</dt><dd>' . esc_html(!empty($identity->approved) ? __('Approved packet identity', 'anything-goes-bbs') : __('Not approved', 'anything-goes-bbs')) . '</dd>';
                echo '<dt>' . esc_html__('Decoded BPQ flags', 'anything-goes-bbs') . '</dt><dd>' . esc_html($active_flags ? implode(', ', $active_flags) : __('No flags set', 'anything-goes-bbs')) . '</dd>';
                echo '<dt>' . esc_html__('Total statistics', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($identity->stats_total ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Last session statistics', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($identity->stats_last ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Imported', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($identity->imported_at ?? '')) . '</dd>';
                echo '<dt>' . esc_html__('Last updated', 'anything-goes-bbs') . '</dt><dd>' . esc_html((string) ($identity->updated_at ?? '')) . '</dd>';
                echo '</dl><p class="description">' . esc_html__('The encrypted BPQ password is intentionally not displayed.', 'anything-goes-bbs') . '</p></details></td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    private static function render_new_identity(): void
    {
        echo '<details class="postbox" style="padding:1rem;margin:1rem 0"><summary><strong>'
            . esc_html__('New Packet User', 'anything-goes-bbs') . '</strong></summary>';
        echo '<p>' . esc_html__('Create a packet terminal account with a callsign and password. A WordPress account is optional and can be linked later.', 'anything-goes-bbs') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="cm_fido_create_packet_user" />';
        wp_nonce_field('cm_fido_create_packet_user');
        echo '<table class="form-table" role="presentation"><tbody>';
        self::editor_text_row('callsign', __('Callsign', 'anything-goes-bbs'), '', 16);
        self::editor_text_row('full_name', __('Name', 'anything-goes-bbs'), '', 128);
        self::editor_text_row('home_bbs', __('Home BBS', 'anything-goes-bbs'), '', 128);
        self::editor_text_row('qra', __('QRA / Grid', 'anything-goes-bbs'), '', 16);
        self::editor_text_row('postal_code', __('ZIP / Postal Code', 'anything-goes-bbs'), '', 32);
        echo '<tr><th scope="row"><label for="cm-fido-new-packet-password">' . esc_html__('Packet password', 'anything-goes-bbs')
            . '</label></th><td><input type="password" id="cm-fido-new-packet-password" name="packet_password" autocomplete="new-password" minlength="8" maxlength="128" required /></td></tr>';
        echo '</tbody></table>';
        submit_button(__('Create packet user', 'anything-goes-bbs'));
        echo '</form></details>';
    }

    public static function create_identity(): void
    {
        self::require_admin();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Use the New Packet User form.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        check_admin_referer('cm_fido_create_packet_user');

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The callsign must match the base callsign pattern below.
        $call = strtoupper(trim(is_string($_POST['callsign'] ?? null) ? wp_unslash($_POST['callsign']) : ''));
        $name = self::limit_text(sanitize_text_field(wp_unslash($_POST['full_name'] ?? '')), 128);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The password must pass the printable-character and length checks below.
        $password = is_string($_POST['packet_password'] ?? null) ? wp_unslash($_POST['packet_password']) : '';
        if (!preg_match('/^(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{3,6}$/D', $call) || $name === ''
            || strlen($password) < 8 || strlen($password) > 128 || trim($password) !== $password
            || preg_match('/[^ -~]/', $password)) {
            wp_die(esc_html__('Enter a base callsign, a name, and a packet password of 8–128 printable characters without surrounding spaces.', 'anything-goes-bbs'),
                '', ['response' => 400, 'back_link' => true]);
        }
        $key = self::encryption_key();
        if ($key === null) {
            wp_die(esc_html__('Packet password encryption is unavailable. The user was not created.', 'anything-goes-bbs'), '', ['response' => 500]);
        }

        global $wpdb;
        $claims = $wpdb->prefix . 'cm_fido_packet_callsigns';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $claim = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE callsign_key=%s LIMIT 1", $claims, $call));
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Could not verify the packet callsign.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        if ($claim !== null || get_user_by('login', $call) || self::find_identity($call)) {
            wp_die(esc_html__('That callsign is already in use or awaiting review. Open the existing user record instead.', 'anything-goes-bbs'),
                '', ['response' => 409, 'back_link' => true]);
        }
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $inserted = $wpdb->insert(self::users_table(), [
            'callsign' => $call,
            'callsign_key' => $call,
            'full_name' => $name,
            'home_bbs' => strtoupper(self::limit_text(sanitize_text_field(wp_unslash($_POST['home_bbs'] ?? '')), 128)),
            'qra' => strtoupper(self::limit_text(sanitize_text_field(wp_unslash($_POST['qra'] ?? '')), 16)),
            'postal_code' => self::limit_text(sanitize_text_field(wp_unslash($_POST['postal_code'] ?? '')), 32),
            'bpq_password_cipher' => self::encrypt_password($password, $key),
            'source_flags' => 0x40000,
            'approved' => 1,
            'wordpress_user_id' => null,
            'imported_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted !== 1) {
            wp_die(esc_html__('Could not create the packet user. Check that the callsign is still available.', 'anything-goes-bbs'),
                '', ['response' => 409, 'back_link' => true]);
        }
        self::redirect_identity_editor((int) $wpdb->insert_id, '1');
    }

    public static function render_identity_editor(int $identity_id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $identity = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d LIMIT 1', self::users_table(), $identity_id));
        if (!is_object($identity) || !empty($identity->caller_login)) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Imported BPQ identity not found.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        $profile_table = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $suggestion = $wpdb->get_row($wpdb->prepare(
            "SELECT user_id FROM %i WHERE callsign=%s OR requested_callsign=%s ORDER BY (approval_status='approved') DESC LIMIT 1",
            $profile_table, (string) $identity->callsign, (string) $identity->callsign));
        $suggested_user_id = is_object($suggestion) ? (int) $suggestion->user_id : 0;
        $selected_user_id = (int) ($identity->wordpress_user_id ?? 0);
        $accounts = get_users([
            'fields' => ['ID', 'user_login', 'display_name'],
            'orderby' => 'display_name',
            'order' => 'ASC',
            'number' => 2000,
        ]);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $notice = sanitize_key(wp_unslash($_GET['bpq_saved'] ?? ''));
        $back_url = admin_url('admin.php?page=cm-fido-packet-users');
        echo '<section class="postbox" style="padding:1rem;margin:1rem 0">';
        /* translators: Packet identity callsign. */
        echo '<h2>' . esc_html(sprintf(__('Edit packet identity: %s', 'anything-goes-bbs'), (string) $identity->callsign)) . '</h2>';
        if ($notice === '1') {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Packet identity saved.', 'anything-goes-bbs') . '</p></div>';
        } elseif ($notice === 'error') {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('The user could not be saved. Check the callsign, account link, and field values.', 'anything-goes-bbs') . '</p></div>';
        }
        echo '<p>' . esc_html__('Verify ownership before linking to a WordPress account. Existing passwords are preserved.', 'anything-goes-bbs') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="cm_fido_bpq_save_identity" /><input type="hidden" name="identity_id" value="' . esc_attr((string) $identity_id) . '" />';
        wp_nonce_field('cm_fido_bpq_save_identity_' . $identity_id);
        echo '<table class="form-table" role="presentation"><tbody>';
        self::editor_text_row('callsign', __('Callsign', 'anything-goes-bbs'), (string) $identity->callsign, 128);
        self::editor_text_row('full_name', __('Name', 'anything-goes-bbs'), (string) $identity->full_name, 128);
        self::editor_text_row('home_bbs', __('Home BBS', 'anything-goes-bbs'), (string) $identity->home_bbs, 128);
        self::editor_text_row('qra', __('QRA / Grid', 'anything-goes-bbs'), (string) $identity->qra, 16);
        self::editor_text_row('postal_code', __('ZIP / Postal Code', 'anything-goes-bbs'), (string) $identity->postal_code, 32);
        self::render_imported_flags($identity->source_flags === null ? null : (string) $identity->source_flags);
        echo '<tr><th scope="row"><label for="cm-fido-bpq-stats-total">' . esc_html__('Total statistics', 'anything-goes-bbs') . '</label></th><td><textarea class="large-text" rows="2" id="cm-fido-bpq-stats-total" name="stats_total">' . esc_textarea((string) ($identity->stats_total ?? '')) . '</textarea></td></tr>';
        echo '<tr><th scope="row"><label for="cm-fido-bpq-stats-last">' . esc_html__('Last session statistics', 'anything-goes-bbs') . '</label></th><td><textarea class="large-text" rows="2" id="cm-fido-bpq-stats-last" name="stats_last">' . esc_textarea((string) ($identity->stats_last ?? '')) . '</textarea></td></tr>';
        $directory=class_exists(CM_FIDO_Accounts::class)?CM_FIDO_Accounts::account($identity_id):null;
        if (empty($directory->shared)) {
            echo '<tr><th scope="row"><label for="cm-fido-bpq-new-password">' . esc_html__('Set terminal password', 'anything-goes-bbs') . '</label></th><td><input class="regular-text" type="password" autocomplete="new-password" id="cm-fido-bpq-new-password" name="bpq_password" value="" /><p class="description">' . esc_html__('Leave blank to keep the current encrypted password. The existing password is never displayed.', 'anything-goes-bbs') . '</p></td></tr>';
        }
        if (!empty($directory->managed) || !empty($directory->shared)) {
            echo '<tr><th>WordPress login</th><td>'.esc_html(get_userdata((int)$directory->wp_id)->user_login??'Unavailable')
                .'<input type="hidden" name="wordpress_user_id" value="'.(int)$selected_user_id.'"></td></tr>';
        } else {
            echo '<tr><th scope="row"><label for="cm-fido-bpq-account">' . esc_html__('Linked WordPress account', 'anything-goes-bbs') . '</label></th><td><select class="regular-text" id="cm-fido-bpq-account" name="wordpress_user_id"><option value="0">' . esc_html__('Not linked', 'anything-goes-bbs') . '</option>';
            foreach (is_array($accounts) ? $accounts : [] as $account) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $other = $wpdb->get_row($wpdb->prepare(
                    'SELECT callsign FROM %i WHERE wordpress_user_id=%d AND id<>%d LIMIT 1',
                    self::users_table(), (int) $account->ID, $identity_id));
                $label = (string) $account->display_name . ' (' . (string) $account->user_login . ')';
                /* translators: Callsign of the identity already linked to this account. */
                if (is_object($other)) { $label .= ' — ' . sprintf(__('already linked to %s', 'anything-goes-bbs'), (string) $other->callsign); }
                $value = (int) $account->ID;
                if ($value === $suggested_user_id && !$selected_user_id && !$other) {
                    $label .= ' — ' . __('Matching packet callsign', 'anything-goes-bbs');
                }
                echo '<option value="' . esc_attr((string) $value) . '"' . selected($selected_user_id, $value, false) . (is_object($other) ? ' disabled="disabled"' : '') . '>' . esc_html($label) . '</option>';
            }
            echo '</select><p class="description">' . esc_html__('Verify ownership before linking. Only one packet identity can be linked to each WordPress account.', 'anything-goes-bbs') . '</p></td></tr>';
        }
        echo '<tr><th scope="row">' . esc_html__('Packet identity approval', 'anything-goes-bbs') . '</th><td><label><input type="checkbox" name="approved" value="1"' . checked(!empty($identity->approved), true, false) . ' /> ' . esc_html__('Approved for packet login', 'anything-goes-bbs') . '</label></td></tr>';
        echo '</tbody></table>';
        submit_button(__('Save packet identity', 'anything-goes-bbs'));
        echo '</form>';
        CM_FIDO_Winlink::renderAccount((string) $identity->callsign);
        echo '<p><a href="' . esc_url($back_url) . '">← ' . esc_html__('Back to Packet Users', 'anything-goes-bbs') . '</a></p></section>';
    }

    /** LinBPQ's persisted user flag bits, with the bulletin prohibition shown as permission. */
    private static function imported_flag_fields(): array
    {
        return [
            'bbs_user' => [0x00010, __('BBS', 'anything-goes-bbs'), false],
            'expert' => [0x00004, __('Expert', 'anything-goes-bbs'), false],
            'sysop_user' => [0x00008, __('SYSOP', 'anything-goes-bbs'), false],
            'excluded' => [0x00001, __('Excluded', 'anything-goes-bbs'), false],
            'pms_user' => [0x00800, __('PMS', 'anything-goes-bbs'), false],
            'permit_email' => [0x01000, __('Permit Email', 'anything-goes-bbs'), false],
            'hold_messages' => [0x02000, __('Hold Messages', 'anything-goes-bbs'), false],
            'allow_sending_bulls' => [0x40000, __('Allow sending bulletins', 'anything-goes-bbs'), true],
            'include_sysop_msgs_lm' => [0x08000, __('Include SYSOP messages in LM', 'anything-goes-bbs'), false],
            'redirect_to_rms' => [0x00020, __('Redirect to RMS', 'anything-goes-bbs'), false],
            'poll_rms' => [0x04000, __('Poll RMS', 'anything-goes-bbs'), false],
            'rms_express_user' => [0x10000, __('Winlink Express User', 'anything-goes-bbs'), false],
            'dont_add_winlink' => [0x20000, __('Do not add Winlink flag', 'anything-goes-bbs'), false],
            'nts_mps' => [0x80000, __('NTS MPS', 'anything-goes-bbs'), false],
            'aprs_mail_for' => [0x100000, __('Send APRS notification for new mail', 'anything-goes-bbs'), false],
            // Unmapped BPQ bits remain in the original word and are never editable.
        ];
    }

    /** Read the low 32 bits without casting the stored unsigned bigint to a signed PHP integer. */
    private static function low_flag_word(?string $flags): int
    {
        $word = 0;
        foreach (str_split((string) $flags) as $digit) {
            $word = ($word * 10 + (int) $digit) & 0xFFFFFFFF;
        }
        return $word;
    }

    private static function update_imported_flag_word(?string $original, int $word): ?string
    {
        $difference = $word - self::low_flag_word($original);
        if ($difference === 0) {
            return $original;
        }

        // Apply the low-word change using decimal chunks so the upper bits survive.
        $prefix = (int) substr((string) $original, 0, -10);
        $suffix = (int) substr((string) $original, -10) + $difference;
        if ($suffix < 0) {
            --$prefix;
            $suffix += 10000000000;
        } elseif ($suffix >= 10000000000) {
            ++$prefix;
            $suffix -= 10000000000;
        }
        return $prefix > 0 ? sprintf('%d%010d', $prefix, $suffix) : (string) $suffix;
    }

    public static function editedFlags(?string $flags, array $submitted, int $ssid): ?string
    {
        $word = (self::low_flag_word($flags) & ~0xF0000000) | ((int) $ssid << 28);
        foreach (self::imported_flag_fields() as $key => [$bit, , $inverted]) {
            $enabled = ($submitted[$key] ?? '') === '1';
            $word = ($enabled !== $inverted) ? ($word | $bit) : ($word & ~$bit);
        }
        return self::update_imported_flag_word($flags, $word);
    }

    public static function render_imported_flags(?string $stored, string $suffix = ''): void
    {
        $word = self::low_flag_word($stored);
        echo '<tr><th scope="row">' . esc_html__('Packet permissions', 'anything-goes-bbs') . '</th><td><fieldset>';
        echo '<legend class="screen-reader-text">' . esc_html__('Packet permissions', 'anything-goes-bbs') . '</legend>';
        echo '<input type="hidden" name="edit_bpq_flags" value="1" />';
        foreach (self::imported_flag_fields() as $key => [$bit, $label, $inverted]) {
            $enabled = (($word & $bit) !== 0) !== $inverted;
            printf('<label><input type="checkbox" name="bpq_flags[%1$s]" value="1"%2$s /> %3$s</label><br />',
                esc_attr($key), checked($enabled, true, false), esc_html($label));
        }
        echo '<label for="cm-fido-bpq-aprs-ssid' . esc_attr($suffix) . '">' . esc_html__('APRS SSID', 'anything-goes-bbs') . '</label> ';
        printf('<input id="cm-fido-bpq-aprs-ssid' . esc_attr($suffix) . '" name="bpq_aprs_ssid" type="number" min="0" max="15" step="1" value="%d" />',
            (int) (($word >> 28) & 15));
        echo '</fieldset><p class="description">' . esc_html__('These settings apply to this packet identity. BPQ flags without an Anything Goes BBS equivalent are stored for compatibility.', 'anything-goes-bbs') . '</p>';
        echo '<details><summary>Diagnostics</summary><p>' . esc_html__('Stored flags', 'anything-goes-bbs') . ' <code>' . esc_html($stored ?? '—') . '</code></p></details></td></tr>';
    }

    private static function editor_text_row(string $key, string $label, string $value, int $max, bool $readonly = false): void
    {
        echo '<tr><th scope="row"><label for="cm-fido-bpq-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td><input class="regular-text" id="cm-fido-bpq-' . esc_attr($key) . '" name="' . esc_attr($key) . '" maxlength="' . esc_attr((string) $max) . '" value="' . esc_attr($value) . '"' . ($readonly ? ' readonly="readonly"' : '') . ' /></td></tr>';
    }

    public static function save_identity(): void
    {
        self::require_admin();
        $identity_id = absint($_POST['identity_id'] ?? 0);
        check_admin_referer('cm_fido_bpq_save_identity_' . $identity_id);
        $identity = self::identity_by_id($identity_id);
        if (!$identity || !empty($identity->caller_login)) {
            wp_die(esc_html__('Imported BPQ identity not found.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        $call = strtoupper(trim(sanitize_text_field((string) wp_unslash($_POST['callsign'] ?? ''))));
        $name = substr(sanitize_text_field((string) wp_unslash($_POST['full_name'] ?? '')), 0, 128);
        $home_bbs = strtoupper(substr(sanitize_text_field((string) wp_unslash($_POST['home_bbs'] ?? '')), 0, 128));
        $qra = strtoupper(substr(sanitize_text_field((string) wp_unslash($_POST['qra'] ?? '')), 0, 16));
        $postal = substr(sanitize_text_field((string) wp_unslash($_POST['postal_code'] ?? '')), 0, 32);
        $flags = $identity->source_flags === null ? null : (string) $identity->source_flags;
        if (isset($_POST['edit_bpq_flags'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only known flag keys and valid APRS SSIDs are accepted.
            $submitted = wp_unslash($_POST['bpq_flags'] ?? []);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only known flag keys and valid APRS SSIDs are accepted.
            $ssid = wp_unslash($_POST['bpq_aprs_ssid'] ?? '');
            if (!is_array($submitted) || !is_string($ssid) || !preg_match('/^(?:[0-9]|1[0-5])$/D', $ssid)) {
                self::redirect_identity_editor($identity_id, 'error');
            }

            $flags = self::editedFlags($flags, $submitted, (int)$ssid);
        }
        $link_user_id = absint($_POST['wordpress_user_id'] ?? 0);
        if (class_exists(CM_FIDO_Accounts::class) && (($link_user_id && (CM_FIDO_Accounts::managed($identity_id)
            || get_user_meta($link_user_id,'_cm_fido_owner',true))) || (CM_FIDO_Accounts::shared($identity)
            && ($link_user_id!==(int)$identity->wordpress_user_id || !empty($_POST['bpq_password']))))) {
            wp_die('This account is managed in Account security. Keep its current link and use a recovery code for password changes.');
        }
        if (!self::valid_call($call) || $name === '') {
            self::redirect_identity_editor($identity_id, 'error');
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $duplicate = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE callsign_key=%s AND id<>%d LIMIT 1', self::users_table(), $call, $identity_id));
        if ($duplicate) {
            self::redirect_identity_editor($identity_id, 'error');
        }
        if ($link_user_id > 0) {
            if (!get_userdata($link_user_id)) {
                self::redirect_identity_editor($identity_id, 'error');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $other_link = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE wordpress_user_id=%d AND id<>%d LIMIT 1', self::users_table(), $link_user_id, $identity_id));
            if ($other_link) {
                self::redirect_identity_editor($identity_id, 'error');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $profile = $wpdb->get_row($wpdb->prepare('SELECT callsign,requested_callsign FROM ' . $wpdb->prefix . 'cm_fido_packet_users WHERE user_id=%d LIMIT 1', $link_user_id));
            if (is_object($profile) && (string) $profile->callsign !== '' && strtoupper((string) $profile->callsign) !== $call) {
                self::redirect_identity_editor($identity_id, 'error');
            }
            if (is_object($profile) && (string) $profile->callsign === '' && (string) $profile->requested_callsign !== '' && strtoupper((string) $profile->requested_callsign) !== $call) {
                self::redirect_identity_editor($identity_id, 'error');
            }
        }
        $data = [
            'callsign' => $call,
            'callsign_key' => $call,
            'full_name' => $name,
            'home_bbs' => $home_bbs,
            'qra' => $qra,
            'postal_code' => $postal,
            'source_flags' => $flags,
            'approved' => !empty($_POST['approved']) ? 1 : 0,
            'wordpress_user_id' => $link_user_id > 0 ? $link_user_id : null,
            'updated_at' => current_time('mysql', true),
        ];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve exact password bytes for encryption.
        $new_password = is_string($_POST['bpq_password'] ?? null) ? wp_unslash($_POST['bpq_password']) : '';
        if ($new_password !== '') {
            $key = self::encryption_key();
            if ($key === null) {
                wp_die(esc_html__('BPQ password encryption is unavailable. The record was not changed.', 'anything-goes-bbs'), '', ['response' => 500]);
            }
            $data['bpq_password_cipher'] = self::encrypt_password($new_password, $key);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->update(self::users_table(), $data, ['id' => $identity_id]) === false) {
            self::redirect_identity_editor($identity_id, 'error');
        }
        self::adopt_echo_reader($identity_id, $link_user_id);
        self::redirect_identity_editor($identity_id, '1');
    }

    public static function adopt_echo_reader(int $packet_id, int $user_id): void
    {
        if ($user_id > 0 && class_exists('CM_FIDO_EchoMail')) {
            CM_FIDO_EchoMail::adopt_packet_reader($packet_id, $user_id);
        }
    }

    public static function identity_by_id(int $identity_id): ?object
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $identity = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d LIMIT 1', self::users_table(), $identity_id));
        return is_object($identity) ? $identity : null;
    }

    private static function redirect_identity_editor(int $identity_id, string $status): void
    {
        wp_safe_redirect(add_query_arg(['page' => 'cm-fido-packet-users', 'edit_bpq' => $identity_id, 'bpq_saved' => $status], admin_url('admin.php')));
        exit;
    }

    private static function render_upload_form(string $action, string $label): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data" style="margin:.75rem 0">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        wp_nonce_field($action);
        echo '<label>' . esc_html__('linmail.cfg file', 'anything-goes-bbs') . ' <input type="file" name="linmail_cfg" accept=".cfg,.txt" required /></label> ';
        submit_button($label, 'secondary', 'submit', false);
        echo '</form>';
    }

    public static function import_users(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_bpq_import_users');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The reader validates the PHP upload record and reads only a verified upload.
        $source = self::uploaded_config($_FILES['linmail_cfg'] ?? null);
        $key = self::encryption_key();
        if ($key === null) {
            wp_die(esc_html__('BPQ password import requires Sodium and all five WordPress authentication/salt constants. No data was imported.', 'anything-goes-bbs'), '', ['response' => 500]);
        }
        $section = self::extract_section($source, 'BBSUsers');
        if ($section === null) {
            wp_die(esc_html__('The uploaded file does not contain a readable BBSUsers section.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $records = self::parse_users($section);
        if (!$records) {
            wp_die(esc_html__('No valid packet user records were found. No data was imported.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $result = self::store_users($records, $key);
        self::finish($result);
    }

    public static function import_forwarding(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_bpq_import_forwarding');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The reader validates the PHP upload record and reads only a verified upload.
        $source = self::uploaded_config($_FILES['linmail_cfg'] ?? null);
        $section = self::extract_section($source, 'BBSForwarding');
        if ($section === null) {
            wp_die(esc_html__('The uploaded file does not contain a readable BBSForwarding section.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $records = self::parse_forwarding($section);
        if (!$records) {
            wp_die(esc_html__('No forwarding blocks were found. No data was imported.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $result = self::store_forwarding($records);
        self::finish($result);
    }

    private static function uploaded_config(mixed $file): string
    {
        if (!is_array($file)) {
            wp_die(esc_html__('Choose a LinBPQ configuration file.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) < 1 || (int) $file['size'] > self::MAX_FILE_BYTES) {
            wp_die(esc_html__('The uploaded file is empty, too large, or could not be read. The maximum size is 5 MB.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $path = $file['tmp_name'] ?? null;
        $source = is_string($path) && is_uploaded_file($path)
            ? file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1) : false;
        if (!is_string($source) || $source === '' || strlen($source) > self::MAX_FILE_BYTES || strpos($source, "\0") !== false) {
            wp_die(esc_html__('The uploaded configuration file could not be read as text.', 'anything-goes-bbs'), '', ['response' => 400]);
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
        $wpdb->query('START TRANSACTION');
        try {
            foreach ($records as $record) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE callsign_key=%s FOR UPDATE", $table, $record['callsign_key']));
                if ($existing && !empty($existing->caller_login)) {
                    $counts['skipped']++;
                    continue;
                }
                $password_cipher = $record['password'] === '' ? null : self::encrypt_password($record['password'], $key);
                unset($record['password']);
                if (!$existing) {
                    $now = current_time('mysql', true);
                    $insert = $record + ['bpq_password_cipher' => $password_cipher, 'imported_at' => $now, 'updated_at' => $now];
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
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
                if ((string) ($existing->bpq_password_cipher ?? '') === '' && $password_cipher !== null && $existing->caller_password_hash!=='!shared') { $fill['bpq_password_cipher'] = $password_cipher; }
                if ($fill) {
                    $fill['updated_at'] = current_time('mysql', true);
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    if ($wpdb->update($table, $fill, ['id' => (int) $existing->id]) === false) { $counts['skipped']++; continue; }
                    $counts['updated']++;
                    self::fill_linked_profile(array_merge((array) $existing, $record));
                } else {
                    $counts['unchanged']++;
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('COMMIT');
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            wp_die(esc_html__('The BPQ user import failed. No partial import was retained.', 'anything-goes-bbs'), '', ['response' => 500]);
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
            $now = current_time('mysql', true);
            $settings = json_decode((string) ($record['settings_json'] ?? ''), true);
            $settings = is_array($settings) ? $settings : [];
            $imported = self::forwarding_partner_from_bpq(
                $call,
                $settings,
                (string) ($record['raw_block'] ?? ''),
                (int) ($record['enabled'] ?? 0),
                $now,
                $now
            );
            if (isset($partners[$key]) && is_array($partners[$key])) {
                $existing = $partners[$key];
                // Reimports refresh the complete BPQ source record and mapped values,
                // while keeping the local enable switch and bulletin selection settings.
                $imported['enabled'] = !empty($existing['enabled']) ? 1 : 0;
                $imported['bulletin_areas'] = (string) ($existing['bulletin_areas'] ?? '');
                $imported['bulletins_by_distribution'] = !empty($existing['bulletins_by_distribution']) ? 1 : 0;
                if ($imported === $existing) {
                    $counts['unchanged']++;
                    continue;
                }
                $partners[$key] = $imported;
                $counts['updated']++;
            } else {
                $partners[$key] = $imported;
                $counts['added']++;
            }
        }
        if (update_option(self::FORWARDING_OPTION, $partners, false) === false
            && get_option(self::FORWARDING_OPTION, []) !== $partners) {
            wp_die(esc_html__('The BPQ forwarding import could not be saved. The previous forwarding settings were retained.', 'anything-goes-bbs'), '', ['response' => 500]);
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
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-users'));
        exit;
    }

    private static function require_admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to import BPQ users.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
    }
}
