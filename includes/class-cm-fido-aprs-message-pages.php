<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_APRS_Message_Pages
{
    private const ACTION = 'cm_fido_send_aprs';

    public static function init(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'send']);
    }

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/aprs/messages/compose/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=compose');
        CM_FIDO_BBS_URL::addRule('/aprs/messages/sent/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=sent');
        CM_FIDO_BBS_URL::addRule('/aprs/messages/([A-Za-z0-9-]+)/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=conversation&cm_fido_aprs_call=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/aprs/messages/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=messages');
    }

    public static function is_message_view(string $view): bool
    {
        return in_array($view, ['messages', 'sent', 'compose', 'conversation'], true);
    }

    private static function base(): string
    {
        return CM_FIDO_APRS::url() . 'messages/';
    }

    public static function send(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the server request method with an exact HTTP verb.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'anything-goes-bbs'), '', ['response' => 405]);
        }
        if (!CM_FIDO_APRS::enabled() || CM_FIDO_APRS_Messages::identity(get_current_user_id()) === '') {
            wp_die(esc_html__('An approved callsign is required for personal APRS messages. Sending also requires APRS transmit permission.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The APRS queue validates the destination and on-air text before transmission.
        $target = is_string($_POST['target'] ?? null) ? wp_unslash($_POST['target']) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The APRS queue validates the destination and on-air text before transmission.
        $body = is_string($_POST['body'] ?? null) ? wp_unslash($_POST['body']) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The port selector accepts only an exact decimal string.
        $port = is_string($_POST['port'] ?? null) && ctype_digit($_POST['port']) ? (int) $_POST['port'] : 0;
        $queued = CM_FIDO_APRS_Messages::queue(get_current_user_id(), $target, $body, $port);
        wp_safe_redirect(add_query_arg('notice', $queued ? 'queued' : 'error', self::base() . ($queued ? 'sent/' : 'compose/')));
        exit;
    }

    public static function render(string $view, string $peer): void
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('receive',get_current_user_id(),'APRS') && !current_user_can('manage_options')) return;
        global $wpdb;
        $owner = get_current_user_id();
        $identity = CM_FIDO_APRS_Messages::identity($owner,0,$view==='compose');
        if ($identity === '') {
            echo '<p>' . esc_html__('An approved callsign is required for personal APRS messages. Sending also requires APRS transmit permission.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('APRS message folders', 'anything-goes-bbs') . '">';
        foreach (['' => __('Inbox', 'anything-goes-bbs'), 'sent/' => __('Sent', 'anything-goes-bbs'), 'compose/' => __('Compose', 'anything-goes-bbs')] as $suffix => $label) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(self::base() . $suffix) . '">' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This parameter selects a read-only view or administrative redirect.
        $notice = $_GET['notice'] ?? '';
        if ($notice === 'queued') {
            echo '<p role="status">' . esc_html__('Message queued for transmission.', 'anything-goes-bbs') . '</p>';
        } elseif ($notice === 'error') {
            echo '<p role="alert">' . esc_html__('Message could not be queued. Check the callsign, text, and port, or wait before retrying.', 'anything-goes-bbs') . '</p>';
        }
        if ($view === 'compose') {
            self::compose($identity);
            return;
        }
        $peer = CM_FIDO_APRS_Transmit::call($peer);
        if ($view === 'conversation' && $peer === '') {
            return;
        }
        $table = CM_FIDO_APRS_Messages::table();
        $where = $view === 'conversation'
            ? $wpdb->prepare("AND ((kind='inbound' AND source_call=%s) OR (kind='outbound' AND target_call=%s))", $peer, $peer)
            : ($view === 'sent' ? "AND kind='outbound'" : "AND kind='inbound'");
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This parameter selects a read-only view or administrative redirect.
        $page = min(1000, max(1, (int) (is_scalar($_GET['aprs_page'] ?? null) ? $_GET['aprs_page'] : 1)));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
            "SELECT * FROM %i WHERE owner_id=%d {$where} ORDER BY id DESC LIMIT 41 OFFSET %d",
            $table, $owner, ($page - 1) * 40
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        )) ?: [];
        if (!$rows) {
            echo '<p>' . esc_html__('No messages on this page.', 'anything-goes-bbs') . '</p>';
        } else {
            $columns = [__('Port', 'anything-goes-bbs'), __('From', 'anything-goes-bbs'), __('To', 'anything-goes-bbs'),
                __('Message', 'anything-goes-bbs'), __('Date and time', 'anything-goes-bbs'), __('Status', 'anything-goes-bbs')];
            CM_FIDO_Page_Layout::open_list(__('APRS messages', 'anything-goes-bbs'), 'aprs-messages', $columns);
        }
        $states = [
            'received' => __('Received', 'anything-goes-bbs'), 'queued' => __('Queued', 'anything-goes-bbs'),
            'awaiting_ack' => __('Awaiting acknowledgment', 'anything-goes-bbs'), 'delivered' => __('Acknowledged', 'anything-goes-bbs'),
            'rejected' => __('Rejected by recipient', 'anything-goes-bbs'), 'expired' => __('Expired', 'anything-goes-bbs'),
            'blocked' => __('Sender no longer permitted', 'anything-goes-bbs'), 'too_long' => __('Too long for this port', 'anything-goes-bbs'),
        ];
        foreach (array_slice($rows, 0, 40) as $row) {
            $call = $row->kind === 'inbound' ? $row->source_call : $row->target_call;
            $state = in_array($row->state, ['queued', 'awaiting_ack'], true) && (int) $row->expires_at <= time()
                ? 'expired' : $row->state;
            $peerLink = static function () use ($call): void {
                echo '<a href="' . esc_url(self::base() . rawurlencode($call) . '/') . '">' . esc_html($call) . '</a>';
            };
            CM_FIDO_Page_Layout::list_row($columns, [
                $row->port, $row->kind === 'inbound' ? $peerLink : $row->source_call,
                $row->kind === 'inbound' ? $row->target_call : $peerLink, $row->body,
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $row->created_at),
                static function () use ($states, $state): void {
                    $tone = match ($state) {
                        'received', 'delivered' => 'success',
                        'queued', 'awaiting_ack' => 'waiting',
                        default => 'error',
                    };
                    echo '<span class="mailbox-state ' . esc_attr($tone) . '">' . esc_html($states[$state] ?? $state) . '</span>';
                },
            ]);
        }
        if ($rows) CM_FIDO_Page_Layout::close_list();
        $url = self::base() . ($view === 'conversation' ? rawurlencode($peer) . '/' : ($view === 'sent' ? 'sent/' : ''));
        if ($page > 1) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('aprs_page', $page - 1, $url)) . '">' . esc_html__('Newer', 'anything-goes-bbs') . '</a> ';
        }
        if (count($rows) > 40 && $page < 1000) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('aprs_page', $page + 1, $url)) . '">' . esc_html__('Older', 'anything-goes-bbs') . '</a>';
        }
    }

    private static function compose(string $identity): void
    {
        $ports = CM_FIDO_APRS::message_ports();
        if (!$ports) {
            echo '<p>' . esc_html__('No APRS messaging transmit ports are enabled.', 'anything-goes-bbs') . '</p>';
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cm-fido-message-view">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <?php wp_nonce_field(self::ACTION); ?>
            <p><?php echo esc_html(sprintf(/* translators: Sending station callsign. */ __('Sending as %s. APRS messages are transmitted in clear text.', 'anything-goes-bbs'), $identity)); ?></p>
            <p><label for="cm-fido-aprs-recipient"><?php esc_html_e('Recipient callsign', 'anything-goes-bbs'); ?></label>
                <input id="cm-fido-aprs-recipient" name="target" maxlength="9" required></p>
            <p><label for="cm-fido-aprs-message-port"><?php esc_html_e('Transmit port', 'anything-goes-bbs'); ?></label>
                <select id="cm-fido-aprs-message-port" name="port">
                    <?php foreach ($ports as $port): ?>
                        <option value="<?php echo esc_attr((string) $port); ?>"><?php echo esc_html(sprintf(/* translators: Packet port number. */ __('Port %d', 'anything-goes-bbs'), $port)); ?></option>
                    <?php endforeach; ?>
                </select></p>
            <p><label for="cm-fido-aprs-body"><?php esc_html_e('Message (67 printable ASCII characters)', 'anything-goes-bbs'); ?></label>
                <input id="cm-fido-aprs-body" name="body" maxlength="67" required></p>
            <button class="cm-fido-mail-button cm-fido-mail-primary" type="submit"><?php esc_html_e('Queue message', 'anything-goes-bbs'); ?></button>
        </form>
        <?php
    }
}
