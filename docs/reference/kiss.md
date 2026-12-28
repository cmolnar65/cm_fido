# KISS and BPQtoAGW operations

## Caller access and forwarding

Use **Ports & Radio → Radio ports** for the physical port and **Mail & Forwarding → Forwarding partners** for the peer and schedule. A numbered direct RF route must name the intended port and callsign. Keep the existing `BBS` step when the remote node requires it. A packet terminal session uses native prompts. The shared interactive menu adds no RF menu traffic.

Check **Reports & Logs → Packet activity** and the worker journal for the selected port. A listening connection alone cannot prove an FBB delivery. On a development checkout, `php test_script/rf_fbb_schedule_probe.php` exercises port selection, connect scripts, reservations and cooldowns without a live radio. Opt-in [NET/ROM over KISS](../INSTALL.md#optional-netrom-over-kiss) keeps routes and NODES schedules per channel. Each directed update includes the home station and at most 25 learned routes by default. Set the cap to zero for a home-station-only announcement. Physical-peer acceptance remains [open](../development/TODO.md#2-packet-radio-and-forwarding).

## Installation

Use the matching WordPress plugin and complete worker directory. The service needs PHP CLI with proc_open, nonblocking pipes, the WordPress database driver, and access to the same wp-load.php as the site. Set WP_ROOT and WP_SERVER_NAME as described in the [installation guide](../INSTALL.md). Use a private, persistent local filesystem for CM_FIDO_KISS_STATE_DIR (default `/var/lib/cm-fido-kiss`) and a separate service-owned socket directory. Keep the state outside the web root. Back up the database and spool together before upgrading. The worker checks the shared FBB recovery table at startup. Verify the plugin has completed its database upgrade.

One worker holds worker.lock. It owns the TCP streams, link windows, terminal reservations, FBB turn changes, and frame retirement. PHP subprocesses handle outbound offers and incoming reverse mail. A child waits for a parent queue receipt before proceeding. A stalled application request has a 15-second deadline. Leave enough memory and database connections for the active ports. Receiver work is serialized per port.

## Settings and transmission

Use **Anything Goes BBS → Ports & Radio → Radio ports**. Set a valid NODECALL and a unique modem channel per endpoint. Start in **Listen only**. To enable forwarding, select an enabled FBB partner with a direct connect script such as `C 7 KO4YAW-15`. Check the site's allowed times and enable reverse requests for pickup. Keep the SSID when addressing a radio peer. A Mail For pickup requires a unique configured route. A terminal reservation delays a mail poll.

The worker reads saved radio and forwarding settings about once per second. Disabled or missing ports and changed endpoints stop participating. Listen only blocks new transmissions, including repeats, terminal connections, and beacons. Identity, APRS, or modem changes may suspend transmissions until restart. Restart after configuring ports to apply new parameters and create sockets. A shared TCP stream can reconnect all its channels if queued bytes become ineligible or an active forwarding route changes. Bytes already written to a modem cannot be recalled. Use the transmitter inhibit for immediate physical silence.

## Reading diagnostics

Expand **KISS diagnostics** on the port card. The worker publishes status.json about once per second. The card ignores stale snapshots after ten seconds. Refresh after making a request.

- Check the effective restriction and connection state first. Retry delay and TCP byte counters apply to the whole endpoint. Frame counters belong to the logical port.
- **queued_frames** counts accepted frames. **written_frames** counts complete writes to the TCP socket. Check **refused_frames**, **modem_pending_bytes**, **modem_discarded_bytes** and **beacon_backlog** for congestion. TX monitor entries require a complete write. Only remote protocol acknowledgements establish link progress.
- The modem reserves 4 KiB of its 16 KiB queue for control traffic. Scheduled ID, Mail For, weather, position and manual beacon refusals get at most four attempts spaced five seconds apart per batch. Pending retries are volatile. Ambiguous writes receive no automatic beacon replay.
- Active links show outstanding and queued frames, queued bytes, RR, RNR, REJ, SREJ, acknowledged frames, retransmissions and timeouts. RNR means the remote station is busy. Check PACLEN, MAXFRAME, FRACK, RESPTIME and RETRIES against modem turnaround before changing timers. Large payloads are sliced as the window opens.
- Sessions show the peer and phase. Last transfer times are UTC. **loop_max_ms** measures the longest loop interval since publication, including the normal sleep. **settings_ms** measures the latest settings read. Partner status refreshes on changes and on a periodic heartbeat.

## Recovery

Inspect `mail-port-<number>/` under the state directory. Each JSON record contains private base64 information bytes. Keep them out of public logs. Startup indexes existing files. Periodic reconciliation runs every five minutes. The 10,000-record limit includes invalid records. An exhausted or unwritable spool stops that transfer.

1. Inspect the oldest pending time, peer counts (up to 20 peers displayed), worker error and journal. **Active** records belong to a live conversation. **Checkpoint** records have a parser reference. **Duplicate** identifies a byte-identical copy of a sequenced record. Repeated packet text alone is insufficient. **Review** covers unresolved and legacy data. Invalid records stay in place.
2. After an interruption the receiver can save a B1 prefix for an exact matching proposal and release unfinished BID reservations at startup or the next receiver connection. A prefix count indicates possible recovery. It does not guarantee the peer will resume. Retain the original records.
3. With administrator privileges, use **Rescan port** while idle. Enter the exact peer and use **Request fresh poll** for a new connection, subject to route, schedule, cooldown and availability. The worker never injects a previous connection's raw bytes into the new link.
4. After verifying the BID and delivery history, **Archive inactive** moves up to 100 eligible records for that peer into `archive/`. This can include unresolved review records. **Restore for review** moves records back without transmitting or overwriting files. Active peers, pending checkpoints, malformed records and name collisions are protected. Nothing automatically purges the archive. Keep an eye on free space.
5. Only one recovery request can wait at a time. Requests expire after 30 seconds. Check the timestamped result before repeating. For an interrupted outbound offer, check the shared FBB recovery journal and confirm delivery with the peer before authorizing a retry. Startup completes recorded remote acknowledgements under the attempt lock.

## Local validation

Run against a disposable WordPress database only. From the repository root, set CM_FIDO_TEST_WP_ROOT and run the following.

```sh
php test_script/kiss_recovery_regression.php
php test_script/kiss_supervision_regression.php
php test_script/radio_tcp_regression.php
php test_script/ax25_fbb_wire_regression.php
python3 test_script/kiss_loopback.py
```

For local hardware acceptance, start with a dummy load or isolated modem. Check independent channels, listen-only transitions, a direct terminal, a scheduled offer, reverse pickup, disconnect during a block, reconnect and BID deduplication. Verify the peer's copy before authorizing an ambiguous retry. During the operator's 24-hour run record initial and final spool counts, oldest record, memory, loop times, modem reconnects, retry counts and confirmed transfer totals.
