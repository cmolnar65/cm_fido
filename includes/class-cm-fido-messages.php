<?php
/**
 * Private FTN netmail storage, import, and user-facing inbox.
 *
 * @package CM_Fido
 */

defined('ABSPATH') || exit;

final class CM_FIDO_Messages
{
    private const DB_VERSION = '1';
    private const DB_VERSION_OPTION = 'cm_fido_messages_db_version';
    private const ROUTE_VERSION_OPTION = 'cm_fido_messages_route_version';
    private const MAX_BODY_BYTES = 1048576;

    public static function init(): void
    {
        add_action('init', [self::class, 'register_routes']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_assets'], 100);
        add_action('template_redirect', [self::class, 'dispatch_route']);
        add_action('init', [self::class, 'maybe_install'], 0);
    }

    public static function activate(): void
    {
        self::install_table();
        self::register_routes();
        flush_rewrite_rules(false);
        update_option(self::ROUTE_VERSION_OPTION, '1', false);
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules(false);
    }

    public static function maybe_install(): void
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::install_table();
        }
        if (get_option(self::ROUTE_VERSION_OPTION) !== '1') {
            self::register_routes();
            flush_rewrite_rules(false);
            update_option(self::ROUTE_VERSION_OPTION, '1', false);
        }
    }

    private static function table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_netmail';
    }

    private static function install_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $table = self::table_name();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            recipient_user_id bigint(20) unsigned NULL,
            recipient_status varchar(24) NOT NULL DEFAULT 'unmatched',
            to_name varchar(36) NOT NULL DEFAULT '',
            from_name varchar(36) NOT NULL DEFAULT '',
            subject varchar(72) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            msgid varchar(255) NOT NULL DEFAULT '',
            dedupe_key char(64) NOT NULL,
            packet_sha256 char(64) NOT NULL,
            packet_source varchar(40) NOT NULL DEFAULT '',
            packet_destination varchar(40) NOT NULL DEFAULT '',
            origin_address varchar(40) NOT NULL DEFAULT '',
            destination_address varchar(40) NOT NULL DEFAULT '',
            ftn_date varchar(20) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            is_private tinyint(1) unsigned NOT NULL DEFAULT 1,
            is_unverified tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY recipient_received (recipient_user_id, received_at),
            KEY received_at (received_at),
            KEY packet_sha256 (packet_sha256)
        ) {$collate};";
        dbDelta($sql);
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }

    public static function register_routes(): void
    {
        add_rewrite_rule('^cm-fido/netmail/?$', 'index.php?cm_fido_route=netmail', 'top');
        add_rewrite_rule('^cm-fido/netmail/([0-9]+)/?$', 'index.php?cm_fido_route=netmail-message&cm_fido_message_id=$matches[1]', 'top');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = 'cm_fido_route';
        $vars[] = 'cm_fido_message_id';
        return $vars;
    }

    /** Load netmail styles only on the plugin's front-end routes. */
    public static function enqueue_assets(): void
    {
        if (!in_array((string) get_query_var('cm_fido_route'), ['netmail', 'netmail-message'], true)) {
            return;
        }
        $style_path = CM_FIDO_DIR . 'assets/cm-fido-netmail.css';
        $style_version = is_file($style_path) ? (string) filemtime($style_path) : CM_FIDO_VERSION;
        wp_enqueue_style(
            'cm-fido-netmail',
            CM_FIDO_URL . 'assets/cm-fido-netmail.css',
            [],
            $style_version
        );
    }

    /** Import only validated, private netmail. Echo messages intentionally remain staged. */
    public static function import_packet(string $path, array $inspection, bool $authenticated): array
    {
        $allowed = $authenticated ? ['validated_pending_toss'] : ['quarantined_unverified'];
        if (!in_array((string) ($inspection['status'] ?? ''), $allowed, true)) {
            return ['status' => 'not_eligible', 'imported' => 0, 'reason' => 'Packet validation did not permit netmail import.'];
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) < 60) {
            return ['status' => 'error', 'imported' => 0, 'reason' => 'Could not read the validated packet.'];
        }
        $packet_hash = hash('sha256', $bytes);
        $packet_source = (string) ($inspection['packet_source'] ?? '');
        $packet_destination = (string) ($inspection['packet_destination'] ?? '');
        $position = 58;
        $message_index = 0;
        $counts = ['imported' => 0, 'duplicates' => 0, 'skipped_echo' => 0, 'skipped_unverified' => 0, 'unmatched' => 0];
        global $wpdb;
        $table = self::table_name();
        $wpdb->query('START TRANSACTION');
        try {
            $length = strlen($bytes);
            while ($position + 2 <= $length) {
                $type = self::u16le($bytes, $position);
                if ($type === 0) {
                    break;
                }
                if ($type !== 2 || $position + 178 > $length) {
                    throw new RuntimeException('Invalid packed message header during netmail import.');
                }
                $header = substr($bytes, $position, 178);
                $body_start = $position + 178;
                $body_end = strpos($bytes, "\0", $body_start);
                if ($body_end === false || $body_end - $body_start > self::MAX_BODY_BYTES) {
                    throw new RuntimeException('Invalid packed message body during netmail import.');
                }
                $raw_body = substr($bytes, $body_start, $body_end - $body_start);
                $attrs = self::u16le($header, 10);
                $to = self::fixed_string($header, 34, 36);
                $from = self::fixed_string($header, 70, 36);
                $subject = self::fixed_string($header, 106, 72);
                $message_index++;
                $position = $body_end + 1;

                $parsed = self::parse_body($raw_body);
                if ($parsed['is_echo']) {
                    $counts['skipped_echo']++;
                    continue;
                }
                $is_private = (bool) ($attrs & 0x0001);
                if (!$is_private) {
                    continue;
                }

                $to = self::clean_field(self::decode_text($to, $parsed['charset']), 36);
                $from = self::clean_field(self::decode_text($from, $parsed['charset']), 36);
                $subject = self::clean_field(self::decode_text($subject, $parsed['charset']), 72);
                $route = self::resolve_recipient($to);
                if (!$authenticated && strcasecmp(trim($to), 'Sysop') !== 0) {
                    $counts['skipped_unverified']++;
                    continue;
                }
                if ($route['status'] === 'unmatched' || $route['status'] === 'ambiguous') {
                    $counts['unmatched']++;
                }

                $msgid = self::clean_field($parsed['msgid'], 255);
                $dedupe_key = $msgid !== ''
                    ? hash('sha256', 'msgid:' . strtolower(trim($msgid)))
                    : hash('sha256', 'packet:' . $packet_hash . ':' . $message_index);
                $source_parts = self::address_parts($packet_source);
                $destination_parts = self::address_parts($packet_destination);
                $origin = self::message_address($parsed['intl_from'], $source_parts[0], self::u16le($header, 6), self::u16le($header, 2), $parsed['fmpt']);
                $destination = self::message_address($parsed['intl_to'], $destination_parts[0], self::u16le($header, 8), self::u16le($header, 4), $parsed['topt']);
                $record = [
                    'recipient_user_id' => $route['user_id'],
                    'recipient_status' => $route['status'],
                    'to_name' => $to,
                    'from_name' => $from,
                    'subject' => $subject,
                    'body' => self::decode_body($parsed['body'], $parsed['charset']),
                    'msgid' => $msgid,
                    'dedupe_key' => $dedupe_key,
                    'packet_sha256' => $packet_hash,
                    'packet_source' => $packet_source,
                    'packet_destination' => $packet_destination,
                    'origin_address' => $origin,
                    'destination_address' => $destination,
                    'ftn_date' => self::clean_field(self::fixed_string($header, 14, 20), 20),
                    'received_at' => current_time('mysql', true),
                    'is_private' => 1,
                    'is_unverified' => $authenticated ? 0 : 1,
                ];
                $formats = ['%d','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%d','%d'];
                $inserted = $wpdb->insert($table, $record, $formats);
                if ($inserted === false) {
                    if (stripos((string) $wpdb->last_error, 'duplicate') !== false) {
                        $counts['duplicates']++;
                        continue;
                    }
                    throw new RuntimeException('Database could not store a netmail message.');
                }
                $counts['imported']++;
            }
            $wpdb->query('COMMIT');
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return ['status' => 'error', 'imported' => 0, 'reason' => 'Netmail import transaction failed; the staged packet was retained.'];
        }
        $counts['status'] = 'complete';
        return $counts;
    }

    private static function u16le(string $bytes, int $offset): int
    {
        $value = unpack('vvalue', substr($bytes, $offset, 2));
        return (int) ($value['value'] ?? 0);
    }

    private static function fixed_string(string $bytes, int $offset, int $length): string
    {
        $value = substr($bytes, $offset, $length);
        $nul = strpos($value, "\0");
        return trim($nul === false ? $value : substr($value, 0, $nul));
    }

    private static function parse_body(string $body): array
    {
        $lines = preg_split('/\r/', $body) ?: [];
        $visible = [];
        $meta = ['msgid' => '', 'intl_to' => '', 'intl_from' => '', 'fmpt' => 0, 'topt' => 0, 'charset' => '', 'is_echo' => false];
        foreach ($lines as $line) {
            if (stripos($line, 'AREA:') === 0 || stripos($line, "\x01AREA:") === 0) {
                $meta['is_echo'] = true;
                continue;
            }
            if (isset($line[0]) && $line[0] === "\x01") {
                $kludge = trim(substr($line, 1));
                if (preg_match('/^MSGID:\s*(.+)$/i', $kludge, $m)) { $meta['msgid'] = trim($m[1]); }
                elseif (preg_match('/^INTL\s+(\S+)\s+(\S+)/i', $kludge, $m)) { $meta['intl_to'] = $m[1]; $meta['intl_from'] = $m[2]; }
                elseif (preg_match('/^FMPT\s+(\d+)/i', $kludge, $m)) { $meta['fmpt'] = (int) $m[1]; }
                elseif (preg_match('/^TOPT\s+(\d+)/i', $kludge, $m)) { $meta['topt'] = (int) $m[1]; }
                elseif (preg_match('/^CHRS:\s*([^\s]+)/i', $kludge, $m)) { $meta['charset'] = $m[1]; }
                continue;
            }
            $visible[] = $line;
        }
        $meta['body'] = implode("\n", $visible);
        return $meta;
    }

    private static function decode_body(string $body, string $charset): string
    {
        $charset = strtoupper($charset);
        $aliases = ['IBMPC' => 'CP437', 'CP437' => 'CP437', 'IBMPC850' => 'CP850', 'CP850' => 'CP850', 'CP866' => 'CP866', 'LATIN-1' => 'ISO-8859-1', 'ISO-8859-1' => 'ISO-8859-1', 'UTF-8' => 'UTF-8', 'UTF8' => 'UTF-8', 'WINDOWS-1252' => 'Windows-1252'];
        $source = $aliases[$charset] ?? ($charset === '' ? 'CP437' : '');
        if ($source !== '' && strtoupper($source) !== 'UTF-8' && function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//TRANSLIT', $body);
            if (is_string($converted)) { $body = $converted; }
        }
        if (function_exists('wp_check_invalid_utf8')) {
            $body = wp_check_invalid_utf8($body, true);
        }
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body) ?? '';
    }

    private static function decode_text(string $text, string $charset): string
    {
        $charset = strtoupper($charset);
        $aliases = ['IBMPC' => 'CP437', 'CP437' => 'CP437', 'IBMPC850' => 'CP850', 'CP850' => 'CP850', 'CP866' => 'CP866', 'LATIN-1' => 'ISO-8859-1', 'ISO-8859-1' => 'ISO-8859-1', 'UTF-8' => 'UTF-8', 'UTF8' => 'UTF-8', 'WINDOWS-1252' => 'Windows-1252'];
        $source = $aliases[$charset] ?? ($charset === '' ? 'CP437' : '');
        if ($source !== '' && strtoupper($source) !== 'UTF-8' && function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//TRANSLIT', $text);
            if (is_string($converted)) { return $converted; }
        }
        return function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8($text, true) : $text;
    }

    private static function clean_field(string $value, int $limit): string
    {
        $value = wp_strip_all_tags($value, true);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if (function_exists('mb_substr')) { return mb_substr($value, 0, $limit, 'UTF-8'); }
        return substr($value, 0, $limit);
    }

    private static function normalize_name(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /** Resolve login before display name; non-unique names stay admin-only. */
    private static function resolve_recipient(string $name): array
    {
        $needle = self::normalize_name($name);
        if ($needle === '') { return ['status' => 'unmatched', 'user_id' => null]; }
        $mappings = get_option(CM_FIDO_Settings::MAPPINGS_OPTION_NAME, []);
        if (is_array($mappings)) {
            foreach ($mappings as $mapping) {
                if (!is_array($mapping) || self::normalize_name((string) ($mapping['ftn_name'] ?? '')) !== $needle) {
                    continue;
                }
                $mapped_user = get_userdata((int) ($mapping['user_id'] ?? 0));
                if ($mapped_user && $needle === self::normalize_name('Sysop') && !user_can($mapped_user, 'manage_options')) {
                    return ['status' => 'sysop', 'user_id' => null];
                }
                return $mapped_user
                    ? ['status' => 'user', 'user_id' => (int) $mapped_user->ID]
                    : ['status' => 'unmatched', 'user_id' => null];
            }
        }
        if (strcasecmp(trim($name), 'Sysop') === 0) { return ['status' => 'sysop', 'user_id' => null]; }
        $users = get_users(['fields' => ['ID', 'user_login', 'display_name'], 'number' => 0]);
        foreach ($users as $user) {
            if (self::normalize_name((string) $user->user_login) === $needle) {
                return ['status' => 'user', 'user_id' => (int) $user->ID];
            }
        }
        $matches = [];
        foreach ($users as $user) {
            if (self::normalize_name((string) $user->display_name) === $needle) { $matches[(int) $user->ID] = true; }
        }
        if (count($matches) === 1) { return ['status' => 'user', 'user_id' => (int) array_key_first($matches)]; }
        return ['status' => count($matches) > 1 ? 'ambiguous' : 'unmatched', 'user_id' => null];
    }

    private static function address_parts(string $address): array
    {
        if (preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?$/', trim($address), $m)) {
            return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) ? (int) $m[4] : 0];
        }
        return [0, 0, 0, 0];
    }

    private static function message_address(string $intl, int $zone, int $net, int $node, int $point): string
    {
        if (preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?$/', trim($intl), $m)) {
            $intl_point = isset($m[4]) ? (int) $m[4] : $point;
            return $m[1] . ':' . $m[2] . '/' . $m[3] . ($intl_point > 0 ? '.' . $intl_point : '');
        }
        if ($zone < 1 || $net < 0 || $node < 0) { return ''; }
        return $zone . ':' . $net . '/' . $node . ($point > 0 ? '.' . $point : '');
    }

    public static function dispatch_route(): void
    {
        $route = (string) get_query_var('cm_fido_route');
        if (!in_array($route, ['netmail', 'netmail-message'], true)) { return; }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $message = null;
        if ($route === 'netmail-message') {
            $message = self::find_message((int) get_query_var('cm_fido_message_id'));
            status_header($message ? 200 : 404);
        } else {
            status_header(200);
        }
        nocache_headers();
        get_header();
        echo '<div class="cm-fido-netmail">';
        if ($route === 'netmail') { self::render_inbox(); } else { self::render_message($message); }
        echo '</div>';
        get_footer();
        exit;
    }

    private static function render_inbox(): void
    {
        global $wpdb;
        $admin = current_user_can('manage_options');
        $table = self::table_name();
        $page = max(1, (int) ($_GET['cm_fido_page'] ?? 1));
        $per_page = 50;
        $where = $admin ? '1=1' : $wpdb->prepare('recipient_user_id = %d', get_current_user_id());
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,to_name,from_name,subject,received_at,is_unverified,recipient_status FROM {$table} WHERE {$where} ORDER BY received_at DESC,id DESC LIMIT %d OFFSET %d", $per_page, ($page - 1) * $per_page));
        echo '<header class="cm-fido-mail-heading"><h1>' . esc_html__('Netmail inbox', 'cm-fido') . '</h1>';
        if ($admin) { echo '<p class="cm-fido-mail-admin-note">' . esc_html__('Administrator view: all delivered, unmatched, and unverified Sysop netmail.', 'cm-fido') . '</p>'; }
        echo '</header>';
        if (!$rows) {
            echo '<div class="cm-fido-mail-empty">' . esc_html__('No netmail messages are available.', 'cm-fido') . '</div>';
            return;
        }
        echo '<ul class="cm-fido-message-list">';
        foreach ($rows as $row) {
            $url = home_url('/cm-fido/netmail/' . (int) $row->id . '/');
            $received = get_date_from_gmt($row->received_at, get_option('date_format') . ' ' . get_option('time_format'));
            echo '<li class="cm-fido-message-row">';
            echo '<div class="cm-fido-message-sender"><span class="cm-fido-field-label">' . esc_html__('From', 'cm-fido') . '</span><span class="cm-fido-message-sender-name">' . esc_html($row->from_name !== '' ? $row->from_name : __('Unknown sender', 'cm-fido')) . '</span></div>';
            echo '<div class="cm-fido-message-summary"><span class="cm-fido-field-label">' . esc_html__('Subject', 'cm-fido') . '</span><a class="cm-fido-message-subject" href="' . esc_url($url) . '">' . esc_html($row->subject !== '' ? $row->subject : __('(no subject)', 'cm-fido')) . '</a>';
            if ($admin && in_array($row->recipient_status, ['unmatched', 'ambiguous'], true)) { echo '<span class="cm-fido-mail-badge cm-fido-mail-badge-neutral">' . esc_html(sprintf(__('To: %1$s · %2$s', 'cm-fido'), $row->to_name, $row->recipient_status)) . '</span>'; }
            if ($row->is_unverified) { echo '<span class="cm-fido-mail-badge cm-fido-mail-badge-warning">' . esc_html__('Unverified', 'cm-fido') . '</span>'; }
            echo '</div>';
            echo '<time class="cm-fido-message-date" datetime="' . esc_attr(gmdate('c', strtotime($row->received_at . ' UTC'))) . '"><span class="cm-fido-field-label">' . esc_html__('Received', 'cm-fido') . '</span><span>' . esc_html($received) . '</span></time>';
            echo '</li>';
        }
        echo '</ul>';
        if ($page > 1 || count($rows) === $per_page) {
            echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('Netmail pages', 'cm-fido') . '">';
            if ($page > 1) {
                $previous = add_query_arg('cm_fido_page', $page - 1, home_url('/cm-fido/netmail/'));
                echo '<a class="cm-fido-mail-button" href="' . esc_url($previous) . '">' . esc_html__('Newer messages', 'cm-fido') . '</a>';
            }
            if (count($rows) === $per_page) {
                $next = add_query_arg('cm_fido_page', $page + 1, home_url('/cm-fido/netmail/'));
                echo '<a class="cm-fido-mail-button" href="' . esc_url($next) . '">' . esc_html__('Older messages', 'cm-fido') . '</a>';
            }
            echo '</nav>';
        }
    }

    private static function find_message(int $id)
    {
        if ($id < 1) { return null; }
        global $wpdb;
        $table = self::table_name();
        $admin = current_user_can('manage_options');
        if ($admin) {
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d", $id));
        }
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND recipient_user_id=%d", $id, get_current_user_id()));
    }

    private static function render_message($message): void
    {
        if (!$message) { self::not_found(); return; }
        $admin = current_user_can('manage_options');
        $received = get_date_from_gmt($message->received_at, get_option('date_format') . ' ' . get_option('time_format'));
        echo '<a class="cm-fido-mail-back" href="' . esc_url(home_url('/cm-fido/netmail/')) . '"><span aria-hidden="true">←</span> ' . esc_html__('Back to inbox', 'cm-fido') . '</a>';
        echo '<article class="cm-fido-message-card">';
        echo '<header class="cm-fido-message-header"><div><p class="cm-fido-message-eyebrow">' . esc_html__('Private netmail', 'cm-fido') . '</p><h1>' . esc_html($message->subject !== '' ? $message->subject : __('(no subject)', 'cm-fido')) . '</h1></div>';
        if ($message->is_unverified) { echo '<span class="cm-fido-mail-badge cm-fido-mail-badge-warning">' . esc_html__('Unverified source', 'cm-fido') . '</span>'; }
        echo '</header>';
        echo '<dl class="cm-fido-message-meta">';
        echo '<div><dt>' . esc_html__('From', 'cm-fido') . '</dt><dd>' . esc_html($message->from_name !== '' ? $message->from_name : __('Unknown sender', 'cm-fido')) . '</dd>';
        if ($message->origin_address !== '') { echo '<dd class="cm-fido-message-address">' . esc_html($message->origin_address) . '</dd>'; }
        echo '</div><div><dt>' . esc_html__('To', 'cm-fido') . '</dt><dd>' . esc_html($message->to_name) . '</dd>';
        if ($message->destination_address !== '') { echo '<dd class="cm-fido-message-address">' . esc_html($message->destination_address) . '</dd>'; }
        echo '</div><div><dt>' . esc_html__('Received', 'cm-fido') . '</dt><dd>' . esc_html($received) . '</dd></div>';
        if ($admin) { echo '<div><dt>' . esc_html__('Delivery', 'cm-fido') . '</dt><dd>' . esc_html($message->recipient_status) . '</dd></div>'; }
        echo '</dl>';
        if ($message->is_unverified) { echo '<p class="cm-fido-message-warning">' . esc_html__('The sender session was not authenticated. Review this message before acting on it.', 'cm-fido') . '</p>'; }
        echo '<div class="cm-fido-message-body">' . esc_html($message->body) . '</div>';
        echo '</article>';
    }

    private static function not_found(): void
    {
        status_header(404);
        echo '<div class="cm-fido-mail-empty"><h1>' . esc_html__('Netmail message not found', 'cm-fido') . '</h1><a href="' . esc_url(home_url('/cm-fido/netmail/')) . '">' . esc_html__('Return to inbox', 'cm-fido') . '</a></div>';
    }
}
