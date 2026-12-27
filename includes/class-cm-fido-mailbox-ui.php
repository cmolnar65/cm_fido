<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

final class CM_FIDO_Mailbox_UI
{
    public static function init(): void
    {
        add_action('cm_fido_mail_scan',[CM_FIDO_Mail_Policy::class,'scan'],10,2);
        add_action('admin_menu',static function () {
            add_submenu_page(CM_FIDO_Settings::PAGE_SLUG,'Personal Mail Security','Personal Mail','manage_options',
                'cm-fido-mail-security',[CM_FIDO_Mail_Policy::class,'admin']);
        },20);
    }

    public static function url(array $args=[]): string
    {
        return add_query_arg($args+['mailbox'=>'in'],CM_FIDO_BBS_URL::url());
    }

    private static function field(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only. Message operations have an owner-bound POST nonce.
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
    }

    public static function web(): void
    {
        if (!is_user_logged_in()) auth_redirect();
        nocache_headers();
        $actor=get_current_user_id();
        $packet=absint(self::field('caller'));
        $guest=strtoupper(self::field('guest'));
        $owner=($packet || $guest!=='')?0:(absint(self::field('owner')) ?: $actor);
        $review=$owner!==$actor;
        if ($review && !current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
        $folder=self::field('mailbox');
        $sent=str_starts_with($folder,'sent');
        $trash=str_ends_with($folder,'trash');
        $page=min(10000,max(1,absint(self::field('mbpage'))));
        $mode=self::field('mode');
        $search=self::field('find');
        $order=self::field('sort');
        $args=compact('owner','mode','guest')+['caller'=>$packet]+['mailbox'=>$folder,'find'=>$search,'mbpage'=>$page,'sort'=>$order];
        $key=self::field('item');
        $port=absint(self::field('port'));
        $notice='';
        try {
            $box=new CM_FIDO_Mailbox($owner,$packet,$review?$actor:0,$guest);
        } catch (RuntimeException $e) { wp_die('Mailbox unavailable.'); }
        if (isset($_POST['box_action'])) {
            check_admin_referer("mailbox-$owner-$key");
            $action=sanitize_key(wp_unslash($_POST['box_action']));
            try {
                if ($action==='trash' || $action==='restore') {
                    $box->trash($key,$action==='restore');
                    wp_safe_redirect(self::url($args),303);
                    exit;
                }
                if ($action==='credential' && !$review) {
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Do not alter the password before hashing.
                    $password=is_string($_POST['terminal_secret']??null)?wp_unslash($_POST['terminal_secret']):'';
                    if (!is_ssl() || strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) {
                        throw new RuntimeException('Use HTTPS and a 12–72 byte terminal password.');
                    }
                    if (wp_check_password($password,get_userdata($owner)->user_pass,$owner)) throw new RuntimeException('Choose a password different from the web login.');
                    update_user_meta($owner,'_cm_fido_terminal_secret',password_hash($password,PASSWORD_DEFAULT));
                    $notice='Terminal credential saved.';
                } else {
                    $notice=$box->send($key,$action,sanitize_text_field(wp_unslash($_POST['delivery']??'')),
                        sanitize_text_field(wp_unslash($_POST['to']??'')),absint($_POST['port']??0),
                        sanitize_textarea_field(wp_unslash($_POST['text']??'')));
                    $token=wp_generate_password(24,false);
                    set_transient('cm_mail_'.$actor.'_'.$token,$notice,120);
                    wp_safe_redirect(self::url(['result'=>$token]+$args),303);
                    exit;
                }
            } catch (RuntimeException $e) { $notice=$e->getMessage(); }
        }
        $result=self::field('result');
        if ($result!=='') $notice=(string)get_transient('cm_mail_'.$actor.'_'.$result);
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail"><a href="'.esc_url(CM_FIDO_BBS_URL::url()).'">BBS home</a><h1>Personal Mail</h1>';
        echo '<p><a href="'.esc_url(CM_FIDO_BBS_URL::url('help/mailbox/')).'">Mailbox help</a> / '
            .'<a href="'.esc_url(CM_FIDO_BBS_URL::url('help/security/')).'">Permissions and RF access</a></p>';
        if ($review) echo '<strong>Read-only review of user #'.esc_html($guest ?: ($packet?'caller '.$packet:(string)$owner)).'</strong>';
        if ((CM_FIDO_Mail_Policy::settings()['until']??0)>time()) echo '<p><strong>Emergency operations active</strong></p>';
        echo '<nav>';
        foreach (['in'=>'Inbox','sent'=>'Sent Mail','trash'=>'Inbox trash','sent-trash'=>'Sent trash'] as $f=>$label) {
            if ($review && str_contains($f,'trash')) continue;
            echo '<a class="cm-fido-mail-button" href="'.esc_url(self::url(['owner'=>$owner,'mailbox'=>$f,'caller'=>$packet,'guest'=>$guest])).'">'.esc_html($label).'</a> ';
        }
        echo '</nav><p role="status">'.esc_html($notice).'</p>';
        try {
            if ($key!=='') {
                if (!wp_verify_nonce(self::field('view_token'),"cm-mail-view-$owner-$packet-$guest-$key")) {
                    throw new RuntimeException('Reopen this message from the mailbox.');
                }
                $r=$box->open($key,true,$trash);
                $port=$port ?: (int)$r['port'];
                echo '<p role="status">'.esc_html(self::indicatorLine($box)).'</p>';
                echo '<h2>'.esc_html($r['subject']).'</h2><p>'.esc_html(self::summary($r)).'</p><pre style="white-space:pre-wrap">'.esc_html($r['body']).'</pre>';
                if (!empty($r['scan'])) echo '<p>Attachment scan: '.esc_html($r['scan']).'</p>';
                if (!$review && !$trash && str_starts_with($key,'ip')) {
                    echo '<a href="'.esc_url(CM_FIDO_BBS_URL::url('packet/personal/'.(int)substr($key,2).'/')).'">Original message and attachments</a>';
                }
                if (!$review) {
                    if ($sent) echo '<p>Moving mail to trash does not cancel delivery.</p>';
                    echo '<form method="post">';
                    wp_nonce_field("mailbox-$owner-$key");
                    echo '<button name="box_action" value="'.($trash?'restore':'trash').'">'.($trash?'Restore':'Move to trash').'</button></form>';
                    if (!$trash) {
                        echo '<p>'.esc_html(CM_FIDO_Mail_Policy::WARNING).'</p><p>Text only. Forward includes the original body. Attachments stay in the source mailbox.</p>';
                        echo '<form method="get">';
                        foreach (['mailbox'=>$folder,'item'=>$key,'view_token'=>self::field('view_token')] as $name=>$val) echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($val).'">';
                        echo '<label>Packet, JS8 or APRS port <input type="number" min="0" max="255" name="port" value="'.$port.'"></label> <button>Check modes</button></form>';
                        foreach (['reply','forward'] as $action) {
                            $modes=$box->modes($r,$action,$port);
                            if (!$modes) continue;
                            echo '<details><summary>'.esc_html(ucfirst($action)).'</summary><form method="post">';
                            wp_nonce_field("mailbox-$owner-$key");
                            echo '<input type="hidden" name="port" value="'.$port.'"><label>Delivery <select required name="delivery"><option value="">Choose mode</option>';
                            foreach ($modes as $m) echo '<option '.selected($m,$r['mode'],false).'>'.esc_html($m).'</option>';
                            echo '</select></label><p><label>Destination <input name="to" value="'.esc_attr($action==='reply'?CM_FIDO_Mailbox::destination($r):'').'"></label></p>';
                            echo '<p>Packet CALL@BBS · FTN Name@zone:net/node · QWKnet peer/name · Local SYSOP</p><label>Message <textarea rows="6" name="text"></textarea></label><button name="box_action" value="'.esc_attr($action).'">Send '.esc_html($action).'</button></form></details>';
                        }
                    }
                }
            } else {
                echo '<form method="get"><input type="hidden" name="mailbox" value="'.esc_attr($folder).'"><input type="hidden" name="owner" value="'.$owner.'">';
                echo '<input type="hidden" name="caller" value="'.$packet.'"><input type="hidden" name="guest" value="'.esc_attr($guest).'">';
                echo '<label>Sender, recipient or subject <input name="find" value="'.esc_attr($search).'"></label> <select aria-label="Mode" name="mode"><option value="">All modes</option>';
                foreach (CM_FIDO_Mail_Policy::MODES as $m) echo '<option '.selected($m,$mode,false).'>'.esc_html($m).'</option>';
                echo '</select> <select aria-label="Order" name="sort"><option>Newest</option><option '.selected('Oldest',$order,false).'>Oldest</option></select> <button>Filter</button></form>';
                echo '<p role="status">'.esc_html(self::indicatorLine($box)).'</p>';
                $rows=$box->listing($sent,$page,$mode,$search,$order==='Oldest',$trash);
                if (!$rows) echo '<p>No matching messages.</p>';
                foreach (array_slice($rows,0,CM_FIDO_Mailbox::PAGE) as $r) {
                    if ($r['key'][0]==='#') {
                        echo '<p>'.esc_html(self::summary($r)).'</p>';
                        continue;
                    }
                    echo '<p><a href="'.esc_url(self::url(['item'=>$r['key'],'view_token'=>wp_create_nonce('cm-mail-view-'.$owner.'-'.$packet.'-'.$guest.'-'.$r['key'])]+$args)).'">'.esc_html(self::summary($r)).'</a></p>';
                }
                foreach ([-1=>'Previous',1=>'Next'] as $delta=>$label) {
                    if ($delta<0?$page>1:count($rows)>CM_FIDO_Mailbox::PAGE) echo '<a href="'.esc_url(self::url(['mbpage'=>$page+$delta]+$args)).'">'.esc_html($label).'</a> ';
                }
                if (!$review && is_ssl()) {
                    echo '<details><summary>Separate terminal password</summary><form method="post">';
                    wp_nonce_field("mailbox-$owner-");
                    echo '<input type="password" name="terminal_secret" autocomplete="new-password" required minlength="12"><button name="box_action" value="credential">Set password</button></form></details>';
                }
            }
        } catch (RuntimeException $e) { echo '<p>'.esc_html($e->getMessage()).'</p>'; }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function summary(array $r): string
    {
        $port=$r['port']?' #'.$r['port']:'';
        if ($r['mode']==='Packet' && $r['port']) {
            $driver=CM_FIDO_KISS_Port_Settings::ports()[(int)$r['port']]['driver']??'';
            $port.=(int)$r['port']===1?' AX/IP':(['kiss'=>' KISS','agw'=>' BPQtoAGW','vara'=>' VARA HF'][$driver]??'');
        }
        if ($r['mode']==='Packet' && $r['key'][0]==='i' && $r['route']!=='') $port.=' via '.$r['route'];
        return ($r['seen']?'':'* ').$r['key'].' ['.$r['mode'].$port.'] '.$r['peer'].' | '.$r['subject'].' | '.$r['stamp'].' '.$r['status'];
    }

    public static function indicatorLine(CM_FIDO_Mailbox $box): string
    {
        try {
            $counts=$box->indicators();
        } catch (RuntimeException $e) {
            return 'Unread Inbox and pending delivery: unavailable';
        }
        $unread=$counts['inbox_limited']?'at least '.$counts['unread']:(string)$counts['unread'];
        $pending=$counts['sent_limited']?'at least '.$counts['pending']:(string)$counts['pending'];
        return 'Unread Inbox: '.$unread.' · Pending delivery: '.$pending
            .($counts['inbox_limited'] || $counts['sent_limited'] ? ' (recent 500; lower bounds)' : '');
    }

    public static function terminal(int $user,int $packet,string $input,bool $radio=false,int $accessPort=0): string
    {
        try {
            $box=new CM_FIDO_Mailbox($user,$packet,radio:$radio,accessPort:$accessPort);
            [$op,$rest]=array_pad(explode(' ',trim($input),2),2,'');
            $op=strtolower($op);
            if (in_array($op,['read','trash','restore'],true) && ($op!=='trash' || preg_match('/^[is]/i',$rest))) {
                $key=strtolower(trim($rest));
                if ($op==='read') {
                    $r=$box->open($key,true);
                    return self::indicatorLine($box)."\n".self::summary($r)
                        .(!empty($r['scan'])?' Attachment scan: '.$r['scan']:'')."\n".$r['body']."\n".CM_FIDO_Mail_Policy::WARNING;
                }
                $box->trash($key,$op==='restore');
                return 'Mailbox updated.';
            }
            if (in_array($op,['reply','forward'],true)) {
                [$key,$mode,$port,$to,$body]=array_pad(array_map('trim',explode('|',$rest,5)),5,'');
                $names=array_combine(array_map('strtolower',CM_FIDO_Mail_Policy::MODES),CM_FIDO_Mail_Policy::MODES);
                return $box->send(strtolower($key),$op,$mode===''?'':($names[strtolower($mode)]??'?'),$to,absint($port),$body);
            }
            if ($op==='modes') {
                [$key,$port]=array_pad(explode('|',$rest,2),2,'');
                $r=$box->open(strtolower($key));
                $port=absint($port) ?: (int)$r['port'];
                return 'Reply: '.implode(', ',$box->modes($r,'reply',$port))."\nForward: ".implode(', ',$box->modes($r,'forward',$port));
            }
            [$page,$mode,$sort,$query]=array_pad(array_map('trim',explode('|',$rest,4)),4,'');
            $mode=array_combine(array_map('strtolower',CM_FIDO_Mail_Policy::MODES),CM_FIDO_Mail_Policy::MODES)[strtolower($mode)]??$mode;
            $rows=$box->listing(str_starts_with($op,'sent'),max(1,(int)$page),$mode,$query,strtolower($sort)==='oldest',str_ends_with($op,'trash'));
            $lines=[self::indicatorLine($box),'MAIL IN|SENT|TRASH|SENT-TRASH  page|Mode|oldest|search','MAIL READ id / MAIL TRASH id / MAIL RESTORE id',
                'MAIL MODES id|port','MAIL REPLY or MAIL FORWARD id|mode|port|destination|text','Blank mode keeps original. Forward includes original text.','Example: MAIL REPLY ip42||||Thanks',CM_FIDO_Mail_Policy::WARNING];
            if ((CM_FIDO_Mail_Policy::settings()['until']??0)>time()) array_unshift($lines,'EMERGENCY OPERATIONS ACTIVE');
            foreach (array_slice($rows,0,CM_FIDO_Mailbox::PAGE) as $row) $lines[]=self::summary($row);
            if (count($rows)>CM_FIDO_Mailbox::PAGE) $lines[]='More available on page '.(max(1,(int)$page)+1);
            return implode("\n",$lines);
        } catch (RuntimeException $e) { return $e->getMessage(); }
    }
}
