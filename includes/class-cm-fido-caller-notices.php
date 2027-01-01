<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Personal presentation preferences and opt-outs from operator-controlled RF notices. */
final class CM_FIDO_Caller_Notices
{
    private const CHANNELS = ['both','web','terminal','off'];
    private const RF_SOURCES = ['Packet','JS8','Internet'];
    private const RF_TYPES = ['packet','aprs'];

    private static function caller(int $user,int $packet): array
    {
        $caller = CM_FIDO_QWK_State::caller($user,$packet);
        if (!$caller) throw new RuntimeException('Sign in to configure personal notifications.');
        return $caller;
    }

    private static function option(array $caller): string
    {
        return 'cm_fido_notice_'.str_replace(':','_',$caller['key']);
    }

    private static function load(array $caller): array
    {
        global $wpdb;
        // Reconnects, persistent terminal workers and the browser use the same saved values.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current preferences shared by terminal and web processes.
        $value=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,self::option($caller)));
        $saved = (array)maybe_unserialize($value);
        $choices=[];
        foreach (CM_FIDO_Mail_Policy::MODES as $mode) {
            $choices[$mode]=in_array($saved[$mode] ?? null,self::CHANNELS,true)?$saved[$mode]:'both';
        }
        return $choices;
    }

    public static function save(int $user,int $packet,array $changes,array $radio=[]): void
    {
        $caller=self::caller($user,$packet);
        foreach ($changes as $mode=>$value) {
            if (!in_array($mode,CM_FIDO_Mail_Policy::MODES,true) || !in_array($value,self::CHANNELS,true)) {
                throw new RuntimeException('Choose both, web, terminal or off for a mail mode.');
            }
        }
        foreach ($radio as $type=>$modes) {
            if ((!$caller['user_id'] && !CM_FIDO_Terminal_Callers::packetSender($packet)) || !in_array($type,self::RF_TYPES,true) || !is_array($modes)) {
                throw new RuntimeException('Radio notice preferences require an approved callsign.');
            }
            foreach ($modes as $mode=>$value) {
                if (!in_array($mode,self::RF_SOURCES,true) || !in_array($value,['default','off'],true)) {
                    throw new RuntimeException('Choose default or off for a radio notice.');
                }
            }
        }
        if ($changes) {
            global $wpdb;
            $key=self::option($caller);
            $lock='cm_fido_notice_'.md5($wpdb->options.':'.$key);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
            if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))!=='1') {
                throw new RuntimeException('Notification preferences are busy. Try again.');
            }
            try {
                $old=self::load($caller);
                $new=array_replace($old,$changes);
                wp_cache_delete($key,'options');
                wp_cache_delete('notoptions','options');
                if ($new!==$old && !update_option($key,$new,false)) {
                    throw new RuntimeException('Could not save notifications.');
                }
            } finally {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
            }
        }
        foreach ($radio as $type=>$modes) {
            foreach ($modes as $mode=>$value) {
                $key=self::rfKey($type,$mode);
                if (!$caller['user_id']) {
                    $option = $key.'_packet_'.$caller['packet_id'];
                    if ($value==='off') update_option($option,'1',false);
                    else delete_option($option);
                    continue;
                }
                if ($value==='off') {
                    if (update_user_meta($caller['user_id'],$key,'1')===false
                        && get_user_meta($caller['user_id'],$key,true)!=='1') {
                        throw new RuntimeException('Could not save the radio notice preference.');
                    }
                } else {
                    delete_user_meta($caller['user_id'],$key);
                }
            }
        }
    }

    /** Only unread, currently owned mail can generate a station-enabled radio notice. */
    public static function packetNotices(string $type, int $now = 0): array
    {
        global $wpdb;
        $aprs = $type === 'aprs';
        $extra = $aprs ? $wpdb->prepare(" AND (p.source_flags & 1048576)<>0 AND m.received_at >= %s
            AND NOT EXISTS (SELECT 1 FROM %i q WHERE q.packet_key=SHA2(CONCAT('mail:',m.id),256))",
            gmdate('Y-m-d H:i:s',$now-300),CM_FIDO_APRS_Gateway::table('gateway_queue')) : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional APRS clause binds its timestamp and queue table separately.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live mail ownership and unread state immediately before notification. SQL fragments are prepared or selected from fixed clauses.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id,p.id AS caller,p.callsign,((p.source_flags >> 28) & 15) AS aprs_mail_for_ssid,
             SHA2(CONCAT('mail:',m.id),256) AS notice_key
             FROM %i m JOIN %i p ON p.id=m.recipient_packet_id AND p.callsign=m.recipient_callsign
             WHERE m.message_type='P' AND m.recipient_status='approved' AND m.packet_read=0 AND m.packet_deleted=0
             AND p.approved=1 AND (p.source_flags & 4097)=4096 AND p.wordpress_user_id IS NULL
             AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.option_name=CONCAT(%s,
                CASE WHEN m.js8_port>0 THEN 'js8' WHEN m.source_bbs='ISP' AND LEFT(m.bid_key,4)='ISP-' THEN 'internet' ELSE 'packet' END,
                '_packet_',p.id) AND o.option_value='1') $extra ORDER BY m.received_at,m.id LIMIT 500",
             CM_FIDO_Packet_Bulletins::deferred_table(),CM_FIDO_BPQ_Import::users_table(),$wpdb->options,'_cm_fido_notice_mute_'.$type.'_'));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = [];
        foreach ((array)$rows as $row) {
            if (isset($result[$row->caller])) continue;
            $where = CM_FIDO_Packet_Users::nativeOwner((int)$row->caller);
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Check live mail ownership and unread state immediately before notification. SQL fragments are prepared or selected from fixed clauses.
            if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND $where AND packet_read=0 AND packet_deleted=0",
                CM_FIDO_Packet_Bulletins::deferred_table(),$row->id))) continue;
            $result[$row->caller]=$row;
            if ($aprs) break;
        }
        return array_values($result);
    }

    private static function rfKey(string $type,string $mode): string
    {
        return '_cm_fido_notice_mute_'.$type.'_'.strtolower($mode);
    }

    public static function line(int $user,int $packet,string $channel,bool $includeTotals=false): string
    {
        try {
            $box=new CM_FIDO_Mailbox($user,$packet);
            $counts=$box->notificationCounts();
        } catch (RuntimeException $error) {
            return '';
        }
        $lines=$includeTotals?[CM_FIDO_Mailbox_UI::formatIndicators(CM_FIDO_Mailbox::indicatorTotals($counts))]:[];
        $caller=CM_FIDO_QWK_State::caller($user,$packet);
        $settings=$caller?self::load($caller):[];
        $items=[];
        foreach ($counts as $mode=>$row) {
            if (in_array($settings[$mode] ?? '',['both',$channel],true) && ($row['unread'] || $row['pending'])) {
                $items[]=$mode.' '.$row['unread'].' unread / '.$row['pending'].' pending';
            }
        }
        if ($items) $lines[]='Mail notices: '.implode('; ',$items);
        return implode($channel==='terminal'?"\n":' · ',$lines);
    }

    public static function terminal(int $user,int $packet,string $input): string
    {
        $caller=self::caller($user,$packet);
        $parts=preg_split('/\s+/',strtolower(trim($input))) ?: [];
        if (($parts[0] ?? '')==='') {
            $items=[];
            foreach (self::load($caller) as $mode=>$value) $items[]=$mode.' '.$value;
            $message="SETTINGS NOTIFY mode BOTH|WEB|TERMINAL|OFF\n".implode(', ',$items);
            if ($caller['user_id'] || CM_FIDO_Terminal_Callers::packetSender($packet)) {
                $message.="\nSETTINGS NOTIFY RF PACKET|APRS PACKET|JS8|INTERNET DEFAULT|OFF";
                foreach (self::RF_TYPES as $type) {
                    $rf=[];
                    foreach (self::RF_SOURCES as $mode) {
                        $key=self::rfKey($type,$mode);
                        $off=$caller['user_id'] ? get_user_meta($caller['user_id'],$key,true) : get_option($key.'_packet_'.$packet);
                        $rf[]=$mode.' '.($off==='1'?'off':'default');
                    }
                    $message.="\n".strtoupper($type).': '.implode(', ',$rf);
                }
            }
            return $message;
        }
        if ($parts[0]==='rf' && count($parts)===4) {
            self::save($user,$packet,[],[$parts[1]=>[CM_FIDO_Mail_Workspace::mode($parts[2])=>$parts[3]]]);
        } elseif (count($parts)===2) {
            self::save($user,$packet,[CM_FIDO_Mail_Workspace::mode($parts[0])=>$parts[1]]);
        } else {
            throw new RuntimeException('Use SETTINGS NOTIFY for the available choices.');
        }
        return 'Notification preferences saved.';
    }

    public static function form(int $user): void
    {
        $caller=self::caller($user,0);
        echo '<h2 id="mail-notifications">Personal mail notifications</h2><p>Choose where each mode shows unread or pending mail notices.</p>';
        foreach (self::load($caller) as $mode=>$value) {
            echo '<p><label>'.esc_html($mode).' <select name="notices['.esc_attr($mode).']">';
            foreach (self::CHANNELS as $choice) {
                echo '<option value="'.esc_attr($choice).'"'.selected($value,$choice,false).'>'.esc_html(ucfirst($choice)).'</option>';
            }
            echo '</select></label></p>';
        }
        echo '<p>RF notices follow station and Packet profile permissions. You can opt out of announcements for local mail by source.</p>';
        foreach (['packet'=>'Packet Mail For','aprs'=>'APRS Mail For'] as $type=>$label) {
            foreach (self::RF_SOURCES as $mode) {
                $off=get_user_meta($user,self::rfKey($type,$mode),true)==='1';
                echo '<p><label>'.esc_html($label.' for '.$mode).' <select name="rf_notices['.esc_attr($type).']['.esc_attr($mode).']">'
                    .'<option value="default"'.selected($off,false,false).'>Station default</option>'
                    .'<option value="off"'.selected($off,true,false).'>Off</option></select></label></p>';
            }
        }
    }
}
