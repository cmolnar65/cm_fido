<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Administrator-only, reversible spool maintenance. No frame contents leave the server. */
final class CM_FIDO_AXIP_Bulk
{
    public const ACTION = 'cm_fido_axip_bulk';
    private const SCAN = 100;
    private const BATCH = 50;

    public static function controls(bool $archive): void
    {
        wp_enqueue_script('cm-fido-axip-bulk', CM_FIDO_URL . 'assets/cm-fido-axip-bulk.js', [], CM_FIDO_VERSION, true);
        ?>
        <form class="card" style="max-width: 72em" id="cm-fido-axip-bulk" hidden
              data-operation="<?php echo $archive ? 'restore' : 'archive'; ?>">
            <h2><?php echo $archive ? 'Bulk restore' : 'Bulk archive'; ?></h2>
            <p><?php echo $archive
                ? 'Restore unblocked files to Pending for inspection. Nothing is replayed.'
                : 'Only unclaimed node banners and empty SABM frames at least 24 hours old marked as archive candidates qualify. Restored files stay out of bulk archiving.'; ?></p>
            <p>Previews expire after 30 minutes. Preview while the worker runs. Before confirming, back up the spool and database and stop the AX/IP worker.</p>
            <?php wp_nonce_field(self::ACTION, '_ajax_nonce', false); ?>
            <fieldset>
                <label>Scope
                    <select name="scope">
                        <option value="all">All matching files across all pages</option>
                        <option value="selected">Checked files on this page</option>
                    </select>
                </label>
                <label>MAP callsign
                    <input name="peer" placeholder="All MAPs" maxlength="9" size="12">
                </label>
                <label>Classification
                    <select name="kind">
                        <option value="">All eligible types</option>
                        <option>Node banner</option>
                        <option>SABM</option>
                    </select>
                </label>
                <label>Minimum age in days
                    <input name="days" type="number" class="small-text" min="<?php echo $archive ? 0 : 1; ?>"
                           value="<?php echo $archive ? 0 : 1; ?>" max="36500" required>
                </label>
                <button class="button" type="submit">Preview matches</button>
            </fieldset>
            <p role="status" aria-live="polite"></p>
            <div class="description" data-summary></div>
            <div class="description" data-holds></div>
            <p>
                <button type="button" class="button button-primary" data-apply hidden></button>
                <button type="button" class="button" data-stop hidden>Stop after current batch</button>
                <a href="<?php echo esc_url(admin_url('tools.php?page=cm-fido-axip-spool&archived=' . (int)$archive)); ?>" hidden data-refresh>Refresh list</a>
            </p>
        </form>
        <?php
    }

    public static function eligible(array $row, bool $restore): bool
    {
        return $row['block'] === '' && $row['status'] === ($restore ? 'archived' : 'archive candidate');
    }

    public static function request(): void
    {
        if (!current_user_can('manage_options')) wp_send_json_error('Administrator access required.', 403);
        check_ajax_referer(self::ACTION);
        $input = wp_unslash($_POST);
        $actor = get_current_user_id();
        try {
            $result = match ($input['step'] ?? '') {
                'preview' => self::preview(CM_FIDO_AXIP_Inventory::ROOT, $actor, $input),
                'apply' => self::apply(CM_FIDO_AXIP_Inventory::ROOT, $actor, $input['ticket'] ?? ''),
                default => throw new InvalidArgumentException('Invalid operation.'),
            };
        } catch (InvalidArgumentException $e) {
            wp_send_json_error($e->getMessage(), 400);
        } catch (Throwable $e) {
            wp_send_json_error('Maintenance stopped. Stop the AX/IP worker and check spool permissions and the recovery database. Refresh and preview again.', 409);
        }
        wp_send_json_success($result);
    }

    private static function preview(string $root, int $actor, array $input): array
    {
        $restore = match ($input['operation'] ?? '') {
            'archive' => false,
            'restore' => true,
            default => throw new InvalidArgumentException('Invalid operation.'),
        };
        $peer = strtoupper(trim($input['peer'] ?? ''));
        $kind = $input['kind'] ?? '';
        $days = filter_var($input['days'] ?? '', FILTER_VALIDATE_INT);
        $cursor = $input['cursor'] ?? '';
        $selected = $input['selected'] ?? [];
        $scope = $input['scope'] ?? '';
        $idPattern = '/^\d{14}-[a-f0-9]{16}$/D';
        if (($peer !== '' && !preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]|-1[0-5])?$/D', $peer))
            || !in_array($kind, ['', 'Node banner', 'SABM'], true)
            || $days === false || $days < ($restore ? 0 : 1) || $days > 36500
            || ($cursor !== '' && !preg_match($idPattern, $cursor))
            || !in_array($scope, ['all','selected'], true)) {
            throw new InvalidArgumentException('Check MAP callsign, classification, scope and minimum age.');
        }
        $inventory = new CM_FIDO_AXIP_Inventory($root);
        if ($scope === 'selected') {
            if (!is_array($selected) || !$selected || count($selected) > 50) {
                throw new InvalidArgumentException('Check at least one eligible file on this page.');
            }
            $rows = [];
            foreach (array_unique($selected) as $id) {
                if (!preg_match($idPattern, $id)) throw new InvalidArgumentException('Invalid selection.');
                $rows[] = $inventory->inspect($id, $restore);
            }
        } else {
            $rows = $inventory->rows($restore, 0, self::SCAN + 1, $cursor);
        }
        $matches = $counts = $holds = $tickets = [];
        $scanned = $excluded = $protected = $review = 0;
        $next = '';
        foreach ($rows as $row) {
            if ($scanned === self::SCAN) {
                $next = $last;
                break;
            }
            ++$scanned;
            $last = $row['id'];
            if ($row['block'] !== '') {
                ++$protected;
                $holds[$row['status']] = ($holds[$row['status']] ?? 0) + 1;
            } elseif (!self::eligible($row, $restore)) {
                ++$review;
                $label = $row['status'].' / '.$row['kind'];
                $holds[$label] = ($holds[$label] ?? 0) + 1;
            } elseif (($peer !== '' && $peer !== $row['peer']) || ($kind !== '' && $kind !== $row['kind'])
                || $row['age'] < $days * DAY_IN_SECONDS) {
                ++$excluded;
            } else {
                $matches[$last] = $row['digest'];
                $counts[$row['kind']] = ($counts[$row['kind']] ?? 0) + 1;
            }
        }
        // Store the exact preview server-side. The browser only receives opaque batch IDs.
        foreach (array_chunk($matches, self::BATCH, true) as $frames) {
            $ticket = bin2hex(random_bytes(16));
            if (!set_transient("cm_axip_{$actor}_$ticket", compact('restore','frames'), 30 * MINUTE_IN_SECONDS)) {
                throw new RuntimeException('Preview unavailable.');
            }
            $tickets[] = $ticket;
        }
        return compact('next','scanned','protected','review','excluded','counts','holds','tickets');
    }

    private static function apply(string $root, int $actor, string $ticket): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $ticket)) throw new InvalidArgumentException('Invalid batch.');
        $key = "cm_axip_{$actor}_$ticket";
        $batch = get_transient($key);
        if (!$batch || !delete_transient($key)) {
            throw new InvalidArgumentException('Preview expired or already used. Refresh and preview again.');
        }
        $moved = $skipped = 0;
        foreach ($batch['frames'] as $id => $digest) {
            $file = $root . ($batch['restore'] ? '/.quarantine/' : '/') . $id . '.json';
            if (is_link($file) || !is_file($file) || filesize($file) > 65536 || @hash_file('sha256', $file) !== $digest) {
                ++$skipped;
                continue;
            }
            // move() rechecks both locks, current digest and recovery barriers for each file.
            if (CM_FIDO_AXIP_Inventory::move($root, $id, $digest, $batch['restore'], $actor, !$batch['restore'])) {
                ++$moved;
            } else {
                ++$skipped;
            }
        }
        return compact('moved','skipped');
    }
}
