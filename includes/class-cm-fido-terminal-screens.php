<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-menu-trees.php';

/** Shared defaults and sysop overrides for terminal menu screens. */
final class CM_FIDO_Terminal_Screens
{
    public const OPTION = 'cm_fido_terminal_screens';
    private static ?array $workerSettings = null;
    private static ?array $workerGeneral = null;
    private const PAGE = 'cm-fido-terminal-screens';
    private const LAYOUT = ['row' => 4, 'column' => 1, 'width' => 78, 'lines' => 18, 'prompt_row' => 24, 'prompt_column' => 1];

    /** The registry is a presentation allowlist, never an authorization source. */
    public static function registry(): array
    {
        $registry = [
            'node' => 'Node', 'files' => 'Files', 'packet' => 'Packet BBS',
            'personal' => 'Personal Mail', 'bulletins' => 'Packet Bulletins',
            'bulletin_areas' => 'Bulletin Areas', 'fido' => 'FidoNet',
            'netmail' => 'NetMail', 'echomail' => 'EchoMail', 'echo_areas' => 'Echomail Areas',
            'file_areas' => 'File Areas', 'doors' => 'Doors', 'chat' => 'Chat',
            'newmail' => 'New Mail', 'settings' => 'Caller Settings', 'offline' => 'Offline Mail',
            'node_sysop' => 'Node Sysop', 'packet_sysop' => 'Packet BBS Sysop', 'fido_sysop' => 'FidoNet Sysop',
        ];
        foreach (CM_FIDO_Menu_Trees::saved()['menus'] as $id => $menu) {
            if (isset(self::saved()[CM_FIDO_Menu_Trees::KEY])) { $registry['tree-' . $id] = $menu['title']; }
        }
        return $registry;
    }

    public static function entries(string $screen): array
    {
        $mail = ['L' => 'List messages', 'AREAS' => 'Bulletin areas', 'AREA -' => 'Select personal mail',
            'NODE' => 'Return to node', '?' => 'Help'];
        $fido = ['L' => 'List messages', 'AREAS' => 'Echomail areas', 'NODE' => 'Return to node', 'NETMAIL' => 'Select NetMail'];
        $common = ['NEWMAIL' => 'New Mail', 'SETTINGS' => 'Caller Settings', 'FILES' => 'Files',
            'QWK' => 'Offline mail (QWK/REP)', 'SYSOP MENU' => 'Sysop', 'MENU OFF' => 'Text commands', 'MAIL' => 'Inbox and Sent Mail'];
        return match ($screen) {
            'node' => [
                'BBS' => 'Packet BBS', 'FIDO' => 'FidoNet mail', 'CHAT' => 'Chat', '?' => 'Node help',
                'NEWMAIL' => 'New Mail', 'SETTINGS' => 'Caller Settings', 'FILES' => 'Files', 'SYSOP MENU' => 'Sysop',
                'MENU OFF' => 'Text commands', 'DOORS' => 'Doors', 'BYE' => 'Logout',
            ],
            'files' => [
                'AREAS' => 'File areas', 'AREA' => 'Select area', 'LIST' => 'List files', 'SEARCH' => 'Search files',
                'NEW' => 'New files', 'MORE' => 'Next page', 'PREV' => 'Previous page', 'INFO' => 'File details',
                'GET' => 'Download a file', 'BROWSE' => 'Browse ZIP contents', 'MARK' => 'Select files', 'UNMARK' => 'Deselect files',
                'BATCH' => 'Batch downloads', 'UPLOAD' => 'Upload a file (YMODEM)', 'BACK' => 'Back',
            ],
            'packet' => $mail + $common,
            'personal' => ['L' => 'List personal mail'] + $mail + $common,
            'bulletins' => ['L' => 'List bulletins'] + $mail + $common,
            'fido' => $fido + $common,
            'netmail' => ['L' => 'List NetMail'] + $fido + $common,
            'echomail' => ['L' => 'List Echomail'] + $fido + $common,
            'node_sysop' => ['SYSOP STATUS' => 'Port 1 action status', 'SYSOP HELP' => 'Node maintenance commands', 'SYSOP WORKERS' => 'Worker status'],
            'packet_sysop' => ['FWD QUEUE' => 'Forwarding queue', 'SHOWRMSPOLL' => 'RMS poll flags', 'SYSOP HELP' => 'Packet BBS commands', 'SYSOP WORKERS' => 'Worker status'],
            'fido_sysop' => ['QUEUE' => 'Queue status', 'ALL' => 'Read-only local netmail', 'SYSOP HELP' => 'Mailbox commands', 'SYSOP WORKERS' => 'Worker status'],
            'offline' => ['QWK DOWNLOAD' => 'Download QWK', 'QWK UPLOAD' => 'Upload REP (YMODEM)', 'QWK WEB' => 'Web transfer', 'QWK AREAS' => 'Conference list', 'QWK ALL' => 'Scan all', 'QWK HELP' => 'Offline mail commands'],
            'settings' => [
                'SETTINGS DISPLAY AUTO' => 'Automatic display', 'SETTINGS DISPLAY ASCII' => 'ASCII display',
                'SETTINGS DISPLAY UTF8' => 'UTF-8 display', 'SETTINGS DISPLAY CP437' => 'ANSI display (CP437)',
                'SETTINGS THEME DEFAULT' => 'Theme: station default', 'SETTINGS THEME CLASSIC' => 'Theme: classic',
                'SETTINGS THEME AMBER' => 'Theme: amber', 'SETTINGS THEME GREEN' => 'Theme: green',
                'SETTINGS MENUS TEXT' => 'Text menus', 'SETTINGS MENUS MENU' => 'Graphical menus',
                'SETTINGS NEWMAIL SUBSCRIBED' => 'New mail: subscribed', 'SETTINGS NEWMAIL ALL' => 'New mail: all',
                'SETTINGS READER ALL' => 'Reader: all', 'SETTINGS READER UNREAD' => 'Reader: unread',
                'SETTINGS HELP NORMAL' => 'Normal help', 'SETTINGS HELP EXPERT' => 'Expert help',
                'SETTINGS PROTOCOL ZMODEM' => 'Zmodem', 'SETTINGS PROTOCOL YMODEM' => 'Ymodem',
                'SETTINGS QUOTE ON' => 'Quote on', 'SETTINGS QUOTE OFF' => 'Quote off', 'SETTINGS HELP' => 'Account details and command help',
            ],
            default => [],
        };
    }

    public static function saved(): array
    {
        return self::$workerSettings ?? (function_exists('get_option') ? (array) get_option(self::OPTION, []) : []);
    }

    public static function enabled(): bool
    {
        return !isset(self::saved()['_global']['enabled']) || !empty(self::saved()['_global']['enabled']);
    }

    /** Replace only known placeholders with printable, bounded CP437-compatible text.
     * An explicit width reserves a fixed number of screen cells.
     */
    public static function substitute(string $text, array $values): string
    {
        return preg_replace_callback('/\{([A-Z_]+)(?::([1-9][0-9]?))?\}/', static function (array $m) use ($values): string {
            if (!array_key_exists($m[1], $values)) {
                return $m[0];
            }
            $value = preg_replace('/[\x00-\x1f\x7f]/', '', (string) $values[$m[1]]) ?? '';
            // Transliterate substitutions only, not the CP437 artwork.
            $value = function_exists('iconv') ? (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: '') : preg_replace('/[^ -~]/', '', $value);
            $value = preg_replace('/[^ -~]/', '', (string) $value) ?? '';
            $width = isset($m[2]) ? min(80, (int) $m[2]) : 80;
            $value = substr($value, 0, $width);
            return isset($m[2]) ? str_pad($value, $width) : $value;
        }, $text) ?? $text;
    }

    public static function usage(string $command): string
    {
        return match ($command) {
            'AREA', 'INFO' => $command . ' <id>',
            'SEARCH' => 'SEARCH <words>',
            'NEW' => 'NEW [YYYY-MM-DD]',
            'BROWSE' => 'BROWSE <id> [page]',
            'MARK', 'UNMARK' => $command . ' <ids>',
            'BATCH' => 'BATCH [LIST|CLEAR|YMODEM|ZMODEM]',
            'UPLOAD' => 'UPLOAD <area-id> <description>',
            'GET' => 'GET <id> [YMODEM|ZMODEM]',
            default => $command,
        };
    }

    public static function reload(array $settings, ?array $general = null): void
    {
        self::$workerSettings = $settings;
        self::$workerGeneral = $general;
    }

    public static function general(): array
    {
        return self::$workerGeneral ?? (function_exists('get_option') ? (array) get_option('cm_fido_settings', []) : []);
    }

    public static function settings(string $screen): array
    {
        $saved = self::saved();
        return (array) ($saved[$screen] ?? []) + [
            'title' => self::registry()[$screen] ?? $screen,
            'text' => '', 'artwork' => '', 'entries' => [], 'layout' => self::LAYOUT, 'custom' => false, 'enabled' => true, 'native' => in_array($screen, ['node', 'files'], true) && !empty($saved[$screen]['custom']),
        ];
    }

    /** Resolve bundled art only for graphical rendering, not persistence or native text. */
    public static function graphical(string $screen, array $settings): array
    {
        $settings['bundled'] = false;
        if (self::enabled() && $settings['enabled'] && $settings['artwork'] === '' && isset(self::registry()[$screen])) {
            $settings['artwork'] = base64_encode(CM_FIDO_ANSI_Theme::menu($screen));
            $settings['layout'] = CM_FIDO_ANSI_Theme::layout($screen);
            $settings['bundled'] = true;
        }
        return $settings;
    }

    /** Decorate only actions the current session already offers. */
    public static function menu(string $screen, array $available, array $settings): array
    {
        $ordered = [];
        $positions = array_flip(array_keys(self::entries($screen)));
        foreach ($available as $index => [$label, $command]) {
            $entry = $settings['entries'][$command] ?? [];
            if (!empty($entry['hide']) && !in_array($command, ['NODE', 'BACK', 'MENU OFF'], true)) {
                continue;
            }
            $ordered[] = [
                $entry['label'] ?? $label, $command, $entry['key'] ?? '',
                $entry['order'] ?? (($positions[$command] ?? $index) + 1), isset($entry['order']) ? 0 : 1, $index,
            ];
        }
        usort($ordered, static fn(array $a, array $b): int => [$a[3], $a[4], $a[5]] <=> [$b[3], $b[4], $b[5]]);
        return $ordered;
    }

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register'], 25);
    }

    public static function register(): void
    {
        $hook = add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('Terminal Screens', 'anything-goes-bbs'),
            __('Terminal Screens', 'anything-goes-bbs'), 'manage_options', self::PAGE, [self::class, 'admin']);
        if ($hook) {
            add_action('load-' . $hook, [self::class, 'save']);
            add_action('admin_enqueue_scripts', static function (string $page) use ($hook): void {
                if ($page !== $hook) { return; }
                wp_enqueue_style('cm-fido-menu-editor', CM_FIDO_URL . 'assets/cm-fido-menu-editor.css', [], (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-menu-editor.css'));
                wp_enqueue_script('cm-fido-menu-editor', CM_FIDO_URL . 'assets/cm-fido-menu-editor.js', [], (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-menu-editor.js'), true);
            });
        }
    }

    private static function field(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '';
    }

    private static function reject(string $message): void
    {
        wp_die(esc_html($message), '', ['response' => 400, 'back_link' => true]);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options') || sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return;
        }
        check_admin_referer('cm_fido_terminal_screens');
        $post = wp_unslash($_POST);
        $screen = self::field($post, 'screen');
        if ($screen === '_guide') {
            CM_FIDO_Terminal_Guide::save($post);
            wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'saved'=>'1'],admin_url('admin.php')).'#guide',303);
            exit;
        }
        if ($screen === CM_FIDO_Menu_Trees::KEY) {
            $saved = (array) get_option(self::OPTION, []);
            if (self::field($post, 'reset') === '1') {
                unset($saved[CM_FIDO_Menu_Trees::KEY]);
            } else {
                $json = self::field($post, 'tree_json');
                $decoded = strlen($json) <= 300000 ? json_decode($json, true) : null;
                $tree = is_array($decoded) ? CM_FIDO_Menu_Trees::validate($decoded) : null;
                if ($tree === null) { self::reject('Invalid menu tree: check labels, targets, unique shortcuts, rules and circular links.'); }
                $saved[CM_FIDO_Menu_Trees::KEY] = $tree;
            }
            update_option(self::OPTION, $saved, false);
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => '1'], admin_url('admin.php')) . '#trees', 303);
            exit;
        }
        if ($screen === '_global') {
            $saved = self::saved();
            $saved['_global'] = ['enabled' => self::field($post, 'enabled') === '1'];
            update_option(self::OPTION, $saved, false);
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => '1'], admin_url('admin.php')), 303);
            exit;
        }
        if (!isset(self::registry()[$screen])) {
            self::reject(__('Unknown terminal screen.', 'anything-goes-bbs'));
        }
        $saved = (array) get_option(self::OPTION, []);
        if (self::field($post, 'reset') === '1') {
            unset($saved[$screen]);
        } else {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser validates upload provenance, error, size and ANSI bytes.
            $artwork = isset($_FILES['artwork']) && is_array($_FILES['artwork']) ? $_FILES['artwork'] : [];
            $import = self::field($post, 'import');
            if ($import !== '') {
                $new = self::import($screen, $import);
            } else {
                $new = self::parse($screen, $post, $artwork, self::settings($screen));
            }
            if ($new) {
                $saved[$screen] = $new + ['custom' => true];
            } else {
                unset($saved[$screen]);
            }
        }
        update_option(self::OPTION, $saved, false);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => '1'], admin_url('admin.php')) . '#' . ($screen === 'node' ? 'native-node' : $screen), 303);
        exit;
    }

    private static function parse(string $screen, array $post, array $upload, array $previous): array
    {
        $output = [];
        if (self::field($post, 'enabled') !== '1') { $output['enabled'] = false; }
        $native = in_array($screen, ['node', 'files'], true) && self::field($post, 'native') === '1';
        if ($native) { $output['native'] = true; }
        $title = sanitize_text_field(self::field($post, 'title'));
        if ($title !== '' && $title !== self::registry()[$screen]) {
            $output['title'] = $title;
        }
        $text = sanitize_textarea_field(self::field($post, 'text'));
        if ($text !== '') {
            if (strlen($text) > 4096) {
                self::reject(__('The text banner must be 4 KiB or smaller.', 'anything-goes-bbs'));
            }
            $output['text'] = $text;
        }
        $art = self::field($post, 'clear_artwork') === '1' ? '' : $previous['artwork'];
        $edited = self::field($post, 'edited_artwork');
        if ($edited !== '' && self::field($post, 'clear_artwork') !== '1') {
            $bytes = strlen($edited) <= 44000 ? base64_decode($edited, true) : false;
            if (!is_string($bytes) || CM_FIDO_Telnet_Login_Screen::artwork($bytes) === null) {
                self::reject('Invalid edited ANSI artwork.');
            }
            $art = base64_encode($bytes);
        }
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $path = self::field($upload, 'tmp_name');
            if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($path)
                || !preg_match('/\.ans$/iD', self::field($upload, 'name'))) {
                self::reject(__('Upload a CP437 .ANS file.', 'anything-goes-bbs'));
            }
            $bytes = file_get_contents($path, false, null, 0, CM_FIDO_Telnet_Login_Screen::MAX_BYTES + 1);
            if (!is_string($bytes) || CM_FIDO_Telnet_Login_Screen::artwork($bytes) === null) {
                self::reject(__('The ANSI file is too large or contains unsupported controls.', 'anything-goes-bbs'));
            }
            $art = base64_encode($bytes);
        }
        if ($art !== '') {
            $output['artwork'] = $art;
        }
        $layout = self::LAYOUT;
        foreach ($layout as $key => $default) {
            $raw = self::field((array) ($post['layout'] ?? []), $key);
            if ($raw !== '') {
                if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 80) {
                    self::reject(__('Enter valid ANSI screen coordinates.', 'anything-goes-bbs'));
                }
                $layout[$key] = (int) $raw;
            }
        }
        if ($layout['column'] + $layout['width'] > 81 || $layout['row'] + $layout['lines'] > 25
            || $layout['prompt_row'] > 25 || $layout['prompt_column'] > 64
            || ($layout['prompt_row'] >= $layout['row'] && $layout['prompt_row'] <= $layout['row'] + $layout['lines'])) {
            self::reject(__('Keep the menu and its navigation row inside 80×25 and place the prompt on a separate row.', 'anything-goes-bbs'));
        }
        if ($layout !== self::LAYOUT) {
            $output['layout'] = $layout;
        }
        $used = [];
        foreach (self::entries($screen) as $command => $default) {
            $input = (array) (($post['entries'] ?? [])[$command] ?? []);
            $entry = [];
            $label = sanitize_text_field(self::field($input, 'label'));
            if ($label !== '' && $label !== $default) {
                $entry['label'] = $label;
            }
            $key = strtoupper(trim(self::field($input, 'key')));
            if ($key !== '') {
                if (!preg_match('/^[A-Z]$/D', $key) || isset($used[$key])
                    || str_contains($screen === 'node' ? 'BCHILMNPQRSUV' : ($screen === 'files' ? 'ABGILMNPSQ' : 'ABCEFGHIKLMNOPQRSTUVWXY'), $key)) {
                    self::reject(__('Use a unique letter outside the built-in Node shortcuts.', 'anything-goes-bbs'));
                }
                $used[$key] = true;
                $entry['key'] = $key;
            }
            $order = self::field($input, 'order');
            $default_order = array_search($command, array_keys(self::entries($screen)), true) + 1;
            if ($order !== '' && $order !== (string) $default_order) {
                if (!ctype_digit($order) || (int) $order < 1 || (int) $order > 99) {
                    self::reject(__('Menu order must be between 1 and 99.', 'anything-goes-bbs'));
                }
                $entry['order'] = (int) $order;
            }
            if (self::field($input, 'hide') === '1' && !in_array($command, ['NODE', 'BACK', 'MENU OFF'], true)) {
                $entry['hide'] = true;
            }
            if ($entry) {
                $output['entries'][$command] = $entry;
            }
        }
        if ($output && in_array($screen, ['node', 'files'], true)) { $output['native'] = $native; }
        return $output;
    }

    /** Import only a single registered screen and validate the same editable fields as a form save. */
    public static function import(string $screen, string $json): array
    {
        if (strlen($json) > 100000) {
            self::reject(__('Screen export is too large.', 'anything-goes-bbs'));
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || ($decoded['screen'] ?? '') !== $screen || !isset(self::registry()[$screen])
            || !is_array($decoded['settings'] ?? null)) {
            self::reject(__('Import a configuration exported for this screen.', 'anything-goes-bbs'));
        }
        $settings = $decoded['settings'];
        $art = $settings['artwork'] ?? '';
        if (!is_string($art) || strlen($art) > 44000
            || ($art !== '' && CM_FIDO_Telnet_Login_Screen::artwork(base64_decode($art, true) ?: '') === null)) {
            self::reject(__('Invalid imported artwork.', 'anything-goes-bbs'));
        }
        $post = ['enabled' => !empty($settings['enabled']) ? '1' : '0', 'native' => !empty($settings['native']) ? '1' : '0',
            'title' => self::field($settings, 'title'), 'text' => self::field($settings, 'text'), 'layout' => [], 'entries' => []];
        foreach (self::LAYOUT as $key => $default) {
            $value = $settings['layout'][$key] ?? $default;
            $post['layout'][$key] = is_scalar($value) ? (string) $value : '';
        }
        foreach (self::entries($screen) as $command => $label) {
            $entry = (array) ($settings['entries'][$command] ?? []);
            $post['entries'][$command] = ['label' => self::field($entry, 'label'), 'key' => self::field($entry, 'key'),
                'order' => is_scalar($entry['order'] ?? '') ? (string) ($entry['order'] ?? '') : '', 'hide' => !empty($entry['hide']) ? '1' : '0'];
        }
        return self::parse($screen, $post, [], ['artwork' => $art]);
    }

    /** Saved-screen cell preview. Colors use the classic ANSI 16-color palette;
     * the terminal itself remains authoritative for terminal-specific colors.
     */
    public static function preview(string $screen, array $settings, array $values): string
    {
        $settings = self::graphical($screen, $settings);
        $values['SCREEN_TITLE'] = self::substitute($settings['title'], $values);
        $blank = array_fill(0, 80, [' ', 7, 0]);
        $cells = array_fill(0, 25, $blank);
        $row = $col = $bg = 0;
        $fg = 7;
        $saved = [0, 0];
        $art = CM_FIDO_Telnet_Login_Screen::artwork(base64_decode($settings['artwork'], true) ?: '') ?? '';
        $art = self::substitute($art, $values);
        preg_match_all('/\x1b\[([0-9;]*)([mHfABCDEFGdJKsu])|[\s\S]/', $art, $tokens, PREG_SET_ORDER);
        foreach ($tokens as $token) {
            if (isset($token[2])) {
                $params = array_map('intval', explode(';', $token[1]));
                $n = $params[0] ?: 1;
                switch ($token[2]) {
                    case 'm':
                        foreach ($params as $code) {
                            if ($code === 0) { $fg = 7; $bg = 0; }
                            elseif ($code === 1) { $fg |= 8; }
                            elseif ($code === 22) { $fg &= 7; }
                            elseif ($code >= 30 && $code <= 37) { $fg = ($fg & 8) | ($code - 30); }
                            elseif ($code >= 40 && $code <= 47) { $bg = $code - 40; }
                            elseif ($code >= 90 && $code <= 97) { $fg = $code - 90 + 8; }
                            elseif ($code === 39) { $fg = 7; }
                            elseif ($code === 49) { $bg = 0; }
                            elseif ($code === 7) { [$fg, $bg] = [$bg, $fg]; }
                        }
                        break;
                    case 'H': case 'f': $row = $n - 1; $col = max(0, ($params[1] ?? 1) - 1); break;
                    case 'A': $row -= $n; break;
                    case 'B': $row += $n; break;
                    case 'C': $col += $n; break;
                    case 'D': $col -= $n; break;
                    case 'E': $row += $n; $col = 0; break;
                    case 'F': $row -= $n; $col = 0; break;
                    case 'G': $col = $n - 1; break;
                    case 'd': $row = $n - 1; break;
                    case 's': $saved = [$row, $col]; break;
                    case 'u': [$row, $col] = $saved; break;
                    case 'J':
                        for ($r = 0; $r < 25; $r++) {
                            for ($c = 0; $c < 80; $c++) {
                                if ($params[0] === 2 || ($params[0] === 0 && $r * 80 + $c >= $row * 80 + $col)
                                    || ($params[0] === 1 && $r * 80 + $c <= $row * 80 + $col)) { $cells[$r][$c] = [' ', $fg, $bg]; }
                            }
                        }
                        break;
                    case 'K':
                        for ($c = 0; $c < 80; $c++) {
                            if ($params[0] === 2 || ($params[0] === 0 && $c >= $col) || ($params[0] === 1 && $c <= $col)) {
                                $cells[$row][$c] = [' ', $fg, $bg];
                            }
                        }
                        break;
                }
                $row = min(24, max(0, $row)); $col = min(79, max(0, $col));
            } elseif ($token[0] === "\n") {
                $row = min(24, $row + 1); $col = 0;
            } else {
                $char = $token[0];
                if (ord($char) >= 128) { $char = function_exists('iconv') ? (iconv('CP437', 'UTF-8', $char) ?: '?') : '?'; }
                $cells[$row][$col] = [$char, $fg, $bg];
                if (++$col >= 80) { $col = 0; $row = min(24, $row + 1); }
            }
        }
        $entries = [];
        foreach (self::entries($screen) as $command => $label) { $entries[] = [$label, $command]; }
        $entries = self::menu($screen, $entries, $settings);
        if (str_starts_with($screen, 'tree-')) {
            foreach (CM_FIDO_Menu_Trees::saved()['menus'][substr($screen, 5)]['entries'] ?? [] as $entry) {
                $entries[] = [$entry['label'], $entry['target'], $entry['key']];
            }
            $entries[] = ['Back / return to root', '', ''];
        }
        if (!$entries) { $entries = [['Live entries appear here', '', '']]; }
        $layout = $settings['layout'];
        $write = static function (int $r, int $c, string $text, int $width) use (&$cells): void {
            $text = str_pad(substr(preg_replace('/[^ -~]/', '?', $text) ?? '', 0, $width), $width);
            for ($i = 0; $i < strlen($text) && $c + $i < 80; $i++) {
                if (isset($cells[$r][$c + $i])) { $cells[$r][$c + $i] = [$text[$i], 7, 0]; }
            }
        };
        for ($i = 0; $i < $layout['lines'] && !($screen === 'chat' && $settings['bundled']); $i++) {
            $write($layout['row'] - 1 + $i, $layout['column'] - 1, isset($entries[$i]) ? ($i + 1) . ' ' . $entries[$i][0] : '', $layout['width']);
        }
        if ($screen === 'chat' && $settings['bundled']) {
            $write(5, 0, '/U Users   /T Topics   /B Return   /H Help', 75);
            $write(7, 0, 'CHAT> ', 6);
        } else {
            $write($layout['row'] - 1 + $layout['lines'], $layout['column'] - 1,
                $settings['bundled'] ? (in_array($screen, ['node', 'files', 'packet', 'personal', 'bulletins', 'fido', 'netmail', 'echomail', 'doors'], true) ? 'Arrows + Enter | Number + Enter | Command' : 'Arrows / PgUp / PgDn + Enter') : self::substitute($settings['title'], $values) . ' | Arrows + Enter', $layout['width']);
            $write($layout['prompt_row'] - 1, $layout['prompt_column'] - 1, 'Command> ', 9);
        }
        $colors = ['#000000','#aa0000','#00aa00','#aa5500','#0000aa','#aa00aa','#00aaaa','#aaaaaa','#555555','#ff5555','#55ff55','#ffff55','#5555ff','#ff55ff','#55ffff','#ffffff'];
        $html = '<pre style="background:#000;line-height:1.1;overflow:auto;width:max-content;max-width:100%;padding:8px">';
        foreach ($cells as $line) {
            $last = null;
            foreach ($line as [$ch, $f, $b]) {
                $style = 'color:' . $colors[$f] . ';background:' . $colors[$b];
                if ($style !== $last) {
                    $html .= ($last === null ? '' : '</span>') . '<span style="' . esc_attr($style) . '">';
                    $last = $style;
                }
                $html .= esc_html($ch);
            }
            $html .= "</span>\n";
        }
        return $html . '</pre>';
    }

    private static function nodeEditor(): void
    {
        $override = !empty(self::saved()['node']['custom']);
        echo '<details open><summary id="node">Node &mdash; Main Menu</summary>';
        if (CM_FIDO_Menu_Trees::saved()['enabled']) {
            echo '<p><strong>Custom menus enabled.</strong> Preview each connection and check the user profile rules under <a href="#trees">Custom menus</a>.</p>';
        } elseif (!$override && CM_FIDO_Terminal_Guide::settings()['enabled']) {
            echo '<p><strong>Shared main menu enabled.</strong> Approved user preview for Web Terminal, SSH and Telnet. Permissions and enabled services determine the available choices.</p>';
            echo '<ol class="cm-node-preview">';
            foreach (CM_FIDO_Terminal_Guide::tree()['menus']['home']['entries'] as $entry) {
                if (CM_FIDO_Menu_Trees::allowed($entry['access'], ['approved'=>true])) {
                    echo '<li>' . esc_html($entry['label']) . '</li>';
                }
            }
            echo '</ol><p>Messaging &rarr; Echomail Areas lists networks by zone according to user access.</p>';
        } else {
            echo '<p><strong>Native Node menu selected.</strong> To use the shared main menu, enable it in shared settings and reset any native Node override.</p>';
        }
        echo '<p><a href="#guide">Shared settings and role previews</a> &middot; <a href="#trees">Custom menus</a> &middot; <a href="#native-node">Native Node editor</a></p>';
        CM_FIDO_Terminal_Guide::admin();
        CM_FIDO_Menu_Trees::admin();
        echo '<details' . ($override ? ' open' : '') . '><summary id="native-node">Native Node commands and artwork' . ($override ? ' (override saved)' : '') . '</summary>';
        echo '<p><strong>Saving a native Node override disables the shared main menu.</strong> Reset this screen to remove the override. The BBS command remains available for packet connections.</p>';
    }

    public static function admin(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap cm-terminal-screens"><h1>' . esc_html__('Terminal Screens', 'anything-goes-bbs') . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This flag only displays a saved notice.
        if (isset($_GET['saved']) && is_string($_GET['saved']) && sanitize_text_field(wp_unslash($_GET['saved'])) === '1') {
            echo '<p role="status">' . esc_html__('Screen settings saved.', 'anything-goes-bbs') . '</p>';
        }
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=cm-fido-terminal-settings')) . '">' . esc_html__('Login artwork: Terminal Settings', 'anything-goes-bbs') . '</a></p>';
        echo '<form method="post"><input type="hidden" name="screen" value="_global">';
        wp_nonce_field('cm_fido_terminal_screens');
        echo '<label><input type="checkbox" name="enabled" value="1"' . checked(self::enabled(), true, false) . '> '
            . esc_html__('Allow bundled and uploaded ANSI artwork for compatible non-RF sessions', 'anything-goes-bbs') . '</label> '
            . '<button class="button">' . esc_html__('Save global settings', 'anything-goes-bbs') . '</button></form>';
        echo '<p>' . esc_html__('Artwork tokens: {SCREEN_TITLE:40}, {BBS_NAME:30}, {CALLER_NAME:20}, {FIRST_NAME}, {CALLSIGN}, {USERNAME}, {NODE_CALL}, {NODE_ALIAS}, {BBS_CALL}, {SYSOP_NAME}, {QTH}, {FIDONET_ADDRESS}, {VERSION}. Add :width to reserve cells.', 'anything-goes-bbs') . '</p>';
        $general = self::general();
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $values = ['BBS_NAME' => (string) ($general['bbs_name'] ?? ''), 'CALLER_NAME' => 'Guest', 'FIRST_NAME' => '',
            'USERNAME' => '', 'CALLSIGN' => '', 'SYSOP_NAME' => (string) ($general['sysop_name'] ?? ''),
            'QTH' => (string) ($general['location_city'] ?? ''), 'FIDONET_ADDRESS' => (string) ($general['primary_aka'] ?? ''),
            'VERSION' => defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : '', 'NODE_CALL' => (string) ($packet['nodecall'] ?? ''), 'NODE_ALIAS' => (string) ($packet['nodealias'] ?? ''), 'BBS_CALL' => explode('-', (string) ($packet['nodecall'] ?? ''), 2)[0]];
        foreach (self::registry() as $screen => $name) {
            $settings = self::settings($screen);
            if ($screen === 'node') {
                self::nodeEditor();
            } else {
                echo '<details><summary id="' . esc_attr($screen) . '">' . esc_html($screen === 'settings' ? 'User Settings' : $name) . '</summary>';
            }
            echo '<form method="post" enctype="multipart/form-data">'
                . '<input type="hidden" name="screen" value="' . esc_attr($screen) . '">';
            wp_nonce_field('cm_fido_terminal_screens');
            echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked(!empty($settings['enabled']), true, false) . '> '
                . esc_html__('Enable ANSI artwork and customization for this screen', 'anything-goes-bbs') . '</label></p>';
            if (in_array($screen, ['node', 'files'], true)) {
                echo '<p><label><input type="checkbox" name="native" value="1"' . checked(!empty($settings['native']), true, false) . '> '
                    . esc_html__('Apply configured text menu and shortcuts to native text sessions', 'anything-goes-bbs') . '</label></p>';
            }
            echo '<p><label>'  . esc_html__('Title', 'anything-goes-bbs') . ' <input name="title" value="' . esc_attr($settings['title']) . '"></label></p>'
                . '<p><label>' . esc_html__('Native text banner', 'anything-goes-bbs') . ' <textarea name="text" rows="4">'
                . esc_textarea($settings['text']) . '</textarea></label></p>'
                . '<p><label>' . esc_html__('ANSI artwork (80×25 CP437 .ANS, up to 32 KiB)', 'anything-goes-bbs')
                . ' <input name="artwork" type="file" accept=".ans"></label> ';
            if ($settings['artwork'] !== '') {
                echo '<label><input name="clear_artwork" type="checkbox" value="1"> ' . esc_html__('Restore bundled artwork', 'anything-goes-bbs') . '</label>';
            } else {
                echo esc_html__('Bundled ANSI artwork', 'anything-goes-bbs');
            }
            $editorArt = $settings['artwork'] !== '' ? $settings['artwork'] : base64_encode(CM_FIDO_ANSI_Theme::menu($screen));
            $editorLayout = $settings['artwork'] !== '' ? $settings['layout'] : CM_FIDO_ANSI_Theme::layout($screen);
            echo '</p><div data-ansi-editor data-art="' . esc_attr($editorArt) . '" data-layout="' . esc_attr(wp_json_encode($editorLayout)) . '">'
                . '<input type="hidden" name="edited_artwork" value=""><button type="button" class="button" data-edit-ansi>Edit ANSI artwork</button><div data-ansi-workspace></div></div>';
            echo '<p>' . esc_html__('Bundled artwork uses fixed coordinates. These coordinates apply only to uploaded artwork. Clear an input to restore its default.', 'anything-goes-bbs') . '</p>';
            foreach (['row' => 'Menu row', 'column' => 'Menu column', 'width' => 'Menu width', 'lines' => 'Menu rows',
                'prompt_row' => 'Prompt row', 'prompt_column' => 'Prompt column'] as $key => $label) {
                echo '<label>' . esc_html($label) . ' <input type="number" min="1" max="80" name="layout[' . esc_attr($key)
                    . ']" value="' . esc_attr((string) $settings['layout'][$key]) . '"></label> ';
            }
            echo '<p>' . esc_html__('For custom trees, edit entries in the tree editor above. Enter a shortcut letter followed by Enter. The default is no extra shortcut. Built-in commands remain available.', 'anything-goes-bbs') . '</p>';
            echo '<table class="widefat striped"><thead><tr>';
            foreach (['Command', 'Label', 'Order', 'Shortcut', 'Hide'] as $label) {
                echo '<th scope="col">' . esc_html($label) . '</th>';
            }
            echo '</tr></thead><tbody>';
            $order = 0;
            foreach (self::entries($screen) as $command => $label) {
                ++$order;
                $entry = $settings['entries'][$command] ?? [];
                $name = 'entries[' . $command . ']';
                echo '<tr><th scope="row"><code>' . esc_html(self::usage($command)) . '</code></th>';
                foreach (['label' => $label, 'order' => $order, 'key' => ''] as $key => $fallback) {
                    echo '<td><input aria-label="' . esc_attr($command . ' ' . $key) . '" name="' . esc_attr($name . '[' . $key . ']')
                        . '" value="' . esc_attr((string) ($entry[$key] ?? $fallback)) . '"></td>';
                }
                echo '<td><input type="checkbox" aria-label="' . esc_attr('Hide ' . $command) . '" name="' . esc_attr($name . '[hide]')
                    . '" value="1"' . checked(!empty($entry['hide']), true, false) . '></td></tr>';
            }
            echo '</tbody></table><details><summary>' . esc_html__('Preview saved layout (sample entries; save to refresh)', 'anything-goes-bbs') . '</summary>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The preview escapes each character and uses a fixed palette.
            echo self::preview($screen, $settings, $values);
            echo '</details><details><summary>' . esc_html__('Import / export this screen', 'anything-goes-bbs') . '</summary>'
                . '<p><textarea readonly rows="4" cols="80">' . esc_textarea(wp_json_encode(['screen' => $screen, 'settings' => $settings])) . '</textarea></p>'
                . '<label>' . esc_html__('Paste a saved export to replace this screen on save', 'anything-goes-bbs') . '<br><textarea name="import" rows="4" cols="80"></textarea></label></details><p><button type="submit" class="button button-primary">' . esc_html__('Save screen', 'anything-goes-bbs')
                . '</button> <button type="submit" class="button" name="reset" value="1">' . esc_html__('Reset to defaults', 'anything-goes-bbs')
                . '</button></p></form></details>';
            if ($screen === 'node') { echo '</details>'; }
        }
        echo '</div>';
    }
}
