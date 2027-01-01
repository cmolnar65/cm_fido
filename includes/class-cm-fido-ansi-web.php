<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-ansi.php';

final class CM_FIDO_ANSI_Web
{
    private const COLORS = [
        '#000', '#a00', '#0a0', '#a50', '#00a', '#a0a', '#0aa', '#aaa',
        '#555', '#f55', '#5f5', '#ff5', '#55f', '#f5f', '#5ff', '#fff',
    ];

    private static function printText(string $value): void
    {
        // Preserve layout whitespace, but make terminal controls inert even on fallback.
        $value = preg_replace_callback('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\xc2[\x80-\x9f]/',
            static fn(array $m): string => $m[0] === "\x1b" ? '␛' : sprintf('\\x%02X', ord(substr($m[0], -1))),
            $value);
        // Escape entity-looking message text literally, including numeric ESC references.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encode entities so numeric terminal controls remain literal.
        echo htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function body(string $body, ?string $source = null, bool $combined = false): void
    {
        $message = CM_FIDO_ANSI::render($body, $source);
        // HTML discards the first newline immediately after a pre start tag.
        if ($message === null) {
            echo $combined ? '<pre class="cm-fido-mailbox-body">' . "\n" : '<div class="cm-fido-message-body">';
            self::printText($body);
            echo $combined ? '</pre>' : '</div>';
            return;
        }

        echo '<div class="cm-fido-ansi">';
        echo '<div class="ansi-controls" role="group" aria-label="', esc_attr__('Message view', 'anything-goes-bbs'), '" hidden>';
        $active = $message['lines'] ? 'ansi' : 'plain';
        foreach ([
            'ansi' => __('Show ANSI', 'anything-goes-bbs'),
            'plain' => __('Show plain text', 'anything-goes-bbs'),
            'original' => __('Show original text', 'anything-goes-bbs'),
        ] as $view => $label) {
            if ($view === 'ansi' && !$message['lines']) continue;
            echo '<button type="button" class="cm-fido-mail-button ansi-toggle" data-view="', $view,
                '" aria-pressed="', $view === $active ? 'true' : 'false', '">', esc_html($label), '</button>';
        }
        echo '</div>';
        if ($message['lines']) {
            echo $combined ? '<pre class="cm-fido-mailbox-body ansi-art" data-panel="ansi">' . "\n"
                : '<div class="cm-fido-message-body ansi-art" data-panel="ansi">';
            foreach ($message['lines'] as $index => $line) {
                if ($index) echo "\n";
                foreach ($line as [$text, $fg, $bg, $underline]) {
                    echo '<span style="color:', self::COLORS[$fg], ';background-color:', self::COLORS[$bg],
                        $underline ? ';text-decoration:underline' : '', '">';
                    self::printText($text);
                    echo '</span>';
                }
            }
            echo $combined ? '</pre>' : '</div>';
        }
        foreach (['plain', 'original'] as $view) {
            echo $combined ? '<pre class="cm-fido-mailbox-body"' : '<div class="cm-fido-message-body"';
            echo ' data-panel="', esc_attr($view), '"';
            if ($view !== $active) echo ' hidden';
            echo $combined ? ">\n" : '>';
            self::printText($message[$view]);
            echo $combined ? '</pre>' : '</div>';
        }
        echo '</div>';
    }
}
