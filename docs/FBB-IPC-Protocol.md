# FBB IPC framing contract

This document describes the first building block for FBB process isolation. The
codec is not wired into the AX/IP worker: existing FBB forwarding, spool
handling, and packet operation are unchanged. It does not start or supervise a
child process.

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
names. The future FBB integration must define an allowlist and validate each
event's contents and state before acting on it. Session IDs are not a
substitute for private local-socket permissions or process ownership.

## Bounds and stream handling

- A decoded event payload is limited to **65,536 bytes**.
- A JSON frame is limited to **90,000 bytes**, excluding the newline.
- Buffered input is limited to **262,144 bytes**.
- Sequence numbers stop at **2,147,483,647** rather than wrapping.

FBB transfers can exceed one IPC event. A future application layer must split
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
future FBB workers should use structured events without logging message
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
future FBB integration must reconcile the spool and application state before
calling `start()` again. Each new start gets a distinct session ID. A failed
or malformed child channel must not cause another peer's channel to be closed.
The native adapter supervises the direct child, not arbitrary descendants.

This supervisor is not connected to live FBB sessions yet.

## Durability and later work

The codec does not acknowledge AX.25 frames, commit FBB messages, remove spool
files, or provide exactly-once processing. A successful frame decode means only
that a local event was framed correctly.

The later integration must define which process owns each staged frame, what
constitutes durable acceptance, and when the parent may retire a spool record.
If a process or channel fails before the required acknowledgment, the work
must remain recoverable under the existing spool and BID rules. Process
supervision, actual FBB isolation, fallback behavior, and native socket tests
are subsequent steps in the
[AX/IP persistence and isolation plan](AXIP-Persistence-and-Isolation.md).

## Staged-frame handoff contract

The standalone `CM_FIDO_FBB_Frame_Handoff` records frame IDs for one peer and
one supervisor session. It does not enqueue events, start a child, persist
state, or delete spool files; the live worker does not yet use it. A future
integration must retain the staged spool record throughout this handoff.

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
receiver callback signature `(peer, bytes, queue ID, reverse mode)`. It is not
yet connected to a running subprocess or live forwarding. The future child
must open its own WordPress/database connection and use the existing receiver
only after its callback's persistence and recovery behavior has been verified
across process exits.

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

The future parent must validate session and peer identity, process requests in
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
processes at most 16 messages per pump. It is not wired into live forwarding.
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
and spool cleanup atomic across a crash. The future live integration must
resolve that crash window and coordinate shutdown, child reaping, and spool
recovery before using these reports to remove production records.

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

A future parent launches it through `CM_FIDO_FBB_Native_Child::launch()` with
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
The executable remains disconnected from the live worker; safe transmission
recovery, production database testing, outbound/reverse/NET/ROM behavior,
coordinated shutdown, and spool handoff still require integration.

## Per-peer receiver coordinator

`CM_FIDO_FBB_Receiver_Coordinator` combines a dedicated child supervisor with
one parent dispatcher per peer. It is a standalone integration step and is
not connected to the live AX/IP worker. Its send callback must obey the parent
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
mechanism. The current coordinator deliberately has no spool-deletion method,
so the existing 256-outstanding-frame limit applies until a safe cleanup
protocol is integrated. Parent process failure loses these in-memory
reservations. Durable ownership, response/spool crash consistency, link and
receiver lifecycle integration, forward/reverse/NET/ROM behavior, and live
rollout remain outstanding.

The native coordinator regression starts the actual receiver-child entry point
with an isolated WordPress fixture and stub database, exercises BBS greeting
and frame reporting, and verifies the frame remains staged. It does not access
a real WordPress database or transmit on the network.

## Conservative send-intent records

The standalone parent dispatcher and receiver coordinator can optionally take a
`CM_FIDO_FBB_Send_Intent_Store`. The file implementation creates a per-peer,
per-session and event-sequence record before invoking a send callback. The
record contains the peer, session, sequence, and all currently outstanding
staged-frame IDs; it contains no message bytes. The ID list is a conservative
snapshot, not proof that each ID caused the send.

The file store requires PHP `fsync()`, a writable private directory with no
group or world permissions, and a local filesystem that supports syncing both
files and directories. It uses exclusive creation, a nonblocking per-peer
lock, and syncs the file and its containing directory before returning. A
failed write or sync prevents the send. A blocked callback may be retried in
the same process only under the dispatcher's existing all-or-nothing callback
contract; it does not create a second intent. A thrown or uncertain outcome
stops that peer. No send intent is automatically deleted after callback
acceptance or a child durable report.

`inspect($peer)` returns all that peer's records as `uncertain`; malformed or
partially written records are retained and marked invalid. A record from an
earlier session prevents a new session from sending to that peer, while other
peer and SSID records remain separate. At most 4,096 records per peer are
accepted. Call `resolve($peer, $session, $sequence)` only after the child is
reaped and the individual outcome and affected spool/BID state have been
independently reconciled. Resolution unlinks the record and syncs the directory.
It is an explicit operator/integration action, not proof of delivery or
permission to replay. No automated resolution or operator interface exists.

The implementation performs filesystem writes and `fsync` synchronously.
**Do not call the file store directly from the live AX/IP event loop:** a slow
disk could delay all peers. The process-based service below isolates those disk
operations, but the child FBB path is not yet wired into the live worker. The store is optional
for the standalone dispatcher/coordinator, so their existing behavior remains
unchanged when it is omitted. It is not enabled in live forwarding. Its
records also do not solve child state versus spool replay, inbound ownership,
remote acceptance, or cleanup atomicity.

The native regression creates records, checks per-peer restart gating and
partial-file handling, and terminates test subprocesses around the send
callback. Where `posix_kill` is unavailable the fixture exits nonzero instead
of sending SIGKILL. A passing process-crash test does not simulate sudden power
loss or prove a particular filesystem honors durable sync requests.

## Asynchronous per-peer journal service

`CM_FIDO_FBB_Process_Intent_Store` implements the nonblocking intent-service
interface with a dedicated supervisor and one journal subprocess per peer.
`native($directory)` prepares an argv-only launcher without opening or syncing
the journal directory in the parent. The journal child runs the existing file
store, including its per-peer lock and file/directory syncs. A parent dispatcher
accepts this service in place of the synchronous store and waits for a matching
prepared response before calling the send callback. A blocked or failed helper
therefore cannot cause another peer's journal operation to run in that helper.

The receiver coordinator ticks the asynchronous journal service separately
from its receiver supervisor. A request has a 30-second timeout, measured from
the service's first tick after submission. An invalid, stale, duplicated, or
missing helper reply fails the affected request; the peer's send is not
attempted. Stop the peer and keep its staged frames for recovery. A helper
that exits or is killed after writing a record may leave an uncertain record;
the existing earlier-session gate still requires explicit reconciliation.
Supervisor shutdown escalates termination for a stuck child. The service uses
a dedicated supervisor with the existing maximum of 32 children; a stopped
child that cannot be reaped continues to occupy a slot. The coordinator must
continue ticking during shutdown and after peer retirement until the journal
supervisor has reaped its children.

The file store remains synchronous **inside** each child; do not pass it
directly to a live parent event loop. Process startup and operating-system
resource limits still apply, and a system-wide disk failure can affect multiple
helpers. The isolation means slow journal calls do not execute in the parent
loop; it does not guarantee disk availability or remote delivery. The async
service is implemented in the standalone coordinator and is not yet connected
to live AX/IP forwarding. PHP must provide `proc_open`, process-control
functions, `fsync`, and a private sync-capable journal directory.

The native regression deliberately stalls one helper while a second helper
writes a real temporary intent, then checks the earlier-session gate. It does
not transmit on a network or simulate sudden power loss.

## Durable staged-frame claims

`CM_FIDO_FBB_File_Frame_Claim_Store` records one exclusive owner for a staged
frame ID in the private journal directory. It creates a marker exclusively,
syncs the marker and directory before reporting success, and never stores frame
contents. Existing, malformed, or partial markers block another owner. Claims
have no timeout and are not automatically released after a crash. Inspection
reports the ID and, when valid, its peer and session. Release requires the exact
owner and session, an already-reaped child, and independent reconciliation of
receiver state, send intents, BID records, and the original spool record.
Corrupt claims cannot be automatically released by this API.

The process intent service can also issue `claim_frame` requests to its
per-peer journal child. The child performs the filesystem work and returns a
session- and ID-matched `claim_result`; a failed, stale, missing, or timed-out
result stops the affected peer and leaves the original frame staged. The
coordinator can opt into claims by passing the same asynchronous journal service
as both its intent and claim service. Its existing behavior is unchanged when
claims are omitted.

With claims enabled, the first `submit()` requests the claim and returns false.
The caller must continue ticking, then retry the identical peer, ID, bytes, and
mode until it returns true. The receiver receives no frame before the synced
claim succeeds. One claim can be pending per peer, and an in-memory reservation
prevents the same ID being submitted to another peer within that coordinator.
The filesystem's exclusive claim prevents a second coordinator using the same
private directory from taking it. A parent crash loses in-memory state but not
the synced claim; a replacement owner must reconcile it rather than blindly
replay. Supervisor backpressure after a successful claim leaves the claim and
pending frame in place for retry. Stopping or retiring a peer does not release
its claim or delete the spool record.

The implementation retains a per-frame lock file after release to avoid races
between old and new lock holders. Operational lock-file cleanup is not yet
implemented. Claim storage must be private, shared by all would-be owners of the
same spool, and support file and directory fsync. The native regression tests
competing child processes, a killed owner, corrupt markers, and a receiver child
using a temporary WordPress fixture; it does not test a real database or power
failure. This remains standalone: durable receiver checkpoint/spool consistency,
claim cleanup, send-intent reconciliation, and live worker integration are still
required.
