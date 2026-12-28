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
            if (!$caller['user_id'] || !in_array($type,self::RF_TYPES,true) || !is_array($modes)) {
                throw new RuntimeException('Radio notice preferences require a linked WordPress Packet profile.');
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
            if ($caller['user_id']) {
                $message.="\nSETTINGS NOTIFY RF PACKET|APRS PACKET|JS8|INTERNET DEFAULT|OFF";
                foreach (self::RF_TYPES as $type) {
                    $rf=[];
                    foreach (self::RF_SOURCES as $mode) {
                        $rf[]=$mode.' '.(get_user_meta($caller['user_id'],self::rfKey($type,$mode),true)==='1'?'off':'default');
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
