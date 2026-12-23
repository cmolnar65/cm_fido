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
        if (CM_FIDO_Schema::current('cm_fido_files_schema', '4') || !current_user_can('manage_options')) {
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
            tic_area_key char(64) DEFAULT NULL,
            tic_peer varchar(96) DEFAULT NULL,
            tic_tag varchar(80) DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY tic_area_key (tic_area_key)
        ) $collation;", 'cm_fido_files_schema', '4')) {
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
            PRIMARY KEY  (id),
            UNIQUE KEY object_key (object_key),
            KEY area_status (area_id,status,id),
            KEY caller_status (caller_key,status,id),
            KEY review_status (status,id)
        ) $collation;", 'cm_fido_files_schema', '4')) {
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
        ) $collation;", 'cm_fido_files_schema', '4')) {
            return;
        }
        if (!CM_FIDO_File_Hatch::install($collation)) {
            CM_FIDO_Schema::invalidate('cm_fido_files_schema', '4');
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify schema installation.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($areas))) === $areas
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($files))) === $files
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($receipts))) === $receipts
            && $wpdb->get_var($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s AND Non_unique = 0', $areas, 'tic_area_key'), 2) === 'tic_area_key'
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $areas, $wpdb->esc_like('tic_peer'))) === 'tic_peer'
            && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $areas, $wpdb->esc_like('tic_tag'))) === 'tic_tag') {
            CM_FIDO_Schema::mark('cm_fido_files_schema', '4');
        }
    }

    private static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_file_' . $suffix;
    }

    private static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + ['enabled' => false, 'directory' => '', 'max_mib' => 10];
    }

    public static function enabled(): bool
    {
        return in_array(get_option('cm_fido_files_schema'), ['1', '2', '3', '4'], true) && !empty(self::settings()['enabled']);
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
            ], false);
            $saved = true;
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
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Save the authorized area settings.
            $saved = $id ? false !== $wpdb->update(self::table('areas'), $values, ['id' => $id])
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert the authorized area settings.
                : false !== $wpdb->insert(self::table('areas'), $values);
        } elseif (in_array($operation, ['approve', 'reject'], true)) {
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
            . '<p>' . esc_html__('Use a writable directory outside the web root with no web-server alias. Changing it affects future uploads. The Telnet service user needs write access for direct YMODEM uploads, which enter the same review queue.', 'anything-goes-bbs') . '</p>'
            . '<p><label>' . esc_html__('Maximum upload size (MiB)', 'anything-goes-bbs')
            . ' <input type="number" name="max_mib" min="1" max="100" value="' . esc_attr((string) $settings['max_mib']) . '"></label></p>';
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
            echo '</p>';
            submit_button($area['id'] ? __('Save area', 'anything-goes-bbs') : __('Add area', 'anything-goes-bbs'), 'secondary');
            echo '</form><hr>';
        }
        self::render_tic_feeds();
        self::review_queue();
        self::tic_review();
        self::render_hatches();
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

    public static function hatch_payload(int $id): ?string
    {
        $file = self::published_file($id);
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
        echo '<h2>' . esc_html__('Manual file hatch', 'anything-goes-bbs') . '</h2>';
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
        echo '<h3>' . esc_html__('Recent hatches', 'anything-goes-bbs') . '</h3><ul>';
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
        if (!in_array(get_option('cm_fido_files_schema'), ['3', '4'], true)) {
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
        $key = hash('sha256', 'tic:' . $tic['area'] . ':' . strtolower($tic['name']) . ':' . $payload['sha']);
        $entries = self::table('entries');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live import state before publishing the file.
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, object_key FROM %i WHERE area_id = %d
            AND (object_key = %s OR (LOWER(filename) = %s AND status IN ('pending', 'published')))
            ORDER BY (object_key = %s) DESC, id LIMIT 1",
            $entries, $tic['area'], $key, strtolower($tic['name']), $key
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new RuntimeException('Could not check the file catalog.');
        }
        if ($existing) {
            return ['status' => $existing['object_key'] === $key ? 'duplicate' : 'conflict', 'file_id' => (int) $existing['id']];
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
        if (!$wpdb->insert($entries, [
            'area_id' => $tic['area'], 'caller_key' => 'tic:' . substr($payload['link'], 0, 36),
            'filename' => $tic['name'], 'description' => $description, 'directory' => $directory,
            'object_key' => $key, 'byte_count' => $payload['bytes'], 'status' => 'pending',
            'submitted_at' => current_time('mysql', true),
        ])) {
            throw new RuntimeException('Could not record the pending catalog file.');
        }
        return ['status' => 'pending_review', 'file_id' => (int) $wpdb->insert_id];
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

    private static function automatic_tic_mappings(string $key): array
    {
        if ($key === '' || !in_array(get_option('cm_fido_files_schema'), ['3', '4'], true)) {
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
        $feeds[$key] = ['enabled' => $enabled, 'areas' => $areas, 'auto_create' => $auto_create,
            'zip_prefixes' => array_values(array_unique($prefixes)), 'password' => $password];
        update_option(self::FEEDS_OPTION, $feeds, false);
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
                if ((int) $id === (int) $area['id']) {
                    $links[$peer . ' · ' . $tag] = $peer;
                }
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
                echo ' · <a href="#' . esc_attr(self::feed_anchor($address)) . '">' . esc_html__('Upstream settings', 'anything-goes-bbs') . '</a>';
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
        echo '<h2 id="cm-fido-file-feeds">' . esc_html__('Inbound BinkP file echoes', 'anything-goes-bbs') . '</h2><p>'
            . esc_html__('Enable only agreed file feeds. Use one TAG and local area ID per line. Reserve ZIP prefixes exclusively for file payloads.', 'anything-goes-bbs')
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
            submit_button(__('Save file feed', 'anything-goes-bbs'), 'secondary');
            echo '</form></details>';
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
            'conflict' => __('Catalog filename conflict', 'anything-goes-bbs'),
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
        echo '<h2>' . esc_html__('Pending uploads', 'anything-goes-bbs') . '</h2>';
        foreach (array_slice($pending, 0, 25) as $file) {
            echo '<h3>' . esc_html($file['area_name'] . ' / ' . $file['filename']) . '</h3><p>'
                . esc_html($file['caller_key'] . ' · ' . size_format((int) $file['byte_count'])) . '</p>';
            $preview = wp_nonce_url(add_query_arg(['action' => 'cm_fido_review_file', 'id' => (int) $file['id']],
                admin_url('admin-post.php')), 'cm_fido_review_file_' . (int) $file['id']);
            echo '<p><a href="' . esc_url($preview) . '">' . esc_html__('Download for review', 'anything-goes-bbs') . '</a></p>';
            self::admin_form('review', (int) $file['id']);
            echo '<p><label>' . esc_html__('Description', 'anything-goes-bbs') . ' <textarea name="description">'
                . esc_textarea($file['description']) . '</textarea></label></p>';
            echo '<p><button class="button button-primary" name="decision" value="approve">' . esc_html__('Approve', 'anything-goes-bbs')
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
        if (($mode === 0640 && filegroup($path) !== filegroup($directory) && !chgrp($path, filegroup($directory)))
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
        return self::enabled() && in_array(get_option('cm_fido_files_schema'), ['2', '3', '4'], true);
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

    /** ZIP metadata only (never extract or decompress members). */
    public static function archive_rows(int $id, int $page = 1, int $pageSize = 20): ?array
    {
        $details = self::file_details($id);
        if (!$details || !$details['can_download'] || !class_exists('ZipArchive')
            || strtolower(pathinfo($details['filename'], PATHINFO_EXTENSION)) !== 'zip'
            || (int) $details['byte_count'] > 100 * 1048576) {
            return null;
        }
        $stream = self::open_file(self::downloadable($id));
        if (!$stream) {
            return null;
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
            fclose($stream);
        }
    }

    /** Durable per-caller UTC visit snapshot, shared across linked terminal and browser identities. */
    public static function begin_visit(array $caller): ?array
    {
        global $wpdb;
        $key = 'cm_fido_file_visit_' . hash('sha256', $caller['key']);
        $lock = 'cmf-file-visit-' . substr(hash('sha256', $wpdb->prefix . $key), 0, 40);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)', $lock)) !== 1) {
            return null;
        }
        try {
            $previous = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key));
            if ($wpdb->last_error !== '') {
                return null;
            }
            $now = current_time('mysql', true);
            if (!is_string($previous) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $previous)) {
                $previous = '1970-01-01 00:00:00';
            }
            // Store non-autoloaded state directly to avoid stale request-local caches in workers.
            if ($wpdb->query($wpdb->prepare(
                "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')
                 ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
                $wpdb->options, $key, $now
            )) === false) {
                return null;
            }
            return ['since' => min($previous, $now), 'through' => $now];
        } finally {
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

    private static function send_file(?array $file): void
    {
        $stream = self::open_file($file);
        if (!$stream) {
            wp_die(esc_html__('File unavailable.', 'anything-goes-bbs'), '', ['response' => 404]);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . addcslashes($file['filename'], "\"\\\r\n") . '"');
        header('Content-Length: ' . (int) $file['byte_count']);
        header('X-Content-Type-Options: nosniff');
        fpassthru($stream);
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
            self::send_file(self::downloadable($get));
        }
        $notice = self::field($_SERVER, 'REQUEST_METHOD') === 'POST' ? self::upload($area, $caller) : '';
        $visit = self::web_visit($caller);
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-bbs-home"><div class="cm-fido-bbs-home-inner"><p><a href="'
            . esc_url(CM_FIDO_BBS_URL::url()) . '">' . esc_html__('Return to BBS', 'anything-goes-bbs') . '</a></p><h1>'
            . esc_html__('Files', 'anything-goes-bbs') . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read a display-only success flag.
        if ($notice !== '' || self::field($_GET, 'submitted') === '1') {
            echo '<p role="status">' . esc_html($notice ?: __('Upload received for sysop review.', 'anything-goes-bbs')) . '</p>';
        }
        echo '<ul><li><a href="' . esc_url(self::url()) . '">' . esc_html__('All readable areas', 'anything-goes-bbs') . '</a></li>';
        foreach (self::areas() as $entry) {
            if ($entry['can_list'] || ($entry['can_upload'] && $caller['verified'])) {
                echo '<li><a href="' . esc_url(self::url(['area' => (int) $entry['id']])) . '">' . esc_html($entry['name'])
                    . '</a> ' . esc_html($entry['description']) . '</li>';
            }
        }
        echo '</ul>';
        if ($area && $area['can_upload'] && $caller['verified']) {
            self::upload_form($area_id);
        }
        if (!$area_id || ($area && $area['can_list'])) {
            self::catalog($area_id, $visit);
        }
        self::submissions($caller);
        echo '</div></main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function upload_form(int $area): void
    {
        echo '<h2>' . esc_html__('Upload for review', 'anything-goes-bbs') . '</h2><form method="post" enctype="multipart/form-data" action="'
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

    public static function catalog_rows(int $area, string $search, string $since, int $page, int $page_size, ?array $visit = null): array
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
            ORDER BY f.reviewed_at DESC, f.id DESC LIMIT %d OFFSET %d",
            self::table('entries'), self::table('areas'), $area, $area, $like, $like, $since_utc, $since_utc,
            $visitSince, $visitSince, $visitThrough, $visitThrough, $page_size + 1, ($page - 1) * $page_size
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
        $new = self::field($_GET, 'file_new') === '1';
        $browse = absint(self::field($_GET, 'browse_file'));
        if ($browse) {
            $archivePage = min(100000, max(1, absint(self::field($_GET, 'archive_page'))));
            $archive = self::archive_rows($browse, $archivePage, 20);
            echo '<h2>' . esc_html__('Archive contents', 'anything-goes-bbs') . '</h2>';
            if (!$archive) {
                echo '<p>' . esc_html__('ZIP archive listing unavailable.', 'anything-goes-bbs') . '</p>';
            } else {
                echo '<p>' . esc_html($archive['filename'] . ' · ' . $archive['total'] . ' entries') . '</p><ul>';
                foreach ($archive['rows'] as $entry) {
                    echo '<li>' . esc_html($entry['name'] . ' · ' . ($entry['directory'] ? __('Directory', 'anything-goes-bbs') : size_format($entry['size']))) . '</li>';
                }
                echo '</ul>';
                foreach ([$archivePage - 1 => __('Previous archive page', 'anything-goes-bbs'), $archivePage + 1 => __('Next archive page', 'anything-goes-bbs')] as $target => $label) {
                    if ($target > 0 && ($target < $archivePage || $archive['more'])) {
                        echo '<p><a href="' . esc_url(self::url(['area' => $area, 'browse_file' => $browse, 'archive_page' => $target])) . '">' . esc_html($label) . '</a></p>';
                    }
                }
            }
        }
        echo '<p><a href="' . esc_url(self::url(['area' => $area, 'file_new' => '1'])) . '">' . esc_html__('New since previous visit', 'anything-goes-bbs') . '</a> · <a href="' . esc_url(self::url(['area' => $area])) . '">' . esc_html__('All files', 'anything-goes-bbs') . '</a></p>';
        if ($new && !$visit) {
            echo '<p>' . esc_html__('Previous visit scan unavailable.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $rows = self::catalog_rows($area, $search, $since, $page, 25, $new ? $visit : null);
        echo '<form method="get" action="' . esc_url(CM_FIDO_BBS_URL::url()) . '"><input type="hidden" name="caller_files" value="1">'
            . '<input type="hidden" name="area" value="' . esc_attr((string) $area) . '">' . ($new ? '<input type="hidden" name="file_new" value="1">' : '') . '<label>' . esc_html__('Filename or description', 'anything-goes-bbs')
            . ' <input name="file_search" value="' . esc_attr($search) . '"></label> <label>' . esc_html__('New since', 'anything-goes-bbs')
            . ' <input type="date" name="file_since" value="' . esc_attr($since) . '"></label> <button>'
            . esc_html__('Find files', 'anything-goes-bbs') . '</button></form><ul>';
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
            echo '<li><strong>' . esc_html($row['filename']) . '</strong> · '
                . (current_user_can('manage_options') ? esc_html('#' . $row['id'] . ' · ') : '')
                . esc_html($row['area_name'] . ' · ' . size_format((int) $row['byte_count']) . ' · ' . $date . ' · ' . $uploader)
                . '<p>' . esc_html($row['description']) . '</p>';
            if ($row['can_download']) {
                echo '<a href="' . esc_url(self::url(['get_file' => (int) $row['id']])) . '">' . esc_html__('Download', 'anything-goes-bbs') . '</a>';
                if (class_exists('ZipArchive') && strtolower(pathinfo($row['filename'], PATHINFO_EXTENSION)) === 'zip') {
                    echo ' · <a href="' . esc_url(self::url(['area' => $area, 'browse_file' => (int) $row['id']])) . '">' . esc_html__('Browse ZIP', 'anything-goes-bbs') . '</a>';
                }
            }
            echo '</li>';
        }
        echo '</ul>';
        if (!$rows) {
            echo '<p>' . esc_html__('No matching files.', 'anything-goes-bbs') . '</p>';
        }
        foreach ([$page - 1 => __('Previous', 'anything-goes-bbs'), $page + 1 => __('Next', 'anything-goes-bbs')] as $target => $label) {
            if ($target > 0 && ($target < $page || count($rows) > 25)) {
                echo '<a href="' . esc_url(self::url(['area' => $area, 'file_search' => $search, 'file_since' => $since, 'file_new' => $new ? '1' : '0', 'file_page' => $target]))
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
