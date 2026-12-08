<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-messages.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-session.php';

final class CM_FIDO_BPQ_Import
{
    public static function users_table(): string { return 'test_packet_users'; }
    public static function find_identity(string $call): ?object { return $call === 'N0ABC' ? self::identity_by_id(5) : null; }
    public static function identity_by_id(int $id): ?object
    {
        return $id === 5 ? (object) ['id' => 5, 'approved' => true, 'source_flags' => 0, 'wordpress_user_id' => 0] : null;
    }
}

final class CM_FIDO_Packet_Users
{
    public static function resolve_personal_recipient(string $call): array
    {
        return $call === 'K0ABC' ? ['status' => 'approved', 'user_id' => 23] : ['status' => 'unmapped'];
    }
}

function get_userdata(int $id): ?object
{
    $login = [17 => 'sysop', 23 => 'alice', 42 => 'bob'][$id] ?? null;
    return $login === null ? null : (object) ['ID' => $id, 'user_login' => $login];
}

function get_user_by(string $field, string $value): ?object
{
    return $field === 'login' && $value === 'alice' ? get_userdata(23) : null;
}

function wp_check_invalid_utf8(string $text, bool $strip): string { return $text; }

function user_can(int $id, string $capability): bool
{
    return $id === 17 && $capability === 'manage_options' && $GLOBALS['admin'];
}

final class TerminalMailboxDatabase
{
    public string $prefix = 'test_';
    public array $queries = [];

    public function prepare(string $query, int ...$args): string
    {
        foreach ($args as $arg) {
            $query = preg_replace('/%d/', (string) $arg, $query, 1);
        }
        return $query;
    }

    public function get_results(string $query): array
    {
        $this->queries[] = $query;
        $rows = [];
        foreach ([31 => [23, 'Alice', 'Alice message'], 30 => [42, 'Bob', 'Bob message'], 29 => [17, 'Sysop', 'Own message'], 28 => [0, 'N0ABC', 'Packet message']] as $id => [$user, $recipient, $subject]) {
            if ((preg_match('/recipient_user_id=(\d+)/', $query, $match) && (int) $match[1] !== $user)
                || (preg_match('/WHERE recipient_packet_id=(\d+)/', $query, $match) && ((int) $match[1] !== 5 || $id !== 28))
                || (preg_match('/\bid=(\d+)$/', $query, $match) && (int) $match[1] !== $id)
                || (preg_match('/\bid<(\d+)/', $query, $match) && $id >= (int) $match[1])) {
                continue;
            }
            $rows[] = (object) [
                'id' => $id, 'from_name' => 'Remote', 'to_name' => $recipient,
                'subject' => $subject, 'origin_address' => '1:2/3', 'body' => $subject . ' body',
            ];
        }
        return $rows;
    }

    public function get_row(string $query): ?object { return $this->get_results($query)[0] ?? null; }
}

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS: {$label}\n";
}

$wpdb = new TerminalMailboxDatabase();
$admin = true;
$session = new CM_FIDO_Packet_Terminal_Session([], false);
$user = new ReflectionProperty($session, 'userId');
$output = new ReflectionProperty($session, 'output');
$dispatch = new ReflectionMethod($session, 'dispatchFido');
foreach ([$user, $output, $dispatch] as $member) {
    if (PHP_VERSION_ID < 80100) {
        $member->setAccessible(true);
    }
}
$user->setValue($session, 17);
$run = static function (string $command, string $arg = '') use ($session, $output, $dispatch): string {
    $output->setValue($session, '');
    $dispatch->invoke($session, $command, $arg);
    return $output->getValue($session);
};
check(str_contains($run('L'), 'Own message'), 'FIDO starts in the signed-in mailbox');
$run('ALL');
check(str_contains($run('L'), 'Remote -> Bob') && str_contains($run('R', '31'), 'Alice message body'), 'sysop can list and open all netmail');
check(str_contains($run('L'), 'No more netmail'), 'all-mail view paginates by message ID');
$run('MB', 'alice');
check(str_contains($run('L'), 'Alice message') && str_contains($run('R', '30'), 'unavailable'), 'selected mailbox rejects direct reads outside its scope');
check(str_contains(end($wpdb->queries), 'wordpress_user_id=23 AND approved=1'), 'selected mailbox includes approved linked packet identities');
check(str_contains($run('MB', '#42'), 'bob') && str_contains($run('R', '30'), 'Bob message body'), 'numeric WordPress ID selects the correct mailbox');
check(str_contains($run('REPLY', '30'), 'read-only') && str_contains($run('S'), 'read-only'), 'sysop views cannot reply or compose');
check(str_contains($run('MB', '@K0ABC'), 'K0ABC') && str_contains($run('R', '31'), 'Alice message body'), 'an approved callsign resolves to its WordPress mailbox');
check(str_contains($run('MB', '@N0ABC'), 'N0ABC') && str_contains($run('R', '28'), 'Packet message body')
    && str_contains($run('R', '30'), 'unavailable'), 'an approved unlinked callsign opens only its packet mailbox');
$admin = false;
$before = count($wpdb->queries);
check(str_contains($run('L'), 'Sysop mailbox unavailable') && str_contains($run('R', '30'), 'unavailable')
    && count($wpdb->queries) === $before, 'permission loss blocks both list and direct read without a mailbox query');
check(str_contains($run('ALL'), 'Sysop access required') && str_contains($run('MB', 'alice'), 'Sysop access required'), 'non-sysop cannot select either privileged view');
$run('NETMAIL');
check(str_contains($run('L'), 'Own message') && str_contains($run('R', '31'), 'unavailable'), 'NETMAIL restores the signed-in mailbox and its access checks');
