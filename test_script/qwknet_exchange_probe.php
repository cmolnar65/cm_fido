<?php
/** Offline isolated peer/owner exchange fixture; no WordPress boot or HTTP connections. */
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-cm-fido-qwk-codec.php';
require dirname(__DIR__) . '/includes/class-cm-fido-qwknet-exchange.php';
require dirname(__DIR__) . '/includes/class-cm-fido-files.php';

$options = []; $receipts = [];
function get_option($key, $default = null) { global $options; return $options[$key] ?? $default; }
function update_option($key, $value, $autoload = false) {
    global $options; if (($options[$key] ?? null) === $value) { return false; } $options[$key] = $value; return true;
}
final class CM_FIDO_QWK_State {
    public static function caller($user) { return ['user_id' => $user, 'verified' => in_array($user, [5, 6], true)]; }
    public static function claim_reply($key, $id) { global $receipts; if (isset($receipts[$key][$id])) { return $receipts[$key][$id]; } $receipts[$key][$id] = ''; return 'claimed'; }
    public static function finish_reply($key, $id, $result) { global $receipts; $receipts[$key][$id] = $result; return true; }
}
$wpdb = new class {
    public $prefix = 'wp_';
    public function prepare($query, ...$args) { return $args; }
    public function get_var($args) { global $receipts; return $receipts[$args[1]][$args[2]] ?? null; }
};
function qnet_assert($ok, $label) { if (!$ok) { throw new RuntimeException($label); } }
function rejected(callable $fn) { try { $fn(); } catch (RuntimeException $e) { return true; } return false; }

$config = ['node' => 'LOCAL', 'private_users' => ['Alice' => 5, 'Bob' => 6, 'Pending' => 7],
    'areas' => [100 => 9], 'utf8' => true, 'exchange_files' => true, 'exchange_votes' => true];
$msg = ['private' => true, 'recipient' => 'Alice', 'recipient_net' => '', 'sender' => 'Remote', 'body' => 'private',
    'subject' => 'subject', 'msgid' => '<private@remote>', 'via' => 'REMOTE'];
qnet_assert(CM_FIDO_QWKNet_Exchange::recipient($config, 'ALICE') === 5 &&
    CM_FIDO_QWKNet_Exchange::recipient($config, 'Pending') === 0, 'Explicit active owner mapping');
CM_FIDO_QWKNet_Exchange::receive('REMOTE', $config, [$msg], ['ABC.TXT' => 'payload']);
CM_FIDO_QWKNet_Exchange::receive('REMOTE', $config, [$msg], ['ABC.TXT' => 'payload']);
$state = CM_FIDO_QWKNet_Exchange::state('REMOTE');
qnet_assert(count($state['in']) === 2, 'Duplicate item suppression');
$id = hash('sha256', 'mail:' . $msg['msgid']);
qnet_assert(rejected(fn() => CM_FIDO_QWKNet_Exchange::remove('REMOTE', $id, 6, true)), 'Even admin cannot remove another user private item');
CM_FIDO_QWKNet_Exchange::remove('REMOTE', $id, 5, false);
CM_FIDO_QWKNet_Exchange::receive('REMOTE', $config, [$msg], []);
qnet_assert(!isset(CM_FIDO_QWKNet_Exchange::state('REMOTE')['in'][$id]), 'Durable removal receipt');
$bad = $msg; $bad['recipient'] = 'Nobody';
qnet_assert(rejected(fn() => CM_FIDO_QWKNet_Exchange::receive('REMOTE', $config, [$bad], [])), 'Unmapped user rejected');
$zip = CM_FIDO_QWK_Codec::archive(['MESSAGES.DAT' => str_pad('TEST', 128), 'ABC.TXT' => 'payload']);
$disabled = $config; $disabled['exchange_files'] = false;
qnet_assert(rejected(fn() => CM_FIDO_QWKNet_Exchange::files($zip, $disabled, 'MESSAGES.DAT')), 'Files disabled');
qnet_assert(CM_FIDO_QWKNet_Exchange::files($zip, $config, 'MESSAGES.DAT') === ['ABC.TXT' => 'payload'], 'Exact file bytes');
CM_FIDO_QWKNet_Exchange::relay_mail('serve-NODE2', 'NODE1', $msg, 'Alice', 'LOCAL');
CM_FIDO_QWKNet_Exchange::relay_mail('serve-NODE2', 'NODE1', $msg, 'Alice', 'LOCAL');
$target = $config + ['accept_private_relay' => true];
$data = str_pad('LOCAL', 128); $hdr = $votes = ''; $files = [];
$ids = CM_FIDO_QWKNet_Exchange::append('serve-NODE2', $target, $data, $hdr, $votes, $files, false);
qnet_assert(count($ids) === 1, 'Single retained private relay');
$packet = CM_FIDO_QWK_Codec::archive(['MESSAGES.DAT' => $data, 'HEADERS.DAT' => $hdr]);
$messages = CM_FIDO_QWK_Codec::network_messages($packet, null, true);
qnet_assert($messages[0]['body'] === 'private' && $messages[0]['via'] === 'LOCAL/NODE1/REMOTE', 'Relay identity and route');
CM_FIDO_QWKNet_Exchange::acknowledge('serve-NODE2', $ids);
CM_FIDO_QWKNet_Exchange::relay_mail('serve-NODE2', 'NODE1', $msg, 'Alice', 'LOCAL');
qnet_assert(!CM_FIDO_QWKNet_Exchange::state('serve-NODE2')['out'], 'Relay receipt suppresses repeated upload after delivery');
echo "QWKnet exchange owner, file and relay checks passed.\n";
