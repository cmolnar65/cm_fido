<?php
/**
 * Administrator settings for optional amateur-radio packet mail.
 *
 * @package CM_FIDO
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-external-service-defaults.php';

require_once __DIR__ . '/class-cm-fido-kiss-port-settings.php';

/**
 * Stores the first packet-mail configuration page without changing BinkP.
 */
require_once __DIR__ . '/class-cm-fido-telnet-login-screen.php';
require_once __DIR__ . '/class-cm-fido-terminal-colors.php';

final class CM_FIDO_Packet_Mail_Settings
{
    const OPTION_NAME = 'cm_fido_packet_mail_config';
    const OPTION_GROUP = 'cm_fido_packet_mail_group';
    const PAGE_SLUG = 'cm-fido-packet-mail-settings';
    const PORTS_PAGE_SLUG = 'cm-fido-packet-ports';
    const TERMINAL_PAGE_SLUG = 'cm-fido-terminal-settings';
    const FORWARDING_OPTION = 'cm_fido_packet_forwarding_partners';
    const FORWARDING_PAGE_SLUG = 'cm-fido-packet-forwarding';

    /** Attach WordPress hooks. */
    public static function init(): void
    {
        CM_FIDO_KISS_Port_Settings::init();
        CM_FIDO_ISP_Settings::init();
        add_action('admin_menu', [self::class, 'add_menu']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_post_cm_fido_save_packet_forwarding', [self::class, 'save_forwarding_page']);
        add_action('admin_post_cm_fido_radio_link_options', [CM_FIDO_Radio_Link_Options::class, 'save']);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'nodecall' => '',
            'locator' => '',
            'nodealias' => '',
            'mapcomment' => '',
            'report_bpq_chat_map' => CM_FIDO_External_Service_Defaults::enabledByDefault(),
            'report_packet_nodes_map' => CM_FIDO_External_Service_Defaults::enabledByDefault(),
            'autosave' => 1,
            'idinterval' => 10,
            'savemh' => 1,
            'full_ctext' => 1,
            'ctext' => '',
            'idmsg' => '',
            'infomsg' => '',
            'sysop_call' => '',
            'h_route' => '#NCO.CO.USA.NOAM',
            'redirect_bbs_to_sysop' => 0,
            'bbs_appl_no' => 1,
            'bbs_appl_call' => '',
            'packet_retention_messages' => 0,
            'packet_retention_days' => 0,
            'bid_retention_days' => 0,
            'nts_closed_retention_days' => 0,
            'nts_unresolved_retention_days' => 0,
            'nts_notify_sender' => 0,
            'packet_non_delivery_wait_days' => 0,
            'delivery_retention_days' => 0,
            'chat_appl_no' => 2,
            'chat_appl_call' => '',
            'chat_enabled' => 0,
            'chat_link_enabled' => 0,
            'chat_link_alias' => '',
            'chat_link_peers' => '',
            'convers_enabled' => 0,
            'convers_bridge_bpq' => 0,
            'convers_host' => '',
            'convers_peers' => '',
            'convers_channels' => '',
            'streams' => 15,
            'send_system_msgs_to_sysop' => 1,
            'refuse_bulls' => 0,
            'enable_fbb_ui' => 1,
            'beacon_mail_interval' => 10,
            'beacon_mail_port1' => 0,
            'dont_hold_new_user_messages' => 1,
            'dont_add_winlink_flag_on_new_users' => 1,
            'dont_request_name' => 0,
            'dont_request_home_bbs' => 0,
            'dont_check_from_call' => 1,
            'allow_kill_t_messages' => 1,
            'forward_messages_to_bbs_call' => 0,
            'dont_allow_unknown_users' => 0,
            'enable_event_reporting' => 1,
            'port1' => [
                'portnum' => 1,
                'port_id' => '',
                'type' => '',
                'dllname' => '',
                'quality' => '',
                'minqual' => ['', ''],
                'maxframe' => '',
                'frack' => '',
                'paclen' => '',
                'resptime' => '',
                'retries' => '',
                'auto_connect' => 1,
                'reconnect_delay' => 300,
                'nodes_gap' => 5,
                'nodes_min_quality' => 85,
                'nodes_min_lifetime' => 0,
                'unproto' => '',
                'bcall' => '',
                'config_enabled' => 1,
                'udp_ports' => [['port' => '', 'ipv6' => 0]],
                'mheard' => 0,
                'auto_add_map' => 0,
                'auto_add_quiet' => 0,
                'dont_check_source_call' => 0,
                'allow_inp3' => 0,
                'enable_inp3' => 0,
                'netrom_transit' => 0,
                'allow_terminal_restart' => 0,
                'retry_outbound_on_restart' => 0,
                'prefer_inp3_routes' => 0,
                'broadcasts' => ['', '', ''],
                'maps' => [[
                    'enabled' => 1,
                    'callsign' => '',
                    'address' => '',
                    'port' => '',
                    'protocol' => '',
                    'keepalive' => '',
                    'broadcast' => 1,
                    'netrom_crosslink' => 0,
                ]],
            ],
            'port2' => [
                'portnum' => 2,
                'port_id' => 'Telnet Server',
                'driver' => 'TELNET',
                'logging' => 1,
                'cms' => 1,
                'cmscall' => '',
                'cmspass' => '',
                'sshprt' => 8022,
                'tcpport' => 8010,
                'fbbport' => 8011,
                'mheard' => 0,
                'maxsessions' => 10,
                'close_on_disconnect' => 1,
                'web_terminal' => 0,
                'terminal_colors' => CM_FIDO_Terminal_Colors::DEFAULTS,
                'ansi_login' => ['enabled' => 1, 'artwork' => '', 'positions' => []],
            ],
        ];
    }

    /** Return whether the optional page is enabled in system settings. */
    private static function is_enabled(): bool
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Settings::defaults());
        return is_array($settings) && !empty($settings['enable_packet_mail']);
    }

    /** Add an administrator-only submenu only while the feature is enabled. */
    public static function add_menu(): void
    {
        if (!self::is_enabled()) {
            return;
        }
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Terminal Settings', 'anything-goes-bbs'),
            __('Terminal Settings', 'anything-goes-bbs'),
            'manage_options',
            self::TERMINAL_PAGE_SLUG,
            [self::class, 'render_terminal_page'],
            1
        );
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Packet Mail Settings', 'anything-goes-bbs'),
            __('Packet Mail', 'anything-goes-bbs'),
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render_page'],
            2
        );
        $ports_hook = add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Packet Ports', 'anything-goes-bbs'),
            __('Packet Ports', 'anything-goes-bbs'),
            'manage_options',
            self::PORTS_PAGE_SLUG,
            [self::class, 'render_ports_page'],
            3
        );
        add_action('admin_enqueue_scripts', static function ($hook) use ($ports_hook): void {
            if ($hook === $ports_hook) {
                wp_enqueue_script('cm-fido-packet-map-rows', CM_FIDO_URL . 'assets/cm-fido-packet-map-rows.js', [], CM_FIDO_VERSION, true);
                wp_enqueue_style('cm-fido-radio-port-settings', CM_FIDO_URL . 'assets/cm-fido-radio-port-settings.css', [], CM_FIDO_VERSION);
            }
        });
        add_submenu_page(
            CM_FIDO_Settings::PAGE_SLUG,
            __('Packet BBS Forwarding', 'anything-goes-bbs'),
            __('Packet BBS Forwarding', 'anything-goes-bbs'),
            'manage_options',
            self::FORWARDING_PAGE_SLUG,
            [self::class, 'render_forwarding_page'],
            4
        );
    }

    /** List only approved packet identities explicitly flagged as BBS users. */
    private static function forwarding_partner_profiles(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cm_fido_packet_users';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id,callsign,full_name,home_bbs FROM %i WHERE approval_status='approved' AND bbs_user=1 AND callsign<>'' ORDER BY callsign ASC", $table));
        return is_array($rows) ? $rows : [];
    }

    /** Approved BPQ-style users can be forwarding partners without a WordPress account. */
    private static function bpq_forwarding_identities(array $profiles): array
    {
        global $wpdb;
        $table = CM_FIDO_BPQ_Import::users_table();
        $linked_bbs = array_fill_keys(array_map('intval', array_column($profiles, 'user_id')), true);
        $identities = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        foreach ((array) $wpdb->get_results(
            $wpdb->prepare("SELECT callsign_key,full_name,home_bbs,source_flags,wordpress_user_id
             FROM %i WHERE approved=1 AND (COALESCE(source_flags,0) & 1)=0 ORDER BY callsign_key", $table)
        ) as $identity) {
            $linked = (int) $identity->wordpress_user_id;
            if ($linked > 0 ? isset($linked_bbs[$linked]) : ((int) $identity->source_flags & 0x10) !== 0) {
                $identities['bpq:' . $identity->callsign_key] = $identity;
            }
        }
        return $identities;
    }

    /** @return array<string,array<string,mixed>> */
    public static function forwarding_partners(): array
    {
        $value = get_option(self::FORWARDING_OPTION, []);
        return is_array($value) ? $value : [];
    }

    /** Read the current option even in a long-running terminal or AX/IP worker. */
    public static function fresh_forwarding_partners(): array
    {
        $value = maybe_unserialize(self::forwarding_option_raw());
        return is_array($value) ? $value : [];
    }

    private static function forwarding_option_raw(): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM %i WHERE option_name=%s",
            $wpdb->options, self::FORWARDING_OPTION
        ));
    }

    /** Merge one partner against the latest option, retrying concurrent saves. */
    private static function change_forwarding_partner(string $key, callable $change): bool
    {
        global $wpdb;
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $raw = self::forwarding_option_raw();
            $saved = maybe_unserialize($raw);
            $saved = is_array($saved) ? $saved : [];
            $stored = $saved[$key] ?? null;
            $row = $change(is_array($stored) ? $stored : null);
            if (!is_array($row)) {
                return false;
            }
            $saved[$key] = $row;
            $updated = maybe_serialize($saved);
            if ($raw === $updated) {
                return true;
            }
            $changed = $raw === null
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
                    $wpdb->options, self::FORWARDING_OPTION, $updated))
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                : $wpdb->query($wpdb->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
                    $wpdb->options, $updated, self::FORWARDING_OPTION, $raw));
            if ($changed === 1) {
                wp_cache_delete(self::FORWARDING_OPTION, 'options');
                wp_cache_delete('notoptions', 'options');
                wp_cache_delete('alloptions', 'options');
                return true;
            }
            if ($changed === false) {
                return false;
            }
        }
        return false;
    }

    public static function update_forwarding_controls(string $call, array $fields): bool
    {
        $key = 'bpq:' . $call;
        $profileKey = null;
        foreach (self::forwarding_partner_profiles() as $profile) {
            if (strtoupper((string) $profile->callsign) === $call) {
                if ($profileKey !== null) {
                    return false;
                }
                $profileKey = (string) (int) $profile->user_id;
            }
        }
        return self::change_forwarding_partner($profileKey ?? $key,
            static function (?array $stored) use ($profileKey, $call, $fields): ?array {
                if ($profileKey === null && ($stored === null || strtoupper((string) ($stored['callsign'] ?? $call)) !== $call)) {
                    return null;
                }
                return array_replace($stored ?? self::forwarding_defaults($call), $fields);
            });
    }

    /** Return the saved partner rows in the shape used by packet route selection. */
    public static function configured_outgoing_routes(?array $saved = null): array
    {
        $saved = $saved ?? self::forwarding_partners();
        $routes = [];
        $profile_calls = [];
        foreach (self::forwarding_partner_profiles() as $profile) {
            $user_id = (string) (int) $profile->user_id;
            $row = isset($saved[$user_id]) && is_array($saved[$user_id]) ? $saved[$user_id] : self::forwarding_defaults((string) $profile->callsign);
            $areas = preg_split('/\r\n|\r|\n/', (string) ($row['bulletin_areas'] ?? '')) ?: [];
            $call = strtoupper((string) $profile->callsign);
            $profile_calls[$call] = true;
            $routes[] = array_merge($row, [
                'callsign' => $call,
                'to_calls' => self::recipient_rules($row),
                'enabled' => !empty($row['enabled']),
                'bulletin_routes' => array_values(array_filter(array_map(static function ($area): string {
                    return strtoupper(trim((string) $area));
                }, $areas), static function (string $area): bool { return $area !== ''; })),
            ]);
        }
        foreach ($saved as $key => $row) {
            if (strpos((string) $key, 'bpq:') !== 0 || !is_array($row)) {
                continue;
            }
            $call = strtoupper(trim((string) ($row['callsign'] ?? substr((string) $key, 4))));
            if ($call === '' || isset($profile_calls[$call])) {
                continue;
            }
            $areas = preg_split('/\r\n|\r|\n/', (string) ($row['bulletin_areas'] ?? '')) ?: [];
            $routes[] = array_merge(self::forwarding_defaults($call), $row, [
                'callsign' => $call,
                'to_call' => $call,
                'to_calls' => self::recipient_rules($row),
                'enabled' => !empty($row['enabled']),
                'bulletin_routes' => array_values(array_filter(array_map(static function ($area): string {
                    return strtoupper(trim((string) $area));
                }, $areas), static function (string $area): bool { return $area !== ''; })),
            ]);
        }
        return $routes;
    }

    /** Group only the displayed cards. Keep their original user IDs and BPQ keys. */
    private static function forwarding_display_groups(array $profiles, array $partners, array $imported): array
    {
        $groups = [1 => [[], []], 0 => [[], []]];
        foreach ($profiles as $profile) {
            $groups[(int) !empty($partners[(int) $profile->user_id]['enabled'])][0][] = $profile;
        }
        foreach ($imported as $key => $row) {
            $groups[(int) !empty($row['enabled'])][1][$key] = $row;
        }
        return array_filter($groups, static fn($group) => $group[0] || $group[1]);
    }

    /** Render partner forwarding setup separately from the AX/IP Port 1 settings. */
    public static function render_forwarding_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage packet forwarding.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        if (!self::is_enabled()) {
            wp_die(esc_html__('Enable Amateur Radio Packet Mail to open packet forwarding settings.', 'anything-goes-bbs'));
        }
        $partners = self::forwarding_partners();
        $status = get_option('cm_fido_packet_forwarding_status', []);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter selects a read-only view or administrative redirect.
        $notice = sanitize_key(wp_unslash($_GET['saved'] ?? ''));
        ?>
        <div class="wrap cm-fido-packet-mail-settings">
            <h1><?php echo esc_html__('Packet BBS Forwarding', 'anything-goes-bbs'); ?></h1>
            <p><?php echo esc_html__('Configure scheduled FBB forwarding for approved packet users with the administrator-assigned BBS flag. Port 1 uses enabled MAP peers; an explicit initial C port callsign selects a transmit-capable KISS, BPQtoAGW or VARA HF port. Each worker uses the same queued Personal Mail, bulletin and FBB transfer settings. Failed outbound sessions pause automatic attempts to that peer for five minutes by default; no partner card change is required. Known inbound BIDs are rejected or deferred without duplicate inserts. Genuine reservation failures are retryable and recorded in the receiving worker journal.', 'anything-goes-bbs'); ?></p>
            <?php if ($notice === '1') : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html__('Packet BBS forwarding settings saved.', 'anything-goes-bbs'); ?></p></div><?php endif; ?>
            <?php if ($notice === 'error') : ?><div class="notice notice-error"><p><?php echo esc_html__('Forwarding settings could not be saved. Review the fields and try again.', 'anything-goes-bbs'); ?></p></div><?php endif; ?>
            <?php CM_FIDO_Radio_Link_Options::render(); ?>
            <?php CM_FIDO_Packet_Mail_Rules::render(); ?>
            <?php
            $profiles = self::forwarding_partner_profiles();
            $identities = self::bpq_forwarding_identities($profiles);
            $imported_partners = [];
            foreach ($identities as $partner_key => $identity) {
                if (isset($partners[$partner_key]) && is_array($partners[$partner_key])) {
                    $imported_partners[$partner_key] = $partners[$partner_key];
                } elseif (!(int) $identity->wordpress_user_id) {
                    $imported_partners[$partner_key] = self::forwarding_defaults((string) $identity->callsign_key);
                }
            }
            ?>
            <?php if (!$profiles && !$imported_partners) : ?>
                <div class="notice notice-info inline"><p><?php echo esc_html__('No forwarding partners with the BBS flag are available.', 'anything-goes-bbs'); ?></p></div>
            <?php endif; ?>
            <?php foreach (self::forwarding_display_groups($profiles, $partners, $imported_partners) as $active => [$users, $imports]) : ?>
                <h2><?php echo $active ? esc_html__('Enabled partners', 'anything-goes-bbs') : esc_html__('Disabled partners', 'anything-goes-bbs'); ?></h2>
                    <?php foreach ($users as $profile) :
                        $user_id = (int) $profile->user_id;
                        $call = strtoupper((string) $profile->callsign);
                        $row = isset($partners[(string) $user_id]) && is_array($partners[(string) $user_id]) ? $partners[(string) $user_id] : [];
                        $defaults = self::forwarding_defaults($call);
                        $row = array_replace($defaults, $row);
                        $row['to_call'] = $call;
                        $enabled = !empty($row['enabled']);
                        $card_style = $enabled
                            ? 'padding:.65rem 1rem;margin:.5rem 0;background:#eaf5ff;border-color:#72aee6;'
                            : 'padding:.65rem 1rem;margin:.5rem 0;background:#fff;';
                    ?>
                        <details class="postbox" style="<?php echo esc_attr($card_style); ?>">
                            <summary style="cursor:pointer;display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                                <strong><?php echo esc_html($call . ' — ' . (string) $profile->full_name); ?></strong>
                                <span class="description"><?php echo esc_html(sprintf(/* translators: Home BBS address. */ __('Home BBS: %s', 'anything-goes-bbs'), (string) $profile->home_bbs)); ?></span>
                                <span class="<?php echo $enabled ? 'notice-success' : 'notice-warning'; ?>" style="font-weight:600"><?php echo esc_html($enabled ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs')); ?></span>
                            </summary>
                            <?php self::render_forwarding_status($call, $enabled, (array) $status, (string) $row['connect_script']); ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="cm_fido_save_packet_forwarding" />
                                <input type="hidden" name="partner_key" value="<?php echo esc_attr((string) $user_id); ?>" />
                                <?php wp_nonce_field('cm_fido_save_packet_forwarding_' . $user_id); ?>
                            <div style="padding-top:.75rem">
                                <p><?php echo esc_html(sprintf(/* translators: WordPress user ID. */ __('WordPress user ID: %d', 'anything-goes-bbs'), $user_id)); ?></p>
                                <?php self::render_forwarding_partner_fields((string) $user_id, $row); ?>
                            </div>
                                <?php submit_button(__('Save this partner', 'anything-goes-bbs'), 'secondary'); ?>
                            </form>
                        </details>
                    <?php endforeach; ?>
                    <?php if ($imports) : ?>
                        <h3><?php echo esc_html__('Packet-only and imported LinBPQ partners', 'anything-goes-bbs'); ?></h3>
                        <?php if (!$active) : ?>
                            <p><?php echo esc_html__('Packet-only BBS users appear here as soon as they are approved and their BBS flag is set. New cards start with forwarding disabled.', 'anything-goes-bbs'); ?></p>
                        <?php endif; ?>
                        <?php foreach ($imports as $partner_key => $row) :
                            $call = strtoupper((string) ($row['callsign'] ?? substr($partner_key, 4)));
                            $row = array_replace(self::forwarding_defaults($call), $row, ['to_calls' => self::recipient_rules($row)]);
                            $enabled = !empty($row['enabled']);
                            $card_style = $enabled
                                ? 'padding:.65rem 1rem;margin:.5rem 0;background:#eaf5ff;border-color:#72aee6;'
                                : 'padding:.65rem 1rem;margin:.5rem 0;background:#fff;';
                        ?>
                            <details class="postbox" style="<?php echo esc_attr($card_style); ?>">
                                <summary style="cursor:pointer;display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                                    <strong><?php echo esc_html($call . ' — ' . ((string) $identities[$partner_key]->full_name ?: __('Packet BBS partner', 'anything-goes-bbs'))); ?></strong>
                                    <span class="description"><?php echo esc_html(sprintf(/* translators: Home BBS address. */ __('Home BBS: %s', 'anything-goes-bbs'), (string) $identities[$partner_key]->home_bbs)); ?></span>
                                    <span style="font-weight:600"><?php echo esc_html($enabled ? __('Enabled', 'anything-goes-bbs') : __('Disabled', 'anything-goes-bbs')); ?></span>
                                </summary>
                                <?php self::render_forwarding_status($call, $enabled, (array) $status, (string) $row['connect_script']); ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="cm_fido_save_packet_forwarding" />
                                    <input type="hidden" name="partner_key" value="<?php echo esc_attr($partner_key); ?>" />
                                    <?php wp_nonce_field('cm_fido_save_packet_forwarding_' . $partner_key); ?>
                                <div style="padding-top:.75rem">
                                    <p><?php echo esc_html__('This station does not need a WordPress account. Imported partners start disabled; enabling here allows the worker to poll or forward with this station.', 'anything-goes-bbs'); ?></p>
                                    <?php self::render_forwarding_partner_fields($partner_key, $row); ?>
                                    <?php if (!empty($row['source_settings']) && is_array($row['source_settings'])) : ?>
                                        <details><summary><?php echo esc_html__('View all imported BPQ fields', 'anything-goes-bbs'); ?></summary>
                                            <table class="widefat striped" style="margin-top:.75rem"><tbody>
                                            <?php foreach ($row['source_settings'] as $source_key => $source_value) :
                                                $display_value = is_scalar($source_value) ? (string) $source_value : (string) wp_json_encode($source_value);
                                                if (preg_match('/pass(word)?|secret|credential/i', (string) $source_key)) { $display_value = __('Stored in the imported record; hidden here.', 'anything-goes-bbs'); }
                                            ?>
                                                <tr><th scope="row"><?php echo esc_html((string) $source_key); ?></th><td><span style="white-space:pre-wrap"><?php echo esc_html($display_value); ?></span></td></tr>
                                            <?php endforeach; ?>
                                            </tbody></table>
                                        </details>
                                    <?php endif; ?>
                                </div>
                                    <?php submit_button(__('Save this partner', 'anything-goes-bbs'), 'secondary'); ?>
                                </form>
                            </details>
                        <?php endforeach; ?>
                    <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private static function render_forwarding_status(string $call, bool $enabled, array $snapshot, string $script = ''): void
    {
        require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';
        echo '<p><a href="'.esc_url(add_query_arg('peer',$call,admin_url('admin.php?page=cm-fido-fbb-recovery'))).'">FBB recovery</a> · '
            .'<a href="'.esc_url(CM_FIDO_Radio_Archive_Admin::filterUrl(0,$call)).'">Radio activity</a> · '
            .'<a href="'.esc_url(add_query_arg('fbb_peer',$call,admin_url('admin.php?page=cm-fido-packet-report&fbb_minutes=90')).'#bbs-fbb').'">Forwarding activity</a></p>';
        $steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps($script);
        $port = (int) ($steps['port'] ?? 0);
        if ($port > 1) {
            $snapshot = (array) get_option('cm_fido_packet_forwarding_status_port_' . $port, []);
        } elseif ($steps === null) {
            $snapshot = [];
        }
        $entry = (array) ($snapshot['partners'][strtoupper(trim($call))] ?? []);
        $history = (array) ($snapshot['history'][$entry['peer'] ?? $call] ?? []);
        $peer = (string) ($entry['peer'] ?? $call);
        $diagnostics = $snapshot['diagnostics'][$peer] ?? null;
        $fresh = (int) ($snapshot['published_at'] ?? 0) >= time() - 45;
        $labels = [
            'idle' => __('Idle', 'anything-goes-bbs'),
            'retry_backoff' => __('Automatic retry cooldown', 'anything-goes-bbs'),
            'connecting' => __('Connecting', 'anything-goes-bbs'),
            'connected' => __('Connected', 'anything-goes-bbs'),
            'receiving' => __('Receiving', 'anything-goes-bbs'),
            'forwarding' => __('Forwarding', 'anything-goes-bbs'),
            'unmapped' => $port > 1 ? __('RF port or script unavailable', 'anything-goes-bbs') : __('No enabled MAP peer', 'anything-goes-bbs'),
            'blocked_mode_required' => __('Polling requires FBB blocked mode', 'anything-goes-bbs'),
        ];
        $state = !$enabled ? __('Disabled', 'anything-goes-bbs') : ($fresh
            ? ($labels[$entry['state'] ?? ''] ?? __('Waiting for worker update', 'anything-goes-bbs'))
            : __('Worker status unavailable', 'anything-goes-bbs'));
        $date = static function (int $timestamp): string {
            return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
        };
        $connected = (int) ($history['connected_at'] ?? 0);
        $transferred = (int) ($history['transferred_at'] ?? 0);
        $due = $enabled && $fresh ? (int) ($entry['next_poll'] ?? 0) : 0;
        $last_transfer = $transferred > 0
            ? sprintf(($history['direction'] ?? '') === 'sent' ? /* translators: Successful transfer time. */ __('%s (sent)', 'anything-goes-bbs') : /* translators: Successful transfer time. */ __('%s (received)', 'anything-goes-bbs'), $date($transferred))
            : __('None recorded', 'anything-goes-bbs');
        ?>
        <p class="description">
            <?php if ($port > 1): ?><?php echo esc_html(sprintf(/* translators: Logical radio port. */ __('Port %d', 'anything-goes-bbs'), $port)); ?> · <?php endif; ?>
            <?php echo esc_html(sprintf(/* translators: Current status. */ __('Status: %s', 'anything-goes-bbs'), $state)); ?> ·
            <?php echo esc_html(sprintf(/* translators: Time of the last connection. */ __('Last connected: %s', 'anything-goes-bbs'), $connected > 0 ? $date($connected) : __('None recorded', 'anything-goes-bbs'))); ?> ·
            <?php echo esc_html(sprintf(/* translators: Time and direction of the last successful transfer. */ __('Last successful transfer: %s', 'anything-goes-bbs'), $last_transfer)); ?> ·
            <?php echo esc_html(sprintf(/* translators: Next scheduled poll time. */ __('Next poll due: %s', 'anything-goes-bbs'), $due > 0 ? ($due <= time() ? __('Due now', 'anything-goes-bbs') : $date($due)) : __('Unavailable', 'anything-goes-bbs'))); ?>
        </p>
        <?php
        if ($enabled && $steps !== null) {
            self::render_link_progress($call, $port ?: 1, $entry, $fresh);
        }
        ?>
        <?php if ($fresh && is_array($diagnostics)): ?>
            <details>
                <summary><?php esc_html_e('Recent forwarding diagnostics', 'anything-goes-bbs'); ?></summary>
                <?php if (!$diagnostics): ?>
                    <p><?php esc_html_e('Diagnostics enabled. No events captured yet.', 'anything-goes-bbs'); ?></p>
                <?php else: ?>
                    <ul>
                        <?php foreach (array_reverse($diagnostics) as $event): ?>
                            <li><?php echo esc_html($date((int) $event['at'])); ?>
                                <code><?php echo esc_html($event['event']); ?></code>
                                <?php if (isset($event['detail'])): ?>
                                    <code><?php echo esc_html($event['detail']); ?></code>
                                <?php endif; ?>
                                <?php foreach (['phase', 'sid_reason', 'remote_sid', 'timeout_seconds', 'elapsed_seconds',
                                    'remote_sid_received', 'payload_sent', 'allow_binary', 'use_b1', 'use_b2'] as $field):
                                    if (!isset($event[$field]) || !is_scalar($event[$field])) { continue; }
                                    $value = is_bool($event[$field]) ? ($event[$field] ? 'true' : 'false') : (string) $event[$field]; ?>
                                    <code><?php echo esc_html($field . '=' . $value); ?></code>
                                <?php endforeach; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <?php
    }

    private static function render_link_progress(string $call, int $port, array $entry, bool $fresh): void
    {
        $card = CM_FIDO_KISS_Port_Settings::ports()[$port] ?? [];
        $packet = ($card['driver'] ?? '') !== 'vara';
        $rate = (int) (CM_FIDO_Radio_Link_Options::configured($port)['rate'] ?? 0);
        $paclen = (int) ($card['paclen'] ?? 180);
        $estimate = static fn(int $bytes): ?int => CM_FIDO_Radio_Link_Options::airtime($bytes, $rate, $paclen, $packet);
        $progress = $fresh ? ($entry['transfer'] ?? null) : null;
        if (is_array($progress) && ($bytes = (int) $progress['bytes']) > 0) {
            $queued = (int) $progress['queued'];
            $time = $estimate($bytes);
            $text = sprintf('Current message: %d application bytes, %d queued.', $bytes, $queued);
            if ($time !== null) {
                $text .= sprintf(' Estimated airtime %d s.', $time);
            }
            if ($queued && isset($progress['drained'])) {
                $text .= $packet ? sprintf(' %d bytes link-acknowledged.', (int) $progress['drained'])
                    : sprintf(' %d bytes outside the reported modem and worker buffers.', (int) $progress['drained']);
            }
            if ($queued) {
                $text .= ' Awaiting mailbox confirmation.';
            }
            echo '<p>' . esc_html($text) . '</p>';
        }
        $confirmed = $fresh ? ($entry['last_confirmed'] ?? null) : null;
        if (is_array($confirmed)) {
            echo '<p>' . esc_html(sprintf('Last mailbox confirmation: %d application bytes at %s UTC.',
                (int) $confirmed['bytes'], gmdate('Y-m-d H:i:s', (int) $confirmed['at']))) . '</p>';
        }
        if ($rate < 1 || ($port > 1 && (empty($card['enabled']) || !empty($card['listen_only'])
            || !in_array($card['driver'] ?? 'kiss', ['kiss', 'agw', 'vara'], true)))) {
            return;
        }
        // This link asks for a read-only preview of one partner's normal next candidate.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only airtime estimate for a configured peer.
        $selected = is_string($_GET['airtime_peer'] ?? null) ? strtoupper(sanitize_text_field(wp_unslash($_GET['airtime_peer']))) : '';
        if ($selected !== $call) {
            echo '<p><a href="' . esc_url(add_query_arg('airtime_peer', $call, admin_url('admin.php?page=cm-fido-packet-forwarding')))
                . '#bbs-airtime-' . esc_attr($call) . '">Estimate airtime for next queued message</a></p>';
            return;
        }
        $packetSettings = (array) get_option(self::OPTION_NAME, []);
        $maps = (array) ($packetSettings['port1']['maps'] ?? []);
        $routes = self::configured_outgoing_routes();
        $peers = $port === 1
            ? array_column(array_filter($maps, static fn(array $map): bool => !empty($map['enabled'])), 'callsign')
            : CM_FIDO_AX25_FBB_Forwarder::rfPeers($routes, $port);
        $probe = new CM_FIDO_AX25_FBB_Forwarder((string) ($packetSettings['nodecall'] ?? ''),
            static fn(): bool => false, static function (): void {}, transportPort: $port);
        try {
            $row = $probe->selectScheduled($call, null, $routes, $peers);
        } catch (RuntimeException $error) {
            $row = null;
        }
        $text = 'No eligible queued message for the current route.';
        if ($row) {
            $size = strlen((string) $row->raw_message);
            $seconds = $estimate($size + min(240, strlen((string) $row->subject)) + 140);
            $text = sprintf('Next queued message: %d stored bytes, approximately %d s before compression and retries.', $size, $seconds);
        }
        echo '<p id="bbs-airtime-' . esc_attr($call) . '">' . esc_html($text) . '</p>';
    }

    /** @return array<string,mixed> */
    private static function recipient_rules(array $row): string
    {
        return (string) ($row['to_calls'] ?? $row['source_settings']['TOCalls'] ?? '');
    }

    private static function forwarding_defaults(string $callsign): array
    {
        return [
            'enabled' => 0, 'to_call' => strtoupper($callsign), 'to_calls' => '', 'at_callsign' => '', 'times' => '0100-2359', 'connect_script' => '',
            'bulletin_areas' => '', 'hierarchical_routes' => '', 'hr_routes' => '', 'bbs_ha' => '',
            'interval' => 3600, 'request_reverse' => 0, 'reverse_interval' => 2400,
            'send_new_without_poll' => 1, 'netrom_mailbox' => 0, 'fbb_blocked' => 1, 'max_block' => 1000,
            'personal_only' => 0, 'bulletins_by_distribution' => 0, 'forward_received_bulletins' => 0, 'forward_nts' => 0, 'nts_pickup_only' => 0, 'delivery_retention_days' => '', 'allow_binary' => 1, 'use_b1' => 1, 'use_b2' => 1,
            'ctrl_z' => 0, 'incoming_timeout' => 120, 'prompt_timeout'=>0, 'reverse_timeout'=>0, 'retry_cooldown'=>300, 'wp_send' => 0, 'wp_destination' => '', 'wp_callsigns' => '',
        ];
    }

    private static function render_forwarding_partner_fields(string $partner_key, array $row): void
    {
        $base = 'partner';
        $id_key = sanitize_html_class($partner_key);
        $text_fields = ['bbs_ha' => __('BBS HA', 'anything-goes-bbs')];
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row">' . esc_html__('TO', 'anything-goes-bbs') . '</th><td><code>' . esc_html((string) $row['to_call']) . '</code><p class="description">' . esc_html__('Derived from this approved packet callsign.', 'anything-goes-bbs') . '</p></td></tr>';
        self::forward_checkbox_row(__('Enable forwarding', 'anything-goes-bbs'), $base . '[enabled]', $row['enabled']);
        echo '</tbody></table><details><summary>Advanced White Pages and delivery retention</summary><table class="form-table" role="presentation"><tbody>';
        self::forward_checkbox_row(__('Send White Pages updates', 'anything-goes-bbs'), $base . '[wp_send]', !empty($row['wp_send']));
        echo '<tr><th scope="row"><label for="cm-fido-wp-' . esc_attr($id_key) . '">' . esc_html__('White Pages destination', 'anything-goes-bbs') . '</label></th><td><input class="regular-text" id="cm-fido-wp-' . esc_attr($id_key) . '" name="partner[wp_destination]" maxlength="43" value="' . esc_attr($row['wp_destination'] ?? '') . '" placeholder="WP@BBS.#CO.USA.NOAM"></td></tr>';
        self::forward_textarea_row($partner_key, $base, 'wp_callsigns', __('Publish White Pages for these callsigns', 'anything-goes-bbs'), (string) ($row['wp_callsigns'] ?? ''), __('One approved local account callsign per line. Blank shares no profiles. Only callsign and Home BBS are published.', 'anything-goes-bbs'));
        CM_FIDO_Packet_WP_Outbound::render_preview(array_replace($row, ['callsign' => $row['callsign'] ?? $row['to_call']]));
        $delivery_days = $row['delivery_retention_days'] ?? '';
        echo '<tr><th scope="row">' . esc_html__('Pending bulletin delivery age (days)', 'anything-goes-bbs') . '</th><td><input type="number" min="0" max="36500" name="'
            . esc_attr($base . '[delivery_retention_days]') . '" value="' . esc_attr((string) $delivery_days) . '"><p class="description">'
            . esc_html__('Blank inherits the Packet BBS setting. Use 0 to disable expiration for this partner.', 'anything-goes-bbs') . '</p></td></tr>';

        echo '</tbody></table></details><table class="form-table" role="presentation"><tbody>';
        foreach ($text_fields as $key => $label) {
            printf('<tr><th scope="row"><label for="cm-fido-forward-%1$s-%2$s">%3$s</label></th><td><input class="regular-text" id="cm-fido-forward-%1$s-%2$s" name="%4$s[%2$s]" value="%5$s" maxlength="255" /></td></tr>', esc_attr($id_key), esc_attr($key), esc_html($label), esc_attr($base), esc_attr((string) $row[$key]));
        }
        self::forward_textarea_row($partner_key, $base, 'to_calls', __('TO (Personal recipients / NTS postal routing)', 'anything-goes-bbs'), self::recipient_rules($row), __('Enter exact Personal callsigns or NTS postal rules, one per line. NTS also supports prefix wildcards and exclusions.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'at_callsign', __('AT (remote BBS call)', 'anything-goes-bbs'), (string) $row['at_callsign'], __('Enter one remote BBS call or NTS route per line. NTS also supports prefix wildcards.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'times', __('Allowed times (HHMM-HHMM)', 'anything-goes-bbs'), (string) $row['times'], __('One time window per line in the WordPress site time zone, for example 0100-2359. Applies to all transports, including scheduled RF connections.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'connect_script', __('Connect script', 'anything-goes-bbs'), (string) $row['connect_script'], __('Use one command per line (or initial C port callsign|BBS). Initial C 1 callsign selects a MAP; C 3 callsign (or another configured RF port number) selects a direct KISS, BPQtoAGW or VARA HF connection. Port 2 and JS8 are not FBB transports. Disable NET/ROM mailbox for RF. Use TIMES for time-specific routes and TEXTFORWARDING for MBL.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'bulletin_areas', __('Bulletin areas for this partner', 'anything-goes-bbs'), (string) $row['bulletin_areas'], __('One area tag per line. Required unless Match bulletins by distribution across all areas is enabled.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'hierarchical_routes', __('Hierarchical Routes (Flood Bulls)', 'anything-goes-bbs'), (string) $row['hierarchical_routes'], __('One distribution per line, for example WW or GBR.EU.', 'anything-goes-bbs'));
        self::forward_textarea_row($partner_key, $base, 'hr_routes', __('HR (Personals and Directed Bulls)', 'anything-goes-bbs'), (string) $row['hr_routes'], __('One hierarchical route per line.', 'anything-goes-bbs'));
        foreach ([
            'interval' => [__('Forwarding interval (seconds)', 'anything-goes-bbs'), 60, 604800],
            'reverse_interval' => [__('Request reverse interval (seconds)', 'anything-goes-bbs'), 60, 604800],
            'max_block' => [__('FBB maximum block size', 'anything-goes-bbs'), 1, 65535],
            'prompt_timeout' => [__('Mailbox prompt timeout in seconds (0 inherits incoming timeout)', 'anything-goes-bbs'), 0, 3600],
            'reverse_timeout' => [__('Reverse timeout in seconds (0 inherits incoming timeout)', 'anything-goes-bbs'), 0, 3600],
            'retry_cooldown' => [__('Connection retry cooldown in seconds', 'anything-goes-bbs'), 30, 86400],
            'incoming_timeout' => [__('Incoming connect timeout (seconds)', 'anything-goes-bbs'), 1, 3600],
        ] as $key => [$label, $min, $max]) {
            printf('<tr><th scope="row"><label for="cm-fido-forward-%1$s-%2$s">%3$s</label></th><td><input class="small-text" type="number" min="%4$d" max="%5$d" id="cm-fido-forward-%1$s-%2$s" name="%6$s[%2$s]" value="%7$d" /></td></tr>', esc_attr($id_key), esc_attr($key), esc_html($label), (int) $min, (int) $max, esc_attr($base), (int) $row[$key]);
        }
        foreach ([
            'request_reverse' => __('Request reverse', 'anything-goes-bbs'),
            'send_new_without_poll' => __('Send new messages without waiting for poll timer', 'anything-goes-bbs'),
            'netrom_mailbox' => __('Open mailbox over NET/ROM on the mapped node', 'anything-goes-bbs'),
            'fbb_blocked' => __('FBB blocked mode', 'anything-goes-bbs'),
            'personal_only' => __('Send Personal Mail only', 'anything-goes-bbs'),
            'bulletins_by_distribution' => __('Match bulletins by distribution across all areas', 'anything-goes-bbs'),
            'forward_received_bulletins' => __('Forward received bulletins', 'anything-goes-bbs'),
            'forward_nts' => __('Enable NTS traffic forwarding', 'anything-goes-bbs'),
            'nts_pickup_only' => __('NTS MPS (pickup only)', 'anything-goes-bbs'),
            'allow_binary' => __('Allow binary', 'anything-goes-bbs'),
            'use_b1' => __('Use B1 protocol', 'anything-goes-bbs'),
            'use_b2' => __('Use B2 protocol', 'anything-goes-bbs'),
            'ctrl_z' => __('Send Ctrl/Z instead of /ex in text forwarding', 'anything-goes-bbs'),
        ] as $key => $label) {
            self::forward_checkbox_row($label, $base . '[' . $key . ']', $row[$key]);
        }
        echo '</tbody></table><p class="description">' . esc_html__('BBS partner is the approved callsign shown above. The partner must match an enabled AX/IP MAP peer. Distribution-only forwarding requires an explicit matching @ distribution.', 'anything-goes-bbs') . '</p>';
    }

    private static function forward_checkbox_row(string $label, string $name, $value): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked(!empty($value), true, false) . ' /></label></td></tr>';
    }

    private static function forward_textarea_row(string $partner_key, string $base, string $key, string $label, string $value, string $description): void
    {
        $id_key = sanitize_html_class($partner_key);
        printf('<tr><th scope="row"><label for="cm-fido-forward-%1$s-%2$s">%3$s</label></th><td><textarea class="large-text code" rows="4" id="cm-fido-forward-%1$s-%2$s" name="%4$s[%2$s]">%5$s</textarea><p class="description">%6$s</p></td></tr>', esc_attr($id_key), esc_attr($key), esc_html($label), esc_attr($base), esc_textarea($value), esc_html($description));
    }

    /** Normalize an edited partner while retaining its imported BPQ source fields. */
    private static function sanitize_forwarding_partner(array $submitted, string $callsign, array $stored): array
    {
        $clean = array_replace(self::forwarding_defaults($callsign), $stored);
        $clean['callsign'] = strtoupper($callsign);
        $clean['to_call'] = strtoupper($callsign);
        $clean['bbs_ha'] = self::clean_text($submitted['bbs_ha'] ?? '', 255);
        foreach (['to_calls' => 4096, 'at_callsign' => 1024, 'times' => 1024, 'connect_script' => 2048, 'bulletin_areas' => 4096, 'hierarchical_routes' => 4096, 'hr_routes' => 4096] as $field => $max) {
            $clean[$field] = self::clean_area($submitted[$field] ?? '', $max);
        }
        $at_calls = preg_split('/\r\n|\r|\n/', $clean['at_callsign']) ?: [];
        $clean['at_callsign'] = implode("\n", array_values(array_filter(array_map(static function ($call): string { return strtoupper(trim((string) $call)); }, $at_calls), static function (string $call): bool { return $call !== ''; })));
        $time_rows = preg_split('/\r\n|\r|\n/', $clean['times']) ?: [];
        $valid_times = [];
        foreach ($time_rows as $window) {
            $window = trim($window);
            if ($window === '') { continue; }
            if (!preg_match('/^([01][0-9]|2[0-3])[0-5][0-9]-([01][0-9]|2[0-3])[0-5][0-9]$/D', $window)) {
                return [];
            }
            $valid_times[] = $window;
        }
        $clean['times'] = implode("\n", $valid_times ?: ['0100-2359']);
        foreach (['interval' => [60,604800], 'reverse_interval' => [60,604800], 'max_block' => [1,65535], 'prompt_timeout'=>[0,3600], 'reverse_timeout'=>[0,3600], 'retry_cooldown'=>[30,86400], 'incoming_timeout' => [1,3600]] as $field => $limits) {
            $value = self::bounded_integer($submitted[$field] ?? null, $limits[0], $limits[1]);
            if ($value !== null) { $clean[$field] = $value; }
        }
        if (array_key_exists('delivery_retention_days', $submitted)) {
            $raw_days = $submitted['delivery_retention_days'];
            if ($raw_days === '' || self::bounded_integer($raw_days, 0, 36500) !== null) {
                $clean['delivery_retention_days'] = $raw_days === '' ? '' : (int) $raw_days;
            }
        }
        foreach (['enabled','request_reverse','send_new_without_poll','netrom_mailbox','fbb_blocked','personal_only','bulletins_by_distribution','forward_received_bulletins','forward_nts','nts_pickup_only','allow_binary','use_b1','use_b2','ctrl_z'] as $field) {
            $clean[$field] = self::checkbox_value($submitted[$field] ?? null);
        }
        $clean['wp_send'] = self::checkbox_value($submitted['wp_send'] ?? null);
        $destination = strtoupper(trim((string) ($submitted['wp_destination'] ?? '')));
        $calls = CM_FIDO_Packet_WP_Outbound::callsigns(strtoupper((string) ($submitted['wp_callsigns'] ?? '')));
        if ($calls === null || ($destination !== '' && CM_FIDO_Packet_WP_Outbound::destination($destination) === '')
            || ($clean['wp_send'] && $destination === '')) {
            return [];
        }
        $clean['wp_destination'] = $destination;
        $clean['wp_callsigns'] = implode("\n", $calls);
        return $clean;
    }

    /** Save WP-linked and imported partners into the shared active partner option. */
    public static function save_forwarding_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage packet forwarding.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $key = sanitize_text_field((string) wp_unslash($_POST['partner_key'] ?? ''));
        if (strpos($key, 'bpq:') === 0) {
            $call = strtoupper(substr($key, 4));
            if ($call === '' || $key !== 'bpq:' . $call || !isset(self::bpq_forwarding_identities(self::forwarding_partner_profiles())[$key])) {
                wp_die(esc_html__('Invalid imported forwarding partner.', 'anything-goes-bbs'), '', ['response' => 400]);
            }
            $nonce_action = 'cm_fido_save_packet_forwarding_' . $key;
        } elseif (ctype_digit($key) && (int) $key > 0) {
            $user_id = (int) $key;
            $profile = null;
            foreach (self::forwarding_partner_profiles() as $candidate) {
                if ((int) $candidate->user_id === $user_id) { $profile = $candidate; break; }
            }
            if (!$profile) {
                wp_die(esc_html__('Approved BBS packet user not found.', 'anything-goes-bbs'), '', ['response' => 404]);
            }
            $call = strtoupper((string) $profile->callsign);
            $nonce_action = 'cm_fido_save_packet_forwarding_' . $user_id;
        } else {
            wp_die(esc_html__('Invalid forwarding partner.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        check_admin_referer($nonce_action);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler validates each field before use.
        $submitted = isset($_POST['partner']) && is_array($_POST['partner']) ? wp_unslash($_POST['partner']) : [];
        $saved = self::change_forwarding_partner($key, static function (?array $stored) use ($submitted, $call): ?array {
            return self::sanitize_forwarding_partner($submitted, $call, $stored ?? []) ?: null;
        });
        if (!$saved) {
            wp_safe_redirect(add_query_arg(['page' => self::FORWARDING_PAGE_SLUG, 'saved' => 'error'], admin_url('admin.php')));
            exit;
        }
        wp_safe_redirect(add_query_arg(['page' => self::FORWARDING_PAGE_SLUG, 'saved' => 1], admin_url('admin.php')));
        exit;
    }

    /** Register the separate packet-mail configuration option. */
    public static function register_settings(): void
    {
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_NAME,
            [
                'type' => 'array',
                'default' => self::defaults(),
                'sanitize_callback' => [self::class, 'sanitize'],
                'show_in_rest' => false,
            ]
        );
    }

    /** Sanitize saved values while retaining disabled MAP rows. */
    public static function sanitize($input): array
    {
        $defaults = self::defaults();
        $old = get_option(self::OPTION_NAME, $defaults);
        $old = is_array($old) ? array_replace_recursive($defaults, $old) : $defaults;
        if (!is_array($input)) {
            add_settings_error(self::OPTION_NAME, 'invalid_packet_mail_settings', __('Packet Mail settings were not saved because the submitted data was invalid.', 'anything-goes-bbs'));
            return $old;
        }

        // Each card submits only its own branch of the combined option.
        $section = $input['settings_section'] ?? '';
        if ($section === 'terminal') {
            if (isset($input['port2']) && is_array($input['port2'])) {
                $old['port2'] = self::sanitize_terminal($input['port2'], $old['port2']);
            }
            return $old;
        }
        if ($section === 'port1' || $section === 'port2') {
            if (!isset($input[$section]) || !is_array($input[$section])) {
                add_settings_error(self::OPTION_NAME, 'invalid_packet_port', __('The port settings were not saved because the submitted data was invalid.', 'anything-goes-bbs'));
                return $old;
            }
            $old[$section] = $section === 'port1'
                ? self::sanitize_port1($input[$section], $old[$section])
                : self::sanitize_port2($input[$section], $old[$section]);
            return $old;
        }

        $clean = $old;
        foreach (['report_bpq_chat_map', 'report_packet_nodes_map'] as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = self::checkbox_value($input[$key]);
            }
        }
        foreach (['nodecall' => 9, 'locator' => 40, 'nodealias' => 10, 'mapcomment' => 250] as $key => $max) {
            $clean[$key] = self::clean_text($input[$key] ?? '', $max);
        }
        // Returning to a former base call must not revive an old JS8 allowlist confirmation.
        if (CM_FIDO_JS8_Queries::stationCall($clean) !== CM_FIDO_JS8_Queries::stationCall($old)) {
            $clean['js8_station_revision'] = (int) ($old['js8_station_revision'] ?? 0) + 1;
        }
        $clean['autosave'] = self::checkbox_value($input['autosave'] ?? null);
        $clean['savemh'] = self::checkbox_value($input['savemh'] ?? null);
        $clean['full_ctext'] = self::checkbox_value($input['full_ctext'] ?? null);
        $clean['ctext'] = self::clean_area($input['ctext'] ?? '', 511);
        $clean['idmsg'] = self::clean_area($input['idmsg'] ?? '', 511);
        $clean['infomsg'] = self::clean_area($input['infomsg'] ?? '', 2047);
        $clean['sysop_call'] = strtoupper(self::clean_text($input['sysop_call'] ?? '', 32));
        $clean['h_route'] = strtoupper(self::clean_text($input['h_route'] ?? '', 128));
        foreach ([
            'redirect_bbs_to_sysop', 'send_system_msgs_to_sysop', 'refuse_bulls',
            'enable_fbb_ui', 'dont_hold_new_user_messages', 'beacon_mail_port1',
            'dont_add_winlink_flag_on_new_users', 'dont_request_name', 'nts_notify_sender',
            'dont_request_home_bbs', 'dont_check_from_call',
            'allow_kill_t_messages', 'forward_messages_to_bbs_call',
            'dont_allow_unknown_users', 'enable_event_reporting',
        ] as $key) {
            $clean[$key] = self::checkbox_value($input[$key] ?? null);
        }
        foreach ([
            'bbs_appl_no' => [1, 255],
            'streams' => [1, 255],
            'beacon_mail_interval' => [0, 1440],
        ] as $key => $bounds) {
            $value = self::bounded_integer($input[$key] ?? null, $bounds[0], $bounds[1]);
            if ($value === null) {
                /* translators: Configuration field name. */
                add_settings_error(self::OPTION_NAME, 'invalid_' . $key, sprintf(__('The value for %s is invalid; the previous value was kept.', 'anything-goes-bbs'), $key));
            } else {
                $clean[$key] = $value;
            }
        }

        foreach (['packet_retention_messages', 'packet_retention_days', 'bid_retention_days', 'delivery_retention_days', 'nts_closed_retention_days', 'nts_unresolved_retention_days', 'packet_non_delivery_wait_days'] as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = CM_FIDO_Housekeeping::sanitize_limit($input[$key], (int) $clean[$key], $key, self::OPTION_NAME);
            }
        }

        if (array_key_exists('chat_appl_no', $input)) {
            $slot = self::bounded_integer($input['chat_appl_no'], 1, 32);
            if ($slot === null) {
                add_settings_error(self::OPTION_NAME, 'invalid_chat_slot', __('Chat application number must be between 1 and 32.', 'anything-goes-bbs'));
                return $old;
            }
            $clean['chat_appl_no'] = $slot;
            $clean['chat_enabled'] = self::checkbox_value($input['chat_enabled'] ?? null);
        }
        foreach (['bbs_appl_call', 'chat_appl_call'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $call = is_string($input[$key]) ? strtoupper(trim($input[$key])) : '!';
            if ($call !== '' && (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $call) || $call === $clean['nodecall'])) {
                add_settings_error(self::OPTION_NAME, 'invalid_application_call', __('Enter a valid application callsign distinct from NODECALL, or leave it blank.', 'anything-goes-bbs'));
                return $old;
            }
            $clean[$key] = $call;
        }
        if ($clean['chat_enabled'] && ($clean['chat_appl_no'] === $clean['bbs_appl_no']
            || ($clean['chat_appl_call'] !== '' && $clean['chat_appl_call'] === $clean['bbs_appl_call']))) {
            add_settings_error(self::OPTION_NAME, 'duplicate_application', __('BBS and Chat must use distinct application numbers and destination callsigns.', 'anything-goes-bbs'));
            return $old;
        }

        if (array_key_exists('chat_link_peers', $input)) {
            $alias = is_string($input['chat_link_alias'] ?? null) ? strtoupper(trim($input['chat_link_alias'])) : '';
            $linkEnabled = $clean['chat_enabled'] ? self::checkbox_value($input['chat_link_enabled'] ?? null) : 0;
            $peers = is_string($input['chat_link_peers']) ? self::chat_link_peers($input['chat_link_peers']) : null;
            if (($alias !== '' && !preg_match('/^[A-Z0-9]{1,6}$/D', $alias)) || $peers === null
                || ($linkEnabled && (!$clean['chat_enabled'] || $clean['chat_appl_call'] === '' || $alias === '' || $peers === []
                    || isset($peers[$clean['chat_appl_call']]) || isset($peers[$clean['nodecall']])))) {
                add_settings_error(self::OPTION_NAME, 'invalid_chat_links', __('Chat linking requires a Chat destination, an alias of up to six letters or numbers, and distinct peer callsigns with an IN, OUT, or BOTH mode.', 'anything-goes-bbs'));
                return $old;
            }
            $clean['chat_link_enabled'] = $linkEnabled;
            $clean['chat_link_alias'] = $alias;
            $rows = [];
            foreach ($peers as $call => $peer) {
                $rows[] = $call . ' ' . $peer['definition'];
            }
            $clean['chat_link_peers'] = implode("\n", $rows);
        }

        if (array_key_exists('convers_peers', $input)) {
            $host = is_string($input['convers_host'] ?? null) ? strtolower(trim($input['convers_host'])) : '';
            $peers = is_string($input['convers_peers']) ? self::convers_peers($input['convers_peers']) : null;
            $channels = is_string($input['convers_channels'] ?? null) ? self::convers_channels($input['convers_channels']) : null;
            $enabled = self::checkbox_value($input['convers_enabled'] ?? null);
            $bridge = self::checkbox_value($input['convers_bridge_bpq'] ?? null);
            if (($host !== '' && !preg_match('/^[a-z0-9][a-z0-9_.-]{0,9}$/D', $host)) || $peers === null || $channels === null
                || ($enabled && (!$clean['chat_enabled'] || $host === '' || !$peers || !$channels))) {
                add_settings_error(self::OPTION_NAME, 'invalid_convers', __('Convers requires an enabled Chat service, a host name, valid TCP peers, and channel mappings.', 'anything-goes-bbs'));
                return $old;
            }
            $clean['convers_enabled'] = $enabled;
            $clean['convers_bridge_bpq'] = $bridge;
            $clean['convers_host'] = $host;
            $clean['convers_peers'] = implode("\n", array_map(static fn(array $p): string => $p['host'] . ' ' . $p['port'], $peers));
            $rows = [];
            foreach ($channels as $channel => $topic) {
                $rows[] = $channel . ' ' . $topic;
            }
            $clean['convers_channels'] = implode("\n", $rows);
        }

        $interval = self::bounded_integer($input['idinterval'] ?? null, 0, 1440);
        if ($interval === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_idinterval', __('IDINTERVAL must be between 0 and 1440 minutes; the previous value was kept.', 'anything-goes-bbs'));
        } else {
            $clean['idinterval'] = $interval;
        }

        // Keep compatibility with callers submitting the full settings array.
        if (isset($input['port1']) && is_array($input['port1'])) {
            $clean['port1'] = self::sanitize_port1($input['port1'], $old['port1']);
        }
        if (isset($input['port2']) && is_array($input['port2'])) {
            $clean['port2'] = self::sanitize_port2($input['port2'], $old['port2']);
            $terminalKeys = ['logging', 'mheard', 'close_on_disconnect', 'web_terminal', 'maxsessions', 'terminal_colors', 'ansi_login'];
            if (array_intersect($terminalKeys, array_keys($input['port2']))) {
                $clean['port2'] = self::sanitize_terminal(array_replace($clean['port2'], $input['port2']), $clean['port2']);
            }
        }
        return $clean;
    }

    /** Parse configured outbound Convers TCP endpoints. */
    public static function convers_peers(string $text): ?array
    {
        $peers = [];
        foreach (preg_split('/\R/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $line = trim($line);
            if (!preg_match('/^([a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?) +([0-9]{1,5})$/D', $line, $m)
                || (int) $m[2] < 1 || (int) $m[2] > 65535) {
                return null;
            }
            $key = strtolower($m[1]) . ':' . (int) $m[2];
            if (isset($peers[$key])) {
                return null;
            }
            $peers[$key] = ['host' => strtolower($m[1]), 'port' => (int) $m[2]];
        }
        return $peers;
    }

    /** Parse one-to-one numeric channel to local topic mappings. */
    public static function convers_channels(string $text): ?array
    {
        $channels = [];
        foreach (preg_split('/\R/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (!preg_match('/^([0-9]{1,5}) +([^\r\n]+)$/D', trim($line), $m)
                || (int) $m[1] > 32767 || ($topic = CM_FIDO_Packet_Chat::topic($m[2])) === null
                || isset($channels[(int) $m[1]]) || in_array($topic, $channels, true)) {
                return null;
            }
            $channels[(int) $m[1]] = $topic;
        }
        return $channels;
    }

    public static function chat_link_peers(string $text): ?array
    {
        $peers = [];
        $sources = [];
        $call = '[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?';
        foreach (preg_split('/\R/', trim(strtoupper($text))) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match("/^($call)\s+(IN|OUT|BOTH)(?: +(.+))?$/D", $line, $match)
                || isset($peers[$match[1]]) || count($peers) >= 8) {
                return null;
            }
            [, $peer, $direction] = $match;
            $path = $match[3] ?? '';
            $settings = [
                'definition' => $direction . ($path !== '' ? ' ' . $path : ''),
                'direction' => $direction, 'source' => $peer, 'map' => $peer,
                'digis' => [], 'script' => [], 'netrom' => false,
            ];
            if (preg_match("/^DIGI ($call(?:,$call){0,7})$/D", $path, $route)) {
                $settings['digis'] = explode(',', $route[1]);
                $settings['map'] = $settings['digis'][0];
            } elseif ($direction === 'OUT' && preg_match("/^NETROM ($call)$/D", $path, $route)) {
                $settings['source'] = $settings['map'] = $route[1];
                $settings['netrom'] = true;
            } elseif ($direction === 'OUT' && preg_match("/^VIA ($call)\|(.+)$/D", $path, $route)) {
                $commands = array_map('trim', explode('|', $route[2]));
                if (count($commands) > 8) {
                    return null;
                }
                foreach ($commands as $command) {
                    if (!preg_match("/^(?:CHAT|C(?:ONNECT)? (?:[1-9][0-9]? )?$call)$/D", $command)) {
                        return null;
                    }
                }
                $settings['source'] = $settings['map'] = $route[1];
                $settings['script'] = $commands;
            } elseif ($path !== '') {
                return null;
            }
            if (isset($sources[$settings['source']])) {
                return null;
            }
            $sources[$settings['source']] = true;
            $peers[$peer] = $settings;
        }
        return $peers;
    }

    private static function sanitize_port1(array $port_input, array $port): array
    {
        $port['portnum'] = 1;
        foreach (['port_id' => 80, 'type' => 40, 'dllname' => 80, 'quality' => 16, 'maxframe' => 16, 'frack' => 16, 'paclen' => 16, 'resptime' => 16, 'retries' => 16, 'unproto' => 64, 'bcall' => 16] as $key => $max) {
            $port[$key] = self::clean_text($port_input[$key] ?? '', $max);
        }
        $port['config_enabled'] = self::checkbox_value($port_input['config_enabled'] ?? null);
        $port['mheard'] = self::checkbox_value($port_input['mheard'] ?? null);
        foreach (['auto_add_map', 'auto_add_quiet', 'dont_check_source_call'] as $key) {
            $port[$key] = self::checkbox_value($port_input[$key] ?? null);
        }
        $port['allow_inp3'] = self::checkbox_value($port_input['allow_inp3'] ?? null);
        $port['enable_inp3'] = self::checkbox_value($port_input['enable_inp3'] ?? null);
        $port['allow_terminal_restart'] = self::checkbox_value($port_input['allow_terminal_restart'] ?? null);
        $port['retry_outbound_on_restart'] = self::checkbox_value($port_input['retry_outbound_on_restart'] ?? null);
        $port['netrom_transit'] = self::checkbox_value($port_input['netrom_transit'] ?? null);
        $port['prefer_inp3_routes'] = self::checkbox_value($port_input['prefer_inp3_routes'] ?? null);
        $port['auto_connect'] = self::checkbox_value($port_input['auto_connect'] ?? null);
        foreach (['nodes_gap' => [1, 60], 'nodes_min_quality' => [85, 255], 'nodes_min_lifetime' => [0, 4499]] as $key => [$min, $max]) {
            if (!array_key_exists($key, $port_input)) {
                continue;
            }
            $value = self::bounded_integer($port_input[$key], $min, $max);
            if ($value === null) {
                add_settings_error(self::OPTION_NAME, 'invalid_' . $key, sprintf(
                    /* translators: 1: port setting name, 2: minimum value, 3: maximum value. */
                    __('Invalid %1$s. Enter %2$d to %3$d. The previous value was kept.', 'anything-goes-bbs'), $key, $min, $max
                ));
            } else {
                $port[$key] = $value;
            }
        }
        $reconnect_delay = self::bounded_integer($port_input['reconnect_delay'] ?? null, 10, 86400);
        if ($reconnect_delay === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_reconnect_delay', __('Link retry delay must be between 10 and 86400 seconds; the previous value was kept.', 'anything-goes-bbs'));
        } else {
            $port['reconnect_delay'] = $reconnect_delay;
        }
        $port['minqual'] = self::clean_text_rows($port_input['minqual'] ?? [], 16, 10);
        $port['broadcasts'] = self::clean_text_rows($port_input['broadcasts'] ?? [], 16, 100, true);
        $port['udp_ports'] = self::clean_udp_ports($port_input['udp_ports'] ?? []);
        // Browsers submit rows in display order. Restore configured order before saving.
        $maps = $port_input['maps'] ?? [];
        if (is_array($maps)) {
            ksort($maps, SORT_NUMERIC);
        }
        $port['maps'] = self::clean_maps($maps);
        return $port;
    }

    private static function sanitize_port2(array $input, array $port): array
    {
        $port['portnum'] = 2;
        $port['driver'] = 'TELNET';
        $port['port_id'] = self::clean_text($input['port_id'] ?? '', 80);
        $port['cms'] = self::checkbox_value($input['cms'] ?? null);
        $callsign = is_string($input['cmscall'] ?? null) ? strtoupper(trim($input['cmscall'])) : null;
        if ($callsign === '' || ($callsign !== null && preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $callsign))) {
            $port['cmscall'] = $callsign;
        } else {
            add_settings_error(self::OPTION_NAME, 'invalid_cmscall', __('CMSCALL must be blank or a callsign with an optional SSID from 0 to 15. The previous value was kept.', 'anything-goes-bbs'));
        }

        $listeners = [];
        foreach (['sshprt' => 1, 'tcpport' => 1, 'fbbport' => 0] as $key => $minimum) {
            $value = self::bounded_integer($input[$key] ?? null, $minimum, 65535);
            if ($value === null) {
                /* translators: Configuration field name. */
                add_settings_error(self::OPTION_NAME, 'invalid_' . $key, sprintf(__('The value for %s is invalid. The previous value was kept.', 'anything-goes-bbs'), strtoupper($key)));
            }
            $listeners[$key] = $value ?? $port[$key];
        }
        $active_ports = array_filter($listeners);
        if (count($active_ports) === count(array_unique($active_ports))) {
            $port = array_replace($port, $listeners);
        } else {
            add_settings_error(self::OPTION_NAME, 'duplicate_port2_listeners', __('SSHPRT, TCPPORT, and any enabled FBBPORT must use different ports. The previous listener ports were kept.', 'anything-goes-bbs'));
        }

        $password = $input['cmspass'] ?? '';
        if (self::checkbox_value($input['clear_cmspass'] ?? null)) {
            $port['cmspass'] = '';
        } elseif ($password !== '') {
            if (is_string($password) && strlen($password) <= 255 && !preg_match('/[\x00-\x1F\x7F]/', $password)) {
                $port['cmspass'] = $password;
            } else {
                add_settings_error(self::OPTION_NAME, 'invalid_cmspass', __('CMSPASS must be a single line of up to 255 bytes. The previous value was kept.', 'anything-goes-bbs'));
            }
        }
        if (isset($input['ansi_login']) && is_array($input['ansi_login'])) {
            $port['ansi_login'] = self::sanitize_ansi_login($input['ansi_login'], (array) ($port['ansi_login'] ?? []));
        }
        return $port;
    }

    private static function sanitize_terminal(array $input, array $port): array
    {
        foreach (['logging', 'mheard', 'close_on_disconnect', 'web_terminal'] as $key) {
            $port[$key] = self::checkbox_value($input[$key] ?? null);
        }
        $maxsessions = self::bounded_integer($input['maxsessions'] ?? null, 1, 26);
        if ($maxsessions === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_maxsessions', __('MAXSESSIONS must be between 1 and 26. The previous value was kept.', 'anything-goes-bbs'));
        } else {
            $port['maxsessions'] = $maxsessions;
        }

        if (isset($input['terminal_colors']) && is_array($input['terminal_colors'])) {
            $port['terminal_colors'] = CM_FIDO_Terminal_Colors::normalize($input['terminal_colors']);
        }
        return $port;
    }

    private static function sanitize_ansi_login(array $input, array $saved): array
    {
        $positions = CM_FIDO_Telnet_Login_Screen::positions((array) ($input['positions'] ?? []));
        if ($positions === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_ansi_login_positions',
                __('Invalid ANSI login coordinates. Put the NEW hint on its own row. The previous layout was kept.', 'anything-goes-bbs'));
        } else {
            $saved['positions'] = $positions;
        }
        $upload = null;
        $nonce = is_string($_POST['_wpnonce'] ?? null) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if ($nonce !== '' && wp_verify_nonce($nonce, self::OPTION_GROUP . '-options') && current_user_can('manage_options')) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload metadata is checked before opening the file.
            $upload = $_FILES['cm_fido_ansi_login_art'] ?? null;
        }
        if (self::checkbox_value($input['remove'] ?? null)) {
            $saved['artwork'] = '';
        } elseif (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $path = $upload['tmp_name'] ?? '';
            $file = ($upload['error'] ?? null) === UPLOAD_ERR_OK && is_string($path) && is_uploaded_file($path)
                ? file_get_contents($path, false, null, 0, CM_FIDO_Telnet_Login_Screen::MAX_BYTES + 1) : false;
            $art = is_string($file) ? CM_FIDO_Telnet_Login_Screen::artwork($file) : null;
            if ($art === null) {
                add_settings_error(self::OPTION_NAME, 'invalid_ansi_login_art',
                    __('Upload a CP437 ANSI file of up to 32 KiB with supported display commands. The previous artwork was kept.', 'anything-goes-bbs'));
            } else {
                $saved['artwork'] = base64_encode($art);
            }
        }
        $saved['enabled'] = self::checkbox_value($input['enabled'] ?? null);
        return $saved;
    }

    private static function clean_text($value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        return substr(sanitize_text_field((string) $value), 0, $max);
    }

    private static function clean_area($value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        return substr(sanitize_textarea_field((string) $value), 0, $max);
    }

    private static function checkbox_value($value): int
    {
        return is_scalar($value) && (string) $value === '1' ? 1 : 0;
    }

    private static function bounded_integer($value, int $min, int $max): ?int
    {
        if (!is_scalar($value) || !preg_match('/^\d+$/', (string) $value)) {
            return null;
        }
        $number = (int) $value;
        return $number >= $min && $number <= $max ? $number : null;
    }

    private static function clean_text_rows($rows, int $max_length, int $limit, bool $uppercase = false): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $clean = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $value = self::clean_text($row, $max_length);
            $clean[] = $uppercase ? strtoupper($value) : $value;
        }
        return $clean;
    }

    private static function clean_udp_ports($rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $clean = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $port = self::bounded_integer($row['port'] ?? null, 1, 65535);
            $clean[] = [
                'port' => $port === null ? '' : (string) $port,
                'ipv6' => self::checkbox_value($row['ipv6'] ?? null),
            ];
        }
        return $clean;
    }

    private static function clean_maps($rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $clean = [];
        $protocols = ['', 'UDP', 'TCP-Master', 'TCP-Slave'];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $protocol = self::clean_text($row['protocol'] ?? '', 16);
            if (!in_array($protocol, $protocols, true)) {
                $protocol = '';
            }
            $port = self::bounded_integer($row['port'] ?? null, 1, 65535);
            $source_port = self::bounded_integer($row['source_port'] ?? null, 1, 65535);
            $keepalive = self::bounded_integer($row['keepalive'] ?? null, 1, 86400);
            $clean[] = [
                'enabled' => self::checkbox_value($row['enabled'] ?? null),
                'callsign' => strtoupper(self::clean_text($row['callsign'] ?? '', 16)),
                'address' => self::clean_text($row['address'] ?? '', 253),
                'port' => $port === null ? '' : (string) $port,
                'protocol' => $protocol,
                'source_port' => $source_port === null ? '' : (string) $source_port,
                'no_update' => self::checkbox_value($row['no_update'] ?? null),
                'keepalive' => $keepalive === null ? '' : (string) $keepalive,
                'broadcast' => self::checkbox_value($row['broadcast'] ?? null),
                'netrom_crosslink' => self::checkbox_value($row['netrom_crosslink'] ?? null),
                'persistent_link' => self::checkbox_value($row['persistent_link'] ?? null),
                'allow_transit' => self::checkbox_value($row['allow_transit'] ?? null),
                'diagnostics' => self::checkbox_value($row['diagnostics'] ?? null),
            ];
        }
        return $clean;
    }

    /** Render the administrator-only packet-mail page. */
    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Packet Mail settings.', 'anything-goes-bbs'));
        }
        if (!self::is_enabled()) {
            wp_die(esc_html__('Enable Amateur Radio Packet Mail on the Anything Goes BBS settings page to open these settings.', 'anything-goes-bbs'));
        }
        $settings = array_replace_recursive(self::defaults(), (array) get_option(self::OPTION_NAME, []));
        ?>
        <div class="wrap cm-fido-packet-mail-settings">
            <h1><?php echo esc_html__('Packet Mail Settings', 'anything-goes-bbs'); ?></h1>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . self::PORTS_PAGE_SLUG)); ?>"><?php esc_html_e('Configure Packet Ports', 'anything-goes-bbs'); ?></a></p>
            <?php settings_errors(self::OPTION_NAME); ?>
            <form action="options.php" method="post">
                <?php settings_fields(self::OPTION_GROUP); ?>

                <h2><?php echo esc_html__('System identity and messages', 'anything-goes-bbs'); ?></h2>
                <table class="form-table" role="presentation"><tbody>
                    <?php self::render_text_row('NODECALL', 'nodecall', $settings['nodecall'], 32, __('Station callsign. BPQ requires this value.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('LOCATOR', 'locator', $settings['locator'], 40, __('Maidenhead locator or latitude:longitude used for map reporting.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('NODEALIAS', 'nodealias', $settings['nodealias'], 32, __('Node alias advertised with the station identity.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('MAPCOMMENT', 'mapcomment', $settings['mapcomment'], 250, __('Additional node-map text.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('AUTOSAVE', 'autosave', $settings['autosave'], __('Save the node list automatically on exit.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('IDINTERVAL', 'idinterval', $settings['idinterval'], 0, 1440, __('ID/beacon broadcast interval in minutes; 0 disables the interval.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('SAVEMH', 'savemh', $settings['savemh'], __('Load and save the MHeard list automatically.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('FULL_CTEXT', 'full_ctext', $settings['full_ctext'], __('Apply CTEXT on all connects when enabled.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('CTEXT', 'ctext', $settings['ctext'], 4, __('Text shown to connecting stations.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('IDMSG', 'idmsg', $settings['idmsg'], 4, __('Identification or beacon message text.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('INFOMSG', 'infomsg', $settings['infomsg'], 5, __('Text returned by the node INFO command.', 'anything-goes-bbs')); ?>
                </tbody></table>

                <h2><?php echo esc_html__('Public map reporting', 'anything-goes-bbs'); ?></h2>
                <input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[report_bpq_chat_map]'); ?>" value="0" />
                <input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[report_packet_nodes_map]'); ?>" value="0" />
                <table class="form-table" role="presentation"><tbody>
                    <?php self::render_checkbox_row('Report to BPQ Chat Map', 'report_bpq_chat_map', $settings['report_bpq_chat_map'], __('Publish the Chat destination, location, map comment, and Chat peer link status. Requires Packet Chat and a Chat destination.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Report to Packet Nodes', 'report_packet_nodes_map', $settings['report_packet_nodes_map'], __('Publish the node callsign, alias, location, and software version to the public UK Packet Network map.', 'anything-goes-bbs')); ?>
                </tbody></table>

                <h2 id="bbs-chat"><?php echo esc_html__('Packet Chat', 'anything-goes-bbs'); ?></h2>
                <table class="form-table" role="presentation"><tbody>
                    <?php self::render_checkbox_row('Enable Packet Chat', 'chat_enabled', $settings['chat_enabled'], __('Allow signed-in users to chat on the packet portal and at the terminal.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Chat APPL No', 'chat_appl_no', $settings['chat_appl_no'], 1, 32, __('BPQ-compatible application slot.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('Chat destination', 'chat_appl_call', $settings['chat_appl_call'], 9, __('Optional Port 1 application callsign, for example KO4YAW-2. Blank disables direct Chat access.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Link to BPQ Chat', 'chat_link_enabled', $settings['chat_link_enabled'], __('Exchange chat with multiple configured BPQ peers over Port 1 MAPs.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('Chat alias', 'chat_link_alias', $settings['chat_link_alias'], 6, __('Chat application alias, for example YAWCHT.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('Chat link peers', 'chat_link_peers', $settings['chat_link_peers'], 4, __('One Chat callsign per line followed by IN, OUT, or BOTH. BOTH accepts inbound and retries outbound. Optional paths: DIGI CALL[,CALL], OUT NETROM NEXT-HOP, or OUT VIA NEXT-HOP|C CALL|CHAT. Each path needs an enabled MAP for its first hop.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Enable Convers', 'convers_enabled', $settings['convers_enabled'], __('Connect the separate Convers worker to the configured peers.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Bridge Convers and BPQ Chat', 'convers_bridge_bpq', $settings['convers_bridge_bpq'], __('Allow mapped chat traffic and presence between the two networks.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('Convers host', 'convers_host', $settings['convers_host'], 10, __('Unique Convers host name, up to ten characters.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('Convers peers', 'convers_peers', $settings['convers_peers'], 4, __('One outbound host and TCP port per line, separated by a space.', 'anything-goes-bbs')); ?>
                    <?php self::render_textarea_row('Convers channel mappings', 'convers_channels', $settings['convers_channels'], 4, __('One numeric channel and local Chat topic per line, separated by a space.', 'anything-goes-bbs')); ?>
                </tbody></table>

                <h2 id="bbs-delivery"><?php echo esc_html__('BBS-wide settings', 'anything-goes-bbs'); ?></h2>
                <p><?php echo esc_html__('These settings apply to the BBS/mail service and are stored separately from Port 1. BBS CALL is derived from the base portion of NODECALL. SYSOP CALL is independent and may be different.', 'anything-goes-bbs'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <?php
                    $bbs_call = strtoupper(trim((string) $settings['nodecall']));
                    $bbs_call = preg_replace('/-[0-9]+$/', '', $bbs_call);
                    ?>
                    <tr><th scope="row"><?php echo esc_html__('BBS CALL', 'anything-goes-bbs'); ?></th><td><code><?php echo esc_html($bbs_call !== '' ? $bbs_call : __('Set NODECALL first', 'anything-goes-bbs')); ?></code><p class="description"><?php echo esc_html__('Derived from NODECALL with its trailing SSID removed.', 'anything-goes-bbs'); ?></p></td></tr>
                    <?php self::render_text_row('SYSOP CALL', 'sysop_call', $settings['sysop_call'], 32, __('Independent of NODECALL and BBS CALL.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('H Route', 'h_route', $settings['h_route'], 128, __('Hierarchical route advertised or used by BBS mail.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Redirect messages to BBS CALL to SYSOP CALL', 'redirect_bbs_to_sysop', $settings['redirect_bbs_to_sysop'], __('Store this policy for BBS message handling.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('BBS APPL No', 'bbs_appl_no', $settings['bbs_appl_no'], 1, 255, __('BBS application number.', 'anything-goes-bbs')); ?>
                    <?php self::render_text_row('BBS destination', 'bbs_appl_call', $settings['bbs_appl_call'], 9, __('Optional Port 1 application callsign, for example KO4YAW-1. Blank disables direct BBS access.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Max messages to keep per packet mailbox or bulletin area', 'packet_retention_messages', $settings['packet_retention_messages'], 0, 1000000, __('Use 0 to leave this limit unset. Either configured limit can protect a message.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Max packet message age (days)', 'packet_retention_days', $settings['packet_retention_days'], 0, 36500, __('Use 0 to leave this limit unset.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Packet BID retention (days)', 'bid_retention_days', $settings['bid_retention_days'], 0, 36500, __('Only unreferenced BIDs can expire. Use 0 to retain them indefinitely.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Closed NTS retention (days)', 'nts_closed_retention_days', $settings['nts_closed_retention_days'], 0, 36500, __('Applies to confirmed local delivery and acknowledged relay. Zero retains closed traffic indefinitely.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Unresolved NTS retention (days)', 'nts_unresolved_retention_days', $settings['nts_unresolved_retention_days'], 0, 36500, __('Age from receipt or local entry. Zero disables expiration.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Notify sender when unresolved NTS expires', 'nts_notify_sender', $settings['nts_notify_sender'], __('Queue a private notice including the original radiogram before removing it.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Personal mail non-delivery notice wait (days)', 'packet_non_delivery_wait_days', $settings['packet_non_delivery_wait_days'], 0, 36500, __('Notify the local sender once if queued Packet Personal Mail has not cleared. Zero disables notices.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Pending bulletin delivery age (days)', 'delivery_retention_days', $settings['delivery_retention_days'], 0, 36500, __('Site default for per-partner expiration. Use 0 to disable the default.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Streams', 'streams', $settings['streams'], 1, 255, __('Maximum BBS streams.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Send System Msgs to SYSOP CALL', 'send_system_msgs_to_sysop', $settings['send_system_msgs_to_sysop'], __('Store system-message routing preference.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Refuse Bulls', 'refuse_bulls', $settings['refuse_bulls'], __('Store the BBS bulletin refusal setting.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Enable FBB UI System', 'enable_fbb_ui', $settings['enable_fbb_ui'], __('Enable the FBB user interface capability when supported by the BBS service.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Send Mail For on Port 1', 'beacon_mail_port1', $settings['beacon_mail_port1'], __('Broadcast waiting callsigns to enabled MAPs with Broadcast selected.', 'anything-goes-bbs')); ?>
                    <?php self::render_number_row('Send Mail For Beacons every (minutes)', 'beacon_mail_interval', $settings['beacon_mail_interval'], 0, 1440, __('Use 0 to disable beacon-mail generation.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Don’t Hold Messages From New Users', 'dont_hold_new_user_messages', $settings['dont_hold_new_user_messages'], __('Store the new-user message hold policy.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Set Don’t add WINLINK.ORG flag on new users', 'dont_add_winlink_flag_on_new_users', $settings['dont_add_winlink_flag_on_new_users'], __('Store the default Winlink flag policy for new users.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Don’t Request Name', 'dont_request_name', $settings['dont_request_name'], __('Store the user onboarding prompt setting.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Don’t Request Home BBS', 'dont_request_home_bbs', $settings['dont_request_home_bbs'], __('Store the user onboarding prompt setting.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Don’t Check From Call', 'dont_check_from_call', $settings['dont_check_from_call'], __('Store the sender callsign check policy.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Allow users to kill T messages', 'allow_kill_t_messages', $settings['allow_kill_t_messages'], __('Store the NTS/traffic message deletion policy.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Forward Messages to BBS CALL', 'forward_messages_to_bbs_call', $settings['forward_messages_to_bbs_call'], __('Store the BBS-address forwarding policy.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Don’t allow unknown users', 'dont_allow_unknown_users', $settings['dont_allow_unknown_users'], __('Store the unknown-user policy.', 'anything-goes-bbs')); ?>
                    <?php self::render_checkbox_row('Enable Event Reporting', 'enable_event_reporting', $settings['enable_event_reporting'], __('Store the BBS event reporting setting.', 'anything-goes-bbs')); ?>
                </tbody></table>
                <?php submit_button(__('Save general Packet Mail settings', 'anything-goes-bbs')); ?>
            </form>

            <?php CM_FIDO_NNTP_Settings::render(); ?>
            <?php CM_FIDO_Winlink::renderSettings(); ?>
            <?php CM_FIDO_ISP_Settings::render(); ?>
        </div>
        <?php
    }

    /** Render port cards with one save form per port. */
    public static function render_ports_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Packet Ports.', 'anything-goes-bbs'));
        }
        if (!self::is_enabled()) {
            wp_die(esc_html__('Enable Amateur Radio Packet Mail on the Anything Goes BBS settings page to open these settings.', 'anything-goes-bbs'));
        }
        $settings = array_replace_recursive(self::defaults(), (array) get_option(self::OPTION_NAME, []));
        $port = $settings['port1'];
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Packet Ports', 'anything-goes-bbs'); ?></h1>
            <?php settings_errors(); ?>
            <details id="bbs-port-1" class="postbox">
                <summary id="bbs-port-1" class="inside"><?php echo esc_html__('Port 1: AX/IP/UDP Link', 'anything-goes-bbs'); ?></summary>
                <form class="inside" action="options.php" method="post">
                    <?php settings_fields(self::OPTION_GROUP); ?>
                    <input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[settings_section]'); ?>" value="port1" />
                    <table class="form-table" role="presentation"><tbody>
                        <tr><th scope="row"><?php echo esc_html__('PORTNUM', 'anything-goes-bbs'); ?></th><td><code>1</code><input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[port1][portnum]'); ?>" value="1" /></td></tr>
                        <?php self::render_port_text_row('ID', 'port_id', $port['port_id'], 80); ?>
                        <?php self::render_port_text_row('TYPE', 'type', $port['type'], 40); ?>
                        <?php self::render_port_text_row('DLLNAME', 'dllname', $port['dllname'], 80); ?>
                    </tbody></table>
                    <details><summary>Advanced link timing and frame limits</summary><table class="form-table" role="presentation"><tbody>
                        <?php self::render_port_text_row('QUALITY', 'quality', $port['quality'], 16); ?>
                        <?php self::render_port_rows('MINQUAL', 'minqual', $port['minqual'], __('This directive appears more than once in the reference block.', 'anything-goes-bbs')); ?>
                        <?php self::render_port_text_row('MAXFRAME', 'maxframe', $port['maxframe'], 16); ?>
                        <?php self::render_port_text_row('FRACK', 'frack', $port['frack'], 16, __('SABM retry timeout in milliseconds. Defaults to 5000 ms when blank.', 'anything-goes-bbs')); ?>
                        <?php self::render_port_text_row('PACLEN', 'paclen', $port['paclen'], 16); ?>
                        <?php self::render_port_text_row('RESPTIME', 'resptime', $port['resptime'], 16); ?>
                        <?php self::render_port_text_row('RETRIES', 'retries', $port['retries'], 16, __('Maximum SABM retransmissions in one attempt cycle. Defaults to 5 when blank.', 'anything-goes-bbs')); ?>
                    </tbody></table></details>
                    <table class="form-table" role="presentation"><tbody>
                        <?php self::render_checkbox_row('Allow terminal AX/IP restart', 'allow_terminal_restart', $port['allow_terminal_restart'], __('Allow an authorized sysop to use RESTART AXIP. Requires the systemd self-restart settings. Defaults off.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('Retry interrupted outbound BIDs on restart', 'retry_outbound_on_restart', $port['retry_outbound_on_restart'], __('On AX/IP startup, return interrupted outbound attempts without a recorded remote outcome to forwarding. The next poll offers the original BID. Leave disabled if a partner cannot reject a repeated BID reliably.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('Automatic link initiation', 'auto_connect', $port['auto_connect'], __('Initiate an AX.25 link to enabled UDP, Raw IP, and ready TCP MAP peers and reconnect after a link closes.', 'anything-goes-bbs'), 'port1'); ?>
                    </tbody></table>
                    <details><summary>Advanced NET/ROM pacing and retries</summary><table class="form-table" role="presentation"><tbody>
                        <?php self::render_port_number_row('NODES fragment interval (seconds)', 'nodes_gap', (int) ($port['nodes_gap'] ?? 5), 1, 60, __('Seconds between fragments for each AX/IP partner with independent pacing enabled. Default 5. Changes apply on worker restart.', 'anything-goes-bbs')); ?>
                        <?php self::render_port_number_row('NODES minimum advertised quality', 'nodes_min_quality', (int) ($port['nodes_min_quality'] ?? 85), 85, 255, __('Default 85. Higher values restrict outgoing advertisements without changing local routing.', 'anything-goes-bbs')); ?>
                        <?php self::render_port_number_row('NODES minimum remaining lifetime (seconds)', 'nodes_min_lifetime', (int) ($port['nodes_min_lifetime'] ?? 0), 0, 4499, __('Skip learned routes closer to expiration when preparing the table. Default 0 includes all unexpired routes. Manual routes do not age.', 'anything-goes-bbs')); ?>
                        <?php self::render_port_number_row('Link retry delay (seconds)', 'reconnect_delay', (int) $port['reconnect_delay'], 10, 86400, __('After FRACK retries are exhausted or a link closes, wait this long before starting a new SABM attempt cycle. FRACK sets the interval within a cycle; RETRIES sets its retry count.', 'anything-goes-bbs')); ?>
                    </tbody></table></details>
                    <table class="form-table" role="presentation"><tbody>
                        <?php self::render_port_text_row('UNPROTO', 'unproto', $port['unproto'], 64); ?>
                        <?php self::render_port_text_row('BCALL', 'bcall', $port['bcall'], 16); ?>
                        <?php self::render_checkbox_row('CONFIG block', 'config_enabled', $port['config_enabled'], __('Include the driver configuration block.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_udp_ports($port['udp_ports']); ?>
                        <?php self::render_checkbox_row('MHEARD', 'mheard', $port['mheard'], __('Enable the AX/IP port heard list.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('AUTOADDMAP', 'auto_add_map', $port['auto_add_map'], __('Learn temporary MAPs from unconfigured UDP or Raw IP stations and include them in outgoing NODES broadcasts. Leave off unless you want dynamic peers.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('AUTOADDQUIET', 'auto_add_quiet', $port['auto_add_quiet'], __('Learn temporary MAPs without sending them NODES broadcasts. Takes precedence if both auto-add options are checked.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('DONTCHECKSOURCECALL', 'dont_check_source_call', $port['dont_check_source_call'], __('Accept unconfigured UDP or Raw IP stations without learning a MAP. Overrides both auto-add options. Interactive access still requires login.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('ALLOWINP3', 'allow_inp3', $port['allow_inp3'], __('Accept INP3 RTT requests from connected peers. Defaults off.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('ENABLEINP3', 'enable_inp3', $port['enable_inp3'], __('Send periodic INP3 RTT probes to connected peers. Also accepts and replies to their requests. Defaults off.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('Enable NET/ROM transit', 'netrom_transit', $port['netrom_transit'], __('Switch NET/ROM packets between configured MAP peers that allow transit. Defaults off.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_checkbox_row('Prefer INP3 routes', 'prefer_inp3_routes', $port['prefer_inp3_routes'], __('Enable INP3 route exchange and prefer fresh measured routes among transit peers. Enable ENABLEINP3 for periodic RTT measurement. Defaults off.', 'anything-goes-bbs'), 'port1'); ?>
                        <?php self::render_port_rows('BROADCAST', 'broadcasts', $port['broadcasts'], __('Callsigns listed here receive AX/IP broadcasts.', 'anything-goes-bbs'), true); ?>
                    </tbody></table>

                    <h3><?php echo esc_html__('MAP entries', 'anything-goes-bbs'); ?></h3>
                    <p><?php echo esc_html__('Each entry can be disabled without removing its saved values. BPQAXIP accepts a callsign and IP address or host, with optional UDP or TCP transport, port, KEEPALIVE, and B broadcast flag. NET/ROM crosslink sends one standards-format L3RTT I-frame after the AX.25 link connects; enable it only for peers that should become NET/ROM neighbours. It does not enable periodic INP3 probes. New entries start enabled with B checked and crosslink off.', 'anything-goes-bbs'); ?></p>
                    <?php self::render_maps($port['maps']); ?>
                    <?php submit_button(__('Save Port 1', 'anything-goes-bbs')); ?>
                </form>
            </details>

            <?php self::render_port2_card($settings['port2']); ?>
            <?php CM_FIDO_KISS_Port_Settings::render(); ?>
        </div>
        <?php
    }

    private static function render_port2_card(array $port): void
    {
        ?>
        <details id="bbs-port-2" class="postbox">
            <summary id="bbs-port-2" class="inside"><?php echo esc_html__('Port 2: Telnet Server', 'anything-goes-bbs'); ?></summary>
            <form class="inside" action="options.php" method="post">
                <?php settings_fields(self::OPTION_GROUP); ?>
                <input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[settings_section]'); ?>" value="port2" />
                <p><?php echo esc_html__('Configure Port 2 listener ports and CMS here. Use Terminal Settings for login and session options.', 'anything-goes-bbs'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <tr><th scope="row"><?php echo esc_html__('PORTNUM', 'anything-goes-bbs'); ?></th><td><code>2</code></td></tr>
                    <?php self::render_port_text_row('ID', 'port_id', $port['port_id'], 80, '', 'port2'); ?>
                    <tr><th scope="row"><?php echo esc_html__('DRIVER', 'anything-goes-bbs'); ?></th><td><code>TELNET</code></td></tr>
                    <?php self::render_checkbox_row('CMS', 'cms', $port['cms'], __('Save the gateway preference for future Winlink CMS support.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_port_text_row('CMSCALL', 'cmscall', $port['cmscall'], 9, __('Secure CMS gateway callsign. Leave blank to use NODECALL.', 'anything-goes-bbs'), 'port2'); ?>
                    <tr>
                        <th scope="row"><label for="cm-fido-port2-cmspass"><?php echo esc_html__('CMSPASS', 'anything-goes-bbs'); ?></label></th>
                        <td>
                            <input class="regular-text" id="cm-fido-port2-cmspass" name="<?php echo esc_attr(self::OPTION_NAME . '[port2][cmspass]'); ?>" type="password" maxlength="255" autocomplete="new-password" />
                            <p class="description"><?php echo esc_html($port['cmspass'] !== ''
                                ? __('A password is saved in plain text. Leave this field empty to keep it.', 'anything-goes-bbs')
                                : __('No password is saved. A new password is stored in plain text.', 'anything-goes-bbs')); ?></p>
                            <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_NAME . '[port2][clear_cmspass]'); ?>" value="1" /> <?php echo esc_html__('Clear the saved CMS password', 'anything-goes-bbs'); ?></label>
                        </td>
                    </tr>
                    <?php self::render_port_number_row('SSHPRT', 'sshprt', $port['sshprt'], 1, 65535, __('Port for SSH access. Run the server setup command after changing this value.', 'anything-goes-bbs'), 'port2'); ?>
                    <tr><th scope="row"><?php echo esc_html__('SSH bridge', 'anything-goes-bbs'); ?></th><td><?php
                        echo esc_html(@filetype('/run/cm-fido-terminal/terminal.sock') === 'socket'
                            ? __('Local bridge socket available.', 'anything-goes-bbs')
                            : __('Local bridge socket unavailable. See the server setup instructions.', 'anything-goes-bbs'));
                    ?></td></tr>
                    <?php self::render_port_number_row('TCPPORT', 'tcpport', $port['tcpport'], 1, 65535, __('Port for Telnet access.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_port_number_row('FBBPORT', 'fbbport', $port['fbbport'], 0, 65535, __('Optional TCP port for BPQTermTCP access and Port 1 frame monitoring. Use 0 to disable it.', 'anything-goes-bbs'), 'port2'); ?>
                </tbody></table>
                <?php submit_button(__('Save Port 2', 'anything-goes-bbs')); ?>
            </form>
        </details>
        <?php
    }

    public static function render_terminal_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $stored = get_option(self::OPTION_NAME, []);
        $port = array_replace_recursive(self::defaults()['port2'], (array) ($stored['port2'] ?? []));
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Terminal Settings', 'anything-goes-bbs'); ?></h1>
            <?php settings_errors(); ?>
            <form action="options.php" method="post" enctype="multipart/form-data">
                <?php settings_fields(self::OPTION_GROUP); ?>
                <input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[settings_section]'); ?>" value="terminal" />
                <p><?php esc_html_e('The running worker checks for saved changes about every 10 seconds. Reconnect to see presentation changes. Listener ports are configured in Packet Ports.', 'anything-goes-bbs'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <?php self::render_checkbox_row('LOGGING', 'logging', $port['logging'], __('Log terminal session events.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_checkbox_row('MHEARD', 'mheard', $port['mheard'], __('Track authenticated Telnet, SSH, and BPQTermTCP callsigns for the Port 2 heard list.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_port_number_row('MAXSESSIONS', 'maxsessions', $port['maxsessions'], 1, 26, __('Maximum simultaneous Telnet, SSH, and BPQTermTCP sessions combined.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_checkbox_row('Web Terminal', 'web_terminal', $port['web_terminal'], __('Enable the signed-in browser terminal. Requires an HTTPS proxy route to the local worker.', 'anything-goes-bbs'), 'port2'); ?>
                    <?php self::render_checkbox_row('CloseOnDisconnect', 'close_on_disconnect', $port['close_on_disconnect'], __('Close the terminal session when the connected node disconnects.', 'anything-goes-bbs'), 'port2'); ?>
                </tbody></table>
                <?php self::render_terminal_colors((array) $port['terminal_colors']); ?>
                <?php self::render_ansi_login((array) $port['ansi_login']); ?>
                <?php submit_button(__('Save Terminal Settings', 'anything-goes-bbs')); ?>
            </form>
            <section id="bbs-registration"><?php CM_FIDO_Terminal_Callers::renderSettings(); ?></section>
        </div>
        <?php
    }

    private static function render_terminal_colors(array $saved): void
    {
        $colors = CM_FIDO_Terminal_Colors::normalize($saved);
        $choices = CM_FIDO_Terminal_Colors::choices();
        ?>
        <h3><?php esc_html_e('ANSI menu colors', 'anything-goes-bbs'); ?></h3>
        <table class="form-table" role="presentation"><tbody>
            <?php foreach ([
                'menu' => __('Menu text', 'anything-goes-bbs'),
                'highlight' => __('Selected item', 'anything-goes-bbs'),
                'information' => __('Information and headings', 'anything-goes-bbs'),
                'navigation' => __('Navigation and footer', 'anything-goes-bbs'),
            ] as $role => $label) : ?>
                <tr><th scope="row"><label for="cm-fido-ansi-<?php echo esc_attr($role); ?>"><?php echo esc_html($label); ?></label></th><td>
                    <select id="cm-fido-ansi-<?php echo esc_attr($role); ?>" name="<?php echo esc_attr(self::OPTION_NAME . '[port2][terminal_colors][' . $role . ']'); ?>">
                        <?php foreach ($choices as $value => $choice) : ?>
                            <option value="<?php echo esc_attr((string) $value); ?>" <?php selected($colors[$role], $value); ?>><?php echo esc_html($choice); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
    }

    private static function render_ansi_login(array $saved): void
    {
        $name = self::OPTION_NAME . '[port2][ansi_login]';
        $positions = CM_FIDO_Telnet_Login_Screen::positions((array) ($saved['positions'] ?? [])) ?? CM_FIDO_Telnet_Login_Screen::positions([]);
        ?>
        <h3><?php esc_html_e('ANSI login screen', 'anything-goes-bbs'); ?></h3>
        <p><label><input type="checkbox" name="<?php echo esc_attr($name . '[enabled]'); ?>" value="1" <?php checked(!empty($saved['enabled'])); ?> />
            <?php esc_html_e('Show the built-in or uploaded ANSI login screen to compatible Telnet callers', 'anything-goes-bbs'); ?></label></p>
        <p><label><?php esc_html_e('CP437 ANSI artwork', 'anything-goes-bbs'); ?>
            <input type="file" name="cm_fido_ansi_login_art" accept=".ans,.ansi" /></label>
            <?php if (!empty($saved['artwork'])) : ?>
                <label><input type="checkbox" name="<?php echo esc_attr($name . '[remove]'); ?>" value="1" />
                    <?php esc_html_e('Remove saved artwork and restore bundled login', 'anything-goes-bbs'); ?></label>
            <?php endif; ?>
        </p>
        <p class="description"><?php esc_html_e('With no upload, the bundled 80×25 theme and default prompt positions are used. For uploaded artwork leave space to the right of the prompts. The NEW hint needs its own row. Login and Password may share a row.', 'anything-goes-bbs'); ?></p>
        <table class="form-table" role="presentation"><tbody>
            <?php foreach (CM_FIDO_Telnet_Login_Screen::POSITIONS as $key => $bounds) : ?>
                <tr><th scope="row"><?php echo esc_html(['login' => __('Login', 'anything-goes-bbs'), 'password' => __('Password', 'anything-goes-bbs'), 'new' => __('NEW hint', 'anything-goes-bbs')][$key]); ?></th><td>
                    <?php foreach (['row' => CM_FIDO_Telnet_Login_Screen::ROWS, 'column' => $bounds['last_column']] as $axis => $max) : ?>
                        <label><?php echo esc_html($axis === 'row' ? __('Row', 'anything-goes-bbs') : __('Column', 'anything-goes-bbs')); ?>
                            <input class="small-text" type="number" min="1" max="<?php echo esc_attr((string) $max); ?>"
                                name="<?php echo esc_attr($name . '[positions][' . $key . '][' . $axis . ']'); ?>"
                                value="<?php echo esc_attr((string) $positions[$key][$axis]); ?>" />
                        </label>
                    <?php endforeach; ?>
                </td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
    }

    private static function render_text_row(string $label, string $key, string $value, int $max, string $description): void
    {
        $name = self::OPTION_NAME . '[' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-packet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-packet-%1$s" class="regular-text" name="%2$s" type="text" maxlength="%3$d" value="%4$s" />', esc_attr($key), esc_attr($name), (int) $max, esc_attr($value));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_port_text_row(string $label, string $key, string $value, int $max, string $description = '', string $port = 'port1'): void
    {
        $name = self::OPTION_NAME . '[' . $port . '][' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-' . esc_attr($port) . '-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-%5$s-%1$s" class="regular-text" name="%2$s" type="text" maxlength="%3$d" value="%4$s" />', esc_attr($key), esc_attr($name), (int) $max, esc_attr($value), esc_attr($port));
        if ($description !== '') {
            echo '<p class="description">' . esc_html($description) . '</p>';
        }
        echo '</td></tr>';
    }

    private static function render_port_number_row(string $label, string $key, int $value, int $min, int $max, string $description, string $port = 'port1'): void
    {
        $name = self::OPTION_NAME . '[' . $port . '][' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-' . esc_attr($port) . '-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-%6$s-%1$s" class="small-text" name="%2$s" type="number" min="%3$d" max="%4$d" value="%5$d" />', esc_attr($key), esc_attr($name), (int) $min, (int) $max, (int) $value, esc_attr($port));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_checkbox_row(string $label, string $key, $value, string $description, string $port = ''): void
    {
        $base = self::OPTION_NAME . ($port === '' ? '[' : '[' . $port . '][');
        $name = $base . $key . ']';
        $id = 'cm-fido-packet-' . sanitize_html_class($key);
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label>';
        printf('<input id="%1$s" name="%2$s" type="checkbox" value="1"%3$s /> ', esc_attr($id), esc_attr($name), checked(!empty($value), true, false));
        echo esc_html($description) . '</label></td></tr>';
    }

    private static function render_number_row(string $label, string $key, $value, int $min, int $max, string $description): void
    {
        $name = self::OPTION_NAME . '[' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-packet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-packet-%1$s" class="small-text" name="%2$s" type="number" min="%3$d" max="%4$d" value="%5$s" />', esc_attr($key), esc_attr($name), (int) $min, (int) $max, esc_attr((string) $value));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_textarea_row(string $label, string $key, string $value, int $rows, string $description): void
    {
        $name = self::OPTION_NAME . '[' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-packet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<textarea id="cm-fido-packet-%1$s" class="large-text code" rows="%2$d" name="%3$s">%4$s</textarea>', esc_attr($key), (int) $rows, esc_attr($name), esc_textarea($value));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_port_rows(string $label, string $key, array $rows, string $description, bool $uppercase = false): void
    {
        $base = self::OPTION_NAME . '[port1][' . $key . ']';
        $target = 'cm-fido-list-' . sanitize_html_class($key);
        $template = $target . '-template';
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>';
        echo '<table class="widefat striped" style="max-width:700px"><tbody id="' . esc_attr($target) . '" data-next-index="' . count($rows) . '">';
        foreach ($rows as $index => $value) {
            self::render_simple_row($base . '[' . $index . ']', $value, $uppercase);
        }
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add row', 'anything-goes-bbs') . '</button></p>';
        echo '<p class="description">' . esc_html($description) . '</p>';
        echo '<template id="' . esc_attr($template) . '">';
        self::render_simple_row($base . '[__INDEX__]', '', $uppercase);
        echo '</template></td></tr>';
    }

    private static function render_simple_row(string $name, string $value, bool $uppercase = false): void
    {
        echo '<tr><td><input class="regular-text" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($uppercase ? ' style="text-transform:uppercase"' : '') . ' /></td><td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'anything-goes-bbs') . '</button></td></tr>';
    }

    private static function render_udp_ports(array $rows): void
    {
        $base = self::OPTION_NAME . '[port1][udp_ports]';
        $target = 'cm-fido-list-udp-ports';
        $template = $target . '-template';
        echo '<tr><th scope="row">UDP</th><td><table class="widefat striped" style="max-width:700px"><tbody id="' . esc_attr($target) . '" data-next-index="' . count($rows) . '">';
        foreach ($rows as $index => $row) {
            self::render_udp_row($base . '[' . $index . ']', $row);
        }
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add UDP listener', 'anything-goes-bbs') . '</button></p>';
        echo '<p class="description">' . esc_html__('Listening UDP port(s) for the BPQAXIP driver. IPv6 is optional.', 'anything-goes-bbs') . '</p><template id="' . esc_attr($template) . '">';
        self::render_udp_row($base . '[__INDEX__]', ['port' => '', 'ipv6' => 0]);
        echo '</template></td></tr>';
    }

    private static function render_udp_row(string $base, array $row): void
    {
        echo '<tr><td><label>' . esc_html__('Port', 'anything-goes-bbs') . ' <input class="small-text" type="number" min="1" max="65535" name="' . esc_attr($base . '[port]') . '" value="' . esc_attr((string) ($row['port'] ?? '')) . '" /></label> ';
        echo '<label><input type="checkbox" name="' . esc_attr($base . '[ipv6]') . '" value="1"' . checked(!empty($row['ipv6']), true, false) . ' /> ' . esc_html__('IPv6', 'anything-goes-bbs') . '</label></td><td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'anything-goes-bbs') . '</button></td></tr>';
    }

    private static function render_maps(array $maps): void
    {
        // Stable sort with the original form indices so edits still target the same MAP.
        uasort($maps, static fn($a, $b) => !empty($b['enabled']) <=> !empty($a['enabled']));
        $target = 'cm-fido-map-rows';
        $template = 'cm-fido-map-template';
        echo '<table class="widefat striped" style="max-width:1200px"><thead><tr>';
        foreach (['Enabled', 'Callsign', 'IP / domain', 'Port', 'Protocol', 'SOURCEPORT', 'NOUPDATE', 'KEEPALIVE', 'B flag', 'NET/ROM crosslink', 'Maintain link', 'Allow transit', 'Diagnostics', ''] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody id="' . esc_attr($target) . '" data-next-index="' . count($maps) . '">';
        foreach ($maps as $index => $map) {
            self::render_map_row((string) $index, is_array($map) ? $map : []);
        }
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add MAP entry', 'anything-goes-bbs') . '</button></p>';
        echo '<p class="description">' . esc_html__('SOURCEPORT selects an existing local UDP listener for outgoing frames. NOUPDATE keeps received frames from changing the configured destination. DNS refresh still applies. Maintain link opts this peer into independent reconnect and idle validation when automatic link initiation is enabled. Validation starts after 60 seconds without link traffic; reconnect is attempted after at most 30 seconds or the shorter configured Link retry delay when the peer is available and not reserved. Restart the AX/IP worker after saving.', 'anything-goes-bbs') . '</p>';
        echo '<template id="' . esc_attr($template) . '">';
        self::render_map_row('__INDEX__', ['enabled' => 1, 'callsign' => '', 'address' => '', 'port' => '', 'protocol' => '', 'keepalive' => '', 'broadcast' => 1, 'netrom_crosslink' => 0]);
        echo '</template>';

    }

    private static function render_map_row(string $index, array $map): void
    {
        $base = self::OPTION_NAME . '[port1][maps][' . $index . ']';
        $protocol = (string) ($map['protocol'] ?? '');
        echo '<tr><td><label><input type="checkbox" name="' . esc_attr($base . '[enabled]') . '" value="1"' . checked(!empty($map['enabled']), true, false) . ' /> ' . esc_html__('Enabled', 'anything-goes-bbs') . '</label></td>';
        echo '<td><input class="small-text" style="width:12ch" type="text" maxlength="16" name="' . esc_attr($base . '[callsign]') . '" value="' . esc_attr((string) ($map['callsign'] ?? '')) . '" /></td>';
        echo '<td><input class="regular-text" type="text" maxlength="253" name="' . esc_attr($base . '[address]') . '" value="' . esc_attr((string) ($map['address'] ?? '')) . '" /></td>';
        echo '<td><input class="small-text" type="number" min="1" max="65535" name="' . esc_attr($base . '[port]') . '" value="' . esc_attr((string) ($map['port'] ?? '')) . '" /></td>';
        echo '<td><select name="' . esc_attr($base . '[protocol]') . '">';
        foreach (['' => __('Raw IP', 'anything-goes-bbs'), 'UDP' => 'UDP', 'TCP-Master' => 'TCP-Master', 'TCP-Slave' => 'TCP-Slave'] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($protocol, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></td>';
        echo '<td><input class="small-text" type="number" min="1" max="65535" aria-label="' . esc_attr__('SOURCEPORT', 'anything-goes-bbs') . '" name="' . esc_attr($base . '[source_port]') . '" value="' . esc_attr((string) ($map['source_port'] ?? '')) . '" /></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[no_update]') . '" value="1"' . checked(!empty($map['no_update']), true, false) . ' /> ' . esc_html__('Enable', 'anything-goes-bbs') . '</label></td>';
        echo '<td><input class="small-text" type="number" min="1" max="86400" name="' . esc_attr($base . '[keepalive]') . '" value="' . esc_attr((string) ($map['keepalive'] ?? '')) . '" /></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[broadcast]') . '" value="1"' . checked(!empty($map['broadcast']), true, false) . ' /> B</label></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[netrom_crosslink]') . '" value="1"' . checked(!empty($map['netrom_crosslink']), true, false) . ' /> ' . esc_html__('Enable', 'anything-goes-bbs') . '</label></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[persistent_link]') . '" value="1"' . checked(!empty($map['persistent_link']), true, false) . ' /> ' . esc_html__('Enable', 'anything-goes-bbs') . '</label></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[allow_transit]') . '" value="1"' . checked(!empty($map['allow_transit']), true, false) . ' /> ' . esc_html__('Enable', 'anything-goes-bbs') . '</label></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[diagnostics]') . '" value="1"' . checked(!empty($map['diagnostics']), true, false) . ' /> ' . esc_html__('Enable diagnostics', 'anything-goes-bbs') . '</label></td>';
        echo '<td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'anything-goes-bbs') . '</button></td></tr>';
    }
}
