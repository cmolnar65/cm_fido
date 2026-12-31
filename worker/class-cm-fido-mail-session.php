<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-mail-wire.php';

final class CM_FIDO_Mail_Session
{
    private int $user = 0;
    private string $call = '';
    private int $failures = 0;
    private int $deadline;
    private int $submitted = 0;
    private $mailboxLock;

    public function __construct(private $socket, private string $domain, private string $runtime)
    {
        $this->deadline = time() + 600;
    }

    private function line(int $limit = 512): ?string
    {
        if (time() >= $this->deadline) {
            return null;
        }
        $line = fgets($this->socket, $limit + 1);
        if ($line === false || !str_ends_with($line, "\r\n") || str_contains($line, "\0")) {
            return null;
        }
        return substr($line, 0, -2);
    }

    private function send(string $data): bool
    {
        while ($data !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live TLS socket or a local handle for the mailbox advisory lock.
            $written = @fwrite($this->socket, $data);
            if (!$written) {
                return false;
            }
            $data = substr($data, $written);
        }
        return true;
    }

    private function reply(string $line): bool
    {
        return $this->send($line . "\r\n");
    }

    private function login(string $name, string $password, bool $smtp=false): bool
    {
        if ($name !== '' && $password !== '' && strlen($name) <= 254 && strlen($password) <= 256
            && !preg_match('/[\x00-\x1f\x7f]/', $name . $password)) {
            $user = wp_authenticate($name, $password);
            $profile = is_wp_error($user) ? null : CM_FIDO_Packet_Users::terminal_profile((int) $user->ID);
            if ($profile && (!empty($profile->permit_email) || ($smtp && class_exists(CM_FIDO_ISP_Mail::class) && CM_FIDO_ISP_Mail::allowed((int)$user->ID)!==null)) && preg_match('/^[A-Z0-9]{1,6}$/D', $profile->callsign)) {
                $this->user = (int) $user->ID;
                $this->call = $profile->callsign;
                return true;
            }
        }
        ++$this->failures;
        sleep(1);
        return false;
    }

    public function pop(): void
    {
        $this->reply('+OK Anything Goes BBS Personal Mail');
        $name = '';
        $ids = $sizes = $deleted = [];
        while (($line = $this->line()) !== null) {
            [$verb, $arg] = array_pad(explode(' ', $line, 2), 2, '');
            $verb = strtoupper($verb);
            if ($verb === 'QUIT') {
                $ok = true;
                foreach ($deleted as $number => $unused) {
                    $ok = CM_FIDO_Packet_Users::pop_delete($this->user, $ids[$number]) && $ok;
                }
                $this->reply($ok ? '+OK closing' : '-ERR one or more deletions failed');
                return;
            }
            if ($verb === 'CAPA') {
                $this->reply("+OK\r\nUSER\r\nUIDL\r\nTOP\r\n.");
                continue;
            }
            if (!$this->user) {
                if ($verb === 'USER' && $arg !== '') {
                    $name = $arg;
                    $this->reply('+OK send password');
                } elseif ($verb === 'PASS' && $name !== '' && $this->login($name, $arg)) {
                    $path = $this->runtime . '/pop-' . get_current_blog_id() . '-' . $this->user . '.lock';
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the live TLS socket or a local handle for the mailbox advisory lock.
                    $this->mailboxLock = @fopen($path, 'c');
                    if (!$this->mailboxLock || !flock($this->mailboxLock, LOCK_EX | LOCK_NB)) {
                        $this->reply('-ERR mailbox locked or unavailable');
                        return;
                    }
                    $mail = CM_FIDO_Packet_Users::pop_ids($this->user);
                    if ($mail === null) {
                        $this->reply('-ERR mailbox unavailable');
                        return;
                    }
                    foreach ($mail as $offset => $id) {
                        $ids[$offset + 1] = $id;
                    }
                    $this->reply('+OK mailbox ready');
                } else {
                    $this->reply('-ERR authentication required or rejected');
                    if ($this->failures >= 3) {
                        return;
                    }
                }
                continue;
            }
            if ($verb === 'RSET' || $verb === 'NOOP') {
                if ($verb === 'RSET') {
                    $deleted = [];
                }
                $this->reply('+OK');
                continue;
            }
            $visible = array_diff_key($ids, $deleted);
            $number = ctype_digit($arg) ? (int) $arg : 0;
            $top = [];
            if ($verb === 'TOP' && preg_match('/^(\d+) +(\d+)$/D', $arg, $top)) {
                $number = (int) $top[1];
            }
            if (in_array($verb, ['STAT', 'LIST', 'UIDL'], true) && $arg === '') {
                if ($verb !== 'STAT' && !$this->reply('+OK')) {
                    return;
                }
                $total = $count = 0;
                foreach ($visible as $n => $id) {
                    if (time() >= $this->deadline) {
                        return;
                    }
                    if ($verb === 'UIDL') {
                        if (!$this->reply($n . ' packet-' . $id)) {
                            return;
                        }
                        continue;
                    }
                    $size = $sizes[$id] ??= strlen($this->message($id) ?? '');
                    if ($size === 0) {
                        continue;
                    }
                    ++$count;
                    $total += $size;
                    if ($verb === 'LIST' && !$this->reply($n . ' ' . $size)) {
                        return;
                    }
                }
                $this->reply($verb === 'STAT' ? "+OK {$count} {$total}" : '.');
                continue;
            }
            $id = $visible[$number] ?? 0;
            if (!$id) {
                $this->reply('-ERR unknown command or message');
                continue;
            }
            switch ($verb) {
                case 'UIDL':
                    $this->reply("+OK {$number} packet-{$id}");
                    break;
                case 'DELE':
                    $deleted[$number] = true;
                    $this->reply('+OK marked');
                    break;
                case 'LIST':
                case 'RETR':
                case 'TOP':
                    $wire = $this->message($id);
                    if ($wire === null) {
                        $this->reply('-ERR message unavailable');
                        break;
                    }
                    $sizes[$id] = strlen($wire);
                    if ($verb === 'LIST') {
                        $this->reply("+OK {$number} {$sizes[$id]}");
                        break;
                    }
                    if ($verb === 'TOP') {
                        [$headers, $body] = explode("\r\n\r\n", $wire, 2);
                        $lines = array_slice(explode("\r\n", rtrim($body, "\r\n")), 0, (int) $top[2]);
                        $wire = $headers . "\r\n\r\n" . ($lines ? implode("\r\n", $lines) . "\r\n" : '');
                    }
                    if (!$this->reply('+OK') || !$this->send(preg_replace('/(^|\r\n)\./', '$1..', $wire) . ".\r\n")) {
                        return;
                    }
                    if ($verb === 'RETR') {
                        CM_FIDO_Packet_Users::pop_mark_read($this->user, $id);
                    }
                    break;
                default:
                    $this->reply('-ERR unsupported command');
            }
        }
    }

    private function message(int $id): ?string
    {
        $message = CM_FIDO_Packet_Users::pop_message($this->user, $id);
        return $message === null ? null : CM_FIDO_Mail_Wire::encode($message, $id, $this->call, $this->domain);
    }

    public function smtp(): void
    {
        $this->reply('220 ' . $this->domain . ' Anything Goes BBS submission');
        $hello = $sender = false;
        $target = null;
        while (($line = $this->line()) !== null) {
            [$verb, $arg] = array_pad(explode(' ', $line, 2), 2, '');
            $verb = strtoupper($verb);
            if ($verb === 'QUIT') {
                $this->reply('221 closing');
                return;
            }
            if (in_array($verb, ['EHLO', 'HELO'], true) && $arg !== '') {
                $hello = true;
                $sender = false;
                $target = null;
                $this->reply($verb === 'HELO' ? '250 ' . $this->domain : '250-' . $this->domain
                    . "\r\n250-SIZE " . CM_FIDO_Mail_Wire::MAX_ISP_DATA . "\r\n250-8BITMIME\r\n250 AUTH PLAIN LOGIN");
                continue;
            }
            if ($verb === 'NOOP' || $verb === 'RSET') {
                if ($verb === 'RSET') {
                    $sender = false;
                    $target = null;
                }
                $this->reply('250 OK');
                continue;
            }
            if ($hello && !$this->user && $verb === 'AUTH') {
                if ($this->smtp_auth($arg)) {
                    $this->reply('235 2.7.0 Authentication successful');
                } else {
                    $this->reply('535 5.7.8 Authentication rejected');
                    if ($this->failures >= 3 || feof($this->socket)) {
                        return;
                    }
                }
                continue;
            }
            if (!$hello || !$this->user) {
                $this->reply('530 5.7.0 EHLO and authentication required');
                continue;
            }
            if ($verb === 'MAIL') {
                $sender = false;
                $target = null;
                if (!preg_match('/^FROM:\s*<([^<> ]+)>(?:\s+SIZE=(\d+))?(?:\s+BODY=(?:8BITMIME|7BIT))?$/iD', $arg, $m)
                    || strcasecmp($m[1], $this->call . '@' . $this->domain) !== 0) {
                    $this->reply('553 5.7.1 Use your approved callsign at the submission domain');
                } elseif ((int) ($m[2] ?? 0) > CM_FIDO_Mail_Wire::MAX_ISP_DATA) {
                    $this->reply('552 5.3.4 Message too large');
                } else {
                    $sender = true;
                    $this->reply('250 2.1.0 Sender accepted');
                }
                continue;
            }
            if ($verb === 'RCPT' && $sender) {
                if ($target !== null) {
                    $this->reply('452 4.5.3 Submit one recipient at a time');
                    continue;
                }
                $target = null;
                if (preg_match('/^TO:\s*<([^<> ]+)>$/iD', $arg, $m)) {
                    $target = CM_FIDO_Mail_Wire::recipient($m[1], $this->domain);
                    $suffix = '@' . strtolower($this->domain);
                    if ($target === null && !str_ends_with(strtolower($m[1]), $suffix)
                        && class_exists('CM_FIDO_ISP_Mail') && CM_FIDO_ISP_Mail::address($m[1])
                        && CM_FIDO_ISP_Mail::allowed($this->user) !== null) {
                        $target = ['SMTP:' . $m[1], ''];
                    }
                }
                $this->reply($target ? '250 2.1.5 Recipient accepted' : '550 5.7.1 Use a packet address at the submission domain');
                continue;
            }
            if ($verb === 'DATA' && $target !== null && $arg === '') {
                if (!$this->data($target)) {
                    return;
                }
                $target = null;
                $sender = false;
                continue;
            }
            $this->reply('503 5.5.1 Unsupported command or bad sequence');
        }
    }

    private function smtp_auth(string $arg): bool
    {
        [$mechanism, $initial] = array_pad(explode(' ', $arg, 2), 2, '');
        if (strcasecmp($mechanism, 'PLAIN') === 0) {
            if ($initial === '') {
                $this->reply('334 ');
                $initial = $this->line() ?? '';
            }
            $decoded = base64_decode($initial, true);
            $fields = $decoded === false ? [] : explode("\0", $decoded);
            if (count($fields) === 3 && ($fields[0] === '' || $fields[0] === $fields[1])) {
                return $this->login($fields[1], $fields[2], true);
            }
        } elseif (strcasecmp($mechanism, 'LOGIN') === 0) {
            if ($initial === '') {
                $this->reply('334 VXNlcm5hbWU6');
                $initial = $this->line() ?? '';
            }
            if ($initial !== '*') {
                $this->reply('334 UGFzc3dvcmQ6');
                $password = $this->line();
                return $this->login(base64_decode($initial, true) ?: '', base64_decode($password ?? '', true) ?: '', true);
            }
        }
        ++$this->failures;
        return false;
    }

    private function data(array $target): bool
    {
        if ($this->submitted >= 20) {
            $this->reply('421 4.7.0 Submission session limit reached');
            return false;
        }
        $this->reply('354 End data with <CRLF>.<CRLF>');
        $data = '';
        $isp = str_starts_with($target[0], 'SMTP:');
        $limit = $isp ? CM_FIDO_Mail_Wire::MAX_ISP_DATA : CM_FIDO_Mail_Wire::MAX_DATA;
        while (($line = $this->line(1001)) !== null && $line !== '.') {
            $data .= (str_starts_with($line, '.') ? substr($line, 1) : $line) . "\r\n";
            if (strlen($data) > $limit) {
                $this->reply('552 5.3.4 Message too large');
                return false;
            }
        }
        if ($line === null) {
            return false;
        }
        $message = $isp ? CM_FIDO_Mail_Wire::decode_isp($data) : CM_FIDO_Mail_Wire::decode($data);
        if ($message === null) {
            return $this->reply('554 5.6.0 Unsupported message, attachment or subject');
        }
        $profile = CM_FIDO_Packet_Users::terminal_profile($this->user);
        if (!$profile || (!$isp && empty($profile->permit_email)) || $profile->callsign !== $this->call) {
            return $this->reply('550 5.7.1 Packet mail permission changed');
        }
        $result = CM_FIDO_Packet_Users::submit_personal($this->user, $target[0], $target[1], $message[0], $message[1], false, $message[3] ?? []);
        if (!is_wp_error($result)) {
            ++$this->submitted;
        }
        return $this->reply(is_wp_error($result) ? '451 4.3.0 Packet submission could not be queued' : '250 2.0.0 Queued for packet delivery');
    }
}
