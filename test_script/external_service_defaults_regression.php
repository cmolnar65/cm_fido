<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
$fixtureOptions = [];
$fixtureCron = [];
$fixtureRemote = 0;
$fixtureBlog = 1;
$fixtureAdds = 0;
$fixtureMode = 'normal';
$fixtureMiss = false;
$fixtureDeleted = [];

function get_current_blog_id(): int { return $GLOBALS['fixtureBlog']; }
function get_option($key, $default = false)
{
    if ($key === CM_FIDO_External_Service_Defaults::OPTION && $GLOBALS['fixtureMiss']) {
        return $default;
    }
    return $GLOBALS['fixtureOptions'][$key] ?? $default;
}
function wp_cache_delete($key, $group): bool
{
    $GLOBALS['fixtureDeleted'][] = [$key, $group];
    if ($key === 'notoptions' && $GLOBALS['fixtureMode'] !== 'sticky_missing') {
        $GLOBALS['fixtureMiss'] = false;
    }
    return true;
}
function add_option($key, $value, $unused = '', $autoload = false): bool
{
    $GLOBALS['fixtureAdds']++;
    if ($GLOBALS['fixtureMode'] === 'write_failed') {
        return false;
    }
    if ($GLOBALS['fixtureMode'] === 'concurrent') {
        $GLOBALS['fixtureOptions'][$key] = 'new';
        $GLOBALS['fixtureMiss'] = true;
        return false;
    }
    if (array_key_exists($key, $GLOBALS['fixtureOptions'])) {
        return false;
    }
    $GLOBALS['fixtureOptions'][$key] = $value;
    if ($GLOBALS['fixtureMode'] === 'sticky_missing') {
        $GLOBALS['fixtureMiss'] = true;
    }
    return true;
}
function wp_next_scheduled($hook) { return $GLOBALS['fixtureCron'][$hook]['time'] ?? false; }
function wp_clear_scheduled_hook($hook): void { unset($GLOBALS['fixtureCron'][$hook]); }
function wp_schedule_event($time, $frequency, $hook): bool
{
    $GLOBALS['fixtureCron'][$hook] = compact('time', 'frequency');
    return true;
}
function wp_timezone(): DateTimeZone { return new DateTimeZone('UTC'); }
function wp_remote_get(...$args) { $GLOBALS['fixtureRemote']++; throw new RuntimeException('fixture remote request'); }
function wp_remote_post(...$args) { $GLOBALS['fixtureRemote']++; throw new RuntimeException('fixture remote request'); }

require_once __DIR__ . '/../includes/class-cm-fido-external-service-defaults.php';
require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-settings.php';
require_once __DIR__ . '/../includes/class-cm-fido-nodelist.php';
require_once __DIR__ . '/../includes/class-cm-fido-echomail.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-map-reporter.php';

function verify(bool $pass, string $label): void
{
    if (!$pass) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}
$policy = CM_FIDO_External_Service_Defaults::OPTION;
$nodelist = CM_FIDO_Nodelist::CRON_HOOK;
$backbone = 'cm_fido_refresh_backbone_na';

CM_FIDO_External_Service_Defaults::initialize();
$packet = CM_FIDO_Packet_Mail_Settings::defaults();
verify($fixtureOptions[$policy] === 'new'
    && $packet['report_packet_nodes_map'] === 0 && $packet['report_bpq_chat_map'] === 0,
    'Fresh site opts in to both public maps');
verify(!CM_FIDO_Nodelist::config()['enabled'] && !CM_FIDO_EchoMail::backbone_schedule_enabled(),
    'Fresh site opts in to both catalog schedules');
CM_FIDO_Nodelist::ensure_schedule();
CM_FIDO_EchoMail::schedule_backbone_refresh();
verify($fixtureCron === [], 'No automatic events created on fresh site');
CM_FIDO_Nodelist::scheduled_update();
CM_FIDO_EchoMail::scheduled_backbone_refresh();
$reporter = new CM_FIDO_Packet_Map_Reporter([], 'N0CALL-7', 'N0CALL-4', static function (): void {});
$reporter->tick(time() + 7200, null);
verify($fixtureRemote === 0, 'Disabled scheduled callbacks and missing map flags do not dispatch');
$fixtureOptions['cm_fido_nodelist_schema'] = '1';
CM_FIDO_External_Service_Defaults::initialize();
verify($fixtureOptions[$policy] === 'new', 'Subsequent schema creation/reactivation does not reclassify fresh site');

$fixtureOptions['cm_fido_nodelist_config'] = ['enabled' => 1, 'frequency' => 'weekly', 'weekly_day' => 2];
$fixtureOptions['cm_fido_backbone_schedule_enabled'] = 1;
CM_FIDO_Nodelist::ensure_schedule();
CM_FIDO_EchoMail::schedule_backbone_refresh();
verify($fixtureCron[$nodelist]['frequency'] === 'weekly' && $fixtureCron[$backbone]['frequency'] === 'cm_fido_weekly',
    'Both schedules can be enabled independently');
$fixtureOptions['cm_fido_nodelist_config']['enabled'] = 0;
CM_FIDO_Nodelist::ensure_schedule();
verify(!isset($fixtureCron[$nodelist]) && isset($fixtureCron[$backbone]), 'Disabling Nodelist leaves BACKBONE.NA enabled');
$fixtureOptions['cm_fido_backbone_schedule_enabled'] = 0;
CM_FIDO_EchoMail::schedule_backbone_refresh();
verify(!isset($fixtureCron[$backbone]), 'Disabling BACKBONE.NA removes only its schedule');
try {
    CM_FIDO_EchoMail::refresh_backbone_list();
} catch (RuntimeException $e) {
    verify($e->getMessage() === 'fixture remote request', 'Manual BACKBONE.NA refresh is still callable with schedule disabled');
}
verify($fixtureRemote === 1, 'Only the deliberate manual fixture request reached the HTTP stub');

$fixtureBlog++; // Simulate a separate site/request.
$fixtureOptions = [
    'cm_fido_echomail_db_version' => '4',
    'cm_fido_packet_mail_config' => ['report_bpq_chat_map' => 0, 'report_packet_nodes_map' => 1, 'nodecall' => 'N0CALL-7'],
    'cm_fido_nodelist_config' => ['enabled' => 0, 'frequency' => 'weekly', 'weekly_day' => 2],
];
$fixtureCron = [$backbone => ['frequency' => 'cm_fido_weekly', 'time' => 12345]];
$before = $fixtureOptions;
CM_FIDO_External_Service_Defaults::initialize();
verify($fixtureOptions[$policy] === 'legacy' && array_diff_key($fixtureOptions, [$policy => true]) === $before,
    'Existing installation classified without rewriting saved options');
$packet = array_replace(CM_FIDO_Packet_Mail_Settings::defaults(), $fixtureOptions['cm_fido_packet_mail_config']);
verify($packet['report_bpq_chat_map'] === 0 && $packet['report_packet_nodes_map'] === 1,
    'Explicit legacy on/off map flags retained');
verify(CM_FIDO_Nodelist::config()['enabled'] === 0 && CM_FIDO_Nodelist::config()['frequency'] === 'weekly',
    'Explicit legacy disabled Nodelist and cadence retained');
verify(CM_FIDO_EchoMail::backbone_schedule_enabled(), 'Legacy site retains formerly implicit BACKBONE.NA enabled setting');
CM_FIDO_EchoMail::schedule_backbone_refresh();
verify($fixtureCron[$backbone]['time'] === 12345, 'Existing BACKBONE.NA event timestamp retained');
unset($fixtureOptions['cm_fido_packet_mail_config'], $fixtureOptions['cm_fido_nodelist_config']);
$packet = CM_FIDO_Packet_Mail_Settings::defaults();
verify($packet['report_bpq_chat_map'] === 1 && $packet['report_packet_nodes_map'] === 1
    && CM_FIDO_Nodelist::config()['enabled'] === 1 && CM_FIDO_Nodelist::config()['frequency'] === 'daily',
    'Missing settings on legacy installation retain previous defaults');

// Reproduce the production symptom: durable write succeeds but a stale negative
// cache hides the policy throughout the request. Existing-site defaults must
// not be temporarily disabled and successful activation must not be reported failed.
$fixtureBlog++;
$fixtureMode = 'sticky_missing';
$fixtureMiss = false;
$fixtureOptions = ['cm_fido_settings' => []];
$fixtureCron = [];
$adds = $fixtureAdds;
verify(CM_FIDO_External_Service_Defaults::initialize()
    && $fixtureOptions[$policy] === 'legacy'
    && CM_FIDO_External_Service_Defaults::enabledByDefault() === 1,
    'Successful durable legacy write survives stale read-back in the same request');
verify(CM_FIDO_External_Service_Defaults::initialize() && $fixtureAdds === $adds + 1,
    'Sticky negative cache does not replay successful initialization');
$fixtureBlog++;
$fixtureOptions = [];
verify(CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Confirmed legacy policy does not leak to another site');
$fixtureMiss = false;
verify(CM_FIDO_External_Service_Defaults::initialize()
    && $fixtureOptions[$policy] === 'new'
    && CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Fresh successful write stays opt-in even with sticky negative cache');

$fixtureBlog++;
$fixtureMode = 'normal';
$fixtureMiss = true;
$fixtureOptions = [$policy => 'new', 'cm_fido_settings' => []];
$adds = $fixtureAdds;
verify(CM_FIDO_External_Service_Defaults::initialize()
    && $fixtureAdds === $adds && CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Stale initial miss is refreshed; existing new marker does not become legacy');

$fixtureBlog++;
$fixtureMode = 'concurrent';
$fixtureMiss = false;
$fixtureOptions = ['cm_fido_settings' => []];
verify(CM_FIDO_External_Service_Defaults::initialize()
    && $fixtureOptions[$policy] === 'new'
    && CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Failed add with concurrent valid persisted marker adopts that marker');

$fixtureBlog++;
$fixtureMode = 'write_failed';
$fixtureMiss = false;
$fixtureOptions = ['cm_fido_settings' => []];
verify(!CM_FIDO_External_Service_Defaults::initialize()
    && !isset($fixtureOptions[$policy])
    && CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Real write failure remains fail-closed instead of assuming legacy');
$fixtureMode = 'normal';
verify(CM_FIDO_External_Service_Defaults::initialize() && $fixtureOptions[$policy] === 'legacy',
    'Failed write can retry after database recovers');

$fixtureBlog++;
$fixtureOptions = [$policy => 'malformed', 'cm_fido_settings' => []];
$adds = $fixtureAdds;
verify(!CM_FIDO_External_Service_Defaults::initialize() && $fixtureAdds === $adds
    && $fixtureOptions[$policy] === 'malformed'
    && CM_FIDO_External_Service_Defaults::enabledByDefault() === 0,
    'Malformed policy fails closed without overwriting it');
verify(count(array_filter($fixtureDeleted, static fn($entry) =>
    $entry[1] !== 'options' || !in_array($entry[0], [$policy, 'notoptions'], true))) === 0,
    'Cache refresh touches only the policy and WordPress negative options key');
