<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Fleet commands for interactive callers and the compact, namespaced JS8 service. */
final class CM_FIDO_Fleet_Commands
{
    /** Match only complete directed MSG traffic for the game service. */
    public static function radioRequest(array $message, string $station): ?array
    {
        $event = CM_FIDO_JS8_Mail::event($message, $station);
        if (!$event || ($event['command'] ?? '') !== 'MSG'
            || !preg_match('/\AGAME ([A-Z][A-Z0-9]{0,11})(?: (.*))?\z/D', $event['body'], $parts)) {
            return null;
        }
        return ['call' => $event['from'], 'game' => $parts[1], 'input' => $parts[2] ?? 'HELP'];
    }

    public static function radioReply(array $request, int $now): string
    {
        $player = CM_FIDO_Fleet::radioPlayer($request['call']);
        if ($player === null) {
            return '';
        }
        // Add other titles at this dispatch point without changing the MSG frame or TX scheduler.
        $response = match ($request['game']) {
            'FLEET' => self::run($player, $request['input'], $now, true)['text'],
            default => 'UNKNOWN GAME',
        };
        $body = 'GAME-RESULT ' . $request['game'] . ' ' . strtoupper($response);
        return CM_FIDO_JS8_Mail::fitsRadio($body) ? $request['call'] . ' MSG ' . $body : '';
    }

    public static function run(string $player, string $input, int $now, bool $radio = false, bool $ansi = false): array
    {
        try {
            return self::execute($player, strtoupper(trim($input)), $now, $radio, $ansi);
        } catch (DomainException $error) {
            return ['text' => $error->getMessage(), 'id' => 0];
        } catch (Throwable $error) {
            return ['text' => 'Game unavailable. Retry the same command.', 'id' => 0];
        }
    }

    private static function execute(string $player, string $input, int $now, bool $radio, bool $ansi): array
    {
        if (strlen($input) > 96) {
            throw new DomainException('Command is too long.');
        }
        if ($radio && ($input === '' || $input === 'HELP')) {
            return ['text' => 'NEW SOLO OR NEW 2-4 WITH REQUEST ID. OPEN, MINE, JOIN ID, STATUS ID, BOARD ID P2, FIRE ID RYYYYMMDD B4 OR P2 B4.', 'id' => 0];
        }
        if (!$radio && in_array($input, ['', '?', 'HELP', 'HELP PLAY', 'HELP JS8'], true)) {
            return ['text' => self::help($input), 'id' => 0];
        }
        if (preg_match('/\ANEW (SOLO|[234])(?: ([A-Z0-9]{1,16}))?\z/D', $input, $parts)) {
            if ($radio && !isset($parts[2])) {
                throw new DomainException('Add a unique request ID, e.g. NEW SOLO A17.');
            }
            $id = CM_FIDO_Fleet::create($player, $parts[1] === 'SOLO' ? 1 : (int) $parts[1],
                $parts[2] ?? strtoupper(bin2hex(random_bytes(8))), $now);
            return self::display(CM_FIDO_Fleet::access($id, $player, $now), $radio, $ansi);
        }
        if (preg_match('/\A(MINE|OPEN)(?: ([1-9][0-9]{0,9}))?\z/D', $input, $parts)) {
            $limit = $radio ? 4 : 12;
            $rows = CM_FIDO_Fleet::listing($player, $parts[1] === 'OPEN', (int) ($parts[2] ?? 0), $limit);
            $items = array_map(static fn(array $game): string => $game['id'] . ' ' . strtoupper($game['phase'])
                . ($game['phase'] === 'lobby' ? ' ' . $game['joined'] . '/' . $game['seats'] : ''), $rows);
            if (count($rows) === $limit) {
                $items[] = 'MORE ' . $parts[1] . ' ' . end($rows)['id'];
            }
            return ['text' => $items === [] ? 'No games.' : implode($radio ? ' / ' : "\n", $items), 'id' => 0];
        }
        if (!$radio && in_array($input, ['RF ON', 'RF OFF'], true)) {
            return ['text' => CM_FIDO_Fleet::setRadioPreference($player, $input === 'RF ON'), 'id' => 0];
        }
        if (preg_match('/\A(JOIN|STATUS) ([1-9][0-9]{0,9})\z/D', $input, $parts)) {
            return self::display(CM_FIDO_Fleet::access((int) $parts[2], $player, $now, strtolower($parts[1])), $radio, $ansi);
        }
        if ($radio && preg_match('/\ABOARD ([1-9][0-9]{0,9}) P([1-4])\z/D', $input, $parts)) {
            $view = CM_FIDO_Fleet::access((int) $parts[1], $player, $now);
            $board = $view['boards'][(int) $parts[2] - 1]['cells'] ?? null;
            if ($board === null || $view['phase'] === 'lobby') {
                throw new DomainException('Board unavailable.');
            }
            $rows = array_map(static fn(array $row): string => str_replace('S', '.', implode('', $row)), array_chunk($board, 5));
            return ['text' => 'G' . $view['id'] . ' P' . $parts[2] . ' ABCDE ' . implode('/', $rows), 'id' => $view['id']];
        }
        if (preg_match('/\AFIRE ([1-9][0-9]{0,9}) R([0-9]{8}) (?:P([1-4]) )?([A-E])([1-5])\z/D', $input, $parts)) {
            $cell = (ord($parts[4]) - ord('A')) + ((int) $parts[5] - 1) * 5;
            $shot = [$parts[2], $parts[3] === '' ? null : (int) $parts[3] - 1, $cell];
            return self::display(CM_FIDO_Fleet::access((int) $parts[1], $player, $now, 'fire', $shot), $radio, $ansi);
        }
        throw new DomainException($radio ? 'Unknown command. Use HELP.' : 'Unknown command. Use GAME HELP.');
    }

    private static function help(string $input): string
    {
        return match ($input) {
            'HELP PLAY' => <<<'HELP'
Signal Fleet - How to play
Each 5x5 board hides three ships of length 3, 2 and 2.
Hit all seven ship squares to knock out a fleet. Last fleet wins.
If all remaining fleets sink together, the game is a draw.

GAME STATUS 42 shows your boards. Example G42 R20261230 P1 2 LEFT
You are P1 in game 42 with two shots left. Copy the displayed round.
GAME FIRE 42 R20261230 B4     Aim at column B, row 4.
GAME FIRE 42 R20261230 P3 B4  Pick a target in a 3 or 4 player game.
Use your own game number, round and an active opponent's seat.
. unknown   S your ship   ? queued   X hit   O miss

You get two shots per game per UTC day across all interfaces.
Shots resolve together when all active players finish or at 00:00 UTC.
Unused shots expire. Check GAME STATUS 42 for results and the new round.
Retrying the same round, target and square costs no extra shot.
GAME HELP for commands. GAME HELP JS8 for radio play.
HELP,
            'HELP JS8' => <<<'HELP'
Signal Fleet - JS8 play
Use an approved linked callsign on a BBS with JS8 games enabled.
GAME RF ON opts in. GAME RF OFF revokes access. Use these at the BBS.
Radio traffic is public and callsigns can be impersonated.

Directed JS8 examples (replace KO4YAW with the BBS callsign)
KO4YAW MSG GAME FLEET NEW SOLO A17
KO4YAW MSG GAME FLEET STATUS 42
KO4YAW MSG GAME FLEET BOARD 42 P2
KO4YAW MSG GAME FLEET FIRE 42 R20261230 P2 B4
Use a fresh request ID like A17 per new game. Reuse it on retries.
Use the game number and round from the GAME-RESULT FLEET reply.
BOARD returns rows 1-5 separated by / and hides unhit ships.
Retry the exact shot if a reply is lost. Check GAME MINE on the BBS.
HELP,
            default => <<<'HELP'
Signal Fleet - Sink the other fleets before they sink yours.
GAME NEW SOLO   Play the computer. Ships are placed for you.
GAME NEW 2      Start a duel. Use GAME NEW 3 or GAME NEW 4 for groups.
GAME OPEN       Find games. Play starts when all seats fill.
GAME JOIN 42    Take a seat in game 42.
GAME MINE       List your games. Add a game number for older entries.
GAME STATUS 42  See boards, your seat, the round and shots left.
GAME FIRE 42 R20261230 B4     Fire at column B, row 4.
GAME FIRE 42 R20261230 P3 B4  Include the target seat for 3-4 players.
Replace 42 and R20261230 with your game number and current round.
Two shots per game per UTC day, shared with web and JS8.
GAME HELP PLAY  Rules, board symbols, results and retries.
GAME HELP JS8   Radio examples and GAME RF ON or GAME RF OFF.
GAME HELP       Show these commands again.
HELP,
        };
    }

    public static function summary(array $view): string
    {
        $prefix = 'G' . $view['id'];
        if ($view['phase'] === 'lobby') {
            return $prefix . ' LOBBY ' . count($view['boards']) . '/' . $view['seats'] . ' JOIN ' . $view['id'];
        }
        if ($view['phase'] === 'finished') {
            return $prefix . ($view['winner'] === null ? ' DRAW' : ' P' . ($view['winner'] + 1) . ' WINS');
        }
        return $prefix . ' R' . $view['round'] . ' P' . ($view['seat'] + 1) . ' ' . $view['left'] . ' LEFT';
    }

    private static function display(array $view, bool $radio, bool $ansi): array
    {
        $lines = [self::summary($view)];
        if ($view['ack'] !== null) {
            $shot = $view['ack'];
            $lines[] = 'R' . $shot['round'] . ' P' . ($shot['target'] + 1) . ' '
                . CM_FIDO_Fleet::coordinate($shot['cell']) . ' ' . ($shot['result'] ?? 'ACCEPTED');
        }
        if ($view['latest'] !== [] && ($view['ack']['result'] ?? null) === null) {
            $latest = $view['latest'];
            $lines[] = 'R' . $latest[0]['round'] . ' ' . implode(' ', array_map(static fn(array $shot): string =>
                'P' . ($shot['target'] + 1) . ' ' . CM_FIDO_Fleet::coordinate($shot['cell']) . ' ' . $shot['result'], $latest));
        }
        if ($radio && $view['phase'] === 'active' && $view['seats'] > 2 && $view['ack'] === null) {
            $active = [];
            foreach ($view['boards'] as $seat => $board) {
                if ($seat !== $view['seat'] && $board['alive']) {
                    $active[] = 'P' . ($seat + 1);
                }
            }
            $lines[] = 'TARGETS ' . implode(' ', $active);
        }
        if (!$radio && $view['phase'] !== 'lobby') {
            foreach ($view['boards'] as $index => $board) {
                $lines[] = 'P' . ($index + 1) . ' ' . ($index === $view['seat'] ? 'Your fleet' : ($board['label'] ?: 'Opponent'))
                    . ($board['alive'] ? '' : ' (out)');
                $lines[] = '  A B C D E';
                foreach (array_chunk($board['cells'], 5) as $row => $cells) {
                    $lines[] = ($row + 1) . ' ' . implode(' ', array_map(static function (string $cell) use ($ansi): string {
                        $color = ['X' => 31, 'O' => 36, 'S' => 32, '?' => 33][$cell] ?? 0;
                        return $ansi && $color ? "\x1b[{$color}m{$cell}\x1b[0m" : $cell;
                    }, $cells));
                }
            }
            $lines[] = 'S ship, X hit, O miss, ? queued';
        }
        if (!$radio) {
            $lines[] = 'GAME HELP for commands or GAME HELP PLAY for rules.';
        }
        return ['text' => implode($radio ? ' / ' : "\n", $lines), 'id' => $view['id']];
    }
}
