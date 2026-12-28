# Features and Functionality

## Online help

BBS home links to a searchable manual under `help/` on the configured BBS URL. The public articles are available before sign-in. Web Terminal, SSH and ANSI Telnet use the same topics through `HELP TOPICS` and `HELP SEARCH words`. The command index follows the bundled menus. Each WordPress admin section links to relevant topics and sysop guidance.

## Where to start in 0.6.0

| Task | Entry point | What to expect |
| --- | --- | --- |
| Read or answer personal messages | [BBS home → Personal Mail](Unified-Mail.md) or `GUIDE IN` | Inbox and Sent across eight sources with delivery mode, queue state, search and trash. Replies and forwards retain the original mode unless a permitted change is selected. |
| Follow public traffic | New Mail or `NEWMAIL` | Packet bulletins and FidoNet echomail with subscribed and all-area scans. |
| Use the terminal | [Main Menu](Terminal-User-Guide.md#main-menu) | Web Terminal, SSH and ANSI Telnet share navigation. BBS and Expert records start at a prompt. `BBS` remains a direct command. |
| Run the station | [WordPress administration](WordPress-Administration.md) or `SYSOP MENU` | Eight WordPress sections, terminal operations, scoped staff duties and audited read-only mailbox review. |
| Check a forwarding partner | Mail & Forwarding → Forwarding partners → expand callsign → Forwarding activity | Opens the peer-filtered AX/IP and FBB history for the last 90 minutes. Change the window within retained logs. |
| Find a BBS | Packet Station → World BBS Directory or `BBSLIST` | Browse one row per callsign and country with its advertised route and access details. |
| Investigate JS8 | Ports & Radio → JS8 diagnostics | Port-specific AUTO, @ALLCALL and JS8Modem rig health. The port number comes from station configuration. |

These instructions follow 0.6.0 on `develop`. See the [handoff](development/Anything_Goes_BBS_Development_Handoff_058.md) for installed-station checks and the [changelog](../readme.txt) for changes since the 0.5.8 tag.

Anything Goes BBS adds a bulletin board system (BBS), amateur radio packet networking, and FidoNet mail to WordPress. Sysops can enable the services they need, including a packet-only setup. Radio and network services use host-side workers.

## WordPress BBS and user accounts

- BBS home page with links to mail, bulletin areas, Files, chat, APRS, and the browser terminal as enabled. **BBS URL Slug** sets the public path prefix and defaults to `cm-fido`. Existing default-prefix links still work.
- WordPress-linked packet profiles with callsign requests and sysop approval.
- Terminal-native accounts and first-time terminal applications. Linked callers retain both logins and share verification, permissions, and caller preferences.
- The **Caller Settings** tile at the bottom of the BBS home’s right column shows account access and saves defaults for New Mail, the reader, terminal display, menus, help, file transfer, and terminal bulletin reply quoting.
- Pending web callers can use **Contact Sysop**, which reaches the same local mailbox as terminal `SP SYSOP`. Packet posting requires an approved callsign and the applicable posting permissions.
- LinBPQ user and forwarding configuration imports.

## Terminal access and doors

- Telnet with ANSI or plain-text display, optional SSH access, and a browser terminal for approved linked users.
- Shared customizable terminal screen registry, bundled original 80×25 ANSI menu and login art, transport-compatible UTF-8/CP437 rendering, automatic redraw on display changes, complete numbered shortcuts, Expert help with on-request menus, optional non-RF CP437 artwork overrides, context-specific layouts, permitted menu labels/order/shortcuts, dynamic area/door/New Mail entries, saved preview, per-screen import/export and reset. Legacy Node/Files native text options remain separate; RF and text callers use native commands. Configured BBS name and authenticated caller placeholders personalize screens.
- Optional custom Node menu trees: drag menu links and actions between menus or use move buttons, create nested menus, assign native commands or eligible door IDs, set labels, letter shortcuts, help and access visibility. Ordered caller ID/access/transport rules choose starting menus; unmatched callers keep the built-in hierarchy. Native dispatcher permissions remain authoritative and RF uses text.
- Interactive 80×25 CP437 menu artwork editing in Terminal Screens: drawing, typing, erase, lines, boxes, fill, foreground/background palette, box/block characters, placeholders, undo/redo, clear, staged save, existing per-screen import/export and reset; menu and prompt remain live overlays. Login artwork continues to use Terminal Settings.
- Interactive AX.25 terminal sessions on configured packet ports, with BBS, chat, and FidoNet menus where enabled.
- BPQTermTCP monitoring and terminal commands for node status, routes, heard stations, mail, and sysop operations. ANSI `MON` keeps a separate live pane across menus and readers. `CLR` redraws both panes. Doors and binary downloads restore the pane on return.
- Configurable door catalog for supported terminal sessions, with ANSI or text modes, encoding, time limits, private per-door state, and standard-I/O launchers with DOOR32.SYS support. Shared door input filtering blocks interrupt, EOF, suspend and other non-game control bytes while retaining navigation and editing; Telnet control commands cannot interrupt a door and the SSH bridge suppresses terminal-generated signals. Trusted native programs only; input filtering is not a host sandbox.
- Bundled Tic-Tac-Toe with solo play and caller-to-caller matches. Its existing door card can opt in to browser terminal access. The browser accepts single-key input in ANSI message readers, and terminal displays clear before returning to Doors. Sysops can install compatible external native doors separately. Standard-I/O and Usurper launchers may be individually opted into browser access after compatibility confirmation; general door mode supports printable keys, Enter, navigation keys and a bounded 80×25 ANSI display. Each native door still needs acceptance testing; unsupported terminal modes remain Telnet/SSH-only.

## Packet networking and chat

- AX.25 over raw IPv4 or UDP, with configurable MAP peers and live link status.
- Optional static IPv4-over-AX.25 gateway on Port 1 with a Linux TUN interface and explicit peer routes. The Port 1 AX/IP transport can operate independently.
- NET/ROM node discovery, route exchange, circuit connections, and optional transit.
- TCP radio ports with a choice of KISS or BPQtoAGW (AGWPE TCP), per-port AX.25 link settings, listen-only operation, and optional digipeating and UNPROTO.
- Packet station pages for nodes, routes, KISS status, recent frame headers, and MHEARD history by port and date.
- Packet Routes distinguishes connected-mode session state from accepted peer activity in the last 30 minutes, and labels current or last-session direction and NET/ROM evidence. Recent activity does not guarantee a connection.
- JS8Call, JS8Net and JS8Modem decoded source callsigns are retained in the JS8 worker's per-port MHEARD logs for the terminal and dated web views. Entries are observations and do not authenticate stations; the shared log retention policy applies.
- Web and terminal Packet Chat with topics, online users, and direct messages. Optional links to multiple BPQ Chat peers.
- Optional PHP Convers worker with mapped numeric channels, TCP peers, remote presence and chat messages; separately enabled BPQ Chat bridge and recent echo suppression.
- Optional station reporting to Packet Nodes and the BPQ Chat Map service.

## JS8 radio port

With JS8Call, `MON <port>`, the JS8 Console, and station activity on the web Received Map show decoded over-the-air text, including mail and pickup requests. Mailbox TX request notices identify the request type.

- Optional **JS8 (JS8Call TCP)** radio cards use a separate PHP worker. **Listen only** defaults on. Packet Ports shows the modem connection and last decode separately.
- Live UTC monitoring includes raw decodes, directed events with sender and recipient, assembled continuation fragments when the sender and frame sequence can be identified, and outbound requests and modem events.
- **Packet Station → JS8 Received Map** plots the configured local locator and received stations that report a Maidenhead grid. It refreshes in place and shows Last Heard, Frequency, Local SNR and, when received, a timestamped Remote SNR. Expand a station for recent activity. Per-port activity retention defaults to 24 hours.
- Manual and scheduled heartbeats, opt-in heartbeat replies, and opt-in station-query auto replies. Each automatic control defaults off. Per-port **Station Info** and **Station Status** can override JS8Call text.
- Verified callers with a station match or enabled cross-callsign access can send station queries from the map or the terminal Node prompt. Anything Goes BBS rechecks the caller and radio before transmitting. Open `JS8 HELP` for syntax.
- [Automatic Response Ownership](Web-Sysop-Guide.md#automatic-response-ownership) per JS8Call TCP port. Confirmation persists independently of mode. Conservative keeps the original AUTO checks. BBS managed accepts restricted AUTO after sysop confirmation. JS8Call managed suppresses BBS mailbox ACKs, pickup replies, message-ID offers, standard query and microblog replies. `RIG STATUS` reports the mode, confirmation and readiness checks.
- The JS8 Console saves `DEBUG [ON|OFF]` and `SHOWHB [ON|OFF]` per caller. Diagnostics default off and received heartbeats default on. Mail offers, failures and incomplete traffic remain visible. Neither filter affects MON, logging or RF. `CLEAR` and `RESET` clear only the current Console screen and leave monitoring active.
- The JS8 Console also accepts group-directed text, queries and MSG, such as `@MYGROUP SNR?`, with the same verified transmit permissions; subscribed stations may save a group MSG and return separate ACKs. Modem membership and local mailbox subscriptions are separate.
- [JS8 transmit queue and receive diagnostics](Web-Sysop-Guide.md#js8-transmit-queue-and-receive-diagnostics) support multiple pending requests, mailbox priority and regular forwarding turns. Sysops can inspect, hold, resume and cancel pending caller work in Packet Ports or the Console. Use `RX STATUS` and `RX BUFFERS` for receive diagnostics.
- [JS8 group mail](Web-Sysop-Guide.md#js8-group-mail) delivers authorized group MSG copies to verified subscribers in Personal Mail. Local copies are excluded from RF pickup and Packet forwarding.
- Passive JS8 Heard Groups: per-port/band group observations, sender counts, console read-only HEARDGROUPS/HEARDGROUP, band-filtered map, sysop-only additive Subscribe. No RF or subscription is triggered by discovery.
- JS8 message handling, routed calls, weather requests and microblogging are described in the JS8 guides; additional interoperability work remains on the roadmap. [Installation](INSTALL.md#optional-js8call-radio-port) · [Sysop controls](Web-Sysop-Guide.md#js8-port-settings-and-verification) · [Caller commands](Terminal-User-Guide.md#sending-js8-station-queries)

## Packet mail, bulletins, and NTS

- Private Packet Personal Mail with inbox, composer, reply and forwarding, sent items, and delivery status.
- Packet bulletin areas with numbered messages, posting permissions, unread counts and filters, Mark All Read, and reader navigation.
- ANSI Echomail and Packet bulletin lists align message number, unread status, sender, UTC date/time, and subject at 68 columns or wider, with compact lists on narrower terminals.
- Quoted public follow-ups and private replies to bulletin senders in the web reader and text or ANSI terminals. Terminal callers can remove the quote with `/NOQUOTE`.
- Classic FBB and B1/B2 mailbox forwarding on Port 1 AX/IP and scheduled direct KISS, BPQtoAGW and connected VARA HF sessions, with per-partner routing, initial Connect script port selection, Allowed times, MBL, independent forward/reverse polls, and shared queues and delivery tracking. VARA outbound push and reverse pickup are implemented; unsolicited inbound VARA FBB and RF NET/ROM are not included. Live RF verification is pending.
- Automatic five-minute per-peer/port failure cooldown across FBB forward/reverse schedules, queued mail and Mail For pickup; explicit Port 1 sysop poll override; bounded SID capability and phase-specific timeout diagnostics.
- Bulletin forwarding by area or by an explicit matching distribution across areas, with independent delivery status per feed and routing-history loop prevention.
- Originating `R:` lines on locally posted bulletins and preserved routing traces on relays. B1 sends the trace and body, with the author callsign in the proposal. Private bulletin replies can recover the sender’s route from the originating `R:` line. B2 carries its message envelope.
- Shared FBB/MBL BID duplicate detection: preflight ledger lookup, atomic reservation of new BIDs, quiet confirmed collisions, and structured diagnostics for genuine reservation failures. Quarantine and import review, and terminal import and export of BPQ-format bulletin archives.
- PHP 8.0-compatible FBB crash recovery: InnoDB checkpoints, durable staged-frame claims, write-ahead send intents, active per-peer ownership locks, duplicate-BID reconciliation, and authorized sysop review under **Anything Goes BBS → Maintenance & Recovery → FBB recovery**. Local link queue acceptance is not reported as remote message acceptance.
- BPQ Mail For beacons and beacon-triggered reverse pickup on configured ports.
- Searchable **Packet Station → World BBS Directory**, seeded from the latest received F1OYP issue. Sysops review subsequent issues as one directory update.
- Packet White Pages lookup, learning from received updates, per-partner publication, and onward forwarding of directed updates.
- Private NTS radiogram origination, operator review, relay, local delivery and disposition, service-message tracking, and deadline alerts.
- Packet Personal Mail rules with a preview before enabling them.
- Legacy bulletin shortcode compatibility with CSV mapping of old article numbers to BIDs.

## FidoNet netmail and echomail

- Local FTN addresses and aliases, recipient mappings, and a searchable nodelist with scheduled updates.
- BinkP listener and outbound client with peer authentication, manual and scheduled polls, Zone Mail Hour support, and configurable session file limits.
- Inbound Type-2 and Type-2+ packets and supported ZIP echomail bundles, with private staging, validation, duplicate detection, and quarantine.
- Private netmail inbox and composer with replies, forwarding, sent and queued status, and configurable outbound routes.
- Echomail area directory, subscriptions, threaded reading, unread tracking, local posting, moderation, and outbound delivery to configured uplinks.
- AreaFix requests and terminal access to FidoNet mail.

## Caller file areas and FidoNet file echoes

- Shared catalog with area browsing, filename and description search, and publication-date filters. Each area has separate listing, download, and upload settings. Verified callers can submit uploads on the web or send one file by YMODEM or ZMODEM over binary Telnet. Sysops can inspect, edit descriptions, approve, or reject submissions in **Content & Services → File areas**.
- Private file storage outside the web root. Published files download through the web or directly over binary Telnet with YMODEM or ZMODEM. Terminal single-file and batches of up to 20 selected files use YMODEM or ZMODEM; each batch file's acknowledgment creates a receipt independently of QWK read state. SSH and browser terminal callers can browse the catalog. Archive metadata listings show names and sizes without extracting files. ZIP, TAR and ARJ have PHP paths; optional libarchive-tools adds TAR.XZ, extended TAR, 7z, RAR and LHA/LZH. Corrupt archives, unavailable decoders and resource limits fail closed. A per-caller previous-visit scan uses publication timestamps, preserves a fixed paged result window, and shares visit history between linked terminal and web accounts.
- Opt-in inbound BinkP file echoes per authenticated link. TIC and payload receipts persist across sessions, either object can arrive first, and pairing checks peer, area, size when present, and CRC-32 before sysop review. File-echo outcomes appear separately from mail toss results.
- Optional per-link creation of unmapped areas from the TIC's tag. The new area records its upstream and starts with caller access disabled. Sysops can map an existing local area to a network tag.
- Automatic downstream delivery of accepted received file echoes over authenticated BinkP, with independent tag/area mappings, subscriptions, payload/TIC receipts, retry and cancellation. Received Origin, Path and Seenby survive; the immediate hop and link password are updated and origin, ingress, Path and Seenby suppress loops.
- Optional transit-only file areas do not expose files in caller catalogs; validated pairs enter downstream delivery without ordinary moderation. Exact-name or optional single-target wildcard, same-origin TIC Replaces requests require explicit sysop approval (even in transit areas); superseded bytes and delivery history are retained.
- Optional password-protected inbound FileFix service on configured BinkP peers, with +TAG, -TAG, %LIST, %QUERY, %HELP and bounded %RESCAN TAG [count] or +TAG R. Only mapped active subscriptions can request retained files; ordinary rescan does not enable a new area or bypass Path/Origin/ingress loop checks. In File Settings, configure a separate outbound FileFix password for an enabled authenticated BinkP node; use the outbound commands form to queue +TAG, -TAG, %LIST, %QUERY, %HELP or a bounded rescan. The request uses the existing private netmail queue, never displays the credential in the outbox, and does not confirm the remote subscription until a reply is received. Recover legacy TIC provenance by catalog ID in File Settings only from a unique retained authenticated receipt with matching stored payload identity, CRC, file and original link. Missing/ambiguous receipts or legacy Replaces cannot be reconstructed. Recovery does not redistribute unless the sysop selects the separate queue checkbox; existing downlink and loop checks still apply.
- Manual hatching of an approved local file to a selected upstream. Anything Goes BBS generates the TIC, queues both objects for a normal authenticated BinkP session, and tracks the payload and TIC acknowledgments separately. Deferred objects can retry and queued deliveries can be cancelled.

## New Mail scan

- Web and terminal scan of unread public Packet bulletins and echomail, with subscribed areas as the default and an all-readable-areas view.
- Per-area unread counts and links into the existing readers. Catch up marks the remaining unread messages in the selected scope after confirmation. Online and QWK use the same read state.

## Offline mail (QWK/REP)

- Download public Packet bulletins and published FidoNet echomail in a QWK archive. Telnet uses ZMODEM by default and also supports YMODEM. The BBS web page offers browser downloads.
- Manage Packet and echomail subscriptions and QWK download choices on the corresponding web area lists with separate checkboxes and **All** and **None** controls in each column. Save selections on the area list. Terminal QWK commands update the same download list.
- The server advances the offline scan after the Telnet receiver confirms completion or the web caller confirms a saved download. A confirmed download updates existing echomail read pointers and Packet bulletin read marks for linked and terminal-only callers. Interrupted transfers can retry the retained packet.
- Upload REP replies via HTTPS or directly with YMODEM or ZMODEM over binary Telnet. The shared import applies the destination area's posting permissions and moderation, with per-reply results and retry receipts. Direct terminal uploads require a verified caller and one REP file up to 4 MiB.
- Opt-in private conference 0: owned unread Packet Personal Mail and FTN NetMail with confirmed-transfer read marks; referenced replies use original stored sender/address across Packet, FTN, ISP and JS8 pickup. Explicit new private destinations reuse online permissions.

- QWKnet Synchronet-compatible HTTPS manual/hourly node and authenticated hub endpoint, independent conference mappings, retained delivery receipts, UTF-8/QWKE, owner-mapped private federation messages, and explicit sysop-managed file and voting event exchange. All optional; production peer acceptance remains pending.

## APRS

- APRS reception on configured packet ports, with station sightings, positions, weather, and recent packets.
- Interactive map with APRS symbols, receive-port colors, and station and weather details.
- Configurable position and weather beacons, including background APRS-IS transmission and local station display on the map.
- APRS messaging with acknowledgments, retries, and optional APRS notifications for new Packet Personal Mail.
- APRS-IS client with server filters and an IPv4-only option. Configurable iGate operation on eligible RF ports, optional associated sender position gating after accepted messages, and independent per-port RF downlink digipeater paths. Direct paths and message-only gating remain the defaults.

## NNTP, Internet mail, and Winlink

- NNTP access to Packet bulletins and FidoNet echomail, with optional TLS, approved areas, and per-area posting or read-only controls.
- POP3S access to Packet Personal Mail and authenticated SMTP submission.
- Optional upstream ISP mail collection over POP3S and delivery over SMTP for configured gateways and authorized users. Dedicated recipient mode remains available; shared mode maps an authoritative provider envelope recipient to an approved linked callsign with Permit Email. Missing, ambiguous or unmapped copies remain upstream and are retried without deletion.
- Private Internet mail MIME attachments: up to three files and 1 MiB decoded total, with a 2 MiB wire limit and 64 KiB plain-text body. Browser Personal Mail offers owner-only downloads and authorized SMTP uploads; authenticated POP3S returns MIME attachments and SMTP accepts supported MIME for external recipients. Attachment bytes are not published in Files or transmitted by Packet/JS8/QWK.
- Per-account Winlink polling, mailbox and attachment access, outbound B2F, and opt-in Packet Personal Mail redirection. Manual polls report sanitized proposal errors and fixed server-notice categories; optional receive-only CLI notice diagnostics show fixed indicators and ordered allowlisted labels without raw server text.
- Optional Winlink CMS gateway over Telnet or verified AX.25 links, with external RMS Relay fallback and outbound Relay SYNC.

## Sysop tools and maintenance

- WordPress administration for station identity, users, ports, peers, routes, mail areas, and service settings.
- Live Packet and FidoNet reports with column totals, historical snapshots and daily activity rollups, queue status, session logs, and per-peer forwarding diagnostics.
- Read-only **Trace Bulletin by BID** shows retained ingress, quarantine, routing, and per-peer delivery outcomes.
- Read-only Worker Status in WordPress and the sysop terminal, with systemd service and timer states, automatic restart counts, uptime, and disk space. A companion script provides status from the host shell.
- Configurable retention for stored mail, queues, logs, and spool files, with housekeeping preview and optional non-delivery notices.
- Linux systemd service definitions and helper scripts, with optional authorized AX/IP restart from the terminal.

See the [Installation Guide](INSTALL.md) for service requirements and configuration, the [Web Sysop Guide](Web-Sysop-Guide.md) for administration and reports, the [Terminal User Guide](Terminal-User-Guide.md) for commands, and the [Deferred Roadmap](deferred-roadmap.md) for pending live interoperability checks.

## JS8 Personal Mail

- Direct `MSG` and `MSG TO:` delivery into the existing Personal Messages inbox for verified callsigns.
- Guest RF mailbox with configurable retention and capacity, and stable pickup IDs that follow a message into Personal Mail after verification.
- `QUERY MSGS` and `QUERY MSG <id>` pickup with JS8-origin-only defaults, an all-eligible opt-in, and a per-user off setting.
- Durable duplicate suppression and optional post-storage ACK. Long or incompatible messages from other sources direct the caller to the site's Personal Mail.

The JS8 map links to the browser manual. Search for `RIG.GET_HEALTH` to interpret JS8Modem status on the selected port.

The JS8 Received Map and terminal show who heard this station and read-only
direct or one-relay reachability evidence. An opt-in site-wide PSK Reporter
cache supplements passive HEARING replies and uses a six-minute minimum.

The JS8 map offers a toggleable orange layer for PSK Reporter receivers with valid grids alongside band-colored local-RF pins and the purple local station.

### JS8Net receive monitoring

The JS8Net receive-only backend shares passive history and group observation processing with JS8Call. Select JS8Net (WebSocket) on an existing JS8Call card or create a new card, enter the host and listener TCP port, and save. The logical port and saved JS8 service policy are retained; Listen only is enforced. Returning to JS8Call restores saved preferences (including the previous Listen only choice), but endpoint-specific BBS ownership and native relay confirmation must be renewed; inbound relay settings are shown for re-confirmation and remain inactive until then. Restart the existing JS8 worker after changing the driver or endpoint. Use a private network or SSH tunnel; JS8Net accepts radio commands without application authentication. Configure audio/CAT/PTT on the RF host.

Use PORTS, MON 8 or JS8 CONSOLE 8 (replace 8 with your logical port). Raw decoded frames show SNR, offset, mode, frame flags and fresh rig frequency when available. Locally assembled observations require first/last flags, contiguous UTC slots, bounded buffers and an unambiguous channel; missing or ambiguous fragments are not delivered as messages. History supplied in hello is not replayed. Map, Heard Groups and hearing history include passive observations; group subscriptions are unknown. RX STATUS, RX BUFFERS and RIG STATUS show read-only diagnostics for sysops. JS8Net's flattened text and flags do not establish protocol frame class or checksum-valid directed messages; microblog POST and mailbox content remain observation only, not bulletin or Personal Mail inserts. No RF transmissions, automated replies, queue submissions, tuning or group mutations are enabled through JS8Net. Those require later backend work. JS8Call remains unchanged.

For direct `MSG` requests, the BBS starts an ACK observation window when transmission ends. On the JS8 port card, **ACK observation window** defaults to 3 minutes and can be set from 1 to 60 minutes. Manual and scheduled heartbeats and BBS heartbeat replies wait while any ACK window for that port is open; a pending heartbeat remains queued and is retried after the window closes, subject to normal radio readiness. Other transmissions can still occur. A matching ACK is only a possible acknowledgment: it does not prove delivery or storage. If overlapping requests to the same station cannot be distinguished, the BBS does not assign the ACK to either request. Station query replies are tracked separately and do not open an ACK window.

### Sending storage messages from the JS8 Console

**Store a message for JS8 pickup**

In the JS8 Console, use `MSG TO:XX9XXX MEET AT NOON` or `MSG TO: XX9XXX MEET AT NOON`. Use the selected JS8 Mail port and a verified operator matching the station. Prefix the command with a remote callsign to request storage over RF.

In **Packet Station → Personal Mail → Compose**, type `XX9XXX@JS8` or check **Store for JS8 Pickup**. The suffix selects the checkbox automatically. Clear the checkbox to remove the suffix and return to Packet delivery. Leave Home BBS blank. An approved profile with Permit Email is required. The subject stays in the inbox. Only the body is used for RF pickup. Replace XX9XXX with the recipient’s callsign.

Enter one line of up to 160 JS8 characters. The BBS stores it in uppercase and confirms the message ID. Storage never transmits, queues Packet forwarding or falls back to Packet. An enabled JS8 Mail and RF Pickup port is required. Web deposits use the lowest numbered eligible port for guest limits, expiry and logging. Guest mail can be picked up before verification. Verified mail remains in Personal Mail even with pickup off. JS8-only and All allow pickup. Eligible unread IDs can appear in heartbeat replies and `QUERY MSGS`. Use `QUERY MSG ID` with the number to retrieve. Neither advertising nor RF retrieval marks mail read.

**Sending under your own callsign through the BBS.** On a port with cross-callsign transmissions enabled, signed-in approved users with verified callsigns can use the usual Console commands unless the sysop has blocked their WordPress ID or callsign. No individual setup is required. The modem still transmits as the station. For example, with caller `XX9XXX` (a placeholder) and station `KO4YAW`, `DESTCALL MSG MEET AT NOON` sends `DESTCALL MSG FROM XX9XXX AT KO4YAW MEET AT NOON`. Replace `DESTCALL` with a different station. The BBS adds the author after any `MSG TO:RECIPIENT` header. Leave room for the author in the 160-character body. Omit your own `FROM`, `VIA` and `*DE*` markers.

Eligible callers can send station queries on the map, at the Node and in the Console. Native replies describe the RF station. Console `QUERY MSGS` checks offers for the station. Cross-callsign access gives no access to `GET`, group transmissions, heartbeat or radio controls. `SEND` still requires automatic routing. Explicit or automatic relay use also requires relay permission.

**Getting a reply.** Ask the other station to send `KO4YAW MSG TO:XX9XXX TEXT` with the real station and caller callsigns. With JS8 Mail enabled, check Personal Mail. Use `OUTBOX` and `TRACK ID` on the sending port. A unique addressed match within 24 hours shows `REPLIED` and the mail number. Ordinary RF replies and ACKs stay visible as activity and cannot identify a private recipient. Only one cross-callsign request per destination and port can be active at a time. `CANCEL ID` works before submission.

In the JS8 Console, enter `CALLSIGN MSG MESSAGE` to send a storage message to that station, or `CALLSIGN MSG TO:RECIPIENT MESSAGE` to store it there for another recipient. Use a transmit-enabled JS8Call port and a verified account with a station match or enabled cross-callsign access. The console reports queueing. The remote station controls storage and acknowledgments.

Use `CALLSIGN QUERY MSGS` to list messages held by a remote station and `CALLSIGN QUERY MSG ID` to retrieve one. Enter `CALLSIGN MESSAGE` for direct text. Use `RELAYCALL>DESTCALL>MESSAGE` for an explicit native path. `RELAYCALL>MESSAGE` addresses the first station and specifies no further destination unless the message starts with a callsign followed by a space or `>`. The console also accepts `CALLSIGN SNR REPORT`, `CALLSIGN INFO TEXT`, `CALLSIGN GRID LOCATOR`, and the directed commands `AGN?`, `QSL?`, `QSL`, `YES`, `NO`, `HW CPY?`, `RR`, `FB`, `73`, `SK`, and `DIT DIT`. Each command goes through the existing caller identity and transmit checks. The remote station determines how it replies or relays.

Both relay roles default off. The sysop must enable outbound relay use and select traffic types. A blank relay blacklist allows all stations. A listed base callsign blocks that station and its portable variants anywhere on the path. Cross-callsign access is a separate port switch. Use distinct callsigns and omit `*DE*` and `VIA` history. A queued request can still fail the worker’s band, duplicate, rate or radio checks. Watch `MON` for the reason. Neither a modem TX event nor an ambiguous ACK proves delivery. `ROUTE` only shows observations. Forwarding and ACK return each require explicit activation. Local `MSG TO:` and `@JS8` pickup remain local.

| JS8 Console command | Action |
| --- | --- |
| `ROUTE DESTCALL [BAND]` | Preview ranked text paths and alternatives. No transmission. |
| `SEND DESTCALL TEXT` | Choose a direct or eligible relay path on the current port and channel. |
| `SEND DESTCALL MSG TEXT` | Request remote storage. Persistent queueing requires a separate opt-in. |
| `RELAY RELAYCALL DESTCALL TEXT` | Request one explicit relay. Substitute two distinct callsigns. |
| `SEND VIA RELAYCALL DESTCALL TEXT` | Same request using the longer spelling. |
| `RELAY RELAYCALL DESTCALL MSG TEXT` | Request remote storage with deposit permission. |
| `OUTBOX` | Show up to ten of your pending or recent requests on this port. |
| `TRACK ID` | Enter the number printed when queued. Shows the path, UTC transmission history, elapsed time and any failure reason. |
| `CANCEL ID` | Cancel before the worker starts submission. An on-air transmission cannot be recalled. |

Replace `DESTCALL` with an individual callsign. For example, `SEND XX9XXX MSG ARRIVING AT NOON` uses a placeholder. `SEND` requires a verified, authorized caller and an enabled traffic type. It prefers direct two-way evidence, then fewer relays and fresher observations. The preview is for text. Deposits require their own traffic switch for routing. Use `SEND VIA` to specify the relay yourself. Ordinary directed commands and local pickup never enter automatic routing.

Numbered Console requests show submission, observed start and completion, elapsed time and qualified ACK or unconfirmed status even with `DEBUG OFF`. `TRACK ID` retains the UTC timeline alongside route and retry details. Local TX completion does not establish delivery. See [transmission feedback](Terminal-User-Guide.md#reading-transmission-feedback).

### JS8 web messaging and transmission status

**Received Map → Show Routes** opens a read-only preview for the selected station. It lists eligible automatic paths by port and traffic type, the oldest link, estimated transmissions and your latest retained destination ACK or addressed reply when available. Each leg counts once, excluding frames, retries and responses. Green lines indicate direct paths, blue preferred relays and dashed orange alternates. Lines require the local position and visible stations with grids on the same band. Missing coordinates do not prevent routing.

Under **Send Query** or **Send Message**, choose a port. **Send Direct** uses that station without a relay. **Send via Relay** requires one unblocked callsign in **Preferred relay**. **Automatic Route** lets the worker choose again at send time. A preview never queues traffic or changes frequency. Port, peer, band and account permissions still apply.

**Packet Station → Personal Mail → Compose** defaults to **Normal delivery**. Keep that selection for local **Store for JS8 Pickup** or `@JS8`. For public RF delivery, clear pickup and Home BBS. Enter the recipient in **To callsign**. Direct, automatic and relay modes send `MSG`. **Deposit at Remote JS8 Mailbox** sends `MSG TO:` directly to the separate mailbox station for that recipient. Only the single-line body goes on air, up to 160 characters including caller identification. RF delivery requires an approved profile with Permit Email. A failed RF request never switches to Packet or SMTP.

Open **JS8 Outbox** on the map or in Personal Mail and refresh to check progress. You can cancel pending requests before submission. Use the same account and port for `TRACK ID` or `CANCEL ID` in the Console. The outbox shows the selected path, status and any linked Personal Mail reply. Automatic requests may be waiting for a route. Check this outbox for automatic sends even if **Latest Transmission** still shows an earlier direct request.

After a caller’s individual JS8 `MSG` transmission completes, its body is saved in that account’s Personal Mail sent and queued list as **Sent via JS8 (delivery unconfirmed)**. This is a completed record and is not queued for Packet forwarding or another delivery mode. A modem completion or possible ACK does not confirm remote delivery. Queries and transmissions that do not complete do not create a sent copy. Direct sent copies use the same message and recipient rules as the JS8 Console; the remote mailbox decides whether it accepts a deposit. This change does not recreate copies for earlier transmissions. The temporary JS8 Outbox remains available for tracking.

Authorized callers can open a station card and choose **Send Message** for directed text, `MSG`, or `MSG TO:`. The selected station is the RF destination. For `MSG TO:`, enter the callsign that should receive the stored message. The map’s **Latest Transmission** section shows the most recent web or console request for the signed-in WordPress account and refreshes automatically. It distinguishes BBS queueing, submission to JS8Call, observed TX start/end, and a directed ACK from the destination after a storage send. JS8Call does not tag these TX events or ACKs with a request ID, and TX end can also mean the transmission was halted. A matching ACK is evidence from the destination, while mailbox storage must be checked at that station.

### Directed JS8 weather replies

On a saved JS8Call port card, use **Save Weather File** to enter the shared APRS **Weather text file (WXFileName)** path. APRS can remain disabled and coordinates are optional for JS8. Enable **Reply to directed WX? requests** and optionally set the report location, for example `AURORA CO`. From a remote JS8Call station, send `CALLSIGN WX?`, replacing CALLSIGN with the BBS station callsign. The worker replies directly to the sender. Listen only and radio readiness checks apply. The worker skips missing, malformed, and stale observations. It uses the file’s UTC observation header when present and the file modification time when the header is absent. Zero hourly rain, rain since midnight, and solar values display as zeros. Absent fields display as `N/A`.

### Retrieve stored JS8 messages

In the JS8 Console, enter `MAILBOX CALLSIGN` to send `CALLSIGN QUERY MSGS`. When the remote station offers an ID, enter `GET ID` to send `CALLSIGN QUERY MSG ID`. Enter `MAILBOX` by itself to redisplay the current offer. If the station returns a next ID, use `GET` again with that ID. The stock commands `CALLSIGN QUERY MSGS` and `CALLSIGN QUERY MSG ID` also work directly. A directed response matching the request is displayed in the console and saved under the verified operator’s Personal Mail as read. Stock JS8 provides no request ID on the air, so the worker matches the reply by station, local callsign, and the transmit window.

### Automatic pickup of advertised JS8 mail

On a JS8Call port, enable **Automatically pick up advertised JS8 mail** to retrieve messages advertised to the BBS station callsign for its verified Personal Mail account. It defaults off and the worker rereads the checkbox as it runs. A directed heartbeat ACK/SNR or mailbox offer with an ID can trigger `QUERY MSG <id>`. An offer without an ID triggers `QUERY MSGS` first. If a successful retrieval advertises a next ID, the worker can request it in turn. It uses the existing radio readiness checks, honors Listen only, and saves automatic pickups unread. Manual `GET` still marks the saved message read. Requests are suppressed for ten minutes after submission and for a day after successful storage of that ID. An in-flight reply can still be saved after pickup is turned off.

### Local JS8 replies for sysops

Sysops can preview directed JS8 replies in their own console, including on listen-only ports. Enter the configured base callsign followed by a query such as `KO4YAW BULLS?`. The console uses the radio reply format and skips the transmit queue and RF request counters.

### JS8 Packet Bulletin queries

Under **Anything Goes BBS → Content & Services → Bulletins & microblog**, select the existing Packet Bulletin areas to expose over RF. All areas default off. The worker answers only directed, complete requests on a transmit-enabled JS8Call port. From a remote station or the JS8 Console, use `CALLSIGN BULL AREAS?` to discover the area tags available over JS8, `CALLSIGN BULL?` for the latest across enabled areas, `CALLSIGN BULL AREA?` for one area, `CALLSIGN BULL ID?` to read an article, or `CALLSIGN BULL [AREA] BEFORE ID?` to list older entries. Replace CALLSIGN with the BBS callsign and omit the brackets. Lists return up to three entries newest first. Use the last listed ID as the cursor when MORE appears on a bulletin list. The area-tag list uses MORE to indicate truncation. Every reply, including the receiving callsign, fits within 160 characters. Long articles return a preview from the first two nonblank body lines and a short `/b/ID` link. IDs are global bulletin IDs, separate from Personal Mail IDs and Packet area message numbers. The short link works for existing bulletins in enabled Packet Bulletin areas and preserves the normal WordPress sign-in requirement. RF access and web access are checked separately.

**Packet Report** records directed JS8 requests for specific eligible bulletin IDs by area and shows the report date and lifetime counts of eligible `WX?` requests. **Worker Status** shows running package builds, selected-worker restart controls, and the status of both systemd path watchers.

### JS8 multiband observations and filters

On the JS8 Received Map, **Heard within** selects 30 minutes or 1, 2, 6, 12 or 24 hours (default 24). It works with the band filters on local pins, station cards, activity, **Who heard us?** and orange PSK Reporter pins. Select **Heard Groups** to collapse or expand the table. The browser remembers both choices across refreshes and visits.

The map accumulates up to 24 hours of available PSK observations from scheduled fetches, capped at 4,096 records. Longer windows fill as reports arrive. Changing the filter makes no external request. Terminal WHOHEARD and route evidence still use one hour.

The Received Map retains the latest grid-bearing observation per callsign, port and band for 24 hours (subject to the existing bounded snapshot). The station list also includes callsigns without a known grid from retained receive activity, labeled Grid Unknown; these have no map marker or calculated distance until a valid grid is received. The configured activity retention and bounded history apply, so the 24-hour filter cannot restore expired activity. Historical records with frequency are classified automatically; records without frequency are unknown, never assigned the current radio band. Local RF marker colors identify the latest visible band's observation at a shared grid; the popup contains all selected band/port observations at that grid. Orange Who Heard Us pins remain source-distinct, and purple identifies the local BBS. Band checkboxes, Select all, Clear all, and Current radio bands only filter local pins, cards, activity, the Who Heard Us report list and the optional orange PSK Reporter layer together. Current radio bands only uses the union of connected ports with fresh dial-frequency responses; if no known band is available, it shows no remote markers. Preferences persist in the browser. The local BBS pin remains visible.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

At the Node use `JS8 WHOHEARD` for all bands or `JS8 WHOHEARD 20M` for both local HEARING and cached PSK Reporter observations on 20m. In the console use `WHOHEARD` or `WHOHEARD 40M`. Also use `JS8 HEARD XX9XXX 20M` and `JS8 ROUTE XX9XXX 40M` (omit JS8 in the console). Bare HEARD retains the latest-report behavior. Bare ROUTE considers all bands, keeping relay evidence on the same channel. A web route lookup accepts the same callsign and optional band. These lookups are read-only, do not retune or transmit, and do not trigger PSK Reporter retrieval. PSK Reporter remains opt-in with a six-minute minimum fetch interval.

The JS8 worker polls the stock JS8Call read-only RIG.GET_FREQ API every 15 seconds, even on Listen only ports, and accepts the matching RIG.FREQ response. A stale or disconnected port is unavailable. Map refreshes update the filter about every 30 seconds. A map query or message on a different or unknown selected radio band displays a warning and asks for confirmation in the browser. It does not retune the radio or guarantee the destination is still reachable. Verify the selected port and dial frequency before sending.

### Optional radio activity archive

Optional private [Radio Activity Log](reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

- Database schema installation verifies declared columns and indexes before recording the version; incomplete installations retry without dropping tables. MON or the JS8 Console with `DEBUG ON` displays outbound heartbeat request context and possible subsequent TX stages without claiming confirmed RF transmission.


### Independent-distribution hardening (0.5.3 development)

Existing Chat profiles and active identity references are preserved by a one-time
migration before future WordPress salt rotation. Browser-authored message text
is validated as plain text without stripping literal protocol characters.
Radio/terminal wire payload handling, independent CLI workers, private file areas
and existing-installation reporting defaults are retained. Fresh installations require opt-in for both public station map reports and both automatic FidoNet catalog downloads. The administrator can independently enable weekly BACKBONE.NA refresh; manual catalog refresh remains available. See [installation and upgrade precautions](INSTALL.md#upgrading-chat-identities-053).

- JS8Call directed receive protection is enabled by default: six configurable slots (1–12); early directed frames and outbound queries protect the receive window, defer unrelated BBS TX, and allow a ready response to the sole completed peer. Heartbeat replies with or without mail offers leave the timer unchanged. Use RIG STATUS, MON or DEBUG ON to see the guard. See the JS8 reference and sysop guide.

- JS8 ham-microblog compatibility: dedicated MICROBLOG bulletin area, verified local publishing, opt-in station announcements and directed/group POST? replies, separately opt-in named-author sharing, console reading/query commands and sysop RF hold. Original author/time deduplication, provenance and normal bulletin readers; no Packet forwarding. Milestone C adds opt-in sysop or automatic one-hop reposts with author rules, age and rate limits, and shared duplicate protection.
- Private persistent JS8 message processing diagnostics with assembled content, mailbox correlation, TX queue and modem observations, separate from the optional RF archive.

- Archive browsing supports ZIP, TAR, TAR.GZ/TGZ, TAR.BZ2/TBZ2, TAR.XZ/TXZ, 7z, RAR, ARJ, LHA/LZH and extended TAR with bounded metadata-only listing; optional libarchive-tools enables additional formats.

### JS8Modem authenticated RF backend

With `DEBUG OFF`, the JS8Modem Console shows complete unverified observations once, identifiable incomplete observations, and heartbeat or CQ frames. Available estimated RF frequency (`freq~`) and decoded audio offset remain visible in Hz; when RF frequency is unavailable, a recent dial value (`dial~`) is shown if available. `DEBUG ON` shows individual frames and modem reasons in `RX OBS`, including `missing_slot` or `integrity_not_available`. `MON` retains the full observations regardless of Console settings. The dial is from a correlated poll at most 45 seconds old; estimated RF is dial plus offset, so both are approximate rather than frame-time measurements. Missing values are omitted. Observations do not establish message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. While the modem is disconnected or still authenticating and discovering capabilities, the hold reports that recovery capability is being checked. Once the modem is ready, the status and monitor report whether TX.GET_STATUS is unsupported, or automatic recovery is waiting for eligible stable-idle and rig-PTT-off checks; the start of valid stable checks is reported when available. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. For JS8Modem, the BBS stores up to 16 group subscriptions per port and the port card shows saved and heard groups together with row-level Subscribe or Unsubscribe controls; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem reports `unsupported_character` when a TX request contains a character it cannot accept, and `message_cannot_be_encoded_losslessly` if frame construction cannot preserve the normalized text. These failures do not establish transmission or delivery; correct the text before making a new request. Unknown modem error details remain redacted.


JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

See [installation and configuration](INSTALL.md#js8modem-authenticated-rf-backend) for token and tunnel configuration.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.
