<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-ansi-theme.php';

/** Bounds and validates a CP437 ANSI login screen before it reaches a caller. */
final class CM_FIDO_Telnet_Login_Screen
{
    public const MAX_BYTES = 32768;
    public const COLUMNS = 80;
    public const ROWS = 25;
    public const POSITIONS = [
        'login' => ['row' => 21, 'column' => 3, 'last_column' => 65],
        'password' => ['row' => 22, 'column' => 3, 'last_column' => 65],
        'new' => ['row' => 23, 'column' => 3, 'last_column' => 58],
    ];

    public static function artwork(string $file): ?string
    {
        if ($file === '' || strlen($file) > self::MAX_BYTES) {
            return null;
        }

        // SAUCE 00 is a 128-byte trailer, sometimes preceded by a COMNT block.
        if (strlen($file) >= 128 && substr($file, -128, 7) === 'SAUCE00') {
            $comments = ord($file[strlen($file) - 24]);
            $file = substr($file, 0, -128);
            $length = 5 + 64 * $comments;
            if ($comments > 0 && strlen($file) >= $length && substr($file, -$length, 5) === 'COMNT') {
                $file = substr($file, 0, -$length);
            }
        }
        $file = rtrim($file, "\x1a");
        $file = str_replace(["\r\n", "\r"], "\n", $file);
        if ($file === '' || preg_match('/[\x00-\x09\x0b-\x1a\x1c-\x1f\x7f]/', $file)) {
            return null;
        }

        // Only display-related CSI commands. In particular, exclude private modes,
        // device queries and OSC/DCS strings.
        $text = preg_replace_callback('/\x1b\[([0-9;]{0,48})([mHfABCDEFGdJKsu])/', static function (array $m): string {
            $params = $m[1] === '' ? [] : explode(';', $m[1]);
            $values = array_map('intval', $params);
            $first = $values[0] ?? 0;
            if ($m[2] === 'm') {
                $valid = count($values) <= 16 && max([0, ...$values]) <= 255;
            } elseif ($m[2] === 'H' || $m[2] === 'f') {
                $valid = count($values) <= 2 && $first <= self::ROWS && ($values[1] ?? 0) <= self::COLUMNS;
            } elseif ($m[2] === 's' || $m[2] === 'u') {
                $valid = $values === [];
            } else {
                $maximum = match ($m[2]) {
                    'J', 'K' => 2,
                    'C', 'D', 'G' => self::COLUMNS,
                    default => self::ROWS,
                };
                $valid = count($values) <= 1 && $first <= $maximum;
            }
            return $valid ? '' : "\x1b";
        }, $file);
        return $text === null || str_contains($text, "\x1b") ? null : $file;
    }

    public static function positions(array $input): ?array
    {
        $positions = [];
        foreach (self::POSITIONS as $key => $defaults) {
            foreach (['row' => self::ROWS, 'column' => $defaults['last_column']] as $axis => $maximum) {
                $value = $input[$key][$axis] ?? $defaults[$axis];
                if ((!is_int($value) && (!is_string($value) || !ctype_digit($value))) || (int) $value < 1 || (int) $value > $maximum) {
                    return null;
                }
                $positions[$key][$axis] = (int) $value;
            }
        }
        return in_array($positions['new']['row'], [$positions['login']['row'], $positions['password']['row']], true)
            ? null : $positions;
    }

    public static function configured(array $saved): ?array
    {
        $encoded = $saved['artwork'] ?? '';
        if (empty($saved['enabled']) || !is_string($encoded) || strlen($encoded) > 4 * (int) ceil(self::MAX_BYTES / 3)) {
            return null;
        }
        $file = $encoded === '' ? CM_FIDO_ANSI_Theme::login() : base64_decode($encoded, true);
        $art = is_string($file) ? self::artwork($file) : null;
        $positions = self::positions($encoded === '' ? [] : (array) ($saved['positions'] ?? []));
        return $art === null || $positions === null ? null : ['artwork' => $art, 'positions' => $positions];
    }
}
