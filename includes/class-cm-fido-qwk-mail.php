<?php
defined('ABSPATH') || exit;

/** Shared offline mail operations. IDs must come from an authenticated caller session. */
final class CM_FIDO_QWK_Mail
{
    // Preserve existing Packet reference numbers; reserve the upper classic QWK
    // range for FTN. Ambiguous historical references are rejected, never guessed.
    private const FTN_OFFSET = 8000000;
    private const MAX_NUMBER = 9999999;

    private static function packet_private_enabled(): bool
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($settings['enable_packet_mail']);
    }

    private static function netmail_parent(array $caller, int $number): ?object
    {
        return $number > self::FTN_OFFSET && $number <= self::MAX_NUMBER
            ? CM_FIDO_Messages::terminal_message($caller, $number - self::FTN_OFFSET) : null;
    }

    public static function private_visible(array $caller, int $number): bool
    {
        $packet = self::packet_private_enabled() && ($caller['user_id']
            ? CM_FIDO_Packet_Users::offline_personal_visible($caller['user_id'], $number)
            : (bool)CM_FIDO_Packet_Users::nativeMessage($caller['packet_id'], $number));
        $ftn = self::netmail_parent($caller, $number) !== null;
        if ($number <= self::FTN_OFFSET) { return $packet; }
        // Historical Packet IDs in the reserved range cannot be newly exported.
        // Do not repurpose an old acknowledged Packet reference for a different FTN message.
        if ($ftn && !$packet) {
            $prior = CM_FIDO_QWK_State::delivered_ids($caller['user_id'], $caller['packet_id'], 0, [$number]);
            $ftnPrior = CM_FIDO_QWK_State::delivered_ids($caller['user_id'], $caller['packet_id'], 65536, [$number]);
            return !$prior || (bool) $ftnPrior;
        }
        return $packet && !$ftn;
    }

    public static function mark_private_read(array $caller, int $number): bool
    {
        if (!self::private_visible($caller, $number)) { return false; }
        if (!self::netmail_parent($caller, $number)) {
            if (!$caller['user_id']) return CM_FIDO_Packet_Users::nativeRead($caller['packet_id'], $number);
            return CM_FIDO_Packet_Users::mark_personal_read($caller['user_id'], $number);
        }
        global $wpdb;
        return CM_FIDO_Messages::offline_netmail_mark($caller, $number - self::FTN_OFFSET)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert an offline message once using the database uniqueness constraint.
            && $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (caller_key,conference_no,message_id) VALUES (%s,%d,%d)',
                $wpdb->prefix . 'cm_fido_qwk_delivered', $caller['key'], 65536, $number)) !== false;
    }

    private static function private_reply(array $caller, int $number, string $subject, string $body)
    {
        if (!self::private_visible($caller, $number)) {
            return new WP_Error('rep_private_parent', __('Original private message is unavailable or its reference is ambiguous.', 'anything-goes-bbs'));
        }
        $ftn = self::netmail_parent($caller, $number);
        if ($ftn === null) {
            return CM_FIDO_Packet_Users::offline_personal_reply($caller['user_id'], $number, $subject, $body, $caller['user_id'] ? 0 : $caller['packet_id']);
        }
        // Require evidence that this caller received the FTN reference; never interpret
        // arbitrary old Packet references as FTN recipients.
        $delivered = CM_FIDO_QWK_State::delivered_ids($caller['user_id'], $caller['packet_id'], 65536, [$number]);
        if (!in_array($number, $delivered, true)) {
            return new WP_Error('rep_ftn_reference', __('Download and acknowledge the original FTN NetMail before replying offline.', 'anything-goes-bbs'));
        }
        $result = CM_FIDO_Messages::queue_netmail($caller, [
            'address' => (string) $ftn->origin_address, 'recipient' => (string) $ftn->from_name,
            'subject' => $subject, 'body' => $body,
        ], false, $ftn);
        return is_wp_error($result) ? $result : 'posted';
    }

    public static function prefers_color(int $userId, int $packetId): bool
    {
        $preferences = CM_FIDO_Caller_Settings::preferences($userId, $packetId);
        return ($preferences['display'] ?? 'auto') !== 'ascii';
    }

    /** Return a staged archive and its transfer token, without acknowledging it. */
    public static function export(int $userId, int $packetId = 0, ?bool $color = null)
    {
        $caller = CM_FIDO_QWK_State::caller($userId, $packetId);
        if (!$caller) {
            return new WP_Error('qwk_caller', __('Sign in to download offline mail.', 'anything-goes-bbs'));
        }
        $boardId = self::board_id();
        $retained = CM_FIDO_QWK_State::retained_packet($userId, $packetId);
        if ($retained && !$retained['acknowledged']) {
            return ['filename' => $boardId . '.QWK'] + $retained;
        }
        if (!CM_FIDO_QWK_Codec::available()) {
            return self::missing_zip();
        }
        $scan = CM_FIDO_QWK_State::scan($userId, $packetId);
        if ($scan === null) {
            return new WP_Error('qwk_scan', __('Could not load the offline mail scan.', 'anything-goes-bbs'));
        }

        $color ??= self::prefers_color($caller['user_id'], $caller['packet_id']);
        $data = str_pad('Anything Goes BBS QWK Mail Packet', 128);
        $files = $manifest = [];
        $count = 0;
        foreach ($scan['conferences'] as $conference => $area) {
            $index = '';
            $after = 0;
            $full = false;
            do {
                $rows = self::message_batch($area, $conference, $caller, $after);
                if ($rows === null) {
                    return new WP_Error('qwk_messages', __('Could not read the offline messages.', 'anything-goes-bbs'));
                }
                foreach ($rows as $row) {
                    $after = (int) $row->message_number;
                    if ($after > 9999999) {
                        return new WP_Error('qwk_message_number', __('A message number exceeds the classic QWK range.', 'anything-goes-bbs'));
                    }
                    $record = CM_FIDO_QWK_Codec::download_message($conference, $row, $count + 1, $color);
                    // Leave room for ZIP metadata, indexes and the conference directory.
                    if (strlen($data) + strlen($record) > 3 * 1024 * 1024 || $count >= CM_FIDO_QWK_Codec::MAX_MESSAGES) {
                        $full = true;
                        break;
                    }
                    $index .= CM_FIDO_QWK_Codec::index(intdiv(strlen($data), 128) + 1, $conference);
                    $manifest[$conference][] = (int) $row->id;
                    $data .= $record;
                    $count++;
                }
            } while (!$full && count($rows) === 32);
            if ($index !== '') {
                $files[sprintf('%03d.NDX', $conference)] = $index;
            }
            if ($full) {
                break;
            }
        }
        if (!$manifest) {
            return new WP_Error('qwk_empty', __('No new messages match your offline scan.', 'anything-goes-bbs'));
        }

        $files['CONTROL.DAT'] = self::control($boardId, $caller, $scan['conferences'], $count);
        $files['MESSAGES.DAT'] = $data;
        try {
            $archive = CM_FIDO_QWK_Codec::archive($files);
        } catch (RuntimeException $error) {
            return new WP_Error('qwk_zip', $error->getMessage());
        }
        $token = CM_FIDO_QWK_State::stage_packet($userId, $packetId, $archive, $manifest);
        if ($token !== null) {
            return ['filename' => $boardId . '.QWK', 'token' => $token, 'archive' => $archive, 'acknowledged' => false];
        }
        $retained = CM_FIDO_QWK_State::retained_packet($userId, $packetId);
        return $retained && !$retained['acknowledged'] ? ['filename' => $boardId . '.QWK'] + $retained
            : new WP_Error('qwk_stage', __('Could not retain the offline packet. Try again.', 'anything-goes-bbs'));
    }

    public static function recover(int $userId, int $packetId = 0)
    {
        $packet = CM_FIDO_QWK_State::retained_packet($userId, $packetId);
        return $packet ? ['filename' => self::board_id() . '.QWK'] + $packet
            : new WP_Error('qwk_unavailable', __('No retained offline packet is available.', 'anything-goes-bbs'));
    }

    /** Return one outcome per reply. From never establishes identity; To is used only for explicit new private messages. */
    public static function import(int $userId, int $packetId, string $archive)
    {
        $caller = CM_FIDO_QWK_State::caller($userId, $packetId);
        if (!$caller || !$caller['verified']) {
            return new WP_Error('rep_verification', __('Verify your BBS account before uploading replies.', 'anything-goes-bbs'));
        }
        if (!CM_FIDO_QWK_Codec::available()) {
            return self::missing_zip();
        }
        try {
            $replies = CM_FIDO_QWK_Codec::replies($archive, self::board_id());
        } catch (RuntimeException $error) {
            return new WP_Error('rep_zip', $error->getMessage());
        }
        $scan = CM_FIDO_QWK_State::scan($userId, $packetId);
        if ($scan === null) {
            return new WP_Error('qwk_scan', __('Could not load the offline conference directory.', 'anything-goes-bbs'));
        }

        $results = $occurrences = [];
        foreach ($replies as $reply) {
            $number = $reply['conference'];
            $area = $scan['available'][$number] ?? null;
            $result = new WP_Error('rep_conference', __('Select a valid public conference or an authorized private reply to a referenced message.', 'anything-goes-bbs'));
            $private = $number === 0 && !empty($reply['private']) && CM_FIDO_QWK_State::private_enabled($caller);
            if (($reply['public'] && $area) || $private) {
                $identity = [$number, $reply['reference'], $reply['subject'], $reply['body']];
                if ($private && !$reply['reference']) { $identity[] = $reply['recipient'] ?? ''; }
                $content = hash('sha256', serialize($identity));
                $occurrences[$content] = ($occurrences[$content] ?? 0) + 1;
                $fingerprint = hash('sha256', $content . ':' . $occurrences[$content]);
                $claim = CM_FIDO_QWK_State::claim_reply($caller['key'], $fingerprint);
                if ($claim !== 'claimed') {
                    $results[] = in_array($claim, ['posted', 'pending', 'duplicate'], true)
                        ? ['conference' => $number, 'status' => 'already_imported', 'prior_status' => $claim]
                        : self::unconfirmed($number);
                    continue;
                }
                $result = $private
                    ? ($reply['reference'] ? self::private_reply($caller, $reply['reference'], $reply['subject'], $reply['body'])
                        : self::submit_private($caller, $reply))
                    : self::submit($caller, $area, $reply);
                if (!CM_FIDO_QWK_State::finish_reply($caller['key'], $fingerprint, is_wp_error($result) ? 'rejected' : $result)) {
                    $results[] = self::unconfirmed($number);
                    continue;
                }
            }
            $results[] = is_wp_error($result)
                ? ['conference' => $number, 'status' => 'rejected', 'code' => $result->get_error_code(), 'detail' => $result->get_error_message()]
                : ['conference' => $number, 'status' => $result];
        }
        return $results;
    }

    /** Explicit new private message; validated destination and existing online queue permissions. */
    private static function submit_private(array $caller, array $reply)
    {
        $recipient = trim((string) ($reply['recipient'] ?? ''));
        $body = $reply['body'];
        $subject = $reply['subject'];
        $route = '';
        if (strcasecmp($recipient, 'SMTP') === 0 || strcasecmp($recipient, 'FTN') === 0) {
            // Extended addresses must be specified explicitly, not silently truncated in the 25-byte QWK To field.
            if (strcasecmp($recipient, 'SMTP') === 0 && preg_match('/^TO: ([^\n\r]+)\n(.+)$/isD', $body, $m)) {
                $recipient = 'SMTP:' . trim($m[1]); $body = $m[2];
            } elseif (strcasecmp($recipient, 'FTN') === 0 && preg_match('/^ADDRESS: ([^\r\n]+)\nTO: ([^\r\n]+)\n(.+)$/isD', $body, $m)) {
                $result = CM_FIDO_Messages::queue_netmail($caller, ['address' => trim($m[1]), 'recipient' => trim($m[2]), 'subject' => $subject, 'body' => $m[3]]);
                return is_wp_error($result) ? $result : 'posted';
            } else {
                return new WP_Error('rep_private_destination', __('Use SMTP with TO: email on the first body line, or FTN with ADDRESS: and TO: lines.', 'anything-goes-bbs'));
            }
        } elseif (preg_match('/^([A-Z0-9]{1,7})(?:@([A-Z0-9.#_-]{1,17}))?$/iD', $recipient, $m)) {
            if (isset($m[2]) && strcasecmp($m[2], 'JS8') === 0) { $recipient = $m[1] . '@JS8'; }
            else { $recipient = $m[1]; $route = $m[2] ?? ''; }
        } else {
            return new WP_Error('rep_private_destination', __('Use a base callsign, CALL@route, CALL@JS8, SMTP, or FTN as the private destination.', 'anything-goes-bbs'));
        }
        if (!self::packet_private_enabled()) {
            return new WP_Error('rep_packet_disabled', __('Packet Personal Mail is disabled.', 'anything-goes-bbs'));
        }
        $result = CM_FIDO_Packet_Users::submit_personal($caller['user_id'], $recipient, $route, $subject, $body, false, [], !$caller['user_id'], 0, $caller['user_id'] ? 0 : $caller['packet_id']);
        return is_wp_error($result) ? $result : 'posted';
    }

    private static function unconfirmed(int $conference): array
    {
        return ['conference' => $conference, 'status' => 'unconfirmed',
            'detail' => __('The outcome could not be confirmed. Check the conference or contact SYSOP before resubmitting.', 'anything-goes-bbs')];
    }

    private static function submit(array $caller, object $area, array $reply)
    {
        global $wpdb;
        $packet = $area->network === 'packet';
        $parent = null;
        if ($reply['reference'] > 0) {
            if ($packet) {
                $parent = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the reply parent from the current bulletin table.
                    "SELECT id,at_route FROM %i WHERE area_id=%d AND message_number=%d AND message_type='B'",
                    self::message_table(true), (int) $area->area_id, $reply['reference']
                ));
            } else {
                $parent = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the reply parent from the current echomail table.
                    "SELECT id FROM %i WHERE area_id=%d AND message_number=%d AND status='published'",
                    self::message_table(false), (int) $area->area_id, $reply['reference']
                ));
            }
            if (!$parent) {
                return new WP_Error('rep_parent', __('The original message is no longer available in this conference.', 'anything-goes-bbs'));
            }
        }
        if ($packet) {
            $result = CM_FIDO_Packet_Bulletins::submit_bulletin(
                $caller['user_id'], $area->area_tag, $parent->at_route ?? '', $reply['subject'], $reply['body'],
                (int) $area->area_id, $caller['user_id'] ? 0 : $caller['packet_id']
            );
            return is_wp_error($result) ? $result : 'posted';
        }
        return CM_FIDO_Echomail::submit_area_post(
            $caller, $area->area_tag, $reply['subject'], $reply['body'], (int) ($parent->id ?? 0), (int) $area->area_id
        );
    }

    private static function message_table(bool $packet): string
    {
        return $packet ? CM_FIDO_Packet_Bulletins::bulletins_table() : CM_FIDO_Echomail::messages_table();
    }

    private static function message_batch(object $area, int $conference, array $caller, int $after): ?array
    {
        global $wpdb;
        if ($area->network === 'personal') {
            $rows = self::packet_private_enabled() ? CM_FIDO_Packet_Users::offline_personal_batch($caller['user_id'], $after, $caller['user_id'] ? 0 : $caller['packet_id']) : [];
            if ($rows === null) { return null; }
            foreach ($rows as $row) {
                if ((int) $row->id > self::FTN_OFFSET) { return null; }
            }
            if (count($rows) < 32) {
                $ftnRows = CM_FIDO_Messages::offline_netmail_batch($caller, max(0, $after - self::FTN_OFFSET), 32 - count($rows));
                if ($ftnRows === null) { return null; }
                foreach ($ftnRows as $row) {
                    $row->id = $row->message_number = self::FTN_OFFSET + (int) $row->id;
                    if ($row->id > self::MAX_NUMBER || !self::private_visible($caller, $row->id)) { return null; }
                    $row->private = true;
                    $rows[] = $row;
                }
            }
            usort($rows, static fn($a, $b) => (int) $a->message_number <=> (int) $b->message_number);
            return $rows;
        }
        $delivered = $wpdb->prefix . 'cm_fido_qwk_delivered';
        $where = 'm.area_id=%d AND m.message_number>%d AND NOT EXISTS (
                    SELECT 1 FROM %i d WHERE d.caller_key=%s AND d.conference_no=%d AND d.message_id=m.id
                  ) ORDER BY m.message_number LIMIT 32';
        if ($area->network === 'packet') {
            $query = "SELECT m.id,m.message_number,m.from_field AS sender,m.subject,LEFT(m.body,65537) AS body,
                             COALESCE(m.message_date_utc,m.received_at) AS posted_at,0 AS reply_number
                      FROM %i m LEFT JOIN %i r ON r.bulletin_id=m.id AND r.user_id=%d
                      WHERE m.message_type='B' AND r.bulletin_id IS NULL AND {$where}";
            $tables = [self::message_table(true), CM_FIDO_Packet_Bulletins::bulletin_reads_table(),
                CM_FIDO_Packet_Bulletins::reader_id($caller['user_id'], $caller['packet_id'])];
        } else {
            $table = self::message_table(false);
            $query = "SELECT m.id,m.message_number,m.author_name AS sender,m.subject,m.ansi_source,LEFT(m.body,65537) AS body,
                             m.created_at AS posted_at,COALESCE(p.message_number,0) AS reply_number
                      FROM %i m LEFT JOIN %i p ON p.id=m.parent_id AND p.area_id=m.area_id AND p.status='published'
                      LEFT JOIN %i r ON r.user_id=%d AND r.area_id=m.area_id AND r.thread_root_number=m.thread_root_number
                      LEFT JOIN %i seen ON seen.user_id=%d AND seen.area_id=m.area_id AND seen.message_number=m.message_number
                      WHERE m.status='published' AND seen.message_number IS NULL AND m.message_number>COALESCE(r.last_read_message_number,0) AND {$where}";
            $reader = $caller['user_id'] ?: -$caller['packet_id'];
            $tables = [$table, $table, CM_FIDO_EchoMail::thread_state_table(), $reader, CM_FIDO_EchoMail::individual_reads_table(), $reader];
        }
        $rows = $wpdb->get_results($wpdb->prepare($query, ...array_merge($tables, [(int) $area->area_id, $after, $delivered, $caller['key'], $conference]))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Both query templates and their shared WHERE clause are literals. Identifiers and values are prepared.
        return $wpdb->last_error === '' ? (array) $rows : null;
    }

    private static function board_id(): string
    {
        $option = 'cm_fido_qwk_board_id';
        $id = (string) get_option($option, '');
        if (preg_match('/^[A-Z0-9]{1,8}$/D', $id)) {
            return $id;
        }
        $id = 'CM' . strtoupper(substr(hash('sha256', home_url('/')), 0, 6));
        if (!add_option($option, $id, '', false)) {
            $stored = (string) get_option($option, '');
            if (preg_match('/^[A-Z0-9]{1,8}$/D', $stored)) {
                return $stored;
            }
        }
        return $id;
    }

    private static function control(string $boardId, array $caller, array $conferences, int $count): string
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $private = isset($conferences[0]);
        unset($conferences[0]);
        $lines = [
            $settings['bbs_name'] ?? 'Anything Goes BBS', '', '', $settings['sysop_name'] ?? 'Sysop',
            '0,' . $boardId, gmdate('m-d-Y,H:i:s'), strtoupper(CM_FIDO_Messages::terminal_sender_name($caller)),
            '', '0', (string) $count, (string) count($conferences), '0', $private ? 'Personal Mail' : 'Main Board',
        ];
        foreach ($conferences as $number => $area) {
            $lines[] = (string) $number;
            $lines[] = $area->display_name ?: $area->area_tag;
        }
        $lines = array_map([CM_FIDO_QWK_Codec::class, 'text'], $lines);
        for ($i = 14; $i < count($lines); $i += 2) {
            $lines[$i] = substr($lines[$i], 0, 13);
        }
        return implode("\r\n", $lines) . "\r\n\r\n\r\n\r\n";
    }

    private static function missing_zip(): WP_Error
    {
        return new WP_Error('qwk_extensions', __('Offline mail requires the PHP ZIP extension.', 'anything-goes-bbs'));
    }
}
