<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-recovery-db.php';

/** Authorized WordPress view and explicit resolution for retained FBB records. */
final class CM_FIDO_FBB_Recovery_Admin
{
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cm_fido_fbb_recovery_resolve', [self::class, 'resolve']);
        add_action('admin_post_cm_fido_fbb_bid_resolve', [self::class, 'resolveBid']);
    }

    public static function menu(): void
    {
        add_submenu_page('tools.php', __('FBB Recovery', 'anything-goes-bbs'), __('FBB Recovery', 'anything-goes-bbs'),
            'manage_options', 'cm-fido-fbb-recovery', [self::class, 'render']);
    }

    public static function resolve(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not authorized to resolve FBB recovery state.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_fbb_recovery_resolve');
        $id = sanitize_text_field((string) ($_POST['record_id'] ?? ''));
        $version = absint($_POST['record_version'] ?? 0);
        $resolution = sanitize_key((string) ($_POST['resolution'] ?? ''));
        $note = sanitize_textarea_field((string) ($_POST['resolution_note'] ?? ''));
        $ok = false;
        try {
            $ok = CM_FIDO_FBB_Recovery_DB::resolve($id, $version, $resolution, $note, get_current_user_id());
        } catch (Throwable $error) {
            $ok = false;
        }
        $target = add_query_arg(['page'=>'cm-fido-fbb-recovery','resolved'=>$ok ? '1' : '0'], admin_url('tools.php'));
        wp_safe_redirect($target);
        exit;
    }

    public static function resolveBid(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not authorized to resolve FBB BID state.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_fbb_bid_resolve');
        $peer = strtoupper(sanitize_text_field((string) ($_POST['peer'] ?? '')));
        $bid = strtoupper(sanitize_text_field((string) ($_POST['bid'] ?? '')));
        $decision = sanitize_key((string) ($_POST['bid_decision'] ?? ''));
        $note = sanitize_textarea_field((string) ($_POST['resolution_note'] ?? ''));
        try { $ok = CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($peer, $bid, $decision, $note, get_current_user_id()); }
        catch (Throwable $error) { $ok = false; }
        $target = add_query_arg(['page'=>'cm-fido-fbb-recovery','resolved'=>$ok ? '1' : '0'], admin_url('tools.php'));
        wp_safe_redirect($target);
        exit;
    }

    /** Only summary counters and protocol identities, never staged mail or configuration contents. */
    private static function health(): void
    {
        $snapshot = get_option('cm_fido_packet_forwarding_status', []);
        $data = $snapshot['axip'] ?? null;
        echo '<h2>' . esc_html__('Port 1 worker health', 'anything-goes-bbs') . '</h2>';
        if (!$data || time() - (int) ($snapshot['published_at'] ?? 0) > 45) {
            if (isset($data['configuration'])) echo '<p>' . esc_html__('Last configuration state', 'anything-goes-bbs') . ' ' . esc_html($data['configuration']) . '</p>';
            echo '<p>' . esc_html__('No recent heartbeat. Check the worker service and saved Port 1 configuration.', 'anything-goes-bbs') . '</p>';
            return;
        }
        $pool = $data['receiver'] ?? [];
        $spool = $data['spool'];
        $pending = $data['pending'];
        $recovery = $data['recovery'];
        $date = static fn($value) => $value ? gmdate('Y-m-d H:i:s', (int) $value) : '—';
        $stats = [
            __('Configuration', 'anything-goes-bbs') => $data['configuration'],
            __('Last heartbeat (UTC)', 'anything-goes-bbs') => $date($snapshot['published_at']),
            __('Receiver mode', 'anything-goes-bbs') => $pool ? 'supervised' : 'in-process',
            __('Active / started / failed receivers', 'anything-goes-bbs') => sprintf('%d / %d / %d',
                count($pool['active'] ?? []), $pool['starts'] ?? 0, $pool['failures'] ?? 0),
            __('Last durable receiver report (UTC)', 'anything-goes-bbs') => $date($pool['last_durable'] ?? 0),
            __('Spool files / bytes', 'anything-goes-bbs') => sprintf('%d / %d', $spool['files'], $spool['bytes']),
            __('Free disk space', 'anything-goes-bbs') => $data['free_bytes'] === false ? '—' : size_format($data['free_bytes']),
            __('Storage / outbound search errors', 'anything-goes-bbs') => $data['storage_errors'] . ' / ' . $data['selection_errors'],
            __('Longest worker loop including socket wait (ms)', 'anything-goes-bbs') => $data['loop_peak_ms'],
            __('Pending claims / blocked sends', 'anything-goes-bbs') => ($pending['claim'] ?? 0) . ' / ' . ($pending['intent'] ?? 0),
            __('Startup repairs (claims / BIDs)', 'anything-goes-bbs') => ($recovery['claims_repaired'] ?? 0) . ' / ' . ($recovery['bids_repaired'] ?? 0),
            __('Startup review / corrupt / unclaimed files', 'anything-goes-bbs') => ($recovery['review'] ?? 0) . ' / ' . ($recovery['corrupt'] ?? 0) . ' / ' . ($recovery['unclaimed'] ?? 0),
        ];
        if ($spool['files'] >= 9000 || $spool['bytes'] >= 0.9 * 67108864 || $data['storage_errors']
            || ($data['free_bytes'] !== false && $data['free_bytes'] < 67108864)) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Check spool capacity and storage errors before resuming forwarding.', 'anything-goes-bbs') . '</p></div>';
        }
        echo '<table class="widefat striped">';
        foreach ($stats as $label => $value) echo '<tr><th>' . esc_html($label) . '</th><td>' . esc_html((string) $value) . '</td></tr>';
        echo '</table><table class="widefat striped"><tr>';
        foreach (['Peer','DNS','Retry UTC','Role','Queued','Outstanding','Last receive UTC','Last send UTC'] as $header) {
            echo '<th>' . esc_html($header) . '</th>';
        }
        echo '</tr>';
        foreach ($data['dns'] + ($pool['active'] ?? []) as $peer => $_) {
            $active = $pool['active'][$peer] ?? [];
            $dns = $data['dns'][$peer] ?? [];
            $history = $snapshot['history'][$peer] ?? [];
            $times = $data['transfers'][$peer] ?? [];
            if (isset($history['direction'])) $times[$history['direction']] ??= $history['transferred_at'] ?? 0;
            echo '<tr>';
            foreach ([$peer,$dns['state'] ?? '—',$date($dns['retry_at'] ?? 0),$active['role'] ?? '—',
                $active['queued'] ?? 0,$active['outstanding'] ?? 0,$date($times['received'] ?? 0),$date($times['sent'] ?? 0)] as $value) {
                echo '<td>' . esc_html((string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</table>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>' . esc_html__('FBB Recovery Review', 'anything-goes-bbs') . '</h1>';
        if (isset($_GET['resolved'])) {
            echo (string) $_GET['resolved'] === '1'
                ? '<div class="notice notice-success"><p>' . esc_html__('The reviewed record was resolved.', 'anything-goes-bbs') . '</p></div>'
                : '<div class="notice notice-error"><p>' . esc_html__('The record changed, is active, or could not be resolved. Refresh the review and inspect it again.', 'anything-goes-bbs') . '</p></div>';
        }
        self::health();
        try { $rows = CM_FIDO_FBB_Recovery_DB::listRecent(); $bids = CM_FIDO_FBB_Recovery_DB::listReceivingBids(); }
        catch (Throwable $error) { $rows = null; $bids = null; }
        if (!is_array($rows) || !is_array($bids)) {
            echo '<p>' . esc_html__('FBB recovery records are unavailable. Check the database schema and worker log.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        echo '<p>' . esc_html__('Unresolved claims and send intents block automatic replay or cleanup. Review receiving BIDs first, then send outcomes and frame claims, and discard a checkpoint only after its related BIDs and claims are resolved. Resolutions are recorded with your account and note. The active receiver lock must be free.', 'anything-goes-bbs') . '</p>';
        echo '<h2>' . esc_html__('Retained claims, checkpoints and send intents', 'anything-goes-bbs') . '</h2>';
        if ($rows === []) echo '<p>' . esc_html__('No retained recovery records.', 'anything-goes-bbs') . '</p>';
        else echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Peer / record', 'anything-goes-bbs') . '</th><th>' . esc_html__('State', 'anything-goes-bbs') . '</th><th>' . esc_html__('Updated', 'anything-goes-bbs') . '</th><th>' . esc_html__('Review and resolution', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $type = (string) ($row['record_type'] ?? '');
            $state = (string) ($row['state'] ?? '');
            echo '<tr><td><strong>' . esc_html((string) ($row['peer'] ?? '')) . '</strong><br>' . esc_html($type) . '<br>';
            if (($row['frame_id'] ?? '') !== '') echo esc_html__('Frame: ', 'anything-goes-bbs') . esc_html((string) $row['frame_id']) . '<br>';
            if (($row['owner_session'] ?? '') !== '') echo esc_html__('Session: ', 'anything-goes-bbs') . esc_html((string) $row['owner_session']) . '<br>';
            if ((int) ($row['sequence_no'] ?? 0) > 0) echo esc_html__('Send sequence: ', 'anything-goes-bbs') . (int) $row['sequence_no'] . '<br>';
            if (isset($row['checkpoint_phase'])) echo esc_html__('Checkpoint phase: ', 'anything-goes-bbs') . esc_html((string) $row['checkpoint_phase']) . '<br>' . esc_html__('Pending frames: ', 'anything-goes-bbs') . (int) ($row['checkpoint_pending_frames'] ?? 0) . '<br>';
            if (isset($row['intent_frame_count'])) echo esc_html__('Frames in intent snapshot: ', 'anything-goes-bbs') . (int) $row['intent_frame_count'] . '<br>';
            if (!empty($row['record_corrupt'])) echo '<strong>' . esc_html__('Record is corrupt; it remains blocked.', 'anything-goes-bbs') . '</strong><br>';
            echo '</td><td>' . esc_html($state) . '<br>' . esc_html((string) ($row['resolution'] ?? '')) . '</td><td>' . esc_html((string) ($row['updated_at'] ?? '')) . '</td><td>';
            if ($state !== 'resolved' || (($row['record_type'] ?? '') === 'intent' && in_array(($row['resolution'] ?? ''), ['do_not_retry','accepted_by_link_queue'], true))) self::resolutionForm($row);
            else echo esc_html((string) ($row['resolution_note'] ?? ''));
            echo '</td></tr>';
        }
        if ($rows !== []) echo '</tbody></table>';
        echo '<h2>' . esc_html__('BIDs awaiting completion', 'anything-goes-bbs') . '</h2>';
        echo '<p>' . esc_html__('A receiving BID is retained until its inbound storage is committed. Resolution checks the storage tables again while holding the peer ownership lock. Retry authorization is refused if a stored record exists.', 'anything-goes-bbs') . '</p>';
        if ($bids === []) echo '<p>' . esc_html__('No receiving BIDs.', 'anything-goes-bbs') . '</p>';
        else {
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Peer and BID', 'anything-goes-bbs') . '</th><th>' . esc_html__('Message type / source', 'anything-goes-bbs') . '</th><th>' . esc_html__('Received', 'anything-goes-bbs') . '</th><th>' . esc_html__('Resolution', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
            foreach ($bids as $bid) {
                echo '<tr><td><strong>' . esc_html((string) $bid['source_map_peer']) . '</strong><br>' . esc_html((string) $bid['bid_key']) . '</td><td>' . esc_html((string) $bid['message_type']) . '<br>' . esc_html((string) $bid['source_bbs']) . '</td><td>' . esc_html((string) $bid['received_at']) . '</td><td>';
                self::bidResolutionForm($bid);
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    private static function resolutionForm(array $row): void
    {
        $type = (string) ($row['record_type'] ?? '');
        $choices = [
            'claim'=>['confirmed_stored'=>__('Confirm message already stored; keep frame from replay.', 'anything-goes-bbs'), 'retry_authorized'=>__('Authorize a later retry after confirming no storage occurred.', 'anything-goes-bbs')],
            'intent'=>['confirmed_not_sent'=>__('Confirm the send was not accepted; a later retry remains explicit.', 'anything-goes-bbs'), 'do_not_retry'=>__('Keep blocking further sends while the outcome is unknown.', 'anything-goes-bbs')],
            'checkpoint'=>['checkpoint_discarded'=>__('Discard this checkpoint after reviewing related claims and BIDs.', 'anything-goes-bbs')],
        ][$type] ?? [];
        if ($type === 'intent' && in_array(($row['resolution'] ?? ''), ['do_not_retry','accepted_by_link_queue'], true)) {
            $choices = ['confirmed_not_sent'=>__('Independent evidence confirms the remote message was not accepted; permit future retry.', 'anything-goes-bbs')];
        }
        if ($choices === []) { echo esc_html__('No resolution is available for this record type.', 'anything-goes-bbs'); return; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_fbb_recovery_resolve"><input type="hidden" name="record_id" value="' . esc_attr((string) $row['record_id']) . '"><input type="hidden" name="record_version" value="' . (int) $row['version'] . '">';
        wp_nonce_field('cm_fido_fbb_recovery_resolve');
        echo '<label>' . esc_html__('Decision', 'anything-goes-bbs') . ' <select required name="resolution">';
        foreach ($choices as $value => $label) echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
        echo '</select></label><br><label>' . esc_html__('Operator note', 'anything-goes-bbs') . '<br><textarea name="resolution_note" rows="2" maxlength="2000" required></textarea></label><br><button class="button button-secondary" type="submit">' . esc_html__('Record resolution', 'anything-goes-bbs') . '</button></form>';
    }

    private static function bidResolutionForm(array $row): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_fbb_bid_resolve"><input type="hidden" name="peer" value="' . esc_attr((string) $row['source_map_peer']) . '"><input type="hidden" name="bid" value="' . esc_attr((string) $row['bid_key']) . '">';
        wp_nonce_field('cm_fido_fbb_bid_resolve');
        echo '<label>' . esc_html__('Decision', 'anything-goes-bbs') . ' <select required name="bid_decision"><option value="confirm_existing_storage">' . esc_html__('Confirm the matching stored record', 'anything-goes-bbs') . '</option><option value="authorize_retry">' . esc_html__('Authorize retry after confirming no stored record', 'anything-goes-bbs') . '</option></select></label><br><label>' . esc_html__('Operator note', 'anything-goes-bbs') . '<br><textarea name="resolution_note" rows="2" maxlength="2000" required></textarea></label><br><button class="button button-secondary" type="submit">' . esc_html__('Resolve BID', 'anything-goes-bbs') . '</button></form>';
    }
}
