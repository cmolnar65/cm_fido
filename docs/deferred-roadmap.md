# Deferred and temporarily skipped work

This file records features that are intentionally incomplete or on hold. Update their status here when work resumes so the current scope is clear across development sessions.

## Doors in the web terminal

The browser Node menu and `DOORS` support the bundled Tic-Tac-Toe game through the existing door card's opt-in **Browser Door Access** setting. The sysop confirmed that the game launches from the web menu. The browser ANSI reader accepts single-key input, and terminal door exit clears the display before returning to Doors. General native browser door support is implemented behind separate per-door compatibility confirmation. Controlled acceptance remains pending for each candidate native stdio/Usurper door: cursor-addressed ANSI, printable/navigation keys, safe exit, access revocation, timeout and disconnect cleanup. Full terminal emulation and DOS expansion are outside this implementation.

## Onward FBB forwarding — live verification pending

Newly received bulletins can be queued for matching downstream cards with **Forward received bulletins** enabled. On December 28, the station journal recorded successful forwarding of the locally posted `TEST` bulletin `CMY45S1MB041` to `KO4YAW-15` and `K0WL-7`. To close onward forwarding acceptance, correlate a received bulletin with delivery to two downstream feeds, independent acknowledgments and routing-history loop prevention. [Installed-station forwarding checkpoint](development/Anything_Goes_BBS_Development_Handoff_058.md#installed-station-forwarding-checkpoint)

## Housekeeping verification and future policies

Database housekeeping and file retention are implemented. Production verification is pending for expiry of a stale partner delivery, preservation of other feeds and in-flight claims, and safe cleanup on both mail systems. Verify unresolved NTS expiration with and without a sender notice, retention when the notice cannot be queued, and one-time overdue Packet Personal Mail notices.

## Other deferred packet-mail work

- **KISS mail and routing:** Direct AX.25 terminal links, optional KISS UI operations, Mail For reverse pickup and scheduled direct FBB forwarding are implemented. Opt-in classic NET/ROM uses channel-local NODES, routing and outbound connections. The outbound table includes the home station and at most the configured number of eligible learned routes, with a default cap of 25. Verify modem, peer and YAPP download interoperability on a controlled link. See [KISS NET/ROM setup](INSTALL.md#optional-netrom-over-kiss).
- **NTS handling:** Private operator review, local disposition, and opt-in FBB push/pickup are implemented. Verify classic, B1, and B2 against LinBPQ before production use. Verify deadline alerts, alternate-net handoff, and linked service-radiogram review on the deployed build.
- **Winlink mailbox polling:** Per-account polling, durable restart offsets, outbound B2F, and opt-in redirect policies are implemented. Verify them against an authorized Winlink endpoint.
- **Winlink gateway:** Direct Telnet and verified-MAP AX.25 CMS bridging, connection-failure relay fallback, and outbound Relay SYNC are implemented for authorized interoperability testing.
- **Reverse RMS Relay SYNC reconciliation:** Defer receiving Relay-side updates and reconciling message state by MID. Verify retry and duplicate handling after connectivity returns.
- **Native radio-only Winlink Hybrid operation:** Defer native HF forwarding and Message Pickup Station routing until an approved third-party interoperability path is available. Use an authorized external RMS Relay for outage operation.

## APRS and Internet mail verification

- **APRS iGate:** Prior gateway verification is complete. Optional associated sender position gating and configurable per-port RF downlink paths are implemented. Controlled production/RF acceptance of the enhancements remains pending.
- **Mail For:** Verify RF reverse pickup from a KISS-port beacon and confirm that APRS new-mail notices remain independent of BPQ Mail For polling.
- **POP3S and SMTP:** Verify live TLS authentication, retrieval and deletion with a client, and submission through the packet outbox.
- **Upstream ISP mail:** Dedicated and shared POP3S routing and Internet-mail MIME attachments are implemented. The ISP and Packet mail protocol regressions are part of the disposable suite. Installed acceptance still covers the additive schema upgrade, a controlled provider mailbox with two mapped recipients and unmatched/ambiguous copies, repeat UIDLs and confirmed deletion, browser owner isolation, binary POP3S/SMTP round trips, limits, and provider submission outcomes. No provider or production testing has yet been performed for these changes.

## Native JNOS Convers federation — live verification

The independent Convers worker implements outbound TCP host links, topic mapping, remote presence, public and directed messaging, reconnect cleanup and link status. The optional BPQ Chat bridge has bounded echo suppression. See [peer setup](INSTALL.md#optional-convers-peer-links) and [implementation status](development/TODO.md#4-jnos-convers-integration).

Test one controlled JNOS peer and one mapped topic first. Check join, leave, directed delivery and reconnect cleanup before enabling a bridge. Confirm that a bridged message crosses once and that a lost link removes stale users. Include `cm-fido-convers.service` when comparing the running workers with the installed restart helper.

## BPQ IPv4 gateway

Static IPv4 host routes over direct AX.25 datagrams on Port 1 are implemented for lab verification. See the [installation guide](INSTALL.md#optional-bpq-ipv4-gateway-on-port-1). Host-to-host interoperability remains to be verified live. Dynamic AX.25 ARP, connected-mode IPv4, IPv4 prefix transit, AMPRNet IP-in-IP (`44ENCAP`), and SNMP remain deferred.

[LinBPQ gateway source](https://github.com/g8bpq/linbpq/blob/228047d76f410e13a564fb00787516f69b96ff44/IPCode.c)

## VARA HF forwarding and live interoperability

Verify bidirectional terminal traffic and recovery with a controlled VARA HF peer. The existing FBB session and queue handling is adapted to outbound connected VARA HF sessions, with explicit forwarding partner port selection, Allowed times, forward/reverse intervals and modem availability checks. Unsolicited inbound VARA FBB remains outside this implementation. Verify reverse poll, inbound commit, per-partner acknowledgment and independent BID state. Winlink RMS/B2F remains separate interoperability work.

## Shared HF transmitter coordination — on hold

Dire Wolf packet and VARA HF can share the HF SignaLink audio interface. ALSA sharing allows both programs to open the device, so a future transmit interlock needs to give one modem exclusive use of the transmitter for each transmission. It should release ownership after transmission, handle timeouts and worker disconnects, and preserve Listen only behavior.

Overlapping transmissions are infrequent at this station. Shared coordination remains on hold while the JS8 message and routing workflows are developed. When resumed, verify with a controlled test that overlapping requests produce one transmission at a time and that either modem can recover when the other stops unexpectedly.

## QWK/REP caller offline mail

The shared PHP state layer assigns permanent conference numbers across Packet bulletin and FidoNet echomail areas. It backfills on plugin initialization and registers new areas when they are added. Conference zero is reserved for opted-in private Personal Mail. Removed area mappings are kept so another area cannot inherit an old reply address. The wire range is 1–65535 for public areas. Older readers still require boundary testing.

Caller state supports all readable areas or saved selections. Linked logins use one identity. Pending callers may scan public areas, with posting reserved for verified callers subject to each network's permissions. Export state records the exact message IDs acknowledged after transfer, so confirming a packet uses the messages actually included. The state layer can retain the latest archive and recover a download without advancing its receipt prematurely.

The shared caller service now builds classic CP437 ZIP QWK packets from the selected public areas and stages downloads for transfer acknowledgment. It imports classic ZIP REP public replies using the authenticated caller, the current conference mapping, and the normal Packet bulletin or echomail posting rules. Echomail awaiting moderation stays unpublished. PHP ZIP is required when building or importing archives.

The BBS web home links to Offline mail. Telnet callers can use `QWK DOWNLOAD` with ZMODEM or YMODEM. The reusable PHP sender accepts an authorized file stream and reports completion after the client's final protocol response. QWK uses that response to acknowledge its manifest and update the caller’s existing echomail and Packet bulletin read markers, including Packet marks for terminal-only accounts. Callers can also use `QWK WEB` for an HTTPS transfer code, including callers with terminal-only accounts. Browser downloads require the caller to confirm the saved file. REP receipts prevent a successful reply from being posted again after the archive is repacked or uploaded again. A reply interrupted after its receipt was claimed remains unconfirmed and requires sysop review before retrying. Verified callers can upload one REP via binary Telnet YMODEM or ZMODEM. Opt-in private export and referenced replies include Packet Personal Mail and FTN NetMail; new private messages and ISP/JS8 pickup replies reuse online permissions. MultiMail and terminal transfer interoperability testing remain open. Public QWKnet node exchange now targets Synchronet's authenticated HTTPS qwk.ssjs workflow with explicit local-only area mappings. Hub-server operation, automatic polling, owner-mapped private federation with explicit downstream routes, sysop-managed file/voting exchange and UTF-8/QWKE have been implemented; live interoperability remains open.


## Caller files and FidoNet file echoes

The web catalog and direct YMODEM and ZMODEM downloads have been verified on the station. Inbound TIC intake from `1:154/10` has been observed through pairing, automatic area creation, upstream association, and sysop approval. The manual hatch implementation passed the scripted local BinkP peer fixture. Live outbound delivery and upstream import verification are still pending.

- Verify a manual hatch with one agreed upstream. Check both local acknowledgments, then verify the remote file processor imported the pair. Check the receiver's ZIP naming policy before testing an archive.
- Implemented explicit per-downlink forwarding of accepted received files with Origin, Path, Seenby, loop prevention and individual payload/TIC delivery receipts. Manual hatch remains available for approved local uploads. Offline and controlled peer verification pending.
- Implemented authenticated inbound and dedicated outbound FileFix, private transit-only areas, optional single-target wildcard replacement and authenticated retained TIC provenance recovery. Controlled peer interoperability remains pending.
- Direct YMODEM and ZMODEM caller uploads, multi-file terminal downloads, bounded read-only ZIP/TAR/ARJ plus optional libarchive-tools archive browsing, and a per-caller prior-visit new-files scan are implemented. Controlled production and terminal-client acceptance remain open.

## Terminal screen customization

The terminal registry supports built-in menu contexts, dynamic lists, bundled original ANSI theme and optional non-RF ANSI artwork overrides, personalized placeholders, independent reset, saved preview and per-screen import/export. The [terminal screen editor](Web-Sysop-Guide.md#shared-terminal-navigation) supports caller-specific trees, the ANSI drawing editor, a shared menu template and role simulation. Observer, editor and coordinator are scoped terminal profiles. Verify a revoked assignment before relying on delegation. Verify each context and existing artwork on actual clients after deployment.

## JS8 radio port — next work

The current JS8 worker supports direct storage, verified Personal Mail delivery, guest RF pickup, and guest transfer after verification. Validate the live RF exchange and native responder settings before relying on pickup in production.

The JS8Call TCP worker, receive monitoring, Received Map, heartbeats and station queries are implemented. The station has observed live decodes and plotted a remote heartbeat grid. Manual and scheduled heartbeat requests produced local modem TX and PTT events. Continue testing independent remote replies, timestamped Remote SNR, and caller query interoperability. The terminal commands were tested by the station; a queued request or local transmit cycle does not establish remote reception.

- **Mailbox verification:** Test guided `MAILBOX` and `GET`, automatic pickup from directed advertisements, and BBS-owned storage ACK and RF pickup replies with stock JS8Call. [Response ownership](Web-Sysop-Guide.md#automatic-response-ownership) is implemented. Verify a single remote reply per request with restricted AUTO on and no competing native mailbox response. The console `MSG` has an on-air ACK. Verify the remaining mail and web transmit cases using the checklist.
- **Routed calls and relays:** Verify enabled routes, relay permissions, return paths and loop prevention. Cross-callsign origination defaults off. When authorized, verify identification in messages and the station identity on queries.
- **Weather and bulletin verification:** Test directed `WX?`, `BULL AREAS?`, bulletin listing and paging, single-article retrieval, the two-line preview and short link, and Packet Report request counts.
- **Microblogging:** Verify opt-in storage, announcement, query and repost behavior with a controlled partner. Check the port rules before enabling redistribution.
- **Headless backends.** JS8Net remains receive-only. JS8Modem uses an authenticated API for reception, supported transmissions and radio status. Verify the actual modem capabilities, ownership, PTT release, recovery after an interruption and the per-port AUTO and @ALLCALL settings. See [JS8 diagnostics](reference/js8.md#first-checks-on-a-live-port).

See the [pinned source and weather and microblogging references](reference/js8.md).

### 0.5.3 review remediation and heartbeat visibility

Database schema installers now verify required columns and indexes before recording application schema versions, with a one-time legacy verification and retry on incomplete installation. JS8 heartbeat visibility now distinguishes requests, matching API responses, possible TX stages and unconfirmed RF outcome in MON/Console. Live database activation/upgrade and on-air checks remain outstanding. Busy and cooldown handling now includes bounded heartbeat retries. Verify expiry, queue holds and recovery with the installed modem.
