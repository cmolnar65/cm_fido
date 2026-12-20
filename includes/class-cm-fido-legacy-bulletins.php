<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-schema.php';

/** Public compatibility pages for the retired KO4YAW Bulletin Shortcodes plugin. */
final class CM_FIDO_Legacy_Bulletins
{
    private const OPTION = 'cm_fido_legacy_bulletins';
    private const SCHEMA = 'cm_fido_legacy_bulletins_schema';
    private const ACTION = 'cm_fido_legacy_bulletins_save';
    private const PAGE = 'cm-fido-legacy-bulletins';
    private const GROUPS_PAGE = 16644;
    private const LIST_PAGE = 16757;
    private const MESSAGE_PAGE = 16946;
    private const NEW_NUMBER_OFFSET = 4294967296;

    public static function init(): void
    {
        add_action('init', [self::class, 'shortcodes'], 30);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_legacy_bulletin_ids';
    }

    private static function install(): bool
    {
        if (CM_FIDO_Schema::current(self::SCHEMA, '1')) {
            return true;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        if (!CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            group_name varchar(100) NOT NULL,
            article_number int unsigned NOT NULL,
            bid_key varchar(64) NOT NULL,
            article_date varchar(64) NOT NULL DEFAULT '',
            article_epoch bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (group_name,article_number),
            UNIQUE KEY group_bid (group_name,bid_key),
            KEY bid_key (bid_key)
        ) ENGINE=InnoDB {$collation};", self::SCHEMA, '1')) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return false;
        }
        CM_FIDO_Schema::mark(self::SCHEMA, '1');
        return true;
    }

    public static function shortcodes(): void
    {
        $settings = (array) get_option(self::OPTION, []);
        $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (empty($settings['enabled']) || empty($system['enable_packet_mail']) || get_option(self::SCHEMA) !== '1') {
            return;
        }
        $tags = ['ko4yaw_get_bull_groups' => 'groups', 'ko4yaw_get_bull_list' => 'listing', 'ko4yaw_get_message' => 'message'];
        add_action('wp_enqueue_scripts', static function (): void {
            if (is_page([self::GROUPS_PAGE, self::LIST_PAGE, self::MESSAGE_PAGE])) {
                wp_enqueue_style('cm-fido-legacy-bulletins', CM_FIDO_URL . 'assets/cm-fido-legacy-bulletins.css', [], CM_FIDO_VERSION);
            }
        });
        foreach ($tags as $tag => $renderer) {
            if (!shortcode_exists($tag)) {
                add_shortcode($tag, static function () use ($renderer, $settings): string {
                    wp_enqueue_style('cm-fido-legacy-bulletins', CM_FIDO_URL . 'assets/cm-fido-legacy-bulletins.css', [], CM_FIDO_VERSION);
                    return self::$renderer((array) ($settings['groups'] ?? []));
                });
            }
        }
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, 'Legacy Bulletin Pages', 'Legacy Bulletin Pages',
            'manage_options', self::PAGE, [self::class, 'admin']);
    }

    private static function group_name(string $value): string
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,99}$/D', $value) ? $value : '';
    }

    /** Parse the old group's numeric identity and the bulletin's stable BID. */
    public static function mapping(array $columns): ?array
    {
        if (count($columns) < 3 || count($columns) > 4) {
            return null;
        }
        [$group, $number, $bid, $date] = array_map(static fn($value): string => trim((string) $value), array_pad($columns, 4, ''));
        $bid = strtoupper(trim($bid, '<>'));
        if (self::group_name($group) === '' || !preg_match('/^[1-9][0-9]{0,9}$/D', $number)
            || (int) $number >= self::NEW_NUMBER_OFFSET || !preg_match('/^[!-~]{1,12}$/D', $bid)
            || ($date !== '' && (strlen($date) > 64 || preg_match('/[^ -~]/', $date) || strtotime($date) === false))) {
            return null;
        }
        return ['group_name' => $group, 'article_number' => (int) $number, 'bid_key' => $bid, 'article_date' => $date,
            'article_epoch' => $date === '' ? 0 : max(0, (int) strtotime($date))];
    }

    public static function admin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to manage legacy bulletin pages.', '', ['response' => 403]);
        }
        global $wpdb;
        $settings = (array) get_option(self::OPTION, []);
        $result = get_transient('cm_fido_legacy_result_' . get_current_user_id());
        delete_transient('cm_fido_legacy_result_' . get_current_user_id());
        ?>
        <div class="wrap">
            <h1>Legacy Bulletin Pages</h1>
            <?php if (is_string($result)): ?><p role="status"><?php echo esc_html($result); ?></p><?php endif; ?>
            <p>Keep the original WordPress pages and shortcodes. Import the LinBPQ article index and approve the groups that may be read publicly.</p>
            <?php if (get_option(self::SCHEMA) === '1'):
                $map = self::table();
                $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
                $areas = CM_FIDO_Packet_Bulletins::areas_table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $coverage = $wpdb->get_results($wpdb->prepare("SELECT m.group_name,COUNT(*) AS mapped,COUNT(a.id) AS available
                    FROM %i m LEFT JOIN %i b ON b.bid_key=m.bid_key AND b.message_type='B'
                    LEFT JOIN %i a ON a.id=b.area_id AND a.enabled=1 GROUP BY m.group_name ORDER BY m.group_name", $map, $bulletins, $areas));
                ?>
                <ul><?php foreach ((array) $coverage as $group): ?>
                    <li><?php echo esc_html(sprintf('%s · %d of %d mapped articles available locally', $group->group_name, $group->available, $group->mapped)); ?></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <p><label><input type="checkbox" name="enabled" value="1" <?php checked(!empty($settings['enabled'])); ?>> Enable the KO4YAW compatibility shortcodes</label></p>
                <p><label for="cm-fido-legacy-groups">Public groups, one LinBPQ group name per line</label></p>
                <textarea name="groups" id="cm-fido-legacy-groups" class="large-text code" rows="8"><?php echo esc_textarea(implode("\n", (array) ($settings['groups'] ?? []))); ?></textarea>
                <p><label>Legacy article CSV <input type="file" name="catalog" accept=".csv,text/csv"></label></p>
                <p class="description">Columns are <code>groupname,message_id,bid,date</code>. The date is optional. A blank upload keeps existing mappings. Conflicting article numbers or BIDs abort the import.</p>
                <?php submit_button('Save legacy bulletin settings'); ?>
            </form>
        </div>
        <?php
    }

    public static function save(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (!current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('You do not have permission to change legacy bulletin pages.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $groups = preg_split('/\s+/', trim(sanitize_text_field(wp_unslash($_POST['groups'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY);
        $groups = array_values(array_unique($groups));
        $enabled = !empty($_POST['enabled']);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The upload is checked for size, upload status and a valid uploaded path before parsing.
        $file = $_FILES['catalog'] ?? [];
        $hasFile = ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (count($groups) > 200 || in_array('', array_map([self::class, 'group_name'], $groups), true) || ($enabled && !$groups)) {
            $result = 'Use valid legacy names and list at least one public group before enabling the shortcodes.';
        } elseif (!self::install()) {
            $result = 'The legacy bulletin mapping table could not be installed.';
        } elseif ($hasFile && (($file['error'] ?? -1) !== UPLOAD_ERR_OK || (int) $file['size'] > 8 * 1024 * 1024
            || !is_uploaded_file((string) $file['tmp_name']))) {
            $result = 'Upload a CSV of up to 8 MiB.';
        } else {
            $result = $hasFile ? self::import((string) $file['tmp_name']) : null;
            if ($result === null) {
                update_option(self::OPTION, ['enabled' => $enabled, 'groups' => $groups], false);
                $result = 'Legacy bulletin settings saved.';
            }
        }
        set_transient('cm_fido_legacy_result_' . get_current_user_id(), $result, 60);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE), 303);
        exit;
    }

    private static function import(string $path): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the validated CSV upload incrementally.
        $stream = fopen($path, 'rb');
        if (!$stream) {
            return 'The CSV could not be read.';
        }
        $table = self::table();
        $lock = 'cm_legacy_' . substr(hash('sha256', $table), 0, 36);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)', $lock)) !== 1) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream the validated CSV upload incrementally.
            fclose($stream);
            return 'An article import is already running.';
        }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('START TRANSACTION') === false) {
                return 'The import transaction could not start.';
            }
            $number = 0;
            while (($fields = fgetcsv($stream, 1024, ',', '"', '')) !== false) {
                ++$number;
                if ($fields === [null] || ($number === 1 && ltrim((string) $fields[0], "\xEF\xBB\xBF") === 'groupname')) {
                    continue;
                }
                $row = self::mapping($fields);
                if ($row === null) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                    $wpdb->query('ROLLBACK');
                    return "Invalid mapping on CSV row {$number}. No mappings imported.";
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
                $existing = $wpdb->get_results($wpdb->prepare(
                    "SELECT article_number,bid_key FROM %i WHERE group_name=%s AND (article_number=%d OR bid_key=%s)",
                    $table, $row['group_name'], $row['article_number'], $row['bid_key']));
                if ($wpdb->last_error !== '' || ($existing && (count($existing) !== 1
                    || (int) $existing[0]->article_number !== $row['article_number'] || $existing[0]->bid_key !== $row['bid_key']))
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                    || (!$existing && $wpdb->insert($table, $row) !== 1)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                    $wpdb->query('ROLLBACK');
                    return "Conflicting or unreadable mapping on CSV row {$number}. No mappings imported.";
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
            if ($wpdb->query('COMMIT') === false) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return 'Could not commit the article mappings.';
            }
            return null;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream the validated CSV upload incrementally.
            fclose($stream);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Select metadata without loading message bodies on the index and list pages. */
    private static function catalog(array $groups): string
    {
        global $wpdb;
        $map = self::table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $slots = implode(',', array_fill(0, count($groups), '%s'));
        $natural = "CONCAT(a.area_tag,'.',b.at_route)";
        $areaTags = [];
        foreach ($groups as $group) {
            for ($offset = strpos($group, '.'); $offset !== false; $offset = strpos($group, '.', $offset + 1)) {
                $areaTags[] = substr($group, 0, $offset);
            }
        }
        $areaTags = array_values(array_unique($areaTags));
        $areaFilter = $areaTags
            ? 'a.area_tag IN (' . implode(',', array_fill(0, count($areaTags), '%s')) . ')'
            : '1=0';
        $date = "COALESCE(b.message_date_utc,b.received_at)";
        $fields = "b.id,b.bid_key,b.subject,b.received_at,{$date} AS posted";
        $offset = self::NEW_NUMBER_OFFSET;
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated SQL placeholders and replacement values are built together.
        return $wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Compose fixed SQL expressions and prepared catalog values.
            "SELECT m.group_name,m.article_number,m.article_date,m.article_epoch,{$fields}
             FROM %i m JOIN %i b ON b.bid_key=m.bid_key AND b.message_type='B'
             JOIN %i a ON a.id=b.area_id AND a.enabled=1
             WHERE m.group_name IN ({$slots})
             UNION ALL
             SELECT {$natural},%d+b.id,'',0,{$fields}
             FROM %i b JOIN %i a ON a.id=b.area_id AND a.enabled=1
             LEFT JOIN %i m ON m.group_name={$natural} AND m.bid_key=b.bid_key
             WHERE b.message_type='B' AND {$natural} IN ({$slots}) AND m.bid_key IS NULL AND {$areaFilter}",
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The group and area placeholders have one value for each list item.
            array_merge([$map, $bulletins, $areas], $groups, [$offset, $bulletins, $areas, $map], $groups, $areaTags)
        );
    }

    private static function page_url(int $id, array $args = []): string
    {
        $url = get_permalink($id) ?: home_url('/');
        return $args ? add_query_arg($args, $url) : $url;
    }

    private static function timestamp(object $row): int
    {
        return (int) ($row->article_date !== '' ? strtotime($row->article_date) : strtotime($row->posted . ' UTC'));
    }

    private static function display_date(object $row): string
    {
        if ($row->article_date !== '') {
            return $row->article_date;
        }
        $stamp = self::timestamp($row);
        return $stamp > 0 ? gmdate('D, d M y H:i:s \Z', $stamp) : '';
    }

    private static function active_group(array $groups): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The query parameter only selects a read-only view. The selector is checked against the allowed format or configured groups.
        $value = wp_unslash($_GET['groupname'] ?? '');
        if (!is_string($value)) {
            return '';
        }
        foreach ($groups as $group) {
            if (strcasecmp($group, wp_unslash($value)) === 0) {
                return $group;
            }
        }
        return '';
    }

    private static function table_start(array $headers): string
    {
        $out = '<div class="ko4yaw-table-wrap"><table class="ko4yaw-table"><thead><tr>';
        foreach ($headers as $header) {
            $out .= '<th scope="col">' . esc_html($header) . '</th>';
        }
        return $out . '</tr></thead><tbody>';
    }

    private static function groups(array $groups): string
    {
        global $wpdb;
        if (!$groups) {
            return '<div class="ko4yaw-notice">No bulletin groups are currently available.</div>';
        }
        $catalog = self::catalog($groups);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose fixed SQL expressions and prepared catalog values.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results("SELECT group_name,MIN(article_number) AS first_number,MAX(article_number) AS last_number,
            MAX(received_at) AS last_received, SUBSTRING(MAX(CONCAT(LPAD(article_number,20,'0'),posted,'|',article_date)),21) AS latest
            FROM ({$catalog}) catalog GROUP BY group_name");
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $latest_received = 0;
        foreach ((array) $rows as $row) {
            [$row->posted, $row->article_date] = explode('|', $row->latest, 2);
            $row->timestamp = self::timestamp($row);
            $latest_received = max($latest_received, (int) strtotime($row->last_received . ' UTC'));
        }
        $rows = (array) $rows;
        usort($rows, static fn(object $left, object $right): int => ($right->timestamp <=> $left->timestamp)
            ?: strcasecmp($left->group_name, $right->group_name));
        $out = '<div class="ko4yaw-bulletins">';
        if ($latest_received > 0) {
            $out .= '<p class="ko4yaw-cache-status">Bulletin information last updated: '
                . esc_html(wp_date('M j, Y g:i A', $latest_received)) . '</p>';
        }
        $out .= self::table_start(['Group', 'First', 'Last', 'Latest Bulletin']);
        foreach ($rows as $row) {
            $url = self::page_url(self::LIST_PAGE, ['groupname' => $row->group_name]);
            $out .= '<tr><td><a href="' . esc_url($url) . '">' . esc_html($row->group_name) . '</a></td><td>'
                . esc_html($row->first_number) . '</td><td>' . esc_html($row->last_number) . '</td><td>'
                . esc_html($row->timestamp ? wp_date('M j, Y g:i A', $row->timestamp) : '—') . '</td></tr>';
        }
        return $out . '</tbody></table></div></div>';
    }

    private static function listing(array $groups): string
    {
        global $wpdb;
        $group = self::active_group($groups);
        if ($group === '') {
            return self::error('No valid group name was supplied.');
        }
        $catalog = self::catalog([$group]);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Compose fixed SQL expressions and prepared catalog values. Use the prepared plugin query against current database state.
        $rows = (array) $wpdb->get_results("SELECT * FROM ({$catalog}) catalog
            ORDER BY COALESCE(NULLIF(article_epoch,0),TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',posted)) DESC,article_number DESC");
        $out = '<div class="ko4yaw-bulletins"><h2>' . esc_html($group) . '</h2>';
        if (!$rows) {
            $out .= '<p>No bulletins are currently available in this group.</p>';
        } else {
            $out .= self::table_start(['Number', 'Message ID', 'Subject', 'Date']);
            foreach ($rows as $row) {
                $url = esc_url(self::page_url(self::MESSAGE_PAGE, ['groupname' => $group, 'message_id' => $row->article_number]));
                $out .= '<tr><td><a href="' . $url . '">' . esc_html($row->article_number) . '</a></td><td>'
                    . esc_html($row->bid_key) . '</td><td><a href="' . $url . '">' . esc_html($row->subject)
                    . '</a></td><td>' . esc_html(self::display_date($row)) . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        return $out . '<p class="ko4yaw-return"><a href="' . esc_url(self::page_url(self::GROUPS_PAGE))
            . '">&larr; Return to Group List</a></p></div>';
    }

    private static function message(array $groups): string
    {
        global $wpdb;
        $group = self::active_group($groups);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The query parameter only selects a read-only view. The selector is checked against the allowed format or configured groups.
        $number = wp_unslash($_GET['message_id'] ?? '');
        if ($group === '') {
            return self::error('No valid group name was supplied.');
        }
        if (!is_string($number) || !preg_match('/^[1-9][0-9]{0,17}$/D', $number)) {
            return self::error('No valid message number was supplied.');
        }
        $map = self::table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $number = (int) $number;
        $fields = 'b.subject,b.bid_key,b.body,b.from_field,COALESCE(b.message_date_utc,b.received_at) AS posted';
        if ($number < self::NEW_NUMBER_OFFSET) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose fixed SQL expressions and prepared catalog values.
                "SELECT {$fields},m.article_date FROM %i m JOIN %i b ON b.bid_key=m.bid_key
                 JOIN %i a ON a.id=b.area_id AND a.enabled=1
                 WHERE m.group_name=%s AND m.article_number=%d AND b.message_type='B'", $map, $bulletins, $areas, $group, $number));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose fixed SQL expressions and prepared catalog values.
                "SELECT {$fields},'' AS article_date FROM %i b JOIN %i a ON a.id=b.area_id AND a.enabled=1
                 WHERE b.id=%d AND CONCAT(a.area_tag,'.',b.at_route)=%s AND b.message_type='B'",
                $bulletins, $areas, $number - self::NEW_NUMBER_OFFSET, $group));
        }
        if (!$row) {
            return self::error('This bulletin is unavailable in the local database.');
        }
        $path = [];
        foreach (preg_split('/\r\n|\n|\r/', ltrim($row->body)) as $line) {
            if (!str_starts_with($line, 'R:')) {
                break;
            }
            if (preg_match('/@:?([A-Z0-9-]+)/i', $line, $match)) {
                $path[] = $match[1];
            }
        }
        $article = implode("\n", [
            'From: ' . $row->from_field, 'Date: ' . self::display_date($row), 'Newsgroups: ' . $group,
            'Subject: ' . $row->subject, 'Message-ID: <' . $row->bid_key . '>', 'Path: ' . implode('|', $path),
            '', str_replace(["\r\n", "\r"], "\n", $row->body),
        ]);
        return '<div class="ko4yaw-bulletins ko4yaw-message"><h2>Message ' . esc_html((string) $number) . ' in ' . esc_html($group)
            . '</h2><pre class="ko4yaw-message-body">' . esc_html($article) . '</pre><p class="ko4yaw-return"><a href="'
            . esc_url(self::page_url(self::LIST_PAGE, ['groupname' => $group])) . '">&larr; Return to Bulletin List</a></p></div>';
    }

    private static function error(string $message): string
    {
        return '<div class="ko4yaw-error"><strong>Bulletin error:</strong> ' . esc_html($message) . '</div>';
    }
}
