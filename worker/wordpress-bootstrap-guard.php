<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Mark an exit during WordPress startup as a service failure. */
function cm_fido_guard_wordpress_bootstrap(): Closure
{
    $loading = true;
    register_shutdown_function(static function () use (&$loading): void {
        if ($loading) {
            fprintf(STDERR, "WordPress exited before worker startup completed. Check the database and preceding PHP messages.\n");
            exit(1);
        }
    });

    return static function () use (&$loading): void {
        $loading = false;
    };
}

/** Resolve an explicit root, or locate WordPress in the installed plugin's ancestors. */
function cm_fido_worker_wp_root(string $configured = '', ?string $start = null): ?string
{
    if ($configured !== '') {
        $root = realpath($configured);
        return $root !== false && is_file($root . '/wp-load.php') && is_readable($root . '/wp-load.php')
            ? $root : null;
    }
    $root = realpath($start ?? __DIR__);
    while (is_string($root)) {
        if (is_file($root . '/wp-load.php') && is_readable($root . '/wp-load.php')) {
            return $root;
        }
        $parent = dirname($root);
        if ($parent === $root) {
            break;
        }
        $root = $parent;
    }
    return null;
}
