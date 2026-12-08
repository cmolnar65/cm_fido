<?php
/** Run with: php test_script/packet_bulletin_fanout.php */

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-bulletins.php';

function expect_same(array $actual, array $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$label}\n" . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$card = [
    'enabled' => true, 'fbb_blocked' => true, 'personal_only' => false,
    'bulletin_routes' => ['TEST'], 'hierarchical_routes' => "WW\nEU",
];
$routes = [
    ['callsign' => 'N2NOV', 'at_callsign' => 'N2NOV-7'] + $card,
    ['callsign' => 'KO4YAW', 'connect_script' => "C 1 KO4YAW-15\nBBS"] + $card,
    ['callsign' => 'KE0GB', 'hierarchical_routes' => 'NOAM'] + $card,
    ['callsign' => 'NC8Q', 'enabled' => false] + $card,
    ['callsign' => 'K7EK', 'personal_only' => true] + $card,
    ['callsign' => 'N0HI', 'bulletin_routes' => ['OTHER']] + $card,
];

$select = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'bulletin_forwarding_partners');
$select->setAccessible(true);
expect_same($select->invoke(null, 'TEST', 'WW', '', $routes), ['N2NOV', 'KO4YAW'],
    'all enabled cards matching the area and distribution are selected');
expect_same($select->invoke(null, 'TEST', 'USA.NOAM', '', $routes), ['KE0GB'],
    'hierarchical distributions match a full suffix component');
expect_same($select->invoke(null, 'TEST', 'XNOAM', '', $routes), [],
    'a partial distribution component does not match');
expect_same($select->invoke(null, 'TEST', '', '', $routes), ['N2NOV', 'KO4YAW', 'KE0GB'],
    'a bulletin without an explicit distribution uses the area subscription');
expect_same($select->invoke(null, 'TEST', 'WW', "R:261207/2110Z @:N2NOV.#RICH.NY.USA.NOAM\nR:261207/2111Z @KO4YAW-15", $routes), [],
    'routing history suppresses a base callsign and a connect-script peer');
expect_same($select->invoke(null, 'TEST', 'WW', 'R:261207/2110Z @:N2NOV.#RICH.NY.USA.NOAM $:123_KO4YAW', $routes), ['KO4YAW'],
    'only the routing station, not the BID, suppresses a delivery');
expect_same($select->invoke(null, 'TEST', 'N2NOV-7', '', $routes), ['N2NOV'],
    'a directed bulletin can match the card AT address');
