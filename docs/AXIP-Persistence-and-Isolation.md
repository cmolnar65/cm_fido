# AX/IP persistence and isolation stages

These stages apply to Port 1 AX/IP and its direct and NET/ROM forwarding paths.
DNS lookups were separated earlier; native child-process verification remains
part of the normal regression checks.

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

### 3a. Bounded IPC framing — implemented

The new FBB IPC codec frames binary-safe events for one peer and one
process-session identity. It limits event and buffer sizes, checks strict
per-direction sequence numbers, and detects truncated input. The codec is not
connected to the live worker and does not start child processes or retire
spool records. See [FBB IPC protocol](FBB-IPC-Protocol.md).

### 3b. Per-peer process supervision — implemented as a standalone building block

The supervisor starts one child transport per peer, uses independent bounded
queues and session identities, and reports backpressure, output, exits, and
protocol errors. It uses nonblocking local pipes and bounded per-peer work.
Stopping attempts a drain, escalates termination, and reports unsent bytes.
A replacement child must be explicitly started after the caller handles
recovery. The supervisor is not yet connected to the live AX/IP or FBB path.

Native process and socket checks must pass on the target system. Future child
workers must open their own WordPress database connections instead of sharing
inherited live connections.

### 3c. Staged-frame handoff contract — standalone first step implemented

The parent-side frame handoff validates child durability claims against the peer,
session, and registered spool IDs. It keeps cleanup under parent control and
bounds pending IDs and session history. It is not connected to live forwarding.
See [FBB IPC protocol](FBB-IPC-Protocol.md) for its contract and limits.

### 3d. Child-side frame handler — standalone step implemented

The child-side adapter validates staged frame inputs, calls a receiver-shaped
callback, and emits bounded durable-ID replies with backpressure. Its regression
exercises the parent handoff and IPC codec. It is not yet a running FBB child
and is not connected to live forwarding. See [FBB IPC protocol](FBB-IPC-Protocol.md).

### 3e. Child process stream runtime — standalone step implemented

A bounded runtime joins IPC framing to the child frame handler. An offline
native regression starts supervised child processes with a simulated receiver
callback; no live forwarding or spool operation is changed. See
[FBB IPC protocol](FBB-IPC-Protocol.md).

### 3f. Existing receiver bridge — standalone step implemented

A per-peer child bridge invokes the existing FBB receiver and frames its
application-send requests ahead of durable-frame reports. A fixture exercises
actual receiver greeting/session behavior in isolated storage, including a
native subprocess path with a database stub. It is not connected to live
forwarding and does not resolve uncertain sends or database transactions.
See [FBB IPC protocol](FBB-IPC-Protocol.md).

### 3g. Parent-side ordered dispatch — standalone step implemented

The parent dispatcher gates child durable-frame reports behind earlier
application-send requests, bounds per-peer queues, and fails closed on invalid
or uncertain events. A native fixture connects a real receiver child to the
actual AX.25 link engine without network traffic. It is not wired into the
live worker; queue acceptance and spool cleanup remain non-atomic across a
crash. See [FBB IPC protocol](FBB-IPC-Protocol.md).

### 3h. WordPress receiver-child entry point — implemented, not live

A CLI entry point starts a fresh PHP process, loads WordPress independently,
and runs the existing receiver bridge and IPC runtime. A native regression
uses a temporary WordPress fixture and stub database. The entry point is not
connected to the live worker and requires exclusive peer-session ownership.
See [FBB IPC protocol](FBB-IPC-Protocol.md).

### 3i. Per-peer receiver coordinator — standalone integration implemented

The coordinator connects child supervision, frame submission, parent event
dispatch, and per-peer failure handling. It reserves each frame ID within the
coordinator and retains staged records on stop or failure. Native regression
uses the real child entry point with a WordPress fixture and stub database.
It is not wired into live forwarding, does not clean spool records, and does
not implement durable ownership or uncertain-send recovery. See
[FBB IPC protocol](FBB-IPC-Protocol.md).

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

**Tools → FBB Recovery** is available to WordPress administrators. It displays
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

### 3l. Live receiver ownership and durable frame handoff — implemented

The existing live AX/IP receiver now uses the database checkpoint and claim
path for direct, reverse, and NET/ROM receive calls. It claims a staged frame
before processing it, holds the peer ownership lock while a receive session is
active, and leaves the claim unresolved when a checkpoint, database write, or
spool cleanup fails. It marks a claim complete only after the receiver state is
saved and the original spool record is successfully removed.

The live receiver writes send intents before invoking the existing
all-or-nothing send callback. A positive result means local link queue
acceptance only. A false result records that no bytes were accepted. An
exception or failed outcome write remains uncertain and blocks replay. The
outbound FBB child/coordinator path remains a later architecture step; this
change does not replace AX.25 link ownership or claim remote acceptance.

### 3m. Isolated FBB child path — later architecture work

The bounded IPC runtime and WordPress receiver-child remain available for a
later migration of application-session work out of the live worker. The live
receiver recovery records documented above do not mean that all outbound FBB
sessions have moved behind the child boundary. A future migration must preserve
direct, reverse, and NET/ROM behavior, keep AX.25 link and transmission
ownership in the parent, and coordinate child startup, shutdown, restart, and
backpressure.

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

Detect relevant saved configuration changes without blocking packet handling.
Apply peer-local changes independently where safe; for listener or other
changes requiring a worker restart, show the pending state and coordinate a
safe drain and restart through the service. Handle unavailable supervisors,
failed reloads, repeated saves, rollback, and workers that are disabled or
stopped. Cover Port 1 MAPs and listener settings as well as the other settings
that the worker reads at startup.

Test saves with idle and active sessions, changes to multiple peers, failed
binds, delayed writes, service restart, and sysop-visible status.

## 5. Native and operational verification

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
