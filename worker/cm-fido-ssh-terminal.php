<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((string) getenv('SSH_ORIGINAL_COMMAND') !== '') {
    fprintf(STDERR, '%s', "Open an interactive SSH session to use the packet terminal.\n");
    exit(1);
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$socket = @stream_socket_client('unix:///run/cm-fido-terminal/terminal.sock', $errno, $error, 3);
if ($socket === false) {
    fprintf(STDERR, '%s', "The Port 2 terminal worker is unavailable.\n");
    exit(1);
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
foreach ([STDIN, STDOUT, $socket] as $stream) {
    stream_set_blocking($stream, false);
}
// Only the dedicated sshd's root-managed key options supply this mapping.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$identity = (string) getenv('CM_FIDO_PACKET_USER_ID');
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$identity = preg_match('/^(?:packet:)?[1-9][0-9]{0,17}$/D', $identity) ? $identity : '0';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$ttyMode = function_exists('shell_exec') && stream_isatty(STDIN) ? shell_exec('stty -g') : null;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$readSize = static function (): array {
    $size = trim((string) shell_exec('stty size'));
    return preg_match('/^([0-9]{1,5}) ([0-9]{1,5})$/D', $size, $match)
        ? [(int) $match[1], (int) $match[2]] : [0, 0];
};
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$size = [0, 0];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$resize = false;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$resizeSignals = false;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$watchSize = is_string($ttyMode) && trim($ttyMode) !== '';
if ($watchSize) {
    register_shutdown_function(static function () use ($ttyMode): void {
        shell_exec('stty ' . escapeshellarg(trim($ttyMode)));
    });
    // Deliver keys as bytes, not signals to this forced-command bridge.
    // The terminal worker filters dangerous control bytes during door play.
    if (shell_exec('stty -icanon -echo -isig -iexten -ixon -ixoff min 1 time 0 && printf ok') !== 'ok') {
        fprintf(STDERR, '%s', "Could not prepare the interactive terminal.\n");
        exit(1);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $size = $readSize();
    if (function_exists('pcntl_signal') && defined('SIGWINCH')) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $resizeSignals = true;
        pcntl_async_signals(true);
        pcntl_signal(SIGWINCH, static function () use (&$resize): void { $resize = true; });
    }
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$plainTerminal = in_array(strtolower((string) getenv('TERM')), ['dumb', 'unknown'], true);
$toWorker = sprintf("%s %d %d%s\n", $identity, $size[1], $size[0], $plainTerminal ? ' ASCII' : '');
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$toTerminal = '';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$terminalOpen = true;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$workerOpen = true;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$workerInputOpen = true;

while ($workerOpen || $toTerminal !== '') {
    if (!$terminalOpen && $toWorker === '' && $workerInputOpen && $workerOpen) {
        stream_socket_shutdown($socket, STREAM_SHUT_WR);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $workerInputOpen = false;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $read = [];
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $write = [];
    if ($terminalOpen && $workerOpen && strlen($toWorker) < 8192) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $read[] = STDIN;
    }
    if ($workerOpen && strlen($toTerminal) < 8192) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $read[] = $socket;
    }
    if ($workerOpen && $toWorker !== '') {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $write[] = $socket;
    }
    if ($toTerminal !== '') {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $write[] = STDOUT;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $except = null;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $selected = @stream_select($read, $write, $except, $watchSize ? 2 : null);
    if ($watchSize && ($resize || (!$resizeSignals && $selected === 0))) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $resize = false;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $current = $readSize();
        if ($current !== $size) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $size = $current;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $toWorker .= sprintf("\x1b[8;%d;%dt", $size[0], $size[1]);
        }
        if ($selected === false) {
            continue;
        }
    }
    if ($selected === false) {
        break;
    }

    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($read as $input) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The SSH bridge uses native terminal and Unix socket streams. This variable belongs to the standalone CLI entry point.
        $bytes = @fread($input, 4096);
        if ($bytes === false || ($bytes === '' && feof($input))) {
            if ($input === STDIN) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $terminalOpen = false;
            } else {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $workerOpen = false;
            }
        } elseif ($bytes !== '') {
            if ($input === STDIN) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $toWorker .= $bytes;
            } else {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $toTerminal .= $bytes;
            }
        }
    }

    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($write as $output) {
        if ($output === STDOUT) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The SSH bridge uses native terminal and Unix socket streams. This variable belongs to the standalone CLI entry point.
            $written = @fwrite(STDOUT, $toTerminal);
            if ($written === false) {
                break 2;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $toTerminal = substr($toTerminal, $written);
        } elseif ($workerOpen) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The SSH bridge uses native terminal and Unix socket streams. This variable belongs to the standalone CLI entry point.
            $written = @fwrite($socket, $toWorker);
            if ($written === false) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $terminalOpen = false;
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $workerInputOpen = false;
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $toWorker = '';
            } else {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $toWorker = substr($toWorker, $written);
            }
        }
    }
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The SSH bridge uses native terminal and Unix socket streams.
fclose($socket);
