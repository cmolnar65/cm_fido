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

### 2b. Per-peer policy — outstanding

Add an explicit per-peer persistence policy and clear ownership of AX.25 link
state.

### 2c. Idle validation and independent recovery — outstanding

Implement idle supervisory validation and independent reconnect timers.
Account for inbound and outbound links, operator stops, peer configuration,
scheduled direct forwarding, and remote disconnects. An FBB application session
and a neighbor link are separate: direct FBB peers may require a fresh AX.25
session, while NET/ROM application circuits can use a maintained neighbor link.
Do not assume that remote applications accept a permanent mailbox session.

Regression coverage must include simultaneous peers, lost poll responses,
timeouts, remote and local disconnects, and an active FBB session. Confirm
actual behavior against compatible remote peers before enabling a policy more
broadly.

## 3. Isolate FBB application sessions

Define a bounded, ordered local protocol between the link owner and supervised
FBB session processes. Carry peer and session identities, receive-frame
references, output requests, delivery results, and disconnect reasons.
Preserve spool ownership and durable acceptance rules across process failure.
Do not assume that a link-layer acknowledgment confirms message delivery.

Test concurrent sessions, slow and crashed children, restart, duplicate
observations, partial input, backpressure, and cleanup. Introduce the process
path with a controlled rollout and retain a documented recovery path until it
has passed the existing direct, reverse, and NET/ROM FBB regressions.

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

PHP on Linux can use nonblocking sockets, subprocesses, and local IPC. Optional
extensions, disabled functions, service permissions, resource limits, or
performance under load can impose real deployment limits; verify them on the
target host. A subprocess does not share live PHP arrays, WordPress database
connections, or AX.25 link state with its parent. The ordered protocol and
recovery requirements are architectural work in any language. Benchmark before
concluding that moving the worker to C or C++ is necessary.
