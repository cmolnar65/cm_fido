<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Fleet_Web
{
    public static function init(): void
    {
        add_action('init', [CM_FIDO_Fleet::class, 'install'], 2);
        add_action('init', static function (): void {
            CM_FIDO_BBS_URL::addRule('/fleet/?$', 'index.php?cm_fido_route=fleet');
        });
        add_action('template_redirect', [self::class, 'render']);
        add_action('admin_post_cm_fido_fleet', [self::class, 'submit']);
        add_action('admin_post_cm_fido_fleet_rf', [self::class, 'saveRF']);
    }

    public static function url(int $id = 0): string
    {
        $url = get_option('permalink_structure') ? CM_FIDO_BBS_URL::url('fleet/')
            : add_query_arg('cm_fido_route', 'fleet', home_url('/'));
        return $id > 0 ? add_query_arg('game', $id, $url) : $url;
    }

    public static function tile(): void
    {
        if (CM_FIDO_Fleet::player(get_current_user_id()) !== null) {
            echo '<a class="cm-fido-bbs-card" href="' . esc_url(self::url()) . '"><span class="cm-fido-bbs-card-title">Signal Fleet</span>'
                . '<span class="cm-fido-bbs-card-description">Play the computer or join other callers.</span></a>';
        }
    }

    public static function submit(): void
    {
        $player = CM_FIDO_Fleet::player(get_current_user_id());
        if ($player === null) {
            wp_die('An approved caller account is required.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_fleet');
        // The bounded command parser validates the complete command before use.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $command = is_string($_POST['fleet_command'] ?? null) ? wp_unslash($_POST['fleet_command']) : '';
        $result = in_array($command, ['RF ON', 'RF OFF'], true)
            ? CM_FIDO_Fleet_Commands::run($player, $command, time())
            : CM_FIDO_Fleet_Commands::run($player, $command, time(), true);
        set_transient('cm_fido_fleet_notice_' . get_current_user_id(), $result['text'], 60);
        wp_safe_redirect(self::url($result['id'] ?: absint($_POST['game'] ?? 0)), 303);
        exit;
    }

    public static function saveRF(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Door Settings require administrator access.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_fleet_rf');
        update_option(CM_FIDO_Fleet::RF_OPTION, ($_POST['enabled'] ?? '') === '1' ? '1' : '0', false);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-doors'), 303);
        exit;
    }

    public static function rfSettings(): void
    {
        echo '<section class="card"><h2>Signal Fleet</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_fleet_rf');
        echo '<input type="hidden" name="action" value="cm_fido_fleet_rf">'
            . '<p><label><input type="checkbox" name="enabled" value="1" '
            . checked((bool) get_option(CM_FIDO_Fleet::RF_OPTION), true, false) . '> Enable directed JS8 game requests</label></p>'
            . '<p>Players opt in separately. Replies use transmit-enabled ports with automatic query replies enabled.</p>';
        submit_button('Save Signal Fleet settings', 'secondary');
        echo '</form></section>';
    }

    private static function form(int $id = 0): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_fleet');
        echo '<input type="hidden" name="action" value="cm_fido_fleet"><input type="hidden" name="game" value="' . esc_attr((string) $id) . '">';
    }

    public static function render(): void
    {
        if (get_query_var('cm_fido_route') !== 'fleet') {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        $userId = get_current_user_id();
        $player = CM_FIDO_Fleet::player($userId);
        if ($player === null) {
            wp_die('An approved caller account is required.', '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select the game to view. The POST handler checks changes separately.
        $id = absint($_GET['game'] ?? 0);
        $view = null;
        if ($id) {
            try {
                $view = CM_FIDO_Fleet::access($id, $player, time());
            } catch (DomainException $error) {
                wp_die('Game unavailable.', '', ['response' => 404]);
            } catch (Throwable $error) {
                wp_die('Game temporarily unavailable.', '', ['response' => 503]);
            }
        }
        status_header(200);
        nocache_headers();
        wp_enqueue_style('cm-fido-fleet', plugins_url('cm-fido-fleet.css', __FILE__), [], CM_FIDO_VERSION);
        $noticeKey = 'cm_fido_fleet_notice_' . $userId;
        $notice = get_transient($noticeKey);
        if (is_string($notice)) {
            delete_transient($noticeKey);
        }
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-fleet"><nav><a href="' . esc_url(CM_FIDO_BBS_URL::url()) . '">BBS home</a>';
        if ($id) {
            echo ' / <a href="' . esc_url(self::url()) . '">Signal Fleet</a>';
        }
        echo '</nav><h1>Signal Fleet</h1>';
        self::help();
        if (is_string($notice)) {
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        if ($view) {
            self::board($view);
        } else {
            self::lobby($player, $userId);
        }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function help(): void
    {
        ?>
        <details class="fleet-help">
            <summary>How to play Signal Fleet</summary>
            <h2>Start or join a game</h2>
            <p>Choose <strong>Play the computer</strong> to start immediately. For two to four callers, start a game and share its number, or join one under <strong>Open games</strong>. Play starts when all seats fill. Return through <strong>Your games</strong> to continue.</p>
            <h2>Take a shot</h2>
            <p>Each player gets three ships, placed automatically on a 5×5 board. One covers three squares and the other two cover two each. Hit all seven ship squares to knock out a fleet. The last fleet afloat wins. If all remaining fleets sink together, the game ends in a draw.</p>
            <p>Choose a dot (·) on an active opponent’s board to fire immediately. For example, B4 is column B, row 4. In a group game, check the player number above the board first.</p>
            <p>■ marks your ships. A queued shot (?) becomes a hit (×) or miss (○) when the round resolves.</p>
            <h2>Check the round</h2>
            <p>In <code>G42 R20261230 P1 2 LEFT</code>, you are player 1 in game 42 with two shots left. The round is the UTC date. You have two shots per game each UTC day, shared across web, terminal and JS8.</p>
            <p>Shots resolve together when all active players finish or at 00:00 UTC. Unused shots expire. Refresh the board for results. Retrying the same shot in the same round costs no extra turn.</p>
            <h2>Switch devices</h2>
            <p>Use the same linked account. At the Node or Doors prompt, enter <code>GAME MINE</code> to find your game, <code>GAME STATUS 42</code> to see game 42, or <code>GAME HELP</code> for commands.</p>
            <p>If the BBS supports JS8, link an approved callsign and choose <strong>Enable JS8 play</strong> in the lobby. Enter <code>GAME HELP JS8</code> at the terminal for directed message examples. Radio traffic is public and callsigns can be impersonated.</p>
        </details>
        <?php
    }

    private static function lobby(string $player, int $userId): void
    {
        echo '<p>Two shots per player each UTC day. Shots resolve together when all players finish or the day ends.</p><div class="fleet-actions">';
        self::form();
        foreach (['SOLO' => 'Play the computer', '2' => 'Start a two-player game', '3' => 'Start a three-player game', '4' => 'Start a four-player game'] as $size => $label) {
            echo '<button name="fleet_command" value="' . esc_attr('NEW ' . $size . ' ' . strtoupper(bin2hex(random_bytes(8)))) . '">' . esc_html($label) . '</button> ';
        }
        echo '</form></div><div class="fleet-lists">';
        foreach (['mine' => 'Your games', 'open' => 'Open games'] as $key => $heading) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Listing cursor, no state change.
            $before = absint($_GET[$key] ?? 0);
            $games = CM_FIDO_Fleet::listing($player, $key === 'open', $before, 13);
            echo '<section><h2>' . esc_html($heading) . '</h2>';
            if ($games === []) {
                echo '<p>No games.</p>';
            }
            foreach (array_slice($games, 0, 12) as $game) {
                $id = $game['id'];
                $label = 'Game ' . $id . ' · ' . ($game['phase'] === 'lobby' ? $game['joined'] . '/' . $game['seats'] . ' players' : ucfirst($game['phase']));
                if ($key === 'open') {
                    self::form();
                    echo '<button name="fleet_command" value="' . esc_attr('JOIN ' . $id) . '">' . esc_html('Join ' . $label) . '</button></form>';
                } else {
                    echo '<p><a href="' . esc_url(self::url($id)) . '">' . esc_html($label) . '</a></p>';
                }
            }
            if (count($games) > 12) {
                echo '<p><a href="' . esc_url(add_query_arg($key, $games[11]['id'], self::url())) . '">Older games</a></p>';
            }
            echo '</section>';
        }
        echo '</div>';
        if (get_option(CM_FIDO_Fleet::RF_OPTION) || CM_FIDO_Fleet::radioPreference($userId)) {
            echo '<section><h2>JS8 play</h2><p>Directed RF commands use your approved callsign. Over-the-air callsigns can be impersonated.</p>';
            self::form();
            $enabled = CM_FIDO_Fleet::radioPreference($userId);
            echo '<button name="fleet_command" value="' . ($enabled ? 'RF OFF' : 'RF ON') . '">'
                . ($enabled ? 'Disable JS8 play' : 'Enable JS8 play') . '</button></form></section>';
        }
    }

    private static function board(array $view): void
    {
        echo '<h2>Game ' . esc_html((string) $view['id']) . '</h2><p>' . esc_html(CM_FIDO_Fleet_Commands::summary($view)) . '</p>';
        if ($view['phase'] === 'lobby') {
            echo '<p>Share game number ' . esc_html((string) $view['id']) . ' with your opponents. The match starts when the lobby fills.</p>';
            return;
        }
        echo '<p>■ Ship · × Hit · ○ Miss · ? Shot queued</p><div class="fleet-boards">';
        foreach ($view['boards'] as $seat => $board) {
            $own = $seat === $view['seat'];
            $label = $own ? 'Your fleet' : ($board['label'] ?: 'Opponent');
            $canFire = !$own && $board['alive'] && $view['left'] > 0;
            echo '<section><h3>' . esc_html('P' . ($seat + 1) . ' · ' . $label . ($board['alive'] ? '' : ' · Out')) . '</h3>';
            if ($canFire) {
                self::form($view['id']);
            }
            echo '<table class="fleet-board"><thead><tr><td></td>';
            foreach (CM_FIDO_Fleet::COLUMNS as $column) {
                echo '<th scope="col">' . esc_html($column) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach (array_chunk($board['cells'], 5) as $row => $cells) {
                echo '<tr><th scope="row">' . esc_html((string) ($row + 1)) . '</th>';
                foreach ($cells as $col => $cell) {
                    $coord = CM_FIDO_Fleet::coordinate($row * 5 + $col);
                    $symbol = ['S' => '■', 'X' => '×', 'O' => '○', '?' => '?'][$cell] ?? '·';
                    $class = ['S' => 'ship', 'X' => 'hit', 'O' => 'miss', '?' => 'queued'][$cell] ?? 'unknown';
                    echo '<td class="fleet-' . esc_attr($class) . '">';
                    if ($canFire && $cell === '.') {
                        $command = 'FIRE ' . $view['id'] . ' R' . $view['round'] . ' P' . ($seat + 1) . ' ' . $coord;
                        echo '<button name="fleet_command" value="' . esc_attr($command) . '" aria-label="'
                            . esc_attr('Fire at ' . $coord . ' on player ' . ($seat + 1)) . '">·</button>';
                    } else {
                        echo '<span aria-label="' . esc_attr($coord . ' ' . $class) . '">' . esc_html($symbol) . '</span>';
                    }
                    echo '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
            if ($canFire) {
                echo '</form>';
            }
            echo '</section>';
        }
        echo '</div>';
    }
}
