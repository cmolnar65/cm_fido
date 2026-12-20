<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Import and export BPQ text bulletins through a dedicated local exchange directory. */
final class CM_FIDO_Packet_Sysop_Archive
{
    private const MAX_BYTES = 1048576;
    private const SEND_LINE = '/^SB ([A-Z0-9][A-Z0-9_.-]{0,63})(?: @ ([A-Z0-9.#_-]{1,128}))? < ([A-Z0-9-]{1,16}) \$([A-Z0-9_-]{1,12})$/iD';

    public static function run(string $command, string $area, string $argument): string
    {
        if ($command === 'EXPORT') {
            if ($area === '' || !preg_match('/^([1-9][0-9]{0,9}) +([^ ]+)$/D', $argument, $args)) {
                return 'Select AREA, then use EXPORT message-number filename.';
            }
            $name = $args[2];
        } else {
            $name = $argument;
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $name)) {
            return 'Use a local exchange filename, for example bulletins.txt.';
        }
        $directory = defined('CM_FIDO_PACKET_EXCHANGE_DIR') ? (string) CM_FIDO_PACKET_EXCHANGE_DIR : '/var/lib/cm-fido-packet/exchange';
        $directory = str_starts_with($directory, '/') ? realpath($directory) : false;
        if ($directory === false || $directory === '/' || !is_dir($directory)) {
            return 'Packet exchange directory is unavailable.';
        }
        $path = $directory . '/' . $name;
        return $command === 'EXPORT' ? self::export($path, $area, (int) $args[1]) : self::import($path);
    }

    private static function export(string $path, string $area, int $number): string
    {
        global $wpdb;
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $message = $wpdb->get_row($wpdb->prepare(
            "SELECT b.* FROM %i b INNER JOIN %i a ON a.id=b.area_id WHERE a.area_tag=%s AND a.enabled=1 AND b.message_number=%d",
            $bulletins, $areas, $area, $number
        ));
        if (!$message) {
            return 'Bulletin unavailable in the selected AREA.';
        }
        $header = 'SB ' . $area . ($message->at_route !== '' ? ' @ ' . $message->at_route : '')
            . ' < ' . $message->from_field . ' $' . $message->bid_key;
        $body = (string) $message->raw_message;
        if (preg_match('/\r?\n\r?\n/', $body, $separator, PREG_OFFSET_CAPTURE)) {
            [$delimiter, $position] = $separator[0];
            $envelope = substr($body, 0, $position);
            $content = substr($body, $position + strlen($delimiter));
            if (preg_match('/^MID[ \t]*:[ \t]*([^\r\n]+)$/mi', str_replace("\r", '', $envelope), $mid)
                && strcasecmp(trim($mid[1]), $message->bid_key) === 0
                && preg_match('/^BODY[ \t]*:[ \t]*([0-9]+)\r?$/mi', $envelope, $length)
                && strlen($content) === (int) $length[1]) {
                $body = $content;
            }
        }
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $subject = str_replace(["\r", "\n", "\0"], ' ', (string) $message->subject);
        if (!preg_match(self::SEND_LINE, $header) || strpos($body, "\0") !== false || preg_match('/^\s*\/EX\s*$/mi', $body)) {
            return 'Bulletin cannot be represented safely in a BPQ text archive.';
        }
        $archive = str_replace("\n", "\r\n", $header . "\n" . $subject . "\n" . $body . (str_ends_with($body, "\n") ? '' : "\n") . "/EX\n");
        if (strlen($archive) > self::MAX_BYTES) {
            return 'Bulletin exceeds the archive size limit.';
        }
        // Exclusive creation refuses existing paths, including symlinks.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve local archive modes, exclusive creation, and bounded file reads.
        $file = @fopen($path, 'xb');
        if (!$file) {
            return 'Could not create the archive. Choose an unused filename.';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve local archive modes, exclusive creation, and bounded file reads.
        @chmod($path, 0640);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve local archive modes, exclusive creation, and bounded file reads.
        $written = fwrite($file, $archive);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve local archive modes, exclusive creation, and bounded file reads.
        fclose($file);
        if ($written !== strlen($archive)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local archive modes, exclusive creation, and bounded file reads.
            @unlink($path);
            return 'Could not write the complete archive.';
        }
        return 'Bulletin exported to ' . basename($path) . '.';
    }

    private static function import(string $path): string
    {
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_BYTES) {
            return 'Use a regular exchange file of at most 1 MiB.';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve local archive modes, exclusive creation, and bounded file reads.
        $file = @fopen($path, 'rb');
        if (!$file) {
            return 'Could not open the archive.';
        }
        $opened = fstat($file);
        $bytes = $opened && $opened['ino'] === $stat['ino'] && $opened['dev'] === $stat['dev']
            ? stream_get_contents($file, self::MAX_BYTES + 1) : false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve local archive modes, exclusive creation, and bounded file reads.
        fclose($file);
        if (!is_string($bytes) || strlen($bytes) > self::MAX_BYTES || strpos($bytes, "\0") !== false) {
            return 'Could not read a complete BPQ text archive.';
        }
        $text = str_replace(["\r\n", "\r"], "\n", $bytes);
        $blocks = preg_split('/^\/EX[ \t]*(?:\n|\z)/mi', $text);
        if (!is_array($blocks) || count($blocks) < 2 || count($blocks) > 51 || trim((string) array_pop($blocks)) !== '') {
            return 'Expected 1–50 BPQ SB bulletins, each terminated by /EX.';
        }
        $messages = [];
        foreach ($blocks as $block) {
            $lines = explode("\n", ltrim($block, "\n"), 3);
            if (count($lines) !== 3 || !preg_match(self::SEND_LINE, $lines[0], $header) || strlen($lines[1]) > 255) {
                return 'Invalid BPQ bulletin header. No messages imported.';
            }
            $messages[] = [$header, $lines[1], str_replace("\n", "\r\n", $lines[2])];
        }
        $results = ['stored' => 0, 'duplicate' => 0, 'failed' => 0];
        foreach ($messages as [$header, $subject, $body]) {
            ++$results[self::store($header, $subject, $body)];
        }
        return sprintf('Bulletins imported: %d. Duplicate BIDs: %d. Failed or disabled area: %d.', $results['stored'], $results['duplicate'], $results['failed']);
    }

    private static function store(array $header, string $subject, string $raw): string
    {
        global $wpdb;
        [, $area, $distribution, $sender, $bid] = array_map('strtoupper', $header);
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
        $bids = CM_FIDO_Packet_Bulletins::bids_table();
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
        if ($wpdb->query('START TRANSACTION') === false) {
            return 'failed';
        }
        $committed = false;
        try {
            // Match the receive path's lock order: reserve the BID before the area.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->insert($bids, [
                'bid_key' => $bid, 'message_type' => 'B', 'storage_type' => 'bulletin',
                'storage_id' => 0, 'state' => 'receiving', 'source_map_peer' => '',
                'source_bbs' => $sender, 'received_at' => $now, 'updated_at' => $now,
            ]) !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
                $existing = $wpdb->get_var($wpdb->prepare("SELECT bid_key FROM %i WHERE bid_key=%s", $bids, $bid));
                return $existing === null ? 'failed' : 'duplicate';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT id,next_message_number FROM %i WHERE area_tag=%s AND enabled=1 FOR UPDATE",
                $areas, $area
            ));
            if (!$row || (int) $row->next_message_number < 1) {
                return 'failed';
            }
            $body = $wpdb->strip_invalid_text_for_column($bulletins, 'body', $raw);
            $displaySubject = $wpdb->strip_invalid_text_for_column($bulletins, 'subject', $subject);
            if (!is_string($body) || !is_string($displaySubject)) {
                return 'failed';
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert($bulletins, [
                'area_id' => (int) $row->id, 'message_number' => (int) $row->next_message_number,
                'bid_key' => $bid, 'message_type' => 'B', 'from_field' => $sender,
                'to_area' => $area, 'at_route' => $distribution, 'subject' => $displaySubject,
                'message_date' => '', 'body' => $body, 'raw_headers' => '', 'raw_message' => $raw,
                'source_map_peer' => '', 'source_bbs' => $sender, 'received_at' => $now, 'created_at' => $now,
            ] + CM_FIDO_Packet_Bulletins::bulletin_date_fields('', $raw, $now));
            $id = (int) $wpdb->insert_id;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            if ($inserted !== 1 || $wpdb->update($bids, [
                'storage_id' => $id, 'state' => 'stored', 'updated_at' => $now,
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            ], ['bid_key' => $bid, 'state' => 'receiving']) !== 1 || $wpdb->update($areas, [
                'next_message_number' => (int) $row->next_message_number + 1, 'updated_at' => $now,
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            ], ['id' => (int) $row->id]) !== 1 || $wpdb->query('COMMIT') === false) {
                return 'failed';
            }
            $committed = true;
            return 'stored';
        } finally {
            if (!$committed) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
            }
        }
    }
}
