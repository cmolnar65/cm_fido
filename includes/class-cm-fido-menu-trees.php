<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Presentation only: all native actions still go through the terminal dispatcher. */
final class CM_FIDO_Menu_Trees
{
    public const ACCESS = ['any', 'guest', 'pending', 'approved', 'verified', 'sysop'];
    public const TRANSPORTS = ['any', 'telnet', 'ssh', 'web', 'rf'];
    public const CONTEXTS = ['node', 'packet', 'fido', 'files', 'doors'];
    public const KEY = '_trees';

    public static function defaults(): array
    {
        $entries = [];
        foreach (CM_FIDO_Terminal_Screens::entries('node') as $command => $label) {
            $access = match ($command) {
                'SYSOP MENU' => 'sysop', 'NEWMAIL', 'SETTINGS', 'DOORS', 'FILES' => 'approved', default => 'any',
            };
            $entries[] = ['label' => $label, 'type' => 'command', 'target' => $command, 'context' => 'node', 'key' => '', 'access' => $access, 'help' => ''];
        }
        return ['menus' => ['main' => ['title' => 'Main Menu', 'entries' => $entries]],
            'rules' => [['caller' => '', 'access' => 'any', 'transport' => 'any', 'root' => 'main']], 'enabled' => false];
    }

    public static function saved(): array
    {
        $raw = CM_FIDO_Terminal_Screens::saved()[self::KEY] ?? null;
        return is_array($raw) ? (self::validate($raw) ?? self::defaults()) : self::defaults();
    }

    private static function printable($value, int $limit, bool $empty = false): bool
    {
        return is_string($value) && strlen($value) <= $limit && ($empty || trim($value) !== '')
            && preg_match('//u', $value) && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    public static function validate(array $raw): ?array
    {
        $menus = $raw['menus'] ?? null; $rules = $raw['rules'] ?? null;
        if (!is_array($menus) || !$menus || count($menus) > 40 || !is_array($rules) || count($rules) > 100) { return null; }
        $out = ['enabled' => !empty($raw['enabled']), 'menus' => [], 'rules' => []];
        foreach ($menus as $id => $menu) {
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $id) || !is_array($menu)
                || !self::printable($menu['title'] ?? null, 80) || !is_array($menu['entries'] ?? null)
                || count($menu['entries']) > 40) { return null; }
            $entries = []; $keys = [];
            foreach ($menu['entries'] as $entry) {
                if (!is_array($entry)) { return null; }
                $type = $entry['type'] ?? ''; $target = $entry['target'] ?? ''; $key = $entry['key'] ?? '';
                $context = $entry['context'] ?? 'node';
                if (!self::printable($entry['label'] ?? null, 80) || !self::printable($entry['help'] ?? '', 160, true)
                    || !self::printable($target, 200) || !in_array($type, ['menu', 'command', 'door'], true)
                    || !in_array($entry['access'] ?? '', self::ACCESS, true) || !in_array($context, self::CONTEXTS, true) || !is_string($key)
                    || ($key !== '' && (!preg_match('/^[A-Z]$/D', $key) || isset($keys[$key])))) { return null; }
                if ($type === 'menu' && !isset($menus[$target])) { return null; }
                if ($type === 'door' && !preg_match('/^(?:usurper-reborn|door-[a-f0-9]{16})$/D', $target)) { return null; }
                // Native command lines are single printable ASCII lines, never scripts or shell arguments.
                if ($type === 'command' && (!preg_match('/^[A-Za-z?][ -~]{0,199}$/D', $target)
                    || preg_match('/^(?:MENU(?! OFF$)|BACK|TREE|RUN-DOOR)(?: |$)/i', $target))) { return null; }
                if ($key !== '') { $keys[$key] = true; }
                $entries[] = ['label' => $entry['label'], 'type' => $type, 'target' => $target, 'key' => $key,
                    'access' => $entry['access'], 'help' => $entry['help'] ?? '', 'context' => $type === 'command' ? $context : 'node'];
            }
            $out['menus'][$id] = ['title' => $menu['title'], 'entries' => $entries];
        }
        // Reject loops, including menus not currently assigned to a profile.
        $visiting = []; $done = [];
        $visit = static function (string $id) use (&$visit, &$visiting, &$done, $out): bool {
            if (isset($visiting[$id])) { return false; }
            if (isset($done[$id])) { return true; }
            $visiting[$id] = true;
            foreach ($out['menus'][$id]['entries'] as $entry) {
                if ($entry['type'] === 'menu' && !$visit($entry['target'])) { return false; }
            }
            unset($visiting[$id]); $done[$id] = true; return true;
        };
        foreach (array_keys($out['menus']) as $id) { if (!$visit($id)) { return null; } }
        foreach ($rules as $rule) {
            if (!is_array($rule) || !is_string($rule['caller'] ?? null)
                || ($rule['caller'] !== '' && !preg_match('/^(?:wp|packet):[1-9][0-9]{0,17}$/D', $rule['caller']))
                || !in_array($rule['access'] ?? '', self::ACCESS, true)
                || !in_array($rule['transport'] ?? '', self::TRANSPORTS, true)
                || !is_string($rule['root'] ?? null) || !isset($out['menus'][$rule['root']])) { return null; }
            $out['rules'][] = ['caller' => $rule['caller'], 'access' => $rule['access'], 'transport' => $rule['transport'], 'root' => $rule['root']];
        }
        return $out;
    }

    public static function allowed(string $access, array $caller): bool
    {
        return $access === 'any' || !empty($caller[$access]);
    }

    public static function root(array $config, array $caller): string
    {
        if (!$config['enabled']) { return ''; }
        foreach ($config['rules'] as $rule) {
            if (($rule['caller'] === '' || in_array($rule['caller'], $caller['ids'], true))
                && ($rule['transport'] === 'any' || $rule['transport'] === $caller['transport'])
                && self::allowed($rule['access'], $caller)) { return $rule['root']; }
        }
        return '';
    }

    public static function admin(): void
    {
        echo '<details><summary id="trees"><strong>Custom menus and user profiles</strong></summary>';
        echo '<p>Enable a custom Node landing menu. Drag entries between menus or reorder them with the move buttons. Commands run in the selected native context; menu links and door IDs use existing screens and launchers. Rules are matched top to bottom; the first matching rule selects the root. Unmatched users get native navigation. User IDs: wp:123 or packet:123 (blank matches all). Menu access only controls presentation; native command permissions still apply.</p>';
        echo '<form method="post" data-menu-tree><input type="hidden" name="screen" value="_trees">';
        wp_nonce_field('cm_fido_terminal_screens');
        $raw = CM_FIDO_Terminal_Screens::saved()[self::KEY] ?? null;
        $draft = is_array($raw) ? self::validate($raw) : null;
        if (!$draft) {
            $draft = CM_FIDO_Terminal_Guide::tree();
            $draft['enabled'] = false;
        }
        echo '<p>A custom menu is a separate copy. The shared menu adds Echomail networks automatically. The copy starts with All areas only.</p>';
        echo '<textarea hidden name="tree_json">' . esc_textarea(wp_json_encode($draft)) . '</textarea>';
        if (class_exists('CM_FIDO_Terminal_Guide')) {
            echo '<textarea hidden data-guide-template>'.esc_textarea(wp_json_encode(CM_FIDO_Terminal_Guide::tree())).'</textarea>';
        }
        echo '<div data-tree-editor></div><p><button class="button button-primary" type="submit">Save menu trees</button> <button class="button" type="submit" name="reset" value="1" formnovalidate>Restore built-in navigation</button></p></form></details>';
    }
}
