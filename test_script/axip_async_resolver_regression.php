<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/class-cm-fido-axip-async-resolver.php';

function check_resolver(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
$peer = ['host' => 'one.example', 'ipv6' => false, 'port' => 10093, 'resolved' => [],
    'endpoint' => null, 'last_seen' => null, 'learned_endpoint' => false];
check_resolver(CM_FIDO_AXIP_Async_Resolver::apply($peer, 'one.example', false, ['192.0.2.1'], 1000),
    'matching lookup applies');
check_resolver($peer['endpoint'] === ['address' => '192.0.2.1', 'port' => 10093],
    'first address supplies configured endpoint');
check_resolver(!CM_FIDO_AXIP_Async_Resolver::apply($peer, 'old.example', false, ['192.0.2.5'], 1001),
    'stale lookup for changed MAP is rejected');
check_resolver(!CM_FIDO_AXIP_Async_Resolver::apply($peer, 'one.example', false, ['not an address'], 1001),
    'invalid answer is rejected');
$peer['endpoint'] = ['address' => '192.0.2.9', 'port' => 12345];
$peer['learned_endpoint'] = true;
$peer['last_seen'] = 1000;
CM_FIDO_AXIP_Async_Resolver::apply($peer, 'one.example', false, ['192.0.2.1'], 1100);
check_resolver($peer['endpoint']['port'] === 12345, 'recent learned NAT endpoint is retained');
CM_FIDO_AXIP_Async_Resolver::apply($peer, 'one.example', false, ['192.0.2.1'], 2000);
check_resolver($peer['endpoint']['address'] === '192.0.2.1' && !$peer['learned_endpoint'],
    'old learned address can recover from DNS');
$peer['endpoint'] = ['address' => '192.0.2.1', 'port' => 12345];
$peer['learned_endpoint'] = true;
$peer['last_seen'] = 1000;
CM_FIDO_AXIP_Async_Resolver::apply($peer, 'one.example', false, ['192.0.2.1'], 2000);
check_resolver($peer['endpoint']['port'] === 12345, 'unchanged DNS preserves a learned NAT port');
$events = [];
$resolver = new CM_FIDO_AXIP_Async_Resolver(static function(array $event) use (&$events): void { $events[] = $event; });
$peers = [
    'NUMERIC' => ['host' => '192.0.2.2', 'ipv6' => false, 'port' => 10093, 'endpoint' => null, 'learned_endpoint' => false],
];
$resolver->schedule($peers, microtime(true));
check_resolver(($peers['NUMERIC']['endpoint']['address'] ?? '') === '192.0.2.2', 'numeric MAP needs no process');
if (!defined('CM_FIDO_TEST_SKIP_PROCESS') && function_exists('proc_open')) {
    $peers['LOCAL'] = ['host' => 'localhost', 'ipv6' => false, 'port' => 10093, 'endpoint' => null, 'learned_endpoint' => false];
    check_resolver($resolver->schedule($peers, microtime(true)) === [], 'hostname resolver child starts');
    $deadline = microtime(true) + 10;
    while (empty($peers['LOCAL']['resolved']) && microtime(true) < $deadline) {
        $resolver->tick($peers, microtime(true));
        usleep(10000);
    }
    check_resolver(!empty($peers['LOCAL']['resolved']), 'hostname resolves through child process');
} else {
    echo "SKIP: native child-process check requires proc_open\n";
}
$resolver->close();
echo "PASS: AX/IP resolver checks\n";
