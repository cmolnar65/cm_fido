<?php
/**
 * Helpers for deciding when an inbound packet is safe to remove from staging.
 *
 * @package CM_Fido
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Return true only when both independent importers completed a validated packet. */
function cm_fido_binkp_packet_processing_complete(array $inspection, array $netmail_import, array $echomail_import): bool
{
    return (string) ($inspection['status'] ?? '') === 'validated_pending_toss'
        && (string) ($netmail_import['status'] ?? '') === 'complete'
        && (string) ($echomail_import['status'] ?? '') === 'complete'
        && (int) ($echomail_import['errors'] ?? 0) === 0;
}

/** Delete a staged packet only after its toss completed; otherwise keep it for recovery. */
function cm_fido_binkp_delete_processed_packet(string $path, bool $processing_complete): array
{
    if (!$processing_complete) {
        return ['deleted' => false, 'reason' => 'processing_incomplete'];
    }
    if (!is_file($path)) {
        return ['deleted' => false, 'reason' => 'staged_file_missing'];
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the exact staged packet after the existing lifecycle checks pass.
    if (!@unlink($path)) {
        return ['deleted' => false, 'reason' => 'delete_failed'];
    }
    return ['deleted' => true, 'reason' => ''];
}
