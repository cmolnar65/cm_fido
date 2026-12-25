<?php
declare(strict_types=1);

/** Shared, file-locked fake WordPress/Chat state for offline cross-process fixtures. */
function fixture_shared(callable $change)
{
    $root = getenv('AGB_SHARED_DIR');
    $lock = fopen($root . '/lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Cannot lock fixture state');
    }
    try {
        $state = json_decode((string) @file_get_contents($root . '/state.json'), true) ?: [];
        $result = $change($state);
        file_put_contents($root . '/state.json', json_encode($state), LOCK_EX);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function get_option(string $name, $default = false)
{
    return $name === CM_FIDO_Packet_Mail_Settings::OPTION_NAME
        ? fixture_shared(static fn(array &$s) => $s['config'] ?? []) : $default;
}
final class CM_FIDO_Packet_Mail_Settings
{
    public const OPTION_NAME = 'fixture';
    public static function defaults(): array { return []; }
    public static function convers_peers(string $unused): ?array
    {
        $port = (int) getenv('AGB_SHARED_PORT');
        return ['127.0.0.1:' . $port => ['host' => '127.0.0.1', 'port' => $port]];
    }
    public static function convers_channels(string $unused): ?array { return [100 => 'general']; }
}
final class CM_FIDO_Packet_Chat
{
    public static function enabled(): bool { return true; }
    public static function topic(string $topic): ?string { return strtolower($topic); }
    public static function wireIdentity(array $profile, string $call): string { return $call . ' -'; }
    public static function touch(string $session, string $actor, string $label, string $topic,
        string $node = '', string $identity = '', ?int $seen = null): bool
    {
        return fixture_shared(static function (array &$s) use ($session, $actor, $label, $topic, $node, $identity): bool {
            $s['presence'][$session] = ['actor' => $actor, 'label' => $label, 'topic' => $topic,
                'remote_node' => $node, 'remote_identity' => $identity];
            return true;
        });
    }
    public static function leave(string $session): void
    {
        fixture_shared(static function (array &$s) use ($session): void { unset($s['presence'][$session]); });
    }
    public static function presence(bool $localOnly = false): array
    {
        return fixture_shared(static function (array &$s) use ($localOnly): array {
            return array_values(array_filter($s['presence'] ?? [], static fn(array $p): bool => !$localOnly || $p['remote_node'] === ''));
        });
    }
    public static function send(string $sender, string $label, string $topic, string $body, string $recipient = ''): ?string
    {
        return fixture_shared(static function (array &$s) use ($sender, $label, $topic, $body, $recipient): ?string {
            $id = (int) ($s['next'] ?? 0) + 1;
            $s['next'] = $id;
            $s['messages'][] = compact('id', 'sender', 'label', 'topic', 'body', 'recipient');
            return null;
        });
    }
    public static function linkCursor(): int { return fixture_shared(static fn(array &$s): int => (int) ($s['next'] ?? 0)); }
    public static function linkMessages(int $after): array
    {
        return fixture_shared(static function (array &$s) use ($after): array {
            return array_values(array_filter($s['messages'] ?? [], static fn(array $m): bool => $m['id'] > $after));
        });
    }
    private static function key(string $from, string $topic, string $body, string $to): string
    {
        return hash('sha256', strtolower($from) . "\0" . strtolower($topic) . "\0" . $body . "\0" . strtolower($to));
    }
    public static function bridgeSeen(string $from, string $topic, string $body, string $to = ''): bool
    {
        return fixture_shared(static function (array &$s) use ($from, $topic, $body, $to): bool {
            return ($s['fingerprints'][self::key($from, $topic, $body, $to)] ?? 0) > ($s['clock'] ?? 0);
        });
    }
    public static function bridgeMark(string $from, string $topic, string $body, string $to = ''): void
    {
        fixture_shared(static function (array &$s) use ($from, $topic, $body, $to): void {
            $s['fingerprints'][self::key($from, $topic, $body, $to)] = ($s['clock'] ?? 0) + 600;
        });
    }
}
