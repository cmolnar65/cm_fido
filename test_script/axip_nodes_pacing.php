<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/worker/class-cm-fido-netrom-nodes-pacer.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

$pacer = new CM_FIDO_NETROM_Nodes_Pacer();
$maps = ['K1AAA-7' => true, 'K1BBB-7' => true, 'K1CCC-7' => true];
$sent = [];
$revision = 1;
$payloads = static function (string $peer) use (&$revision): array {
    return ["$peer revision $revision first", "$peer revision $revision second"];
};
$send = static function (array $item) use (&$sent): bool {
    $sent[] = [$item['peer'], $item['fragment'], $item['payload']];
    return $item['peer'] !== 'K1AAA-7';
};

foreach ([100, 101, 102, 110, 111, 121] as $now) {
    $pacer->tick($now, $maps, $payloads, $send);
}
expect(array_column($sent, 0) === ['K1AAA-7', 'K1BBB-7', 'K1CCC-7'], 'one failing MAP leaves time for healthy peers under the shared send limit');

$revision = 2;
$pacer->request(127);
foreach ([131, 141, 151, 161, 171] as $now) {
    $pacer->tick($now, $maps, $payloads, $send);
}
expect(array_slice($sent, 3) === [
    ['K1BBB-7', 2, 'K1BBB-7 revision 1 second'],
    ['K1CCC-7', 2, 'K1CCC-7 revision 1 second'],
    ['K1BBB-7', 1, 'K1BBB-7 revision 2 first'],
    ['K1AAA-7', 1, 'K1AAA-7 revision 2 first'],
    ['K1CCC-7', 1, 'K1CCC-7 revision 2 first'],
], 'healthy peers finish the current snapshot and a failed first fragment retries against the newer snapshot');

unset($maps['K1BBB-7']);
$pacer->tick(181, $maps, $payloads, $send);
expect(end($sent) === ['K1CCC-7', 2, 'K1CCC-7 revision 2 second'], 'stopping a MAP discards its scheduled fragments');
