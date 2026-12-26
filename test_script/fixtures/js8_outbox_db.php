<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) { exit(1); }

// In-memory WordPress option with compare-and-swap for the real JS8 outbox.
function wp_json_encode($x) { return json_encode($x); }
function wp_rand($a,$b) { static $n=1000000; return ++$n; }
final class JS8OutboxDB {
    public string $options='options'; public ?string $raw=null;
    public function prepare($sql,...$args) { return [$sql,$args]; }
    public function get_var($q) { return $this->raw; }
    public function query($q) {
        if (str_starts_with($q[0], 'INSERT')) { $this->raw ??= '[]'; return 1; }
        if (str_starts_with($q[0], 'UPDATE')) {
            [$table,$next,$option,$prior]=$q[1];
            if ($this->raw !== $prior) return 0;
            $this->raw=$next; return 1;
        }
        throw new RuntimeException('unexpected query');
    }
}
