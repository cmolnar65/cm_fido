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
        echo '<p>' . esc_html__('Configure CM_FIDO_QWKNET_HUBS in wp-config.php for a Synchronet HTTPS hub and explicit local-only echomail conference mappings. Poll now exchanges public packets. Set auto_poll to true for hourly WordPress Cron polling per hub. Ambiguous outbound attempts stop automatic polling until manually reviewed. Private mail, files and voting are not supported for federation.', 'anything-goes-bbs') . '</p>';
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
        global $wpdb;
        $areas = [];
        foreach ($maps as $conference => $tag) {
            if (!is_int($conference) || $conference < 1 || $conference > 65535 || !is_string($tag) || $tag === '') {
                throw new RuntimeException('Invalid QWKnet conference mapping.');
            }
            $area = $wpdb->get_row($wpdb->prepare('SELECT id,area_tag FROM %i WHERE area_tag=%s AND enabled=1 AND uplink_address=%s',
                CM_FIDO_EchoMail::areas_table(), $tag, ''));
            if (!$area || in_array((int) $area->id, $areas, true)) {
                throw new RuntimeException('Each QWKnet mapping must use a distinct enabled echomail area with no FidoNet uplink.');
            }
            $areas[$conference] = (int) $area->id;
        }
        // Refuse a local area shared by different hubs; federation is not an automatic bridge.
        foreach (self::hubs() as $other => $values) {
            if ($other !== $hub && is_array($values) && is_array($values['conferences'] ?? null)
                && array_intersect(array_map('strtoupper', array_filter($maps, 'is_string')),
                    array_map('strtoupper', array_filter($values['conferences'], 'is_string')))) {
                throw new RuntimeException('A local QWKnet area cannot be mapped to multiple hubs.');
            }
        }
        return ['node' => $node, 'url' => $url, 'password' => $password, 'since' => $since, 'maps' => $maps, 'areas' => $areas];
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
        $data = str_pad($hub, 128);
        $manifest = [];
        $count = 0;
        $full = false;
        foreach ($config['areas'] as $conference => $areaId) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.id,m.author_name AS sender,m.subject,LEFT(m.body,65537) AS body,m.created_at AS posted_at
                 FROM %i m JOIN %i a ON a.id=m.area_id WHERE a.id=%d AND a.enabled=1 AND a.uplink_address=''
                 AND m.status='published' AND m.source_type='local' AND m.created_at >= %s
                 AND NOT EXISTS (SELECT 1 FROM %i d WHERE d.caller_key=%s AND d.conference_no=%d AND d.message_id=m.id)
                 ORDER BY m.id LIMIT 3000",
                CM_FIDO_EchoMail::messages_table(), CM_FIDO_EchoMail::areas_table(), $areaId, $config['since'],
                $wpdb->prefix . 'cm_fido_qwk_delivered', 'qnet:' . $hub, $conference));
            if ($wpdb->last_error !== '') {
                throw new RuntimeException('Could not read queued QWKnet posts.');
            }
            foreach ((array) $rows as $row) {
                $msgid = '<cmfido-' . hash('sha256', $config['node'] . ':' . $row->id) . '@' . strtolower($config['node']) . '>';
                $record = CM_FIDO_QWK_Codec::network_reply($conference, $row, $msgid);
                if (strlen($data) + strlen($record) > 3 * 1024 * 1024 || $count >= CM_FIDO_QWK_Codec::MAX_MESSAGES) {
                    $full = true;
                    break;
                }
                $data .= $record;
                $manifest[$conference][] = (int) $row->id;
                $count++;
            }
            if ($full) {
                break;
            }
        }
        return $manifest ? ['archive' => base64_encode(CM_FIDO_QWK_Codec::archive([$hub . '.MSG' => $data])), 'manifest' => $manifest] : null;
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
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
            throw new RuntimeException('This hub is already being polled.');
        }
        try {
            $key = 'cm_fido_qwknet_pending_' . strtolower($hub);
            $fingerprint = hash('sha256', serialize([$config['node'], $config['url'], $config['areas'], $config['since']]));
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
                if (!is_array($pending) || ($pending['configuration'] ?? '') !== $fingerprint) {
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
                    foreach ($pending['manifest'] as $conference => $ids) {
                        foreach ($ids as $id) {
                            $eligible = $wpdb->get_var($wpdb->prepare(
                                "SELECT id FROM %i WHERE id=%d AND area_id=%d AND status='published' AND source_type='local'",
                                CM_FIDO_EchoMail::messages_table(), $id, $config['areas'][$conference] ?? 0));
                            if (!$eligible) {
                                throw new RuntimeException('Pending REP includes a post that is no longer eligible; resolve it before transmitting.');
                            }
                        }
                    }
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
                        $result = $wpdb->query($wpdb->prepare(
                            'INSERT IGNORE INTO %i (caller_key,conference_no,message_id) VALUES (%s,%d,%d)',
                            $wpdb->prefix . 'cm_fido_qwk_delivered', 'qnet:' . $hub, $conference, $id));
                        if ($result === false) {
                            throw new RuntimeException('Hub accepted REP but local receipt failed; the accepted packet remains retained for receipt recovery.');
                        }
                        $sent++;
                    }
                }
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
            $messages = CM_FIDO_QWK_Codec::network_messages($archive);
            // Check every mapping before importing any messages; never acknowledge an unsupported packet.
            foreach ($messages as $message) {
                if (!isset($config['maps'][$message['conference']])) {
                    throw new RuntimeException('Hub QWK contains an unmapped conference; packet not acknowledged.');
                }
            }
            $stored = $duplicates = 0;
            foreach ($messages as $message) {
                $via = preg_split('~[/\s]+~', strtoupper($message['via']), -1, PREG_SPLIT_NO_EMPTY);
                if (in_array($config['node'], $via, true) || str_ends_with(strtolower($message['msgid']), '@' . strtolower($config['node']) . '>')) {
                    $duplicates++;
                    continue;
                }
                $outcome = CM_FIDO_EchoMail::import_qwknet($config['maps'][$message['conference']], $hub, $message);
                if ($outcome === 'stored') {
                    $stored++;
                } elseif ($outcome === 'duplicate') {
                    $duplicates++;
                } else {
                    throw new RuntimeException('Inbound QWK import incomplete. No acknowledgment sent; stored messages are deduplicated on retry.');
                }
            }
            [$code] = self::request($config, 'POST', '', '?received=' . strlen($archive));
            if ($code !== 204) {
                throw new RuntimeException('Inbound records stored but hub did not confirm acknowledgment; duplicates are suppressed on retry.');
            }
            return 'Hub poll complete. Outbound: ' . $sent . '; inbound: ' . $stored . '; duplicates or loops: ' . $duplicates . '.';
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
