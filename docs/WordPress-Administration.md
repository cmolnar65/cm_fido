# WordPress administration map

Open the **Help** tab at the top of a BBS admin screen or expand **Help for** the current section below the navigation bar. Select an article or **Search all help**. Use **Find a setting or former menu item** to locate a configuration screen by its previous name.

## Common tasks after upgrading

The Dashboard **Station health** summary combines worker service state, enabled radio and modem status, the AX/IP heartbeat, and packet/FTN queue totals. Each row links to the detailed diagnostic screen. **Unknown** means the source is unavailable or stale; it does not imply the service is healthy. The summary is read-only and does not restart workers or transmit.

Expand **Operational alerts** on the Dashboard to opt in to administrator email. Set pending queue and failed delivery thresholds and a minimum repeat interval. Alerts include enabled worker failures, unavailable radio workers, disconnected modems and stale AX/IP heartbeat. Identical alert sets are suppressed until the repeat interval passes. WordPress cron runs the digest hourly when site traffic or a host cron triggers it; it is not a real-time monitor. Alerts are off by default.

Under **Mail & Forwarding → Delivery and forwarding queues**, filter current stored states by transport and state group. Packet delivery across RF and AX/IP, FBB recovery claims and intents, FTN netmail, echomail, APRS, enabled Internet and Winlink queues, and the bounded JS8 relay status index appear together. The overview shows counts and no message bodies. **Open controls** leads to the relevant transport screen for review or supported recovery actions; the overview itself never retries a delivery. FBB recovery counts require a recent worker snapshot. Unavailable counts mean the storage or status index could not be read.

**Station Setup → Configuration consistency** checks saved Packet identity, Port 2 listener collisions, enabled radio endpoints and digipeater targets, Convers dependencies, and enabled Internet and Winlink hosts. Each finding links to its setting. The checks do not change settings or prove a live network connection.

**Maintenance & Recovery → Support bundle** downloads a ZIP for troubleshooting. It contains a README, build and runtime versions, limited station and port settings, worker service states, aggregate queue counts and configuration findings. It excludes credentials, host endpoints, private logs and message bodies. Review the ZIP before sharing it.

**Maintenance & Recovery → Configuration backup and selective restore** downloads JSON containing station identity, packet identity and welcome text, Port 2 listener numbers and terminal colors, alert settings, and a nonrestorable radio inventory. Credentials, routes, radio endpoints and private content are excluded. Upload a backup to compare each restorable section with the current settings, then select the sections to apply. The preview expires after 15 minutes and refuses to apply if those current settings changed in the meantime. Restore preserves other option fields, records the administrator, selected sections and before/after checksums, and requires a fresh review of configuration consistency and workers. Keep a normal database backup for full disaster recovery.

Compare the build above the BBS navigation with the WordPress Plugins row and the BBS page footer. The label shows the version, build type, revision and abbreviated package fingerprint. See [build identification](INSTALL.md#choose-the-build-and-verify-the-first-login) for release checks and asset caching.

| I need to… | Open under Anything Goes BBS |
| --- | --- |
| Restore prompt-only access for a scripted BBS | Users & Security → Caller directory. Check the BBS flag on the approved packet profile. Test a fresh login. |
| Change terminal colors, station news or staff roles | Station Setup → Terminal screen editor → Terminal main menu, station news and staff |
| Preview a caller menu | Station Setup → Terminal screen editor → Custom menu trees and caller profiles → Preview caller |
| Inspect another caller’s mail | Users & Security → Mailbox review. Use Authentication & permissions to change policy separately. |
| Check a stuck transmitter | Ports & Radio → JS8 diagnostics. Match the configured port and driver to the rig sample. |
| Check restarts after a ZIP replacement | Dashboard → Worker status. Inspect helper verification, service start times and path watchers. |

[Shared terminal navigation](Web-Sysop-Guide.md#shared-terminal-navigation) explains custom screen precedence and the difference between delegated terminal duties and WordPress administration.

Open **Anything Goes BBS** in the WordPress sidebar. The first page is **Dashboard**. Choose **Find a setting or former menu item** on any BBS administration screen. Try a previous page title, a protocol such as SMTP, a task such as spool, or a term such as Hamlib. The complete list also works without JavaScript. On an existing screen, **Related tasks** opens the current section’s links.

## Starting a station

Select **Station Setup → Start optional guided setup**. Follow the seven steps for identity, services, caller access, ports, mail networks, worker verification and review. Open settings in a separate tab to keep your place. Save each form on its original page. Steps are links, so advancing or leaving the guide does not write settings or start a service. A step can be bookmarked. Skip networks your station does not use.

When Packet Mail is off, its five dependent pages stay unavailable. Their task links explain the dependency and take you to **Station Setup → Enabled features**. Enabling a feature may require additional installation or a worker restart. The [installation guide](INSTALL.md) explains those steps. A saved setting alone cannot confirm a working connection.

## Daily checks

- **Dashboard** lists items to review and links to worker and communication details. Database attention counts stop at 100+. AX/IP shows the worker’s total spool file count, which can include legitimate traffic. A heartbeat older than 45 seconds hides those counts. The latest transfer for up to five peers links to the 24-hour FBB report. Service states can be cached for 60 seconds. Unavailable systemd data is not evidence of an outage. Radio rows use existing local worker snapshots. Opening the dashboard does not contact a modem or enumerate the inbound spool.
- **Ports & Radio** lists the actual configured port numbers. Select a port to configure it. Open a radio activity link to filter by that port. The advanced AX/IP sections retain their values when collapsed.
- **Mail & Forwarding** summarizes stored outgoing states. For a single partner, open **Forwarding partners**, expand the callsign and choose forwarding activity, recovery or radio activity. Reported states depend on the delivery protocol.
- **Reports & Logs → Forwarding activity** reads up to the latest 64 MiB of the current AX/IP log. Select a window from 15 minutes to seven days. Check coverage before comparing totals. A seven-day selection cannot recover rotated records. Use **Radio activity log** for custom UTC dates and port, direction and callsign filters.
- **Maintenance & Recovery → AX/IP inbound spool** goes directly to the bulk controls. Follow the instructions for the chosen action. **FBB recovery** is a separate review of delivery evidence. A pending record alone does not authorize retransmission or deletion.
- **Users & Security → Caller directory** links WordPress profiles to their mailbox and permission scope. Check the scope before saving. **Emergency operations** shows the authorized user IDs, ports and duration. A banner appears during an active window. See [Personal Mail](Unified-Mail.md).
- Retention is grouped under **Maintenance & Recovery**. Follow the relevant link to change the original policy. Radio archive retention is per port. Personal trash retention governs restoration. Permanent removal and protocol recovery remain separate.

## Previous menu names

All paths below start under **Anything Goes BBS**. Existing admin.php bookmarks still open their original screens, subject to the same permissions and feature requirements. Some screens have several entry points. The table gives one starting point per former submenu.

| Former menu | Section | Task |
|---|---|---|
| General Settings | Station Setup | Station identity |
| Echomail Areas | Mail & Forwarding | Echomail areas |
| Terminal Settings | Station Setup | Terminal preferences |
| Packet Users | Users & Security | Caller directory |
| Packet Mail | Mail & Forwarding | Packet delivery |
| Packet Ports | Ports & Radio | Radio ports |
| Packet Bulletin Quarantine | Maintenance & Recovery | Bulletin quarantine |
| Packet BBS Forwarding | Mail & Forwarding | Forwarding partners |
| Worker Status | Dashboard | Worker status |
| FidoNet Report | Reports & Logs | FidoNet activity |
| Packet Report | Reports & Logs | Packet activity |
| Trace Bulletin by BID | Reports & Logs | Bulletin trace |
| JS8 Bulletin Areas | Content & Services | Bulletins & microblog |
| Legacy Bulletin Pages | Content & Services | Legacy bulletin pages |
| NTS Traffic | Mail & Forwarding | NTS traffic |
| APRS | Ports & Radio | APRS |
| Door Settings | Content & Services | Doors |
| QWKnet | Mail & Forwarding | QWKnet configuration |
| QWKnet exchange | Mail & Forwarding | QWKnet exchange |
| FBB Recovery | Maintenance & Recovery | FBB recovery |
| Personal Mail | Users & Security | Mailbox review |
| File Settings | Content & Services | File areas |
| Terminal Screens | Station Setup | Terminal screen editor |
| Radio Activity Log | Reports & Logs | Radio activity log |

Other useful destinations include **Station Setup → Packet identity**, **Mail & Forwarding → Internet email**, **Mail & Forwarding → Winlink**, **Mail & Forwarding → NNTP** and **Users & Security → First-time callers**.

## Access and compatibility

All eight administration sections require `manage_options`. Ordinary QWKnet mail remains under WordPress Users or Profile with its existing access rule. The user-facing mailbox, terminal menus and worker protocols have no new navigation requirements.

The page registry is in `includes/class-cm-fido-admin-navigation.php`. Keep each existing admin page registered with its original capability, hook, save handler and nonce. The registry only groups and links to those screens after WordPress resolves the request. When adding a destination, include its former name, search terms and any stable fragment ID, then test both Packet Mail states.
