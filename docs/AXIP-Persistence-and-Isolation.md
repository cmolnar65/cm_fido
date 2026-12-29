# AX/IP persistence and isolation stages

## Operator decision guide

| Observation | Next check |
| --- | --- |
| Pending frames rise | Open **Maintenance & Recovery → AX/IP inbound spool**. Check peer, frame class and age. New frames can arrive while a preview is open. Inspect the preview again before starting a batch. |
| Peer has an unresolved claim or send intent | Use **Maintenance & Recovery → FBB recovery**. Match peer, session and BID with **Reports & Logs → Forwarding activity**. Preserve retained evidence while the outcome is uncertain. |
| Peer reports missing NODES | Check the outbound partner row on Packet Routes and the startup pacing flag. See [per-partner timing](AXIP-Rollback.md#independent-broadcast-timing). A local send does not confirm reception. |
| Scripted partner receives the wrong prompt | Check the destination application, enabled partner, MAP, BBS flag and connect script. A direct mailbox SID can precede a scripted `BBS`. Preserve the original session log before changing the script. |
| A direct Port 1 poll stops in `waiting_prompt` after `BBS` | Compare the queue, link and mailbox events in the [direct sign-on journal](#direct-fbb-mailbox-sign-on). |

The [FBB protocol](FBB-IPC-Protocol.md) describes who owns each frame and acknowledgment. A growing spool alone cannot establish that its contents are disposable.

These stages apply to Port 1 AX/IP and its direct and NET/ROM forwarding paths.
DNS lookups were separated earlier; native child-process verification remains
part of the normal regression checks.

### Direct FBB mailbox sign-on

The Port 1 worker records `packet_fbb_outbound_bbs_requested` when it queues
the command. In builds containing `af2f6d6`, `packet_fbb_outbound_bbs_link_sent`
records the link write and `packet_fbb_outbound_bbs_link_acknowledged` records
receipt at the AX.25 layer. A busy acknowledgment can accept the frame and
still indicate Receiver Not Ready. The worker polls at the configured FRACK
interval even with no outstanding information frame. `ax25_remote_ready`
records the return to ready status. `ax25_remote_busy_timeout` records an
unanswered readiness exchange that reached the configured retry limit.

`packet_fbb_outbound_mailbox_ready` records SID and prompt negotiation.
`packet_fbb_reverse_completed` records the end of the receive turn. For a
duplicate-only BPQ B2 block on a direct reverse turn, the worker now sends
`FF` with the `FS` response so the peer can advance or send `FQ`. Watch an
ordinary scheduled poll on the running worker. [Station verification and off-air evidence](development/Anything_Goes_BBS_Development_Handoff_058.md#installed-station-forwarding-checkpoint)

## 1. Protect each forwarding link while it drains

Implemented: after an FBB exchange requests an idle disconnect, Port 1 waits
for that peer's queued and unacknowledged application data to drain. Other
peers are evaluated independently. A link that never receives an
acknowledgment still follows the existing information-timeout recovery.

This stage does not keep a completed direct FBB session permanently connected
and does not create an FBB subprocess.

## 2. Maintain and validate neighbor links

### 2a. Reserve direct FBB handoffs — implemented

When a due direct FBB poll closes an idle link, reserve that MAP through the
DISC/UA transition until its forwarding session takes ownership. The worker
excludes reserved peers from fresh automatic connection attempts. A different
partner sharing the MAP cannot take over the handoff. Active direct sessions
and pending direct cleanup are also reserved; NET/ROM mailbox circuits do not
reserve their neighbor's auto-connect.

Remove a pending handoff if its route becomes unavailable, the poll is no
longer due, its peer is stopped or taken by another application, or the
connection attempt transfers to the FBB session. Existing forwarding schedules
and default link behavior remain unchanged. The reservation is an in-memory
coordination mechanism, not persistent-link management. Any later persistent
link controller must continue applying these exclusions separately from the
existing scheduled-forwarding exclusions.

### 2b. Per-peer policy — implemented

Each Port 1 MAP has a **Maintain link** option, default off. With Port 1
automatic link initiation enabled, opted-in MAPs reconnect independently,
including after a direct forwarding session, while honoring FBB and terminal
reservations and stopped or unavailable transports. A peer's retry attempt
begins after at most 30 seconds or the configured Link retry delay, whichever is
shorter. Within an attempt cycle FRACK and RETRIES retain their configured
meanings.

### 2c. Idle validation and independent recovery — implemented

After 60 seconds without received link activity, an opted-in peer receives an
AX.25 RR(P) supervisory command. A correctly addressed RR/RNR/REJ(F) or
in-sequence I(F) response with a valid acknowledgment completes validation.
The worker uses FRACK and RETRIES for unanswered polls, then closes the
unresponsive link and lets that peer's reconnect policy run. Idle validation
does not run while application data is queued, direct FBB owns the link, or a
terminal reserves it.

Direct FBB exchanges may still intentionally disconnect and reconnect; this
policy does not imply a permanently open FBB application session. NET/ROM
application circuits can use a maintained neighbor link. A remote peer can
disconnect or be unreachable.

Native regression and live testing with compatible remote peers remain
necessary before relying on the new policy operationally.

## 3. Isolate FBB application sessions

### 3a–3i. Supervised receive path

The Port 1 parent starts a bounded receiver pool for direct, reverse, inbound
mailbox and NET/ROM sessions. It owns link states, sockets, transmission,
queue acceptance and spool retirement. Each live child opens its own WordPress
connection and holds the peer lock while processing staged frames. The older
standalone bridge and journal fixtures still exercise the individual IPC
components. See [FBB IPC protocol](FBB-IPC-Protocol.md) for the live sequence.

### 3j. PHP 8.0 database-backed recovery records — implemented

FBB checkpoints, staged-frame claims, and send intents use the WordPress
database in an InnoDB recovery table. The PHP 8.0 path does not require
`fsync()`. Checkpoint writes retain private receiver state in the database;
the sysop page shows a redacted summary and never renders partial message
contents. Staged spool records remain authoritative until the receiver reports
safe handling and spool cleanup succeeds.

A per-peer MySQL/MariaDB connection lock protects an active receiver session.
The lock is held by the live receiver connection and is released when that
process or connection exits. Claims are unique by frame ID across sessions.
A later session cannot take an unresolved claim. Send intents are recorded
before the send callback; a successful callback is recorded only as local link
queue acceptance, never as remote message acceptance. A lost or failed database
write leaves the action blocked or uncertain.

### 3k. Recovery reconciliation and sysop review — implemented

On worker startup and before a fresh Port 1 exchange, the worker marks an
abandoned receive failed under the peer lock. It
discards the old input and protocol replies, releases the session's empty BID
reservations and keeps completed messages eligible for duplicate detection.
The peer can reoffer the missing messages during normal FBB forwarding. This
works for AX/IP and NET/ROM mailboxes, including B1 and B2, without a restart
offset or a change to partner settings.

The journal records `packet_fbb_abandoned_receive_failed` and
`packet_fbb_receive_retry_allowed` for the released BIDs. Verified existing
storage is recorded as `packet_fbb_receive_storage_recovered`. Port 1 tags
each new inbound reservation with its receiver session at the time it is
created. That lets startup release an empty reservation or a later same-peer
offer take it over even if a crash preceded the checkpoint write. Legacy
reservations without a session tag need matching checkpoint or storage
evidence for automatic reconciliation.

Explicit sysop holds and unmatchable records are retained under **FBB
recovery** with state `held`. They have no effect on the new connection's
receiver or replies. The journal records `packet_fbb_recovery_held_for_review`.

**Anything Goes BBS → Maintenance & Recovery → FBB recovery** is available to WordPress administrators. It displays
retained frame claims, checkpoints, send intents, and receiving BIDs without
displaying private checkpoint payloads. The page validates nonce and
`manage_options` authorization. Resolution uses an optimistic record version
and must acquire the peer ownership lock. It refuses checkpoint discard while
receiving BIDs or unresolved frame claims remain, and refuses retry
authorization when a corresponding stored message exists.

An empty receiving BID can be explicitly authorized for retry only after the
storage tables are checked again inside a transaction. A discovered stored
record instead reconciles the BID ledger to that record. Every decision keeps
an audit row with the sysop account and note. No frame cleanup or send replay
happens as a side effect of a sysop resolution.

#### Clear or reprocess an FBB recovery queue

On **FBB Recovery**, filter by peer or leave the peer blank for the entire queue.
Leave **All open records matching the filter, across all pages** selected and
choose **Archive and clear receiver holds** or **Reprocess or retry**. Select
**Preview bulk action** and confirm the preview once. The note
is optional. Select **Checked records on this page** to act on a narrower set.
Use **Include recovery history** to find completed decisions.

Archive includes matching claims, checkpoints and send intents for verified
receiver sessions. A standalone claim can also be archived. If its frame is
absent from the spool and its archive, the preview identifies the missing ID
and the tool archives the ledger record. Separate spool backups remain in
place. Retired frames stay out of replay. A receiving BID remains subject to
its own storage check. For an unclaimed spool ledger entry, Archive records
the decision for the next worker startup.

Confirm reprocessing after verifying the selected sends and storage did not
complete. Receiving BIDs in an all-pages batch are checked against WordPress
storage first. Send decisions run before frame claims and checkpoints. The
worker handles retries through the normal forwarding and receive paths. The
results identify changed records, busy peers and unresolved dependencies.
Use **Delete archived spool files** and choose **Delete from archive** under
**Bulk spool actions** to remove eligible archive files and retain the audit.

#### Schedule queue maintenance

Open **Scheduled queue maintenance** on **FBB Recovery** or **AX/IP inbound
spool**. Both schedules start **Off**. Choose an action, set **Run every
(minutes)** and the minimum age, and save. Leave **Peer** blank to cover every
peer across all pages. Select **Off** and save to cancel future runs. Set up a
regular WordPress Cron runner on sites with little traffic if jobs need to start
close to the displayed UTC time.

- **FBB Recovery** can archive and clear stale receiver holds or release
  stale receiving BIDs that still have no stored message. Uncertain outbound
  deliveries require separate confirmation or the outbound restart policy.
- **AX/IP inbound spool** can archive eligible frames, reprocess verified
  complete messages, or permanently delete eligible archived files. Select the
  deletion authorization when saving a delete schedule. Reprocessing runs when
  the worker is stopped and exclusive spool ownership is available. Archive and
  delete can run in idle slices. Protected frames, stored mail and resolved BIDs
  are outside the deletion scope.

The schedule shows its next and last runs. The spool's **Recent jobs and
rollback** shows progress, skips and completion. The queued spool job uses a
fresh digest-checked manifest on each scheduled run. Editing or turning off the
schedule revokes its authorization for subsequent apply steps.

#### Retry interrupted outbound attempts

Before selecting mail for a Port 1 forwarding poll, the worker requeues
eligible interrupted deliveries for the selected partner and MAP. It checks
that the previous sender released its lock and that the current outbox
message, route and attempt token match. The normal queue offers the original
BID, and a stored remote receipt completes the delivery locally. Malformed,
changed, live and manually resolved attempts stay outside automatic retry.
This scheduled retry applies without a worker restart.

In **Packet Mail → Port 1**, enable **Retry interrupted outbound BIDs on
restart** to return eligible interrupted AX/IP attempts to the forwarding queue
earlier, on startup. The worker first reconciles any recorded remote receipt. It releases
unconfirmed offers, payloads, queued attempts and link acknowledgments for
configured MAPs after checking the old reservation and matching message under
lock. Normal forwarding offers the same BID again. A partner that already
accepted the message can decline the duplicate without receiving the payload.
Resolved attempts, known remote receipts and inbound recovery records are outside
this retry policy. The option defaults off. The journal records each release as
`packet_fbb_outbound_retry_released`.

#### Retire an interrupted receiver from WP-CLI

Use this when the outcome of an old receiver reply is unknown and a fresh
exchange should be allowed. Run as a WordPress administrator. Supply the exact
claimed frame ID or a unique 14-digit UTC frame timestamp followed by a hyphen.
Use the same spool path as the worker if it differs from the default.

```bash
wp --user=cmolnar cm-fido fbb-retire-receiver N2NOV-7 20261227030527-
wp --user=cmolnar cm-fido fbb-retire-receiver N2NOV-7 20261227030527- \
  --apply=PREVIEW_TOKEN --note='Retire the interrupted December 27 receiver and preserve its unknown send outcome.'
```

Review the peer, session, frames and receiving BIDs before applying the token.
The peer must be idle. The command checks the original frames and requires the
claims, any unresolved intent and related checkpoint to refer to the same
interrupted receiver. A changed record or spool file requires a fresh preview.
The private `rx_retirement` report identifies the evidence archive, including
any standalone claim frames absent from the spool. Original frames present in
the spool remain protected and the claims prevent their replay.

The operation leaves the outcome unknown and preserves receiving BID
reservations, stored mail and all outbound attempts. Review any retained
receiving BIDs separately. A new reverse poll uses a fresh session and can
complete on the existing schedule.

#### Request a reverse-only NET/ROM poll from WP-CLI

Run as a packet sysop with an approved terminal profile. Use the Port 1 MAP
callsign, which can include an SSID absent from the forwarding partner name.

```bash
wp --user=cmolnar cm-fido fbb-reverse-poll N2NOV-7
```

The running AX/IP worker admits a single request for an enabled NET/ROM FBB
route with reverse forwarding enabled. It respects the route's allowed times
and link reservations. The request connects to the mapped mailbox directly and
uses standard BBS sign-on. It sends no mail offers and leaves outbound holds
in place. The normal forward schedule remains independent.

CLI success confirms the request was queued. Check `packet_sysop_node_action`
for the worker's response, then look for `packet_fbb_outbound_session_started`
with `reverse_only` true, `reverse_poll` true and `message_queued` false.
`packet_fbb_reverse_completed` confirms that the receive turn finished.

### 3l. Live receiver ownership and durable frame handoff — implemented

The existing live AX/IP receiver now uses the database checkpoint and claim
path for direct, reverse, and NET/ROM receive calls. It claims a staged frame
before processing it, holds the peer ownership lock while a receive session is
active, and leaves the claim unresolved when a checkpoint, database write, or
spool cleanup fails. It marks a claim complete only after the receiver state is
saved and the original spool record is successfully removed.

### 3m. Restart and isolation

Before opening listeners, the worker checks the recovery ledger and the spool.
A child issues a cleanup certificate in the existing claim row only after the
checkpoint and local send outcomes are committed. The certificate binds the
frame ID to the receiver session, spool path and record digest. Under a fresh
maintenance lock the worker checks the current claim and checkpoint, rejects
pending frames and ambiguous sends, and verifies any remaining spool record.
This permits recovery on either side of unlink. A missing file by itself never
authorizes completion. A stored receiving BID can be repaired through the
existing transactional storage check. Audit user zero indicates a worker repair.

Uncertified or inconsistent data stays in place for review. The worker never
injects old I frames into a new sequence space or resends uncertain traffic.
The health panel counts unclaimed and malformed files. Preserve the original
spool for investigation. A confirmed retry still requires a new exchange.

A separate WordPress reader polls configuration, schedules, queue hints and
recovery counts. Up to four additional readers search for initial outbound
messages, checking the route list and transport again before returning a
candidate. Failure defers selection. A dedicated sender performs reservations,
delivery updates and in-session mailbox searches on its own connection. A slow message lookup
therefore need not block a second station. Each reader has a 15-second limit
and a 4 MiB response limit. Hostname resolution never falls back to a blocking
lookup in the parent. Failed lookups retain the previous endpoint and retry
after 10 seconds, doubling up to five minutes.

Spool maintenance yields after 32 entries or a two-millisecond work budget.
Single filesystem operations and administrative WordPress calls can still
delay a tick. Staging must succeed before the
link acknowledges the frame. The parent checks complete writes, flushes
private temporary files, renames them and syncs the file and directory on
PHP versions with fsync support. PHP 8.0 has weaker power-loss guarantees.

### 3n. Native and operational verification — required

Run the PHP 8.0 database recovery regression against a disposable WordPress
database, along with the existing FBB receiver, wire, supervisor, coordinator,
and AX/IP regressions. The database regression covers native subprocess owner
locks, competing claims, duplicate intent requests, uncertain-send gating,
corrupt checkpoints, BID retry authorization, and sysop resolution ordering.
Fixture tests do not establish production database durability or live-peer
behavior. Exercise slow database writes, child failures, restart, duplicate
BIDs, and spool recovery before production reliance. Do not infer remote
message acceptance from an AX.25 acknowledgment.

## 4. Apply saved configuration automatically

The reader checks for a fresh saved configuration every ten seconds.
Per-MAP diagnostics, keepalive and maintenance policy can change in place.
An endpoint change waits for reservations and pending transmissions to drain.
Idle UDP MAPs update independently. New UDP sockets must all bind before
old listeners are released. If a bind fails, correct or revert the saved
settings. The next successful read retries the latest settings.

Node identity, TCP/raw transport, crosslink, gateway and other startup
changes require an idle service replacement. Set CM_FIDO_AXIP_SELF_RESTART=1
only under a supervisor configured for exit 75. Otherwise the worker reports
restart_required and keeps its working configuration. Startup probes cannot
guarantee sockets will still be free after process replacement. An active
Chat link or login can keep the worker draining. Disabling Port 1 waits for
idle and exits. A stopped worker cannot start itself.

Use **Anything Goes BBS → Maintenance & Recovery → FBB recovery** to check the heartbeat, configuration state,
disk usage, DNS state, receiver activity, recovery totals and transfer times.
A heartbeat older than 45 seconds is stale. The loop peak includes the normal
socket wait. An error counter or stale endpoint warrants checking the worker
journal. Resolve ambiguous outcomes only after checking both mailboxes.

## 5. Native and operational verification

Set CM_FIDO_TEST_WP_ROOT to a disposable WordPress installation. The
axip_reconciliation, axip_refresh, axip_reader and axip_endurance regression
scripts exercise interrupted cleanup, bind rollback, WordPress reads and
concurrent receiver turnover. Set `CM_FIDO_AXIP_LOAD_CYCLES` from 3 through 100000 and
`CM_FIDO_AXIP_LOAD_PEERS` from 8 through 32. Each round holds one queue until
the other receivers make progress. The measured receiver tick excludes
socket polling, frame staging and unrelated worker tasks.

Run the PHP regressions on a native Linux PHP installation, including actual
child-process and socket checks. Exercise simultaneous peers and slow DNS,
measure event-loop delays and socket drops, and verify direct FBB and NET/ROM
behavior with consenting test peers. Production tests should distinguish a
local transmission or link acknowledgment from remote message acceptance.

## PHP and process boundaries

The recovery path requires PHP 8.0, WordPress, and an InnoDB-capable WordPress
database. It does not require PHP `fsync()` or a non-PHP runtime. The worker
uses a connection-scoped database lock for active peer ownership. Database
server durability settings and the underlying storage still determine what a
committed transaction survives. A subprocess gets its own WordPress/database
connection and does not share the parent’s AX.25 link state.

## Delivery and recovery on Port 1

The sender reserves an outgoing row or an individual bulletin delivery before
offering it. Each attempt has a random token, transport peer, partner, BID and
body digest. The reservation and recovery row commit together. A database
connection lock prevents concurrent review. The sender checks ownership and
the selected message again before submitting the complete payload.

| Attempt state | Meaning |
| --- | --- |
| offered | Reserved for a proposal. A crash can precede the write. |
| payload | Remote requested the message. Payload submission may have begun. |
| queued | Local queue accepted the complete write. |
| link_ack | The parent observed the connected link and any forwarding circuit drain. |
| remote_ack | FBB accepted the message or reported a duplicate. Only the matching WordPress update remains. |
| resolved | The recorded outcome and outbox change committed together. |

A rapid remote response can precede observation of link drain. Startup retries
only the database update for a matching remote receipt. A missing final response
leaves the token in place even after the normal stale-transfer interval. A
refused local write that accepted zero bytes can return to ready_route. The
worker does not replay an old AX.25 sequence. Review pre-upgrade in-flight
rows separately because they lack attempt tokens.

The supervised worker publishes health and polls for pending sysop actions
through a separate PHP process. It rereads real requests before acting. NTS
alert batches run in their own bounded helper. Mail beacon recipients come
from the configuration reader. The scheduled reader encodes binary columns
for JSON transport. A failed reader leaves the last valid MAP configuration
in place and clears cached mailbox admissions. New mailbox sessions use
approved routes from the last applied snapshot. The normal refresh interval
is ten seconds. Existing sessions retain their original partner settings.

### Supervised application work

The parent runs the link and circuit state machines, connect scripts, schedule,
reverse handoff and spool cleanup. It starts a separate WordPress process for
each outgoing offer session, inbound pickup or interactive login. Incoming MAIL
beacons use at most four concurrent lookups and require endpoint verification
before lookup and before scheduling. Schedule timestamps travel with the
periodic status publication. A crash before publication can lose the latest
poll time. Delivery tokens remain in the database independently.

The application limit is 64 processes including those exiting. Private pipes
carry sequenced requests up to 4 MiB with a 15-second deadline per request.
The sender waits for a parent queue receipt before recording local admission.
Only the parent observes link drain. A timeout, lost pipe or new SABM closes
the old application. Inspect unresolved attempts before retrying. Terminal
traffic stays off the spool. Setting `CM_FIDO_AXIP_FBB_CHILDREN=0` selects
synchronous compatibility behavior for application work.

Startup, explicit sysop commands, log retention and durable frame staging can
still delay the parent. Measure full-loop latency separately from receiver
service time. Size the database connection limit and memory budget for
concurrent senders, logins, readers and receivers.

## Repeating the isolated tests

Use a disposable WordPress database with an administrator at user ID 1. Run
the following commands from the repository with CM_FIDO_TEST_WP_ROOT set.

```sh
php test_script/axip_application_regression.php
php test_script/axip_outbound_recovery_regression.php
php test_script/axip_review_regression.php
php test_script/axip_transport_fault_regression.php
CM_FIDO_AXIP_LOAD_PEERS=32 CM_FIDO_AXIP_LOAD_CYCLES=313 php test_script/axip_endurance_regression.php
```

The last command exercises 10,016 receiver sessions. It starts a fresh PHP
receiver for each session and uses staged BBS and FF frames. It does not
exercise 10,016 socket reconnects. Run a separate continuous 24-hour soak
including network loss, multiple mailbox payload types and storage faults
before claiming long-duration reliability. The transport test uses loopback
TCP and synthetic raw MAP checks. It advances idle timers in one-minute steps
over a virtual day with 32 peers, drops validation responses and performs
11,520 synthetic link reconnects. The outbound test kills a sender holding a
database lock at the offer, payload, local queue and link drain boundaries.
The application test holds one row lock while a second peer completes a
reverse turn, then checks interrupted delivery and stale writes.

For the separate IPv4 protocol 93 worker probe, use a disposable database
reachable by Unix socket. The probe refuses to run with other network
interfaces present. It checks UA, BBS greeting, FQ, FCS and recovery records.

```sh
unshare --user --map-root-user --net sh -c 'ip link set lo up && php test_script/axip_raw_loopback.php'
```

Loopback cannot establish external interoperability or long-duration behavior.

## 6. Mixed forwarding turns and inbound spool maintenance

A partner can return FS and start a new proposal in the same information
frame. The supervised sender commits the outbound reply and returns the
unconsumed suffix. The parent passes it and any queued frames to the reverse
receiver in order. It sends no redundant FF when the partner has started
sending. The mixed frame keeps its original queue ID until receiver cleanup.
Reverse reception requires an eligible reverse route. The parent retires
MBL sign-on IDs only after accepting its local SID write. A recognized node
banner from an abandoned sign-on goes to the private archive.

Configured application calls are checked before unused local SSIDs.
An empty SABM to an unused local SSID produces an
`axip_unassigned_application` event. A separately verified UDP or raw MAP
alias can use a terminal session without resetting the configured node link.
Inspect `axip_unowned_netrom` and `axip_netrom_control_retained` for unmatched
circuits, unusual ACK bytes or short RTT signatures. Recognition alone does
not authorize discarding network data.

### Reviewing a historical queue

Use **Anything Goes BBS → Maintenance & Recovery → AX/IP inbound spool** with administrator access. The page reads the
default directory `/var/lib/cm-fido-packet/ax25-inbound`. It shows frame age,
MAP and wire calls, classification, recovery holds and the number of proposal
BIDs with matching storage. A stored BID does not certify a whole frame.
The worker still reconciles certified claims and interrupted stored BIDs at
startup. Use **Anything Goes BBS → Maintenance & Recovery → FBB recovery** for unresolved delivery decisions.

For a read-only inventory run the following as the worker account from the
plugin directory. Adjust both paths for a custom installation. Standard
output contains one JSON object per frame and standard error reports counts.
Protect the report because it contains callsigns and queue IDs.

```sh
umask 077
php worker/cm-fido-axip-inventory.php --wp-path=/var/www/wordpress \
  --spool=/var/lib/cm-fido-packet/ax25-inbound > "$HOME/axip-review.jsonl"
```

#### Background spool maintenance

Back up the database and the entire spool, including hidden directories.
Use the current worker and plugin together. WordPress, the worker and the
optional maintenance CLI need the same account and a private local spool
with reliable directory locking. The worker now takes an exclusive lock for
its lifetime. A second worker or an offline writer cannot take over.

1. Open **Anything Goes BBS → Maintenance & Recovery → AX/IP inbound spool → Background spool maintenance**. Choose
   archive, restore or message recovery. Optional filters take exact values
   from the inventory, including the full MAP with SSID, classification,
   status, reason and session ID. Age counts whole days. The date uses UTC.
2. Choose **Queue preview**. WP-Cron scans the historical records in the
   background. **Inspect inventory** shows the underlying unfiltered
   inventory in pages of 50. Only the filtered plan can be approved.
   Review the eligible count and reasons. Cancel to change the scope.
3. The initiating administrator has 30 minutes to approve. **When idle**
   lets the parent make up to ten moves per slice between transfers. The
   parent checks its time budget between files. **Worker stopped** waits
   for exclusive offline access. Neither mode stops systemd. Approved jobs
   expire after one hour. Cancellation leaves completed work intact.
4. Recheck skips and recovery holds. **Recent jobs and rollback** offers
   a restore preview for the unchanged files archived by a job. A restored
   record stays out of future bulk archive selections. There is no
   automatic purge. Recovery leaves every source frame in place and writes
   real messages through the receiver. File rollback cannot undo storage,
   delivery or forwarding.

WP-Cron needs site traffic or a system scheduler. On installations without
WP-Cron, run this command as the worker account after queuing a preview and
again after approval. It only processes an existing request. If the
worker is busy or offline access is required, check progress and run it
again when the lock is available.

```sh
php worker/cm-fido-axip-maintenance.php --wp-path=/var/www/wordpress \
  --spool=/var/lib/cm-fido-packet/ax25-inbound
```

The private `.maintenance` directory contains the current job, inventory,
approved file digests, progress, cancellation markers, history and result
logs. Protect this metadata and monitor available disk space. Message
bodies stay in the source records or the normal message store. Archived
files use the existing `.quarantine` path. The database audit ties moves to
the job. A restart checks the audit before advancing an interrupted move.
Check the original and archive for any uncertain skip. Never remove lock
files or bypass an outstanding recovery claim.

Only unclaimed, unprocessed, unrestored records at least 24 hours old with
recognized whole greetings, menus, mailbox prompts or empty link control
frames qualify for background archiving. A match inside an incomplete
mail session stays protected. Exact stored, published or delivered copies
are reported separately and remain protected. A matching proposal alone
proves neither content nor delivery.

Recovery runs offline only. It requires a complete direct session beginning
with SABM from the exact MAP to a configured local address, distinct times,
successive AX.25 sequence numbers, no gap over 120 seconds and a single
checksummed FA/B1 or FC/B2 transfer with intact binary records, CRC and
sizes. Conflicting offers, restarts, White Pages, fragmented or routed
mail, mixed commands, incomplete transfers and uncertain order stay for
review. Use the live database to check the ledger, route, destination,
sender, title, peer and exact message bytes. Never infer production
delivery from an unrelated test database.

#### Empty the archive in bulk

Under **AX/IP inbound spool → Bulk spool actions**, choose **Delete from
archive** and preview. With no filters, the preview covers eligible archive
files across all pages. Confirm the permanent deletion once. The worker can run
the job between transfers, or you can choose **Worker stopped**. It skips
protected files and rechecks each file and digest before deletion. The report
shows completed and skipped files. A durable
operator audit remains in the recovery ledger. For a reversible first step,
archive pending files or reprocess complete verified messages from the same panel.

#### Offline manual controls

Stop the AX/IP worker before manual archive or restore. Make a backup of the spool
and database first. For an individual frame, use **Archive** or **Restore**.
For bulk maintenance in **Anything Goes BBS → Maintenance & Recovery → AX/IP inbound spool**, use **Pending** to
archive or **Archive** to restore. Enable JavaScript and follow these steps.

1. Choose **All matching files across all pages** or check eligible rows on
   the current page. Optionally narrow by exact MAP callsign (including
   SSID), classification and minimum frame age in days.
2. Choose **Preview matches**. You can preview with the worker running.
   Check the totals by type and the reasons files will stay in place.
   Only unclaimed node banners and empty SABM records at least 24 hours old
   marked as archive candidates qualify for bulk archive. A restored frame
   stays out of later bulk archives. Bulk restore accepts unblocked archived
   records and never replays them.
3. With a backup and the worker stopped, confirm the count once. Keep the
   page open while it moves batches of up to 50 files. Previews expire
   after 30 minutes and are specific to your administrator account.
4. **Stop after current batch** leaves completed moves intact. After a stop,
   error or expired preview, refresh and preview again to work on remaining
   files. Check any skips, then restart the worker if you stopped it.

The CLI alternative for bulk archive is the same inventory command with
`--archive-candidates --actor=ID` using an administrator's numeric user ID.
Recheck all statuses against the actual site database. A separate test
database cannot know whether a production owner or transaction exists.

Moves recheck the digest, ownership, checkpoints, recovery barriers and
pending BIDs. The archive is the private `.quarantine` directory inside the
spool. Existing targets are never replaced. Restoring a frame returns it
for inspection without transmitting it. Archived evidence is retained until
reviewed separately. There is no automatic purge of ambiguous traffic.
