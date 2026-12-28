<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** One administrative view for saved retention policy and read-only impact previews. */
final class CM_FIDO_Retention_Admin
{
    private const FTN=['ftn_retention_messages'=>'FidoNet messages per mailbox or area', 'ftn_retention_days'=>'FidoNet message age (days)',
        'log_retention_days'=>'Packet and BinkP worker log age (days)', 'spool_retention_days'=>'Worker spool retention (days)'];
    private const PACKET=['packet_retention_messages'=>'Packet messages per mailbox or area', 'packet_retention_days'=>'Packet message age (days)',
        'delivery_retention_days'=>'Default bulletin delivery expiry (days)', 'bid_retention_days'=>'Unreferenced BID age (days)',
        'nts_closed_retention_days'=>'Closed NTS traffic age (days)', 'nts_unresolved_retention_days'=>'Unresolved NTS handling (days)',
        'packet_non_delivery_wait_days'=>'Packet Personal Mail sender notice delay (days)'];

    public static function init(): void
    {
        add_action('admin_menu',static function (): void {
            add_submenu_page(CM_FIDO_Settings::PAGE_SLUG,'Retention and cleanup','Retention and cleanup','manage_options',
                'cm-fido-retention',[self::class,'render']);
        },20);
        add_action('admin_post_cm_fido_retention_save',[self::class,'save']);
    }

    public static function signature(): string
    {
        $ftn=(array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $packet=(array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        $partners=[];
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $card) {
            $partners[$card['callsign']]=$card['delivery_retention_days'] ?? '';
        }
        $policy=CM_FIDO_Mail_Policy::settings();
        return hash('sha256',serialize([
            array_intersect_key($ftn,self::FTN+['housekeeping_enabled'=>1,'enable_packet_mail'=>1]),
            array_intersect_key($packet,self::PACKET+['nts_notify_sender'=>1]),$partners,(int)($policy['retention'] ?? 0),
        ]));
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sysop access required.','',['response'=>403]);
        check_admin_referer('cm_fido_retention_save');
        foreach ([CM_FIDO_Settings::OPTION_NAME=>self::FTN,CM_FIDO_Packet_Mail_Settings::OPTION_NAME=>self::PACKET] as $option=>$fields) {
            $saved=(array)get_option($option,[]);
            foreach ($fields as $key=>$_) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_limit applies the policy and preserves the prior value on invalid input.
                if (isset($_POST[$key])) $saved[$key]=CM_FIDO_Housekeeping::sanitize_limit(wp_unslash($_POST[$key]),(int)($saved[$key] ?? 0),$key,$option);
            }
            if ($option===CM_FIDO_Settings::OPTION_NAME) $saved['housekeeping_enabled']=isset($_POST['housekeeping_enabled'])?1:0;
            update_option($option,$saved);
        }
        CM_FIDO_Housekeeping::schedule();
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-retention'));
        exit;
    }

    private static function filesPreview(array $ftn,int $now): void
    {
        require_once dirname(__DIR__).'/worker/class-cm-fido-file-retention.php';
        $logs=(int)($ftn['log_retention_days'] ?? 0);
        $spool=(int)($ftn['spool_retention_days'] ?? 0);
        $rows=[];
        $rows['AX/IP log records']=CM_FIDO_File_Retention::preview_log(CM_FIDO_Packet_Heard::port1Log(),$logs,['time'],$now);
        $rows['BinkP log records']=CM_FIDO_File_Retention::preview_log(
            defined('CM_FIDO_BINKP_LOG') ? (string)CM_FIDO_BINKP_LOG : '/var/lib/cm-fido/handshakes.jsonl',$logs,['finished_at','started_at','time'],$now);
        $inbound=(string)($ftn['receive_directory'] ?? '/var/lib/cm-fido/inbound');
        $rows['Inactive BinkP partial files']=is_dir($inbound) && is_readable($inbound) && !is_link($inbound)
            ? CM_FIDO_File_Retention::binkp_partials($inbound,$spool,$now) : null;
        $cards=CM_FIDO_KISS_Port_Settings::ports();
        foreach ($cards as $number=>$card) {
            if (empty($card['enabled'])) continue;
            $directory=match ($card['driver'] ?? '') {
                'kiss','agw'=>CM_FIDO_KISS_Port_Settings::stateDirectory(),
                'js8','js8modem','js8net'=>CM_FIDO_KISS_Port_Settings::js8StateDirectory(),
                default=>'',
            };
            if ($directory!=='') $rows['Heard log, port '.(int)$number]=CM_FIDO_File_Retention::preview_log(
                $directory.'/mheard-port-'.(int)$number.'.jsonl',$logs,['received_at'],$now);
        }
        foreach (CM_FIDO_Radio_Archive::expiredFiles(CM_FIDO_Radio_Archive::directory(),$cards,$now) as $file) {
            $key='Radio archive days, port '.$file['port'];
            $at=(int)strtotime($file['date'].' UTC');
            $row=$rows[$key] ?? ['count'=>0,'oldest'=>$at,'newest'=>$at,'partial'=>false];
            ++$row['count'];
            $row['oldest']=min($row['oldest'],$at);
            $row['newest']=max($row['newest'],$at);
            $rows[$key]=$row;
        }
        echo '<h2>Worker-managed cleanup preview</h2><p>Shared log and spool limits use the configured installation paths. Sites with custom worker paths should compare with the worker configuration. Live file locks and records can change before a scheduled cleanup.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Category</th><th>Eligible</th><th>Oldest (UTC)</th><th>Newest (UTC)</th></tr></thead><tbody>';
        foreach ($rows as $name=>$row) {
            echo '<tr><th scope="row">'.esc_html($name).'</th>';
            if ($row===null) echo '<td>Unavailable</td><td>—</td><td>—</td>';
            else {
                echo '<td>'.(int)$row['count'].($row['partial']?' (partial scan)':'').'</td>';
                foreach (['oldest','newest'] as $field) echo '<td>'.esc_html($row[$field]?gmdate('Y-m-d H:i:s',$row[$field]):'—').'</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sysop access required.','',['response'=>403]);
        $ftn=(array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $packet=(array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        echo '<div class="wrap"><h1>Retention and cleanup</h1><p>Zero leaves a limit unset. The manual database run uses the next eligible batch of each category and rechecks eligibility. Worker file cleanup keeps its own schedule.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cm_fido_retention_save">';
        wp_nonce_field('cm_fido_retention_save');
        echo '<p><label><input type="checkbox" name="housekeeping_enabled" value="1" '.checked(!empty($ftn['housekeeping_enabled']),true,false).'> Enable scheduled database housekeeping</label></p>';
        foreach ([[self::FTN,$ftn],[self::PACKET,$packet]] as [$fields,$values]) {
            foreach ($fields as $key=>$label) {
                echo '<p><label>'.esc_html($label).' <input type="number" min="0" max="'.(str_ends_with($key,'_messages')?1000000:36500)
                    .'" name="'.esc_attr($key).'" value="'.(int)($values[$key] ?? 0).'"></label></p>';
            }
        }
        echo '<p><button class="button button-primary">Save retention policy</button></p></form>';
        foreach (['packet-forwarding'=>'Per-partner expiry','packet-ports'=>'Per-port radio archive',
            'mail-security'=>'Mailbox restore window','packet-quarantine#axip-spool'=>'AX/IP spool preview','fbb-recovery'=>'FBB recovery'] as $page=>$label) {
            echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=cm-fido-'.$page)).'">'.esc_html($label).'</a> ';
        }
        CM_FIDO_Housekeeping::render_panel();
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=cm-fido-retention&worker_preview=1')).'">Preview worker-managed files and logs</a></p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only file retention preview.
        if (is_string($_GET['worker_preview'] ?? null) && sanitize_key(wp_unslash($_GET['worker_preview']))==='1') self::filesPreview($ftn,time());
        echo '</div>';
    }
}
