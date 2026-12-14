# Wildcat 3.x caller experience compared with CM-Fido

Historical reference: Joe Martin’s *Wildcat! User Guide*, preliminary revision November 4, 1991, distributed as `WC30USER.TXT` in `WC30USER.ZIP`. The sample screens identify Wildcat v3.01. Page references below use the guide’s printed page numbers. The guide describes options that varied by board, conference, and caller privileges.

Additional Wildcat BBS material is available in the [RetroArchive Wildcat collection](http://annex.retroarchive.org/cdrom/smsw-modmad-1/WILDCAT/index.html).

CM-Fido baseline: [`develop` at `1d44bb0`](https://github.com/cmolnar65/cm_fido/commit/1d44bb00a0f2e72f274d6b8438effd04ec76c2dd). This is a source and documentation comparison. It does not assume every optional service is enabled on a given station. “Gap” means no corresponding built-in caller workflow was found in the reviewed commands, feature guide, or source. WordPress pages, external doors, and mail clients can cover parts of a workflow.

## Main menu and caller services

| Wildcat workflow | CM-Fido today | Gap |
| --- | --- | --- |
| Message menu and conference selection (pp. 5, 13, 32–46) | Node menu opens `BBS` for Packet Personal Mail and bulletins, and `FIDO` for netmail and echomail. Each supports area selection. | No single conference context spanning messages, files, announcements, and questionnaires. The existing split reflects distinct message networks and access rules. |
| Files menu (pp. 20–31) | BBS help explicitly marks `FILES` / `LISTFILES`, `READ name`, and `YAPP` pending. | No integrated caller file-area library or transfer workflow. Details below. |
| Comments to SysOp and live page (pp. 5–6) | Terminal applicants can contact the sysop with `SP SYSOP`. Packet Chat supports online direct messages. | No dedicated contact entry point with a caller-facing workflow, and no separate sysop page with paging hours, availability and acceptance. |
| Bulletin menu, updated notices, newsletter, welcome replay (pp. 5–6, 11) | Configurable login artwork and station information via `INFO`, a WordPress BBS home, and separate unread packet bulletins. | No dedicated terminal library for sysop notices, no per-caller prompt for a revised newsletter, and no command to replay the full login presentation. Wildcat's Bulletin Menu here refers to sysop notices. |
| Questionnaires (p. 6) | Terminal account application and approval. | No selectable caller questionnaires, surveys, or conference-scoped forms. |
| Verify a user and Userlog (pp. 6, 10) | `USERS` lists active authenticated callers. White Pages searches names and callsigns. MHEARD tracks recent appearances by port; Port 2 can track authenticated terminal calls. | No equivalent caller-facing historical member directory with searchable last-call details. Wildcat's `Verify a User` is a lookup, distinct from account approval. Personal details in the historical directory are a separate privacy decision. |
| Your Settings and help levels (pp. 7–12) | `DISPLAY`, `MENU`, `X` expert mode, command help, some editable packet profile fields and Chat display toggles. | No unified caller preferences menu or equivalent novice/regular/expert assistance scheme. Page length and terminal password commands are listed as pending. No general equivalents for caller-selected hotkeys, prompt behavior, editor defaults, quote defaults, or file display/protocol preferences. |
| System statistics (p. 10) | Caller-facing `STATS` reports Port 1 activity. Sysop reports cover Packet and FidoNet totals, history, queues, and worker status. | No equivalent caller-facing historical board statistics page covering calls, usage, and file activity together. |
| Doors, who's online, talk, and logoff (pp. 10–14) | `DOORS`, `USERS`, `CHAT`, and `BYE` cover the basic actions. Chat has topics, online lists, direct messages, and history. | Wildcat-style live chat invitations, accept/decline and unavailable status, direct split-screen chat, and novice logoff confirmation are distinct workflows. Browser-terminal doors are already on the deferred roadmap. |

## Message menu and reading

| Wildcat workflow | CM-Fido today | Gap |
| --- | --- | --- |
| Read, scan, and new mail in current/all/selected conferences (pp. 33–40, 45–46) | Packet and FIDO area lists, numbered reads, Packet ranges and reverse order, personal inbox commands, web unread controls, and echomail subscriptions. | No comparable terminal scan across a caller-selected set of conferences with persistent scan selection, combined new-mail results, or a shared cross-network scan. |
| Search and mark scan results (pp. 34–40) | Packet lists by number or range and per-area navigation; some status filters are pending. | No equivalent general-purpose terminal search combining sender, recipient, subject, body, number, direction, and conference scope. No marked-message result set for later batch reading. |
| Reader actions and threading (pp. 36–38) | ANSI reader navigation and headers, private and public bulletin replies, personal-mail deletion, and web echomail thread reading. Web netmail and Packet Personal Mail support forwarding. | No uniform terminal thread traversal across message types, selected/nonstop reading workflow, caller message download, or consistent posted-message editing and manual forwarding across terminal readers. Sysop BPQ archive export is a different workflow. |
| Compose and editor options (pp. 40–44, 51) | Terminal draft entry with submit/abort and quoting; web forms provide editable subject and body. | No comparable caller choice of terminal full-screen editor versus line editor with insert/edit/delete commands, selective line quoting, carbon copies, or generic attachment upload. Winlink attachment access is service-specific. |
| Return receipts (p. 50) | Outbound status and delivery diagnostics, personal read tracking, NTS disposition, and some non-delivery notices. | No verified caller workflow equivalent to requesting a Wildcat-style read receipt at compose time and receiving it when the recipient reads the message. Forwarding acknowledgments are transport evidence. |
| TomCat! QWK offline mail (pp. 45, 52) | NNTP, POP3S/SMTP, and network forwarding offer other ways to access or exchange mail. | No built-in caller QWK export or REP reply import, offline conference selection and tracking, or bundled notices and file listings. |

## Files menu

Wildcat’s Files menu (pp. 20–31) is the largest missing subsystem. The guide describes:

- Browsing accessible file areas and viewing file details, including descriptions and uploader information.
- Searching by file name, keyword, description, and uploader, plus listing files new since a chosen date or prior call.
- Choosing compact or detailed listings and marking, editing, and downloading a batch of files.
- Caller uploads and downloads with transfer status and statistics, plus viewing archive contents or reading text files remotely.
- Configurable default transfer protocols, including the historical XMODEM, YMODEM, ZMODEM, and Kermit families (pp. 57–60).

CM-Fido has service-specific attachment access, sysop message export/import, and a door catalog. A caller file library would require its own catalog, access rules, upload and download handling, and caller commands. The historical protocols describe compatibility scope; the missing file library does not depend on implementing all of them.

## Wildcat 4 sysop perspective

Mustang Software’s *Wildcat Sysop Guide*, March 31, 1995 printing, documents **Wildcat 4**. It supplements the v3.01 caller guide above with the operator settings behind the caller experience. Wildcat 4 findings below use the manual’s printed page numbers. [Download the scanned Sysop Guide](https://archive.org/download/wildcat-4/Wildcat-4.pdf).

| Wildcat 4 sysop workflow | CM-Fido counterpart | Gap |
| --- | --- | --- |
| **Build the caller menu tree** with MAKEMENU. Define branches, labels, keys, and access to menus and commands (pp. 396–414). | Built-in Node, BBS, FIDO, Chat, and Doors menus, separate door configuration, and sysop-configurable ANSI presentation. | No sysop menu-tree editor for reorganizing built-in commands, assigning local shortcuts, or making alternate menus for different caller groups. |
| **Assign independent security profiles.** Configure access to functions, conferences and file areas separately. File areas distinguish listing, upload, and download (pp. 104–118). | WordPress capabilities, approved packet profiles and per-user flags, area posting controls, and sysop-only operations. | No unified named profile that applies a reusable bundle of menu, command, conference and file permissions. File-area rights depend on the missing file library. |
| **Design conference policies.** Set the conference message type, local sysop contact, access, and file availability (pp. 119–124, 274–275). | Separate Packet bulletin and FidoNet echomail areas, private mail, area posting permissions, and forwarding rules. | No unified operator-defined conference linking a message base to caller files, notices, and contact options. |
| **Customize the login and help experience.** Manage the display files, prompts, and language variants (pp. 363–395, 415–423). | Configurable login artwork, station welcome and information text, ANSI menu colors, and WordPress translations. | No comparable sysop editor for per-prompt text, context-specific display files, or alternate terminal prompt sets. |
| **Operate the file base.** Populate the catalog with wcFILE, manage batch transfers, and define external protocols (pp. 173–207, 275–287, 439–448). | Mail attachment workflows and sysop message import/export are available for their respective services. Terminal file commands remain pending. | A caller file catalog would also need operator import and metadata tools, access rules, upload moderation, and transfer administration. |
| **Run the live board and schedule maintenance.** Use the local console and node tools, maintain databases, and define internal and external events (pp. 208–212, 309–360). | Worker Status, Packet and FidoNet reports, terminal sysop controls, WordPress scheduling, systemd services and timers, and housekeeping. | No equivalent integrated local console or general-purpose sysop event editor. The manual's database packing and renumbering procedures reflect its storage format. CM-Fido's corresponding operational needs are retention, health checks, and recovery. |
| **Create questionnaires and extend the board.** Define caller questionnaires, configure doors, and use wcCODE extensions (pp. 424–435, 449–459, 479–480). | Configurable doors, terminal account applications, and WordPress administration. | The door launcher covers external programs. A built-in questionnaire authoring and response-review workflow and a caller-menu scripting interface are separate gaps. |
| **Configure mail distribution and caller offline access** (pp. 460–476, 620). | FBB, BinkP, NNTP, POP3S/SMTP, Winlink, and per-partner forwarding controls. | The QWK/REP caller workflow remains a gap. The gateway and offline tools described by the manual span multiple products and should be evaluated by workflow. |

The sysop manual shows how Wildcat’s caller interface could be tailored to a particular board. The largest operator-side gaps are the **menu-tree editor**, **reusable access profiles**, and **file-base management**. CM-Fido already has substantial sysop tooling for network mail and station operations.

## Scope and evidence

The largest gaps are the caller file library, searchable multi-area message scanning, and QWK offline mail. Smaller caller-menu gaps are sysop contact and paging, announcements and questionnaires, and a unified preferences screen. Core mail, area selection, replies, online users, chat, doors, help, and logoff already have usable counterparts. CM-Fido’s AX.25, NET/ROM, APRS, and service administration are outside the Wildcat caller-guide comparison.

- [CM-Fido Terminal User Guide](Terminal-User-Guide.md)
- [CM-Fido Features and Functionality](Features-and-Functionality.md)
- [CM-Fido Web Sysop Guide](Web-Sysop-Guide.md)
- [CM-Fido Deferred Roadmap](deferred-roadmap.md)
- [Terminal menu and command implementation](../worker/class-cm-fido-packet-terminal-session.php)
