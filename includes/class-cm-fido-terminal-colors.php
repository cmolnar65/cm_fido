<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Standard ANSI foreground colors shared by the Port 2 settings and terminal. */
final class CM_FIDO_Terminal_Colors
{
    public const DEFAULTS = ['menu' => 33, 'highlight' => 39, 'information' => 36, 'navigation' => 39];

    public static function choices(): array
    {
        return [
            39 => __('Terminal default', 'anything-goes-bbs'),
            30 => __('Black', 'anything-goes-bbs'), 31 => __('Red', 'anything-goes-bbs'), 32 => __('Green', 'anything-goes-bbs'),
            33 => __('Yellow', 'anything-goes-bbs'), 34 => __('Blue', 'anything-goes-bbs'), 35 => __('Magenta', 'anything-goes-bbs'),
            36 => __('Cyan', 'anything-goes-bbs'), 37 => __('White', 'anything-goes-bbs'),
            90 => __('Bright black', 'anything-goes-bbs'), 91 => __('Bright red', 'anything-goes-bbs'),
            92 => __('Bright green', 'anything-goes-bbs'), 93 => __('Bright yellow', 'anything-goes-bbs'),
            94 => __('Bright blue', 'anything-goes-bbs'), 95 => __('Bright magenta', 'anything-goes-bbs'),
            96 => __('Bright cyan', 'anything-goes-bbs'), 97 => __('Bright white', 'anything-goes-bbs'),
        ];
    }

    public static function normalize(array $stored): array
    {
        $colors = self::DEFAULTS;
        foreach ($colors as $role => $default) {
            $value = $stored[$role] ?? $default;
            if (is_string($value) && ctype_digit($value)) {
                $value = (int) $value;
            }
            if (is_int($value) && ($value === 39 || ($value >= 30 && $value <= 37) || ($value >= 90 && $value <= 97))) {
                $colors[$role] = $value;
            }
        }
        return $colors;
    }
}
