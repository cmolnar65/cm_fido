# Anything Goes BBS

Anything Goes BBS is a WordPress plugin with host-side PHP workers for FidoNet mail, amateur radio packet networking, terminal access, caller files and chat.

The latest tagged release is [Anything Goes BBS 0.6.0](https://github.com/cmolnar65/cm_fido/tree/0.6.0). Use the Git revision in the BBS footer, in the Plugins list or at the terminal with `VERSION` to identify the exact build.

- [Manuals and references](docs/README.md) cover caller workflows, installation, and station operations.
- See the current `develop` checkpoint and installed-station evidence in the [development handoff](docs/development/Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification). The [TODO](docs/development/TODO.md) tracks open work and the [Word checklist](docs/development/Anything_Goes_BBS_0.5.3_Test_Checklist.docx) records installed verification.
- [Changelog](readme.txt) lists the changes by version.

## Start here

Upgrading an existing Fido Packet installation? Follow the [migration guide](docs/Upgrade-from-Fido-Packet.md) before activating this build.

1. Read [Features and Functionality](docs/Features-and-Functionality.md) for an overview of the plugin.
2. Follow the [Installation Guide](docs/INSTALL.md) to install the package and start the workers for the services you want.
3. Use the [Web Sysop Guide](docs/Web-Sysop-Guide.md) for WordPress administration, mail operations, and reports.
4. Use the [Terminal User Guide](docs/Terminal-User-Guide.md) for caller and sysop commands, and the [Winlink guide](docs/Winlink-User-and-Sysop-Guide.md) for Winlink setup, use and sanitized manual-poll diagnostics, including opt-in fixed and ordered allowlisted server-notice indicators.

This README covers [FidoNet mail](#fidonet-mail), [packet networking and terminal access](#packet-networking-and-terminal-access), [caller file areas and file echoes](#caller-file-areas-and-file-echoes), and [host requirements](#requirements).

## Current scope

- [Personal Mail](docs/Unified-Mail.md) combines Inbox, Sent, address book, drafts and permission-aware delivery indicators. [WordPress administration](docs/WordPress-Administration.md) groups configuration, reports and recovery into eight task areas.
- Web Terminal, SSH and ANSI Telnet share searchable help and caller menus. Expert and BBS-flagged users retain direct prompts. Caller themes follow the signed-in account.
- The [World BBS Directory](docs/Web-Sysop-Guide.md#world-bbs-directory) publishes the F1OYP listing and supports a single sysop approval for each update. The web directory shows route, hostname or IP, port, software and city in one row per BBS. Use `BBSLIST callsign or country` at the terminal.
- Partner and NET/ROM history, BID traces, RF delivery history and receiver diagnostics distinguish link activity, queued work and confirmed FBB delivery. Forwarding tools include airtime estimates, eligible AX.25 YAPP downloads and scoped link traces.
- FidoNet netmail, echomail, and opt-in file echoes with a host-side BinkP worker.
- Caller file catalog with moderated web uploads, web downloads, and direct single-file YMODEM or ZMODEM uploads and downloads over binary Telnet.
- Custom Node and Files screens for ANSI and native text callers.
- AX.25 packet networking, NET/ROM, Packet Personal Mail, bulletins, FBB forwarding (Port 1 and scheduled direct KISS, BPQtoAGW and VARA HF), White Pages, and NTS traffic.
- [JS8 transmit queue and receive diagnostics](docs/Web-Sysop-Guide.md#js8-transmit-queue-and-receive-diagnostics) support multiple pending requests, mailbox priority and regular forwarding turns. Sysops can inspect, hold, resume and cancel pending caller work in Packet Ports or the Console. Use `RX STATUS` and `RX BUFFERS` for receive diagnostics.
- [JS8 group mail](docs/Web-Sysop-Guide.md#js8-group-mail) and [microblog redistribution](docs/Web-Sysop-Guide.md#microblog-redistribution) are independent port options. Both default off.
- [Web routing](docs/Web-Sysop-Guide.md#js8-routing-and-delivery) adds Received Map path previews, JS8 delivery from Personal Mail, a private JS8 Outbox and sysop queue and history views.
- Completed individual JS8 MSG transmissions are saved in Personal Mail as **Sent via JS8 (delivery unconfirmed)**, without Packet forwarding. Direct copies follow the Console's accepted message and recipient syntax.
- Optional [JS8 cross-callsign web and terminal access](docs/Web-Sysop-Guide.md#js8-cross-callsign-transmissions) keeps the RF station identity, attributes text and deposits to verified callers and tracks addressed Personal Mail replies. Separate user and relay blacklists allow all eligible users and stations by default when enabled.
- JS8Call and JS8Modem live monitoring, a Received Map, heartbeats and permission-checked station queries. JS8Net supplies passive observations. Packet Station → Radio Ports shows received frame counts on enabled JS8 ports. The JS8 Console saves per-user `DEBUG` and `SHOWHB` display choices. Numbered sends show progress with `DEBUG OFF`. `TRACK ID` separates local TX duration from ACK and delivery status. Sysops can [choose who answers JS8 requests](docs/Web-Sysop-Guide.md#automatic-response-ownership) per port. The [relay controls](docs/Web-Sysop-Guide.md#js8-relay-permissions-and-limits) cover manual `RELAY` and `SEND VIA` paths, private `OUTBOX` tracking, controlled forwarding and return ACKs. Optional `SEND` prefers a direct two-way path and ranks eligible alternatives by hop count and freshness. Outgoing and incoming mailbox queues have separate opt-ins. All routing options default off. See [JS8 setup](docs/INSTALL.md#optional-js8call-radio-port).
- Terminal access, door games, Packet Chat, APRS, NNTP, Internet mail gateways, and Winlink, depending on the services enabled.
- [Upstream Internet mail](docs/INSTALL.md#upstream-isp-email-gateway) supports dedicated or shared POP3S mailbox collection with explicit recipient mappings, authorized SMTP delivery, and private incoming/outgoing MIME attachments (up to three, 1 MiB total) via browser Personal Mail or authenticated POP3S/SMTP. Packet and JS8 delivery remain text-only for this feature.
- Two-way APRS iGate with optional associated sender position gating and independent per-port RF downlink digipeater paths. See [APRS-IS gateway setup](docs/INSTALL.md#aprs-is-gateway).

- [Offline QWK and REP](docs/Web-Sysop-Guide.md#offline-mail) supports direct YMODEM/ZMODEM replies, owner-scoped Packet and FTN NetMail export/replies, new private submissions and ISP/JS8 pickup replies. QWKnet supports opt-in automatic node polling, an HTTPS hub endpoint, explicit private recipient mappings, sysop-managed files/voting exchange, and UTF-8/QWKE. Live peer acceptance is separate.

See the [deferred roadmap](docs/deferred-roadmap.md) for open interoperability checks.

## FidoNet mail

### BinkP receive, validation, and logging

On systemd hosts, Linux Syslog records use the `cm-fido-binkp` identifier. Inbound records include the peer, connection result, netmail import count, and echomail received/imported/duplicate/quarantined counts by area. Outbound records include the connected node, connection result, netmail recipient node addresses and message count, and echomail counts by area. Message subjects, bodies, personal sender/recipient names, and credentials are not logged. Review entries with `sudo journalctl -t cm-fido-binkp --since today`.

The receive phase accepts standalone `.pkt` files and, for authenticated peers, ZIP echomail bundles with `.zip` or ArcMail weekday extensions such as `.mo0`. Enable the PHP `zip` extension for the CLI PHP binary used by `cm-fido-binkp` and restart the service after enabling it. Receive limits are 10 MiB per file and 25 MiB per session. **BinkP files per session** accepts 1–100 files and defaults to 10. It applies to received files in either connection direction and to outbound batches of mail packets and queued file-echo objects. ZIP bundles can contain up to 100 top-level packets each, with a cumulative 100 MiB expansion limit per session and the same 10 MiB limit per packet. Each packet is validated and tossed separately. Completed bundles are removed after all their packets finish processing. Incomplete bundles and unreadable archives are retained in private staging, with member results in the BinkP log. 
The worker validates packet framing, source and destination AKAs, and the configured FTN packet password. It stages incoming files under generated names and records their SHA-256 and validation status. Validated private netmail and authenticated echomail are imported into separate dedicated database tables. Unknown or malformed echo messages are quarantined individually. Unknown-area quarantines generate or refresh one private netmail notice for the mapped Sysop administrator; admins can create/enable the area and retry messages or bulk-delete all unknown-area quarantines for that tag. Successfully processed authenticated packets are deleted; unverified packets remain staged for review. The optional **Accept unauthenticated netmail** setting is off by default. When enabled, missing BinkP and/or FTN packet passwords are accepted for private netmail to resolved WordPress recipients, which is marked unverified; echomail is never imported from an unverified packet. A supplied but incorrect password is still rejected. With the option off, unauthenticated netmail remains limited to `Sysop`. Logged-in users can compose and send private outbound netmail through an enabled BinkP node; outgoing messages are held in a separate owner-scoped table with delivery status. When an unauthenticated peer polls the listener, queued mail is offered only when the final recipient address exactly matches one of the peer's announced node numbers or AKAs.

### Caller file areas and file echoes

Enable the catalog in **Anything Goes BBS → Content & Services → File areas** after configuring private storage outside the web root. Set each area's list, download, and upload permissions separately. Verified callers can submit files for sysop review on the web. Eligible callers can browse and search with `FILES` over Telnet, SSH, or the browser terminal. Direct binary transfers use Telnet. Archive metadata listings show names and sizes without extracting files. ZIP, TAR and ARJ have PHP paths; optional libarchive-tools adds TAR.XZ, extended TAR, 7z, RAR and LHA/LZH. Corrupt archives, unavailable decoders and resource limits fail closed.

Enable inbound file echoes per password-protected BinkP link. An authorized TIC and its payload can arrive in separate sessions in either order. Pairing validates the area, filename, size when supplied, and CRC-32. Approved caller access is separate from the BinkP receipt. Automatic creation of unmapped areas is optional per link and starts those areas with caller access disabled. Recover legacy TIC provenance by catalog ID in File Settings only from a unique retained authenticated receipt with matching stored payload identity, CRC, file and original link. Missing/ambiguous receipts or legacy Replaces cannot be reconstructed. Recovery does not redistribute unless the sysop selects the separate queue checkbox; existing downlink and loop checks still apply. The optional wildcard Replaces setting is off by default. A safe basename pattern containing * or ? must identify exactly one already accepted received file in the same area with matching Origin. The sysop explicitly approves it; the target is rechecked at approval, and only the approved exact filename is propagated. No arbitrary deletion, broad wildcard or multi-file replacement is supported. In File Settings, configure a separate outbound FileFix password for an enabled authenticated BinkP node; use the outbound commands form to queue +TAG, -TAG, %LIST, %QUERY, %HELP or a bounded rescan. The request uses the existing private netmail queue, never displays the credential in the outbox, and does not confirm the remote subscription until a reply is received. Ordinary .ZIP files use the mail bundle path unless an agreed reserved prefix identifies a payload on that link.

Sysops can queue an approved local file and its generated TIC for a mapped upstream. The next authenticated session offers the pending objects and records an acknowledgment for each. Hatching does not call the peer on its own. See [installation and upgrade](docs/INSTALL.md#optional-caller-file-areas-and-binkp-file-echoes), [file-echo operations](docs/Web-Sysop-Guide.md#caller-file-areas), and [caller commands](docs/Terminal-User-Guide.md#caller-file-areas).

### Scheduled BinkP polls and Zone Mail Hour

In **Anything Goes BBS → Mail & Forwarding → Remote nodes**, enter **Poll Node** in minutes for each enabled peer you want WordPress to call. A blank field disables scheduled polling. Scheduled polls use the saved endpoint and credentials, falling back to the nodelist for an endpoint when available. The separate manual nodelist poll uses the exact advertised endpoint. WP-Cron checks for due peers every minute. On low-traffic sites, run WordPress cron from the system scheduler to keep poll times regular.

**ZMH** restricts new outbound BinkP connections to the remote FidoNet zone's published UTC mail hour. The checkbox is automatically enforced when the FidoNet nodelist indicates ZMH-only availability. A continuous-mail or additional online-hours flag prevents the implicit ZMH-only classification. Manual polls show the next available window outside it, and scheduled polls and queued outbound delivery wait. Inbound sessions can still pick up eligible queued netmail. No outbound call is made to a manually restricted peer when its network or zone has no known ZMH window.

### Netmail inbox

Incoming FTN Netmail displays the original sender date and time to the minute on the web, in the terminal and in the combined inbox. No timezone conversion is applied. Missing or invalid dates display as `Unknown`. Inbox paging and sorting still use receipt order. Other mail modes and outbound queue timestamps are unchanged.

Netmail schema 10 adds `reply_msgid` and `control_data` to the prefixed `cm_fido_netmail` table. New inbound FTN messages retain the sender's REPLY identifier when present. Compare the full identifier with the outbound `msgid` and verify both network addresses before attributing a response. A robot may omit REPLY.

The private JSON metadata follows Echomail's `kludges`, `seen_by`, `path` and `charset` fields. SOH lines retain their order, including repeated and unknown entries. Original numeric SEEN-BY lines are in `seen_by_lines` when present. For non-UTF-8 lines, `raw_base64` stores the original bytes by field and line index. Treat these values as private, untrusted input. Older messages keep their existing contents and have NULL control data. The upgrade cannot reconstruct discarded headers.

The user-facing BBS portal lives under the site's `/cm-fido/` URL prefix, rendered through WordPress rather than served from a physical directory. By default, `/cm-fido/` shows a branded landing page. An administrator can select a published WordPress page in **BBS Home Page** to replace that built-in content at this URL. The selected page remains available at its regular WordPress permalink as well. Current portal and netmail routes are:

- `/cm-fido/` — public BBS landing page.
- `/cm-fido/echomail/` — logged-in echomail area directory.
- `/cm-fido/echomail/{area-tag}/` — conversations in one area, grouped by reply chain by default; each user can switch to a sticky individual-message list.
- `/cm-fido/echomail/{area-tag}/thread/{root-message-number}/` — one conversation, with replies in chronological order.
- `/cm-fido/echomail/{area-tag}/{message-number}/` — one message; opening it advances that conversation's read cursor and the user's area high-water mark.
- `/cm-fido/echomail/{area-tag}/new/` — compose a local message or reply.
- `/cm-fido/netmail/` — private-message inbox.
- `/cm-fido/netmail/compose/` — compose and queue outbound private netmail.
- `/cm-fido/netmail/{message-id}/` — view a private message.

Users must be logged into WordPress. A normal user can list and open only messages delivered to their WordPress user account. An administrator's inbox defaults to mail addressed to their own account and offers an **All users’ mail** view for messages addressed to other accounts, plus unmatched messages and unverified mail addressed to `Sysop`. Under **Anything Goes BBS → Users & Security → FidoNet user mappings**, an administrator can map an FTN `To` name such as `Sysop` to a specific WordPress account. Explicit mappings take precedence; unmapped names fall back to exact username matching and then unique display-name matching. Ambiguous or unresolved names remain administrator-only. `Sysop` may be mapped only to a WordPress administrator; without an explicit mapping, it remains visible only in the administrator's all-users view. Messages are stored in the `cm_fido_netmail` database table, not as WordPress posts or comments, and deduplicated by FTN MSGID when present.

The inbox uses a responsive, spaced message list; opening a message shows its sender, recipient, FTN addresses, received time, and readable preserved body text. From a message, users can reply to the original sender when the message has a valid FTN origin address, forward a quoted copy to any final FTN address, or delete the message. Replies and forwards use the same route resolver as new messages. Quoted text is editable in the composer and is bounded by the normal outbound message size limit. Users can delete only messages delivered to their WordPress account; administrators can delete any inbox message. Deletions remove the selected message from the netmail table.

The compose screen accepts the final recipient's FTN address, whether or not the recipient is a direct peer. Users send as their own WordPress account; their display name becomes the FTN From name, and the site primary AKA is used as the origin. The sender resolves the final address to an enabled direct peer or an administrator-configured next hop. The packet header and BinkP session target the next hop; each packed message retains its final recipient, and `INTL` records the final destination and origin. A route can optionally set a message routing AKA for zone gates that expect the packed message address to point to the gate while `INTL` preserves the final recipient. After a message is queued, the user returns to the inbox and sees the outbox status. Each user can see only their own outgoing messages; administrators can see all users' outgoing mail. The outbox shows 10 newest messages per page, with numbered navigation and delete controls; a message currently being sent cannot be deleted. Delivery statuses are queued, sending, sent, failed, or awaiting route; failed messages can be retried. A message without a current route is retained as awaiting route and automatically queued when an administrator saves a matching route. When cron processes the queue, up to 100 pending messages for the same next hop are combined into one Type-2+ packet and sent in one BinkP session; any additional pending messages are handled by a subsequent queue event. `M_GOT` confirms the remote accepted the packet file, not that its recipient read it. The shared mail styles load on the plugin's BBS landing page, echomail directory/area/message/thread/compose routes, inbox, compose, and netmail message routes.

### Echomail areas

On the web, **Next Message** opens the next older unread post in the same area. **Previous Message** opens the next newer unread post. Controls appear above and below individual messages and conversations and are disabled at the boundaries. A conversation uses its highest message number as the starting point. Opening an individual reply on the web leaves earlier unread posts available. Opening a full conversation marks its displayed messages read.

Web and terminal Echomail lists and readers display the original FTN date and time as written by the sender, to the minute. No timezone conversion is applied. Missing or invalid timestamps show as `Unknown`. A grouped conversation shows the original timestamp of its highest-numbered published message. Rescans retain their original dates while list order, paging and unread tracking continue to use local message numbers.

Administrators create and manage areas under **Anything Goes BBS → Mail & Forwarding → Echomail areas**. Each area has a unique FTN tag, display name, description, enabled state, optional outbound BinkP uplink, and a per-area moderation setting with an optional assigned WordPress moderator. The uplink is selected from enabled remote-node peers and applies to new locally authored messages only; it does not restrict inbound echomail or backfill older local posts. Area tags are normalized case-insensitively, must not contain spaces or control characters, and cannot begin with `+` or `-`.

All logged-in users can read enabled areas. Users subscribe per area before they can post or reply; subscriptions, each user's per-area last-read high-water mark, sticky per-area grouping preference, and per-thread read cursors are stored separately. Message numbering starts independently in every area. The default list groups messages by their `REPLY`/`MSGID` chain, sorts threads with unread messages first and then by latest activity, and collapses replies until the thread is opened. Grouped and individual message headers each use a compact, aligned single-line row; conversation rows show a small expand cue, message count, and latest activity time. All unread messages are bold. The **Show all messages** / **Group replies** control is remembered for that user in that area. In the ungrouped view, individual message pages link to the previous newer message and next older message in the area, with unavailable directions disabled at the ends. Posts in an unmoderated area appear immediately. Local posts in a moderated area wait for the assigned moderator or an administrator to approve or reject them. Published inbound messages remain visible with their received network content intact.

Authenticated, packet-validated inbound echomail for configured enabled areas is imported and displayed as received. Area moderation does not hold or rewrite inbound network messages. Unknown area tags and malformed echomail messages are quarantined individually under **Anything Goes BBS → Mail & Forwarding → Echomail areas**; after creating/enabling an area, an administrator can retry unknown-area messages. Successfully processed packet files are deleted after their message data and quarantine entries are committed; the packet hash and import counts remain in the receive log. Failed processing leaves the packet staged for recovery. Duplicate messages are skipped using the area tag and `MSGID` when present, with a message fingerprint fallback when it is absent.

Echo records are stored in `cm_fido_echo_messages`, separately from private `cm_fido_netmail` and the owner-scoped outbound netmail queue. Echomail routes query only the echo tables; netmail routes continue using their existing private user-scoped checks. Message control data such as `MSGID`, `REPLY`, kludges, `SEEN-BY`, and `PATH` is retained separately from the readable body. The display hides control lines but keeps ordinary text such as tear and origin lines readable.

Published local posts in an area with an uplink are queued by message and peer, then packaged into Type-2+ echomail and sent through the existing IPv4-only BinkP client. Delivery is recorded only after the remote acknowledges the packet with `M_GOT`; transient failures retry with increasing delays while preserving the original message `MSGID`, so duplicate imports remain suppressed. Moderated messages enter the outbound queue only after approval. Inbound messages are not forwarded by this first outbound phase.

The `cm_fido_echo_area_links` table reserves per-area, per-peer downlink link state and request metadata for future Areafix subscription handling. No remote downlink request parser, controls, or public/admin management interface is enabled yet.

Outbound FTN echomail uses the primary AKA for the default network and the configured zone AKA for each isolated network. If the stored origin or MSGID conflicts with that identity, the delivery is marked failed before transmission. The packet builder adds `TZUTC: 0000` for UTC message dates (FTS-4008) and `TID: Anything Goes BBS <version>` for each exported message. It keeps the existing net/node order in `SEEN-BY` and `PATH`.

FTS-0004 describes the `AREA:` marker and the echo import/export model; it treats `SEEN-BY` as required and `PATH` as optional. FTS-0009 defines `MSGID` and reply linkage. FSC-0068 is a proposal (not an adopted FTS) with useful compatibility detail for area-tag normalization, control lines, `SEEN-BY`, `PATH`, and topology. Those packet conventions are separate from local application choices such as requiring a WordPress login, subscriptions, and moderator approval. FTS-0004 does not prescribe a pre-publication moderation gate. General Echomail Policy 1 applies to Zone One Backbone conferences and other conferences that adopt it; where it applies, the moderator oversees conference content and rules and is expected to post the rules at least monthly. It also prohibits automated censorship in passing/distribution and message changes that could cause duplicates. Before a configured area is linked for forwarding, its moderator, rules, and any restricted-distribution terms must be reviewed. This plugin's moderation setting applies to local posts only; imported messages are retained without changing their network content.

Relevant source documents: [FTS-0004 and FTS-0009 archive](https://telematique.org/fidonet/), [General Echomail Policy 1](https://www.fidonet.ch/f_echopol1.htm).

System configuration and node administration remain in **wp-admin**. WordPress rewrite rules are registered on activation and once during upgrade for an already-active installation.

The focused parser/toss regression checks can be run from the repository root with `php test_script/echomail_regression.php`.

### System configuration fields

- **BBS name** — BinkP `SYS` and the echomail origin name.
- **BBS Home Page** — optionally select a published WordPress page whose title and content replace the built-in landing page at `/cm-fido/`. By default, the built-in page uses the configured BBS name and links to netmail and the echomail group directory.
- **Sysop name** — BinkP `ZYZ`.
- **Primary and additional AKAs** — local addresses sent in `ADR` and used as packet origin addresses. Use addresses assigned to this system.
- **City, state/province, country** — combined for BinkP `LOC`.
- **Inbound hostname and port** — advertised endpoint for a separate mailer/listener; default BinkP port is 24554.
- **Inbound packet directory** — absolute filesystem path outside the web root where the service stages received packet files. Default: `/var/lib/cm-fido/inbound`.
- **PHN contact value** — optional BinkP greeting value.
- **NDL capability string** — BinkP capability description, default `115200,TCP,BINKP`.

The plugin derives `VER` from its name and version and uses UTC for BinkP `TIME`. Packet passwords and session credentials belong to individual remote-node links. Echo area tags and `SEEN-BY`/`PATH` data belong to individual areas and messages.

### Nodelist directory

Under **Anything Goes BBS → Mail & Forwarding → Nodelist**, an administrator can download and update the local directory manually. The update downloads the full list from `https://nodelist.5001.ru/download/latest?domain=fidonet`, checks its FTS-5000 header CRC, parses the hierarchy and node fields, and replaces the indexed directory rows only after the download and parse succeed. A failed or unchanged download leaves the existing rows in place. The settings screen shows the stored edition, entry count, last check time, last successful update time, and a directory search.

Scheduled updates are enabled by default and check daily at 3:00 a.m. in the WordPress site timezone. A check only rewrites the table when parsed directory entries have changed. Administrators can disable scheduling or select a weekly check and day from the same screen. WordPress cron is traffic-triggered, so a scheduled event runs when WordPress next processes cron after its due time. Changed imports and errors are written to the PHP error log, which is typically available in the Apache error log for web-triggered cron or manual updates. The settings screen shows the edition, last check, last successful directory refresh, and any recent update error.

The full file is used instead of NODEDIFF files so a missed or out-of-order diff cannot leave the directory out of sync. Remote-node passwords remain in the existing credential settings; public nodelist data never supplies or changes credentials. The **Search stored nodes** control searches without submitting or saving any settings form. Search by address, system, location, sysop, `Zone 1`, or `Net 1:105`; results show the currently resolved outbound next hop and route type, or the Hub/Host candidates and whether they are configured as enabled peers. This is a read-only preview and does not queue mail or connect to a node.

In **Remote-node credentials**, each row includes an optional nodelist search. Search by FTN address, system name, location, or sysop, then select an entry to fill the row's address and show its current public listing, advertised BinkP endpoint, and route preview. The search button and Enter key run a lookup without submitting the credentials form. The address field remains editable, and a valid address may be saved even when it is absent from the nodelist, including test nodes. BinkP and packet passwords are always entered separately by the administrator.

### Remote-node credentials

Under **Anything Goes BBS → Mail & Forwarding → Remote nodes**, add one row for each remote FTN address. For the laptop handshake test, use `1:999/998`; the server's local AKA remains `1:999/999`.

- **BinkP session password** is the password negotiated during the BinkP connection. Use the exact secret configured by the remote peer.
- **FTN packet password** is the separate password carried in packet headers. It is limited to eight letters or digits and saved in uppercase.
- **Enabled** controls whether the peer is accepted by the listener, available as a direct destination, and selectable as an outbound route next hop. **Remove node** deletes the row.
- **DNS name or IP / BinkP port** gives the outbound connection endpoint. Enter it for a private or unlisted node, such as `1:999/998` at `ko4yaw.duckdns.org:24554`. When blank, the plugin uses `INA` and `IBN` from the nodelist if available. A manual endpoint can be saved even when the FTN address is not listed.

Password inputs are blank when the page loads. A blank input keeps the saved value; select **Clear** to erase it. Credentials are stored in a separate, non-autoloaded WordPress database option and are not exposed through the plugin's REST settings. WordPress database backups include option data, so handle those backups as containing credentials.

The listener uses the **BinkP session password** for CRAM-MD5 authentication. After the handshake, it checks the **FTN packet password** in an inbound packet when one is configured for the matched peer. A node marked disabled is rejected. If a configured node has a BinkP password, the listener requires a valid CRAM-MD5 response and rejects no-password and plaintext attempts. Packet password and source/destination mismatches are staged with a quarantine status and are not imported. Authenticated, correctly addressed private messages are imported; echo messages remain staged.

### Outbound netmail routes

Under **Anything Goes BBS → Mail & Forwarding → Netmail routes**, administrators can route final destinations through configured BinkP peers. Add an exact FTN address, `Zone:Net`, zone number, or default match and select an enabled peer as the next hop. Explicit rules are checked in this order: exact address, net, zone. A matching rule takes precedence over automatic selection. If no explicit rule matches, an enabled peer whose AKA equals the final recipient is used directly. For other recipients in the local zone, the plugin reads the destination's Hub segment and net Host from the imported nodelist and selects the first matching enabled peer, preferring Hub over Host. A default route is the final fallback. Automatic host/hub selection does not infer cross-zone gateways; configure an explicit zone route for those. Every route and automatically selected host or hub must be an enabled peer with a usable BinkP endpoint.

For cross-zone routing, configure a zone rule such as match type **Zone**, value `2`, and select the reachable outbound Zone 2 gateway peer as **BinkP next hop**. If that gateway expects the packed message header to address the message to the gate, enter the gate's AKA in **Message routing AKA**. Leave this field blank for ordinary routing; `INTL` still carries the final destination and local origin. The next hop must be explicitly configured with its endpoint and credentials; the plugin does not assume a coordinator or gateway is reachable just because it appears in the nodelist.

The composer asks for the final recipient address and FTN name, never the next hop. If no direct peer, automatic host/hub peer, or route exists, the message is retained with **Awaiting route** status. Saving an administrator route or peer, or importing a changed nodelist, rechecks waiting messages and queues any that now have a usable path. The outbox shows the final destination and, when different, the `Via` next-hop AKA.

For normal routed transfers, the enabled next-hop peer record provides the BinkP AKA, manual or nodelist-derived endpoint, BinkP session secret, and FTN packet password. Crash / Direct transfers use the exact active recipient nodelist entry's BinkP endpoint; a matching enabled peer record may supply credentials but cannot change that endpoint. The packet password is placed in the packet header and is separate from the BinkP secret. If no session secret is saved, the client sends the BinkP no-password marker. The client verifies the remote announces the selected next-hop AKA and marks a message sent only after a matching `M_GOT` and batch completion. Each compose action queues a message for WordPress cron. WP-Cron runs when the site receives traffic; if `DISABLE_WP_CRON` is enabled or the site may receive no traffic after a send, configure a system cron to call `wp-cron.php` periodically.

Outbound BinkP sockets use IPv4 only. DNS hostnames are resolved through their IPv4 A records, and the client connects to a numeric IPv4 address. A host with no IPv4 address cannot be used for outbound delivery.

#### Outbound FTN packaging

Open **Anything Goes BBS → General Settings → Remote-node credentials**. In the uplink row expand **Outbound Netmail and Echomail**, then click **Save node credentials** after editing. The next hop controls packaging for the entire batch, including AreaFix and Netmail pickup during a BinkP session. Existing nodes keep extended, uncompressed packet names and follow global debug. Restart the listener once after installing the new worker.

- **Compression** selects None or ZIP. ZIP uses PHP zlib to deflate one completed Type-2+ packet per bundle. Missing compression support prevents that transfer. No BinkP PLZ negotiation is needed.
- **Packet filename** selects Extended or DOS 8.3. With ZIP and DOS 8.3, for example, `a1b2c3d4.zip` contains `a1b2c3d4.pkt`.
- **Bundle name (ZIP only)** selects `.zip` or ArcMail weekday. The latter uses eight random hex digits and the UTC weekday with sequence zero for each new basename, e.g. `a1b2c3d4.we0` on Wednesday.
- **Debug capture** can enable this link for one hour, follow global debug, or exclude it with Never. Keep current setting preserves the expiry. After the hour it follows global debug. Leave global debug off to capture just the selected link.

For an off-air test, set `CM_FIDO_TEST_WP_ROOT` to a disposable WordPress installation with this plugin enabled. Run `php test_script/ftn_network_isolation_regression.php` and repeat with `CM_FIDO_TEST_ZIP=1` and PHP ZipArchive installed to independently check the bundles.

#### Outbound packet debug

In **Anything Goes BBS → General Settings → BinkP advertisement**, select **Outbound packet debug** and save. This is off by default. It captures outbound FTN packets for one hour on links following global debug, including both Netmail Compose and AreaFix requests. Uncheck and save to stop early. Restart an existing listener after installing updated worker code.

The sender saves the original packet and, for ZIP links, the exact bundle before offering it. The private `outbound-debug` folder beside the inbound directory defaults to `/var/lib/cm-fido/outbound-debug`. The service account must be able to create it or own it with mode 0700. Packet files can contain passwords and other users’ mail. Keep them private and remove them manually after diagnosis. Expiry stops new captures and preserves saved files.

The matching `<offered-filename>.jsonl` records the offer metadata and SHA-256, verified `M_GOT` and remote `M_EOB` when observed. A saved packet alone does not establish transfer. A matching acknowledgment indicates file receipt only. AreaFix processing requires separate confirmation. Debug write failures go to the PHP error log and do not block mail.

For a one-message Crash / Direct retry, run `worker/cm-fido-resend-outbound.php` as the WordPress service account with the outbox row ID. With debug off, the prior failed attempt's `.pkt` bytes are not retained, so the first command rebuilds the same queued message data and MSGID, then saves those generated bytes outside the web root before sending. Reuse the saved file on later attempts to retransmit those exact packet bytes. ZIP links wrap the packet again. Queue filenames, sizes and hashes describe the offered file.

```sh
sudo install -d -o www-data -g www-data -m 0700 /var/lib/cm-fido/outbound-retry
sudo -u www-data php /var/www/cmolnar.com/wp-content/plugins/anything-goes-bbs/worker/cm-fido-resend-outbound.php --id=OUTBOX_ID --save-packet=/var/lib/cm-fido/outbound-retry/netmail-OUTBOX_ID.pkt --yes
```

For a byte-for-byte retry of the newly saved packet, replace `--save-packet=...` with `--packet-file=...` using the same path. Each packet is private mail and is saved mode `0600`; keep it protected. The script reports the IPv4 address and the BinkP phase that failed. A retry may create a duplicate if the remote accepted the earlier packet but its `M_GOT` response was lost.

To configure the private test endpoint, add a row under **Remote-node credentials** with address `1:999/998`, DNS name `ko4yaw.duckdns.org`, port `24554`, the same BinkP session password used by the standalone receiver, and **Enabled** selected. A nodelist entry is not required. Set the packet password only if the receiver is configured to check one. Then sign in as a WordPress user, open `/cm-fido/netmail/compose/`, enter the final recipient FTN address and name, subject, and message, and queue it. When sending directly to `1:999/998`, no route rule is needed. The status appears under **Sent and queued messages** on the inbox screen. The receiver's `M_GOT` confirms packet acceptance; its JSONL record and stored packet show validation details.

For a laptop test, the local command-line probe supports CRAM-MD5 without putting the secret in the command arguments. From the repository checkout, enter the same secret saved for `1:999/998` into a temporary environment variable, then run:

```sh
read -r -s -p 'BinkP password: ' CM_FIDO_BINKP_PASSWORD
printf '\n'
export CM_FIDO_BINKP_PASSWORD
php test_script/ftn_binkp_host_probe.php cmolnar.com --from=1:999/998 --expect=1:999/999 --password-env=CM_FIDO_BINKP_PASSWORD
unset CM_FIDO_BINKP_PASSWORD
```

The probe should report `M_OK secure`. Use the exact same case-sensitive BinkP session password on both systems. Do not put the password itself in the command line or logs.

To exercise inbound netmail receipt, use `test_script/ftn_binkp_payload_probe.php`. It builds a small Type-2 packet in memory with a synthetic private message to `Sysop`, connects from `1:999/998` to the server's `1:999/999`, and sends that packet using BinkP. The server's `M_GOT` response confirms it accepted and staged the file; eligible messages are also imported into the netmail store. If the server has an FTN packet password saved for the laptop peer, pass that secret through a second environment variable as shown:

```sh
read -r -s -p 'BinkP password: ' CM_FIDO_BINKP_PASSWORD
printf '\n'
export CM_FIDO_BINKP_PASSWORD
read -r -s -p 'FTN packet password (press Enter if none is configured): ' CM_FIDO_PACKET_PASSWORD
printf '\n'
export CM_FIDO_PACKET_PASSWORD
php test_script/ftn_binkp_payload_probe.php cmolnar.com \
  --from=1:999/998 --to=1:999/999 --expect=1:999/999 \
  --password-env=CM_FIDO_BINKP_PASSWORD \
  --packet-password-env=CM_FIDO_PACKET_PASSWORD
unset CM_FIDO_BINKP_PASSWORD CM_FIDO_PACKET_PASSWORD
```

The script sends one generated packet and does not read arbitrary files from your laptop. By default, its private `Sysop` test message is imported and marked unverified if the session has no BinkP password; with a configured peer password it is imported as authenticated. If **Accept unauthenticated netmail** is enabled, missing BinkP and/or configured packet passwords also permit messages to mapped recipients, marked unverified; wrong supplied passwords remain rejected. The packet password is uppercased to match the plugin's FTN packet-password storage convention. If no FTN packet password is configured for the peer, omit `--packet-password-env` and leave that variable out. After the probe, sign in as a WordPress administrator and open `/cm-fido/netmail/`; packet validation and import counts are also available in `/var/lib/cm-fido/handshakes.jsonl`.

#### Send ten LOCAL echomail test messages

Create and send ten public Type-2 echomail messages to the configured `LOCAL` area with `test_script/ftn_binkp_echomail_probe.php`. Confirm that `LOCAL` exists and is enabled under **Anything Goes BBS → Mail & Forwarding → Echomail areas** and that the laptop peer `1:999/998` is enabled. The generated messages have distinct `MSGID`s, `AREA:LOCAL`, origin lines, `SEEN-BY`, `PATH`, and a reply chain. The script can save the exact packet it sends; it does not read an arbitrary local packet file.

From the repository root on the laptop:

```sh
read -r -s -p 'BinkP session password: ' CM_FIDO_BINKP_PASSWORD
printf '\n'
export CM_FIDO_BINKP_PASSWORD
read -r -s -p 'FTN packet password (press Enter if none is configured): ' CM_FIDO_PACKET_PASSWORD
printf '\n'
export CM_FIDO_PACKET_PASSWORD
php test_script/ftn_binkp_echomail_probe.php cmolnar.com \
  --from=1:999/998 --to=1:999/999 --expect=1:999/999 \
  --password-env=CM_FIDO_BINKP_PASSWORD \
  --packet-password-env=CM_FIDO_PACKET_PASSWORD \
  --save-packet=test_script/echomail-local-10.pkt
unset CM_FIDO_BINKP_PASSWORD CM_FIDO_PACKET_PASSWORD
```

The saved packet path must not already exist; choose a new filename or remove the prior generated fixture before running again. If no FTN packet password is configured for `1:999/998`, omit `--packet-password-env=CM_FIDO_PACKET_PASSWORD` and the packet-password prompt/export/unset lines. After `M_GOT`, open `/cm-fido/echomail/LOCAL/` while logged in and confirm ten messages appear with area-local numbers. The inbound toss summary in `/var/lib/cm-fido/handshakes.jsonl` should report ten imported messages. The script prints a batch ID; rerun with that same `--batch-id=...` to resend the same ten message IDs and verify the toss reports duplicates instead of creating more area messages.

#### Standalone outbound test receiver

`test_script/ftn_binkp_test_receiver.php` is a receive-only BinkP endpoint for testing outbound transfers to a machine that does not run WordPress. It announces the receiver AKA (default `1:999/998`), accepts only the configured peer AKA (for this project, `1:999/999`), requires CRAM-MD5, and accepts full uncompressed Type-2/Type-2+ `.pkt` files. It validates packet framing and source/destination addresses, stores complete files using generated names outside the web root, and acknowledges storage with `M_GOT`. It does not toss mail into WordPress or log packet message bodies, names, or subjects. Files that fail packet checks are still retained for inspection and marked with a quarantine status in the log.

The receiver is test-only and is excluded from the plugin ZIP. Copy the script from the repository's `develop` branch to the test machine, or run it from a checkout. On the public test machine, create a private storage directory owned by the account that will run PHP:

```sh
sudo install -d -o "$USER" -g "$USER" -m 0750 /var/lib/cm-fido-test /var/lib/cm-fido-test/inbound
```

Run it with a temporary BinkP session password matching the password configured on the WordPress sender for peer `1:999/998`:

```sh
read -r -s -p 'BinkP test password: ' CM_FIDO_TEST_BINKP_PASSWORD
printf '\n'
export CM_FIDO_TEST_BINKP_PASSWORD
php test_script/ftn_binkp_test_receiver.php \
  --listen=0.0.0.0 --port=24554 --local=1:999/998 --peer=1:999/999 \
  --password-env=CM_FIDO_TEST_BINKP_PASSWORD \
  --inbound=/var/lib/cm-fido-test/inbound \
  --log=/var/lib/cm-fido-test/receiver.jsonl
```

The default bind address is `127.0.0.1`; use `--listen=0.0.0.0` only on the public test machine. Open TCP port 24554 in its host/provider firewall and point the WordPress outbound test connection at the test machine's DNS name. Restrict the firewall to the WordPress server's source IP when practical. The receiver accepts only the configured peer AKA but anyone who can reach the port can still attempt a handshake; CRAM-MD5 authentication is mandatory. Press Ctrl-C to stop it, then run `unset CM_FIDO_TEST_BINKP_PASSWORD` in that shell.

If the outgoing packet should have an FTN packet password, configure that same value at the sending system and give the receiver its expected value using `--packet-password-env`:

```sh
read -r -s -p 'FTN packet password: ' CM_FIDO_TEST_PACKET_PASSWORD
printf '\n'
export CM_FIDO_TEST_PACKET_PASSWORD
```

Add `--packet-password-env=CM_FIDO_TEST_PACKET_PASSWORD` to the receiver command above. Omit that option when packet-password validation is not part of the test. The BinkP session password and packet password are distinct credentials.

Each completed connection is written as one JSON object per line. Inspect transfer outcomes without exposing message content:

```sh
jq -r '.received_files[]? | [.remote_filename, .stored_filename, .status, (.packet_password_matches // "not-checked"), (.message_count // 0)] | @tsv' /var/lib/cm-fido-test/receiver.jsonl
```

The received `.pkt` files themselves are in `/var/lib/cm-fido-test/inbound`. Add `--syslog` to also write redacted session summaries to Linux Syslog.

### Install and start the Linux BinkP receive listener

The WordPress plugin supplies the PHP worker and a systemd unit template. WordPress activation does not start a network listener; a Linux administrator installs and manages the service separately. The listener needs PHP CLI and an available TCP port, normally 24554. It runs as an unprivileged service account, stores its JSONL log outside the web root in `/var/lib/cm-fido/handshakes.jsonl`, and creates the configured inbound directory on startup if it does not exist. The service account must be able to write to the configured path. After changing plugin files or the receive directory, restart `cm-fido-binkp` so the running worker reloads the code and settings.

1. Install and activate the plugin ZIP. In **Anything Goes BBS → Station Setup → Station identity**, save the BBS name, sysop, local AKA, location, and inbound packet directory. Under **FTN recipient to WordPress user mappings**, one WordPress administrator **MUST** have the exact FTN alias `Sysop`. This is required for private Sysop mail and for unknown-area quarantine alerts to reach an administrator's inbox. Use an assigned AKA for public network traffic; reserve test addresses for controlled testing. The default `/var/lib/cm-fido/inbound` works with the supplied systemd unit's `www-data` account on a typical Debian/Ubuntu host.
2. Confirm PHP CLI is installed and find its path with `command -v php`. Confirm port 24554 is available with `sudo ss -ltnp | grep ':24554'`.
3. Copy the unit template into systemd:

   ```sh
   sudo cp /var/www/wordpress/wp-content/plugins/anything-goes-bbs/worker/cm-fido-binkp.service /etc/systemd/system/cm-fido-binkp.service
   ```

   Replace the worker path `/var/www/wordpress/wp-content/plugins/anything-goes-bbs/worker/cm-fido-binkp-worker.php` with the installed plugin path. Replace `example.com` with the hostname used by the WordPress site. Adjust `/usr/bin/php`, `User=www-data`, and `Group=www-data` for the host. The worker automatically searches upward from its own installed location for `wp-load.php`, so no WordPress root argument is needed in the service. The service account must be able to read WordPress and write to `/var/lib/cm-fido`.
4. Start the listener:

   ```sh
   sudo systemctl daemon-reload
   sudo systemctl enable --now cm-fido-binkp
   sudo systemctl status cm-fido-binkp
   ```
5. To accept connections from outside the host, allow TCP port 24554 in the host firewall and any provider firewall. For UFW:

   ```sh
   sudo ufw allow 24554/tcp
   ```
6. Watch service and handshake records:

   ```sh
   sudo journalctl -u cm-fido-binkp -f
   sudo tail -f /var/lib/cm-fido/handshakes.jsonl
   ```

The unit enables `--syslog`. If PHP's Syslog functions are installed, the worker sends a compact summary with the `cm-fido-binkp` identifier and daemon facility; systemd/journald can collect these messages. JSONL logging remains enabled if PHP Syslog support is unavailable. The worker also writes startup and service errors to the systemd journal.

The session record marks a peer authenticated only after validating its CRAM-MD5 response against the password configured for one of its announced addresses. Greeting fields and unmatched address claims remain unverified. Each staged packet record includes the remote filename, generated local filename, byte count, SHA-256, packet source/destination, message counts, validation/quarantine status, and netmail import totals. The worker does not log message bodies or passwords. By default, an unauthenticated session can import only private `Sysop` netmail when packet-password checks pass. The optional **Accept unauthenticated netmail** setting also permits missing BinkP and/or packet passwords for private netmail addressed to any resolved WordPress recipient; those messages carry an **Unverified** label, and unverified packets remain staged. A supplied incorrect password is rejected, and unverified echomail is never imported. Restart the listener after changing this setting.

To stop and disable the listener:

```sh
sudo systemctl disable --now cm-fido-binkp
```

## Packet networking and terminal access

For a new installation, start with the [Packet Port 1](docs/INSTALL.md#packet-port-1--axip) and [Port 2](docs/INSTALL.md#packet-port-2--telnet-and-bpqtermtcp) sections of the Installation Guide. The sections below cover configuration details and protocol behavior.

### Amateur Radio Packet UDP listener (AX.25 links and NET/ROM routes)

Packet mail is an optional feature and is off by default. Enable **Enable Amateur Radio Packet Mail** under **Anything Goes BBS → Station Setup → Enabled features**, then save the station identity in **Anything Goes BBS → Station Setup → Packet identity** and configure the ports in **Anything Goes BBS → Ports & Radio**. The service reads the saved Port 1 UDP listener ports and enabled MAP rows; it does not change or share the BinkP listener.

Configure UDP peers with **Protocol = UDP** and raw AX/IP peers with **Protocol = Raw IP**. Raw IP uses IPv4 protocol 93 and has no port. Use **TCP-Master** for a peer that listens on TCP and **TCP-Slave** for a peer that connects to this worker. If a UDP MAP port is blank, the first configured UDP listener port is used. **SOURCEPORT** selects an existing local UDP listener for outgoing AX.25 frames. When blank it prefers a listener matching the configured UDP destination port. If the preferred port is unavailable on that address family, the first compatible UDP listener is used. **NOUPDATE** prevents a received frame from replacing the MAP destination IP or port. The configured hostname can still change its resolved address on DNS refresh. TCP MAPs use their connected streams. The MAP **B / Broadcast** checkbox controls whether the worker sends NET/ROM NODES route announcements to that peer. **NET/ROM crosslink** is a separate per-peer, default-off option. When selected, the worker sends one standard L3RTT NET/ROM I-frame after the AX.25 connection is established. This is an activation packet only; it does not enable recurring INP3 probes. Select it only for a mapped NET/ROM-capable peer.

For Raw IP, enable the CLI PHP `sockets` extension and grant only the AX/IP worker service `CAP_NET_RAW`. On systemd, create /etc/systemd/system/cm-fido-axip.service.d/raw-ip.conf with the following settings.

```ini
[Service]
AmbientCapabilities=CAP_NET_RAW
CapabilityBoundingSet=CAP_NET_RAW
```

Run `sudo systemctl daemon-reload` and `sudo systemctl restart cm-fido-axip`. Keep the service's unprivileged user. The IPv4 path and firewall must pass IP protocol 93 in both directions, and the remote MAP must point back to your reachable IPv4 address. UDP port forwarding only applies to UDP peers. The worker logs `raw_ip_listener_unavailable` if opening the raw socket fails and keeps configured UDP listeners running. Look for `raw_ip_listening: true` in the startup record and `frame_validated_queued` with `transport: raw_ip` for received frames.

For LinBPQ **AX/TCP**, configure complementary MAP modes. On a **TCP-Master** row the MAP port is the remote TCP port. On a **TCP-Slave** row it is the local TCP listen port and the MAP address identifies the allowed remote IPv4 address. Different remote addresses can share a local TCP-Slave port. Use distinct local ports if multiple peers connect from the same address. The worker reconnects TCP-Master streams after a failure and uses the same AX.25, NET/ROM, and FBB handling after it decodes a frame. AX/TCP MAPs use IPv4. UDP MAP keepalive values apply only to UDP.

Restart `cm-fido-axip` after changing these MAPs. The startup record lists `enabled_tcp_master_maps`, `enabled_tcp_slave_maps`, and `tcp_listener_ports`. Look for `axip_tcp_connected` for the transport, `frame_validated_queued` with `transport: tcp` for the received frame, and `ax25_link_connected` for the node link. The TCP-Slave port must be reachable from that peer. The raw-IP capability override is needed only for raw protocol 93.

Install the plugin, then copy `worker/cm-fido-axip.service` to `/etc/systemd/system/cm-fido-axip.service`. Replace the plugin path, PHP CLI path, service account, and `WP_SERVER_NAME` for the host. The unit runs independently from `cm-fido-binkp.service` as the unprivileged `www-data` account. Its default logs and frame queue are outside the web root under `/var/lib/cm-fido-packet`.

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-axip
sudo systemctl status cm-fido-axip
sudo journalctl -u cm-fido-axip -f
sudo journalctl -t cm-fido-axip --since today
```

Allow **UDP** through the host and provider firewalls for every configured listener port. Ports above 1024 do not require elevated bind privileges. After changing packet settings, restart the service so it reloads them. If the feature is disabled, the worker logs that state and exits without binding a socket.

The worker checks the AX.25 CRC/FCS and address chain, then accepts only frames whose source callsign matches an enabled UDP MAP row. It follows BPQAXIP's dynamic MAP endpoint learning: a valid frame from a mapped callsign updates that peer's runtime IP address and UDP source port. MAP callsigns are not cryptographic identities, so this behavior assumes the same trusted-peer/network protections as a BPQAXIP map. Unknown callsigns are rejected; the worker does not auto-add peers. Configured KEEPALIVE intervals are rounded up to BPQAXIP's approximately ten-second timer ticks and use the special nine-byte `Keepalive` UDP payload. This UDP transport keepalive is separate from an AX.25 link. The worker also recognizes incoming unframed `Keepalive` datagrams separately. AX.25 UDP datagrams are capped at BPQAXIP's 500-byte receive buffer.

Accepted frames are written as individual JSON queue records in `/var/lib/cm-fido-packet/ax25-inbound`, with the frame data base64-encoded and its FCS removed. Handled station-ID, valid NODES, and supported AX.25 link-control records are removed immediately by default. Connected-mode I-frames and unrecognized UI payloads remain in the spool until a packet-mail handler returns their queue IDs after durable storage, quarantine, or duplicate recognition. Incomplete FBB command lines and binary message records stay in the spool. Supervised Port 1 reception keeps unresolved claims, checkpoints and receiving BID reservations for recovery. Link-layer acknowledgement confirms that a frame was durably staged in the spool; it does not by itself consume application data. A periodic cleanup runs every 15 minutes, deleting stale temporary files after one hour, completed-record leftovers after one hour, and recognized handled records from older spool versions after one day. For short-term troubleshooting, add `--debug-spool` to the worker command to retain handled records for up to seven days; debug retention is off by default. The cleanup also removes expired debug records. The worker caps this spool at 10,000 records or 64 MiB, including debug-retained records. Its JSONL and Syslog events contain callsigns, endpoints, frame lengths, and validation outcomes, but never frame payloads. When **Automatic link initiation** is enabled (the default), the worker sends a modulo-8 SABM request to each enabled UDP MAP peer and also accepts inbound links. It handles simultaneous SABM attempts, retries unanswered requests using the configured Port 1 **FRACK** interval and **RETRIES** count, then waits **Link retry delay** seconds before starting another attempt cycle. Defaults are 5000 ms, 5 retries, and 300 seconds. A MAP peer that sends DM or DISC is retried after the configured delay. The setting can be disabled to return to listener-only link behavior. The worker responds to SABM/DISC and link supervisory traffic, and acknowledges in-sequence I frames only after their original validated records are durably staged. It parses AX.25 UI/PID `0xCF` NET/ROM NODES broadcasts addressed to either the local NODECALL or `NODES`, and publishes read-only route metrics to `/var/lib/cm-fido-packet/ax25-link-status.json`. For MAP rows with **B / Broadcast** selected, it originates a NODES announcement at startup, when the learned route table changes, and every 15 minutes. It sends at most eleven 21-byte route records per fragment, ten seconds apart, omits routes learned through the receiving peer, and logs only peer and frame-size metadata. These UI announcements populate node/route data but do not themselves establish a connected-mode crosslink. The route table reports **Uplink** while a link is connected but has not received a connected-mode PID `0xCF` I-frame, and reports **Node-Node** only after such a frame is accepted. The NET/ROM crosslink checkbox sends one L3RTT activation I-frame to the selected peer after connection; if BPQ does not send NET/ROM traffic back, the local link remains accurately shown as Uplink. On BPQ, a neighbour route can be attached only when the port permits it (normally a nonzero `QUALITY`; `INP3ONLY` also permits it but changes the port's routing behavior). The LinBPQ-style route table at `/cm-fido/packet/routes/` shows port, peer callsign, route quality, candidate node count, connected-link frames received, all validated frames accepted into the spool, retries, retry percentage, MAXFRAME, FRACK, last-heard time, queued frames, remote quality, SRTT, and remote SRTT where available. The accepted-frame count includes UI `ID` and `NODES` broadcasts even when no AX.25 link is connected; it and last-heard time update only after the frame has been queued successfully. **ALLOWINP3** and **ENABLEINP3** are separate Port 1 settings and default off. ALLOWINP3 accepts and echoes valid INP3 RTT requests; ENABLEINP3 also sends an RTT probe every four minutes over an already connected modulo-8 link. The worker uses a one-frame information window for these control messages, with a five-second acknowledgement timer and up to two retransmissions. Local SRTT is calculated in LinBPQ's 10 ms ticks with 80/20 smoothing; the page converts it to milliseconds. Remote SRTT is learned only from a valid peer request. The engine still reports **N/A** for retry percentage and per-peer MAXFRAME; FRACK is shown from the configured Port 1 value. Node count is the number of distinct destinations with a usable advertised route through a peer among the best three candidates. Learned entries age out using the supplied BPQ reference values (`OBSINIT=5`, `NODESINTERVAL=15` minutes); indirect entries below the reference `MINQUAL=85` are excluded. Local port `QUALITY` must be set to a positive value for route quality calculations. The worker does not negotiate SABME/modulo-128 or expose packet payloads or endpoint IP addresses. Signed-in users can view the table; it refreshes every 15 seconds and shows the worker status as unavailable if the snapshot is older than 45 seconds or predates the current route-metrics schema. Restart `cm-fido-axip` after installing an updated plugin so the running worker loads the new code and settings.

For an enabled Port 1 MAP, **Maintain link** optionally enables independent reconnect and idle AX.25 validation. It defaults off and requires Automatic link initiation. After 60 seconds without received link activity the worker polls with RR(P), uses FRACK and RETRIES for a missing final response, and reconnects the affected peer after at most 30 seconds or the shorter configured Link retry delay. Direct FBB handoffs and terminal reservations take precedence; a direct mailbox session may still disconnect. Save the setting and restart the AX/IP worker. See the [sysop guide](docs/Web-Sysop-Guide.md) for details.

The worker also recognizes `BBS` (case-insensitive) on an established connected-mode link, which supports BPQ nodes whose connect script enters the mailbox with that command. It replies with a BPQ-style SID advertising **B2** (which includes B1 CRC and LZHUF support) and **F** (FBB forwarding), followed by the prompt `de <NODECALL without SSID>\r\n`—for example, `NODECALL=KO4YAW-7` produces `de KO4YAW>`. It accepts standard `FA` (compressed B1) and `FB` (uncompressed fallback) proposals and `FC EM` B2 proposals, up to five messages per proposal block. Binary records are checked for valid headers, bounded sizes, and FBB block checksums; B1 payloads are CRC checked and LZHUF decoded using a bounded embedded length. A classic compressed `FA` proposal can advertise a size that differs from the validated payload length. B2 payloads additionally require a matching `MID`, a supported `Type` (Bulletin, Private, or Traffic), and an exact `Body` byte count. Interrupted B1/B2 transfers can resume when the peer reoffers the same message and the saved compressed prefix matches. The worker validates the resumed block checksum and the CRC of the reassembled message. Uncompressed transfers restart at zero. A completed bulletin with a valid area tag and BID is stored with the next per-area message number; a new area is created from that incoming message when needed. Invalid bulletin content or area tags are quarantined without creating an area, and a missing-BID bulletin is quarantined after completion. The complete original message, B2 headers, and `@` route metadata are retained. A BID is reserved globally before acceptance; a duplicate is rejected in the proposal response, logged with its source MAP peer, and never stored. Complete bulletin rows that cannot yet be tossed remain durably pending for retry. Personal and NTS messages stay in the private deferred-message table for their future handlers. FBB session buffers are checkpointed under the configured AX/IP spool directory while a transfer is active. If a single B2 offer was interrupted before the body arrived, the supervised receiver can reuse its reservation for a matching reoffer from the same peer after checking the archived offer and current message storage. See [AX/IP recovery and sign-on diagnostics](docs/AXIP-Persistence-and-Isolation.md).

#### Port 1 dynamic MAP admission

All three compatibility switches are off by default. They apply to UDP and raw IPv4 AX/IP. TCP still requires a configured peer.

| Option | Behavior |
| --- | --- |
| **AUTOADDMAP** | Learn a temporary MAP from an unconfigured frame's AX.25 source and IP endpoint. Use it for direct terminal connects and include it in the outgoing NODES broadcast cycle. |
| **AUTOADDQUIET** | Learn the same temporary MAP and allow direct terminal connects without sending NODES broadcasts to it. If both auto-add switches are selected, quiet mode wins. |
| **DONTCHECKSOURCECALL** | Admit valid unconfigured frames for monitoring, MHEARD, and the isolated interactive login without learning a reply MAP. This overrides both auto-add switches. |

A temporary MAP is held in memory for 15 minutes since last activity, with a limit of 32 entries and four per remote IP. Learned endpoints cannot replace enabled static MAPs. Unconfigured stations can use an interactive login, but cannot inject routes into the trusted NET/ROM table or enter the FBB forwarding or mail spool paths. Promotion to forwarding requires an explicit configured MAP. Identifying a callsign or IP address is not cryptographic authentication.

Forged frames can consume temporary slots. With AUTOADDMAP, a forged source address can also attract outgoing NODES packets, which expose routing information and may reflect traffic to another host. AUTOADDQUIET avoids those broadcasts. DONTCHECKSOURCECALL widens the input processed by the monitor and interactive login. Use these options only on the networks where they are needed, and restrict protocol 93 or the UDP listener at the firewall where practical. Restart `cm-fido-axip` after saving the options.

Each new temporary MAP logs `axip_temporary_map_learned` with the callsign, endpoint, transport, admission mode, broadcast setting, and initial expiration. Activity refreshes the expiry without repeating the discovery entry. An `axip_temporary_map_expired` event identifies a retired entry.

```bash
sudo tail -F /var/lib/cm-fido-packet/axip.jsonl | grep --line-buffered 'axip_temporary_map_'
```

### Port 2 terminal services

ANSI Echomail and Packet bulletin readers show aligned message number, unread status, sender, UTC date and time, and subject on terminals at least 68 columns wide; narrower terminals retain the compact list.

See the [Terminal User Guide](docs/Terminal-User-Guide.md) for BBS, FIDO, Files, and sysop commands. Configure custom terminal screens, drag-and-drop menu trees, caller-specific root menus and the interactive CP437 ANSI artwork editor under [Terminal Screens](docs/Web-Sysop-Guide.md#custom-node-and-files-screens). Existing navigation remains the default. Native stdio and Usurper doors may be individually enabled for the browser after sysop compatibility confirmation. Door input blocks interrupt, suspend, EOF and other non-game control keys; only enable trusted doors with no shell or host escape (not an OS sandbox). See [door setup](docs/INSTALL.md#terminal-doors-and-caller-accounts).

#### Install the Telnet service

Enable Amateur Radio Packet Mail and save a valid **NODECALL** in the general settings. Save **Packet Ports → Port 2: Telnet Server** with **TCPPORT** and **FBBPORT**. Save **MAXSESSIONS** under **Terminal Settings**. From the installed plugin directory, copy and edit the service template:

```sh
sudo cp worker/cm-fido-telnet.service /etc/systemd/system/cm-fido-telnet.service
sudoedit /etc/systemd/system/cm-fido-telnet.service
```

Set `WP_ROOT` to the directory containing `wp-load.php`, `WP_SERVER_NAME` to the site's host name, and `ExecStart` to the correct PHP CLI executable and installed `worker/cm-fido-telnet-worker.php` path. Use the same unprivileged `User` and `Group` as Port 1 when you want monitoring or the terminal handoff. The template can keep `WorkingDirectory=/`.

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-telnet
sudo systemctl status cm-fido-telnet --no-pager
telnet 127.0.0.1 8010
```

Use the saved **TCPPORT** if it differs from 8010. Restart `cm-fido-telnet` after deploying new worker files. The running worker reloads saved Port 2 and terminal settings about every 10 seconds. Reconnect for per-session changes. See startup and session events with `sudo journalctl -u cm-fido-telnet -n 50 --no-pager`.

The service listens on `TCPPORT`, with IPv4 bind address `0.0.0.0` by default. Set `CM_FIDO_TELNET_BIND` in the service environment to select another IPv4 or IPv6 address. Each caller gets an independent terminal state. Once `MAXSESSIONS` is reached, new clients receive a busy response. Idle sessions expire after 15 minutes. With `LOGGING` enabled, the journal records session open, close, and capacity events without recording terminal input.

Enter `?` at the node prompt, `BBS` to enter the mail menu, and `?` there for the BBS command list. `NODE` returns to the node, and `BYE` closes the terminal. BBS expert mode is session-local. Telnet asks for a username and password before showing the menu. Use the imported BPQ callsign or the approved linked WordPress username. The imported packet password and the linked WordPress password are both accepted when available. Telnet carries credentials in cleartext over the network; use SSH where you need encrypted transport. An approved imported identity without a linked WordPress account gets user-level menus and its own FidoNet mailbox. CMS gateway operation remains deferred.

At the node prompt, approved linked packet users can use `MON 1` over Telnet or SSH to watch live Port 1 AX.25 frame metadata in UTC. Each line shows direction, callsigns, frame type, control byte, PID where present, and length. `MON OFF` (or `MON 0`) stops the feed. The display pauses while in BBS, FIDO, or an outbound terminal connection. BPQTermTCP clients use their own monitor controls.

#### FidoNet terminal mail

Enter `FIDO` at the node prompt over Telnet, SSH, or an interactive AX/IP session. A guest terminal prompts for a personal login. The menu opens your own netmail. `BBS` opens the packet mailbox from the node prompt.

| Command | Action |
| --- | --- |
| `NETMAIL` | Return to the private netmail inbox and reset its listing. |
| `AREAS`, `AREAS MORE` | List enabled echomail areas and show your subscriptions. |
| `AREA <tag>` | Open the selected echomail area and reset its listing. |
| `SUBSCRIBE`, `UNSUBSCRIBE` | Change your subscription to the selected area. |
| `L` | List the next 20 messages in your inbox or selected area. An asterisk marks unread echomail. |
| `R <number>`, `REPLY <number>` | Read or reply to a message in the current inbox or area. |
| `S` | Compose netmail or post in the selected echomail area. End with `/EX` or Ctrl-Z. Use `/ABORT` to discard the draft. |
| `QUEUE`, `QUEUE MORE` | For sysops, list queued or undelivered netmail with its destination, age, status, and last error. |
| `NODE`, `BYE` | Return to the node prompt or log off. |

A packet user without a linked WordPress account or saved name supplies a **Full Name** on the first send. A linked account shares netmail, echomail subscriptions, and reading progress with the website. Linking imports packet reading progress and fills in area subscriptions where the WordPress account has no existing area state. Echomail posting requires a subscription and follows the area's moderation rules. Terminal netmail uses normal routing and the configured FTN origin. Site administrators can manage delivery from the web inbox. Either accepted password grants sysop access when the packet identity is linked to a current WordPress administrator.

After updating the plugin, restart `cm-fido-telnet` and `cm-fido-axip` so their existing worker processes load the new terminal commands.

#### Terminal mail verification checklist

Run these checks on a test installation with a cooperating FTN peer and test accounts.

1. **Transports and packet mail.** Open `FIDO` over Telnet, SSH, and interactive AX/IP. Check that a guest needs a personal login and that a mapped SSH key opens only its assigned account. Return with `NODE`, open `BBS`, and read and send packet personal mail and a bulletin using the existing packet workflow.
2. **First-send name.** Sign in as an approved, unlinked packet user with an empty Name field. Start a netmail draft and enter a full name when prompted. Confirm the saved profile uses that name, a second draft skips the prompt, and a delivered message shows the full name and configured local FTN origin.
3. **Username and full-name delivery.** Send two distinct inbound netmails to the local FTN address, one addressed to the WordPress username and one to the same account's profile Name. For example, `cmolnar` and `Chris Molnar` should both appear in the `cmolnar` inbox.
4. **Duplicate names.** Give two test accounts the same full name. Send netmail from one account and have the expected peer reply with a `REPLY` reference to that outgoing `MSGID`. Confirm delivery only to the originating mailbox. Send a separate message to the shared name without a reference and confirm it remains unmatched for sysop review. Repeat with a mismatched source address and confirm it also remains unmatched.
5. **Account linking.** Receive and queue netmail as a packet-only user. Subscribe to an echo and read a post. Link the packet identity to an existing WordPress account and reconnect. Confirm the previous inbox and queued mail appear in the terminal and web views alongside the account's existing mail, and check echomail subscription and reading progress.
6. **Sysop access.** Log in as the same linked administrator once with the packet password and once with the WordPress password. Confirm both sessions open the administrator's own inbox and can use `QUEUE` for delivery metadata. Confirm an ordinary user cannot use `QUEUE` and that it provides no way to open another user's message.
7. **Echomail moderation.** In a moderated area, verify posting requires subscription. Subscribe and submit a post or reply. Confirm it remains pending and hidden from readers until approved through the web moderation queue. Read the published post in the terminal and confirm the linked user's reading progress is reflected on the web.

#### Enable SSH on Port 2

On a Debian-style systemd host with OpenSSH Server installed, first install and configure the Telnet service above. Save the intended **SSHPRT** in WordPress. From the installed plugin directory, run:

```sh
sudo sh worker/setup-cm-fido-ssh.sh /path/to/operator.pub
```

The setup reads **SSHPRT** from WordPress and starts a dedicated `cm-fido-ssh` service with its own host key. It provisions the `cm-fido-terminal` account for key-only menu access and installs a drop-in for the Telnet worker's local bridge. The host's existing SSH service keeps its configuration. Pass an authorized-keys file containing one public key per line to replace the terminal's key list. Run setup again without a key file after changing **SSHPRT** or if you need to reapply the configuration. For a nonstandard WordPress layout or host name, use `sudo WP_ROOT=/path/to/wordpress WP_SERVER_NAME=example.com sh worker/setup-cm-fido-ssh.sh /path/to/operator.pub`. Use `sudo systemctl status cm-fido-ssh --no-pager` to check the listener and `sudo journalctl -u cm-fido-ssh -u cm-fido-telnet -n 50 --no-pager` to diagnose startup.

Connect with `ssh -p 8022 cm-fido-terminal@your-host` (use the saved port if different). SSH opens the same menu as Telnet and shares the Port 2 **MAXSESSIONS** cap. Unmapped keys open the guest terminal. To associate a key with an approved WordPress packet user, prefix its line in the root-managed authorized-keys file with `environment="CM_FIDO_PACKET_USER_ID=123"`, substituting the WordPress user ID. Pass that file to the setup script. Only the dedicated sshd accepts this key option. The terminal confirms the linked packet profile and never uses the SSH account name as a WordPress identity.

#### Enable BPQTermTCP monitoring

1. Set **FBBPORT** to the desired TCP port, normally **8011**, then restart `cm-fido-telnet`. A value of **0** disables this listener. Telnet, SSH, and BPQTermTCP share **MAXSESSIONS**.
2. Run the updated `cm-fido-axip` worker to publish Port 1 monitor data. After deploying this update, restart both workers. By default the monitor file is `/var/lib/cm-fido-packet/ax25-monitor.json`. With a custom Port 1 status path the file is placed beside that status file. For a custom Port 1 status path, set `CM_FIDO_PORT1_STATUS` in the Port 2 service to that same status path, or set `CM_FIDO_PORT1_MONITOR` in both services to an explicit monitor path.
3. In BPQTermTCP, set the host and **FBBPORT**, then enter the packet callsign or linked WordPress username and its password. Select **Port 1** in the Monitor menu. Use the dedicated FBBPORT in BPQTermTCP or QtTermTCP; use TCPPORT for a normal Telnet client. The client and listener use BPQTermTCP's own sign-on and monitor framing on this port.

Port 1 monitoring requires an approved linked packet profile. The monitor shows callsigns, direction, control and PID values, and frame lengths for configured MAP activity. Credentials, mail bodies, terminal payloads, and non-MAP login sessions are excluded. TX, control, NODES, and UI-only filters apply. Sessions on **FBBPORT** send credentials without encryption.

#### NET/ROM transit on Port 1

**Enable NET/ROM transit** defaults to off. With it enabled, only enabled static MAP peers with **Allow transit** checked can send or receive switched traffic. UDP ingress for these peers must match a resolved address on the MAP row. Temporary MAPs remain ineligible. Restart `cm-fido-axip` after changing these settings.

Start with two known MAP peers and leave **Prefer INP3 routes** off to use classic NODES quality. Enable **Prefer INP3 routes** along with **ALLOWINP3** and **ENABLEINP3** when introducing INP3 peers. Transit prefers direct eligible destinations, then fresh measured INP3 candidates when configured, with classic NODES candidates as fallback. A failed next-hop connection can fall back before the packet is handed to AX.25. AX.25 owns delivery and retries after that handoff.

The worker leaves locally terminated circuits and their `CONNECT` route selection on the existing path. Active FBB and direct terminal sessions take priority on shared links. The AX/IP log records `netrom_transit_route_selected` and `netrom_transit_dropped` events.

#### Interactive login over AX/IP

A direct AX.25 connection addressed to the configured NODECALL from a station outside the MAP table starts an isolated terminal login. An endpoint-verified base callsign can also start an interactive login separately from its configured MAP callsign with an SSID, for example `KO4YAW` alongside `KO4YAW-15`. The configured node uses its full MAP callsign for forwarding. Use the same username and password rules as Telnet. These sessions have separate limits and never enter the MAP, FBB forwarding, route advertisement, or packet spool paths. AX/IP does not encrypt credentials.

A linked, approved WordPress user with Manage Options can see the BBS sysop menu. `FWD` reviews forwarding partners and `EU callsign` reviews user flags. Administrative changes are made in WordPress. Unlinked imported accounts and linked non-admin users get user-level commands.

#### Enable the Port 1 terminal handoff

Install the updated `cm-fido-axip.service` unit, preserving your existing site path, arguments, and service account. The new runtime directory and `CM_FIDO_PORT1_TERMINAL_SOCKET` setting enable the bridge. Port 1 and Port 2 must run under the same unprivileged Unix account. Reload systemd and restart both workers. Re-run the SSH setup script to enable key-to-user mapping. If Port 1 uses a custom status path, set `CM_FIDO_PORT1_STATUS` to that path on the Port 2 service. Both workers use `/var/lib/cm-fido-packet/terminal-activity.json` for short-lived user presence. If you use `CM_FIDO_TERMINAL_STATE` to change that path, set the same value for both services and make its parent directory writable by their service account.

Approved linked users can run `NODES [call-or-alias]`, `NODES VIA neighbour`, `LINKS [peer]`, `ROUTES [peer]` or `ROUTES V`, and `STATS` against Port 1's current snapshot. `MHEARD port [callsign-pattern]` shows elapsed time since each station was last heard. `MHU port [callsign-pattern]` shows the absolute time in UTC. Both require a port number. Port 1 lists its MAP peers when **MHEARD** is enabled. Enable **MHEARD** in **Terminal Settings** to track authenticated Telnet, SSH, and BPQTermTCP users. `MHEARD 2` and `MHU 2` show the last activity and transport for each callsign. The list keeps the latest 128 callsigns across restarts and stores no remote IPs or credentials. Reconnect to Port 2 after the worker picks up the setting. The default history path is `/var/lib/cm-fido-packet/port2-mheard.json`. To override it, set `CM_FIDO_PORT2_MHEARD` to the same private file path in both service environments. `USERS` shows active authenticated terminal sessions by callsign and transport. `INFO`, `PORTS [1|2]`, `VERSION`, `BBS`, `BYE`, and `?` are available at the node prompt. When Packet Chat is enabled, signed-in terminal users can enter `CHAT [topic]` and share conversations with signed-in WordPress users at `/cm-fido/packet/chat/`.

`CONNECT [1] callsign-or-alias` uses an outbound NET/ROM circuit over an existing Node-Node link when it has a live next hop. The circuit can coexist with other terminal circuits and forwarding on the same link. If no live NET/ROM next hop is available, a direct connection still requires an idle enabled AX/IP MAP peer outside the forwarding reservation. A learned alias can select a direct MAP peer or a destination reached through a neighbour. If multiple nodes use the alias, enter the callsign. Type `/DISCONNECT` to return to the local prompt. If the remote node disconnects, `CloseOnDisconnect` controls whether the SSH terminal closes or returns to the local prompt.

#### Use packet mail from the terminal

Enter `BBS`, then `?` for the mail menu. The terminal starts in the personal inbox.

| Command | What it does |
| --- | --- |
| `AREAS`, `AREA tag`, `AREA -` | List enabled bulletin areas, select one, or return to personal mail. |
| `L [n or n-n]`, `LR`, `R n` | List or read messages in the current inbox or area. `LR` lists oldest first. |
| `LB`, `LP`, `RP n` | List bulletins in the selected area, list personal mail, or read a personal message even when an area is selected. |
| `S`, `SP [CALL[@ROUTE]]`, `SB [@ROUTE]` | Compose in the current inbox or area, send personal mail, or post to the selected area. |
| `SR n [@ROUTE]`, `SRP n [@ROUTE]` | Reply in the current inbox or area, or reply to personal mail directly. |

Use `/EX` or Ctrl-Z to submit the draft, or `/ABORT` to discard it. The terminal and the WordPress Packet Personal Mail and Packet Bulletin compose pages use the same send backend. Personal mail requires **Permit Email**. Bulletin posting requires **Allow Sending Bulls**, an enabled area, and bulletin posting enabled in Packet Mail Settings. Existing local delivery and forwarding rules apply. Bulletin message numbers are scoped to the selected area, and personal mail is scoped to the authenticated user.

### Packet Station home page

When **Enable Amateur Radio Packet Mail** is active, the default BBS home page includes a **Packet Station** card, and the separate station landing page is available at `/cm-fido/packet/`. It uses the configured Port 1 `NODECALL` as the station callsign. Visitors see the station identity and a login prompt; signed-in users can open the live packet route table or NET/ROM node directory at `/cm-fido/packet/nodes/`. The station's **Communications** section links to the logged-in bulletin browser at `/cm-fido/packet/bulletins/`, with area and numbered message pages. Packet Personal Mail has its own private mailbox. NTS traffic stays in private deferred storage. The node directory sorts learned nodes by alias or callsign, and its **Nodes with traffic** view lists destinations seen in connected-mode NET/ROM I-frames. Selecting a node opens its detail page with learned neighbour routes. Frame totals and observed NODES counts are runtime values for the current learned-route cache; per-node RTT, BPQ software identity, and hop count are shown as unavailable because the current NODES route advertisements do not supply those values. Disabling Amateur Radio Packet Mail hides the BBS card and returns a 404 for packet station pages.

#### Port 1 mailbox forwarding

In **Anything Goes BBS → Mail & Forwarding → Forwarding partners**, an enabled FBB partner can use direct AX.25 mailbox entry or **Open mailbox over NET/ROM on the mapped node**. The NET/ROM option opens a mailbox circuit on the mapped node and can reuse its AX.25 link. Use it for a peer such as a JNOS node that presents its mailbox through NET/ROM. Enable **Request reverse** to ask that partner for queued mail and bulletins. Forward and reverse polls have independent schedules. See [Port 1 forwarding setup and diagnostics](docs/INSTALL.md#8-configure-port-1-bbs-forwarding).

After an outbound FBB session fails, automatic forwarding, reverse polling, queued-mail attempts and Mail For pickup to that peer on the same port wait at least five minutes (300 seconds). Existing partner cards need no changes. The cooldown is worker-local and is cleared by worker restart; the existing queued-message retry delay can also apply. An explicit sysop `FWD call NOW` request on Port 1 may override the cooldown once, but not Allowed times, disabled or unavailable transports, active conversations or terminal reservations. A local modem-busy or unavailable connection request is not a failed established session. The shared inbound FBB/MBL receiver rejects known BIDs before attempting an INSERT, preserves atomic duplicate protection across workers, and logs genuine reservation failures separately.

Scheduled direct RF mailbox forwarding uses the existing partner card. Enable forwarding and FBB blocked mode; leave NET/ROM mailbox off. Set **Allowed times** (HHMM-HHMM in the WordPress site time zone), forward and reverse intervals, and Request reverse as needed. Start the Connect script with `C 3 XX9XXX` (replace 3 with the actual enabled transmit-capable KISS, BPQtoAGW or VARA HF logical port, and XX9XXX with the remote station). Put `BBS` on a separate line if the remote node requires mailbox entry. `C 1 XX9XXX` and existing implicit MAP selection continue to use Port 1. A `TIMES HHMM-HHMM` block can select a different port at different times; the partner's Allowed times still applies. Port 2, JS8, listen-only and unavailable ports cannot originate FBB. RF connections need no AX/IP MAP and do not fall back to Port 1. The selected worker reuses FBB queue claims, BIDs, transfer negotiation and reverse receipt. VARA HF outbound calls use the configured modem callsign; incoming ordinary terminal sessions remain unchanged. Manual `FWD call NOW` is still a Port 1 control. Shared KISS/VARA transmitter coordination is not implemented; avoid overlapping schedules when sharing a transmitter. Live interoperability and RF acceptance remain pending.

See the [installation guide](docs/INSTALL.md#scheduled-direct-rf-mailbox-forwarding).

#### Bulletin subjects and dates

Classic binary FBB uses the title from the transfer header. B2 uses the envelope subject. Existing rows whose title was previously taken from an `R:` routing line show **(no subject)**. Bulletin areas come from the proposal destination or the B2 `To:` area. WordPress sorts bulletins by the B2 posting date, the earliest valid classic FBB routing timestamp, or local receipt time when neither is available. The detail page shows when the bulletin was received. Terminal lists and reads use the existing area message numbers. Display text is made compatible with WordPress storage while the original packet bytes are retained.

#### Packet station tools

**Station Pages** links to **Display MHeard** by port and day and to **KISS Ports** for modem and frame status. **Packet Routes** includes UDP and raw IPv4 MAP peers. KISS ports use configurable numbers starting at 3 and an optional worker. The default BBS home can open the optional Web Terminal in a separate tab. See [KISS setup](docs/INSTALL.md#7-configure-kiss-ports), [MHEARD history](docs/INSTALL.md#mheard-history), and [Web Terminal setup](docs/INSTALL.md#optional-web-terminal). Packet Routes separates connected-mode sessions from peer activity heard within the last 30 minutes; the last-heard timestamp remains visible. Recent activity does not guarantee a connection. Direction and NET/ROM evidence distinguish current and last sessions.

JS8Call, JS8Net, and JS8Modem record decoded source callsigns under their own logical ports for `MHEARD`, `MHU`, and the dated web MHEARD view. JS8 callsigns are unverified observations; the records contain callsigns and UTC times, not message text. History uses the shared log retention policy and the JS8 worker state directory.

#### Packet Chat

Convers can link mapped Packet Chat topics to JNOS-compatible Convers channels through the optional PHP worker. The optional BPQ bridge is separately disabled by default; see the installation guide for setup, topology and interoperability limits.

When enabled, **Communications → Chat** opens `/cm-fido/packet/chat/` for signed-in WordPress users. Choose a topic, send a message to that topic or to an online user, and scroll the conversation to read earlier messages. Terminal users can join the same topics with `CHAT [topic]` after signing in. **General** is the default topic.

See [Packet Chat setup](docs/INSTALL.md#6-set-up-packet-chat) for enabling local chat, optional application callsigns, worker restarts, and optional BPQ peer linking. See the [Terminal User Guide](docs/Terminal-User-Guide.md#packet-chat) for chat commands.

### Packet White Pages

The AX/IP FBB receiver imports directory entries from messages addressed to `WP`. Each entry records a callsign and its Home BBS route. A newer `/U` record can change the active route. A newer non-definitive change is kept as a candidate. Local WordPress packet profiles and account mappings are separate. The receiver logs the BID, peer, and record counts under `packet_white_pages_processed`. Locally addressed private updates are consumed by the directory. WP bulletins continue through the normal bulletin receive path after the directory update.

On **Packet Personal Mail → Compose**, use **Find Home BBS** to search by callsign or prefix. Choose a result to fill the optional **Home BBS / @ route** field. The address remains editable and uses normal forwarding rules. An empty route keeps the existing pending-mapping behavior for unmapped callsigns.

## Requirements

- WordPress 6.2 or later
- PHP 8.0 or later
- For the host listener: PHP CLI, stream sockets, systemd (for the supplied unit), and optional PHP Syslog support

## Standards basis

The implementation follows BinkP `SYS`, `ZYZ`, `LOC`, `NDL`, `TIME`, `VER`, optional `PHN`, `ADR`, CRAM-MD5, and file-batch commands; FTN Type-2/Type-2+ packet addressing; and echomail `AREA`, `MSGID`, `REPLY`, `SEEN-BY`, `PATH`, and origin conventions. The echomail export format follows the FTS-0004 EchoMail specification and FTS-0009 message identification conventions. File-echo transport uses the FTS-1026 BinkP file exchange and the FTS-5006 TIC format and CRC-32. The plugin imports validated private netmail, imports authenticated echomail into configured areas, and transmits queued private netmail and published local echomail.

### JS8 frequency-aware map and terminal observations

The 0.5.2 development build retains observations per callsign, port and band, colors local pins by band, and filters local and cached PSK Reporter reports together. Existing snapshots migrate on read. Current-band display uses the stock read-only frequency API; restart the JS8 worker using the normal authorized update process and verify current port status. No new runtime dependency or schema change. See [JS8 reference](docs/reference/js8.md#js8-multiband-observations-and-filters) for terminal commands and live acceptance.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

### Optional radio activity archive

Optional private [Radio Activity Log](docs/reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

### JS8Net receive backend

Switch a JS8Call Radio Ports card to JS8Net without discarding saved JS8 policy. Receive-only MON/Console, bounded frame assembly, map and group observations share existing JS8 services; JS8Net remains observation-only. See [JS8Net setup](docs/INSTALL.md#js8net-receive-monitoring).

### JS8Modem authenticated RF backend

With `DEBUG OFF`, the JS8Modem Console shows complete unverified observations once, identifiable incomplete observations, and heartbeat or CQ frames. Available estimated RF frequency (`freq~`) and decoded audio offset remain visible in Hz; when RF frequency is unavailable, a recent dial value (`dial~`) is shown if available. `DEBUG ON` shows individual frames and modem reasons in `RX OBS`, including `missing_slot` or `integrity_not_available`. `MON` retains the full observations regardless of Console settings. The dial is from a correlated poll at most 45 seconds old; estimated RF is dial plus offset, so both are approximate rather than frame-time measurements. Missing values are omitted. Observations do not establish message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. For JS8Modem, the BBS stores up to 16 group subscriptions per port and the port card shows saved and heard groups together with row-level Subscribe or Unsubscribe controls; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

See [installation and configuration](docs/INSTALL.md#js8modem-authenticated-rf-backend) for token and tunnel configuration.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.
