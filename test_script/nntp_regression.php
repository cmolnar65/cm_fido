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
