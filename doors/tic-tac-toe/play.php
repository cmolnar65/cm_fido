#!/usr/bin/php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/matches.php';

function cm_fido_tic_tac_toe_board_result(array $board): ?string
{
    foreach ([[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]] as [$a, $b, $c]) {
        if ($board[$a] !== '' && $board[$a] === $board[$b] && $board[$a] === $board[$c]) {
            return $board[$a];
        }
    }
    return in_array('', $board, true) ? null : 'draw';
}

function cm_fido_tic_tac_toe_computer_move(array $board): int
{
    $empty = array_keys($board, '', true);
    // Take a win, block a win, then prefer the center, corners, and sides.
    foreach (['O', 'X'] as $mark) {
        foreach ($empty as $square) {
            $trial = $board;
            $trial[$square] = $mark;
            if (cm_fido_tic_tac_toe_board_result($trial) === $mark) {
                return $square;
            }
        }
    }
    foreach ([4, 0, 2, 6, 8, 1, 3, 5, 7] as $square) {
        if ($board[$square] === '') {
            return $square;
        }
    }
    throw new LogicException('The board is full.');
}

final class CM_FIDO_Tic_Tac_Toe_Terminal
{
    private bool $ansi;
    private string $input = '';
    private int $escape = 0;

    public function __construct(bool $ansi)
    {
        $this->ansi = $ansi;
    }

    public function frame(?array $board = null): void
    {
        if ($this->ansi) {
            echo "\x1b[0m\x1b[2J\x1b[H";
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
        echo "\n  ", $this->color('Anything Goes BBS', '1;36'), "\n  ", $this->color('Tic-Tac-Toe', '1;33'), "\n\n";
        if ($board === null) {
            return;
        }
        $line = $this->ansi ? '───┼───┼───' : '---+---+---';
        $vertical = $this->ansi ? '│' : '|';
        foreach (array_chunk($board, 3) as $row => $marks) {
            if ($row > 0) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
                echo '   ', $line, "\n";
            }
            $cells = [];
            foreach ($marks as $column => $mark) {
                $cells[] = ' ' . ($mark === '' ? (string) ($row * 3 + $column + 1)
                    : $this->color($mark, $mark === 'X' ? '1;36' : '1;35')) . ' ';
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
            echo '   ', implode($vertical, $cells), "\n";
        }
        echo "\n";
    }

    private function color(string $text, string $code): string
    {
        return $this->ansi ? "\x1b[" . $code . 'm' . $text . "\x1b[0m" : $text;
    }

    /** Returns an empty string on timeout and null at EOF. */
    public function key(?int $seconds = null): ?string
    {
        while (true) {
            if ($this->input === '') {
                $read = [STDIN];
                $write = $except = null;
                $ready = stream_select($read, $write, $except, $seconds);
                if ($ready === false) {
                    return null;
                }
                if ($ready === 0) {
                    return '';
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The standalone CLI door uses native terminal input and checks its local match directory.
                $data = fread(STDIN, 4096);
                if ($data === false || $data === '') {
                    return null;
                }
                $this->input = $data;
            }
            $byte = $this->input[0];
            $this->input = substr($this->input, 1);
            if ($byte === "\x1b") {
                $this->escape = 1;
            } elseif ($this->escape === 1) {
                $this->escape = ($byte === '[' || $byte === 'O') ? 2 : 0;
            } elseif ($this->escape === 2) {
                if (ord($byte) >= 0x40) {
                    $this->escape = 0;
                }
            } elseif (preg_match('/^[a-z1-9]$/iD', $byte)) {
                return strtoupper($byte);
            }
        }
    }

    public function echoKey(string $key): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
        echo $key, "\n";
    }
}

function cm_fido_tic_tac_toe_result_message(string $result, string $mark): string
{
    if ($result === 'draw') {
        return 'Draw.';
    }
    if (str_starts_with($result, 'left-')) {
        return $result === 'left-' . $mark ? 'Your match session timed out.' : 'The other caller left the game.';
    }
    return $result === $mark ? 'You win!' : 'You lose.';
}

/** Returns false when the caller leaves the door. */
function cm_fido_tic_tac_toe_play_computer(CM_FIDO_Tic_Tac_Toe_Terminal $terminal): bool
{
    do {
        $board = array_fill(0, 9, '');
        $notice = '';
        while (($result = cm_fido_tic_tac_toe_board_result($board)) === null) {
            $terminal->frame($board);
            echo "  You are X. The computer is O.\n";
            if ($notice !== '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
                echo '  ', $notice, "\n";
            }
            echo "  Move 1-9, M for menu, Q to quit: ";
            $key = $terminal->key();
            if ($key === null || $key === 'Q') {
                return false;
            }
            if ($key === 'M') {
                return true;
            }
            $terminal->echoKey($key);
            $square = (int) $key - 1;
            if (($board[$square] ?? null) !== '') {
                $notice = 'Pick a numbered, unoccupied square.';
                continue;
            }
            $board[$square] = 'X';
            if (cm_fido_tic_tac_toe_board_result($board) === null) {
                $board[cm_fido_tic_tac_toe_computer_move($board)] = 'O';
            }
            $notice = '';
        }
        $terminal->frame($board);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
        echo '  ', cm_fido_tic_tac_toe_result_message($result, 'X'), "\n  Play again? Y/N: ";
        do {
            $key = $terminal->key();
        } while ($key !== null && !in_array($key, ['Y', 'N', 'Q', 'M'], true));
        if ($key === null || $key === 'Q') {
            return false;
        }
        $terminal->echoKey($key);
    } while ($key === 'Y');
    return true;
}

/** Polls the shared queue while still allowing the caller to cancel. */
function cm_fido_tic_tac_toe_play_caller(CM_FIDO_Tic_Tac_Toe_Terminal $terminal, CM_FIDO_Tic_Tac_Toe_Matches $matches): bool
{
    $player = bin2hex(random_bytes(16));
    $shown = null;
    $game = $matches->update($player, 'join');
    $terminal->frame();
    if ($game === null) {
        echo "  Waiting for another caller. M for menu, Q to quit.\n";
    }
    try {
        while (true) {
            if ($game !== null) {
                $view = [$game['board'], $game['mark'], $game['turn'], $game['result'], $game['notice'] ?? ''];
                if ($view !== $shown) {
                    $terminal->frame($game['board']);
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
                    echo '  You are ', $game['mark'], ".\n";
                    if ($game['result'] !== null) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
                        echo '  ', cm_fido_tic_tac_toe_result_message($game['result'], $game['mark']), "\n  M for menu, Q to quit: ";
                    } else {
                        echo ($game['turn'] === $game['mark'] ? '  Your move (1-9).' : '  Waiting for the other caller.'),
                            " M for menu, Q to quit.\n";
                    }
                    if (!empty($game['notice'])) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI game output uses terminal text and ANSI sequences.
                        echo '  ', $game['notice'], "\n";
                    }
                    $shown = $view;
                }
            }

            $key = $terminal->key(1);
            if ($key === null || $key === 'Q' || $key === 'M') {
                return $key === 'M';
            }
            if ($game !== null && $game['result'] === null && ctype_digit($key)) {
                $terminal->echoKey($key);
                $game = $matches->update($player, 'move', (int) $key - 1);
            } else {
                $game = $matches->update($player);
            }
        }
    } finally {
        $matches->update($player, 'leave');
    }
}

$cm_fido_mode = $argv[1] ?? 'text';
if (!in_array($cm_fido_mode, ['ansi', 'text'], true) || $argc > 3) {
    fprintf(STDERR, "Usage: play.php [ansi|text] [match-state-directory]\n");
    exit(2);
}

$cm_fido_terminal = new CM_FIDO_Tic_Tac_Toe_Terminal($cm_fido_mode === 'ansi');
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The standalone CLI door uses native terminal input and checks its local match directory.
$cm_fido_matches = isset($argv[2]) && is_dir($argv[2]) && is_writable($argv[2]) ? new CM_FIDO_Tic_Tac_Toe_Matches($argv[2]) : null;
while (true) {
    $cm_fido_terminal->frame();
    echo "  1  Play the computer\n";
    if ($cm_fido_matches !== null) {
        echo "  2  Play another caller\n";
    }
    echo "  Q  Quit\n\n  Your choice: ";
    $cm_fido_key = $cm_fido_terminal->key();
    if ($cm_fido_key === null || $cm_fido_key === 'Q') {
        break;
    }
    if ($cm_fido_key === '1') {
        $cm_fido_terminal->echoKey($cm_fido_key);
        if (!cm_fido_tic_tac_toe_play_computer($cm_fido_terminal)) {
            break;
        }
    } elseif ($cm_fido_key === '2' && $cm_fido_matches !== null) {
        $cm_fido_terminal->echoKey($cm_fido_key);
        try {
            if (!cm_fido_tic_tac_toe_play_caller($cm_fido_terminal, $cm_fido_matches)) {
                break;
            }
        } catch (RuntimeException $cm_fido_error) {
            echo "  Online matches are unavailable. Press M for menu or Q to quit.\n";
            do {
                $cm_fido_key = $cm_fido_terminal->key();
            } while ($cm_fido_key !== null && $cm_fido_key !== 'M' && $cm_fido_key !== 'Q');
            if ($cm_fido_key !== 'M') {
                break;
            }
        }
    }
}
echo "\n  Thanks for playing!\n";
