<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-winlink-b2.php';
require_once __DIR__ . '/class-cm-fido-fbb-encoder.php';

/** Explicit PO Sync submission to a trusted RMS Relay. */
final class CM_FIDO_Winlink_Relay_Sync
{
    public static function transaction(string $mid, string $raw, string $gateway): array
    {
        $parts = CM_FIDO_Winlink_B2::envelope($raw, $mid);
        $fields = $parts['headers'];
        $sender = $fields['FROM'][0];
        $subject = $fields['SUBJECT'][0] ?? '';
        $date = $fields['DATE'][0] ?? gmdate('Y/m/d H:i');
        $recipients = array_merge($fields['TO'], $fields['CC'] ?? []);
        $body = quoted_printable_encode($parts['body']);
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        $element = static fn(string $name, string $value): string => '<' . $name . '>' . $escape($value) . '</' . $name . '>';
        $xml = '<?xml version="1.0"?>' . "\r\n" . '<sync_record><po_sync>'
            . $element('transaction_type', 'add_message') . $element('timestamp', gmdate('YmdHis'))
            . $element('originating_station', $sender) . '</po_sync><add_message><register_entry>'
            . $element('MessageId', $mid) . $element('Time', $date) . $element('Sender', $sender)
            . $element('Source', $sender) . $element('Precedence', '2')
            . $element('Attachment', $parts['files'] ? 'true' : 'false') . $element('CSize', (string) strlen($body))
            . $element('Subject', $subject) . '<RMSOriginator></RMSOriginator><RMSDestination></RMSDestination>'
            . '</register_entry><destinations>';
        foreach ($recipients as $address) {
            $xml .= '<destination>' . $element('MessageId', $mid) . $element('Destination', $address)
                . '<Priority>450443</Priority><ForwardedTo></ForwardedTo><DeliveredVia>0</DeliveredVia>'
                . '<SentToCMS>False</SentToCMS><SentViaRadio>False</SentViaRadio><SentViaTelnet>False</SentViaTelnet>'
                . '<LocalOnly>False</LocalOnly></destination>';
        }
        $xml .= '</destinations><misc><Local>True</Local><LocalOnly>False</LocalOnly></misc></add_message></sync_record>' . "\r\n";

        $boundary = 'cm-fido-' . bin2hex(random_bytes(12));
        $mime = implode("\r\n", [
            'Date: ' . gmdate('D, d M Y H:i:s +0000'), 'From: ' . $sender, 'To: ' . implode(', ', $fields['TO']),
            'Subject: ' . $subject, 'Message-ID: ' . $mid, 'X-Relay: ' . $gateway,
            'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $boundary . '"', '', '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: quoted-printable', '', $body, '',
        ]);
        foreach ($parts['files'] as $file) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']) ?: 'attachment';
            $mime .= implode("\r\n", ['--' . $boundary, 'Content-Type: application/octet-stream',
                'Content-Disposition: attachment; filename="' . $name . '"', 'Content-Transfer-Encoding: base64',
                '', rtrim(chunk_split(base64_encode($file['data']), 76, "\r\n")), '']);
        }
        $mime .= '--' . $boundary . "--\r\n";
        $compressed = (new CM_FIDO_FBB_Encoder())->encode($xml . $mime, false, true);
        return [sprintf("TR AddMessage_%s %d %d %d True\r", $mid, strlen($compressed), strlen($xml), strlen($mime)), $compressed];
    }

    public static function submit($stream, string $gateway, string $proposal, string $payload): string
    {
        stream_set_timeout($stream, 15);
        if (!preg_match('/^POSYNCHELLO(?: |$)/i', self::line($stream))) {
            throw new RuntimeException('Relay SYNC sign-on unavailable.');
        }
        self::write($stream, 'POSYNCLOGON ' . $gateway . "\r");
        if (self::line($stream) !== 'OK') {
            throw new RuntimeException('Relay SYNC login declined.');
        }
        self::write($stream, $proposal);
        $reply = self::line($stream);
        if ($reply === 'NO' || stripos($reply, 'Rejected - Duplicate BID') === 0) {
            self::finish($stream);
            return $reply === 'NO' ? 'relay_refused' : 'relay_duplicate';
        }
        if ($reply !== 'OK') {
            throw new RuntimeException('Relay SYNC proposal was not accepted.');
        }
        self::write($stream, $payload);
        if (self::line($stream) !== 'OK') {
            throw new RuntimeException('Relay SYNC transfer was not acknowledged.');
        }
        self::finish($stream);
        return 'relay_accepted';
    }

    private static function finish($stream): void
    {
        try {
            self::write($stream, "BYE\r");
        } catch (RuntimeException $error) {
            // The terminal outcome already arrived.
        }
    }

    private static function line($stream): string
    {
        $line = '';
        while (strlen($line) < 512) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use the live Relay SYNC stream and preserve bounded reads and partial writes.
            $byte = fread($stream, 1);
            if (!is_string($byte) || $byte === '') {
                break;
            }
            if ($byte === "\n" && $line === '') {
                continue;
            }
            if ($byte === "\r" || $byte === "\n") {
                return $line;
            }
            $line .= $byte;
        }
        throw new RuntimeException('Relay SYNC reply closed, timed out, or exceeded 512 bytes.');
    }

    private static function write($stream, string $bytes): void
    {
        $deadline = time() + 30;
        for ($offset = 0; $offset < strlen($bytes); $offset += $written) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live Relay SYNC stream and preserve bounded reads and partial writes.
            $written = time() < $deadline ? fwrite($stream, substr($bytes, $offset, 8192)) : false;
            if (!$written) {
                throw new RuntimeException('Relay SYNC write failed.');
            }
        }
    }
}
