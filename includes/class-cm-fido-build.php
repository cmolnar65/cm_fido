<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Capture the package once per request or worker lifetime, including across ZIP replacement. */
final class CM_FIDO_Build
{
    public static function read(string $directory): array
    {
        $path = rtrim($directory, '/') . '/build-info.json';
        $raw = is_readable($path) ? file_get_contents($path, false, null, 0, 1024) : false;
        $build = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($build) && is_string($build['id'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $build['id'])
            && is_string($build['revision'] ?? null) && preg_match('/^(?:unknown|[0-9a-f]{12,64}(?:-dirty)?)$/D', $build['revision'])
            ? $build : [];
    }

    public static function current(): array
    {
        static $build = null;
        return $build ??= self::read(CM_FIDO_DIR);
    }

    public static function label(string $version, array $build): string
    {
        if (!$build) return $version . ' (unpackaged or missing build info)';
        $kind = match ($build['channel'] ?? '') {
            'development' => 'dev',
            'release' => 'release',
            default => 'build',
        };
        return $version . ' ' . $kind . ' ' . $build['revision'] . ' / ' . substr($build['id'], 0, 12);
    }

    public static function display(): string
    {
        return self::label(CM_FIDO_VERSION, self::current());
    }

    public static function pluginMeta(array $links, string $file): array
    {
        if ($file === plugin_basename(CM_FIDO_FILE)) {
            $links[] = esc_html(self::display());
        }
        return $links;
    }

    /** Apply after enqueueing so legacy timestamps and bundled library versions share one key. */
    public static function assetUrl($src)
    {
        if (!is_string($src) || !str_contains($src, '/assets/')) return $src;
        $base = set_url_scheme(CM_FIDO_URL . 'assets/', 'https');
        $url = set_url_scheme($src, 'https');
        if (!str_starts_with($url, $base)) return $src;
        $name = substr($url, strlen($base));
        $name = substr($name, 0, strcspn($name, '?#'));
        if (!preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:css|js)$~D', $name)) return $src;
        $build = self::current();
        if ($build) {
            $key = $build['revision'] . '-' . substr($build['id'], 0, 16);
        } else {
            // A direct source checkout has no package fingerprint. Hash only requested assets.
            $path = CM_FIDO_DIR . 'assets/' . $name;
            if (!is_readable($path) || !($hash = hash_file('sha256', $path))) return $src;
            $key = substr($hash, 0, 16);
        }
        return add_query_arg('ver', CM_FIDO_VERSION . '-' . $key, $src);
    }
}
