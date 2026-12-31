<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_BBS_Directory_Web
{
    private const PAGE = 'cm-fido-bbs-directory';
    private const ACTION = 'cm_fido_bbs_directory_decide';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 20);
        add_action('admin_post_' . self::ACTION, [self::class, 'submit']);
    }

    public static function menu(): void
    {
        if (CM_FIDO_BBS_Directory::enabled()) {
            $title = __('World BBS Directory', 'anything-goes-bbs');
            add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, $title, $title, 'manage_options', self::PAGE, [self::class, 'review']);
        }
    }

    private static function adminUrl(): string
    {
        return add_query_arg('page', self::PAGE, admin_url('admin.php'));
    }

    private static function input(array $request, string $name): string
    {
        return is_string($request[$name] ?? null) ? sanitize_text_field(wp_unslash($request[$name])) : '';
    }

    private static function label(array $issue): string
    {
        $edition = (int) $issue['edition'];
        $month = mktime(12, 0, 0, $edition % 100, 1, intdiv($edition, 100));
        return wp_date('F Y', $month) . ' · ' . $issue['bid'];
    }

    private static function nonce(int $source, int $baseline): string
    {
        return self::ACTION . "_{$source}_{$baseline}";
    }

    public static function submit(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot review directory updates.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This integer is part of the action nonce verified before the decision.
        $source = (int) self::input($_POST, 'source_id');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This baseline is part of the same action nonce.
        $baseline = (int) self::input($_POST, 'baseline');
        check_admin_referer(self::nonce($source, $baseline));
        $result = CM_FIDO_BBS_Directory::decide($source, $baseline, self::input($_POST, 'decision'));
        wp_safe_redirect(add_query_arg('directory_result', $result, self::adminUrl()));
        exit;
    }

    public static function review(): void
    {
        if (!current_user_can('manage_options') || !CM_FIDO_BBS_Directory::enabled()) {
            return;
        }
        echo '<div class="wrap"><h1>' . esc_html__('World BBS Directory', 'anything-goes-bbs') . '</h1>';
        if (!CM_FIDO_BBS_Directory::install()) {
            echo '<p>' . esc_html__('The directory database is temporarily unavailable.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        CM_FIDO_BBS_Directory::scan();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result notice matched against fixed values.
        $notice = match (self::input($_GET, 'directory_result')) {
            'approved' => __('Directory update approved and published.', 'anything-goes-bbs'),
            'declined' => __('Directory update declined. The published issue is still available.', 'anything-goes-bbs'),
            'stale' => __('The review changed before your decision was saved. Check the current diff and try again.', 'anything-goes-bbs'),
            'retry', 'invalid' => __('The decision could not be saved. Check the current diff and try again.', 'anything-goes-bbs'),
            default => '',
        };
        if ($notice !== '') {
            echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
        }
        $active = CM_FIDO_BBS_Directory::active();
        echo '<p>' . esc_html($active
            /* translators: %s is the edition and BID. */
            ? sprintf(__('Published issue: %s', 'anything-goes-bbs'), self::label($active))
            : __('No F1OYP issue has been published yet.', 'anything-goes-bbs')) . ' <a href="'
            . esc_url(CM_FIDO_BBS_URL::url('packet/bbs-directory/')) . '">' . esc_html__('View directory', 'anything-goes-bbs') . '</a></p>';
        $pending = CM_FIDO_BBS_Directory::pending($active);
        if (!$pending) {
            echo '<p>' . esc_html__('No F1OYP issues are waiting for review.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select an issue to display from the current pending list.
        $source = (int) self::input($_GET, 'issue');
        $selected = in_array($source, array_map('intval', array_column($pending, 'source_id')), true)
            ? $source : (int) $pending[0]['source_id'];
        if (count($pending) > 1) {
            echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="' . esc_attr(self::PAGE)
                . '"><label>' . esc_html__('Pending issue', 'anything-goes-bbs') . ' <select name="issue">';
            foreach ($pending as $issue) {
                echo '<option value="' . esc_attr($issue['source_id']) . '"' . selected($selected, $issue['source_id'], false) . '>'
                    . esc_html(self::label($issue)) . '</option>';
            }
            echo '</select></label> <button type="submit" class="button">' . esc_html__('Show diff', 'anything-goes-bbs') . '</button></form>';
        }
        $issue = CM_FIDO_BBS_Directory::issue($selected);
        if (!$issue || $issue['state'] !== 'pending') {
            echo '<p>' . esc_html__('Refresh this page to see the current review.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        self::renderDiff($issue, $active);
        echo '</div>';
    }

    public static function renderDiff(array $issue, ?array $active): void
    {
        $baseline = (int) ($active['source_id'] ?? 0);
        $before = CM_FIDO_BBS_Directory::rows($active);
        $diff = CM_FIDO_BBS_Directory::diff($before, CM_FIDO_BBS_Directory::rows($issue));
        echo '<h2>' . esc_html(self::label($issue)) . '</h2><p>'
            . esc_html__('Approve All publishes this issue as the searchable directory. Entries missing from this issue are removed from the directory. Routing rules are managed separately.', 'anything-goes-bbs')
            . '</p><p>'
            /* translators: 1: added entry count, 2: changed entry count, 3: removed entry count. */
            . esc_html(sprintf(__('%1$d added, %2$d changed, %3$d no longer listed', 'anything-goes-bbs'),
                count($diff['added']), count($diff['changed']), count($diff['removed']))) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="source_id" value="' . esc_attr($issue['source_id']) . '">'
            . '<input type="hidden" name="baseline" value="' . esc_attr((string) $baseline) . '">';
        wp_nonce_field(self::nonce((int) $issue['source_id'], $baseline));
        echo '<p><button type="submit" name="decision" value="approved" class="button button-primary">'
            . esc_html__('Approve All', 'anything-goes-bbs') . '</button> '
            . '<button type="submit" name="decision" value="declined" class="button">'
            . esc_html__('Decline', 'anything-goes-bbs') . '</button></p></form>';
        self::diffTable($diff, $before);
    }

    private static function diffTable(array $diff, array $before): void
    {
        $labels = [
            'added' => __('Added', 'anything-goes-bbs'),
            'changed' => __('Changed', 'anything-goes-bbs'),
            'removed' => __('No longer listed', 'anything-goes-bbs'),
        ];
        if (!array_filter($diff)) {
            echo '<p>' . esc_html__('There are no entry changes in this issue.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Change', 'anything-goes-bbs')
            . '</th><th scope="col">' . esc_html__('Station', 'anything-goes-bbs')
            . '</th><th scope="col">' . esc_html__('Published', 'anything-goes-bbs')
            . '</th><th scope="col">' . esc_html__('New issue', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
        foreach ($diff as $change => $rows) {
            foreach ($rows as $key => $lines) {
                [$country, $call] = explode('|', $key, 2);
                echo '<tr><td>' . esc_html($labels[$change]) . '</td><th scope="row">' . esc_html($call . ' · ' . $country)
                    . '</th><td>' . wp_kses_post(self::details($before[$key] ?? [])) . '</td><td>'
                    . wp_kses_post(self::details($change === 'removed' ? [] : $lines)) . '</td></tr>';
            }
        }
        echo '</tbody></table>';
    }

    private static function details(array $lines): string
    {
        return $lines ? implode('<br>', array_map('esc_html', $lines)) : '&mdash;';
    }

    private static function directoryCell(array $entries, string $field): string
    {
        $values = array_filter(array_column($entries, $field), static fn(string $value): bool => $value !== '');
        if (count($entries) <= 1 || !$values) {
            return esc_html($values[0] ?? '');
        }
        $html = '<ol>';
        foreach ($values as $index => $value) {
            $html .= '<li value="' . esc_attr((string) ($index + 1)) . '">' . esc_html($value) . '</li>';
        }
        return $html . '</ol>';
    }

    private static function directoryTable(array $rows): void
    {
        $columns = [
            'route' => __('BBS route', 'anything-goes-bbs'),
            'host' => __('Hostname or IP', 'anything-goes-bbs'),
            'port' => __('Port', 'anything-goes-bbs'),
            'software' => __('Software', 'anything-goes-bbs'),
            'city' => __('City', 'anything-goes-bbs'),
        ];
        $stations = [];
        $has_alternates = false;
        foreach ($rows as $key => $lines) {
            [$country, $call] = explode('|', $key, 2);
            $entries = CM_FIDO_BBS_Directory::accessEntries($call, $lines);
            $stations[] = [$country, $call, $entries];
            $has_alternates = $has_alternates || count($entries) > 1;
        }

        if ($has_alternates) {
            echo '<p>' . esc_html__('Matching numbers identify alternate access entries within a row.', 'anything-goes-bbs') . '</p>';
        }
        echo '<p class="cm-fido-bbs-directory-scroll">' . esc_html__('Scroll horizontally to see all columns.', 'anything-goes-bbs') . '</p>';
        echo '<div class="cm-fido-packet-route-table-wrap" role="region" tabindex="0" aria-labelledby="cm-fido-bbs-directory-title">'
            . '<table class="cm-fido-packet-route-table" aria-labelledby="cm-fido-bbs-directory-title"><thead><tr>';
        foreach ([__('Callsign', 'anything-goes-bbs'), __('Country', 'anything-goes-bbs'), ...array_values($columns)] as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($stations as [$country, $call, $entries]) {
            echo '<tr><th scope="row">' . esc_html($call) . '</th><td>' . esc_html($country) . '</td>';
            foreach (array_keys($columns) as $field) {
                echo '<td>' . wp_kses_post(self::directoryCell($entries, $field)) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function directory(): void
    {
        $url = CM_FIDO_BBS_URL::url('packet/bbs-directory/');
        echo '<main class="cm-fido-packet-home cm-fido-bbs-directory"><header class="cm-fido-packet-route-heading"><a class="cm-fido-packet-back" href="'
            . esc_url(CM_FIDO_Menu_Standard::url('utilities')) . '">' . esc_html__('Utilities', 'anything-goes-bbs')
            . '</a><h1 id="cm-fido-bbs-directory-title">' . esc_html__('World BBS Directory', 'anything-goes-bbs') . '</h1>';
        CM_FIDO_BBS_Directory::seedIfNeeded();
        $issue = CM_FIDO_BBS_Directory::install() ? CM_FIDO_BBS_Directory::active() : null;
        if (!$issue) {
            echo '<p>' . esc_html__('No F1OYP issue is available to browse yet.', 'anything-goes-bbs') . '</p></header></main>';
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only directory search.
        $query = self::input($_GET, 'bbs_search');
        echo '<p>' . esc_html(self::label($issue)) . '</p><p>'
            . esc_html__('F1OYP publishes these station details for reference. Verify access details with the station operator.', 'anything-goes-bbs')
            . '</p></header><form class="cm-fido-bbs-directory-search" method="get" action="' . esc_url($url)
            . '"><label for="cm-fido-bbs-directory-search">' . esc_html__('Search by callsign, country or listing details', 'anything-goes-bbs')
            . '</label><div class="cm-fido-bbs-directory-search-controls">'
            . '<input id="cm-fido-bbs-directory-search" type="search" name="bbs_search" value="' . esc_attr($query)
            . '"><button class="cm-fido-packet-node-sort-button" type="submit">'
            . esc_html__('Search', 'anything-goes-bbs') . '</button></div></form>';
        $rows = CM_FIDO_BBS_Directory::search($issue, $query, true);
        $per_page = 50;
        $last = (int) ceil(count($rows) / $per_page);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging bounded by the result count.
        $page = min(max(1, (int) self::input($_GET, 'directory_page')), max(1, $last));
        if (!$rows) {
            echo '<p>' . esc_html__('No directory entries match that search.', 'anything-goes-bbs') . '</p>';
        } else {
            self::directoryTable(array_slice($rows, ($page - 1) * $per_page, $per_page, true));
        }
        if ($last > 1) {
            echo '<nav class="cm-fido-packet-node-sort" aria-label="' . esc_attr__('Directory pages', 'anything-goes-bbs') . '">';
            if ($page > 1) {
                self::pageLink($url, $query, $page - 1, __('Previous', 'anything-goes-bbs'));
            }
            /* translators: 1: current page number, 2: last page number. */
            echo '<span>' . esc_html(sprintf(__('Page %1$d of %2$d', 'anything-goes-bbs'), $page, $last)) . '</span>';
            if ($page < $last) {
                self::pageLink($url, $query, $page + 1, __('Next', 'anything-goes-bbs'));
            }
            echo '</nav>';
        }
        echo '</main>';
    }

    private static function pageLink(string $url, string $query, int $page, string $label): void
    {
        echo '<a class="cm-fido-packet-node-sort-button" href="' . esc_url(add_query_arg(['bbs_search' => rawurlencode($query), 'directory_page' => $page], $url))
            . '">' . esc_html($label) . '</a>';
    }
}
