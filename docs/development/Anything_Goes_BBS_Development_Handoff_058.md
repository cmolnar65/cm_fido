# Anything Goes BBS development handoff

## January 1, 2027 UTC • restart here

Chris Molnar (KO4YAW) works on [cmolnar65/cm_fido develop](https://github.com/cmolnar65/cm_fido/tree/develop). This section and [TODO](TODO.md) supersede older status and priorities. Preserve every open item in older checklists. Archived commands and approvals are historical. Begin with a short list of remaining non-AX/IP work and wait for Chris to choose the next task.

### Restore and protect the work

- Use one checkout. Verify origin, working tree, stashes, branches, tags and live GitHub head before editing. Preserve newer commits and local changes. Use normal pushes to develop after each update and verify a clean tree. Never force-push. See START-HERE.md in the recovery ZIP for snapshot IDs and offline restoration. The archive commit follows its snapshot.
- Main and annotated 0.6.1 resolve to `77787c6`, an internal rollback point only. Last executable plugin changes at `1985317`, forwarding/recovery comment cleanup at `cb5097d`, latest test fixture at `ef40ec4`, latest station review at `aad4b50`. The installation history comes from Chris's reports. No build hash was independently read from production here.
- Chris builds and deploys. No routine installation ZIPs. Production changes, live stations, RF, new tags and main merges require separate approval. C++ and live Winlink stay on hold. Benchmarks stay off-air. Preserve production mail, queues, recovery, claims and resolved BIDs. Supply pasteable server commands. Ask before reducing any phase. Report unfinished work explicitly. If only installed checks remain, say “Implemented, pending local testing” and list them precisely.

### Work since the December 31 archive

- Web, Web Terminal, SSH and Telnet use folder-first file areas and sortable lists. Verify installed navigation, sorting, paging, access and display using the [installed checklist](#installed-verification) and [Word checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx). Keep Signal Fleet, Health AreaFix correlation, menus and all earlier acceptance work open where unverified.
- Authorized TIC nodelist processing is independent of download approval and supports reprocessing. A newer FidoNet URL edition retained precedence. HealthNet zone 999 still needs actual authorized source details and installed full-list validation. Preserve per-zone isolation and the newer list on failure.
- [Seven account phases](Shared-accounts.md) and TODO distinguish installed evidence from disposable automation. Migration finished Dec 31 20:14:05 UTC. All 109 cards archived, 115 directory rows, 101 WordPress users, 14 unchanged BBS stations. Do not rerun migration. Reservation on approval enabled. Chris verified separate credentials, activation, recovery, administrator/sysop safeguards and mailbox visibility. Preserve passwordless BBS polling, the configured minimum, optional sharing for eligible callers, email logins, menus, terminal discovery and independent send permissions. Passive JS8 and APRS listening stays open. Keep client acceptance pending. Rollback and fresh caller tests used disposable WordPress. Keep the ServSys follow-up for that separate conversation.
- [Plugin Check](Plugin_Check.md) reached zero findings in recorded development runs. The later synthetic bulletin correction passed 153 off-air scripts plus isolated raw loopback. Keep Plugin Check, development regressions and installed/live acceptance separate. No rerun for this documentation snapshot.

### AX/IP hold and passive evidence

- Leave AX/IP and FBB alone. Partner transport selection and diagnostic changes remain on hold. Preserve the [NC8Q RF script](#nc8q), disabled NC8Q-7 MAP, BBS keyword, automatic forwarding, JNOS NET/ROM, B1/FA and B2/FC. Before any future authorized forwarding push run the off-air forwarding and recovery suites.
- KC2NJV-8 successfully completed automatic B2/FC polls at 04:40 and 04:50 UTC, committing one inbound bulletin. Outbound acceptance and comparative failure rates remain open. See TODO for two future off-air investigations into local DISC after NET/ROM activity and separate prompt timeouts. Keep the INP3 timestamp deprecation deferred.
- N5CTS-11 MAP and forwarding are enabled again. Leave normal scheduling intact pending the remote network investigation. KO4YAW-14 is unavailable for chat. KO4YAW-15 is a separate optional offline test station. No test transmissions.

## Archived December 31 handoff

Updated December 31, 2026 UTC for Chris Molnar (KO4YAW). Continue on [cmolnar65/cm_fido • develop](https://github.com/cmolnar65/cm_fido/tree/develop). This section supersedes older status notes below. See [TODO](TODO.md), [Plugin Check](Plugin_Check.md) and the [Word acceptance checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx). Keep historical procedures and approvals separate from current authorization.

## Restart and scope

- Latest runtime and test changes at handoff are `29d0b53b6c2064f70e5929c7c8ec06cd228c8251`. The handoff commit changes documentation only. Read the exact snapshot ID in the archive's START-HERE.md. Check GitHub again, preserve newer work and local edits, and use normal fast-forward pushes only.
- Chris builds packages and handles deployment. No release, tag, main merge, production edit, test transmission, live peer, or RF activity without separate approval. Keep C++ and live Winlink on hold. Benchmarks stay off-air. Preserve mail, queues, recovery records, claims and resolved BIDs. No database reset on an installed site.
- Preserve all agreed phases. Ask before reducing scope. Report unfinished work explicitly. When only post-install checks remain, report “Implemented, pending local testing” with the exact checks. Provide server diagnostics as pasteable commands. Use “user” in Sysop screens.
- Next discussion covers transport selection and diagnostics. Both remain open. No forwarding changes were made for NC8Q. Review the design with Chris before implementation.

## NC8Q

Chris identified the saved NC8Q connect script as RF. The separate NC8Q-7 UDP MAP was unchecked and absent from the enabled listener maps. The partner was enabled, hourly forward and reverse, 0100–2359 station time, personal only, NET/ROM mailbox and FBB blocked enabled, B1 and B2 allowed. Preserve the exact saved script as inert evidence.

```text
ATTACH 3|RADIO 14.1069 USB 2|C DAYBBS
```

The installed parser returned null at 0000, 0600, 1200, 1800, 2159, 2213 and 2359. The worker warned invalid_connect_script at 21:59:21 and 22:13:07 MST on December 30. This is local validation. No successful or failed remote NC8Q negotiation was demonstrated. The actual RF driver remains unverified.

Trace CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners and configured_outgoing_routes in includes/class-cm-fido-packet-mail-settings.php into worker/cm-fido-axip-worker.php and worker/cm-fido-ax25-fbb-forwarder.php. Inspect scheduledPeers, connectSteps, routeTransportPeer, scheduling and inbound eligibility. Parsing can precede MAP lookup. The initial C/CONNECT pipe normalization does not cover ATTACH. The parser rejects ATTACH and RADIO, and returns null for a valid script with no active time band. Preserve direct, scripted, SSID-specific and indirect next hops. Check KISS and VARA worker ownership and unsupported paths before deciding how to represent transport. Do not silently reinterpret RF directives, activate a disabled MAP or assume a callsign and its SSID are interchangeable. See the first two TODO items for coverage.

## Evidence and revisions

| Snapshot | Result and limitations |
| --- | --- |
| 0.6.0 at 991a3fa | Historical release package and Plugin Check findings only. Earlier development 5fa4587 and docs 3a64e8a are historical. |
| main and annotated 0.6.1 peeled to 77787c6eafe64622ce404526141f5d7ee395638d | Internal rollback point, unreleased. 424 PHP lint passes. Full off-air run 136/139 initially, 138/139 after environment retries. Housekeeping fixture failed. No WP Plugin Check for 0.6.1. |
| 00a114e on develop | Repaired housekeeping recipient fixture and initialized terminal identity test tables. The tag remains unchanged. |
| 8eb47f7 | Six-phase menu work. 140/141 initially, then nine targeted passes after moving GUIDE WP help. All 141 covered across runs. |
| dd6489b and f8b46b1 | Node screen links, active-menu preview, single-menu repair, parent links. Targeted PHP and browser tests passed. |
| 29d0b53 | Updated web and terminal help, command paths and first-login tours. Targeted online help, browser, terminal, games and menu tests passed. JNOS NET/ROM, B1/FA and B2/FC passed off-air. No claim of a new full-suite run or production acceptance at this head. |

See the archived [tag run](evidence/Off-air-0.6.1.txt) and [menu run](evidence/Menu-off-air-results.txt). The ZIP also includes recent targeted logs. Do not infer the running source revision from a SID or plugin version. Check the installed package build-info.json, fingerprint and Worker Status against systemd ExecStart, actual PID, command line, start time and worker paths. Reconnect persistent sessions after Chris installs/restarts updated workers. The tag restores code only. Preserve independent database, settings, spools and service backups before installation.

## Installed verification

**Implemented, pending local testing** for the menu and help changes. Use disposable accounts and data. Any RF or live-station step remains separately gated.

1. Check Web, Web Terminal, SSH and Telnet access by role. Confirm File Areas, Messaging, Doors, Chat and Utilities, separate Settings, Help, Sysop and Log Off, plus correct parent links. Verify privilege filtering and user terminology. Test MAIN, BACK, 0, MENU ROOT, HELP MENU, HELP MENUS, HELP TOPICS, HELP SEARCH, HELP GAME and individual game topics. Confirm Expert, scripted BBS and RF text bypass in isolation. The BBS keyword must continue directly to packet forwarding.
2. Verify the one-time reset and Node editor at admin.php?page=cm-fido-terminal-screens#node. Confirm the shared home tree, expandable submenus, role previews, save redirects, later edits surviving reload, and native override warning. A native Node override can bypass shared navigation. A copied custom tree starts with All areas only. The built-in menu supplies dynamic networks.
3. Check Messaging > Echomail Areas filters zone 1 FidoNet, 999 HealthNet, Local/Unassigned and other configured names. Verify All areas, subscriptions and QWK isolation. Check responsive lists, original FTN timestamps, unread-only previous/next on web Echomail, Netmail, Packet Mail and combined inbox. Preserve existing bulletin and terminal navigation.
4. Confirm new FTN ANSI source preservation, safe web and terminal display, QWK reading, and plain fallback for older stripped data. Check Netmail REPLY and other control lines on new imports, Echomail network origins, TZUTC and TID. SEEN-BY sorting and compression remain deferred.
5. Verify approved terminal identities in user cards, editing, password reset, security and callsign permissions. Exercise Packet Personal Mail receipt, reading and replies without a WordPress account and verify permission revocation. WordPress provides web access.
6. Verify Doors and GAME list available titles. GAME FLEET, GAME TICTACTOE, GAME USURPER and configured short names honor availability and browser compatibility. Web exits return to Games. Signal Fleet lives in doors/signal-fleet. Verify shared solo and multiplayer state on all agreed modes in the detailed Signal Fleet section below. For separately authorized JS8 testing, one accepted shot must show one turn left in the same web match. Repeating that shot must leave one turn.

## Station observations

- **Health.** The upstream requested ZIP and 8.3 filenames. Per-uplink packaging, debug capture and automated %HELP are implemented. Earlier 27–29 had no observed reply at the time. Chris later reported multiple replies. For 999:300/3@health to 999:300/2@health, b21d5ffb.th0 contained one AreaFix request (MSGID 999:300/3 6B35B705, %LIST, %QUERY, %HELP), a4c1c764.th0 one personal netmail and 97828175.th0 one HN_TEST post. Each ZIP matched its single packet and received M_GOT. This proves transport acceptance only. Which requests elicited replies remains unresolved. Do not expose passwords or share debug packets. Historical system cron was changed to a once-per-minute WP-CLI invocation with flock. Verify current schedules separately if needed.
- **December 30, 21:42:44–22:14:23 MST.** The supplied filtered excerpt contains 11 mailbox handshakes, nine sessions requesting reverse polls, eight reverse requests issued, seven reverse completions and two KE0GB-7 failures (receiver idle and disconnect). Two forward-only sessions had no message queued. No payload transfer was demonstrated. N2NOV-7 JNOS NET/ROM B1/FA completed a reverse poll, KC2NJV-8 B2/FC completed three, KE0GB-7 two and K0WL-7 one. KC2NJV-11 showed link establishment. Listener restarts at 21:59:21 and 22:13:07. The advertised SID changed from 0.6.0 to 0.6.1. Installed package and invocation were not verified. Keep earlier prompt timeouts, N2MH-7 link establishment, real forwarding, interrupted recovery and disposable queue checks open. No recorded overnight result. Dedicated soak closed.
- **Exceptions.** KO4YAW-14 is Chris's unavailable test chat system with a MAP left enabled at the time. KO4YAW-15 is a separate optional offline test station. N5CTS-11 disabled and closed. GB7RJJ, K7EK, PU2XTC and WW2BSA reported no_available_map. Verify intent before reclassifying them.

---

## Historical record through the rollback point

### Source and verification at the checkpoint

Chris Molnar (KO4YAW) owns production at `cmolnar.com`. Continue in [`cmolnar65/cm_fido` on `develop`](https://github.com/cmolnar65/cm_fido/tree/develop). The [0.6.1 tag](https://github.com/cmolnar65/cm_fido/tree/0.6.1) marks the rollback point before the menu redesign. It includes all development through `c3761ab` plus release metadata and documentation. Verify the GitHub head and working tree when resuming. Preserve local changes and use normal fast-forward pushes.

The 0.6.1 source passed 424 PHP syntax checks and 30 off-air scripts, including JNOS NET/ROM, B1/FA and B2/FC regressions. The tag preserves source only. Back up the database, private spools, settings and worker configuration separately before upgrades. Package checks and installed acceptance remain separate.

### Historical evidence through the December 30 handoff

| Evidence | Revision and result |
| --- | --- |
| Signal Fleet checkpoint | `5fa4587` passed 414 PHP lints and 133 off-air scripts, including AX/IP and FBB, FTN isolation and remote-node credentials, Signal Fleet, and packaged installation and upgrade from 0.5.8. The final Fleet-specific run also checked an RF board query, parallel requests, the common two-turn limit, and JS8Call and JS8Modem message handling. A disposable browser test passed for both pretty and plain permalinks. Both supplied AX/IP captures replayed successfully on this source (24 and 21 assertions), as did the supplemental RF/FBB schedule and terminal sysop probes (34 and 56 checks). |
| Earlier forwarding baseline | `af2f6d6` passed 406 PHP lints, 129 off-air scripts, both supplied AX/IP capture replays, 34 RF/FBB schedule checks and 56 terminal sysop checks. The main suite started at `504a39e` with the sign-on fix in the working tree. Targeted JNOS and B2 tests and both capture replays were rerun on the final code. |
| Tagged release | The [0.6.0 tag](https://github.com/cmolnar65/cm_fido/tree/0.6.0) resolves to `991a3fafece6ed457ba4006d4d356d939ed423ed`. The preserved `anything-goes-bbs-0.6.0.zip` has SHA-256 `8b6448e428291ef7ef6635cf28f9bc95117759acee2a53f271585fca90fd62a3`. [Plugin Check](Plugin_Check.md) documents the separate tagged package audit. |
| Development install candidate | `anything-goes-bbs-5fa45871338f.zip` was built from the clean tested code checkpoint and passed ZIP integrity. Its package ID is `43c1c810e2bd9f99844c4adcc281a95417ea691b966b38342579c739786f3150` and ZIP SHA-256 is `f3d5e0ce9ba559023b2c2f893cf77a09d19a32de4b8d2e84e97d4429bf9f162f`. Production installation and live Signal Fleet testing are pending. |

The plugin header, `CM_FIDO_VERSION` and WordPress `Stable tag` read `0.6.1` for this release. Verify the exact installed Git revision, installed file digest and running worker startup record before attributing production observations to a build. GitHub still showed the 0.6.0 Release as a draft with no assets at this handoff. Chris owns publication. The 0.6.0 code is already live on his site and has received development updates separately.

| Area | Current implementation | Installed-station acceptance |
| --- | --- | --- |
| Shared mail and administration | Eight WordPress sections, unified Inbox and Sent, guided terminal workflows, scoped permissions, address book, drafts and login notices | [Phases 7–13](#phases-713-follow-up-and-local-acceptance) and [14–17](#phases-1417-local-acceptance) |
| Help and forwarding diagnostics | Searchable help, per-partner AX/IP and FBB history, NET/ROM evidence, BID trace, RF history and spool alerts | [Phases 18–23](#phases-1823-local-acceptance) |
| Radio routing and operations | KISS NET/ROM with a cap on learned NODES entries, database and worker diagnostics, retention previews and off-air benchmarks | [Phases 24–30](#phases-2430-local-acceptance) |
| Radio link tools | Eligible-route airtime estimates, AX.25 YAPP downloads and scoped sysop link tracing | [Radio link tools](#radio-link-tools-local-acceptance) |
| F1OYP directory | Seeds the latest stored valid issue, reviews subsequent updates in one diff, and shares the same published source with `BBSLIST` | [World BBS Directory](#world-bbs-directory-local-acceptance) |
| Port 1 forwarding | JNOS reverse completion, supervised receiver readiness, B2 reservation reuse and duplicate-turn continuation, and direct AX.25 receiver-busy polling | [Installed-station forwarding checkpoint](#installed-station-forwarding-checkpoint) |
| Queue maintenance | Bulk FBB recovery and spool actions, configurable schedules, and opt-in outbound retry at worker startup | [Bulk recovery and scheduled queue maintenance](#bulk-recovery-and-scheduled-queue-maintenance) |

At the last feature checkpoint, `41e472d5ee74`, 402 PHP files passed lint, all 128 scripts in `scripts/check-plugin.sh` passed, the RF/FBB schedule probe passed 34 checks and the terminal sysop probe passed 56. The verified development package used that source revision. The browser directory test covered the seven column headers, one row per station, sparse and alternate access entries, and scrolling at mobile widths. These results apply to that checkpoint.

For a new build, run `bash scripts/check-plugin.sh` with disposable WordPress and MariaDB. Run the separate RF/FBB and terminal sysop probes when repeating the supplemental forwarding checks. Build from a clean checkout. The package regression installs fresh and upgrades a separate site from tag 0.5.8. Compare the installed and running builds before doing the acceptance checks below. Keep off-air benchmarks on disposable hardware or private loopback. C++ and live Winlink work remain on hold.

## Signal Fleet

**Implemented, pending local testing.** Signal Fleet is an original 5×5 hidden-fleet game with three auto-placed ships, solo play and two- to four-caller matches. The WordPress game and `GAME` in Telnet, SSH, browser terminal, AX/IP, AX.25, BPQTermTCP and VARA HF share the JS8 match store and player accounts. Each player gets two shots per match per UTC day. Shots resolve together when all active players finish or the UTC day ends. The game uses direct two-way JS8Call or JS8Modem. APRS and offline mail are outside the agreed scope.

On the installed candidate, open Signal Fleet from the BBS home or enter `GAME` at the Node prompt. Enable directed JS8 game requests in Door Settings. The port must allow automatic query replies under its existing response-ownership controls. Opt in with `GAME RF ON` from the approved linked account. Use `KO4YAW MSG GAME FLEET NEW SOLO S30A17`, then use the returned game number and round in `KO4YAW MSG GAME FLEET FIRE 42 R20261230 B4`. The example round and game number must match the actual reply. Confirm `1 LEFT` on RF and in the same WordPress match, then repeat the shot to verify it consumes no further turn. The extension format is `MSG GAME <game> ...` and the reply is `MSG GAME-RESULT <game> ...`. Use another game name for a future addition. [Caller guide](../Terminal-User-Guide.md#signal-fleet)

## Health FTN network and AreaFix

`4b63e32` isolates arbitrary configured FTN zones. `6085f73` attaches a manual nodelist per numeric zone. `cf7cf34` resolves bare poll addresses through the zone, uses the zone's local AKA, and verifies the exact peer. `ab3b7ca` applies zone defaults in outbound netmail and route entry with the zone's sender AKA. `f77cb29` applies the same resolution to remote-node credentials and preserves passwords when saving the same peer. Explicit domains remain explicit. Existing FidoNet areas still derive their zone from their configured uplink when no zone was explicitly entered. Verified auto-add uses the sender's network and uplink for a new area. `2ce3ac1` added expandable echomail area rows, per-area saves, and Downloadable and Sysop Only controls and bulk actions. Chris verified those changes on installation.

Production Health settings observed in the conversation were local AKA `999:300/3@health`, upstream `999:300/2@health`, endpoint `shsbbs.net:24554`, and stored nodelist edition `2026-051-17511` with 32 entries. The earlier poll attempted `999:300/2@fidonet` while the peer advertised `999:300/2@health`. After the explicit Health address was recognized and the session password saved, Health polls authenticated with CRAM-MD5. The exact running BinkP build was not captured alongside those journal excerpts. Installed verification of the `f77cb29` form change remains open.

| AreaFix request | Sent UTC on December 30, 2026 | Packet |
| --- | --- | --- |
| 27 | 02:35:07 | `cm-fido-20261230-023507-390ac425.pkt` |
| 28 | 02:48:50 | `cm-fido-20261230-024849-af0265c8.pkt` |
| 29 | 02:52:18 | `cm-fido-20261230-025218-2cf7dbfa.pkt` |

All three sent records show sender `999:300/3@health`, FTN MSGID sender `999:300/3` and destination `999:300/2@health`. Both polls carrying requests 28 and 29 authenticated, acknowledged one outgoing netmail apiece and received zero packets. The local inbox check found no AreaFix reply. BinkP acceptance confirms transport delivery, while remote packet import, AreaFix authorization and reply routing still need evidence. Chris emailed the upstream sysop and wondered whether Health has yet listed `999:300/3`. An approved private link can work before nodelist publication. The upstream's AreaFix configuration is the outstanding question. Wait for Chris's next direction or the upstream response before resuming. Keep session, packet and AreaFix credentials out of the handoff. Automatic isolated-zone nodelist updates remain in the TODO, with a TIC feed as an option.

## Installed-station forwarding checkpoint

| Verified live evidence | Remaining acceptance |
| --- | --- |
| December 29 PID `3949977` and its invocation matched the startup record for `865478c43885-dirty`. The installed digest and startup ID both matched the clean `865478c` package ID `aa0b440c1d7298db3612b7904fe0206ac8b186245539a78056ed9024681ffa7f`. | Recheck the running worker and installed files before attributing future observations. A `-dirty` label can still accompany identical package contents. |
| **KC2NJV-8.** On that PID, scheduled empty B2/FC reverse turns completed after `FQ` at 20:52:50, 21:02:59, 21:12:58, 21:23:07 and 21:33:06 UTC. The earlier personal BID `21305_KC2NJV` committed at 03:16 UTC under `b1c4368`. | Observe live payload forwarding and durable receipt, Receiver Not Ready recovery, and a matching fragmented, padded or duplicate-only B2 exchange. The committed personal BID is to be left alone. |
| **N2NOV-7.** On PID `3949977`, the empty JNOS B1/FA NET/ROM reverse turn completed at 21:26:13 UTC. The December 28 scheduled turn completed at 22:45:53 UTC through nine duplicates. `CMSSNRLVJVVH` and `CMY45S1MB041` were remote duplicates. | Verify a real payload turn and overlapping sign-ons if they recur. Preserve the two resolved outbound BIDs. |
| **KE0GB-7 and K0WL-7.** Both completed empty B1/FA turns and both intermittently timed out waiting for a mailbox prompt after the AX.25 `BBS` acknowledgment. Successful manual wire traces finished at 22:21:20 and 22:21:21 UTC. | Keep the intermittent timeout open and compare a local failing capture with those successes. **N2MH-7** still needs successful link establishment after an unanswered AX.25 attempt. |
| **N5CTS-11.** Chris disabled MAP and forwarding. Port 1 at 01:07:13 UTC December 30 showed it absent and the preceding 30 minutes had zero poll/link events. Prior outbound UDP SABM retries received no response, and a separate raw IPv4 protocol 93 probe observed no AX.25 link response in 10 seconds. **KO4YAW-15** is an optional LinBPQ test system being taken offline. | N5CTS-11 is closed unless Chris re-enables it. KO4YAW-15 can be brought back for a future authorized BPQ investigation. |

`ffbce45`, `13fd962` and `865478c` recover abandoned inbound offers for peer resend, allow eligible outbound retries on scheduled polls, isolate unmatched recovery evidence without blocking future communication, and disregard only blank padding during reverse handoff. The old KC2NJV-8 and N2NOV-7 recovery actions were authorized and completed for BIDs `32695_LU9DCE`, `32696_LU9DCE` and `15998_GB7CIP`. Do not repeat the production recovery operation from earlier instructions. Verify fail-and-resend with matching live traffic when available. The dedicated 24-hour soak item was closed by Chris in favor of daily log review. He later requested an overnight observation period on the repaired worker. No pass for that observation was reported. [Open checks](TODO.md)

### JNOS NET/ROM forwarding on develop

N2NOV-7 is the station's primary forwarding partner. Run the off-air JNOS connection regression before pushing any change that could affect its connections or forwarding. This includes AX/IP, AX.25, NET/ROM, SID or B1/FA handling, forwarding schedules and routing, worker handoff and shutdown, queue pressure, spool persistence and recovery. Run `scripts/check-plugin.sh` with `CM_FIDO_TEST_WP_ROOT` set to disposable WordPress/MariaDB. It includes `test_script/axip_fbb_live_regression.php`, `test_script/ax25_fbb_wire_regression.php` and the existing FBB regressions. Record the tested revision and results. Use in-memory links or an isolated JNOS peer for this check. Real-station tests require separate authorization.

The live-path fixture exercises the N2NOV-7 JNOS SID over NET/ROM, separate acknowledgment of the local SID before `FF`, early and late `FQ` while a reply is pending, and circuit closure after the reply drains. It also verifies immediate reporting of dispatch failure and a recovery refusal after the child exits. The historical readiness fixture records receiver failure diagnostics. The subsequent continuity fixes separate unmatched recovery evidence from the new turn so it does not prevent unrelated polling or receipt. Preserve recovery evidence and compare the behavior against the active worker revision.

The early-`FQ` regression reproduced the premature close on tag `0.6.0` and passed at `5c7c8a9642e5`. At that fix commit, 402 PHP files passed lint, all 128 regression scripts passed, and the separate RF/FBB and terminal sysop probes passed 34 and 56 checks respectively. These were off-air checks with disposable WordPress/MariaDB and simulated links.

The [installed-station checkpoint](#installed-station-forwarding-checkpoint) records a completed scheduled poll through a duplicate turn. To evaluate a newer installed build, check that a normal poll completes an empty turn or commits a message when JNOS offers one, and that the circuit closes after the reply. If a receiver failure occurs, verify that it reports the diagnostic promptly. Verify any separately authorized new outbound transfer by its BID and delivery event.

Chris used the preview and token-confirmed [WP-CLI retirement](../AXIP-Persistence-and-Isolation.md#retire-an-interrupted-receiver-from-wp-cli) for the December 27 N2NOV-7 hold with frame prefix `20261227030527-`. The archive preserves the unknown send outcome, original recovery rows, frame bytes and checkpoint. That operation preserved the two outbound holds. The later normal forward poll resolved both BIDs as remote duplicates. The [reverse-only NET/ROM poll command](../AXIP-Persistence-and-Isolation.md#request-a-reverse-only-netrom-poll-from-wp-cli) is available for an authorized manual receive turn.

At `44ac555711ec`, the off-air JNOS fixture retired an interrupted receiver and completed a fresh reverse poll while preserving the archived receiver data, an inbound BID reservation, and held personal mail and bulletin attempts. A separate WP-CLI smoke test passed. The full suite linted 403 PHP files and passed 128 regression scripts. The two supplemental probes passed 34 RF/FBB and 56 terminal sysop checks.

After the retirement, the December 28 N2NOV-7 journal showed a duplicate BID refusal followed by a NET/ROM acknowledgment and a reverse receive timeout. Our receiver sent `FS -` and waited. The JNOS sender also waits for a post-block line, even when it has no payload to send. The forwarder now queues `FF` with the `FS` response when a JNOS B1 reverse poll over NET/ROM declines or defers every offer in a block. A block that accepts payload still waits for durable storage before its normal `FF`. [JNOS 2.0q sender source](https://github.com/Rhizomatica/jnos2/blob/57090bb065a43768df5d1d11911544f8f064e701/2.0q/fbbfwd.c#L1149-L1209)

The off-air regression receives a B1 bulletin, rejects its repeat offer, then handles a block containing a duplicate and a deferred BID. The modeled JNOS peer waits for the post-block `FF` before continuing and closes with `FQ`. The fixture checks the stored BID, the existing reservation, both fixture outbound holds and the BPQ duplicate response.

The duplicate-only case reproduced the stall on `cf60756184d0`. With the changes in `6447b7f2492e`, PHP lint passed for 403 files and all 128 regression scripts passed, including fresh installation and upgrade from 0.5.8. The RF/FBB and terminal sysop probes passed 34 and 56 checks respectively. These runs used disposable WordPress/MariaDB and simulated links.

### AX/IP receiver readiness and overlapping sign-ons

On December 28–29 UTC, KC2NJV-8 offered `21305_KC2NJV` four times. The parent asked for the reverse turn before the receiver checked its retained claim and checkpoint. The AX/IP parent now waits for the supervised receiver's readiness report before sending `FF` or the MBL request. Readiness requires the peer lock and the recovery check. The child defers its first durable checkpoint until it receives a frame. A failed readiness check leaves earlier recovery evidence intact. If a peer already sent the next offer in the same frame as its `FS` reply, the parent stages that input for the supervised owner and omits the redundant `FF`.

The N2NOV capture includes direct AX.25 sign-ons overlapping a mailbox or NET/ROM conversation. The worker retires a complete standalone SID and prompt in that case, with a journal event for the original frame ID. It preserves mixed frames that could contain mail. A competing connection to a BBS application alias receives AX.25 `DM` on its own address pair, leaving the current conversation owned. The captured KC2NJV `Already Connected` line ends the busy turn. Closing its application child releases an offer still in the original pre-payload state and preserves attempts that entered payload or recorded a receipt.

Replay both December 28–29 AX/IP archives off-air before deployment. Include the combined `FS -` and `FC` frames, both JNOS sign-ons, the BPQ busy line, and the later binary NET/ROM information frame. The binary frame needs its circuit and preceding exchange for recovery and remains protected when no circuit owns it. Check that the JNOS SID/ACK order, early quit, duplicate-only response and existing BID holds are preserved. On a current build, verify that held records remain isolated while unrelated polls and receipt continue. Look for `reverse_completed` and `packet_fbb_overlapping_signon_ignored` if the matching live cases recur.

The AX/IP fixes in `78fd775` passed both archive replays on the disposable site, including exact combined refusal and proposal bytes through the outbound worker. PHP lint passed for 405 files, all 128 regressions passed, and the supplemental RF/FBB and terminal sysop probes passed 34 and 56 checks. The older KC2NJV-8 standalone claim was retired and archived at 02:04:59 UTC on December 29. Unmatched binary data remains protected without its owning circuit.

### Interrupted B2 reverse reception

At 02:15 UTC on December 29, KC2NJV-8 declined the outbound bulletin and started its B2 turn in the same AX.25 frame. Our parser accepted `21305_KC2NJV`. The excerpt for that exchange ends without a body or receiver completion. Chris retired the receiver claim and preserved the offer frame and receiving BID. The subsequent 03:16 UTC commit on `b1c4368` is recorded above.

The supervised receiver now uses the route's reverse timeout. It records when the local link queue accepts the proposal reply. If the receive turn ends before any body arrives, a fresh reverse receiver can archive the previous single B2 proposal under the peer lock. It keeps the original frame and BID reservation. Only a reoffer from the same peer with matching BID and sizes can use that reservation, and only after checking for existing storage. The subsequent continuity fixes keep unresolved evidence reviewable while allowing another turn and eligible reoffers. A direct AX.25 `FQ` completes only after the receiver records its finished turn.

Run `test_script/axip_b2_receive_retry_regression.php` off-air before pushing receive-path changes. It uses the captured combined `FS -` and B2 offer, then an independently generated body of the advertised sizes. It covers the operator archive, a second interruption without manual clearing, reservation reuse, altered sizes, partial body protection, storage, duplicate refusal and `FQ` completion. Include the JNOS NET/ROM live-path case and both original capture replays. On a separately authorized installed build, verify those milestones for a newly offered message when one is available.

### Duplicate-only BPQ B2 reverse blocks

On December 29 at 03:16 UTC, `b1c4368` reused and committed `21305_KC2NJV` as personal mail. KC2NJV-8 then offered four duplicate B2 bulletins. The receiver queued their `FS` rejection and reported `receiver_idle_timeout` at 03:19:01 UTC. The journal records local queue admission. LinBPQ 6.0.26.1 processes the rejection in its `FS` handler and waits for `FF` before offering another block or sending `FQ`. The AX/IP worker now queues `FS` and `FF` together for a duplicate-only BPQ B2 block during a direct Port 1 reverse turn. [LinBPQ 6.0.26.1 forwarding source](https://github.com/g8bpq/linbpq/blob/4b7a47b62b4411e59a8c1ade62b2017c4e7cc93c/FBBRoutines.c#L283-L474)

The off-air B2 fixture reproduces `receiver_idle_timeout` at `b1c4368` with the four reported duplicate BIDs. The corrected exchange emits `FS ----` and `FF` in one AX.25 write, receives the modeled peer's `FQ`, and completes. The fixture compares the committed personal BID and all four duplicate records before and after the turn. It also verifies a defer-only reply, a mixed reply with a payload to receive, and partial-body protection. Run the JNOS NET/ROM regression for this change. After a separately authorized install, verify that a scheduled KC2NJV-8 poll which refuses a duplicate-only B2 block continues to the next offer or logs `reverse_fq_received` followed by `reverse_completed`.

### Direct AX/IP BBS sign-on

The December 29 03:36 UTC KC2NJV-8 poll on `504a39e` timed out in `waiting_prompt` with `bbs_sent: true` and `remote_sid_received: false`. The same failure appeared in earlier polls at 02:07 and 02:47 UTC. The old journal records local queue admission for `BBS`. The supplied excerpts and spool archives lack the supervisory frames for the timed-out sign-ons, so they cannot identify the exact frame sequence at the station.

The off-air handoff fixture reproduced that timeout when `RNR(F)` acknowledged `BBS` and the readiness update was lost. The old link timer stopped when the last information frame was acknowledged. Direct AX/IP now polls with `RR(P)` at the configured FRACK interval while Receiver Not Ready is active, even when its transmit window is empty. A ready response resumes the exchange. Unanswered polls close that link at the configured retry limit. The fixture completes B2 sign-on and the reverse turn with one `BBS` command. This uses the existing Port 1 AX.25 recovery exchange. [LinBPQ 6.0.26.1 supervisory frame handling](https://github.com/g8bpq/linbpq/blob/4b7a47b62b4411e59a8c1ade62b2017c4e7cc93c/L2Code.c#L2515-L2522)

The sign-on fix passed the off-air suite with 406 PHP files linted and all 129 regression scripts passing, including the JNOS NET/ROM, B2 retry and duplicate-block fixtures. Both original AX/IP capture replays passed. The RF/FBB and terminal sysop probes passed 34 and 56 checks respectively.

After installation, observe a scheduled KC2NJV-8 poll. `packet_fbb_outbound_bbs_link_sent` records the link write and `packet_fbb_outbound_bbs_link_acknowledged` records its AX.25 acknowledgment, including whether the link was busy. If it was busy, look for `ax25_remote_ready`, then `packet_fbb_outbound_mailbox_ready` and `packet_fbb_reverse_completed`. `ax25_remote_busy_timeout` identifies an unanswered link readiness poll. Run the JNOS NET/ROM and B2 regressions before pushing changes to this path. The station's committed `21305_KC2NJV` requires no recovery operation.

### Bulk recovery and scheduled queue maintenance

The **FBB Recovery** preview covers all open records in the current filter across all pages. A standalone receiver claim can be archived without a send intent. Check that the preview shows available frame evidence and identifies any frames absent from the spool. After confirmation, verify that retired claims cannot replay and that stored mail and resolved outbound BIDs are preserved. The **AX/IP inbound spool** supports permanent deletion of eligible archived files through the existing digest and ownership checks.

Both pages have [scheduled queue maintenance](../AXIP-Persistence-and-Isolation.md#schedule-queue-maintenance). Verify the schedules are off on a fresh installation. On a disposable station, set a short interval and an appropriate age, then verify the next and last UTC runs, changing or disabling the schedule, and the result for a busy peer. On an isolated spool, test all three scheduled actions and verify that the reprocessing job waits for exclusive offline ownership. Do not run destructive acceptance checks against production spool files. Include the JNOS NET/ROM reverse-poll regression whenever recovery behavior changes.

Bulk recovery landed in `9e042a9` and `12e4088`, and configurable scheduling landed in `8f29318`. The schedule was reported disabled on the production station during the `21305_KC2NJV` investigation. The off-air regressions cover all three scheduled spool actions, cancellation before pending deletion, a 51-claim all-pages retirement, an empty receiving BID retry through the cron callback and the JNOS NET/ROM exchange.

The opt-in [outbound retry on worker restart](../AXIP-Persistence-and-Isolation.md#release-interrupted-outbound-attempts-at-startup) landed in `2bdea90`. Its default is off. Verify it on a disposable station with an interrupted outbound attempt and a known receipt. The first may be offered again using its original BID and the second must reconcile as delivered. Check that resolved BIDs and inbound recovery records are preserved. Changing the production option requires Chris's decision.

### 0.6.0 Plugin Check remediation

The original `9c79a0b106d1` development package had 127 errors and 143 warnings. The remediation package `anything-goes-bbs-82124c352102.zip` returned zero findings in the 31 default static checks, five runtime checks and four focused package checks with Plugin Check 2.2.0, WordPress 6.8.12, PHP 8.4.27 and WP-CLI 3.0.1. The work adds output escaping, input validation and translator comments, with individual exceptions for prepared live queries, transaction and lock ownership, and native file and stream semantics. See [the Plugin Check runbook](Plugin_Check.md).

At `82124c352102`, 402 PHP files passed lint, all 128 regression scripts passed, including fresh install and upgrade from 0.5.8, and the off-air RF/FBB and terminal sysop probes passed 34 and 56 checks respectively. The follow-up `3eccd24d43c0` removes a PHP 8.1-only property modifier from the saved-mail workspace. On PHP 8.0.30 and WordPress 6.2, all 246 packaged PHP files passed syntax checks and the unified mailbox fixture passed 70 checks. The installed package at that revision also passed administrator JSON download, multipart upload, nonce-bound preview and selective restore of populated netmail routes. A second export matched the original route list and confirmed that an unselected station setting was preserved.

The release documentation follows the verified development checkpoint `0624d5c8a7ab`. That checkpoint passed all 128 regression scripts and 90 off-air probe checks, all three Plugin Check runs and the browser backup round trip on PHP 8.0.30 and WordPress 6.2. The release retains the same runtime source.

The verified release package from `991a3fa` passed the same three Plugin Check runs, packaged fresh install and upgrade, and the PHP 8.0.30 / WordPress 6.2 backup round trip. Plugin Check results are scoped to the named packages. The post-tag AX/IP development fixes have separate off-air regression results above.

## World BBS Directory local acceptance

On an upgraded disposable copy with received F1OYP issues already in the **BBS** area, open **Anything Goes BBS → Content & Services → World BBS Directory**. Confirm the published month and BID match the newest complete issue, even if older issues arrived later. Open **Packet Station → World BBS Directory** as an ordinary signed-in caller and look up a known station. The supplied December 2026 issue provides 1,613 distinct country-and-callsign entries. Its UK section refers readers elsewhere. On desktop and mobile, verify that the search stays above the table and that every BBS occupies one row under Callsign, Country, BBS route, Hostname or IP, Port, Software and City. Compare populated and blank cells with the source issue. For a BBS with alternate access, check that matching numbered values refer to the same entry. On narrow screens, scroll within the table to reach all columns. As the same regular caller, start sessions in Web Terminal, SSH and ANSI Telnet. From both the Node and Packet BBS prompts, run `BBSLIST` for help, `BBSLIST <callsign>` for the same station, and a country search such as `BBSLIST United States`. Follow the printed command for page two and compare the published BID with the web directory.

Receive a later issue on the test station and let your normal WordPress cron run. Confirm that one pending diff appears and that callers still see the published issue. Compare at least one addition, change and removal against the bulletin. Select **Decline** and verify that the published BID and search results stay the same. For a different issue, select **Approve All** once. Check the published BID and search results, then compare Packet forwarding settings, AX/IP maps, NET/ROM routing configuration and White Pages with your baseline. A late duplicate or an older issue should not reopen the review.

The scanner reads accepted Packet bulletins from WordPress storage. It runs on WordPress cron and when the sysop opens the review screen. Use an off-air feed or a disposable copy of received data for these checks. See the [sysop guide](../Web-Sysop-Guide.md#world-bbs-directory).

## Radio link tools local acceptance

- **Forwarding.** Set the intended port's link bit rate and preview a known queued message on its forwarding card. On a controlled AX/IP, KISS or VARA link, compare the encoded size and link or modem progress with the final mailbox confirmation. Refuse or interrupt a test transfer and check that it does not gain a confirmation.
- **YAPP.** Enable one test port and confirm an approved caller can browse and download a published file over an interactive AX.25 connection. Check byte and airtime refusals, final receipts, resume, Listen Only, and normal FBB ownership. Compare a real YAPP or YAPP-C client's completed file with the original.
- **Trace.** Sign in as a sysop and follow a test peer with `MON TRACE port peer`. Exercise connect, repeated packets and disconnect. Arm payload capture for that peer, verify that only the explicit payload view shows its bounded prefix, then verify expiry and normal `MON` behavior.

## Phases 24–30 local acceptance

Verify the installed and running build before testing. KISS NET/ROM is opt-in per channel. Each directed NODES update includes the home station in its header and at most 25 eligible learned routes by default. Choose zero for a home-station-only announcement. The configured cap applies to advertisements. The channel keeps its learned routes for local routing. See [KISS NET/ROM setup](../INSTALL.md#optional-netrom-over-kiss).

| Phase | Check after installing locally |
| --- | --- |
| 24 | Use a controlled KISS peer. Inspect captured NODES frames with 0, a lower cap and 25 learned routes, including enough eligible routes to exceed the limit. Check quality order, same-channel routing, outbound `CONNECT`, route expiry, Listen only and unchanged AX/IP operation. Verify the configured peer accepts directed NODES updates. |
| 25 | In **Database diagnostics**, time every read with a temporary low threshold. Compare mail and queue operations with local database timings. Restore representative settings, then compare worker timing with diagnostics enabled and disabled. |
| 26 | Compare Worker Status memory, CPU, task and socket readings with the local host. Enable sampling, run a controlled workload through several samples, let it drain, then restart a worker and check that the restarted invocation starts a new trend. |
| 27 | Use a disposable copy with old eligible mail, live deliveries, unresolved recovery records and restorable trash. Preview counts and ages, run the database batch, and compare results. Compare the worker file preview with local logs and staging files. |
| 28 | Open ordinary WordPress pages and then each enabled optional feature on first use. Exercise cron, a worker restart and the relevant admin actions. Check that inactive features stay deferred and active routes remain available. |
| 29 | Repeat caller and sysop workflows in your installed web browser, Web Terminal, SSH and ANSI Telnet. Verify help, keyboard navigation, permissions, retention preview and a real scripted BBS connection. |
| 30 | Run the [off-air benchmark](../Off-Air-Benchmarks.md) twice with the same fixture, host, build and storage path. Compare latency and throughput, and confirm the private spool drains. Keep modem and radio hardware out of this benchmark. |

## Phases 18–23 local acceptance

After installing on a disposable station, verify the WordPress and worker build revisions before testing. AX/IP partner and NET/ROM history use the retained Port 1 log. RF worker history keeps the current metadata journal and one rotated copy per worker. The Dashboard samples queue trends through WordPress cron and uses the existing opt-in administrator digest. See [WordPress administration](../WordPress-Administration.md).

| Phase | Check after installing locally |
| --- | --- |
| 18 | Compare **Help → Service and mail access** and `HELP access` in Web Terminal, SSH and ANSI Telnet as a caller and sysop. Disable a service and revoke one mail grant. Check the explanations and verify that the caller sees only their own access. |
| 19 | Open **Reports & Logs → Forwarding activity** and filter a real AX/IP partner. Compare a successful session, outage, retry and recovery with the worker log. Check that forwarded messages correspond to confirmed forwarding records. |
| 20 | Use two configured NODES peers. Interrupt one while the other stays active. Compare Packet Routes with the retained route and NODES history. Check delayed or incomplete sequences, route changes and independent next-send times. |
| 21 | Offer one test BID through two partners and another unique BID as a control. In **Bulletin trace**, verify original ingress, duplicate proposal counts per peer, a single stored bulletin and proper forwarding for the unique control. Include B2 if a partner supports it. |
| 22 | Use **RF transmission history** for configured KISS or BPQtoAGW, JS8Call or JS8Modem, VARA and APRS ports. Compare queue, socket and modem observations with actual transport logs. Repeat with an interrupted request and verify that RF confirmation remains uncertain when evidence is missing. Check APRS acknowledgment and JS8 first-hop evidence separately. |
| 23 | In a disposable setup hold inbound and outbound test items over three samples, age a spool file and leave a test recovery record unresolved. Check growth, age, repeated failure and stalled recovery in Dashboard alerts. Follow the existing maintenance links and clear the test blockage. Verify the findings clear and the retained mail remains available. Test the optional digest if enabled locally. |

## Phases 14–17 local acceptance

Personal Mail and the interactive terminal share the address book and drafts for linked callers. Drafts retain reply and forward references and recheck delivery permissions. Caller Settings shares display notices and optional radio notice opt-outs across clients. The first-login tour covers display, navigation, personal mail and services available under the account’s grants. See [Personal Mail](../Unified-Mail.md) and the [Terminal User Guide](../Terminal-User-Guide.md).

| Phase | Check after installing locally |
| --- | --- |
| 14 | Add a Packet `CALL@BBS`, Internet email address and a destination for another enabled service. Select contacts in Compose, Reply and Forward from the browser and terminal. Compare the mode, destination and configured port before sending. |
| 15 | Save an unfinished message, reply and forward. Resume across web Personal Mail, Web Terminal, SSH and ANSI Telnet. Verify the original message, delivery fields and body survive. Confirm a second caller cannot read the draft. Revoke a test account’s send grant and confirm submission is refused. |
| 16 | Generate unread and pending items in enabled modes. Confirm the web and terminal notice selections persist across sessions and leave ordinary mailbox totals intact. On a test station with Packet Mail For and APRS configured, verify caller opt-outs suppress only the selected source mode and that sysop limits still apply. |
| 17 | Sign in as a new normal caller and follow the display, navigation, mail and station services topics. Finish or skip and confirm the invitation stays dismissed across clients. Replay it on request. Check that Expert and BBS-flagged accounts get their usual prompt, and that a real scripted forwarding partner exchanges its usual greeting and proposals. |

## Phases 7–13 follow-up and local acceptance

Use this checkpoint for the agreed roadmap scope. The initial checkpoints below are historical. The follow-up adds filtered delivery records and native queue actions, routing and forwarding consistency checks, a wider station configuration backup, and exact personal mailbox counts. It also adds a configurable recent delivery failure window and a minimum interval across all alert email attempts. See [WordPress administration](../WordPress-Administration.md) and [Personal Mail](../Unified-Mail.md).

| Phase | Check after installing locally |
| --- | --- |
| 7 | Open **Dashboard → Station health**. Compare the result and diagnostic links with running workers, AX/IP partners, and connected or disconnected modems. |
| 8 | Opt in on a test station. Confirm email for actual worker, modem, and delivery problems, then verify that messages respect the configured minimum interval and stop when the conditions clear. |
| 9 | Filter by transport and state. Use disposable records to confirm FTN retry, JS8 cancellation, file cancellation, and the native FBB recovery links. |
| 10 | Try a conflicting listener or an incomplete forwarding route on a disposable station. Confirm the finding and its settings link. |
| 11 | Download the support ZIP in the installed browser, open it, and review the file list and sanitization. |
| 12 | Download a backup on a disposable station, change a harmless setting, preview that backup, and restore only the selected section. Compare the result, retained credentials, and restore history. |
| 13 | Compare Inbox and pending counts for the same account on BBS home, web Personal Mail, Web Terminal, SSH, and ANSI Telnet. Read a message in one client and refresh another. Check Expert and scripted BBS prompts. |

## Historical development checkpoints

The sections below record earlier builds, station observations and handoff prompts. Follow the current status and acceptance sections above when resuming work.

### Phases 7–13 development checkpoint

Chris authorized phases 7–13 after the phases 4–6 checkpoint. Each phase was focused-tested, committed and pushed to `develop` before the next phase:

| Commit | Phase | Result |
| --- | --- | --- |
| `8a3f637` | 7 | Dashboard station health summarizes workers, enabled radio ports, AX/IP heartbeat and delivery queues, with diagnostic links and explicit unknown states. |
| `b29b701` | 8 | Opt-in hourly operational email digests have configurable queue/failure thresholds and repeat suppression. They depend on WordPress cron. |
| `cc945fb` | 9 | A read-only, filterable queue view groups Packet RF/AX/IP, FBB recovery, FTN, echomail, APRS, enabled Internet/Winlink and JS8 relay states. Native transport screens retain recovery actions. |
| `e0f688f` | 10 | Saved-setting consistency checks identify missing dependencies, listener conflicts and incomplete endpoints with links to configuration. |
| `c4f4d80` | 11 | An administrator-only ZIP contains allowlisted support summaries and excludes credentials, endpoints, logs and message bodies. |
| `7126e86` | 12 | Configuration JSON export, comparison preview, selective restore and bounded audit preserve credentials and unrelated fields. Only documented safe sections are restorable; a normal database backup is still needed for full recovery. |
| `44053f6` | 13 | Shared permission-aware unread and pending indicators appear in web and terminal Personal Mail. Mailboxes over 500 recent records display a lower bound. |

At `44053f6`, `scripts/check-plugin.sh` passed: 375 PHP files linted, 119 scripts passed, zero failed or skipped. The separate RF/FBB schedule probe passed 34 checks and the terminal sysop probe passed 56 checks. A clean development ZIP `anything-goes-bbs-44053f6f5274.zip` built, passed ZIP integrity verification, and reported revision `44053f6f5274`. These checks used disposable WordPress or simulated interfaces. Live service alerts, real modems, production clients, RF delivery and the browser download/upload/restore workflow remain unverified. The restore merge itself was exercised on disposable WordPress. Plugin Check, production deployment, the 24-hour soak, C++ work, a release tag and a main merge were not run. At that checkpoint, the plugin version was still 0.5.8.

## Phases 4–6 and caller terminal checkpoint

The original offline environment's 19 staged files were unavailable. Development resumed from the verified `9ed25a2` push after preserving newer history. The missing work was implemented in small commits on `develop`:

| Commit | Change |
| --- | --- |
| `aa2ea5c` | Phase 4 release packaging refuses dirty trees; release inputs come from the exact commit. Phase 5 packaged README links point to that commit's source documentation. |
| `f85bfb2` | Phase 6 tests a packaged fresh installation and an upgrade from tag `0.5.8` in isolated disposable WordPress sites. |
| `78052a6` | Live received frame counters for JS8Call, JS8Modem and JS8Net, including connected zero and unavailable status. |
| `2c7b516` | Visible Back navigation and ESC/Left Arrow handling in Web Terminal, SSH and ANSI Telnet menus. |
| `56b9b48` | Per-caller terminal theme saved across sessions, with default, classic, amber and green choices. |
| `000f031` | Mailbox regression initializes its disposable site as administrator before installing the fixture schema. |

At `000f031`, `scripts/check-plugin.sh` passed: 364 PHP files linted, 114 scripts passed, zero failed or skipped. The separate `rf_fbb_schedule_probe.php` passed 34 checks and `fido_terminal_sysop.php` passed 56 checks. A clean development package `anything-goes-bbs-000f031a5803.zip` built successfully, passed ZIP integrity verification and reported revision `000f031a5803`. These are disposable or simulated results, not live radio, production terminal, installation or overnight acceptance. Plugin Check, production deployment, the 24-hour soak, C++ work, a release tag and a main merge were not part of that checkpoint. Development paused before Phase 7 until Chris authorized the next group.

| Change | Where to look | Verification |
| --- | --- | --- |
| `f88d11d` shared mail | [Personal Mail](../Unified-Mail.md) | Check cross-mode permissions, actor restoration, read-only review and RF access. |
| `3a5ff74` administration | [Task map](../WordPress-Administration.md) | Test task search and both Packet Mail states. |
| `07c0f1d` terminal | [Shared menu](../Terminal-User-Guide.md#main-menu) | Check custom tree precedence, guided drafts, direct commands and staff roles. |
| `bff841f` BBS records | [Sysop settings](../Web-Sysop-Guide.md#shared-terminal-navigation) | Linked callers use the current packet record. Unlinked BPQ callers use the imported flags. Verify prompt-only login with Expert off. |

Recorded results from the BBS flag change were 356 PHP files linted, 107 scripts passed with zero failures or skips, 64 terminal assertions within that suite and 34 separate RF probe checks. These were disposable or simulated tests. See [open items](TODO.md) and the [acceptance worksheet](Anything_Goes_BBS_0.5.3_Test_Checklist.docx). Preserve the dated observations below as evidence of their respective builds.

Repository: [cmolnar65/cm_fido](https://github.com/cmolnar65/cm_fido)  
Development branch: [develop](https://github.com/cmolnar65/cm_fido/tree/develop)  
Historical pre-release source checkpoint `d4411d7373af`. The release tree for that checkpoint is tag `0.5.8`.

Plugin version at that checkpoint: `0.5.8`.
Handoff: `docs/development/Anything_Goes_BBS_Development_Handoff_058.md`

The following operational observations and test results describe their recorded checkpoints.

## Post-release terminal checkpoint on develop

- Shared Web Terminal, SSH and ANSI Telnet navigation uses `CM_FIDO_Terminal_Guide::tree()` with the existing validated menu model. The terminal session dispatches native commands and keeps guide form state per caller. Either Expert or BBS on the packet record selects prompt-only interactive login. See the [caller guide](../Terminal-User-Guide.md#main-menu) and [sysop configuration](../Web-Sysop-Guide.md#shared-terminal-navigation).
- Keep the node command `BBS` available without navigating any menu. RF and BPQ have no guided landing tree. The supervised AX/IP FBB receiver must emit just its protocol greeting for `BBS`. VARA inbound uses packet login and the existing terminal path. No change to authentication, forwarding ownership, the radio protocol or recovery journals.
- Run `scripts/check-plugin.sh` against disposable WordPress, plus `php test_script/rf_fbb_schedule_probe.php` for simulated VARA and physical-port scheduling. The new terminal fixture uses temporary tables, simulated authenticated Telnet state and the real session dispatcher. Do not infer live RF, production client or overnight results from these fixtures.

## Development checkpoint — December 27, 2026

### Release 0.5.8

- Each AX/IP partner has its own NODES timer and route expiry diagnostics (`f438fe6`). Connected partners appear first in Packet Routes and enabled partners first in administration. Saved order is preserved (`0e7e80f`).
- BBS AUTO and @ALLCALL participation default on. Check local rules before enabling a transmitter. Each port has a configurable per-requester cooldown of 30 minutes by default (`6370248`). JS8Modem `3c2616f` supplies assembly diagnostics. A partial QUERY CALL does not authorize a reply.
- See [Plugin Check](Plugin_Check.md) for on-demand validation and line-specific exceptions. Preserve nonblocking pipes, native spool locks and atomic publication. The mailbox regression uses temporary tables to verify user isolation and immediate read and deletion flags.
- The pre-release test run passed PHP lint on 347 files and all 103 scripts. Keep the sysop's on-air checks and 24-hour observation open. A source tag does not indicate installation.

### AX/IP forwarding and recovery

- The receiver greeting failure at `14aa67b` was a missing WordPress `ARRAY_A` constant in the fixture. The shared stub in `test_script/fixtures/fbb_wp_stub.php` defines it. The greeting and failed-checkpoint cases pass. A failed checkpoint leaves the staged frame unacknowledged.
- Supervised PHP receivers now handle direct, outbound, reverse and NET/ROM sessions (`cfa7599`). Keep AX.25 links and transmission in the parent. Sender, pickup and login work are isolated. Preserve per-peer backpressure and durable ownership across restarts.
- Under Anything Goes BBS, use **Packet Bulletin Quarantine** for AX/IP spool preview, audited archive and restore, and **FBB Recovery** for unresolved transfers. Missing or changed files require review. Never infer delivery from a link acknowledgment. Only abandoned pre-payload offers with matching ownership and data can automatically return to routing after five minutes.
- **Packet Report** now shows forwarding windows, next eligible polls, persistent link recycling, redistribution, protocol negotiation and partner history. Preserve sysop-agreed schedules. Keep partner JSON private. See [FBB activity and recovery](../../documents/axip-fbb-activity.md) for direct greetings, delivery evidence and the CLI report.

### NET/ROM NODES

The operator removed a local pacing rollback on December 26 MST. The restarted worker logged `batch_queue_lookup`, `queued_retry_backoff` and `independent_nodes_pacing` all true. The preceding six-hour N2NOV-7 report showed 229 successful local fragments, zero failed sends and three complete small sequences. No large sequence completed. The longest gap between starts was 1 h 15 min 47 s. Shared queue resets can interrupt a sequence. The cause of the remote temporary link remains unconfirmed.

At `1b3741c`, **Packet Routes → Outbound NODES** shows per-peer progress, destinations, send and completion times, completions, interruptions, failures and the next opportunity. Independent pacing preserves an in-progress table across route changes. The 15-minute refresh target runs from completion. Peers share a ten-second send interval. See [pacing and diagnostics](../AXIP-Rollback.md).

### Other workers

- KISS gained supervised FBB transfers, spool recovery safeguards and live radio settings (`6eb6481`). Physical RF NET/ROM remains open.
- JS8 gained preflight recovery, relay preservation, clearer TX holds, external VOX checks and bounded heartbeat retries. At `5dfcd04` radio controls, RIG STATUS and Worker Status consume cached rig health on **any JS8Modem port**. Port 7 is the KO4YAW example. See the [JS8Modem handoff](https://github.com/cmolnar65/JS8Modem/blob/develop/docs/HANDOFF.md).
- Convers implementation and bridge coverage are recorded in the [TODO](TODO.md). Worker Status includes Convers build reporting and flags missing or outdated restart helpers. Check installed helper versions separately from plugin versions.

## AX/IP C++ packaging scaffold

At the verified head, `native/axip/README.md` and `scripts/build-axip-deb.sh` are committed. The PHP plugin builder remains separate and is intended to exclude `native/axip/`. The Debian script fast-forwards `develop`, requires an explicit Debian `PACKAGE_VERSION`, compares it against installed and local `dist/` package versions, and builds/packages through CMake and CPack. It currently stops because `native/axip/CMakeLists.txt` and the C++ service do not exist. This is packaging scaffolding, not a working native service. Do not run the script as part of this handoff task.

The README gives the example form `0.1.0+git<UTC-build-time>.g<commit-id>` and requires the actual build time and commit ID. Keep Debian versions monotonic across development and release builds. The full C++ worker, CMake project, native tests, service behavior and PHP-to-native migration are not implemented by this scaffold.

## Next verification

1. Verify the installed candidate and relevant running workers before testing Signal Fleet. Use the [Signal Fleet checks](#signal-fleet) and [Word checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx) for cross-mode acceptance. Live JS8 verification is pending.
2. Resume the [Health AreaFix investigation](#health-ftn-network-and-areafix) when Chris supplies the upstream response or asks to continue. Verify the remote-node save fix on the installed build.
3. Follow the unresolved [forwarding and maintenance checks](TODO.md) when authorized. Continue the JNOS NET/ROM and B2 off-air regression gate before forwarding-affecting pushes. Keep existing production recovery records, committed mail and the resolved duplicate BIDs intact.

## Testing and production boundary

Use the [latest verification checkpoint](#current-source-and-verification) for current off-air results. Set `CM_FIDO_TEST_WP_ROOT` to disposable WordPress/MariaDB when running `bash scripts/check-plugin.sh`. Include the JNOS NET/ROM and B2 cases for changes that can affect AX/IP forwarding. Record the revision, commands and results.

Never point database regressions at production. The production checkout is `/home/cmolnar/code/cm_fido` and the worker is `cm-fido-axip.service`. No deployment, restart, transmission or soak is part of this documentation update.

## Working rules

Use the configured checkout and normal Git push to `develop` when authorized. Verify the remote head before work and after publishing, preserve concurrent work, and never force-push. Stay within authorized scope, preserve supervised PHP forwarding and parent-owned AX.25 transport, and ask before adding a non-PHP runtime dependency to the installed plugin. Package builds, version bumps, merges, tags, releases, deployments, restarts, external posts and transmissions require explicit direction. Chris performs production and on-air testing. Preserve Bowling Solitaire’s cards, wrappers and saved state. Keep Winlink polling and CMS connections on hold.

For each code change, update relevant help and documentation and add meaningful regressions. Update the handoff, test checklist and TODO only when explicitly requested. Run targeted tests, give exact commands and results, and do not infer behavior that the evidence does not establish.

# Prompt 1 — Continue Anything Goes BBS development

Continue development on `develop` in `cmolnar65/cm_fido`. First inspect the current branch head and this handoff at `docs/development/Anything_Goes_BBS_Development_Handoff_058.md`. The 0.6.0 release supports PHP 8.0 and WordPress 6.2 as minimum versions.

Read the development checkpoint and next verification sections first. The child greeting fixture and supervised forwarding integration are complete. Start from the latest evidence for the requested task. Keep the production observations separate from offline regressions and the source revision.

Repository and process rules:

- Use the configured checkout and normal Git push to `develop` when authorized. Verify the remote head before and after publishing, preserve concurrent work, and never force-push.
- Keep the installed plugin in PHP. Ask before introducing a non-PHP runtime dependency. The user has discussed C++ architecture and authorized the directory/package scaffold, but has not authorized replacing the PHP production worker with a completed native runtime.
- Do not deploy, restart, transmit, post, build packages, bump versions, merge, tag or release without explicit authorization. No live or remote testing.
- Run targeted tests and report exact commands/results. Distinguish native fixture checks, real database tests, installed builds and live behavior. The user performs production tests.
- Update relevant help/docs and regressions for code changes. Update the handoff, checklist and TODO only when explicitly requested.
- Do not enable Winlink polling or connect to CMS. Leave Bowling Solitaire’s cards, wrappers and saved state alone. Avoid unrelated research and work.

Repository: https://github.com/cmolnar65/cm_fido  
Branch: https://github.com/cmolnar65/cm_fido/tree/develop  
AX/IP worker details: `documents/axip.md`  
FBB IPC/recovery protocol: `docs/FBB-IPC-Protocol.md`  
Testing checklist: `docs/development/Anything_Goes_BBS_0.5.3_Test_Checklist.docx`  
TODO: `docs/development/TODO.md`

## Winlink mailbox polling — December 24, 2026

The sysop reports Winlink polling is disabled pending resolution; the scope of the disabled switch was not supplied. Do not re-enable, poll, connect to CMS, change production settings, or send messages without authorization. Previously reported mailbox settings were cms.winlink.org TCP 8772 with TLS off and polling enabled at that earlier checkpoint; they are not proof of current settings. Account passwords and challenge material must never be recorded. Anything Goes BBS uses the native PHP B2F poller and identifies itself as \[ANYGO-\<plugin-version\>-B2FHM\$\].

Production manual poll reached an unexpected server notice before accepting any proposals. The opt-in sanitized diagnostic reported type=server_notice, notice=other, marker=asterisks, indicators=unknown_term\|not_term\|server_term\|version_term, tokens=unknown\|client\|not\|allowed\|cms. Only allowlisted words are shown and intervening text was discarded: a client identification rejection is strongly indicated, but the exact notice, account authentication outcome, and server policy are not established. No message retrieval or delivery was verified by this poll. Diagnostics were committed through develop af20c291aec300b067c5c3a3f284c2ac2cd84b12; exact installed/running revisions were not verified.

Winlink’s developer page reported new production client CMS access requests on hold while onboarding requirements are developed. Ask Winlink privately about registering ANYGO, SID format, required B2F compatibility and an authorized development/test process. The sysop is uncomfortable posting the draft to the public support forum; no message has been sent or public contact authorized. Pat is a separate open-source Linux client, not authorization to impersonate its identity or add a dependency. The sysop performs production testing; no additional diagnostics, dependencies, deployments or live connections are authorized by this status.

## Current JS8 changes after 0.5.5

The companion JS8Modem `develop` handoff at `6ca267c` records modem code `3c2616f`, which adds `assembly_detail` diagnostics for `@ALLCALL` and directed `YES`, plus replay fixtures for `QUERY CALL`, `QUERY MSGS` and `YES`. Field checks for complete assembly, single reply ownership, requester cooldown, disabled AUTO behavior and physical radio operation remain open. Verify the installed modem and BBS revisions independently. [JS8Modem development handoff](https://github.com/cmolnar65/JS8Modem/blob/6ca267c0c9b11adbf896ef00e6545d95c9309189/docs/HANDOFF.md)

- Use docs/development/TODO.md for development status. Items 1–6, 7A–7C, 10–12, 26–29 and scoped items 30–46 are implemented. The open checklist adds JS8 tests \#75–85, QWK \#86–88, caller files \#89–92, FidoNet file echoes \#93–98, scheduled packet forwarding \#99–101, APRS \#102–103, Internet mail \#104–105 and terminal customization/doors \#106–109, forwarding reliability and duplicate BID correction acceptance \#110, JS8Net receive/port conversion \#111 and JS8Modem production/on-air \#112; door security acceptance is included in \#109. Older checkpoints below describe earlier builds. The 38397d3a historical installation had all seven active workers automatically restarted. The later 25472220 installation is sysop-confirmed; AX/IP journal verifies actual inbound and outbound delivery, new diagnostics and cooldown, but current exact running identifiers and other worker restart/on-air acceptance remain unverified. All 16 original requested offline PHP regressions passed across their checkpoints; five more targeted runs at 143e2536 and four at ea768dc passed, with 14 changed-file syntax checks on ea768dc. See the later sections for transmission feedback, TRACK and the new forwarding, APRS, Internet mail and terminal customization/door scope. The previously deferred expanded scope was authorized; items 31, 32, 35, 36, 38, 40, 41 and 42 have expanded implementations described below; acceptance remains in the checklist. The sysop reports 25472220 installed; 30ef7fd9 passed on the development laptop but is not confirmed installed; db49553a BID correction wire regression passed at 2787689; production remains unverified. JS8Modem Port 7 production connection, decoded observations, Console receive display and local TX evidence are recorded in the final checkpoint. Do not infer exact running worker hashes or full acceptance from installation.

- Port 7 • Conservative is the default. For overlapping replies with AUTO on, select BBS managed after confirming only KO4YAW is in the native auto-reply allowlist and native HB timer and HB ACK are off. JS8Call managed suppresses those BBS replies even with AUTO off. RIG STATUS cannot verify the list. The BBS never toggles AUTO.

- Port saves • Confirmation persists independently of the mode. Reconfirm after identity or endpoint changes. Valid settings save together. The reopened card identifies rejected fields. Invalid limits and lists keep saved values or defaults. Unsafe dependent switches turn off. Both BBS blocklists can be empty. An empty native auto-reply allowlist permits native replies.

- Console • DEBUG defaults off and SHOWHB defaults on per user. CLEAR and RESET clear only the display. HB SNR replies, including mail offers, never start or extend directed receive protection.

- Routing and relaying • Outbound routing and inbound service are independent opt-ins. SEND prefers direct reciprocal evidence, then fewer hops and fresher links. Inbound assessment requires confirmed BBS ownership and native relay off. Forwarding, reverse ACKs and delayed deposits have separate controls. One blocked station per line covers routed destinations and hops.

- Cross-callsign • Once enabled, approved signed-in users with verified callsigns can originate supported traffic from terminal and web unless blocked by WordPress ID or callsign. The worker rechecks authorization. Default limit is five attempts per user per hour. No prior grant lists were distributed.

- Group mail and microblog • GROUPMAIL controls local subscriptions separately from modem membership. Group sender and recipient rules and redistribution author permissions still apply. BLOG REPOST and automatic redistribution share limits and duplicate protection.

- Thin RF • JS8Call retains full RF services. JS8Net shares passive backend contract and histories; \#8 remains paused. \#7D/#7E BBS Phase 7 implemented using standalone JS8Modem API v1 and existing PHP worker; verified processing, TX/control scheduling and independent TX speed with full supported RX mask. Follow-up observation labels and shared Console receive display are production verified; see limits and remaining acceptance \#112 below.

- Offline evidence • 7acda5ec passed 21 focused simulated save checks and four PHP syntax checks. Verify the installed revision and worker reload before live tests. Start with \#76–77 for the reported port issues, then \#75 for AUTO ownership. Record field results separately.

## 0.5.1 development carried forward

- JS8 MSG and MSG TO: storage, guest RF pickup and transfer on verification, and shared Packet Personal Mail for verified callers. Stable pickup IDs, duplicate suppression, optional post-save ACKs, JS8-origin-only defaults for existing and new verified users, ALL and OFF opt-ins, and LONG MESSAGE web fallback are in place. RF retrieval leaves the message unread.

- JS8 map pins can open Send Query for eligible callers. The map reports why queries are unavailable. JS8 CONSOLE \[port\] provides full-screen ANSI and plain-text use. JS8 HEARD \<callsign\> reads the latest completed HEARING report, including replies addressed to another station. The console accepts HEARD, WHOHEARD, and ROUTE without a JS8 prefix.

- Browser help is public under the configured BBS slug. The deployed slug is anythinggoes. The manual is at /anythinggoes/help/ and JS8 help is at /anythinggoes/help/js8/. The plugin default cm-fido remains a compatibility route. The BBS home links to Help and the map links to the JS8 topic.

- The shared PSK Reporter cache is opt-in, uses WordPress Cron, PHP SimpleXML, and outbound HTTPS, and has a six-minute default and hard minimum between attempts. Who Heard Us, read-only route lookup, and the orange map layer share the cache. Failures back off and preserve the last good data. Locally heard RF pins are blue and our local pin is purple. Orange pins start off and require a recent report with a valid receiver grid.

The map defaults to UTC and has a browser-local time toggle. The terminal cache reader was fixed to read current settings and results across processes. Node and Console help, the browser manual, and user and sysop guides clarify that verified callers set their own RF pickup preference from the Node, while sysops control port-wide availability.

- The systemd update watcher can restart running PHP workers after a successful WordPress upgrade or same-version ZIP replacement. It needs one-time host setup and a fresh WordPress request after replacement. A build lacking the hook needs one manual restart during rollout. See the companion checklist \#9 for the remaining watcher checks. The December 22 replacement journal confirms one successful restart batch for all seven active workers, with stopped workers unaffected and ISP timer still running. The version-changing upgrade (as distinct from a development replacement) and failed-install checks remain pending in \#9.

- The JS8Call companion patch and explicit-transmit workaround were reverted in 6f27f1f. Retain stock AppImage support. Do not make patch-and-rebuild the normal sysop workflow. With native AUTO on and KO4YAW as the only allowlisted station, a BBS-initiated HEARING? query transmitted unattended and got a complete remote reply. For unattended mailbox replies with AUTO on, use confirmed BBS managed mode and checklist \#75.

## Historical 0.5.2 development checkpoint

The 0.5.2 version is a return point on develop only, not a release. The historical checkpoint is 01690a9322784396458e0ef7509a22c0ea8e15c5. No main merge, tag or release was requested.

- Optional ANSI artwork for all 19 registered menus and optional Telnet login; preserve native text menus and RF behavior. Sysops can configure custom screens and restore the defaults. All screens use the BBS name from General Settings (Anything Goes BBS on this site) and personalize the greeting with first name, approved callsign, username or Guest as appropriate. The default ANSI artwork commit is 6790cbe5f3a4cc9d1a60a1f4600a48863ebb596d.

- DISPLAY TEXT selects native ASCII. DISPLAY ANSI is a friendly alias for CP437; modern UTF-8-capable clients use Unicode artwork, while classic ANSI-BBS Telnet with BINARY can receive CP437. DISPLAY UTF8 selects UTF-8. Mode changes redraw the appropriate menu; two-digit entries require Enter. EXPERT suppresses automatic menu output but allows explicit MENU, HELP and L; the saved caller preference overrides the profile default, and X toggles Packet BBS expert mode for the session. Corrective commit 2bf83ad57ab9b5c580c67b70c7176c062e474f17.

- Plugin Check corrections at 5529afec0b8d75b639968e23a61c31eb682983bb include prepared JS8 queries, validation and translator comments, with narrowly documented exceptions for required local locked systemd marker writes and cross-process database access. Terminal help and manuals were updated for the menu and display work.

- Use the companion checklist for open verification only. Do not restore completed tests.

## JS8 multiband development — December 19, 2026

December 19, 2026: multiband JS8 reception and Who Heard Us filtering implemented on develop at 550a5560c75ff23759c0aa4593e52df2b4830a7d. No deployment, worker restart, tuning or RF transmission was performed.

- All phases 1–7 are implemented in code: band identification, separate callsign/port/band station snapshots, colored and grouped RF pins, common band filters for orange PSK Reporter and local HEARING, current-band-only filtering, per-band activity and reachability, and advisory map transmit warnings. RIG.GET_FREQ polls every 15 seconds, uses correlated RIG.FREQ, and never tunes. No new runtime dependency or schema change. The per-port snapshots remain bounded; legacy unknown frequency is not guessed. Existing shared cache, six-minute minimum, and one-hour PSK observation window unchanged.

- Terminal Node: JS8 WHOHEARD \[band\], JS8 HEARD XX9XXX \[band\], JS8 ROUTE XX9XXX \[band\]. In the console omit JS8. WHOHEARD defaults to all bands and applies the band to both data sources. HEARD defaults to latest; ROUTE considers same-channel relay candidates. Read-only commands never queue or transmit. For implementation and test details see docs/reference/js8.md and tests \#31–38.

## JS8 Maidenhead station distance (December 19, 2026)

Implemented on develop at fbc7d175abebdf9a5b2225da475e3098b073cad5. Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received; Distance appears between Port and Local SNR when both reported station and configured BBS Maidenhead grids are valid. Both local RF and orange PSK Reporter popups show approximate great-circle miles and kilometers. Missing or invalid grids omit distance rather than estimating a location. No schema, RF behavior or terminal commands changed. See \#38.

## Optional RF activity archive — December 19, 2026

Implemented phases 1–8 on develop at 01690a9322784396458e0ef7509a22c0ea8e15c5. Implemented in version 0.5.2, retained in 0.5.5. General private archive supports JS8Call TCP and limited receive-only JS8Net API observations; AX.25/IP and Telnet are excluded. Per-port master switch off by default; independent RX, TX, events, overheard and content controls. 365-day default, 0 indefinite. Existing map/MON history unchanged. Existing worker writes private UTC daily JSONL to /var/lib/cm-fido-js8/radio-archive (configurable outside web root); checksums detect corruption, not tampering. The admin-only Radio Activity Log filters, pages, exports CSV and prints; UTC, WordPress local, and IST reporting. TX requested, failed/skipped and observed modem activity remain distinct. No claim of complete RF capture or legal compliance. JS8Net only exposes frame observations to this integration. See docs/reference/radio-activity-log.md and \#39–46. See the companion checklist for production results.

## 0.5.3 development checkpoint — December 20, 2026

- Version bump: 4e852d181260cd9d23d0640dfedd8f8bf18d3df9. Schema and HB visibility: 4d7c248c8841515ddc28066e734b79f259c1c41f. Independent-distribution cleanup: 1586348d40986bc6b032163a09c8e418bde605f9. Approved new-installation defaults and release documentation: 8b23a07843d620ab40a005ff580c8f879864175b. Production upgrade reported December 20; all workers running and matching installed build.

- Database: schema installers verify actual required tables, columns and indexes before recording versions, perform one-time legacy verification, and retry incomplete installations. Includes nodelist and packet-user installers, not only new activation. Test with WP_DEBUG, failed schema creation/repair and upgrades.

- JS8: MON/Console now shows outbound heartbeat requests, matching API responses, possible modem TX stages and unconfirmed RF outcome. Manual and recurring heartbeats keep existing preflight, transmit permissions, Listen only, native HB/HBACK and cooldown behavior. API acceptance and PTT are not remote RF decode. Separate busy/PTT and recent-TX cooldown skip logs and BBS-owned deferred HB retry are implemented: five-second retry, up to 300 seconds, retaining the due time through temporary busy/cooldown/preflight failure or disconnect; 30-second cooldown after BBS transmit submission. First scheduled HB is due after one interval; manual off-cycle HB preserves the schedule unless already due. No catch-up bursts or automatic second send after an attempted submission; pending state is in memory and resets on worker restart. Port disable, endpoint change, Listen only or invalid configuration cancels pending requests.

- Authentication: migrate existing WP/BPQ chat actors to stable plugin-specific IDs using the non-autoloaded cm_fido_chat_identities_v1 option, preserving profile, presence, recent message and distinct WP/BPQ identities; never store the raw WP salt. Complete a normal WordPress load with original salts before rotating. Previously orphaned profiles cannot be matched without original salts. Retain option in database backup. Existing BPQ password, ISP Mail and Winlink encryption still derives keys from WordPress; independent key provisioning is a separate design decision, not current release work.

- Request security: reviewed admin-post/AJAX nonce and ownership/capability checks; mail-rule renderer explicitly requires manage_options, chat requires POST, direct PHP library guards permit intended CLI use while rejecting direct HTTP outside WordPress. Context-specific browser validation for rule comments, bulletin text/BID, NTS, Winlink, scalar fields and script-path checks. Preserve valid literal message text, raw RF bytes, SQL parameterization and door JSON argument checks.

- Assets: enqueue scoped packet route/node refresh, MAP row controls, radio port settings CSS, radio archive print CSS and Mark All Read dialog; no broad dashboard restyling. Worker bootstrap discovery supports nonstandard plugin depth, explicit WP_ROOT/--wp-path and invalid explicit root failure; setup checks PHP 8+, ISP checks PHPMailer dependency. Native systemd workers remain independent.

- Private data: retain /var/lib and operator-configured private directories, file upload provenance, moderation, random object keys, permission checks and native streaming. Harden upload temporary path handling and collision rejection. Radio archive reads/writes/retention reject unsafe paths under resolved web/document/content roots, traversal, symlinks/nonregular daily files. Sysop must verify other web aliases and trusted shared-group permissions.

- External services: readme describes actual endpoints, data sent, timing and controls, including BACKBONE.NA and PSK Reporter. Fresh installations opt in to Report to Packet Nodes, Report to BPQ Chat Map, Nodelist schedule (daily when enabled, weekly selectable) and BACKBONE.NA weekly schedule. Existing explicit and implicit defaults preserved by per-site cm_fido_external_service_defaults_v1 before schema setup; retain it on backup/restore/reactivation. Existing BACKBONE.NA weekly schedule stays enabled until disabled. New checkbox and Save BACKBONE.NA schedule under Echomail Areas → AreaFix requests; Refresh BACKBONE.NA now remains available. Both manual catalog downloads/caches remain independent of schedules. Stale callbacks must not fetch when disabled. Map flags match worker settings after normal restart. Other service/RF defaults unchanged.

- Independent distribution is the chosen scope. Do not relocate private data to public uploads, change native CLI WordPress bootstrap or require wp_handle_upload merely for directory review. No formal third-party policy verification or WordPress.org submission work is required. If later requested, revisit external policy links, existing-installation consent and visitor map loading, CLI/PHPMailer, uploader and storage exceptions before any architectural change.

- Historical notes in docs/Independent-Distribution-Cleanup.md and docs/Release-Notes-0.5.3.md describe the earlier checkpoint. The published 0.5.5 release supersedes that draft. Release status alone does not establish the installed or running build.

- Migration fix at 09a4648: use the WordPress Options API, targeted option/notoptions cache invalidation and per-site request-local confirmed state to reconcile a persisted valid policy after an ambiguous write/readback. Genuine failed/invalid writes still fail closed; explicit and legacy options are preserved. No production cache flush or marker edit.

- The same cleanup revision corrected repeated Plugin Check findings: necessary prepared, fresh cross-process database queries carry narrow query-specific direct-query/no-cache annotations; context-specific input handling, direct PHP guards (including nested CLI entry), global prefixes and CLI paths were cleaned up. Avoid blanket suppressions and stale object-cache reads; reuse WP APIs where they fit. No new direct queries in radio-control work.

- JS8 sysop radio control implemented at e66b891: HB and HB STATUS, RIG STATUS, FREQ/BAND (per-port presets), OFFSET, SPEED, HALT, TUNE ON/OFF, RIG RESUME, FREE, FILTER, GROUPS and VERSION. Web JS8 port card and console are sysop-only, with nonce and worker-side authorization; private per-port radio-control-N.json and radio-hold-N.json in /var/lib/cm-fido-js8, shared trusted service group, directory 2770/file 0660, locked 20-second request mailbox. HALT overrides queued controls. TUNE uses default 20 seconds (5–30 per port), idle/no queued text/native AUTO/HB/HBACK off, timed TUNE OFF and reconnect/restart stop handling. HALT/TUNE and uncertain frequency/speed changes persist a BBS TX hold until idle RIG RESUME; it never enables native TX. Lost API link can prevent immediate physical stop; verify rig independently. Native JS8Net remains receive-only.

- Console UTC default, optional WordPress-site local time per port (ANSI/plain, reopen console); MON and stored UTC unchanged. JS8 map now labels fresh per-port current band and dial MHz and omits stale/mismatched frequency. No public control. BBS owns heartbeat scheduling and responses for the future thin RF interface; no native HB scheduling delegation. Existing MSG/directed TX uses TX.SEND_MESSAGE; HB uses STATION.SEND_HB. Upstream API source pin a455f086c3b80aadeb7c66a8e68fb2ae31d52a18 in JS8_Mainwindow/networkMessage.cpp; validate installed AppImage compatibility.

- Group outbound addressing at 0b9a83c: standard JS8 Console users with existing verified, station-matching transmit permissions may send @MYGROUP text, ordinary group queries (e.g. SNR?) and MSG through one TX.SEND_MESSAGE. Group names allow eight alphanumeric characters after @ with supported JS8 compound slash positions or predefined codes (e.g. @GROUP/1); @GROUPNAME is too long. @ALLCALL text is accepted; pinned JS8Call source processes normal subscribed-group MSG to the receiving station inbox, may send individual ACKs, and does not process SNR?/MSG addressed to @ALLCALL as a subscribed group. Group replies are monitor activity, not evidence of all-member delivery. Keep MAILBOX/GET correlation individual-only; no group relay or group HB/@HB, no Node/web map group transmit, separate opt-in group mail rules now govern inbound delivery. Existing user authorization and modem preflight/cooldown/hold remain.

- Passive group discovery at fe393dd: records valid RX.DIRECTED FROM and TO group metadata independent of station grid, ignores @HB/@ALLCALL, self and ambiguous RX.ACTIVITY. New group notice per retained group/port in MON/Console. HEARDGROUPS \[BAND\] and HEARDGROUP @GROUP \[BAND\] are read-only standard-user commands; default all, including unknown; console UTC/local setting applies. Map Heard Groups section shares band/current-band and browser time filters and refresh; row per group/band/port, unique observed senders (not membership), first/last times, latest frequency and local subscription status Yes/No/Unknown. Expand sender timestamps. Retention uses js8_history_hours (default 24; 1–168), max 1,024 sender/group/band rows per port, private groups-port-N.json in /var/lib/cm-fido-js8, endpoint-bound and restored on restart. JS8Call TCP including Listen only; no JS8Net discovery or discovered-group automatic subscribe/transmit.

- Sysop-only additive subscription in JS8 port card → Sysop radio controls → Heard groups on this port (Subscribe), and console GROUPS ADD @MYGROUP. Uses same nonce, private 20-second mailbox and worker reauthorization, fresh correlated idle preflight STATION.GET_CONFIG MY_GROUPS, preserves existing list, rejects missing/invalid list, unsupported groups and 16-group limit; already subscribed is no-op. STATION.SET_GROUPS correlated result checked as set, not order. Read-only modem config polling updates local subscriptions every 30 seconds; unknown if stale (\>90 seconds), disconnected or mismatched. Explicit subscription affects native reception/reply eligibility; BBS-owned HB and response rules unchanged. Existing GROUPS replace and CLEAR retained. No new direct database calls, schema or external dependency. Group inbox fan-out and thin RF backend remain separate future design work.

- Directed receive protection at 459a8b4: JS8Call TCP port default ON, 6 slots (1–12). Incoming directed headers and unambiguous continuation, plus outgoing queries/MSG reserve receive time; unrelated BBS TX is deferred, sole completed-peer response allowed. Mode-aware time, Normal 90 seconds at default. HB retry ceiling remains 5 minutes; caller queue can extend up to ten minutes. RIG STATUS, MON/Console expose guard; HALT/TUNE OFF available, TUNE ON blocked. Native/manual modem TX and already-submitted traffic are not controllable by this guard.

- Microblog milestone A at 541445d0: compatible complete ham-microblog POST reception into dedicated existing MICROBLOG area. Master under JS8 Bulletin Areas → Microblog Posts and per-port receive toggle both default OFF; group @BLOG configurable. No auto-subscribe; Listen only reception supported. Decode reference A–J timecode, reject incomplete/invalid/conflicting/self posts, deduplicate original author/time across ports/bands, preserve UTC and RF provenance (not authenticated). Existing bulletin readers, no Packet forwarding or new tables. See \#69.

- Microblog milestone B at 6fa3d1b5: verified approved local publishing via bulletin compose, Packet BBS and JS8 Console, 120 ASCII characters uppercase; local post saved even when RF cannot queue. BLOG, BLOG NEW, BLOG BY CALLSIGN, BLOG READ ID, BLOG POST MESSAGE, BLOG QUERY \[TARGET \[AUTHOR\]\], BLOG HELP. Separate opt-in port flags (all OFF): station announcements, directed POST? replies, group POST? replies and sharing received named-author posts. Compatible POST envelopes; original author/time retained. Group response delay 1–3 slots, per-port queue rate limit 120 seconds; modem preflight, response ownership, guard and permissions apply. Sysop BLOG STATUS/QUEUE/ANNOUNCE ID/HOLD/RESUME; hold does not recall submitted TX. Redistribution requires separate milestone C controls. No RF ACK. See \#70–72 and docs/reference/js8.md; printable docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx ships with release, handoff/checklist do not.

- Persistent JS8 message processing log (bc33c1c7): independent of optional Radio Activity Log switches. Private daily JSONL checksum envelopes store complete locally directed incoming/outgoing message content, trace IDs, parsing and delivery outcomes (guest/verified, duplicate, failure, BID/mail ID, ACK), queue/submission and possible TX/ACK observations. Incomplete messages retain metadata; unrelated overheard traffic is excluded. Default /var/lib/cm-fido-js8/message-log/port-7-js8-YYYY-MM-DD.jsonl, 0640, 30 UTC days; optional wp-config.php CM_FIDO_JS8_MESSAGE_LOG_DIR and CM_FIDO_JS8_MESSAGE_LOG_DAYS (1–365). Not retroactive. Write failure does not block mail or TX; inspect the worker journal. See \#73.

- Heartbeat mailbox offer (62a1141): BBS replies append MSG ID \<id\> for oldest eligible unread mail, respecting existing JS8-only/all/off, guest eligibility, recipient identity, enabled port mail, and effective BBS response ownership. No new setting, schema, separate RF submission or read/claim on offer. Plain heartbeat response otherwise. Persistent log records origin heartbeat-mail-offer, mail_id, destination, content and possible TX lifecycle events. Remote pickup uses KO4YAW QUERY MSG \<id\>. See \#74.

## Standing requirements for every feature or behavior change

Update all relevant terminal HELP and in-context help screens, browser help pages, user and sysop manuals, feature documentation, and install or upgrade notes. In the browser manual, KO4YAW is the only actual callsign and XX9XXX is the placeholder for every remote example. Label it as a placeholder. Update only help and documentation relevant to the change. Include applicable administrative field descriptions and command references. Do not create extra planning or research documents unless requested. Update the handoff, test checklist and TODO.md only when I explicitly request each one. Every requested handoff must include the companion cumulative testing checklist and identify remaining work and known blockers. Keep only open tests and unfinished subtests, retaining original IDs. Remove passed testing and do not restore old results. Distinguish offline validation from production and on-air results.

## Documentation entry points

docs/INSTALL.md  
docs/Upgrade-from-Fido-Packet.md  
docs/Terminal-User-Guide.md  
docs/Web-Sysop-Guide.md  
docs/Features-and-Functionality.md  
docs/deferred-roadmap.md  
docs/reference/js8.md  
docs/reference/radio-activity-log.md  
docs/Independent-Distribution-Cleanup.md  
docs/Release-Notes-0.5.3.md  
docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx

The current handoff is docs/development/Anything_Goes_BBS_Development_Handoff_058.md. The companion checklist remains docs/development/Anything_Goes_BBS_0.5.3_Test_Checklist.docx; it is a historical 0.5.3-named file and should be checked against current source before treating its test IDs or status as current. Read docs/development/TODO.md as the separate development backlog. These development documents are excluded from release packages.

# Prompt 2 — Station and read-only references

Anything Goes BBS station and reference handoff. Wait for the checklist in Prompt 3.

## Production and endpoints

- Shell host mail.cmolnar.com, account cmolnar. WordPress https://cmolnar.com/, root /var/www/cmolnar.com, database chribthd_wpcm.

- Deployed plugin /var/www/cmolnar.com/wp-content/plugins/anything-goes-bbs. Production source checkout /home/cmolnar/code/cm_fido. Laptop /home/cmoln/cmoln/code/cm_fido on ChrisHPLaptop; offline test checkout.

- Use the [December 28–29 station checkpoint](#installed-station-forwarding-checkpoint) for the latest AX/IP build evidence. The December 22 installation and restart are historical. Distinguish the source checkout, deployed files and running PHP processes. Before any authorized restart, verify effective ExecStart and drop-ins. Scope evidence to the current invocation or PID. User-facing time is America/Denver. Worker JSON is usually UTC.

- Cutover backups /var/backups/anything-goes-bbs-cutover.0K6v53/wordpress-before-cutover.sql and /var/backups/anything-goes-bbs-paths.w2m7lW. Preserve existing /etc/cm-fido\*, /var/lib/cm-fido\*, service names, and external storage.

- BBS home /anythinggoes/, browser help /anythinggoes/help/, JS8 map /anythinggoes/packet/js8map/, JS8 help /anythinggoes/help/js8/. Other paths beneath that slug include /packet/, /packet/personal/, /packet/chat/, /netmail/, /echomail/, and /aprs/. Old /cm-fido/ links and the old JS8 map query URL remain compatibility paths.

## Station and radio

- Anything Goes BBS, sysop Chris Molnar. Node YAWNOD:KO4YAW-7, BBS KO4YAW-1 in the previous station reference (latest menu test displays configured BBS call KO4YAW; verify the effective service callsign if needed), Chat YAWCHT:KO4YAW-4 (APPL 2), APRS-IS KO4YAW-11. FidoNet 1:104/125, locator DM79oq75. KO4YAW-2 is a stale Chat callsign.

- JS8 is Port 7. PHP worker worker/cm-fido-js8-worker.php through cm-fido-js8.service on mail. Snapshots live under /var/lib/cm-fido-js8. Station callsign KO4YAW and TCP API cmolnar.duckdns.org:2442. The old 2242 value was UDP.

- RF host AppImage /home/cmolnar/Downloads/JS8Call-a4233d36-x86_64.AppImage. HF device Radio_HF, USB topology 05:00.4-1.3. Card numbers can move.

- Current RF setup is stock JS8Call AUTO on, with only KO4YAW in the native auto-reply allowlist. Native automatic HB and HB ACK were turned off. Use default EOT ♢. The BBS sent WD4KAV HEARING? unattended and received a full reply. Verify effective settings before each live test. The allowlist matters because AUTO alone does not govern every native mailbox response.

- KISS Port 3 VHF/APRS wire channel 2. Port 4 HF Net 105 wire channel 0, 900/1100 tones. Port 5 HF packet wire channel 4, 1900/2100 tones. HF packet was shut down and removed from Direwolf while bringing up JS8 on the shared radio. Recheck before testing.

- VARA HF Port 6 must remain Listen only. cm-fido-vara.service on mail, radio-side vara-hf.service on ko4yaw under Wine. Sockets 8300/8301 and MON BUSY were observed. No completed RF session or shared-transmitter coordination test.

## Packet peers and services

- KO4YAW-15 is my Ubuntu LinBPQ test node at MAP hostname cmolnar.duckdns.org. Resolve again before filtering. Raw IPv4 Personal Mail worked both directions with NET/ROM mailbox mode off. Keep BBS in its connect script.

- N2NOV-7 uses raw IPv4 protocol 93 at 44.68.41.1. Card N2NOV, remote BBS N2NOV-1, HA N2NOV.#RICH.NY.USA.NOAM, NET/ROM mailbox and B1 enabled, B2 disabled, recorded reverse interval 1200 seconds. Reports JNOS-2.0r-rc2. The 0.5.0 cutover had a completed reverse poll with FQ but no inbound commit in that excerpt.

- KC2NJV-8 is the mail peer, card KC2NJV, HA kc2njv.#nass.ny.usa.noam. KC2NJV-11 is a distinct Chat peer. KC2NJV-11 and KO4YAW-14 reached bpq_chat_link_ready. KE0GB-7 completes direct AX.25 reverse polls. WW2HCA-7 can reach AX.25/NET/ROM and then fail with incompatible_fbb_sid. Transport fallback does not fix an SID mismatch.

- cm-fido-axip.service uses UDP 10093 and raw protocol 93. Log /var/lib/cm-fido-packet/axip.jsonl, spool /var/lib/cm-fido-packet/ax25-inbound, link status /var/lib/cm-fido-packet/ax25-link-status.json. Drop-ins 20-fido-database-order.conf and override.conf. Its authorized self-restart uses exit 75.

- cm-fido-binkp.service uses TCP 24554. Session log /var/lib/cm-fido/handshakes.jsonl and staging /var/lib/cm-fido/inbound. Distinguish completed files, skips, and toss results.

- cm-fido-telnet.service serves Port 2 (TCP 8010) and backs the SSH terminal via its Unix socket. Restarting Port 2 updates both paths. The SSH daemon needs no restart for terminal command changes. Other units include KISS, VARA, NNTP, APRS-IS, mail, and ISP timer/oneshot.

- 0.5.0 generates ANYGO and accepts CMFIDO and ANYGO in the AX/IP diagnostic parser. The conclusive cutover polls shown still advertised CMFIDO. Verify the active revision or a fresh ANYGO SID before claiming on-air validation.

- Static IPGATEWAY uses the opt-in PHP FFI TUN adapter. 44Net allocation 44.61.0.70/32 for the FIDO host. Live return-path testing remains open. Preserve standalone Port 1 AX/IP.

## Read-only references

- JS8Call-improved https://github.com/JS8Call-improved/JS8Call-improved at a4233d362ff511c02c3d27441e95f315cfe3e977 for the AppImage. Relevant files JS8_Mainwindow/networkMessage.cpp, processCommandActivity.cpp, processBufferedActivity.cpp, buildQueryMenu.cpp, JS8_Main/Varicode.cpp, JS8_UI/mainwindow.cpp, and JS8_Logbook/ADIF.cpp. API and MessageServer documentation separately pinned at a455f086c3b80aadeb7c66a8e68fb2ae31d52a18. Verify the installed build. Stock TX.SEND_MESSAGE uses normal priority and may wait for Enter with native AUTO off.

- JS8Core https://github.com/JS8Call-improved/JS8Core pin f609849cbd3ae27e2e9b1223a6668e458556baa6. JS8Net https://github.com/JS8Call-improved/JS8Net pin 5019ceb2e51b75ac655f47dc7d1edac6c6329ff4. Both remain read-only references. Separate JS8Modem project (historical repository initialization/license checkpoint; current BBS API pin below): https://github.com/cmolnar65/JS8Modem; main and develop at 61e81fb149101907fdf38ab2825cd06baa25bac1 after license correction. Dire Wolf architecture reference: https://github.com/wb2osz/direwolf. Weather https://github.com/f4iey/JS8Call-WX_Station. Microblog https://github.com/KD9YQK/ham-microblog. See docs/reference/js8.md.

- PSK Reporter developer page https://pskreporter.info/pskdev. Saved summary PSK_Reporter_Developer_Reference.md in my Library. The authorized research covered that one public page. Verify live JS8 retrieval separately when directed. A receiver report is evidence it heard the configured sender and does not establish the return path or relay permission.

- LinBPQ https://github.com/g8bpq/linbpq master last verified at 228047d76f410e13a564fb00787516f69b96ff44. Verify before relying on it. For IPGATEWAY start with IPCode.c. Prior scratch /workspace/scratch/dacf8cac2676/linbpq-reference and old config /workspace/scratch/653675204f66/upload/bpq32.cfg.

- FlexNet overlay https://github.com/onionuser79/linbpq-flexnet main last reviewed at 39b58eae1664e092e13c9811bd8d4d9e2882e9c8. Design reference only. Preserve distinctions among IPv4 inside AX.25, outer AX/IP transport, NET/ROM, and native FlexNet transit.

- JNOS 2.0k archive /workspace/scratch/631c898e7406/upload/jnos2.0k.tar.gz, previous extraction /workspace/scratch/dacf8cac2676/jnos-2.0k-reference/jnos/src/rsync/. If needed and absent, ask me to reattach it. Use newer 2.0r-rc2 source for N2NOV when available.

- Wildcat notes in docs/Wildcat-3x-Gap-Analysis.md. WC30USER.TXT from WC30USER.ZIP is the preliminary November 4, 1991 v3.01 caller guide. Wildcat 4 Sysop Guide is the March 31, 1995 printing. Sources http://annex.retroarchive.org/cdrom/smsw-modmad-1/WILDCAT/index.html and https://archive.org/download/wildcat-4/Wildcat-4.pdf.

- Preserve historical scratch copies /workspace/scratch/1fcc5965d306/cm-fido-bid-fix, /workspace/scratch/dacf8cac2676, and /workspace/scratch/8138172692a1. Verify source revisions before use. Never push to a reference repository.

# Prompt 3 — Test checklist and next steps

Carry the cumulative Word testing checklist into future handoffs. It preserves historical results and lists remaining checks. Record Pass, Fail, or Blocked for each item, with dates, UTC log timestamps, build revision, worker invocation and pickup IDs where relevant. Mark results as offline, production or on-air. A local TX request, TX.START/TX.END and a remote decode are separate observations. Use controlled stations and unique test bodies. Replace XX9XXX with the remote or test recipient callsign.

The historical `0.6.0` tag, draft release and `develop` verification are recorded at the top of this handoff. Confirm the deployed revision and each running worker separately when troubleshooting. Keep production observations separate from offline results.

## Outstanding tests — pending, partial, blocked or deferred

Open IDs from the companion checklist are \#2–5, \#8–9, \#20–23, \#26–27, \#31–45, \#48–49 and \#69–109. Preserve the original numbering and only the remaining steps. Use the companion checklist for the full procedures for \#75–109. The older summaries below provide context.

## 73. Persistent JS8 message processing log

PENDING live acceptance — With optional RF activity logging disabled, send a complete directed MSG and MSG TO: to KO4YAW from a controlled station; correlate assembled text, trace ID, parsing, guest or verified delivery, mailbox ID/BID, duplicate suppression and ACK disposition with actual Packet Personal Mail. Confirm incomplete and unrelated overheard messages do not produce stored message content. Send outgoing MSG and mailbox queries; correlate queued, rejected/deferred, submitted, possible TX and remote ACK events. Verify private daily JSONL files, 0640 permissions, UTC timestamps, default 30-day retention/overrides, restart persistence and no retroactive history. Verify log failure does not prevent normal mail processing. Do not infer RF delivery from API submission. Monitor: journalctl -u cm-fido-js8.service -f --utc; tail -F /var/lib/cm-fido-js8/message-log/port-7-js8-\*.jsonl. Decode each checksum envelope with jq -r ".record \| fromjson".

## 74. Heartbeat mailbox message-ID offer

PENDING live acceptance — On Port 7 with BBS HB replies and JS8 Mail enabled, matching identity and Conservative with AUTO off or confirmed BBS managed with AUTO on (#75), seed eligible unread mail for a controlled remote station. Verify reply CALL HEARTBEAT SNR -13 MSG ID \<id\> (actual SNR varies), matching oldest eligible unread ID, one modem submission, remote decode and persistent origin heartbeat-mail-offer / mail_id. Retrieve with KO4YAW QUERY MSG \<id\>; advertising alone must not consume or mark mail read. Repeat JS8-only, all, off, guest/expired guest, empty inbox, read/deleted, unrelated recipient and port mail disabled. Conservative with AUTO on, JS8Call managed or identity mismatch suppresses BBS mailbox offer; normal HB behavior remains. Confirm receive guard and heartbeat retries still work; API/TX events are not independent RF confirmation.

## 69. Microblog milestone A — receive and storage

PENDING live acceptance — Enable JS8 Bulletin Areas → Microblog Posts, then per-port Receive microblog posts into MICROBLOG and group @BLOG. Both default off; verify no automatic subscription, disabled area not silently re-enabled, Listen only reception, and master/port off, invalid group and unrelated destinations. Receive complete POST TIMECODE TEXT and POST AUTHOR TIMECODE TEXT to group/local, including relay provenance, ten-character A–J timecode, original UTC timestamp, \<=5 minutes future skew, printable ASCII \<=1,024 bytes. Reject incomplete, POST?, missing-frame marker, malformed, self and conflicting copies. Verify stable author/time BID across ports/bands and duplicate suppression, original author/transmitter/destination/date, port/band/frequency headers, ordinary bulletin visibility and no Packet forwarding entry.

## 70. Microblog milestone B — local publish and reader

PENDING live acceptance — On web bulletin compose, Packet BBS and JS8 Console, approved verified WordPress-linked sender publishes BLOG POST MESSAGE; reject unverified/unauthorized and 121-character, multiline or missing-frame-marker content. Verify 1–120 printable ASCII uppercase, original author/time and local provenance; ordinary bulletin composition unchanged. Verify BLOG, BLOG NEW, BLOG BY CALLSIGN, BLOG READ ID (area number, marks read), BLOG HELP and latest 30, existing web and terminal bulletin unread tracking. Read without RF permission. Local save survives disabled/unavailable/ambiguous/busy TX queue. No new schema or forwarding.

## 71. Microblog milestone B — announcements, queries and interoperability

PENDING live acceptance — Opt in independently to port announcements, directed replies, group replies and named-author sharing (all default OFF). Verify configured @BLOG POST TIMECODE TEXT on local station announcement; BLOG QUERY, BLOG QUERY CALLSIGN, BLOG QUERY TARGET AUTHOR send POST? through authorized modem queue. Test actual second ham-microblog station in both directions: bare query returns latest local post, named query returns latest requested stored author if allowed, directed replies preserve author and original time; absent or over-length post yields no reply. Group replies wait random 1–3 slots, at most one queued per 120 seconds per port, and do not block ordinary queries. Master/port opt-out, Listen only, Conservative with AUTO on for replies, invalid identity/endpoint, queue and directed receive protection prevent unauthorized/stale TX. Record remote decode independently; no automatic catch-up, RF ACK or third-party rebroadcast with redistribution off.

## 72. Microblog milestone B — sysop controls and final acceptance

PENDING live acceptance — Test BLOG STATUS, BLOG QUEUE, BLOG ANNOUNCE ID, BLOG HOLD and BLOG RESUME on selected port. Ordinary users denied sysop commands; queue only shows pending shared command (worker may already have claimed it). ANNOUNCE retries a locally authored station post under normal TX permissions; leave redistribution off for this test. Hold persists, blocks automatic replies/announcements before modem submission, does not stop ordinary operator commands or recall already-submitted TX. Resume and verify settings, HELP, web manual and two-page console command reference. Native PHP fixtures, live WordPress/MariaDB and controlled RF acceptance remain to be completed.

## 48. JS8 outbound heartbeat console visibility

REMAINING — Use connected Port 7 with authorized transmit configuration, native HB/HBACK off and a cooperating remote station. Test manual HB in JS8 CONSOLE 7, JS8 HB 7, web Send Heartbeat, and recurring HB. Verify remaining request variants, UTC timestamps, matching API response, possible TX.START/TX.END/PTT or frame observations in MON/Console; distinguish each from remote RF decode and archive data. Verify failed/unavailable/Listen only requests, busy/PTT and cooldown skips do not falsely show a transmission. Verify no duplicate requests and no effect on outgoing station messages.

## 49. Stable chat identity migration and credential safety

PENDING — Back up a disposable existing installation while its original WP salts are still present. Make known WP and BPQ chat profiles, presence and recent message references; load upgrade and confirm identities remain distinct, names/QTH and messages retain IDs. Rotate salts on the disposable site only, sign in again, confirm profiles remain reachable, new actors use stable IDs and the migration is idempotent; invalid DB read must not publish an incomplete migration. Back up cm_fido_chat_identities_v1. Existing BPQ, ISP and Winlink credentials remain salt-dependent: preserve original keys or plan credential re-entry; do not rotate production salts as part of this test.

## 2. Receive in Listen only

Enable JS8 Mail and RF Pickup. Leave Listen only on and ACK Stored JS8 Mail off. From the second station send KO4YAW MSG TO:XX9XXX TEST 02, using the verified test recipient in place of XX9XXX.

Pass when One copy reaches the recipient’s Personal Messages in the browser and terminal. The sender, body, and JS8 source are correct. KO4YAW stays silent. Decoded RF text appears in MON 7, the JS8 Console, and web station activity.

## 3. Direct mail and destination filtering

Send KO4YAW MSG TEST 03, then let Port 7 overhear a message addressed directly to a different station.

**Pass when** The first reaches the verified KO4YAW account. The overheard message creates no BBS inbox entry.

## 4. ACK ownership and deduplication

Confirm stock JS8Call is silent during a deposit with the BBS ACK off. When testing an RF reply mode, clear Listen only, enable ACK Stored JS8 Mail, and send a fresh deposit. Replay the same captured decode offline. Send the same text again as a fresh RF transmission.

**Pass when** One BBS ACK follows durable storage when the reply mode permits it. A replay produces one row and no second ACK. A fresh transmission can create a new row. With AUTO on, use confirmed BBS managed ownership and test \#75. Record any missing prerequisites or remote evidence as blocked.

## 5. Verified RF pickup

Use two unread JS8 messages. From the owner’s station send KO4YAW QUERY MSGS, then KO4YAW QUERY MSG \<id\>. Read one message through the browser or terminal and query again.

**Pass when** The listing gives the first ID and remaining count. Retrieval gives the body and next ID. RF pickup leaves unread state intact. Reading in the BBS changes the RF unread listing. With AUTO on, follow \#75 and record any missing prerequisites.

## 8. Guest pickup and verification

Deposit mail for an unverified callsign you control. List and retrieve it over RF, record the ID, verify the account, then look up the same ID. Send a new deposit.

**Pass when** Before verification the guest can retrieve the message in a reply-capable setup. After verification one copy appears in Personal Messages with the same pickup ID. New deposits go directly to that inbox.

## 9. Restart recovery and regressions

PARTIAL — exactly-one restart batch/invocation evidence for version-changing upgrade and failed-install production tests remain pending.

For the optional systemd watcher, exercise a version-changing upgrade and a failed install in production only when authorized. Confirm worker invocation IDs and preserve stored mail and existing activity.

**Acceptance: a successful upgrade triggers exactly one restart batch of running workers; a failed install triggers none. Verify mail, station queries and map behavior after the upgrade.**

### 20. JS8Net audio capture

BLOCKED — December 18, 2026, 08:46:14 MST. JS8Net logged “miniaudio: failed to init capture device” and “Failed to start audio input.” Two PCM2906C devices share the same name. The default capture source was verified as the physical HF input at USB path 05:00.4-1.3 (card 4 at test time). Capture remained unresolved and testing was paused. Sysop now reports JS8Net running at http://192.168.2.200:18081/; fresh JS8Net HF decode not yet reported.

The waterfall receives HF audio and JS8Net produces a fresh decode.

### 21. JS8Net Listen only and MON 8

PENDING — Port 8 configured for JS8Net and Port 7 disabled per sysop. JS8Net web server running; fresh decode and installed/running revision acceptance still needed.

Expected: Last decode UTC advances; MON 8 and JS8 CONSOLE 8 show decoded text, SNR, offset, mode, and assembled observations. No unattended RF or authoritative message storage.

### 22. Automatic SSH tunnel service

DEFERRED — Use the manual tunnel for initial testing. After audio capture and MON 8 pass, configure a systemd service on the BBS host and verify startup at boot and automatic reconnection after a drop before production use.

The tunnel starts at boot and reconnects after a dropped SSH connection without manual intervention.

Historical: Stock JS8Call Port 7 is back in use. Earlier testing showed text-withheld entries with JS8 Mail enabled. Develop commit 54f05f6 removes incoming RF text masking from MON, the JS8 Console, and web Received Map station activity. Repeat the Listen only test after installing this build.

JS8Net resumed. Receive backend landed originally at 887f64e. 652cf6a4 adds decoded monitoring and shared passive integration. Original stock JS8Call test results remain at reported builds.

## 23. JS8 Console outbound commands — remaining commands

Record the deployed revision containing the console changes from 63d5ea6. At the Node, enter JS8 CONSOLE 7, then HELP. Use stock JS8Call on Port 7, a verified operator whose approved callsign matches KO4YAW, and a transmit-enabled card for the positive tests. Use authorized, cooperating stations on the same dial frequency and submode.

XX9XXX is a placeholder for the remote station, including the first relay hop. Replace every occurrence with the actual callsign for that test. For MSG TO: and relay, the second XX9XXX stands for a different controlled callsign. Use fresh test bodies or record each test’s UTC time to distinguish repeated runs. Use both \> separators in the native relay test. Enable outbound relay and directed text for the controlled path.

For each accepted numbered request, record the queued ID and use TRACK ID. With DEBUG OFF expect submission, observed start and completion feedback. DEBUG ON adds TX/PTT details. See \#85. Record the remote decode separately. Mark the case passed only when the remote observation matches the row. Queueing and PTT alone do not establish delivery. Allow each transmission to finish before starting another.

For mailbox tests, have the remote sysop enable the relevant storage or reply behavior. Seed a message for KO4YAW before testing QUERY MSGS. Replace 123 with an ID the remote station actually lists for KO4YAW. For AGN?, have the remote station send a known message immediately beforehand. When a command asks a question or requests a relay, arrange for the remote station to respond so the response can be tested.

Repeat one directed command with Listen only enabled. With Listen only cleared, repeat under a verified account whose callsign differs from KO4YAW, with cross-callsign transmissions disabled or that account blocked by WordPress user ID or callsign. Both should be rejected with a clear port or authorization error and produce no new TX request. Restore the prior settings. Test eligible cross-callsign transmissions separately under \#81. EXIT should return to the Node and restore the prior monitor.

<table>
<colgroup>
<col style="width: 35%" />
<col style="width: 49%" />
<col style="width: 14%" />
</colgroup>
<thead>
<tr class="header">
<th>Command and exact test input</th>
<th>Expected remote result</th>
<th>Result</th>
</tr>
</thead>
<tbody>
<tr class="odd">
<td><p><strong>QUERY MSGS</strong></p>
<p>XX9XXX QUERY MSGS</p></td>
<td>The remote station decodes the listing request and replies with a message ID or count for KO4YAW. Record the ID it reports.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>QUERY MSG</strong></p>
<p>XX9XXX QUERY MSG 123</p></td>
<td>The remote station decodes the request for the selected ID and sends the seeded message body. Verify it in the BBS receive display.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>Relay</strong></p>
<p>XX9XXX&gt;XX9XXX&gt;BBS RELAY TEST 23F</p></td>
<td>The first station sees the relay request and the intended destination. When the first station relays it, the second receives the test body. Record both decodes.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>AGN?</strong></p>
<p>XX9XXX AGN?</p></td>
<td>The remote station decodes the repeat request. With automatic reply support or an operator response, the previous known transmission is repeated.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>QSL?</strong></p>
<p>XX9XXX QSL?</p></td>
<td>The remote station decodes the acknowledgment request. If the operator responds, the reply appears in the BBS receive display.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>QSL</strong></p>
<p>XX9XXX QSL</p></td>
<td>The remote station decodes QSL as a directed acknowledgment.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>YES</strong></p>
<p>XX9XXX YES</p></td>
<td>The remote station decodes YES as a directed confirmation.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>NO</strong></p>
<p>XX9XXX NO</p></td>
<td>The remote station decodes NO as a directed negative response.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>HW CPY?</strong></p>
<p>XX9XXX HW CPY?</p></td>
<td>The remote station decodes the copy question. Record the operator’s reply if sent.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>RR</strong></p>
<p>XX9XXX RR</p></td>
<td>The remote station decodes RR as a directed receipt confirmation.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>FB</strong></p>
<p>XX9XXX FB</p></td>
<td>The remote station decodes FB as a directed reply.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>73</strong></p>
<p>XX9XXX 73</p></td>
<td>The remote station decodes 73 as a directed sign-off.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td><p><strong>SK</strong></p>
<p>XX9XXX SK</p></td>
<td>The remote station decodes SK as a directed end-of-contact message.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td><p><strong>DIT DIT</strong></p>
<p>XX9XXX DIT DIT</p></td>
<td>The remote station decodes DIT DIT as a directed sign-off.</td>
<td>Pending</td>
</tr>
</tbody>
</table>

## 26. JS8 bulletin commands and Packet Report counters

Pending live verification. Confirm the running JS8 build matches the installed build on Worker Status. Open JS8 CONSOLE 7 to observe Port 7. Send the directed commands below from a cooperating remote JS8Call station. XX9XXX is a placeholder for that station’s callsign; KO4YAW is the BBS callsign.

Successful replies produce a local line in the form “HH:MM:SS JS8 7 TX requested (query) XX9XXX …” (UTC). The example output below shows the text after the timestamp and port. Watch for TX.START and TX.END or PTT transitions, and separately confirm that the remote station decoded the reply.

In Anything Goes BBS → JS8 Bulletin Areas, select the existing WX test area (or replace WX in the commands with an opted-in test area). Use a recent set of at least four eligible test bulletins including short and long examples. The IDs below are example global bulletin IDs. Substitute the IDs returned by your own listing; use the last listed ID for BEFORE. Use a long test article with two distinct nonblank opening lines.

<table>
<colgroup>
<col style="width: 25%" />
<col style="width: 60%" />
<col style="width: 14%" />
</colgroup>
<thead>
<tr class="header">
<th>Send exactly</th>
<th>Expected local console output and checks</th>
<th>Result</th>
</tr>
</thead>
<tbody>
<tr class="odd">
<td>KO4YAW BULL AREAS?</td>
<td>TX requested (query) XX9XXX BULL AREAS WX<br />
Only enabled, opted-in tags appear. A long area list ends in MORE and preserves whole tags.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td>KO4YAW BULL?</td>
<td>TX requested (query) XX9XXX BULL 124 STORM UPDATE / 121 NET TIME / 119 CLUB NEWS / MORE<br />
Up to three newest eligible bulletins across opted-in areas.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td>KO4YAW BULL WX?</td>
<td>TX requested (query) XX9XXX BULL 124 STORM UPDATE / 123 WIND ADVISORY / 122 ROAD CONDITIONS / MORE<br />
Up to three newest eligible bulletins from WX only.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td>KO4YAW BULL 124?</td>
<td>TX requested (query) XX9XXX BULL 124 STORM UPDATE / SHORT TEST BODY<br />
Repeat with the long article ID. Example: TX requested (query) XX9XXX BULL 124 FIRST LINE / SECOND LINE / HTTPS://CMOLNAR.COM/B/124.</td>
<td>Pending</td>
</tr>
<tr class="odd">
<td>KO4YAW BULL BEFORE 119?</td>
<td>TX requested (query) XX9XXX BULL 118 OLDER SUBJECT<br />
Only entries older than the selected global ID appear.</td>
<td>Pending</td>
</tr>
<tr class="even">
<td>KO4YAW BULL WX BEFORE 122?</td>
<td>TX requested (query) XX9XXX BULL 120 OLDER WX SUBJECT<br />
Only older WX entries appear.</td>
<td>Pending</td>
</tr>
</tbody>
</table>

In Packet Report → Bulletins by area, record the JS8 requests baseline for WX on the site-local report date. Run only the area, listing, and BEFORE commands and refresh. The baseline should stay the same. Request one eligible WX article by ID and refresh. The WX count and column total should each increase by 1; other area counts should remain unchanged. If you also request a second eligible article, expect a second increment.

Count the RF reply text starting with the receiving callsign. Expect at most 160 characters, up to three articles per listing, and a preview from each of the first two nonblank body lines plus the short link for a long article. Check the link while signed in and signed out. Signed-in users should reach the regular article. Signed-out users should be sent to WordPress login. An enabled web area remains accessible through its short link when its JS8 checkbox is off.

With at least one other JS8 area still enabled, request an ID from an area with JS8 off. Expect TX requested (query) XX9XXX BULL NOT AVAILABLE and no count increase for the excluded area. With all JS8 areas off, expect no bulletin reply. With Listen only enabled, expect no outbound response.

## 27. JS8 weather command and Packet Report counters

Pending live verification. Confirm the running JS8 build matches the installed build on Worker Status. Open JS8 CONSOLE 7 to observe Port 7. Send the directed commands below from a cooperating remote JS8Call station. XX9XXX is a placeholder for that station’s callsign; KO4YAW is the BBS callsign.

On the saved JS8Call Port 7 card, enable Reply to directed WX? requests and save the port. Verify the shared Weather text file is /opt/cm-fido/weather/current.txt and the optional report location is AURORA CO. Use a fresh observation. The example below illustrates the known sample and timestamp; expect the actual file’s current values in a live run.

<table>
<colgroup>
<col style="width: 25%" />
<col style="width: 60%" />
<col style="width: 14%" />
</colgroup>
<thead>
<tr class="header">
<th>Send exactly</th>
<th>Expected local console output and checks</th>
<th>Result</th>
</tr>
</thead>
<tbody>
<tr class="odd">
<td>KO4YAW WX?</td>
<td>TX requested (query) XX9XXX WX AURORA CO OBS 19/0144Z 46F WIND WNW 2G4 MPH RH 40% 1016.0 HPA RAIN 1H N/A TODAY 0.00 IN SOLAR 0 W/M2<br />
Verify the UTC time matches the file header. Zero values stay visible. N/A means the field was absent.</td>
<td>Pending</td>
</tr>
</tbody>
</table>

In Packet Report → JS8 weather requests, record Requests on date and Total requests before the test. After one eligible directed WX? request, refresh. The count for the current WordPress site-local report date and the total should both increase by 1. The bulletin counts should stay the same.

In a controlled stale-file test, with WX replies enabled and Listen only off, send KO4YAW WX? once. Expect the directed RX decode and no TX request for a weather reply. The date and total counts still increase by 1 because they count eligible requests, even when no reply can be sent. With WX replies disabled or Listen only enabled, expect no reply and no count increase.

## 31. Band changes and legacy snapshots

PENDING live: confirm the Port 7 switch from 14.078 MHz to 7.078 MHz, then back. On the new build, verify both observations remain in the 24-hour map window. Earlier ALL.TXT shows first 40m entry 22:10:05 UTC, heartbeat TX 22:10:15 UTC and KD0MQO response 22:10:30 UTC on December 19; that was pre-change radio evidence, not a map pass.

## 32. Map colors, shared grid popups and band filters

PENDING full browser: select 20m, 40m and both; confirm local pins, station cards and Who Heard Us all respect selections and a shared grid pin popup lists all visible observations. Enable the orange overlay; confirm filtered orange reports and gridless reports in the list only. Turn it off without affecting RF pins. Reload and verify choices persist.

## 33. Current radio bands only

PENDING live/browser: enable Current radio bands only; switch the actual radio from 20m to 40m, wait up to 45 seconds for polling and web refresh, and confirm both layers change without losing history. Test multiple ports with distinct bands, Listen only, disconnect/reconnect, and no known active bands. Verify no RIG.SET_FREQ is sent.

## 34. WHOHEARD, HEARD and ROUTE terminal commands

PENDING production terminal: run JS8 WHOHEARD, JS8 WHOHEARD 20M and JS8 WHOHEARD 40M at Node; repeat without JS8 inside JS8 CONSOLE 7. Test JS8 HEARD XX9XXX 20M and JS8 ROUTE XX9XXX 40M (remote placeholder). Compare web list, check unknown data, invalid band and no new RF transmission.

## 35. PSK Reporter cache and multiband history

PENDING live: confirm the cache supplies both bands while propagation changes and that band selections and terminal commands make no new PSK Reporter fetch. Retain orange layer distinction.

## 36. Frequency mismatch warnings

PENDING full browser: open Send Query and Send Message against a 20m station with selected port on 40m; cancel and verify no queue/TX. Repeat with matching band and controlled remote only when authorized. The feature never retunes the radio.

## 37. Regression and Plugin Check

Open scope includes the DOM/Leaflet browser fixture, production verification and live RF. Chromium was previously unavailable. The sysop handles production and Plugin Check. Do not run broader tests without explicit direction.

## 38. JS8 station distance

PENDING live/browser: confirm KO4YAW grid DM79oq75 to EM52 is about 1,009 mi / 1,624 km; Distance appears between Port and Local SNR; all other fields and actions remain. Check both map popup types, band selection, refresh and narrow/mobile layout. Missing/invalid grid suppresses distance; gridless reports retain prior behavior. Real DOM/Leaflet fixture updated but Chromium executable unavailable. See the companion checklist for subsequent production results.

## 39. Radio archive settings and scope

PENDING — Additional isolation and disabled-file checks not separately confirmed.

## 40. Receive archive and privacy

PENDING — Additional unidentified/group-frame and Listen-only cases not separately confirmed.

## 41. Outbound archive states

PENDING — Individual skip/failure and modem-originated TX cases not separately confirmed.

## 42. Frequency and station events

PENDING — Additional reconnect, worker lifecycle, midnight and JS8Net cases not separately confirmed. API observations are not proof of physical station operation.

## 43. Private sysop archive viewer

PENDING — Additional paging, access control, time-zone and narrow-display browser checks not separately confirmed.

## 44. CSV and printable logbook

PENDING — Additional long-text and page-orientation checks not separately confirmed.

## 45. Retention, storage and integrity

PENDING — Supplemental host checks (permissions, backups, usage, retention boundaries and graceful restart) not separately confirmed. Checksum detects damaged records, not tampering or deleted files.

## External-service migration history

An earlier upgrade showed a policy-save warning even though cm_fido_external_service_defaults_v1 contained legacy. The reconciliation fix at 09a4648 is included in 0.5.5. Preserve existing choices. If the warning recurs, capture the installed revision and readback evidence before investigating. Do not reset the option or flush production caches.

## JS8 heartbeat, radio controls and thin RF backend — follow-up

Separate busy/PTT and recent-TX cooldown skip logs and BBS-owned deferred HB retry are implemented: five-second retry, up to 300 seconds, retaining the due time through temporary busy/cooldown/preflight failure or disconnect; 30-second cooldown after BBS transmit submission. First scheduled HB is due after one interval; manual off-cycle HB preserves the schedule unless already due. No catch-up bursts or automatic second send after an attempted submission; pending state is in memory and resets on worker restart. Port disable, endpoint change, Listen only or invalid configuration cancels pending requests. See \#48 for the remaining heartbeat monitor check.

A sysop transmit hold persists across restarts. HALT, TUNE or an uncertain frequency or speed change can set it. Use RIG STATUS to check it. Only an authorized operator should issue RIG RESUME after confirming the rig is idle and correctly configured. Preserve BBS-owned heartbeats and responses. TXQUEUE RESUME does not clear a rig hold.

Relay reference clarification: native JS8Call multi-station relay uses RELAYCALL\>DESTCALL\>MESSAGE (see https://js8call.com/downloads/JS8Call_User_Guide.pdf). Item 23 remains pending for on-air relay. Record both remote decodes and the path in TRACK where available. Do not assume end-to-end delivery.

## Local JS8 pickup — implemented in 4e408cd

A verified station operator can enter MSG TO:XX9XXX MESSAGE or MSG TO: XX9XXX MESSAGE in the JS8 Console. A leading remote callsign still requests remote storage by RF. In Personal Mail, approved senders with Permit Email can enter XX9XXX@JS8 or select Store for JS8 Pickup. The suffix checks the box. Clearing the box removes the suffix. Leave Home BBS blank. Web deposits use the lowest numbered enabled JS8 Mail port for logging and guest limits.

## JS8 mailbox isolation and pending verification

Both paths store one uppercase line of up to 160 JS8 characters in the existing mailbox and return its ID. No immediate RF, ACK job, Packet outbox entry or fallback to Packet is allowed. Verify guest locking on MariaDB, shared private log permissions and IDs, checkbox behavior, verified and guest pickup, JS8-only/all/off preferences, heartbeat offers and QUERY MSGS / QUERY MSG ID. Confirm advertising leaves mail unread and later forwarding scans skip deposits even with a valid Packet route. Check ordinary Packet routing separately.

## JS8 Received Map — implemented in bc53101

Heard within defaults to 24 hours and offers 30 minutes or 1, 2, 6, 12 or 24 hours. It combines with band filters for local pins, station cards, activity, Who heard us? and orange PSK Reporter pins. Scheduled fetches accumulate up to 4,096 map records over 24 hours. Longer windows fill gradually. Terminal WHOHEARD and route evidence retain the one-hour limit. Verify all windows in a live browser and confirm the time choice and collapsible Heard Groups state persist across automatic refresh and reload.

## Private JS8 Console replies in 0.5.5 • be6f68ce

Sysops can address the configured base callsign on Port 7, including in Listen only. KO4YAW BULLS? is a local alias for BULL?. The console displays \[LOCAL KO4YAW\] and uses the RF reply format without queueing TX. Station data comes from read-only modem polls. Mail lookup uses the verified operator. No SNR is invented and prefixed MSG commands do not store mail. Verify on the installed build that local queries stay private, ordinary callers are denied, no RF request counters increase and remote commands retain their checks.

## Other deferred development (not release blockers unless explicitly scoped)

Use docs/development/TODO.md as the authoritative separate development backlog and docs/deferred-roadmap.md for background. Completed \#7/#7D/#7E BBS integration entries removed from TODO.md at sysop request. Phase 7 BBS adapter implemented within API v1 limits; remaining production and on-air acceptance belongs to \#112, not a development item. Unsupported API v1 functions remain documented limitations, not newly authorized development. Outstanding numbered development: \#8 further JS8Net verified receive, TX, unattended services, radio controls and SSH tunnel/headless work paused; preserve current passive integration; \#9 NET/ROM over physical KISS; \#13 shared HF transmitter coordination between Dire Wolf and VARA (on hold); \#14 dynamic AX.25 ARP, \#15 connected-mode IPv4, \#16 IPv4 prefix routing, \#17 AMPRNet 44ENCAP and \#18 SNMP; \#24 reverse RMS Relay SYNC and \#25 native Winlink Hybrid/MPS. Discuss scope before implementing.

Previously deferred expanded scope for \#31, \#32, \#35, \#36, \#38, \#40, \#41 and \#42 was authorized. See the final checkpoint for the implementations, dependencies, limits and remaining acceptance tests.

## JS8 Console transmission feedback and TRACK • 202344b7

Implemented on develop after release 0.5.5. Test \#85 is open. The JS8 and Telnet workers both need the updated code. Verify each running build after an authorized deployment. No schema change or new port setting is required. Earlier requests cannot recover missing start and end times.

Live Console • A numbered send in the current Console shows submission, observed TX start, completion and elapsed time even with DEBUG OFF. DEBUG ON adds raw frames and PTT changes. Live lines use the Console clock. OUTBOX lists recent requests. TRACK ID shows the caller’s UTC history on the same port after reconnecting.

Interpretation • SUBMITTED records an API write. TRANSMITTING and TX COMPLETED use observed TX.START and TX.END. JS8Call provides no transaction ID for these events. Count elapsed time across frame gaps. Without a matched start and end, do not infer completion.

Delivery • Individual MSG deposits have at least 60 seconds after observed completion for an ACK. Active frames keep long sends under observation. DELIVERY UNCONFIRMED can follow TX COMPLETED. Review TRACK before resending. No automatic retry follows a write attempt.

ACK RECEIVED • POSSIBLE_ACK is a tentative direct match. RELAY_ACK covers only the first hop. DESTINATION_ACK follows the recorded reverse path. Preserve the distinction between modem activity, remote decode, mailbox storage and reading.

Field example before this change • Port 7 request \#1981168 showed TX.START at 04:43:16 UTC and TX.END at 04:45:28 UTC on December 22, 2026. The interval was 2m 12s. The supplied log showed no matching ACK. This explains the change and does not establish delivery or acceptance of the new build.

Offline validation • 40 focused checks passed, including the 132-second replay, a 260-second send, ACK matching, timeout, cancellation and caller isolation. Five PHP files passed syntax checks. Deployment and live verification remain unconfirmed.

## QWK and offline mail • 1f5299e2

Application commit 1f5299e2c321fd773d75ffe218dea11b30d3abe6 implements TODO items 40–42 in the scope below. No version bump, schema migration, new runtime dependency, build, deployment, worker restart or live hub contact occurred. The latest released version is still 0.5.5. Verify installed plugin and running Telnet worker separately after an authorized deployment.

\#40 Terminal REP upload — QWK UPLOAD or QWK UPLOAD YMODEM receives one .REP archive up to 4 MiB over binary Telnet with both directions negotiated. A verified caller and PHP ZIP are required. The receiver validates block CRC, sequence, declared length and final empty YMODEM batch header; cancellation, timeout or incomplete transfer must not import. It uses the existing shared REP importer, permission checks, moderation, per-reply outcomes and retry receipts. QWK WEB remains the alternative for SSH/browser and other terminals; The later expansion adds ZMODEM uploads; see current expanded-scope checkpoint. See test \#86.

\#41 Private QWK mail — QWK PRIVATE \[ON\|OFF\] and the browser Offline Mail controls enable or disable inclusion for an eligible verified WordPress-linked caller with an approved Packet profile. Default OFF. Conference 0 carries only the owner's unread, undeleted Packet Personal Mail; confirming transfer marks the included records read. Retained private packets require current authorization and message visibility. Toggling inclusion discards an unconfirmed staged packet. Private REP replies require the owned parent reference and derive the recipient from the original Packet sender, never the archive header; existing Permit Email and mail routing apply. Later expanded private REP supports new messages and ISP/JS8 pickup replies; the final follow-up adds inbound FidoNet NetMail export and referenced FTN replies, described in the final checkpoint. Keep private archives and database backups confidential. See test \#87.

\#42 QWKnet — Initial compatibility target is Synchronet as explicitly authorized. Reference repository https://github.com/SynchronetBBS/sbbs at f051f1ff238eb35f7ae5221e58bf482a5b62d3a8, read-only. Relevant files exec/qnet-http.js, src/sbbs3/pack_qwk.cpp, pack_rep.cpp, un_qwk.cpp, msgtoqwk.cpp and qwk.h. The implementation is a node that connects to an existing hub, not a hub-server endpoint. Sysop configures CM_FIDO_QWKNET_HUBS privately in wp-config.php with hub ID, node ID/password, HTTPS qwk.ssjs URL, UTC starting date and remote conference-to-local enabled echomail area mappings. Each mapped area must have no FTN uplink; no shared area across hubs. Use classic CP437 ZIP, @MSGID and @VIA, and disable UTF-8/QWKE, voting, files and private federation mail at the hub.

Sysop-only Anything Goes BBS → QWKnet → Poll now was the only network trigger at this historical checkpoint; optional automatic polling was subsequently implemented. Outbound published local posts at or after the configured UTC start time form a retained bounded REP with stable @MSGID values. HTTP 200 accepts REP; local receipts record exact message IDs. The accepted marker supports receipt recovery without another upload. If the result is uncertain, check the hub before manually retrying the retained archive. GET returns a QWK or HTTP 204. Validate mapped public records, import with duplicate and route-loop suppression, and acknowledge the received byte count only after successful import; HTTP 204 confirms the acknowledgment. Unknown, private, voting or missing-ID records prevent acknowledgment. Inbound posts use receipt time, do not forward to FidoNet and are not exported back to the hub. See test \#88.

Testing evidence — The two targeted PHP fixtures test_script/qwk_codec_probe.php and test_script/qwk_terminal_upload_probe.php subsequently passed on the sysop’s offline checkout. Remaining isolated HTTP/mock cases, production Telnet/browser/WordPress and MariaDB acceptance, and controlled Synchronet interoperability remain pending. Do not claim confirmed interoperability. Use docs/Terminal-User-Guide.md, docs/Web-Sysop-Guide.md, docs/Features-and-Functionality.md, docs/INSTALL.md, docs/Upgrade-from-Fido-Packet.md and docs/deferred-roadmap.md for current usage; help screens were updated.

Remaining QWK scope at this historical checkpoint was subsequently authorized. The expanded checkpoint below describes FTN inbox/reply support, hub service, private mail, file/voting exchange and UTF-8/QWKE; live interoperability remains outstanding.

**Caller file system • 746aa2ef**

Application commit 746aa2ef6650189797e891a766d420910e9230be implements TODO items 36–39 within the following scope. Version 0.5.5 remains the latest release; no schema migration, runtime dependency addition, ZIP build, deployment or worker restart occurred.

\#36 Terminal uploads — FILES → AREAS → UPLOAD \<area-id\> \<description\>. Verified callers and upload-enabled area required, binary Telnet in both directions. Send one file using YMODEM (ZMODEM receive subsequently added); configurable catalog maximum and safe basename enforced. Completed stream becomes a private pending submission through the existing moderation queue; web submission and review remain available. Cancelled, incomplete, oversized and unauthorized uploads must not publish. See test \#89.

\#37 Batch downloads — MARK \<ids\>, UNMARK \<ids\>, BATCH LIST, BATCH CLEAR, BATCH \[YMODEM\|ZMODEM\] (default caller preference). Select up to 20 published downloadable files across areas within FILES. Reject duplicate portable names; verify access per file. One protocol session, per-file receipts at the receiver's confirmation; confirmed files leave selection and remaining files stay selected after cancellation. GET still supports single-file transfer; browser downloads remain single-file. See \#90.

\#38 Archive browsing — BROWSE \<id\> \[page\], or Browse ZIP in the web Files catalog. PHP ZIP metadata at this historical checkpoint; later bounded TAR browsing added, no extraction; published, list-enabled and downloadable ZIP only, maximum archive size 100 MiB and maximum 100,000 entries. Member names and original sizes, paged. No download receipt for browsing. See \#91.

\#39 New-files scan — NEW uses a shared per-caller previous Files visit and UTC publication-date window; NEW YYYY-MM-DD retains site-time-zone explicit filter. First scan includes historical published files. Terminal window is fixed at FILES entry; browser uses a signed 30-minute visit cookie so paging and refresh do not advance it. Inclusive boundary seconds can repeat. Options store visit markers without schema changes; pending/rejected files are excluded. See \#92.

Targeted fixtures added to test_script/qwk_terminal_upload_probe.php and test_script/terminal_download_probe.php. Both fixtures subsequently passed on the sysop’s offline checkout; the local/installed catalog, terminal transfer, archive browsing and previous-visit acceptance cases remain pending. No RF, live transfers or live hub contact. After authorized deployment verify installed plugin revision and Telnet worker separately; this work does not itself install or restart it. Later ZMODEM and expanded archive browsing are implemented and targeted offline fixtures passed; installed and additional-format acceptance remains open. All remaining development items are maintained in TODO.md independently of tests.

**FidoNet file echoes • 8714321c**

Application commit 8714321cac4cdfdc068c45ef3e7d82b0c6e550fa implements TODO items 30–35 within the scope below. Latest released version remains 0.5.5; the next version is unassigned. No version bump, package build, deployment, live connection or worker restart occurred. Updated PHP code requires the BinkP worker (and Telnet worker for Files help); distinguish source, installed plugin and running worker versions.

Schema upgrade — Existing file schema 4 becomes 5. After authorized installation open WordPress File Settings as administrator to apply/verify the schema: retained incoming TIC metadata, replacement and transit state, pending fan-out/retry fields, delivery kind on the existing hatch queue, subscriptions and FileFix request receipts. Existing storage, feeds, file IDs, review decisions, manual hatch queues and transport receipts remain. No new dependency. New downstream routes, FileFix and transit areas are not enabled automatically. Retain private file storage and back up database; do not reset old options or bypass the upgrade.

\#30–31 Downstream forwarding and distribution — Configure enabled authenticated peers in File Settings → BinkP file echoes — inbound feeds and downstream distribution. Downstream permitted mappings are TAG local-area-ID, one per line, initially subscribed. Independent inbound mappings/auto-create and ZIP prefix policy remain. Ordinary received files require approval before fan-out; rejection does not forward. Transit-only validated non-Replaces pairs are accepted without ordinary review. Queue delivery on normal authenticated BinkP poll/session; acceptance itself does not initiate a connection. Origin, prior Path and Seenby preserved; append local Path and ingress/local/destination Seenby; hop-specific From, To and TIC password. Reject return paths to Origin/From/ingress/Path/Seenby. Individual payload and TIC acknowledgments, retry and idle cancellation are retained. Unsubscribing/removing mapping blocks new claims; in-flight sessions may complete. Restoring subscription allows outstanding queued delivery; new mappings do not replay old files automatically. See tests \#93–94.

\#32 FileFix — Enable the inbound service for the configured BinkP peer; save a separate printable FileFix password. FTN recipient mapping Sysop must designate a WordPress administrator for responses. Direct private netmail to FileFix at local AKA with password as subject, one command per line. Require authenticated configured peer, exact packet source/origin and local destination; deny unauthenticated/forwarded or invalid-password requests silently, never put password-bearing requests into ordinary mailboxes. Supported %HELP, %LIST, %QUERY, +TAG, -TAG. Subscriptions can change only within administrator-permitted mappings; reset subscriptions explicitly on the link card. Request identities deduplicated; private response queued directly to requesting node. See \#95.

\#33 Rescan — %RESCAN TAG \[count\] or +TAG R; default 20, up to 50 retained files across a request and at most 50 commands/8192 bytes. Active permitted mapping required. Retained accepted received files with TIC metadata or previously delivered local hatches are eligible. Pending, rejected, superseded and legacy received files lacking metadata excluded. Rescan bypasses Seenby suppression for requester only, never Origin, From, ingress or Path. New request has distinct delivery identity; retransmitted same request does not duplicate queue. See \#96.

\#34 Transit-only — Explicit area checkbox forces list, download and upload off. Validated matched non-Replaces pairs accepted privately with transit status and queued for downstream; no catalog publication. Replaces always requires review. Retained bytes available for forwarding and authorized rescans. Existing publications hidden while flags off; transit entries remain nonpublic. See \#97.

\#35 Replaces — Exact stored filename of a previously accepted received file, matching original Origin and same local area; wildcard, local uploads, unknown/cross-origin targets and conflicting names held as conflicts. Pending uploads shows Approve replacement or Reject. Approval supersedes prior entry without deleting bytes/history; already queued deliveries can finish. Reject leaves previous file unchanged. Only explicitly approved Replaces metadata relayed. Later optional single-target wildcard matching is supported; no arbitrary deletion. See \#98.

Verification — Added test_script/file_echo_relay_probe.php for origin/path/seenby, hop credentials, CRC/SHA, loop checks, stable delivery identity and approved Replaces; updated test_script/binkp_file_echo_test.php fixture. The sysop subsequently passed tic_inbox_test.php, binkp_file_echo_test.php and file_echo_relay_probe.php on the isolated development checkout. Controlled database/migration, production and actual peer interoperability pending; no production, on-air, or live BinkP tests performed. Review the Web Sysop Guide section Downstream file distribution and FileFix and the installation/upgrade docs. Check /var/lib/cm-fido/handshakes.jsonl and the Recent hatch and downstream deliveries display, distinguishing transport M_GOT from remote import/publication.

Remaining scope — The later expansion adds outbound FileFix, retained-receipt legacy recovery and single-target wildcard replacement; see next current checkpoint. Other still-open development is listed separately in TODO.md. The six new acceptance items \#93–98 do not imply unfinished code for the implemented scope; no acceptance pass claimed.

**Scheduled packet BBS forwarding and partner port selection • 06350a91**

Application commit 06350a91ab5042e042f71a678c4ce61720e92d08 implements TODO \#10–12. Retains the existing FBB/B1/B2/MBL session, queue claims, per-partner delivery, BID and reverse-receive handling. No schema change or runtime dependency. Live develop at the start of the preceding forwarding/APRS document-only update was 7c7bf4daf71d259a1dd4fb0d0411b687737eecd1 (the latest application commit); verify the live HEAD again before working.

\#10 Scheduled direct KISS/BPQtoAGW — In Anything Goes BBS → Packet BBS Forwarding, enable the approved partner and FBB blocked mode. Initial C 3 XX9XXX (substitute actual transmit-capable logical RF port and remote callsign) selects direct RF without MAP; put BBS on the next line if required, or C 3 XX9XXX\|BBS. Disable NET/ROM mailbox for direct RF. Allowed times and optional TIMES script bands use WordPress site-local time; forward/reverse intervals and Request reverse are independent. Send-new behavior, terminal reservations, disconnected/listen-only ports and existing beacon pickup remain respected. See \#99.

\#11 VARA HF — The VARA worker uses its existing modem control and connected data stream to run outbound FBB and reverse pickup. Honors BUSY/PENDING, configured VARA interlock groups and terminal use; waits for queued data/modem buffer drain before graceful disconnect. No unsolicited inbound VARA FBB implementation; interactive incoming terminal access remains unchanged. Port 6 in production remains Listen only. Shared KISS/VARA transmitter coordination (#13) remains on hold; use an isolated non-shared setup for controlled verification. See \#100.

\#12 Port selection — C 1 XX9XXX retains direct AX/IP MAP selection; older implicit MAP/NET/ROM scripts continue unchanged. C \<port\> XX9XXX selects enabled configured direct KISS, BPQtoAGW or VARA HF; no fallback to Port 1 for RF selection. Port 2, JS8 and unavailable ports cannot originate FBB. TIMES blocks can choose different ports at different times, subject to partner Allowed times. Status shows the selected port, poll eligibility, last connection and transfer history. FWD QUEUE and interval/flag controls remain available; FWD call NOW remains Port 1 only. See \#101.

Validation — test_script/rf_fbb_schedule_probe.php added (synthetic AX.25 and local socket pair, no modem). The sysop passed ax25_fbb_wire_regression.php at d831bcab and the corrected rf_fbb_schedule_probe.php at bb096dac. Remaining isolated modem conditions, installed AX/IP and scheduled RF push/reverse, modem interoperability, per-partner delivery and actual on-air acceptance are unverified. After authorized installation verify effective cm-fido-axip.service, cm-fido-kiss.service, cm-fido-vara.service and cm-fido-telnet.service invocations as applicable; do not assume a commit is deployed. See INSTALL.md scheduled direct RF mailbox forwarding, Web Sysop Guide, Terminal User Guide, FWD HELP and browser help/packet-forwarding/. Keep partner disabled until authorized to test, and preserve all production settings.

**APRS associated position gating and configurable RF downlink paths • 7c7bf4da**

Application commit 7c7bf4daf71d259a1dd4fb0d0411b687737eecd1 implements TODO \#26–27 using APRS receive history, existing gateway queue, RF eligibility, third-party encapsulation and frame builder. Existing installations default to associated position OFF and blank/direct path. No schema change or new runtime dependency. See Anything Goes BBS → APRS → APRS-IS gateway.

\#26 Associated position — Optional Gate associated sender position after an eligible APRS-IS message. After successful RF transport submission (not proof of reception), a separate lookup uses existing ten-second RF queue pacing and can see a companion APRS-IS position received shortly after the message. Exact sender callsign/SSID; timestamp and reception age checks (30 minutes); compatible compressed/uncompressed position including position-bearing weather; reject standalone positions, objects, unsupported Mic-E and sender-local timestamps, positionless weather, stale/disallowed packets, and recently RF-heard sender or no-longer-eligible recipient. Suppress unchanged coordinates/ambiguity/symbol independently per port for 30 minutes; failed position submission releases the duplicate reservation. APRS-IS filter must supply the position; no automatic Internet request. See \#102.

\#27 Configurable downlink paths — Under APRS-IS RF downlink digipeater paths set per enabled transmit-capable RF port up to eight comma-separated valid RF calls/aliases (e.g., WIDE1-1). Blank direct. Internet/control tokens and repeated-mark syntax invalid. Applies only to outer RF frame of gated messages and associated positions; original third-party encapsulation and loop-prevention header unchanged. Does not expand recipient eligibility or change local station/weather beacons, caller messages or Mail For notices. See \#103.

Validation — test_script/aprs_gateway_regression.php expanded for opt-in/defaults, position age/eligibility, independent paths, queue sequencing, duplicate reservation, failed submissions and recipient/sender changes. The sysop subsequently passed the expanded PHP APRS fixture at d831bcab. Production and on-air acceptance pending; earlier gateway verification does not establish new behavior. After authorized install verify effective cm-fido-aprs-is.service and cm-fido-kiss.service. Review INSTALL.md APRS-IS gateway, Features and Functionality, Web Sysop Guide, browser help/aprs-gateway/ and administrative descriptions. No live APRS-IS contact, TX, deployment or restart was performed.

**Internet mail — shared ISP mailbox and attachments • c5822f81**

Application commit c5822f815199dc9e193479bf843e657e0f680370 implements TODO \#28–29. This was the verified live develop HEAD when the preceding Internet-mail documentation-only update began. Release 0.5.5 remains current; next version unassigned. No new runtime dependencies or service units. No live provider transactions, deployment or service restart were performed.

\#28 Shared inbound ISP mailbox — Anything Goes BBS → Packet Mail → ISP Mail retains dedicated recipient mode and existing legacy environment behavior. Shared mode is opt-in. Choose one provider-authoritative Delivered-To, X-Original-To or Envelope-To header. Provider must remove sender-supplied versions and deliver a separate copy with exactly one authoritative envelope recipient. Map one exact address CALLSIGN per line (e.g., chris@example.org KO4YAW and other@example.org XX9XXX, placeholder). Addresses are case-insensitive; duplicate aliases rejected. Recipients must resolve to approved linked Packet profiles with Permit Email. No To/Cc fallback, no default recipient or fan-out per copy. Unmapped/ambiguous/unapproved copies stay upstream and retry after one hour, with at most five due retries per poll. Do not change a shared mailbox containing pending user mail to dedicated mode. In shared POP collection, the first mapped alias for an authorized sending callsign supplies Reply-To; provider-authorized From is unchanged. See \#104.

Receipt and upgrade behavior — Existing provider credentials, permissions, queue and receipts retained. Additive ISP schema version 2 adds outbox attachment storage and receipt attachment/retry columns, verified by the worker or an authorized submission before use. Previously unsupported retained owner-zero receipts are reconsidered under the expanded decoder; successful receipts remain valid. Provider account/host/port and UIDL scope suppress duplicates. Only confirmed durable local import and receipt permit optional upstream deletion; provider copies kept by default. Record accepted SMTP submission separately from end delivery.

\#29 Expanded attachments — ISP plain text and supported multipart/alternative or multipart/mixed, including named/explicit files with base64, quoted-printable or 7bit/8bit. Up to three files, 1 MiB decoded aggregate, 2 MiB wire, 64 KiB plain body. No partial import of malformed/unsupported MIME; no HTML rendering or OAuth-only provider support. Owner-scoped private database storage, sanitized names, authenticated nonce-protected browser downloads as application/octet-stream, no public catalog or Media Library. Authenticated POP3S reconstructs MIME bytes; authorized SMTP of external mail and browser Personal Mail SMTP:recipient@example.org (normal delivery, blank Home BBS) accept attachments. Terminal SP SMTP: is text-only; RP/reader shows attachment notice. Packet, JS8 and QWK attachment bytes not supported. No malware scanning or automatic execution. Sent or permission-blocked queue entries clear attachment bytes; retry retains bytes and failed records follow existing 30-day cleanup. See \#105.

Verification — Expanded test_script/isp_mail_regression.php fixture for exact route mapping, duplicate/missing envelope headers, dedicated fallback avoidance, nested MIME, limits, safe filenames and binary queue/POP reconstruction. The sysop subsequently passed isp_mail_regression.php and packet_mail_protocol_regression.php at bb096dac. The real MIME encoder boundary was shortened to the decoder’s 70-character maximum; the corrected fixtures verified body and binary attachment round trips, attachment-only mail and the ISP protocol path. Schema upgrade, controlled provider and production tests pending. Use \#104–105; no application testing was performed during this documentation update. Follow INSTALL.md Upstream ISP email gateway, Upgrade-from-Fido-Packet.md, Features-and-Functionality.md, Terminal-User-Guide.md and Web-Sysop-Guide.md. Both READMEs, browser help, terminal help and admin descriptions were updated. After authorized install verify installed revision, cm-fido-isp.timer and its next oneshot cm-fido-isp.service, and the running cm-fido-mail.service and Telnet worker; distinguish source, installed code and effective process. Restore saved configuration after controlled tests.

**Terminal customization and native browser doors • 934e1cfa**

Application commit 934e1cfad0813111ccf2b32e145630449ab0eaeb implements TODO \#43–46. This was the verified live develop HEAD at the start of this documentation-only update. Release 0.5.5 remains current; next version unassigned. No schema change, new runtime dependency, deployment, ZIP build, worker restart or production changes occurred. Existing menu hierarchy, caller preferences, screen options and door cards remain intact.

\#43 Custom menu trees — Anything Goes BBS → Terminal Screens → Custom menu trees and caller profiles. Disabled by default; the editor seeds the existing Node actions. Create named menus, drag entry handles/menu links between menus to move or reorder, or use Up/Down and Move to end. Entry labels, unique letter shortcuts, help, access visibility, native command/context, submenu target and registered door ID are configurable. Native contexts: Node, Packet, FidoNet, Files and Doors. A selected native command runs through the original dispatcher after its context opens; never feed it into authentication or a draft. Invalid links, cycles, duplicate shortcuts and multi-command controls are rejected. Number/letter selection, MENU, MENU ROOT, BACK, HELP MENU and MENU OFF; RF remains text. Existing specialized menus and permissions remain authoritative. See \#106.

\#44 Caller-specific menus — Ordered first-match rules choose a root based on blank/all callers or exact wp:ID / packet:ID, access (any, guest, pending, approved, verified, sysop) and transport (any, Telnet, SSH, web, RF). No match or disabled tree retains built-in navigation. Entry visibility is presentation, not authorization; native dispatch and door eligibility still apply. Recheck current root, paths, eligible entries and stale selections before executing. Preserve Expert/help and command-only preferences. See \#107.

\#45 ANSI editor — In Terminal Screens, Edit ANSI artwork on built-in and saved custom menu cards loads the existing upload or bundled 80×25 CP437 artwork. Text/draw/erase, lines/boxes/fill, foreground/background palette, CP437 block/line characters, cursor, undo/redo, clear and fixed-width placeholders such as {CALLER_NAME:20}. Apply artwork stages bytes and bundled coordinates; Save screen validates the existing \<=32 KiB display-only ANSI format. The existing import/export, preview, restore bundled artwork and per-screen options remain. Reserve live menu/navigation/prompt rectangles. Normalizes to static cells; not animation or arbitrary ANSI escapes. Login artwork still uses the existing Terminal Settings upload. See \#108.

\#46 Native browser doors — Existing Tic-Tac-Toe opt-in, key filter and state remain separate and unchanged. For other trusted native Standard I/O or Usurper launchers, enable Browser Door Access and separately Confirm this native door is suitable for browser keyboard/ANSI operation. An old opt-in alone does not activate other doors; changes to a previously confirmed executable, launcher, arguments, mode or encoding clear confirmation. Verified caller, enabled card and display-mode checks remain. General browser mode supports printable input, Enter, Backspace, Tab, Escape, navigation keys and a bounded 80×25 ANSI cursor/erase/color subset. It reuses the existing native worker, private DOOR32.SYS, owner/slot locks, time limits and cleanup. It is not full terminal emulation, PTY, binary transfer or DOS support. Verify each candidate before enabling; no Bowling Solitaire changes. See \#109.

Verification — During implementation node --check assets/cm-fido-menu-editor.js and node --check assets/cm-fido-web-terminal.js passed. Eight simulated DOM/keyboard checks passed via test_script/menu_browser_mock.cjs: tree enablement, cross-menu drag/drop, profile creation, CP437 edit/undo/redo/staging, bundled coordinates, general cursor overwrite, keyboard bytes and legacy filter. The sysop subsequently passed menu_tree_regression.php and terminal_caller_regression.php at d831bcab, terminal_door_regression.php at bb096dac, and terminal_screen_regression.php at 38397d3a (317 checks). The synthetic door test exercised a local native process and cleanup; installed/browser launch and actual browser acceptance are still pending. The attempted headless Chromium fixture could not launch (missing /usr/lib/chromium/chromium, exit 127); no actual browser acceptance or live door session occurred. Follow \#106–109 without rerunning the passed simulated checks unnecessarily. Both READMEs, user/sysop guides, INSTALL.md, Upgrade-from-Fido-Packet.md, feature list, terminal/browser help, admin descriptions and TODO.md were updated in the application commit. After an authorized install verify source, installed plugin, effective Telnet/SSH/browser terminal workers and refreshed browser assets separately. Do not assume code is installed or a worker restarted.

## December 22–23 offline and production checkpoint

Sysop-reported offline verification, December 22, 2026 (Mountain time; December 23 UTC): all 16 requested PHP regression scripts passed across the three successive develop checkpoints below. PHP lint of the original development checkout reported no syntax errors before these fixes; no separate full lint rerun after the fixes was reported. Do not rerun the completed fixtures unless a correction directly affects them.

Initial checkout d831bcab — 10 passed: qwk_terminal_upload_probe.php, qwk_codec_probe.php, terminal_download_probe.php, tic_inbox_test.php, binkp_file_echo_test.php, file_echo_relay_probe.php, ax25_fbb_wire_regression.php, aprs_gateway_regression.php, menu_tree_regression.php, terminal_caller_regression.php.

Corrected checkout bb096dac — 5 passed: js8_microblog_receive_regression.php, rf_fbb_schedule_probe.php, isp_mail_regression.php, packet_mail_protocol_regression.php, terminal_door_regression.php.

Final checkout 38397d3a — terminal_screen_regression.php passed all 317 checks, including CP437 authenticated login. All scripts were run using php test_script/\<filename\> from /home/cmoln/cmoln/code/cm_fido on the test laptop, not the installed plugin. The 16 passes are cumulative, not a full rerun at the final commit.

Corrections committed on develop: bb096dacb64464a4581f814170cb2581a23d3b2d fixed a genuine ISP MIME boundary round-trip problem in worker/class-cm-fido-mail-wire.php and stale regression fixtures (missing JS8 settings/queue dependencies, physical KISS fixture parameters, ISP protocol codec, DEBUG display expectations, file-visit and door test initialization). 38397d3a591c10d135c1f33bbe1a34faa1de7d0b isolated the CP437 authenticated-login test from a saved ASCII preference. The SQLite3 CLI extension was installed on the test laptop for the microblog fixture; no new plugin runtime dependency. No application change in the final fixture-only commit. Initial failures are resolved; final results above supersede the earlier unrun/blocked PHP status.

The sysop confirms production installation of 38397d3a591c10d135c1f33bbe1a34faa1de7d0b. Host output and the update journal confirm a successful automatic replacement restart at 21:01:21 MST on December 22, 2026: APRS-IS, AX/IP, BinkP, JS8, KISS, NNTP and Telnet all started together, use the installed plugin path and were running with zero automatic restarts. VARA and mail remained stopped; the ISP timer remained active and its 21:15:07 run succeeded. Exact installed/running build identifiers still require comparison in Worker Status; schema, browser, functional and on-air acceptance remain pending. No further restart is required on this evidence. Source: sysop-provided production output of scripts/fido-worker-status.sh, systemctl show and journalctl -u cm-fido-worker-update.service. PIDs at verification: APRS-IS 805999, AX/IP 806003, BinkP 806004, JS8 806013, KISS 806014, NNTP 806005, Telnet 806006. The watcher logged the seven-unit restart and successful completion at the same time; no restart was performed by the assistant. The ISP timer was active/waiting but disabled for boot; no settings were changed. See checklist \#9 for the remaining distinct version-changing and failed-install cases.

The companion checklist retains \#37 browser and Plugin Check, \#75–85 JS8 and \#86–109 installed and controlled-peer checks. These December 22–23 offline runs predate the `0.6.0` audit, tag and later forwarding evidence recorded above.

## Expanded file-echo, terminal transfer and QWK scope — installation not yet reported

Authorized and implemented in the current follow-up: \#31 legacy TIC recovery from unique authenticated retained receipt matching original file ID, link, CRC, exact SHA-derived object and stored filename, optionally queueing eligible downlinks explicitly; no invented provenance or automatic replay. \#32 outbound FileFix panel with separately configured credential placeholder resolved at wire generation and direct existing netmail queue. \#35 opt-in safe basename glob Replaces only for a unique same-origin received file within the same area, revalidated at explicit approval, preserving bytes and history. No remote deletion.

\#36/#40 share the new PHP ZMODEM single-file receiver alongside default YMODEM: UPLOAD ZMODEM area-id description or QWK UPLOAD ZMODEM. It validates headers/subpacket CRC, declared size, exact offset, safe names, bounded temporary stream, cancellation and ZFIN/OO, using existing moderation/import gates. \#38 adds bounded ordinary TAR, TAR.GZ/TGZ with existing zlib, TAR.BZ2/TBZ2 with existing bzip2 filter, without extraction or external tools. The final follow-up adds those formats; see next checkpoint.

\#41 new private REP in conference 0 with empty/zero reference and explicit destination: base callsign, CALL@route, CALL@JS8, SMTP plus TO: email line, or FTN plus ADDRESS: FTN-address and TO: name lines. Existing online validation/queue paths and per-reply deduplication apply. Referenced ISP and JS8 pickup replies use stored sender; no RF directly from importer, no Packet fallback. The final follow-up adds NetMail inbox export and referenced replies.

\#42 hourly WordPress Cron node polling opt-in via auto_poll true. Manual default, stale callback rechecks configuration, prior uncertain POST blocks auto resend until sysop verifies and explicitly authorizes manual retry. Last automatic result shown. Synchronet read-only reference reviewed: web/root/qwk.ssjs and exec/qnet-http.js at c067965619b50668735d5edcc363485b7ca3f8c2. The final follow-up implements those exchanges as described below. No new service, required runtime dependency, or database migration.

Verification at the earlier implementation checkpoint: the executor lacked PHP CLI and its attempted probe exited 127. The subsequent sysop-reported passes at 143e2536 below supersede that blocked status. Prior production installation/worker restart applies to 38397d3a. At that earlier checkpoint no newer plugin installation or restart had been confirmed; see the later 25472220 installation. No live peer or RF tests were initiated.

## Final expanded archive, private QWK and QWKnet follow-up — pending acceptance

Baseline verified on develop 143e2536c648fce3b4ea3d1d18420eb7ffca2149. User confirmed PASS for five offline commands on that checkout: php test_script/expanded_transfer_probe.php; php test_script/file_echo_relay_probe.php; php test_script/tic_inbox_test.php; php test_script/qwk_codec_probe.php; php test_script/qwk_terminal_upload_probe.php. No installation of that revision or later code is inferred.

\#38: optional libarchive-tools explicitly authorized; Debian/Ubuntu sudo apt install libarchive-tools. Web and CLI PHP need proc_open for fixed argv /usr/bin/bsdtar -tvf - with validated open input, C locale, timeout and output/entry limits; no extraction. Additional TAR.XZ/TXZ, 7z, RAR, LHA/LZH and extended TAR; PHP ARJ basic/extended CRC metadata parser. Earlier ZIP/TAR listing paths retained. Test actual format and decoder acceptance.

\#41: verified linked callers can opt into private FTN NetMail even with Packet disabled. Owned unread NetMail export and acknowledgment use existing recipient predicates/read marks, reserved classic reference numbers above 8000000, fail-closed ambiguity checks and exact FTN receipt namespace. Reply to confirmed original owner-scoped reference uses stored origin, sender and original MSGID with ordinary queue, no new routing. Classic QWK number bounds remain.

\#42: independent opt-in hub at HTTPS /qwk.ssjs with per-node credentials and maps, GET retained packet, POST REP and matching length acknowledgment. Public hub redistribution across mapped nodes preserves remote identity and VIA; no FTN bridging. Optional per-peer utf8, private_users, exchange_files and exchange_votes; UTF-8 HEADERS.DAT and QWKE; owner-scoped private peer mail via profile page, explicit admin file exchange and Synchronet poll/vote/close event exchange with VOTING.DAT and bounded durable queue, including explicit allowlisted private hub transit and opt-in voting relay across matching mapped areas; not a local voting tally engine or arbitrary private relay. No new systemd service. Reference Synchronet c067965619b50668735d5edcc363485b7ca3f8c2: qwk.ssjs, qnet-http.js, msgtoqwk.cpp, qwktomsg.cpp, qwk.cpp, un_rep.cpp and un_qwk.cpp.

Sysop-reported on ea768dc03d4d915b498115a7d9eae05e04ea9e9d (development laptop /home/cmoln/cmoln/code/cm_fido): 14 of 14 changed PHP files passed syntax validation using git diff --name-only --diff-filter=AM 143e2536 ea768dc0 -- '\*.php' piped to php -l for each file. This is changed-file lint, not a fresh full-tree lint.

All four targeted offline scripts passed: php test_script/expanded_transfer_probe.php (expanded transfers, FileFix, libarchive listing and archive metadata); php test_script/qwk_codec_probe.php (classic QWK and extended federation codec); php test_script/qwknet_exchange_probe.php (owner, file and relay checks); php test_script/qwk_terminal_upload_probe.php (terminal REP and caller-file receiver). No failures or skips were reported. Earlier successes were on their respective commits, not a comprehensive rerun on this revision.

The sysop confirms libarchive-tools is installed on production. The laptop apt output reported 3.8.5-1ubuntu2.4 already installed; the production package version, actual /usr/bin/bsdtar execution and proc_open permissions for web PHP and CLI workers are not yet verified. At that checkpoint the 38397d3a installation/restart was confirmed; ea768dc installation/restart was not separately reported. The newer 25472220 installation and AX/IP evidence are recorded below. No new systemd service is required. No live connections, RF transmissions or production functional acceptance are established by the offline results.

Continue with the companion checklist: \#86–88 QWK transfer/private mail/isolated HTTPS hub and controlled interoperability; \#89–92 caller files including actual archive formats and installed runtime; \#93–98 FidoNet file-echo policies/FileFix/rescan/transit/Replaces; all earlier open JS8, forwarding, APRS, ISP, terminal and door cases remain pending. Do not repeat completed offline fixtures unnecessarily. No version change; remaining unrelated development stays in TODO.md.

## Forwarding reliability and diagnostic follow-up — offline passed; Port 1 production partial

Read-only comparison: 0.5.0 tag e843f0c54ec471789c8210789f79193113bc287c through develop ecdd4e03b1b45a7fc7cee5ae342a07bd1e703210 found no functional Port 1 AX.25/UDP, NET/ROM, or FBB negotiation regression. KC2NJV-8 and -11 direct connection exhaustion, WW2HCA-7 incompatible SID, KE0GB-7 intermittent timeout and N2MH-7 timeout remain partner-specific investigations, not established application defects. Manual C 1 can select NET/ROM first. Some failures predate the December 22 21:01 MST restart.

December 22–23 MST sysop journal analysis: 501 mailbox-ready events, 473 reverse FQ, six inbound N2NOV-7 bulletins stored/tossed, four outbound KO4YAW-15 messages accepted, one duplicate BID rejected. Individual outbound BIDs not recorded, so do not assert the same bulletins were redistributed. No physical KISS or VARA HF acceptance. This predates the 25472220 installation; distinguish source and installed/running workers.

Authorized implementation: default 300-second per-peer, per-worker-port outbound failure cooldown applies to automatic forward/reverse polling, queued sends and RF Mail For pickup, including empty polls. No partner card edits, schema, new services or dependencies. Explicit Port 1 FWD call NOW can override once, subject to Allowed times and reservations. Cooldown is in-memory and clears on restart; legacy queued retry can also apply. Disconnected failed RF link cleanup releases stale reservations. The same B1/B2 negotiation remains unchanged. New failure diagnostics: phase, port, transport, remote_sid_received, payload_sent; SID rejection includes bounded remote_sid, sid_reason and local flags; timeout includes timeout_seconds and elapsed_seconds. Card shows cooldown/next poll, Port 1 diagnostic panel displays bounded metadata.

Sysop-reported December 23, 2026 on the development laptop (/home/cmoln/cmoln/code/cm_fido), develop 25472220788525a3372764269a08bb6969d316a3: all seven changed PHP files passed php -l (git diff --name-only --diff-filter=AM ecdd4e03 25472220 -- '\*.php' piped to php -l); php test_script/rf_fbb_schedule_probe.php passed all 34 checks, including KISS/VARA simulation, empty polls, forward/reverse/queued and Mail For admission, per-peer isolation, expiry, one-shot manual override with reservations, RF cleanup, SID reason codes, B1 compatibility and timeout metadata. No failures or skips. This supersedes the executor PHP-unavailable result for this fixture; no full-tree lint or comprehensive regression rerun.

The sysop reported production installation of 25472220 on December 23. The post-install AX/IP journal (PID 992075, 07:49:43–07:57:33 MST / 14:49:43–14:57:33 UTC) confirms the new code is running on Port 1. All five connection_retry_backoff records advertised 300 seconds and retry_at exactly five minutes after failure. KC2NJV-8 failed 07:50:29, eligible 07:55:29, started 07:55:30 (301 s; queued mail and reverse poll due); WW2HCA-7 failed 07:52:04, eligible 07:57:04, started 07:57:07 (303 s). The three later deadlines were outside the excerpt. KO4YAW-15 reached mailbox-ready four times and KE0GB-7 once; other peers continued during cooldown. Mailbox-ready is not confirmed delivery. No exact installed/running hashes for all workers or KISS/VARA restarts were supplied.

Observed diagnostics: KC2NJV-8 session_timeout in connecting, AX.25, Port 1, no SID or payload, 120 s threshold / 122 s elapsed. KE0GB-7 timeout in waiting_prompt, no SID or payload, 120/122 s; it had a successful mailbox negotiation earlier. WW2HCA-7 returned BPQ-6.0.23.1-IHJM\$ over NET/ROM in waiting_prompt, SID received, no payload, local allow_binary/use_b1/use_b2 true, sid_reason remote_fbb_capability_missing. The advertised SID lacked FBB F and binary B flags in that session; negotiateMode correctly rejected it. These data support partner-specific investigation, not a proven remote configuration fault or code regression. Do not change B1/B2 or MAP settings without further evidence. N2MH-7 subsequently logged two connecting timeouts; KC2NJV-11 remains unresolved.

Extended Port 1 production journal, December 23, 2026: same AX/IP PID 992075 after the 07:48:24 MST plugin restart. The detailed FBB filter through 09:25:17 MST (16:25:17 UTC) shows 111 starts, 72 mailbox-ready, 66 reverse FQ, 40 failures. All 40 backoff records specify 300 s. Of 36 observed retries, KC2NJV-8 (13) waited 301–302 s, WW2HCA-7 (18) 300–308 s, KE0GB-7 (4) 300–302 s and N2MH-7 (1) 58 min; no early retry. KO4YAW-15 completed 48 reverse polls; KE0GB-7 and N2NOV-7 also negotiated and completed reverse polls. No RF acceptance.

Later delivery filter through 14:37:09 MST (21:37:09 UTC) confirms 292 mailbox-ready events (KO4YAW-15 201, KE0GB-7 64, N2NOV-7 27); 58 starts with queued mail to KC2NJV-8 without a mailbox-ready event (attempts, not distinct messages). N2NOV-7 sent three B1/FA bulletins, each decoded, committed and tossed: 20:28:24 UTC BID 26974_F6BVP, LINUX \#1; 20:29:25 UTC BID 21038_IR0AAB, LINUX \#2; 21:35:32 UTC BID NS0OE2XZR025, APRS \#2. Three outbound message_finished records with result forwarded to KO4YAW-15 at 20:29:46, 20:31:49 and 21:37:09 UTC establish actual outbound delivery as reported by the local FBB protocol. Outbound BIDs and remote mailbox receipts were not recorded, so individual bulletin redistribution correlation remains unverified. No physical KISS or VARA HF acceptance.

Historical duplicate BID warning: N2NOV-7 reoffered 26974_F6BVP at 20:29:24 UTC; packet_fbb_duplicate_rejected (duplicate_bid) was logged, followed at 20:29:47 UTC by a WordPress database error: Duplicate entry '26974_F6BVP' for key 'PRIMARY' on INSERT into wpsr_cm_fido_packet_message_bids (type B, storage incoming, state receiving). The unique key prevented a duplicate row; subsequent forwarding succeeded. Cause identified and corrected in development; offline wire regression subsequently passed at 2787689; installed validation remains pending. No production data changes.

Read-only comparison established the reservation cause: reserveBid() made the INSERT before looking up the existing BID, then classified the duplicate using the ledger row. The failed SQL values were timestamped 20:29:24 UTC, matching proposal rejection, not the 20:29:47 PHP journal arrival. Syslog and PHP output use different paths; delayed emission is plausible but not independently verified. Identical reservation function at tag 0.5.0, installed 25472220 and develop 5c5628f0. No evidence of a second stored message; no recent forwarding regression established.

Implemented in db49553a091d12142cd9133a0edd232cfd82f055: FBB FA/FB, B2 FC and MBL share a lookup-first reserveBid() across AX/IP, NET/ROM, KISS and connected VARA. The unique primary key still arbitrates concurrent inserts; narrowly scoped wpdb suppress_errors(true) around the INSERT is restored in finally. A confirmed duplicate-key collision is classified by the current ledger state; an unknown/unconfirmed collision or other failure defers and logs packet_fbb_bid_reservation_error (peer, BID, type, stage, database_error). Existing completed states reject, receiving defers, new keys reserve; no schema, config, dependency or worker service changes. No ledger rows altered on production. No raw SQL logged from the suppressed insertion; genuine failures remain visible. The existing wire responses are unchanged.

Duplicate BID wire regression subsequently passed on the sysop’s offline develop checkout 2787689. FA, FC and MBL rejection/deferral, reservations, competing committed/receiving BIDs, error suppression restoration, genuine error diagnostics, mixed proposals and storage/relay assertions passed. Earlier executor PHP-unavailable status is superseded for the wire test; changed-file lint on 2787689 passed 14/14, but separate lint of all original db49553a files was not reported. Installed duplicate rejection and actual remote delivery remain unverified.

Remaining \#110: Verify source/installed/running identifiers and AX/IP/KISS/VARA status. Port 1 actual delivery is confirmed; verify specific outbound BID/remote mailbox receipt correlation and complete any unreported original changed-file lint, then verify clean duplicate rejection on an authorized installed revision; no production data changes. Verify administrative cooldown/next poll, optional Port 1 recent-diagnostics panel with diagnostics-enabled MAP and authorized manual FWD call NOW override (Allowed times/reservations still apply). Controlled KISS/BPQtoAGW and VARA HF cooldown, RF Mail For, reservation release, queued-message retention and actual physical-port transfers remain pending. Do not repeat passed offline, Port 1 delivery, automatic backoff or SID/timeout cases unless directly affected. No live actions without authorization.

## Door control-key security follow-up — offline passed; installed acceptance pending

Door security application commit 30ef7fd9167175bde1619f3e0b998aff454f9109: the shared child-input boundary discards non-game C0 bytes (including Ctrl+C, Ctrl+D, Ctrl+Z, Ctrl+\\ and flow controls), preserving printable input, Backspace, Tab, Enter, Escape, Delete and navigation; fragmented Telnet IP/BRK/AO is ignored during doors. SSH bridge disables terminal-generated signals, extended processing and software flow control and restores the prior terminal mode on normal exit; existing forced-command bridge and private pipes, no intermediate shell/PTY, remain. Existing cards and state preserved, no new dependencies. This is input hardening, not an OS sandbox; keep unsafe third-party doors disabled. Bowling Solitaire remains disabled and its cards, wrappers and saved state untouched.

Offline verification at 30ef7fd9: two isolated PTY checks exercised stty flags, seven control-key bytes delivered as bytes rather than terminal actions, and restoration of terminal settings. Sysop reported 6/6 changed-file PHP lint (git diff --name-only --diff-filter=AM ff1c2a62 30ef7fd9 -- '\*.php' piped to php -l) and 203/203 PASS from php test_script/terminal_door_regression.php on /home/cmoln/cmoln/code/cm_fido, including its dependent display checks, all C0 filtering, mixed chunks/CRLF/UTF-8/navigation, closed input, fragmented Telnet commands, private drop files, normal exit, disconnect cleanup and argument-vector launch. No failures or PHP errors reported. No full-tree lint, live door acceptance or production installation of 30ef7fd9 reported.

Remaining \#109: after authorized installation verify applicable terminal-serving workers and reconnect SSH. Use controlled trusted doors only, test interrupt/suspend/EOF/quit/flow controls and Telnet commands, normal play, graceful exit, disconnect/time-limit/revocation cleanup and absence of shell access across Telnet, SSH and compatible browser. Keep Bowling Solitaire disabled. No production door validation or deployment on this evidence; do not repeat the 203 passed offline checks unless directly affected.

## JS8Net resumed — receive integration and card conversion

- Application 652cf6a48c55d8a1499fc5ecd2245b6958649b34. Verified base a7e07c3f. Port 8 configured for JS8Net 192.168.2.200:18081 (/ws); sysop disabled Port 7 JS8Call. No remote API connection or production changes performed. Common RF backend contract and passive receive trait preserve JS8Call observation logic and existing TX worker dispatch. JS8Net decoded frames, rig/PTT diagnostics, UTC slots, contiguous first/last assembly with offset drift and bounded buffers, archive policy, Console, map, hearing and group observations implemented. History replay ignored. No verified directed message or POST storage: JS8Net's upstream bridge at 5019ceb2 discards original varicode class and exposes text/first-last-data bits, not a checksum-validated directed envelope. Never synthesize EOT for mail/microblog. At this historical checkpoint \#7D/#7E were pending; BBS JS8Modem Phase 7 is now implemented separately below. \#8 further JS8Net work paused, current passive implementation retained; \#13 unchanged.

- Port conversion retains saved JS8 policy and prior intended Listen only setting; JS8Net forces receive-only and strips endpoint attestation. Returning to JS8Call restores preferences, leaves inbound relay inactive, and presents saved desired settings for renewed BBS/native-relay confirmation. No schema, new worker or plugin runtime dependency. JS8Call TX/queue, ACK, ownership and native AUTO logic unchanged. Sysop subsequently verified checkout 91625f29ee614e0c5f3466b9f54380e97571548f on /home/cmoln/cmoln/code/cm_fido: 11/11 changed PHP lint (git diff --name-only --diff-filter=AM a7e07c3f 652cf6a4 -- '\*.php' piped to php -l) and php test_script/js8_microblog_receive_regression.php: PASS 82 microblog receive and publish checks. Earlier executor PHP-unavailable attempts superseded for this scope only. \#111 retains production and on-air acceptance. No installation or worker restart of this build reported.

## JS8Modem — Phase 7 BBS integration and acceptance

Decision: do not expand or fork JS8Net. Retain the tested passive adapter and full JS8Call behavior. Standalone GPL-3.0 JS8Modem is built on pinned upstream JS8Core, with a Dire Wolf-style modem/application boundary. JS8Modem owns frame classification, assembly, integrity, modem TX and hardware; BBS owns mailbox, routing, relays, group mail, microblog, automatic replies and user policy. Reference repository https://github.com/cmolnar65/JS8Modem; integration API reference https://github.com/cmolnar65/JS8Modem/blob/39e7c0d9648e5ddcac2a9c0b88ea2dd39deda020/docs/API.md. Treat upstream as read-only; verify live HEAD before new integration work.

JS8Modem Phase 7 is implemented in BBS develop (latest speed-control application checkpoint 5a0bef0c32473fac766d76cf1e7631de9dbe2dcd; adapter follow-up 2787689). Existing JS8Call and passive JS8Net drivers remain. The PHP worker uses authenticated newline-delimited JSON API v1, capability discovery, verified RX mask and subscription, correlation, TX queue/lifecycle, cancellation and loss recovery. Existing port preferences are preserved; JS8Modem SPEED selects BBS TX Normal/A, Fast/B or Slow/E, while all three RX modes remain active. Default TX Normal at worker start; preference persists across reconnect. No new BBS service or upstream change.

Historical JS8Modem API checkpoint: later BBS changes added handling of specifically marked complete checksum-less observations and heartbeat replies under existing policy, without treating those observations as checksum-verified messages. Do not apply the earlier blanket rule that all RX.INCOMPLETE events are ineligible for automatic handling. Verify current source, port settings and authorization before changing behavior. TX.QUEUED is queue acceptance, TX.START is modulation start and TX.END is modem completion, not remote reception. Unknown transmit outcomes require reconciliation rather than automatic replay.

Historical Port 7 endpoint and audio snapshot: earlier JS8Modem testing used 127.0.0.1:18083 via an SSH tunnel and a private API token. The hardware and ALSA card notes in earlier checkpoints may no longer be current; do not assume a radio, audio card, endpoint or token. Verify present station configuration with the sysop when relevant. Do not record secrets.

Sysop-reported offline results, develop 278768937cd0ee7dc2f925ecc0e98e535fc2abc8: 14/14 changed PHP syntax checks passed; 8 of 12 regression scripts passed (ax25_fbb_wire_regression.php, axip_forwarding_queue_batch.php, js8_band_regression.php, js8_group_console_regression.php, js8_heartbeat_monitor_regression.php, js8_local_pickup_regression.php, js8_rx_protection_regression.php and js8modem_api_regression.php). JS8Modem API fixture passed all 59 checks: token/authentication, correlation, capability and full RX mask discovery, independent TX speed, verified directed receive gating, TX lifecycle, cancellation, reconnect uncertainty and fail-closed behavior.

Develop 48934f57e9ad7eb1bf7b28b4443ddb2d8f736f32 corrected four stale expectations and missing archive fixture support without application changes. Sysop confirms all five targeted offline scripts passed: php test_script/js8_mail_bulletins_regression.php; php test_script/js8_radio_control_regression.php; php test_script/packet_bulletin_navigation_regression.php; php test_script/radio_archive_regression.php; php test_script/js8_group_console_regression.php. The group console rerun verifies integrity-checked private message archive records and unconfirmed TX submission status. Together with the prior eight passes this closes all 12 distinct requested regression scripts across the two revisions (group console counted once). No separate final lint count or stderr transcript was supplied for the five-script run. Do not repeat passed tests unnecessarily.

December 24, 2026: BBS develop 7f271ca198f2cd87b93a1ed27059b9ec7c12d3d2 labels structurally complete RX.INCOMPLETE without message-level checksum “complete, unverified”; genuinely incomplete/inconsistent events retain “incomplete or unverified”. These are observations only, not verified directed messages or authorization for BBS mailbox, relay, microblog, automatic replies or delivery confirmation. JS8/radio-activity documentation updated. Adapter fixture passed 65 checks under PHP 8.4 WebAssembly with in-memory changes to the CLI guard and timestamp; native PHP was not run there. Sysop deployed and observed worker restarts and live heartbeat SNR reports with complete, unverified label: K4CTF: N2PPI HEARTBEAT SNR -22 and KD9ROL: N2PPI HEARTBEAT SNR -11.

BBS develop e0a25f4f9bfcb37fae83f366da0b655b534e746d routes js8modem monitor snapshots through the same JS8 state directory as JS8Call and JS8Net. Existing shared JS8 Console, no new console; “JS8Modem observation” becomes “RX OBS” in the console to retain SNR and complete/unverified label at 80 columns. Terminal display regression passed 177 checks under PHP 8.4 WebAssembly, including monitor paths for JS8Call, JS8Net, JS8Modem, VARA, KISS and AGW; receive display for all three JS8 drivers, with DEBUG OFF and SHOWHB OFF checks for JS8Call/JS8Net. Native PHP and live JS8Call/JS8Net hardware were not tested in this run. Relevant JS8 docs updated. Sysop confirms shared JS8 Console receive display now works in production; exact installed/running hashes and log excerpts for this last deployment were not supplied.

Separate JS8Modem develop: sysop installed 53262a3 (ALSA capture startup and recoverable PTT abort) and 40a0547 (preserve directed SNR report in observation fields, distinguish reported_snr_db from local snr_db). Logs after recovery show ALSA capture buffers, PTT on, non-silent TX audio, TX.END and PTT off for a heartbeat; sysop also reports transmit from existing JS8 Console. Actual RF reception by a remote station and full TX mode/lifecycle acceptance remain unverified. Live BBS heartbeat SNR observations confirm the reported SNR display. No JS8Core changes. Treat modem revisions as reported installation checkpoints, not assumed live HEAD.

Remaining \#112: confirm exact installed/running revisions, settings retention and safe card reversibility, status/control/full RX mask and independent TX speed, all-mode receive and remote decode, native PHP affected-fixture follow-up if needed, verified directed application processing and negative receive gating, map/hearing/archive and delivery correlation, TX cancellation/error/hold/reconnect and no automatic replay. Live JS8Call and JS8Net shared Console display compatibility remains open; \#111 passive JS8Net acceptance likewise remains. No retransmission, live testing or restart without explicit authorization. API v1 capability limits remain unsupported, not tests to mark passed.

## Where to resume

Use [Next verification](#next-verification) and the [development TODO](TODO.md). For current source and acceptance status, use the opening sections of this handoff. Dated observations apply to their named checkpoints.
