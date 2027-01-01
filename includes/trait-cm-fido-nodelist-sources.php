<?php
defined('ABSPATH') || exit;

/** Directory sources are independent of file publication, replacement and relay. */
trait CM_FIDO_Nodelist_Sources
{
    private static function source(int $zone): array
    {
        $sources = (array) get_option(self::SOURCES, []);
        $source = $sources[$zone] ?? [];
        if ($zone && $source && ($source['network'] ?? '') !== (self::isolated_zones()[$zone] ?? null)) {
            // A reused zone number must never inherit a different network's URL or trust.
            $source = [];
        }
        return $source + [
            'mode' => $zone ? 'manual' : 'legacy', 'feed' => '', 'pattern' => $zone ? '' : 'NODELIST.Z??',
            'url' => $zone ? '' : self::SOURCE_URL, 'frequency' => 'daily', 'weekly_day' => 5,
        ];
    }

    private static function networks(): array
    {
        return [0 => 'FidoNet'] + self::isolated_zones();
    }

    /** Bind both the authenticated upstream and TIC tag to the local area ID. */
    private static function feeds(int $zone): array
    {
        $feeds = [];
        if (!CM_FIDO_Files::enabled() || !CM_FIDO_Files::relay_ready()) { return []; }
        $zones = self::isolated_zones();
        foreach ((array) get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []) as $node) {
            if (empty($node['enabled']) || empty($node['binkp_password'])) { continue; }
            $peer = CM_FIDO_Files::feed_key($node['address'] ?? '');
            $number = CM_FIDO_FTN_Networks::zone($peer);
            if (!$peer || ($zone ? $number !== $zone : isset($zones[$number]))) { continue; }
            $domain = $zone ? strstr($zones[$zone] ?? '', '@') : '@fidonet';
            if (!$domain || !str_ends_with($peer, $domain)) { continue; }
            $policy = CM_FIDO_Files::tic_feed($peer);
            if (empty($policy['enabled'])) { continue; }
            foreach ($policy['areas'] ?? [] as $tag => $area) {
                $area = (int) $area;
                $tag = strtoupper((string) $tag);
                if ($area > 0 && !in_array($tag, ['DIFFZIP','NODEDIFF','I-BINKD'], true)) {
                    $feeds[$peer . '|' . $tag . '|' . $area] = "$tag (#$area) — $peer";
                }
            }
        }
        return $feeds;
    }

    private static function tic_match(array $file, array $source): bool
    {
        $tic = json_decode((string) $file['tic_meta'], true);
        $address = (string) ($tic['peer'] ?? '');
        $peer = CM_FIDO_Files::feed_key($address);
        $tag = (string) ($tic['tag'] ?? '');
        $pattern = str_replace(['\*','\?'], ['.*','.'], preg_quote($source['pattern'], '/'));
        return $peer !== '' && $peer === CM_FIDO_Files::feed_key($tic['from'] ?? '')
            && $file['caller_key'] === 'tic:binkp-' . substr(hash('sha256', $address), 0, 24)
            && $source['feed'] === $peer . '|' . $tag . '|' . $file['area_id']
            && (int) ($tic['area'] ?? 0) === (int) $file['area_id']
            && ($tic['name'] ?? '') === $file['filename']
            && preg_match('/^' . $pattern . '$/iD', $file['filename']) === 1;
    }

    private static function tic_file(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check retained provenance even while public review is pending.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id=%d AND tic_meta IS NOT NULL AND status IN ('pending','published','transit','rejected','superseded')",
            $wpdb->prefix . 'cm_fido_file_entries', $id
        ), ARRAY_A);
    }

    public static function accepted_tic(int $id): void
    {
        try {
            wp_cache_delete(self::SOURCES, 'options');
            $sources = (array) get_option(self::SOURCES, []);
            if (!$sources) { return; }
            $file = self::tic_file($id);
            if (!$file) { return; }
            foreach ($sources as $zone => $source) {
                if (in_array($source['mode'], ['tic','fallback'], true) && self::tic_match($file, $source)) {
                    self::process_tic((int) $zone, $id, false);
                }
            }
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Do not disclose private payloads or affect transport acknowledgement.
            error_log('[cm_fido] Nodelist intake failed for file #' . $id . '. Check source settings and reprocess.');
        }
    }

    private static function process_tic(int $zone, int $id, bool $rebuild)
    {
        $label = ($rebuild ? 'Reprocess #' : 'TIC #') . $id;
        $source = self::source($zone);
        $file = self::tic_file($id);
        $root = CM_FIDO_Files::tic_storage();
        $result = new WP_Error('source_denied', __('No matching authorized TIC delivery with retained metadata.', 'anything-goes-bbs'));
        if ($root && $file && in_array($source['mode'], ['tic','fallback'], true)
            && isset(self::networks()[$zone], self::feeds($zone)[$source['feed']]) && self::tic_match($file, $source)) {
            $tic = json_decode($file['tic_meta'], true);
            $key = hash('sha256', 'tic:' . $file['area_id'] . ':' . strtolower($file['filename']) . ':' . ($tic['sha'] ?? ''));
            $path = $root . DIRECTORY_SEPARATOR . $key;
            $result = new WP_Error('source_integrity', __('Retained payload missing, too large or failed integrity checks.', 'anything-goes-bbs'));
            if ($root === $file['directory'] && hash_equals($key, $file['object_key']) && !is_link($path) && is_file($path) && is_readable($path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded read of a private content-addressed object.
                $body = file_get_contents($path, false, null, 0, self::MAX_DOWNLOAD_BYTES);
                if (is_string($body) && strlen($body) === (int) $file['byte_count']
                    && (!isset($tic['size']) || (int) $tic['size'] === strlen($body))
                    && hash('sha256', $body) === ($tic['sha'] ?? '') && hash('crc32b', $body) === ($tic['crc'] ?? '')) {
                    $result = self::import_source($zone, $body, $label, $rebuild, $file['filename']);
                }
            }
        }
        return self::source_log($zone, $label, $result);
    }

    /** Inspect members in memory. No member name is ever used as a filesystem path. */
    private static function unzip_list(string $bytes)
    {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', __('Enable PHP ZIP support and reprocess this delivery.', 'anything-goes-bbs'));
        }
        $invalid = new WP_Error('invalid_archive', __('Expected one complete nodelist in a safe, readable ZIP under 2 MiB.', 'anything-goes-bbs'));
        $stream = tmpfile();
        if (!$stream) { return $invalid; }
        $zip = new ZipArchive();
        $opened = false;
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- ZipArchive needs the local temporary stream until validation finishes.
            if (fwrite($stream, $bytes) !== strlen($bytes) || !fflush($stream)
                || $zip->open(stream_get_meta_data($stream)['uri'], ZipArchive::CHECKCONS) !== true) { return $invalid; }
            $opened = true;
            if ($zip->numFiles > 32) { return $invalid; }
            $list = null;
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $info = $zip->statIndex($i);
                if (!$info || !preg_match('/^[a-z0-9_][a-z0-9_. -]{0,126}$/iD', $info['name'])
                    || !empty($info['encryption_method']) || ($size += $info['size']) >= self::MAX_DOWNLOAD_BYTES) { return $invalid; }
                if ($zip->getExternalAttributesIndex($i, $os, $attributes) && $os === ZipArchive::OPSYS_UNIX
                    && !in_array(($attributes >> 16) & 0170000, [0,0100000], true)) { return $invalid; }
                $text = $zip->getFromIndex($i, self::MAX_DOWNLOAD_BYTES);
                if (!is_string($text) || strlen($text) !== $info['size'] || crc32($text) !== $info['crc']) { return $invalid; }
                if (!preg_match('/Day number\s+\d{1,3}\s*:/i', substr($text, 0, 512))) { continue; }
                if ($list !== null) { return $invalid; }
                $list = [$text, $info['name']];
            }
            return $list ?? $invalid;
        } finally {
            if ($opened) { $zip->close(); }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- ZipArchive needs the local temporary stream until validation finishes.
            fclose($stream);
        }
    }

    private static function import_source(int $zone, string $body, string $label, bool $rebuild = false, string $name = '')
    {
        if (!isset(self::networks()[$zone]) || $body === '' || strlen($body) >= self::MAX_DOWNLOAD_BYTES) {
            return new WP_Error('source_invalid', __('Unknown directory or invalid nodelist size.', 'anything-goes-bbs'));
        }
        $member = '';
        if (str_starts_with($body, "PK\x03\x04")) {
            $list = self::unzip_list($body);
            if (is_wp_error($list)) { return $list; }
            [$body, $member] = $list;
        } elseif (preg_match('/\.(?:z\d\d|zip)$/iD', $name)) {
            return new WP_Error('not_zip', __('The received file claims to be a ZIP but has no ZIP header.', 'anything-goes-bbs'));
        }
        $parsed = self::parse_nodelist($body, $zone);
        if (is_wp_error($parsed)) { return $parsed; }
        $day = substr($parsed['edition'], -9, 3);
        foreach ([$name, $member] as $filename) {
            if (preg_match('/\.z(\d\d)$/iD', $filename, $m) && $m[1] !== substr($day, -2)
                || preg_match('/\.(\d{3})$/D', $filename, $m) && $m[1] !== $day) {
                return new WP_Error('edition_mismatch', __('Filename and nodelist day disagree.', 'anything-goes-bbs'));
            }
        }
        $zones = array_unique(array_column($parsed['entries'], 'zone'));
        $primary = CM_FIDO_FTN_Networks::zone(get_option(CM_FIDO_Settings::OPTION_NAME, [])['primary_aka'] ?? '');
        if (!$zone && (!in_array($primary ?: 1, $zones, true) || array_intersect($zones, array_keys(self::isolated_zones())))) {
            return new WP_Error('wrong_network', __('The distribution omits the primary zone or includes an isolated network.', 'anything-goes-bbs'));
        }
        if (!array_intersect(['node','hub'], array_column($parsed['entries'], 'entry_type'))) {
            return new WP_Error('incomplete_list', __('The directory contains no member nodes or hubs.', 'anything-goes-bbs'));
        }
        self::maybe_install();
        return self::store_directory($parsed + ['rebuild'=>$rebuild, 'source'=>$label], $zone);
    }

    /** Called with the directory lock held. A CRC is an integrity check, never an edition sequence. */
    private static function check_edition(array $parsed, array $state)
    {
        $old = $state['edition'] ?? '';
        $new = $parsed['edition'];
        if (!preg_match('/^(\d{4})-(\d{3})-\d{5}$/D', $new, $parts)) {
            if (isset($parsed['source']) || preg_match('/^\d{4}-/', $old)) {
                return new WP_Error('missing_year', __('Cannot establish the edition year. Directory unchanged.', 'anything-goes-bbs'));
            }
            return true;
        }
        $date = gmmktime(0, 0, 0, 1, (int) $parts[2], (int) $parts[1]);
        if (gmdate('Y', $date) !== $parts[1] || (isset($parsed['source']) && $date > time() + DAY_IN_SECONDS)) {
            return new WP_Error('invalid_date', __('Invalid or future nodelist edition.', 'anything-goes-bbs'));
        }
        if (!$old) { return true; }
        if (!preg_match('/^\d{4}-\d{3}-\d{5}$/D', $old)) {
            return new WP_Error('unknown_current', __('Stored edition year is unknown. Verify the current directory before replacing it.', 'anything-goes-bbs'));
        }
        $order = strcmp(substr($new, 0, 8), substr($old, 0, 8));
        if ($order < 0) { return new WP_Error('older', __('Older edition skipped. Current directory retained.', 'anything-goes-bbs')); }
        if (!$order && ($old !== $new || ($state['content_sha256'] ?? '') !== $parsed['sha256'])) {
            return new WP_Error('conflict', __('Conflicting edition for the same day. Current directory retained.', 'anything-goes-bbs'));
        }
        return true;
    }

    private static function source_log(int $zone, string $label, $result)
    {
        $key = self::state_option($zone) . '_history';
        $log = (array) get_option($key, []);
        $message = is_wp_error($result) ? $result->get_error_message()
            : ($result['changed'] ? __('Imported', 'anything-goes-bbs') : __('Identical entries', 'anything-goes-bbs')) . ' ' . $result['edition'];
        array_unshift($log, current_time('mysql', true) . ' UTC — ' . $label . ' — ' . $message);
        update_option($key, array_slice($log, 0, 30), false);
        return $result;
    }

    private static function ensure_sources(): void
    {
        foreach ((array) get_option(self::SOURCES, []) as $zone => $source) {
            $source = self::source((int) $zone);
            $args = [(int) $zone];
            $next = wp_next_scheduled(self::SOURCE_HOOK, $args);
            if (!isset(self::networks()[$zone]) || !in_array($source['mode'], ['url','fallback'], true)) {
                if ($next) { wp_clear_scheduled_hook(self::SOURCE_HOOK, $args); }
            } elseif (!$next) {
                self::schedule_download($source, self::SOURCE_HOOK, $args);
            }
        }
    }

    public static function scheduled_source(int $zone): void
    {
        $source = self::source($zone);
        if (!isset(self::networks()[$zone]) || !in_array($source['mode'], ['url','fallback'], true)) { return; }
        if ($source['mode'] === 'fallback') {
            $state = get_option(self::state_option($zone), []);
            if (preg_match('/^(\d{4})-(\d{3})-/', $state['edition'] ?? '', $m)
                && gmmktime(0, 0, 0, 1, (int) $m[2], (int) $m[1]) > time() - 7 * DAY_IN_SECONDS) { return; }
        }
        self::fetch_source($zone, $source);
    }

    private static function fetch_source(int $zone, array $source)
    {
        $response = wp_safe_remote_get($source['url'], ['timeout'=>45, 'redirection'=>3, 'limit_response_size'=>self::MAX_DOWNLOAD_BYTES]);
        $result = is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
            ? new WP_Error('source_fetch', __('Download failed. Check the public source URL.', 'anything-goes-bbs'))
            : self::import_source($zone, wp_remote_retrieve_body($response), 'URL');
        return self::source_log($zone, 'URL', $result);
    }

    private static function candidates(int $zone): array
    {
        global $wpdb;
        $source = self::source($zone);
        if (!isset(self::feeds($zone)[$source['feed']])) { return []; }
        [, , $area] = explode('|', $source['feed']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Offer recent retained deliveries, never caller uploads.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, area_id, filename, caller_key, tic_meta, submitted_at FROM %i
             WHERE area_id=%d AND tic_meta IS NOT NULL AND status IN ('pending','published','transit','rejected','superseded') ORDER BY id DESC LIMIT 100",
            $wpdb->prefix . 'cm_fido_file_entries', $area
        ), ARRAY_A);
        return array_filter($rows ?: [], static fn($row) => self::tic_match($row, $source));
    }

    private static function save_source(int $zone, array $input)
    {
        $mode = $input['mode'] ?? '';
        $tic = in_array($mode, ['tic','fallback'], true);
        $remote = in_array($mode, ['url','fallback'], true);
        if (!isset(self::networks()[$zone]) || !in_array($mode, ['manual','url','tic','fallback','legacy'], true)
            || ($zone && $mode === 'legacy')) {
            return new WP_Error('invalid_source', __('Select a configured network and source.', 'anything-goes-bbs'));
        }
        $feed = $input['feed'] ?? '';
        $pattern = strtoupper(trim($input['pattern'] ?? ''));
        if ($tic && (!isset(self::feeds($zone)[$feed]) || !preg_match('/^[A-Z0-9_-][A-Z0-9_?.*-]{1,126}$/D', $pattern)
            || substr_count($pattern, '*') > 1)) {
            return new WP_Error('invalid_feed', __('Choose an enabled uplink and area and a filename pattern with a literal prefix.', 'anything-goes-bbs'));
        }
        $url = trim($input['url'] ?? '');
        if (!$remote) { $url = $zone ? '' : self::SOURCE_URL; }
        if ($remote && (!preg_match('~^https?://~i', $url) || !wp_http_validate_url($url))) {
            return new WP_Error('invalid_url', __('Choose a public HTTP or HTTPS URL without credentials.', 'anything-goes-bbs'));
        }
        $sources = (array) get_option(self::SOURCES, []);
        if ($mode === 'legacy') {
            unset($sources[$zone]);
        } else {
            $sources[$zone] = [
                'mode'=>$mode, 'feed'=>$tic ? $feed : '', 'pattern'=>$pattern, 'url'=>$url,
                'frequency'=>($input['frequency'] ?? '') === 'weekly' ? 'weekly' : 'daily',
                'weekly_day'=>max(0, min(6, (int) ($input['weekly_day'] ?? 5))),
                'network'=>self::networks()[$zone],
            ];
        }
        if (!update_option(self::SOURCES, $sources, false) && get_option(self::SOURCES, []) !== $sources) {
            return new WP_Error('save_failed', __('Could not save the nodelist source.', 'anything-goes-bbs'));
        }
        wp_clear_scheduled_hook(self::SOURCE_HOOK, [$zone]);
        self::ensure_schedule();
        return true;
    }

    public static function source_action(): void
    {
        self::require_admin();
        check_admin_referer('cm_fido_nodelist_source');
        $input = [];
        foreach (['zone','operation','mode','feed','pattern','url','frequency','weekly_day','file_id','delivery'] as $field) {
            $input[$field] = is_string($_POST[$field] ?? null) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
        }
        $zone = filter_var($input['zone'], FILTER_VALIDATE_INT);
        if ($zone === false || !isset(self::networks()[$zone])) { wp_die(esc_html__('Invalid network.', 'anything-goes-bbs')); }
        $source = self::source($zone);
        $action = $input['operation'];
        if ($input['file_id'] === '') { $input['file_id'] = $input['delivery']; }
        if ($action === 'save') {
            $result = self::save_source($zone, $input);
        } elseif ($action === 'reprocess' && ctype_digit($input['file_id'])) {
            $result = self::process_tic($zone, (int) $input['file_id'], true);
        } elseif ($action === 'check' && in_array($source['mode'], ['url','fallback'], true)) {
            $result = self::fetch_source($zone, $source);
        } elseif ($action === 'check' && $source['mode'] === 'tic') {
            $rows = self::candidates($zone);
            $result = $rows ? self::process_tic($zone, (int) reset($rows)['id'], false)
                : new WP_Error('no_delivery', __('No matching retained delivery.', 'anything-goes-bbs'));
        } else {
            $result = new WP_Error('invalid_operation', __('Select a saved source and a valid action.', 'anything-goes-bbs'));
        }
        if (is_wp_error($result)) {
            self::set_notice('error', [$result->get_error_message()]);
        } else {
            self::set_notice('success', [$result === true ? __('Nodelist source saved.', 'anything-goes-bbs')
                : __('Stored edition', 'anything-goes-bbs') . ' ' . $result['edition']]);
        }
        self::redirect_to_settings();
    }

    private static function source_panel(): void
    {
        $modes = [
            'manual'=>__('Manual upload only', 'anything-goes-bbs'),
            'tic'=>__('Authorized file echo', 'anything-goes-bbs'),
            'url'=>__('Scheduled URL', 'anything-goes-bbs'),
            'fallback'=>__('File echo with URL fallback', 'anything-goes-bbs'),
            'legacy'=>__('Existing FidoNet download schedule', 'anything-goes-bbs'),
        ];
        ?>
        <h3><?php esc_html_e('Nodelist sources', 'anything-goes-bbs'); ?></h3>
        <p><?php esc_html_e('A mapped file echo may update the directory immediately, even during public review. Public approval and distribution remain separate. Use complete text or ZIP editions only.', 'anything-goes-bbs'); ?></p>
        <?php if (!class_exists('ZipArchive')) : ?>
            <p><strong><?php esc_html_e('ZIP support is unavailable in this PHP runtime. Enable PHP ZIP for both WordPress and the receiving worker.', 'anything-goes-bbs'); ?></strong></p>
        <?php endif; ?>
        <?php foreach (self::networks() as $zone => $network) :
            $source = self::source($zone);
            $state = (array) get_option(self::state_option($zone), []);
            $history = (array) get_option(self::state_option($zone) . '_history', []);
            $next = wp_next_scheduled(self::SOURCE_HOOK, [$zone]);
            $feeds = self::feeds($zone);
            ?>
            <details class="card" style="max-width:900px">
                <summary style="cursor:pointer"><strong><?php echo esc_html($network); ?></strong>
                    — <?php echo esc_html($modes[$source['mode']] . ' · ' . ($state['edition'] ?? __('No edition', 'anything-goes-bbs'))); ?>
                    — <?php esc_html_e('Configure', 'anything-goes-bbs'); ?>
                </summary>
                <p><?php echo esc_html($history[0] ?? __('No source checks recorded.', 'anything-goes-bbs')); ?></p>
                <?php if ($source['feed'] && !isset($feeds[$source['feed']])) : ?>
                    <p><?php esc_html_e('The saved uplink or area is unavailable. TIC imports are blocked until it is authorized again.', 'anything-goes-bbs'); ?></p>
                <?php endif; ?>
                <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                    <input type="hidden" name="action" value="cm_fido_nodelist_source">
                    <input type="hidden" name="zone" value="<?php echo (int) $zone; ?>">
                    <?php wp_nonce_field('cm_fido_nodelist_source'); ?>
                    <p><label><?php esc_html_e('Source', 'anything-goes-bbs'); ?> <select name="mode">
                        <?php foreach ($modes as $mode => $label) :
                            if ($zone && $mode === 'legacy') { continue; } ?>
                            <option value="<?php echo esc_attr($mode); ?>" <?php selected($mode, $source['mode']); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label></p>
                    <p><label><?php esc_html_e('Authorized file echo, area and uplink', 'anything-goes-bbs'); ?> <select name="feed">
                        <option value=""><?php esc_html_e('Choose a mapped file echo', 'anything-goes-bbs'); ?></option>
                        <?php foreach ($feeds as $key => $name) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($key, $source['feed']); ?>><?php echo esc_html($name); ?></option>
                        <?php endforeach; ?>
                    </select></label></p>
                    <p><label><?php esc_html_e('Filename pattern', 'anything-goes-bbs'); ?> <input name="pattern" value="<?php echo esc_attr($source['pattern']); ?>"></label>
                        <?php esc_html_e('Example NODELIST.Z??. Use ? for one character or * for several. Compression is detected automatically.', 'anything-goes-bbs'); ?></p>
                    <p><label><?php esc_html_e('Download URL', 'anything-goes-bbs'); ?> <input class="large-text" name="url" type="url" value="<?php echo esc_attr($source['url']); ?>"></label></p>
                    <p><label><?php esc_html_e('URL schedule', 'anything-goes-bbs'); ?>
                        <select name="frequency">
                            <option value="daily"><?php esc_html_e('Daily', 'anything-goes-bbs'); ?></option>
                            <option value="weekly" <?php selected($source['frequency'], 'weekly'); ?>><?php esc_html_e('Weekly', 'anything-goes-bbs'); ?></option>
                        </select></label>
                        <label><?php esc_html_e('Weekly day', 'anything-goes-bbs'); ?> <select name="weekly_day">
                            <?php for ($d = 0; $d < 7; ++$d) : ?>
                                <option value="<?php echo (int) $d; ?>" <?php selected($source['weekly_day'], $d); ?>><?php echo esc_html($GLOBALS['wp_locale']->get_weekday($d)); ?></option>
                            <?php endfor; ?>
                        </select></label>
                    </p>
                    <p class="description"><?php esc_html_e('Fallback runs when the edition is missing or at least seven days old. Check now uses the saved URL if configured, otherwise the last matching delivery.', 'anything-goes-bbs'); ?></p>
                    <?php if ($next) : ?><p><?php echo esc_html(wp_date('Y-m-d H:i T', $next)); ?></p><?php endif; ?>
                    <button class="button button-primary" name="operation" value="save"><?php esc_html_e('Save source', 'anything-goes-bbs'); ?></button>
                    <?php if (in_array($source['mode'], ['tic','url','fallback'], true)) : ?>
                        <button class="button" name="operation" value="check"><?php esc_html_e('Check now', 'anything-goes-bbs'); ?></button>
                    <?php endif; ?>
                    <?php if (in_array($source['mode'], ['tic','fallback'], true)) : ?>
                        <p><label><?php esc_html_e('Recent matching deliveries', 'anything-goes-bbs'); ?>
                            <select name="delivery">
                                <option value=""><?php esc_html_e('Select a delivery', 'anything-goes-bbs'); ?></option>
                                <?php foreach (self::candidates($zone) as $file) : ?>
                                    <option value="<?php echo (int) $file['id']; ?>"><?php echo esc_html('#' . $file['id'] . ' ' . $file['filename'] . ' · ' . $file['submitted_at'] . ' UTC'); ?></option>
                                <?php endforeach; ?>
                            </select></label>
                            <label><?php esc_html_e('Or override with file ID', 'anything-goes-bbs'); ?> <input name="file_id" size="7" inputmode="numeric"></label>
                            <button class="button" name="operation" value="reprocess"><?php esc_html_e('Reprocess', 'anything-goes-bbs'); ?></button></p>
                        <p class="description"><?php esc_html_e('Reprocess verifies the saved source and can rebuild the same edition. Older and conflicting editions are blocked.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                </form>
                <details><summary><?php esc_html_e('View history', 'anything-goes-bbs'); ?></summary><ol>
                    <?php foreach ($history as $event) : ?><li><?php echo esc_html($event); ?></li><?php endforeach; ?>
                </ol></details>
            </details>
        <?php endforeach;
    }
}
