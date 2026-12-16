<?php
declare(strict_types=1);

/** Shared defaults and sysop overrides for the terminal's Node and Files screens. */
final class CM_FIDO_Terminal_Screens
{
    public const OPTION = 'cm_fido_terminal_screens';
    private static ?array $workerSettings = null;
    private const PAGE = 'cm-fido-terminal-screens';
    private const LAYOUT = ['row' => 4, 'column' => 1, 'width' => 78, 'lines' => 18, 'prompt_row' => 24, 'prompt_column' => 1];

    public static function entries(string $screen): array
    {
        return $screen === 'node' ? [
            'BBS' => 'Packet BBS', 'FIDO' => 'FidoNet mail', 'CHAT' => 'Chat', '?' => 'Node help',
            'NEWMAIL' => 'New Mail', 'SETTINGS' => 'Caller Settings', 'FILES' => 'Files', 'SYSOP MENU' => 'Sysop',
            'MENU OFF' => 'Text commands', 'DOORS' => 'Doors', 'BYE' => 'Logout',
        ] : [
            'AREAS' => 'File areas', 'AREA' => 'Select area', 'LIST' => 'List files', 'SEARCH' => 'Search files',
            'NEW' => 'New files', 'MORE' => 'Next page', 'PREV' => 'Previous page', 'INFO' => 'File details',
            'GET' => 'Download a file', 'BACK' => 'Back',
        ];
    }

    public static function usage(string $command): string
    {
        return match ($command) {
            'AREA', 'INFO' => $command . ' <id>',
            'SEARCH' => 'SEARCH <words>',
            'NEW' => 'NEW <YYYY-MM-DD>',
            'GET' => 'GET <id> [YMODEM|ZMODEM]',
            default => $command,
        };
    }

    public static function reload(array $settings): void
    {
        self::$workerSettings = $settings;
    }

    public static function settings(string $screen): array
    {
        $saved = self::$workerSettings ?? (function_exists('get_option') ? (array) get_option(self::OPTION, []) : []);
        return (array) ($saved[$screen] ?? []) + [
            'title' => $screen === 'node' ? 'Node' : 'Files',
            'text' => '', 'artwork' => '', 'entries' => [], 'layout' => self::LAYOUT, 'custom' => false,
        ];
    }

    /** Decorate only actions the current session already offers. */
    public static function menu(string $screen, array $available, array $settings): array
    {
        $ordered = [];
        $positions = array_flip(array_keys(self::entries($screen)));
        foreach ($available as $index => [$label, $command]) {
            $entry = $settings['entries'][$command] ?? [];
            if (!empty($entry['hide'])) {
                continue;
            }
            $ordered[] = [
                $entry['label'] ?? $label, $command, $entry['key'] ?? '',
                $entry['order'] ?? ($positions[$command] + 1), isset($entry['order']) ? 0 : 1, $index,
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
        if (!in_array($screen, ['node', 'files'], true)) {
            self::reject(__('Unknown terminal screen.', 'anything-goes-bbs'));
        }
        $saved = (array) get_option(self::OPTION, []);
        if (self::field($post, 'reset') === '1') {
            unset($saved[$screen]);
        } else {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser validates upload provenance, error, size and ANSI bytes.
            $artwork = isset($_FILES['artwork']) && is_array($_FILES['artwork']) ? $_FILES['artwork'] : [];
            $new = self::parse($screen, $post, $artwork, self::settings($screen));
            if ($new) {
                $saved[$screen] = $new + ['custom' => true];
            } else {
                unset($saved[$screen]);
            }
        }
        update_option(self::OPTION, $saved, false);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => '1'], admin_url('admin.php')) . '#' . $screen, 303);
        exit;
    }

    private static function parse(string $screen, array $post, array $upload, array $previous): array
    {
        $output = [];
        $title = sanitize_text_field(self::field($post, 'title'));
        if ($title !== '' && $title !== ($screen === 'node' ? 'Node' : 'Files')) {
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
                    || ($screen === 'node' && str_contains('BCHILMNPQRSUV', $key))) {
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
            if (self::field($input, 'hide') === '1') {
                $entry['hide'] = true;
            }
            if ($entry) {
                $output['entries'][$command] = $entry;
            }
        }
        return $output;
    }

    public static function admin(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap"><h1>' . esc_html__('Terminal Screens', 'anything-goes-bbs') . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This flag only displays a saved notice.
        if (isset($_GET['saved']) && is_string($_GET['saved']) && sanitize_text_field(wp_unslash($_GET['saved'])) === '1') {
            echo '<p role="status">' . esc_html__('Screen settings saved.', 'anything-goes-bbs') . '</p>';
        }
        foreach (['node' => 'Node', 'files' => 'Files'] as $screen => $name) {
            $settings = self::settings($screen);
            echo '<h2 id="' . esc_attr($screen) . '">' . esc_html($name) . '</h2><form method="post" enctype="multipart/form-data">'
                . '<input type="hidden" name="screen" value="' . esc_attr($screen) . '">';
            wp_nonce_field('cm_fido_terminal_screens');
            echo '<p><label>' . esc_html__('Title', 'anything-goes-bbs') . ' <input name="title" value="' . esc_attr($settings['title']) . '"></label></p>'
                . '<p><label>' . esc_html__('Native text banner', 'anything-goes-bbs') . ' <textarea name="text" rows="4">'
                . esc_textarea($settings['text']) . '</textarea></label></p>'
                . '<p><label>' . esc_html__('ANSI artwork (80×25 CP437 .ANS, up to 32 KiB)', 'anything-goes-bbs')
                . ' <input name="artwork" type="file" accept=".ans"></label> ';
            if ($settings['artwork'] !== '') {
                echo '<label><input name="clear_artwork" type="checkbox" value="1"> ' . esc_html__('Clear uploaded artwork', 'anything-goes-bbs') . '</label>';
            } else {
                echo esc_html__('Built-in ANSI screen', 'anything-goes-bbs');
            }
            echo '</p><p>' . esc_html__('ANSI coordinates apply when artwork is uploaded. Clear an input to restore its default.', 'anything-goes-bbs') . '</p>';
            foreach (['row' => 'Menu row', 'column' => 'Menu column', 'width' => 'Menu width', 'lines' => 'Menu rows',
                'prompt_row' => 'Prompt row', 'prompt_column' => 'Prompt column'] as $key => $label) {
                echo '<label>' . esc_html($label) . ' <input type="number" min="1" max="80" name="layout[' . esc_attr($key)
                    . ']" value="' . esc_attr((string) $settings['layout'][$key]) . '"></label> ';
            }
            echo '<p>' . esc_html__('Enter a shortcut letter followed by Enter. The default is no extra shortcut. Built-in commands remain available.', 'anything-goes-bbs') . '</p>';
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
            echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__('Save screen', 'anything-goes-bbs')
                . '</button> <button type="submit" class="button" name="reset" value="1">' . esc_html__('Reset to defaults', 'anything-goes-bbs')
                . '</button></p></form>';
        }
        echo '</div>';
    }
}
