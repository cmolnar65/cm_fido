<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-plain-text.php';

/** Ordered rules for locally submitted Packet Personal Mail. */
final class CM_FIDO_Packet_Mail_Rules
{
    private const OPTION = 'cm_fido_packet_mail_rules';
    private const NONCE = 'cm_fido_packet_mail_rules';

    private static function callsign(string $value): bool
    {
        return (bool) preg_match('~^[A-Z0-9]{1,6}(?:/[A-Z0-9]{1,6})*$~D', $value) && strlen($value) <= 128;
    }

    private static function route(string $value): bool
    {
        return strlen($value) <= 128 && (bool) preg_match('/^[A-Z0-9#-]+(?:\.[A-Z0-9#-]+)*$/D', $value);
    }

    public static function parse(string $text): array
    {
        $rules = $errors = [];
        if (strlen($text) > 16000) {
            return [[], [__('Rules may contain up to 16,000 bytes.', 'anything-goes-bbs')]];
        }
        if (!CM_FIDO_Plain_Text::valid($text)) {
            return [[], [__('Rules contain invalid text or control characters.', 'anything-goes-bbs')]];
        }
        foreach (preg_split('/\r\n|\r|\n/', strtoupper($text)) as $index => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $number = $index + 1;
            $parts = preg_split('/[ \t]+/', $line);
            [$from, $to, $via, $action, $target] = array_pad($parts, 5, '');
            [$new_call, $new_route] = array_pad(explode('@', $target, 2), 2, '');
            $valid_action = match ($action) {
                'HOLD' => count($parts) === 4,
                'ROUTE' => count($parts) === 5 && self::route($target),
                'REWRITE' => count($parts) === 5 && self::callsign($new_call)
                    && ($target === $new_call || self::route($new_route)),
                default => false,
            };
            if (!$valid_action || ($from !== '*' && !self::callsign($from)) || ($to !== '*' && !self::callsign($to))
                || (!in_array($via, ['*', '-'], true) && !self::route($via))) {
                /* translators: Line number of the invalid rule. */
                $errors[] = sprintf(__('Invalid rule on line %d.', 'anything-goes-bbs'), $number);
                continue;
            }
            $rules[] = compact('number', 'from', 'to', 'via', 'action', 'target', 'new_call', 'new_route');
        }
        return [$rules, $errors];
    }

    /** The preview and submission paths use the same first-match evaluator. */
    public static function evaluate(array $rules, string $from, string $to, string $route): array
    {
        foreach ($rules as $rule) {
            if (($rule['from'] !== '*' && $rule['from'] !== $from)
                || ($rule['to'] !== '*' && $rule['to'] !== $to)
                || ($rule['via'] !== '*' && $rule['via'] !== ($route === '' ? '-' : $route))) {
                continue;
            }
            if ($rule['action'] === 'ROUTE') {
                $route = $rule['target'];
            } elseif ($rule['action'] === 'REWRITE') {
                $to = $rule['new_call'];
                $route = $rule['new_route'];
            }
            return ['to' => $to, 'route' => $route, 'action' => $rule['action'], 'line' => $rule['number']];
        }
        return ['to' => $to, 'route' => $route, 'action' => '', 'line' => 0];
    }

    public static function apply(string $from, string $to, string $route): array
    {
        $saved = (array) get_option(self::OPTION, []);
        $rules = [];
        if (!empty($saved['enabled'])) {
            [$parsed, $errors] = self::parse((string) ($saved['text'] ?? ''));
            if (!$errors) {
                $rules = $parsed;
            }
        }
        return self::evaluate($rules, $from, $to, $route);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage mail rules.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        $saved = (array) get_option(self::OPTION, []);
        $text = (string) ($saved['text'] ?? '');
        $enabled = !empty($saved['enabled']);
        $from = $to = $route = $notice = $routing = '';
        $errors = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only preview and save are accepted and both require the form nonce.
        $operation = $_POST['cm_fido_rule_operation'] ?? '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the server request method with an exact HTTP verb.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($operation, ['preview', 'save'], true)) {
            check_admin_referer(self::NONCE);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The rule parser validates the DSL and preserves line breaks.
            $text = is_string($_POST['cm_fido_mail_rule_text'] ?? null) ? wp_unslash($_POST['cm_fido_mail_rule_text']) : '';
            $enabled = !empty($_POST['cm_fido_mail_rules_enabled']);
            [$rules, $errors] = self::parse($text);
            $from = strtoupper(trim(sanitize_text_field(wp_unslash((is_string($_POST['rule_from'] ?? null) ? $_POST['rule_from'] : '')))));
            $to = strtoupper(trim(sanitize_text_field(wp_unslash((is_string($_POST['rule_to'] ?? null) ? $_POST['rule_to'] : '')))));
            $route = strtoupper(trim(ltrim(sanitize_text_field(wp_unslash((is_string($_POST['rule_via'] ?? null) ? $_POST['rule_via'] : ''))), '@')));
            if (!$errors && $operation === 'save') {
                $settings = ['enabled' => $enabled, 'text' => $text];
                if (update_option(self::OPTION, $settings, false) || get_option(self::OPTION) === $settings) {
                    $notice = __('Mail rules saved.', 'anything-goes-bbs');
                } else {
                    $errors[] = __('Could not save the mail rules.', 'anything-goes-bbs');
                }
            } elseif (!$errors) {
                if (!self::callsign($from) || !self::callsign($to) || ($route !== '' && !self::route($route))) {
                    $errors[] = __('Enter a valid sender, recipient and optional route to preview a rule.', 'anything-goes-bbs');
                } else {
                    $match = self::evaluate($rules, $from, $to, $route);
                    $destination = $match['to'] . ($match['route'] === '' ? '' : '@' . $match['route']);
                    if ($match['action'] === 'HOLD') {
                        /* translators: 1: rule line number. 2: destination address. */
                        $notice = sprintf(__('Line %1$d matches. The message to %2$s would be held for operator review.', 'anything-goes-bbs'), $match['line'], $destination);
                    } elseif ($match['line']) {
                        /* translators: 1: rule line number. 2: resulting address. */
                        $notice = sprintf(__('Line %1$d matches. The resulting address is %2$s.', 'anything-goes-bbs'), $match['line'], $destination);
                    } else {
                        /* translators: Unchanged destination address. */
                        $notice = sprintf(__('No rule matches. The address stays %s.', 'anything-goes-bbs'), $destination);
                    }
                    if ($match['action'] !== 'HOLD') {
                        $resolved = CM_FIDO_Packet_Bulletins::resolve_outgoing_route(
                            'P', $match['to'], $match['route'], '', CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes()
                        );
                        $routing = match ($resolved['state']) {
                            'ready_local' => __('Packet routing result: local mailbox.', 'anything-goes-bbs'),
                            /* translators: 1: forwarding partner. 2: resolved route. */
                            'ready_route' => sprintf(__('Packet forwarding partner: %1$s. Resolved route: %2$s.', 'anything-goes-bbs'),
                                $resolved['route_peer'], $resolved['route_target'] ?: __('none', 'anything-goes-bbs')),
                            'pending_mapping' => __('Packet routing result: waiting for a callsign mapping.', 'anything-goes-bbs'),
                            'awaiting_route' => __('Packet routing result: no forwarding partner matches.', 'anything-goes-bbs'),
                            /* translators: Packet routing result. */
                            default => sprintf(__('Packet routing result: %s.', 'anything-goes-bbs'), $resolved['reason']),
                        };
                    }
                }
            }
        }
        ?>
        <details class="postbox" <?php if ($notice !== '' || $errors) { echo 'open'; } ?>>
            <summary class="inside"><?php esc_html_e('Packet Personal Mail rules', 'anything-goes-bbs'); ?></summary>
            <form class="inside" method="post" action="<?php echo esc_url(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::FORWARDING_PAGE_SLUG)); ?>">
                <?php wp_nonce_field(self::NONCE); ?>
                <p><?php esc_html_e('Rules run from top to bottom. The first match wins. Enter one rule per line as FROM TO VIA ACTION [TARGET]. Use * for any value, or - in VIA for a blank route.', 'anything-goes-bbs'); ?></p>
                <pre>* K1OLD * REWRITE K1NEW@BBS.CO.USA
* K2ABC - ROUTE BBS.CO.USA
K1ABC K2XYZ * HOLD</pre>
                <p><label for="cm-fido-mail-rule-text"><?php esc_html_e('Rules', 'anything-goes-bbs'); ?></label></p>
                <textarea id="cm-fido-mail-rule-text" name="cm_fido_mail_rule_text" class="large-text code" rows="8" maxlength="16000"><?php echo esc_textarea($text); ?></textarea>
                <p><label><input type="checkbox" name="cm_fido_mail_rules_enabled" value="1" <?php checked($enabled); ?>> <?php esc_html_e('Apply rules to new Packet Personal Mail', 'anything-goes-bbs'); ?></label></p>
                <fieldset>
                    <legend><?php esc_html_e('Preview draft rules', 'anything-goes-bbs'); ?></legend>
                    <label><?php esc_html_e('From callsign', 'anything-goes-bbs'); ?> <input name="rule_from" maxlength="128" value="<?php echo esc_attr($from); ?>"></label>
                    <label><?php esc_html_e('To callsign', 'anything-goes-bbs'); ?> <input name="rule_to" maxlength="128" value="<?php echo esc_attr($to); ?>"></label>
                    <label><?php esc_html_e('Route (optional)', 'anything-goes-bbs'); ?> <input name="rule_via" maxlength="128" value="<?php echo esc_attr($route); ?>"></label>
                </fieldset>
                <?php if ($notice !== ''): ?><p role="status"><?php echo esc_html($notice); ?></p><?php endif; ?>
                <?php if ($routing !== ''): ?>
                    <p><?php echo esc_html($routing); ?></p>
                    <p class="description"><?php esc_html_e('This preview covers Packet routing. Winlink redirection is evaluated separately when a message is submitted.', 'anything-goes-bbs'); ?></p>
                <?php endif; ?>
                <?php foreach ($errors as $error): ?><p role="alert"><?php echo esc_html($error); ?></p><?php endforeach; ?>
                <p>
                    <button class="button" name="cm_fido_rule_operation" value="preview"><?php esc_html_e('Preview rule', 'anything-goes-bbs'); ?></button>
                    <button class="button button-primary" name="cm_fido_rule_operation" value="save"><?php esc_html_e('Save mail rules', 'anything-goes-bbs'); ?></button>
                </p>
            </form>
        </details>
        <?php
    }
}
