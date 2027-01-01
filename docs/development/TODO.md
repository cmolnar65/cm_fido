# Anything Goes BBS development TODO

## Forwarding changes on hold

Leave the stable AX/IP environment unchanged until Chris resumes these items.

- [ ] **On hold** — **Select forwarding partners by transport.** Separate partner enablement from MAP enablement. Identify direct and routed AX/IP (including JNOS NET/ROM), KISS packet RF, VARA HF/FM and other supported transports before handing a route to a worker. Preserve existing working routes, SSIDs, imported BPQ scripts, polling, queue ownership and inbound BBS negotiation. Do not guess a port driver from the port number or turn an unsupported script into a direct connection. Keep ambiguous or unsupported routes intact for review. No automatic MAP changes, RF execution or fallback sends. See the [NC8Q case and tests](Anything_Goes_BBS_Development_Handoff_058.md#nc8q).
- [ ] **On hold** — **Make scheduling diagnostics specific.** Distinguish disabled MAP, missing MAP, unsupported transport, malformed connect script and outside scheduled forwarding hours. Separate valid inactive TIMES bands from syntax errors. Identify the partner, selected transport, next hop and reason without logging secrets. Keep routine skips distinct from actionable warnings and avoid repeated noise. Cover both journal and operator status. Exercise all outcomes with disposable fixtures, including pipe-separated RF directives, indirect routes and time boundaries. Run the off-air JNOS NET/ROM, B1/FA and B2/FC regressions before pushing forwarding changes.

## Installed AX/IP observations • January 1, 2027 UTC

- [x] **Passive journal review, 03:47:14–04:00:56 UTC.** The worker queued 328 validated frames, received 220 NET/ROM NODES broadcasts and sent 61. Seven outbound FBB starts were logged. N2NOV-7 via NET/ROM and KE0GB-7 via AX.25 each returned FQ and completed reverse forwarding. KE0GB-7 reached mailbox ready twice. No PHP fatal errors appeared. Actual message delivery and full live acceptance remain unverified.
- KC2NJV-8 acknowledged BBS, timed out waiting for the prompt and acknowledged BBS again on retry. N5CTS-11 continued to time out while connecting with mail queued. KO4YAW-14 remains unavailable. The capture ends before all retries resolve.
- [x] **KC2NJV-8 after installation, passive review.** Two consecutive scheduled AX.25 calls reached BPQ 6.0.26.1 with B2/FC. At 04:40:03 UTC the combined poll started, committed inbound bulletin `21486_KC2NJV` at 04:40:11 and closed remotely at 04:40:13. The reverse-only poll at 04:50:11 completed at 04:50:18 with no inbound commit and closed remotely at 04:50:20. Both reported reverse completion and neither showed a crosslink. Neither started with queued mail. Outbound message acceptance, overall failure rate change and full live acceptance remain unverified.
- [ ] **Future off-air investigation 1 — direct FBB and NET/ROM coexistence.** In Chris's seven-day KC2NJV-8 sample all 15 logged 53-byte PID 0xCF opcode 0x01 crosslinks were followed within two seconds by a local DISC. Fourteen had an explicit `link_disconnected` failure in `waiting_prompt`. One outcome is unclear. Fourteen crosslinks predated the Jan 1 03:45:32 UTC update. Reproduce Dec 31 13:16:47 and Jan 1 04:20:06 using synthetic frames. Compare Dec 31 13:26 B2/FC success with two committed bulletins. Check direct link ownership, sequence handling, disconnect guard and misleading `local_forwarding_complete` label. The original Jan 1 frame was unavailable in the spool. Preserve routed JNOS, peer isolation and BBS negotiation.
- [ ] **Future off-air investigation 2 — intermittent mailbox prompt timeouts.** Separately reproduce a link acknowledgment of `BBS` followed by no remote SID before `session_timeout` in `waiting_prompt`. Trace prompt parsing, timing, retries and link state with silent, delayed, fragmented and normal synthetic replies. Compare failures per scheduled start over comparable windows before drawing regression conclusions. A link acknowledgment alone does not confirm mailbox readiness. Leave AX/IP, partner settings and polling unchanged. No live tests.

- [ ] **Deferred while AX/IP is on hold.** Review 18 PHP float-to-integer deprecations at `worker/cm-fido-ax25-link-engine.php:1182` in `sendRttRequest()`. The modulo operation drops fractional 10 ms ticks from the outgoing INP3 timestamp. Local RTT uses a separately recorded send time. When authorized, preserve the timestamp format and 32-bit wraparound, check tick boundaries off-air and rerun forwarding and recovery regressions.

## WordPress Plugin Check • December 31

- [x] **Four-phase cleanup outside forwarding.** Runtime commit `19853176f941`. Reviewed SQL, form handling, escaping, compatibility and BBS exceptions. The local comparison went from 67 errors and 254 warnings to 12 errors and 17 warnings. No findings remain in the 32 changed runtime files. The five runtime checks and four focused package checks passed. See [Plugin Check evidence](Plugin_Check.md#december-31-account-and-mailbox-cleanup).
- [x] **Development verification.** PHP lint passed, along with 91 selected off-air scripts, 104 account-only checks, 12 new rendering and search checks, and 18 before-and-after comparisons. Keep installed verification separate. No production installation or migration was performed.
- [x] **Forwarding and recovery comments only.** At `cb5097d8cdcb` scoped PHPCS exceptions address the final 12 errors and 17 warnings. All 35,157 executable tokens matched the baseline. Static, focused and runtime Plugin Check runs each reported zero findings. Off-air forwarding and recovery assertions passed, including JNOS NET/ROM, B1/FA, B2/FC and isolated raw loopback. Both forwarding changes above remain on hold. Installed and live acceptance remain separate. See [verification details](Plugin_Check.md#forwarding-and-recovery-comments-only-review).
- [x] **Bulletin test fixture.** Matched the synthetic local bulletin subject to its existing header in `test_script/packet_bulletin_fanout.php`. With all PHP diagnostics enabled, the same 35 assertions passed and warnings dropped from four to zero. All 153 off-air scripts and the separate raw AX/IP loopback passed, including JNOS NET/ROM, B1/FA, B2/FC and recovery coverage. Forwarding code remains unchanged.

## User accounts — Implemented, pending local testing

### Verified on the installed site

- [x] Chris verified the backup and completed migration. The 115 directory records initially comprised 94 reserved Subscribers, 14 stations, six indexed WordPress accounts and one linked account. Approval of the test caller explains the extra reservation compared with analysis. All 101 WordPress users had directory entries. All 109 BPQ cards remained and each had one archive entry.
- [x] The 14 station snapshots matched on ID, callsign, flags, approval and WordPress owner. All remained unmanaged with no WordPress link. The Expert reset left no non-BBS Expert flags. Scheduled reverse sessions completed with K0WL-7, KC2NJV-8 and KE0GB-7 after migration.
- [x] Directory paging, terminal signup, restricted access before approval and the existing operator's two logins worked. Chris enabled **Reserve Subscriber logins on approval**.
- [x] `tuser` verified email and activated a separate WordPress password from the terminal. The prompts showed the configured eight-character minimum and masked input. SQL confirmed active status, packet owner 109, WordPress ID 255 and sharing off. Chris confirmed web login worked with ServSys after the session recursion fix in `a3d9096`.
- [x] **Independent passwords after activation.** Chris confirmed all four `tuser` login tests passed. Terminal and WordPress each accepted their own password and rejected the other. The database check passed for packet 109 and WordPress 255, active, managed, approved, activated and `shared=0`.
- [x] **Terminal recovery and reset.** Chris confirmed the full `FORGOT` and `RESET` flow for `tuser`, including email delivery. The login screen redraw fix is in `db95ac8`.
- [x] **Privileged access and mailbox visibility.** Chris confirmed administrator and sysop protections. `tuser` saw only its own mailbox. `cmolnar` saw the appropriate mailboxes and preferences.

### Disposable WordPress verification

- [x] **Rollback and reprocessing.** All 107 account checks passed on isolated WordPress 6.8.12 with synthetic records and intercepted mail. Single and batch rollback quarantined unused reservations and blocked web access. The batch resumed from its 20-card checkpoint. Activated and shared accounts were protected and later registrations were untouched. Two reprocessing passes reused the same account and WordPress IDs. Source cards, encrypted archives and WordPress credentials matched the pre-rollback snapshot. The updated terminal password and off-air passwordless station poll still worked. Verified rollback history and completion events. No production rollback is needed.

- [x] **Fresh terminal caller and shared login.** All 36 checks in `test_script/terminal_account_lifecycle_regression.php` passed on disposable WordPress 6.8.12. Synthetic `tuser2` registered without a callsign or email, had restricted posting and could contact SYSOP. Approval reserved one locked Subscriber. Emergency recovery worked without email and rejected code reuse. After intercepted email verification, ACCOUNT SHARE activated web access. Both interfaces accepted password changes made from either side and rejected retired credentials. Private mail stayed with its owner. A separate loopback HTTP login reached the BBS and WordPress profile with the updated password. No production changes.

- [x] **Account safeguards.** All 37 checks in `test_script/account_safeguards_regression.php` passed on fresh WordPress 6.8.12. A populated private mailbox, Echomail subscription, area and thread read positions, display mode and theme survived migration and two reprocessing passes. Separate accounts required both proofs to consolidate. Incorrect proof and a separate-password policy left both logins intact. Successful sharing retired both previous passwords.
- [x] **Recovery and revocation.** Superseded and expired email codes failed. Reset invalidated the rest of the emergency codes. A replacement set was issued and expired codes failed. Verified the three-email, ten-attempt and 24-request endpoint limits. Revocation blocked the managed session, browser login, terminal password, Web Terminal and SSH mapping. Subscribers could neither grant permissions nor issue sysop codes.
- [x] **Access and services.** Administrator and sysop SSH identity mappings worked before and after migration. Administrator SSH policy and excluded-user restrictions held. Denied Doors, Chat, Netmail, Echomail, Internet email, JS8, APRS, packet mail and bulletin posting individually while retaining the other eight grants. JS8 reception from a local snapshot and APRS receive identity remained available with transmission denied.
- [x] **Companion regressions.** The account-only portion of the migration suite passed 104 checks with the AX/IP worker and poll fixtures omitted. Coverage included email-address login, approved WordPress callers without callsigns, sysop code use and expiry, masking, cancellation and validation. Another 306 checks passed across terminal caller, display, menu tree and standard menu suites. The Chromium Web Terminal test passed secret input, transcript and disconnect checks.

### Remaining installed checks

- [ ] **Client acceptance.** Retain the installed menu and display checklist below. Compare masking, Backspace, cancellation, validation messages and transcript privacy on deployed clients. Automation exercised SSH identity mappings in memory, without an external SSH key exchange. Mail was intercepted. Keep actual delivery, client behavior and production acceptance separate from these results. Do not repeat the production migration.

Follow the full [seven-phase account checklist](Shared-accounts.md). Development regressions, WordPress Plugin Check, installed acceptance and separately authorized live forwarding remain distinct.

### Deferred development note for ServSys

- [ ] **When Chris reopens the ServSys conversation, share this finding.** During WordPress `determine_current_user`, the BBS managed-session check called `user_can()`. ServSys `Authorization.php` (lines 34 and 23) ran `filter_user_caps()` and `can()`. Its `current_company_id()` in `CompanyContext.php` (line 8) called `get_current_user_id()` and restarted user resolution. The affected browser request exhausted 512 MiB. Chris verified the BBS fix in `a3d9096` on the installed site. Retain that safeguard.
  - Ask ServSys to handle unresolved users without recursively looking up the current user. Preserve company isolation and authorization checks. Test a fresh Subscriber session, denied access and administrator access with both plugins enabled. No ServSys changes or notification until Chris resumes that work.

## Next session • December 31, 2026 UTC

- [ ] **N5CTS-11 — enabled, awaiting Pascal’s network investigation.** Chris re-enabled the UDP MAP (`172.94.99.40:10093`) and automatic forward and reverse polling. Leave both the MAP and forwarding enabled with normal retries. This supersedes the earlier disabled and closed status.
  - On December 31 at 21:41:20–21:41:51 UTC, the initial AX.25 attempt and five retries ended before BBS negotiation. Both traceroutes showed repeated hops near Arelion/Voxility. A routing loop remains unconfirmed.
  - Await Pascal’s VPN and UDP forwarding findings. Check existing logs for a direct link and completed forwarding on a scheduled poll. Keep the AX/IP development holds in place.

- [ ] **Installed acceptance after the menu redesign.** Follow the [current verification list](Anything_Goes_BBS_Development_Handoff_058.md#installed-verification) and retain every earlier open item. The 0.6.1 rollback point predates the menu changes.
- [ ] **Health follow-up.** Chris later reported AreaFix replies. Correlate protected inbound REPLY values with outbound MSGIDs if available. Confirm which requests were processed before attributing recovery to ZIP or naming. Keep the installed credential-editor check. Coordinate further station activity with Chris.

## Continuing work from the 0.6.0 development cycle

- [ ] **Signal Fleet installed verification.** On `5fa4587` or a descendant, verify shared solo and multiplayer state through web, terminal and the agreed connected packet/VARA modes. With separate operator authorization for RF, verify JS8 opt-in, one committed shot, matching remaining allowance on the web, and duplicate retry. [Acceptance procedure](Anything_Goes_BBS_Development_Handoff_058.md#signal-fleet)
- [ ] **Health AreaFix response and installed credential editor.** Chris emailed the upstream operator after authenticated delivery of AreaFix requests 27–29 produced no observed reply. Chris subsequently reported replies. See the updated Health item above. Confirm whether the upstream processed the packet, provisioned `999:300/3` for AreaFix and queued a reply. On `f77cb29` or a descendant, save the existing peer as bare `999:300/2` with the password fields blank, verify it reloads as `999:300/2@health` and authenticates. [Health evidence](Anything_Goes_BBS_Development_Handoff_058.md#health-ftn-network-and-areafix)

- [ ] **Intermittent AX/IP mailbox prompt timeout.** KE0GB-7 and K0WL-7 acknowledged `BBS` with `remote_busy:false` on PID `3949977`, then timed out in `waiting_prompt` at 21:29:54 and 21:36:19 UTC with no mailbox SID. Capture a failing exchange and compare it with the successful December 29 manual B1 wire traces for KE0GB-7 (22:21:20 UTC) and K0WL-7 (22:21:21 UTC). The manual traces show the mailbox greeting, SID, prompt, `FF` and `FQ`. The manual journal excerpt omits the worker PID.
- [ ] **Remaining live FBB forwarding checks.** Verify B1/FA and B2/FC payload forwarding and durable receipt with actual traffic. On KC2NJV-8, verify Receiver Not Ready recovery, continuation after a duplicate-only B2 block, and the corrected handoff when a matching padded or fragmented reverse exchange occurs. On N2NOV-7, verify that overlapping sign-ons leave the forwarding turn active if they recur. Confirm that an interrupted inbound transfer can be accepted when the peer reoffers it, and that an eligible outbound BID retries on the next poll. [Station evidence and criteria](Anything_Goes_BBS_Development_Handoff_058.md#installed-station-forwarding-checkpoint)
- [ ] **N2MH-7 unanswered AX.25 connection attempts.** The peer exhausted one set of link attempts on December 29 under PID `3949977` before `BBS`. Confirm link establishment and ordinary forwarding when the peer is available.
- [ ] **Implemented, pending local testing.** Verify the queue schedules and the opt-in startup retry in an installed disposable site. Check disabled defaults, schedule timing, scope and stop behavior. Verify that stored mail, protected frames and resolved BIDs remain intact. [Queue maintenance checks](Anything_Goes_BBS_Development_Handoff_058.md#bulk-recovery-and-scheduled-queue-maintenance)
- [ ] **Automatic nodelists — Implemented, pending local testing.** Follow [source setup and reprocessing](../INSTALL.md#attach-a-nodelist-to-an-isolated-zone).
  - [x] **Server ZIP checks.** PHP 8.3.6 CLI and WP-CLI reported ZipArchive available. The running BinkP worker had the PHP ZIP extension loaded. Apache PHP 8.3 has ZIP configured.
  - [x] **FidoNet older-edition protection.** Chris confirmed that the newer URL edition remained active when he tried the older NODELIST delivery (`nodelist.z52`, file #4). Edition date determines precedence.
  - [ ] **HealthNet zone 999 — awaiting a complete nodelist.** Confirm the actual authorized uplink, tag and filename pattern before enabling the mapping. Verify automatic import while the file is pending public review, unchanged publication and relay state, correct HealthNet lookups and an unchanged FidoNet directory.
  - [ ] **Other installed checks.** Confirm ZIP availability in the WordPress web runtime, the original FidoNet schedule, manual uploads, successful reprocessing of a retained current edition by file ID, invalid-edition protection, independent URL schedules, fallback and history. Use disposable data for failure cases. Live activity requires separate authorization.

Chris owns production installation. RF tests, a new tag and any merge to `main` require separate authorization. Keep C++ and live Winlink work on hold and benchmarks off-air.

## Release 0.6.0

- [ ] Confirm installed behavior using the [phases 7–13 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-713-follow-up-and-local-acceptance).
- [ ] Confirm installed behavior using the [phases 14–17 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-1417-local-acceptance).
- [ ] Confirm installed behavior using the [phases 18–23 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-1823-local-acceptance).
- [ ] Confirm installed behavior using the [phases 24–30 local acceptance checklist](Anything_Goes_BBS_Development_Handoff_058.md#phases-2430-local-acceptance).
- [ ] Chris will publish the existing `0.6.0` draft and attach the verified ZIP. GitHub showed no asset on the draft as of December 29 UTC. The [handoff](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) records the package checksum.
- [ ] **New caller installed verification.** Sign in with a fresh Telnet application without a callsign. Check pending status, numbered text selection, and the approved menu after approval. Check an unmatched custom menu rule, ANSI-BBS with BINARY, UTF-8, and plain text fallback. Confirm Web Terminal and SSH menus, including plain SSH with `TERM=dumb`. Reconnect to verify saved text and Expert choices.
- [ ] Verify a real Web Terminal, SSH client and ANSI Telnet client with the same user. Test normal, Expert and BBS profiles separately. Record port, terminal type, build and UTC time.
- [ ] Confirm real partner sign-on and forwarding on the intended HF and AX/IP links. Verify airtime estimates, AX.25 YAPP and sysop traces using the [radio link acceptance checks](Anything_Goes_BBS_Development_Handoff_058.md#radio-link-tools-local-acceptance).

See the [handoff](Anything_Goes_BBS_Development_Handoff_058.md) and [deferred roadmap](../deferred-roadmap.md).

## 1. Release 0.5.8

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

- [ ] Verify live JNOS Convers interoperability with a configured peer. [Optional peer setup](../INSTALL.md#optional-convers-peer-links)

## 5. Winlink

**On hold pending a response from the Winlink team.**

- [ ] **24. Reverse RMS Relay SYNC** — Receive Relay-side updates and reconcile message states using message IDs.
- [ ] **25. Native Winlink Hybrid operation** — Add radio-only HF forwarding and Message Pickup Station routing when an interoperability path is available.
