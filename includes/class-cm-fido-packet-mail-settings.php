<?php
/**
 * Administrator settings for optional amateur-radio packet mail.
 *
 * @package CM_FIDO
 */

defined('ABSPATH') || exit;

/**
 * Stores the first packet-mail configuration page without changing BinkP.
 */
final class CM_FIDO_Packet_Mail_Settings
{
    const OPTION_NAME = 'cm_fido_packet_mail_config';
    const OPTION_GROUP = 'cm_fido_packet_mail_group';
    const PAGE_SLUG = 'cm-fido-packet-mail-settings';

    /** Attach WordPress hooks. */
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
        add_action('admin_init', [self::class, 'register_settings']);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'nodecall' => '',
            'locator' => '',
            'nodealias' => '',
            'mapcomment' => '',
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
            'streams' => 15,
            'send_system_msgs_to_sysop' => 1,
            'refuse_bulls' => 0,
            'enable_fbb_ui' => 1,
            'beacon_mail_interval' => 10,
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
                'unproto' => '',
                'bcall' => '',
                'config_enabled' => 1,
                'udp_ports' => [['port' => '', 'ipv6' => 0]],
                'mheard' => 0,
                'allow_inp3' => 0,
                'enable_inp3' => 0,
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
            'options-general.php',
            __('Packet Mail Settings', 'cm-fido'),
            __('Packet Mail', 'cm-fido'),
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render_page']
        );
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
            add_settings_error(self::OPTION_NAME, 'invalid_packet_mail_settings', __('Packet Mail settings were not saved because the submitted data was invalid.', 'cm-fido'));
            return $old;
        }

        $clean = $old;
        foreach (['nodecall' => 9, 'locator' => 40, 'nodealias' => 10, 'mapcomment' => 250] as $key => $max) {
            $clean[$key] = self::clean_text($input[$key] ?? '', $max);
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
            'enable_fbb_ui', 'dont_hold_new_user_messages',
            'dont_add_winlink_flag_on_new_users', 'dont_request_name',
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
                add_settings_error(self::OPTION_NAME, 'invalid_' . $key, sprintf(__('The value for %s is invalid; the previous value was kept.', 'cm-fido'), $key));
            } else {
                $clean[$key] = $value;
            }
        }

        $interval = self::bounded_integer($input['idinterval'] ?? null, 0, 1440);
        if ($interval === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_idinterval', __('IDINTERVAL must be between 0 and 1440 minutes; the previous value was kept.', 'cm-fido'));
        } else {
            $clean['idinterval'] = $interval;
        }

        $port_input = isset($input['port1']) && is_array($input['port1']) ? $input['port1'] : [];
        $port = $old['port1'];
        $port['portnum'] = 1;
        foreach (['port_id' => 80, 'type' => 40, 'dllname' => 80, 'quality' => 16, 'maxframe' => 16, 'frack' => 16, 'paclen' => 16, 'resptime' => 16, 'retries' => 16, 'unproto' => 64, 'bcall' => 16] as $key => $max) {
            $port[$key] = self::clean_text($port_input[$key] ?? '', $max);
        }
        $port['config_enabled'] = self::checkbox_value($port_input['config_enabled'] ?? null);
        $port['mheard'] = self::checkbox_value($port_input['mheard'] ?? null);
        $port['allow_inp3'] = self::checkbox_value($port_input['allow_inp3'] ?? null);
        $port['enable_inp3'] = self::checkbox_value($port_input['enable_inp3'] ?? null);
        $port['auto_connect'] = self::checkbox_value($port_input['auto_connect'] ?? null);
        $reconnect_delay = self::bounded_integer($port_input['reconnect_delay'] ?? null, 10, 86400);
        if ($reconnect_delay === null) {
            add_settings_error(self::OPTION_NAME, 'invalid_reconnect_delay', __('Link retry delay must be between 10 and 86400 seconds; the previous value was kept.', 'cm-fido'));
        } else {
            $port['reconnect_delay'] = $reconnect_delay;
        }
        $port['minqual'] = self::clean_text_rows($port_input['minqual'] ?? [], 16, 10);
        $port['broadcasts'] = self::clean_text_rows($port_input['broadcasts'] ?? [], 16, 100, true);
        $port['udp_ports'] = self::clean_udp_ports($port_input['udp_ports'] ?? []);
        $port['maps'] = self::clean_maps($port_input['maps'] ?? []);
        $clean['port1'] = $port;

        return $clean;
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
            $keepalive = self::bounded_integer($row['keepalive'] ?? null, 1, 86400);
            $clean[] = [
                'enabled' => self::checkbox_value($row['enabled'] ?? null),
                'callsign' => strtoupper(self::clean_text($row['callsign'] ?? '', 16)),
                'address' => self::clean_text($row['address'] ?? '', 253),
                'port' => $port === null ? '' : (string) $port,
                'protocol' => $protocol,
                'keepalive' => $keepalive === null ? '' : (string) $keepalive,
                'broadcast' => self::checkbox_value($row['broadcast'] ?? null),
                'netrom_crosslink' => self::checkbox_value($row['netrom_crosslink'] ?? null),
            ];
        }
        return $clean;
    }

    /** Render the administrator-only packet-mail page. */
    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Packet Mail settings.', 'cm-fido'));
        }
        if (!self::is_enabled()) {
            wp_die(esc_html__('Enable Amateur Radio Packet Mail on the Fido For WordPress settings page to open these settings.', 'cm-fido'));
        }
        $settings = array_replace_recursive(self::defaults(), (array) get_option(self::OPTION_NAME, []));
        $port = $settings['port1'];
        ?>
        <div class="wrap cm-fido-packet-mail-settings">
            <h1><?php echo esc_html__('Packet Mail Settings', 'cm-fido'); ?></h1>
            <p><?php echo esc_html__('These values are stored separately from BinkP settings. The UDP worker is managed as a separate system service and does not modify BinkP. It validates and queues frames, initiates and accepts modulo-8 links, reads NET/ROM route broadcasts, and can exchange INP3 link RTT messages when enabled.', 'cm-fido'); ?></p>
            <?php settings_errors(self::OPTION_NAME); ?>
            <form action="options.php" method="post">
                <?php settings_fields(self::OPTION_GROUP); ?>

                <h2><?php echo esc_html__('System identity and messages', 'cm-fido'); ?></h2>
                <table class="form-table" role="presentation"><tbody>
                    <?php self::render_text_row('NODECALL', 'nodecall', $settings['nodecall'], 32, __('Station callsign. BPQ requires this value.', 'cm-fido')); ?>
                    <?php self::render_text_row('LOCATOR', 'locator', $settings['locator'], 40, __('Maidenhead locator or latitude:longitude used for map reporting.', 'cm-fido')); ?>
                    <?php self::render_text_row('NODEALIAS', 'nodealias', $settings['nodealias'], 32, __('Node alias advertised with the station identity.', 'cm-fido')); ?>
                    <?php self::render_text_row('MAPCOMMENT', 'mapcomment', $settings['mapcomment'], 250, __('Additional node-map text.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('AUTOSAVE', 'autosave', $settings['autosave'], __('Save the node list automatically on exit.', 'cm-fido')); ?>
                    <?php self::render_number_row('IDINTERVAL', 'idinterval', $settings['idinterval'], 0, 1440, __('ID/beacon broadcast interval in minutes; 0 disables the interval.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('SAVEMH', 'savemh', $settings['savemh'], __('Load and save the MHeard list automatically.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('FULL_CTEXT', 'full_ctext', $settings['full_ctext'], __('Apply CTEXT on all connects when enabled.', 'cm-fido')); ?>
                    <?php self::render_textarea_row('CTEXT', 'ctext', $settings['ctext'], 4, __('Text shown to connecting stations.', 'cm-fido')); ?>
                    <?php self::render_textarea_row('IDMSG', 'idmsg', $settings['idmsg'], 4, __('Identification or beacon message text.', 'cm-fido')); ?>
                    <?php self::render_textarea_row('INFOMSG', 'infomsg', $settings['infomsg'], 5, __('Text returned by the node INFO command.', 'cm-fido')); ?>
                </tbody></table>

                <h2><?php echo esc_html__('BBS-wide settings', 'cm-fido'); ?></h2>
                <p><?php echo esc_html__('These settings apply to the BBS/mail service and are stored separately from Port 1. BBS CALL is derived from the base portion of NODECALL. SYSOP CALL is independent and may be different.', 'cm-fido'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <?php
                    $bbs_call = strtoupper(trim((string) $settings['nodecall']));
                    $bbs_call = preg_replace('/-[0-9]+$/', '', $bbs_call);
                    ?>
                    <tr><th scope="row"><?php echo esc_html__('BBS CALL', 'cm-fido'); ?></th><td><code><?php echo esc_html($bbs_call !== '' ? $bbs_call : __('Set NODECALL first', 'cm-fido')); ?></code><p class="description"><?php echo esc_html__('Derived from NODECALL with its trailing SSID removed.', 'cm-fido'); ?></p></td></tr>
                    <?php self::render_text_row('SYSOP CALL', 'sysop_call', $settings['sysop_call'], 32, __('Independent of NODECALL and BBS CALL.', 'cm-fido')); ?>
                    <?php self::render_text_row('H Route', 'h_route', $settings['h_route'], 128, __('Hierarchical route advertised or used by BBS mail.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Redirect messages to BBS CALL to SYSOP CALL', 'redirect_bbs_to_sysop', $settings['redirect_bbs_to_sysop'], __('Store this policy for BBS message handling.', 'cm-fido')); ?>
                    <?php self::render_number_row('BBS APPL No', 'bbs_appl_no', $settings['bbs_appl_no'], 1, 255, __('BBS application number.', 'cm-fido')); ?>
                    <?php self::render_number_row('Streams', 'streams', $settings['streams'], 1, 255, __('Maximum BBS streams.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Send System Msgs to SYSOP CALL', 'send_system_msgs_to_sysop', $settings['send_system_msgs_to_sysop'], __('Store system-message routing preference.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Refuse Bulls', 'refuse_bulls', $settings['refuse_bulls'], __('Store the BBS bulletin refusal setting.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Enable FBB UI System', 'enable_fbb_ui', $settings['enable_fbb_ui'], __('Enable the FBB user interface capability when supported by the BBS service.', 'cm-fido')); ?>
                    <?php self::render_number_row('Send Mail For Beacons every (minutes)', 'beacon_mail_interval', $settings['beacon_mail_interval'], 0, 1440, __('Use 0 to disable beacon-mail generation.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Don’t Hold Messages From New Users', 'dont_hold_new_user_messages', $settings['dont_hold_new_user_messages'], __('Store the new-user message hold policy.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Set Don’t add WINLINK.ORG flag on new users', 'dont_add_winlink_flag_on_new_users', $settings['dont_add_winlink_flag_on_new_users'], __('Store the default Winlink flag policy for new users.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Don’t Request Name', 'dont_request_name', $settings['dont_request_name'], __('Store the user onboarding prompt setting.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Don’t Request Home BBS', 'dont_request_home_bbs', $settings['dont_request_home_bbs'], __('Store the user onboarding prompt setting.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Don’t Check From Call', 'dont_check_from_call', $settings['dont_check_from_call'], __('Store the sender callsign check policy.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Allow users to kill T messages', 'allow_kill_t_messages', $settings['allow_kill_t_messages'], __('Store the NTS/traffic message deletion policy.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Forward Messages to BBS CALL', 'forward_messages_to_bbs_call', $settings['forward_messages_to_bbs_call'], __('Store the BBS-address forwarding policy.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Don’t allow unknown users', 'dont_allow_unknown_users', $settings['dont_allow_unknown_users'], __('Store the unknown-user policy.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Enable Event Reporting', 'enable_event_reporting', $settings['enable_event_reporting'], __('Store the BBS event reporting setting.', 'cm-fido')); ?>
                </tbody></table>
                <p><?php echo esc_html__('Port and digi configuration stays in the Port 1 section below. This page stores BBS options; settings for features not yet implemented do not activate those features.', 'cm-fido'); ?></p>

                <h2><?php echo esc_html__('Port 1: AX/IP/UDP Link', 'cm-fido'); ?></h2>
                <p><?php echo esc_html__('Port number is fixed at 1 for this initial page. The remaining directives from the supplied Port 1 block are visible below, including fields that may not be used.', 'cm-fido'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <tr><th scope="row"><?php echo esc_html__('PORTNUM', 'cm-fido'); ?></th><td><code>1</code><input type="hidden" name="<?php echo esc_attr(self::OPTION_NAME . '[port1][portnum]'); ?>" value="1" /></td></tr>
                    <?php self::render_port_text_row('ID', 'port_id', $port['port_id'], 80); ?>
                    <?php self::render_port_text_row('TYPE', 'type', $port['type'], 40); ?>
                    <?php self::render_port_text_row('DLLNAME', 'dllname', $port['dllname'], 80); ?>
                    <?php self::render_port_text_row('QUALITY', 'quality', $port['quality'], 16); ?>
                    <?php self::render_port_rows('MINQUAL', 'minqual', $port['minqual'], __('This directive appears more than once in the reference block.', 'cm-fido')); ?>
                    <?php self::render_port_text_row('MAXFRAME', 'maxframe', $port['maxframe'], 16); ?>
                    <?php self::render_port_text_row('FRACK', 'frack', $port['frack'], 16, __('SABM retry timeout in milliseconds. Defaults to 5000 ms when blank.', 'cm-fido')); ?>
                    <?php self::render_port_text_row('PACLEN', 'paclen', $port['paclen'], 16); ?>
                    <?php self::render_port_text_row('RESPTIME', 'resptime', $port['resptime'], 16); ?>
                    <?php self::render_port_text_row('RETRIES', 'retries', $port['retries'], 16, __('Maximum SABM retransmissions in one attempt cycle. Defaults to 5 when blank.', 'cm-fido')); ?>
                    <?php self::render_checkbox_row('Automatic link initiation', 'auto_connect', $port['auto_connect'], __('Initiate an AX.25 link to every enabled UDP MAP peer and reconnect after a link closes.', 'cm-fido'), true); ?>
                    <?php self::render_port_number_row('Link retry delay (seconds)', 'reconnect_delay', (int) $port['reconnect_delay'], 10, 86400, __('After FRACK retries are exhausted or a link closes, wait this long before starting a new SABM attempt cycle. FRACK sets the interval within a cycle; RETRIES sets its retry count.', 'cm-fido')); ?>
                    <?php self::render_port_text_row('UNPROTO', 'unproto', $port['unproto'], 64); ?>
                    <?php self::render_port_text_row('BCALL', 'bcall', $port['bcall'], 16); ?>
                    <?php self::render_checkbox_row('CONFIG block', 'config_enabled', $port['config_enabled'], __('Include the driver configuration block.', 'cm-fido'), true); ?>
                    <?php self::render_udp_ports($port['udp_ports']); ?>
                    <?php self::render_checkbox_row('MHEARD', 'mheard', $port['mheard'], __('Enable the AX/IP port heard list.', 'cm-fido'), true); ?>
                    <?php self::render_checkbox_row('ALLOWINP3', 'allow_inp3', $port['allow_inp3'], __('Accept INP3 RTT requests from connected peers. Defaults off.', 'cm-fido'), true); ?>
                    <?php self::render_checkbox_row('ENABLEINP3', 'enable_inp3', $port['enable_inp3'], __('Send periodic INP3 RTT probes to connected peers. Also accepts and replies to their requests. Defaults off.', 'cm-fido'), true); ?>
                    <?php self::render_port_rows('BROADCAST', 'broadcasts', $port['broadcasts'], __('Callsigns listed here receive AX/IP broadcasts.', 'cm-fido'), true); ?>
                </tbody></table>

                <h3><?php echo esc_html__('MAP entries', 'cm-fido'); ?></h3>
                <p><?php echo esc_html__('Each entry can be disabled without removing its saved values. BPQAXIP accepts a callsign and IP address or host, with optional UDP or TCP transport, port, KEEPALIVE, and B broadcast flag. NET/ROM crosslink sends one standards-format L3RTT I-frame after the AX.25 link connects; enable it only for peers that should become NET/ROM neighbours. It does not enable periodic INP3 probes. New entries start enabled with B checked and crosslink off.', 'cm-fido'); ?></p>
                <?php self::render_maps($port['maps']); ?>
                <?php submit_button(__('Save Packet Mail settings', 'cm-fido')); ?>
            </form>
        </div>
        <?php
    }

    private static function render_text_row(string $label, string $key, string $value, int $max, string $description): void
    {
        $name = self::OPTION_NAME . '[' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-packet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-packet-%1$s" class="regular-text" name="%2$s" type="text" maxlength="%3$d" value="%4$s" />', esc_attr($key), esc_attr($name), $max, esc_attr($value));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_port_text_row(string $label, string $key, string $value, int $max, string $description = ''): void
    {
        $name = self::OPTION_NAME . '[port1][' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-port1-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-port1-%1$s" class="regular-text" name="%2$s" type="text" maxlength="%3$d" value="%4$s" />', esc_attr($key), esc_attr($name), $max, esc_attr($value));
        if ($description !== '') {
            echo '<p class="description">' . esc_html($description) . '</p>';
        }
        echo '</td></tr>';
    }

    private static function render_port_number_row(string $label, string $key, int $value, int $min, int $max, string $description): void
    {
        $name = self::OPTION_NAME . '[port1][' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-port1-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<input id="cm-fido-port1-%1$s" class="small-text" name="%2$s" type="number" min="%3$d" max="%4$d" value="%5$d" />', esc_attr($key), esc_attr($name), $min, $max, $value);
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_checkbox_row(string $label, string $key, $value, string $description, bool $port = false): void
    {
        $base = self::OPTION_NAME . ($port ? '[port1][' : '[');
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
        printf('<input id="cm-fido-packet-%1$s" class="small-text" name="%2$s" type="number" min="%3$d" max="%4$d" value="%5$s" />', esc_attr($key), esc_attr($name), $min, $max, esc_attr((string) $value));
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function render_textarea_row(string $label, string $key, string $value, int $rows, string $description): void
    {
        $name = self::OPTION_NAME . '[' . $key . ']';
        echo '<tr><th scope="row"><label for="cm-fido-packet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        printf('<textarea id="cm-fido-packet-%1$s" class="large-text code" rows="%2$d" name="%3$s">%4$s</textarea>', esc_attr($key), $rows, esc_attr($name), esc_textarea($value));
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
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add row', 'cm-fido') . '</button></p>';
        echo '<p class="description">' . esc_html($description) . '</p>';
        echo '<template id="' . esc_attr($template) . '">';
        self::render_simple_row($base . '[__INDEX__]', '', $uppercase);
        echo '</template></td></tr>';
    }

    private static function render_simple_row(string $name, string $value, bool $uppercase = false): void
    {
        echo '<tr><td><input class="regular-text" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($uppercase ? ' style="text-transform:uppercase"' : '') . ' /></td><td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'cm-fido') . '</button></td></tr>';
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
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add UDP listener', 'cm-fido') . '</button></p>';
        echo '<p class="description">' . esc_html__('Listening UDP port(s) for the BPQAXIP driver. IPv6 is optional.', 'cm-fido') . '</p><template id="' . esc_attr($template) . '">';
        self::render_udp_row($base . '[__INDEX__]', ['port' => '', 'ipv6' => 0]);
        echo '</template></td></tr>';
    }

    private static function render_udp_row(string $base, array $row): void
    {
        echo '<tr><td><label>' . esc_html__('Port', 'cm-fido') . ' <input class="small-text" type="number" min="1" max="65535" name="' . esc_attr($base . '[port]') . '" value="' . esc_attr((string) ($row['port'] ?? '')) . '" /></label> ';
        echo '<label><input type="checkbox" name="' . esc_attr($base . '[ipv6]') . '" value="1"' . checked(!empty($row['ipv6']), true, false) . ' /> ' . esc_html__('IPv6', 'cm-fido') . '</label></td><td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'cm-fido') . '</button></td></tr>';
    }

    private static function render_maps(array $maps): void
    {
        $target = 'cm-fido-map-rows';
        $template = 'cm-fido-map-template';
        echo '<table class="widefat striped" style="max-width:1200px"><thead><tr>';
        foreach (['Enabled', 'Callsign', 'IP / domain', 'Port', 'Protocol', 'KEEPALIVE', 'B flag', 'NET/ROM crosslink', ''] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody id="' . esc_attr($target) . '" data-next-index="' . count($maps) . '">';
        foreach ($maps as $index => $map) {
            self::render_map_row((string) $index, is_array($map) ? $map : []);
        }
        echo '</tbody></table><p><button type="button" class="button" data-add-row="' . esc_attr($target) . '" data-template="' . esc_attr($template) . '">' . esc_html__('Add MAP entry', 'cm-fido') . '</button></p>';
        echo '<template id="' . esc_attr($template) . '">';
        self::render_map_row('__INDEX__', ['enabled' => 1, 'callsign' => '', 'address' => '', 'port' => '', 'protocol' => '', 'keepalive' => '', 'broadcast' => 1, 'netrom_crosslink' => 0]);
        echo '</template>';
        ?>
        <script>
        document.addEventListener('click', function (event) {
            const add = event.target.closest('[data-add-row]');
            if (add) {
                const body = document.getElementById(add.dataset.addRow);
                const template = document.getElementById(add.dataset.template);
                if (body && template) {
                    let index = parseInt(body.dataset.nextIndex || '0', 10);
                    while (body.querySelector('[name*="[' + index + ']"]')) index++;
                    body.dataset.nextIndex = String(index + 1);
                    body.insertAdjacentHTML('beforeend', template.innerHTML.split('__INDEX__').join(String(index)));
                }
                return;
            }
            const remove = event.target.closest('[data-remove-row]');
            if (remove) {
                const row = remove.closest('tr');
                if (row) row.remove();
            }
        });
        </script>
        <?php
    }

    private static function render_map_row(string $index, array $map): void
    {
        $base = self::OPTION_NAME . '[port1][maps][' . $index . ']';
        $protocol = (string) ($map['protocol'] ?? '');
        echo '<tr><td><label><input type="checkbox" name="' . esc_attr($base . '[enabled]') . '" value="1"' . checked(!empty($map['enabled']), true, false) . ' /> ' . esc_html__('Enabled', 'cm-fido') . '</label></td>';
        echo '<td><input class="small-text" style="width:12ch" type="text" maxlength="16" name="' . esc_attr($base . '[callsign]') . '" value="' . esc_attr((string) ($map['callsign'] ?? '')) . '" /></td>';
        echo '<td><input class="regular-text" type="text" maxlength="253" name="' . esc_attr($base . '[address]') . '" value="' . esc_attr((string) ($map['address'] ?? '')) . '" /></td>';
        echo '<td><input class="small-text" type="number" min="1" max="65535" name="' . esc_attr($base . '[port]') . '" value="' . esc_attr((string) ($map['port'] ?? '')) . '" /></td>';
        echo '<td><select name="' . esc_attr($base . '[protocol]') . '">';
        foreach (['' => __('Raw IP', 'cm-fido'), 'UDP' => 'UDP', 'TCP-Master' => 'TCP-Master', 'TCP-Slave' => 'TCP-Slave'] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($protocol, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></td>';
        echo '<td><input class="small-text" type="number" min="1" max="86400" name="' . esc_attr($base . '[keepalive]') . '" value="' . esc_attr((string) ($map['keepalive'] ?? '')) . '" /></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[broadcast]') . '" value="1"' . checked(!empty($map['broadcast']), true, false) . ' /> B</label></td>';
        echo '<td><label><input type="checkbox" name="' . esc_attr($base . '[netrom_crosslink]') . '" value="1"' . checked(!empty($map['netrom_crosslink']), true, false) . ' /> ' . esc_html__('Enable', 'cm-fido') . '</label></td>';
        echo '<td><button type="button" class="button-link-delete" data-remove-row>' . esc_html__('Remove', 'cm-fido') . '</button></td></tr>';
    }
}
