<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Publish a bounded stream of AX/IP frame metadata for the Port 2 monitor. */
final class CM_FIDO_AXIP_Monitor
{
    private string $path;
    private string $generation;
    private int $sequence = 0;
    private int $published = -1;
    private int $lastPublish = 0;
    private array $events = [];

    public function __construct(string $path)
    {
        $this->path = $path;
        $this->generation = bin2hex(random_bytes(8));
    }

    public function record(array $frame, bool $tx): void
    {
        $control = (int) ($frame['control'] ?? -1);
        if ($control < 0) {
            return;
        }
        $ui = ($control & 0xEF) === 0x03;
        $information = ($control & 1) === 0;
        $pid = -1;
        if ($ui || $information) {
            $offset = (int) $frame['address_count'] * 7 + 1;
            $raw = (string) $frame['frame'];
            $pid = isset($raw[$offset]) ? ord($raw[$offset]) : -1;
        }
        $seq = ++$this->sequence;
        $this->events[$seq % 128] = [
            'seq' => $seq, 'time' => time(), 'tx' => $tx, 'ui' => $ui,
            'information' => $information, 'control' => $control, 'pid' => $pid,
            'nodes' => $ui && $pid === 0xCF && $frame['destination'] === 'NODES',
            'from' => (string) $frame['source'], 'to' => (string) $frame['destination'],
            'length' => (int) $frame['frame_bytes'],
        ];
    }

    public function publish(): void
    {
        $now = time();
        if ($now === $this->lastPublish || $this->published === $this->sequence) {
            return;
        }
        $this->lastPublish = $now;
        $rows = array_values($this->events);
        usort($rows, static function (array $left, array $right): int {
            return $left['seq'] <=> $right['seq'];
        });
        $json = json_encode(['generation' => $this->generation, 'latest' => $this->sequence, 'events' => $rows]);
        $temporary = $this->path . '.tmp.' . getmypid();
        $mask = umask(0077);
        $written = is_string($json) && @file_put_contents($temporary, $json) !== false;
        umask($mask);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.rename_rename -- Publish the local monitor snapshot atomically with restricted permissions.
        if ($written && @chmod($temporary, 0640) && @rename($temporary, $this->path)) {
            $this->published = $this->sequence;
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Publish the local monitor snapshot atomically with restricted permissions.
            @unlink($temporary);
        }
    }
}
