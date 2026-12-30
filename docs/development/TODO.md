# Anything Goes BBS development TODO

## Development after the 0.6.0 tag

- [x] Complete JNOS B1 NET/ROM reverse turns, add evidence-preserving receiver retirement, and add a manual reverse-only NET/ROM poll (`5c7c8a9`, `44ac555`, `6447b7f`, `34ab4a5`). The December 28 station journal shows a completed scheduled N2NOV-7 reverse turn through nine duplicates. Both later outbound test offers were reported as duplicates.
- [x] Add opt-in outbound retry at worker restart, bulk FBB and spool actions, and configurable maintenance schedules (`2bdea90`, `9e042a9`, `12e4088`, `8f29318`).
- [x] Gate reverse requests on receiver readiness, handle overlapping sign-ons, recover interrupted B2 offers, continue after duplicate-only BPQ B2 blocks, and poll a busy direct AX.25 receiver after its last acknowledgment (`78fd775`, `b1c4368`, `504a39e`, `af2f6d6`). The [verification checkpoint](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) records 129 passing off-air scripts.
- [x] Record the station commit of `21305_KC2NJV` on `b1c4368` at 03:16 UTC on December 29. The committed message needs no recovery operation.
- [x] Verify the deployed AX/IP build on December 29, 2026. PID `3949977` and its systemd invocation matched the startup record for `865478c43885-dirty`. The startup package ID and installed file digest both matched the clean `865478c` package (`aa0b440c1d7298db3612b7904fe0206ac8b186245539a78056ed9024681ffa7f`).
- [x] Verify scheduled reverse turns on PID `3949977`. KC2NJV-8 completed B2/FC at 20:52:50, 21:02:59, 21:12:58, 21:23:07 and 21:33:06 UTC. N2NOV-7 completed JNOS B1/FA over NET/ROM at 21:26:13 UTC. KE0GB-7 completed BPQ B1/FA at 21:21:09 and 21:35:10 UTC, and K0WL-7 completed BPQ B1/FA at 21:14:16 UTC. Each received `FQ` and reported `receiver_complete`. These turns were empty.
- [x] **Echomail Areas local acceptance.** Chris tested and verified all Echomail Areas changes on the installed `2ce3ac1` build, including expandable rows, per-area saves, the Downloadable and Sysop Only settings, and the bulk controls.
- [x] **24-hour soak closed by operator decision.** Chris chose to continue routine daily log review in place of a dedicated soak.
- [ ] **Intermittent AX/IP mailbox prompt timeout.** KE0GB-7 and K0WL-7 acknowledged `BBS` with `remote_busy:false` on PID `3949977`, then timed out in `waiting_prompt` at 21:29:54 and 21:36:19 UTC with no mailbox SID. Capture a failing exchange and compare it with the successful December 29 manual B1 wire traces for KE0GB-7 (22:21:20 UTC) and K0WL-7 (22:21:21 UTC). The manual traces show the mailbox greeting, SID, prompt, `FF` and `FQ`. The manual journal excerpt omits the worker PID.
- [ ] **Remaining live FBB forwarding checks.** Verify B1/FA and B2/FC payload forwarding and durable receipt with actual traffic. On KC2NJV-8, verify Receiver Not Ready recovery, continuation after a duplicate-only B2 block, and the corrected handoff when a matching padded or fragmented reverse exchange occurs. On N2NOV-7, verify that overlapping sign-ons leave the forwarding turn active if they recur. Confirm that an interrupted inbound transfer can be accepted when the peer reoffers it, and that an eligible outbound BID retries on the next poll. [Station evidence and criteria](Anything_Goes_BBS_Development_Handoff_058.md#installed-station-forwarding-checkpoint)
- [ ] **N2MH-7 unanswered AX.25 connection attempts.** The peer exhausted one set of link attempts on December 29 under PID `3949977` before `BBS`. Confirm link establishment and ordinary forwarding when the peer is available.
- [x] **N5CTS-11 investigation closed after the operator disabled the MAP and forwarding.** The December 30, 2026 Port 1 snapshot at 01:07:13 UTC showed N5CTS-11 absent from the live MAP table. The active AX/IP worker journal showed zero poll or link events for the peer in the preceding 30 minutes. An earlier December 29 journal review on PID `3949977` showed four exhausted link attempt cycles. The manual poll capture showed six outbound AX.25 SABM frames to `172.94.99.40:10093` over UDP starting at 22:46:29 UTC, with no return frame. The poll timed out at 22:48:31 UTC in `connecting` before `BBS`. Automatic retries continued with queued mail. A separate raw AX/IP SABM probe over IPv4 protocol 93 received no AX.25 link response within 10 seconds. The loss point and the peer's raw AX/IP support remain unverified. Reopen link and forwarding verification if the peer is re-enabled.
- [x] **KO4YAW-15 LinBPQ test system being taken offline.** Chris is taking the test system down because it is unnecessary for routine operation. It can be re-enabled if future BPQ connection issues need testing.
- [ ] **Implemented, pending local testing.** Verify the queue schedules and the opt-in startup retry in an installed disposable site. Check disabled defaults, schedule timing, scope and stop behavior. Verify that stored mail, protected frames and resolved BIDs remain intact. [Queue maintenance checks](Anything_Goes_BBS_Development_Handoff_058.md#bulk-recovery-and-scheduled-queue-maintenance)
- [ ] **Automate isolated-zone nodelist updates.** Consider an optional download URL and independent update schedule for each isolated zone. First check whether the network distributes full nodelist editions through an authorized inbound TIC file echo and whether that feed can be mapped to the zone. Either approach should use the [existing nodelist importer](../INSTALL.md#attach-a-nodelist-to-an-isolated-zone) to validate the edition and zone and preserve the last valid list on failure. Keep manual uploads available and preserve the existing FidoNet download schedule.

Chris owns production installation. RF tests, a new tag and any merge to `main` require separate authorization. Keep C++ and live Winlink work on hold and benchmarks off-air.

## Release 0.6.0

The plugin header, version constant and WordPress stable-tag metadata match the [0.6.0 release tag](https://github.com/cmolnar65/cm_fido/tree/0.6.0). See the [release handoff and local acceptance](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) for installed-station checks.

- [x] **Phase 4** — Refuse dirty release builds and package the exact committed source (`aa2ea5c`).
- [x] **Phase 5** — Pin packaged README documentation links to the source commit (`aa2ea5c`).
- [x] **Phase 6** — Exercise packaged fresh WordPress installation and upgrade from tag `0.5.8` in isolated disposable sites (`f85bfb2`).
- [x] Show live received frame counts for JS8Call, JS8Modem and JS8Net (`78052a6`).
- [x] Restore visible Back and ESC/Left Arrow navigation across graphical terminal menus (`2c7b516`).
- [x] Persist each caller's terminal theme across sessions (`56b9b48`).
- [x] Verify the group at `000f031`: 364 PHP lint files, 114 regression scripts, 34 RF/FBB probe checks and 56 terminal sysop probe checks passed; development ZIP passed integrity verification.
- [x] Implement phases 7–13 across station health, operational alerts, delivery records and actions, configuration checks, support archives, selective restore, and shared mailbox indicators.
- [ ] Confirm installed behavior using the [phases 7–13 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-713-follow-up-and-local-acceptance). Keep the operator's overnight run separate.
- [x] Implement phases 14–17 across the shared address book, saved drafts, personal notification preferences and first-login tour.
- [ ] Confirm installed behavior using the [phases 14–17 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-1417-local-acceptance).
- [x] Implement phases 18–23 across contextual help, AX/IP partner and NET/ROM history, BID evidence, RF transmission history and spool alerts.
- [ ] Confirm installed behavior using the [phases 18–23 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-1823-local-acceptance).
- [x] Implement phases 24–30 across KISS NET/ROM, database timing, worker resources, retention previews, lazy loading, browser and terminal workflow coverage, and off-air benchmarks.
- [ ] Confirm installed behavior using the [phases 24–30 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-2430-local-acceptance).
- [x] Set the plugin version to 0.6.0 and reconcile the active READMEs, manuals, handoff and acceptance checklist with `develop`.
- [x] Audit the 0.6.0 development package and resolve its findings. Record the disposable checks and the PHP 8.0 / WordPress 6.2 backup round trip in the [development handoff](Anything_Goes_BBS_Development_Handoff_058.md#060-plugin-check-remediation).
- [x] Synchronize `main` and `develop` and tag their shared revision as `0.6.0`.
- [ ] Chris will publish the existing `0.6.0` draft and attach the verified ZIP. GitHub showed no asset on the draft as of December 29 UTC. The [handoff](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) records the package checksum.
- [x] Shared Inbox and Sent, mode-aware replies and forwarding, audited mailbox review and scoped emergency RF permissions (`f88d11d`).
- [x] Eight WordPress sections, dashboard, guided setup and task search (`3a5ff74`).
- [x] Shared interactive terminal menu, guided drafts, station news, staff roles and caller preview (`07c0f1d`).
- [x] Respect the Packet BBS flag and imported BPQ bit 0x10 at interactive login (`bff841f`). Preserve direct `BBS` and explicit `MENU`.
- [ ] Verify a real Web Terminal, SSH client and ANSI Telnet client with the same user. Test normal, Expert and BBS profiles separately. Record port, terminal type, build and UTC time.
- [ ] Confirm real partner sign-on and forwarding on the intended HF and AX/IP links. Verify airtime estimates, AX.25 YAPP and sysop traces using the [radio link acceptance checks](Anything_Goes_BBS_Development_Handoff_058.md#radio-link-tools-local-acceptance). Keep the operator’s overnight run separate from automated tests.
- [x] Record the last pre-bump feature checkpoint at `41e472d5ee74`. All 128 regression scripts and 90 supplemental probe checks passed on disposable or simulated interfaces.

See the [handoff](Anything_Goes_BBS_Development_Handoff_058.md) and [deferred roadmap](../deferred-roadmap.md).

## 1. Release 0.5.8

- [x] Independent per-partner NODES pacing, expiry diagnostics and active-first Packet Routes views.
- [x] Per-port BBS AUTO and @ALLCALL controls with a configurable 30-minute default requester cooldown.
- [x] Address Plugin Check findings and [document exceptions](Plugin_Check.md). Run the checker only on request.
- [ ] Sysop verification — confirm N2NOV reception, FBB delivery and cross-peer BID handling, JS8 reply ownership and PTT recovery during local testing. Record the 24-hour observation separately.

## 2. Packet radio and forwarding

- [ ] **NET/ROM over KISS** — Implemented, pending local testing with a configured KISS peer. Verify the advertised route cap and per-channel isolation.
- [ ] **13. Shared HF transmitter coordination** — **On hold.** Prevent simultaneous transmissions by Dire Wolf and VARA HF when they share a radio.

## 3. BPQ IPv4 gateway

- [ ] **14. Dynamic AX.25 ARP** — Dynamically resolve IPv4 addresses to AX.25 destinations.
- [ ] **15. Connected-mode IPv4** — Transport IPv4 over connected AX.25 sessions.
- [ ] **16. IPv4 prefix routing** — Support network prefixes and transit routing beyond individual host routes.
- [ ] **17. AMPRNet 44ENCAP** — Add IP-in-IP encapsulation for AMPRNet connectivity.
- [ ] **18. SNMP** — Support network management and monitoring.

## 4. JNOS Convers integration

Implemented on `develop` and covered by the Convers worker, codec, recovery, fingerprint, bridge and cycle regressions at `1b3741c`. See [optional peer setup](../INSTALL.md#optional-convers-peer-links). The worker uses outbound TCP connections. The optional BPQ bridge suppresses recent echoes within a bounded window. Live interoperability remains a separate check.

- [x] **19. Native JNOS Convers worker** — Implement the Convers protocol in an independent worker using server-to-server TCP connections.
- [x] **20. Convers channel mapping** — Map remote Convers channels to local BBS chat topics.
- [x] **21. Convers user management** — Track remote presence, joins, departures and channel changes.
- [x] **22. Convers messaging** — Support public and directed messages, reconnect handling and link status.
- [x] **23. BPQ Chat to Convers bridge** — Add optional cross-network message exchange with identity mapping and loop prevention.

## 5. Winlink

**On hold pending a response from the Winlink team.**

- [ ] **24. Reverse RMS Relay SYNC** — Receive Relay-side updates and reconcile message states using message IDs.
- [ ] **25. Native Winlink Hybrid operation** — Add radio-only HF forwarding and Message Pickup Station routing when an interoperability path is available.
