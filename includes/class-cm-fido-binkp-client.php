<?php
/**
 * Minimal IPv4-only BinkP client for transmitting queued netmail and echomail packets.
 *
 * @package CM_FIDO
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-packed-message.php';
require_once __DIR__ . '/class-cm-fido-ftn-networks.php';

final class CM_FIDO_BinkP_Client
{
    private const M_NUL = 0;
    private const M_ADR = 1;
    private const M_PWD = 2;
    private const M_FILE = 3;
    private const M_OK = 4;
    private const M_EOB = 5;
    private const M_GOT = 6;
    private const M_ERR = 7;
    private const M_BSY = 8;
    private const M_GET = 9;
    private const M_SKIP = 10;
    private const COMMAND_BIT = 0x8000;
    private const MAX_FRAME = 32767;
    private const MAX_PACKET_BYTES = 10485760;
    private const MAX_BATCH_MESSAGES = 100;

    /** Preserve the one-message API for small callers. */
    public static function send(array $node, array $system, string $to_name, string $from_name, string $subject, string $body, string $msgid): array
    {
        return self::send_batch($node, $system, [[
            'to_name' => $to_name,
            'from_name' => $from_name,
            'subject' => $subject,
            'body' => $body,
            'msgid' => $msgid,
        ]]);
    }

    /** Reserve a shared serial for echomail, netmail, and AreaFix. */
    public static function allocate_msgid(string $aka): ?string
    {
        global $wpdb;
        $address = self::normalize_address($aka);
        if ($address === null) {
            return null;
        }

        // Seed the counter once, then reserve a value with a row-locked update.
        $option = 'cm_fido_ftn_msgid_serial';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $seeded = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (option_name,option_value,autoload)
             VALUES (%s,'0','no') ON DUPLICATE KEY UPDATE option_name=option_name",
            $wpdb->options, $option
        ));
        if ($seeded === false) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i
             SET option_value=LAST_INSERT_ID(GREATEST(CAST(option_value AS UNSIGNED)+1, %d))
             WHERE option_name=%s AND CAST(option_value AS UNSIGNED)<4294967295",
            $wpdb->options, time(),
            $option
        ));
        if ($updated !== 1) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $serial = (string) $wpdb->get_var('SELECT LAST_INSERT_ID()');
        if (!ctype_digit($serial) || (float) $serial < 1 || (float) $serial > 4294967295) {
            return null;
        }

        return self::address_core($address) . ' ' . strtoupper(str_pad(base_convert($serial, 10, 16), 8, '0', STR_PAD_LEFT));
    }

    public static function valid_msgid(string $value): bool
    {
        return !preg_match('/[\x00-\x1F\x7F]/', $value)
            && preg_match('/^(?:[^\s"]+|"(?:[^"]|"")+") [0-9A-Fa-f]{8}$/D', $value) === 1;
    }

    /** Send redacted connection and transfer metadata to the Linux system log. */
    public static function log_syslog_event(string $event, array $details = [], ?int $priority = null): void
    {
        if (class_exists('CM_FIDO_Report_History', false)) {
            CM_FIDO_Report_History::record_binkp_send($event, $details);
        }
        if (!function_exists('syslog')) {
            return;
        }
        static $opened = false;
        if (!$opened && function_exists('openlog')) {
            $facility = defined('LOG_DAEMON') ? LOG_DAEMON : (defined('LOG_USER') ? LOG_USER : 8);
            $options = defined('LOG_PID') ? LOG_PID : 0;
            @openlog('cm-fido-binkp', $options, $facility);
            $opened = true;
        }
        $message = json_encode(
            array_merge($details, ['event' => $event]),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($message !== false) {
            $level = $priority ?? (defined('LOG_INFO') ? LOG_INFO : 6);
            @syslog($level, 'Anything Goes BBS ' . $message);
        }
    }

    /** Summarize message routing metadata without exposing names, subjects, or bodies. */
    private static function syslog_transfer_summary(string $peer_address, array $messages): array
    {
        $is_echomail = isset($messages[0]['area_tag']);
        $recipients = [];
        $areas = [];
        foreach ($messages as $message) {
            if ($is_echomail) {
                $area = trim((string) ($message['area_tag'] ?? ''));
                $area = preg_replace('/[\x00-\x1F\x7F]/', '', $area) ?? '';
                $area = substr($area !== '' ? $area : '(unknown)', 0, 64);
                $areas[$area] = ($areas[$area] ?? 0) + 1;
                continue;
            }
            $recipient = self::normalize_address((string) ($message['recipient_address'] ?? ''));
            if ($recipient !== null) {
                $recipients[$recipient] = true;
            }
        }
        ksort($areas);
        $addresses = array_keys($recipients);
        sort($addresses);
        return [
            'peer_address' => $peer_address,
            'transfer_type' => $is_echomail ? 'echomail' : 'netmail',
            'message_count' => count($messages),
            'recipient_addresses' => $addresses,
            'echomail_by_area' => $areas,
        ];
    }

    public static function nodelist_requires_zmh(string $address): bool
    {
        $address = self::normalize_address($address);
        if ($address === null || substr($address, -8) !== '@fidonet' || !class_exists('CM_FIDO_Nodelist')) {
            return false;
        }
        $entry = CM_FIDO_Nodelist::find_by_address($address);
        return is_array($entry) && CM_FIDO_Nodelist::zmh_only($entry);
    }

    /** Zero means contact is allowed now. Null means no ZMH window is known. */
    public static function next_contact_time(string $address): ?int
    {
        $isolated = CM_FIDO_FTN_Networks::configured((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        $address = CM_FIDO_FTN_Networks::link_aka($address, $isolated);
        if ($address === null) {
            return 0;
        }
        $restricted = self::nodelist_requires_zmh($address);
        foreach ((array) get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []) as $node) {
            if (is_array($node) && !empty($node['zmh_only']) && CM_FIDO_FTN_Networks::link_aka((string) ($node['address'] ?? ''), $isolated) === $address) {
                $restricted = true;
                break;
            }
        }
        if (!$restricted) {
            return 0;
        }
        $zones = [1 => 540, 2 => 150, 3 => 1080, 4 => 480, 5 => 60, 6 => 1200];
        $zone = (int) explode(':', $address, 2)[0];
        if (substr($address, -8) !== '@fidonet' || !isset($zones[$zone]) || isset($isolated[$zone])) {
            return null;
        }
        $now = time();
        $start = intdiv($now, 86400) * 86400 + $zones[$zone] * 60;
        if ($now >= $start && $now < $start + 3600) {
            return 0;
        }
        return $now < $start ? $start : $start + 86400;
    }

    public static function assert_contact_allowed(string $address): void
    {
        $next = self::next_contact_time($address);
        if ($next !== 0) {
            throw new RuntimeException($next === null
                ? 'No Zone Mail Hour is configured for this network or zone.'
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Transport diagnostic. Web callers escape the message when rendering it.
                : 'This node can only be contacted during its Zone Mail Hour. Next window: ' . gmdate('Y-m-d H:i', $next) . ' UTC.');
        }
    }

    public static function delivery_options(array $node): array
    {
        return array_intersect_key($node, array_flip(['packet_compression', 'packet_name', 'bundle_name', 'packet_debug_until']));
    }

    /** Wrap one finished Type-2+ packet. Both the dialer and pickup worker use these exact wire bytes. */
    public static function outbound_offer(array $node, string $packet): array
    {
        $mtime = time();
        $id = bin2hex(random_bytes(4));
        $base = ($node['packet_name'] ?? '') === 'short' ? $id : 'cm-fido-' . gmdate('Ymd-His', $mtime) . '-' . $id;
        $member = $base . '.pkt';
        $filename = $member;
        $bytes = $packet;
        if (($node['packet_compression'] ?? 'none') === 'zip') {
            // Each new bundle gets its own basename and starts at sequence zero.
            $day = ['su','mo','tu','we','th','fr','sa'][(int) gmdate('w', $mtime)];
            $filename = ($node['bundle_name'] ?? '') === 'weekday' ? $id . '.' . $day . '0' : $base . '.zip';
            $bytes = self::zip_packet($member, $packet, $mtime);
        }
        if (strlen($bytes) > self::MAX_PACKET_BYTES) {
            throw new RuntimeException('The outbound FTN file exceeds the 10 MiB transfer limit.');
        }
        return compact('filename', 'bytes', 'mtime', 'member', 'packet');
    }

    /** Single-entry classic ZIP, raw DEFLATE, no temporary plaintext mail files. */
    private static function zip_packet(string $name, string $packet, int $mtime): string
    {
        $compressed = function_exists('gzdeflate') ? gzdeflate($packet) : false;
        if ($compressed === false) {
            throw new RuntimeException('Cannot ZIP the FTN packet. Check PHP zlib support.');
        }
        $time = ((int) gmdate('G', $mtime) << 11) | ((int) gmdate('i', $mtime) << 5) | ((int) gmdate('s', $mtime) >> 1);
        $date = (((int) gmdate('Y', $mtime) - 1980) << 9) | ((int) gmdate('n', $mtime) << 5) | (int) gmdate('j', $mtime);
        // Shared local/central fields: version, flags, method, DOS time/date, CRC, sizes, name and extra lengths.
        $fields = pack('vvvvvVVVvv', 20, 0, 8, $time, $date, crc32($packet), strlen($compressed), strlen($packet), strlen($name), 0);
        $local = "PK\x03\x04" . $fields . $name . $compressed;
        $directory = "PK\x01\x02" . pack('v', 20) . $fields . pack('vvvVV', 0, 0, 0, 0, 0) . $name;
        return $local . $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, strlen($directory), strlen($local), 0);
    }

    public static function debug_outbound(array $system, array $node, string $peer, array $offer)
    {
        $until = (int) ($node['packet_debug_until'] ?? 0);
        if ($until < 0) return null;
        $system['binkp_debug_until'] = max($until, (int) ($system['binkp_debug_until'] ?? 0));
        return self::debug_offer($system, $peer, $offer['filename'], $offer['bytes'], $offer['mtime'],
            $offer['member'], $offer['packet']);
    }

    /** Keep the exact offer separate from the spool. Diagnostics must never change delivery. */
    public static function debug_offer(array $system, string $peer, string $filename, string $bytes, int $mtime, string $member = '', string $original = '')
    {
        if ((int) ($system['binkp_debug_until'] ?? 0) <= time()) return null;
        try {
            $inbound = (string) ($system['receive_directory'] ?? '/var/lib/cm-fido/inbound');
            $parent = str_starts_with($inbound, '/') ? realpath(dirname($inbound)) : false;
            if (!$parent || $parent === '/' || (fileperms($parent) & 0002)
                || !preg_match('/^(?:cm-fido-[0-9]{8}-[0-9]{6}-)?[a-f0-9]{8}\.(?:pkt|zip|(?:mo|tu|we|th|fr|sa|su)0)$/D', $filename)
                || ($member !== '' && !preg_match('/^(?:cm-fido-[0-9]{8}-[0-9]{6}-)?[a-f0-9]{8}\.pkt$/D', $member))) {
                throw new RuntimeException();
            }
            $dir = $parent . '/outbound-debug';
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compare the canonical server path without altering filesystem characters.
            foreach ([ABSPATH, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $web) {
                if ($web !== '' && ($root = realpath($web)) && str_starts_with($dir . '/', rtrim($root, '/') . '/')) {
                    throw new RuntimeException();
                }
            }
            if (basename($inbound) === 'outbound-debug' || realpath($inbound) === $dir
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
                || is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir))
                || realpath($dir) !== $dir || (fileperms($dir) & 0077)
                || (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) {
                throw new RuntimeException();
            }
            $path = $dir . '/' . $filename;
            $mask = umask(0077);
            try {
                $copies = [$filename => $bytes];
                if ($member !== '' && $member !== $filename) $copies[$member] = $original;
                foreach ($copies as $name => $data) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
                    $file = @fopen($dir . '/' . $name, 'xb');
                    if (!$file) throw new RuntimeException();
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
                    $written = @fwrite($file, $data);
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
                    if (!@fclose($file) || $written !== strlen($data)) throw new RuntimeException();
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
                $trace = @fopen($path . '.jsonl', 'xb');
                if (!$trace) throw new RuntimeException();
            } finally {
                umask($mask);
            }
            self::debug_event($trace, 'M_FILE', [
                'peer'=>$peer, 'filename'=>$filename, 'bytes'=>strlen($bytes),
                'mtime'=>$mtime, 'sha256'=>hash('sha256', $bytes),
                'packet'=>$member ?: $filename, 'packet_sha256'=>hash('sha256', $original ?: $bytes),
            ]);
            return $trace;
        } catch (Throwable $ignored) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational failure only. Keep diagnostics off the protocol stream and omit secrets.
            error_log('cm-fido-binkp: outbound debug save failed. Check private directory permissions and space.');
            return null;
        }
    }

    /** Record protocol milestones only. Never log passwords or untrusted remote text. */
    public static function debug_event($trace, string $command, array $details = []): void
    {
        if (!is_resource($trace)) return;
        try {
            $line = json_encode(['utc'=>gmdate('c'), 'command'=>$command] + $details, JSON_THROW_ON_ERROR) . "\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Private debug capture needs exclusive creation, restrictive permissions and exact byte counts.
            if (@fwrite($trace, $line) !== strlen($line) || !@fflush($trace)) throw new RuntimeException();
        } catch (Throwable $ignored) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational failure only. Keep diagnostics off the protocol stream and omit secrets.
            error_log('cm-fido-binkp: outbound debug event write failed.');
        }
    }

    /** Connect once, send one Type-2+ packet containing this node's queued messages, and require M_GOT. */
    public static function send_batch(array $node, array $system, array $messages, ?string $packet_override = null): array
    {
        if ($messages === [] || count($messages) > self::MAX_BATCH_MESSAGES) {
            throw new RuntimeException('The outbound message batch must contain between 1 and 100 messages.');
        }
        foreach ($messages as $message) {
            if (!is_array($message) || !self::valid_msgid((string) ($message['msgid'] ?? ''))) {
                throw new RuntimeException('An outbound FTN MSGID must include an eight-digit hexadecimal serial.');
            }
        }
        $address = self::normalize_address((string) ($node['address'] ?? ''));
        $endpoint = self::resolve_endpoint($node, $address);
        if ($address === null || $endpoint['host'] === '') {
            throw new RuntimeException('The selected remote node has no usable BinkP address and endpoint.');
        }
        $local_address = self::normalize_address((string) ($system['primary_aka'] ?? ''));
        if ($local_address === null) {
            throw new RuntimeException('The local primary FTN address is not configured.');
        }
        $akas = [$local_address];
        foreach (preg_split('/\r\n|\n|\r/', (string) ($system['additional_akas'] ?? '')) as $aka) {
            $canonical = self::normalize_address(trim($aka));
            if ($canonical !== null && !in_array($canonical, $akas, true)) {
                $akas[] = $canonical;
            }
        }
        $session_password = (string) ($node['binkp_password'] ?? '');
        $requires_secure = $session_password !== '';
        $packet_origin = self::normalize_address((string) ($system['packet_origin_aka'] ?? $local_address));
        if ($packet_origin === null) {
            throw new RuntimeException('The configured FTN packet origin is invalid.');
        }
        $packet = $packet_override === null
            ? self::make_packet($packet_origin, $address, (string) ($node['packet_password'] ?? ''), $messages)
            : $packet_override;
        if ($packet_override !== null && isset($system['packet_origin_aka'])) {
            $header = self::packet_header(self::address_parts($packet_origin), self::address_parts($address), '', 0);
            if (substr($packet, 0, 4) !== substr($header, 0, 4)
                || substr($packet, 20, 4) !== substr($header, 20, 4)
                || substr($packet, 34, 6) !== substr($header, 34, 6)
                || substr($packet, 46, 8) !== substr($header, 46, 8)) {
                throw new RuntimeException('The prebuilt FTN packet does not match this link’s source and destination.');
            }
        }
        if (strlen($packet) < 60) {
            throw new RuntimeException('The outbound FTN packet is incomplete.');
        }
        if (strlen($packet) > self::MAX_PACKET_BYTES) {
            throw new RuntimeException('The generated FTN packet exceeds the 10 MiB transfer limit.');
        }

        $offer = self::outbound_offer($node, $packet);
        $event_id = bin2hex(random_bytes(8));
        $transfer_summary = self::syslog_transfer_summary($address, $messages);
        $endpoint_label = $endpoint['host'] . ':' . $endpoint['port'];
        self::log_syslog_event('binkp_outbound_attempt', array_merge($transfer_summary, [
            'event_id' => $event_id,
            'endpoint' => $endpoint_label,
            'result' => 'connecting',
        ]));

        try {
            $ipv4_addresses = self::resolve_ipv4_addresses($endpoint['host']);
        } catch (Throwable $error) {
            self::log_syslog_event('binkp_outbound_failed', array_merge($transfer_summary, [
                'event_id' => $event_id,
                'endpoint' => $endpoint_label,
                'result' => 'failed',
                'stage' => 'endpoint_resolution',
            ]), defined('LOG_WARNING') ? LOG_WARNING : 4);
            throw $error;
        }

        $stream = false;
        $connected_ip = '';
        $connect_errors = [];
        foreach ($ipv4_addresses as $ipv4) {
            $errno = 0;
            $errstr = '';
            self::assert_contact_allowed($address);
            $candidate = @stream_socket_client(
                'tcp://' . $ipv4 . ':' . $endpoint['port'],
                $errno,
                $errstr,
                20,
                STREAM_CLIENT_CONNECT
            );
            if ($candidate !== false) {
                $stream = $candidate;
                $connected_ip = $ipv4;
                break;
            }
            $connect_errors[] = $ipv4 . ': ' . $errstr . ' (' . $errno . ')';
        }
        if ($stream === false) {
            self::log_syslog_event('binkp_outbound_failed', array_merge($transfer_summary, [
                'event_id' => $event_id,
                'endpoint' => $endpoint_label,
                'result' => 'failed',
                'stage' => 'connect',
            ]), defined('LOG_WARNING') ? LOG_WARNING : 4);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Transport diagnostic. Web callers escape the message when rendering it.
            throw new RuntimeException('Could not connect to the remote BinkP endpoint over IPv4 (' . implode('; ', $connect_errors) . ').');
        }
        stream_set_timeout($stream, 20);
        stream_set_blocking($stream, true);
        $stage = 'handshake';
        try {
            self::send_greeting($stream, $akas, $system);
            $remote_akas = [];
            $challenge = '';
            $remote_eob = false;
            while ($remote_akas === [] || ($requires_secure && $challenge === '')) {
                $frame = self::read_frame($stream);
                if ($frame['type'] !== 'command') {
                    throw new RuntimeException('The remote sent file data before completing the handshake.');
                }
                if ($frame['id'] === self::M_NUL) {
                    if (preg_match('/(?:^|\s)CRAM-MD5-([a-f0-9]{32})(?=$|\s)/i', $frame['argument'], $match)) {
                        $challenge = strtolower($match[1]);
                    }
                    continue;
                }
                if ($frame['id'] === self::M_ADR) {
                    $remote_akas = self::parse_akas($frame['argument']);
                    continue;
                }
                if ($frame['id'] === self::M_EOB) {
                    $remote_eob = true;
                    continue;
                }
                if ($frame['id'] === self::M_ERR || $frame['id'] === self::M_BSY) {
                    throw new RuntimeException('The remote rejected the BinkP handshake: ' . self::clean($frame['argument'], 180));
                }
                throw new RuntimeException('The remote sent an unexpected command during handshake.');
            }
            if (!self::address_list_has($address, $remote_akas)) {
                throw new RuntimeException('The remote did not announce the configured destination AKA.');
            }

            $stage = 'authentication';
            if ($requires_secure) {
                if ($challenge === '' || strlen($session_password) > 255) {
                    throw new RuntimeException('A valid remote CRAM-MD5 challenge was not received.');
                }
                $challenge_bytes = hex2bin($challenge);
                if ($challenge_bytes === false) {
                    throw new RuntimeException('The remote BinkP challenge was invalid.');
                }
                $response = 'CRAM-MD5-' . hash_hmac('md5', $challenge_bytes, $session_password);
            } else {
                $response = '-';
            }
            self::send_command($stream, self::M_PWD, $response);
            unset($session_password, $response, $challenge_bytes);

            $secure = null;
            while ($secure === null) {
                $frame = self::read_frame($stream);
                if ($frame['type'] !== 'command') {
                    throw new RuntimeException('The remote sent data before M_OK.');
                }
                if ($frame['id'] === self::M_NUL || $frame['id'] === self::M_ADR) {
                    continue;
                }
                if ($frame['id'] === self::M_EOB) {
                    $remote_eob = true;
                    continue;
                }
                if ($frame['id'] === self::M_OK) {
                    $secure = strtolower(trim($frame['argument'])) === 'secure';
                    break;
                }
                if ($frame['id'] === self::M_ERR || $frame['id'] === self::M_BSY) {
                    throw new RuntimeException('The remote rejected BinkP authentication: ' . self::clean($frame['argument'], 180));
                }
                throw new RuntimeException('The remote sent an unexpected command before M_OK.');
            }
            if ($requires_secure && !$secure) {
                throw new RuntimeException('The remote did not confirm an authenticated BinkP session.');
            }

            $stage = 'packet offer';
            $filename = $offer['filename'];
            $packet = $offer['bytes'];
            $size = strlen($packet);
            $mtime = $offer['mtime'];
            $trace = self::debug_outbound($system, $node, $address, $offer);
            if ($remote_eob) self::debug_event($trace, 'M_EOB', ['before_offer'=>true]);
            self::send_command($stream, self::M_FILE, $filename . ' ' . $size . ' ' . $mtime . ' 0');
            $stage = 'packet data transfer';
            self::send_data($stream, $packet);
            self::send_command($stream, self::M_EOB);
            $acknowledged = false;
            $resume_requests = 0;
            $stage = 'waiting for M_GOT acknowledgement';
            while (!$acknowledged || !$remote_eob) {
                $frame = self::read_frame($stream);
                if ($frame['type'] !== 'command') {
                    throw new RuntimeException('The remote sent unexpected data after packet transfer.');
                }
                if ($frame['id'] === self::M_NUL) {
                    continue;
                }
                if ($frame['id'] === self::M_EOB) {
                    self::debug_event($trace, 'M_EOB');
                    $remote_eob = true;
                    continue;
                }
                if ($frame['id'] === self::M_GET) {
                    $offset = self::verify_file_reply($frame['argument'], $filename, $size, $mtime, true);
                    // Offset zero is already being sent from the original M_FILE offer.
                    if ($offset === 0) {
                        continue;
                    }
                    if ($offset > $size) {
                        throw new RuntimeException('The remote requested a packet offset beyond the offered file size.');
                    }
                    if (++$resume_requests > 3) {
                        throw new RuntimeException('The remote requested too many packet retransmissions.');
                    }
                    // FTS-1026 requires the sender to re-offer the file with the
                    // requested offset before sending resumed file data.
                    self::send_command($stream, self::M_FILE, $filename . ' ' . $size . ' ' . $mtime . ' ' . $offset);
                    self::send_data($stream, substr($packet, $offset));
                    self::send_command($stream, self::M_EOB);
                    continue;
                }
                if ($frame['id'] === self::M_SKIP) {
                    throw new RuntimeException('The remote skipped the outbound packet.');
                }
                if ($frame['id'] === self::M_GOT) {
                    self::verify_file_reply($frame['argument'], $filename, $size, $mtime);
                    self::debug_event($trace, 'M_GOT', ['filename'=>$filename, 'bytes'=>$size, 'mtime'=>$mtime]);
                    $acknowledged = true;
                    continue;
                }
                if ($frame['id'] === self::M_ERR || $frame['id'] === self::M_BSY) {
                    throw new RuntimeException('The remote failed the packet transfer: ' . self::clean($frame['argument'], 180));
                }
                throw new RuntimeException('The remote sent an unexpected command after transfer.');
            }
            $result = [
                'endpoint' => $endpoint_label,
                'connected_ip' => $connected_ip,
                'remote_akas' => $remote_akas,
                'authentication' => $secure ? 'cram-md5' : 'no-password',
                'packet_filename' => $filename,
                'packet_bytes' => $size,
                'packet_sha256' => hash('sha256', $packet),
                'message_count' => count($messages),
            ];
            self::log_syslog_event('binkp_outbound_complete', array_merge($transfer_summary, [
                'event_id' => $event_id,
                'endpoint' => $endpoint_label,
                'connected_ip' => $connected_ip,
                'remote_akas' => $remote_akas,
                'authentication' => $result['authentication'],
                'result' => 'sent',
                'packet_filename' => $filename,
                'packet_bytes' => $size,
            ]));
            return $result;
        } catch (Throwable $error) {
            self::debug_event($trace ?? null, 'failed', ['stage'=>$stage]);
            self::log_syslog_event('binkp_outbound_failed', array_merge($transfer_summary, [
                'event_id' => $event_id,
                'endpoint' => $endpoint_label,
                'connected_ip' => $connected_ip,
                'result' => 'failed',
                'stage' => $stage,
            ]), defined('LOG_WARNING') ? LOG_WARNING : 4);
            throw new RuntimeException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Transport diagnostic. Web callers escape the message when rendering it.
                'BinkP ' . $stage . ' failed over IPv4 to ' . $connected_ip . ':' . $endpoint['port'] . ': ' . $error->getMessage(),
                0,
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous exception for diagnostics.
                $error
            );
        } finally {
            if (is_resource($stream)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This stream is the BinkP network socket.
                fclose($stream);
            }
        }
    }

    public static function resolve_endpoint(array $node, ?string $address = null): array
    {
        $host = trim((string) ($node['endpoint_host'] ?? ''));
        $port = filter_var($node['endpoint_port'] ?? 24554, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $port = $port === false ? 24554 : (int) $port;
        if ($host === '' && $address !== null && class_exists('CM_FIDO_Nodelist')) {
            $entry = CM_FIDO_Nodelist::find_by_address($address);
            if ($entry !== null && (empty($entry['directory_zone']) || (string) $entry['status'] === '')) {
                $details = CM_FIDO_Nodelist::connection_details($entry);
                if (!empty($details['binkp'])) {
                    $host = (string) $details['host'];
                    $port = (int) $details['port'];
                }
            }
        }
        if ($host !== '' && !self::is_valid_host($host)) {
            throw new RuntimeException('The configured remote BinkP host is invalid.');
        }
        return ['host' => strtolower($host), 'port' => $port];
    }

    /** Build a Type-2+ packet from queued message data for a controlled retry. */
    public static function build_packet(array $node, array $system, array $messages): string
    {
        if ($messages === [] || count($messages) > self::MAX_BATCH_MESSAGES) {
            throw new RuntimeException('The outbound message batch must contain between 1 and 100 messages.');
        }
        $address = self::normalize_address((string) ($node['address'] ?? ''));
        $local_address = self::normalize_address((string) ($system['packet_origin_aka'] ?? $system['primary_aka'] ?? ''));
        if ($address === null) {
            throw new RuntimeException('The selected remote node has an invalid FTN address.');
        }
        if ($local_address === null) {
            throw new RuntimeException('The local primary FTN address is not configured.');
        }
        $packet = self::make_packet($local_address, $address, (string) ($node['packet_password'] ?? ''), $messages);
        if (strlen($packet) > self::MAX_PACKET_BYTES) {
            throw new RuntimeException('The generated FTN packet exceeds the 10 MiB transfer limit.');
        }
        return $packet;
    }

    /** Build a Type-2+ packet containing public echomail addressed to one uplink. */
    public static function build_echomail_packet(array $node, array $system, array $messages): string
    {
        if ($messages === [] || count($messages) > self::MAX_BATCH_MESSAGES) {
            throw new RuntimeException('The outbound echomail batch must contain between 1 and 100 messages.');
        }
        $destination = self::normalize_address((string) ($node['address'] ?? ''));
        $origin = self::normalize_address((string) ($system['packet_origin_aka'] ?? $system['primary_aka'] ?? ''));
        if ($destination === null || $origin === null) {
            throw new RuntimeException('A valid local AKA and remote uplink address are required for echomail.');
        }
        $origin_parts = self::address_parts($origin);
        $destination_parts = self::address_parts($destination);
        $now = time();
        $packet = self::packet_header($origin_parts, $destination_parts, (string) ($node['packet_password'] ?? ''), $now);
        foreach ($messages as $message) {
            if (!is_array($message)) {
                throw new RuntimeException('An outbound echomail record is invalid.');
            }
            $tag = strtoupper(trim((string) ($message['area_tag'] ?? '')));
            $msgid = trim((string) ($message['msgid'] ?? ''));
            if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D', $tag) || !self::valid_msgid($msgid)) {
                throw new RuntimeException('An outbound echomail record has an invalid area tag or MSGID.');
            }
            $body = (string) ($message['body'] ?? '');
            if ($body === '' || strlen($body) > 1048576 || strpos($body, "\0") !== false) {
                throw new RuntimeException('An outbound echomail body is empty or exceeds the message limit.');
            }
            $author = self::clean((string) ($message['author_name'] ?? ''), 36);
            $subject = self::clean((string) ($message['subject'] ?? ''), 72);
            if ($author === '' || $subject === '') {
                throw new RuntimeException('An outbound echomail record needs a sender and subject.');
            }
            $reply = trim((string) ($message['reply_msgid'] ?? ''));
            $message_header = pack('v7', 2, $origin_parts['node'], $destination_parts['node'], $origin_parts['net'], $destination_parts['net'], 0, 0);
            $message_header .= self::packed_date((string) ($message['ftn_date'] ?? ''), $now);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field('All', 36);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field($author, 36);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field($subject, 72);

            $seen_by = $origin_parts['net'] . '/' . $origin_parts['node'];
            $uplink_seen_by = $destination_parts['net'] . '/' . $destination_parts['node'];
            if ($uplink_seen_by !== $seen_by) {
                $seen_by .= ' ' . $uplink_seen_by;
            }
            $path = $origin_parts['net'] . '/' . $origin_parts['node'];
            $text = 'AREA:' . $tag . "\r";
            $text .= "\x01MSGID: " . $msgid . "\r";
            if (self::valid_msgid($reply)) {
                $text .= "\x01REPLY: " . $reply . "\r";
            }
            $text .= "\x01PID: Anything Goes BBS " . CM_FIDO_VERSION . "\r";
            // Local echomail dates (including packed_date's fallback) are UTC. FTS-4008 omits '+'.
            $text .= "\x01TZUTC: 0000\r";
            $text .= "\x01TID: Anything Goes BBS " . CM_FIDO_VERSION . "\r";
            $text .= "\x01CHRS: UTF-8 4\r";
            $body = str_replace(["\r\n", "\n"], "\r", $body);
            // Rebuild only the final generated footer, including footers in older queued posts.
            $body = rtrim($body, "\r");
            $body = preg_replace_callback(
                '/(\r--- (?:Anything Goes BBS|Fido For WordPress)\r) ?\* Origin: (.*) \(([0-9]{1,5}:[0-9]{1,5}\/[0-9]{1,5}(?:\.[0-9]{1,5})?)(?:@[A-Za-z0-9._-]+)?\)\z/',
                static fn(array $match): string => $match[1] . self::echomail_origin_line($match[2], $match[3]),
                $body
            ) ?? $body;
            $text .= $body . "\r";
            $text .= 'SEEN-BY: ' . $seen_by . "\r";
            $text .= "\x01PATH: " . $path . "\r";
            $packet .= $message_header . $text . "\0";
            if (strlen($packet) > self::MAX_PACKET_BYTES) {
                throw new RuntimeException('The generated echomail packet exceeds the 10 MiB transfer limit.');
            }
        }
        return $packet . "\0\0";
    }

    /** Send a prebuilt echomail packet over the normal IPv4-only BinkP client. */
    public static function send_echomail_batch(array $node, array $system, array $messages, string $packet): array
    {
        return self::send_batch($node, $system, $messages, $packet);
    }

    /** Resolve only IPv4 addresses; outbound BinkP never opens an IPv6 socket. */
    private static function resolve_ipv4_addresses(string $host): array
    {
        $host = trim($host);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [$host];
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            throw new RuntimeException('The BinkP endpoint is an IPv6 address; outbound connections are IPv4-only.');
        }
        $addresses = gethostbynamel($host);
        if (!is_array($addresses)) {
            throw new RuntimeException('The BinkP endpoint has no IPv4 DNS address (A record).');
        }
        $addresses = array_values(array_unique(array_filter($addresses, static function ($address): bool {
            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        })));
        if ($addresses === []) {
            throw new RuntimeException('The BinkP endpoint has no IPv4 DNS address (A record).');
        }
        return $addresses;
    }

    private static function is_valid_host(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }
        return strlen($host) <= 253 && (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host);
    }

    private static function normalize_address(string $address): ?string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $m)) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $index) {
            if (isset($m[$index]) && $m[$index] !== '' && (int) $m[$index] > 65535) {
                return null;
            }
        }
        return (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3] .
            (isset($m[4]) && $m[4] !== '' ? '.' . (int) $m[4] : '') .
            '@' . strtolower(isset($m[5]) && $m[5] !== '' ? $m[5] : 'fidonet');
    }

    private static function address_list_has(string $expected, array $addresses): bool
    {
        $expected = self::normalize_address($expected);
        foreach ($addresses as $address) {
            $actual = self::normalize_address((string) $address);
            if ($expected !== null && $actual !== null && $expected === $actual) {
                return true;
            }
        }
        return false;
    }

    private static function parse_akas(string $argument): array
    {
        $values = preg_split('/\s+/', trim($argument), -1, PREG_SPLIT_NO_EMPTY);
        if (!$values || count($values) > 32) {
            throw new RuntimeException('The remote supplied an empty or oversized AKA list.');
        }
        $addresses = [];
        foreach ($values as $value) {
            $address = self::normalize_address($value);
            if ($address === null) {
                throw new RuntimeException('The remote supplied an invalid FTN AKA.');
            }
            $addresses[] = $address;
        }
        return array_values(array_unique($addresses));
    }

    private static function send_greeting($stream, array $akas, array $system): void
    {
        self::send_command($stream, self::M_NUL, 'SYS ' . self::protocol_text((string) ($system['bbs_name'] ?? ''), 80));
        self::send_command($stream, self::M_NUL, 'ZYZ ' . self::protocol_text((string) ($system['sysop_name'] ?? ''), 80));
        $location = implode(', ', array_filter([
            (string) ($system['location_city'] ?? ''),
            (string) ($system['location_state'] ?? ''),
            (string) ($system['location_country'] ?? ''),
        ]));
        self::send_command($stream, self::M_NUL, 'LOC ' . self::protocol_text($location, 120));
        if (!empty($system['ndl_capabilities'])) {
            self::send_command($stream, self::M_NUL, 'NDL ' . self::protocol_text((string) $system['ndl_capabilities'], 120));
        }
        if (!empty($system['binkp_phn'])) {
            self::send_command($stream, self::M_NUL, 'PHN ' . self::protocol_text((string) $system['binkp_phn'], 120));
        }
        self::send_command($stream, self::M_NUL, 'VER Anything Goes BBS/' . CM_FIDO_VERSION . ' binkp/1.0');
        self::send_command($stream, self::M_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
        self::send_command($stream, self::M_ADR, implode(' ', $akas));
    }

    private static function protocol_text(string $value, int $limit): string
    {
        $value = preg_replace('/[\x00-\x20\x7F]+/', ' ', trim($value)) ?? '';
        return substr($value, 0, $limit);
    }

    private static function send_command($stream, int $id, string $argument = ''): void
    {
        $payload = chr($id) . $argument;
        $length = strlen($payload);
        if ($length < 1 || $length > self::MAX_FRAME) {
            throw new RuntimeException('Outgoing BinkP command frame length is invalid.');
        }
        self::write_all($stream, pack('n', self::COMMAND_BIT | $length) . $payload);
    }

    private static function send_data($stream, string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $chunk = substr($bytes, $offset, self::MAX_FRAME);
            self::write_all($stream, pack('n', strlen($chunk)) . $chunk);
            $offset += strlen($chunk);
        }
    }

    private static function write_all($stream, string $bytes): void
    {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- This stream is the BinkP network socket.
            $written = @fwrite($stream, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('BinkP socket write failed.');
            }
            $offset += $written;
        }
    }

    private static function read_exact($stream, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- This stream is the BinkP network socket.
            $chunk = @fread($stream, $length - strlen($bytes));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($stream);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('BinkP session timed out.');
                }
                if (feof($stream)) {
                    throw new RuntimeException('The remote closed the BinkP connection unexpectedly.');
                }
                continue;
            }
            $bytes .= $chunk;
        }
        return $bytes;
    }

    private static function read_frame($stream): array
    {
        $word = (int) unpack('nvalue', self::read_exact($stream, 2))['value'];
        $is_command = ($word & self::COMMAND_BIT) !== 0;
        $length = $word & 0x7fff;
        if ($length < 1 || $length > self::MAX_FRAME) {
            throw new RuntimeException('The remote sent an invalid BinkP frame length.');
        }
        $payload = self::read_exact($stream, $length);
        return $is_command
            ? ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)]
            : ['type' => 'data', 'id' => null, 'argument' => $payload];
    }

    private static function verify_file_reply(string $argument, string $filename, int $size, int $mtime, bool $require_offset = false): int
    {
        $parts = preg_split('/\s+/', trim($argument));
        if (!is_array($parts) || count($parts) < 3 || $parts[0] !== $filename || (int) $parts[1] !== $size || (int) $parts[2] !== $mtime) {
            throw new RuntimeException('The remote BinkP file response did not match the packet offer.');
        }
        if (!$require_offset) {
            return 0;
        }
        if (!isset($parts[3]) || !preg_match('/^\d+$/D', $parts[3])) {
            throw new RuntimeException('The remote BinkP resume request did not include a valid offset.');
        }
        return (int) $parts[3];
    }

    private static function make_packet(string $origin, string $destination, string $packet_password, array $messages): string
    {
        $origin_parts = self::address_parts($origin);
        $destination_parts = self::address_parts($destination);
        $now = time();
        $header = self::packet_header($origin_parts, $destination_parts, $packet_password, $now);
        foreach ($messages as $message) {
            if (!is_array($message)) {
                throw new RuntimeException('An outbound message in the batch is invalid.');
            }
            if (!self::valid_msgid((string) ($message['msgid'] ?? ''))) {
                throw new RuntimeException('An outbound FTN MSGID must include an eight-digit hexadecimal serial.');
            }
            $final_destination = self::normalize_address((string) ($message['recipient_address'] ?? $destination));
            $message_destination = self::normalize_address((string) ($message['message_address'] ?? '')) ?: $final_destination;
            if ($final_destination === null || $message_destination === null) {
                throw new RuntimeException('An outbound message has an invalid FTN recipient or routing address.');
            }
            $final_parts = self::address_parts($final_destination);
            $message_destination_parts = self::address_parts($message_destination);
            $attributes = 0x0001; // Private.
            if (!empty($message['crash_direct'])) {
                $attributes |= 0x0002; // Crash.
            }
            $message_header = pack('v7', 2, $origin_parts['node'], $message_destination_parts['node'], $origin_parts['net'], $message_destination_parts['net'], $attributes, 0);
            $message_header .= self::packed_date((string) ($message['date'] ?? ''), $now);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field((string) ($message['to_name'] ?? ''), 36);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field((string) ($message['from_name'] ?? ''), 36);
            $message_header .= CM_FIDO_Packed_Message::encode_text_field((string) ($message['subject'] ?? ''), 72);
            $control = "\x01INTL " . self::node_address($final_parts) . ' ' . self::node_address($origin_parts) . "\r";
            if ($final_parts['point'] > 0) {
                $control .= "\x01TOPT " . $final_parts['point'] . "\r";
            }
            if ($origin_parts['point'] > 0) {
                $control .= "\x01FMPT " . $origin_parts['point'] . "\r";
            }
            $control .= "\x01MSGID: " . (string) ($message['msgid'] ?? '') . "\r";
            $reply = (string) ($message['reply_msgid'] ?? '');
            if (strlen($reply) <= 255 && self::valid_msgid($reply)) {
                $control .= "\x01REPLY: " . $reply . "\r";
            }
            $control .= "\x01PID: Anything Goes BBS " . CM_FIDO_VERSION . "\r\x01CHRS: UTF-8 4\r";
            $body = str_replace(["\0", "\r\n", "\n", "\r"], ['', "\r", "\r", "\r"], (string) ($message['body'] ?? ''));
            $header .= $message_header . $control . $body . "\r\0";
        }
        return $header . "\0\0";
    }

    private static function packet_header(array $origin_parts, array $destination_parts, string $packet_password, int $now): string
    {
        $password = strtoupper($packet_password);
        if (strlen($password) > 8 || !preg_match('/^[A-Z0-9]*$/', $password)) {
            throw new RuntimeException('The FTN packet password must be at most eight letters or digits.');
        }
        $header = str_repeat("\0", 58);
        $header = substr_replace($header, pack('v', $origin_parts['node']), 0, 2);
        $header = substr_replace($header, pack('v', $destination_parts['node']), 2, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('Y', $now)), 4, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('n', $now) - 1), 6, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('j', $now)), 8, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('G', $now)), 10, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('i', $now)), 12, 2);
        $header = substr_replace($header, pack('v', (int) gmdate('s', $now)), 14, 2);
        $header = substr_replace($header, pack('v', 2), 18, 2);
        $header = substr_replace($header, pack('v', $origin_parts['point'] > 0 ? 0xffff : $origin_parts['net']), 20, 2);
        $header = substr_replace($header, pack('v', $destination_parts['net']), 22, 2);
        $header = substr_replace($header, self::fixed($password, 8), 26, 8);
        $header = substr_replace($header, pack('v', $origin_parts['zone']), 34, 2);
        $header = substr_replace($header, pack('v', $destination_parts['zone']), 36, 2);
        // FSC-0048 uses AuxNet for the boss net of a packet sent by a point.
        $header = substr_replace($header, pack('v', $origin_parts['point'] > 0 ? $origin_parts['net'] : 0), 38, 2);
        $header = substr_replace($header, pack('v', 0x0100), 40, 2); // Byte-swapped validation copy.
        $header = substr_replace($header, pack('v', 0x0001), 44, 2); // Type-2+ capability.
        $header = substr_replace($header, pack('v', $origin_parts['zone']), 46, 2);
        $header = substr_replace($header, pack('v', $destination_parts['zone']), 48, 2);
        $header = substr_replace($header, pack('v', $origin_parts['point']), 50, 2);
        $header = substr_replace($header, pack('v', $destination_parts['point']), 52, 2);

        return $header;
    }

    private static function packed_date(string $value, int $now): string
    {
        // Accept the single-space form from older data, then write the FTS-0001 spelling.
        $value = preg_replace('/^(\d{2} [A-Z][a-z]{2} \d{2}) +/', '$1  ', trim($value)) ?? '';
        $parsed = strlen($value) === 19 && strpos($value, "\0") === false
            ? \DateTimeImmutable::createFromFormat('!d M y  H:i:s', $value, new \DateTimeZone('UTC'))
            : false;
        if (!$parsed || $parsed->format('d M y  H:i:s') !== $value) {
            $value = gmdate('d M y  H:i:s', $now);
        }
        return $value . "\0";
    }

    private static function node_address(array $parts): string
    {
        return $parts['zone'] . ':' . $parts['net'] . '/' . $parts['node'];
    }

    public static function echomail_origin_line(string $name, string $address): string
    {
        $prefix = ' * Origin: ';
        $suffix = ' (' . self::address_core($address) . ')';
        // Keep the complete address and conservatively fit the line in 79 wire bytes.
        $name = self::clean($name, 79 - strlen($prefix . $suffix));
        while ($name !== '' && preg_match('//u', $name) !== 1) {
            $name = substr($name, 0, -1);
        }
        return $prefix . rtrim($name !== '' ? $name : 'Anything Goes BBS') . $suffix;
    }

    private static function address_parts(string $address): array
    {
        if (!preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?/', $address, $m)) {
            throw new RuntimeException('An FTN address could not be parsed for packet generation.');
        }
        return ['zone' => (int) $m[1], 'net' => (int) $m[2], 'node' => (int) $m[3], 'point' => isset($m[4]) ? (int) $m[4] : 0];
    }

    private static function address_core(string $address): string
    {
        return (string) preg_replace('/@[^@]+$/', '', $address);
    }

    private static function fixed(string $value, int $length): string
    {
        $value = str_replace("\0", '', $value);
        if (strlen($value) > $length) {
            throw new RuntimeException('An FTN packet field exceeds its standard length.');
        }
        return str_pad($value, $length, "\0");
    }

    private static function clean(string $value, int $length): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- The standalone BinkP client also runs without WordPress.
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', strip_tags($value)) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        $truncated = substr($value, 0, $length);
        if (strlen($value) > $length && preg_match('//u', $value) === 1) {
            while (preg_match('//u', $truncated) !== 1) {
                $truncated = substr($truncated, 0, -1);
            }
        }
        return $truncated;
    }
}
