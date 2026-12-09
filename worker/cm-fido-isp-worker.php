#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-mail-wire.php';
require_once __DIR__ . '/class-cm-fido-isp-pop.php';

function cm_fido_isp_host(string $host): bool
{
    return (bool) preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/iD', $host);
}

function cm_fido_isp_port(string $variable, int $default): int
{
    $value = getenv($variable);
    $port = $value === false || $value === '' ? $default : filter_var($value, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($port === false) {
        throw new RuntimeException('Invalid provider TCP port.');
    }
    return $port;
}

function cm_fido_isp_collect(string $host): void
{
    global $wpdb;
    $name = (string) getenv('ISP_POP_USER');
    $pass = (string) getenv('ISP_POP_PASSWORD');
    $call = strtoupper(trim((string) getenv('ISP_POP_RECIPIENT')));
    $port = cm_fido_isp_port('ISP_POP_PORT', 995);
    $delete = getenv('ISP_POP_DELETE') === '1';

    $recipient = CM_FIDO_Packet_Users::resolve_personal_recipient($call);
    $user = (int) $recipient['user_id'];
    $profile = $user > 0 ? CM_FIDO_Packet_Users::terminal_profile($user) : null;
    if (!cm_fido_isp_host($host) || $name === '' || $pass === '' || !$profile || empty($profile->permit_email)
        || $recipient['status'] !== 'approved' || $call !== $profile->callsign) {
        throw new RuntimeException('Check the provider POP3S settings and approved recipient profile.');
    }

    $receipts = CM_FIDO_ISP_Mail::receipts_table();
    $pop = new CM_FIDO_ISP_POP($host, $port);
    $pop->login($name, $pass);
    $imported = $skipped = $removed = $count = 0;
    $deadline = time() + 35;
    $keys = array_map(static fn(string $uid): string => CM_FIDO_ISP_Mail::receipt_key($host, $port, $name, $uid), $pop->uidls());
    foreach (array_chunk($keys, 250, true) as $batch) {
        $placeholders = implode(',', array_fill(0, count($batch), '%s'));
        $seen = $wpdb->get_results($wpdb->prepare(
            "SELECT bid_key,recipient_id FROM {$receipts} WHERE bid_key IN ({$placeholders})", array_values($batch)
        ), OBJECT_K);
        if (!is_array($seen) || $wpdb->last_error !== '') {
            throw new RuntimeException('Could not read the ISP receipt table.');
        }
        foreach ($batch as $number => $bid) {
            if ($count >= 25 || time() >= $deadline) {
                break 2;
            }
            $owner = $seen[$bid]->recipient_id ?? null;
            if ($owner !== null) {
                if ($delete && (int) $owner === $user && $pop->delete($number)) {
                    ++$removed;
                    ++$count;
                }
                continue;
            }

            ++$count;
            $size = $pop->size($number);
            if ($size === null) {
                continue;
            }
            $message = null;
            if ($size <= CM_FIDO_ISP_Mail::MAX_BYTES) {
                $wire = $pop->retrieve($number, CM_FIDO_ISP_Mail::MAX_BYTES);
                if ($wire === null) {
                    continue;
                }
                $message = CM_FIDO_Mail_Wire::decode($wire, true);
            }
            if ($message === null) {
                if ($wpdb->insert($receipts, ['bid_key' => $bid, 'recipient_id' => 0]) !== 1) {
                    throw new RuntimeException('Could not record an unsupported ISP message.');
                }
                ++$skipped;
                continue;
            }

            [$subject, $body, $headers] = $message;
            $from = trim($headers['from'] ?? '');
            if (preg_match('/<([^<>]+)>\s*$/D', $from, $match)) {
                $from = $match[1];
            }
            $from = CM_FIDO_ISP_Mail::address($from) ? $from : 'ISP';
            if (!CM_FIDO_ISP_Mail::import($bid, $recipient, $from, $subject, $body)) {
                throw new RuntimeException('Could not save ISP mail to the packet mailbox.');
            }
            if ($wpdb->insert($receipts, ['bid_key' => $bid, 'recipient_id' => $user]) !== 1) {
                throw new RuntimeException('Could not confirm the ISP receipt.');
            }
            ++$imported;
            if ($delete && $pop->delete($number)) {
                ++$removed;
            }
        }
    }
    $pop->quit();
    echo "Provider POP3S poll completed. Imported={$imported} unsupported={$skipped} removed={$removed}\n";
}

function cm_fido_isp_send(string $host): void
{
    global $wpdb;
    $user = (string) getenv('ISP_SMTP_USER');
    $pass = (string) getenv('ISP_SMTP_PASSWORD');
    $from = (string) getenv('ISP_SMTP_FROM');
    $mode = getenv('ISP_SMTP_TLS') ?: 'starttls';
    if (!cm_fido_isp_host($host) || $user === '' || $pass === '' || !CM_FIDO_ISP_Mail::address($from)
        || !in_array($mode, ['starttls', 'implicit'], true)) {
        throw new RuntimeException('Check provider SMTP TLS, credentials, and authorized From address.');
    }
    $port = cm_fido_isp_port('ISP_SMTP_PORT', $mode === 'implicit' ? 465 : 587);
    foreach (['Exception', 'PHPMailer', 'SMTP'] as $name) {
        require_once ABSPATH . WPINC . '/PHPMailer/' . $name . '.php';
    }
    $table = CM_FIDO_ISP_Mail::table();
    $now = time();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table} WHERE state='queued' AND next_attempt<=%d ORDER BY next_attempt,id LIMIT 5", $now
    ));
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('Could not read ISP outbound mail queue.');
    }
    foreach ($rows as $row) {
        if (!CM_FIDO_ISP_Mail::address($row->recipient)) {
            $wpdb->update($table, ['state' => 'failed'], ['id' => (int) $row->id, 'state' => 'queued']);
            continue;
        }
        $where = ['id' => (int) $row->id, 'state' => 'queued', 'attempts' => (int) $row->attempts];
        if (CM_FIDO_ISP_Mail::allowed((int) $row->user_id) !== $row->callsign) {
            $wpdb->update($table, ['state' => 'blocked', 'body' => ''], $where);
            continue;
        }
        $attempt = (int) $row->attempts + 1;
        if ($wpdb->update($table, ['attempts' => $attempt, 'next_attempt' => $now + min(3600, 60 << min(6, $attempt))], $where) !== 1) {
            continue;
        }
        $where['attempts'] = $attempt;
        $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->Port = $port;
        $mailer->SMTPAuth = true;
        $mailer->Username = $user;
        $mailer->Password = $pass;
        $mailer->SMTPSecure = $mode === 'implicit' ? 'ssl' : 'tls';
        $mailer->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]];
        $mailer->Timeout = 12;
        $mailer->CharSet = 'UTF-8';
        $mailer->MessageID = '<cm-fido-isp-' . (int) $row->id . '.' . (int) $row->created_at . '@' . substr(strrchr($from, '@'), 1) . '>';
        try {
            $mailer->setFrom($from, $row->callsign);
            $mailer->addAddress($row->recipient);
            $mailer->Subject = $row->subject;
            $mailer->Body = $row->body;
            $mailer->send();
        } catch (PHPMailer\PHPMailer\Exception $error) {
            $code = (int) ($mailer->getSMTPInstance()->getError()['smtp_code'] ?? 0);
            if (($code >= 500 && $code < 600) || $attempt >= 6) {
                $wpdb->update($table, ['state' => 'failed'], $where);
                echo "Provider SMTP submission failed. Queue ID={$row->id}\n";
            } else {
                echo "Provider SMTP submission deferred. Queue ID={$row->id}\n";
            }
            continue;
        }
        if ($wpdb->update($table, ['state' => 'sent', 'body' => ''], $where) !== 1) {
            throw new RuntimeException('Provider accepted mail but the delivery status could not be saved.');
        }
        echo "Provider SMTP accepted queue ID={$row->id}\n";
    }
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$table} WHERE state IN ('sent','blocked','failed') AND created_at<%d LIMIT 500",
        $now - 30 * DAY_IN_SECONDS
    ));
}

$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-isp-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}
$root = $options['wp-path'] ?? getenv('WP_ROOT');
if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php') || !extension_loaded('openssl')) {
    fwrite(STDERR, "WordPress and the PHP CLI OpenSSL extension are required.\n");
    exit(1);
}
$host = getenv('WP_SERVER_NAME') ?: 'localhost';
$_SERVER += ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/', 'SERVER_PORT' => '443', 'HTTPS' => 'on'];
define('WP_USE_THEMES', false);
require rtrim($root, '/') . '/wp-load.php';
if (!class_exists('CM_FIDO_ISP_Mail')) {
    fwrite(STDERR, "Fido For WordPress is unavailable.\n");
    exit(1);
}
$settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
if (empty($settings['enable_packet_mail'])) {
    exit;
}

CM_FIDO_ISP_Mail::install();
if (get_option('cm_fido_isp_version') !== '1') {
    fwrite(STDERR, "ISP mail tables are unavailable.\n");
    exit(1);
}
global $wpdb;
$lock = 'cm_fido_isp_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 40);
if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
    exit;
}
$failed = false;
try {
    foreach (['ISP_SMTP_HOST' => 'cm_fido_isp_send', 'ISP_POP_HOST' => 'cm_fido_isp_collect'] as $key => $action) {
        $endpoint = getenv($key);
        if (!$endpoint) {
            continue;
        }
        try {
            $action($endpoint);
        } catch (RuntimeException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            $failed = true;
        } catch (Throwable $error) {
            fwrite(STDERR, "Unexpected ISP worker error.\n");
            $failed = true;
        }
    }
} finally {
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
}
exit($failed ? 1 : 0);
