<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Web_Games
{
    public static function url(): string
    {
        $home = get_option('permalink_structure') ? CM_FIDO_BBS_URL::url() : home_url('/?cm_fido_route=bbs-home');
        return add_query_arg('games', '1', $home);
    }

    public static function tile(): void
    {
        if (!CM_FIDO_Terminal_Callers::verified(get_current_user_id()) || (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('doors',get_current_user_id()))) return;
        echo '<a class="cm-fido-bbs-card" href="' . esc_url(self::url()) . '"><span class="cm-fido-bbs-card-title">'
            . esc_html__('Games', 'anything-goes-bbs') . '</span><span class="cm-fido-bbs-card-description">'
            . esc_html__('Play a game or continue a saved match.', 'anything-goes-bbs') . '</span></a>';
    }

    public static function dispatch(): void
    {
        if (!is_user_logged_in()) auth_redirect();
        if (!CM_FIDO_Terminal_Callers::verified(get_current_user_id()) || (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('doors',get_current_user_id()))) {
            wp_die(esc_html__('An approved caller account is required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        status_header(200);
        nocache_headers();
        CM_FIDO_Page_Layout::header();
        self::render();
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function render(): void
    {
        $terminal = CM_FIDO_Web_Terminal::enabled() && CM_FIDO_Web_Terminal::callerCanConnect(get_current_user_id());
        $home = get_option('permalink_structure') ? CM_FIDO_BBS_URL::url() : home_url('/?cm_fido_route=bbs-home');
        ?>
        <main class="cm-fido-bbs-home cm-fido-games">
            <div class="cm-fido-bbs-home-inner">
                <a href="<?php echo esc_url($home); ?>"><?php esc_html_e('Main Menu', 'anything-goes-bbs'); ?></a>
                <h1 class="cm-fido-bbs-name"><?php esc_html_e('Games', 'anything-goes-bbs'); ?></h1>
                <div class="cm-fido-bbs-links">
                    <section class="cm-fido-bbs-card">
                        <h2>Signal Fleet</h2>
                        <p><?php esc_html_e('Play the computer, join other callers or resume a saved match.', 'anything-goes-bbs'); ?></p>
                        <div><a class="game-play" href="<?php echo esc_url(CM_FIDO_Fleet_Web::url()); ?>"><?php esc_html_e('Play Signal Fleet', 'anything-goes-bbs'); ?></a>
                            <?php self::help('fleet'); ?></div>
                    </section>
                    <?php foreach (CM_FIDO_Door_Settings::settings() as $id => $door) :
                        if (!$door['enabled']) continue;
                        $browser = CM_FIDO_Door_Settings::browser_compatible($door);
                        $mode = ['text'=>'Plain text', 'ansi'=>'ANSI', 'both'=>'ANSI or plain text'][$door['mode']];
                        ?>
                        <section class="cm-fido-bbs-card">
                            <h2><?php echo esc_html($door['title']); ?></h2>
                            <p><?php echo esc_html($mode . ' · ' . $door['minutes'] . ' min'); ?></p>
                            <?php if ($browser && $terminal) : ?>
                                <form method="post" action="<?php echo esc_url(CM_FIDO_Web_Terminal::url()); ?>">
                                    <?php wp_nonce_field('cm_fido_play_' . $id, '_game_nonce', false); ?>
                                    <button class="game-play" type="submit" name="game_door" value="<?php echo esc_attr($id); ?>"><?php
                                        /* translators: %s: game title. */
                                        echo esc_html(sprintf(__('Play %s', 'anything-goes-bbs'), $door['title'])); ?></button>
                                    <?php self::help(strtolower($door['shortname'])); ?>
                                </form>
                            <?php else : ?>
                                <p><?php echo $browser ? esc_html__('Web Terminal unavailable. Use Telnet or SSH.', 'anything-goes-bbs') : esc_html__('Telnet or SSH only.', 'anything-goes-bbs'); ?>
                                    <code><?php echo esc_html('GAME ' . $door['shortname']); ?></code></p>
                                <?php self::help(strtolower($door['shortname'])); ?>
                            <?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
        </main>
        <?php
    }

    private static function help(string $key): void
    {
        $url = get_option('permalink_structure') ? CM_FIDO_BBS_URL::url('help/game-' . $key . '/')
            : add_query_arg(['cm_fido_route'=>'bbs-help', 'cm_fido_help_topic'=>'game-' . $key], home_url('/'));
        echo '<a href="' . esc_url($url) . '">' . esc_html__('How to play', 'anything-goes-bbs') . '</a>';
    }
}
