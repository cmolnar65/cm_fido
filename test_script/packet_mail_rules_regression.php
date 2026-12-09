<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-rules.php';

function __(string $text, string $domain): string { return $text; }
function get_option(string $key, array $default): array { return $GLOBALS['saved'] ?? $default; }
function check(bool $condition, string $label): void
{
    if (!$condition) {
        echo "FAIL: {$label}\n";
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$text = "# Packet rules\n* K1OLD * REWRITE K1NEW@BBS.#CO.USA\n* K1NEW * HOLD\n* K2ABC - ROUTE BBS.CO.USA\n";
[$rules, $errors] = CM_FIDO_Packet_Mail_Rules::parse($text);
check(!$errors && count($rules) === 3, 'Valid routes, including # region entries, are accepted');
$preview = CM_FIDO_Packet_Mail_Rules::evaluate($rules, 'K1ABC', 'K1OLD', '');
check($preview === ['to' => 'K1NEW', 'route' => 'BBS.#CO.USA', 'action' => 'REWRITE', 'line' => 2],
    'First matching rule wins and rewritten addresses do not re-enter the rule list');
check(CM_FIDO_Packet_Mail_Rules::evaluate($rules, 'K1ABC', 'K1NEW', '')['action'] === 'HOLD',
    'A direct match displays the Hold decision');
check(CM_FIDO_Packet_Mail_Rules::evaluate($rules, 'K1ABC', 'K2ABC', 'EXPLICIT')['line'] === 0
    && CM_FIDO_Packet_Mail_Rules::evaluate($rules, 'K1ABC', 'K2ABC', '')['route'] === 'BBS.CO.USA',
    'Blank-route selector preserves explicit routes');
check(CM_FIDO_Packet_Mail_Rules::apply('K1ABC', 'K1OLD', '')['line'] === 0, 'Rules default to disabled');
$saved = ['enabled' => true, 'text' => $text];
check(CM_FIDO_Packet_Mail_Rules::apply('K1ABC', 'K1OLD', '') === $preview, 'Active rules match the preview result');
$saved['text'] .= '* K2BAD * REWRITE user.name@example.org';
check(CM_FIDO_Packet_Mail_Rules::parse($saved['text'])[1] !== []
    && CM_FIDO_Packet_Mail_Rules::apply('K1ABC', 'K1OLD', '')['line'] === 0,
    'Invalid external addresses are rejected and an invalid configuration is never partly applied');
