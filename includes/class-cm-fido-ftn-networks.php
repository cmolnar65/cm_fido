<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Address and queued-delivery policy for explicitly isolated FTN zones. */
final class CM_FIDO_FTN_Networks
{
    public static function canonical_aka(string $address, string $default_domain = 'fidonet'): ?string
    {
        if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/D', trim($address), $parts)) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $index) {
            if ((int) ($parts[$index] ?? 0) > 65535) {
                return null;
            }
        }
        $domain = strtolower($parts[5] ?? $default_domain);
        return (int) $parts[1] . ':' . (int) $parts[2] . '/' . (int) $parts[3]
            . (isset($parts[4]) && $parts[4] !== '' ? '.' . (int) $parts[4] : '')
            . ($domain === '' ? '' : '@' . $domain);
    }

    public static function zone(string $aka): int
    {
        return (int) strstr($aka, ':', true);
    }

    public static function numeric(string $aka): string
    {
        return explode('@', $aka, 2)[0];
    }

    /** Infer a domain only for an unqualified address in a configured zone. */
    public static function link_aka(string $address, array $zones): ?string
    {
        $canonical = self::canonical_aka($address);
        if ($canonical === null || str_contains($address, '@')) {
            return $canonical;
        }
        $local = $zones[self::zone($canonical)] ?? '';
        return $local === '' ? $canonical : self::numeric($canonical) . strstr($local, '@');
    }

    /** @return array<int,string> One local AKA per configured isolated zone. */
    public static function configured(array $settings, string $default_domain = 'fidonet'): array
    {
        $zones = [];
        foreach (preg_split('/\r\n|\n|\r/', (string) ($settings['isolated_ftn_akas'] ?? '')) as $line) {
            $aka = self::canonical_aka($line, $default_domain);
            if ($aka !== null && self::zone($aka) > 0) {
                $zones[self::zone($aka)] = $aka;
            }
        }
        return $zones;
    }

    /** Validate the three related identity settings together, before saving any of them. */
    public static function validate(array $settings): ?string
    {
        $primary = self::canonical_aka((string) ($settings['primary_aka'] ?? ''));
        $additional = [];
        foreach (preg_split('/\r\n|\n|\r/', (string) ($settings['additional_akas'] ?? '')) as $line) {
            $aka = self::canonical_aka($line, '');
            if ($aka !== null) {
                $additional[self::numeric($aka)][$aka] = $aka;
            }
        }
        $zones = [];
        foreach (preg_split('/\r\n|\n|\r/', (string) ($settings['isolated_ftn_akas'] ?? '')) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $aka = self::canonical_aka($line, '');
            $zone = self::zone($aka ?? '');
            $matches = $additional[self::numeric($aka ?? '')] ?? [];
            if ($aka === null || $primary === null || $zone === 0 || $zone === self::zone($primary)
                || isset($zones[$zone]) || !$matches || (count($matches) > 1 && !isset($matches[$aka]))) {
                return null;
            }
            if (!str_contains($aka, '@') && count($matches) === 1) {
                $aka = reset($matches);
            }
            $zones[$zone] = $aka;
        }
        return implode("\n", $zones);
    }

    /** Zone zero denotes the existing, unpartitioned FidoNet routing policy. */
    public static function scope(string $aka, array $zones): int
    {
        $zone = self::zone($aka);
        return isset($zones[$zone]) ? $zone : 0;
    }

    /** An old queue row with no assigned AKA can only use the legacy policy. */
    public static function allows_delivery(string $recipient, string $peer, string $message_address, string $origin, array $zones): bool
    {
        $zone = self::scope($recipient, $zones);
        return self::scope($peer, $zones) === $zone
            && ($message_address === '' || self::scope($message_address, $zones) === $zone)
            && $origin === ($zones[$zone] ?? '');
    }
}
