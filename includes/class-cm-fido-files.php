<?php
/**
 * Caller file catalog and WordPress file-area administration.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

final class CM_FIDO_Files
{
    private const PAGE = 'cm-fido-files';
    private const OPTION = 'cm_fido_files_settings';
    private const FEEDS_OPTION = 'cm_fido_file_echo_feeds';
    private static string $admin_notice = '';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 20);
        add_action('admin_init', [self::class, 'install']);
        add_action('admin_post_cm_fido_review_file', [self::class, 'review_download']);
    }

    public static function install(): void
    {
        if (CM_FIDO_Schema::current('cm_fido_files_schema', '5') || !current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $areas = self::table('areas');
        $files = self::table('entries');
        $receipts = self::table('receipts');
        $collation = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE $areas (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            name varchar(100) NOT NULL,
            description text NOT NULL,
            can_list tinyint NOT NULL DEFAULT 0,
            can_download tinyint NOT NULL DEFAULT 0,
            can_upload tinyint NOT NULL DEFAULT 0,
            transit_only tinyint NOT NULL DEFAULT 0,
            tic_area_key char(64) DEFAULT NULL,
            tic_peer varchar(96) DEFAULT NULL,
            tic_tag varchar(80) DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY tic_area_key (tic_area_key)
        ) $collation;", 'cm_fido_files_schema', '5')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE $files (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            area_id bigint unsigned NOT NULL,
            caller_key varchar(40) NOT NULL,
            filename varchar(128) NOT NULL,
            description text NOT NULL,
            directory text NOT NULL,
            object_key char(64) NOT NULL,
            byte_count bigint unsigned NOT NULL,
            status varchar(12) NOT NULL,
            submitted_at datetime NOT NULL,
            reviewed_at datetime DEFAULT NULL,
            reviewer bigint unsigned DEFAULT NULL,
            tic_meta longtext DEFAULT NULL,
            replaces_id bigint unsigned NOT NULL DEFAULT 0,
            forward_pending tinyint NOT NULL DEFAULT 0,
            forward_after bigint unsigned NOT NULL DEFAULT 0,
            KEY forward_pending (forward_pending,forward_after,id),
            PRIMARY KEY  (id),
            UNIQUE KEY object_key (object_key),
            KEY area_status (area_id,status,id),
            KEY caller_status (caller_key,status,id),
            KEY review_status (status,id)
        ) $collation;", 'cm_fido_files_schema', '5')) {
            return;
        }
        if (!CM_FIDO_Schema::apply("CREATE TABLE $receipts (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            file_id bigint unsigned NOT NULL,
            caller_key varchar(40) NOT NULL,
            protocol varchar(8) NOT NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY file_caller (file_id,caller_key)
        ) $collation;", 'cm_fido_files_schema', '5')) {
            return;
        }
        $subscriptions = self::table('subscriptions');
        $requests = self::table('fix_requests');
        if (!CM_FIDO_Schema::apply("CREATE TABLE $subscriptions (
            peer varchar(96) NOT NULL,
            area_tag varchar(80) NOT NULL,
            active tinyint NOT NULL DEFAULT 1,
            PRIMARY KEY  (peer,area_tag)
        ) $collation;", 'cm_fido_files_schema', '5') || !CM_FIDO_Schema::apply("CREATE TABLE $requests (
            request_key char(64) NOT NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (request_key)
        ) $collation;", 'cm_fido_files_schema', '5') || !CM_FIDO_File_Hatch::install($collation)) {
            CM_FIDO_Schema::invalidate('cm_fido_files_schema', '5');
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify schema installation.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($areas))) === $areas
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($files))) === $files
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($receipts))) === $receipts
            && $wpdb->get_var($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s AND Non_unique = 0', $areas, 'tic_area_key'), 2) === 'tic_area_key'
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $areas, $wpdb->esc_like('tic_peer'))) === 'tic_peer'
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $areas, $wpdb->esc_like('tic_tag'))) === 'tic_tag') {
            CM_FIDO_Schema::mark('cm_fido_files_schema', '5');
        }
    }

    private static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_file_' . $suffix;
    }

    private static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + ['enabled' => false, 'directory' => '', 'max_mib' => 10, 'wildcard_replaces' => false];
    }

    public static function enabled(): bool
    {
        return in_array(get_option('cm_fido_files_schema'), ['1', '2', '3', '4', '5'], true) && !empty(self::settings()['enabled']);
    }

    public static function url(array $query = []): string
    {
        return add_query_arg(['caller_files' => '1'] + $query, CM_FIDO_BBS_URL::url());
    }

    private static function field(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? wp_unslash($input[$key]) : '';
    }

    private static function private_directory(string $path): ?string
    {
        $document_root_path = self::field($_SERVER, 'DOCUMENT_ROOT');
        if (!str_starts_with($path, DIRECTORY_SEPARATOR) || ($document_root_path === '' && PHP_SAPI !== 'cli')) {
            return null;
        }
        $directory = realpath($path);
        $document_root = $document_root_path === '' ? null : realpath($document_root_path);
        if ($directory === false || $directory === DIRECTORY_SEPARATOR || $document_root === false || !is_dir($directory)) {
            return null;
        }
        foreach ([$document_root, realpath(ABSPATH), realpath(WP_CONTENT_DIR)] as $root) {
            if ($root && ($directory === $root || str_starts_with($directory, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                return null;
            }
        }
        return $directory;
    }

    public static function menu(): void
    {
        $hook = add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('File Settings', 'anything-goes-bbs'), __('File Settings', 'anything-goes-bbs'),
            'manage_options', self::PAGE, [self::class, 'admin']);
        if ($hook) {
            add_action('load-' . $hook, [self::class, 'handle_admin_post']);
        }
    }

    public static function areas(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current area settings shared with the CLI worker.
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY name, id', self::table('areas')), ARRAY_A) ?: [];
    }

    private static function area(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current area permissions.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table('areas'), $id), ARRAY_A);
    }

    private static function save_admin(): string
    {
        global $wpdb;
        check_admin_referer('cm_fido_files_admin');
        $operation = self::field($_POST, 'operation');
        $id = absint(self::field($_POST, 'id'));
        $saved = false;
        if ($operation === 'review') {
            $operation = self::field($_POST, 'decision');
        }
        if ($operation === 'settings') {
            $enabled = self::field($_POST, 'enabled') === '1';
            $input = trim(self::field($_POST, 'directory'));
            $directory = $input === '' ? '' : self::private_directory($input);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify write access as the current PHP process.
            if ($directory === null || ($enabled && (!$directory || !is_writable($directory)))) {
                return __('Choose an existing writable directory outside the web root.', 'anything-goes-bbs');
            }
            update_option(self::OPTION, [
                'enabled' => $enabled,
                'directory' => $directory,
                'max_mib' => max(1, min(100, absint(self::field($_POST, 'max_mib')))),
                'wildcard_replaces' => self::field($_POST, 'wildcard_replaces') === '1',
            ], false);
            $saved = true;
        } elseif ($operation === 'tic_backfill') {
            return self::backfill_tic($id, self::field($_POST, 'queue_backfill') === '1');
        } elseif ($operation === 'filefix_outbound') {
            $peer = self::feed_key(self::field($_POST, 'peer'));
            $commands = preg_split('/\r\n|\r|\n/', trim(self::field($_POST, 'commands')), -1, PREG_SPLIT_NO_EMPTY);
            $result = CM_FIDO_Messages::queue_filefix_request($peer, $commands ?: []);
            return !empty($result['success']) ? __('Saved.', 'anything-goes-bbs') : (string) $result['message'];
        } elseif ($operation === 'tic_feed') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The nonce-checked handler unslashes and validates the individual feed fields.
            return self::save_tic_feed($_POST);
        } elseif ($operation === 'hatch') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The nonce-checked handler unslashes and validates the selected route and filename.
            return self::save_hatch($id, $_POST);
        } elseif ($operation === 'cancel_hatch' && CM_FIDO_File_Hatch::ready()) {
            $saved = CM_FIDO_File_Hatch::cancel($id);
        } elseif ($operation === 'area') {
            $name = sanitize_text_field(self::field($_POST, 'name'));
            if ($name === '' || strlen($name) > 100) {
                return __('Enter an area name of up to 100 bytes.', 'anything-goes-bbs');
            }
            $values = ['name' => $name, 'description' => sanitize_textarea_field(self::field($_POST, 'description'))];
            foreach (['can_list', 'can_download', 'can_upload'] as $right) {
                $values[$right] = self::field($_POST, $right) === '1' ? 1 : 0;
            }
            if (self::relay_ready()) {
                $values['transit_only'] = self::field($_POST, 'transit_only') === '1' ? 1 : 0;
                if ($values['transit_only']) { $values['can_list'] = $values['can_download'] = $values['can_upload'] = 0; }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Save the authorized area settings.
            $saved = $id ? false !== $wpdb->update(self::table('areas'), $values, ['id' => $id])
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert the authorized area settings.
                : false !== $wpdb->insert(self::table('areas'), $values);
        } elseif (in_array($operation, ['approve', 'replace', 'reject'], true)) {
            if (self::relay_ready()) {
                return self::moderate($id, $operation, sanitize_textarea_field(self::field($_POST, 'description')));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit the sysop’s moderation decision.
            $saved = 1 === $wpdb->update(self::table('entries'), [
                'status' => $operation === 'approve' ? 'published' : 'rejected',
                'description' => sanitize_textarea_field(self::field($_POST, 'description')),
                'reviewed_at' => current_time('mysql', true),
                'reviewer' => get_current_user_id(),
            ], ['id' => $id, 'status' => 'pending']);
        }
        return $saved ? __('Saved.', 'anything-goes-bbs') : __('The change could not be saved or was already reviewed.', 'anything-goes-bbs');
    }

    private static function checkbox(string $name, string $label, bool $checked): void
    {
        echo '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1"'
            . checked($checked, true, false) . '> ' . esc_html($label) . '</label> ';
    }

    private static function admin_form(string $operation, ?int $id = 0): void
    {
        echo '<form method="post"><input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        if ($id !== null) {
            echo '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
        }
        wp_nonce_field('cm_fido_files_admin');
    }

    public static function handle_admin_post(): void
    {
        if (!current_user_can('manage_options') || self::field($_SERVER, 'REQUEST_METHOD') !== 'POST') {
            return;
        }
        self::$admin_notice = self::save_admin();
        if (self::$admin_notice === __('Saved.', 'anything-goes-bbs')) {
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => '1'], admin_url('admin.php')), 303);
            exit;
        }
    }

    public static function admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage file areas.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $notice = self::$admin_notice;
        $settings = self::settings();
        echo '<div class="wrap"><h1>' . esc_html__('File Settings', 'anything-goes-bbs') . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read a display-only success flag.
        if ($notice !== '' || self::field($_GET, 'saved') === '1') {
            echo '<div class="notice notice-info"><p>' . esc_html($notice ?: __('Saved.', 'anything-goes-bbs')) . '</p></div>';
        }
        self::admin_form('settings');
        echo '<p>';
        self::checkbox('enabled', __('Enable caller file areas', 'anything-goes-bbs'), (bool) $settings['enabled']);
        echo '</p><p><label>' . esc_html__('Private storage directory', 'anything-goes-bbs')
            . ' <input class="regular-text" name="directory" value="' . esc_attr($settings['directory']) . '"></label></p>'
            . '<p>' . esc_html__('Use a writable directory outside the web root with no web-server alias. Changing it affects future uploads. The Telnet service user needs write access for direct YMODEM or ZMODEM uploads, which enter the same review queue.', 'anything-goes-bbs') . '</p>'
            . '<p><label>' . esc_html__('Maximum upload size (MiB)', 'anything-goes-bbs')
            . ' <input type="number" name="max_mib" min="1" max="100" value="' . esc_attr((string) $settings['max_mib']) . '"></label></p>';
        self::checkbox('wildcard_replaces', __('Allow a TIC Replaces wildcard only if it identifies one prior received file in the same area; explicit review remains mandatory', 'anything-goes-bbs'), !empty($settings['wildcard_replaces']));
        submit_button(__('Save file settings', 'anything-goes-bbs'));
        echo '</form><h2>' . esc_html__('File areas', 'anything-goes-bbs') . '</h2>';
        $areas = self::areas();
        $areas[] = ['id' => 0, 'name' => '', 'description' => '', 'can_list' => 0, 'can_download' => 0, 'can_upload' => 0];
        foreach ($areas as $area) {
            self::admin_form('area', (int) $area['id']);
            if ($area['id']) {
                self::render_area_feed($area);
            }
            echo '<p><label>' . esc_html__('Area name', 'anything-goes-bbs') . ' <input name="name" maxlength="100" required value="'
                . esc_attr($area['name']) . '"></label></p><p><label>' . esc_html__('Description', 'anything-goes-bbs')
                . ' <textarea name="description">' . esc_textarea($area['description']) . '</textarea></label></p><p>';
            self::checkbox('can_list', __('Allow signed-in callers to list', 'anything-goes-bbs'), (bool) $area['can_list']);
            self::checkbox('can_download', __('Allow signed-in callers to download', 'anything-goes-bbs'), (bool) $area['can_download']);
            self::checkbox('can_upload', __('Allow verified callers to upload', 'anything-goes-bbs'), (bool) $area['can_upload']);
            if (self::relay_ready()) { self::checkbox('transit_only', __('Transit only — never list, download or upload locally; automatically accept matched TICs except Replaces', 'anything-goes-bbs'), !empty($area['transit_only'])); }
            echo '</p>';
            submit_button($area['id'] ? __('Save area', 'anything-goes-bbs') : __('Add area', 'anything-goes-bbs'), 'secondary');
            echo '</form><hr>';
        }
        self::render_tic_feeds();
        self::review_queue();
        self::tic_review();
        self::render_hatches();
        if (self::relay_ready()) {
            echo '<h2>' . esc_html__('Recover legacy TIC provenance', 'anything-goes-bbs') . '</h2><p>' . esc_html__('Recover a received file by catalog ID only when its original authenticated receipt and stored payload match uniquely. Missing or conflicting metadata cannot be reconstructed.', 'anything-goes-bbs') . '</p>';
            self::admin_form('tic_backfill', null);
            echo '<p><label>' . esc_html__('File ID', 'anything-goes-bbs') . ' <input type="number" name="id" min="1" required></label></p><p>';
            self::checkbox('queue_backfill', __('Queue this recovered file for currently eligible downstream links', 'anything-goes-bbs'), false);
            echo '</p>';
            submit_button(__('Recover retained provenance', 'anything-goes-bbs'), 'secondary');
            echo '</form>';
        }
        echo '</div>';
    }

    private static function published_file(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current publication state.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d AND status = 'published'",
            self::table('entries'), $id
        ), ARRAY_A);
    }

    public static function hatch_payload(int $id, bool $relay = false): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        $file = $relay && self::relay_ready() ? $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND status IN ('published','transit','superseded')", self::table('entries'), $id), ARRAY_A) : self::published_file($id);
        if (!$file || (int) $file['byte_count'] > CM_FIDO_File_Hatch::MAX_BYTES) {
            return null;
        }
        $stream = self::open_file($file);
        if (!$stream) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, CM_FIDO_File_Hatch::MAX_BYTES + 1);
            return is_string($bytes) && strlen($bytes) === (int) $file['byte_count'] ? $bytes : null;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
            fclose($stream);
        }
    }

    private static function hatch_routes(): array
    {
        $routes = [];
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $local = self::feed_key((string) ($settings['primary_aka'] ?? ''));
        if ($local === '') {
            return $routes;
        }
        foreach (self::feed_nodes() as $peer => $node) {
            if (empty($node['enabled']) || empty($node['binkp_password'])) {
                continue;
            }
            $feed = self::tic_feed($peer);
            if (empty($feed['enabled'])) {
                continue;
            }
            foreach ($feed['areas'] as $tag => $area) {
                $routes[$peer . '|' . $tag] = [
                    'peer' => $peer, 'tag' => $tag, 'area' => (int) $area,
                    'local' => $local, 'password' => (string) ($feed['password'] ?? ''),
                ];
            }
        }
        return $routes;
    }

    private static function save_hatch(int $id, array $input): string
    {
        if (!self::enabled() || !CM_FIDO_File_Hatch::ready()) {
            return __('Enable file areas and complete the file settings upgrade first.', 'anything-goes-bbs');
        }
        $route = self::hatch_routes()[self::field($input, 'hatch_route')] ?? null;
        $file = self::published_file($id);
        if (!$route || !$file || $route['area'] !== (int) $file['area_id']) {
            return __('Choose an approved file and an enabled upstream mapping for its area.', 'anything-goes-bbs');
        }
        if (str_starts_with($file['caller_key'], 'tic:')) {
            return __('Imported file echoes retain their original origin. Choose a locally uploaded file to hatch.', 'anything-goes-bbs');
        }
        $bytes = self::hatch_payload($id);
        if ($bytes === null) {
            return __('The approved file is unavailable or exceeds 10 MiB.', 'anything-goes-bbs');
        }
        try {
            $job = CM_FIDO_File_Hatch::prepare($file, $route, $bytes, self::field($input, 'wire_name'), time());
        } catch (InvalidArgumentException $error) {
            return $error->getMessage();
        }
        return CM_FIDO_File_Hatch::enqueue($job) ? __('Saved.', 'anything-goes-bbs')
            : __('The file could not be queued or was already hatched to that link and tag.', 'anything-goes-bbs');
    }

    private static function render_hatches(): void
    {
        echo '<h2 id="bbs-hatch">' . esc_html__('Manual file hatch', 'anything-goes-bbs') . '</h2>';
        if (!CM_FIDO_File_Hatch::ready()) {
            echo '<p>' . esc_html__('The outbound file queue is unavailable until the database upgrade completes.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $routes = self::hatch_routes();
        if (self::enabled() && $routes) {
            self::admin_form('hatch', null);
            echo '<p><label>' . esc_html__('Approved local file ID', 'anything-goes-bbs')
                . ' <input name="id" type="number" min="1" required></label></p>'
                . '<p><label>' . esc_html__('Upstream file echo', 'anything-goes-bbs') . ' <select name="hatch_route" required>';
            foreach ($routes as $value => $route) {
                echo '<option value="' . esc_attr($value) . '">' . esc_html($route['tag'] . ' → ' . $route['peer'] . ' · Area ' . $route['area']) . '</option>';
            }
            echo '</select></label></p><p><label>' . esc_html__('Payload wire name (optional 8.3)', 'anything-goes-bbs')
                . ' <input name="wire_name" maxlength="12"></label></p>';
            submit_button(__('Queue hatch for BinkP', 'anything-goes-bbs'), 'secondary');
            echo '</form>';
        } else {
            echo '<p>' . esc_html__('Enable file areas and map an area to a password-protected upstream to hatch files.', 'anything-goes-bbs') . '</p>';
        }
        if (self::relay_ready()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
            $pending = $wpdb->get_results($wpdb->prepare('SELECT id,filename FROM %i WHERE forward_pending=1 ORDER BY id LIMIT 50', self::table('entries')), ARRAY_A) ?: [];
            foreach ($pending as $item) { echo '<p>' . esc_html('Downstream queue creation pending or retrying: #' . $item['id'] . ' ' . $item['filename']) . '</p>'; }
        }
        echo '<h3>' . esc_html__('Recent hatch and downstream deliveries', 'anything-goes-bbs') . '</h3><ul>';
        foreach (CM_FIDO_File_Hatch::recent() as $job) {
            $status = $job['cancelled'] ? __('Cancelled', 'anything-goes-bbs')
                : ($job['payload_sent'] && $job['tic_sent'] ? __('Transport delivered', 'anything-goes-bbs') : __('Queued', 'anything-goes-bbs'));
            echo '<li>' . esc_html($job['payload_name'] . ' · ' . $job['peer'] . ' · ' . $job['area_tag'] . ' · ' . $status)
                . ' · ' . esc_html($job['payload_sent'] ? __('Payload received', 'anything-goes-bbs') : __('Payload pending', 'anything-goes-bbs'))
                . ' · ' . esc_html($job['tic_sent'] ? __('TIC received', 'anything-goes-bbs') : __('TIC pending', 'anything-goes-bbs'));
            if ($job['last_error'] !== '') {
                echo ' · ' . esc_html($job['last_error']);
            }
            if (!$job['cancelled'] && !($job['payload_sent'] && $job['tic_sent']) && (int) $job['claim_until'] <= time()) {
                self::admin_form('cancel_hatch', (int) $job['id']);
                submit_button(__('Cancel remaining delivery', 'anything-goes-bbs'), 'secondary small', 'submit', false);
                echo '</form>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }

    /** Return the private file area directory after WordPress path validation. */
    public static function tic_storage(): ?string
    {
        return self::enabled() ? self::private_directory(self::settings()['directory']) : null;
    }

    private static function auto_create_tic_area(array $tic, array $payload): int
    {
        global $wpdb;
        if (!in_array(get_option('cm_fido_files_schema'), ['3', '4', '5'], true)) {
            throw new RuntimeException('Open File Settings as a sysop to complete the file-area upgrade.');
        }
        $key = hash('sha256', $payload['link'] . ':' . $tic['tag']);
        /* translators: 1: file echo area tag, 2: upstream peer address. */
        $description = sprintf(__('Automatically created for file echo %1$s from %2$s.', 'anything-goes-bbs'),
            $tic['tag'], ($payload['peer'] ?? '') ?: $payload['link']);
        if (!empty($tic['area_description'])) {
            $description .= ' ' . sanitize_textarea_field($tic['area_description']);
        }
        // A different link with the same tag gets its own area unless explicitly mapped.
        // The unique key preserves existing permissions and title on repeated imports.
        $table = self::table('areas');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Create the area once across intake workers.
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (name, description, tic_area_key, tic_peer, tic_tag) VALUES (%s, %s, %s, %s, %s)
            ON DUPLICATE KEY UPDATE id = id',
            $table, $tic['tag'], $description, $key, self::feed_key((string) ($payload['peer'] ?? '')), $tic['tag']
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the ID from the concurrent-safe area creation.
        $id = $result === false ? 0 : (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE tic_area_key = %s', $table, $key
        ));
        if (!$id) {
            throw new RuntimeException('Could not save the automatically created file area.');
        }
        return $id;
    }

    /** Called while the TIC inbox lock is held. Incoming files always require review. */
    public static function queue_tic(array $tic, string $source, array $payload): array
    {
        global $wpdb;
        $directory = self::tic_storage();
        if ($directory && !$tic['area'] && !empty($tic['auto_create'])) {
            $tic['area'] = self::auto_create_tic_area($tic, $payload);
        }
        $area = $tic['area'] ? self::area($tic['area']) : null;
        if (!$directory || !$area) {
            return ['status' => 'quarantined', 'file_id' => null];
        }
        if (self::relay_ready()) {
            $local = self::feed_key((string) (get_option(CM_FIDO_Settings::OPTION_NAME, [])['primary_aka'] ?? ''));
            // The local system is normally in Seenby; only Origin/Path/From indicate return loops.
            if ($local && self::relay_loop($tic, $local, true)) { return ['status' => 'quarantined', 'file_id' => null]; }
        }
        $key = hash('sha256', 'tic:' . $tic['area'] . ':' . strtolower($tic['name']) . ':' . $payload['sha']);
        $entries = self::table('entries');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live import state before publishing the file.
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE area_id = %d
            AND (object_key = %s OR (LOWER(filename) = %s AND status IN ('pending', 'published', 'transit')))
            ORDER BY (object_key = %s) DESC, id LIMIT 1",
            $entries, $tic['area'], $key, strtolower($tic['name']), $key
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new RuntimeException('Could not check the file catalog.');
        }
        $replacement = 0;
        if ($existing && $existing['object_key'] === $key) {
            if (self::relay_ready() && !empty($existing['forward_pending'])) { self::flush_forwarding((int) $existing['id']); }
            return ['status' => 'duplicate', 'file_id' => (int) $existing['id']];
        }
        if (self::relay_ready() && !empty($tic['replaces'])) {
            $old = self::replacement_targets((int) $tic['area'], $tic['replaces']);
            if (count($old ?: []) !== 1 || empty($old[0]['tic_meta']) || ($existing && (int) $existing['id'] !== (int) $old[0]['id'])) {
                return ['status' => 'conflict', 'file_id' => null];
            }
            $prior = json_decode($old[0]['tic_meta'], true);
            if (!is_array($prior) || self::feed_key($prior['origin'] ?? '') === '' || self::feed_key($prior['origin'] ?? '') !== self::feed_key($tic['origin'])) { return ['status' => 'conflict', 'file_id' => null]; }
            $replacement = (int) $old[0]['id'];
        } elseif ($existing) {
            return ['status' => 'conflict', 'file_id' => (int) $existing['id']];
        }
        $path = $directory . DIRECTORY_SEPARATOR . $key;
        $temporary = $path . '.tic-part';
        $mode = ((fileperms($directory) ?: 0) & 02000) !== 0 ? 0640 : 0600;
        // The stable name lets a retry recover if catalog insertion failed after the rename.
        if (!is_file($path) || is_link($path) || hash_file('sha256', $path) !== $payload['sha']) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce local private or shared-group permissions.
            if (!copy($source, $temporary) || !chmod($temporary, $mode)
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically publish the verified local staging file.
                || hash_file('sha256', $temporary) !== $payload['sha'] || !rename($temporary, $path)) {
                if (is_file($temporary)) {
                    wp_delete_file($temporary);
                }
                throw new RuntimeException('Could not stage the catalog file.');
            }
        }
        $description = sanitize_textarea_field($tic['description']) ?: $tic['name'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record the staged file in the catalog.
        $row = [
            'area_id' => $tic['area'], 'caller_key' => 'tic:' . substr($payload['link'], 0, 36),
            'filename' => $tic['name'], 'description' => $description, 'directory' => $directory,
            'object_key' => $key, 'byte_count' => $payload['bytes'], 'status' => 'pending',
            'submitted_at' => current_time('mysql', true),
        ];
        if (self::relay_ready()) {
            $tic['peer'] = (string) ($payload['peer'] ?? $tic['from']);
            $tic['sha'] = $payload['sha'];
            $row['tic_meta'] = wp_json_encode($tic);
            if (!$row['tic_meta']) { throw new RuntimeException('Could not preserve TIC metadata.'); }
            $row['replaces_id'] = $replacement;
            if (!empty($area['transit_only']) && !$replacement && empty($tic['replaces'])) {
                $row['status'] = 'transit'; $row['forward_pending'] = 1; $row['reviewed_at'] = current_time('mysql', true);
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Record a newly staged file directly in the plugin catalog.
        if (!$wpdb->insert($entries, $row)) { throw new RuntimeException('Could not record the staged file.'); }
        $id = (int) $wpdb->insert_id;
        if (!empty($row['forward_pending'])) { self::flush_forwarding($id); }
        return ['status' => $row['status'] === 'transit' ? 'transit' : 'pending_review', 'file_id' => $id];
    }

    public static function feed_key(string $address): string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([a-z0-9._-]{1,64}))?$/iD', trim($address), $m)) {
            return '';
        }
        return (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3] . '.' . (int) ($m[4] ?? 0)
            . '@' . strtolower($m[5] ?? 'fidonet');
    }

    public static function tic_feed(string $address): array
    {
        $key = self::feed_key($address);
        $feeds = (array) get_option(self::FEEDS_OPTION, []);
        $feed = $feeds[$key] ?? [];
        if (!empty($feed['enabled'])) {
            $feed['areas'] = ($feed['areas'] ?? []) + self::automatic_tic_mappings($key);
        }
        return $feed;
    }

    public static function outbound_filefix_password(string $address): string
    {
        $key = self::feed_key($address);
        $node = self::feed_nodes()[$key] ?? [];
        if (empty($node['enabled']) || empty($node['binkp_password'])) { return ''; }
        $feeds = (array) get_option(self::FEEDS_OPTION, []);
        $secret = (string) ($feeds[$key]['outbound_filefix_password'] ?? '');
        return preg_match('/^[\x21-\x7e]{1,72}$/D', $secret) ? $secret : '';
    }

    public static function relay_ready(): bool
    {
        return get_option('cm_fido_files_schema') === '5';
    }

    /** Separate, explicit downlink permission and current subscription. */
    public static function downstream(string $peer): array
    {
        if (!self::relay_ready() || !self::enabled()) { return []; }
        $peer = self::feed_key($peer);
        $node = self::feed_nodes()[$peer] ?? [];
        if (empty($node['enabled']) || empty($node['binkp_password'])) { return []; }
        global $wpdb;
        $feed = self::tic_feed($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        $disabled = $wpdb->get_col($wpdb->prepare('SELECT area_tag FROM %i WHERE peer=%s AND active=0', self::table('subscriptions'), $peer));
        if ($wpdb->last_error !== '') { return []; }
        return array_diff_key($feed['downstream'] ?? [], array_fill_keys($disabled ?: [], true));
    }

    /** Compare numeric addresses conservatively when Path/Seenby omits a domain. */
    public static function relay_loop(array $tic, string $peer, bool $rescan = false): bool
    {
        $number = static fn(string $aka): string => explode('@', self::feed_key($aka), 2)[0];
        $target = $number($peer);
        $prior = [$tic['origin'] ?? '', $tic['from'] ?? '', $tic['peer'] ?? ''];
        foreach ($tic['path'] ?? [] as $hop) { $prior[] = preg_split('/\s+/', $hop, 2)[0]; }
        if (!$rescan) { $prior = array_merge($prior, $tic['seenby'] ?? []); }
        return $target === '' || in_array($target, array_map($number, $prior), true);
    }

    private static function relay_job(array $file, string $peer, string $tag, string $request = ''): bool
    {
        $tic = json_decode((string) ($file['tic_meta'] ?? ''), true);
        $local = self::feed_key((string) (get_option(CM_FIDO_Settings::OPTION_NAME, [])['primary_aka'] ?? ''));
        if (!$local || self::feed_key($peer) === $local || !isset(self::downstream($peer)[$tag]) || (int) self::downstream($peer)[$tag] !== (int) $file['area_id']) { return false; }
        if (is_array($tic) && self::relay_loop($tic, $peer, $request !== '')) { return true; }
        $bytes = self::hatch_payload((int) $file['id'], true);
        if ($bytes === null) { return false; }
        $route = ['local' => $local, 'peer' => $peer, 'tag' => $tag, 'password' => self::tic_feed($peer)['password'] ?? ''];
        try {
            if ($tic) {
                $job = CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, time(), $request);
            } else {
                // Only rescan can redistribute a previously hatched local file.
                if ($request === '' || str_starts_with((string) ($file['caller_key'] ?? ''), 'tic:')) { return true; }
                $job = CM_FIDO_File_Hatch::prepare($file, $route, $bytes, '', time());
                $job['delivery_kind'] = 'relay';
                $job['identity_key'] = hash('sha256', 'rescan:' . $job['identity_key'] . ':' . $request);
            }
            return CM_FIDO_File_Hatch::ensure($job);
        } catch (InvalidArgumentException $error) { return false; }
    }

    /** Recover incomplete fan-out on later authenticated sessions as well as on acceptance. */
    public static function flush_forwarding(int $fileId = 0): void
    {
        if (!self::relay_ready() || !self::enabled()) { return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE forward_pending=1 AND status IN ('published','transit') AND (%d=0 OR id=%d) AND forward_after<=%d ORDER BY id LIMIT 20", self::table('entries'), $fileId, $fileId, time()), ARRAY_A) ?: [];
        foreach ($rows as $file) {
            $ok = true;
            foreach (self::feed_nodes() as $peer => $node) {
                $routes = self::downstream($peer);
                if ($wpdb->last_error !== '') { $ok = false; continue; }
                foreach ($routes as $tag => $area) {
                    if ((int) $area === (int) $file['area_id'] && !self::relay_job($file, $peer, $tag)) { $ok = false; }
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
            $wpdb->update(self::table('entries'), ['forward_pending' => $ok ? 0 : 1, 'forward_after' => $ok ? 0 : time() + 300], ['id' => $file['id']]);
        }
    }

    /** Convert only a safe basename glob to a SQL LIKE pattern; no path or arbitrary SQL wildcard. */
    public static function replacement_pattern(string $pattern, bool $allowWildcard): ?string
    {
        if (self::valid_filename($pattern)) { return strtolower($pattern); }
        if (!$allowWildcard || !preg_match('/^[A-Za-z0-9*?][A-Za-z0-9 .*?_-]{0,127}$/D', $pattern)
            || !preg_match('/[A-Za-z0-9]/', $pattern) || str_ends_with($pattern, ' ') || str_ends_with($pattern, '.')
            || !strpbrk($pattern, '*?') || str_contains($pattern, '..')) { return null; }
        return strtolower($pattern);
    }

    private static function replacement_targets(int $area, string $pattern, bool $lock = false): array
    {
        $pattern = self::replacement_pattern($pattern, !empty(self::settings()['wildcard_replaces']));
        if ($pattern === null) { return []; }
        global $wpdb;
        if (!strpbrk($pattern, '*?')) {
            if ($lock) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match current published and transit filenames during replacement checks.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE area_id=%d AND LOWER(filename)=%s AND status IN ('published','transit') FOR UPDATE",
                    self::table('entries'), $area, $pattern), ARRAY_A);
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match current published and transit filenames during replacement checks.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE area_id=%d AND LOWER(filename)=%s AND status IN ('published','transit')",
                    self::table('entries'), $area, $pattern), ARRAY_A);
            }
        } else {
            $like = str_replace(['*', '?'], ['%', '_'], $wpdb->esc_like($pattern));
            if ($lock) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match current published and transit filenames during replacement checks.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE area_id=%d AND LOWER(filename) LIKE %s AND status IN ('published','transit') ORDER BY id LIMIT 2 FOR UPDATE",
                    self::table('entries'), $area, $like), ARRAY_A);
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match current published and transit filenames during replacement checks.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE area_id=%d AND LOWER(filename) LIKE %s AND status IN ('published','transit') ORDER BY id LIMIT 2",
                    self::table('entries'), $area, $like), ARRAY_A);
            }
        }
        return $wpdb->last_error === '' && is_array($rows) ? $rows : [];
    }

    /** Recover only unambiguous provenance from a retained authenticated receipt and the exact original stored bytes. */
    private static function backfill_tic(int $id, bool $queue): string
    {
        if (!self::relay_ready() || !self::enabled() || !$id) { return __('File echo storage is unavailable.', 'anything-goes-bbs'); }
        global $wpdb;
        $table = self::table('entries');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        $file = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND status IN ('published','transit') AND tic_meta IS NULL", $table, $id), ARRAY_A);
        if (!$file || !str_starts_with($file['caller_key'], 'tic:')) { return __('Select a legacy received TIC file without retained provenance.', 'anything-goes-bbs'); }
        $bytes = self::hatch_payload($id, true);
        if ($bytes === null) { return __('The private payload is unavailable or exceeds the file echo limit.', 'anything-goes-bbs'); }
        $sha = hash('sha256', $bytes);
        $crc = hash('crc32b', $bytes);
        $matches = [];
        try {
            foreach (CM_FIDO_TIC::review() as $receipt) {
                $tic = $receipt['tic'] ?? null;
                if (!is_array($tic) || ($receipt['type'] ?? '') !== 'tic' || (int) ($receipt['file_id'] ?? 0) !== $id
                    || !in_array($receipt['status'] ?? '', ['pending_review','duplicate','transit'], true)
                    || $file['caller_key'] !== 'tic:' . substr((string) ($receipt['link'] ?? ''), 0, 36)
                    || strcasecmp((string) ($tic['name'] ?? ''), $file['filename']) !== 0
                    || ($tic['crc'] ?? '') !== $crc || (($tic['size'] ?? null) !== null && (int) $tic['size'] !== strlen($bytes))
                    || !self::feed_key($tic['origin'] ?? '') || !self::feed_key($tic['from'] ?? '') || empty($tic['path']) || empty($tic['seenby'])
                    || !empty($tic['replaces'])
                    || !hash_equals($file['object_key'], hash('sha256', 'tic:' . $file['area_id'] . ':' . strtolower($file['filename']) . ':' . $sha))) { continue; }
                $tic['area'] = (int) $file['area_id'];
                $tic['peer'] = (string) (($receipt['peer'] ?? '') ?: $tic['from']);
                $tic['sha'] = $sha;
                unset($tic['auto_create']);
                $matches[hash('sha256', serialize($tic))] = $tic;
            }
        } catch (Throwable $error) { return __('Private TIC receipts could not be read.', 'anything-goes-bbs'); }
        if (count($matches) !== 1) { return __('No unique matching retained TIC receipt; provenance was not invented or changed.', 'anything-goes-bbs'); }
        $meta = wp_json_encode(reset($matches));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check and update the live file replacement transaction under row locks.
        if (!$meta || 1 !== $wpdb->update($table, ['tic_meta' => $meta, 'forward_pending' => $queue ? 1 : 0, 'forward_after' => 0],
            ['id' => $id, 'tic_meta' => null, 'status' => $file['status'], 'object_key' => $file['object_key']])) {
            return __('The legacy file changed or provenance could not be saved.', 'anything-goes-bbs');
        }
        // Normal existing downstream queue and loop policy; never initiate a connection here.
        if ($queue) { self::flush_forwarding($id); }
        return __('Saved.', 'anything-goes-bbs');
    }

    /** Local moderation is the forwarding gate, except explicitly transit-only areas. */
    private static function moderate(int $id, string $decision, string $description): string
    {
        global $wpdb;
        $table = self::table('entries');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
        $wpdb->query('START TRANSACTION');
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check and update the live file replacement transaction under row locks.
            $file = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND status='pending' FOR UPDATE", $table, $id), ARRAY_A);
            if (!$file) { throw new RuntimeException('Already reviewed.'); }
            $area = self::area((int) $file['area_id']);
            if (!$area) { throw new RuntimeException('Area unavailable.'); }
            $tic = json_decode((string) ($file['tic_meta'] ?? ''), true);
            $replacement = (int) $file['replaces_id'];
            if ($decision !== 'reject' && ($replacement > 0 || !empty($tic['replaces']))) {
                if ($decision !== 'replace' || !$replacement || !$tic) { throw new RuntimeException('Explicit replacement approval is required.'); }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check and update the live file replacement transaction under row locks.
                $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND area_id=%d AND status IN ('published','transit') FOR UPDATE", $table, $replacement, $file['area_id']), ARRAY_A);
                $old_tic = json_decode((string) ($old['tic_meta'] ?? ''), true);
                $targets = self::replacement_targets((int) $file['area_id'], (string) $tic['replaces'], true);
                if (!$old || !$old_tic || count($targets) !== 1 || (int) $targets[0]['id'] !== $replacement
                    || self::feed_key($old_tic['origin'] ?? '') === '' || self::feed_key($old_tic['origin']) !== self::feed_key($tic['origin'])) { throw new RuntimeException('Replacement target changed.'); }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check and update the live file replacement transaction under row locks.
                if (1 !== $wpdb->update($table, ['status' => 'superseded', 'forward_pending' => 0], ['id' => $replacement])) { throw new RuntimeException('Could not supersede old file.'); }
                $tic['approved_replaces'] = $old['filename'];
            } elseif ($decision === 'replace') { throw new RuntimeException('No replacement to approve.'); }
            $accepted = $decision !== 'reject';
            $status = !$accepted ? 'rejected' : (!empty($area['transit_only']) && $tic ? 'transit' : 'published');
            $values = ['status' => $status, 'description' => $description, 'reviewed_at' => current_time('mysql', true), 'reviewer' => get_current_user_id()];
            if ($accepted && $tic) { $values['tic_meta'] = wp_json_encode($tic); $values['forward_pending'] = 1; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check and update the live file replacement transaction under row locks.
            if (1 !== $wpdb->update($table, $values, ['id' => $id, 'status' => 'pending']) || $wpdb->query('COMMIT') === false) { throw new RuntimeException('Could not save decision.'); }
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            $wpdb->query('ROLLBACK');
            return __('Review could not be saved; check the current file and replacement target.', 'anything-goes-bbs');
        }
        self::flush_forwarding($id);
        return __('Saved.', 'anything-goes-bbs');
    }

    /** FileFix requests operate only inside the authenticated netmail import transaction. */
    public static function filefix(string $peer, string $password, string $body, string $key): ?string
    {
        if (!self::relay_ready() || !self::enabled()) { return null; }
        $peer = self::feed_key($peer);
        $feed = self::tic_feed($peer);
        $node = self::feed_nodes()[$peer] ?? [];
        $secret = (string) ($feed['filefix_password'] ?? '');
        if (empty($node['enabled']) || empty($node['binkp_password']) || empty($feed['filefix_enabled'])
            || $secret === '' || !hash_equals(strtolower($secret), strtolower($password))) { return null; }
        global $wpdb;
        $requests = self::table('fix_requests');
        $request = hash('sha256', $peer . ':' . $key);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        $insert = $wpdb->query($wpdb->prepare('INSERT INTO %i (request_key,received_at) VALUES (%s,%s) ON DUPLICATE KEY UPDATE request_key=request_key', $requests, $request, current_time('mysql', true)));
        if ($insert === false) { throw new RuntimeException('FileFix receipt failed.'); }
        if ($insert === 0) { return null; }
        $allowed = $feed['downstream'] ?? [];
        $lines = preg_split('/\r\n|\r|\n/', trim($body), -1, PREG_SPLIT_NO_EMPTY);
        if (strlen($body) > 8192 || count($lines) > 50) { return 'Request exceeds 50 commands or 8192 bytes.'; }
        $out = []; $remaining = 50;
        foreach ($lines as $line) {
            $command = strtoupper(trim($line));
            if (str_starts_with($command, '---')) { break; }
            if ($command === '%HELP') { $out[] = '+TAG, -TAG, %LIST, %QUERY, %RESCAN TAG [count], +TAG R (recent 20).'; continue; }
            if ($command === '%LIST' || $command === '%QUERY') {
                $active = self::downstream($peer);
                $tags = $command === '%LIST' ? $allowed : $active;
                foreach (array_keys($tags) as $tag) { $out[] = $tag . (isset($active[$tag]) ? ' subscribed' : ' available'); }
                if (!$tags) { $out[] = 'No file areas.'; }
                continue;
            }
            $rescan = false; $count = 20; $tag = '';
            if (preg_match('/^%RESCAN +([A-Z0-9][A-Z0-9._-]{0,79})(?: +([1-9][0-9]?))?$/D', $command, $m)) {
                $tag = $m[1]; $count = min(50, (int) ($m[2] ?? 20)); $rescan = true;
            } elseif (preg_match('/^([+-])([A-Z0-9][A-Z0-9._-]{0,79})( +R)?$/D', $command, $m)) {
                $tag = $m[2]; $rescan = $m[1] === '+' && !empty($m[3]);
                if (!isset($allowed[$tag]) || ($m[1] === '-' && !empty($m[3]))) { $out[] = 'Area not permitted.'; continue; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
                if ($wpdb->query($wpdb->prepare('INSERT INTO %i (peer,area_tag,active) VALUES (%s,%s,%d) ON DUPLICATE KEY UPDATE active=VALUES(active)', self::table('subscriptions'), $peer, $tag, $m[1] === '+' ? 1 : 0)) === false) { throw new RuntimeException('Subscription update failed.'); }
                $out[] = $tag . ($m[1] === '+' ? ' subscribed' : ' unsubscribed');
            } else { $out[] = 'Unsupported command. Use %HELP.'; continue; }
            if ($rescan) {
                if (!isset(self::downstream($peer)[$tag])) { $out[] = 'Rescan requires an active permitted subscription.'; continue; }
                if ($remaining <= 0) { $out[] = 'Rescan limit of 50 files per request reached.'; continue; }
                $count = min($count, $remaining);
                $area = (int) $allowed[$tag];
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT f.* FROM %i f WHERE f.area_id=%d AND f.status IN ('published','transit') AND (f.tic_meta IS NOT NULL OR EXISTS (SELECT 1 FROM %i h WHERE h.file_id=f.id AND h.payload_sent=1 AND h.tic_sent=1)) ORDER BY f.id DESC LIMIT %d", self::table('entries'), $area, CM_FIDO_File_Hatch::table(), $count), ARRAY_A);
                if ($wpdb->last_error !== '') { throw new RuntimeException('Could not read rescan history.'); }
                $queued = 0;
                foreach (array_reverse($rows ?: []) as $file) {
                    $meta = json_decode((string) ($file['tic_meta'] ?? ''), true);
                    if ($meta && self::relay_loop($meta, $peer, true)) { continue; }
                    if (!self::relay_job($file, $peer, $tag, $request)) { throw new RuntimeException('Could not retain rescan delivery.'); }
                    ++$queued; --$remaining;
                }
                $out[] = $tag . ': ' . $queued . ' retained files queued for rescan.';
            }
        }
        return substr(implode("\n", $out ?: ['No commands. Use %HELP.']), 0, 16000);
    }

    private static function automatic_tic_mappings(string $key): array
    {
        if ($key === '' || !in_array(get_option('cm_fido_files_schema'), ['3', '4', '5'], true)) {
            return [];
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current peer mappings.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT tic_tag, id FROM %i WHERE tic_peer = %s ORDER BY id',
            self::table('areas'), $key), ARRAY_A) ?: [];
        $mappings = [];
        foreach ($rows as $row) {
            $mappings[$row['tic_tag']] = (int) $row['id'];
        }
        return $mappings;
    }

    private static function feed_nodes(): array
    {
        $nodes = [];
        foreach ((array) get_option('cm_fido_nodes', []) as $node) {
            if (is_array($node) && ($key = self::feed_key((string) ($node['address'] ?? ''))) !== '') {
                $nodes[$key] = $node;
            }
        }
        return $nodes;
    }

    private static function save_tic_feed(array $input): string
    {
        $key = self::feed_key(self::field($input, 'peer'));
        $node = self::feed_nodes()[$key] ?? null;
        $enabled = self::field($input, 'enabled') === '1';
        if (!$node || ($enabled && (empty($node['enabled']) || empty($node['binkp_password'])))) {
            return __('Choose an enabled remote node with a BinkP session password.', 'anything-goes-bbs');
        }
        $areas = [];
        $lines = preg_split('/\r\n|\r|\n/', trim(self::field($input, 'mappings')), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($lines as $line) {
            if (!preg_match('/^([a-z0-9][a-z0-9._-]{0,79})[ \t]+([1-9][0-9]*)$/iD', trim($line), $m)
                || !self::area((int) $m[2]) || isset($areas[strtoupper($m[1])])) {
                return __('Each mapping needs a unique file echo tag and an existing local area ID.', 'anything-goes-bbs');
            }
            $areas[strtoupper($m[1])] = (int) $m[2];
        }
        $auto_create = self::field($input, 'auto_create') === '1';
        $downstream = [];
        foreach (preg_split('/\r\n|\r|\n/', trim(self::field($input, 'downstream')), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (!preg_match('/^([a-z0-9][a-z0-9._-]{0,79})[ \t]+([1-9][0-9]*)$/iD', trim($line), $m) || !self::area((int) $m[2]) || isset($downstream[strtoupper($m[1])])) { return __('Each downstream mapping needs a unique tag and local area ID.', 'anything-goes-bbs'); }
            $downstream[strtoupper($m[1])] = (int) $m[2];
        }
        if ($downstream && (!self::relay_ready() || empty($node['enabled']) || empty($node['binkp_password']))) { return __('Downstream delivery requires the file schema upgrade and an enabled authenticated node.', 'anything-goes-bbs'); }
        if ($enabled && !$areas && !$auto_create && !self::automatic_tic_mappings($key)) {
            return __('Add a file echo mapping or enable automatic area creation before enabling intake.', 'anything-goes-bbs');
        }
        $prefixes = preg_split('/[\s,]+/', strtolower(trim(self::field($input, 'zip_prefixes'))), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($prefixes as $prefix) {
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,31}[-_]$/D', $prefix)) {
                return __('ZIP payload prefixes must end in a hyphen or underscore, for example FILES-.', 'anything-goes-bbs');
            }
        }
        $feeds = (array) get_option(self::FEEDS_OPTION, []);
        $password = self::field($input, 'tic_password');
        if (strlen($password) > 255 || preg_match('/[^\x21-\x7e]/D', $password)) {
            return __('The TIC password must contain only printable characters without spaces.', 'anything-goes-bbs');
        }
        if ($password === '' && self::field($input, 'clear_password') !== '1') {
            $password = (string) ($feeds[$key]['password'] ?? '');
        }
        $fix = self::field($input, 'filefix_password');
        if ($fix !== '' && (strlen($fix) > 72 || preg_match('/[^\x21-\x7e]/D', $fix))) { return __('FileFix password must be printable without spaces, maximum 72 characters.', 'anything-goes-bbs'); }
        if ($fix === '' && self::field($input, 'clear_filefix') !== '1') { $fix = (string) ($feeds[$key]['filefix_password'] ?? ''); }
        if (self::field($input, 'filefix_enabled') === '1' && (!$downstream || $fix === '')) { return __('FileFix requires at least one downstream mapping and a separate password.', 'anything-goes-bbs'); }
        $outboundFix = self::field($input, 'outbound_filefix_password');
        if ($outboundFix !== '' && !preg_match('/^[\x21-\x7e]{1,72}$/D', $outboundFix)) {
            return __('Outbound FileFix password must be printable without spaces, maximum 72 characters.', 'anything-goes-bbs');
        }
        if ($outboundFix === '' && self::field($input, 'clear_outbound_filefix') !== '1') {
            $outboundFix = (string) ($feeds[$key]['outbound_filefix_password'] ?? '');
        }
        $feeds[$key] = ['outbound_filefix_password' => $outboundFix, 'enabled' => $enabled, 'areas' => $areas, 'auto_create' => $auto_create,
            'zip_prefixes' => array_values(array_unique($prefixes)), 'password' => $password, 'downstream' => $downstream,
            'filefix_password' => $fix, 'filefix_enabled' => self::field($input, 'filefix_enabled') === '1'];
        update_option(self::FEEDS_OPTION, $feeds, false);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- File distribution and upload workers share the live file catalog and pending queue.
        if (self::relay_ready() && self::field($input, 'reset_subscriptions') === '1') { global $wpdb; $wpdb->delete(self::table('subscriptions'), ['peer' => $key]); }
        return __('Saved.', 'anything-goes-bbs');
    }

    private static function render_area_feed(array $area): void
    {
        $links = [];
        if (!empty($area['tic_peer']) && !empty($area['tic_tag'])) {
            $links[$area['tic_peer'] . ' · ' . $area['tic_tag']] = $area['tic_peer'];
        }
        foreach ((array) get_option(self::FEEDS_OPTION, []) as $peer => $feed) {
            foreach (($feed['areas'] ?? []) as $tag => $id) {
                if ((int) $id === (int) $area['id']) { $links[$peer . ' · ' . $tag . ' · inbound'] = $peer; }
            }
            foreach (($feed['downstream'] ?? []) as $tag => $id) {
                if ((int) $id === (int) $area['id']) { $links[$peer . ' · ' . $tag . ' · downstream'] = $peer; }
            }
        }
        /* translators: %d: Local file area ID. */
        echo '<p>' . esc_html(sprintf(__('Area %d', 'anything-goes-bbs'), (int) $area['id'])) . ' · ';
        if (!$links) {
            echo esc_html__('Local area', 'anything-goes-bbs') . ' · <a href="#cm-fido-file-feeds">'
                . esc_html__('Map to an upstream file echo', 'anything-goes-bbs') . '</a></p>';
            return;
        }
        echo esc_html__('Network file area', 'anything-goes-bbs') . '</p><ul>';
        foreach ($links as $label => $peer) {
            $address = self::feed_key($peer);
            echo '<li>' . esc_html($label);
            if ($address !== '') {
                echo ' · <a href="#' . esc_attr(self::feed_anchor($address)) . '">' . esc_html__('Link settings', 'anything-goes-bbs') . '</a>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }

    private static function feed_anchor(string $address): string
    {
        return 'cm-fido-file-feed-' . substr(hash('sha256', $address), 0, 16);
    }

    private static function render_tic_feeds(): void
    {
        echo '<h2 id="cm-fido-file-feeds">' . esc_html__('BinkP file echoes — inbound feeds and downstream distribution', 'anything-goes-bbs') . '</h2><p>'
            . esc_html__('Enable only agreed inbound feeds and downstream mappings. Use one TAG and local area ID per line. Reserve ZIP prefixes exclusively for file payloads; downstream subscriptions do not grant inbound rights.', 'anything-goes-bbs')
            . '</p><ul>';
        foreach (self::areas() as $area) {
            echo '<li>' . esc_html($area['id'] . ' · ' . $area['name']) . '</li>';
        }
        echo '</ul>';
        $feeds = (array) get_option(self::FEEDS_OPTION, []);
        foreach (array_keys(self::feed_nodes()) as $address) {
            $feed = $feeds[$address] ?? [];
            $mappings = [];
            foreach (($feed['areas'] ?? []) as $tag => $id) {
                $mappings[] = $tag . ' ' . $id;
            }
            echo '<details id="' . esc_attr(self::feed_anchor($address)) . '"><summary>' . esc_html($address . (!empty($feed['enabled']) ? ' · ' . __('Enabled', 'anything-goes-bbs') : '')) . '</summary>';
            self::admin_form('tic_feed');
            echo '<input type="hidden" name="peer" value="' . esc_attr($address) . '"><p>';
            self::checkbox('enabled', __('Accept inbound file echoes on this link', 'anything-goes-bbs'), !empty($feed['enabled']));
            self::checkbox('auto_create', __('Automatically create local areas for unmapped file echoes', 'anything-goes-bbs'), !empty($feed['auto_create']));
            echo '</p><p><label>' . esc_html__('File echo mappings', 'anything-goes-bbs')
                . ' <textarea name="mappings" rows="4">' . esc_textarea(implode("\n", $mappings)) . '</textarea></label></p>'
                . '<p><label>' . esc_html__('Reserved ZIP payload prefixes', 'anything-goes-bbs')
                . ' <input name="zip_prefixes" value="' . esc_attr(implode(' ', $feed['zip_prefixes'] ?? [])) . '"></label></p>'
                . '<p><label>' . esc_html__('New TIC password', 'anything-goes-bbs')
                . ' <input type="password" name="tic_password" autocomplete="new-password"></label> ';
            self::checkbox('clear_password', __('Clear saved TIC password', 'anything-goes-bbs'), false);
            echo '</p>';
            if (self::relay_ready()) {
                $down = []; foreach (($feed['downstream'] ?? []) as $tag => $id) { $down[] = $tag . ' ' . $id; }
                echo '<p><label>' . esc_html__('Downstream permitted mappings (TAG area-ID, one per line; initially subscribed)', 'anything-goes-bbs') . ' <textarea name="downstream" rows="4">' . esc_textarea(implode("\n", $down)) . '</textarea></label></p><p>';
                self::checkbox('filefix_enabled', __('Permit authenticated FileFix requests and rescans for these mappings', 'anything-goes-bbs'), !empty($feed['filefix_enabled']));
                echo '</p><p><label>' . esc_html__('New separate FileFix password (subject)', 'anything-goes-bbs') . ' <input type="password" name="filefix_password" autocomplete="new-password"></label> ';
                self::checkbox('clear_filefix', __('Clear FileFix password', 'anything-goes-bbs'), false);
                self::checkbox('reset_subscriptions', __('Reset all permitted downstream mappings to subscribed', 'anything-goes-bbs'), false);
                echo '</p><p>' . esc_html__('Active subscriptions:', 'anything-goes-bbs') . ' ' . esc_html(implode(', ', array_keys(self::downstream($address)))) . '</p>';
            }
            echo '<p><label>' . esc_html__('Separate outbound FileFix password', 'anything-goes-bbs') . ' <input type="password" name="outbound_filefix_password" autocomplete="new-password"></label> ';
            self::checkbox('clear_outbound_filefix', __('Clear outbound FileFix password', 'anything-goes-bbs'), false);
            echo '</p>';
            submit_button(__('Save file feed', 'anything-goes-bbs'), 'secondary');
            echo '</form>';
            if (self::outbound_filefix_password($address) !== '') {
                self::admin_form('filefix_outbound');
                /* translators: Keep the literal FileFix commands %LIST, %QUERY, %HELP and %RESCAN unchanged. */
                echo '<input type="hidden" name="peer" value="' . esc_attr($address) . '"><p><label>' . esc_html__('Outbound FileFix commands (one per line: +TAG, -TAG, %LIST, %QUERY, %HELP, %RESCAN TAG [count], +TAG R)', 'anything-goes-bbs') . '<br><textarea name="commands" rows="4" maxlength="8192" required></textarea></label></p>';
                submit_button(__('Queue FileFix request', 'anything-goes-bbs'), 'secondary');
                echo '</form>';
            }
            echo '</details>';
        }
    }

    private static function tic_review(): void
    {
        echo '<h2>' . esc_html__('File echo receipts', 'anything-goes-bbs') . '</h2>';
        try {
            $records = CM_FIDO_TIC::review();
        } catch (Throwable $error) {
            echo '<p>' . esc_html__('The private file echo inbox could not be read.', 'anything-goes-bbs') . '</p>';
            return;
        }
        if (!$records) {
            echo '<p>' . esc_html__('No file echo receipts.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $labels = [
            'waiting_tic' => __('Waiting for TIC', 'anything-goes-bbs'),
            'waiting_payload' => __('Waiting for payload', 'anything-goes-bbs'),
            'pending_review' => __('Sent to file review', 'anything-goes-bbs'),
            'paired' => __('Paired', 'anything-goes-bbs'),
            'invalid' => __('Invalid', 'anything-goes-bbs'),
            'quarantined' => __('Quarantined', 'anything-goes-bbs'),
            'mismatch' => __('Size or CRC mismatch', 'anything-goes-bbs'),
            'ambiguous' => __('Ambiguous payload', 'anything-goes-bbs'),
            'duplicate' => __('Duplicate', 'anything-goes-bbs'),
            'conflict' => __('Catalog filename or Replaces conflict', 'anything-goes-bbs'),
            'transit' => __('Accepted for transit only', 'anything-goes-bbs'),
            'expired' => __('Expired', 'anything-goes-bbs'),
        ];
        echo '<ul>';
        foreach ($records as $entry) {
            $status = $labels[$entry['status']] ?? $entry['status'];
            $tic = $entry['tic'] ?? [];
            $details = array_filter([($entry['peer'] ?? '') ?: $entry['link'], $entry['wire'], $tic['tag'] ?? '',
                $tic['from'] ?? '', $status, $entry['reason'] ?? '']);
            echo '<li>' . esc_html(implode(' · ', $details)) . '</li>';
        }
        echo '</ul>';
    }

    private static function review_queue(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read moderation pagination.
        $page = max(1, absint(self::field($_GET, 'review_page')));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current moderation queue.
        $pending = $wpdb->get_results($wpdb->prepare(
            "SELECT f.*, a.name AS area_name FROM %i f JOIN %i a ON a.id = f.area_id
            WHERE f.status = 'pending' ORDER BY f.id LIMIT 26 OFFSET %d",
            self::table('entries'), self::table('areas'), ($page - 1) * 25
        ), ARRAY_A) ?: [];
        echo '<h2 id="bbs-uploads">' . esc_html__('Pending uploads', 'anything-goes-bbs') . '</h2>';
        foreach (array_slice($pending, 0, 25) as $file) {
            echo '<h3>' . esc_html($file['area_name'] . ' / ' . $file['filename']) . '</h3><p>'
                . esc_html($file['caller_key'] . ' · ' . size_format((int) $file['byte_count'])) . '</p>';
            $preview = wp_nonce_url(add_query_arg(['action' => 'cm_fido_review_file', 'id' => (int) $file['id']],
                admin_url('admin-post.php')), 'cm_fido_review_file_' . (int) $file['id']);
            echo '<p><a href="' . esc_url($preview) . '">' . esc_html__('Download for review', 'anything-goes-bbs') . '</a></p>';
            self::admin_form('review', (int) $file['id']);
            echo '<p><label>' . esc_html__('Description', 'anything-goes-bbs') . ' <textarea name="description">'
                . esc_textarea($file['description']) . '</textarea></label></p>';
            if (!empty($file['replaces_id'])) { echo '<p>' . esc_html('Replaces received file #' . $file['replaces_id'] . '. Approval supersedes it without deleting its private bytes.') . '</p>'; }
            echo '<p><button class="button button-primary" name="decision" value="' . (!empty($file['replaces_id']) ? 'replace' : 'approve') . '">' . esc_html(!empty($file['replaces_id']) ? __('Approve replacement', 'anything-goes-bbs') : __('Approve', 'anything-goes-bbs'))
                . '</button> <button class="button" name="decision" value="reject">' . esc_html__('Reject', 'anything-goes-bbs')
                . '</button></p></form>';
        }
        if (!$pending) {
            echo '<p>' . esc_html__('No pending uploads on this page.', 'anything-goes-bbs') . '</p>';
        }
        foreach ([$page - 1 => __('Previous', 'anything-goes-bbs'), $page + 1 => __('Next', 'anything-goes-bbs')] as $target => $label) {
            if ($target > 0 && ($target < $page || count($pending) > 25)) {
                echo '<a class="button" href="' . esc_url(add_query_arg(['page' => self::PAGE, 'review_page' => $target], admin_url('admin.php')))
                    . '">' . esc_html($label) . '</a> ';
            }
        }
    }

    private static function caller_key(array $caller): string
    {
        return $caller['key'];
    }

    private static function upload(?array $area, array $caller): string
    {
        global $wpdb;
        check_admin_referer('cm_fido_file_upload_' . (int) ($area['id'] ?? 0));
        if (!$area || !$area['can_upload'] || !$caller['verified']) {
            wp_die(esc_html__('You cannot upload to this area.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $settings = self::settings();
        $directory = self::private_directory($settings['directory']);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate PHP upload provenance, error, size, and filename before moving it.
        $upload = isset($_FILES['caller_file']) && is_array($_FILES['caller_file']) ? $_FILES['caller_file'] : [];
        $name = is_string($upload['name'] ?? null) ? $upload['name'] : '';
        // PHP supplies this path directly; it is not WordPress-slashed form data.
        $temporary = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
        $description = sanitize_textarea_field(self::field($_POST, 'description'));
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($temporary)) {
            return __('Upload failed. Check the file and the server upload limit.', 'anything-goes-bbs');
        }
        $bytes = filesize($temporary);
        if (!self::valid_filename($name)) {
            return __('Choose a filename using letters, numbers, spaces, periods, underscores, or hyphens.', 'anything-goes-bbs');
        }
        if (!$bytes || $bytes > $settings['max_mib'] * 1048576 || $description === '' || strlen($description) > 4000) {
            return __('Provide a description and a nonempty file within the upload limit.', 'anything-goes-bbs');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers.
        if (!$directory || !is_writable($directory)) {
            return __('Private file storage is unavailable.', 'anything-goes-bbs');
        }
        $key = bin2hex(random_bytes(32));
        $path = $directory . DIRECTORY_SEPARATOR . $key;
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Preserve PHP upload provenance for the web path.
        if (file_exists($path) || is_link($path) || !move_uploaded_file($temporary, $path)) {
            return __('Could not save the uploaded file.', 'anything-goes-bbs');
        }
        if (!self::record_upload($area, $caller, $name, $description, $directory, $key, $bytes)) {
            return __('Could not record the upload.', 'anything-goes-bbs');
        }
        wp_safe_redirect(self::url(['area' => (int) $area['id'], 'submitted' => '1']), 303);
        exit;
    }

    public static function valid_filename(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 ._-]{0,127}$/D', $name)
            && !str_ends_with($name, '.') && !str_ends_with($name, ' ')
            && !preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:[. ]|$)/i', $name);
    }

    /** Shared finalization of a private, fully received file; all uploads await sysop review. */
    private static function record_upload(array $area, array $caller, string $name, string $description, string $directory, string $key, int $bytes): bool
    {
        global $wpdb;
        $path = $directory . DIRECTORY_SEPARATOR . $key;
        $mode = ((fileperms($directory) ?: 0) & 02000) !== 0 ? 0640 : 0600;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chgrp -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers.
        if (($mode === 0640 && filegroup($path) !== filegroup($directory) && !chgrp($path, filegroup($directory)))
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers. Record a newly staged file directly in the plugin catalog.
            || !chmod($path, $mode) || !$wpdb->insert(self::table('entries'), [
            'area_id' => (int) $area['id'], 'caller_key' => self::caller_key($caller),
            'filename' => $name, 'description' => $description, 'directory' => $directory,
            'object_key' => $key, 'byte_count' => $bytes, 'status' => 'pending',
            'submitted_at' => current_time('mysql', true),
        ])) {
            wp_delete_file($path);
            return false;
        }
        return true;
    }

    /** Recheck the authenticated caller, current area permission and configured limit. */
    public static function terminal_upload_limit(int $user, int $packet, int $areaId): int
    {
        wp_cache_delete(self::OPTION, 'options');
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        $area = self::area($areaId);
        if (!self::terminal_enabled() || !$caller || !$caller['verified'] || !$area || !$area['can_upload']) {
            return 0;
        }
        $settings = self::settings();
        $dir = self::private_directory($settings['directory']);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers.
        return $dir && is_writable($dir) ? max(1, min(100, (int) $settings['max_mib'])) * 1048576 : 0;
    }

    /** Only a completed, bounded YMODEM receiver may supply this stream. */
    public static function terminal_upload(int $user, int $packet, int $areaId, string $name, string $description, $stream): bool
    {
        $limit = self::terminal_upload_limit($user, $packet, $areaId);
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        $area = self::area($areaId);
        $description = sanitize_textarea_field($description);
        $directory = self::private_directory(self::settings()['directory']);
        if (!$limit || !$caller || !$caller['verified'] || !$area || !$area['can_upload'] || !$directory
            || !self::valid_filename($name) || $description === '' || strlen($description) > 4000 || !is_resource($stream)
            || !rewind($stream)) {
            return false;
        }
        $size = (int) (fstat($stream)['size'] ?? 0);
        if ($size < 1 || $size > $limit) {
            return false;
        }
        $key = bin2hex(random_bytes(32));
        $path = $directory . DIRECTORY_SEPARATOR . $key;
        $previous = umask(0077);
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers.
            $target = fopen($path, 'xb');
        } finally {
            umask($previous);
        }
        if (!$target) {
            return false;
        }
        try {
            $copied = stream_copy_to_stream($stream, $target, $limit + 1);
            $flushed = fflush($target);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use local access checks, group ownership and exclusive staging shared by CLI file transfer workers.
            fclose($target);
        }
        if (!$flushed || $copied !== $size || self::terminal_upload_limit($user, $packet, $areaId) < $size) {
            wp_delete_file($path);
            return false;
        }
        return self::record_upload($area, $caller, $name, $description, $directory, $key, $size);
    }

    public static function review_download(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot review file uploads.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the numeric ID needed to verify the action-specific nonce on the next line.
        $id = absint(self::field($_GET, 'id'));
        check_admin_referer('cm_fido_review_file_' . $id);
        nocache_headers();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current moderation status before preview.
        $file = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d AND status = 'pending'",
            self::table('entries'), $id), ARRAY_A);
        self::send_file($file);
    }

    public static function terminal_enabled(): bool
    {
        return self::enabled() && in_array(get_option('cm_fido_files_schema'), ['2', '3', '4', '5'], true);
    }

    public static function file_details(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current publication and download permissions.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT f.id, f.filename, f.description, f.byte_count, f.reviewed_at, a.name AS area_name, a.can_download
            FROM %i f JOIN %i a ON a.id = f.area_id
            WHERE f.id = %d AND f.status = 'published' AND a.can_list = 1",
            self::table('entries'), self::table('areas'), $id
        ), ARRAY_A);
    }

    /** Supported archive metadata formats; optional libarchive listing, never extraction. */
    private static function archive_format(string $filename): ?string
    {
        $name = strtolower($filename);
        if (str_ends_with($name, '.zip') && class_exists('ZipArchive')) { return 'zip'; }
        if (str_ends_with($name, '.tar')) { return 'tar'; }
        if ((str_ends_with($name, '.tar.gz') || str_ends_with($name, '.tgz')) && in_array('zlib.*', stream_get_filters(), true)) { return 'gzip'; }
        if ((str_ends_with($name, '.tar.bz2') || str_ends_with($name, '.tbz2')) && in_array('bzip2.*', stream_get_filters(), true)) { return 'bzip2'; }
        if (str_ends_with($name, '.arj')) { return 'arj'; }
        if (preg_match('/\.(?:7z|rar|lha|lzh|tar\.xz|txz|tar\.gz|tgz|tar\.bz2|tbz2)$/D', $name)
            && self::archive_tool_available()) { return 'libarchive'; }
        return null;
    }

    private static function archive_tool_available(): bool
    {
        return function_exists('proc_open') && is_executable('/usr/bin/bsdtar');
    }

    /** ARJ basic/extended header CRC validation; seek over compressed payload, never decode it. */
    public static function arj_listing($stream, int $start, int $limit): ?array
    {
        $rows = []; $count = 0; $main = true;
        $length = (int) (fstat($stream)['size'] ?? 0);
        $read = static function (int $n) use ($stream): ?string {
            if ($n === 0) { return ''; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream bounded file data from the open transfer descriptor without buffering entire archives.
            $data = fread($stream, $n);
            return $data !== false && strlen($data) === $n ? $data : null;
        };
        while ($count < 100000 && ftell($stream) < $length) {
            $prefix = $read(4);
            if ($prefix === null || substr($prefix, 0, 2) !== "\x60\xea") { return null; }
            $n = unpack('v', substr($prefix, 2))[1];
            if ($n === 0) {
                return !$main && ftell($stream) === $length
                    ? ['rows' => $rows, 'total' => $count, 'more' => $start + $limit < $count] : null;
            }
            if ($n < 30 || $n > 2600) { return null; }
            $header = $read($n); $crc = $read(4);
            if ($header === null || $crc === null || pack('V', crc32($header)) !== $crc) { return null; }
            $fixed = ord($header[0]);
            if ($fixed < 30 || $fixed >= $n) { return null; }
            $name = substr($header, $fixed);
            $end = strpos($name, "\0");
            if ($end === false) { return null; }
            $name = substr($name, 0, $end);
            do {
                $extended = $read(2);
                if ($extended === null) { return null; }
                $size = unpack('v', $extended)[1];
                if ($size > 0) {
                    $extra = $read($size); $crc = $read(4);
                    if ($extra === null || $crc === null || pack('V', crc32($extra)) !== $crc) { return null; }
                }
            } while ($size > 0);
            if ($main) { $main = false; continue; }
            $compressed = unpack('V', substr($header, 12, 4))[1];
            $original = unpack('V', substr($header, 16, 4))[1];
            if ($compressed > $length - ftell($stream) || fseek($stream, $compressed, SEEK_CUR) !== 0 || $name === '') { return null; }
            if ($count >= $start && $count < $start + $limit) {
                $rows[] = ['name' => self::archive_display_name($name), 'size' => $original, 'directory' => ord($header[6]) === 3];
            }
            ++$count;
        }
        return null;
    }

    private static function archive_display_name(string $name): string
    {
        $name = wp_check_invalid_utf8($name, true);
        $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '?', $name) ?? '';
        return $name !== '' ? $name : '[unreadable name]';
    }

    /** List via fixed argv and an open, validated file stream (no shell, no filenames as commands).
     * Bound child lifetime and output; require success before displaying any entry.
     */
    public static function libarchive_listing($stream, int $start, int $limit): ?array
    {
        if (!self::archive_tool_available() || !is_resource($stream)) { return null; }
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- List archives via the fixed bsdtar executable with stream input and bounded output, without a shell.
        $process = @proc_open(['/usr/bin/bsdtar', '-tvf', '-'], [0 => $stream, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['LC_ALL' => 'C', 'TZ' => 'UTC', 'PATH' => '/usr/bin:/bin']);
        if (!is_resource($process)) { return null; }
        $deadline = microtime(true) + 8; $out = ''; $errors = ''; $exit = -1; $done = false;
        stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        try {
            do {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Drain bounded stdout and stderr separately from the local archive listing process.
                $out .= fread($pipes[1], 65536);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Drain bounded stdout and stderr separately from the local archive listing process.
                $errors .= fread($pipes[2], 8192);
                if (strlen($out) > 8 * 1048576 || strlen($errors) > 65536 || microtime(true) > $deadline) { return null; }
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exit = $status['exitcode'];
                    // Drain buffered output before closing.
                    $out .= stream_get_contents($pipes[1], 8 * 1048576 + 1 - strlen($out));
                    $errors .= stream_get_contents($pipes[2], 65537 - strlen($errors));
                    $done = true; break;
                }
                usleep(10000);
            } while (true);
        } finally {
            if (!$done) { proc_terminate($process, 9); }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Drain bounded stdout and stderr separately from the local archive listing process.
            fclose($pipes[1]); fclose($pipes[2]);
            $closed = proc_close($process);
        }
        if (($exit !== 0 && $closed !== 0) || $errors !== '' || strlen($out) > 8 * 1048576) { return null; }
        $rows = []; $count = 0;
        foreach (explode("\n", rtrim($out, "\n")) as $line) {
            if ($line === '') { continue; }
            // bsdtar C locale verbose listing: mode, links, owner, group, bytes,
            // month, day, time/year, then display pathname (escaped by bsdtar).
            if (!preg_match('/^([bcdlps-][rwxstST-]{9})\s+\d+\s+\S+\s+\S+\s+(\d+)\s+[A-Z][a-z]{2}\s+\d{1,2}\s+(?:\d{2}:\d{2}|\d{4})\s+(.*)$/D', $line, $m)
                || ++$count > 100000) { return null; }
            if ($count > $start && $count <= $start + $limit) {
                $rows[] = ['name' => self::archive_display_name($m[3]), 'size' => (int) $m[2], 'directory' => $m[1][0] === 'd'];
            }
        }
        return ['rows' => $rows, 'total' => $count, 'more' => $start + $limit < $count];
    }

    /** Read only bounded tar records, skipping payload in chunks; unsupported extensions fail closed. */
    public static function tar_listing($stream, int $start, int $limit): ?array
    {
        if (!is_resource($stream)) { return null; }
        $remaining = 100 * 1048576;
        $read = static function (int $size) use ($stream, &$remaining): ?string {
            if ($size > $remaining) { return null; }
            $data = '';
            while (strlen($data) < $size) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream bounded file data from the open transfer descriptor without buffering entire archives.
                $part = @fread($stream, $size - strlen($data));
                if ($part === false || $part === '') { return null; }
                $data .= $part;
            }
            $remaining -= $size;
            return $data;
        };
        $rows = [];
        $count = 0;
        while ($count <= 100000) {
            $header = $read(512);
            if ($header === null) { return null; }
            if ($header === str_repeat("\0", 512)) {
                if ($read(512) !== str_repeat("\0", 512)) { return null; }
                return ['rows' => $rows, 'total' => $count, 'more' => $start + $limit < $count];
            }
            $sizeText = trim(substr($header, 124, 12), " \0");
            $checkText = trim(substr($header, 148, 8), " \0");
            if (!preg_match('/^[0-7]{1,11}$/D', $sizeText) || !preg_match('/^[0-7]{1,7}$/D', $checkText)
                || array_sum(unpack('C*', substr_replace($header, '        ', 148, 8))) !== octdec($checkText)) { return null; }
            $size = octdec($sizeText);
            if ($size > $remaining || $count === 100000) { return null; }
            $type = $header[156];
            if (!in_array($type, ["\0", '0', '1', '2', '5'], true)) { return null; }
            $name = rtrim(substr($header, 0, 100), "\0");
            if (substr($header, 257, 6) === "ustar\0") {
                $prefix = rtrim(substr($header, 345, 155), "\0");
                if ($prefix !== '') { $name = $prefix . '/' . $name; }
            }
            if ($name === '') { return null; }
            if ($count >= $start && $count < $start + $limit) {
                $name = wp_check_invalid_utf8($name, true);
                $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '?', $name) ?? '';
                $rows[] = ['name' => $name !== '' ? $name : '[unreadable name]', 'size' => (int) $size, 'directory' => $type === '5'];
            }
            ++$count;
            $padding = (512 - ($size % 512)) % 512;
            for ($skip = $size + $padding; $skip > 0;) {
                $chunk = min(65536, $skip);
                if ($read($chunk) === null) { return null; }
                $skip -= $chunk;
            }
        }
        return null;
    }

    /** Bounded metadata listing only; archive members are never extracted. */
    public static function archive_rows(int $id, int $page = 1, int $pageSize = 20): ?array
    {
        $details = self::file_details($id);
        $format = $details ? self::archive_format($details['filename']) : null;
        if (!$details || !$details['can_download'] || !$format
            || (int) $details['byte_count'] > 100 * 1048576) {
            return null;
        }
        $stream = self::open_file(self::downloadable($id));
        if (!$stream) {
            return null;
        }
        $page = max(1, min(100000, $page));
        $pageSize = max(1, min(25, $pageSize));
        if ($format !== 'zip') {
            try {
                if ($format === 'arj' || $format === 'libarchive') {
                    $listing = $format === 'arj' ? self::arj_listing($stream, ($page - 1) * $pageSize, $pageSize)
                        : self::libarchive_listing($stream, ($page - 1) * $pageSize, $pageSize);
                    return $listing === null ? null : ['filename' => $details['filename']] + $listing;
                }
                if ($format === 'gzip' && !@stream_filter_append($stream, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31])) { return null; }
                if ($format === 'bzip2' && !@stream_filter_append($stream, 'bzip2.decompress', STREAM_FILTER_READ)) { return null; }
                $listing = self::tar_listing($stream, ($page - 1) * $pageSize, $pageSize);
                // PAX/GNU long-name and other extended TAR metadata are handled by libarchive.
                if ($listing === null && self::archive_tool_available()) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream bounded file data from the open transfer descriptor without buffering entire archives.
                    fclose($stream);
                    $stream = self::open_file(self::downloadable($id));
                    if (!$stream) { return null; }
                    $listing = self::libarchive_listing($stream, ($page - 1) * $pageSize, $pageSize);
                }
                return $listing === null ? null : ['filename' => $details['filename']] + $listing;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream bounded file data from the open transfer descriptor without buffering entire archives.
            } finally { if (is_resource($stream)) { fclose($stream); } }
        }
        $zip = new ZipArchive();
        $opened = false;
        try {
            $uri = stream_get_meta_data($stream)['uri'] ?? '';
            $opened = is_string($uri) && $zip->open($uri, ZipArchive::RDONLY) === true;
            if (!$opened || $zip->numFiles > 100000) {
                return null;
            }
            $page = max(1, min(100000, $page));
            $pageSize = max(1, min(25, $pageSize));
            $start = ($page - 1) * $pageSize;
            $rows = [];
            for ($i = $start; $i < min($zip->numFiles, $start + $pageSize); ++$i) {
                $entry = $zip->statIndex($i);
                if (!$entry) {
                    return null;
                }
                $name = wp_check_invalid_utf8((string) $entry['name'], true);
                $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '?', $name) ?? '';
                $name = $name !== '' ? $name : '[unreadable name]';
                $rows[] = ['name' => $name, 'size' => (int) $entry['size'], 'directory' => str_ends_with($name, '/')];
            }
            return ['filename' => $details['filename'], 'rows' => $rows, 'total' => $zip->numFiles, 'more' => $start + $pageSize < $zip->numFiles];
        } finally {
            if ($opened) {
                $zip->close();
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream bounded file data from the open transfer descriptor without buffering entire archives.
            fclose($stream);
        }
    }

    /** Durable per-caller UTC visit snapshot, shared across linked terminal and browser identities. */
    public static function begin_visit(array $caller): ?array
    {
        global $wpdb;
        $key = 'cm_fido_file_visit_' . hash('sha256', $caller['key']);
        $lock = 'cmf-file-visit-' . substr(hash('sha256', $wpdb->prefix . $key), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize file policy changes with a connection lock and compare current option values.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)', $lock)) !== 1) {
            return null;
        }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize file policy changes with a connection lock and compare current option values.
            $previous = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key));
            if ($wpdb->last_error !== '') {
                return null;
            }
            $now = current_time('mysql', true);
            if (!is_string($previous) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $previous)) {
                $previous = '1970-01-01 00:00:00';
            }
            // Store non-autoloaded state directly to avoid stale request-local caches in workers.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize file policy changes with a connection lock and compare current option values.
            if ($wpdb->query($wpdb->prepare(
                "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')
                 ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
                $wpdb->options, $key, $now
            )) === false) {
                return null;
            }
            return ['since' => min($previous, $now), 'through' => $now];
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize file policy changes with a connection lock and compare current option values.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** A browser visit is a signed 30-minute snapshot; navigating catalog pages does not advance it. */
    private static function web_visit(array $caller): ?array
    {
        $cookie = 'cm_fido_files_visit';
        $value = self::field($_COOKIE, $cookie);
        $parts = explode('|', $value);
        if (count($parts) === 4) {
            [$since, $through, $expires, $signature] = $parts;
            if (ctype_digit($expires) && (int) $expires >= time()
                && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $since)
                && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $through)
                && hash_equals(hash_hmac('sha256', $caller['key'] . '|' . $since . '|' . $through . '|' . $expires, wp_salt('auth')), $signature)) {
                return ['since' => $since, 'through' => $through];
            }
        }
        $visit = self::begin_visit($caller);
        if ($visit) {
            $expires = time() + 1800;
            $payload = $visit['since'] . '|' . $visit['through'] . '|' . $expires;
            setcookie($cookie, $payload . '|' . hash_hmac('sha256', $caller['key'] . '|' . $payload, wp_salt('auth')),
                ['expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
        }
        return $visit;
    }

    private static function downloadable(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck permissions before opening the file.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT f.* FROM %i f JOIN %i a ON a.id = f.area_id
            WHERE f.id = %d AND f.status = 'published' AND a.can_download = 1",
            self::table('entries'), self::table('areas'), $id
        ), ARRAY_A);
    }

    public static function terminal_download(int $id): ?array
    {
        $file = self::downloadable($id);
        $stream = self::open_file($file);
        if (!$stream) {
            return null;
        }
        return ['stream' => $stream, 'filename' => self::terminal_filename($file['filename']), 'length' => (int) $file['byte_count']];
    }

    public static function terminal_filename(string $filename): string
    {
        // Use the sender's portable filename subset; keep the extension when shortening.
        $name = str_replace(' ', '_', $filename);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && strlen($extension) <= 16 ? '.' . $extension : '';
        if (strlen($name) > 96) {
            $name = rtrim(substr($name, 0, 96 - strlen($suffix)), '.') . $suffix;
        }
        return $name;
    }

    /** Only show receipts for files this user can still list and download. */
    public static function recentDownloads(string $key): array
    {
        global $wpdb;
        if (!self::terminal_enabled() || $key==='') return [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest download history for this caller.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT f.id,f.filename,r.received_at,r.protocol FROM %i r JOIN %i f ON f.id=r.file_id
             JOIN %i a ON a.id=f.area_id WHERE r.caller_key=%s AND f.status='published'
             AND a.can_list=1 AND a.can_download=1 ORDER BY r.id DESC LIMIT 20",
            self::table('receipts'),self::table('entries'),self::table('areas'),$key),ARRAY_A) ?: [];
    }

    public static function record_terminal_download(int $id, string $caller_key, string $protocol): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record the confirmed caller transfer.
        return 1 === $wpdb->insert(self::table('receipts'), [
            'file_id' => $id,
            'caller_key' => $caller_key,
            'protocol' => $protocol,
            'received_at' => current_time('mysql', true),
        ], ['%d', '%s', '%s', '%s']);
    }

    /** @return resource|false */
    private static function open_file(?array $file)
    {
        $directory = $file ? self::private_directory($file['directory']) : null;
        if (!$directory || !preg_match('/^[a-f0-9]{64}$/D', $file['object_key'])) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $file['object_key'];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a local stream for locking or bounded transfer in private storage.
        $stream = is_file($path) && !is_link($path) ? fopen($path, 'rb') : false;
        if ($stream && (fstat($stream)['size'] ?? -1) !== (int) $file['byte_count']) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
            fclose($stream);
            return false;
        }
        return $stream;
    }

    private static function send_file(?array $file, string $key = ''): void
    {
        $stream = self::open_file($file);
        if (!$stream) {
            wp_die(esc_html__('File unavailable.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . addcslashes($file['filename'], "\"\\\r\n") . '"');
        header('Content-Length: ' . (int) $file['byte_count']);
        header('X-Content-Type-Options: nosniff');
        $bytes = fpassthru($stream);
        if ($key !== '' && $bytes === (int)$file['byte_count'] && !connection_aborted() && self::terminal_enabled()) {
            self::record_terminal_download((int)$file['id'], $key, 'web');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local stream or lock handle.
        fclose($stream);
        exit;
    }

    public static function dispatch(): void
    {
        if (!self::enabled()) {
            wp_die(esc_html__('File areas are unavailable.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        $caller = CM_FIDO_QWK_State::caller(get_current_user_id());
        if (!$caller) {
            wp_die(esc_html__('A caller account is required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the requested area; catalog access is checked separately.
        $area_id = absint(self::field($_GET, 'area'));
        $area = $area_id ? self::area($area_id) : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the requested file ID; the download handler checks its nonce and permissions.
        $get = absint(self::field($_GET, 'get_file'));
        if ($get) {
            self::send_file(self::downloadable($get),$caller['key']);
        }
        $notice = self::field($_SERVER, 'REQUEST_METHOD') === 'POST' ? self::upload($area, $caller) : '';
        $visit = self::web_visit($caller);
        CM_FIDO_Page_Layout::header();
        self::file_browser($area_id, $area, $caller, $visit, $notice);
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function file_browser(int $area_id, ?array $area, array $caller, ?array $visit, string $notice): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only views. Caller permissions apply independently.
        $view = $_GET;
        $downloads = self::field($view, 'my_downloads') === '1';
        $submissions = self::field($view, 'my_submissions') === '1';
        $list = $area_id || array_intersect(['file_list', 'file_search', 'file_since', 'file_new', 'file_page', 'browse_file'], array_keys($view));
        $allowed = $area && ($area['can_list'] || ($area['can_upload'] && $caller['verified']));
        $directory = __('File Directory', 'anything-goes-bbs');
        $title = $directory;
        if ($downloads) {
            $title = __('My downloads', 'anything-goes-bbs');
        } elseif ($submissions) {
            $title = __('My submissions', 'anything-goes-bbs');
        } elseif ($area_id) {
            $title = $allowed ? $area['name'] : __('Area unavailable', 'anything-goes-bbs');
        } elseif ($list) {
            $title = self::field($view, 'file_new') === '1' ? __('New files', 'anything-goes-bbs') : __('All readable areas', 'anything-goes-bbs');
        }
        echo '<main class="cm-fido-bbs-home"><div class="cm-fido-bbs-home-inner agb-files"><nav><a href="'
            . esc_url(CM_FIDO_Menu_Standard::url('files')) . '">' . esc_html__('File Areas', 'anything-goes-bbs') . '</a>';
        if ($list || $downloads || $submissions) {
            echo ' / <a href="' . esc_url(self::url(['area' => 0])) . '">' . esc_html($directory) . '</a>';
        }
        echo '</nav><h1>' . esc_html($title) . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read a display-only success flag.
        if ($notice !== '' || self::field($_GET, 'submitted') === '1') {
            echo '<p role="status">' . esc_html($notice ?: __('Upload received for sysop review.', 'anything-goes-bbs')) . '</p>';
        }
        if ($downloads) {
            echo '<div id="my-downloads">';
            $rows = self::recentDownloads($caller['key']);
            if (!$rows) echo '<p>No recent downloads available.</p>';
            foreach ($rows as $row) {
                echo '<p><a href="'.esc_url(self::url(['get_file'=>$row['id']])).'">'.esc_html($row['filename']).'</a> · '
                    .esc_html($row['received_at'].' UTC · '.$row['protocol']).'</p>';
            }
            echo '</div>';
        } elseif ($submissions) {
            echo '<div id="file-submissions">';
            self::submissions($caller);
            echo '</div>';
        } elseif (!$list) {
            self::directory($caller);
        } elseif (!$area_id || $allowed) {
            if ($area && $area['can_upload'] && $caller['verified']) {
                echo '<details' . (!$area['can_list'] ? ' open' : '') . '><summary>' . esc_html__('Upload for review', 'anything-goes-bbs') . '</summary>';
                self::upload_form($area_id);
                echo '</details>';
            }
            if (!$area_id || $area['can_list']) {
                self::catalog($area_id, $visit);
            }
        }
        echo '</div></main>';
    }

    public static function caller_area(int $id, array $caller): ?array
    {
        $area = self::area($id);
        return $area && ($area['can_list'] || ($area['can_upload'] && !empty($caller['verified']))) ? $area : null;
    }

    public static function directory_entries(array $caller): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Show only published counts for readable folders.
        $counts = $wpdb->get_results($wpdb->prepare(
            "SELECT f.area_id, COUNT(*) AS total FROM %i f JOIN %i a ON a.id = f.area_id
             WHERE a.can_list = 1 AND f.status = 'published' GROUP BY f.area_id",
            self::table('entries'), self::table('areas')
        ), OBJECT_K);
        $entries = [];
        foreach (self::areas() as $entry) {
            if (!$entry['can_list'] && !($entry['can_upload'] && !empty($caller['verified']))) {
                continue;
            }
            $id = (int) $entry['id'];
            $count = (int) ($counts[$id]->total ?? 0);
            $entries[$id] = $entry + ['published_count' => $count];
        }
        return $entries;
    }

    private static function directory(array $caller): void
    {
        $entries = self::directory_entries($caller);
        echo '<ul id="file-areas">';
        foreach ($entries as $id => $entry) {
            $count = $entry['published_count'];
            // translators: %s is the number of published files in a folder.
            $label = $entry['can_list'] ? sprintf(_n('%s file', '%s files', $count, 'anything-goes-bbs'), number_format_i18n($count))
                : __('Upload only', 'anything-goes-bbs');
            echo '<li><a href="' . esc_url(self::url(['area' => $id])) . '">'
                . '<svg aria-hidden="true" width="32" height="26" viewBox="0 0 32 26"><path fill="#dfa33d" d="M1 23V3Q1 1 3 1H12L16 5H29Q31 5 31 7V23Z"/>'
                . '<rect x="1" y="8" width="30" height="17" rx="2" fill="#ffda80"/></svg>'
                . '<span><strong>' . esc_html($entry['name']) . '</strong><small>' . esc_html($entry['description']) . '</small></span>'
                . '<span>' . esc_html($label) . '</span><span aria-hidden="true">›</span></a></li>';
        }
        echo '</ul>';
        if (!$entries) {
            echo '<p>' . esc_html__('No file areas available.', 'anything-goes-bbs') . '</p>';
        }
    }

    private static function upload_form(int $area): void
    {
        echo '<form method="post" enctype="multipart/form-data" action="'
            . esc_url(self::url(['area' => $area])) . '">';
        wp_nonce_field('cm_fido_file_upload_' . $area);
        echo '<p><label>' . esc_html__('File', 'anything-goes-bbs') . ' <input type="file" name="caller_file" required></label></p>'
            . '<p><label>' . esc_html__('Description', 'anything-goes-bbs') . ' <textarea name="description" maxlength="4000" required></textarea></label></p>'
            . '<button type="submit">' . esc_html__('Submit upload', 'anything-goes-bbs') . '</button></form>';
    }

    public static function valid_date(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) $date);
    }

    public static function catalog_rows(int $area, string $search, string $since, int $page, int $page_size, ?array $visit = null, string $sort = 'date_desc'): array
    {
        global $wpdb;
        $since_utc = $since !== '' ? get_gmt_from_date($since . ' 00:00:00') : '';
        $like = '%' . $wpdb->esc_like($search) . '%';
        $visitSince = $visit['since'] ?? '';
        $visitThrough = $visit['through'] ?? '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current catalog with its access filters.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT f.id, f.filename, f.description, f.byte_count, f.reviewed_at, f.caller_key,
            a.name AS area_name, a.can_download FROM %i f JOIN %i a ON a.id = f.area_id
            WHERE f.status = 'published' AND a.can_list = 1 AND (%d = 0 OR f.area_id = %d)
            AND (f.filename LIKE %s OR f.description LIKE %s) AND (%s = '' OR f.reviewed_at >= %s)
            AND (%s = '' OR f.reviewed_at >= %s) AND (%s = '' OR f.reviewed_at <= %s)
            ORDER BY CASE WHEN %s = 'name_asc' THEN f.filename END ASC,
                     CASE WHEN %s = 'name_desc' THEN f.filename END DESC,
                     CASE WHEN %s = 'date_asc' THEN f.reviewed_at END ASC,
                     f.reviewed_at DESC, f.id DESC LIMIT %d OFFSET %d",
            self::table('entries'), self::table('areas'), $area, $area, $like, $like, $since_utc, $since_utc,
            $visitSince, $visitSince, $visitThrough, $visitThrough, $sort, $sort, $sort, $page_size + 1, ($page - 1) * $page_size
        ), ARRAY_A) ?: [];
    }

    private static function catalog(int $area, ?array $visit): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the catalog search filter.
        $search = sanitize_text_field(self::field($_GET, 'file_search'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the catalog date filter, validated before the query.
        $since = self::field($_GET, 'file_since');
        $since = self::valid_date($since) ? $since : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read catalog pagination.
        $page = max(1, absint(self::field($_GET, 'file_page')));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $new = self::field($_GET, 'file_new') === '1';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $browse = absint(self::field($_GET, 'browse_file'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sort choice, restricted to four values.
        $sort = self::field($_GET, 'file_sort');
        if (!in_array($sort, ['name_asc', 'name_desc', 'date_asc', 'date_desc'], true)) {
            $sort = 'date_desc';
        }
        $base = ['area' => $area, 'file_list' => 1, 'file_sort' => $sort];
        $filters = $base + ['file_search' => rawurlencode($search), 'file_since' => $since, 'file_new' => (int) $new];
        $current = $filters + ['file_page' => $page];
        if ($browse) {
            echo '<p><a href="' . esc_url(self::url($current)) . '">' . esc_html__('Back to file list', 'anything-goes-bbs') . '</a></p>';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
            $archivePage = min(100000, max(1, absint(self::field($_GET, 'archive_page'))));
            $archive = self::archive_rows($browse, $archivePage, 20);
            echo '<h2>' . esc_html__('Archive contents', 'anything-goes-bbs') . '</h2>';
            if (!$archive) {
                echo '<p>' . esc_html__('Archive listing unavailable or unsupported.', 'anything-goes-bbs') . '</p>';
            } else {
                echo '<p>' . esc_html($archive['filename'] . ' · ' . $archive['total'] . ' entries') . '</p><ul>';
                foreach ($archive['rows'] as $entry) {
                    echo '<li>' . esc_html($entry['name'] . ' · ' . ($entry['directory'] ? __('Directory', 'anything-goes-bbs') : size_format($entry['size']))) . '</li>';
                }
                echo '</ul>';
                foreach ([$archivePage - 1 => __('Previous archive page', 'anything-goes-bbs'), $archivePage + 1 => __('Next archive page', 'anything-goes-bbs')] as $target => $label) {
                    if ($target > 0 && ($target < $archivePage || $archive['more'])) {
                        echo '<p><a href="' . esc_url(self::url($current + ['browse_file' => $browse, 'archive_page' => $target])) . '">' . esc_html($label) . '</a></p>';
                    }
                }
            }
        }
        echo '<p><a href="' . esc_url(self::url($base + ['file_new' => '1'])) . '">' . esc_html__('New since previous visit', 'anything-goes-bbs') . '</a> · <a href="' . esc_url(self::url($base)) . '">' . esc_html__('All files', 'anything-goes-bbs') . '</a></p>';
        if ($new && !$visit) {
            echo '<p>' . esc_html__('Previous visit scan unavailable.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $rows = self::catalog_rows($area, $search, $since, $page, 25, $new ? $visit : null, $sort);
        if ($area) {
            echo '<details' . ($search !== '' || $since !== '' ? ' open' : '') . '><summary>' . esc_html__('Search this folder', 'anything-goes-bbs') . '</summary>';
        }
        echo '<form id="file-search" method="get" action="' . esc_url(CM_FIDO_BBS_URL::url()) . '"><input type="hidden" name="caller_files" value="1">'
            . '<input type="hidden" name="file_sort" value="' . esc_attr($sort) . '">'
            . '<input type="hidden" name="area" value="' . esc_attr((string) $area) . '">' . ($new ? '<input type="hidden" name="file_new" value="1">' : '') . '<label>' . esc_html__('Filename or description', 'anything-goes-bbs')
            . ' <input name="file_search" value="' . esc_attr($search) . '"></label> <label>' . esc_html__('New since', 'anything-goes-bbs')
            . ' <input type="date" name="file_since" value="' . esc_attr($since) . '"></label> <button>'
            . esc_html__('Find files', 'anything-goes-bbs') . '</button></form>';
        if ($area) {
            echo '</details>';
        }
        echo '<table><thead><tr>';
        foreach (['name' => __('Name', 'anything-goes-bbs'), 'date' => __('Date', 'anything-goes-bbs')] as $key => $label) {
            $active = str_starts_with($sort, $key . '_');
            $ascending = $sort === $key . '_asc';
            $descending = $active ? $ascending : $key === 'date';
            $next = $key . ($descending ? '_desc' : '_asc');
            echo '<th scope="col"' . ($active ? ' aria-sort="' . ($ascending ? 'ascending' : 'descending') . '"' : '') . '><a href="'
                . esc_url(self::url(['file_sort' => $next] + $filters)) . '">' . esc_html($label)
                . '<span aria-hidden="true">' . ($active ? ($ascending ? ' ↑' : ' ↓') : ' ↕') . '</span></a></th>';
        }
        echo '<th scope="col">' . esc_html__('Size', 'anything-goes-bbs') . '</th><th scope="col">' . esc_html__('Actions', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, 25) as $row) {
            $date = get_date_from_gmt($row['reviewed_at'], get_option('date_format'));
            $user_id = 0;
            if (preg_match('/^wp:(\d+)$/D', $row['caller_key'], $id)) {
                $user_id = (int) $id[1];
            } elseif (preg_match('/^packet:(\d+)$/D', $row['caller_key'], $id)) {
                $identity = CM_FIDO_BPQ_Import::identity_by_id((int) $id[1]);
                $user_id = (int) ($identity->wordpress_user_id ?? 0);
            }
            $owner = $user_id ? get_userdata($user_id) : false;
            $uploader = str_starts_with($row['caller_key'], 'tic:') ? __('FidoNet file echo', 'anything-goes-bbs')
                : ($owner ? $owner->display_name : __('BBS caller', 'anything-goes-bbs'));
            echo '<tr><td><strong>' . esc_html($row['filename']) . '</strong>'
                . (current_user_can('manage_options') ? esc_html(' #' . $row['id']) : '')
                . '<small>' . esc_html(($area ? '' : $row['area_name'] . ' · ') . $uploader) . '</small>'
                . esc_html($row['description']) . '</td><td>' . esc_html($date) . '</td><td>'
                . esc_html(size_format((int) $row['byte_count'])) . '</td><td>';
            if ($row['can_download']) {
                echo '<a href="' . esc_url(self::url(['get_file' => (int) $row['id']])) . '">' . esc_html__('Download', 'anything-goes-bbs') . '</a>';
                if (self::archive_format($row['filename']) !== null) {
                    echo '<br><a href="' . esc_url(self::url($current + ['browse_file' => (int) $row['id']])) . '">' . esc_html__('Browse archive', 'anything-goes-bbs') . '</a>';
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if (!$rows) {
            echo '<p>' . esc_html($area && !$new && !$search && !$since && $page === 1
                ? __('This folder is empty.', 'anything-goes-bbs') : __('No matching files.', 'anything-goes-bbs')) . '</p>';
        }
        foreach ([$page - 1 => __('Previous', 'anything-goes-bbs'), $page + 1 => __('Next', 'anything-goes-bbs')] as $target => $label) {
            if ($target > 0 && ($target < $page || count($rows) > 25)) {
                echo '<a href="' . esc_url(self::url($filters + ['file_page' => $target]))
                    . '">' . esc_html($label) . '</a> ';
            }
        }
    }

    private static function submissions(array $caller): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the caller’s current moderation results.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT filename, status FROM %i WHERE caller_key = %s ORDER BY id DESC LIMIT 25',
            self::table('entries'), self::caller_key($caller)), ARRAY_A);
        if (!$rows) {
            echo '<p>' . esc_html__('No recent uploads.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $labels = ['pending' => __('Pending review', 'anything-goes-bbs'), 'published' => __('Published', 'anything-goes-bbs'), 'rejected' => __('Rejected', 'anything-goes-bbs')];
        echo '<h2>' . esc_html__('Your recent uploads', 'anything-goes-bbs') . '</h2><ul>';
        foreach ($rows as $row) {
            echo '<li>' . esc_html($row['filename'] . ' · ' . ($labels[$row['status']] ?? $row['status'])) . '</li>';
        }
        echo '</ul>';
    }
}
