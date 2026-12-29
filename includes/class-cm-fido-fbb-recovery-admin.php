<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__.'/class-cm-fido-axip-inventory.php';
require_once __DIR__.'/class-cm-fido-axip-bulk.php';
require_once __DIR__.'/class-cm-fido-axip-partners.php';
require_once __DIR__.'/class-cm-fido-axip-maintenance-admin.php';
require_once __DIR__.'/class-cm-fido-fbb-bulk-recovery-admin.php';

/** Authorized WordPress view and explicit resolution for retained FBB records. */
final class CM_FIDO_FBB_Recovery_Admin
{
    /** Export only numeric counters. Omit peers, addresses, routes, messages and notes. */
    public static function summary(array $snapshot): array
    {
        $data = $snapshot['axip'] ?? [];
        $summary = ['published_at'=>(int)($snapshot['published_at'] ?? 0)];
        foreach (['memory','uptime','pressure','loop_peak_ms','reader_ms','udp_drops','cpu_seconds',
            'publisher_errors','maintenance_errors','selection_errors','storage_errors','free_bytes'] as $key) {
            $summary[$key] = is_numeric($data[$key] ?? null) ? (float)$data[$key] : null;
        }
        foreach (['files','bytes'] as $key) $summary['spool_'.$key] = (int)($data['spool'][$key] ?? 0);
        foreach (['starts','failures'] as $key) $summary['receiver_'.$key] = (int)($data['receiver'][$key] ?? 0);
        return $summary;
    }

    public static function download(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Administrator access required.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_axip_summary');
        nocache_headers();
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="axip-health.json"');
        echo wp_json_encode(self::summary((array)get_option('cm_fido_packet_forwarding_status',[])));
        exit;
    }

    public static function control(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Administrator access required.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_axip_control');
        require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-data.php';
        $ok = CM_FIDO_Packet_Sysop::dashboardAction(sanitize_key($_POST['operation'] ?? ''),
            strtoupper(sanitize_text_field(wp_unslash($_POST['peer'] ?? ''))),get_current_user_id());
        wp_safe_redirect(add_query_arg(['page'=>'cm-fido-fbb-recovery','queued'=>(int)$ok],admin_url('admin.php')));
        exit;
    }

    private static function controls(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        if (isset($_GET['queued'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
            echo '<p>' . esc_html(!empty($_GET['queued']) ? __('Requested. Refresh for the worker result.', 'anything-goes-bbs')
                : __('Request rejected. Check sysop access, callsign, pending actions and restart policy.', 'anything-goes-bbs')) . '</p>';
        }
        $result = get_option('cm_fido_packet_node_result',[]);
        if (!empty($result['message'])) echo '<p>' . esc_html__('Last Port 1 action', 'anything-goes-bbs') . ' '
            . esc_html(gmdate('c',(int)$result['time']) . ' ' . $result['message']) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_axip_control">';
        wp_nonce_field('cm_fido_axip_control');
        echo '<label>' . esc_html__('MAP callsign or poll partner', 'anything-goes-bbs') . ' <input name="peer" maxlength="9"></label> <select name="operation">';
        foreach (['refresh_dns'=>'Refresh DNS','forward_now'=>'Poll partner','disconnect_idle'=>'Disconnect idle link',
            'connect_idle'=>'Connect idle link','recycle_receiver'=>'Recycle idle direct receiver','stoproute'=>'Suspend MAP and disconnect',
            'startroute'=>'Resume MAP','restart_axip'=>'Restart worker when idle'] as $key=>$label) {
            echo '<option value="' . esc_attr($key) . '">' . esc_html($label) . '</option>';
        }
        echo '</select> <button class="button">' . esc_html__('Request action', 'anything-goes-bbs') . '</button></form>';
    }

    public static function menu(): void
    {
        global $pagenow;
        // Redirect former Tools bookmarks before WordPress checks the old page hook.
        if ($pagenow === 'tools.php' && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET'
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
            && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) === 'cm-fido-fbb-recovery' && current_user_can('manage_options')) {
            $args = ['page' => 'cm-fido-fbb-recovery'];
            foreach (['peer', 'bid', 'pending', 'paged', 'queued', 'resolved'] as $key) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
                if (isset($_GET[$key]) && is_string($_GET[$key])) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
                    $args[$key] = rawurlencode(sanitize_text_field(wp_unslash($_GET[$key])));
                }
            }
            wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
            exit;
        }

        if ($pagenow === 'tools.php' && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET'
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
            && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) === 'cm-fido-axip-spool' && current_user_can('manage_options')) {
            wp_safe_redirect(CM_FIDO_Packet_Bulletins::spool_url([
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
                'archived' => (int) !empty($_GET['archived']),
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
                'cm_fido_axip_page' => max(1, absint($_GET['paged'] ?? 1)),
            ]));
            exit;
        }
        add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('FBB Recovery', 'anything-goes-bbs'), __('FBB Recovery', 'anything-goes-bbs'),
            'manage_options', 'cm-fido-fbb-recovery', [self::class, 'render']);
    }

    public static function moveFrame(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Administrator access required.', 'anything-goes-bbs'));
        $id=sanitize_text_field(wp_unslash($_POST['frame'] ?? ''));
        $digest=sanitize_text_field(wp_unslash($_POST['digest'] ?? ''));
        $restore=sanitize_key(wp_unslash($_POST['operation'] ?? ''))==='restore';
        check_admin_referer('cm_fido_spool_'.$id.$digest.(int)$restore);
        try {
            $ok=CM_FIDO_AXIP_Inventory::move(CM_FIDO_AXIP_Inventory::ROOT,$id,$digest,$restore,get_current_user_id());
        } catch (Throwable $error) { $ok=false; }
        wp_safe_redirect(CM_FIDO_Packet_Bulletins::spool_url([
            'archived' => (int) $restore, 'moved' => (int) $ok,
            'cm_fido_axip_page' => max(1, absint($_POST['cm_fido_axip_page'] ?? 1)),
        ]));
        exit;
    }

    public static function resolve(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not authorized to resolve FBB recovery state.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_fbb_recovery_resolve');
        $id = sanitize_text_field(wp_unslash($_POST['record_id'] ?? ''));
        $version = absint($_POST['record_version'] ?? 0);
        $resolution = sanitize_key((string) ($_POST['resolution'] ?? ''));
        $note = sanitize_textarea_field(wp_unslash($_POST['resolution_note'] ?? ''));
        $ok = false;
        try {
            $ok = CM_FIDO_FBB_Recovery_DB::resolve($id, $version, $resolution, $note, get_current_user_id());
        } catch (Throwable $error) {
            $ok = false;
        }
        $target = add_query_arg(['page'=>'cm-fido-fbb-recovery','resolved'=>$ok ? '1' : '0'], admin_url('admin.php'));
        wp_safe_redirect($target);
        exit;
    }

    public static function resolveBid(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not authorized to resolve FBB BID state.', 'anything-goes-bbs'));
        check_admin_referer('cm_fido_fbb_bid_resolve');
        $peer = strtoupper(sanitize_text_field(wp_unslash($_POST['peer'] ?? '')));
        $bid = strtoupper(sanitize_text_field(wp_unslash($_POST['bid'] ?? '')));
        $decision = sanitize_key((string) ($_POST['bid_decision'] ?? ''));
        $note = sanitize_textarea_field(wp_unslash($_POST['resolution_note'] ?? ''));
        try { $ok = CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($peer, $bid, $decision, $note, get_current_user_id()); }
        catch (Throwable $error) { $ok = false; }
        $target = add_query_arg(['page'=>'cm-fido-fbb-recovery','resolved'=>$ok ? '1' : '0'], admin_url('admin.php'));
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
        self::controls();
        echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=cm_fido_axip_summary'),
            'cm_fido_axip_summary')) . '">' . esc_html__('Download anonymous counters', 'anything-goes-bbs') . '</a></p>';
        $inventory = $recovery['inventory'] ?? [];
        $stats = [
            __('Pre-payload offers released at startup', 'anything-goes-bbs') => $recovery['offers_released'] ?? '—',
            __('Interrupted outbound BIDs released at startup', 'anything-goes-bbs') => $recovery['outbound_retries_released'] ?? '—',
            __('Startup inventory · present / verified archive / missing / review', 'anything-goes-bbs') =>
                implode(' / ',array_map(static fn($field)=>$inventory[$field] ?? '—',['present','archive_verified','missing','review'])),
            __('Plugin version / uptime in seconds', 'anything-goes-bbs') => ($data['version'] ?? '—') . ' / ' . ($data['uptime'] ?? '—'),
            __('Parent memory / blocked queue writes', 'anything-goes-bbs') => size_format($data['memory'] ?? 0) . ' / ' . ($data['pressure'] ?? 0),
            __('Outbound attempts awaiting completion', 'anything-goes-bbs') => $pending['outbound'] ?? 0,
            __('Parent CPU seconds / kernel UDP drops', 'anything-goes-bbs') => ($data['cpu_seconds'] ?? '—') . ' / ' . ($data['udp_drops'] ?? '—'),
            __('Maintenance errors', 'anything-goes-bbs') => $data['maintenance_errors'] ?? 0,
            __('Status publisher errors', 'anything-goes-bbs') => $data['publisher_errors'] ?? 0,
            __('Recovered outbound receipts / archived frames', 'anything-goes-bbs') => ($recovery['outbound_repaired'] ?? 0) . ' / ' . ($recovery['archived'] ?? 0),
            __('Configuration reader duration (ms)', 'anything-goes-bbs') => $data['reader_ms'] ?? '—',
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
        echo '</table><div style="overflow-x:auto"><table class="widefat striped"><tr>';
        foreach (['Peer','DNS','Retry UTC','Role','Queued','Outstanding','Last receive UTC','Last send UTC','Link','VS / VA / VR','ACK pending','Queued bytes / age (s)','FBB phase / mode','Remote SID','Cooldown UTC'] as $header) {
            echo '<th>' . esc_html($header) . '</th>';
        }
        echo '</tr>';
        foreach (($data['stations'] ?? []) + $data['dns'] + ($pool['active'] ?? []) as $peer => $_) {
            $station = $data['stations'][$peer] ?? [];
            $active = $pool['active'][$peer] ?? [];
            $dns = $data['dns'][$peer] ?? [];
            $history = $snapshot['history'][$peer] ?? [];
            $times = $data['transfers'][$peer] ?? [];
            if (isset($history['direction'])) $times[$history['direction']] ??= $history['transferred_at'] ?? 0;
            echo '<tr>';
            foreach ([$peer,$dns['state'] ?? '—',$date($dns['retry_at'] ?? 0),$active['role'] ?? '—',
                $active['queued'] ?? 0,$active['outstanding'] ?? 0,$date($times['received'] ?? 0),$date($times['sent'] ?? 0),
                !empty($station['suspended']) ? 'suspended' : ($station['state'] ?? '—'),
                sprintf('%d / %d / %d',$station['vs'] ?? 0,$station['va'] ?? 0,$station['vr'] ?? 0),
                !empty($station['ack_pending']) ? 'yes' : 'no',
                (($station['application_bytes'] ?? 0)+($station['pending'] ?? 0)) . ' / ' . max($station['age'] ?? 0,$station['queue_age'] ?? 0),
                ($station['phase'] ?? '') . ' ' . ($station['mode'] ?? ''),$station['sid'] ?? '',$date($station['retry'] ?? 0)] as $value) {
                echo '<td>' . esc_html((string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</table></div>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>' . esc_html__('FBB Recovery Review', 'anything-goes-bbs') . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        if (isset($_GET['resolved'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
            echo sanitize_key(wp_unslash($_GET['resolved'])) === '1'
                ? '<div class="notice notice-success"><p>' . esc_html__('The reviewed record was resolved.', 'anything-goes-bbs') . '</p></div>'
                : '<div class="notice notice-error"><p>' . esc_html__('The record changed, is active, or could not be resolved. Refresh the review and inspect it again.', 'anything-goes-bbs') . '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $page = max(1,min(100000,absint($_GET['paged'] ?? 1)));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $peer = strtoupper(sanitize_text_field(wp_unslash($_GET['peer'] ?? '')));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $bid = strtoupper(sanitize_text_field(wp_unslash($_GET['bid'] ?? '')));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $history = !empty($_GET['history']) && empty($_GET['pending']);
        echo '<form method="get"><input type="hidden" name="page" value="cm-fido-fbb-recovery"><input type="hidden" name="bbs_section" value="maintenance">'
            . '<label>' . esc_html__('Peer', 'anything-goes-bbs') . ' <input name="peer" value="' . esc_attr($peer) . '"></label> '
            . '<label>' . esc_html__('BID', 'anything-goes-bbs') . ' <input name="bid" value="' . esc_attr($bid) . '"></label> '
            . '<label><input type="checkbox" name="history" value="1" ' . checked($history, true, false) . '> '
            . esc_html__('Include recovery history', 'anything-goes-bbs') . '</label> <button class="button">' . esc_html__('Filter', 'anything-goes-bbs') . '</button></form>';
        CM_FIDO_FBB_Bulk_Recovery_Admin::controls(['peer'=>$peer, 'bid'=>$bid, 'history'=>(int) $history]);
        CM_FIDO_Queue_Schedule::controls('fbb');
        echo '<details><summary>' . esc_html__('Port 1 worker health and controls', 'anything-goes-bbs') . '</summary>';
        self::health();
        echo '</details>';
        try {
            $rows = CM_FIDO_FBB_Recovery_DB::listRecent(51,50*($page-1),$peer,$bid,!$history);
            $bids = CM_FIDO_FBB_Recovery_DB::listReceivingBids(51,50*($page-1),$peer,$bid);
            if ($page > 1) echo '<a href="' . esc_url(add_query_arg('paged',$page-1)) . '">Previous</a> ';
            if (max(count($rows),count($bids)) > 50) echo '<a href="' . esc_url(add_query_arg('paged',$page+1)) . '">Next</a>';
            $rows = array_slice($rows,0,50);
            $bids = array_slice($bids,0,50);
        }
        catch (Throwable $error) { $rows = null; $bids = null; }
        if (!is_array($rows) || !is_array($bids)) {
            echo '<p>' . esc_html__('FBB recovery records are unavailable. Check the database schema and worker log.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        echo '<h2>' . esc_html($history ? __('Recovery records and history', 'anything-goes-bbs') : __('Open recovery records', 'anything-goes-bbs')) . '</h2>';
        if ($rows === []) echo '<p>' . esc_html__('No matching recovery records.', 'anything-goes-bbs') . '</p>';
        else echo '<table class="widefat striped"><thead><tr><th class="column-cb"><input type="checkbox" data-fbb-bulk-all aria-label="'
            . esc_attr__('Select all eligible recovery records on this page', 'anything-goes-bbs') . '"></th><th>'
            . esc_html__('Peer / record', 'anything-goes-bbs') . '</th><th>' . esc_html__('State', 'anything-goes-bbs') . '</th><th>' . esc_html__('Updated', 'anything-goes-bbs') . '</th><th>' . esc_html__('Review and resolution', 'anything-goes-bbs') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $type = (string) ($row['record_type'] ?? '');
            $state = (string) ($row['state'] ?? '');
            echo '<tr><td class="column-cb">';
            CM_FIDO_FBB_Bulk_Recovery_Admin::checkbox($row);
            echo '</td><td><strong>' . esc_html((string) ($row['peer'] ?? '')) . '</strong><br>' . esc_html($type) . '<br>';
            if (($row['frame_id'] ?? '') !== '') echo ($type === 'outbound' ? 'BID ' : esc_html__('Frame: ', 'anything-goes-bbs')) . esc_html((string) $row['frame_id']) . '<br>';
            if (($row['owner_session'] ?? '') !== '') echo esc_html__('Session: ', 'anything-goes-bbs') . esc_html((string) $row['owner_session']) . '<br>';
            if ((int) ($row['sequence_no'] ?? 0) > 0) echo esc_html__('Send sequence: ', 'anything-goes-bbs') . (int) $row['sequence_no'] . '<br>';
            if (!empty($row['bid_key'])) echo 'BID ' . esc_html($row['bid_key']) . '<br>';
            if (!empty($row['resolved_by'])) echo 'Operator #' . (int)$row['resolved_by'] . '<br>';
            if (isset($row['checkpoint_phase'])) echo esc_html__('Checkpoint phase: ', 'anything-goes-bbs') . esc_html((string) $row['checkpoint_phase']) . '<br>' . esc_html__('Pending frames: ', 'anything-goes-bbs') . (int) ($row['checkpoint_pending_frames'] ?? 0) . '<br>';
            if (isset($row['intent_frame_count'])) echo esc_html__('Frames in intent snapshot: ', 'anything-goes-bbs') . (int) $row['intent_frame_count'] . '<br>';
            if (!empty($row['record_corrupt'])) echo '<strong>' . esc_html__('Record is corrupt; it remains blocked.', 'anything-goes-bbs') . '</strong><br>';
            echo '</td><td>' . esc_html($state) . '<br>' . esc_html((string) ($row['resolution'] ?? '')) . '</td><td>' . esc_html((string) ($row['updated_at'] ?? '')) . '</td><td>';
            if ($state === 'held') {
                echo esc_html__('Held as evidence. New exchanges can continue.', 'anything-goes-bbs');
            } elseif ($state !== 'resolved' || (($row['record_type'] ?? '') === 'intent' && in_array(($row['resolution'] ?? ''), ['do_not_retry','accepted_by_link_queue'], true))) {
                echo '<details><summary>' . esc_html__('Review this record', 'anything-goes-bbs') . '</summary>';
                self::resolutionForm($row);
                echo '</details>';
            } else echo esc_html((string) ($row['resolution_note'] ?? ''));
            echo '</td></tr>';
        }
        if ($rows !== []) {
            echo '</tbody></table><p><button form="cm-fido-fbb-bulk" name="step" value="preview" class="button">'
                . esc_html__('Preview bulk action', 'anything-goes-bbs') . '</button></p>';
        }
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
            'spool'=>['archive_frame'=>__('Archive this exact unclaimed file on worker restart. No replay.', 'anything-goes-bbs')],
            'outbound'=>['confirmed_delivered'=>__('Independent evidence confirms remote delivery.', 'anything-goes-bbs'),
                'retry_authorized'=>__('Verified no remote delivery. Release this attempt for retry.', 'anything-goes-bbs')],
            'claim'=>['confirmed_stored'=>__('Confirm message already stored; keep frame from replay.', 'anything-goes-bbs'), 'retry_authorized'=>__('Authorize a later retry after confirming no storage occurred.', 'anything-goes-bbs')],
            'intent'=>['confirmed_not_sent'=>__('Confirm the send was not accepted; a later retry remains explicit.', 'anything-goes-bbs'), 'do_not_retry'=>__('Keep blocking further sends while the outcome is unknown.', 'anything-goes-bbs')],
            'restart'=>['checkpoint_discarded'=>__('Retire this retained binary prefix.', 'anything-goes-bbs')],
            'checkpoint'=>['checkpoint_discarded'=>__('Discard this checkpoint after reviewing related claims and BIDs.', 'anything-goes-bbs')],
        ][$type] ?? [];
        if ($type === 'outbound' && $row['state'] === 'remote_ack') {
            echo esc_html__('Remote acceptance recorded. Check the WordPress claim before restarting for reconciliation.', 'anything-goes-bbs');
            return;
        }
        if ($type === 'checkpoint' && !empty($row['restart_eligible'])) {
            $choices['keep_prefix'] = __('Retain binary prefix for a matching B1 or B2 proposal and retire this checkpoint.', 'anything-goes-bbs');
        }
        if ($type === 'intent' && in_array(($row['resolution'] ?? ''), ['do_not_retry','accepted_by_link_queue'], true)) {
            $choices = ['confirmed_not_sent'=>__('Independent evidence confirms the remote message was not accepted; permit future retry.', 'anything-goes-bbs')];
        }
        if ($choices === []) { echo esc_html__('No resolution is available for this record type.', 'anything-goes-bbs'); return; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="cm_fido_fbb_recovery_resolve"><input type="hidden" name="record_id" value="' . esc_attr((string) $row['record_id']) . '"><input type="hidden" name="record_version" value="' . (int) $row['version'] . '">';
        wp_nonce_field('cm_fido_fbb_recovery_resolve');
        echo '<label>' . esc_html__('Decision', 'anything-goes-bbs') . ' <select required name="resolution"><option value="">Choose a decision</option>';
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
