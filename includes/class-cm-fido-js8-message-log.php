<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-radio-archive.php';

/** Private, independent JS8 mailbox diagnostic journal. No radio or database side effects. */
final class CM_FIDO_JS8_Message_Log
{
    private static array $writers = [];
    private static array $failed = [];

    public static function directory(): string
    {
        return defined('CM_FIDO_JS8_MESSAGE_LOG_DIR') ? (string) CM_FIDO_JS8_MESSAGE_LOG_DIR
            : CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/message-log';
    }

    public static function policy(): array
    {
        return ['driver'=>'js8', 'enabled'=>true, 'radio_log_enabled'=>true, 'radio_log_rx'=>true,
            'radio_log_tx'=>true, 'radio_log_content'=>true, 'radio_log_events'=>true,
            'radio_log_days'=>max(1, min(365, (int)(defined('CM_FIDO_JS8_MESSAGE_LOG_DAYS') ? CM_FIDO_JS8_MESSAGE_LOG_DAYS : 30)))];
    }

    public static function maintain(int $now): void
    {
        $cards = [];
        foreach (CM_FIDO_Radio_Archive::files(self::directory()) as $file) {
            if ($file['driver'] === 'js8') {
                $cards[$file['port']] = self::policy();
            }
        }
        CM_FIDO_Radio_Archive::maintain(self::directory(), $cards, $now);
    }

    public static function write(int $port, string $direction, string $stage, int $now, array $data): void
    {
        if ($port < 3 || $port > 255) {
            return;
        }
        try {
            $writer = self::$writers[$port] ??= new CM_FIDO_Radio_Archive($port, 'js8', self::policy(), self::directory());
            $writer->event($direction, $stage, $now, $data);
            $failed = $writer->status()['error'] !== null;
            if ($failed && empty(self::$failed[$port])) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Report private diagnostic failure without RF text.
                error_log('JS8 message processing log unavailable on port ' . $port);
            }
            self::$failed[$port] = $failed;
        } catch (Throwable $error) {
            // Diagnostics must not change mailbox delivery or modem scheduling.
        }
    }

    public static function isMailCommand(string $command): bool
    {
        return preg_match('/\A(?:MSG(?: |$)|QUERY +MSGS?\??(?: |$)|ACK(?: |$))/iD', trim($command)) === 1;
    }

    public static function rxTrace(string $station, string $from, int $utc, string $command): string
    {
        return 'rx-' . hash('sha256', serialize([$station, $from, $utc, trim($command)]));
    }

    /** Only completed API envelopes get content; malformed/incomplete candidates get metadata. */
    public static function inbound(int $port, string $station, array $params, int $now): ?array
    {
        $from = $params['FROM'] ?? '';
        $to = $params['TO'] ?? '';
        $cmd = $params['CMD'] ?? '';
        $text = $params['TEXT'] ?? '';
        if (!is_string($from) || !is_string($to) || !is_string($cmd) || !is_string($text)
            || $station === '' || $to !== $station || $from === $station) {
            return null;
        }
        $cmd = trim($cmd);
        if (!self::isMailCommand($cmd) && !($cmd === 'QUERY' && preg_match('/\bQUERY +MSG\b/i', $text))
            && !($cmd === 'YES' && preg_match('/\bMSG ID\b/i', $text))) {
            return null;
        }
        $utc = is_int($params['UTC'] ?? null) ? $params['UTC'] : 0;
        $data = ['trace_id'=>self::rxTrace($station, $from, $utc, $cmd), 'local'=>$station,
            'from'=>$from, 'to'=>$to, 'command'=>$cmd, 'rf_utc_ms'=>$utc];
        $complete = preg_match('/\s+♢\s*\z/u', $text) === 1;
        if ($complete) {
            $data['text'] = $text;
        }
        self::write($port, 'RX', $complete ? 'rx.complete' : 'rx.incomplete', $now, $data);
        unset($data['text']);
        return $data;
    }

    public static function job(int $port, array $job, string $stage, int $now, string $reason = ''): void
    {
        $command = $job['command'] ?? '';
        if (in_array($job['kind'] ?? '', ['mail-query','mail-ack'], true)) {
            self::write($port, 'TX', $stage, $now, ['trace_id'=>$job['mail']['trace_id'] ?? '',
                'mail_id'=>$job['kind'] === 'mail-ack' ? ($job['id'] ?? '') : '',
                'to'=>$job['mail']['from'] ?? '', 'origin'=>$job['kind'], 'reason'=>$reason, 'status'=>'rf_unconfirmed']);
            return;
        }
        if (!is_string($command) || !self::isMailCommand($command)) {
            return;
        }
        self::write($port, 'TX', $stage, $now, ['trace_id'=>$job['id'] ?? '', 'local'=>$job['station'] ?? $job['operator'] ?? '',
            'from'=>$job['station'] ?? $job['operator'] ?? '', 'operator'=>$job['operator'] ?? '', 'to'=>$job['destination'] ?? '', 'command'=>$command,
            'text'=>$command, 'reason'=>$reason, 'origin'=>$job['kind'] ?? 'station-query',
            'status'=>'rf_unconfirmed']);
    }
}
