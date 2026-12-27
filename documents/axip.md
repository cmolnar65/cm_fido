# AX/IP worker handoff

> Historical snapshot. See [AX/IP FBB operations](axip-fbb-activity.md) for the current supervised worker, diagnostics and Packet Report.

**Scope:** current Port 1 AX/IP worker implementation, WordPress inputs and outputs, network and application behavior, timing, logging, and missing work.

**Repository / branch:** `cmolnar65/cm_fido` / `develop`  
**Source snapshot reviewed:** `ec2bc1657d62fa55771538b25b8e9d7678bf90f6`  
**Review date:** 2026-12-26

This is a source-code handoff, not a claim that the worker has passed native or live operational verification. Production installation hashes, service state, and live peer behavior are not established here. This document change does not alter code.

## 1. What the worker is

`worker/cm-fido-axip-worker.php` is a long-running PHP CLI process. It loads WordPress, reads saved Packet Mail and Port 1 settings, opens configured UDP, IPv4 Raw IP, and AX/TCP endpoints, validates AX.25 traffic, and runs the Port 1 link and application logic.

It is both a network listener and a WordPress-connected worker. It reads configuration and shared operator requests from the WordPress database. It writes status back through the database and private local files. It invokes existing BBS classes for forwarding, message storage, APRS, terminal sessions, reports, node routing, and sysop actions.

The worker is event-loop driven. Socket readiness is polled with a maximum 250 ms wait, then loop timers and dispatch run. DNS resolution normally runs in one PHP child per configured MAP. The FBB receive state machine and AX.25 link engine still run in this main process. The separate FBB receiver child/coordinator classes are not wired into live AX/IP forwarding.

The worker does not establish that a remote station received or stored a message. A successful UDP/raw send means the local socket accepted bytes. A successful TCP send means bytes entered the bounded TCP output queue or local stream. An AX.25 acknowledgment confirms link-layer sequence acknowledgment. None alone proves remote application-level message acceptance.

## 2. Process startup and service ownership

The repository systemd unit template is `worker/cm-fido-axip.service`. It runs as `www-data` with a restricted umask, creates `/var/lib/cm-fido-packet` for state, uses `/run/cm-fido-port1` for the terminal socket, starts PHP, restarts failures after five seconds, and treats exit code 75 as a deliberate restart request. Repository paths and the WordPress host value are examples; the installed unit is authoritative for a real host.

Startup sequence:

1. Parse command-line arguments and environment defaults. Unknown options or missing values fail startup. `--help` prints usage and exits.
2. Find/load WordPress using `--wp-path`, `WP_ROOT`, the current directory, or the worker directory. Set CLI request values in `$_SERVER` before loading `wp-load.php`. `wordpress-bootstrap-guard.php` prevents web bootstrap behavior from taking over the CLI worker.
3. Validate/create log, spool, and link-status paths. Paths must be absolute, contain no dot segments, not be symlinks, be writable by the service account, and remain outside the WordPress web root.
4. Read WordPress options and validate Port 1 configuration. If packet mail is disabled, log `listener_disabled` and exit successfully. If Port 1’s CONFIG block is disabled or malformed, startup fails.
5. Validate listener/MAP rows, reject duplicate valid enabled callsigns, require a usable UDP listener or Raw IP/TCP MAP, start DNS jobs, and open sockets.
6. Initialize AX/TCP, link and NET/ROM route engines, forwarding, terminal, APRS, node-reporting, and monitor objects.
7. Publish initial link status and enter the main loop.

Worker options:

| Option | Meaning |
| --- | --- |
| `--wp-path=PATH` | WordPress root with `wp-load.php`; else use `WP_ROOT` or search paths. |
| `--server-name=HOST` | Server name used in the WordPress bootstrap; default is `localhost` or `WP_SERVER_NAME`. |
| `--log=PATH` | JSON Lines event log, default `/var/lib/cm-fido-packet/axip.jsonl`. |
| `--spool=PATH` | Validated AX.25 frame spool, default `/var/lib/cm-fido-packet/ax25-inbound`. |
| `--status=PATH` | Atomic Port 1 link status, default `/var/lib/cm-fido-packet/ax25-link-status.json`. |
| `--syslog` / `--no-syslog` | Enable/disable daemon syslog summaries; enabled by default. |
| `--debug-spool` | Keep handled records as `.processed.json` during the debug retention window. |
| `--once` | Handle one datagram/application input then exit; disables IPv4 gateway startup and self-restart. |
| `--help` | Print usage and exit. |

The main loop has no explicit in-worker signal-drain handler. Systemd stop/forced process termination can interrupt work. The spool and database state are intended to preserve unresolved work, but startup does not replay every old spool file through the application receiver.

## 3. Inputs from Anything Goes BBS / WordPress

### 3.1 WordPress settings read at startup

- `cm_fido_settings`: `enable_packet_mail` enables/disables the worker. `ip_gateway_enabled`, `ip_gateway_address`, and `ip_gateway_neighbors` configure the optional IPv4 gateway.
- `cm_fido_packet_mail_config`: contains Port 1 configuration and application settings, including NODECALL, alias, ID message, BBS/Chat/RMS application callsigns, terminal welcome/information text, mail beacon settings, and per-port settings.
- Port 1 fields used include `config_enabled`, `udp_ports`, `maps`, `quality`, `frack`, `retries`, `reconnect_delay`, `auto_connect`, source admission flags, INP3/NETROM flags, and MAP peer attributes.
- Per-MAP values include callsign, address, port, protocol, source port, `no_update`, `allow_transit`, `diagnostics`, `broadcast`, `keepalive`, `netrom_crosslink`, and `persistent_link`.
- Forwarding partner/route records are read through `CM_FIDO_Packet_Mail_Settings` and the WordPress database. These provide schedules, connect scripts, reverse-forwarding policy, binary/B1/B2 options, NTS behavior, and route policy.
- Existing APRS, Packet Chat, Winlink/RMS, packet-user profile, and other plugin settings are read by the application classes the worker initializes.

Port 1 supports UDP, Raw IP, AX/TCP master, and AX/TCP slave MAPs. In current parsing, empty protocol denotes Raw IP, explicit `UDP` denotes UDP, and `TCP-MASTER` / `TCP-SLAVE` select AX/TCP. UDP with no remote port uses the first configured UDP listener port. An enabled IPv6 UDP listener permits IPv6 DNS results for UDP MAPs. Raw IP uses IPv4 protocol 93 and needs CLI PHP sockets plus permission to create a raw socket, normally `CAP_NET_RAW`. TCP MAP ports must be nonzero.

Invalid MAP rows can be skipped; duplicate valid enabled callsigns are fatal at startup. A valid MAP whose endpoint does not resolve remains configured but unavailable.

### 3.2 Values read while running

These are not all startup-only:

- Forwarding routes refresh every 60 seconds.
- Sysop Port 1 requests are read directly from the WordPress options table every two seconds. The worker and terminal/web request have distinct option caches/connections.
- FBB receive/storage code reads and writes WordPress database state as messages, BIDs, checkpoints, and send intents require.
- Spool cleanup reads the current retention policy during its 15-minute sweep.
- Mail-for recipients and packet application state are queried when their scheduled work runs.

The worker does not re-read all Port 1 listener/MAP settings or rebind sockets on a settings save. Changes to listener ports, MAPs, or other startup-bound values require a worker restart. The 60-second forwarding-route refresh is not a full Port 1 hot reload.

### 3.3 Sysop request inputs

`CM_FIDO_Packet_Sysop` validates sysop rights and writes one pending request to the WordPress options table. The worker polls it, executes or defers it, then stores a result. Requests expire after 30 seconds or if the user is no longer authorized.

Actions include: retry outbound Chat; restart AX/IP if settings/service permit; reset idle links; start/stop Port 1 or one MAP route; poll/send NODES; tune FRACK, RETRIES, or current-process QUALITY; add/delete a node or change neighbor quality; and request an immediate eligible FBB poll.

Restart waits until application/forwarding work is idle and at least two seconds have passed since request time. The worker records the restart and exits 75; systemd should restart it and the new process records completion. Busy peers, disabled restart, failed state writes, or revoked authorization prevent completion.

## 4. Network inputs and validation

### 4.1 UDP

Configured listeners bind nonblocking sockets to `0.0.0.0` or `[::]`. The worker reads at most 501 bytes, allowing it to reject datagrams beyond the 500-byte limit. The literal nine-byte `Keepalive` is handled separately.

Other datagrams must be 17–500 bytes, pass CRC-16/X.25 residue validation, and contain a valid AX.25 address/control chain. The two FCS bytes are stripped for parsing and spool storage. Peer callsign and endpoint must match a MAP, except where the selected source-admission policy permits a temporary peer.

### 4.2 IPv4 Raw IP protocol 93

The worker reads IPv4 packets whose protocol byte is 93. It validates IPv4 header length and total length, extracts the AX.25 datagram, then applies normal AX.25 checks. Raw IP source matching requires an enabled Raw IP MAP and an allowed resolved IPv4 address. Replies go to the observed IPv4 address with no UDP port.

If Raw IP cannot open but another UDP/TCP path exists, the worker logs the failure and continues without raw input. If Raw IP was the only possible transport, startup fails.

### 4.3 AX/TCP

`CM_FIDO_AXIP_TCP` implements LinBPQ-style AX/TCP records: `0xC0` delimits frames and `0xDB DC` / `0xDB DD` escape data bytes. Complete records enter the same AX.25 validation/dispatch path and are bound to a configured TCP MAP.

Master MAPs asynchronously connect to resolved addresses. Slave MAPs accept only a unique slave MAP matching the listener port and source address. Duplicate active connections are rejected. Streams are nonblocking, use TCP keepalive if available, read up to 8192 bytes, and queue up to 65,536 escaped output bytes per peer. Pending output with no write progress for 30 seconds causes a drop. Connect timeout is 10 seconds; retry delay is 10 seconds. Drops reset that peer’s application/link state.

### 4.4 Unconfigured peers

Admission mode precedence is: `dont_check_source_call` → `observe`; else `auto_add_quiet` → `quiet`; else `auto_add_map` → `broadcast`; else `static`.

Non-static UDP/Raw IP sources may be observed and, in quiet/broadcast mode, learned as temporary in-memory MAPs. Learning is capped at 32 peers and four per IP address; entries expire after 900 seconds idle. Broadcast entries may join NODES broadcasts; quiet entries do not. Temporary peers are not persisted as MAPs and do not enter configured-peer forwarding, routing, or mail-spool handling. Interactive access still follows terminal login/access checks.

### 4.5 Dispatch classes

After validation/attribution, frames may go to the optional IPv4 gateway, mail-for logic, Packet Chat, BBS/Chat/RMS application login, interactive terminal, AX.25 link engine, NET/ROM circuits/transit/route learning, APRS, direct FBB receiver/forwarder, NODES logic, or validated-frame spool.

Recognized station-ID/local UI traffic, known disposable controls, supported link controls, and recognized NODES traffic can be classified handled without FBB parsing. Unknown/incomplete application I frames are retained in the spool.

## 5. End-to-end receive and WordPress return path

For a configured connected-mode AX.25 peer:

1. **Receive:** select marks a UDP/Raw IP/TCP stream readable. The worker extracts one datagram or complete AX/TCP record.
2. **Validate:** framing, FCS, AX.25 addresses/callsigns/control are checked. Rejections are logged without payload content.
3. **Attribute:** match callsign, endpoint, listener, transport and destination. UDP/Raw IP MAP endpoint can be learned/updated unless `no_update` is set.
4. **Stage:** unless terminal-owned data bypasses the normal spool, write a validated-frame record before invoking link processing.
5. **Observe/classify:** update frame counters, monitor metadata, and run APRS/NODES/NETROM recognition.
6. **AX.25 link:** the engine processes SABM, DISC, I and supervisory frames. For an in-sequence I frame, staging has already succeeded; the engine advances receive sequence and queues RR before invoking the application callback. This ACK confirms link-layer receipt/staging only.
7. **Application:** PID F0 is offered to terminal bridge, outbound FBB forwarder, and FBB receiver according to ownership/session state. PID CF is offered to NET/ROM circuit, matching FBB NET/ROM forwarding, local inbound mailbox, or transit as applicable.
8. **FBB persistence:** live `CM_FIDO_AX25_FBB_Receiver` is constructed with database checkpoints and send intents enabled. It acquires peer ownership, records a staged-frame claim, restores checkpoint state, parses session/message content, stores or quarantines message outcomes through existing WordPress classes, and saves checkpoint state before returning IDs as handled. Partial FBB command/message IDs remain pending.
9. **Spool cleanup:** non-FBB handled records are finalized directly. For FBB IDs returned safe, rewrite processed marker and remove/retain as configured. After successful file removal, worker calls `completeFrameClaim()`.
10. **Transmit:** link control and application output go through the peer link engine and transport callback.
11. **WordPress return:** event data enters JSONL/syslog/report history; link and monitor snapshots are atomically published; forwarding status is stored in an option; message state is stored through existing WordPress database classes.

These are not synchronous web requests into the worker. Web/terminal sysop controls are persisted requests polled by the worker. Status is published for BBS pages/commands to read.

## 6. Spool and FBB process boundary

### 6.1 Validated-frame spool

IDs are timestamp plus 16 lowercase hex characters. JSON records contain version, receive time, listener port, peer, transport, remote endpoint, source/destination, digipeaters, control, and base64 AX.25 bytes without FCS.

The worker writes to a same-directory temporary file and renames it to the final path, then chmods 0640. This prevents readers observing a partially written final file but provides no explicit fsync guarantee. Capacity is 10,000 files or 64 MiB. Usage is rescanned when quota appears exhausted.

Successful handling writes a processed marker, then unlinks the record or renames it to `.processed.json` in debug mode. Cleanup failure logs and leaves the record. Every 900 seconds, cleanup removes eligible temporary files, aged processed records, old recognized disposable records, and old recognized legacy records, respecting file-retention policy. Default ages include one hour for temporary files, seven days for debug processed records, and one day for relevant legacy/disposable records. Empty old FBB session files are also cleaned.

At startup, the worker measures spool usage but does not replay every existing unresolved record through the receiver. Old records remain for recovery/manual handling; no blind retransmit occurs.

### 6.2 Live FBB receive

The live worker constructs `CM_FIDO_AX25_FBB_Receiver` with `useDatabaseCheckpoint=true` and `recordSendIntents=true`. Direct, reverse and NET/ROM FBB receive handling runs in the main AX/IP process, not a child.

The PHP 8.0 recovery class stores peer ownership, frame claims, receiver checkpoint, BID/message reconciliation, and send intents in a WordPress InnoDB table. A connection-scoped MySQL/MariaDB lock protects active ownership. The receiver saves checkpoint state before returning IDs as handled. A send intent is recorded before invoking the existing send callback; callback success only means local link queue acceptance. Exception/uncertain result is not permission to replay.

### 6.3 Separate supervised FBB prototype

The FBB child entry point, IPC runtime, coordinator, bridge and supervisor exist but are not connected to live AX/IP forwarding. They do not replace the live receiver, link engine or spool lifecycle. The native bootstrap regression uses a fresh WordPress fixture and fake database; it is not a full WordPress/database test.

The regression remains failing on `develop`. The latest report passes the normal greeting, checkpoint and child-reaping checks, then fails the simulated checkpoint-insert rejection. The fixture reports no DB insert events while the child reports the staged ID ready for cleanup despite the failure marker. The checked child bridge forces database checkpoint mode, so this output is a discrepancy between observed child behavior and the expected failed-write contract. It is not proof the failed-write path works.

Latest reported command and output:

~~~sh
php test_script/fbb_receiver_child_bootstrap_regression.php
~~~

~~~text
PASS: receiver child accepts staged frame
PASS: fresh child loads WordPress fixture and emits actual receiver greeting
PASS: child reports durable ID without deleting parent spool
PASS: WordPress bootstrap runs in a fresh process with configured server name
PASS: successful checkpoint write permits durable frame acknowledgment
PASS: receiver child shuts down and is reaped
PASS: failed-checkpoint child accepts staged frame
Checkpoint regression diagnostics: events="(none)" failure_events=[] sent_count=1 ready=["20261226010001-0000000000000002"] outstanding=["20261226010001-0000000000000002"] marker=present child_marker=present child_root=/tmp/fbb-bootstrap-.../wp
FAIL: failed database checkpoint leaves the staged frame unacknowledged
~~~

The source path should call a recovery DB frame-claim insert before handling a valid receiver frame, and checkpoint save should return false if the fixture rejects its checkpoint insert. The observed lack of even a claim-insert event means the test has not established that fake database insertion ran. The exact runtime reason remains unresolved. The worker child entry point suppresses exception details, limiting the current diagnostic. Native PHP execution on the target environment is needed for accurate subprocess diagnosis.

### 6.4 Verified live claim-completion source gap

The live worker calls `$fbb_receiver->completeFrameClaim($handled_id)` after successful spool cleanup. The current `worker/cm-fido-ax25-fbb-receiver.php` does not define `completeFrameClaim()`. This must be reconciled before claiming the live frame-claim lifecycle is complete. The call occurs after spool cleanup and inside the per-frame catch path; an undefined-method error can be caught after the spool record has already been removed, leaving the corresponding DB claim unresolved. This is a source-visible finding. This documentation change does not alter code.

## 7. Outbound transport and AX.25 link behavior

`$send_link_frame` refuses sends when Port 1/MAP is stopped, peer is unknown, or endpoint unavailable.

- AX/TCP returns true when the peer is ready and its escaped record fits the bounded output queue.
- Raw IP sends the full FCS-bearing AX.25 frame through protocol 93.
- UDP sends through a compatible local listener, preferring MAP source port and falling back to a compatible listener.
- A full local socket send or TCP queue acceptance is not remote receipt.

The link engine implements modulo-8 sequence state and SABM/DISC/I/supervisory frames. SABM establishes/resets a link and receives UA. SABME is rejected. In-sequence I frames receive RR; duplicate previous sequence is acknowledged again; out-of-sequence frames get REJ. RR/RNR/REJ update acknowledgment and remote-busy state. One pending I frame plus queued application data forms the per-link stop-and-wait path.

Automatic connect/retry runs per configured peer when enabled. FRACK is 100–60,000 ms (default 5,000), retries 0–20 (default 5), reconnect delay 10–86,400 seconds (default 300). Ordinary non-direct I-frame retry is five seconds, up to two retransmits then link reset. Direct forwarding uses FRACK and forwarder-specific recovery.

Maintain-link MAPs require auto-connect. Persistent peers retry independently, with the first persistent retry within the lesser of 30 seconds or configured reconnect delay. After 60 seconds idle, an opted-in link receives RR(P) validation. FRACK/RETRIES govern retries; exhaustion closes the peer and reconnect policy recovers it. Validation is suppressed while application data is pending, direct FBB owns the link, or another reservation blocks it. Scheduled-forwarding reservations, terminal reservations and persistent-link choices are separate.

INP3 requests are accepted only with ALLOWINP3; ENABLEINP3 sends periodic probes and answers requests. The worker uses a 240-second probe interval. Crosslink MAPs probe after connection settle and record observed PID-CF/NETROM behavior. Transit is limited to configured transit MAPs and a ready idle transmit window.

## 8. Other worker features

- **NET/ROM/NODES:** learns NODES routes, expires routes, and publishes route metrics. Broadcast MAPs with nonzero QUALITY send generated PID-CF fragments. Independent pacing is enabled by default. Route changes schedule a broadcast after five seconds; normal cycles repeat after 900 seconds. Fallback pacing spaces successful fragments by 10 seconds and failed ones by 60 seconds. Peer NODES polls are rate-limited to 60 seconds.
- **Direct/reverse FBB:** forwarding engine reads WordPress routes/message queues, honors schedules and route/port selection, negotiates BBS/FBB sessions, handles reverse turns and reports completion. It is ticked every five seconds. Direct sessions can intentionally disconnect; Maintain link does not mean permanent FBB application session.
- **Inbound FBB:** endpoint-verified BBS application calls can open eligible inbound forwarding sessions. Caller/SID and route policy are checked; message records go through WordPress storage. Active/conflicting peer sessions are rejected.
- **Interactive terminal:** eligible SABM creates terminal application session; terminal data can reserve link ownership. Login/access checks apply.
- **Packet Chat:** configured links and peer status/retry are managed from the same event loop.
- **APRS:** receives/decodes APRS traffic. Weather, position/beacon, queued message and mail notice frames transmit via eligible broadcast MAPs.
- **Mail-for:** waiting callsigns can be announced on broadcast MAPs; validated inbound announcements can request forwarding polls.
- **IPv4 gateway:** optional local gateway starts only when enabled/configured. It shares select loop and can route suitable traffic through Raw IP MAPs. Gateway start/close failure disables it without necessarily stopping AX/IP.
- **MHEARD:** tracks up to 128 recently heard callers when enabled; publishes list. The terminal “clear” action is a shared WordPress cutoff value.

## 9. Outputs back to Anything Goes BBS

### 9.1 WordPress database/options

| Output | Writer | Use |
| --- | --- | --- |
| Packet/FBB message records, BIDs, delivery state | Existing FBB and BBS storage classes | Message storage, duplicate prevention, quarantine, transfer outcomes. |
| FBB recovery table | Live receiver via `CM_FIDO_FBB_Recovery_DB` | Ownership, frame claims, checkpoint, send intents/outcomes. This does not mean the child path is live. |
| `cm_fido_packet_forwarding_status` | Worker every 10 seconds | BBS forwarding UI/status: publish time, history, bounded diagnostics, partner status. |
| Sysop node request/result options | `CM_FIDO_Packet_Sysop` | Cross-process command queue and status result. |
| MHEARD cutoff option | Sysop class | Lets terminal view clear visible history without mutating worker memory. |
| Report history/application state | Report and application classes | Existing WordPress packet report and application persistence. |

Forwarding history records link-connected time and completed sent/received transfer time. It does not infer remote acceptance from a local send.

### 9.2 Private local files

| Path | Behavior |
| --- | --- |
| `axip.jsonl` | JSON Lines events, default `/var/lib/cm-fido-packet/axip.jsonl`. |
| `ax25-inbound/*.json` | Staged validated frame records, file mode 0640, spool dir 0750. |
| `ax25-inbound/*.processed.json` | Debug retention/cleanup-failure records. |
| `ax25-link-status.json` | Atomic peer/link/node snapshot, default `/var/lib/cm-fido-packet/ax25-link-status.json`. |
| `ax25-monitor.json` | Bounded frame-metadata snapshot, default adjacent to status or `CM_FIDO_PORT1_MONITOR`. |
| `/run/cm-fido-port1/terminal.sock` | Optional local terminal bridge socket from systemd/environment. |

Link snapshot fields include schema version, update/worker-start timestamps, NODECALL, port/listener list, peer state/direction/times, heard/frame/control counts, retry and queue depth, FRACK/RTT, busy/modulo state, persistent-link and idle-validation flags, route metrics, crosslink state, link type, MHEARD, Chat peer state and nodes.

Monitor snapshots include generation/latest sequence and up to 128 event rows: time, TX/RX, UI/I/control/PID classification, NODES marker, from/to and length. Payload text is omitted. Status-file failure does not stop network handling.

## 10. Logging

`cm_fido_axip_log` timestamps in UTC, encodes JSON, appends via `CM_FIDO_File_Retention::append`, chmods 0640, records through `CM_FIDO_Report_History::record_packet` if loaded, and sends the same summary to daemon syslog unless disabled. Log-directory creation failure writes a brief message to STDERR.

Frame rejection logging is capped at 60 events per 60-second window; the next window emits `rejected_frame_logs_suppressed` with the suppressed count. Rejection records contain transport/listener/endpoint/size and sometimes peer/destination/reason, not application payload.

Named event families include:

- Startup/shutdown/config: `listener_started`, `listener_stopped`, `listener_disabled`, `listener_no_maps`, `socket_select_error`.
- Frame/spool: `frame_rejected`, `frame_validated_queued`, `terminal_frame_validated`, `axip_ui_pid_f0_application_discarded`, `spool_processed_record_cleanup_failed`, `spool_cleanup_completed`.
- Resolver/transport: `map_resolver_start_failed`, `map_resolve_timeout`, `map_resolve_failed`, `map_resolver_fallback`, TCP listener/connect/accept/connected/disconnected events, and keepalive received/sent/failed.
- AX.25: link connected/disconnected, initiation send/retry/exhaustion, information retry/timeout, idle validation poll/ack/timeout, control-response failure, and INP3 RTT request/reply/rejection.
- FBB/forwarding: packet FBB receive/session/BID/proposal/storage/toss/duplicate/quarantine and outbound/reverse/poll/queue/session outcomes.
- NET/ROM/NODES: route receipt, NODES broadcast sent/failed, crosslink state, transit route selected/drop, and limited Raw IP NET/ROM control diagnostics.
- BBS applications: packet BBS dispatch, terminal bridge/login, Chat, APRS weather/beacon/message/mail notice, IPv4 gateway, forwarding status, and sysop action/restart events.

Raw IP NET/ROM special logs match only generated SID/empty reverse-turn control patterns and include bounded metadata, not mailbox text. Per-peer forwarding diagnostic history is capped at 32 metadata rows. The standalone native-child adapter discards child stderr.

## 11. Timing and bounds

| Mechanism | Current behavior |
| --- | --- |
| Event loop | `stream_select` maximum 250 ms; sleep 250 ms if no streams. Select error logs, sleeps 100 ms, retries. |
| TCP | Reads 8192 bytes per ready stream; output queue 65,536 bytes/MAP; no-write progress 30 seconds drops stream. |
| DNS | Independent child/MAP, 15-second timeout; terminate then SIGKILL after two extra seconds; output cap 16,384 bytes. Re-run every 900 seconds. Failed child startup falls back to synchronous DNS in main process and can block. |
| Link snapshot | Startup, then approximately every two seconds. |
| Monitor | At most once per second, only when new event metadata exists. |
| Forwarding status | Every 10 seconds. |
| Routes | Outgoing route data refreshes every 60 seconds. |
| FBB forwarder | Tick every five seconds. |
| Sysop request | Poll every two seconds; request age limit 30 seconds. |
| Cleanup | Spool sweep every 900 seconds; log prune at most hourly during cleanup. |
| Keepalive | Checked on ten-second maintenance tick. Config value rounds up to a ten-second multiple. |
| NODES | Request rate limit 60 seconds; route-change delay five seconds; cycle interval 900 seconds; fallback fragment spacing 10/60 seconds on success/failure. |
| Mail-for | Configured minutes, capped at 1440; default 10 minutes. |
| Temporary MAP | Expires after 900 seconds idle. |
| Rejection logging | Up to 60 records per 60 seconds. |
| Spool | 10,000 files / 64 MiB; AX.25 datagram max 500 bytes. |
| AX.25 | Default FRACK 5000 ms, retries 5, reconnect delay 300 seconds; ordinary I retries at five seconds, up to two retransmissions; persistent idle validation starts at 60 seconds. |

WordPress/database calls, message parsing/storage, files, reporting, and resolver-start-failure fallback are synchronous in the main process. There is no hard upper bound on loop delay if those operations stall.

## 12. Missing, incomplete, or unverified work

### Confirmed boundaries/gaps

1. **FBB subprocess is not live.** IPC child/coordinator is not connected to live direct, reverse, outbound, or NET/ROM forwarding. Main AX/IP process still owns link, sockets, and FBB application calls.
2. **Child checkpoint regression unresolved.** Native fixture still reports a durable ID after checkpoint insert rejection and reports no fake DB insert events. The exact runtime reason remains unresolved. Do not weaken the assertion.
3. **Live claim completion call mismatch.** Worker calls `completeFrameClaim()` on the receiver after spool cleanup; current receiver source does not define it. Claim completion/ownership release is not established. Since call happens after cleanup, an undefined-method error can leave a DB claim unresolved after the spool file is gone.
4. **No full spool replay.** Startup counts and sweeps files but does not re-submit unresolved records to the receiver. Automatic reconciliation of each staged frame with checkpoint, BID/message ledger, claims and intents is incomplete.
5. **No complete config hot reload.** Saved listener/MAP changes do not safely rebind/restart the worker automatically. Optional sysop restart is manually gated and waits for idle state.
6. **Synchronous DNS fallback.** Failure to start a resolver child invokes synchronous resolution in the event loop.
7. **No explicit fsync.** Spool/status writes use temp plus rename; no explicit fsync barrier.
8. **Operational verification absent here.** Source and fixtures do not prove behavior under real DB/storage failures, slow DNS/disk, service restart, compatible peers, or remote message acceptance.

### Coding conversation work

- Trace the child regression with safe instrumentation proving the effective child class/checkpoint mode and whether fake `wpdb->insert` runs. Preserve message privacy and the failing assertion.
- Run the regression in native PHP 8.0+ on the user’s laptop and fix product behavior based on that evidence.
- Implement/reconcile the live claim-completion method and ensure ownership is released only when no active peer work remains. Cover checkpoint, storage, spool rewrite/unlink, and claim-completion failures.
- Connect crash recovery across spool, checkpoint, frame claims, WordPress message/BID ledger, and send intents. Keep uncertain outcomes; never blind-replay or prematurely remove spool records.
- Integrate the child/coordinator only after recovery is real. Parent continues owning AX.25 link/socket/transmit state. Preserve direct, outbound, reverse, and NET/ROM sessions with backpressure, restart, and child reap handling.
- Apply saved Port 1 listener/MAP changes safely, with BBS-visible pending/failure state.
- Test slow DNS/DB/filesystem, concurrent peers, child exits/reaping, duplicate BIDs, spool recovery and event-loop latency. Distinguish local send, AX.25 acknowledgment, and remote application acceptance.

## 13. Source map

| Area | Main source |
| --- | --- |
| Worker startup, config, sockets, dispatch, timers and output | `worker/cm-fido-axip-worker.php` |
| AX.25 link state, acknowledgment, retries, persistence and status | `worker/cm-fido-ax25-link-engine.php` |
| DNS child isolation and timeout | `worker/class-cm-fido-axip-async-resolver.php` |
| AX/TCP master/slave/framing/queues | `worker/class-cm-fido-axip-tcp.php` |
| Persistence and scheduled-peer exclusions | `worker/class-cm-fido-axip-persistence-policy.php` |
| Live FBB receiver/checkpoint | `worker/cm-fido-ax25-fbb-receiver.php` and `worker/class-cm-fido-fbb-recovery-db.php` |
| Direct/reverse FBB | `worker/cm-fido-ax25-fbb-forwarder.php` |
| Separate FBB IPC prototype | `worker/class-cm-fido-fbb-child-supervisor.php`, `worker/class-cm-fido-fbb-receiver-coordinator.php`, `worker/cm-fido-fbb-receiver-child.php`, other `class-cm-fido-fbb-*` |
| Port 1 settings | `includes/class-cm-fido-packet-mail-settings.php` |
| Sysop request/result bridge | `worker/class-cm-fido-packet-sysop.php` |
| Background design docs | `docs/AXIP-Persistence-and-Isolation.md`, `docs/FBB-IPC-Protocol.md` |
| Relevant regressions | `test_script/axip_*.php` and `test_script/fbb_*.php` |
