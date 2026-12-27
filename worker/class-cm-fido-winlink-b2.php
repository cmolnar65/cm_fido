<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-fbb-decoder.php';

final class CM_FIDO_Winlink_B2
{
    public const MAX_BYTES = 1048576;

    /** Eight-digit Winlink response, compatible with LinBPQ CMSAuth.c. */
    public static function response(string $challenge, string $secret): string
    {
        $seed = hex2bin('4dc565cebef95dc833f35ded475eef8a446c46b9e189d910337ac130c2c3c6afaca946543d3e68ba72343da84281c0d0bbf9e8c12971292df0101de4d0e43d14');
        if (!preg_match('/^[!-~]{1,64}$/D', $challenge) || !preg_match('/^[!-~]{1,128}$/D', $secret)) {
            throw new RuntimeException('Invalid Winlink challenge or credential format.');
        }
        $number = unpack('V', md5($challenge . $secret . $seed, true))[1] & 0x3fffffff;
        return substr(sprintf('%010d', $number), -8);
    }

    public static function envelope(string $raw, string $mid): array
    {
        $end = strpos($raw, "\r\n\r\n");
        if ($end === false || $end > 16384 || strlen($raw) > self::MAX_BYTES) {
            throw new RuntimeException('Invalid Winlink envelope.');
        }
        $headers = [];
        foreach (explode("\r\n", substr($raw, 0, $end)) as $index => $line) {
            if (!preg_match('/^([A-Za-z][A-Za-z0-9-]*):[ \t]*([^\x00-\x08\x0a-\x1f\x7f]*)$/D', $line, $match)) {
                throw new RuntimeException('Invalid Winlink header.');
            }
            $key = strtoupper($match[1]);
            if (($index === 0 && $key !== 'MID')
                || (isset($headers[$key]) && in_array($key, ['MID', 'BODY', 'FROM', 'TYPE', 'SUBJECT'], true))) {
                throw new RuntimeException('Invalid Winlink header order or duplicate.');
            }
            $headers[$key][] = trim($match[2]);
        }
        $bodySize = $headers['BODY'][0] ?? '';
        if (strtoupper($headers['MID'][0] ?? '') !== strtoupper($mid)
            || !ctype_digit($bodySize) || strlen($bodySize) > 7
            || empty($headers['FROM'][0]) || empty($headers['TO'][0])) {
            throw new RuntimeException('Invalid Winlink message identifier, routing, or body size.');
        }
        $data = substr($raw, $end + 4);
        $offset = (int) $bodySize;
        if ($offset > strlen($data)) {
            throw new RuntimeException('Truncated Winlink body.');
        }
        $body = substr($data, 0, $offset);
        $files = [];
        foreach ($headers['FILE'] ?? [] as $file) {
            if (!preg_match('/^([0-9]{1,7}) (.{1,255})$/D', $file, $match)
                || substr($data, $offset, 2) !== "\r\n") {
                throw new RuntimeException('Invalid Winlink attachment framing.');
            }
            $offset += 2;
            $length = (int) $match[1];
            if ($offset + $length > strlen($data)) {
                throw new RuntimeException('Truncated Winlink attachment.');
            }
            $files[] = ['name' => $match[2], 'data' => substr($data, $offset, $length)];
            $offset += $length;
        }
        if (!in_array(substr($data, $offset), ['', "\r\n"], true)) {
            throw new RuntimeException('Unexpected data after Winlink message.');
        }
        return ['headers' => $headers, 'body' => $body, 'files' => $files];
    }

    public static function addressedTo(array $headers, string $call, array $ssids): bool
    {
        $allowed = [];
        foreach ($ssids as $ssid) {
            $allowed[] = $call . ($ssid ? '-' . $ssid : '');
        }
        foreach (array_merge($headers['TO'] ?? [], $headers['CC'] ?? []) as $address) {
            $address = preg_replace('/^(?:SMTP:)?([A-Z0-9-]+)(?:@WINLINK\.ORG)?$/D', '$1', strtoupper($address));
            if (in_array($address, $allowed, true)) {
                return true;
            }
        }
        return false;
    }

    public static function checksum(string $bytes): int
    {
        $sum = 0;
        for ($offset = 0, $size = strlen($bytes); $offset < $size; ++$offset) {
            $sum = ($sum + ord($bytes[$offset])) & 255;
        }
        return (-$sum) & 255;
    }
}

/** One receive-only session over a byte-transparent Winlink TCP endpoint. */
final class CM_FIDO_Winlink_Poll
{
    private $stream;
    private bool $skipLf = false;
    private int $deadline;

    public function __construct($stream)
    {
        $this->stream = $stream;
        stream_set_timeout($stream, 15);
        $this->deadline = time() + 120;
    }

    public function receive(string $call, string $secret, array $ssids, callable $exists, callable $store, ?callable $checkpoint = null, ?array $outgoing = null, ?callable $outcome = null, bool $noticeDiagnostics = false): int
    {
        $sid = false;
        $challenge = '';
        $loggedCall = false;
        $loggedPassword = false;
        for ($i = 0; $i < 120; ++$i) {
            $line = $this->line($sid);
            $line = ltrim($line);
            if (preg_match('/^Callsign *: *$/iD', $line) && !$loggedCall) {
                $loggedCall = true;
                $this->write($call . "\r");
            } elseif (preg_match('/^Password *: *$/iD', $line) && !$loggedPassword) {
                $loggedPassword = true;
                $this->write("CMSTELNET\r");
            } elseif (preg_match('/^;PQ: ([!-~]{1,64})$/D', $line, $match)) {
                $challenge = $match[1];
            } elseif (preg_match('/^\[[^\]\r\n]+-B2[A-Z0-9]*F[A-Z0-9]*\$?\]$/iD', $line)) {
                $sid = true;
            } elseif ($sid && substr(rtrim($line), -1) === '>') {
                if ($challenge === '') {
                    throw new RuntimeException('Winlink account challenge missing.');
                }
                $response = CM_FIDO_Winlink_B2::response($challenge, $secret);
                $addresses = [$call];
                foreach ($ssids as $ssid) {
                    if ($ssid > 0) {
                        $addresses[] = $call . '-' . $ssid . '|' . $response;
                    }
                }
                $version = defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : '0';
                $this->write(implode("\r", [';FW: ' . implode(' ', $addresses), '[ANYGO-' . $version . '-B2FHM$]', ';PR: ' . $response, '']));
                if ($outgoing && $outcome) {
                    $this->sendOne($outgoing, $outcome);
                }
                $this->write("FF\r");
                return $this->blocks($exists, $store, $checkpoint, $noticeDiagnostics);
            }
        }
        throw new RuntimeException('Winlink login did not complete.');
    }

    private function sendOne(array $message, callable $outcome): void
    {
        $payload = $message['payload'];
        $proposal = 'FC EM ' . $message['mid'] . ' ' . $message['size'] . ' ' . strlen($payload) . " 0\r";
        $this->write($proposal . sprintf("F> %02X\r", CM_FIDO_Winlink_B2::checksum($proposal)));
        $response = $this->reply();
        if (!preg_match('/^FS +([+YH\-=LNER]|[!A][0-9]{1,6})$/iD', $response, $match)) {
            throw new RuntimeException('Winlink did not acknowledge the proposal.');
        }
        $mark = strtoupper($match[1]);
        if ($mark === '-' || $mark === 'N') {
            $outcome('peer_duplicate');
            return;
        }
        if ($mark === '=' || $mark === 'L') {
            $outcome('deferred');
            return;
        }
        if ($mark === 'R' || $mark === 'E') {
            $outcome('refused');
            return;
        }
        $offset = strlen($mark) > 1 ? (int) substr($mark, 1) : 0;
        if ((strlen($mark) > 1 && $offset < 6) || $offset >= strlen($payload)) {
            throw new RuntimeException('Invalid outbound Winlink restart offset.');
        }
        $title = substr($message['subject'], 0, 240);
        $header = $title . "\0" . sprintf('%06d', $offset) . "\0";
        $this->write("\x01" . chr(strlen($header)) . $header);
        $wire = '';
        if ($offset) {
            $prefix = substr($payload, 0, 6);
            $this->write("\x02\x06" . $prefix);
            $wire = $prefix;
        }
        for ($pos = $offset, $size = strlen($payload); $pos < $size; $pos += 250) {
            $chunk = substr($payload, $pos, 250);
            $this->write("\x02" . chr(strlen($chunk)) . $chunk);
            $wire .= $chunk;
        }
        $this->write("\x04" . chr(CM_FIDO_Winlink_B2::checksum($wire)));
        if ($this->reply() !== 'FF') {
            throw new RuntimeException('Winlink transfer acknowledgment unavailable. The MID remains queued.');
        }
        $outcome('sent');
    }

    private function reply(): string
    {
        for ($i = 0; $i < 30; ++$i) {
            $line = $this->line();
            if ($line !== '' && $line[0] !== ';') {
                return $line;
            }
        }
        throw new RuntimeException('No Winlink reply.');
    }

    /**
     * Classify an unexpected server notice without returning its contents.
     * These are textual hints, not proof of authentication or server state.
     */
    private static function noticeDiagnostic(string $line): array
    {
        $marker = 'other';
        if (preg_match('/\\A\\*\\*\\*/D', $line)) {
            $marker = 'asterisks';
        } elseif (preg_match('/\\A(error|invalid|denied|rejected)\\b/i', $line, $match)) {
            $marker = strtolower($match[1]);
        }
        $category = 'other';
        if (preg_match('/\\b(auth(?:entication|orization|orisation)?|password|passcode|credential|login|logon|challenge)\\b/i', $line)) {
            $category = 'authentication';
        } elseif (preg_match('/\\b(busy|maintenance|unavailable|offline|overload(?:ed)?|rate[ -]limit(?:ed)?)\\b/i', $line)) {
            $category = 'service';
        } elseif (preg_match('/\\b(protocol|proposal|format|sequence|syntax|unsupported|FBB|SID)\\b/i', $line)) {
            $category = 'protocol';
        }
        return [$category, $marker];
    }

    /**
     * Fixed labels only. Never return matched text, captures, identifiers or lengths.
     * Indicators describe wording, not a conclusion about the server.
     */
    private static function noticeIndicators(string $line): array
    {
        $patterns = [
            'account_term'=>'/\\baccounts?\\b/i',
            'callsign_term'=>'/\\b(?:call ?signs?|calls?)\\b/i',
            'user_term'=>'/\\busers?\\b/i',
            'access_term'=>'/\\baccess\\b/i',
            'denied_term'=>'/\\b(?:denied|denial|deny|forbidden)\\b/i',
            'rejected_term'=>'/\\breject(?:ed|ion)?\\b/i',
            'invalid_term'=>'/\\binvalid\\b/i',
            'unknown_term'=>'/\\bunknown\\b/i',
            'unrecognized_term'=>'/\\bunrecogni[sz]ed\\b/i',
            'registered_term'=>'/\\bregist(?:er(?:ed)?|ration)\\b/i',
            'not_term'=>'/\\b(?:not|no|never)\\b/i',
            'blocked_term'=>'/\\b(?:blocked|banned|blacklisted)\\b/i',
            'authentication_term'=>'/\\b(?:auth(?:entication|orization|orisation)?|credentials?)\\b/i',
            'password_term'=>'/\\b(?:password|passcode)\\b/i',
            'login_term'=>'/\\b(?:login|logon)\\b/i',
            'challenge_term'=>'/\\bchallenge\\b/i',
            'session_term'=>'/\\bsessions?\\b/i',
            'connection_term'=>'/\\bconnect(?:ion|ed|ing)?\\b/i',
            'server_term'=>'/\\b(?:server|CMS)\\b/i',
            'gateway_term'=>'/\\bgateway\\b/i',
            'protocol_term'=>'/\\b(?:protocol|FBB|B2F|SID)\\b/i',
            'version_term'=>'/\\b(?:version|software|client)\\b/i',
            'service_term'=>'/\\b(?:busy|maintenance|unavailable|offline|overload(?:ed)?)\\b/i',
            'error_term'=>'/\\b(?:error|failure|failed)\\b/i',
        ];
        $found = [];
        foreach ($patterns as $label => $pattern) {
            if (preg_match($pattern, $line) === 1) { $found[] = $label; }
        }
        return $found;
    }

    /**
     * Emit an ordered, bounded sequence of fixed labels only. Non-allowlisted
     * text, numbers, punctuation and identifiers are discarded.
     */
    private static function noticeTokens(string $line): array
    {
        $allow = [
            'unknown'=>'unknown', 'unrecognized'=>'unrecognized', 'unrecognised'=>'unrecognised',
            'not'=>'not', 'no'=>'no', 'never'=>'never', 'server'=>'server', 'cms'=>'cms',
            'version'=>'version', 'software'=>'software', 'client'=>'client',
            'account'=>'account', 'accounts'=>'accounts', 'callsign'=>'callsign', 'call'=>'call',
            'user'=>'user', 'access'=>'access', 'denied'=>'denied', 'deny'=>'deny', 'forbidden'=>'forbidden',
            'rejected'=>'rejected', 'reject'=>'reject', 'invalid'=>'invalid', 'valid'=>'valid',
            'registered'=>'registered', 'register'=>'register', 'registration'=>'registration',
            'blocked'=>'blocked', 'banned'=>'banned', 'blacklisted'=>'blacklisted',
            'authentication'=>'authentication', 'authorization'=>'authorization', 'authorisation'=>'authorisation',
            'password'=>'password', 'passcode'=>'passcode', 'credential'=>'credential',
            'credentials'=>'credentials', 'login'=>'login', 'logon'=>'logon', 'challenge'=>'challenge',
            'session'=>'session', 'connection'=>'connection', 'connect'=>'connect', 'connected'=>'connected',
            'gateway'=>'gateway', 'protocol'=>'protocol', 'fbb'=>'fbb', 'sid'=>'sid',
            'busy'=>'busy', 'maintenance'=>'maintenance', 'unavailable'=>'unavailable', 'offline'=>'offline',
            'overloaded'=>'overloaded', 'error'=>'error', 'failure'=>'failure', 'failed'=>'failed',
            'supported'=>'supported', 'unsupported'=>'unsupported', 'allowed'=>'allowed',
            'refused'=>'refused', 'required'=>'required', 'outdated'=>'outdated', 'obsolete'=>'obsolete',
        ];
        $sequence = [];
        if (preg_match_all('/(?<![A-Za-z0-9_])[A-Za-z]+(?![A-Za-z0-9_])/', $line, $matches) === false) {
            return $sequence;
        }
        foreach ($matches[0] as $word) {
            $key = strtolower($word);
            if (isset($allow[$key])) {
                $sequence[] = $allow[$key];
                if (count($sequence) >= 32) { break; }
            }
        }
        return $sequence;
    }

    private function blocks(callable $exists, callable $store, ?callable $checkpoint = null, bool $noticeDiagnostics = false): int
    {
        $count = 0;
        $proposals = [];
        $wire = '';
        for ($lineCount = 0; $lineCount < 200; ++$lineCount) {
            $line = $this->line();
            if ($line === '' || $line[0] === ';') {
                continue;
            }
            if (!$proposals && ($line === 'FF' || $line === 'FQ')) {
                if ($line === 'FF') {
                    $this->write("FQ\r");
                }
                return $count;
            }
            if (preg_match('/^FC (EM|CM) ([A-Z0-9_\-]{1,12}) ([0-9]{1,7}) ([0-9]{1,7})(?: 0)?$/iD', $line, $p) && count($proposals) < 5) {
                $proposals[] = [strtoupper($p[1]) === 'EM', strtoupper($p[2]), (int) $p[3], (int) $p[4]];
                $wire .= $line . "\r";
                continue;
            }
            // Report only fixed diagnostic categories, never server text, IDs or payload.
            if (strncasecmp($line, 'FC ', 3) === 0) {
                $fields = preg_split('/ +/', $line);
                $fieldCount = count($fields);
                $detail = 'format';
                if (count($proposals) >= 5) {
                    $detail = 'proposal_limit';
                } elseif ($fieldCount < 5 || $fieldCount > 6) {
                    $detail = 'field_count';
                } elseif (!in_array(strtoupper($fields[1]), ['EM', 'CM'], true)) {
                    $detail = 'message_type';
                } elseif (!preg_match('/^[A-Z0-9_\\-]{1,12}$/iD', $fields[2])) {
                    $detail = 'message_id_format';
                } elseif (!preg_match('/^[0-9]{1,7}$/D', $fields[3])) {
                    $detail = 'uncompressed_size_format';
                } elseif (!preg_match('/^[0-9]{1,7}$/D', $fields[4])) {
                    $detail = 'compressed_size_format';
                } elseif ($fieldCount === 6 && $fields[5] !== '0') {
                    $detail = 'restart_field';
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI protocol diagnostic contains only classified reasons and counts, not raw message content.
                throw new RuntimeException('Winlink polling: invalid FC proposal (reason=' . $detail
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI protocol diagnostic contains only classified reasons and counts, not raw message content.
                    . ', fields=' . $fieldCount . ', accepted_proposals=' . count($proposals) . ').');
            }
            if (strncasecmp($line, 'F>', 2) === 0) {
                if (!$proposals) {
                    throw new RuntimeException('Winlink polling: proposal checksum without proposals (accepted_proposals=0).');
                }
                if (!preg_match('/^F> ([0-9A-F]{2})$/iD', $line, $check)) {
                    throw new RuntimeException('Winlink polling: invalid proposal checksum format (accepted_proposals='
                        . count($proposals) . ').');
                }
                if (hexdec($check[1]) !== CM_FIDO_Winlink_B2::checksum($wire)) {
                    throw new RuntimeException('Winlink polling: proposal block checksum mismatch (accepted_proposals='
                        . count($proposals) . ').');
                }
            } else {
                $lineType = 'other';
                if (preg_match('/\\A(FA|FB|FD|FS|FF|FQ|F<|F!)(?:\\s|\\z)/iD', $line, $typeMatch)) {
                    $lineType = strtoupper($typeMatch[1]);
                } elseif (preg_match('/\\A(?:\\*\\*\\*|error\\b|invalid\\b|denied\\b|rejected\\b)/i', $line)) {
                    $lineType = 'server_notice';
                }
                $notice = '';
                if ($lineType === 'server_notice') {
                    [$category, $marker] = self::noticeDiagnostic($line);
                    $notice = ', notice=' . $category . ', marker=' . $marker;
                    if ($noticeDiagnostics) {
                        $indicators = self::noticeIndicators($line);
                        $notice .= ', indicators=' . ($indicators === [] ? 'none' : implode('|', $indicators));
                        $tokens = self::noticeTokens($line);
                        $notice .= ', tokens=' . ($tokens === [] ? 'none' : implode('|', $tokens));
                    }
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI protocol diagnostic contains only classified reasons and counts, not raw message content.
                throw new RuntimeException('Winlink polling: unexpected protocol line (type=' . $lineType
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI protocol diagnostic contains only classified reasons and counts, not raw message content.
                    . $notice . ', accepted_proposals=' . count($proposals) . ').');
            }
            $accept = [];
            $marks = '';
            foreach ($proposals as [$message, $mid, $size, $compressed]) {
                if (!$message || $size < 1 || $size > CM_FIDO_Winlink_B2::MAX_BYTES
                    || $compressed < 6 || $compressed > CM_FIDO_Winlink_B2::MAX_BYTES + 65536) {
                    $marks .= '=';
                } elseif ($exists($mid)) {
                    $marks .= '-';
                } else {
                    $key = $mid . ':' . $size . ':' . $compressed;
                    $prefix = $checkpoint ? (string) $checkpoint($key, null) : '';
                    if (strlen($prefix) < 6 || strlen($prefix) >= $compressed || strlen($prefix) > 999999) {
                        $prefix = '';
                    }
                    $marks .= $prefix === '' ? '+' : '!' . strlen($prefix);
                    $accept[] = [$mid, $size, $compressed, $key, $prefix];
                }
            }
            $this->write('FS ' . $marks . "\r");
            foreach ($accept as [$mid, $size, $compressed, $key, $prefix]) {
                $save = $checkpoint ? static function (string $bytes) use ($checkpoint, $key): void {
                    $checkpoint($key, $bytes);
                } : null;
                $raw = $this->payload($size, $compressed, $prefix, $save);
                $parsed = CM_FIDO_Winlink_B2::envelope($raw, $mid);
                if (!$store($mid, $raw, $parsed)) {
                    throw new RuntimeException('Winlink message storage failed.');
                }
                if ($save) {
                    $save('');
                }
                ++$count;
            }
            $proposals = [];
            $wire = '';
            $this->write("FF\r");
        }
        throw new RuntimeException('Winlink session line limit exceeded.');
    }

    private function payload(int $size, int $compressed, string $prefix, ?callable $save): string
    {
        $header = $this->data(2);
        if ($header[0] !== "\x01" || ord($header[1]) < 8) {
            throw new RuntimeException('Invalid Winlink transfer header.');
        }
        $fields = explode("\0", $this->data(ord($header[1])));
        if (!preg_match('/^ *[0-9]{1,6}$/D', $fields[1] ?? '') || (int) $fields[1] !== strlen($prefix)) {
            if ($prefix !== '' && $save) {
                $save('');
            }
            throw new RuntimeException('Winlink restart offset did not match.');
        }
        $payload = $prefix;
        $repeat = '';
        $checkingPrefix = $prefix !== '';
        $sum = 0;
        while (true) {
            $type = $this->data(1);
            $byte = ord($this->data(1));
            if ($type === "\x04") {
                if ($checkingPrefix || !in_array(strlen($payload), [$compressed, $compressed + 6], true)
                    || (($sum + $byte) & 255) !== 0) {
                    if ($save) {
                        $save('');
                    }
                    throw new RuntimeException('Invalid Winlink transfer size or checksum.');
                }
                break;
            }
            $length = $byte ?: 256;
            if ($type !== "\x02" || strlen($payload) + $length > $compressed + 12) {
                if ($save) {
                    $save('');
                }
                throw new RuntimeException('Invalid Winlink data block.');
            }
            $data = $this->data($length);
            $sum = ($sum - CM_FIDO_Winlink_B2::checksum($data)) & 255;
            if ($checkingPrefix) {
                $repeat .= $data;
                if (strlen($repeat) < 6) {
                    continue;
                }
                if (!hash_equals(substr($prefix, 0, 6), substr($repeat, 0, 6))) {
                    if ($save) {
                        $save('');
                    }
                    throw new RuntimeException('Winlink restart fingerprint did not match.');
                }
                $data = substr($repeat, 6);
                $checkingPrefix = false;
            }
            $payload .= $data;
            if (strlen($payload) > $compressed + 6) {
                if ($save) {
                    $save('');
                }
                throw new RuntimeException('Winlink transfer exceeded its proposal.');
            }
            if ($save && strlen($payload) >= 6 && strlen($payload) <= 999999) {
                $save($payload);
            }
        }
        try {
            $raw = (new CM_FIDO_FBB_Decoder())->decode($payload, true, true, $size);
            if (strlen($raw) !== $size) {
                throw new RuntimeException('Invalid Winlink uncompressed length.');
            }
            return $raw;
        } catch (RuntimeException $error) {
            if ($save) {
                $save('');
            }
            throw $error;
        }
    }

    private function line(bool $openingPrompt = false): string
    {
        $line = '';
        while (strlen($line) < 4096) {
            $byte = $this->data(1);
            if (($byte === "\n" || $byte === "\0") && $line === '') {
                continue;
            }
            if ($byte === "\r" || $byte === "\n") {
                $this->skipLf = $byte === "\r";
                return $line;
            }
            $line .= $byte;
            if (($openingPrompt && $byte === '>' && $line[0] !== ';') || preg_match('/^(?:Callsign|Password) *: *$/iD', ltrim($line))) {
                return $line;
            }
        }
        throw new RuntimeException('Winlink line length exceeded.');
    }

    private function data(int $length): string
    {
        if ($this->skipLf) {
            $this->skipLf = false;
            // Binary begins with SOH, so a preceding LF belongs to the text delimiter.
            $first = $this->read(1);
            if ($first !== "\n") {
                return $first . $this->read($length - 1);
            }
        }
        return $this->read($length);
    }

    private function read(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- This is a live Winlink connection stream; WP_Filesystem cannot perform protocol I/O.
            $next = time() < $this->deadline ? fread($this->stream, $length - strlen($bytes)) : false;
            if (!is_string($next) || $next === '') {
                throw new RuntimeException('Winlink connection closed or timed out.');
            }
            $bytes .= $next;
        }
        return $bytes;
    }

    private function write(string $bytes): void
    {
        for ($offset = 0; $offset < strlen($bytes); $offset += $written) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- This is a live Winlink connection stream; WP_Filesystem cannot perform protocol I/O.
            $written = time() < $this->deadline ? fwrite($this->stream, substr($bytes, $offset)) : false;
            if (!$written) {
                throw new RuntimeException('Winlink connection write failed.');
            }
        }
    }
}
