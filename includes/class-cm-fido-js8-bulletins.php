<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-js8-microblog.php';

final class CM_FIDO_JS8_Bulletins
{
    private const PAGE = 'cm-fido-js8-bulletin-areas';
    private const ACTION = 'cm_fido_js8_bulletin_areas';
    private const LIMIT = 160;
    private const BLOG_ACTION = 'cm_fido_js8_microblog_area';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_action('admin_post_' . self::BLOG_ACTION, [self::class, 'saveMicroblog']);
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('JS8 Bulletin Areas', 'anything-goes-bbs'),
            __('JS8 Bulletin Areas', 'anything-goes-bbs'), 'manage_options', self::PAGE, [self::class, 'render']);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
        $areas = $wpdb->get_results($wpdb->prepare('SELECT id,area_tag,display_name,js8_enabled FROM %i WHERE enabled=1 ORDER BY area_tag',
            CM_FIDO_Packet_Bulletins::areas_table()));
        $key = self::ACTION . '_' . get_current_user_id();
        $notice = get_transient($key);
        delete_transient($key);
        echo '<div class="wrap"><h1>' . esc_html__('JS8 Bulletin Areas', 'anything-goes-bbs') . '</h1>';
        if (is_string($notice)) {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        echo '<p>' . esc_html__('Select the Packet Bulletin areas that may be read over JS8 radio. Short web links use the regular Packet Bulletin sign-in rules.', 'anything-goes-bbs') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        foreach ((array) $areas as $area) {
            echo '<p><label><input type="checkbox" name="areas[]" value="' . esc_attr((string) $area->id) . '"'
                . checked(!empty($area->js8_enabled), true, false) . '> '
                . esc_html(trim($area->area_tag . ' ' . $area->display_name)) . '</label></p>';
        }
        echo '<input type="hidden" name="complete" value="1">';
        submit_button();
        echo '</form>';
        echo '<h2>' . esc_html__('Microblog Posts', 'anything-goes-bbs') . '</h2>';
        echo '<p>' . esc_html__('Enable the dedicated MICROBLOG area for local publishing and ham-microblog POST reception. Radio announcements and replies require separate port settings. Packet forwarding is not enabled.', 'anything-goes-bbs') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::BLOG_ACTION) . '">';
        wp_nonce_field(self::BLOG_ACTION);
        echo '<input type="hidden" name="microblog_enabled" value="0">'
            . '<p><label><input type="checkbox" name="microblog_enabled" value="1"'
            . checked(get_option(CM_FIDO_JS8_Microblog::OPTION, '0') === '1', true, false) . '> '
            . esc_html__('Enable microblog storage and local publishing', 'anything-goes-bbs') . '</label></p>';
        submit_button(__('Save Microblog Settings', 'anything-goes-bbs'));
        echo '</form></div>';
    }

    public static function saveMicroblog(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::BLOG_ACTION);
        $value = isset($_POST['microblog_enabled']) && is_string($_POST['microblog_enabled'])
            ? sanitize_key(wp_unslash($_POST['microblog_enabled'])) : '';
        if (!in_array($value, ['0', '1'], true)) {
            wp_die(esc_html__('Invalid microblog setting.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $success = $value === '0' || CM_FIDO_JS8_Microblog::ensureArea();
        if ($success) {
            $success = update_option(CM_FIDO_JS8_Microblog::OPTION, $value, false)
                || get_option(CM_FIDO_JS8_Microblog::OPTION, '0') === $value;
        }
        set_transient(self::ACTION . '_' . get_current_user_id(),
            $success ? __('Microblog storage settings saved.', 'anything-goes-bbs')
                : __('Microblog settings could not be saved. Check the bulletin database and MICROBLOG area.', 'anything-goes-bbs'),
            MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE), 303);
        exit;
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- IDs are validated as positive integers before preparing SQL.
        $input = isset($_POST['areas']) && is_array($_POST['areas']) ? wp_unslash($_POST['areas']) : [];
        $complete = isset($_POST['complete']) && is_string($_POST['complete']) ? sanitize_key(wp_unslash($_POST['complete'])) : '';
        if ($complete !== '1' || (isset($_POST['areas']) && !is_array($_POST['areas']))) {
            wp_die(esc_html__('Reload the area list and try saving again.', 'anything-goes-bbs'), '', ['response' => 400]);
        }
        $ids = [];
        foreach ($input as $value) {
            if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,18}$/D', $value) || (string) (int) $value !== $value) {
                wp_die(esc_html__('Invalid bulletin area selection.', 'anything-goes-bbs'), '', ['response' => 400]);
            }
            $ids[(int) $value] = (int) $value;
        }
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::areas_table();
        if ($ids === []) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
            $saved = $wpdb->query($wpdb->prepare('UPDATE %i SET js8_enabled=0 WHERE enabled=1 AND js8_enabled<>0', $table));
        } else {
            // The comma-delimited list contains only validated positive integers and is bound as one string.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
            $saved = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET js8_enabled=(FIND_IN_SET(id,%s)>0) WHERE enabled=1', $table, implode(',', $ids)
            ));
        }
        set_transient(self::ACTION . '_' . get_current_user_id(),
            $saved === false ? __('Could not save JS8 bulletin access.', 'anything-goes-bbs') : __('JS8 bulletin access saved.', 'anything-goes-bbs'),
            MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE), 303);
        exit;
    }

    public static function shortUrl(int $id): string
    {
        return home_url('/b/' . $id);
    }

    /** Global ID, distinct from the message number within an area. */
    public static function article(int $id, bool $radio): ?object
    {
        if ($id < 1) {
            return null;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT b.id,b.message_number,b.subject,b.body,a.area_tag,
             COALESCE(b.message_date_utc,b.received_at) AS sort_date FROM %i b INNER JOIN %i a ON a.id=b.area_id
             WHERE b.id=%d AND b.message_type='B' AND a.enabled=1 AND (%d=0 OR a.js8_enabled=1) LIMIT 1",
            CM_FIDO_Packet_Bulletins::bulletins_table(), CM_FIDO_Packet_Bulletins::areas_table(), $id, (int) $radio
        ));
    }

    public static function requestArea(int $id): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT a.id FROM %i b INNER JOIN %i a ON a.id=b.area_id
             WHERE b.id=%d AND b.message_type='B' AND a.enabled=1 AND a.js8_enabled=1",
            CM_FIDO_Packet_Bulletins::bulletins_table(), CM_FIDO_Packet_Bulletins::areas_table(), $id
        ));
    }

    public static function query(string $input): ?array
    {
        $input = strtoupper(trim($input));
        if ($input === 'BULL AREAS?') {
            return ['areas' => true];
        }
        if (preg_match('/\ABULL ([1-9][0-9]{0,18})\?\z/D', $input, $id) && (string) (int) $id[1] === $id[1]) {
            return ['id' => (int) $id[1]];
        }
        if (!preg_match('/\ABULL(?: (?!BEFORE(?: |\?))([A-Z0-9][A-Z0-9_.-]{0,63}))?(?: BEFORE ([1-9][0-9]{0,18}))?\?\z/D', $input, $list)
            || (!empty($list[2]) && (string) (int) $list[2] !== $list[2])) {
            return null;
        }
        return ['area' => $list[1] ?? '', 'before' => (int) ($list[2] ?? 0)];
    }

    public static function reply(string $call, array $query): string
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
        if (!$wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE enabled=1 AND js8_enabled=1 LIMIT 1', $areas))) {
            return '';
        }
        if (!empty($query['areas'])) {
            // Even one-character tags and their spaces cannot fit more than this many in a reply.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
            $tags = (array) $wpdb->get_col($wpdb->prepare(
                'SELECT area_tag FROM %i WHERE enabled=1 AND js8_enabled=1 ORDER BY area_tag LIMIT %d',
                $areas, intdiv(self::LIMIT, 2) + 1
            ));
            if ($tags === []) {
                return '';
            }
            $prefix = $call . ' BULL AREAS';
            if (strlen($prefix) + 1 + strlen(implode(' ', $tags)) <= self::LIMIT) {
                return $prefix . ' ' . implode(' ', $tags);
            }
            foreach ($tags as $tag) {
                if (strlen($prefix . ' ' . $tag . ' MORE') > self::LIMIT) {
                    break;
                }
                $prefix .= ' ' . $tag;
            }
            return $prefix . ' MORE';
        }
        if (isset($query['id'])) {
            $article = self::article($query['id'], true);
            return $article === null ? $call . ' BULL NOT AVAILABLE' : self::formatArticle($call, $article);
        }
        $area = $query['area'];
        $anchorDate = '1970-01-01 00:00:00';
        $before = (int) $query['before'];
        if ($before > 0) {
            $anchor = self::article($before, true);
            if ($anchor === null || ($area !== '' && $anchor->area_tag !== $area)) {
                return $call . ' BULL NOT AVAILABLE';
            }
            $anchorDate = $anchor->sort_date;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live plugin bulletin tables; radio authorization and listings must reflect the latest settings and data.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT b.id,b.subject FROM %i b INNER JOIN %i a ON a.id=b.area_id
             WHERE b.message_type='B' AND a.enabled=1 AND a.js8_enabled=1
             AND (%s='' OR a.area_tag=%s)
             AND (%d=0 OR COALESCE(b.message_date_utc,b.received_at)<%s
                  OR (COALESCE(b.message_date_utc,b.received_at)=%s AND b.id<%d))
             ORDER BY COALESCE(b.message_date_utc,b.received_at) DESC,b.id DESC LIMIT 4",
            CM_FIDO_Packet_Bulletins::bulletins_table(), $areas, $area, $area,
            $before, $anchorDate, $anchorDate, $before
        ));
        if ($rows === []) {
            return $call . ' BULL NONE';
        }
        $prefix = $call . ' BULL ';
        $more = count($rows) > 3 ? ' / MORE' : '';
        $rows = array_slice($rows, 0, 3);
        $budget = self::LIMIT - strlen($prefix . $more) - (count($rows) - 1) * 3;
        $items = [];
        foreach ($rows as $row) {
            $id = $row->id . ' ';
            $items[] = $id . self::clip(self::rfText($row->subject), intdiv($budget, count($rows)) - strlen($id));
        }
        return $prefix . implode(' / ', $items) . $more;
    }

    private static function formatArticle(string $call, object $article): string
    {
        $prefix = $call . ' BULL ' . $article->id . ' ';
        $subject = self::rfText($article->subject);
        $body = self::rfText($article->body);
        $full = rtrim($prefix . $subject . ($subject !== '' && $body !== '' ? ' / ' : '') . $body);
        if (strlen($full) <= self::LIMIT) {
            return $full;
        }
        $link = ' / ' . strtoupper(self::shortUrl((int) $article->id));
        $budget = self::LIMIT - strlen($prefix . $link);
        if ($budget < 11) {
            return rtrim($prefix) . ' UNAVAILABLE';
        }
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $article->body) ?: [] as $line) {
            $line = self::rfText($line);
            if ($line !== '') {
                $lines[] = $line;
                if (count($lines) === 2) {
                    break;
                }
            }
        }
        if ($lines === []) {
            return $prefix . self::clip($subject, $budget) . $link;
        }
        if (count($lines) === 1) {
            return $prefix . self::clip($lines[0], $budget) . $link;
        }
        $budget -= 3;
        $first = self::clip($lines[0], max(intdiv($budget, 2), $budget - strlen($lines[1])));
        return $prefix . $first . ' / ' . self::clip($lines[1], $budget - strlen($first)) . $link;
    }

    private static function rfText(string $value): string
    {
        return trim((string) preg_replace('~[^A-Z0-9.,/?!@#$%&*()+:=<>"_\x27-]+~', ' ', strtoupper(remove_accents($value))));
    }

    private static function clip(string $value, int $limit): string
    {
        return strlen($value) <= $limit ? $value : rtrim(substr($value, 0, max(0, $limit - 3))) . '...';
    }
}
