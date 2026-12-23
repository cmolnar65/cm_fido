# Anything Goes BBS development TODO

## 1. JS8 development

Checked items are implemented on `develop` after release 0.5.5. Live verification is tracked separately in the [open checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx), tests 75–85.

- [x] **1. JS8 message routing** — Manual and automatic paths, reciprocal hearing evidence, queued deposits, tracking and cancellation.
- [x] **2. JS8 relay management** — Independent outbound and inbound controls, station blocklist, forwarding, delayed deposits, reverse ACKs, duplicate and loop protection.
- [x] **3. Cross-callsign transmissions** — Terminal and web access for eligible verified users, user blocklist, attribution, rate limits and worker authorization.
- [x] **4. JS8 group mailbox delivery** — Authorized group messages reach eligible Personal Mail subscribers once, without forwarding or RF pickup.
- [x] **5. Microblog milestone C** — Manual and automatic redistribution with author permissions, age and rate limits, duplicate and loop prevention.
- [x] **6. Native JS8Call response ownership** — Conservative, BBS managed and JS8Call managed modes with saved confirmation and runtime checks.
- [ ] **7. Thin RF backend** — Partially implemented. JS8Call remains the modem.
  - [x] **7A–7C** — BBS transmit scheduling and queue controls, receive diagnostics and web queue visibility.
  - [ ] **7D** — Defer backend abstraction and adapter refactoring.
  - [ ] **7E** — Defer native modem work.
- [ ] **8. JS8Net headless operation** — **On hold.** Complete audio capture, headless radio operation and automatic SSH tunnel management.

## 2. Packet radio and forwarding

- [ ] **9. NET/ROM over KISS** — Extend NET/ROM networking to physical RF packet ports.
- [x] **10. Scheduled FBB forwarding over KISS** — Direct scheduled KISS/BPQtoAGW FBB push and reverse polling using partner intervals and Allowed times. Live RF verification pending.
- [x] **11. VARA HF mailbox forwarding** — Existing FBB queue/session engine adapted to outbound VARA HF calls and reverse pickup; ordinary inbound terminal access unchanged. Live RF verification pending.
- [x] **12. Forwarding partner port selection** — Initial `C port callsign` and optional TIMES blocks select Port 1 MAP or direct configured KISS/BPQtoAGW/VARA HF. Manual FWD NOW remains Port 1; unsolicited inbound VARA FBB is outside the outbound scheduler scope.
- [ ] **13. Shared HF transmitter coordination** — **On hold.** Prevent simultaneous transmissions by Dire Wolf and VARA HF when they share a radio.

## 3. BPQ IPv4 gateway

- [ ] **14. Dynamic AX.25 ARP** — Dynamically resolve IPv4 addresses to AX.25 destinations.
- [ ] **15. Connected-mode IPv4** — Transport IPv4 over connected AX.25 sessions.
- [ ] **16. IPv4 prefix routing** — Support network prefixes and transit routing beyond individual host routes.
- [ ] **17. AMPRNet 44ENCAP** — Add IP-in-IP encapsulation for AMPRNet connectivity.
- [ ] **18. SNMP** — Support network management and monitoring.

## 4. JNOS Convers integration

- [ ] **19. Native JNOS Convers worker** — Implement the Convers protocol in an independent worker using server-to-server TCP connections.
- [ ] **20. Convers channel mapping** — Map remote Convers channels to local BBS chat topics.
- [ ] **21. Convers user management** — Track remote presence, joins, departures and channel changes.
- [ ] **22. Convers messaging** — Support public and directed messages, reconnect handling and link status.
- [ ] **23. BPQ Chat to Convers bridge** — Add optional cross-network message exchange with identity mapping and loop prevention.

## 5. Winlink

- [ ] **24. Reverse RMS Relay SYNC** — Receive Relay-side updates and reconcile message states using message IDs.
- [ ] **25. Native Winlink Hybrid operation** — Add radio-only HF forwarding and Message Pickup Station routing when an interoperability path is available.

## 6. APRS

- [x] **26. Associated position gating** — Opt-in recent APRS-IS sender position after an eligible RF message, with exact callsign/SSID, age and per-port duplicate checks. Production/RF verification pending.
- [x] **27. Configurable downlink paths** — Independent validated outer RF digipeater paths for each eligible downlink port; blank remains direct. Production/RF verification pending.

## 7. Internet mail

- [x] **28. Shared inbound ISP mailbox** — Opt-in exact address-to-callsign routing using one authoritative provider envelope header per delivered copy. Dedicated mode preserved; unresolved copies remain upstream, with bounded retry and no fallback. Controlled provider and production verification pending.
- [x] **29. Expanded attachment support** — ISP MIME input/output, private browser downloads and uploads, authenticated POP3S/SMTP attachment handling; three files, 1 MiB aggregate, 2 MiB wire. Packet/JS8/QWK binary attachments are outside this scope. Targeted PHP probes, schema upgrade and controlled provider verification pending.

## 8. FidoNet file echoes

Items 30–35 are implemented on `develop` at `8714321c` within the scope below. PHP checks, schema upgrade verification and controlled BinkP interoperability are pending in the [open checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx), tests 93–98.

- [x] **30. Automatic downstream file forwarding** — Accepted received files and matching TICs are queued automatically for expressly mapped subscribed downlinks. Ordinary areas retain sysop moderation; transit-only areas accept validated non-Replaces pairs automatically. Delivery occurs in normal authenticated BinkP sessions.
- [x] **31. File-echo distribution policies** — Independent inbound and downstream mappings, per-link subscription state, separate payload/TIC receipts, retry and cancellation. Preserve Origin, Path and Seenby and suppress return loops. Existing manual hatches retain their independent eligibility.
  - [ ] Further scope, deferred pending authorization: reconstruction/backfill of legacy received TIC provenance; earlier imports without retained metadata are not redistributed automatically.
- [x] **32. FileFix** — Opt-in inbound service for the exact authenticated configured peer, separate FileFix password, permitted mappings only; +TAG, -TAG, %HELP, %LIST, %QUERY; private direct replies.
  - [ ] Further scope, deferred pending authorization: dedicated outbound FileFix client/admin panel for upstream requests.
- [x] **33. File-echo rescan** — %RESCAN TAG [count] and +TAG R for active permitted subscriptions, recent 20 by default, up to 50 files across a request; retained provenance or previously delivered manual hatch, request deduplication and loop protection.
- [x] **34. Transit-only file areas** — Private retained payloads and TIC metadata, no caller catalog publication, listing, downloads or uploads; validated non-Replaces pairs bypass ordinary review.
- [x] **35. TIC Replaces handling** — Exact stored filename and matching origin of a previously accepted received file in the same area; explicit sysop approve/reject even in transit areas. Superseded bytes and history retained.
  - [ ] Further scope, deferred pending authorization: wildcard Replaces or broader replacement rules; no arbitrary remote file deletion.

## 9. Caller file system

Items 36–39 are implemented on `develop` at `746aa2ef` within the scope below. PHP checks and production acceptance are pending in the [open checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx), tests 89–92.

- [x] **36. Terminal file uploads** — Verified callers can submit one file using YMODEM over binary Telnet to an upload-enabled area, with description, configured size limit, private storage and existing sysop moderation.
  - [ ] Further scope, deferred pending authorization: direct ZMODEM uploads; existing ZMODEM downloads remain supported.
- [x] **37. Batch file selection** — Session-local selection of up to 20 catalog files, YMODEM/ZMODEM in one binary Telnet session, per-file confirmation and download receipts. Browser downloads remain single-file.
- [x] **38. Archive browsing** — Terminal and browser ZIP member metadata listing for published downloadable files, using PHP ZIP, without extracting files.
  - [ ] Further scope, deferred pending authorization: other archive formats.
- [x] **39. New-files scan** — Shared per-caller previous Files visit in browser and terminal; publication-date scan, stable visit window, first-visit history and explicit date filter retained.

## 10. QWK and offline mail

Items 40–42 have an implemented scope on `develop` at `1f5299e2`. Offline PHP checks, production acceptance and Synchronet interoperability are not yet verified; see the [open checklist](Anything_Goes_BBS_0.5.3_Test_Checklist.docx), tests 86–88.

- [x] **40. Terminal REP uploads** — Verified callers can upload a single REP archive (up to 4 MiB) using YMODEM over binary Telnet. Existing web transfer remains available.
  - [ ] Further scope, deferred pending authorization: direct ZMODEM uploads. ZMODEM downloads remain supported.
- [x] **41. Private QWK mail (Packet Personal Mail)** — Opt-in conference 0 for eligible verified WordPress-linked Packet callers, owner-scoped unread downloads, transfer-confirmed read marks, and referenced replies through existing Packet Personal Mail permissions and routing.
  - [ ] Further scope, deferred pending authorization: new private messages composed offline, FidoNet NetMail, ISP and JS8-specific offline replies. Existing online paths remain available.
- [x] **42. QWKnet federation (Synchronet HTTPS node)** — Sysop-initiated public conference exchange through `qwk.ssjs`, mapped local-only echomail groups, stable outbound IDs, retained REP and receipts, inbound deduplication and loop suppression, acknowledgment after import.
  - [ ] Further scope, deferred pending authorization: automatic polling, serving as a QWKnet hub, private federation mail, file/voting exchange, and UTF-8/QWKE support. Live hub interoperability is testing, not unfinished implementation of the current scope.

## 11. Terminal customization and doors

- [x] **43. Custom menu trees** — Implemented opt-in Node menu trees, drag-and-drop entries/menu links, native command and door destinations, ANSI/text rendering, and validated navigation. Production acceptance pending.
- [x] **44. Caller-specific menus** — Implemented ordered caller ID, access and transport rules with built-in fallback and native authorization. Production acceptance pending.
- [x] **45. Interactive ANSI editor** — Implemented 80×25 CP437 menu artwork editor in Terminal Screens, drawing/text, lines, boxes, fill, palette, placeholders, undo/redo and validated staging. Production acceptance pending.
- [x] **46. Expanded browser door support** — Implemented separately confirmed native stdio/Usurper browser access and general keyboard/cursor-addressed ANSI display. Each door requires compatibility acceptance; existing Tic-Tac-Toe preserved. No DOS expansion.
