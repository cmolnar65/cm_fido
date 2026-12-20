<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

final class CM_FIDO_Tic_Tac_Toe_Matches
{
    private const IDLE_SECONDS = 20;
    private const HEARTBEAT_SECONDS = 5;
    private string $stateFile;
    private string $lockFile;

    public function __construct(string $directory)
    {
        $this->stateFile = $directory . '/tic-tac-toe.json';
        $this->lockFile = $directory . '/tic-tac-toe.lock';
    }

    public function update(string $player, string $action = '', ?int $square = null): ?array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the native lock and same-directory atomic state replacement for concurrent CLI callers.
        $lock = @fopen($this->lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the match queue.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock the match queue.');
            }
            $state = $this->read();
            $previous = $state;
            $now = time();
            $this->expire($state, $now);
            $result = null;
            $found = false;
            foreach ($state['games'] as &$game) {
                $mark = array_search($player, $game['players'], true);
                if ($mark !== false) {
                    $result = $this->play($game, $mark, $now, $action, $square);
                    $found = true;
                    break;
                }
            }
            unset($game);

            if (!$found && $action === 'join') {
                $opponent = array_key_first($state['waiting']);
                if ($opponent === null) {
                    $state['waiting'][$player] = $now;
                } else {
                    unset($state['waiting'][$opponent]);
                    $game = [
                        'players' => ['X' => $opponent, 'O' => $player],
                        'seen' => ['X' => $now, 'O' => $now],
                        'board' => array_fill(0, 9, ''),
                        'turn' => 'X',
                        'result' => null,
                    ];
                    $state['games'][] = $game;
                    $result = $game + ['mark' => 'O'];
                }
            } elseif (!$found && isset($state['waiting'][$player])) {
                if ($action === 'leave') {
                    unset($state['waiting'][$player]);
                } elseif ($now - $state['waiting'][$player] >= self::HEARTBEAT_SECONDS) {
                    $state['waiting'][$player] = $now;
                }
            }
            if ($state !== $previous) {
                $this->write($state);
            }
            return $result;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the native lock and same-directory atomic state replacement for concurrent CLI callers.
            fclose($lock);
        }
    }

    private function play(array &$game, string $mark, int $now, string $action, ?int $square): array
    {
        if ($now - $game['seen'][$mark] >= self::HEARTBEAT_SECONDS || $action !== '') {
            $game['seen'][$mark] = $now;
        }
        $notice = '';
        if ($game['result'] === null) {
            if ($action === 'leave') {
                $game['result'] = 'left-' . $mark;
            } elseif ($action === 'move') {
                if ($game['turn'] !== $mark) {
                    $notice = 'Wait for the other caller to move.';
                } elseif ($square === null || ($game['board'][$square] ?? null) !== '') {
                    $notice = 'That square is already taken. Pick an empty square.';
                } else {
                    $game['board'][$square] = $mark;
                    $game['result'] = cm_fido_tic_tac_toe_board_result($game['board']);
                    $game['turn'] = $mark === 'X' ? 'O' : 'X';
                }
            }
        }

        return $game + ['mark' => $mark, 'notice' => $notice];
    }

    private function expire(array &$state, int $now): void
    {
        $cutoff = $now - self::IDLE_SECONDS;
        $state['waiting'] = array_filter($state['waiting'], static fn(int $seen): bool => $seen > $cutoff);
        foreach ($state['games'] as $index => &$game) {
            $x = $game['seen']['X'] > $cutoff;
            $o = $game['seen']['O'] > $cutoff;
            if (!$x && !$o) {
                unset($state['games'][$index]);
            } elseif ((!$x || !$o) && $game['result'] === null) {
                $game['result'] = $x ? 'left-O' : 'left-X';
            }
        }
        unset($game);
    }

    private function read(): array
    {
        if (!is_file($this->stateFile)) {
            return ['waiting' => [], 'games' => []];
        }
        $data = @file_get_contents($this->stateFile);
        $state = is_string($data) ? json_decode($data, true) : null;
        if (!is_array($state['waiting'] ?? null) || !is_array($state['games'] ?? null)) {
            throw new RuntimeException('Could not read the match queue.');
        }
        return $state;
    }

    private function write(array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $temp = tempnam(dirname($this->stateFile), '.match-');
        if ($temp === false) {
            throw new RuntimeException('Could not prepare the match queue.');
        }
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Use the native lock and same-directory atomic state replacement for concurrent CLI callers.
            if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $this->stateFile)) {
                throw new RuntimeException('Could not save the match queue.');
            }
        } finally {
            if (is_file($temp)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the native lock and same-directory atomic state replacement for concurrent CLI callers.
                @unlink($temp);
            }
        }
    }
}
