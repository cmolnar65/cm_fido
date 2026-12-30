<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Door_Settings
{
    public const OPTION = 'cm_fido_door_settings';
    public const INSTALL = '/opt/cm-fido/doors';
    public const STATE = '/var/lib/cm-fido-doors';
    private const PAGE = 'cm-fido-doors';
    private const USURPER = 'usurper-reborn';
    private const MODES = ['both' => 'ANSI and text', 'ansi' => 'ANSI only', 'text' => 'Text only'];
    private const RESERVED = ['FLEET', 'NEW', 'OPEN', 'MINE', 'JOIN', 'STATUS', 'FIRE', 'RF', 'HELP', 'BOARD'];
    private static ?array $workerSettings = null;

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cm_fido_save_doors', [self::class, 'save']);
    }

    public static function menu(): void
    {
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, 'Door Settings', 'Door Settings', 'manage_options',
            self::PAGE, [self::class, 'render']);
    }

    public static function settings(): array
    {
        return self::$workerSettings ?? self::normalize(get_option(self::OPTION, []));
    }

    public static function reload($saved): void
    {
        self::$workerSettings = self::normalize($saved);
    }

    private static function normalize($saved): array
    {
        $saved = (array) $saved;
        if (!array_key_exists('doors', $saved)) {
            $ansi = !isset($saved['ansi']) || !empty($saved['ansi']);
            $text = !isset($saved['text']) || !empty($saved['text']);
            return [self::USURPER => [
                'title' => 'Usurper Reborn', 'shortname' => 'USURPER',
                'enabled' => !empty($saved['enabled']) && ($ansi || $text),
                'mode' => $ansi && $text ? 'both' : ($ansi ? 'ansi' : ($text ? 'text' : 'both')),
                'minutes' => max(1, min(120, (int) ($saved['minutes'] ?? 30))),
                'driver' => 'usurper',
                'program' => 'usurper-reborn/UsurperReborn',
                'encoding' => 'CP437',
                'arguments' => [],
            ]];
        }

        $doors = [];
        foreach ((array) $saved['doors'] as $id => $door) {
            if (is_string($id) && preg_match('/^(?:usurper-reborn|door-[a-f0-9]{16})$/D', $id) && is_array($door)) {
                $valid = self::validate($door);
                if ($valid !== null) {
                    $doors[$id] = $valid;
                }
            }
        }
        return self::assignNames($doors);
    }

    private static function builtIn(array $door): string
    {
        if ($door['program'] === 'tic-tac-toe/play.php') return 'TICTACTOE';
        return $door['driver'] === 'usurper' ? 'USURPER' : '';
    }

    private static function allowedName(string $name, array $door): bool
    {
        return preg_match('/^[A-Z0-9][A-Z0-9-]{0,31}$/D', $name) && !ctype_digit($name)
            && !in_array($name, self::RESERVED, true)
            && (!in_array($name, ['TICTACTOE', 'USURPER'], true) || self::builtIn($door) === $name);
    }

    /** Keep saved names first, then derive unique names for older cards without changing their IDs. */
    private static function assignNames(array $doors): array
    {
        $used = [];
        foreach ($doors as $id => $door) {
            $name = $door['shortname'] ?? '';
            if (self::allowedName($name, $door) && !isset($used[$name])) {
                $used[$name] = true;
            } else {
                unset($doors[$id]['shortname']);
            }
        }
        // Match the previous help directory for enabled games before naming disabled cards.
        foreach ([true, false] as $enabled) {
            foreach ($doors as $id => $door) {
                if ($door['enabled'] !== $enabled || isset($door['shortname'])) continue;
                $base = self::builtIn($door);
                if ($base === '') {
                    $title = function_exists('remove_accents') ? remove_accents($door['title']) : $door['title'];
                    $base = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($title)), 0, 24);
                    if (!self::allowedName($base, $door)) $base = 'DOOR' . $base;
                }
                $name = $base;
                for ($n = 2; isset($used[$name]); ++$n) $name = $base . '-' . $n;
                $used[$name] = true;
                $doors[$id]['shortname'] = $name;
            }
        }
        return $doors;
    }

    /** Retain standard shortcuts even if the sysop gives a bundled game another name. */
    public static function gameNames(): array
    {
        $names = [];
        foreach (self::settings() as $id => $door) {
            if (!$door['enabled']) continue;
            $names[$door['shortname']] = $id;
            $alias = self::builtIn($door);
            if ($alias !== '') $names[$alias] ??= $id;
        }
        return $names;
    }

    public static function fleetCommand(string $name): bool
    {
        return $name === '?' || in_array($name, self::RESERVED, true);
    }

    private static function validate(array $door): ?array
    {
        $title = is_string($door['title'] ?? null) ? trim($door['title']) : '';
        $program = is_string($door['program'] ?? null) ? trim($door['program']) : '';
        $mode = $door['mode'] ?? '';
        $driver = $door['driver'] ?? '';
        $encoding = $driver === 'usurper' ? 'CP437' : ($door['encoding'] ?? '');
        $arguments = $driver === 'usurper' ? [] : ($door['arguments'] ?? null);
        $minutes = filter_var($door['minutes'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]]);
        if ($title === '' || strlen($title) > 80 || preg_match('/[\x00-\x1f\x7f]/', $title)
            || strlen($program) > 255 || !preg_match('~^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+$~D', $program)
            || !is_string($mode) || !isset(self::MODES[$mode]) || !in_array($driver, ['usurper', 'stdio'], true)
            || !in_array($encoding, ['CP437', 'UTF8'], true) || $minutes === false
            || !is_array($arguments) || count($arguments) > 24 || array_values($arguments) !== $arguments) {
            return null;
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || strlen($argument) > 512 || preg_match('/[\x00-\x1f\x7f]/', $argument)) {
                return null;
            }
        }
        $help = is_string($door['help'] ?? null) ? trim($door['help']) : '';
        if ($help !== '') {
            $help = preg_replace('/[\x00-\x1f\x7f]+/', ' ', sanitize_text_field($help));
            $help = wp_html_excerpt($help, 500);
        }
        return ['title' => $title, 'program' => $program, 'mode' => $mode, 'driver' => $driver, 'encoding' => $encoding,
            'arguments' => $arguments, 'minutes' => $minutes, 'enabled' => !empty($door['enabled'])]
            + (is_string($door['shortname'] ?? null) ? ['shortname' => strtoupper(trim($door['shortname']))] : [])
            + ($help !== '' ? ['help' => $help] : [])
            + (!empty($door['browser_access']) ? ['browser_access' => true] : [])
            + (!empty($door['browser_verified']) ? ['browser_verified' => true] : []);
    }

    public static function browser_compatible(array $door): bool
    {
        return !empty($door['browser_access']) && (
            (($door['driver'] ?? '') === 'stdio' && ($door['program'] ?? '') === 'tic-tac-toe/play.php')
            || (!empty($door['browser_verified']) && in_array($door['driver'] ?? '', ['stdio', 'usurper'], true))
        );
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap"><h1>Door Settings</h1>';
        CM_FIDO_Fleet_Web::rfSettings();
        echo '<p>Enabled doors are available to approved Telnet and SSH callers. Install programs under <code>'
            . esc_html(self::INSTALL) . '</code> on the server.</p>';
        echo '<p>' . esc_html__('Interrupt, suspend, EOF and other non-game control keys are blocked. Only enable trusted programs and launchers verified not to expose a shell, command interpreter or host filesystem. Input filtering is not an operating-system sandbox.', 'anything-goes-bbs') . '</p>';
        foreach (self::settings() as $id => $door) {
            self::renderCard($id, $door);
        }
        self::renderCard('', [
            'title' => '', 'enabled' => false, 'mode' => 'both', 'driver' => 'stdio',
            'encoding' => 'CP437', 'program' => '', 'arguments' => ['{dropfile}'], 'minutes' => 30,
        ]);
        echo '</div>';
    }

    private static function renderCard(string $id, array $door): void
    {
        $heading = $id === '' ? 'Add Door' : $door['title'] . ($door['enabled'] ? ' (Enabled)' : ' (Disabled)');
        echo '<details class="card" style="max-width:680px"><summary><strong>' . esc_html($heading) . '</strong></summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_save_doors');
        if ($id !== '') { echo '<p>Menu tree door ID: <code>' . esc_html($id) . '</code></p>'; }
        echo '<input type="hidden" name="action" value="cm_fido_save_doors">';
        echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked($door['enabled'], true, false)
            . '> Enabled</label></p>';
        echo '<p><label><input type="checkbox" name="browser_access" value="1"' . checked(!empty($door['browser_access']), true, false)
            . '> ' . esc_html__('Browser Door Access', 'anything-goes-bbs') . '</label><br>'
            . esc_html__('Browser access is opt-in. Native standard I/O and Usurper launchers require explicit compatibility confirmation (except existing Tic-Tac-Toe).', 'anything-goes-bbs') . '</p>';
        echo '<p><label><input type="checkbox" name="browser_verified" value="1"' . checked(!empty($door['browser_verified']), true, false)
            . '> Confirm this native door is suitable for browser keyboard/ANSI operation</label><br>Only enable for a trusted native executable that has been checked for safe exit, no shell escape, and browser compatibility.</p>';
        echo '<p><label>Display name<br><input class="regular-text" name="title" maxlength="80" required value="'
            . esc_attr($door['title']) . '"></label></p>';
        echo '<p><label>Game short name<br><input name="shortname" maxlength="32" class="regular-text" value="'
            . esc_attr($door['shortname'] ?? '') . '"></label><br>Use GAME NAME and HELP GAME NAME. Leave blank to generate a name. '
            . 'Use letters, digits and hyphens. Names must be unique. Signal Fleet commands are reserved.</p>';
        echo '<p><label>Public game help (optional)<br><textarea name="help" rows="3" maxlength="500" class="large-text">'
            . esc_textarea($door['help'] ?? '') . '</textarea></label><br>Published in the Games manual and HELP GAME. Include rules and controls only. Leave out private server details.</p>';
        echo '<p><label>Executable path relative to the doors directory<br><input class="regular-text" name="program"'
            . ' maxlength="255" required value="' . esc_attr($door['program']) . '"></label></p>';
        foreach ([
            'driver' => ['Launcher', ['usurper' => 'Usurper Reborn', 'stdio' => 'Standard I/O with DOOR32.SYS']],
            'mode' => ['Terminal mode', self::MODES],
            'encoding' => ['Standard I/O encoding', ['CP437' => 'CP437', 'UTF8' => 'UTF-8']],
        ] as $key => [$label, $choices]) {
            echo '<p><label>' . esc_html($label) . ' <select name="' . esc_attr($key) . '">';
            foreach ($choices as $value => $choice) {
                echo '<option value="' . esc_attr($value) . '"' . selected($door[$key], $value, false) . '>'
                    . esc_html($choice) . '</option>';
            }
            echo '</select></label></p>';
        }
        echo '<p><label>Time limit in minutes <input type="number" name="minutes" min="1" max="120" required value="'
            . esc_attr((string) $door['minutes']) . '"></label></p>';
        echo '<p><label>Standard I/O arguments, as a JSON array<br><textarea class="large-text code" name="arguments" rows="2">'
            . esc_textarea((string) wp_json_encode($door['arguments'])) . '</textarea></label></p>';
        echo '<p>Available placeholders are <code>{dropfile}</code>, <code>{state}</code>, and <code>{mode}</code>. '
            . 'The Usurper launcher supplies its own arguments and uses CP437.</p>';
        submit_button($id === '' ? 'Add Door' : 'Save Door', 'primary', 'save', false);
        if ($id !== '') {
            echo ' <button type="submit" class="button" name="remove" value="1" formnovalidate>Remove Door</button>';
        }
        echo '</form></details>';
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Door Settings require administrator access.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_save_doors');
        $post = wp_unslash($_POST);
        $doors = self::normalize(get_option(self::OPTION, []));
        $id = is_string($post['id'] ?? null) ? $post['id'] : '';
        if ($id !== '' && !isset($doors[$id])) {
            wp_die('This door no longer exists.', '', ['response' => 404, 'back_link' => true]);
        }
        if ($id !== '' && isset($post['remove'])) {
            unset($doors[$id]);
        } else {
            $post['arguments'] = is_string($post['arguments'] ?? null) ? json_decode($post['arguments']) : null;
            $door = self::validate($post);
            if ($door === null) {
                wp_die('Check the door name, relative executable path, options, time limit, and JSON arguments.',
                    '', ['response' => 400, 'back_link' => true]);
            }
            $name = $door['shortname'] ?? ($doors[$id]['shortname'] ?? '');
            if ($name !== '' && (!self::allowedName($name, $door)
                || in_array($name, array_column(array_diff_key($doors, [$id => true]), 'shortname'), true))) {
                wp_die('Choose a unique, unreserved game short name of 1 to 32 letters, digits or hyphens. Start with a letter or digit and avoid numbers alone.',
                    '', ['response' => 400, 'back_link' => true]);
            }
            $door['shortname'] = $name;
            if ($id !== '' && !empty($doors[$id]['browser_verified'])) {
                foreach (['program', 'driver', 'arguments', 'encoding', 'mode'] as $field) {
                    if ($doors[$id][$field] !== $door[$field]) { unset($door['browser_verified']); break; }
                }
            }
            $doors[$id === '' ? 'door-' . bin2hex(random_bytes(8)) : $id] = $door;
        }
        update_option(self::OPTION, ['doors' => self::assignNames($doors)], false);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }
}
