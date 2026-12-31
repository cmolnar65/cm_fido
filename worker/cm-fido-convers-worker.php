#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
require_once __DIR__ . '/class-cm-fido-convers-codec.php';
$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-convers-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}
$root = $options['wp-path'] ?? getenv('WP_ROOT');
if (!is_string($root) || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
    fwrite(STDERR, "Set WP_ROOT or pass --wp-path.\n");
    exit(1);
}
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = getenv('WP_SERVER_NAME') ?: 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['HTTPS'] = 'on';
define('WP_USE_THEMES', false);
require_once __DIR__ . '/wordpress-bootstrap-guard.php';
$finishBootstrap = cm_fido_guard_wordpress_bootstrap();
try {
    require rtrim($root, '/') . '/wp-load.php';
} finally {
    $finishBootstrap();
}
if (!class_exists('CM_FIDO_Packet_Chat') || !class_exists('CM_FIDO_Packet_Mail_Settings')) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
    fwrite(STDERR, "Anything Goes BBS Packet Chat is unavailable.\n");
    exit(1);
}
$config = array_replace(CM_FIDO_Packet_Mail_Settings::defaults(), (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []));
if (empty($config['convers_enabled']) || !CM_FIDO_Packet_Chat::enabled()) {
    echo "Convers or Packet Chat is disabled.\n";
    exit;
}
$peers = CM_FIDO_Packet_Mail_Settings::convers_peers((string) $config['convers_peers']);
$channels = CM_FIDO_Packet_Mail_Settings::convers_channels((string) $config['convers_channels']);
$host = strtolower((string) $config['convers_host']);
if (!$peers || !$channels || !CM_FIDO_Convers_Codec::validName($host)) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
    fwrite(STDERR, "Invalid Convers configuration.\n");
    exit(1);
}
$bridge = !empty($config['convers_bridge_bpq']);
$reverse = array_flip($channels);
$links = [];
foreach ($peers as $key => $peer) {
    $links[$key] = ['peer' => $peer, 'socket' => null, 'state' => 'disconnected', 'remote' => '',
        'codec' => null, 'input_at' => 0, 'retry' => 0, 'output' => '', 'users' => [], 'local' => [],
        'cursor' => CM_FIDO_Packet_Chat::linkCursor(), 'sync_at' => 0, 'failure' => ''];
}
$statusPath = getenv('CM_FIDO_CONVERS_STATUS') ?: '/var/lib/cm-fido-convers/status.json';
$nextStatus = 0;
$nextPresence = 0;
while (true) {
    $now = time();
    foreach ($links as $key => &$link) {
        if ($link['socket'] === null && $now >= $link['retry']) {
            $endpoint = 'tcp://' . $link['peer']['host'] . ':' . $link['peer']['port'];
            $sock = @stream_socket_client($endpoint, $err, $message, 2, STREAM_CLIENT_CONNECT);
            if ($sock === false) {
                $link['retry'] = $now + 30;
                $link['failure'] = 'connection failed';
                continue;
            }
            stream_set_blocking($sock, false);
            $link['socket'] = $sock;
            $link['state'] = 'handshake';
            $link['codec'] = new CM_FIDO_Convers_Codec();
            $link['input_at'] = $now;
            $link['output'] = CM_FIDO_Convers_Codec::record('HOST', [$host, 'ANYGO', 'up']);
            $link['cursor'] = CM_FIDO_Packet_Chat::linkCursor();
        }
        if ($link['socket'] === null) {
            continue;
        }
        try {
            $sock = $link['socket'];
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use nonblocking Convers sockets and preserve partial sends.
            $data = @fread($sock, 8192);
            if ($data === false || feof($sock)) {
                throw new RuntimeException('disconnected');
            }
            if ($data !== '') {
                $link['input_at'] = $now;
                foreach ($link['codec']->feed($data) as $event) {
                    if ($event['type'] === 'HOST') {
                        if ($link['state'] !== 'handshake' || strcasecmp($event['host'], $host) === 0) {
                            throw new RuntimeException('invalid host handshake');
                        }
                        $link['state'] = 'linked';
                        $link['failure'] = '';
                        $link['remote'] = $event['host'];
                        continue;
                    }
                    if ($link['state'] !== 'linked') {
                        throw new RuntimeException('record before handshake');
                    }
                    if ($event['type'] === 'PING') {
                        $link['output'] .= CM_FIDO_Convers_Codec::record('PONG', ['-1']);
                    } elseif ($event['type'] === 'LOOP') {
                        throw new RuntimeException('peer reported topology loop');
                    } elseif ($event['type'] === 'USER') {
                        if (strcasecmp($event['host'], $host) === 0) {
                            throw new RuntimeException('peer returned local host identity');
                        }
                        foreach ($links as $otherKey => $other) {
                            if ($otherKey === $key) {
                                continue;
                            }
                            foreach ($other['users'] as $otherUser) {
                                if (strcasecmp($otherUser['host'], $event['host']) === 0) {
                                    throw new RuntimeException('duplicate remote host route');
                                }
                            }
                        }
                        $id = strtolower($event['user'] . '@' . $event['host']);
                        $actor = 'c:' . substr(hash('sha256', $key . ':' . $id), 0, 62);
                        $session = hash('sha256', 'convers:' . $key . ':' . $id);
                        if ($event['to_channel'] < 0 || !isset($channels[$event['to_channel']])) {
                            CM_FIDO_Packet_Chat::leave($session);
                            unset($link['users'][$id]);
                        } else {
                            $topic = $channels[$event['to_channel']];
                            $link['users'][$id] = ['actor' => $actor, 'session' => $session,
                                'name' => $event['user'], 'host' => $event['host'], 'topic' => $topic,
                                'channel' => $event['to_channel']];
                            CM_FIDO_Packet_Chat::touch($session, $actor, strtoupper($event['user']), $topic,
                                'CONVERS', $id);
                        }
                    } elseif ($event['type'] === 'CMSG' || $event['type'] === 'UMSG') {
                        $senders = array_filter($link['users'], static fn(array $u): bool => strcasecmp($u['name'], $event['from']) === 0
                            && ($event['type'] !== 'CMSG' || $u['channel'] === $event['channel']));
                        if (count($senders) !== 1) {
                            continue;
                        }
                        $sender = reset($senders);
                        $body = $event['text'];
                        if (!preg_match('//u', $body)) {
                            $body = function_exists('iconv') ? (iconv('Windows-1252', 'UTF-8//IGNORE', $body) ?: '') : '';
                        }
                        $recipient = '';
                        if ($event['type'] === 'UMSG') {
                            $destinations = array_filter($link['local'], static fn(array $u): bool => strcasecmp($u['name'], $event['to']) === 0);
                            if (count($destinations) !== 1) {
                                continue;
                            }
                            $recipient = (string) array_key_first($destinations);
                        }
                        $targetName = $event['type'] === 'UMSG' ? $event['to'] : '';
                        if ($bridge && CM_FIDO_Packet_Chat::bridgeSeen($sender['name'], $sender['topic'], $body, $targetName)) {
                            continue;
                        }
                        if ($sender['topic'] === 'bbs-local') continue;
                        if (CM_FIDO_Packet_Chat::send($sender['actor'], strtoupper($sender['name']), $sender['topic'], $body, $recipient) !== null) {
                            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
                            error_log('Convers message was not accepted by Packet Chat.');
                        }
                    }
                }
            }
            if ($link['state'] === 'handshake' && $now - $link['input_at'] > 30) {
                throw new RuntimeException('handshake timed out');
            }
            if ($link['state'] === 'linked' && $now >= $link['sync_at']) {
                $link['sync_at'] = $now + 1;
                $current = [];
                $names = [];
                foreach (CM_FIDO_Packet_Chat::presence(!$bridge) as $member) {
                    if ($member['topic'] === 'bbs-local') continue;
                    if (str_starts_with($member['actor'], 'c:') || !isset($reverse[$member['topic']])) {
                        continue;
                    }
                    $name = strtolower(preg_replace('/-[0-9]+$/', '', $member['label']));
                    if (!CM_FIDO_Convers_Codec::validName($name)) {
                        continue;
                    }
                    $names[$name][] = $member['actor'];
                    $current[$member['actor']] = ['name' => $name, 'channel' => (int) $reverse[$member['topic']],
                        'topic' => $member['topic'], 'remote' => $member['remote_node'] !== ''];
                }
                foreach ($current as $actor => $member) {
                    if (count(array_unique($names[$member['name']])) !== 1) {
                        unset($current[$actor]);
                    }
                }
                foreach ($link['local'] as $actor => $member) {
                    if (!isset($current[$actor]) || $current[$actor]['name'] !== $member['name']) {
                        $link['output'] .= CM_FIDO_Convers_Codec::record('USER', [$member['name'], $host, '0', (string) $member['channel'], '-1']);
                    }
                }
                foreach ($current as $actor => $member) {
                    $old = $link['local'][$actor] ?? null;
                    if ($old === null || $old['name'] !== $member['name']) {
                        $link['output'] .= CM_FIDO_Convers_Codec::record('USER', [$member['name'], $host, '0', '-1', (string) $member['channel']]);
                    } elseif ($old['channel'] !== $member['channel']) {
                        $link['output'] .= CM_FIDO_Convers_Codec::record('USER', [$member['name'], $host, '0', (string) $old['channel'], (string) $member['channel']]);
                    }
                }
                $link['local'] = $current;
                foreach ($now >= $nextPresence ? $link['users'] : [] as $user) {
                    CM_FIDO_Packet_Chat::touch($user['session'], $user['actor'], strtoupper($user['name']), $user['topic'], 'CONVERS', $user['name'] . '@' . $user['host']);
                }
                foreach (CM_FIDO_Packet_Chat::linkMessages($link['cursor']) as $msg) {
                    $link['cursor'] = (int) $msg['id'];
                    $sender = $current[$msg['sender']] ?? null;
                    if ($sender === null || !isset($reverse[$msg['topic']])) {
                        continue;
                    }
                    if (strlen($msg['body']) > 200 || preg_match('/[\x00-\x1f\x7f]/', $msg['body'])) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
                        error_log('Convers message exceeds the supported wire limit.');
                        continue;
                    }
                    if ($msg['recipient'] === '') {
                        if ($bridge && $sender['remote']) {
                            CM_FIDO_Packet_Chat::bridgeMark($sender['name'], $msg['topic'], $msg['body']);
                        }
                        $link['output'] .= CM_FIDO_Convers_Codec::record('CMSG', [$sender['name'], (string) $reverse[$msg['topic']], $msg['body']]);
                    } else {
                        $targets = array_filter($link['users'], static fn(array $u): bool => $u['actor'] === $msg['recipient']);
                        if (count($targets) === 1) {
                            if ($bridge && $sender['remote']) {
                                CM_FIDO_Packet_Chat::bridgeMark($sender['name'], $msg['topic'], $msg['body'], reset($targets)['name']);
                            }
                            $link['output'] .= CM_FIDO_Convers_Codec::record('UMSG', [$sender['name'], reset($targets)['name'], $msg['body']]);
                        }
                    }
                }
            }
            if (strlen($link['output']) > 32768) {
                throw new RuntimeException('output limit exceeded');
            }
            if ($link['output'] !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use nonblocking Convers sockets and preserve partial sends.
                $sent = @fwrite($sock, $link['output']);
                if ($sent === false) {
                    throw new RuntimeException('socket write failed');
                }
                $link['output'] = substr($link['output'], $sent);
            }
        } catch (Throwable $e) {
            $link['failure'] = $e->getMessage();
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
            error_log('Convers peer ' . $key . ': ' . $link['failure']);
            foreach ($link['users'] as $user) {
                CM_FIDO_Packet_Chat::leave($user['session']);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use nonblocking Convers sockets and preserve partial sends.
            fclose($link['socket']);
            $link['socket'] = null;
            $link['users'] = $link['local'] = [];
            $link['output'] = '';
            $link['state'] = 'disconnected';
            $link['remote'] = '';
            $link['retry'] = $now + 30;
        }
    }
    unset($link);
    if ($now >= $nextPresence) {
        $nextPresence = $now + 15;
    }
    if ($now >= $nextStatus) {
        $status = [];
        foreach ($links as $key => $link) {
            $status[$key] = ['state' => $link['state'], 'remote' => $link['remote'], 'users' => count($link['users']), 'last_failure' => $link['failure']];
        }
        $temp = $statusPath . '.' . getmypid();
        if (@file_put_contents($temp, json_encode(['updated_at' => gmdate('c'), 'peers' => $status])) !== false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the complete local status snapshot with an atomic rename.
            @rename($temp, $statusPath);
        }
        $nextStatus = $now + 15;
    }
    usleep(250000);
}
