<?php
/** Isolated shared options and temporary state for worker-only regression scripts. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) { exit(1); }

if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
}
if (!class_exists('CM_FIDO_KISS_Port_Settings')) {
    class CM_FIDO_KISS_Port_Settings {
        public static function js8StateDirectory(): string { return CM_FIDO_JS8_STATE_DIR; }
    }
}
if (!defined('CM_FIDO_JS8_STATE_DIR')) {
    define('CM_FIDO_JS8_STATE_DIR', sys_get_temp_dir() . '/js8-worker-fixture-' . bin2hex(random_bytes(8)));
    mkdir(CM_FIDO_JS8_STATE_DIR, 0700);
    register_shutdown_function(static function (): void {
        foreach (glob(CM_FIDO_JS8_STATE_DIR . '/*') ?: [] as $file) {
            if (is_file($file)) { unlink($file); }
        }
        rmdir(CM_FIDO_JS8_STATE_DIR);
    });
}
if (!defined('CM_FIDO_JS8_MESSAGE_LOG_DIR')) {
    define('CM_FIDO_JS8_MESSAGE_LOG_DIR', CM_FIDO_JS8_STATE_DIR);
}
$wpdb = new class {
    public string $options = 'options';
    public string $last_error = '';
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_var(array $prepared): ?string {
        if (!str_starts_with($prepared[0], 'SELECT option_value FROM')) {
            throw new RuntimeException('Unexpected query in worker-only fixture');
        }
        return null;
    }
};
require_once __DIR__ . '/../../includes/class-cm-fido-rf-beacon.php';
require_once __DIR__ . '/../../includes/class-cm-fido-js8-relay-outbox.php';
require_once __DIR__ . '/../../includes/class-cm-fido-js8-tx-queue.php';
