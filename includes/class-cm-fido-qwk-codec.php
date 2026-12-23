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

    public static function message(int $conference, object $row, int $sequence): string
    {
        $body = implode("\xe3", array_map([self::class, 'text'], preg_split('/\r\n|\r|\n/', $row->body)));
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

    /** Read public messages from a classic Synchronet hub QWK without extracting ZIP members. */
    public static function network_messages(string $archive): array
    {
        if ($archive === '' || strlen($archive) > self::MAX_BYTES) {
            throw new RuntimeException('Hub QWK is empty or oversized.');
        }
        $path = self::temporary_file();
        try {
            if (file_put_contents($path, $archive) !== strlen($archive)) {
                throw new RuntimeException('Could not stage hub QWK.');
            }
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid hub QWK ZIP.');
            }
            try {
                $index = $zip->locateName('MESSAGES.DAT', ZipArchive::FL_NOCASE);
                $entry = $index === false ? false : $zip->statIndex($index);
                if (!$entry || $entry['size'] > self::MAX_BYTES || !empty($entry['encryption_method'])) {
                    throw new RuntimeException('Missing or oversized hub MESSAGES.DAT.');
                }
                $data = $zip->getFromIndex($index, self::MAX_BYTES);
                if ($data === false || strlen($data) !== $entry['size'] || hash('crc32b', $data) !== sprintf('%08x', $entry['crc'])) {
                    throw new RuntimeException('Hub MESSAGES.DAT checksum failed.');
                }
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
        $size = strlen($data);
        if ($size < 128 || $size % 128 !== 0) {
            throw new RuntimeException('Invalid hub QWK record length.');
        }
        $messages = [];
        for ($offset = 128; $offset < $size; $offset += $length) {
            $header = substr($data, $offset, 128);
            $blocks = trim(substr($header, 116, 6));
            if (!ctype_digit($blocks) || (int) $blocks < 2 || count($messages) >= self::MAX_MESSAGES) {
                throw new RuntimeException('Invalid hub message blocks.');
            }
            $length = (int) $blocks * 128;
            if ($length > $size - $offset || $length > self::MAX_BODY + 128) {
                throw new RuntimeException('Truncated or oversized hub message.');
            }
            $conference = unpack('v', substr($header, 123, 2))[1];
            if ($conference === 0 || !in_array($header[0], [' ', '-'], true) || $header[122] !== "\xe1") {
                throw new RuntimeException('Hub contains unsupported private, voting or invalid messages.');
            }
            $body = self::decode(str_replace("\xe3", "\n", rtrim(substr($data, $offset + 128, $length - 128), " \0")));
            $metadata = [];
            $lines = explode("\n", $body);
            while ($lines && preg_match('/^@(VIA|MSGID|REPLY|TZ|REPLYTO):[ ]*(.*)$/iD', $lines[0], $m)) {
                $metadata[strtoupper($m[1])] = trim($m[2]);
                array_shift($lines);
            }
            $msgid = $metadata['MSGID'] ?? '';
            if ($msgid === '' || strlen($msgid) > 200 || preg_match('/[\x00-\x20\x7f]/', $msgid)) {
                throw new RuntimeException('Hub must supply a valid @MSGID on every public message.');
            }
            $messages[] = [
                'conference' => $conference,
                'sender' => self::decode(trim(substr($header, 46, 25))),
                'subject' => self::decode(trim(substr($header, 71, 25))),
                'body' => implode("\n", $lines),
                'msgid' => $msgid, 'via' => $metadata['VIA'] ?? '',
                'reply' => $metadata['REPLY'] ?? '',
            ];
        }
        return $messages;
    }

    /** Classic network REP uses the hub conference in both fields and preserves stable message IDs. */
    public static function network_reply(int $conference, object $row, string $msgid): string
    {
        $row = clone $row;
        $row->message_number = $conference;
        $row->reply_number = 0;
        $row->body = '@MSGID: ' . $msgid . "\n" . $row->body;
        $record = self::message($conference, $row, 0);
        return substr_replace($record, '   ', 125, 3);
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
