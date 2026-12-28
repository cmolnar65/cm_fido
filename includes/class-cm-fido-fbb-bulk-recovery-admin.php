<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-retire-receiver.php';

final class CM_FIDO_FBB_Bulk_Recovery_Admin
{
    public const ACTION = 'cm_fido_fbb_bulk_recovery';
    private const FORM = 'cm-fido-fbb-bulk';
    private const LIMIT = 50;

    private static function url(): string
    {
        return add_query_arg(['page'=>'cm-fido-fbb-recovery', 'bbs_section'=>'maintenance'], admin_url('admin.php')) . '#' . self::FORM;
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

    public static function controls(): void
    {
        $batch = get_transient(self::key(get_current_user_id()));
        wp_enqueue_script('cm-fido-fbb-bulk-recovery', CM_FIDO_URL . 'assets/cm-fido-fbb-bulk-recovery.js', [], CM_FIDO_VERSION, true);
        echo '<form id="' . esc_attr(self::FORM) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<h2>' . esc_html__('Bulk recovery', 'anything-goes-bbs') . '</h2>';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        if (is_array($batch)) self::summary($batch);
        echo '<label>' . esc_html__('Action', 'anything-goes-bbs') . ' <select name="operation">'
            . '<option value="archive">' . esc_html__('Archive receiver sessions', 'anything-goes-bbs') . '</option>'
            . '<option value="reprocess">' . esc_html__('Authorize reprocessing or retry', 'anything-goes-bbs') . '</option>'
            . '</select></label> <button name="step" value="preview" class="button">'
            . esc_html__('Preview selected records', 'anything-goes-bbs') . '</button> <a href="'
            . esc_url(CM_FIDO_Packet_Bulletins::spool_url(['archived'=>1])) . '">'
            . esc_html__('Delete archived spool files', 'anything-goes-bbs') . '</a></form>';
    }

    private static function summary(array $batch): void
    {
        echo '<div class="notice notice-info inline">';
        foreach ($batch['messages'] as $message) echo '<p>' . esc_html($message) . '</p>';
        if (!empty($batch['jobs'])) {
            echo '<p>' . esc_html($batch['operation'] === 'archive'
                ? __('Apply to preserve the listed receiver evidence and retire it from replay. Outbound attempts and receiving BIDs stay as they are.', 'anything-goes-bbs')
                : __('Apply only after confirming the selected work was not sent or stored. The worker can retry eligible traffic on a later exchange.', 'anything-goes-bbs')) . '</p>';
            echo '<input type="hidden" name="token" value="' . esc_attr($batch['token']) . '">';
            echo '<p><label>' . esc_html__('Operator note for this batch', 'anything-goes-bbs')
                . ' <input name="note" type="text" class="regular-text" maxlength="2000"></label> '
                . '<button name="step" value="apply" class="button button-primary">'
                . esc_html__('Apply this preview', 'anything-goes-bbs') . '</button></p>';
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
        try {
            if ($step === 'preview') {
                $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each selected ID and version is strictly validated in preview().
                $selected = wp_unslash($_POST['records'] ?? []);
                $result = self::preview($operation, is_array($selected) ? $selected : [], $actor, CM_FIDO_AXIP_Inventory::ROOT);
            } elseif ($step === 'apply') {
                $preview = get_transient($key);
                $token = sanitize_key(wp_unslash($_POST['token'] ?? ''));
                $note = trim(sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')));
                if (!is_array($preview) || empty($preview['jobs']) || $token !== $preview['token']) {
                    throw new RuntimeException(__('This preview expired or changed. Preview again.', 'anything-goes-bbs'));
                }
                if ($note === '' || strlen($note) > 2000) {
                    $preview['messages'][] = __('Enter one operator note for the batch.', 'anything-goes-bbs');
                    $result = $preview;
                } else {
                    if (!delete_transient($key)) throw new RuntimeException(__('This preview has already been used.', 'anything-goes-bbs'));
                    $result = ['messages'=>self::apply($preview['jobs'], $note, $actor, CM_FIDO_AXIP_Inventory::ROOT)];
                }
            } else throw new RuntimeException(__('Invalid bulk recovery action.', 'anything-goes-bbs'));
        } catch (Throwable $error) {
            $result = ['messages'=>[$error->getMessage()]];
        }
        set_transient($key, $result, 15 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url());
        exit;
    }

    /** Snapshot only the selected ledger versions, then preview complete receiver sessions. */
    public static function preview(string $operation, array $selected, int $actor, string $root): array
    {
        global $wpdb;
        if (!user_can($actor, 'manage_options') || !in_array($operation, ['archive','reprocess'], true)
            || $selected === [] || count($selected) > self::LIMIT) {
            throw new RuntimeException(__('Select up to 50 recovery records and a bulk action.', 'anything-goes-bbs'));
        }
        $versions = [];
        foreach ($selected as $item) {
            if (!is_string($item) || !preg_match('/\A([a-f0-9]{64}):([1-9][0-9]*)\z/', $item, $match)) {
                throw new RuntimeException(__('Invalid recovery selection.', 'anything-goes-bbs'));
            }
            $versions[$match[1]] = $match[2];
        }
        $holders = implode(',', array_fill(0, count($versions), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholder list is generated locally and all selected IDs are prepared.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT record_id, record_type, peer, frame_id, state, resolution, version
            FROM %i WHERE record_id IN ($holders) ORDER BY peer,record_id", CM_FIDO_FBB_Recovery_DB::table(), ...array_keys($versions)), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) !== count($versions)) {
            throw new RuntimeException(__('Some selected records changed. Refresh and preview again.', 'anything-goes-bbs'));
        }
        $jobs = $messages = $groups = [];
        foreach ($rows as $row) {
            $peer = $row['peer'];
            if ((string) $row['version'] !== $versions[$row['record_id']]) {
                throw new RuntimeException(__('Some selected records changed. Refresh and preview again.', 'anything-goes-bbs'));
            }
            $decision = self::decision($row, $operation);
            if ($decision !== '') {
                $jobs[] = ['decision'=>$decision] + $row;
                $messages[] = "$peer · {$row['record_type']} · {$row['frame_id']} · $decision";
            } elseif ($operation === 'archive' && in_array($row['record_type'], ['claim','intent','checkpoint'], true)) {
                $groups[$peer][] = $row['record_id'];
            } else {
                $messages[] = "$peer · {$row['record_type']} · {$row['frame_id']} · " . __('Skipped for this action.', 'anything-goes-bbs');
            }
        }
        foreach ($groups as $peer => $ids) {
            try {
                $claims = array_values(array_filter(CM_FIDO_FBB_Recovery_DB::listPeer($peer), static fn(array $row): bool =>
                    $row['record_type'] === 'claim' && $row['state'] === 'claimed'));
                if ($claims === []) throw new RuntimeException(__('No open receiver frame claim.', 'anything-goes-bbs'));
                $frame = $claims[0]['frame_id'];
                $preview = CM_FIDO_FBB_Retire_Receiver::run($peer, $frame, $root, null, '', $actor);
                $reviewed = array_column($preview['reviewed_records'], 'version', 'record_id');
                foreach ($ids as $id) {
                    if ((string) ($reviewed[$id] ?? '') !== $versions[$id]) {
                        throw new RuntimeException(__('The selected records do not match the reviewed session.', 'anything-goes-bbs'));
                    }
                }
                $jobs[] = ['decision'=>'retire_receiver','peer'=>$peer,'frame_id'=>$frame,'token'=>$preview['preview_token']];
                /* translators: 1: peer callsign, 2: receiver session ID, 3: recovery records, 4: frames, 5: retained receiving BIDs. */
                $messages[] = sprintf(__('%1$s · archive session %2$s · %3$d recovery records · %4$d frames · %5$d receiving BIDs retained', 'anything-goes-bbs'),
                    $peer, $preview['session'], count($reviewed), count($preview['preserved_frames']), count($preview['receiving_bids_retained']));
                foreach ($preview['preserved_frames'] as $preserved) $messages[] = $preserved;
            } catch (Throwable $error) {
                $messages[] = "$peer · " . $error->getMessage();
            }
        }
        return compact('operation','jobs','messages') + ['token'=>bin2hex(random_bytes(16))];
    }

    public static function apply(array $jobs, string $note, int $actor, string $root): array
    {
        if (!user_can($actor, 'manage_options')) throw new RuntimeException(__('Administrator access required.', 'anything-goes-bbs'));
        // Resolve receiver send outcomes before claims, then checkpoints after their claims.
        $order = ['intent'=>0,'claim'=>1,'checkpoint'=>2,'outbound'=>3];
        usort($jobs, static fn(array $a, array $b): int =>
            ($order[$a['record_type'] ?? ''] ?? 4) <=> ($order[$b['record_type'] ?? ''] ?? 4));
        $messages = [];
        foreach ($jobs as $job) {
            $label = "{$job['peer']} · {$job['frame_id']}";
            try {
                if ($job['decision'] === 'retire_receiver') {
                    $result = CM_FIDO_FBB_Retire_Receiver::run($job['peer'], $job['frame_id'], $root, $job['token'], $note, $actor);
                    /* translators: %s: recovery archive ID. */
                    $messages[] = "$label · " . sprintf(__('Archived receiver evidence %s.', 'anything-goes-bbs'), $result['archive_id']);
                } elseif (CM_FIDO_FBB_Recovery_DB::resolve($job['record_id'], (int) $job['version'], $job['decision'], $note, $actor)) {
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
