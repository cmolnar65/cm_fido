# FBB IPC framing contract

## Entry points and compatibility

The interactive menu is outside the FBB channel. At the terminal node, `BBS` enters packet mail. A BBS-flagged interactive account starts at a prompt. In the supervised AX.25 receiver, a staged `BBS\r` instead invokes the protocol greeting. With local call `KO4YAW-7` the receiver fixture expects exactly `[BPQ-0.1.1.0-B2F]\rde KO4YAW>\r\n`. No menu bytes belong on that channel. An inbound mailbox opened directly by the application can advertise its own route-dependent SID.

Run `php test_script/fbb_receiver_child_bootstrap_regression.php` for the byte-level check. Use the [isolation guide](AXIP-Persistence-and-Isolation.md) to investigate retained frames. Sections describing lower-level adapters specify their individual responsibilities within the live implementation.

## Port 1 live receiver

The long-running AX/IP worker uses one supervised PHP receiver per active
peer, up to 32 children. The parent owns the sockets, AX.25 sequence and
retry state, NET/ROM circuits, outbound forwarder, link queues and spool.
Direct receive, incoming mailbox sessions and reverse turns from outbound
polls use the same pool. The parent handles outgoing offers, responses and
mailbox negotiation. It hands off receiver bytes with the negotiated mode
and routes replies back to the originating link, mailbox or NET/ROM circuit.

The parent starts the receiver entry point with `--live=direct`,
`--live=reverse`, `--live=mailbox` or `--live=pickup`. The last three start
with the greeting already negotiated. The live driver uses the database
receiver directly. The older file bridge and separate journal service
described below remain available for standalone tests. The live receiver
performs its own journal operations under its connection's peer lock.

1. The parent keeps the original spool file and submits one frame per peer
   at a time. The input queue and outstanding IDs share a 256-frame limit.
2. The child claims the ID, parses the input and persists its checkpoint
   before publishing buffered actions. It records an uncertain intent before
   each `send_application` or `pickup`. Only the parent can enqueue bytes or
   start the requested pickup. A blocked queue stalls only this peer.
3. The parent replies `accepted` with the current frame ID after local
   acceptance. The child matches the receipt before resolving the intent.
   This says nothing about remote acceptance. An exception or lost receipt
   leaves the intent uncertain.
4. The child emits `frame_durable` for safe IDs. The parent validates the
   batch, finishes the spool records and returns one `cleaned` receipt per
   successful ID. Only then can the owning child complete each database
   claim. Before reporting durability the child records a cleanup_ready
   resolution on the claimed row with the spool path hash and frame digest.
   Startup can finish interrupted cleanup under the peer lock when the
   certificate, checkpoint and intent ledger agree. Other claims remain
   available for review. No automatic transmission replay is attempted.
5. An ordered `frame_done` contains the current ID and parser phase.
   A partial command may finish its processing turn without retiring its ID.
   `receiver_log` carries an event name only. Malformed replies, failures
   and a 30-second processing timeout stop the affected channel. The parent
   reaps children before releasing reservations. A new owner refuses to
   reset unresolved claims, uncertain sends or partial checkpoints.

Only the child waits synchronously for confirmations. Shutdown leaves
unconfirmed work for review in **Anything Goes BBS → Maintenance & Recovery → FBB recovery**. The parent still
performs disk retirement and outbound claim writes synchronously.
Configuration, queue hints and initial scheduled message searches use
separate WordPress readers in supervised mode.
This protocol does not provide an atomic commit spanning InnoDB, disk and
the remote peer.

## Channel and frame

One codec instance represents one direction pair for one peer and one
process-session identity. Each peer/session requires its own instances in the
parent and child. A supervisor must issue a fresh, lowercase 32-hex-character
session ID whenever it replaces a child. The ID correlates messages; it is not
authentication.

Frames are canonical JSON objects terminated by a single newline. The encoder
produces the following fields:

| Field | Meaning |
| --- | --- |
| `v` | Protocol version, currently integer `1`. |
| `peer` | Uppercase AX.25 peer callsign for this channel. |
| `session` | The channel's 32-character lowercase hexadecimal session ID. |
| `seq` | Per-direction integer sequence, starting at 1. |
| `type` | Lowercase event name: a letter followed by up to 47 lowercase letters, digits, or underscores. |
| `payload` | Canonical base64 encoding of the event's binary payload. |

The parser checks all six fields, identity, canonical JSON and base64, and
the next exact sequence. It rejects missing or extra fields, duplicate JSON
keys, stale sessions, other peers, duplicates, and out-of-order messages. A received
protocol error closes that codec instance. A separate peer's codec is
unaffected.

The framing codec deliberately does not assign application meanings to event
names. The FBB application layer must define an allowlist and validate each
event's contents and state before acting on it. Session IDs are not a
substitute for private local-socket permissions or process ownership.

## Bounds and stream handling

- A decoded event payload is limited to **65,536 bytes**.
- A JSON frame is limited to **90,000 bytes**, excluding the newline.
- Buffered input is limited to **262,144 bytes**.
- Sequence numbers stop at **2,147,483,647** rather than wrapping.

FBB transfers can exceed one IPC event. The application layer must split
large data into bounded events and define its own reassembly and durable
acknowledgment rules. This framing step does not change existing FBB message
size limits.

`encode()` returns bytes for one complete frame. It does not write a stream,
queue output, or handle short writes. The supervisor must retain unsent bytes,
enforce a bounded output queue, and apply backpressure.

The codec also provides `tryEncode()`, which returns `null` without consuming
a sequence number if the supplied byte budget cannot hold the frame.
`bufferedBytes()` reports current input-buffer occupancy for read-side
backpressure.

The stream reader calls `append()` with available bytes, then repeatedly
calls `next()` to consume complete events. `next()` returns one event or
`null` if more bytes are needed. After EOF, the caller must first drain
complete events and then call `finishInput()`; unconsumed or truncated bytes
cause a protocol error. Input cannot resume after EOF, although the other
stream direction may remain open.

Read in bounded chunks and drain events before the input buffer limit is
reached. Oversized or malformed input fails the channel; it must not be
silently truncated. Do not put IPC payload contents in worker logs.

## Child supervision building block

`CM_FIDO_FBB_Child_Supervisor` manages at most 32 child transports, one per
peer. `CM_FIDO_FBB_Native_Child` starts an argv-array command without a
shell and uses nonblocking stdin/stdout pipes. The peer and a new session ID
are appended to the child command. Child stderr is discarded by this adapter;
FBB workers should use structured events without logging message
contents. Both pipes must support nonblocking mode; startup reports which pipe
failed if they do not. Raw `proc_open` pipes may not support PHP's optional
stdio write-buffer tuning, which is not required for the supervisor.

Each peer has an independent **262,144-byte serialized output queue**.
`enqueue()` returns false for a full or stopping queue and does not consume
a sequence number. Each `tick()` performs bounded read/write work and emits
at most 16 decoded messages per peer. Callers must process every returned
event and call `tick()` regularly with a monotonic clock, such as
`hrtime(true) / 1e9`.

`stop()` and `stopAll()` stop accepting work and try to drain queued output.
The supervisor closes child stdin after the queue drains, sends SIGTERM after
three seconds, and SIGKILL after six seconds if the child is still running.
After exit it drains stdout while progress continues; if the pipe is held open
without progress for five seconds it reports `output_truncated`. If child
stdout closes while the process is still running, the supervisor stops writing
more work to it and reports any remaining queued bytes when it exits. The caller
must continue ticking until each `child_exited` event is received.

A `child_exited` event reports the peer, session, exit code or signal,
reason, bytes still queued in the supervisor, and whether output was truncated.
Bytes already handed to the operating-system pipe are **not** proof that the
child processed them. Transport and protocol failures are reported without
payload contents. A child whose status cannot be confirmed remains reserved
rather than being falsely reported as reaped.

The supervisor does not automatically restart children or replay work. The
FBB coordinator must reconcile the spool and application state before
calling `start()` again. Each new start gets a distinct session ID. A failed
or malformed child channel must not cause another peer's channel to be closed.
The native adapter supervises the direct child, not arbitrary descendants.

The supervisor handles process lifetime. The Port 1 service owns the
spool decisions described above.

## Staged-frame handoff contract

The standalone `CM_FIDO_FBB_Frame_Handoff` records frame IDs for one peer and
one supervisor session. It does not enqueue events, start a child, persist
state or delete spool files. The live service retains the staged spool record throughout this handoff.

Before enqueueing a frame, the parent checks `canRegister($queueId)`. If the
supervisor accepts the event, the parent calls `register($queueId)` immediately
in the same event-loop turn before dispatching child replies. If enqueue fails,
the record remains in the spool and is not registered. The parent must not
send work that cannot be registered. The integration must also reserve each
spool ID globally so it cannot be assigned to two peer sessions at once; this
per-session object does not enforce cross-peer exclusivity.

A child may report `frame_durable` with a JSON array of one or more staged
queue IDs only after its application state and any required message/BID outcome
are durably saved. This is a child assertion, not proof supplied by the IPC
codec. One report may cover earlier frames retained for a partial FBB command
or message. The parent passes the supervisor's full decoded event to
`acceptDurable()`; it validates the peer, session, event type, payload, and
every ID atomically. An unknown, duplicate, already acknowledged, or stale ID
invalidates the whole report. A protocol violation requires the integration to
stop that child and retain unresolved spool records for recovery.

The accepted IDs are candidates for cleanup, not automatic removals. The
parent calls its existing spool cleanup and then `cleaned($id)` only after
cleanup succeeds. A failed cleanup leaves the ID in `readyForCleanup()` for
retry. Closing the channel rejects new acknowledgments and registration while
retaining outstanding IDs; already accepted cleanup can still be completed.
After a crash or restart, recover from the durable spool and existing FBB/BID
state, not this in-memory bookkeeping. This contract does not determine remote
acceptance or authorize retransmission of an uncertain outgoing message.

Each session holds at most 256 outstanding IDs and remembers at most 4,096
unique IDs to prevent reuse and replay within that session. When the history
limit is reached, stop accepting new work and rotate the child session after
all outstanding work is resolved; unresolved work requires recovery. Each
JSON acknowledgment payload is limited to 8,192 bytes, so large groups must be
split into ordered batches. Limits and cleanup apply independently per peer.

## Child-side frame processing contract

`CM_FIDO_FBB_Child_Frame_Handler` is a standalone child-side adapter for the
receiver callback signature `(peer, bytes, queue ID, reverse mode)`. The live child initializes WordPress and its own database connection
before invoking the receiver.

The parent sends `frame_input` with a canonical JSON object containing exactly
`id`, `bytes`, and `reverse`. `id` is the staged spool ID, `bytes` is canonical
base64 of nonempty binary information, and `reverse` is null, `FA`, `FB`, `FC`,
`MBL`, or `MBL-IN`. The JSON payload is at most 65,536 bytes, including base64
and metadata. The child runtime must attach its known channel peer and session
to the decoded event passed to the handler; IPC framing validates incoming
identity and sequence. Do not log payloads.

The handler gives the decoded bytes to its callback and accepts only a list of
previously received, unresolved IDs as the callback's durable result. It
returns `frame_durable` messages compatible with the parent handoff. Reports
are split into batches of at most 200 IDs. The callback is responsible for
persisting session and message state before returning IDs; this adapter cannot
prove that persistence occurred. If processing fails, the channel fails and
unresolved spool records must remain available for recovery.

Replies remain in the child's bounded outbox until the IPC output queue accepts
`nextReply()`, after which the runtime calls `replyQueued()`. While a reply is
waiting, the runtime must stop delivering further input to this handler. The
handler enforces this backpressure without failing the channel. Each session
permits at most 256 unresolved frame IDs and 4,096 unique IDs; rotate only
after outstanding work is resolved. On process failure, recover from the
parent's spool and durable FBB/BID state; neither an IPC write nor this
in-memory outbox proves that the parent received the reply.

## Child runtime stream adapter

`CM_FIDO_FBB_Child_Runtime` combines one framing codec with the child frame
handler. It is a standalone stream adapter, not an FBB child executable and not
connected to live forwarding. Its caller owns pipe I/O and supplies the receiver
callback. The original native fixture supplies a simulated callback. A separate receiver
fixture exercises the real receiver with a minimal database stub and temporary
session storage; it is not a WordPress or full mail-storage test.

The caller reads no more than `availableInput()`, passes bytes to `append()`,
and calls `pump()` until it returns zero. A pump processes at most 16 input
messages and never waits for pipe I/O. Output is bounded to 262,144 bytes;
when the output buffer cannot fit a reply, the reply remains with the handler
and the next input is not processed until output is drained. `output($limit)`
returns a prefix, and `consumeOutput($written)` removes only bytes actually
written. At pipe EOF, call `endInput()` and keep pumping and draining until
`finished()`. Truncated input or an invalid event fails the runtime. A clean
EOF can still leave unresolved frame IDs in `pending()`; their parent spool
records remain authoritative. A completed pipe write is not a parent
acknowledgment and does not establish durable message storage.

The native regression starts two real subprocesses through the supervisor,
passes binary frame inputs, validates their durable replies through the parent
handoff, and reaps both children. Its callback returns IDs for testing only.
A production executable still needs independent WordPress initialization, a
real receiver, bounded application-send events, recovery, and coordinated
shutdown before it may be connected to live traffic.

## Existing receiver and application-send requests

`CM_FIDO_FBB_Child_Receiver` creates one existing FBB receiver for one peer,
provides the receiver callback expected by the child frame handler, and buffers
that receiver's application output. It must have exclusive ownership of the
peer's FBB session files: do not run it concurrently with the in-process
receiver for the same peer. It is not connected to live forwarding. The caller
must initialize WordPress and a fresh database connection in the child when
using real storage; no database connection may be inherited from the parent.

The runtime optionally takes both `nextTransmission` and
`transmissionQueued` callbacks. Receiver output is sent as `send_application`
with binary bytes in the framed event payload. Requests generated while
handling a frame are serialized before the corresponding `frame_durable`
reply. At most 256 actions or 65,536 raw action bytes can be pending in the
receiver bridge. If a request cannot be queued, processing fails and the
parent must retain unresolved staged frames. Runtime output backpressure
retains the next action until it can be framed; no new frame is processed
while earlier actions or durable replies remain blocked.

The parent must validate session and peer identity, process requests in
order, and resolve the result of each `send_application` before acting on a
later durable report. A request in a pipe is not an AX.25 send, AX.25
acknowledgment, or remote message acceptance. The action and the receiver's
session update are not one durable transaction; process exits and uncertain
send outcomes require explicit recovery rather than blind replay. The current
bridge does not implement transmission acknowledgments, FBB forwarder or
NET/ROM integration, WordPress bootstrap, or live spool cleanup.

The receiver regression exercises an actual BBS greeting and session save in
temporary storage. Its optional native child uses a stub `wpdb`, so neither
regression establishes real WordPress database or production forwarding
behavior.

## Parent-side ordered dispatch

`CM_FIDO_FBB_Parent_Dispatch` is a standalone per-peer/session dispatcher. It
accepts supervisor `send_application` and `frame_durable` messages in exact
sequence, limits queued messages to 64 and payload bytes to 262,144, and
processes at most 16 messages per pump. Live mode also validates ordered control messages.
The integration must call `accept()` on every supervisor message in order;
invalid events, gaps, or a full queue fail that peer's dispatcher. Because the
supervisor has already decoded those events, overflow is a channel failure,
not permission to drop or replay a message. Stop the child and retain staged
records for recovery. Other peers require independent dispatchers.

The send callback is called with the verified peer and raw application bytes.
It must return `true` only when it has accepted all bytes, and `false` only
when it accepted none; a `false` result leaves the action and all later events
queued for retry. A thrown exception or non-boolean result fails the channel
and the send outcome must be treated as unknown. Do not blindly retry an
uncertain send. The direct AX/IP link engine's `sendApplication` can be passed
as this callback; disconnected links return false and connected links queue
all bytes. The caller must preserve that all-or-nothing contract for any other
transport.

A `frame_durable` event reaches the existing frame handoff only after all prior
send requests have been accepted by the callback. `readyForCleanup()` reports
the child-reported durable IDs, while `cleaned()` must be called only after
successful spool cleanup. A link-engine queue acceptance is in memory: it does
not prove transmission or remote acknowledgment and does not make the action
and spool cleanup atomic across a crash. The live confirmation protocol above retains uncertain outcomes for review.

The native regression uses a real receiver child with temporary session
storage and a database stub, then queues its greeting through a real AX.25 link
engine. It does not transmit over a network or verify WordPress persistence.

## WordPress receiver child entry point

`worker/cm-fido-fbb-receiver-child.php` is a CLI receiver-child entry point.
It starts in a new PHP process, loads the specified WordPress root through the
worker bootstrap guard, creates its own WordPress database object, and connects
the existing receiver bridge to the IPC runtime. WordPress startup output is
buffered and discarded so it cannot be mistaken for a framed IPC message.
The child uses the supplied existing, writable spool directory and the same
receiver session namespace as the existing Port 1 receiver. The parent must
therefore give the child exclusive ownership of that peer's session; running
both receivers for one peer is unsafe.

The AX/IP parent launches it through `CM_FIDO_FBB_Native_Child::launch()` with
an argument array containing the PHP executable, child script,
`--wp-path=...`, `--spool=...`, `--local-call=...`, and optionally
`--server-name=...`. The supervisor appends the peer and fresh session ID.
The entry point reserves stdout for IPC, reads and writes bounded chunks, and
exits nonzero on invalid configuration, bootstrap failure, or IPC error. Its
stderr is discarded by the current native supervisor. It does not initiate
connections or own AX.25 link state.

The bootstrap regression launches this entry point with a temporary WordPress
fixture and stub database. It checks process separation, server name, startup
output isolation, actual receiver greeting/session persistence, and a failing
WordPress path. It does not validate a real WordPress database or mail delivery.
## Per-peer receiver coordinator

`CM_FIDO_FBB_Receiver_Coordinator` combines a dedicated child supervisor with
one parent dispatcher per peer. Its send callback must obey the parent
dispatcher's all-or-nothing contract. A child is started explicitly with
`start()`, and a successful `submit()` queues a canonical `frame_input` and
reserves its spool ID to that peer/session in the same event-loop turn.
Supervisor backpressure returns false without registering the ID. The caller
must retain the original staged spool record throughout.

Call `tick()` with a monotonic clock to poll children and process bounded
per-peer dispatch work. A blocked link holds that peer's later events without
blocking other peers. Invalid child events, channel failure, or uncertain send
outcomes stop that peer; the coordinator does not retry sends or restart a
child. `status()` reports outstanding IDs and child-reported durable IDs, but
neither is permission to delete a spool record. After stop or failure, continue
calling `tick()` until the child is reaped, reconcile the outcome with durable
FBB/BID and spool state, and explicitly call `retire()` to release the
in-memory reservations. Retirement removes no files. The caller must not
blindly replay any transmission with an uncertain outcome.

Each coordinator prevents the same spool ID being assigned to two of its
sessions; separate coordinators or processes require an external ownership
mechanism. The service calls `cleaned()` after successful physical cleanup, freeing
the ID for capacity accounting. A session cannot reuse a retired ID.

The native coordinator regression starts the actual receiver-child entry point
with an isolated WordPress fixture and stub database, exercises BBS greeting
and frame reporting, and verifies the frame remains staged. It does not access
a real WordPress database or transmit on the network.

## Database-backed send-intent records

The PHP 8.0 implementation stores send intents in the WordPress InnoDB
recovery table. Each record contains a peer, session, event sequence, and a
bounded list of outstanding staged-frame IDs; it never stores message bytes.
A peer-level database lock serializes the check-and-create operation across
journal helpers. An earlier unresolved intent blocks a later send for that
peer.

The in-process fallback records an intent before calling its send callback.
A true callback result is recorded as `accepted_by_link_queue`; this confirms
only that the local AX.25/NETROM queue accepted the bytes. A false result is
recorded as `confirmed_not_sent`, under the callback's all-or-nothing
contract. A thrown callback or failed result write leaves the intent
`uncertain`. A repeated request with the same sequence never replays that
intent. A later distinct intent may proceed after local queue acceptance; no
remote message acceptance is inferred.

Checkpoint and intent records remain in the database for sysop review. The
**Anything Goes BBS → Maintenance & Recovery → FBB recovery** page redacts checkpoint payloads and records explicit
decisions with a WordPress account, note, and optimistic version check.
Resolving a send as `do_not_retry` continues blocking that peer. Changing an
accepted or unknown result to `confirmed_not_sent` requires independent
evidence and the inactive peer lock.

No filesystem `fsync()` is required. Database commit durability depends on
the InnoDB configuration and underlying database storage. This design keeps the
installed plugin and CLI worker compatible with PHP 8.0.

## Asynchronous per-peer journal service

`CM_FIDO_FBB_Process_Intent_Store` implements the nonblocking intent-service
interface with a dedicated supervisor and one PHP journal subprocess per peer.
`native($wpRoot)` launches the helper with an argv array. Each helper loads
WordPress through the bootstrap guard, opens its own database connection, and
performs the recovery-table operation. The parent dispatcher waits for a
matching prepared response before calling the send callback.

The outer IPC envelope carries the journal supervisor's channel token.
The nested `session` is the receiver's 32-character lowercase hexadecimal
session ID. The journal validates the envelope with its codec and uses the
nested ID for the database operation and reply. The parent checks both
identities. A journal channel may outlive a receiver session.

A request has a 30-second timeout measured from the service's first tick after
submission. A stale, duplicated, invalid, or missing helper reply fails the
affected request. The peer is stopped and its staged frames remain. If a helper
exits after committing but before replying, the database record remains and the
next session must reconcile it; no blind replay occurs. The service continues
to use the bounded child supervisor and its 32-child limit.

This asynchronous helper is available to the coordinator. The existing live
receiver also uses the database recovery table directly for checkpoints,
claims, BID reconciliation, and send outcomes. The direct live database calls
may wait on database I/O; measure that behavior on the target database. Process
startup and OS resource limits still apply. No PHP `fsync()` or extra runtime
language is required.

The database-backed regressions use native subprocesses against a disposable
WordPress test database. Fixture-only runs do not establish database commit
durability or production behavior.

### Running the FBB regressions

Set `CM_FIDO_TEST_WP_ROOT` to a disposable local WordPress installation
with this checkout activated and a private InnoDB database. Never use
production. The live AX/IP, async intent, frame claim, recovery DB and restart scripts
write synthetic records. Run from the checkout root with PHP CLI and the
process functions enabled.

```sh
for test in test_script/*fbb*regression.php; do
    php "$test" || exit 1
done
```

Check for SKIP lines, especially legacy file tests on PHP without `fsync`.
The restart test kills one of its own receiver children, removes its
temporary parser cache and resumes from the database. The second peer
continues independently. Its send callback is local. These tests do not
exercise an installed radio service or establish remote delivery.

## Durable staged-frame claims

The PHP 8.0 claim service stores one durable row per staged frame ID in the
WordPress InnoDB recovery table. The row records peer and receiver session,
never frame contents. A unique record key makes competing inserts atomic.
Malformed or mismatched records block processing and remain visible to sysop
review. Claims do not expire automatically.

The live receiver acquires a connection-scoped database ownership lock for the
peer before it accepts a frame. It holds that lock while the receiver session
is active and while its claimed spool records are being cleaned. A replacement
receiver and the WordPress sysop resolver use the same lock, so neither can
take or resolve an active peer. The lock is released when its owning PHP
process/connection exits. Ownership is checked on database writes; a lost
database connection fails closed.

A frame claim is completed only after receiver state is persisted and
`cm_fido_axip_finish_spool()` successfully removes the original spool record.
If spool cleanup fails, the claim stays unresolved. If a process crashes after
checkpoint/storage but before cleanup, the staged record and claim remain for
reconciliation. A sysop may confirm stored state or explicitly authorize retry
after the BID ledger and storage tables are checked; the retry decision never
removes the spool record. A corrupt checkpoint remains blocked until explicit
review.

The standalone coordinator can also issue claims through its journal helper. The native database regression covers same-ID competition across
sessions, active-owner subprocess protection, corrupt checkpoints, BID
reconciliation, and operator ordering. It must run against a disposable local
WordPress database.
