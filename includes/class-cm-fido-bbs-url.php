<?php
if (!defined('ABSPATH')) {
    exit;
}

final class CM_FIDO_BBS_URL
{
    public const DEFAULT_SLUG = 'cm-fido';
    private const RULES_OPTION = 'cm_fido_bbs_url_rules';
    private const RULES_VERSION = '2';

    public static function slug(): string
    {
        $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $slug = $settings['bbs_url_slug'] ?? '';
        return self::validSegment($slug) ? $slug : self::DEFAULT_SLUG;
    }

    public static function url(string $path = '', ?string $scheme = null): string
    {
        return home_url('/' . self::slug() . '/' . ltrim($path, '/'), $scheme);
    }

    public static function validateSlug($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $slug = strtolower(trim($value));
        if ($slug === '' || $slug === self::DEFAULT_SLUG) {
            return self::DEFAULT_SLUG;
        }
        if (!self::validSegment($slug)
            || in_array($slug, ['wp-admin', 'wp-content', 'wp-includes', 'wp-json', rest_get_url_prefix(),
                'feed', 'comments', 'embed', 'search', 'author', 'category', 'tag', 'page'], true)
            || ctype_digit($slug) || get_page_by_path($slug, OBJECT, ['page', 'post', 'attachment'])
            || url_to_postid(home_url('/' . $slug . '/'))) {
            return null;
        }
        return $slug;
    }

    private static function validSegment($slug): bool
    {
        return is_string($slug) && strlen($slug) <= 64
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) === 1;
    }

    public static function addRule(string $suffix, string $target): void
    {
        $slug = self::slug();
        $prefix = preg_quote($slug, '#');
        if ($slug !== self::DEFAULT_SLUG) {
            // Retain existing bookmarks. A noncapturing group preserves route capture indices.
            $prefix = '(?:' . $prefix . '|' . preg_quote(self::DEFAULT_SLUG, '#') . ')';
        }
        add_rewrite_rule('^' . $prefix . $suffix, $target, 'top');
    }

    public static function maybeFlushRules(): void
    {
        $signature = self::RULES_VERSION . ':' . self::slug();
        if (get_option(self::RULES_OPTION) !== $signature) {
            flush_rewrite_rules(false);
            update_option(self::RULES_OPTION, $signature, false);
        }
    }
}
