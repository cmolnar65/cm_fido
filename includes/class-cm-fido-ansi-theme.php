<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Original bundled 80x25 CP437 artwork. No caller data is stored in the template. */
final class CM_FIDO_ANSI_Theme
{
    private const BORDER = "\x1b[1;34m";
    private const TITLE = "\x1b[1;36m";
    private const ACCENT = "\x1b[1;33m";
    private const BODY = "\x1b[0;37m";
    private const RESET = "\x1b[0m";

    private static function put(int $row, int $column, string $style, string $text): string
    {
        return sprintf("\x1b[%d;%dH", $row, $column) . $style . $text . self::RESET;
    }

    private static function rule(int $row, string $left, string $right): string
    {
        return self::put($row, 1, self::BORDER, $left . str_repeat("\xcd", 77) . $right);
    }

    private static function header(): string
    {
        return self::rule(1, "\xc9", "\xbb")
            . self::put(2, 3, self::TITLE, '{BBS_NAME:75}')
            . self::put(3, 3, self::ACCENT, '{SCREEN_TITLE:75}')
            . self::put(4, 3, self::BODY, 'Welcome, {CALLER_NAME:36}')
            . self::put(4, 52, self::BODY, '{NODE_CALL:15}')
            . self::rule(5, "\xcc", "\xb9");
    }

    public static function wide(string $screen): bool
    {
        return in_array($screen, ['bulletin_areas', 'echo_areas', 'file_areas', 'doors', 'newmail', 'settings'], true);
    }

    public static function layout(string $screen): array
    {
        if ($screen === 'chat') {
            return ['row' => 6, 'column' => 3, 'width' => 75, 'lines' => 15, 'prompt_row' => 6, 'prompt_column' => 1];
        }
        return ['row' => 6, 'column' => 3, 'width' => self::wide($screen) ? 75 : 51,
            'lines' => 15, 'prompt_row' => 23, 'prompt_column' => 3];
    }

    public static function menu(string $screen): string
    {
        $art = self::header();
        // Chat is a scrolling conversation, not a fixed-size list. Only paint
        // the header; never reserve space or overwrite its live transcript.
        if ($screen === 'chat') {
            for ($row = 2; $row <= 4; ++$row) {
                $art .= self::put($row, 1, self::BORDER, "\xba") . self::put($row, 79, self::BORDER, "\xba");
            }
            return $art;
        }
        for ($row = 2; $row <= 21; ++$row) {
            if ($row === 5) { continue; }
            $art .= self::put($row, 1, self::BORDER, "\xba") . self::put($row, 79, self::BORDER, "\xba");
        }
        if (!self::wide($screen)) {
            for ($row = 6; $row <= 21; ++$row) {
                $art .= self::put($row, 55, self::BORDER, "\xba");
            }
            $art .= self::put(6, 57, self::TITLE, 'STATION')
                . self::put(8, 57, self::ACCENT, 'Node')
                . self::put(9, 57, self::BODY, '{NODE_CALL:21}')
                . self::put(11, 57, self::ACCENT, 'BBS call')
                . self::put(12, 57, self::BODY, '{BBS_CALL:21}')
                . self::put(14, 57, self::ACCENT, 'FidoNet')
                . self::put(15, 57, self::BODY, '{FIDONET_ADDRESS:21}')
                . self::put(17, 57, self::ACCENT, 'Location')
                . self::put(18, 57, self::BODY, '{QTH:21}')
                . self::put(20, 57, self::TITLE, 'Version {VERSION:13}');
        }
        // Leave the command row open at the right so long typed commands
        // are not visually trapped inside a box or clipped by the artwork.
        return $art . self::rule(22, "\xc8", "\xbc")
            . self::put(24, 3, self::BODY, 'DISPLAY TEXT: native text  |  MENU: redraw')
            . self::RESET;
    }

    public static function login(): string
    {
        $art = str_replace('{SCREEN_TITLE:75}', 'SIGN IN', self::header());
        for ($row = 2; $row <= 19; ++$row) {
            if ($row === 5) { continue; }
            $art .= self::put($row, 1, self::BORDER, "\xba") . self::put($row, 79, self::BORDER, "\xba");
        }
        return $art . self::put(8, 4, self::TITLE, 'Welcome to your bulletin board')
            . self::put(10, 4, self::BODY, 'Station: {NODE_CALL:24}')
            . self::put(12, 4, self::BODY, 'Location: {QTH:60}')
            . self::put(14, 4, self::BODY, 'Enter your account username or callsign and password below.')
            . self::put(17, 4, self::ACCENT, 'Version {VERSION:12}')
            . self::rule(20, "\xc8", "\xbc") . self::RESET;
    }
}
