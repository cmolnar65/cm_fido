<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once dirname(__DIR__) . '/includes/class-cm-fido-ansi.php';

/** Stateful RFC 3977 reader. The transport owns authentication rate limits. */
final class CM_FIDO_NNTP_Session
{
    public bool $closing = false;
    private ?string $user = null;
    private bool $authenticated = false;
    private ?string $group = null;
    private ?int $current = null;
    private int $userId = 0;
    private ?string $postData = null;

    public function lineLimit(): int
    {
        return $this->postData === null ? 511 : 999;
    }

    public function greeting(): string
    {
        return ($this->supportsPosting() ? '200' : '201') . " Packet NNTP reader ready\r\n";
    }

    private function supportsPosting(): bool
    {
        return method_exists($this->source, 'postingAvailable') && $this->source->postingAvailable($this->userId);
    }

    public function __construct(private object $source, private Closure $authenticate)
    {
    }

    public function command(string $line): iterable
    {
        if ($this->postData !== null) {
            yield from $this->postLine($line);
            return;
        }
        $line = trim($line, " \t");
        [$command, $argument] = array_pad(preg_split('/[ \t]+/', $line, 2), 2, '');
        $command = strtoupper($command);
        if ($command === 'QUIT') {
            $this->closing = true;
            yield "205 Closing connection\r\n";
            return;
        }
        if ($command === 'CAPABILITIES') {
            yield "101 Capability list follows\r\nVERSION 2\r\nREADER\r\nOVER MSGID\r\nLIST ACTIVE NEWSGROUPS OVERVIEW.FMT\r\n"
                . ($this->authenticated ? '' : "AUTHINFO USER\r\n") . ($this->supportsPosting() ? "POST\r\n" : '') . ".\r\n";
            return;
        }
        if ($command === 'MODE' && strcasecmp($argument, 'READER') === 0) {
            yield $this->greeting();
            return;
        }
        if ($command === 'AUTHINFO') {
            yield $this->auth($argument);
            return;
        }
        $this->user = null;
        if ($command === 'HELP') {
            yield "100 Help follows\r\nCAPABILITIES AUTHINFO MODE DATE LIST NEWGROUPS GROUP LISTGROUP\r\nARTICLE HEAD BODY STAT NEXT LAST OVER XOVER QUIT\r\n.\r\n";
            return;
        }
        if ($command === 'POST') {
            if ($argument !== '') {
                yield "501 Unexpected POST argument\r\n";
            } elseif (!$this->supportsPosting()) {
                yield "440 Posting prohibited\r\n";
            } elseif (!$this->authenticated) {
                yield "480 Authentication required\r\n";
            } elseif ($this->userId < 1) {
                yield "440 Posting prohibited\r\n";
            } else {
                $this->postData = '';
                yield "340 Send article\r\n";
            }
            return;
        }
        if (!$this->authenticated) {
            yield "480 Authentication required\r\n";
            return;
        }

        switch ($command) {
            case 'DATE':
                yield '111 ' . gmdate('YmdHis') . "\r\n";
                return;
            case 'LIST':
                yield from $this->listGroups($argument);
                return;
            case 'NEWGROUPS':
                yield from $this->newGroups($argument);
                return;
            case 'GROUP':
            case 'LISTGROUP':
                yield from $this->selectGroup($command, $argument);
                return;
            case 'ARTICLE':
            case 'HEAD':
            case 'BODY':
            case 'STAT':
            case 'NEXT':
            case 'LAST':
                yield from $this->article($command, $argument);
                return;
            case 'OVER':
            case 'XOVER':
                yield from $this->overview($argument);
                return;
            default:
                yield "500 Command not recognized\r\n";
        }
    }

    private function auth(string $argument): string
    {
        if ($this->authenticated) {
            return "502 Already authenticated\r\n";
        }
        [$type, $value] = array_pad(explode(' ', $argument, 2), 2, '');
        if (strcasecmp($type, 'USER') === 0 && $value !== '' && strlen($value) <= 120
            && !preg_match('/[\x00-\x20\x7f]/', $value)) {
            $this->user = $value;
            return "381 Password required\r\n";
        }
        if (strcasecmp($type, 'PASS') === 0 && $this->user !== null && $value !== '') {
            $user = $this->user;
            $this->user = null;
            $identity = ($this->authenticate)($user, $value);
            $this->authenticated = (bool) $identity;
            $this->userId = is_int($identity) ? $identity : 0;
            if (!$this->authenticated) {
                $this->closing = true;
                return "481 Authentication rejected\r\n";
            }
            return "281 Authentication accepted\r\n";
        }
        $this->user = null;
        return "501 Invalid AUTHINFO sequence\r\n";
    }

    private function postLine(string $line): iterable
    {
        if ($line !== '.') {
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }
            if (strlen($this->postData) + strlen($line) + 2 > 81920) {
                $this->closing = true;
                $this->postData = null;
                yield "441 Article exceeds size limit\r\n";
                return;
            }
            $this->postData .= $line . "\r\n";
            return;
        }

        $data = $this->postData;
        $this->postData = null;
        [$rawHeaders, $body] = array_pad(explode("\r\n\r\n", $data, 2), 2, '');
        if (strlen($rawHeaders) > 16384 || trim($body) === '') {
            yield "441 Invalid article headers or body\r\n";
            return;
        }
        $headers = [];
        foreach (explode("\r\n", preg_replace('/\r\n[ \t]+/', ' ', $rawHeaders)) as $header) {
            if (!preg_match('/^([A-Z0-9-]+):[ \t]*(.*)$/iD', $header, $match)) {
                yield "441 Invalid article header\r\n";
                return;
            }
            $field = strtolower($match[1]);
            if (isset($headers[$field])) {
                yield "441 Duplicate article header\r\n";
                return;
            }
            $headers[$field] = trim($match[2]);
        }
        $group = strtolower($headers['newsgroups'] ?? '');
        $subject = $headers['subject'] ?? '';
        $type = $headers['content-type'] ?? 'text/plain';
        $encoding = strtolower($headers['content-transfer-encoding'] ?? '8bit');
        if (!preg_match('/^(?:packet|fidonet)\.[a-z0-9_+.-]+$/D', $group) || $subject === ''
            || !preg_match('~^text/plain(?:\s*;\s*charset\s*=\s*"? (?:utf-8|us-ascii) "?)?$~ixD', $type)
            || !in_array($encoding, ['7bit', '8bit', 'quoted-printable', 'base64'], true)) {
            yield "441 Supply one newsgroup, a subject, and a UTF-8 plain-text body\r\n";
            return;
        }
        if ($encoding === 'base64') {
            $body = base64_decode($body, true);
        } elseif ($encoding === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }
        if (function_exists('iconv_mime_decode') && str_contains($subject, '=?')) {
            $decodedSubject = @iconv_mime_decode($subject, 0, 'UTF-8');
            if (is_string($decodedSubject)) {
                $subject = $decodedSubject;
            }
        }
        if (!is_string($body) || !preg_match('//u', $body) || strlen($body) > 65536
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $body)
            || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
            yield "441 Invalid article text\r\n";
            return;
        }
        preg_match_all('/<[^<>\s]{1,250}>/', $headers['references'] ?? '', $references);
        $posted = $this->source->post($this->userId, $group, $subject, $body, array_slice($references[0], -16));
        yield $posted ? "240 Article accepted\r\n" : "441 Posting denied or article invalid\r\n";
    }

    private function listGroups(string $argument): iterable
    {
        [$type, $pattern] = array_pad(preg_split('/[ \t]+/', $argument, 2), 2, '');
        $type = strtoupper($type ?: 'ACTIVE');
        if ($type === 'OVERVIEW.FMT' && $pattern === '') {
            yield "215 Overview format follows\r\nSubject:\r\nFrom:\r\nDate:\r\nMessage-ID:\r\nReferences:\r\n:bytes\r\n:lines\r\n.\r\n";
            return;
        }
        if (!in_array($type, ['ACTIVE', 'NEWSGROUPS'], true) || preg_match('/[^a-zA-Z0-9_+.*?,!-]/', $pattern)) {
            yield "501 Unsupported LIST argument\r\n";
            return;
        }
        yield "215 List follows\r\n";
        foreach ($this->source->groups($this->userId) as $name => $group) {
            if ($pattern !== '' && !self::matches($name, $pattern)) {
                continue;
            }
            $mode = !isset($group['read_only']) || $group['read_only'] ? 'n' : 'y';
            yield $type === 'ACTIVE' ? "{$name} {$group['last']} {$group['first']} {$mode}\r\n"
                : $name . ' ' . self::field($group['description']) . "\r\n";
        }
        yield ".\r\n";
    }

    private function newGroups(string $argument): iterable
    {
        if (!preg_match('/^(\d{8}|\d{6})[ \t]+(\d{6})(?:[ \t]+GMT)?$/iD', $argument, $match)) {
            yield "501 Invalid NEWGROUPS date\r\n";
            return;
        }
        $date = $match[1];
        if (strlen($date) === 6) {
            $year = (int) gmdate('Y');
            $short = (int) substr($date, 0, 2);
            $date = (string) (intdiv($year, 100) - ($short > $year % 100 ? 1 : 0)) . $date;
        }
        $stamp = $date . $match[2];
        $time = DateTimeImmutable::createFromFormat('!YmdHis', $stamp, new DateTimeZone('UTC'));
        if (!$time || $time->format('YmdHis') !== $stamp) {
            yield "501 Invalid NEWGROUPS date\r\n";
            return;
        }
        yield "231 New groups follow\r\n";
        foreach ($this->source->groups($this->userId) as $name => $group) {
            if (!empty($group['created_at']) && $group['created_at'] > $time->format('Y-m-d H:i:s')) {
                $mode = !isset($group['read_only']) || $group['read_only'] ? 'n' : 'y';
                yield "{$name} {$group['last']} {$group['first']} {$mode}\r\n";
            }
        }
        yield ".\r\n";
    }

    private static function matches(string $group, string $pattern): bool
    {
        $matched = false;
        foreach (explode(',', $pattern) as $term) {
            $negative = str_starts_with($term, '!');
            $term = $negative ? substr($term, 1) : $term;
            $regex = str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($term, '/'));
            if (preg_match('/^' . $regex . '$/iD', $group)) {
                $matched = !$negative;
            }
        }
        return $matched;
    }

    private function selectGroup(string $command, string $argument): iterable
    {
        [$name, $range] = array_pad(preg_split('/[ \t]+/', $argument, 2), 2, '');
        if ($command === 'GROUP' && ($name === '' || $range !== '')) {
            yield "501 Supply a group name\r\n";
            return;
        }
        $name = $name === '' ? $this->group : strtolower($name);
        $group = $this->source->groups($this->userId)[$name] ?? null;
        if (!$group) {
            yield $name === null ? "412 No group selected\r\n" : "411 No such group\r\n";
            return;
        }
        $bounds = self::bounds($range, $group['first'], $group['last']);
        if ($bounds === null) {
            yield "501 Invalid article range\r\n";
            return;
        }
        $this->group = $name;
        $this->current = $group['count'] ? $group['first'] : null;
        yield "211 {$group['count']} {$group['first']} {$group['last']} {$name}\r\n";
        if ($command === 'LISTGROUP') {
            foreach ($this->source->range($group['id'], $bounds[0], $bounds[1], false, $group['network'] ?? 'packet', $this->userId) as $row) {
                yield $row->message_number . "\r\n";
            }
            yield ".\r\n";
        }
    }

    private function article(string $command, string $selector): iterable
    {
        $moving = in_array($command, ['NEXT', 'LAST'], true);
        if (($moving && $selector !== '') || ($selector !== '' && !preg_match('/^(?:[1-9][0-9]{0,17}|<[^<>\s]{1,250}>)$/D', $selector))) {
            yield "501 Invalid article selector\r\n";
            return;
        }
        $byId = str_starts_with($selector, '<');
        $group = $byId ? null : ($this->source->groups($this->userId)[$this->group] ?? null);
        if (!$byId && !$group) {
            yield "412 No group selected\r\n";
            return;
        }
        if ($selector === '' && $this->current === null) {
            yield "420 No current article\r\n";
            return;
        }
        $row = $this->source->article($group['id'] ?? null, $selector === '' ? (string) $this->current : $selector,
            $command === 'NEXT' ? '>' : ($command === 'LAST' ? '<' : '='), $group['network'] ?? 'packet', $this->userId);
        if (!$row) {
            yield $byId ? "430 No such article\r\n" : match ($command) {
                'NEXT' => "421 No next article\r\n",
                'LAST' => "422 No previous article\r\n",
                default => $selector === '' ? "420 No current article\r\n" : "423 No such article number\r\n",
            };
            return;
        }
        $number = $byId ? 0 : (int) $row->message_number;
        if (!$byId) {
            $this->current = $number;
        }
        $code = ['ARTICLE' => 220, 'HEAD' => 221, 'BODY' => 222][$command] ?? 223;
        yield $code . ' ' . $number . ' ' . ($row->nntp_id ?? $this->source->messageId((int) $row->id)) . "\r\n";
        if ($code === 223) {
            return;
        }
        if ($command !== 'BODY') {
            yield implode("\r\n", $this->headers($row)) . "\r\n";
        }
        if ($command === 'ARTICLE') {
            yield "\r\n";
        }
        if ($command !== 'HEAD') {
            $body = self::body($row);
            yield preg_replace('/(^|\r\n)\./', '$1..', $body);
        }
        yield ".\r\n";
    }

    private function overview(string $argument): iterable
    {
        if (str_starts_with($argument, '<')) {
            $row = $this->source->article(null, $argument, '=', 'packet', $this->userId);
            if (!$row) {
                yield "430 No such article\r\n";
                return;
            }
            yield "224 Overview follows\r\n" . $this->overviewLine($row, 0) . ".\r\n";
            return;
        }
        $group = $this->source->groups($this->userId)[$this->group] ?? null;
        if (!$group) {
            yield "412 No group selected\r\n";
            return;
        }
        if ($argument === '' && $this->current === null) {
            yield "420 No current article\r\n";
            return;
        }
        $bounds = self::bounds($argument === '' ? (string) $this->current : $argument, $group['first'], $group['last']);
        if (!$bounds) {
            yield "501 Invalid article range\r\n";
            return;
        }
        $started = false;
        foreach ($this->source->range($group['id'], $bounds[0], $bounds[1], true, $group['network'] ?? 'packet', $this->userId) as $row) {
            if (!$started) {
                yield "224 Overview follows\r\n";
                $started = true;
            }
            yield $this->overviewLine($row, (int) $row->message_number);
        }
        yield $started ? ".\r\n" : ($argument === '' ? "420 No current article\r\n" : "423 No articles in range\r\n");
    }

    private static function bounds(string $range, int $first, int $last): ?array
    {
        if ($range === '') {
            return [$first, $last];
        }
        if (!preg_match('/^([1-9][0-9]{0,17})(?:-([1-9][0-9]{0,17})?)?$/D', $range, $match)) {
            return null;
        }
        $start = (int) $match[1];
        $end = isset($match[2]) ? (int) $match[2] : (str_ends_with($range, '-') ? $last : $start);
        return [$start, $end];
    }

    private function overviewLine(object $row, int $number): string
    {
        $headers = $this->headers($row);
        $body = self::body($row);
        return implode("\t", [$number, substr($headers[0], 9), substr($headers[1], 6), substr($headers[2], 6),
            substr($headers[3], 12), implode(' ', $row->nntp_references ?? []), strlen(implode("\r\n", $headers)) + 4 + strlen($body), substr_count($body, "\r\n")]) . "\r\n";
    }

    private function headers(object $row): array
    {
        $from = self::field((string) $row->from_field);
        $author = preg_replace('/[^a-z0-9_-]/i', '', explode('@', $from, 2)[0]) ?: 'packet';
        $id = ($row->nntp_id ?? $this->source->messageId((int) $row->id));
        $domain = substr($id, strpos($id, '@') + 1, -1);
        $date = strtotime(($row->message_date_utc ?: $row->received_at) . ' UTC');
        $subject = self::encodedField((string) $row->subject);
        $address = $author . '@' . $domain;
        if (isset($row->nntp_author)) {
            $display = self::encodedField($row->nntp_author);
            if ($display !== '' && !str_starts_with($display, '=?UTF-8?')) {
                $display = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $display) . '"';
            }
            $address = ($display === '' ? '' : $display . ' ') . '<echomail@' . $domain . '>';
        }
        $headers = ['Subject: ' . $subject, 'From: ' . $address,
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $date === false ? 0 : $date),
            'Message-ID: ' . $id,
            'Newsgroups: ' . ($row->nntp_group ?? CM_FIDO_NNTP_Packet::name($row->area_tag, (int) $row->area_id)),
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'];
        if (!empty($row->nntp_references)) {
            $headers[] = 'References: ' . implode("\r\n ", $row->nntp_references);
        }
        return $headers;
    }

    private static function encodedField(string $value): string
    {
        $value = self::field($value);
        if (!preg_match('/[^\x20-\x7e]/', $value)) {
            return $value;
        }
        preg_match_all('/.{1,15}/us', $value, $segments);
        return $segments[0] ? implode(' ', array_map(static fn(string $s): string =>
            '=?UTF-8?B?' . base64_encode($s) . '?=', $segments[0])) : '';
    }

    private static function field(string $field): string
    {
        return trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', $field));
    }

    private static function body(object $row): string
    {
        $body = CM_FIDO_ANSI::plain((string) $row->body);
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        if ($body !== '' && !str_ends_with($body, "\r\n")) {
            $body .= "\r\n";
        }
        return $body;
    }
}
