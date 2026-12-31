<?php

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** FTS-0001 Type 2 packed message fields, shared by writers and importers. */
final class CM_FIDO_Packed_Message
{
    /** Preserve the author's wall clock. FTN dates alone do not identify a timezone. */
    public static function origin_time(string $value): string
    {
        $value = preg_replace('/[ \t]+/', ' ', trim($value));
        if (!preg_match('/^\d{1,2} [A-Za-z]{3} (\d{2}|\d{4}) \d{1,2}:\d{2}(:\d{2})?$/D', $value, $parts)) {
            return 'Unknown';
        }
        $format = '!j M ' . (strlen($parts[1]) === 2 ? 'y' : 'Y') . ' G:i' . (isset($parts[2]) ? ':s' : '');
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
            return 'Unknown';
        }
        return $date->format('Y-m-d H:i');
    }

    public static function encode_text_field(string $value, int $width): string
    {
        $value = str_replace("\0", '', $value);
        if (strlen($value) > $width) {
            throw new RuntimeException('An FTN packed message field exceeds its standard length.');
        }
        // Old queued data can contain one extra byte because the old width omitted the NUL.
        if (strlen($value) === $width) {
            $utf8 = preg_match('//u', $value) === 1;
            $value = substr($value, 0, $width - 1);
            while ($utf8 && preg_match('//u', $value) !== 1) {
                $value = substr($value, 0, -1);
            }
        }
        return $value . "\0";
    }

    public static function read(string $bytes, int $position, int $body_limit): array
    {
        if (substr($bytes, $position, 2) !== "\x02\x00" || strlen($bytes) - $position < 37) {
            throw new RuntimeException('A packed message header is invalid or truncated.');
        }
        $fixed = substr($bytes, $position, 34);
        $cursor = $position + 34;
        $fields = [];
        if (self::has_legacy_padding($bytes, $cursor)) {
            foreach ([36, 36, 72] as $width) {
                $fields[] = explode("\0", substr($bytes, $cursor, $width), 2)[0];
                $cursor += $width;
            }
        } else {
            foreach ([36, 36, 72] as $width) {
                $end = strpos($bytes, "\0", $cursor);
                if ($end === false || $end - $cursor >= $width) {
                    throw new RuntimeException('A packed message text field is missing its terminator or is too long.');
                }
                $fields[] = substr($bytes, $cursor, $end - $cursor);
                $cursor = $end + 1;
            }
        }

        $body_end = strpos($bytes, "\0", $cursor);
        if ($body_end === false || $body_end - $cursor > $body_limit) {
            throw new RuntimeException('A packed message body is missing its terminator or is too large.');
        }
        return [
            'header' => $fixed . str_pad($fields[0], 36, "\0") . str_pad($fields[1], 36, "\0") . str_pad($fields[2], 72, "\0"),
            'raw_header' => substr($bytes, $position, $cursor - $position),
            'body' => substr($bytes, $cursor, $body_end - $cursor),
            'next' => $body_end + 1,
        ];
    }

    /** Recognize the padded message format emitted by earlier plugin builds. */
    private static function has_legacy_padding(string $bytes, int $cursor): bool
    {
        if (strlen($bytes) - $cursor < 145) {
            return false;
        }
        $to = substr($bytes, $cursor, 36);
        $from = substr($bytes, $cursor + 36, 36);
        $subject = substr($bytes, $cursor + 72, 72);
        return preg_match('/^[^\x00-\x1F]+(?:\x00*)$/D', $to) === 1
            && preg_match('/^[^\x00-\x1F]+(?:\x00*)$/D', $from) === 1
            && preg_match('/^[^\x00-\x1F]*(?:\x00*)$/D', $subject) === 1
            && (substr($to, -2) === "\0\0" || substr($from, -2) === "\0\0" || substr($subject, -2) === "\0\0");
    }
}
