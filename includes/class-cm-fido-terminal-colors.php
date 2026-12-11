<?php
declare(strict_types=1);

/** Standard ANSI foreground colors shared by the Port 2 settings and terminal. */
final class CM_FIDO_Terminal_Colors
{
    public const DEFAULTS = ['menu' => 33, 'highlight' => 39, 'information' => 36, 'navigation' => 39];

    public static function choices(): array
    {
        return [
            39 => __('Terminal default', 'cm-fido'),
            30 => __('Black', 'cm-fido'), 31 => __('Red', 'cm-fido'), 32 => __('Green', 'cm-fido'),
            33 => __('Yellow', 'cm-fido'), 34 => __('Blue', 'cm-fido'), 35 => __('Magenta', 'cm-fido'),
            36 => __('Cyan', 'cm-fido'), 37 => __('White', 'cm-fido'),
            90 => __('Bright black', 'cm-fido'), 91 => __('Bright red', 'cm-fido'),
            92 => __('Bright green', 'cm-fido'), 93 => __('Bright yellow', 'cm-fido'),
            94 => __('Bright blue', 'cm-fido'), 95 => __('Bright magenta', 'cm-fido'),
            96 => __('Bright cyan', 'cm-fido'), 97 => __('Bright white', 'cm-fido'),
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
