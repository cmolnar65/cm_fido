<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Optional, read-only introduction. Completion is shared across linked caller interfaces. */
final class CM_FIDO_First_Login
{
    public static function url(array $args=[]): string
    {
        return add_query_arg($args+['caller_tour'=>'1'],CM_FIDO_BBS_URL::url());
    }

    private static function owner(int $user,int $packet): string
    {
        $caller=CM_FIDO_QWK_State::caller($user,$packet);
        return $caller?str_replace(':','_',$caller['key']):($user>0?'wp_'.$user:'packet_'.$packet);
    }

    private static function doneKey(int $user,int $packet): string
    {
        return 'cm_fido_tour_done_'.self::owner($user,$packet);
    }

    public static function terminalInvitation(int $user,int $packet): bool
    {
        return ($user>0 || $packet>0) && !get_option(self::doneKey($user,$packet),false)
            && add_option('cm_fido_tour_seen_terminal_'.self::owner($user,$packet),1,'',false);
    }

    public static function renderInvitation(int $user): void
    {
        if (!$user || !user_can($user,'read')) return;
        $profile=CM_FIDO_Packet_Users::terminal_profile($user);
        $identity=$profile?null:CM_FIDO_Terminal_Callers::forWordPress($user);
        $flags=CM_FIDO_BPQ_Import::profile_flags((int)($identity->source_flags ?? 0));
        if (!empty($profile->expert) || !empty($profile->bbs_user) || $flags['expert'] || $flags['bbs_user']
            || (CM_FIDO_Caller_Settings::preferences($user)['help'] ?? '')==='expert'
            || get_option(self::doneKey($user,0),false)
            || !add_option('cm_fido_tour_seen_web_'.self::owner($user,0),1,'',false)) return;
        echo '<p><a class="cm-fido-mail-button" href="'.esc_url(self::url()).'">Take the first-login tour</a></p>';
    }

    private static function steps(int $user,int $packet,bool $terminal,bool $pending): array
    {
        $station=(array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $verified=!$pending && CM_FIDO_Terminal_Callers::verified($user,$packet);
        $packetEnabled=!empty($station['enable_packet_mail']);
        $display=$terminal
            ? 'Try DISPLAY ANSI, DISPLAY UTF8 or DISPLAY TEXT. Use SETTINGS to save display and theme preferences after approval.'
            : 'Open Settings to choose your terminal encoding, theme and menu preferences.';
        $nav=$terminal
            ? 'Use MAIN for File Areas, Messaging, Doors, Chat and Utilities. Select by number or arrow keys and press Enter. BACK goes up. NODE returns from mail. HELP menus explains navigation. Enter ? for native commands.'
            : 'Start at Main Menu for File Areas, Messaging, Doors, Chat and Utilities. Use the parent link to go back. Help > Menu guide shows the layout. Help > User manual searches topics and commands.';
        $mail=$terminal
            ? 'Open Messaging > Combined Inbox or use GUIDE IN for Personal Mail, GUIDE WRITE to compose, GUIDE DRAFTS to resume a draft and GUIDE BOOK for saved addresses. NEWMAIL scans public areas.'
            : 'Open Messaging > Combined Inbox for private mail. Messaging also has Compose, Sent & Queued, New Public Posts, Echomail Areas and Packet Bulletins. Find Drafts and Address book under Mail Tools.';
        $access=$verified
            ? 'Available modes and actions depend on your caller permissions, configured ports and station services.'
            : 'Station approval and an approved callsign may be needed before sending. You can check your account status or ask the sysop.';
        $services=['FidoNet'];
        if ($packetEnabled) $services[]='Packet Mail';
        if ($packetEnabled && CM_FIDO_APRS::enabled()) $services[]='APRS';
        if ($packetEnabled && CM_FIDO_JS8_Received::receivePorts()) $services[]='JS8 receive';
        if (CM_FIDO_Files::enabled()) $services[]='file areas';
        if (CM_FIDO_Web_Terminal::enabled()) $services[]='Web Terminal';
        return [
            1=>['Display',$display],
            2=>['Navigation',$nav],
            3=>['Messaging',$mail.' '.$access],
            4=>['Station services','Configured here: '.implode(', ',$services).'. Use '.($terminal?'HELP TOPICS and PORTS':'Utilities and Help').' to see what is available to you.'],
        ];
    }

    public static function terminal(int $user,int $packet,string $argument,bool $pending): string
    {
        $argument=strtolower(trim($argument));
        if (in_array($argument,['done','skip'],true)) {
            update_option(self::doneKey($user,$packet),1,false);
            return 'Tour closed. Use GUIDE TOUR to open it again.';
        }
        $steps=self::steps($user,$packet,true,$pending);
        $step=$argument===''?1:(ctype_digit($argument)?(int)$argument:0);
        if (!isset($steps[$step])) return 'Use GUIDE TOUR 1 through 4, or GUIDE TOUR SKIP.';
        [$title,$body]=$steps[$step];
        $next = $step<4?'GUIDE TOUR '.($step+1).' for the next topic.':'GUIDE TOUR DONE to finish.';
        return "$step/4 $title\n$body\n$next";
    }

    public static function web(): void
    {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        if (!current_user_can('read')) wp_die('Tour unavailable.','',['response'=>403]);
        nocache_headers();
        $user=get_current_user_id();
        if (isset($_SERVER['REQUEST_METHOD']) && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))==='POST') {
            check_admin_referer('cm_fido_finish_tour');
            update_option(self::doneKey($user,0),1,false);
            wp_safe_redirect(CM_FIDO_BBS_URL::url(),303);
            exit;
        }
        $step=is_string($_GET['step'] ?? null) ? sanitize_text_field(wp_unslash($_GET['step'])) : '';
        $step=ctype_digit($step)?min(4,max(1,(int)$step)):1;
        [$title,$body]=self::steps($user,0,false,false)[$step];
        $links=[
            1=>['Settings',CM_FIDO_Caller_Settings::url()],
            2=>['Online Help',CM_FIDO_BBS_URL::url('help/')],
            3=>['Combined Inbox',CM_FIDO_Menu_Standard::url('mailbox')],
            4=>['Main Menu',CM_FIDO_Menu_Standard::url()],
        ];
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail"><h1>First-login tour</h1>';
        echo '<h2>'.esc_html($step.' of 4 · '.$title).'</h2><p>'.esc_html($body).'</p>';
        echo '<p><a href="'.esc_url($links[$step][1]).'">'.esc_html($links[$step][0]).'</a></p>';
        echo '<nav aria-label="Tour">';
        if ($step>1) echo '<a class="cm-fido-mail-button" href="'.esc_url(self::url(['step'=>$step-1])).'">Previous</a> ';
        if ($step<4) echo '<a class="cm-fido-mail-button" href="'.esc_url(self::url(['step'=>$step+1])).'">Next</a>';
        echo '</nav><form method="post" action="'.esc_url(self::url()).'">';
        wp_nonce_field('cm_fido_finish_tour');
        echo '<p><button type="submit">'.($step===4?'Finish tour':'Skip tour').'</button></p></form></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }
}
