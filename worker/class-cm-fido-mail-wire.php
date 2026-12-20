<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

final class CM_FIDO_Mail_Wire
{
    public const MAX_DATA = 65536;

    public static function recipient(string $address, string $domain): ?array
    {
        $parts = explode('@', strtoupper($address));
        if (count($parts) !== 2 || $parts[1] !== strtoupper($domain)
            || !preg_match('/^([A-Z0-9]{1,6})(?:\+([A-Z0-9-]+(?:\.[A-Z0-9-]+)*))?$/D', $parts[0], $m)) {
            return null;
        }
        return [$m[1], $m[2] ?? ''];
    }

    public static function encode(array $message, int $id, string $call, string $domain): string
    {
        $from = strtoupper((string) preg_replace('/[@ ].*$/D', '', $message['from']));
        // Only generate syntactically valid addresses in the transport domain.
        if (!preg_match('/^[A-Z0-9]{1,6}$/D', $from)) {
            $from = 'packet';
        }
        $sender = !empty($message['isp']) && filter_var($message['from'], FILTER_VALIDATE_EMAIL)
            ? $message['from'] : "{$from}@{$domain}";
        $subject = trim(str_replace(["\r", "\n", "\0"], ' ', $message['subject']));
        if (preg_match('/[^ -~]/', $subject)) {
            $chunks = preg_split('//u', $subject, -1, PREG_SPLIT_NO_EMPTY);
            $words = [];
            $chunk = '';
            foreach ($chunks ?: [] as $character) {
                if (strlen($chunk . $character) > 42) {
                    $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                    $chunk = '';
                }
                $chunk .= $character;
            }
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            $subject = implode("\r\n ", $words);
        }
        $date = strtotime($message['received_at'] . ' UTC');
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $message['body']);
        return implode("\r\n", [
            "From: {$sender}", "To: {$call}@{$domain}", 'Subject: ' . $subject,
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $date === false ? 0 : $date),
            "Message-ID: <packet-personal.{$id}@{$domain}>",
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64', '', '',
        ]) . chunk_split(base64_encode($body), 76, "\r\n");
    }

    public static function decode(string $data, bool $includeHeaders = false): ?array
    {
        $parts = explode("\r\n\r\n", $data, 2);
        if (count($parts) !== 2 || strlen($parts[0]) > 16384
            || str_contains($data, "\0")) {
            return null;
        }
        $headers = self::headers($parts[0]);
        if ($headers === null) {
            return null;
        }
        $body = self::text($headers, $parts[1]);
        $subject = $headers['subject'] ?? '';
        if (function_exists('iconv_mime_decode')) {
            $subject = @iconv_mime_decode($subject, 0, 'UTF-8');
        }
        if ($body === false || $subject === false || !preg_match('//u', $body . $subject)
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)
            || preg_match('/[\x00-\x1F\x7F]/', $subject)
            || trim($body) === '' || trim($subject) === '' || strlen($subject) > 255) {
            return null;
        }
        return $includeHeaders ? [$subject, $body, $headers] : [$subject, $body];
    }

    private static function headers(string $raw): ?array
    {
        $headers = [];
        foreach (explode("\r\n", preg_replace('/\r\n[ \t]+/', ' ', $raw)) as $line) {
            if (!preg_match('/^([!-9;-~]+):[ \t]*(.*)$/D', $line, $m)) {
                return null;
            }
            $key = strtolower($m[1]);
            if (isset($headers[$key]) && in_array($key, ['subject', 'content-type', 'content-transfer-encoding', 'content-disposition'], true)) {
                return null;
            }
            $headers[$key] = $m[2];
        }
        return $headers;
    }

    private static function text(array $headers, string $body, bool $allowAlternative = true): string|false
    {
        $type = $headers['content-type'] ?? 'text/plain';
        if (preg_match('/^attachment\b/i', $headers['content-disposition'] ?? '')) {
            return false;
        }
        if ($allowAlternative && preg_match('/^multipart\/alternative\s*;/i', $type)
            && preg_match('/;\s*boundary\s*=\s*(?:"([ -~]{1,70})"|([^;\s"]{1,70}))(?:\s*;|\s*$)/i', $type, $boundary)) {
            $marker = $boundary[1] !== '' ? $boundary[1] : $boundary[2];
            $parts = preg_split('/^--' . preg_quote($marker, '/') . '(--)?[ \t]*\r?$/m', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach (array_slice($parts, 1) as $part) {
                if ($part === '--') {
                    break;
                }
                $pair = explode("\r\n\r\n", ltrim($part, "\r\n"), 2);
                if (count($pair) !== 2 || strlen($pair[0]) > 16384 || ($inner = self::headers($pair[0])) === null) {
                    continue;
                }
                $plain = self::text($inner, $pair[1], false);
                if ($plain !== false) {
                    return $plain;
                }
            }
            return false;
        }
        if (!preg_match('/^text\/plain(?:\s*;|$)/i', $type)) {
            return false;
        }
        $text = match (strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'))) {
            'base64' => base64_decode($body, true),
            'quoted-printable' => quoted_printable_decode($body),
            '7bit', '8bit' => $body,
            default => false,
        };
        if ($text !== false && preg_match('/;\s*charset\s*=\s*"?([A-Za-z0-9_-]{1,40})/i', $type, $charset)
            && !in_array(strtolower($charset[1]), ['us-ascii', 'utf-8'], true)) {
            return function_exists('iconv') ? @iconv($charset[1], 'UTF-8', $text) : false;
        }
        return $text;
    }

}
