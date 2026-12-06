<?php
/**
 * One-time, dry-run-first cleanup of imported LinBPQ forwarding partners.
 *
 * Run through WP-CLI with:
 *   wp --path=/path/to/wordpress eval-file /path/to/clear_imported_packet_forwarding.php
 * Then repeat with CM_FIDO_CLEAR_IMPORTED_FORWARDING=YES to remove only `bpq:` records.
 */

if (!defined('WP_CLI') || !WP_CLI) {
    fwrite(STDERR, "Run this script through WP-CLI eval-file.\n");
    exit(1);
}

$option_name = 'cm_fido_packet_forwarding_partners';
$partners = get_option($option_name, []);
$partners = is_array($partners) ? $partners : [];
$imported = [];
foreach ($partners as $key => $record) {
    if (is_string($key) && strpos($key, 'bpq:') === 0) {
        $imported[$key] = $record;
    }
}

WP_CLI::log(sprintf('Found %d imported forwarding partner record(s).', count($imported)));
foreach (array_keys($imported) as $key) {
    WP_CLI::log('  ' . $key);
}

if (getenv('CM_FIDO_CLEAR_IMPORTED_FORWARDING') !== 'YES') {
    WP_CLI::warning('Dry run only. Re-run with CM_FIDO_CLEAR_IMPORTED_FORWARDING=YES to remove these bpq: records.');
    return;
}

foreach (array_keys($imported) as $key) {
    unset($partners[$key]);
}

$saved = update_option($option_name, $partners, false);
$verified = get_option($option_name, []);
$remaining = 0;
foreach (is_array($verified) ? $verified : [] as $key => $_record) {
    if (is_string($key) && strpos($key, 'bpq:') === 0) {
        $remaining++;
    }
}

if ($remaining !== 0) {
    WP_CLI::error(sprintf('Cleanup verification failed: %d imported record(s) remain.', $remaining));
}

WP_CLI::success(sprintf('Removed %d imported forwarding partner record(s). Other forwarding partners were retained.', count($imported)));
