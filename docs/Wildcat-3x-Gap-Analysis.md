# Wildcat 3.x caller experience compared with Anything Goes BBS

Historical reference: Joe Martin’s *Wildcat! User Guide*, preliminary revision November 4, 1991, distributed as `WC30USER.TXT` in `WC30USER.ZIP`. The sample screens identify Wildcat v3.01. Page references below use the guide’s printed page numbers. The guide describes options that varied by board, conference, and caller privileges.

Additional Wildcat BBS material is available in the [RetroArchive Wildcat collection](http://annex.retroarchive.org/cdrom/smsw-modmad-1/WILDCAT/index.html).

Anything Goes BBS baseline is [`develop` at `75f9741`](https://github.com/cmolnar65/cm_fido/commit/75f9741dc56bb438c269892c6825b0061a244878). The comparison covers the documented feature set, including optional services that a sysop can enable.

## Develop update for terminal navigation

The [shared Main Menu](Terminal-User-Guide.md#main-menu) now follows the classic task-oriented layout with personal mail, public areas, station news, files, chat, doors and settings. Sysops can preview caller menus, delegate narrow duties and review mail. The station announcement is a single current notice. A historical newsletter library, conference-wide configuration, caller questionnaires and live paging are separate gaps. The comparison below describes the earlier baseline.

## Main menu and caller services

| Wildcat workflow | Anything Goes BBS today | Gap |
| --- | --- | --- |
| Message menu and conference selection (pp. 5, 13, 32–46) | Node menu opens `BBS` for Packet Personal Mail and bulletins, and `FIDO` for netmail and echomail. Each supports area selection. | No single conference context spanning messages, files, announcements, and questionnaires. The existing split reflects distinct message networks and access rules. |
| Files menu (pp. 20–31) | `FILES` and the BBS web tile use a shared catalog with area browsing, search, new-file dates, moderated web uploads, and direct binary Telnet downloads. | Terminal upload, batch selection, archive browsing, and remote text-file reading remain open. Details below. |
| Comments to SysOp and live page (pp. 5–6) | Web **Contact Sysop** and terminal `SP SYSOP` reach the same local sysop mailbox. Packet Chat supports online direct messages. | Live paging hours, availability, and acceptance remain open. |
| Bulletin menu, updated notices, newsletter, welcome replay (pp. 5–6, 11) | Configurable login artwork and station information via `INFO`, a WordPress BBS home, and separate unread packet bulletins. | No dedicated terminal library for sysop notices, no per-caller prompt for a revised newsletter, and no command to replay the full login presentation. Wildcat's Bulletin Menu here refers to sysop notices. |
| Questionnaires (p. 6) | Terminal account application and approval. | No selectable caller questionnaires, surveys, or conference-scoped forms. |
| Verify a user and Userlog (pp. 6, 10) | `USERS` lists active authenticated callers. White Pages searches names and callsigns. MHEARD tracks recent appearances by port; Port 2 can track authenticated terminal calls. | No equivalent caller-facing historical member directory with searchable last-call details. Wildcat's `Verify a User` is a lookup, distinct from account approval. Personal details in the historical directory are a separate privacy decision. |
| Your Settings and help levels (pp. 7–12) | Caller Settings saves display and menu modes, help level, reader options, transfer protocol, and reply quoting. `X` toggles expert mode in the Packet BBS. | Caller-selected hotkeys, page length, editor choice, and finer prompt behavior remain open. |
| System statistics (p. 10) | Caller-facing `STATS` reports Port 1 activity. Sysop reports cover Packet and FidoNet totals, history, queues, and worker status. | No equivalent caller-facing historical board statistics page covering calls, usage, and file activity together. |
| Doors, who's online, talk, and logoff (pp. 10–14) | `DOORS`, `USERS`, `CHAT`, and `BYE` cover the basic actions. Chat has topics, online lists, direct messages, and history. | Wildcat-style live chat invitations, accept/decline and unavailable status, direct split-screen chat, and novice logoff confirmation are distinct workflows. Browser door access is available for individually enabled, compatible doors. |

## Message menu and reading

| Wildcat workflow | Anything Goes BBS today | Gap |
| --- | --- | --- |
| Read, scan, and new mail in current/all/selected conferences (pp. 33–40, 45–46) | Web and terminal New Mail scan subscribed or all readable Packet bulletin and echomail areas, with scoped catch-up. Existing area and inbox commands cover individual reads. | More granular ad hoc scan selection and searches combining message fields remain open. |
| Search and mark scan results (pp. 34–40) | Packet lists by number or range and per-area navigation; some status filters are pending. | No equivalent general-purpose terminal search combining sender, recipient, subject, body, number, direction, and conference scope. No marked-message result set for later batch reading. |
| Reader actions and threading (pp. 36–38) | ANSI reader navigation and headers, private and public bulletin replies, personal-mail deletion, and web echomail thread reading. Web netmail and Packet Personal Mail support forwarding. | No uniform terminal thread traversal across message types, selected/nonstop reading workflow, caller message download, or consistent posted-message editing and manual forwarding across terminal readers. Sysop BPQ archive export is a different workflow. |
| Compose and editor options (pp. 40–44, 51) | Terminal draft entry with submit/abort and quoting; web forms provide editable subject and body. | No comparable caller choice of terminal full-screen editor versus line editor with insert/edit/delete commands, selective line quoting, carbon copies, or generic attachment upload. Winlink attachment access is service-specific. |
| Return receipts (p. 50) | Outbound status and delivery diagnostics, personal read tracking, NTS disposition, and some non-delivery notices. | No verified caller workflow equivalent to requesting a Wildcat-style read receipt at compose time and receiving it when the recipient reads the message. Forwarding acknowledgments are transport evidence. |
| TomCat! QWK offline mail (pp. 45, 52) | QWK export over web or Telnet, web REP import, offline area selection, and acknowledgment-driven read tracking. | Direct terminal REP upload and packaged notices or file lists remain open. |

## Files menu

Wildcat’s Files menu (pp. 20–31) included these caller workflows.

- Browsing accessible file areas and viewing file details, including descriptions and uploader information.
- Searching by file name, keyword, description, and uploader, plus listing files new since a chosen date or prior call.
- Choosing compact or detailed listings and marking, editing, and downloading a batch of files.
- Caller uploads and downloads with transfer status and statistics, plus viewing archive contents or reading text files remotely.
- Configurable default transfer protocols, including the historical XMODEM, YMODEM, ZMODEM, and Kermit families (pp. 57–60).

Anything Goes BBS now covers the core file workflow through its web catalog and terminal `FILES` menu. Callers can browse, search filename and description, filter by publication date, and download one file at a time. Verified callers upload through the web for sysop review. Telnet supports YMODEM or ZMODEM, with the caller's preferred protocol available by default. Batch operations, archive inspection, uploader search, and a date derived from the caller's last visit remain separate enhancements. [Caller file commands](Terminal-User-Guide.md#caller-file-areas)

## Wildcat 4 sysop perspective

Mustang Software’s *Wildcat Sysop Guide*, March 31, 1995 printing, documents **Wildcat 4**. It supplements the v3.01 caller guide above with the operator settings behind the caller experience. Wildcat 4 findings below use the manual’s printed page numbers. [Download the scanned Sysop Guide](https://archive.org/download/wildcat-4/Wildcat-4.pdf).

| Wildcat 4 sysop workflow | Anything Goes BBS counterpart | Gap |
| --- | --- | --- |
| **Build the caller menu tree** with MAKEMENU. Define branches, labels, keys, and access to menus and commands (pp. 396–414). | Node and Files let the sysop reorder and rename entries, assign shortcuts, and hide entries for ANSI and native text. | Arbitrary menu branches, custom trees for individual security profiles, and editing other terminal menus remain open. |
| **Assign independent security profiles.** Configure access to functions, conferences and file areas separately. File areas distinguish listing, upload, and download (pp. 104–118). | WordPress capabilities, approved packet profiles, area posting controls, and independent listing, uploading, and downloading flags per file area. | No unified named profile that applies a reusable bundle of menu, command, conference and file permissions. |
| **Design conference policies.** Set the conference message type, local sysop contact, access, and file availability (pp. 119–124, 274–275). | Separate Packet bulletin and FidoNet echomail areas, private mail, area posting permissions, and forwarding rules. | No unified operator-defined conference linking a message base to caller files, notices, and contact options. |
| **Customize the login and help experience.** Manage the display files, prompts, and language variants (pp. 363–395, 415–423). | Bundled original ANSI login and menu artwork; configurable login and custom ANSI menu artwork and prompt positions across the terminal screen registry, with separate legacy native text banners; station welcome and information text. | An in-browser character-cell drawing editor and alternate screen sets for additional contexts or languages remain open. |
| **Operate the file base.** Populate the catalog with wcFILE, manage batch transfers, and define external protocols (pp. 173–207, 275–287, 439–448). | File Settings manages access, approvals and descriptions, inbound TIC file feeds, automatic areas, and manual BinkP hatches. Binary Telnet transfers record successful completion. | Bulk catalog import and editing, batch transfers, and external transfer protocol configuration remain open. |
| **Run the live board and schedule maintenance.** Use the local console and node tools, maintain databases, and define internal and external events (pp. 208–212, 309–360). | Worker Status, Packet and FidoNet reports, terminal sysop controls, WordPress scheduling, systemd services and timers, and housekeeping. | No equivalent integrated local console or general-purpose sysop event editor. The manual's database packing and renumbering procedures reflect its storage format. Anything Goes BBS's corresponding operational needs are retention, health checks, and recovery. |
| **Create questionnaires and extend the board.** Define caller questionnaires, configure doors, and use wcCODE extensions (pp. 424–435, 449–459, 479–480). | Configurable doors, terminal account applications, and WordPress administration. | The door launcher covers external programs. A built-in questionnaire authoring and response-review workflow and a caller-menu scripting interface are separate gaps. |
| **Configure mail distribution and caller offline access** (pp. 460–476, 620). | FBB, BinkP, NNTP, POP3S/SMTP, Winlink, per-partner forwarding controls, web and Telnet QWK export, and web REP import. | Direct terminal REP upload and optional offline notices remain open. |

Wildcat used MakeMenu for the command structure and wcDRAW for display screens. Anything Goes BBS follows that division through a shared built-in terminal screen registry, pairing authorized static or dynamic entries with optional ANSI artwork and separate legacy native text overrides. Configured BBS/station and caller placeholders, saved preview, and per-screen import/export support reuse. Clearing a customization or resetting the screen restores the defaults. [Terminal screen settings](Web-Sysop-Guide.md#custom-node-and-files-screens)

## Scope and evidence

The remaining gaps include searchable multi-area message scans, terminal uploads and batch file transfers, menu trees by caller profile, live sysop paging, questionnaires, and a notices workflow. This comparison focuses on the caller and sysop features covered by the Wildcat guides. Anything Goes BBS’s radio and network operations are covered in the installation and sysop manuals.

- [Anything Goes BBS Terminal User Guide](Terminal-User-Guide.md)
- [Anything Goes BBS Features and Functionality](Features-and-Functionality.md)
- [Anything Goes BBS Web Sysop Guide](Web-Sysop-Guide.md)
- [Anything Goes BBS Deferred Roadmap](deferred-roadmap.md)
- [Terminal menu and command implementation](../worker/class-cm-fido-packet-terminal-session.php)
