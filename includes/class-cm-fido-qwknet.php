<?php
defined('ABSPATH') || exit;

/** Opt-in Synchronet HTTPS QWKnet node exchange, manual or hourly WordPress Cron. */
final class CM_FIDO_QWKNet
{
    public const POLL_HOOK = 'cm_fido_qwknet_poll_hourly';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('init', [self::class, 'schedule']);
        add_action('init', [self::class, 'serve'], 20);
        add_action('admin_menu', [self::class, 'mail_menu']);
        add_action(self::POLL_HOOK, [self::class, 'scheduled_poll']);
    }

    /** Scheduling does not contact any hub. Each callback rechecks the current opt-in. */
    public static function schedule(): void
    {
        $enabled = false;
        foreach (self::hubs() as $id => $config) {
            if (is_string($id) && is_array($config) && ($config['auto_poll'] ?? false) === true) { $enabled = true; break; }
        }
        if ($enabled && !wp_next_scheduled(self::POLL_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::POLL_HOOK);
        } elseif (!$enabled && wp_next_scheduled(self::POLL_HOOK)) {
            wp_clear_scheduled_hook(self::POLL_HOOK);
        }
    }

    public static function scheduled_poll(): void
    {
        foreach (self::hubs() as $id => $config) {
            if (!is_string($id) || !preg_match('/^[A-Z0-9]{1,8}$/D', $id) || !is_array($config)
                || ($config['auto_poll'] ?? false) !== true) { continue; }
            try { $notice = self::poll($id, true); }
            catch (Throwable $error) { $notice = $error instanceof RuntimeException ? $error->getMessage() : 'Scheduled poll failed.'; }
            update_option('cm_fido_qwknet_last_' . strtolower($id), ['time' => gmdate('Y-m-d H:i:s'), 'notice' => $notice], false);
        }
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('QWKnet', 'anything-goes-bbs'), __('QWKnet', 'anything-goes-bbs'),
            'manage_options', 'cm-fido-qwknet', [self::class, 'page']);
    }

    public static function mail_menu(): void
    {
        $mail = add_users_page(__('QWKnet private mail', 'anything-goes-bbs'), __('QWKnet mail', 'anything-goes-bbs'),
            'read', 'cm-fido-qwknet-mail', [self::class, 'exchange_page']);
        $exchange = add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('QWKnet exchange', 'anything-goes-bbs'), __('QWKnet exchange', 'anything-goes-bbs'),
            'manage_options', 'cm-fido-qwknet-exchange', [self::class, 'exchange_page']);
        foreach ([$mail, $exchange] as $hook) { if ($hook) { add_action('load-' . $hook, [self::class, 'exchange_action']); } }
    }

    private static function peers(): array
    {
        $keys = [];
        foreach (array_keys(self::hubs()) as $peer) {
            if (is_string($peer) && preg_match('/^[A-Z0-9]{1,8}$/D', $peer)) { $keys[] = $peer; }
        }
        foreach (array_keys((array) (self::server()['nodes'] ?? [])) as $peer) {
            if (is_string($peer) && preg_match('/^[A-Z0-9]{1,8}$/D', $peer)) { $keys[] = 'serve-' . $peer; }
        }
        return $keys;
    }

    private static function peer_config(string $key): array
    {
        return str_starts_with($key, 'serve-') ? self::server_configuration(substr($key, 6)) : self::configuration($key);
    }

    public static function mailConfigured(): bool
    {
        return self::peers() !== [];
    }

    /** Queue metadata for station administration. Never loads routes, credentials or message bodies into rows. */
    public static function deliveryRecords(): array
    {
        $rows = [];
        foreach (self::peers() as $peer) {
            $state = CM_FIDO_QWKNet_Exchange::state($peer);
            foreach ($state['out'] as $id=>$record) {
                $rows[] = ['id'=>(string)$id,'state'=>'queued','peer'=>$peer,
                    'stamp'=>(string)($record['date'] ?? ''),'transport'=>'QWKnet exchange'];
            }
        }
        return $rows;
    }

    public static function hasAlias(int|string $owner): bool
    {
        foreach (self::peers() as $peer) {
            try { $config = self::peer_config($peer); } catch (RuntimeException $e) { continue; }
            if (CM_FIDO_QWKNet_Exchange::alias($config,$owner) !== '') return true;
        }
        return false;
    }

    public static function mailboxItems(int|string $user,bool $sent,bool $review): Generator
    {
        foreach (self::peers() as $peer) {
            try { $config=self::peer_config($peer); } catch (RuntimeException $e) { continue; }
            if (!$review && CM_FIDO_QWKNet_Exchange::alias($config,$user)==='') continue;
            $state=CM_FIDO_QWKNet_Exchange::state($peer);
            if ($sent) $state['sent']=(array)get_option('cm_fido_qnet_sent_'.strtolower($peer).'_'.$user,[]);
            foreach ($sent?['out','sent']:['in'] as $folder) {
                foreach ($state[$folder]??[] as $id=>$item) {
                    if ($item['type']!=='mail' || $item['owner']!==$user) continue;
                    yield ['key'=>($sent?'sq':'iq').substr(hash('sha256',$peer.':'.$id),0,24),
                        'mode'=>'QWKnet','route'=>$peer,'port'=>0,'subject'=>$item['subject'],'body'=>$item['body'],
                        'peer'=>$item[$sent?'recipient':'sender'],'stamp'=>$item['date']??'','seen'=>$sent,
                        'status'=>['in'=>'received','out'=>'queued','sent'=>'accepted'][$folder]];
                }
            }
        }
    }

    public static function mailboxSend(int|string $user,string $address,string $subject,string $body): bool
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',is_int($user)?$user:0,'QWKnet',0,null,is_string($user)?(int)substr($user,7):0)) return false;
        [$key,$to]=array_pad(explode('/',$address,2),2,'');
        if (!in_array($key,self::peers(),true) || strlen($subject)>128 || strlen($body)>60000
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,24}(?:@[A-Z0-9]{1,8})?$/iD',$to)) return false;
        $config=self::peer_config($key);
        $alias=CM_FIDO_QWKNet_Exchange::alias($config,$user);
        if ($alias==='' || (!empty($config['server']) && str_contains($to,'@'))) return false;
        $lock=self::lock($key);
        try {
            CM_FIDO_QWKNet_Exchange::queue($key,['type'=>'mail','owner'=>$user,'sender'=>$alias,'recipient'=>$to,
                'subject'=>sanitize_text_field($subject),'body'=>sanitize_textarea_field($body),'date'=>gmdate('Y-m-d H:i:s'),
                'msgid'=>'<'.bin2hex(random_bytes(16)).'@'.strtolower($config['node']).'>']);
        } finally { self::unlock($lock); }
        return true;
    }

    private static function field(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exchange_action verifies the nonce first. Each field is validated by its consumer, including raw Synchronet voting records.
        return is_string($_POST[$name] ?? null) ? wp_unslash($_POST[$name]) : '';
    }

    public static function exchange_action(): void
    {
        if (!current_user_can('read')) { return; }
        $admin = current_user_can('manage_options') && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) === 'cm-fido-qwknet-exchange';
        $user = get_current_user_id();
        $keys = self::peers();
        $notice = '';
        if (isset($_POST['qnet_action'])) {
            check_admin_referer('cm_fido_qnet_exchange');
            $key = self::field('qnet_peer');
            $lock = null;
            try {
                if (!in_array($key, $keys, true)) { throw new RuntimeException('Unknown QWKnet peer.'); }
                $config = self::peer_config($key);
                $alias = CM_FIDO_QWKNet_Exchange::alias($config, $user);
                if (!$admin && $alias === '') { throw new RuntimeException('Private federation mail is not enabled for this account.'); }
                $lock = self::lock($key);
                $op = self::field('qnet_action');
                if ($op === 'mail' && $alias !== '') {
                    if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',is_int($user)?$user:0,'QWKnet',0,null,is_string($user)?(int)substr($user,7):0)) throw new RuntimeException('QWKnet sending disabled.');
                    $to = trim(self::field('recipient')); $subject = sanitize_text_field(self::field('subject'));
                    $body = sanitize_textarea_field(self::field('body'));
                    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,24}(?:@[A-Z0-9]{1,8})?$/iD', $to)
                        || (!empty($config['server']) && str_contains($to, '@')) || $subject === '' || strlen($subject) > 128
                        || trim($body) === '' || strlen($body) > 60000) { throw new RuntimeException('Invalid private message.'); }
                    CM_FIDO_QWKNet_Exchange::queue($key, ['type' => 'mail', 'owner' => $user, 'sender' => $alias,
                        'recipient' => $to, 'subject' => $subject, 'body' => $body, 'date' => gmdate('Y-m-d H:i:s'),
                        'msgid' => '<' . bin2hex(random_bytes(16)) . '@' . strtolower($config['node']) . '>']);
                    $notice = 'Private message queued for the next packet.';
                } elseif ($op === 'file' && $admin && $config['exchange_files']) {
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Check the original PHP upload path with is_uploaded_file and validate the network filename and size below.
                    $upload = $_FILES['network_file'] ?? [];
                    $path = $upload['tmp_name'] ?? ''; $name = $upload['name'] ?? '';
                    if (!is_string($path) || !is_uploaded_file($path) || !is_string($name)
                        || !CM_FIDO_QWKNet_Exchange::file_name($name) || filesize($path) > 2 * 1048576) {
                        throw new RuntimeException('Invalid network file (maximum 2 MiB).');
                    }
                    $data = file_get_contents($path);
                    if ($data === false || $data === '') { throw new RuntimeException('Could not read network file.'); }
                    CM_FIDO_QWKNet_Exchange::queue($key, ['type' => 'file', 'name' => $name, 'data' => base64_encode($data)]);
                    $notice = 'File queued for the next packet.';
                } elseif ($op === 'vote' && $admin && $config['exchange_votes']) {
                    $data = self::field('event');
                    if (strlen($data) > 32768) { throw new RuntimeException('Voting data too large.'); }
                    $events = CM_FIDO_QWK_Codec::network_votes($data);
                    if (count($events) !== 1) { throw new RuntimeException('Enter exactly one Synchronet voting event.'); }
                    $event = reset($events);
                    $conference = (int) ($event['fields']['conference'] ?? 0);
                    if (!isset($config['areas'][$conference])) { throw new RuntimeException('Voting conference is not mapped.'); }
                    CM_FIDO_QWKNet_Exchange::queue($key, ['type' => 'vote', 'conference' => $conference, 'event' => $event]);
                    $notice = 'Voting event queued for the next packet.';
                } elseif ($op === 'remove') {
                    CM_FIDO_QWKNet_Exchange::remove($key, self::field('item'), $user, $admin);
                    $notice = 'Item removed.';
                } elseif ($op === 'download' && $admin) {
                    $item = CM_FIDO_QWKNet_Exchange::state($key)['in'][self::field('item')] ?? null;
                    if (!$item || $item['type'] !== 'file') { throw new RuntimeException('File unavailable.'); }
                    $bytes = base64_decode($item['data'], true);
                    if ($bytes === false) { throw new RuntimeException('File damaged.'); }
                    self::unlock($lock); $lock = null;
                    nocache_headers(); header('Content-Type: application/octet-stream');
                    header('X-Content-Type-Options: nosniff');
                    header('Content-Disposition: attachment; filename="' . $item['name'] . '"');
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary attachment or QWK response with a fixed byte length. HTML escaping corrupts the payload.
                    header('Content-Length: ' . strlen($bytes)); echo $bytes; exit;
                } else { throw new RuntimeException('Exchange action is not authorized.'); }
            } catch (RuntimeException $error) { $notice = $error->getMessage(); }
            finally { if ($lock !== null) { self::unlock($lock); } }
        }
        if (isset($_POST['qnet_action'])) {
            set_transient('cm_fido_qnet_notice_' . $user, $notice, 60);
            wp_safe_redirect($admin ? admin_url('admin.php?page=cm-fido-qwknet-exchange')
                : admin_url((current_user_can('list_users') ? 'users.php' : 'profile.php') . '?page=cm-fido-qwknet-mail'), 303);
            exit;
        }
    }

    public static function exchange_page(): void
    {
        if (!current_user_can('read')) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $admin = current_user_can('manage_options') && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) === 'cm-fido-qwknet-exchange';
        $user = get_current_user_id(); $keys = self::peers();
        $notice = (string) get_transient('cm_fido_qnet_notice_' . $user);
        delete_transient('cm_fido_qnet_notice_' . $user);
        echo '<div class="wrap"><h1>QWKnet exchange</h1>';
        if ($notice !== '') { echo '<p role="status">' . esc_html($notice) . '</p>'; }
        echo '<p>Private messages are isolated from radio mail. Network file and voting exchange is explicit and sysop-managed.</p>';
        foreach ($keys as $key) {
            try { $config = self::peer_config($key); } catch (RuntimeException $e) { continue; }
            $alias = CM_FIDO_QWKNet_Exchange::alias($config, $user);
            if (!$admin && $alias === '') { continue; }
            echo '<h2>' . esc_html($key) . '</h2>';
            if ($alias !== '') {
                self::exchange_form($key, 'mail');
                echo '<p><label>Recipient <input name="recipient" required maxlength="34"></label> <label>Subject <input name="subject" required maxlength="128"></label></p>';
                echo '<p><label>Message <textarea name="body" required rows="5" cols="60"></textarea></label></p>';
                submit_button('Queue private QWKnet mail', 'secondary', 'submit', false); echo '</form>';
            }
            if ($admin && $config['exchange_files']) {
                self::exchange_form($key, 'file');
                echo '<p><label>Network file <input type="file" name="network_file" required></label></p>';
                submit_button('Queue file', 'secondary', 'submit', false); echo '</form>';
            }
            if ($admin && $config['exchange_votes']) {
                self::exchange_form($key, 'vote');
                echo '<p><label>Synchronet voting event <textarea name="event" rows="7" cols="70" required placeholder="[80]&#10;[vote:&lt;id@bbs&gt;]&#10;Conference: 100&#10;In-Reply-To: &lt;poll@bbs&gt;&#10;UpVote: true"></textarea></label></p>';
                submit_button('Queue voting event', 'secondary', 'submit', false); echo '</form>';
            }
            $state = CM_FIDO_QWKNet_Exchange::state($key);
            foreach ($state['in'] as $id => $item) {
                if ($item['type'] === 'receipt') { continue; }
                if ($item['type'] === 'mail') {
                    if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('receive',$user,'QWKnet')) continue;
                    if ($alias === '' || $item['owner'] !== $user) { continue; }
                    echo '<h3>' . esc_html($item['subject']) . '</h3><p>From: ' . esc_html($item['sender']) . '</p><pre style="white-space:pre-wrap">' . esc_html($item['body']) . '</pre>';
                } elseif (!$admin) { continue; }
                elseif ($item['type'] === 'vote') {
                    echo '<pre style="white-space:pre-wrap">' . esc_html(wp_json_encode($item['event'], JSON_PRETTY_PRINT)) . '</pre>';
                } elseif ($item['type'] === 'file') {
                    echo '<p>' . esc_html($item['name']) . '</p>';
                    self::exchange_form($key, 'download', $id); submit_button('Download received file', 'secondary', 'submit', false); echo '</form>';
                }
                self::exchange_form($key, 'remove', $id); submit_button('Remove received item', 'secondary', 'submit', false); echo '</form>';
            }
            foreach ($state['out'] as $item) {
                if ($item['type'] === 'relay') { if ($admin) { echo '<p>Queued private transit (contents hidden).</p>'; } continue; }
                if ($item['type'] === 'mail' && ($alias === '' || $item['owner'] !== $user)) { continue; }
                if ($item['type'] !== 'mail' && !$admin) { continue; }
                echo '<p>Queued: ' . esc_html($item['subject'] ?? $item['name'] ?? 'Voting event') . '</p>';
            }
        }
        echo '</div>';
    }

    private static function exchange_form(string $peer, string $op, string $item = ''): void
    {
        echo '<form method="post" enctype="multipart/form-data">';
        wp_nonce_field('cm_fido_qnet_exchange');
        echo '<input type="hidden" name="qnet_peer" value="' . esc_attr($peer) . '"><input type="hidden" name="qnet_action" value="' . esc_attr($op) . '"><input type="hidden" name="item" value="' . esc_attr($item) . '">';
    }

    /** Credentials are operator-provided in wp-config.php, never echoed or included in URLs. */
    private static function hubs(): array
    {
        return defined('CM_FIDO_QWKNET_HUBS') && is_array(CM_FIDO_QWKNET_HUBS) ? CM_FIDO_QWKNET_HUBS : [];
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $notice = '';
        if (isset($_POST['cm_qwknet_hub']) && is_string($_POST['cm_qwknet_hub'])) {
            check_admin_referer('cm_fido_qwknet_poll');
            $hub = sanitize_text_field(wp_unslash($_POST['cm_qwknet_hub']));
            try {
                $notice = self::poll($hub, false, isset($_POST['cm_qwknet_retry_uncertain']));
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
        }
        echo '<div class="wrap"><h1>' . esc_html__('QWKnet', 'anything-goes-bbs') . '</h1>';
        echo '<p>' . esc_html__('Configure CM_FIDO_QWKNET_HUBS in wp-config.php for a Synchronet HTTPS hub and explicit local-only echomail conference mappings. Poll now exchanges public packets. Set auto_poll to true for hourly WordPress Cron polling per hub. Ambiguous outbound attempts stop automatic polling until manually reviewed. Optional UTF-8, private mail, file and voting exchange are configured per peer. Use QWKnet exchange to manage files and voting; authorized users use their QWKnet mail page.', 'anything-goes-bbs') . '</p>';
        if ($notice !== '') {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        foreach (self::hubs() as $id => $config) {
            if (!is_string($id) || !is_array($config)) {
                continue;
            }
            echo '<form method="post"><h2>' . esc_html($id) . '</h2>';
            wp_nonce_field('cm_fido_qwknet_poll');
            echo '<input type="hidden" name="cm_qwknet_hub" value="' . esc_attr($id) . '">';
            $last = get_option('cm_fido_qwknet_last_' . strtolower($id), []);
            echo '<p>' . esc_html(($config['auto_poll'] ?? false) === true ? 'Automatic hourly poll enabled.' : 'Manual polling only.') . '</p>';
            if (is_array($last) && isset($last['time'], $last['notice'])) {
                echo '<p>' . esc_html($last['time'] . ' UTC: ' . $last['notice']) . '</p>';
            }
            echo '<p><label><input type="checkbox" name="cm_qwknet_retry_uncertain" value="1"> ' . esc_html__('I checked the hub and authorize retrying an uncertain earlier REP upload, if present.', 'anything-goes-bbs') . '</label></p>';
            submit_button(__('Poll now', 'anything-goes-bbs'), 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '</div>';
    }

    private static function configuration(string $hub): array
    {
        $config = self::hubs()[$hub] ?? null;
        if (!preg_match('/^[A-Z0-9]{1,8}$/D', $hub) || !is_array($config)) {
            throw new RuntimeException('Unknown QWKnet hub.');
        }
        $node = $config['node'] ?? null;
        $url = $config['url'] ?? null;
        $password = $config['password'] ?? null;
        $since = $config['since'] ?? null;
        $maps = $config['conferences'] ?? null;
        if (!is_string($node) || !preg_match('/^[A-Z0-9]{1,8}$/D', $node) || $node === $hub
            || !is_string($url) || !wp_http_validate_url($url) || !preg_match('~^https://[^/?#]+/qwk\.ssjs$~iD', $url)
            || !is_string($password) || $password === '' || preg_match('/[\r\n]/', $password)
            || !is_string($since) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $since)
            || strtotime($since . ' UTC') === false || !is_array($maps) || !$maps) {
            throw new RuntimeException('Invalid QWKnet configuration. Specify the node ID, HTTPS qwk.ssjs URL, password, UTC start time and conference mappings.');
        }
        $areas = self::map_areas($maps);
        // Refuse a local area shared by different hubs; federation is not an automatic bridge.
        foreach (self::hubs() as $other => $values) {
            if ($other !== $hub && is_array($values) && is_array($values['conferences'] ?? null)
                && array_intersect(array_map('strtoupper', array_filter($maps, 'is_string')),
                    array_map('strtoupper', array_filter($values['conferences'], 'is_string')))) {
                throw new RuntimeException('A local QWKnet area cannot be mapped to multiple hubs.');
            }
        }
        foreach ((array) (self::server()['nodes'] ?? []) as $other) {
            if (is_array($other['conferences'] ?? null) && array_intersect(array_map('strtoupper', array_filter($maps, 'is_string')),
                array_map('strtoupper', array_filter($other['conferences'], 'is_string')))) {
                throw new RuntimeException('Node areas must not overlap hub mappings.');
            }
        }
        return self::features($config) + ['node' => $node, 'url' => $url, 'password' => $password, 'since' => $since, 'maps' => $maps, 'areas' => $areas, 'board' => $hub, 'peer' => $hub];
    }

    private static function map_areas(array $maps): array
    {
        global $wpdb;
        $areas = [];
        foreach ($maps as $conference => $tag) {
            if (!is_int($conference) || $conference < 1 || $conference > 65535 || !is_string($tag) || $tag === '') {
                throw new RuntimeException('Invalid QWKnet conference mapping.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current peer mappings, traffic and duplicate state shared by the QWKnet exchange.
            $area = $wpdb->get_row($wpdb->prepare('SELECT id,area_tag FROM %i WHERE area_tag=%s AND enabled=1 AND uplink_address=%s',
                CM_FIDO_EchoMail::areas_table(), $tag, ''));
            if (!$area || in_array((int) $area->id, $areas, true)) {
                throw new RuntimeException('Each QWKnet mapping must use a distinct enabled echomail area with no FidoNet uplink.');
            }
            $areas[$conference] = (int) $area->id;
        }
        return $areas;
    }

    private static function features(array $config): array
    {
        return ['utf8' => ($config['utf8'] ?? false) === true,
            'exchange_files' => ($config['exchange_files'] ?? false) === true,
            'exchange_votes' => ($config['exchange_votes'] ?? false) === true,
            'private_users' => is_array($config['private_users'] ?? null) ? $config['private_users'] : [],
            'relay_private_to' => is_array($config['relay_private_to'] ?? null) ? $config['relay_private_to'] : [],
            'accept_private_relay' => ($config['accept_private_relay'] ?? false) === true,
            'relay_votes' => ($config['relay_votes'] ?? false) === true];
    }

    private static function server(): array
    {
        return defined('CM_FIDO_QWKNET_SERVER') && is_array(CM_FIDO_QWKNET_SERVER) ? CM_FIDO_QWKNET_SERVER : [];
    }

    private static function server_configuration(string $peer): array
    {
        $server = self::server();
        $id = $server['id'] ?? '';
        $config = $server['nodes'][$peer] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Z0-9]{1,8}$/D', $id) || !preg_match('/^[A-Z0-9]{1,8}$/D', $peer)
            || $peer === $id || !is_array($config) || !is_string($config['password'] ?? null)
            || $config['password'] === '' || !is_string($config['since'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $config['since'])
            || !is_array($config['conferences'] ?? null) || !$config['conferences']) {
            throw new RuntimeException('Invalid QWKnet node configuration.');
        }
        $maps = $config['conferences'];
        foreach (self::hubs() as $other) {
            if (is_array($other['conferences'] ?? null)
                && array_intersect(array_map('strtoupper', array_filter($maps, 'is_string')),
                    array_map('strtoupper', array_filter($other['conferences'], 'is_string')))) {
                throw new RuntimeException('Hub areas must not overlap outbound node mappings.');
            }
        }
        return self::features($config) + ['node' => $id, 'peer' => $peer, 'board' => $id, 'password' => $config['password'],
            'since' => $config['since'], 'maps' => $maps, 'areas' => self::map_areas($maps), 'server' => true];
    }

    private static function fingerprint(array $config): string
    {
        return hash('sha256', serialize([$config['node'], $config['url'] ?? '', $config['areas'], $config['since'],
            self::features($config)]));
    }

    private static function lock(string $peer): string
    {
        global $wpdb;
        $lock = 'cmf-qnet-' . substr(hash('sha256', $wpdb->prefix . ':' . $peer), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
            throw new RuntimeException('This QWKnet peer is busy.');
        }
        return $lock;
    }

    private static function unlock(string $lock): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }

    private static function request(array $config, string $method, string $body = '', string $suffix = ''): array
    {
        $args = [
            'method' => $method, 'timeout' => 60, 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => CM_FIDO_QWK_Codec::MAX_BYTES + 1,
            'headers' => ['Authorization' => 'Basic ' . base64_encode($config['node'] . ':' . $config['password']),
                'Content-Type' => 'application/octet-stream'],
        ];
        if ($method === 'POST') {
            $args['body'] = $body;
        }
        $result = wp_safe_remote_request($config['url'] . $suffix, $args);
        if (is_wp_error($result)) {
            throw new RuntimeException('Hub connection failed; retain the packet and check the hub before retrying.');
        }
        return [(int) wp_remote_retrieve_response_code($result), wp_remote_retrieve_body($result)];
    }

    private static function build(string $hub, array $config): ?array
    {
        global $wpdb;
        $data = str_pad($config['board'], 128);
        $manifest = []; $headers = $voting = ''; $files = [];
        $server = !empty($config['server']);
        $count = 0;
        $full = false;
        foreach ($config['areas'] as $conference => $areaId) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current peer mappings, traffic and duplicate state shared by the QWKnet exchange.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.id,m.author_name AS sender,m.subject,LEFT(m.body,65537) AS body,m.created_at AS posted_at,m.source_type,m.msgid,m.reply_msgid,m.control_data,m.message_number
                 FROM %i m JOIN %i a ON a.id=m.area_id WHERE a.id=%d AND a.enabled=1 AND a.uplink_address=''
                 AND m.status='published' AND (m.source_type='local' OR (%d=1 AND m.source_type='qwknet' AND m.packet_source<>%s)) AND m.created_at >= %s
                 AND NOT EXISTS (SELECT 1 FROM %i d WHERE d.caller_key=%s AND d.conference_no=%d AND d.message_id=m.id)
                 ORDER BY m.id LIMIT 3000",
                CM_FIDO_EchoMail::messages_table(), CM_FIDO_EchoMail::areas_table(), $areaId, (int) $server, 'QWKNET:' . $config['peer'], $config['since'],
                $wpdb->prefix . 'cm_fido_qwk_delivered', 'qnet:' . $hub, $conference));
            if ($wpdb->last_error !== '') {
                throw new RuntimeException('Could not read queued QWKnet posts.');
            }
            foreach ((array) $rows as $row) {
                $msgid = '<cmfido-' . hash('sha256', $config['node'] . ':' . $row->id) . '@' . strtolower($config['node']) . '>';
                if ($row->source_type === 'qwknet') {
                    $meta = json_decode($row->control_data, true);
                    $via = strtoupper((string) ($meta['via'] ?? ''));
                    $origin = strtoupper((string) ($meta['qwknet_hub'] ?? ''));
                    if ($origin === $config['peer'] || in_array($config['peer'], preg_split('~[/\s]+~', $via), true)) {
                        self::record_delivery($hub, ['manifest' => [$conference => [(int) $row->id]]]); continue;
                    }
                    $row->via = $config['node'] . '/' . $origin . ($via !== '' ? '/' . $via : '');
                    $msgid = preg_replace('/^QWKNET /', '', $row->msgid);
                    $row->reply = preg_replace('/^QWKNET /', '', $row->reply_msgid);
                }
                $encoded = CM_FIDO_QWK_Codec::network_record($conference, $row, $msgid, strlen($data), $config['utf8'], !$server);
                $record = $encoded['record'];
                if (strlen($data) + strlen($record) + strlen($headers) + strlen($encoded['headers']) > 2 * 1024 * 1024 || $count >= CM_FIDO_QWK_Codec::MAX_MESSAGES - 256) {
                    $full = true;
                    break;
                }
                $data .= $record; $headers .= $encoded['headers'];
                $manifest[$conference][] = (int) $row->id;
                $count++;
            }
            if ($full) {
                break;
            }
        }
        $aux = CM_FIDO_QWKNet_Exchange::append($hub, $config, $data, $headers, $voting, $files, !$server);
        if (!$manifest && !$aux) { return null; }
        $files[$server ? 'MESSAGES.DAT' : $config['board'] . '.MSG'] = $data;
        if ($headers !== '') { $files['HEADERS.DAT'] = $headers; }
        if ($voting !== '') { $files['VOTING.DAT'] = $voting; }
        return ['archive' => base64_encode(CM_FIDO_QWK_Codec::archive($files)), 'manifest' => $manifest, 'aux' => $aux];
    }

    private static function receive(string $key, array $config, string $archive, ?string $repBoard): array
    {
        $messages = CM_FIDO_QWK_Codec::network_messages($archive, $repBoard, (!empty($config['private_users']) || (!empty($config['server']) && !empty($config['relay_private_to']))), $config['exchange_votes']);
        $files = CM_FIDO_QWKNet_Exchange::files($archive, $config, $repBoard === null ? 'MESSAGES.DAT' : $repBoard . '.MSG');
        $accepted = []; $duplicates = $stored = 0;
        foreach ($messages as $message) {
            if (empty($message['private']) && !isset($config['maps'][$message['conference']])) {
                throw new RuntimeException('Unmapped QWKnet conference.');
            }
            $via = preg_split('~[/\s]+~', strtoupper($message['via']), -1, PREG_SPLIT_NO_EMPTY);
            if (in_array($config['node'], $via, true) || str_ends_with(strtolower($message['msgid']), '@' . strtolower($config['node']) . '>')) {
                $duplicates++; continue;
            }
            if (!empty($config['server']) && !empty($message['private'])) {
                $recipient = $message['recipient']; $destination = strtoupper($message['recipient_net']);
                if (strcasecmp($recipient, 'NETMAIL') === 0) {
                    $parts = explode("\n", $message['body'], 2);
                    if (count($parts) === 2 && preg_match('/^(.+)@([A-Z0-9]{1,8})$/iD', $parts[0], $m)) {
                        $recipient = $m[1]; $destination = strtoupper($m[2]); $message['body'] = $parts[1];
                    }
                } elseif (preg_match('/^(.+)@([A-Z0-9]{1,8})$/iD', $recipient, $m)) {
                    $recipient = $m[1]; $destination = strtoupper($m[2]);
                }
                if ($destination !== '' && $destination !== $config['node']) {
                    if ($destination === $config['peer'] || in_array($destination, $via, true)
                        || !in_array($destination, $config['relay_private_to'], true)
                        || !preg_match('/^[A-Z0-9][A-Z0-9 ._-]{0,24}$/D', $recipient)) {
                        throw new RuntimeException('Private relay destination is not authorized.');
                    }
                    $target = self::server_configuration($destination);
                    if (empty($target['accept_private_relay'])) { throw new RuntimeException('Destination does not accept private relay.'); }
                    $targetKey = 'serve-' . $destination;
                    $targetLock = self::lock($targetKey);
                    try { CM_FIDO_QWKNet_Exchange::relay_mail($targetKey, $config['peer'], $message, $recipient, $config['node']); }
                    finally { self::unlock($targetLock); }
                    $stored++; continue;
                }
                if ($destination === $config['node']) {
                    $message['recipient'] = $recipient; $message['recipient_net'] = '';
                }
            }
            if (!empty($config['server']) && !empty($config['relay_votes']) && isset($message['vote'])) {
                foreach (array_keys((array) (self::server()['nodes'] ?? [])) as $destination) {
                    if (!is_string($destination) || $destination === $config['peer'] || in_array($destination, $via, true)) { continue; }
                    $target = self::server_configuration($destination);
                    if (!$target['exchange_votes'] || !$target['relay_votes']) { continue; }
                    $conference = array_search($config['areas'][$message['conference']], $target['areas'], true);
                    if ($conference === false) { continue; }
                    $targetKey = 'serve-' . $destination; $targetLock = self::lock($targetKey);
                    try { CM_FIDO_QWKNet_Exchange::relay_vote($targetKey, $config['peer'], $config['node'], $conference, $message); }
                    finally { self::unlock($targetLock); }
                }
            }
            $accepted[] = $message;
        }
        CM_FIDO_QWKNet_Exchange::receive($key, $config, $accepted, $files);
        foreach ($accepted as $message) {
            if (!empty($message['private']) || isset($message['vote'])) { $stored++; continue; }
            $outcome = CM_FIDO_EchoMail::import_qwknet($config['maps'][$message['conference']], $config['peer'], $message);
            if ($outcome === 'stored') { $stored++; }
            elseif ($outcome === 'duplicate') { $duplicates++; }
            else { throw new RuntimeException('Inbound packet import incomplete; no acknowledgment sent.'); }
        }
        return [$stored, $duplicates];
    }

    /** HTTPS-only Synchronet endpoint, disabled unless the sysop defines a server and nodes. */
    public static function serve(): void
    {
        if (!self::server() || wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH) !== '/qwk.ssjs') { return; }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        if (!is_ssl()) { status_header(403); exit; }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve credential bytes for exact comparison. Validate peer syntax and compare the password with hash_equals.
        $peer = strtoupper(wp_unslash($_SERVER['PHP_AUTH_USER'] ?? ''));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve credential bytes for exact comparison. Validate peer syntax and compare the password with hash_equals.
        $password = wp_unslash($_SERVER['PHP_AUTH_PW'] ?? '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve credential bytes for exact comparison. Validate peer syntax and compare the password with hash_equals.
        if ($peer === '' && preg_match('/^Basic ([A-Za-z0-9+\/=]+)$/iD', wp_unslash($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
            $decoded = base64_decode($m[1], true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$peer, $password] = explode(':', $decoded, 2); $peer = strtoupper($peer);
            }
        }
        if (!preg_match('/^[A-Z0-9]{1,8}$/D', $peer)) { $peer = ''; }
        $raw = self::server()['nodes'][$peer]['password'] ?? null;
        if (!is_string($raw) || $raw === '' || !hash_equals($raw, $password)) {
            header('WWW-Authenticate: Basic realm="Anything Goes BBS QWKnet"'); status_header(401); exit;
        }
        $lock = null; $response = ''; $code = 503;
        try {
            $config = self::server_configuration($peer);
            $key = 'serve-' . $peer;
            $lock = self::lock($key);
            $option = 'cm_fido_qwknet_pending_' . strtolower($key);
            $pending = get_option($option, null);
            if ($pending !== null && ($pending['configuration'] ?? '') !== self::fingerprint($config)) {
                throw new RuntimeException('Pending hub packet configuration changed.');
            }
            $method = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''));
            if ($pending && !empty($pending['accepted'])) {
                self::record_delivery($key, $pending);
                if (!delete_option($option)) { throw new RuntimeException('Could not recover hub receipt.'); }
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The QWKnet peer uses HTTPS Basic authentication and an exact pending archive length, not a browser session.
                if ($method === 'POST' && isset($_GET['received'])) { $code = 204; }
                $pending = null;
            }
            if ($code === 204) { /* recovered an acknowledged packet */ }
            elseif ($method === 'GET') {
                if ($pending === null) {
                    $pending = self::build($key, $config);
                    if ($pending !== null) {
                        $pending['configuration'] = self::fingerprint($config);
                        if (!add_option($option, $pending, '', false)) { throw new RuntimeException('Could not retain hub packet.'); }
                    }
                }
                if ($pending === null) { $code = 204; }
                else {
                    self::validate_pending($key, $config, $pending);
                    $response = base64_decode($pending['archive'], true);
                    if ($response === false) { throw new RuntimeException('Invalid retained hub packet.'); }
                    $code = 200;
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . $config['node'] . '.QWK"');
                }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The QWKnet peer uses HTTPS Basic authentication and an exact pending archive length, not a browser session.
            } elseif ($method === 'POST' && isset($_GET['received'])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The QWKnet peer uses HTTPS Basic authentication and an exact pending archive length, not a browser session. Require decimal digits and match the exact archive length before confirming pickup.
                $length = wp_unslash($_GET['received']);
                if (!is_string($length) || !ctype_digit($length) || !$pending
                    || strlen(base64_decode($pending['archive'], true) ?: '') !== (int) $length) { $code = 400; }
                else {
                    $pending['accepted'] = true;
                    if (!update_option($option, $pending, false)) { throw new RuntimeException('Could not retain acknowledgment.'); }
                    self::record_delivery($key, $pending);
                    if (!delete_option($option)) { throw new RuntimeException('Could not clear acknowledged hub packet.'); }
                    $code = 204;
                }
            } elseif ($method === 'POST') {
                $archive = file_get_contents('php://input', false, null, 0, CM_FIDO_QWK_Codec::MAX_BYTES + 1);
                if ($archive === false || $archive === '' || strlen($archive) > CM_FIDO_QWK_Codec::MAX_BYTES) { $code = 400; }
                else { self::receive($key, $config, $archive, $config['node']); $code = 200; }
            } else { $code = 405; header('Allow: GET, POST'); }
        } catch (Throwable $error) {
            // Never disclose credentials, message contents or database details.
            $response = ''; $code = 503;
        } finally { if ($lock !== null) { self::unlock($lock); } }
        status_header($code);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary attachment or QWK response with a fixed byte length. HTML escaping corrupts the payload.
        if ($response !== '') { header('Content-Length: ' . strlen($response)); echo $response; }
        exit;
    }

    private static function validate_pending(string $key, array $config, array $pending): void
    {
        global $wpdb;
        foreach ($pending['manifest'] as $conference => $ids) {
            foreach ($ids as $id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current peer mappings, traffic and duplicate state shared by the QWKnet exchange.
                $row = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND area_id=%d AND status='published'
                    AND (source_type='local' OR (%d=1 AND source_type='qwknet'))",
                    CM_FIDO_EchoMail::messages_table(), $id, $config['areas'][$conference] ?? 0, (int) !empty($config['server'])));
                if (!$row) { throw new RuntimeException('Retained network message no longer eligible.'); }
            }
        }
        $state = CM_FIDO_QWKNet_Exchange::state($key);
        foreach ($pending['aux'] ?? [] as $id) {
            $item = $state['out'][$id] ?? null;
            if (!$item || ($item['type'] === 'mail' && CM_FIDO_QWKNet_Exchange::alias($config, $item['owner']) !== $item['sender']) || ($item['type'] === 'relay' && empty($config['accept_private_relay']))) {
                throw new RuntimeException('Retained network item no longer authorized.');
            }
            if ($item['type'] === 'relay') {
                $source = self::server_configuration($item['source']);
                if (!in_array($config['peer'], $source['relay_private_to'], true)) {
                    throw new RuntimeException('Private relay permission was revoked.');
                }
            }
            if (isset($item['relay_source']) && (!$config['relay_votes'] || !self::server_configuration($item['relay_source'])['relay_votes'])) {
                throw new RuntimeException('Voting relay permission was revoked.');
            }
        }
    }

    private static function record_delivery(string $key, array $pending): void
    {
        global $wpdb;
        foreach ($pending['manifest'] as $conference => $ids) {
            foreach ($ids as $id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current peer mappings, traffic and duplicate state shared by the QWKnet exchange.
                if ($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (caller_key,conference_no,message_id) VALUES (%s,%d,%d)',
                    $wpdb->prefix . 'cm_fido_qwk_delivered', 'qnet:' . $key, $conference, $id)) === false) {
                    throw new RuntimeException('Could not save QWKnet delivery receipt.');
                }
            }
        }
        CM_FIDO_QWKNet_Exchange::acknowledge($key, $pending['aux'] ?? []);
    }

    /** Explicit administrator action only. A pending outbound archive is retained until hub HTTP 200. */
    private static function poll(string $hub, bool $automatic = false, bool $retryUncertain = false): string
    {
        if (!CM_FIDO_QWK_Codec::available()) {
            throw new RuntimeException('PHP ZIP is required.');
        }
        $config = self::configuration($hub);
        global $wpdb;
        $lock = 'cmf-qnet-' . substr(hash('sha256', $wpdb->prefix . ':' . $hub), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
            throw new RuntimeException('This hub is already being polled.');
        }
        try {
            $key = 'cm_fido_qwknet_pending_' . strtolower($hub);
            $fingerprint = self::fingerprint($config);
            $legacyFingerprint = hash('sha256', serialize([$config['node'], $config['url'], $config['areas'], $config['since']]));
            $pending = get_option($key, null);
            if ($pending === null) {
                $pending = self::build($hub, $config);
                if ($pending !== null) {
                    $pending['configuration'] = $fingerprint;
                    $pending['attempted'] = false;
                    if (!add_option($key, $pending, '', false)) {
                        throw new RuntimeException('Could not retain the outbound REP.');
                    }
                }
            }
            $sent = 0;
            if ($pending !== null) {
                if (!is_array($pending) || !in_array(($pending['configuration'] ?? ''), [$fingerprint, $legacyFingerprint], true)) {
                    throw new RuntimeException('Pending REP belongs to a different configuration. Resolve it before changing the hub or mappings.');
                }
                $archive = base64_decode($pending['archive'], true);
                if ($archive === false || strlen($archive) > CM_FIDO_QWK_Codec::MAX_BYTES) {
                    throw new RuntimeException('Invalid retained REP. Do not transmit.');
                }
                if (empty($pending['accepted'])) {
                    // A prior attempt without durable HTTP acceptance may already have reached the hub.
                    // Automatic retries must never blindly resend such a packet.
                    if ((!empty($pending['attempted']) || !array_key_exists('attempted', $pending)) && ($automatic || !$retryUncertain)) {
                        throw new RuntimeException('Retained REP has uncertain prior upload status. Check the hub and explicitly authorize a manual retry.');
                    }
                    self::validate_pending($hub, $config, $pending);
                    if (empty($pending['attempted'])) {
                        $pending['attempted'] = true;
                        if (!update_option($key, $pending, false)) {
                            throw new RuntimeException('Could not persist the outbound attempt marker; no connection made.');
                        }
                    }
                    [$code] = self::request($config, 'POST', $archive);
                    if ($code !== 200) {
                        throw new RuntimeException('Hub did not accept REP; archive retained (HTTP ' . $code . ').');
                    }
                    $pending['accepted'] = true;
                    if (!update_option($key, $pending, false)) {
                        throw new RuntimeException('Hub accepted REP but local accepted state failed; review at the hub before retrying.');
                    }
                }
                foreach ($pending['manifest'] as $conference => $ids) {
                    foreach ($ids as $id) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current peer mappings, traffic and duplicate state shared by the QWKnet exchange.
                        $result = $wpdb->query($wpdb->prepare(
                            'INSERT IGNORE INTO %i (caller_key,conference_no,message_id) VALUES (%s,%d,%d)',
                            $wpdb->prefix . 'cm_fido_qwk_delivered', 'qnet:' . $hub, $conference, $id));
                        if ($result === false) {
                            throw new RuntimeException('Hub accepted REP but local receipt failed; the accepted packet remains retained for receipt recovery.');
                        }
                        $sent++;
                    }
                }
                CM_FIDO_QWKNet_Exchange::acknowledge($hub, $pending['aux'] ?? []);
                if (!delete_option($key)) {
                    throw new RuntimeException('Hub accepted REP but local pending state could not be cleared.');
                }
            }
            [$code, $archive] = self::request($config, 'GET');
            if ($code === 204) {
                return 'Hub poll complete. Outbound posts: ' . $sent . '; no inbound packet.';
            }
            if ($code !== 200) {
                throw new RuntimeException('Hub QWK retrieval failed (HTTP ' . $code . ').');
            }
            [$stored, $duplicates] = self::receive($hub, $config, $archive, null);
            [$code] = self::request($config, 'POST', '', '?received=' . strlen($archive));
            if ($code !== 204) {
                throw new RuntimeException('Inbound records stored but hub did not confirm acknowledgment; duplicates are suppressed on retry.');
            }
            return 'Hub poll complete. Outbound: ' . $sent . '; inbound: ' . $stored . '; duplicates or loops: ' . $duplicates . '.';
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
