<?php

defined('ABSPATH') || exit;

/** Online unread area scan for the authenticated caller. */
final class CM_FIDO_New_Mail
{
    public static function url(?bool $all = null): string
    {
        return add_query_arg('new_mail', $all === null ? 'default' : ($all ? 'all' : 'subscribed'), CM_FIDO_BBS_URL::url());
    }

    /** Return only areas with unread messages, keyed by stable conference number. */
    public static function scan(int $user, int $packet, bool $all): ?array
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        $scan = $caller ? CM_FIDO_QWK_State::scan($user, $packet) : null;
        if ($scan === null) {
            return null;
        }
        global $wpdb;
        $reader = CM_FIDO_Packet_Bulletins::reader_id($caller['user_id'], $caller['packet_id']);
        $areas = $scan[$all ? 'available' : 'subscriptions'];
        $result = [];
        foreach (['packet', 'echo'] as $network) {
            $selected = [];
            foreach ($areas as $number => $area) {
                if ($area->network === $network) {
                    $selected[(int) $area->area_id] = (int) $number;
                }
            }
            foreach (array_chunk(array_keys($selected), 500) as $ids) {
                $slots = implode(',', array_fill(0, count($ids), '%d'));
                if ($network === 'packet') {
                    $sql = "SELECT m.area_id,COUNT(*) AS unread,MAX(m.message_number) AS latest
                        FROM %i m LEFT JOIN %i r ON r.bulletin_id=m.id AND r.user_id=%d
                        WHERE m.message_type='B' AND r.bulletin_id IS NULL AND m.area_id IN ($slots) GROUP BY m.area_id";
                    $tables = [CM_FIDO_Packet_Bulletins::bulletins_table(), CM_FIDO_Packet_Bulletins::bulletin_reads_table()];
                } else {
                    $sql = "SELECT m.area_id,COUNT(*) AS unread,MAX(m.message_number) AS latest
                        FROM %i m LEFT JOIN %i r ON r.area_id=m.area_id AND r.thread_root_number=m.thread_root_number AND r.user_id=%d
                        LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
                        WHERE m.status='published' AND seen.message_number IS NULL AND m.message_number>COALESCE(r.last_read_message_number,0)
                        AND m.area_id IN ($slots) GROUP BY m.area_id";
                    $tables = [CM_FIDO_Echomail::messages_table(), CM_FIDO_Echomail::thread_state_table(), $reader, CM_FIDO_Echomail::individual_reads_table()];
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- These two fixed templates interpolate only generated %d placeholders. All values and identifiers are prepared.
                $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($tables, [$reader], $ids)));
                if ($wpdb->last_error !== '') {
                    return null;
                }
                foreach ((array) $rows as $row) {
                    $number = $selected[(int) $row->area_id];
                    $result[$number] = (object) [
                        'network' => $network, 'area_id' => (int) $row->area_id, 'area_tag' => $areas[$number]->area_tag,
                        'display_name' => $areas[$number]->display_name, 'unread' => (int) $row->unread, 'latest' => (int) $row->latest,
                    ];
                }
            }
        }
        ksort($result);
        return $result;
    }

    /** Catch up through the last unread number observed in each area at confirmation. */
    public static function catch_up(int $user, int $packet, bool $all): bool
    {
        $caller = CM_FIDO_QWK_State::caller($user, $packet);
        $areas = $caller ? self::scan($user, $packet, $all) : null;
        if ($areas === null) {
            return false;
        }
        if (!$areas) {
            return true;
        }
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return false;
        }
        $reader = CM_FIDO_Packet_Bulletins::reader_id($caller['user_id'], $caller['packet_id']);
        $now = current_time('mysql', true);
        $committed = false;
        try {
            foreach ($areas as $area) {
                $saved = $area->network === 'packet'
                    ? CM_FIDO_Packet_Bulletins::mark_area_read_through($reader, $area->area_id, $area->latest)
                    : CM_FIDO_Echomail::save_area_read_state($reader, $area->area_id, $area->latest, $now, false);
                if (!$saved) {
                    return false;
                }
            }
            $committed = $wpdb->query('COMMIT') !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            return $committed;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control must run on the active database connection.
            }
        }
    }

    public static function web(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a read-only view; catch-up verifies a scope-specific nonce.
        $scope = isset($_GET['new_mail']) && is_string($_GET['new_mail']) ? sanitize_text_field(wp_unslash($_GET['new_mail'])) : '';
        $user = get_current_user_id();
        $prefs = CM_FIDO_Caller_Settings::preferences($user);
        $all = $scope === 'all' || ($scope === 'default' && ($prefs['newmail'] ?? '') === 'all');
        nocache_headers();
        if (isset($_SERVER['REQUEST_METHOD']) && 'POST' === sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) {
            check_admin_referer('cm_fido_new_mail_' . (int) $all);
            $saved = self::catch_up($user, 0, $all);
            wp_safe_redirect(add_query_arg('catch_up', $saved ? 'done' : 'error', self::url($all)), 303);
            exit;
        }
        $areas = self::scan($user, 0, $all);
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail"><header class="cm-fido-mail-heading">'
            . '<a class="cm-fido-mail-back" href="' . esc_url(CM_FIDO_Menu_Standard::url('messaging')) . '">' . esc_html__('Messaging', 'anything-goes-bbs')
            . '</a><h1>' . esc_html__('New Mail', 'anything-goes-bbs') . '</h1></header>';
        echo '<nav aria-label="' . esc_attr__('New Mail scope', 'anything-goes-bbs') . '">';
        foreach ([__('Subscribed areas', 'anything-goes-bbs'), __('All readable areas', 'anything-goes-bbs')] as $scope => $label) {
            $active = $scope === (int) $all;
            echo '<a class="cm-fido-mail-button' . ($active ? ' cm-fido-mail-primary' : '') . '" href="' . esc_url(self::url((bool) $scope)) . '"'
                . ($active ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only displays feedback after the verified POST.
        $status = isset($_GET['catch_up']) && is_string($_GET['catch_up']) ? sanitize_text_field(wp_unslash($_GET['catch_up'])) : '';
        if ($status === 'done' || $status === 'error') {
            echo '<p role="status">' . esc_html($status === 'done' ? __('Marked the remaining messages as read.', 'anything-goes-bbs')
                : __('Could not mark the messages as read. Please try again.', 'anything-goes-bbs')) . '</p>';
        }
        if ($areas === null) {
            echo '<p>' . esc_html__('The New Mail scan is unavailable.', 'anything-goes-bbs') . '</p>';
        } elseif (!$areas) {
            echo '<p>' . esc_html__('No unread messages in this view.', 'anything-goes-bbs') . '</p>';
        } else {
            self::render_areas($areas, $all);
        }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function render_areas(array $areas, bool $all): void
    {
        foreach (['packet' => __('Packet bulletins', 'anything-goes-bbs'), 'echo' => __('Echomail', 'anything-goes-bbs')] as $network => $label) {
            $group = array_filter($areas, static fn(object $area): bool => $area->network === $network);
            if (!$group) {
                continue;
            }
            echo '<h2>' . esc_html($label) . '</h2>';
            $columns = [__('Area', 'anything-goes-bbs'), __('Unread', 'anything-goes-bbs')];
            CM_FIDO_Page_Layout::open_list($label, 'new-mail-areas', $columns);
            foreach ($group as $area) {
                $path = $network === 'packet' ? 'packet/bulletins/' : 'echomail/';
                $url = CM_FIDO_BBS_URL::url($path . rawurlencode($area->area_tag) . '/');
                $url = wp_nonce_url(add_query_arg('cm_fido_messages', 'unread', $url), 'cm_fido_message_filter');
                CM_FIDO_Page_Layout::list_row($columns, [
                    static fn() => CM_FIDO_Page_Layout::area_cell($url, $area->area_tag, (string) $area->display_name),
                    static fn() => CM_FIDO_Page_Layout::unread_count((int) $area->unread),
                ], true);
            }
            CM_FIDO_Page_Layout::close_list();
        }
        echo '<details><summary class="cm-fido-mail-button">' . esc_html__('Catch up / Mark all read', 'anything-goes-bbs') . '</summary>';
        echo '<form method="post" action="' . esc_url(self::url($all)) . '"><p>'
            . esc_html($all ? __('Mark all remaining unread messages in all readable public areas as read?', 'anything-goes-bbs')
                : __('Mark all remaining unread messages in your subscribed public areas as read?', 'anything-goes-bbs')) . '</p>';
        wp_nonce_field('cm_fido_new_mail_' . (int) $all);
        echo '<button class="cm-fido-mail-button" type="submit">' . esc_html__('Confirm mark all read', 'anything-goes-bbs') . '</button></form></details>';
    }
}
