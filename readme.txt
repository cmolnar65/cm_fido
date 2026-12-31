=== Anything Goes BBS ===
Contributors: cmolnar65
Tags: bbs, fidonet, packet radio, aprs, amateur radio
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.6.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run a FidoNet and amateur radio packet BBS with mail, file areas, chat, and APRS.

== Description ==

Anything Goes BBS 0.6.1 organizes WordPress administration into
eight task sections and adds shared, searchable help for the web and terminals.
Personal Mail provides one Inbox and Sent view with address book, drafts,
cross-mode permissions and delivery indicators. Web Terminal, SSH and ANSI
Telnet share menus while honoring Expert and BBS account settings.

The World BBS Directory starts from the newest valid F1OYP issue already
received in BBS. The sysop reviews each later issue as one diff and can approve
the entire directory update or decline it. Callers can search the published
issue in Packet Station or use BBSLIST at a terminal prompt.

Packet Routes separates connected-mode session status from recent peer activity. Heard within 30 minutes does not guarantee a connection; direction and NET/ROM evidence are labeled for the current or last session.

Scheduled FBB forwarding supports Port 1 AX/IP and direct configured KISS, BPQtoAGW and VARA HF ports. Select the port with the initial Connect script command and set Allowed times on the forwarding partner card. Known inbound FBB/MBL BIDs are rejected or deferred without redundant inserts, with atomic race protection and structured reservation-failure diagnostics. RF interoperability remains pending.
Failed outbound FBB sessions pause automatic attempts for five minutes per peer and port by default. Explicit Port 1 sysop polls can override once. SID and timeout failures now report protocol capabilities and session phase.

Anything Goes BBS provides a web interface for private netmail, echomail, packet
bulletins, and packet personal mail. Where configured, separate host workers
provide BinkP, AX.25, Telnet, packet chat, and APRS network access.

This release supports binary terminal YMODEM/ZMODEM uploads and REP uploads; ZIP/TAR/ARJ browsing and optional libarchive-tools for extended TAR, TAR.XZ, 7z, RAR and LHA/LZH; retained TIC recovery, controlled wildcard replacement, outbound FileFix, private NetMail QWK export and replies, QWKnet polling and hub service, mapped private mail, sysop-managed file/voting exchange and UTF-8/QWKE. No additional systemd service is required.

The plugin includes caller file areas and customizable Node and Files
screens. The file catalog supports moderated web uploads and direct Telnet
YMODEM and ZMODEM downloads. Opt-in BinkP file echoes support inbound TIC
pairing, optional area creation, and manual hatching of approved local files.

The plugin includes an APRS station map with weather reports and APRS-IS
support. JS8Call and JS8Modem ports provide live monitoring, a received station map,
heartbeats and permission-checked station queries. JS8Net is receive-only.
Packet Station → Radio Ports shows received frame counts per enabled JS8 port. The JS8 Console
saves DEBUG (default OFF) and SHOWHB (default ON) for each caller. Each JS8Call
port defaults to Conservative response ownership. Sysops can choose BBS managed
with a confirmed local-only allowlist or leave replies to JS8Call. The Console supports
RELAY, SEND VIA, OUTBOX, TRACK and CANCEL. TRACK shows observed TX duration and ACK status.
Numbered sends show progress even with DEBUG OFF. Optional SEND ranks recent
two-way paths, preferring direct delivery. Persistent outgoing and delayed
incoming mailbox forwarding are separately configurable. Incoming forwarding and return
ACKs require separate opt-ins on the JS8Call port. Both default off.
When enabled, cross-callsign access lets signed-in approved users with verified
callsigns send through the station. Separate user and relay blacklists default
to empty. Text and deposits identify the caller. Addressed replies use JS8 Mail.
The Received Map previews paths. Personal Mail supports direct, automatic,
relay and remote mailbox delivery with a private JS8 Outbox.
Completed individual JS8 MSG transmissions are saved in Personal Mail as sent via JS8 (delivery unconfirmed), without Packet forwarding. Direct copies follow the Console's accepted message and recipient syntax.
Mailbox traffic takes priority over heartbeats. Sysops can inspect,
hold and resume each JS8Call queue, cancel pending caller requests and
check receive protection and incomplete assemblies in the Console.
Optional group mail delivers to approved local subscribers. Microblog
redistribution supports sysop review or automatic one-hop reposts with
author, age and rate limits. Both features default off.
Review the [installation guide](https://github.com/cmolnar65/cm_fido/blob/develop/docs/INSTALL.md)
for host requirements, service setup, and configuration.

The plugin source and build script are public in the
[project repository](https://github.com/cmolnar65/cm_fido).

== Installation ==

1. Install and activate Anything Goes BBS.
2. Configure the station identity and the features you use under Anything Goes BBS.
3. Follow the installation guide to configure any separate host workers.

== Upgrading from Fido Packet ==

Keep the old plugin installed but deactivate it before activating Anything Goes BBS.
The new plugin uses the existing database and state directories. Follow the
[upgrade guide](https://github.com/cmolnar65/cm_fido/blob/develop/docs/Upgrade-from-Fido-Packet.md)
to update worker service paths before removing the inactive copy.

== Radio activity archive and privacy ==

Optional JS8 radio activity logging is off by default, per port. When enabled, local private archive files record selected modem API observations; overheard traffic and decoded text are separate opt-ins. Authorized administrators can filter, print or export the archive. Retention is configurable. No new external service receives the archive. Verify applicable recording and retention rules before enabling it. A request is not confirmed RF transmission; this is not a guaranteed complete RF log.

== External services ==

* The APRS and JS8 Received maps use [OpenStreetMap tiles](https://tile.openstreetmap.org/).
  Opening the map sends tile coordinates and the viewer's IP address to
  OpenStreetMap. See the [tile usage policy](https://operations.osmfoundation.org/policies/tiles/)
  and [privacy policy](https://osmfoundation.org/wiki/Privacy_Policy).
* FidoNet nodelist downloads fetch the distribution from
  [nodelist.5001.ru](https://nodelist.5001.ru/). The request includes the
  server's IP address and the requested FidoNet domain. On new installations, automatic updates are off until the sysop enables them in the Nodelist schedule settings. The default cadence when enabled is daily; weekly is also available. Manual updates remain available.
* The echomail area catalog downloads [BACKBONE.NA](https://ftp.csc.fi/pub/msdos/Mirrors/zeus/backbone/backbone.na) on administrator request or when its weekly schedule is enabled. It sends the server IP and requested file, not local messages. New installations have automatic refresh disabled; the sysop can enable it in Echomail Areas → AreaFix requests.
* The APRS-IS worker connects to the configured APRS-IS server when enabled.
  It sends the station callsign, login information, optional filter, and any
  reports or packets selected for transmission. Optional associated sender position gating uses recent receive history after an eligible RF message, and per-port RF downlink paths default to direct. See the
  [APRS-IS network documentation](https://www.aprs-is.net/).
* Public map reporting can send station identifiers, location and software
  information to the [UK Packet Network](https://nodes.ukpacketradio.network/)
  and BPQ Chat Map (UDP to chatupdate.g8bpq.net:81). The node report sends
  node callsign, alias, grid-derived position and software version. Chat reports
  send the Chat callsign, position, configured comment and peer link status.
  Both reporting switches default to disabled for new installations and can be enabled under
  Packet Mail settings. Reports are public station information.
* Optional JS8 PSK Reporter lookup queries [PSK Reporter](https://retrieve.pskreporter.info/query)
  for the configured station callsign, JS8 mode and recent reception window.
  It sends the server IP and the query; it retrieves reception spot callsigns,
  grids, frequencies and times for the map. It is disabled by default and
  controlled by the JS8 PSK Reporter setting; it does not upload local messages.
* An enabled JS8 port connects to the sysop-configured JS8Call TCP API.
  With transmit enabled, Anything Goes BBS can submit station callsigns, configured station
  information or status, signal reports, heartbeats, and caller station
  queries for transmission. Listen only is the default.
* Configured peers and providers receive protocol traffic for the services
  the operator enables, including BinkP, packet links, Winlink, and ISP mail.
  Depending on the configured protocol, that can include addressing, login
  exchanges, messages, attachments, route information, station IDs and beacons.
  JS8Net, AGW, KISS and VARA use the configured modem or radio endpoint.
  The installation guide describes the relevant connections and settings.
  The site operator controls configured peer endpoints; this plugin does not
  provide a universal privacy policy for independently operated networks.
  External services may retain their own records; local deletion does not
  remove data from remote peers. No third-party policy review is implied.
* Upgrades preserve existing saved reporting and Nodelist settings and the previous implicit defaults. The formerly automatic BACKBONE.NA refresh remains enabled for existing installations until the sysop disables it. New installations must opt in to these four automatic external services.

== Third-party code ==

[Leaflet 1.9.4](https://github.com/Leaflet/Leaflet/tree/v1.9.4) is bundled under
the BSD 2-Clause License. See assets/leaflet/LICENSE.txt.

== Internet mail ==

The optional ISP gateway supports a dedicated recipient or shared inbound
POP3S mailbox with explicit address-to-callsign mappings using a trusted
provider envelope header. Unknown or ambiguous recipients remain upstream.
Authorized users can send Internet mail with up to three attachments totaling
1 MiB using browser Personal Mail or authenticated SMTP; received attachments
are private downloads or POP3S MIME parts. Terminal SP SMTP: remains text-only.
See docs/INSTALL.md for configuration, transport limits and upgrade notes.

== Changelog ==

= 0.6.1 =
* Add Signal Fleet and a shared Games directory with short names, per-game help and direct launch from the web and terminal.
* Use responsive web mail lists and unread navigation. Show original FTN message times and preserve inbound Netmail control lines.
* Preserve ANSI message art and render supported formatting safely in web, terminal and offline readers.
* Support isolated FTN zones and nodelists, network-specific Echomail origins, AreaFix %HELP and per-uplink ZIP bundles, short filenames and timed outbound diagnostics.
* Let sysops edit approved terminal users and reset passwords. Enable Packet Personal Mail for authorized terminal users with callsigns without requiring WordPress accounts.
* Improve JNOS NET/ROM reverse transfers, AX/IP polling and FBB recovery for interrupted sessions.

= 0.6.0 =
* Organize WordPress administration into eight task areas with guided setup, station health, opt-in alert digests, delivery views, settings checks, support ZIPs and selective configuration restore.
* Share Inbox, Sent, address book, drafts, notifications, access rules and permission-aware indicators across the web and interactive terminal.
* Share searchable help and terminal menus across Web Terminal, SSH and ANSI Telnet. Restore Back navigation, save caller themes and preserve Expert and BBS prompts.
* Add received frame counts for JS8Call, JS8Modem and JS8Net. Add partner and NET/ROM history, bulletin BID evidence, retained RF transmission history and queue and spool trends.
* Add isolated KISS NET/ROM with a learned-route advertisement cap, database and worker diagnostics, retention previews and off-air performance checks.
* Add FBB airtime previews, AX.25 YAPP downloads and sysop link traces for eligible peers and ports.
* Seed and review the F1OYP World BBS Directory. The web table shows one row per station with separate access columns. Terminal callers can search by callsign or country with BBSLIST.
* Fix PHP 8.0 compatibility in configuration backups and saved mail. Verify selective backup and restore on WordPress 6.2 and resolve Plugin Check findings while preserving native worker streams and live database operations.
* Build clean release ZIPs from committed source and pin the packaged Markdown README links to that revision. Test fresh installation and upgrade from tag 0.5.8 on disposable WordPress.

= 0.5.8 =
* Supervise AX/IP forwarding and recovery, with bulk spool archive and restore in Packet Bulletin Quarantine.
* Pace NET/ROM NODES independently by partner and show active routes and enabled partners first.
* Display JS8Modem rig health on configured modem ports. Add per-port BBS AUTO, @ALLCALL participation and reply cooldowns.
* Improve KISS recovery and worker diagnostics. Address Plugin Check findings while preserving native worker streams and atomic spool updates.

= 0.5.6 =
* JS8Modem Console observations show available estimated RF frequency and audio offset in Hz. DEBUG ON shows individual frames and incomplete reasons; observations remain unverified.
* JS8Modem transmit holds report their cause. Eligible interruption holds may recover after stable modem idle and rig PTT-off observations for the configured delay (default five minutes); manual and unknown holds require manual recovery.
* Winlink manual polling offers opt-in fixed indicators and ordered allowlisted notice labels without exposing raw server text, message IDs, credentials or contents.
* JS8Modem complete checksum-less station and subscribed-group SNR?, INFO?, GRID?, STATUS? and HEARING? queries, use existing BBS reply controls; checksum-verified direct QUERY CALL requests use the same controls; custom groups require modem support; SNR reports are observations and matching ACKs are tentative. The explicit bare QUERY MSGS marker permits a BBS mailbox-list request under existing mail and pickup controls; other missing or failed checksums remain rejected.
* JS8Modem decoded stations update the per-band HEARING list. Incomplete hearing reports retain complete delimited calls only and are marked partial. The optional archive records observation type, reason and available receive metadata.
* JS8Call, JS8Net and JS8Modem ports retain per-port MHEARD source observations for terminal and dated web views under the shared log retention policy; callsigns are unverified.
* Enabled automatic JS8 pickup handles eligible heartbeat mail offers; checksum-less complete weather, bulletin and microblog requests use their enabled services. RX BUFFERS shows recent modem progress.
* JS8Modem heartbeats use per-transmission offsets chosen from recent decodes with 500 Hz fallback; enabled BBS heartbeat replies accept decoded normal heartbeat frames separately from checksum-verified messages, while CQ frames do not trigger replies.
* Development checkpoint; not a published release. JS8Modem group subscriptions are saved by the BBS per port; the port card combines saved and heard groups with row-level Subscribe or Unsubscribe controls, alongside sysop GROUPS controls; JS8Call retains its native subscriptions and JS8Net stays passive.

= 0.5.5 =
* Added local JS8 message storage, shared time filters for stations and PSK Reporter, collapsible heard groups and private sysop previews of local station replies.

= 0.5.3 =
* Development checkpoint: verify database schema installation and retry incomplete installations; display outbound JS8 heartbeat API and possible modem TX observations in the console, retain a pending heartbeat for bounded retries, distinguish busy and TX cooldown, and offer per-port console local time (UTC by default). Sysop-only live radio controls include an emergency TX hold and configurable 5–30-second TUNE timeout (default 20); show fresh dial frequency on the JS8 map. The JS8 Console accepts group-directed messages and queries with existing caller transmit permissions. Passive Heard Groups discovery includes read-only console commands, map filtering and sysop-only additive subscriptions. Independent-distribution hardening: stable chat identity migration, request validation, scoped enqueued assets, worker bootstrap and private archive checks, and external-service disclosure. New installations require opt-in for public node and Chat map reporting and both scheduled catalog downloads; upgrades preserve existing behavior. Added an independent BACKBONE.NA schedule control. No published release.

= 0.5.2 =
* JS8Modem authenticated TCP backend: private loopback tunnel, shared token, correlated TX lifecycle, verified directed RX through existing BBS services; incomplete or checksum-less observations never trigger automatic actions. SPEED sets BBS TX (Normal/Fast/Slow) independently of concurrent A/B/E RX decoding. See installation guide for configuration and API limits.
* JS8Net receive-only backend: retain port preferences on driver conversion; decoded MON/Console, bounded observation assembly, map/hearing/group history. JS8Net remains observation-only.
* Optional private per-port Radio Activity Log for JS8Call, JS8Modem and receive-only JS8Net observations; independent privacy and retention controls, checksummed daily files, administrator filters, CSV/print and storage/write health. AX.25/IP and Telnet are excluded.
* Development checkpoint: bundled original ANSI menu and login artwork, configurable station and caller placeholders, native text fallbacks, and per-screen preview/import/export. Display changes redraw artwork, modern terminals use compatible UTF-8 encoding, multi-digit shortcuts work, and Expert help suppresses automatic menus. No published release.
* Approximate Maidenhead grid-center distances (mi/km) on JS8 station cards and both RF and PSK Reporter marker popups; omit distance if either grid is unavailable.
* JS8 Received Map band-colored local pins, shared band filters for Who Heard Us, current radio band, multiband history, and optional terminal WHOHEARD/HEARD/ROUTE band arguments.
* WordPress Plugin Check cleanup: use fully prepared JS8 message and bulletin queries, validate request fields, describe translation placeholders, and document local worker-marker locking and live cross-process database accesses.

= 0.5.1 =
* Add JS8 Personal Mail delivery, guest storage, and directed RF pickup.

= 0.5.0 =

* Rename the plugin to Anything Goes BBS and install it in the anything-goes-bbs directory.
* Reuse existing Fido Packet data and public URLs. See the upgrade guide for worker path migration.
* Advertise ANYGO in local mailbox SIDs while retaining the existing protocol capability flags.

* Add a caller file catalog, private storage, area permissions, upload moderation, and web and Telnet downloads.
* Receive TIC and payload pairs from opted-in BinkP links, with optional area creation and sysop approval.
* Queue manual file hatches to a mapped upstream and track separate TIC and payload acknowledgments.
* Customize built-in ANSI and native text menus with per-screen defaults and reset. Optional drag-and-drop Node menu trees, ordered caller/access/transport assignments, and an interactive 80×25 CP437 menu artwork editor. Native browser door access is opt-in with per-door compatibility confirmation; existing Tic-Tac-Toe behavior is retained. Door input blocks interrupt, EOF, suspend and other non-game control keys; trusted programs only, not an OS sandbox.
* Add a configurable BBS URL slug while preserving existing public links.
* Add JS8Call TCP ports, live monitoring, received-station mapping, heartbeats, and station queries.
* Show aligned message number, unread status, sender, UTC date/time, and subject in ANSI Echomail and Packet bulletin lists on terminals at least 68 columns wide; use compact lists on narrower screens.
* Add an optional Convers worker for mapped Packet Chat topics and a separately enabled BPQ Chat bridge.
* Keep the ANSI monitor pane across menus and restore it after doors and transfers.

= 0.2.5 =

* Improve WordPress Plugin Check compatibility for radio workers, QWK, and mail screens.

= 0.2.4 (development history) =

* Add QWK downloads for public Packet bulletins and published echomail through the web and Telnet.
* Support ZMODEM and YMODEM downloads over Telnet and acknowledge the offline scan after transfer completion.
* Add web REP import with posting permissions, moderation, and retry receipts.

= 0.2.3 =
* Improved WordPress Plugin Check compatibility and validation for plugin settings and workers.

= 0.2.2 =
* Added APRS-IS position and weather beacons and local station markers.
* Improved worker recovery after a WordPress database startup failure.
