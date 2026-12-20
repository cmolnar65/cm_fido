<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Browser-authored plain text, not HTML and not raw modem bytes. */
final class CM_FIDO_Plain_Text
{
    public static function valid(string $value, bool $multiline = true): bool
    {
        return preg_match('//u', $value) === 1
            && !preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value);
    }
}
