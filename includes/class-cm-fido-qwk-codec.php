<?php
defined('ABSPATH') || exit;

/** Classic QWK records and ZIP containers shared by the caller interfaces. */
final class CM_FIDO_QWK_Codec
{
    public const MAX_BYTES = 4 * 1024 * 1024;
    public const MAX_BODY = 65536;
    public const MAX_MESSAGES = 3000;
    private const RECORD = 128;
    private const CP437_HIGH = 'ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■ ';

    private static function code_page(): array
    {
        static $map;
        if ($map === null) {
            $map = array_combine(array_map('chr', range(128, 255)), preg_split('//u', self::CP437_HIGH, -1, PREG_SPLIT_NO_EMPTY));
        }
        return $map;
    }

    public static function available(): bool
    {
        return class_exists('ZipArchive');
    }

    public static function text(string $value): string
    {
        // 0xE3 is reserved as the hard line break in a QWK message.
        static $encoded;
        $encoded ??= array_flip(self::code_page());
        $converted = preg_replace_callback('/[^\x20-\x7e]/u', static function (array $character) use ($encoded): string {
            $value = $character[0];
            if (strlen($value) === 1) {
                return ' ';
            }
            $byte = $encoded[$value] ?? '?';
            return $byte === "\xe3" ? '?' : $byte;
        }, $value);
        return $converted ?? preg_replace('/[^\x20-\x7e]/', ' ', $value);
    }

    /** Only caller downloads interpret ANSI. Network records use message() unchanged. */
    public static function download_message(int $conference, object $row, int $sequence, bool $color): string
    {
        $rendered = CM_FIDO_ANSI::render($row->body, $row->ansi_source ?? null);
        $prefix = isset($row->origin_address)
            ? self::text("FTN sender: " . $row->sender . " @ " . $row->origin_address) . "\xe3" : '';
        if ($color && !empty($rendered['lines'])) {
            $body = $prefix;
            foreach ($rendered['lines'] as $index => $runs) {
                if ($index > 0) { $body .= "\xe3"; }
                // Only generated SGR bypasses the normal CP437 control filter.
                $parts = preg_split('/(\x1b\[[0-9;]*m)/', CM_FIDO_ANSI::sgr($runs), -1, PREG_SPLIT_DELIM_CAPTURE);
                foreach ($parts as $i => $part) {
                    $body .= $i % 2 ? $part : self::text($part);
                }
                // Prefer the full plain message to cutting a control or losing a reset.
                if (strlen($body) > self::MAX_BODY) { break; }
            }
            if (strlen($body) <= self::MAX_BODY) {
                return self::record($conference, $row, $sequence, $body);
            }
        }
        return self::record($conference, $row, $sequence, $prefix . self::plain_body($rendered['plain'] ?? $row->body));
    }

    public static function message(int $conference, object $row, int $sequence): string
    {
        return self::record($conference, $row, $sequence, self::plain_body($row->body));
    }

    private static function plain_body(string $body): string
    {
        return implode("\xe3", array_map([self::class, 'text'], preg_split('/\r\n|\r|\n/', $body)));
    }

    private static function record(int $conference, object $row, int $sequence, string $body): string
    {
        if (strlen($body) > self::MAX_BODY) {
            $notice = "\xe3[Message shortened for offline reading]";
            $body = substr($body, 0, self::MAX_BODY - strlen($notice)) . $notice;
        }
        $blocks = (int) ceil(strlen($body) / self::RECORD);
        $date = strtotime($row->posted_at . ' UTC') ?: time();
        $header = (!empty($row->private) ? '*' : ' ') . str_pad((string) $row->message_number, 7, ' ', STR_PAD_LEFT)
            . gmdate('m-d-yH:i', $date)
            . str_pad(substr(self::text(!empty($row->private) ? (string) $row->recipient : 'ALL'), 0, 25), 25)
            . str_pad(substr(self::text($row->sender), 0, 25), 25)
            . str_pad(substr(self::text($row->subject), 0, 25), 25)
            . str_repeat(' ', 12)
            . str_pad((string) $row->reply_number, 8, ' ', STR_PAD_LEFT)
            . str_pad((string) ($blocks + 1), 6, ' ', STR_PAD_LEFT)
            . "\xe1" . pack('vv', $conference, $sequence) . ' ';
        return $header . str_pad($body, $blocks * self::RECORD);
    }

    public static function index(int $record, int $conference): string
    {
        $ieee = unpack('V', pack('g', (float) $record))[1];
        $exponent = ($ieee >> 23) + 2;
        // The legacy index includes only the low byte of the conference number.
        return pack('V', ($ieee & 0x7fffff) | ($exponent << 24)) . chr($conference & 0xff);
    }

    public static function archive(array $files): string
    {
        $path = self::temporary_file();
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the QWK ZIP.');
            }
            try {
                foreach ($files as $name => $bytes) {
                    if (!$zip->addFromString($name, $bytes)) {
                        throw new RuntimeException('Could not write a QWK ZIP member.');
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            $bytes = $closed ? file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                throw new RuntimeException('Could not read the completed QWK ZIP.');
            }
            return $bytes;
        } finally {
            unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up the temporary file created for this binary ZIP operation.
        }
    }

    /** Validate all record boundaries before the caller attempts any posting. */
    public static function replies(string $archive, string $boardId): array
    {
        $data = self::reply_member($archive, $boardId);
        $size = strlen($data);
        if ($size <= self::RECORD || $size % self::RECORD !== 0
            || strcasecmp(rtrim(substr($data, 0, self::RECORD), " \0"), $boardId) !== 0) {
            throw new RuntimeException('Invalid REP board record or file length.');
        }

        $replies = [];
        for ($offset = self::RECORD; $offset < $size; $offset += $length) {
            $header = substr($data, $offset, self::RECORD);
            $blocks = trim(substr($header, 116, 6), ' ');
            if (!ctype_digit($blocks) || (int) $blocks < 1 || count($replies) >= self::MAX_MESSAGES) {
                throw new RuntimeException('Invalid REP block count or too many messages.');
            }
            $length = (int) $blocks * self::RECORD;
            if ($length > $size - $offset || $length > self::MAX_BODY + self::RECORD || $length === self::RECORD) {
                throw new RuntimeException('Truncated or oversized REP message.');
            }
            $ascii = trim(substr($header, 1, 7), ' ');
            $reference = trim(substr($header, 108, 8), ' ');
            $binary = unpack('v', substr($header, 123, 2))[1];
            $conference = ctype_digit($ascii) ? (int) $ascii : 0;
            $body = rtrim(substr($data, $offset + self::RECORD, $length - self::RECORD), " \0");
            $recipient = self::decode(trim(substr($header, 21, 25), " \0"));
            $newPrivate = ($reference === '' || (ctype_digit($reference) && (int) $reference === 0)) && $recipient !== '';
            $reply = [
                'conference' => $conference,
                'reference' => (int) $reference,
                'public' => $conference >= 1 && $conference <= 65535 && ($binary === 0 || $binary === $conference)
                    && ($reference === '' || ctype_digit($reference))
                    && in_array($header[0], [' ', '-'], true)
                    && in_array($header[122], ["\xe1", " ", "\0"], true)
                    && trim(substr($header, 96, 12), " \0") === '',
                'private' => $conference === 0 && ctype_digit($ascii) && $binary === 0
                    && ((ctype_digit($reference) && (int) $reference > 0) || $newPrivate)
                    && in_array($header[0], ['*', '+'], true)
                    && in_array($header[122], ["\xe1", " ", "\0"], true)
                    && trim(substr($header, 96, 12), " \0") === '',
                'subject' => self::decode(trim(substr($header, 71, 25), " \0")),
                'body' => self::decode(str_replace("\xe3", "\n", $body)),
            ];
            if ($reply['private'] && $newPrivate) { $reply['recipient'] = $recipient; }
            $replies[] = $reply;
        }
        return $replies;
    }

    /** Parse flat, checksum-verified network members, with a total expanded size limit. */
    public static function network_members(string $archive): array
    {
        if ($archive === '' || strlen($archive) > self::MAX_BYTES) { throw new RuntimeException('Network ZIP size invalid.'); }
        $path = self::temporary_file();
        try {
            if (file_put_contents($path, $archive) !== strlen($archive)) { throw new RuntimeException('Could not stage network ZIP.'); }
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) { throw new RuntimeException('Invalid network ZIP.'); }
            try {
                if ($zip->numFiles > 256) { throw new RuntimeException('Too many network members.'); }
                $members = []; $total = 0;
                for ($i = 0; $i < $zip->numFiles; ++$i) {
                    $entry = $zip->statIndex($i);
                    $name = strtoupper($entry['name'] ?? '');
                    if (!$entry || !preg_match('/^[A-Z0-9][A-Z0-9._ -]{0,127}$/D', $name)
                        || isset($members[$name]) || !empty($entry['encryption_method'])
                        || ($total += $entry['size']) > self::MAX_BYTES) { throw new RuntimeException('Invalid network ZIP member.'); }
                    $data = $zip->getFromIndex($i, self::MAX_BYTES);
                    if ($data === false || strlen($data) !== $entry['size'] || hash('crc32b', $data) !== sprintf('%08x', $entry['crc'])) {
                        throw new RuntimeException('Network ZIP checksum failed.');
                    }
                    $members[$name] = $data;
                }
                return $members;
            } finally { $zip->close(); }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the private temporary ZIP immediately after closing ZipArchive, including on decode failure.
        } finally { unlink($path); }
    }

    /** Synchronet HEADERS.DAT uses hexadecimal byte-offset sections. Never use INI evaluation. */
    public static function network_headers(string $data): array
    {
        $sections = []; $section = null;
        foreach (preg_split('/\r\n|\r|\n/', $data) as $line) {
            if ($line === '' || $line[0] === ';') { continue; }
            if (preg_match('/^\[([0-9a-f]{1,8})\]$/iD', trim($line), $m)) {
                $section = (int) hexdec($m[1]);
                if (isset($sections[$section])) { throw new RuntimeException('Duplicate QWK header offset.'); }
                $sections[$section] = [];
            } elseif ($section === null && $line[0] === '[') {
                // A board-ID metadata section is not an individual message.
                continue;
            } elseif ($section !== null && preg_match('/^([A-Za-z0-9-]+)\s*[:=]\s*(.*)$/D', $line, $m)) {
                $key = strtolower($m[1]);
                if (!isset($sections[$section][$key])) { $sections[$section][$key] = $m[2]; }
            }
        }
        return $sections;
    }

    /** Synchronet VOTING.DAT: hexadecimal offset marker followed by a typed event section. */
    public static function network_votes(string $data): array
    {
        $result = []; $offset = null; $active = false;
        foreach (preg_split('/\r\n|\r|\n/', $data) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';') { continue; }
            if (preg_match('/^\[([0-9a-f]{1,8})\]$/iD', $line, $m)) {
                $offset = (int) hexdec($m[1]); $active = false;
                if (isset($result[$offset])) { throw new RuntimeException('Duplicate voting offset.'); }
            } elseif (!$active && $offset !== null && preg_match('/^\[(poll|vote|close):([^\x00-\x20\]]{1,200})\]$/iD', $line, $m)) {
                $result[$offset] = ['kind' => strtolower($m[1]), 'msgid' => $m[2], 'fields' => []]; $active = true;
            } elseif ($active && preg_match('/^([A-Za-z0-9-]{1,80})\s*[:=]\s*(.{0,4096})$/D', $line, $m)) {
                $key = strtolower($m[1]);
                if (isset($result[$offset]['fields'][$key])) { throw new RuntimeException('Duplicate voting field.'); }
                $result[$offset]['fields'][$key] = $m[2];
            } else { throw new RuntimeException('Invalid voting data.'); }
            if (count($result) > self::MAX_MESSAGES) { throw new RuntimeException('Too many votes.'); }
        }
        return $result;
    }

    public static function voting_record(int $conference, array $event, int $offset, bool $rep): array
    {
        $row = (object) ['message_number' => $rep ? $conference : 1, 'sender' => $event['fields']['sender'] ?? 'SYSOP',
            'subject' => $event['fields']['subject'] ?? 'Voting', 'body' => '', 'posted_at' => gmdate('Y-m-d H:i:s'), 'reply_number' => 0];
        $record = self::message($conference, $row, 0);
        $record[0] = 'V';
        $fields = $event['fields'];
        $fields['conference'] = (string) $conference;
        $text = '[' . dechex($offset) . "]\n[" . $event['kind'] . ':' . $event['msgid'] . "]\n";
        foreach ($fields as $key => $value) { $text .= $key . ': ' . $value . "\n"; }
        self::network_votes($text);
        return ['record' => $record, 'voting' => $text . "\n"];
    }

    /** Read a QWK or network REP, keeping public and private records distinct. */
    public static function network_messages(string $archive, ?string $repBoard = null, bool $allowPrivate = false, bool $allowVotes = false): array
    {
        $members = self::network_members($archive);
        $name = $repBoard === null ? 'MESSAGES.DAT' : strtoupper($repBoard) . '.MSG';
        $data = $members[$name] ?? '';
        $headers = self::network_headers($members['HEADERS.DAT'] ?? '');
        $votes = self::network_votes($members['VOTING.DAT'] ?? '');
        $size = strlen($data);
        if ($size < 128 || $size % 128 !== 0
            || ($repBoard !== null && strcasecmp(rtrim(substr($data, 0, 128), " \0"), $repBoard) !== 0)) {
            throw new RuntimeException('Invalid network message file.');
        }
        $messages = [];
        for ($offset = 128; $offset < $size; $offset += $length) {
            $header = substr($data, $offset, 128);
            $blocks = trim(substr($header, 116, 6));
            if (!ctype_digit($blocks) || (int) $blocks < 1 || count($messages) >= self::MAX_MESSAGES) {
                throw new RuntimeException('Invalid network message blocks.');
            }
            $length = (int) $blocks * 128;
            if ($length > $size - $offset || $length > self::MAX_BODY + 128) { throw new RuntimeException('Invalid network message length.'); }
            $conference = unpack('v', substr($header, 123, 2))[1];
            if ($repBoard !== null) {
                $ascii = trim(substr($header, 1, 7));
                if (!ctype_digit($ascii) || (int) $ascii > 65535 || ($conference !== 0 && $conference !== (int) $ascii)) {
                    throw new RuntimeException('Conflicting network REP conference.');
                }
                $conference = (int) $ascii;
            }
            if ($header[0] === 'V') {
                $event = $votes[$offset] ?? null;
                if (!$allowVotes || !$event || $conference === 0 || $length !== 128
                    || (string) $conference !== ($event['fields']['conference'] ?? '') || $header[122] !== "\xe1") {
                    throw new RuntimeException('Invalid or disabled voting record.');
                }
                $messages[] = ['conference' => $conference, 'vote' => $event, 'msgid' => $event['msgid'],
                    'via' => $event['fields']['sendernetaddr'] ?? '', 'private' => false];
                unset($votes[$offset]); continue;
            }
            if ($length === 128) { throw new RuntimeException('Empty network message.'); }
            $private = $conference === 0 && in_array($header[0], ['*', '+'], true);
            if ((!$private && ($conference === 0 || !in_array($header[0], [' ', '-'], true))) ||
                ($private && !$allowPrivate) || $header[122] !== "\xe1") {
                throw new RuntimeException('Unsupported private, voting or invalid network message.');
            }
            $meta = $headers[$offset] ?? [];
            $utf8 = strcasecmp($meta['utf8'] ?? '', 'true') === 0;
            $decode = static function (string $value) use ($utf8): string {
                if (!$utf8) { return self::decode($value); }
                if (!preg_match('//u', $value)) { throw new RuntimeException('Invalid UTF-8 in network record.'); }
                return preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $value);
            };
            $raw = rtrim(substr($data, $offset + 128, $length - 128), " \0");
            $body = $decode($utf8 ? $raw : str_replace("\xe3", "\n", $raw));
            $metadata = [];
            $netmailAddress = '';
            $lines = explode("\n", str_replace("\r", '', $body));
            if ($private && strcasecmp(trim(substr($header, 21, 25)), 'NETMAIL') === 0 && $lines && preg_match('/^.+@[A-Z0-9]{1,8}$/iD', $lines[0])) { $netmailAddress = array_shift($lines) . "\n"; }
            while ($lines && preg_match('/^(@VIA|@MSGID|@REPLY|@TZ|@REPLYTO|FROM|TO|SUBJECT):[ ]*(.*)$/iD', $lines[0], $m)) {
                $metadata[strtoupper($m[1])] = trim($m[2]); array_shift($lines);
            }
            $msgid = $meta['message-id'] ?? $metadata['@MSGID'] ?? '';
            if ($msgid === '' && $private) { $msgid = '<private-' . hash('sha256', $header . $raw) . '@qwk>'; }
            if ($msgid === '' || strlen($msgid) > 200 || preg_match('/[\x00-\x20\x7f]/', $msgid)) {
                throw new RuntimeException('Network message requires a valid stable Message-ID.');
            }
            $sender = $decode($meta['sender'] ?? trim(substr($header, 46, 25)));
            $recipient = isset($meta['to']) ? $decode($meta['to']) : ($metadata['TO'] ?? $decode(trim(substr($header, 21, 25))));
            $subject = isset($meta['subject']) ? $decode($meta['subject']) : ($metadata['SUBJECT'] ?? $decode(trim(substr($header, 71, 25))));
            $messages[] = [
                'conference' => $conference, 'private' => $private, 'sender' => $sender,
                'recipient' => $recipient, 'recipient_net' => $meta['tonetaddr'] ?? '',
                'subject' => $subject, 'body' => $netmailAddress . implode("\n", $lines), 'msgid' => $msgid,
                'via' => $meta['sendernetaddr'] ?? $metadata['@VIA'] ?? '', 'reply' => $meta['in-reply-to'] ?? $metadata['@REPLY'] ?? '',
            ];
        }
        if ($votes) { throw new RuntimeException('Unmatched voting records.'); }
        return $messages;
    }

    /** Network records with optional QWKE full fields and Synchronet UTF-8 headers. */
    public static function network_record(int $conference, object $row, string $msgid, int $offset, bool $utf8 = false, bool $rep = true): array
    {
        $row = clone $row;
        $row->message_number = $rep ? $conference : ($row->message_number ?? 1);
        $row->reply_number = 0;
        $line = static fn(string $v): string => trim(str_replace(["\r", "\n", "\0"], ' ', $v));
        $prefix = '@MSGID: ' . $line($msgid) . "\n";
        if (!empty($row->via)) { $prefix .= '@VIA: ' . $line($row->via) . "\n"; }
        if (!empty($row->reply)) { $prefix .= '@REPLY: ' . $line($row->reply) . "\n"; }
        if (strlen($row->subject) > 25) { $prefix .= 'Subject: ' . $line($row->subject) . "\n"; }
        if (!empty($row->private) && strlen($row->recipient) > 25) { $prefix .= 'To: ' . $line($row->recipient) . "\n"; }
        if (!empty($row->private) && strcasecmp($row->recipient, 'NETMAIL') === 0 && str_contains($row->body, "\n")) {
            [$address, $rest] = explode("\n", $row->body, 2);
            $row->body = $address . "\n" . $prefix . $rest;
        } else { $row->body = $prefix . $row->body; }
        $record = self::message($conference, $row, 0);
        $hdrs = '';
        if ($utf8) {
            $raw = str_replace(["\r\n", "\r"], "\n", $row->body);
            if (strlen($raw) > self::MAX_BODY) { throw new RuntimeException('UTF-8 network message exceeds size limit.'); }
            if (!preg_match('//u', $raw)) { throw new RuntimeException('Invalid UTF-8 network body.'); }
            $blocks = (int) ceil(strlen($raw) / 128);
            $record = substr_replace(substr($record, 0, 128), str_pad((string) ($blocks + 1), 6, ' ', STR_PAD_LEFT), 116, 6)
                . str_pad($raw, $blocks * 128);
            $hdrs = '[' . dechex($offset) . "]\nUtf8 = true\nMessage-ID: " . $line($msgid)
                . "\nSender: " . $line($row->sender) . "\nSubject: " . $line($row->subject)
                . "\nTo: " . $line($row->recipient ?? 'ALL') . "\n";
            if (!empty($row->via)) { $hdrs .= 'SenderNetAddr: ' . $line($row->via) . "\n"; }
            if (!empty($row->reply)) { $hdrs .= 'In-Reply-To: ' . $line($row->reply) . "\n"; }
            if (!empty($row->recipient_net)) { $hdrs .= 'ToNetAddr: ' . $line($row->recipient_net) . "\n"; }
            $hdrs .= "\n";
        }
        return ['record' => substr_replace($record, '  *', 125, 3), 'headers' => $hdrs];
    }

    public static function network_reply(int $conference, object $row, string $msgid): string
    {
        return self::network_record($conference, $row, $msgid, 128)['record'];
    }

    private static function decode(string $bytes): string
    {
        $clean = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $bytes);
        return strtr($clean, self::code_page());
    }

    private static function reply_member(string $archive, string $boardId): string
    {
        if ($archive === '' || strlen($archive) > self::MAX_BYTES) {
            throw new RuntimeException('The REP ZIP is empty or exceeds 4 MiB.');
        }
        $path = self::temporary_file();
        try {
            if (file_put_contents($path, $archive) !== strlen($archive)) {
                throw new RuntimeException('Could not stage the REP ZIP.');
            }
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid REP ZIP.');
            }
            try {
                $entry = $zip->statIndex(0);
                if ($zip->numFiles !== 1 || !$entry || strcasecmp($entry['name'], $boardId . '.MSG') !== 0
                    || $entry['size'] > self::MAX_BYTES || !empty($entry['encryption_method'])) {
                    throw new RuntimeException('The REP ZIP must contain one unencrypted MSG file for this BBS.');
                }
                $data = $zip->getFromIndex(0, self::MAX_BYTES);
                if ($data === false || strlen($data) !== $entry['size'] || hash('crc32b', $data) !== sprintf('%08x', $entry['crc'])) {
                    throw new RuntimeException('Could not read the REP message file or its checksum failed.');
                }
                return $data;
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up the temporary file created for this binary ZIP operation.
        }
    }

    private static function temporary_file(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cmfido-qwk-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary archive.');
        }
        return $path;
    }
}
