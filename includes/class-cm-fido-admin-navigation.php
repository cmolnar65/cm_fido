<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Admin navigation only. Existing screens own their forms, access checks and load hooks. */
final class CM_FIDO_Admin_Navigation
{
    private const SECTIONS = [
        'dashboard'=>'Dashboard', 'station'=>'Station Setup', 'users'=>'Users & Security',
        'ports'=>'Ports & Radio', 'mail'=>'Mail & Forwarding', 'content'=>'Content & Services',
        'reports'=>'Reports & Logs', 'maintenance'=>'Maintenance & Recovery',
    ];

    // Task title, existing page suffix, search terms / help, optional target.
    // Settings targets select a card. Other targets are document fragments.
    private const TASKS = [
        'dashboard'=>[
            ['Worker status','worker-status','Check services, restart helpers, JS8Modem rig health and @ALLCALL.'],
            ['Station activity','packet-report','Live port status, AX/IP partners and traffic today.'],
            ['Delivery problems','fbb-recovery','Investigate retained claims and incomplete BIDs.'],
        ],
        'station'=>[
            ['Station identity','settings','Set the BBS name, sysop, location and primary AKA.','identity'],
            ['Enabled features','settings','Enable Amateur Radio Packet Mail to unlock radio ports and user settings.','packet-mail'],
            ['Packet identity','packet-mail-settings','Configure callsigns, welcome messages and public map reporting.'],
            ['Terminal preferences','terminal-settings','Web Terminal, session limits, ANSI login and colors.'],
            ['Terminal screen editor','terminal-screens','Edit layouts and menu entries.'],
            ['System information','settings','Inspect generated protocol values and timezone.','protocol-values'],
        ],
        'users'=>[
            ['User directory','packet-users','Packet profiles, callsigns, SSIDs, BBS users and SYSOP mail.'],
            ['Pending approvals','packet-users','Review new packet profiles and callsign requests.','bbs-profiles'],
            ['Account migration','packet-users','Analyze identities, review conflicts, process cards and inspect history.','bbs-accounts'],
            ['Import BPQ users','packet-users','LinBPQ identities and forwarding records.','bbs-import'],
            ['First-time users','terminal-settings','Configure registration and welcome rules.','bbs-registration'],
            ['FidoNet user mappings','settings','Map FTN recipients to WordPress accounts.','recipient-mappings'],
            ['Authentication & permissions','mail-security','Terminal passwords, administrator access, RF pickup and mode changes.','bbs-permissions'],
            ['Mailbox review','mail-security','Read-only oversight of personal mail by account, user or guest.'],
            ['Emergency operations','mail-security','Temporarily authorize Internet over RF for selected users and ports.','bbs-emergency'],
            ['Security audit','mail-security','Access logs, notifications and attachment scanning.','bbs-audit'],
        ],
        'ports'=>[
            ['AX/IP & NET/ROM','packet-ports','Port 1 UDP maps, link retries and NODES pacing.','bbs-port-1'],
            ['Telnet & SSH','packet-ports','Port 2 server and SSH bridge.','bbs-port-2'],
            ['Radio ports','packet-ports','Add or edit KISS, AX.25, BPQtoAGW, VARA, JS8Call and JS8Modem.','bbs-radio'],
            ['JS8 reporting','settings','PSK Reporter refresh interval.','packet-mail'],
            ['JS8 diagnostics','worker-status','Hamlib rig health, PTT and ALLCALL.'],
            ['APRS','aprs','Receive ports, weather transmissions and APRS settings.'],
            ['IP gateway','settings','BPQ IPv4 gateway.','ip-gateway'],
        ],
        'mail'=>[
            ['Packet delivery','packet-mail-settings','Mailbox settings, routing and bulletin policy.','bbs-delivery'],
            ['Forwarding partners','packet-forwarding','FBB B1 and B2, schedules, connect scripts and diagnostics.'],
            ['Internet email','packet-mail-settings','ISP mail, POP3 and SMTP.','cm-fido-isp-mail'],
            ['Winlink','packet-mail-settings','CMS, RMS and gateway settings.','bbs-winlink'],
            ['NNTP','packet-mail-settings','News server and reader settings.','bbs-nntp'],
            ['NTS traffic','nts','Manage National Traffic System messages.'],
            ['BinkP','settings','FidoNet transport configuration.','binkp'],
            ['Remote nodes','settings','FidoNet peer credentials and sessions.','node-credentials'],
            ['Netmail routes','settings','Route FTN mail to outbound peers.','outbound-routes'],
            ['Echomail areas','echomail','Manage groups, areas and AreaFix.'],
            ['Nodelist','settings','Maintain the FidoNet directory.','nodelist'],
            ['Poll a node','settings','Manually contact a FidoNet node.','nodelist-poll'],
            ['QWKnet configuration','qwknet','Manage hubs and peers.'],
            ['QWKnet exchange','qwknet-exchange','Review QWKnet exchange operations.'],
        ],
        'content'=>[
            ['World BBS Directory','bbs-directory','Review monthly F1OYP additions, changes and removals.'],
            ['Bulletins & microblog','js8-bulletin-areas','Manage JS8 bulletin areas and posts.'],
            ['File areas','files','Configure file distribution and receipts.'],
            ['Pending uploads','files','Review uploaded files.','bbs-uploads'],
            ['File distribution','files','Manually hatch a file.','bbs-hatch'],
            ['Doors','doors','Configure external BBS applications.'],
            ['Packet chat','packet-mail-settings','Chat and Convers settings.','bbs-chat'],
            ['Legacy bulletin pages','legacy-bulletins','Import LinBPQ articles and approve public groups.'],
        ],
        'reports'=>[
            ['Packet activity','packet-report','Ports, packet routes, AX/IP partners, bulletins and historical reports.'],
            ['Forwarding activity','packet-report','Select an FBB time window to inspect sessions and failures.','bbs-fbb'],
            ['RF transmission history','packet-report','Review queued requests, modem submissions and recorded RF outcomes.','bbs-rf-history'],
            ['Mail delivery','packet-report','Stored private mail by recipient.','bbs-delivery-report'],
            ['FidoNet activity','fidonet-report','Daily and historical netmail and echomail reports.'],
            ['Radio activity log','radio-archive','Search the radio archive.'],
            ['JS8 activity','worker-status','Modem health and ALLCALL counters.'],
            ['Bulletin trace','bulletin-trace','Trace routing history by BID.'],
        ],
        'maintenance'=>[
            ['Worker management','worker-status','Inspect services and restart selected workers.'],
            ['Worker resource history','worker-status','Sample service memory, CPU, tasks and socket use.','bbs-worker-resources'],
            ['Database diagnostics','database-diagnostics','Configure timing of selected database operations.'],
            ['Retention and cleanup','retention','Edit retention rules and preview eligible mail, files and log records.'],
            ['AX/IP inbound spool','packet-quarantine','Preview, review and archive frames in bulk.','axip-spool'],
            ['Bulletin quarantine','packet-quarantine','Review rejected messages and reasons.'],
            ['FBB recovery','fbb-recovery','Inspect failed sessions, checkpoints and retained send intents.'],
            ['Housekeeping','packet-report','Inspect cleanup activity and policies.','bbs-housekeeping'],
            ['FidoNet retention','settings','Netmail and echomail cleanup.','ftn-retention'],
            ['Shared retention','settings','Packet and BinkP file logs and safe spools.','shared-retention'],
            ['Packet retention','packet-mail-settings','Packet messages, bulletin delivery, BID and NTS expiry.','bbs-delivery'],
            ['Mailbox trash','mail-security','Personal mail restore window.','bbs-audit'],
            ['Import & migration','packet-users','Import legacy BPQ accounts and forwarding data.','bbs-import'],
            ['Radio log retention','packet-ports','Each radio port has its own archive policy.','bbs-radio'],
            ['File recovery','files','Legacy TIC provenance and file echo receipts.'],
        ],
    ];

    private const STEPS = [
        'Identify the station'=>['Station identity','Packet identity'],
        'Choose services'=>['Enabled features','APRS','Internet email','Winlink','NNTP','Doors','Packet chat','File areas','Radio ports','QWKnet configuration','BinkP'],
        'Set access rules'=>['First-time users','Authentication & permissions','User directory'],
        'Configure ports'=>['AX/IP & NET/ROM','Telnet & SSH','Radio ports'],
        'Choose mail networks'=>['Packet delivery','Forwarding partners','BinkP','Remote nodes','Netmail routes','QWKnet configuration'],
        'Verify workers'=>['Worker status','Packet activity'],
        'Review the station'=>['System information','Emergency operations','Shared retention','Housekeeping'],
    ];

    private static array $pages = [];

    public static function init(): void
    {
        require_once __DIR__.'/class-cm-fido-support-bundle.php';
        CM_FIDO_Support_Bundle::init();
        require_once __DIR__.'/class-cm-fido-config-backup.php';
        CM_FIDO_Config_Backup::init();
        add_action('admin_menu', [self::class,'register'], 100);
        add_action('admin_head', [self::class,'sidebar']);
        add_filter('submenu_file', [self::class,'highlight']);
        add_action('admin_enqueue_scripts', [self::class,'assets']);
        add_action('all_admin_notices', [self::class,'navigation']);
    }

    private static function slug(string $section): string
    {
        return 'cm-fido-admin-'.$section;
    }

    public static function register(): void
    {
        global $submenu;
        if (!current_user_can('manage_options')) return;
        $parent = CM_FIDO_Settings::PAGE_SLUG;
        self::$pages = [];
        foreach ($submenu[$parent] ?? [] as $row) {
            self::$pages[$row[2]] = wp_strip_all_tags($row[0]);
        }
        foreach (self::SECTIONS as $key=>$title) {
            add_submenu_page($parent, $title, $title, 'manage_options', self::slug($key),
                static function () use ($key): void { self::render($key); });
        }
    }

    // Wait until WordPress has resolved permissions, title, load hooks and page assets.
    public static function sidebar(): void
    {
        foreach (self::TASKS as $tasks) {
            foreach ($tasks as $task) {
                remove_submenu_page(CM_FIDO_Settings::PAGE_SLUG, 'cm-fido-'.$task[1]);
            }
        }
    }

    private static function query(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation selectors.
        return is_string($_GET[$key] ?? null) ? sanitize_key(wp_unslash($_GET[$key])) : '';
    }

    private static function section(): string
    {
        global $plugin_page;
        if (!current_user_can('manage_options')) return '';
        foreach (self::SECTIONS as $key=>$title) {
            if ($plugin_page === self::slug($key)) return $key;
        }
        if (!isset(self::$pages[$plugin_page ?? ''])) return '';
        $matches = [];
        $preferred = self::query('bbs_section');
        $card = self::query('card');
        $cardSection = null;
        foreach (self::TASKS as $key=>$tasks) {
            foreach ($tasks as $task) {
                if ($plugin_page !== 'cm-fido-'.$task[1]) continue;
                if ($key === $preferred) return $key;
                if ($task[1]==='settings' && $card===($task[3]??'')) $cardSection ??= $key;
                $matches[] = $key;
            }
        }
        if ($cardSection) return $cardSection;
        if (!$matches) return '';
        return match ($plugin_page) {
            'cm-fido-packet-report'=>'reports', 'cm-fido-fbb-recovery'=>'maintenance',
            'cm-fido-packet-mail-settings'=>'mail',
            default=>$matches[0],
        };
    }

    public static function highlight($file)
    {
        $key = self::section();
        return $key ? self::slug($key) : $file;
    }

    public static function assets(): void
    {
        $key = self::section();
        if (!$key) return;
        if (function_exists('get_current_screen') && ($screen = get_current_screen())) {
            $screen->add_help_tab(['id'=>'cm-fido-section', 'title'=>self::SECTIONS[$key], 'content'=>self::help($key)]);
        }
        wp_enqueue_style('cm-fido-admin-nav', CM_FIDO_URL.'assets/admin-navigation.css', [], CM_FIDO_VERSION);
        wp_enqueue_script('cm-fido-admin-nav', CM_FIDO_URL.'assets/admin-navigation.js', [], CM_FIDO_VERSION, true);
    }

    private static function url(string $key, array $args=[]): string
    {
        return add_query_arg(['page'=>self::slug($key)]+$args, admin_url('admin.php'));
    }

    private static function link(string $url,string $title): string
    {
        return '<a href="'.esc_url($url).'">'.esc_html($title).'</a>';
    }

    private static function task(string $key,array $task): string
    {
        [$title,$page,$help] = $task;
        $slug = 'cm-fido-'.$page;
        $target = $task[3] ?? '';
        $disabled = !isset(self::$pages[$slug]);
        if ($disabled) {
            $slug = CM_FIDO_Settings::PAGE_SLUG;
            $target = 'packet-mail';
            $help = 'Packet Mail is off. Enable it in Station Setup to access this screen.';
        }
        $args = ['page'=>$slug,'bbs_section'=>$disabled?'station':$key];
        if (!$disabled && $page==='packet-users' && $target) {
            $args['view']=match ($target) {
                'bbs-import'=>'tools','bbs-accounts'=>'migration',default=>'pending'
            };
        }
        if ($slug===CM_FIDO_Settings::PAGE_SLUG && $target) {
            $args['card']=$target;
            $target='cm-fido-'.$target;
        }
        $url = add_query_arg($args,admin_url('admin.php')).($target?'#'.$target:'');
        $old = self::$pages['cm-fido-'.$page] ?? $page;
        return '<li data-original="'.esc_attr($old.' '.($disabled?$task[2]:'')).'">'.self::link($url,$title)
            .'<span>'.esc_html($help).'</span></li>';
    }

    private static function items(array $keys, array $titles=[]): string
    {
        $html='';
        foreach ($keys as $key) {
            foreach (self::TASKS[$key] as $task) {
                if (!$titles || in_array($task[0],$titles,true)) $html.=self::task($key,$task);
            }
        }
        return $html;
    }

    private static function help(string $key): string
    {
        $section = CM_FIDO_Help_Registry::sections()[$key];
        $html = '<p>'.esc_html(array_shift($section)).'</p>';
        $topics = CM_FIDO_Help_Registry::topics(true);
        foreach ($section as $slug) {
            $html .= '<p>'.self::link(CM_FIDO_BBS_URL::url('help/'.$slug.'/'), $topics[$slug]['title'])
                .' &mdash; '.esc_html($topics[$slug]['summary']).'</p>';
        }
        return $html.self::link(CM_FIDO_BBS_URL::url('help/'), 'Search all help');
    }

    public static function navigation(): void
    {
        global $plugin_page;
        $key = self::section();
        if (!$key) return;
        $until = (int)(CM_FIDO_Mail_Policy::settings()['until'] ?? 0);
        echo '<div class="wrap bbs-admin">';
        if ($until > time()) {
            echo '<div class="notice notice-warning inline"><p>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-mail-security#bbs-emergency'),
                'Emergency operations active until '.wp_date('M j, Y H:i T',$until))).'</p></div>';
        }
        echo '<p><small>'.esc_html(CM_FIDO_Build::display()).'</small></p>';
        echo '<nav aria-label="Anything Goes BBS"><strong>Anything Goes BBS</strong>';
        if (current_user_can('manage_options')) {
            echo '<a href="'.esc_url(CM_FIDO_Menu_Standard::url('ops')).'">← Sysop</a>';
        }
        foreach (self::SECTIONS as $id=>$label) {
            echo '<a '.($key===$id?'aria-current="page" ':'').'href="'.esc_url(self::url($id)).'">'.esc_html($label).'</a>';
        }
        echo '</nav><details class="bbs-find"><summary>Find a setting or former menu item</summary>
            <label>Search all sections <input type="search" autocomplete="off" placeholder="Try SMTP, Hamlib or spool"></label>
            <span role="status"></span>';
        foreach (self::SECTIONS as $id=>$label) {
            echo '<section><h2>'.esc_html($label).'</h2><ul>'.wp_kses_post(self::items([$id])).'</ul></section>';
        }
        echo '</details>';
        echo '<details><summary>Help for '.esc_html(self::SECTIONS[$key]).'</summary>'.wp_kses_post(self::help($key)).'</details>';
        if ($plugin_page !== self::slug($key)) {
            echo '<p>'.wp_kses_post(self::link(self::url($key),self::SECTIONS[$key])).' / '.esc_html(self::$pages[$plugin_page]).'</p>';
            echo '<details><summary>Related tasks</summary><ul>'.wp_kses_post(self::items([$key])).'</ul></details>';
        }
        echo '</div>';
    }

    private static function render(string $key): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        echo '<div class="wrap bbs-admin"><h1>'.esc_html(self::SECTIONS[$key]).'</h1>';
        if ($key==='dashboard') self::dashboard();
        if ($key==='users') {
            echo '<p>Review users and callsigns in the directory. Open Permissions on a profile to edit that user’s scope. Emergency access expires automatically.</p>';
        }
        if ($key==='station') {
            self::wizard();
            self::features();
            require_once __DIR__.'/class-cm-fido-config-checks.php';
            CM_FIDO_Config_Checks::render();
        }
        if ($key==='ports' && isset(self::$pages['cm-fido-packet-ports'])) self::ports();
        if ($key==='reports') self::reports();
        if ($key==='mail') self::mail();
        if ($key==='maintenance') {
            echo '<p>Review the queue and recovery state before moving files. A preview does not change delivery records.</p>';
            CM_FIDO_Support_Bundle::render();
            CM_FIDO_Config_Backup::render();
        }
        echo '<h2>Tasks</h2><ul>'.wp_kses_post(self::items([$key])).'</ul></div>';
    }

    private static function wizard(): void
    {
        $step = (int)self::query('bbs_step');
        if ($step < 1 || $step > count(self::STEPS)) {
            echo '<p>'.wp_kses_post(self::link(self::url('station',['bbs_step'=>1]),'Start optional guided setup')).'</p>';
            return;
        }
        $name = array_keys(self::STEPS)[$step-1];
        echo '<section class="bbs-guide"><h2>'.esc_html("Step $step of 7 · $name").'</h2>
            <p>Open the settings you need in a new tab. Save on each screen, then return here. Skip services you do not operate.</p>
            <ul>'.wp_kses_post(self::items(array_keys(self::SECTIONS),self::STEPS[$name])).'</ul><nav aria-label="Guided setup">';
        if ($step>1) echo wp_kses_post(self::link(self::url('station',['bbs_step'=>$step-1]),'Previous'));
        echo $step===7 ? wp_kses_post(self::link(self::url('dashboard'),'Finish and view dashboard'))
            : wp_kses_post(self::link(self::url('station',['bbs_step'=>$step+1]),'Next or skip'));
        echo wp_kses_post(self::link(self::url('station'),'Leave guide')).'</nav></section>';
    }

    private static function features(): void
    {
        $nntp = get_option('cm_fido_nntp',[]);
        $winlink = get_option('cm_fido_winlink',[]);
        $packet = get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        $features = [
            'Packet Mail'=>isset(self::$pages['cm-fido-packet-ports']),
            'APRS'=>CM_FIDO_APRS::enabled(),
            'File areas'=>CM_FIDO_Files::enabled(),
            'Doors'=>in_array(true,array_column(CM_FIDO_Door_Settings::settings(),'enabled'),true),
            'Chat'=>!empty($packet['chat_enabled']),
            'Convers'=>!empty($packet['convers_enabled']),
            'Internet mail'=>!empty(get_option('cm_fido_isp_settings',[])['enabled']),
            'NNTP'=>!empty($nntp['port']) || !empty($nntp['tls_port']),
            'Winlink'=>!empty($winlink['poll']) || !empty($winlink['outbound']) || !empty($winlink['gateway']) || !empty($winlink['sync']),
        ];
        echo '<h2>Service configuration</h2><p>Saved settings only. Check Worker Status for running services.</p><p>';
        foreach ($features as $label=>$on) echo '<strong>'.esc_html($label).'</strong> '.($on?'On':'Off').' &nbsp; ';
        echo '</p><details><summary>Configure individual services</summary><ul>'
            .wp_kses_post(self::items(['station','mail','ports','content'],self::STEPS['Choose services'])).'</ul></details>';
    }

    private static function dashboard(): void
    {
        global $wpdb;
        $station = get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        echo '<h2>'.esc_html(($station['bbs_name']??'') ?: 'Set your station identity').'</h2><p>'
            .wp_kses_post(self::link(self::url('station',['bbs_step'=>1]),'Guided setup')).' · '
            .wp_kses_post(self::link(self::url('maintenance'),'Review queues and recovery')).'</p>';
        echo '<h2>Items to review</h2><ul>';
        $checks = [
            ['Pending profiles','users','packet-users',$wpdb->prefix.'cm_fido_packet_users','approval_status','pending','&view=pending#bbs-profiles'],
            ['Quarantined bulletins','maintenance','packet-quarantine',CM_FIDO_Packet_Bulletins::quarantine_table(),'message_type','B',''],
            ['Failed netmail','reports','fidonet-report',$wpdb->prefix.'cm_fido_outbox','status','failed',''],
        ];
        if (CM_FIDO_Files::enabled()) {
            $checks[]=['Pending uploads','content','files',$wpdb->prefix.'cm_fido_file_entries','status','pending','#bbs-uploads'];
        }
        if (get_option('cm_fido_fbb_recovery_schema')==='1') {
            $checks[]=['Uncertain FBB transfers','maintenance','fbb-recovery',$wpdb->prefix.'cm_fido_fbb_recovery','state','uncertain','&pending=1'];
        }
        foreach ($checks as [$label,$section,$page,$table,$column,$value,$anchor]) {
            if (!isset(self::$pages['cm-fido-'.$page])) continue;
            // Bound dashboard reads, including sites with large retained queues.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count capped at 100.
            $rows = $wpdb->get_col($wpdb->prepare('SELECT 1 FROM %i WHERE %i=%s LIMIT 100',$table,$column,$value));
            $count = $wpdb->last_error ? 'Unknown' : (count($rows)===100?'100+':(string)count($rows));
            echo '<li>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-'.$page.'&bbs_section='.$section.$anchor),$label)).' · '.esc_html($count).'</li>';
        }
        echo '</ul><p>'.esc_html(CM_FIDO_Worker_Report::restartHelperMessage()).'</p>';
        require_once __DIR__.'/class-cm-fido-worker-status.php';
        $services = get_transient('cm_fido_admin_services');
        if (!is_array($services)) {
            $services = CM_FIDO_Worker_Status::service_states() ?? [];
            set_transient('cm_fido_admin_services',$services,60);
        }
        self::stationHealth($services);
        CM_FIDO_Station_Alerts::render();
        CM_FIDO_Queue_Alerts::render(CM_FIDO_Station_Alerts::settings());
        if (isset(self::$pages['cm-fido-packet-ports'])) self::forwarding();
        echo '<h2>Workers</h2><p>Service status refreshes every minute. Open Worker Status for current details.</p>';
        if (!$services) echo '<p>Service status unavailable on this host.</p>';
        else {
            echo '<ul>';
            foreach ($services as $name=>$state) {
                echo '<li>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-worker-status'),$name)).' · '.esc_html(implode(' / ',$state)).'</li>';
            }
            echo '</ul>';
        }
        echo '<h2>Recent activity</h2><p>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-packet-report&fbb_minutes=90#bbs-fbb'),'FBB sessions in the last 90 minutes'))
            .' · '.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-fidonet-report'),'FidoNet today'))
            .' · '.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-radio-archive'),'Radio log')).'</p>';
        if (isset(self::$pages['cm-fido-packet-ports'])) self::ports();
        else echo '<p>Packet Mail is off. '.wp_kses_post(self::link(self::url('station'),'Configure services')).'</p>';
    }

    private static function stationHealth(array $services): void
    {
        require_once __DIR__.'/class-cm-fido-station-health.php';
        $summary = CM_FIDO_Station_Health::assess($services ?: null, CM_FIDO_KISS_Port_Settings::ports(),
            CM_FIDO_KISS_Port_Settings::liveStatus(), (array)get_option('cm_fido_packet_forwarding_status',[]),
            CM_FIDO_Station_Health::queueTotals(), time(), (array)get_option('cm_fido_isp_worker_status',[]));
        $targets = [
            'worker-status'=>'cm-fido-worker-status', 'ports'=>'cm-fido-admin-ports',
            'fbb-recovery'=>'cm-fido-fbb-recovery', 'mail'=>'cm-fido-admin-mail#bbs-delivery-queues', 'isp'=>'cm-fido-packet-mail-settings#cm-fido-isp-mail',
        ];
        echo '<section aria-labelledby="bbs-station-health"><h2 id="bbs-station-health">Station health · '
            .esc_html(ucfirst($summary['overall'])).'</h2><p>Live snapshots and current queue totals; unknown means a source could not be verified.</p><ul>';
        foreach ($summary['items'] as [$label, $state, $detail, $target]) {
            [$page,$fragment]=array_pad(explode('#',$targets[$target],2),2,'');
            $url=admin_url('admin.php?page='.$page).($fragment!==''?'#'.$fragment:'');
            echo '<li><strong>'.wp_kses_post(self::link($url, $label)).'</strong> · '
                .esc_html(ucfirst($state)).' · '.esc_html($detail).'</li>';
        }
        echo '</ul></section>';
    }

    /** The worker owns these counters. A spool file is not necessarily an error. */
    private static function forwarding(): void
    {
        $snapshot = get_option('cm_fido_packet_forwarding_status',[]);
        $health = $snapshot['axip'] ?? [];
        $at = (int)($snapshot['published_at'] ?? 0);
        echo '<h2>AX/IP forwarding</h2>';
        $recovery = admin_url('admin.php?page=cm-fido-fbb-recovery');
        if (!$health || $at < time()-45) {
            echo '<p>No recent AX/IP heartbeat. '.wp_kses_post(self::link($recovery,'Check Port 1 health')).'</p>';
            return;
        }
        $spool = $health['spool'] ?? [];
        $pending = $health['pending'] ?? [];
        $review = $health['recovery'] ?? [];
        echo '<p>Worker snapshot · '.esc_html(wp_date('M j, H:i:s T',$at)).'</p><ul>';
        if (isset($spool['files'])) {
            echo '<li>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-packet-quarantine#axip-spool'),'AX/IP inbound spool'))
                .'<span>'.(int)$spool['files'].' files in total</span></li>';
        }
        echo '<li>'.wp_kses_post(self::link($recovery.'&pending=1','FBB recovery'))
            .'<span>Pending claims · '.(int)($pending['claim']??0).' / Blocked sends · '.(int)($pending['intent']??0).'</span>'
            .'<span>Flagged at startup · '.(int)($review['review']??0).'</span></li>';
        $alerts = ['unmapped'=>'No enabled MAP','blocked_mode_required'=>'Blocked mode required','retry_backoff'=>'Retry cooldown'];
        foreach (($snapshot['partners']??[]) as $call=>$entry) {
            $state = $entry['state']??'';
            if (!isset($alerts[$state])) continue;
            echo '<li>'.wp_kses_post(self::link(add_query_arg('peer',$entry['peer']??$call,$recovery),(string)$call))
                .'<span>'.esc_html($alerts[$state]).'</span></li>';
        }
        echo '</ul>';
        if (($spool['files']??0)>=9000 || ($spool['bytes']??0)>=0.9*67108864 || !empty($health['storage_errors'])
            || (is_numeric($health['free_bytes']??null) && $health['free_bytes']<67108864)) {
            echo '<p role="alert">'.wp_kses_post(self::link($recovery,'Check AX/IP storage and free space before resuming forwarding.')).'</p>';
        }
        $history = [];
        foreach (($snapshot['history']??[]) as $peer=>$entry) {
            if (!empty($entry['transferred_at'])) $history[$peer]=(int)$entry['transferred_at'];
        }
        arsort($history,SORT_NUMERIC);
        if (!$history) return;
        echo '<h3>Last transfer by peer</h3><ul>';
        foreach (array_slice($history,0,5,true) as $peer=>$when) {
            $url = add_query_arg(['page'=>'cm-fido-packet-report','fbb_peer'=>$peer,'fbb_minutes'=>1440],admin_url('admin.php'));
            echo '<li>'.wp_kses_post(self::link($url.'#bbs-fbb',(string)$peer)).'<span>'.esc_html(wp_date('M j, Y H:i T',$when)).'</span></li>';
        }
        echo '</ul>';
    }

    private static function ports(): void
    {
        $snapshot = CM_FIDO_KISS_Port_Settings::liveStatus();
        echo '<h2>Configured ports</h2><table class="widefat striped"><thead><tr><th>Port</th><th>Service</th><th>Modem snapshot</th><th>Inspect</th></tr></thead><tbody>';
        $ports = [1=>['driver'=>'AX/IP'],2=>['driver'=>'Telnet']] + CM_FIDO_KISS_Port_Settings::ports();
        foreach ($ports as $number=>$port) {
            $driver = $port['driver']??'kiss';
            $name = ['js8'=>'JS8Call','js8net'=>'JS8Net','js8modem'=>'JS8Modem','agw'=>'BPQtoAGW','vara'=>'VARA','kiss'=>'KISS'][$driver] ?? $driver;
            $state = 'See Packet Report';
            $monitor = admin_url('admin.php?page=cm-fido-packet-report');
            if ($number>2) {
                $live = CM_FIDO_KISS_Port_Status::current($port,$snapshot);
                $state = CM_FIDO_KISS_Port_Status::stateLabel($port,$live);
                $monitor = CM_FIDO_Radio_Archive_Admin::filterUrl((int)$number);
            }
            echo '<tr><th scope="row">'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-packet-ports#bbs-port-'.(int)$number),'Port '.$number))
                .'</th><td>'.esc_html(trim($name.' '.($port['id']??''))).'</td><td>'.esc_html($state).'</td><td>'
                .wp_kses_post(self::link($monitor,$number>2?'Activity log':'Packet Report')).'</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function mail(): void
    {
        require_once __DIR__.'/class-cm-fido-delivery-overview.php';
        CM_FIDO_Delivery_Overview::render();
        echo '<p>'.wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-packet-report#bbs-delivery-report'),'Stored personal mail'));
        echo '</p><p>'.wp_kses_post(self::link(self::url('reports'),'Delivery and forwarding reports')).' · '
            .wp_kses_post(self::link(self::url('maintenance'),'Troubleshoot delivery')).'</p>';
    }

    private static function reports(): void
    {
        echo '<h2>FBB activity</h2><nav aria-label="FBB time window">';
        require_once __DIR__.'/class-cm-fido-fbb-activity.php';
        foreach (CM_FIDO_FBB_Activity::WINDOWS as $minutes=>$title) {
            echo wp_kses_post(self::link(admin_url('admin.php?page=cm-fido-packet-report&fbb_minutes='.$minutes.'#bbs-fbb'),$title));
        }
        echo '</nav>';
    }
}
