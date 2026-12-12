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
