<?php
declare(strict_types=1);

// Run only against a disposable/local WordPress test database. Never point
// CM_FIDO_TEST_WP_ROOT at the production site.
if (PHP_SAPI !== 'cli') exit(1);
$wpRoot = getenv('CM_FIDO_TEST_WP_ROOT');
if (!is_string($wpRoot) || $wpRoot === '' || !is_file(rtrim($wpRoot, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Set CM_FIDO_TEST_WP_ROOT to a local WordPress test installation.\n");
    exit(2);
}
$wpRoot = realpath($wpRoot);
$mode = (string) ($argv[1] ?? 'run');
require_once $wpRoot . '/wp-load.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-recovery-db.php';

function recovery_db_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

if ($mode === '--lock-probe') {
    $peer = (string) ($argv[2] ?? '');
    echo CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer) ? "LOCKED\n" : "BUSY\n";
    if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    exit(0);
}
if ($mode === '--lock-crash-probe') {
    $peer = (string) ($argv[2] ?? '');
    echo CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer) ? "LOCKED\n" : "BUSY\n";
    // Exit without RELEASE_LOCK: closing this helper's DB connection must release ownership.
    exit(0);
}
if ($mode === '--resolve-probe') {
    $peer = (string) ($argv[2] ?? '');
    $record = (string) ($argv[3] ?? '');
    $version = (int) ($argv[4] ?? 0);
    $ok = CM_FIDO_FBB_Recovery_DB::resolve($record, $version, 'confirmed_stored', 'isolated regression', get_current_user_id() ?: 1);
    echo $ok ? "RESOLVED\n" : "BLOCKED\n";
    exit(0);
}
if ($mode === '--resolve-intent-probe') {
    $record = (string) ($argv[2] ?? '');
    $version = (int) ($argv[3] ?? 0);
    $ok = CM_FIDO_FBB_Recovery_DB::resolve($record, $version, 'confirmed_not_sent', 'isolated regression callback reported no send', get_current_user_id() ?: 1);
    echo $ok ? "RESOLVED\n" : "BLOCKED\n";
    exit(0);
}

if (!CM_FIDO_FBB_Recovery_DB::install()) throw new RuntimeException('Could not install recovery table.');
require_once dirname(__DIR__) . '/includes/class-cm-fido-fbb-recovery-admin.php';
function recovery_db_wp_die_handler($message): void { throw new RuntimeException('wp_die'); }
$previousUser = get_current_user_id();
wp_set_current_user(0);
add_filter('wp_die_handler', 'recovery_db_wp_die_handler');
$authorizationBlocked = false;
try { CM_FIDO_FBB_Recovery_Admin::resolve(); }
catch (RuntimeException $error) { $authorizationBlocked = $error->getMessage() === 'wp_die'; }
remove_filter('wp_die_handler', 'recovery_db_wp_die_handler');
wp_set_current_user($previousUser);
recovery_db_check($authorizationBlocked, 'unauthorized WordPress user cannot invoke recovery resolution');
$station = 'FB' . strtoupper(bin2hex(random_bytes(2)));
$peer = $station . '-15';
$peer2 = $station . '-2';
if (CM_FIDO_FBB_Recovery_DB::listPeer($peer) || CM_FIDO_FBB_Recovery_DB::listPeer($peer2)) {
    throw new RuntimeException('Test station in use');
}
$otherSession = bin2hex(random_bytes(16));
$session2 = bin2hex(random_bytes(16));
$session = bin2hex(random_bytes(16));
$frame = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
$table = CM_FIDO_FBB_Recovery_DB::table();
$record = hash('sha256', 'claim:' . $frame);
$intentRecord = hash('sha256', 'intent:' . $peer . ':' . $session . ':1');
$bidRetry = 'FBBRT' . strtoupper(bin2hex(random_bytes(5)));
$bidStored = 'FBBST' . strtoupper(bin2hex(random_bytes(5)));
$bidTable = CM_FIDO_Packet_Bulletins::bids_table();
$quarantineTable = CM_FIDO_Packet_Bulletins::quarantine_table();

try {
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($peer), 'PHP 8.0 database owner lock can be acquired');
    $lockProbe = proc_open([PHP_BINARY, __FILE__, '--lock-probe', $peer], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($lockProbe)) throw new RuntimeException('Could not launch owner-lock subprocess.');
    fclose($pipes[0]); $lockOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    $lockError = (string) stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($lockProbe) === 0 && $lockOutput === 'BUSY', 'a second native process cannot take an active peer owner');
    $otherPeerProbe = proc_open([PHP_BINARY, __FILE__, '--lock-probe', $peer2], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($otherPeerProbe)) throw new RuntimeException('Could not launch independent-peer subprocess.');
    fclose($pipes[0]); $otherPeerOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($otherPeerProbe) === 0 && $otherPeerOutput === 'LOCKED', 'a different peer can acquire its independent owner lock');
    $crashProbe = proc_open([PHP_BINARY, __FILE__, '--lock-crash-probe', $peer2], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($crashProbe)) throw new RuntimeException('Could not launch owner-exit subprocess.');
    fclose($pipes[0]); $crashOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($crashProbe) === 0 && $crashOutput === 'LOCKED', 'helper process can acquire an independent peer owner');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::acquireOwner($peer2), 'database connection exit releases a helper owner lock');
    $otherFrame = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::claim($peer2, $session2, $otherFrame), 'a different peer can claim concurrently');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::beginIntent($peer2, $session2, 1, []), 'independent peer can record a send intent');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::finishIntent($peer2, $session2, 1, true), 'successful local send callback finalizes its intent while owner remains held');
    $sentIntent = null;
    foreach (CM_FIDO_FBB_Recovery_DB::listPeer($peer2) as $candidate) {
        if (($candidate['record_type'] ?? '') === 'intent' && (int) ($candidate['sequence_no'] ?? 0) === 1) $sentIntent = $candidate;
    }
    recovery_db_check(is_array($sentIntent) && $sentIntent['state'] === 'resolved' && $sentIntent['resolution'] === 'accepted_by_link_queue', 'successful callback is recorded as local queue acceptance, not remote delivery');
    $failedFrame = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $wpdb->query('START TRANSACTION READ ONLY');
    try { $writeFailedClosed = !CM_FIDO_FBB_Recovery_DB::claim($peer2, $session2, $failedFrame); }
    finally { $wpdb->query('ROLLBACK'); }
    recovery_db_check($writeFailedClosed, 'database write failure leaves the frame unprocessed');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::claim($peer, $session, $frame), 'first session durably claims a staged frame');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::claim($peer, $session, $frame), 'same owner retry is idempotent');
    recovery_db_check(!CM_FIDO_FBB_Recovery_DB::claim($peer, $otherSession, $frame), 'replacement session cannot take unresolved claim');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $session, 1, [$frame]), 'send intent is recorded before send');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $session, 1, [$frame]), 'same intent request is idempotent');
    recovery_db_check(!CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $otherSession, 2, []), 'uncertain prior send gates the next session');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::saveCheckpoint($peer, ['peer'=>$peer,'phase'=>'fbb','pending_queue_ids'=>[$frame]]), 'checkpoint is stored in the database');
    recovery_db_check((CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer)['pending_queue_ids'][0] ?? '') === $frame, 'checkpoint survives a new store read');
    $wpdb->query('START TRANSACTION READ ONLY');
    try {
        $checkpointRejected = !CM_FIDO_FBB_Recovery_DB::saveCheckpoint($peer, ['peer'=>$peer, 'phase'=>'discard'], true);
    } finally {
        $wpdb->query('ROLLBACK');
    }
    recovery_db_check($checkpointRejected && (CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer, true)['pending_queue_ids'][0] ?? '') === $frame,
        'failed checkpoint update preserves the prior committed pending frame');

    // Deliberately corrupt the isolated test checkpoint; the reader must fail
    // closed and leave the record for sysop review.
    $checkpointId = hash('sha256', 'checkpoint:' . $peer);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Corrupt one isolated regression record.
    $wpdb->update($table, ['payload'=>'{'], ['record_id'=>$checkpointId]);
    $corruptRetained = false;
    try { CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer); } catch (Throwable $error) { $corruptRetained = true; }
    recovery_db_check($corruptRetained, 'corrupt checkpoint is retained and fails closed');

    $blocked = proc_open([PHP_BINARY, __FILE__, '--resolve-probe', $peer, $record, '1'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($blocked)) throw new RuntimeException('Could not launch blocked-resolution subprocess.');
    fclose($pipes[0]); $blockedOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($blocked) === 0 && $blockedOutput === 'BLOCKED', 'sysop resolution cannot race an active receiver');

    CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    foreach ([$bidRetry, $bidStored] as $bidKey) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Isolated synthetic BID reservation.
        recovery_db_check($wpdb->insert($bidTable, ['bid_key'=>$bidKey,'message_type'=>'B','storage_type'=>'incoming','storage_id'=>null,'state'=>'receiving','source_map_peer'=>$peer,'source_bbs'=>'TEST','received_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]) === 1, 'synthetic receiving BID inserted');
    }
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($peer, $bidRetry, 'authorize_retry', 'No inbound storage exists in the isolated regression.', get_current_user_id() ?: 1), 'retry authorization removes only an empty receiving BID');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Isolated synthetic stored quarantine record.
    recovery_db_check($wpdb->insert($quarantineTable, ['message_type'=>'B','bid'=>$bidStored,'reason'=>'test','detail'=>'isolated regression','message_metadata'=>'{}','raw_headers'=>'','raw_message'=>'test','source_map_peer'=>$peer,'source_bbs'=>'TEST','received_at'=>gmdate('Y-m-d H:i:s')]) === 1, 'synthetic quarantine record inserted');
    recovery_db_check(!CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($peer, $bidStored, 'authorize_retry', 'Storage exists, so retry must be refused.', get_current_user_id() ?: 1), 'retry is rejected when matching storage exists');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::resolveReceivingBid($peer, $bidStored, 'confirm_existing_storage', 'Verified matching quarantine record.', get_current_user_id() ?: 1), 'BID ledger reconciles to verified existing storage');
    recovery_db_check(CM_FIDO_FBB_Recovery_DB::resolve($intentRecord,1,'do_not_retry','Awaiting evidence',1), 'operator can hold an unknown send');
    recovery_db_check(!CM_FIDO_FBB_Recovery_DB::resolve($record,1,'retry_authorized','No evidence',1)
        && !CM_FIDO_FBB_Recovery_DB::resolve($intentRecord,1,'confirmed_not_sent','stale',1)
        && !CM_FIDO_FBB_Recovery_DB::canStartReceiver($peer), 'hold gates claims, stale decisions and receiver restart');
    $intentResolution = proc_open([PHP_BINARY, __FILE__, '--resolve-intent-probe', $intentRecord, '2'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($intentResolution)) throw new RuntimeException('Could not launch intent resolution subprocess.');
    fclose($pipes[0]); $intentOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($intentResolution) === 0 && $intentOutput === 'RESOLVED', 'intent must be explicitly reconciled before its frame claim');
    $resolved = proc_open([PHP_BINARY, __FILE__, '--resolve-probe', $peer, $record, '1'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($resolved)) throw new RuntimeException('Could not launch resolution subprocess.');
    fclose($pipes[0]); $resolutionOutput = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    recovery_db_check(proc_close($resolved) === 0 && $resolutionOutput === 'RESOLVED', 'operator resolution is accepted only after active owner exits');
} finally {
    if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer2)) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer2);
    // Remove only the unique test peer's records from the disposable DB.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated test cleanup.
    $wpdb->delete($table, ['peer'=>$peer]);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated test cleanup.
    $wpdb->delete($table, ['peer'=>$peer2]);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated test cleanup.
    $wpdb->delete($bidTable, ['bid_key'=>$bidRetry]);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated test cleanup.
    $wpdb->delete($bidTable, ['bid_key'=>$bidStored]);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated test cleanup.
    $wpdb->delete($quarantineTable, ['bid'=>$bidStored]);
}
