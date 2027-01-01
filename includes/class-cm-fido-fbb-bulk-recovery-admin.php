<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-retire-receiver.php';

final class CM_FIDO_FBB_Bulk_Recovery_Admin
{
    public const ACTION = 'cm_fido_fbb_bulk_recovery';
    private const FORM = 'cm-fido-fbb-bulk';
    private const LIMIT = 50;

    private static function url(array $view): string
    {
        return add_query_arg(['page'=>'cm-fido-fbb-recovery', 'bbs_section'=>'maintenance'] + $view, admin_url('admin.php')) . '#' . self::FORM;
    }

    private static function key(int $actor): string
    {
        return 'cm_fido_fbb_bulk_' . $actor;
    }

    private static function decision(array $row, string $operation): string
    {
        if ($operation === 'archive') {
            return $row['record_type'] === 'spool' && $row['state'] === 'unclaimed' ? 'archive_frame' : '';
        }
        return match ($row['record_type']) {
            'outbound' => in_array($row['state'], ['offered','payload','queued','link_ack'], true) ? 'retry_authorized' : '',
            'claim' => $row['state'] === 'claimed' && $row['resolution'] === '' ? 'retry_authorized' : '',
            'intent' => $row['state'] === 'uncertain' || $row['resolution'] === 'do_not_retry' ? 'confirmed_not_sent' : '',
            'checkpoint' => $row['state'] === 'current' ? 'checkpoint_discarded' : '',
            default => '',
        };
    }

    public static function checkbox(array $row): void
    {
        if (self::decision($row, 'reprocess') === '' && self::decision($row, 'archive') === '') return;
        echo '<input type="checkbox" data-fbb-bulk-record form="' . esc_attr(self::FORM) . '" name="records[]" value="'
            . esc_attr($row['record_id'] . ':' . $row['version']) . '" aria-label="'
            /* translators: 1: recovery record type, 2: peer callsign. */
            . esc_attr(sprintf(__('Select %1$s record for %2$s', 'anything-goes-bbs'), $row['record_type'], $row['peer'])) . '">';
    }

    public static function controls(array $view): void
    {
        $batch = get_transient(self::key(get_current_user_id()));
        wp_enqueue_script('cm-fido-fbb-bulk-recovery', CM_FIDO_URL . 'assets/cm-fido-fbb-bulk-recovery.js', [], CM_FIDO_VERSION, true);
        echo '<form id="' . esc_attr(self::FORM) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<h2>' . esc_html__('Bulk recovery', 'anything-goes-bbs') . '</h2>';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        foreach ($view as $key => $value) {
            echo '<input type="hidden" name="view_' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        }
        if (is_array($batch)) self::summary($batch);
        echo '<label>' . esc_html__('Scope', 'anything-goes-bbs') . ' <select name="scope">'
            . '<option value="all">' . esc_html__('All open records matching the filter, across all pages', 'anything-goes-bbs') . '</option>'
            . '<option value="selected">' . esc_html__('Checked records on this page', 'anything-goes-bbs') . '</option>'
            . '</select></label> <label>' . esc_html__('Action', 'anything-goes-bbs') . ' <select name="operation">'
            . '<option value="archive">' . esc_html__('Archive and clear receiver holds', 'anything-goes-bbs') . '</option>'
            . '<option value="reprocess">' . esc_html__('Reprocess or retry', 'anything-goes-bbs') . '</option>'
            . '</select></label> <button name="step" value="preview" class="button">'
            . esc_html__('Preview bulk action', 'anything-goes-bbs') . '</button> <a href="'
            . esc_url(CM_FIDO_Packet_Bulletins::spool_url(['archived'=>1])) . '">'
            . esc_html__('Delete archived spool files', 'anything-goes-bbs') . '</a></form>';
    }

    private static function summary(array $batch): void
    {
        echo '<div class="notice notice-info inline">';
        echo '<details' . (count($batch['messages']) <= 10 ? ' open' : '') . '><summary>'
            . esc_html__('Preview or results by record', 'anything-goes-bbs') . '</summary>';
        foreach ($batch['messages'] as $message) echo '<p>' . esc_html($message) . '</p>';
        echo '</details>';
        if (isset($batch['jobs'])) {
            /* translators: %d: number of eligible recovery operations in the preview. */
            echo '<p>' . esc_html(sprintf(__('%d eligible recovery actions.', 'anything-goes-bbs'), count($batch['jobs']))) . '</p>';
        }
        if (isset($batch['completed'], $batch['total'])) {
            /* translators: 1: completed count, 2: previewed count. */
            echo '<p>' . esc_html(sprintf(__('%1$d of %2$d previewed recovery actions completed.', 'anything-goes-bbs'), $batch['completed'], $batch['total'])) . '</p>';
        }
        if (!empty($batch['jobs'])) {
            $archive = $batch['operation'] === 'archive';
            echo '<p>' . esc_html($archive
                ? __('Clear the listed receiver holds and start fresh on the next poll. Old frames will stay out of replay.', 'anything-goes-bbs')
                : __('Confirm only after verifying the selected work did not reach the recipient or get saved. The worker can then retry eligible traffic.', 'anything-goes-bbs')) . '</p>';
            echo '<input type="hidden" name="token" value="' . esc_attr($batch['token']) . '">';
            echo '<p><label>' . esc_html__('Optional note for this batch', 'anything-goes-bbs')
                . ' <input name="note" type="text" class="regular-text" maxlength="2000"></label> '
                . '<button name="step" value="apply" class="button button-primary">'
                . esc_html($archive ? __('Confirm archive and clear', 'anything-goes-bbs') : __('Confirm retry', 'anything-goes-bbs')) . '</button></p>';
        }
        echo '</div>';
    }

    public static function request(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Administrator access required.', 'anything-goes-bbs'));
        check_admin_referer(self::ACTION);
        $actor = get_current_user_id();
        $key = self::key($actor);
        $step = sanitize_key(wp_unslash($_POST['step'] ?? ''));
        $view = [
            'peer' => sanitize_text_field(wp_unslash($_POST['view_peer'] ?? '')),
            'bid' => sanitize_text_field(wp_unslash($_POST['view_bid'] ?? '')),
            'history' => absint($_POST['view_history'] ?? 0) === 1 ? 1 : 0,
        ];
        try {
            if ($step === 'preview') {
                $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each selected ID and version is strictly validated in preview().
                $selected = wp_unslash($_POST['records'] ?? []);
                $scope = sanitize_key(wp_unslash($_POST['scope'] ?? 'selected'));
                $result = $scope === 'all' && empty($selected)
                    ? self::previewQueue($operation, $actor, CM_FIDO_AXIP_Inventory::ROOT, $view['peer'], $view['bid'])
                    : self::preview($operation, is_array($selected) ? $selected : [], $actor, CM_FIDO_AXIP_Inventory::ROOT);
            } elseif ($step === 'apply') {
                $preview = get_transient($key);
                $token = sanitize_key(wp_unslash($_POST['token'] ?? ''));
                $note = trim(sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')));
                if (!is_array($preview) || empty($preview['jobs']) || $token !== $preview['token']) {
                    throw new RuntimeException(__('This preview expired or changed. Preview again.', 'anything-goes-bbs'));
                }
                if ($note === '') $note = $preview['operation'] === 'archive'
                    ? __('Operator chose to archive the reviewed records and clear the receiver holds.', 'anything-goes-bbs')
                    : __('Operator confirmed the reviewed work did not complete and authorized a retry.', 'anything-goes-bbs');
                if (strlen($note) > 2000) {
                    $preview['messages'][] = __('Use 2,000 bytes or fewer for the operator note.', 'anything-goes-bbs');
                    $result = $preview;
                } else {
                    if (!delete_transient($key)) throw new RuntimeException(__('This preview has already been used.', 'anything-goes-bbs'));
                    $completed = 0;
                    $messages = self::apply($preview['jobs'], $note, $actor, CM_FIDO_AXIP_Inventory::ROOT, $completed);
                    $result = ['messages'=>array_merge($messages, $preview['excluded'] ?? []), 'completed'=>$completed, 'total'=>count($preview['jobs'])];
                }
            } else throw new RuntimeException(__('Invalid bulk recovery action.', 'anything-goes-bbs'));
        } catch (Throwable $error) {
            $result = ['messages'=>[$error->getMessage()]];
        }
        set_transient($key, $result, 15 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url($view));
        exit;
    }

    /** Snapshot only the selected ledger versions, then preview complete receiver sessions. */
    public static function preview(string $operation, array $selected, int $actor, string $root): array
    {
        global $wpdb;
        if (!user_can($actor, 'manage_options') || !in_array($operation, ['archive','reprocess'], true)
            || $selected === [] || count($selected) > self::LIMIT) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
            throw new RuntimeException(__('Select up to 50 recovery records and a bulk action.', 'anything-goes-bbs'));
        }
        $versions = [];
        foreach ($selected as $item) {
            if (!is_string($item) || !preg_match('/\A([a-f0-9]{64}):([1-9][0-9]*)\z/', $item, $match)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
                throw new RuntimeException(__('Invalid recovery selection.', 'anything-goes-bbs'));
            }
            $versions[$match[1]] = $match[2];
        }
        $holders = implode(',', array_fill(0, count($versions), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the generated list of %s placeholders is interpolated. Bind one validated ID per placeholder.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The placeholder list is generated locally and all selected IDs are prepared.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT record_id, record_type, peer, frame_id, state, resolution, version
            FROM %i WHERE record_id IN ($holders) ORDER BY peer,record_id", CM_FIDO_FBB_Recovery_DB::table(), ...array_keys($versions)), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) !== count($versions)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
            throw new RuntimeException(__('Some selected records changed. Refresh and preview again.', 'anything-goes-bbs'));
        }
        foreach ($rows as $row) {
            if ((string) $row['version'] !== $versions[$row['record_id']]) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
                throw new RuntimeException(__('Some selected records changed. Refresh and preview again.', 'anything-goes-bbs'));
            }
        }
        return self::plan($operation, $rows, $actor, $root);
    }

    /** Read the open ledger across all pages. Scheduled work uses a fixed minimum age. */
    public static function previewQueue(string $operation, int $actor, string $root, string $peer = '', string $bid = '', ?string $cutoff = null): array
    {
        global $wpdb;
        if (!user_can($actor, 'manage_options') || !in_array($operation, ['archive','reprocess'], true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
            throw new RuntimeException(__('Invalid bulk recovery action.', 'anything-goes-bbs'));
        }
        if ($operation === 'reprocess' && $cutoff !== null) {
            // An unattended run cannot confirm send outcomes. Check receiving reservations only.
            return self::addReceivingJobs(self::plan($operation, [], $actor, $root), $peer, $bid, $cutoff);
        }
        $rows = [];
        $cursor = '';
        $asOf = $cutoff ?? gmdate('Y-m-d H:i:s');
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read exact current versions of queued recovery work across all pages.
            $page = $wpdb->get_results($wpdb->prepare("SELECT record_id,record_type,peer,frame_id,state,resolution,version,
                    CASE WHEN record_type='checkpoint' THEN payload END AS checkpoint
                FROM %i WHERE record_id>%s AND (%s='' OR peer=%s) AND (%s='' OR frame_id=%s) AND updated_at<=%s
                AND ((record_type='claim' AND state='claimed') OR (record_type='intent' AND (state='uncertain' OR (state='resolved' AND resolution='do_not_retry')))
                OR (record_type='outbound' AND state IN ('offered','payload','queued','link_ack'))
                OR (record_type='checkpoint' AND state='current' AND %s='reprocess') OR (record_type='spool' AND state='unclaimed'))
                ORDER BY record_id LIMIT 200", CM_FIDO_FBB_Recovery_DB::table(), $cursor, strtoupper($peer), strtoupper($peer),
                strtoupper($bid), strtoupper($bid), $asOf, $operation), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($page)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
                throw new RuntimeException(__('FBB recovery queue is unavailable.', 'anything-goes-bbs'));
            }
            foreach ($page as $row) {
                $cursor = $row['record_id'];
                if ($row['record_type'] === 'checkpoint') {
                    $state = json_decode($row['checkpoint'], true);
                    if (is_array($state) && ($state['peer'] ?? '') === $row['peer'] && is_string($state['phase'] ?? null)
                        && ($state['pending_queue_ids'] ?? null) === [] && empty($state['receiving']) && empty($state['proposals'])
                        && empty($state['line_buffer']) && empty($state['binary_payload_base64'])) continue;
                }
                unset($row['checkpoint']);
                $rows[] = $row;
            }
        } while (count($page) === 200);
        $batch = self::plan($operation, $rows, $actor, $root, $cutoff);
        return $operation === 'reprocess' ? self::addReceivingJobs($batch, $peer, $bid, $asOf) : $batch;
    }

    private static function addReceivingJobs(array $batch, string $peer, string $bid, string $cutoff): array
    {
        foreach (CM_FIDO_FBB_Recovery_DB::listReceivingBids(0, 0, strtoupper($peer), strtoupper($bid)) as $receiving) {
            if ($receiving['source_map_peer'] === '' || $receiving['storage_id'] !== null || $receiving['updated_at'] > $cutoff) continue;
            $batch['jobs'][] = ['record_type'=>'receiving_bid', 'decision'=>'retry_receiving_bid',
                'peer'=>$receiving['source_map_peer'], 'frame_id'=>$receiving['bid_key'], 'expected'=>$receiving];
            /* translators: 1: peer callsign, 2: bulletin or message ID. */
            $batch['messages'][] = sprintf(__('%1$s · %2$s · Retry only if WordPress finds no stored message.', 'anything-goes-bbs'),
                $receiving['source_map_peer'], $receiving['bid_key']);
        }
        return $batch;
    }

    private static function plan(string $operation, array $rows, int $actor, string $root, ?string $cutoff = null): array
    {
        $jobs = $messages = $groups = $excluded = [];
        foreach ($rows as $row) {
            $peer = $row['peer'];
            $decision = self::decision($row, $operation);
            if ($decision !== '') {
                $jobs[] = ['decision'=>$decision] + $row;
                $messages[] = "$peer · {$row['record_type']} · {$row['frame_id']} · $decision";
            } elseif ($operation === 'archive' && in_array($row['record_type'], ['claim','intent','checkpoint'], true)) {
                $groups[$peer][$row['record_id']] = (string) $row['version'];
            } else {
                $excluded[] = "$peer · {$row['record_type']} · {$row['frame_id']} · " . __('Skipped for this action.', 'anything-goes-bbs');
            }
        }
        foreach ($groups as $peer => $versions) {
            try {
                $claims = array_values(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer), static fn(array $row): bool =>
                    $row['record_type'] === 'claim' && $row['state'] === 'claimed'));
                if ($claims === []) throw new RuntimeException(__('No open receiver frame claim.', 'anything-goes-bbs'));
                $frame = $claims[0]['frame_id'];
                $preview = CM_FIDO_FBB_Retire_Receiver::run($peer, $frame, $root, null, '', $actor);
                $reviewed = array_column($preview['reviewed_records'], 'version', 'record_id');
                foreach ($versions as $id => $version) {
                    if ((string) ($reviewed[$id] ?? '') !== $version) {
                        throw new RuntimeException(__('The selected records do not match the reviewed session.', 'anything-goes-bbs'));
                    }
                }
                if ($cutoff !== null && array_filter($preview['reviewed_records'], static fn(array $row): bool => $row['updated_at'] > $cutoff)) {
                    throw new RuntimeException(__('Related receiver records are too recent for scheduled recovery.', 'anything-goes-bbs'));
                }
                $jobs[] = ['decision'=>'retire_receiver','peer'=>$peer,'frame_id'=>$frame,'token'=>$preview['preview_token']];
                /* translators: 1: peer callsign, 2: receiver session ID, 3: recovery records, 4: frames, 5: retained receiving BIDs. */
                $messages[] = sprintf(__('%1$s · archive session %2$s · %3$d recovery records · %4$d frames · %5$d receiving BIDs retained', 'anything-goes-bbs'),
                    $peer, $preview['session'], count($reviewed), count($preview['preserved_frames']), count($preview['receiving_bids_retained']));
                foreach ($preview['preserved_frames'] as $preserved) $messages[] = $preserved;
                foreach ($preview['missing_frames'] as $missing) {
                    /* translators: %s: frame ID. */
                    $messages[] = sprintf(__('Frame %s is absent from this spool. The recovery record will be saved. Any copy in a separate backup will stay there.', 'anything-goes-bbs'), $missing);
                }
            } catch (Throwable $error) {
                $excluded[] = "$peer · " . $error->getMessage();
            }
        }
        $messages = array_merge($messages, $excluded);
        return compact('operation','jobs','messages','excluded') + ['token'=>bin2hex(random_bytes(16))];
    }

    public static function apply(array $jobs, string $note, int $actor, string $root, ?int &$completed = null, ?callable $authorized = null): array
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The recovery page escapes messages at display time. Keep exceptions as plain text.
        if (!user_can($actor, 'manage_options')) throw new RuntimeException(__('Administrator access required.', 'anything-goes-bbs'));
        // Resolve receiver send outcomes before claims, then checkpoints after their claims.
        $order = ['receiving_bid'=>0,'intent'=>1,'claim'=>2,'checkpoint'=>3,'outbound'=>4];
        usort($jobs, static fn(array $a, array $b): int =>
            ($order[$a['record_type'] ?? ''] ?? 4) <=> ($order[$b['record_type'] ?? ''] ?? 4));
        $messages = [];
        $completed = 0;
        foreach ($jobs as $job) {
            if ($authorized !== null && !$authorized()) {
                $messages[] = __('Stopped because the recovery schedule changed.', 'anything-goes-bbs');
                break;
            }
            $label = "{$job['peer']} · {$job['frame_id']}";
            try {
                if ($job['decision'] === 'retire_receiver') {
                    $result = CM_FIDO_FBB_Retire_Receiver::run($job['peer'], $job['frame_id'], $root, $job['token'], $note, $actor);
                    /* translators: %s: recovery archive ID. */
                    $messages[] = "$label · " . sprintf(__('Archived receiver evidence %s.', 'anything-goes-bbs'), $result['archive_id']);
                    ++$completed;
                    continue;
                }
                $resolved = $job['decision'] === 'retry_receiving_bid'
                    ? CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($job['peer'], $job['frame_id'], 'authorize_retry', $note, $actor, $job['expected'])
                    : CM_FIDO_FBB_Recovery_DB::resolve($job['record_id'], (int) $job['version'], $job['decision'], $note, $actor);
                if ($resolved) {
                    ++$completed;
                    $messages[] = "$label · {$job['record_type']} · {$job['decision']}";
                } else {
                    $messages[] = "$label · " . __('Skipped. Record changed, is active, or needs separate review.', 'anything-goes-bbs');
                }
            } catch (Throwable $error) {
                $messages[] = "$label · " . $error->getMessage();
            }
        }
        return $messages;
    }
}
