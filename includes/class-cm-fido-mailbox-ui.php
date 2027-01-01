<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

final class CM_FIDO_Mailbox_UI
{
    public static function init(): void
    {
        add_action('wp_enqueue_scripts', static function (): void {
            $route = (string) get_query_var('cm_fido_route');
            if (!in_array($route, ['echomail-message', 'echomail-thread', 'netmail-message', 'netmail-outgoing-message',
                'packet-bulletin-message', 'packet-personal-message', 'packet-personal', 'bbs-home'], true)) {
                return;
            }
            $asset = 'assets/cm-fido-ansi-message.js';
            wp_enqueue_script('cm-fido-ansi-message', CM_FIDO_URL . $asset, [], (string) filemtime(CM_FIDO_DIR . $asset), true);
        });
        add_action('cm_fido_mail_scan',[CM_FIDO_Mail_Policy::class,'scan'],10,3);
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
        if (in_array($folder,['compose','drafts','address-book'],true)) {
            if ($review) wp_die('Access denied.','',['response'=>403]);
            CM_FIDO_Mail_Editor::web($folder,$actor);
        }
        $sent=str_starts_with($folder,'sent');
        $trash=str_ends_with($folder,'trash');
        $page=min(10000,max(1,absint(self::field('mbpage'))));
        $mode=self::field('mode');
        $search=self::field('find');
        $order=self::field('sort');
        $args=compact('owner','mode','guest')+['caller'=>$packet]+['mailbox'=>$folder,'find'=>rawurlencode($search),'mbpage'=>$page,'sort'=>$order];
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
                    $minimum = CM_FIDO_Terminal_Callers::passwordMinimum();
                    if (!is_ssl() || strlen($password)<$minimum || strlen($password)>72 || str_contains($password,"\0")) {
                        throw new RuntimeException("Use HTTPS and a $minimum-72 byte terminal password.");
                    }
                    if (wp_check_password($password,get_userdata($owner)->user_pass,$owner)) throw new RuntimeException('Choose a password different from the web login.');
                    if (class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::account(0,$owner)?->shared) throw new RuntimeException('Use Account security for shared credentials.');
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
        $parent = $trash ? 'tools' : ($sent ? 'messaging' : (in_array($mode,['APRS','Internet','QWKnet','Local'],true) ? 'modes' : 'mailbox'));
        echo '<main class="cm-fido-netmail cm-fido-mailbox">'.wp_kses_post(CM_FIDO_Menu_Standard::back($parent)).'<h1>Personal Mail</h1>';
        echo '<p><a href="'.esc_url(CM_FIDO_BBS_URL::url('help/mailbox/')).'">Mailbox help</a> / '
            .'<a href="'.esc_url(CM_FIDO_BBS_URL::url('help/security/')).'">Permissions and RF access</a></p>';
        if ($review) echo '<strong>Read-only review of user #'.esc_html($guest ?: ($packet?'caller '.$packet:(string)$owner)).'</strong>';
        if ((CM_FIDO_Mail_Policy::settings()['until']??0)>time()) echo '<p><strong>Emergency operations active</strong></p>';
        echo '<nav aria-label="Personal mail">';
        foreach (['in'=>'Inbox','sent'=>'Sent Mail','trash'=>'Inbox trash','sent-trash'=>'Sent trash'] as $f=>$label) {
            if ($review && str_contains($f,'trash')) continue;
            echo '<a class="cm-fido-mail-button" '.($f===$folder?'aria-current="page" ':'').'href="'.esc_url(self::url(['owner'=>$owner,'mailbox'=>$f,'caller'=>$packet,'guest'=>$guest])).'">'.esc_html($label).'</a> ';
        }
        if (!$review) CM_FIDO_Mail_Editor::navigation();
        echo '</nav><p role="status">'.esc_html($notice).'</p>';
        try {
            if ($key!=='') {
                if (!wp_verify_nonce(self::field('view_token'),"cm-mail-view-$owner-$packet-$guest-$key")) {
                    throw new RuntimeException('Reopen this message from the mailbox.');
                }
                $r=$box->open($key,true,$trash);
                $port=$port ?: (int)$r['port'];
                $navigation = null;
                if (!$review && !$trash && !$sent && $key[0] === 'i') {
                    try {
                        [$counts, $neighbors] = $box->inboxReaderState($r, $mode, $search, $order === 'Oldest');
                        $indicator = self::formatIndicators($counts);
                        $navigation = array_map(static fn($target) => self::itemUrl($target, $args), $neighbors);
                    } catch (RuntimeException $e) {
                        $indicator = 'Unread Inbox and pending delivery: unavailable';
                    }
                } else {
                    $indicator = self::indicatorLine($box);
                }
                echo '<p role="status">'.esc_html($indicator).'</p>';
                if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
                echo '<h2>'.esc_html($r['subject']).'</h2><p>'.esc_html(self::summary($r)).'</p>';
                if (!empty($r['is_unverified'])) {
                    echo '<p class="cm-fido-message-warning">'.esc_html__('Sender verification incomplete.', 'anything-goes-bbs').'</p>';
                }
                CM_FIDO_ANSI_Web::body((string) $r['body'], $r['ansi_source'] ?? null, true);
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
                        echo '<p>';
                        foreach (['reply','forward'] as $action) {
                            if ($action==='reply' && $sent) continue;
                            echo '<a class="cm-fido-mail-button" href="'.esc_url(self::url(['mailbox'=>'compose',
                                'operation'=>$action,'source'=>$key])).'">'.esc_html(ucfirst($action)).'</a> ';
                        }
                        echo '<a class="cm-fido-mail-button" href="'.esc_url(self::url([
                            'mailbox'=>'address-book','source'=>$key])).'">Save address</a></p>';
                    }
                }
                if ($navigation) CM_FIDO_Page_Layout::message_navigation(...$navigation);
            } else {
                self::filters(['mailbox'=>$folder, 'owner'=>$owner, 'caller'=>$packet, 'guest'=>$guest],
                    CM_FIDO_Mail_Policy::MODES, $search, $mode, $order);
                echo '<p role="status">'.esc_html(self::indicatorLine($box)).'</p>';
                $rows=$box->listing($sent,$page,$mode,$search,$order==='Oldest',$trash);
                if (!$rows) echo '<p>No matching messages.</p>';
                else self::messageTable(array_slice($rows,0,CM_FIDO_Mailbox::PAGE), $sent, $args);
                foreach ([-1=>'Previous',1=>'Next'] as $delta=>$label) {
                    if ($delta<0?$page>1:count($rows)>CM_FIDO_Mailbox::PAGE) echo '<a href="'.esc_url(self::url(['mbpage'=>$page+$delta]+$args)).'">'.esc_html($label).'</a> ';
                }
                if (!$review && is_ssl() && (!class_exists(CM_FIDO_Accounts::class) || !CM_FIDO_Accounts::account(0,$owner)?->shared)) {
                    echo '<details><summary>Separate terminal password</summary><form method="post">';
                    wp_nonce_field("mailbox-$owner-");
                    echo '<input type="password" name="terminal_secret" autocomplete="new-password" required minlength="' . esc_attr((string) CM_FIDO_Terminal_Callers::passwordMinimum()) . '"><button name="box_action" value="credential">Set password</button></form></details>';
                }
            }
        } catch (RuntimeException $e) { echo '<p>'.esc_html($e->getMessage()).'</p>'; }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function filters(array $hidden, array $modes, string $search, string $mode, string $order, string $anchor = ''): void
    {
        $prefix = $anchor === '' ? '' : 'out_';
        echo '<form class="mailbox-filters" method="get"';
        if ($anchor !== '') echo ' action="#'.esc_attr($anchor).'"';
        echo '>';
        foreach ($hidden as $name => $value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr((string)$value).'">';
        }
        echo '<label>Sender, recipient or subject <input type="search" name="'.esc_attr($prefix).'find" value="'.esc_attr($search).'"></label>';
        echo '<label>Mode <select name="'.esc_attr($prefix).'mode">';
        if (count($modes) > 1) echo '<option value="">All modes</option>';
        foreach ($modes as $m) echo '<option '.selected($m,$mode,false).'>'.esc_html($m).'</option>';
        echo '</select></label> <label>Order <select name="'.esc_attr($prefix).'sort"><option>Newest</option><option '.selected('Oldest',$order,false).'>Oldest</option></select></label> <button>Filter</button></form>';
    }

    /** Apply the same controls to each standalone inbox before counting and paging. */
    public static function inboxFilters(bool $packet, array $hidden, bool $render = true): array
    {
        global $wpdb;
        $modes = $packet ? ['Packet', 'JS8', 'Internet'] : ['FTN'];
        $search = self::field('find');
        $mode = self::field('mode');
        if (!in_array($mode, $modes, true)) $mode = '';
        $sort = self::field('sort') === 'Oldest' ? 'Oldest' : 'Newest';
        if ($render) self::filters($hidden + self::listParams(true), $modes, $search, $mode, $sort);
        $filter = '';
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $filter = $packet
                ? $wpdb->prepare(' AND (from_field LIKE %s OR to_field LIKE %s OR subject LIKE %s)', $like, $like, $like)
                : $wpdb->prepare(' AND (from_name LIKE %s OR to_name LIKE %s OR subject LIKE %s)', $like, $like, $like);
        }
        if ($packet && $mode !== '') {
            $filter .= ' AND (' . CM_FIDO_Mailbox::PACKET_INBOX_MODE . ')' . $wpdb->prepare(' = %s', $mode);
        }
        return [$filter, $sort === 'Oldest' ? 'ASC' : 'DESC', ['find'=>rawurlencode($search), 'mode'=>$mode, 'sort'=>$sort] + array_map('rawurlencode', self::listParams(true))];
    }

    private static function itemUrl(?string $key, array $args): ?string
    {
        if ($key === null) return null;
        $token = wp_create_nonce("cm-mail-view-{$args['owner']}-{$args['caller']}-{$args['guest']}-$key");
        return self::url(['item'=>$key, 'view_token'=>$token] + $args);
    }

    public static function inboxItemUrl(bool $packet, int $id, array $params): string
    {
        if (!$packet && empty($params['cm_fido_inbox_view'])) {
            $params['view_token'] = wp_create_nonce('cm-netmail-view-' . $id);
        }
        return add_query_arg($params, CM_FIDO_BBS_URL::url(($packet ? 'packet/personal/' : 'netmail/') . $id . '/'));
    }

    /** Seek on the same (receipt time, id) pair used for standalone inbox pagination. */
    public static function inboxReader(bool $packet, ?object $message, bool $audit): array
    {
        global $wpdb;
        [$filter, $direction, $params] = self::inboxFilters($packet, [], false);
        foreach ($packet ? ['paged','outbox_page'] : ['cm_fido_page','cm_fido_outbox_page'] as $name) {
            $page = absint(self::field($name));
            if ($page > 1) $params[$name] = $page;
        }
        if ($packet && current_user_can('manage_options') && self::field('outbox_view') === 'all') $params['outbox_view'] = 'all';
        if ($audit) $params[$packet ? 'view' : 'cm_fido_inbox_view'] = 'all';
        $back = add_query_arg($params, CM_FIDO_BBS_URL::url($packet ? 'packet/personal/' : 'netmail/'));
        $user = get_current_user_id();
        if (!$user || !$message || $audit) return [$back, null];

        if ($packet) {
            $table = CM_FIDO_Packet_Bulletins::deferred_table();
            $where = CM_FIDO_Packet_Users::personal_inbox_where($user, false);
            $unread = CM_FIDO_Packet_Users::without_personal_flag($user, 'read');
        } else {
            $table = CM_FIDO_Messages::table_name();
            $where = CM_FIDO_Messages::mailbox_predicate(false, ['user_id'=>$user, 'packet_id'=>0]);
            $unread = $wpdb->prepare(
                'terminal_read=0 AND NOT EXISTS (SELECT 1 FROM %i AS flags WHERE flags.user_id=%d AND flags.meta_key IN (CONCAT(%s,%i.id),CONCAT(%s,%i.id)))',
                $wpdb->usermeta, $user, '_cm_fido_box_read_if', $table, '_cm_fido_box_deleted_if', $table
            );
        }
        // Administrators may have opened another owner's message directly.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared inbox predicate and current ID.
        if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND $where", $table, $message->id))) return [$back, null];
        $links = [];
        foreach (['ASC','DESC'] as $order) {
            $op = $order === 'ASC' ? '>' : '<';
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared filters with fixed comparison and sort direction.
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed order/operator and prepared mailbox predicates.
            $id = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM %i WHERE $where $filter AND $unread
                 AND (received_at $op %s OR (received_at=%s AND id $op %d))
                 ORDER BY received_at $order, id $order LIMIT 1",
                $table, $message->received_at, $message->received_at, $message->id
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $links[] = $id ? self::inboxItemUrl($packet, (int)$id, $params) : null;
        }
        return [$back, $direction === 'DESC' ? $links : array_reverse($links)];
    }

    private static function messageTable(array $rows, bool $sent, array $args): void
    {
        foreach ($rows as $index => $row) {
            $key = $row['key'];
            if ($key[0] !== '#') {
                $rows[$index]['url'] = self::itemUrl($key, $args);
            }
        }
        self::renderTable($rows, $sent);
    }

    /** Keep the two sets of controls independent on pages with both lists. */
    public static function listParams(bool $sent): array
    {
        $params = [];
        foreach (['find','mode','sort'] as $field) {
            $key = ($sent ? 'out_' : '').$field;
            $value = self::field($key);
            if ($value !== '') $params[$key] = $value;
        }
        return $params;
    }

    public static function outboxFilters(bool $packet, array $hidden): array
    {
        global $wpdb;
        $search = self::field('out_find');
        $modes = $packet ? ['Packet','JS8'] : ['FTN'];
        $mode = self::field('out_mode');
        if (!in_array($mode, $modes, true)) $mode = '';
        $sort = self::field('out_sort') === 'Oldest' ? 'Oldest' : 'Newest';
        self::filters($hidden + self::listParams(false), $modes, $search, $mode, $sort, $packet ? 'packet-personal-outbox' : 'netmail-outbox');
        $filter = '';
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $filter = $packet
                ? $wpdb->prepare(' AND (from_callsign LIKE %s OR to_callsign LIKE %s OR subject LIKE %s)', $like, $like, $like)
                : $wpdb->prepare(' AND (from_name LIKE %s OR to_name LIKE %s OR recipient_address LIKE %s OR subject LIKE %s)', $like, $like, $like, $like);
        }
        if ($packet && $mode !== '') {
            $filter .= $mode === 'JS8' ? " AND LEFT(bid_key,4)='JS8-'" : " AND LEFT(bid_key,4)<>'JS8-'";
        }
        return [$filter, $sort === 'Oldest' ? 'ASC' : 'DESC'];
    }

    /** Each mailbox supplies its own authorized links and optional per-message controls. */
    public static function renderTable(array $rows, bool $sent = false, ?callable $actions = null): void
    {
        $headers = ['ID', 'Mode / route', $sent ? 'To' : 'From', 'Subject', 'Date and time', 'Status'];
        echo '<table class="mailbox-list" aria-label="'.($sent ? 'Sent and queued messages' : 'Messages').'"><thead><tr>';
        foreach ($headers as $heading) echo '<th scope="col">'.esc_html($heading).'</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $key = $r['key'];
            $subject = trim((string)$r['subject']) !== '' ? $r['subject'] : '(No subject)';
            $status = (string)$r['status'];
            $url = $r['url'] ?? '';
            $tone = match ($status) {
                'pending', 'queued', 'retry', 'unverified', 'sending', 'awaiting_direct', 'pending_mapping',
                'ready_local', 'awaiting_route', 'ready_route', 'in_transfer', 'deferred', 'held' => 'waiting',
                'failed', 'rejected', 'error' => 'error',
                'delivered', 'delivered_local', 'sent' => 'success',
                default => 'neutral',
            };
            ?>
            <tr class="<?php echo $r['seen'] ? 'is-read' : 'is-unread'; ?>">
                <td data-label="ID"><?php echo esc_html($key); ?></td>
                <td data-label="Mode / route"><?php echo esc_html(self::modeLabel($r)); ?></td>
                <td data-label="<?php echo $sent ? 'To' : 'From'; ?>"><?php echo esc_html($r['peer']); ?>
                    <?php if (!empty($r['address'])) : ?>
                        <small class="mailbox-detail"><?php echo esc_html($r['address']); ?></small>
                    <?php endif; ?>
                </td>
                <td data-label="Subject">
                    <?php if (!$r['seen']) echo '<span class="mailbox-unread">Unread</span> '; ?>
                    <?php if ($url !== '') : ?>
                        <a href="<?php echo esc_url($url); ?>"><?php echo esc_html($subject); ?></a>
                    <?php else : ?>
                        <?php echo esc_html($subject); ?>
                    <?php endif; ?>
                    <?php if (!empty($r['detail'])) : ?>
                        <small class="mailbox-detail"><?php echo esc_html($r['detail']); ?></small>
                    <?php endif; ?>
                </td>
                <td data-label="Date and time"><?php echo esc_html($r['origin_time'] ?? $r['stamp']); ?></td>
                <td data-label="Status"><span class="mailbox-state <?php echo esc_attr($tone); ?>"><?php
                    echo esc_html($r['status_label'] ?? ucfirst(str_replace('_', ' ', $status))); ?></span>
                    <?php if ($actions) $actions($r); ?>
                </td>
            </tr>
            <?php
        }
        echo '</tbody></table>';
    }

    private static function modeLabel(array $r): string
    {
        $port=$r['port']?' #'.$r['port']:'';
        if ($r['mode']==='Packet' && $r['port']) {
            $driver=CM_FIDO_KISS_Port_Settings::ports()[(int)$r['port']]['driver']??'';
            $port.=(int)$r['port']===1?' AX/IP':(['kiss'=>' KISS','agw'=>' BPQtoAGW','vara'=>' VARA HF'][$driver]??'');
        }
        if ($r['mode']==='Packet' && $r['key'][0]==='i' && $r['route']!=='') $port.=' via '.$r['route'];
        if (!empty($r['via'])) $port .= ' via '.$r['via'];
        return $r['mode'].$port;
    }

    public static function summary(array $r): string
    {
        return ($r['seen']?'':'* ').$r['key'].' ['.self::modeLabel($r).'] '.$r['peer'].' | '.$r['subject'].' | '.($r['origin_time'] ?? $r['stamp']).' '.$r['status'];
    }

    public static function indicatorLine(CM_FIDO_Mailbox $box): string
    {
        try {
            $counts=$box->indicators();
        } catch (RuntimeException $e) {
            return 'Unread Inbox and pending delivery: unavailable';
        }
        return self::formatIndicators($counts);
    }

    public static function formatIndicators(array $counts): string
    {
        return 'Unread Inbox: '.$counts['unread'].' of '.$counts['waiting'].' · Pending delivery: '.$counts['pending'];
    }

    public static function terminal(int $user,int $packet,string $input,bool $radio=false,int $accessPort=0,bool $structured=false): string|array
    {
        try {
            $box=new CM_FIDO_Mailbox($user,$packet,radio:$radio,accessPort:$accessPort);
            [$op,$rest]=array_pad(explode(' ',trim($input),2),2,'');
            $op=strtolower($op);
            if (in_array($op,['read','trash','restore'],true) && ($op!=='trash' || preg_match('/^[is]/i',$rest))) {
                $key=strtolower(trim($rest));
                if ($op==='read') {
                    $r=$box->open($key,true);
                    $heading = self::indicatorLine($box)."\n".self::summary($r)
                        .(!empty($r['scan'])?' Attachment scan: '.$r['scan']:'');
                    if ($structured) {
                        return ['heading'=>$heading, 'body'=>$r['body'], 'ansi_source'=>$r['ansi_source'] ?? null,
                            'unverified'=>!empty($r['is_unverified']), 'hint'=>"\n".CM_FIDO_Mail_Policy::WARNING];
                    }
                    return $heading."\n".CM_FIDO_ANSI::plain($r['body'])."\n".CM_FIDO_Mail_Policy::WARNING;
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
