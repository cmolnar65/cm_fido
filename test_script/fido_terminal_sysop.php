<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-messages.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-bulletins.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-mail-settings.php';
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
    public static array $terminalEdit = [];
    public static function terminal_profile(int $id): ?object { return $id === 17 ? (object) [] : null; }
    public static function approved_sender_for_user(int $id): ?array
    {
        return $id === 23 ? ['profile' => (object) ['callsign' => 'K0ABC', 'bbs_user' => true]] : null;
    }
    public static function terminal_change_flags(int $user, int $target, array $flags): bool
    {
        self::$terminalEdit = [$user, $target, $flags];
        return true;
    }
    public static function terminal_profile_field(int $user, string $field, string $value): string
    {
        self::$terminalEdit = [$user, $field, $value];
        return 'Profile updated';
    }
    public static function terminal_kill_personal(int $user, string $argument, bool $readMessages): string
    {
        self::$terminalEdit = [$user, $argument, $readMessages];
        return 'Personal mail hidden';
    }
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
    public string $options = 'test_options';
    public array $queries = [];
    private array $optionRows = [];

    public function prepare(string $query, ...$args): string
    {
        $index = 0;
        return preg_replace_callback('/%[ids]/', static function (array $match) use ($args, &$index): string {
            $arg = $args[$index++];
            return match ($match[0]) {
                '%i' => '`' . str_replace('`', '``', (string) $arg) . '`',
                '%d' => (string) (int) $arg,
                default => "'" . str_replace("'", "''", (string) $arg) . "'",
            };
        }, $query);
    }

    public function get_var(string $query): ?string
    {
        preg_match("/option_name='([^']+)'/", $query, $match);
        return $this->optionRows[$match[1]] ?? null;
    }

    public function query(string $sql): int
    {
        if (in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) {
            return 0;
        }
        if (preg_match("/^UPDATE .+ SET option_value='([^']+)' WHERE option_name='([^']+)' AND option_value='([^']+)'$/", $sql, $parts)) {
            if (($this->optionRows[$parts[2]] ?? null) !== $parts[3]) {
                return 0;
            }
            $this->optionRows[$parts[2]] = $parts[1];
            return 1;
        }
        if (preg_match("/VALUES \('([^']+)','([^']*)','no'\)/", $sql, $values)) {
            if (str_starts_with($sql, 'INSERT IGNORE') && isset($this->optionRows[$values[1]])) {
                return 0;
            }
            $this->optionRows[$values[1]] = $values[2];
            return 1;
        }
        if (preg_match("/WHERE option_name='([^']+)' AND option_value='([^']+)'/", $sql, $values)
            && ($this->optionRows[$values[1]] ?? null) === $values[2]) {
            unset($this->optionRows[$values[1]]);
            return 1;
        }
        return 0;
    }

    public function get_results(string $query): array
    {
        $this->queries[] = $query;
        $rows = [];
        foreach ([31 => [23, 'Alice', 'Alice message'], 30 => [42, 'Bob', 'Bob message'], 29 => [17, 'Sysop', 'Own message'], 28 => [0, 'N0ABC', 'Packet message']] as $id => [$user, $recipient, $subject]) {
            if ((preg_match('/`?recipient_user_id`?=(\d+)/', $query, $match) && (int) $match[1] !== $user)
                || (preg_match('/WHERE `?recipient_packet_id`?=(\d+)/', $query, $match) && ((int) $match[1] !== 5 || $id !== 28))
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

require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-data.php';
require_once dirname(__DIR__) . '/worker/cm-fido-netrom-route-engine.php';

final class CM_FIDO_Packet_Chat
{
    public static array $history = [];
    public static function enabled(): bool { return false; }
    public static function messages(string $actor, string $topic, int $after, bool $recent, int $minutes = 0): array
    {
        self::$history = [$actor, $topic, $after, $recent, $minutes];
        return [['id' => 1, 'sender' => 'remote', 'sent' => 0, 'label' => 'N0ABC', 'body' => 'Test message', 'direct' => 0]];
    }
}

function maybe_serialize($value): string { return is_array($value) ? serialize($value) : (string) $value; }
function maybe_unserialize(string $value) { return str_starts_with($value, 'a:') ? unserialize($value, ['allowed_classes' => false]) : $value; }
function current_time(string $format, bool $utc): string { return '2026-12-08 15:00:00'; }

$nodeHelp = new ReflectionMethod($session, 'dispatchNode');
$bbsHelp = new ReflectionMethod($session, 'dispatchMail');
foreach ([$nodeHelp, $bbsHelp] as $method) {
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
}
$help = static function (ReflectionMethod $menu) use ($session, $output): string {
    $output->setValue($session, '');
    $menu->invoke($session, 'HELP', '');
    return $output->getValue($session);
};
check(!str_contains($help($nodeHelp), 'SYSOP') && !str_contains($help($bbsHelp), 'DOHOUSEKEEPING')
    && !str_contains($run('HELP'), 'QUEUE'), 'ordinary help hides Node, BBS and FIDO sysop commands');
check(CM_FIDO_Packet_Terminal_Data::sysop(17, 'DOHOUSEKEEPING', '') === 'Sysop access required.',
    'typing a hidden housekeeping command does not bypass permissions');

check(CM_FIDO_Packet_Terminal_Data::sysop(17, 'FWD', 'KO4YAW NOW') === 'Sysop access required.',
    'manual forwarding requires sysop access');

check(CM_FIDO_Packet_Terminal_Data::sysop(17, 'EDITUSER', 'K0ABC +HOLD') === 'Sysop access required.',
    'Packet flag changes require a sysop');

$admin = true;
check(CM_FIDO_Packet_Terminal_Data::sysop(17, 'EU', 'K0ABC +EMAIL -HOLD') === 'Packet user flags updated.'
    && CM_FIDO_Packet_Users::$terminalEdit === [17, 23, ['permit_email' => 1, 'hold_messages' => 0]],
    'EU updates only the explicitly named flags on the named profile');
check(str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'EU', 'K0ABC +EMAIL -UNKNOWN'), 'Use EU')
    && CM_FIDO_Packet_Users::$terminalEdit === [17, 23, ['permit_email' => 1, 'hold_messages' => 0]],
    'EU rejects an unknown flag before changing any profile fields');
$bbsHelp->invoke($session, 'QTH', 'Aurora, CO');
check(CM_FIDO_Packet_Users::$terminalEdit === [17, 'QTH', 'Aurora, CO'],
    'BBS profile commands use the signed-in identity');
$bbsHelp->invoke($session, 'KM', '');
check(CM_FIDO_Packet_Users::$terminalEdit === [17, '', true], 'KM uses the current personal mailbox and selects read messages');
$dispatchChat = new ReflectionMethod($session, 'dispatchChat');
$output->setValue($session, '');
$dispatchChat->invoke($session, '/Time');
$dispatchChat->invoke($session, '/History 5');
check(CM_FIDO_Packet_Chat::$history === ['', 'general', 0, true, 5]
    && str_contains($output->getValue($session), '00:00:00 UTC N0ABC: Test message'),
    'Chat history uses the current topic and requested period and applies timestamp display');
$dispatchChat->invoke($session, '/History 61');
check(str_contains($output->getValue($session), '1-60') && CM_FIDO_Packet_Chat::$history[4] === 5,
    'Invalid Chat history range does not query for messages');
check(str_contains($help($nodeHelp), 'SYSOP') && str_contains($help($bbsHelp), 'DOHOUSEKEEPING')
    && str_contains($run('HELP'), 'QUEUE'), 'each privileged help menu advertises its commands to an authorized sysop');
check(CM_FIDO_Packet_Terminal_Data::sysop(17, 'DOHOUSEKEEPING', '') === 'Not Enabled',
    'housekeeping returns the exact disabled response');
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'NODES', 'ADD TEST:N0ABC 160 K0ABC 1', []), 'queued')
    && CM_FIDO_Packet_Sysop::pendingNodeAction()['peer'] === 'K0ABC', 'manual add is queued for the Port 1 worker');
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'LINKS', 'RESET', []), 'already pending'),
    'a second mutating node command cannot overwrite a pending request');
CM_FIDO_Packet_Sysop::finishNodeAction(CM_FIDO_Packet_Sysop::pendingNodeAction(), 'Manual node added.', time());
check(CM_FIDO_Packet_Sysop::pendingNodeAction() === null
    && str_contains(CM_FIDO_Packet_Sysop::node(17, 'SYSOP', 'STATUS', []), 'Manual node added.'),
    'finished worker request is removed and its result is visible to the terminal');
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'ROUTES', 'K0ABC 2 10', []), 'Invalid'),
    'route quality rejects a port outside the NET/ROM engine');
$admin = false;
check(CM_FIDO_Packet_Sysop::node(17, 'STOPPORT', '1', []) === 'Sysop access required.',
    'stopping a live port requires sysop access');
check(CM_FIDO_Packet_Sysop::node(17, 'RESTART', 'AXIP', []) === 'Sysop access required.',
    'AX/IP restart requires a linked sysop');
$admin = true;
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'RESTART', 'TELNET', []), 'Invalid'),
    'Restart accepts only the AX/IP worker');
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'RESTART', 'AXIP', []), 'disabled')
    && CM_FIDO_Packet_Sysop::pendingNodeAction() === null, 'Restart defaults to off');
$portOption = CM_FIDO_Packet_Mail_Settings::OPTION_NAME;
$wpdb->query($wpdb->prepare("INSERT INTO wp_options (option_name,option_value,autoload) VALUES (%s,%s,'no')",
    $portOption, maybe_serialize(['port1' => ['allow_terminal_restart' => 1]])));
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'RESTART', 'AXIP', []), 'queued')
    && CM_FIDO_Packet_Sysop::pendingNodeAction()['action'] === 'restart_axip', 'Restart queues an AX/IP action');
check(CM_FIDO_Packet_Sysop::beginAxipRestart(CM_FIDO_Packet_Sysop::pendingNodeAction(), time())
    && CM_FIDO_Packet_Sysop::pendingNodeAction() === null
    && CM_FIDO_Packet_Sysop::completeAxipRestart(time()) === null, 'Restart is consumed once and cannot complete from the old process');
$optionRows = new ReflectionProperty($wpdb, 'optionRows');
$optionRows->setAccessible(true);
$rows = $optionRows->getValue($wpdb);
$restart = maybe_unserialize($rows[CM_FIDO_Packet_Sysop::NODE_RESULT]);
$restart['restart_pid'] = getmypid() + 1;
$rows[CM_FIDO_Packet_Sysop::NODE_RESULT] = maybe_serialize($restart);
$optionRows->setValue($wpdb, $rows);
check(CM_FIDO_Packet_Sysop::completeAxipRestart(time())['user'] === 17
    && str_contains(CM_FIDO_Packet_Sysop::node(17, 'SYSOP', 'STATUS', []), 'loaded the saved Port 1 configuration'),
    'The new listener completes the restart and SYSOP STATUS reports success');
$admin = true;
foreach (['POLLNODES' => '1', 'SENDNODES' => '1', 'STOPPORT' => '1', 'STARTPORT' => '1',
    'STOPROUTE' => '1 K0ABC', 'STARTROUTE' => '1 K0ABC', 'FRACK' => '1 2500',
    'RETRIES' => '1 4', 'QUALITY' => '1 180'] as $command => $args) {
    CM_FIDO_Packet_Sysop::node(17, $command, $args, []);
    $action = CM_FIDO_Packet_Sysop::pendingNodeAction();
    check(($action['action'] ?? '') === strtolower($command), "$command queues a live action");
    CM_FIDO_Packet_Sysop::finishNodeAction($action, 'Done.', time());
}
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'FRACK', '1 99', []), 'Invalid')
    && str_contains(CM_FIDO_Packet_Sysop::node(17, 'STOPPORT', '2', []), 'Invalid'),
    'live commands reject invalid timing and unsupported ports');
check(str_contains(CM_FIDO_Packet_Sysop::node(17, 'MHEARD', '1 CLEAR', ['mheard' => true]), 'cleared'),
    'clear records a cutoff for the selected port');
$heard = CM_FIDO_Packet_Terminal_Data::heard('MHEARD', '1', [1 => ['enabled' => true, 'rows' => static fn(): array => [
    ['callsign' => 'OLD', 'last_heard' => gmdate('c', time() - 5)],
    ['callsign' => 'NEW', 'last_heard' => gmdate('c', time() + 1)],
]]]);
check(!str_contains($heard, 'OLD') && str_contains($heard, 'NEW') && CM_FIDO_Packet_Sysop::heardCutoff(2) === 0,
    'heard clear hides only earlier rows on the selected port');
$routeEngine = new CM_FIDO_NETROM_Route_Engine('KO4YAW-7', 192);
check($routeEngine->addManualNode('N0ABC', 'TEST', 'K0ABC', 160), 'route engine accepts a manual Port 1 candidate');
$routeEngine->expire(time() + 86400);
check($routeEngine->rankedNeighbours('N0ABC') === ['K0ABC'], 'manual route survives learned-route expiry');
check($routeEngine->deleteNode('N0ABC') && $routeEngine->rankedNeighbours('N0ABC') === [], 'node deletion removes the live candidate');

$routeEngine->addManualNode('N0ABC', 'TEST', 'K0ABC', 160);
$routeEngine->addManualNode('N0ABC', 'TEST', 'K0DEF', 150);
$routeEngine->setNeighbourStopped('K0ABC', true);
check($routeEngine->rankedNeighbours('N0ABC') === ['K0DEF']
    && !$routeEngine->addManualNode('N0ABC', 'TEST', 'K0ABC', 160),
    'stopping a MAP removes that candidate while retaining alternative routes');
$routeEngine->setNeighbourStopped('K0ABC', false);
check($routeEngine->addManualNode('N0ABC', 'TEST', 'K0ABC', 160)
    && $routeEngine->rankedNeighbours('N0ABC') === ['K0ABC', 'K0DEF'],
    'restarting a MAP allows its routes to be added again');

final class TerminalArchiveDatabase
{
    public string $prefix = 'test_';
    public int $insert_id = 0;
    public array $bids = [];
    public array $messages = [];
    public int $next = 1;

    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function query($sql): int { return 1; }
    public function get_var(array $query): ?string
    {
        return isset($this->bids[$query[1][1]]) ? $query[1][1] : null;
    }
    public function get_row(array $query): ?object
    {
        if (str_contains($query[0], 'SELECT b.*')) {
            return isset($this->messages[$query[1][3]]) ? (object) $this->messages[$query[1][3]] : null;
        }
        return (object) ['id' => 3, 'next_message_number' => $this->next];
    }
    public function insert(string $table, array $values): int
    {
        if ($table === CM_FIDO_Packet_Bulletins::bids_table()) {
            if (isset($this->bids[$values['bid_key']])) {
                return 0;
            }
            $this->bids[$values['bid_key']] = $values;
        } else {
            $this->messages[$values['message_number']] = $values;
        }
        ++$this->insert_id;
        return 1;
    }
    public function update(string $table, array $data, array $where): int
    {
        if (isset($data['next_message_number'])) {
            $this->next = $data['next_message_number'];
        }
        return 1;
    }
    public function strip_invalid_text_for_column(string $table, string $column, string $text): string { return $text; }
}

$wpdb = new TerminalArchiveDatabase();
$directory = sys_get_temp_dir() . '/cm-fido-sysop-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
define('CM_FIDO_PACKET_EXCHANGE_DIR', $directory);
try {
    file_put_contents($directory . '/in.txt', "SB TEST @ WW < K0ABC \$ARCH1\r\nSubject\r\nBody\r\n/EX\r\n");
    check(str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'IMPORT', 'in.txt'), 'imported: 1')
        && $wpdb->messages[1]['raw_message'] === "Body\r\n" && $wpdb->messages[1]['bid_key'] === 'ARCH1',
        'BPQ archive import stores the body and original BID');
    check(str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'IMPORT', 'in.txt'), 'Duplicate BIDs: 1')
        && count($wpdb->messages) === 1, 'archive replay does not duplicate the bulletin');
    check(str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'EXPORT', '1 out.txt', 'TEST'), 'exported')
        && file_get_contents($directory . '/out.txt') === file_get_contents($directory . '/in.txt'),
        'archive export uses the selected area and preserves the BPQ text representation');
    check(str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'EXPORT', '1 out.txt', 'TEST'), 'unused filename')
        && str_contains(CM_FIDO_Packet_Terminal_Data::sysop(17, 'IMPORT', '../in.txt'), 'local exchange filename'),
        'archive commands refuse overwrite and path traversal');
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
