#!/usr/bin/env php
<?php
/**
 * Read the Fido For WordPress settings from a WordPress installation.
 *
 * Usage:
 *   php test_script/read-config.php
 *   php test_script/read-config.php --wp-path=/path/to/wordpress
 *   WP_ROOT=/path/to/wordpress php test_script/read-config.php --json
 *
 * This script is read-only and prints only the known cm_fido_settings fields.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be run from the command line.\n");
    exit(1);
}

/** Print command help. */
function cm_fido_config_usage(): void
{
    $help = <<<'TXT'
Read Fido For WordPress settings from a WordPress installation.

Usage:
  php test_script/read-config.php [--wp-path=/path/to/wordpress] [--json]

Options:
  --wp-path=PATH   WordPress installation root containing wp-load.php
  --wp-path PATH   Same as above
  --json           Print the settings as formatted JSON
  --help           Show this help

If --wp-path is omitted, WP_ROOT is checked, then the current directory
and the script's parent directories are searched for wp-load.php.
TXT;
    fwrite(STDOUT, $help . "\n");
}

/** Stop with a command-line error. */
function cm_fido_config_fail(string $message, int $exit_code = 1): void
{
    fwrite(STDERR, 'Error: ' . $message . "\n");
    exit($exit_code);
}

/** Return a list of a directory and all of its parents. */
function cm_fido_config_ancestors(string $path): array
{
    $resolved = realpath($path);
    if ($resolved === false || !is_dir($resolved)) {
        return [];
    }

    $directories = [];
    $directory = $resolved;
    while (true) {
        $directories[] = $directory;
        $parent = dirname($directory);
        if ($parent === $directory) {
            break;
        }
        $directory = $parent;
    }
    return $directories;
}

$wp_path = null;
$json_output = false;
$args = $argv;
array_shift($args);

for ($index = 0, $count = count($args); $index < $count; $index++) {
    $argument = $args[$index];
    if ($argument === '--help' || $argument === '-h') {
        cm_fido_config_usage();
        exit(0);
    }
    if ($argument === '--json') {
        $json_output = true;
        continue;
    }
    if (strpos($argument, '--wp-path=') === 0) {
        $wp_path = substr($argument, strlen('--wp-path='));
        continue;
    }
    if ($argument === '--wp-path') {
        if (!isset($args[$index + 1]) || strpos($args[$index + 1], '--') === 0) {
            cm_fido_config_fail('--wp-path requires a directory path.');
        }
        $wp_path = $args[++$index];
        continue;
    }
    cm_fido_config_fail('Unknown option: ' . $argument . "\nRun with --help for usage.");
}

$env_wp_path = getenv('WP_ROOT');
if ($wp_path === null && is_string($env_wp_path) && $env_wp_path !== '') {
    $wp_path = $env_wp_path;
}

if ($wp_path !== null) {
    $wp_root = realpath($wp_path);
    if ($wp_root === false || !is_file($wp_root . DIRECTORY_SEPARATOR . 'wp-load.php')) {
        cm_fido_config_fail('The supplied WordPress path does not contain wp-load.php.');
    }
} else {
    $candidates = array_merge(
        cm_fido_config_ancestors(getcwd() ?: '.'),
        cm_fido_config_ancestors(__DIR__)
    );
    $wp_root = null;
    foreach (array_unique($candidates) as $candidate) {
        if (is_file($candidate . DIRECTORY_SEPARATOR . 'wp-load.php')) {
            $wp_root = $candidate;
            break;
        }
    }
    if ($wp_root === null) {
        cm_fido_config_fail('Could not find wp-load.php. Pass --wp-path or set WP_ROOT.');
    }
}

require_once $wp_root . DIRECTORY_SEPARATOR . 'wp-load.php';
if (!function_exists('get_option')) {
    cm_fido_config_fail('WordPress did not finish loading its Options API.');
}

$raw_settings = get_option('cm_fido_settings', null);
$settings = is_array($raw_settings) ? $raw_settings : [];
$additional_akas = preg_split('/\r\n|\n|\r/', (string) ($settings['additional_akas'] ?? ''));
$additional_akas = array_values(array_filter(array_map('trim', $additional_akas), static function (string $aka): bool {
    return $aka !== '';
}));
$primary_aka = trim((string) ($settings['primary_aka'] ?? ''));
$akas = array_values(array_filter(array_merge([$primary_aka], $additional_akas), static function (string $aka): bool {
    return $aka !== '';
}));
$location = implode(', ', array_filter([
    trim((string) ($settings['location_city'] ?? '')),
    trim((string) ($settings['location_state'] ?? '')),
    trim((string) ($settings['location_country'] ?? '')),
]));

$output = [
    'settings_option' => 'cm_fido_settings',
    'settings_record_present' => is_array($raw_settings),
    'plugin_active' => defined('CM_FIDO_VERSION'),
    'plugin_version' => defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : null,
    'bbs_name' => (string) ($settings['bbs_name'] ?? ''),
    'sysop_name' => (string) ($settings['sysop_name'] ?? ''),
    'primary_aka' => $primary_aka,
    'additional_akas' => $additional_akas,
    'all_local_akas' => $akas,
    'location_city' => (string) ($settings['location_city'] ?? ''),
    'location_state' => (string) ($settings['location_state'] ?? ''),
    'location_country' => (string) ($settings['location_country'] ?? ''),
    'generated_loc' => $location,
    'binkp_hostname' => (string) ($settings['binkp_hostname'] ?? ''),
    'binkp_port' => (int) ($settings['binkp_port'] ?? 24554),
    'binkp_phn' => (string) ($settings['binkp_phn'] ?? ''),
    'ndl_capabilities' => (string) ($settings['ndl_capabilities'] ?? '115200,TCP,BINKP'),
    'wordpress_timezone' => function_exists('wp_timezone_string') ? wp_timezone_string() : '',
];

if ($json_output) {
    $encoded = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        cm_fido_config_fail('Could not encode the settings as JSON.');
    }
    fwrite(STDOUT, $encoded . "\n");
    exit(0);
}

$labels = [
    'settings_option' => 'Settings option',
    'settings_record_present' => 'Settings record present',
    'plugin_active' => 'Plugin active',
    'plugin_version' => 'Plugin version',
    'bbs_name' => 'BBS name',
    'sysop_name' => 'Sysop name',
    'primary_aka' => 'Primary AKA',
    'additional_akas' => 'Additional AKAs',
    'all_local_akas' => 'All local AKAs (ADR)',
    'location_city' => 'City',
    'location_state' => 'State / province',
    'location_country' => 'Country',
    'generated_loc' => 'Generated LOC',
    'binkp_hostname' => 'Inbound BinkP hostname',
    'binkp_port' => 'Inbound BinkP port',
    'binkp_phn' => 'PHN contact value',
    'ndl_capabilities' => 'NDL capabilities',
    'wordpress_timezone' => 'WordPress timezone',
];

foreach ($labels as $key => $label) {
    $value = $output[$key];
    if (is_array($value)) {
        $value = $value ? implode(', ', $value) : '[none]';
    } elseif ($value === null || $value === '') {
        $value = '[not set]';
    } elseif (is_bool($value)) {
        $value = $value ? 'yes' : 'no';
    }
    printf("%-28s %s\n", $label . ':', (string) $value);
}
