<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Shared match store for Signal Fleet. One compare-and-swap commits an entire turn. */
final class CM_FIDO_Fleet
{
    public const RF_OPTION = 'cm_fido_fleet_js8';
    private const RF_PREFERENCE = '_cm_fido_fleet_js8';
    private const VERSION = 'cm_fido_fleet_schema';
    public const COLUMNS = ['A', 'B', 'C', 'D', 'E'];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_fleet';
    }

    public static function install(): void
    {
        if (CM_FIDO_Schema::current(self::VERSION, '1')) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        if (CM_FIDO_Schema::apply("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            request_key varchar(64) NOT NULL,
            phase varchar(12) NOT NULL,
            members varchar(100) NOT NULL,
            state longtext NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY request_key (request_key),
            KEY phase_id (phase,id)
        ) {$collate};", self::VERSION, '1')) {
            CM_FIDO_Schema::mark(self::VERSION, '1');
        }
    }

    /** Linked terminal and WordPress sign-ins must resolve to the same player. */
    public static function player(int $userId, int $packetId = 0): ?string
    {
        if ($userId <= 0 && $packetId > 0) {
            $identity = CM_FIDO_BPQ_Import::identity_by_id($packetId);
            $userId = (int) ($identity->wordpress_user_id ?? 0);
        }
        if ((class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('doors',$userId,$packetId)) || !CM_FIDO_Terminal_Callers::verified($userId, $packetId)) {
            return null;
        }
        return $userId > 0 ? 'w' . $userId : 'p' . $packetId;
    }

    public static function radioPlayer(string $call): ?string
    {
        if (!self::radioEnabled()) {
            return null;
        }
        $userId = CM_FIDO_JS8_Mail::owner($call);
        global $wpdb;
        if ($userId <= 0) {
            $packet = (int)(CM_FIDO_Packet_Users::packetRecipient($call)['packet_id'] ?? 0);
            if (!$packet) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
            $opt = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
                $wpdb->options, self::RF_PREFERENCE.'_packet_'.$packet));
            return $opt === $call ? self::player(0,$packet) : null;
        }
        // The RF worker is long-running, so check live revocation rather than its metadata cache.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
        $preference = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id LIMIT 1',
            $wpdb->usermeta, $userId, self::RF_PREFERENCE));
        return $preference === '1' ? self::player($userId) : null;
    }

    public static function radioEnabled(): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::RF_OPTION)) === '1';
    }

    public static function radioPreference(int $userId): bool
    {
        return $userId > 0 && (bool) get_user_meta($userId, self::RF_PREFERENCE, true);
    }

    public static function setRadioPreference(string $player, bool $enabled): string
    {
        if (preg_match('/^p([1-9][0-9]*)$/D', $player, $parts)) {
            $packet = (int)$parts[1];
            $call = CM_FIDO_Terminal_Callers::packetSender($packet)['callsign'] ?? '';
            if ($enabled && !$call) return 'An approved callsign is required for JS8 play.';
            update_option(self::RF_PREFERENCE.'_packet_'.$packet, $enabled ? $call : '', false);
            return $enabled ? 'JS8 play enabled for ' . $call . '.' : 'JS8 play disabled.';
        }
        $userId = str_starts_with($player, 'w') ? (int) substr($player, 1) : 0;
        $call = $userId > 0 ? (CM_FIDO_Packet_Users::approved_sender_for_user($userId)['callsign'] ?? '') : '';
        if ($userId <= 0 || ($enabled && ($call === '' || CM_FIDO_JS8_Mail::owner($call) !== $userId))) {
            return 'Link an approved callsign to use JS8 play.';
        }
        update_user_meta($userId, self::RF_PREFERENCE, $enabled ? '1' : '0');
        return $enabled ? 'JS8 play enabled for ' . $call . '.' : 'JS8 play disabled.';
    }

    private static function board(): array
    {
        do {
            $ships = [];
            $used = [];
            foreach ([3, 2, 2] as $length) {
                $choices = [];
                foreach (range(0, 24) as $start) {
                    foreach ([1, 5] as $stride) {
                        $end = $start + ($length - 1) * $stride;
                        if ($end >= 25 || ($stride === 1 && intdiv($start, 5) !== intdiv($end, 5))) {
                            continue;
                        }
                        $cells = range($start, $end, $stride);
                        if (array_intersect($cells, $used) === []) {
                            $choices[] = $cells;
                        }
                    }
                }
                if ($choices === []) {
                    break;
                }
                $ship = $choices[random_int(0, count($choices) - 1)];
                $ships[] = $ship;
                $used = array_merge($used, $ship);
            }
        } while (count($ships) < 3);
        return $ships;
    }

    private static function member(string $player): array
    {
        $call = str_starts_with($player, 'w')
            ? (CM_FIDO_Packet_Users::approved_sender_for_user((int) substr($player, 1))['callsign'] ?? '') : '';
        if (str_starts_with($player, 'p')) $call = CM_FIDO_Terminal_Callers::packetSender((int)substr($player,1))['callsign'] ?? '';
        if (!preg_match('/\A[A-Z0-9\/-]{1,16}\z/D', $call)) {
            $call = '';
        }
        return ['key' => $player, 'label' => $player === 'cpu' ? 'Computer' : $call,
            'ships' => self::board(), 'hits' => []];
    }

    public static function create(string $player, int $seats, string $request, int $now): int
    {
        global $wpdb;
        $key = hash('sha256', $player . ':' . $request);
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, state FROM %i WHERE request_key=%s', $table, $key), ARRAY_A);
        if (!$row) {
            $players = [self::member($player)];
            if ($seats === 1) {
                $players[] = self::member('cpu');
            }
            $state = ['seats' => $seats, 'phase' => $seats === 1 ? 'active' : 'lobby', 'round' => gmdate('Ymd', $now),
                'resolved' => false, 'winner' => null, 'players' => $players, 'shots' => []];
            // The same request key is safe to submit from a different connection or after losing an RF reply.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
            $wpdb->query($wpdb->prepare('INSERT INTO %i (request_key, phase, members, state) VALUES (%s,%s,%s,%s)
                ON DUPLICATE KEY UPDATE id=id', $table, $key, $state['phase'], self::members($state), wp_json_encode($state)));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
            $row = $wpdb->get_row($wpdb->prepare('SELECT id, state FROM %i WHERE request_key=%s', $table, $key), ARRAY_A);
        }
        if (!$row) {
            throw new RuntimeException('Could not save game. Try again.');
        }
        if ((json_decode($row['state'], true)['seats'] ?? null) !== $seats) {
            throw new DomainException('Use a new request ID for a different game.');
        }
        return (int) $row['id'];
    }

    private static function members(array $state): string
    {
        return '|' . implode('|', array_column($state['players'], 'key')) . '|';
    }

    public static function listing(string $player, bool $lobbies = false, int $before = 0, int $limit = 12): array
    {
        global $wpdb;
        $table = self::table();
        $before = $before > 0 ? $before : PHP_INT_MAX;
        $rows = $lobbies
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
            ? $wpdb->get_results($wpdb->prepare("SELECT id, state FROM %i WHERE phase='lobby' AND id<%d ORDER BY id DESC LIMIT %d", $table, $before, $limit), ARRAY_A)
            : $wpdb->get_results($wpdb->prepare('SELECT id, state FROM %i WHERE members LIKE %s AND id<%d ORDER BY id DESC LIMIT %d',
                $table, '%'. $wpdb->esc_like('|' . $player . '|') . '%', $before, $limit), ARRAY_A);
        return array_map(static function (array $row): array {
            $state = json_decode($row['state'], true, 16, JSON_THROW_ON_ERROR);
            return ['id' => (int) $row['id'], 'phase' => $state['phase'], 'seats' => $state['seats'], 'joined' => count($state['players'])];
        }, $rows ?? []);
    }

    public static function access(int $id, string $player, int $now, string $operation = '', array $shot = []): array
    {
        global $wpdb;
        $table = self::table();
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
            $row = $wpdb->get_row($wpdb->prepare('SELECT revision, state FROM %i WHERE id=%d', $table, $id), ARRAY_A);
            if (!$row) {
                throw new DomainException('Game unavailable.');
            }
            $state = json_decode($row['state'], true, 16, JSON_THROW_ON_ERROR);
            $original = $state;
            $seat = array_search($player, array_column($state['players'], 'key'), true);
            $ack = null;
            if ($seat === false) {
                if ($operation !== 'join' || $state['phase'] !== 'lobby' || count($state['players']) >= $state['seats']) {
                    throw new DomainException('Game unavailable.');
                }
                $seat = count($state['players']);
                $state['players'][] = self::member($player);
                if (count($state['players']) === $state['seats']) {
                    $state['phase'] = 'active';
                    $state['round'] = gmdate('Ymd', $now);
                }
            }
            self::advance($state, gmdate('Ymd', $now));
            if ($operation === 'fire') {
                $ack = self::fire($state, $seat, $shot);
            }
            if ($state !== $original) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and update live game revisions and preferences across sessions.
                $saved = $wpdb->query($wpdb->prepare('UPDATE %i SET phase=%s, members=%s, state=%s, revision=revision+1
                    WHERE id=%d AND revision=%d', $table, $state['phase'], self::members($state), wp_json_encode($state), $id, $row['revision']));
                if ($saved === false) {
                    throw new RuntimeException('Could not save game. Try again.');
                }
                if ($saved !== 1) {
                    continue;
                }
            }
            return self::view($id, $state, $seat, $ack);
        }
        throw new RuntimeException('Game is busy. Retry the same command.');
    }

    private static function alive(array $player): bool
    {
        return count($player['hits']) < 7;
    }

    private static function shotsToday(array $state, int $seat): int
    {
        return count(array_filter($state['shots'], static fn(array $shot): bool => $shot['from'] === $seat
            && $shot['round'] === $state['round']));
    }

    private static function advance(array &$state, string $day): void
    {
        if ($state['phase'] === 'active' && $state['round'] < $day) {
            self::resolve($state);
            if ($state['phase'] === 'active') {
                $state['round'] = $day;
                $state['resolved'] = false;
            }
        }
    }

    private static function fire(array &$state, int $seat, array $shot): int
    {
        [$round, $target, $cell] = $shot;
        if ($target === null && count($state['players']) === 2) {
            $target = 1 - $seat;
        }
        // Consult previous moves first, including after resolution or the UTC day changes.
        foreach ($state['shots'] as $index => $previous) {
            if ($previous['from'] === $seat && $previous['round'] === $round
                && $previous['target'] === $target && $previous['cell'] === $cell) {
                return $index;
            }
        }
        if ($state['phase'] !== 'active' || !self::alive($state['players'][$seat])) {
            throw new DomainException('Your fleet cannot fire.');
        }
        if ($round !== $state['round']) {
            throw new DomainException('Round changed. Check status.');
        }
        if ($state['resolved'] || self::shotsToday($state, $seat) >= 2) {
            throw new DomainException('Daily turns used. Next round at 00:00 UTC.');
        }
        if ($target === null || $target === $seat || !isset($state['players'][$target]) || !self::alive($state['players'][$target])) {
            throw new DomainException('Choose an active opponent by player number.');
        }
        if (!in_array($cell, self::availableCells($state, $seat, $target), true)) {
            throw new DomainException('Already fired at that square.');
        }
        $index = count($state['shots']);
        $state['shots'][] = ['round' => $round, 'from' => $seat, 'target' => $target, 'cell' => $cell, 'result' => null];
        if ($state['seats'] === 1 && self::shotsToday($state, 1) === 0) {
            $cells = self::availableCells($state, 1, 0);
            shuffle($cells);
            foreach (array_slice($cells, 0, 2) as $cpuCell) {
                $state['shots'][] = ['round' => $round, 'from' => 1, 'target' => 0, 'cell' => $cpuCell, 'result' => null];
            }
        }
        foreach ($state['players'] as $other => $member) {
            if (self::alive($member) && self::shotsToday($state, $other) < 2) {
                foreach ($state['players'] as $opponent => $defender) {
                    if ($other !== $opponent && self::alive($defender) && self::availableCells($state, $other, $opponent) !== []) {
                        return $index;
                    }
                }
            }
        }
        self::resolve($state);
        return $index;
    }

    private static function availableCells(array $state, int $from, int $target): array
    {
        $used = $state['players'][$target]['hits'];
        foreach ($state['shots'] as $shot) {
            if ($shot['from'] === $from && $shot['target'] === $target) {
                $used[] = $shot['cell'];
            }
        }
        return array_values(array_diff(range(0, 24), $used));
    }

    private static function resolve(array &$state): void
    {
        if ($state['resolved']) {
            return;
        }
        // Evaluate simultaneous hits against the same fleets, even when two shots hit one square.
        foreach ($state['shots'] as &$shot) {
            if ($shot['result'] !== null) {
                continue;
            }
            $target = &$state['players'][$shot['target']];
            $hit = in_array($shot['cell'], array_merge(...$target['ships']), true);
            $shot['result'] = $hit ? 'HIT' : 'MISS';
            if ($hit && !in_array($shot['cell'], $target['hits'], true)) {
                $target['hits'][] = $shot['cell'];
            }
            unset($target);
        }
        unset($shot);
        $state['resolved'] = true;
        $alive = array_keys(array_filter($state['players'], [self::class, 'alive']));
        if (count($alive) <= 1) {
            $state['phase'] = 'finished';
            $state['winner'] = $alive[0] ?? null;
        }
    }

    private static function view(int $id, array $state, int $seat, ?int $ack): array
    {
        $boards = [];
        foreach ($state['players'] as $index => $player) {
            $boards[$index] = ['label' => $player['label'], 'alive' => self::alive($player), 'cells' => array_fill(0, 25, '.')];
            if ($index === $seat) {
                foreach (array_merge(...$player['ships']) as $cell) {
                    $boards[$index]['cells'][$cell] = 'S';
                }
            }
            foreach ($player['hits'] as $cell) {
                $boards[$index]['cells'][$cell] = 'X';
            }
        }
        $latest = [];
        $lastRound = '';
        foreach ($state['shots'] as $shot) {
            if ($shot['from'] === $seat) {
                if ($shot['result'] === 'MISS') {
                    $boards[$shot['target']]['cells'][$shot['cell']] = 'O';
                } elseif ($shot['result'] === null) {
                    $boards[$shot['target']]['cells'][$shot['cell']] = '?';
                }
                if ($shot['result'] !== null) {
                    if ($lastRound !== $shot['round']) {
                        $latest = [];
                        $lastRound = $shot['round'];
                    }
                    $latest[] = $shot;
                }
            }
        }
        return ['id' => $id, 'seat' => $seat, 'seats' => $state['seats'], 'phase' => $state['phase'],
            'round' => $state['round'], 'winner' => $state['winner'], 'boards' => $boards, 'latest' => $latest,
            'left' => $state['phase'] === 'active' && !$state['resolved'] && $boards[$seat]['alive'] ? 2 - self::shotsToday($state, $seat) : 0,
            'ack' => $ack === null ? null : $state['shots'][$ack]];
    }

    public static function coordinate(int $cell): string
    {
        return self::COLUMNS[$cell % 5] . (intdiv($cell, 5) + 1);
    }
}
