#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-mail-wire.php';
require_once __DIR__ . '/class-cm-fido-isp-pop.php';

function cm_fido_isp_collect(array $config): string
{
    global $wpdb;
    $host = $config['host'];
    $name = $config['user'];
    $pass = $config['password'];
    $port = CM_FIDO_ISP_Settings::port('pop', $config);
    $delete = !empty($config['delete']);

    $receipts = CM_FIDO_ISP_Mail::receipts_table();
    $pop = new CM_FIDO_ISP_POP($host, $port);
    $pop->login($name, $pass);
    $imported = $skipped = $unmapped = $removed = $count = $retried = 0;
    $deadline = time() + 35;
    $keys = array_map(static fn(string $uid): string => CM_FIDO_ISP_Mail::receipt_key($host, $port, $name, $uid), $pop->uidls());
    foreach (array_chunk($keys, 250, true) as $batch) {
        $placeholders = implode(',', array_fill(0, count($batch), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $seen = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The list contains one generated %s placeholder per receipt key.
            "SELECT bid_key,recipient_id,recipient_packet_id,retry_after FROM %i WHERE bid_key IN ({$placeholders})", array_merge([$receipts], array_values($batch))
        ), OBJECT_K);
        if (!is_array($seen) || $wpdb->last_error !== '') {
            throw new RuntimeException('Could not read the ISP receipt table.');
        }
        foreach ($batch as $number => $bid) {
            if ($count >= 25 || time() >= $deadline) {
                break 2;
            }
            $owner = $seen[$bid]->recipient_id ?? null;
            $packetOwner = (int)($seen[$bid]->recipient_packet_id ?? 0);
            $retry = (int) ($seen[$bid]->retry_after ?? 0);
            if ($owner !== null && ($retry === 0 || $retry > time())) {
                // Confirmed deliveries alone may be deleted; unresolved and unsupported copies remain upstream.
                $dedicated = empty($config['shared']) ? CM_FIDO_ISP_Settings::route($config, []) : null;
                if ($delete && ((int) $owner > 0 || $packetOwner)
                    && (!empty($config['shared']) || ((int) ($dedicated['user_id'] ?? 0) === (int) $owner
                        && (int)($dedicated['packet_id'] ?? 0) === $packetOwner))
                    && $pop->delete($number)) {
                    ++$removed;
                    ++$count;
                }
                continue;
            }

            // Reserve most of each poll for fresh mail, even with a large unresolved backlog.
            if ($retry > 0 && $retried >= 5) {
                continue;
            }
            if ($retry > 0) {
                ++$retried;
            }
            ++$count;
            $size = $pop->size($number);
            if ($size === null) {
                continue;
            }
            $message = null;
            if ($size <= CM_FIDO_ISP_Mail::MAX_WIRE) {
                $wire = $pop->retrieve($number, CM_FIDO_ISP_Mail::MAX_WIRE);
                if ($wire === null) {
                    continue;
                }
                $message = CM_FIDO_Mail_Wire::decode_isp($wire);
            }
            $recipient = $message !== null ? CM_FIDO_ISP_Settings::route($config, $message[2]) : null;
            if ($message === null || $recipient === null) {
                // Unmapped messages are retried hourly, without holding up later deliveries.
                $next = $message === null ? 0 : time() + HOUR_IN_SECONDS;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Perform conditional delivery transitions against the shared mail queue without stale state.
                if ($wpdb->query($wpdb->prepare(
                    'INSERT INTO %i (bid_key, recipient_id, retry_after) VALUES (%s,0,%d)
                     ON DUPLICATE KEY UPDATE retry_after=IF(recipient_id=0 AND recipient_packet_id=0,VALUES(retry_after),retry_after)',
                    $receipts, $bid, $next
                )) === false) {
                    throw new RuntimeException('Could not record an unresolved or unsupported ISP message.');
                }
                if ($message === null) {
                    ++$skipped;
                } else {
                    ++$unmapped;
                }
                continue;
            }

            [$subject, $body, $headers, $files] = $message;
            $user = (int) $recipient['user_id'];
            $packet = (int)($recipient['packet_id'] ?? 0);
            $from = trim($headers['from'] ?? '');
            if (preg_match('/<([^<>]+)>\s*$/D', $from, $match)) {
                $from = $match[1];
            }
            $from = CM_FIDO_ISP_Mail::address($from) ? $from : 'ISP';
            $packed = CM_FIDO_ISP_Mail::pack($files);
            if ($packed === null || !CM_FIDO_ISP_Mail::import($bid, $recipient, $from, $subject, $body)) {
                throw new RuntimeException('Could not save ISP mail to the packet mailbox.');
            }
            // Keep bytes and owner in the durable receipt before issuing DELE.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Perform conditional delivery transitions against the shared mail queue without stale state.
            if ($wpdb->query($wpdb->prepare(
                'INSERT INTO %i (bid_key,recipient_id,recipient_packet_id,retry_after,attachments) VALUES (%s,%d,%d,0,NULLIF(%s,\'[]\'))
                 ON DUPLICATE KEY UPDATE attachments=IF(recipient_id=0 AND recipient_packet_id=0,VALUES(attachments),attachments),
                   retry_after=IF(recipient_id=0 AND recipient_packet_id=0,0,retry_after),recipient_id=IF(recipient_id=0 AND recipient_packet_id=0,VALUES(recipient_id),recipient_id),
                   recipient_packet_id=IF(recipient_id=0 AND recipient_packet_id=0,VALUES(recipient_packet_id),recipient_packet_id)',
                $receipts, $bid, $user, $packet, $packed
            )) === false || (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE bid_key=%s AND recipient_id=%d AND recipient_packet_id=%d', $receipts, $bid, $user, $packet
            )) !== 1) {
                throw new RuntimeException('Could not confirm the ISP receipt.');
            }
            if ($files && class_exists('CM_FIDO_Mail_Policy') && !empty(CM_FIDO_Mail_Policy::settings()['scan'])) {
                wp_schedule_single_event(time()+5,'cm_fido_mail_scan',[$bid,$user,$packet]);
            }
            ++$imported;
            if ($delete && $pop->delete($number)) {
                ++$removed;
            }
        }
    }
    $pop->quit();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Perform conditional delivery transitions against the shared mail queue without stale state.
    $wpdb->query($wpdb->prepare(
        "UPDATE %i r SET attachments=NULL WHERE r.attachments IS NOT NULL AND (r.recipient_id>0 OR r.recipient_packet_id>0)
         AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.bid_key=r.bid_key AND m.source_bbs='ISP') LIMIT 100",
        $receipts, CM_FIDO_Packet_Bulletins::deferred_table()
    ));
    fprintf(STDOUT, '%s', "Provider POP3S poll completed. Imported={$imported} unsupported={$skipped} unmatched={$unmapped} removed={$removed}\n");
    return 'completed';
}

function cm_fido_isp_send(array $config): string
{
    global $wpdb;
    $host = $config['host'];
    $user = $config['user'];
    $pass = $config['password'];
    $from = $config['from'];
    $mode = $config['tls'];
    $port = CM_FIDO_ISP_Settings::port('smtp', $config);
    $hadDeliveryErrors = false;
    foreach (['Exception', 'PHPMailer', 'SMTP'] as $name) {
        $library = ABSPATH . WPINC . '/PHPMailer/' . $name . '.php';
        if (!is_readable($library)) {
            throw new RuntimeException('WordPress PHPMailer dependency is unavailable.');
        }
        require_once $library;
    }
    $table = CM_FIDO_ISP_Mail::table();
    $now = time();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE state='queued' AND next_attempt<=%d ORDER BY next_attempt,id LIMIT 5", $table, $now
    ));
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('Could not read ISP outbound mail queue.');
    }
    foreach ($rows as $row) {
        if (!CM_FIDO_ISP_Mail::address($row->recipient)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update($table, ['state' => 'failed'], ['id' => (int) $row->id, 'state' => 'queued']);
            continue;
        }
        $where = ['id' => (int) $row->id, 'state' => 'queued', 'attempts' => (int) $row->attempts];
        if (CM_FIDO_ISP_Mail::allowed((int) $row->user_id, (int)($row->packet_id ?? 0)) !== $row->callsign) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update($table, ['state' => 'blocked', 'body' => '', 'attachments' => null], $where);
            continue;
        }
        $attempt = (int) $row->attempts + 1;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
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
            // The provider-authorized From is unchanged; a mapped alias receives replies.
            foreach ((array) ($config['reply_routes'] ?? []) as $alias => $call) {
                if ($call === $row->callsign && CM_FIDO_ISP_Mail::address((string) $alias)) {
                    $mailer->addReplyTo($alias);
                    break;
                }
            }
            $mailer->Subject = $row->subject;
            $mailer->Body = $row->body;
            $files = CM_FIDO_ISP_Mail::unpack($row->attachments ?? null);
            if ($files === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Perform conditional delivery transitions against the shared mail queue without stale state.
                $wpdb->update($table, ['state' => 'failed'], $where);
                $hadDeliveryErrors = true;
                continue;
            }
            foreach ($files as $file) {
                $mailer->addStringAttachment($file['data'], $file['name'], 'base64', 'application/octet-stream');
            }
            $mailer->send();
        } catch (PHPMailer\PHPMailer\Exception $error) {
            $hadDeliveryErrors = true;
            $code = (int) ($mailer->getSMTPInstance()->getError()['smtp_code'] ?? 0);
            if (($code >= 500 && $code < 600) || $attempt >= 6) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update($table, ['state' => 'failed'], $where);
                fprintf(STDOUT, '%s', "Provider SMTP submission failed. Queue ID={$row->id}\n");
            } else {
                fprintf(STDOUT, '%s', "Provider SMTP submission deferred. Queue ID={$row->id}\n");
            }
            continue;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        if ($wpdb->update($table, ['state' => 'sent', 'attachments' => null], $where) !== 1) {
            throw new RuntimeException('Provider accepted mail but the delivery status could not be saved.');
        }
        fprintf(STDOUT, '%s', "Provider SMTP accepted queue ID={$row->id}\n");
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM %i WHERE state IN ('sent','blocked','failed') AND created_at<%d LIMIT 500",
        $table, $now - 30 * DAY_IN_SECONDS
    ));
    return $hadDeliveryErrors ? 'delivery_errors' : 'completed';
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-isp-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$root = $options['wp-path'] ?? getenv('WP_ROOT');
if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fprintf(STDERR, '%s', "A valid WordPress root is required.\n");
    exit(1);
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$host = getenv('WP_SERVER_NAME') ?: 'localhost';
$_SERVER += ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/', 'SERVER_PORT' => '443', 'HTTPS' => 'on'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress reads this bootstrap constant before loading themes.
define('WP_USE_THEMES', false);
require rtrim($root, '/') . '/wp-load.php';
if (!class_exists('CM_FIDO_ISP_Mail')) {
    fprintf(STDERR, '%s', "Anything Goes BBS is unavailable.\n");
    exit(1);
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$config = CM_FIDO_ISP_Settings::workerConfig();
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$results = ['pop' => 'disabled', 'smtp' => 'disabled'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$ready = [];
if (!empty($settings['enable_packet_mail']) && !empty($config['enabled'])) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach (['smtp', 'pop'] as $direction) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $section = $config[$direction] ?? [];
        if (empty($section['enabled'])) {
            continue;
        }
        if (CM_FIDO_ISP_Settings::ready($direction, $section)) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $ready[$direction] = $section;
        } else {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $results[$direction] = 'needs_configuration';
            fprintf(STDOUT, '%s', "ISP {$direction} skipped. Check its provider settings and packet profile.\n");
        }
    }
}
if ($ready === []) {
    CM_FIDO_ISP_Settings::recordRun($results);
    exit;
}

global $wpdb;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$lock = 'cm_fido_isp_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 40);
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$failed = false;
try {
    CM_FIDO_ISP_Mail::install();
    if (!extension_loaded('openssl') || get_option('cm_fido_isp_version') !== '3') {
        throw new RuntimeException('ISP mail requires PHP CLI OpenSSL and the mail tables.');
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($ready as $direction => $section) {
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $results[$direction] = $direction === 'smtp' ? cm_fido_isp_send($section) : cm_fido_isp_collect($section);
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $results[$direction] = 'failed';
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $message = $error instanceof RuntimeException ? $error->getMessage() : 'Unexpected ISP worker error.';
            fprintf(STDERR, '%s', $message . "\n");
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $failed = true;
        }
    }
} catch (Throwable $error) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach (array_keys($ready) as $direction) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $results[$direction] = 'failed';
    }
    fprintf(STDERR, '%s', "ISP mail could not initialize its tables or TLS support.\n");
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $failed = true;
} finally {
    CM_FIDO_ISP_Settings::recordRun($results);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
}
exit($failed ? 1 : 0);
