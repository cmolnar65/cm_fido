<?php
/**
 * Plugin Name: Anything Goes BBS
 * Plugin URI:  https://github.com/cmolnar65/cm_fido
 * Description: A WordPress BBS for FidoNet, amateur radio, message and file areas, chat, and doors.
 * Version:     0.6.1
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author:      Christopher Molnar
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: anything-goes-bbs
 */

defined('ABSPATH') || exit;

// A legacy copy shares these classes and the same storage. Refuse to load alongside it.
if (defined('CM_FIDO_FILE') || array_intersect(
    ['cm-fido/cm_fido.php', 'cm_fido/cm_fido.php'],
    array_merge(
        (array) get_option('active_plugins', []),
        is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : []
    )
)) {
    register_activation_hook(__FILE__, static function (): void {
        wp_die(esc_html__('Deactivate the old Fido Packet plugin before activating Anything Goes BBS. Your existing data will be reused.', 'anything-goes-bbs'));
    });
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Anything Goes BBS is waiting for the old Fido Packet plugin to be deactivated.', 'anything-goes-bbs')
                . '</p></div>';
        }
    });
    return;
}

define('CM_FIDO_VERSION', '0.6.1');
define('CM_FIDO_FILE', __FILE__);
define('CM_FIDO_DIR', plugin_dir_path(__FILE__));
define('CM_FIDO_URL', plugin_dir_url(__FILE__));

// Optional features enter through named hooks or their first direct use. Core routes and upgrades retain their registration order.
spl_autoload_register(static function (string $class): void {
    $file=strtolower(str_replace('_','-',$class));
    static $optional = [
        'cm-fido-help-registry','cm-fido-page-layout','cm-fido-nntp-settings','cm-fido-binkp-client',
        'cm-fido-radio-archive','cm-fido-radio-archive-admin','cm-fido-rf-history','cm-fido-door-settings',
        'cm-fido-menu-standard','cm-fido-web-games','cm-fido-web-terminal','cm-fido-qwk-codec','cm-fido-qwk-mail','cm-fido-tic','cm-fido-mailbox',
        'cm-fido-mail-workspace','cm-fido-mail-editor','cm-fido-terminal-guide','cm-fido-caller-settings',
        'cm-fido-caller-notices','cm-fido-first-login','cm-fido-js8-reachability','cm-fido-aprs-views',
        'cm-fido-fbb-recovery-admin','cm-fido-fbb-bulk-recovery-admin','cm-fido-axip-maintenance-admin','cm-fido-axip-maintenance','cm-fido-queue-schedule',
        'cm-fido-axip-bulk','cm-fido-axip-inventory','cm-fido-axip-partners','cm-fido-packet-heard',
        'cm-fido-retention-admin','cm-fido-radio-link-options',
    ];
    if (in_array($file,$optional,true)) require_once CM_FIDO_DIR.'includes/class-'.$file.'.php';
});

require_once CM_FIDO_DIR . 'includes/class-cm-fido-build.php';
CM_FIDO_Build::current();
add_filter('plugin_row_meta', [CM_FIDO_Build::class, 'pluginMeta'], 10, 2);
add_filter('style_loader_src', [CM_FIDO_Build::class, 'assetUrl']);
add_filter('script_loader_src', [CM_FIDO_Build::class, 'assetUrl']);

require_once CM_FIDO_DIR . 'includes/class-cm-fido-external-service-defaults.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-report-history.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-housekeeping.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-db-diagnostics.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-worker-resources.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-worker-update.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-worker-report.php';
add_filter('upgrader_install_package_result', [CM_FIDO_Worker_Update::class, 'capture'], PHP_INT_MAX, 2);
add_action('wp_loaded', [CM_FIDO_Worker_Update::class, 'notify'], PHP_INT_MAX);
add_action('wp_loaded', [CM_FIDO_Worker_Report::class, 'recordStartup'], PHP_INT_MAX);
add_action('admin_post_cm_fido_restart_workers', [CM_FIDO_Worker_Report::class, 'restart']);
require_once CM_FIDO_DIR . 'includes/class-cm-fido-bbs-url.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-browser-help.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-settings.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-mail-settings.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-mail-rules.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-bulletins.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-legacy-bulletins.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-nts.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-nts-operations.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-users.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-isp-mail.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-winlink.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-chat.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-aprs-tx-settings.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-aprs-messages.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-aprs-message-pages.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-aprs-gateway.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-aprs.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-js8-received.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-js8-psk-reporter.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-js8-queries.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-js8-mail.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-js8-bulletins.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-telnet-login-screen.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-terminal-screens.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-white-pages.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-bbs-directory.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-bbs-directory-web.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-packet-wp-outbound.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-bpq-import.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-terminal-callers.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-accounts.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-services.php';
require_once CM_FIDO_DIR . 'doors/signal-fleet/bootstrap.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-nodelist.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-ansi-web.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-messages.php';
require_once CM_FIDO_DIR . 'worker/class-cm-fido-fbb-recovery-db.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-echomail.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-qwk-state.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-qwk-web.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-qwknet.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-qwknet-exchange.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-file-hatch.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-files.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once CM_FIDO_DIR . 'worker/class-cm-fido-fbb-retire-receiver.php';
    require_once CM_FIDO_DIR . 'worker/class-cm-fido-packet-terminal-data.php';
    WP_CLI::add_command('cm-fido fbb-reverse-poll', [CM_FIDO_Packet_Sysop::class, 'cliReversePoll'], [
        'shortdesc' => 'Request one reverse-only NET/ROM poll on the Port 1 AX/IP worker.',
        'synopsis' => '<map-peer>',
    ]);
    WP_CLI::add_command('cm-fido fbb-retire-receiver', [CM_FIDO_FBB_Retire_Receiver::class, 'cli'], [
        'shortdesc' => 'Preview or retire an interrupted FBB receiver session while preserving its evidence.',
        'synopsis' => '<peer> <frame-id-or-prefix> [--spool=<path>] [--apply=<preview-token>] [--note=<note>]',
    ]);
    WP_CLI::add_command('cm-fido tic-stage', [CM_FIDO_TIC::class, 'cli'], [
        'shortdesc' => 'Stage a local file echo test object for review.',
        'synopsis' => '<path> --link=<name> --from=<AKA> --to=<AKA> --map=<TAG:area-id> [--wire=<filename>]',
    ]);
}
require_once CM_FIDO_DIR . 'includes/class-cm-fido-mail-policy.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-mailbox-ui.php';
require_once CM_FIDO_DIR . 'includes/class-cm-fido-new-mail.php';

register_activation_hook(CM_FIDO_FILE, static function (): void {
    if (!CM_FIDO_External_Service_Defaults::initialize()) {
        wp_die(esc_html__('Could not save the external-service default policy. Check the WordPress database and retry activation.', 'anything-goes-bbs'));
    }
    CM_FIDO_Packet_NTS_Operations::install();
    CM_FIDO_APRS::install();
    CM_FIDO_APRS::routes();
    CM_FIDO_Nodelist::activate();
    CM_FIDO_Messages::activate();
    if (!CM_FIDO_FBB_Recovery_DB::install()) {
        wp_die(esc_html__('Could not install the FBB recovery database table. Check the database and retry activation.', 'anything-goes-bbs'));
    }
    CM_FIDO_EchoMail::activate();
    CM_FIDO_Packet_Bulletins::activate();
    CM_FIDO_BBS_Directory::seedIfNeeded();
    CM_FIDO_Packet_Users::activate();
    CM_FIDO_Packet_White_Pages::install();
});
register_deactivation_hook(CM_FIDO_FILE, static function (): void {
    CM_FIDO_APRS::deactivate();
    CM_FIDO_Report_History::deactivate();
    CM_FIDO_Housekeeping::deactivate();
    wp_clear_scheduled_hook(CM_FIDO_JS8_PSK_Reporter::HOOK);
    wp_clear_scheduled_hook(CM_FIDO_QWKNet::POLL_HOOK);
    wp_clear_scheduled_hook('cm_fido_station_alert_digest');
    wp_clear_scheduled_hook(CM_FIDO_Worker_Resources::HOOK);
    CM_FIDO_Nodelist::deactivate();
    CM_FIDO_Messages::deactivate();
    CM_FIDO_EchoMail::deactivate();
    CM_FIDO_Packet_Chat::deactivate();
    CM_FIDO_Packet_Bulletins::deactivate();
    wp_clear_scheduled_hook(CM_FIDO_BBS_Directory::HOOK);
    CM_FIDO_Queue_Schedule::deactivate();
});

add_action('plugins_loaded', static function (): void {
    CM_FIDO_Queue_Schedule::init();
    add_action('cm_fido_axip_maintenance',[CM_FIDO_AXIP_Maintenance_Admin::class,'run']);
    add_action('wp_ajax_cm_fido_axip_maintenance',[CM_FIDO_AXIP_Maintenance_Admin::class,'request']);
    add_action('wp_ajax_cm_fido_axip_bulk',[CM_FIDO_AXIP_Bulk::class,'request']);
    add_action('admin_post_cm_fido_axip_control',[CM_FIDO_FBB_Recovery_Admin::class,'control']);
    add_action('admin_post_cm_fido_axip_summary',[CM_FIDO_FBB_Recovery_Admin::class,'download']);
    add_action('admin_post_cm_fido_axip_partners',[CM_FIDO_AXIP_Partners::class,'download']);
    add_action('admin_post_cm_fido_spool_move',[CM_FIDO_FBB_Recovery_Admin::class,'moveFrame']);
    add_action('admin_post_cm_fido_fbb_recovery_resolve',[CM_FIDO_FBB_Recovery_Admin::class,'resolve']);
    add_action('admin_post_cm_fido_fbb_bulk_recovery',[CM_FIDO_FBB_Bulk_Recovery_Admin::class,'request']);
    add_action('admin_post_cm_fido_fbb_bid_resolve',[CM_FIDO_FBB_Recovery_Admin::class,'resolveBid']);
    // Attach recovery tools after the Anything Goes BBS parent menu.
    add_action('admin_menu',[CM_FIDO_FBB_Recovery_Admin::class,'menu'],20);
    if (!CM_FIDO_FBB_Recovery_DB::install()) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('manage_options')) {
                echo '<div class="notice notice-error"><p>' . esc_html__('Anything Goes BBS could not prepare the FBB recovery database. FBB crash recovery and operator resolution are unavailable.', 'anything-goes-bbs') . '</p></div>';
            }
        });
    }
}, 5);

add_action('plugins_loaded', static function (): void {
    // Do not create schema markers on a fresh site until its policy is durable.
    if (!CM_FIDO_External_Service_Defaults::initialize()) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('manage_options')) {
                echo '<div class="notice notice-error"><p>'
                    . esc_html__('Anything Goes BBS could not save its external-service default policy. Check the WordPress database and retry.', 'anything-goes-bbs')
                    . '</p></div>';
            }
        });
        return;
    }
    CM_FIDO_Menu_Standard::upgrade();
    add_action('admin_post_cm_fido_echo_zones', [CM_FIDO_Menu_Standard::class, 'saveZones']);
    CM_FIDO_Report_History::init();
    CM_FIDO_Housekeeping::init();
    CM_FIDO_DB_Diagnostics::init();
    CM_FIDO_Worker_Resources::init();
    if (is_admin()) CM_FIDO_Retention_Admin::init();
    CM_FIDO_Settings::init();
    require_once __DIR__ . '/includes/class-cm-fido-station-alerts.php';
    CM_FIDO_Station_Alerts::init();
    if (is_admin()) {
        require_once __DIR__ . "/includes/class-cm-fido-admin-navigation.php";
        CM_FIDO_Admin_Navigation::init();
    }
    add_action('admin_menu', [CM_FIDO_Radio_Archive_Admin::class, 'menu'], 30);
    add_action('admin_post_cm_fido_radio_archive_csv', [CM_FIDO_Radio_Archive_Admin::class, 'export']);
    add_action('admin_post_cm_fido_js8_pickup', [CM_FIDO_JS8_Mail::class, 'webPreference']);
    add_action('admin_post_cm_fido_js8_query', [CM_FIDO_JS8_Queries::class, 'webSubmit']);
    add_action('init', [CM_FIDO_BBS_URL::class, 'maybeFlushRules'], 99);
    CM_FIDO_Packet_Mail_Settings::init();
    add_action('admin_post_cm_fido_nntp_save', [CM_FIDO_NNTP_Settings::class, 'save']);
    CM_FIDO_Nodelist::init();
    CM_FIDO_Mailbox_UI::init();
    CM_FIDO_Messages::init();
    CM_FIDO_Browser_Help::init();
    CM_FIDO_JS8_PSK_Reporter::init();
    CM_FIDO_EchoMail::init();
    CM_FIDO_Packet_Bulletins::init();
    CM_FIDO_BBS_Directory::init();
    CM_FIDO_BBS_Directory_Web::init();
    CM_FIDO_JS8_Bulletins::init();
    CM_FIDO_Legacy_Bulletins::init();
    CM_FIDO_Packet_NTS::init();
    CM_FIDO_Packet_Users::init();
    CM_FIDO_Winlink::init();
    CM_FIDO_Packet_Chat::init();
    CM_FIDO_APRS::init();
    add_action('wp_ajax_cm_fido_web_terminal_ticket', [CM_FIDO_Web_Terminal::class, 'issueTicket']);
    add_action('init', [CM_FIDO_Packet_White_Pages::class, 'install'], 1);
    add_action('wp_ajax_cm_fido_packet_white_pages', [CM_FIDO_Packet_White_Pages::class, 'search_ajax']);
    CM_FIDO_BPQ_Import::init();
    CM_FIDO_Terminal_Callers::init();
    CM_FIDO_Accounts::init();
    add_action('init',[CM_FIDO_Caller_Settings::class,'resetLegacyExpert'],3);
    CM_FIDO_Fleet_Web::init();
    add_action('admin_menu', [CM_FIDO_Door_Settings::class, 'menu']);
    add_action('admin_post_cm_fido_save_doors', [CM_FIDO_Door_Settings::class, 'save']);
    CM_FIDO_QWK_State::init();
    CM_FIDO_QWK_Web::init();
    CM_FIDO_QWKNet::init();
    CM_FIDO_Files::init();
    CM_FIDO_Terminal_Screens::init();
});
