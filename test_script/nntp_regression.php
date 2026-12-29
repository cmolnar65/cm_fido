<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/worker/class-cm-fido-nntp-packet.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-nntp-session.php';

function expect(bool $ok, string $label): void
{
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        exit(1);
    }
}

final class FixtureBulletins
{
    public function groups(): array
    {
        return ['packet.general' => ['id' => 7, 'count' => 2, 'first' => 4, 'last' => 9, 'description' => 'Fixture', 'created_at' => '2026-12-08 00:00:00']];
    }

    public function article(?int $area, string $selector, string $direction = '='): ?object
    {
        if ($selector === '<packet.71@fixture.invalid>') {
            return $this->row(4);
        }
        if ($area !== 7) {
            return null;
        }
        foreach ($direction === '<' ? [9, 4] : [4, 9] as $n) {
            $matching = match ($direction) {
                '<' => $n < (int) $selector, '>' => $n > (int) $selector, default => $n === (int) $selector,
            };
            if ($matching) {
                return $this->row($n);
            }
        }
        return null;
    }

    public function range(int $area, int $start, int $end, bool $withBody): iterable
    {
        foreach ([4, 9] as $n) {
            if ($area === 7 && $n >= $start && $n <= $end) {
                yield $this->row($n);
            }
        }
    }

    public function messageId(int $id): string
    {
        return '<packet.' . $id . '@fixture.invalid>';
    }

    private function row(int $n): object
    {
        return (object) ['id' => $n === 4 ? 71 : 72, 'area_id' => 7, 'area_tag' => 'GENERAL', 'message_number' => $n,
            'subject' => "Fixture\r\nX-Injected: blocked", 'from_field' => 'N0ABC', 'message_date_utc' => '2026-12-08 00:00:00',
            'received_at' => '2026-12-08 01:00:00', 'body' => ".\n..line\r\nlast"];
    }
}

$source = new FixtureBulletins();
$s = new CM_FIDO_NNTP_Session($source, static fn(string $user, string $pass): bool => $user === 'reader' && $pass === 'fixture');
$run = static fn(string $line): string => implode('', iterator_to_array($s->command($line), false));
expect(str_contains($run('CAPABILITIES'), "AUTHINFO USER\r\n") && !str_contains($run('CAPABILITIES'), "POST\r\n"),
    'reader advertises authentication and no posting');
expect($run('LIST') === "480 Authentication required\r\n" && $run('ARTICLE <packet.71@fixture.invalid>') === "480 Authentication required\r\n",
    'unauthenticated clients cannot enumerate or fetch by Message-ID');
expect(str_starts_with($run('AUTHINFO USER reader'), '381 ') && str_starts_with($run('AUTHINFO PASS fixture'), '281 '),
    'AUTHINFO authenticates the selected reader');
expect(str_contains($run('LIST ACTIVE packet.*'), "packet.general 9 4 n\r\n")
    && $run('LIST ACTIVE fidonet.*') === "215 List follows\r\n.\r\n", 'catalog only exposes the Packet group');
expect($run('GROUP packet.general') === "211 2 4 9 packet.general\r\n"
    && $run('LISTGROUP packet.general 5-9') === "211 2 4 9 packet.general\r\n9\r\n.\r\n", 'groups preserve sparse article numbers');
expect(str_starts_with($run('NEXT'), '223 9 ') && str_starts_with($run('LAST'), '223 4 ')
    && str_starts_with($run('ARTICLE 5'), '423 '), 'navigation skips housekeeping gaps');
$article = $run('ARTICLE <packet.71@fixture.invalid>');
expect(str_starts_with($article, '220 0 <packet.71@fixture.invalid>') && str_contains($article, "\r\n..\r\n...line\r\nlast\r\n.\r\n")
    && !str_contains($article, "\r\nX-Injected:"), 'article responses sanitize headers and dot-stuff body lines');
expect(str_starts_with($run('OVER 4-9'), "224 Overview follows\r\n4\t")
    && str_contains($run('XOVER 4-9'), "\r\n9\t") && str_starts_with($run('OVER <packet.71@fixture.invalid>'), "224 Overview follows\r\n0\t"),
    'overview supports ranges, legacy XOVER and stable Message-ID');
expect(str_contains($run('NEWGROUPS 20261207 000000 GMT'), "packet.general 9 4 n\r\n")
    && $run('NEWGROUPS 20260229 000000 GMT') === "501 Invalid NEWGROUPS date\r\n",
    'NEWGROUPS filters by a valid UTC creation cutoff');
expect($run('POST') === "440 Posting prohibited\r\n" && str_starts_with($run('QUIT'), '205 ') && $s->closing,
    'reader rejects posting and closes on QUIT');
expect(CM_FIDO_NNTP_Packet::name('GENERAL', 7) === 'packet.general'
    && CM_FIDO_NNTP_Packet::name('XID.7', 8) === 'packet.xid.8'
    && CM_FIDO_NNTP_Packet::name('OTHER..GROUP', 9) === 'packet.xid.9', 'group mapping avoids collisions with reserved fallback names');

require_once dirname(__DIR__) . '/worker/class-cm-fido-nntp-catalog.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-nntp-echomail.php';

final class CM_FIDO_EchoMail
{
    public static function areas_table(): string { return 'echo_areas'; }
    public static function messages_table(): string { return 'echo_messages'; }
    public static function has_sysop_access(int $user): bool { return $user === 17; }
}

final class EchoFixtureDatabase
{
    public array $queries = [];
    public bool $sysopOnly = false;

    public function prepare(string $sql, ...$args): string
    {
        $index = 0;
        return preg_replace_callback('/%[ids]/', static function (array $match) use ($args, &$index): string {
            $value = $args[$index++];
            return $match[0] === '%i' ? (string) $value : ($match[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'");
        }, $sql);
    }

    public function get_results(string $sql): array
    {
        $this->queries[] = $sql;
        if ($this->sysopOnly && str_contains($sql, 'a.sysop_only=0')) {
            return [];
        }
        if (str_contains($sql, 'COUNT(')) {
            return [(object) ['id' => 7, 'area_tag' => 'FIDOTEST', 'display_name' => 'Fixture', 'created_at' => '2026-12-08 00:00:00',
                'total' => 3, 'first_number' => 4, 'last_number' => 9, 'next_message_number' => 10]];
        }
        return [$this->message(9)];
    }

    public function get_row(string $sql): ?object
    {
        $this->queries[] = $sql;
        if ($this->sysopOnly && str_contains($sql, 'a.sysop_only=0')) {
            return null;
        }
        if (str_contains($sql, 'dead') || str_contains($sql, 'b.message_number = 5')) {
            return null;
        }
        if (str_contains($sql, 'AND id=101')) {
            return $this->message(4);
        }
        if (str_contains($sql, "msgid='1:104/125 00CC'")) {
            return $this->message(7);
        }
        if (str_contains($sql, 'AND id=666')) {
            return null;
        }
        return $this->message(9);
    }

    private function message(int $number): object
    {
        return (object) ['id' => [4 => 101, 7 => 102, 9 => 103][$number], 'area_id' => 7, 'area_tag' => 'FIDOTEST',
            'message_number' => $number, 'author_name' => 'Fixture Author', 'subject' => 'Echo fixture',
            'created_at' => '2026-12-08 01:00:00', 'body' => '.',
            'parent_id' => [4 => 0, 7 => 101, 9 => 666][$number], 'reply_msgid' => $number === 9 ? '1:104/125 00CC' : '',
            'dedupe_key' => str_repeat([4 => 'a', 7 => 'b', 9 => 'c'][$number], 64)];
    }
}

$wpdb = new EchoFixtureDatabase();
$echo = new CM_FIDO_NNTP_Echomail([7], 'fixture.invalid');
$catalog = new CM_FIDO_NNTP_Catalog(['packet' => $source, 'fidonet' => $echo]);
$session = new CM_FIDO_NNTP_Session($catalog, static fn(string $user, string $pass): bool => true);
$run = static fn(string $line): string => implode('', iterator_to_array($session->command($line), false));
$run('AUTHINFO USER fixture');
$run('AUTHINFO PASS fixture');
$groups = $run('LIST ACTIVE');
expect(str_contains($groups, "packet.general 9 4 n\r\n") && str_contains($groups, "fidonet.fidotest 9 4 y\r\n"),
    'Packet and FidoNet groups coexist with the same underlying area ID');
$run('GROUP packet.general');
expect(str_starts_with($run('STAT 4'), '223 4 <packet.71@fixture.invalid>'), 'adding FidoNet preserves the existing Packet article ID');
$run('GROUP fidonet.fidotest');
$root = '<fidonet.' . str_repeat('a', 64) . '@fixture.invalid>';
$parent = '<fidonet.' . str_repeat('b', 64) . '@fixture.invalid>';
$child = '<fidonet.' . str_repeat('c', 64) . '@fixture.invalid>';
$article = $run('ARTICLE 9');
expect(str_starts_with($article, "220 9 {$child}") && str_contains($article, "Newsgroups: fidonet.fidotest")
    && str_contains($article, "References: {$root}\r\n {$parent}\r\n"), 'FidoNet resolves a reply MSGID and emits the published ancestor chain');
expect(str_contains($run('OVER 9'), "\t{$child}\t{$root} {$parent}\t"),
    'FidoNet overview includes the same references for newsreader threading');
expect(str_starts_with($run('HEAD ' . $child), "221 0 {$child}")
    && $run('ARTICLE <fidonet.' . str_repeat('dead', 16) . '@fixture.invalid>') === "430 No such article\r\n",
    'Message-ID lookup reports missing or unpublished echo articles as unavailable');
expect(str_contains(implode("\n", $wpdb->queries), "b.status='published' AND b.message_number IS NOT NULL")
    && str_contains(implode("\n", $wpdb->queries), 'a.id IN (7)'),
    'FidoNet queries enforce the enrollment and published-message filters');
$wpdb->sysopOnly = true;
expect(!str_contains($run('LIST ACTIVE'), 'fidonet.fidotest')
    && $run('ARTICLE 9') === "412 No group selected\r\n"
    && $run('HEAD ' . $child) === "430 No such article\r\n"
    && $run('OVER ' . $child) === "430 No such article\r\n",
    'A newly restricted echo is hidden from an existing non-sysop session and direct Message-ID lookups');
$sysopSession = new CM_FIDO_NNTP_Session($catalog, static fn(): int => 17);
$sysopRun = static fn(string $line): string => implode('', iterator_to_array($sysopSession->command($line), false));
$sysopRun('AUTHINFO USER sysop');
$sysopRun('AUTHINFO PASS fixture');
expect(str_starts_with($sysopRun('GROUP fidonet.fidotest'), '211 ')
    && str_starts_with($sysopRun('HEAD ' . $child), "221 0 {$child}"),
    'Sysops can select and read a restricted echo');
$wpdb->sysopOnly = false;
$packetOnly = new CM_FIDO_NNTP_Catalog(['packet' => $source]);
expect($packetOnly->article(null, $child) === null, 'disabled FidoNet source cannot be bypassed by direct Message-ID');

final class PostingFixture
{
    public array $attempts = [];

    public function postingAvailable(): bool { return true; }

    public function post(int $user, string $group, string $subject, string $body, array $references): bool
    {
        $this->attempts[] = [$user, $group, $subject, $body, $references];
        return $group === 'packet.writable';
    }
}

$posting = new PostingFixture();
$session = new CM_FIDO_NNTP_Session($posting, static fn(): int => 71);
$run = static fn(string $line): string => implode('', iterator_to_array($session->command($line), false));
expect(str_starts_with($session->greeting(), '200 ') && $run('POST') === "480 Authentication required\r\n",
    'posting-capable listener requires authentication before article input');
$run('AUTHINFO USER fixture');
$run('AUTHINFO PASS fixture');
expect($run('POST') === "340 Send article\r\n" && $session->lineLimit() === 999, 'POST switches to article input');
foreach (['Newsgroups: packet.writable', 'Subject: Fixture', 'From: forged@example.invalid', '', '..', '.'] as $line) {
    $result = $run($line);
}
expect($result === "240 Article accepted\r\n" && $posting->attempts === [[71, 'packet.writable', 'Fixture', ".\r\n", []]],
    'POST uses the authenticated identity and reverses dot stuffing');
$run('POST');
foreach (['Newsgroups: packet.read-only', 'Subject: Fixture', '', '..', '.'] as $line) {
    $result = $run($line);
}
expect(str_starts_with($result, '441 ') && $session->lineLimit() === 511, 'denied group returns to command mode');
$run('POST');
foreach (['Newsgroups: packet.writable,fidonet.fidotest', 'Subject: Fixture', '', '..', '.'] as $line) {
    $result = $run($line);
}
expect(str_starts_with($result, '441 ') && count($posting->attempts) === 2, 'cross-posts are rejected before any submission');

$wpdb = new EchoFixtureDatabase();
$automatic = new CM_FIDO_NNTP_Echomail([8, 9], 'fixture.invalid', true, [10]);
$group = $automatic->groups()['fidonet.fidotest'];
expect(str_contains($wpdb->queries[0], 'a.id NOT IN (8,9)') && !$group['read_only'],
    'unlisted enabled areas are approved and writable by default');
$automatic = new CM_FIDO_NNTP_Echomail([], 'fixture.invalid', true, [7]);
expect($automatic->groups()['fidonet.fidotest']['read_only'],
    'a per-area NNTP read-only flag does not remove the group');
