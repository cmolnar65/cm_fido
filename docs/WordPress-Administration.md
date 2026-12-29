# WordPress administration map

Open the **Help** tab at the top of a BBS admin screen or expand **Help for** the current section below the navigation bar. Select an article or **Search all help**. Use **Find a setting or former menu item** to locate a configuration screen by its previous name.

## Common tasks after upgrading

The Dashboard **Station health** combines worker service state, enabled radio and modem status, the AX/IP heartbeat and partner conditions, the last ISP worker result, and delivery queues. Use the linked diagnostic screens to check the services behind a **Degraded** or **Unknown** result. Disabled radio ports appear as off.

Expand **Operational alerts** on the Dashboard to opt in to administrator email. Set a pending queue threshold, the number of recent failed deliveries per transport, a failure window, and the minimum interval between emails. The digest samples every 15 minutes through WordPress cron and depends on your site traffic or host scheduler. Worker failures and missing snapshots, modem disconnects, FBB partner problems, and POP3S or SMTP failures can trigger a digest. Recent failure counts use the latest recorded state and its timestamp. For queues that record only creation time, the failure window uses the record's creation time. All email attempts share the minimum interval, even when the alert details change.

**Maintenance & Recovery → Database diagnostics** is opt-in. Set the minimum duration and the sample interval. Named queue, FBB, mailbox and cleanup reads retain up to 20 slow samples each. The report contains timing, failure flags and UTC timestamps. Statements and message contents stay out of the report. Start with every tenth operation and adjust on a test station.

**Worker Status → Worker resources** shows systemd service memory, CPU usage between samples, tasks, and main-process socket counts where available. Enable 15-minute WordPress cron sampling for trends. A restart starts a new trend. Growth flags require two successive increases in the same service invocation.

**Maintenance & Recovery → Retention and cleanup** edits the shared Packet and FidoNet policies and links to per-partner, per-port and recovery controls. Preview the next database batch and its age range before a manual run. The preview is valid for 15 minutes with unchanged settings. The batch rechecks live delivery state and protects restorable trash. A separate read-only preview counts eligible worker log records, inactive BinkP partials and expired radio archive days. Use the AX/IP spool preview for individual inbound frames.

**Spool and queue alerts** shows growth across three consecutive samples, queue depth, recent repeated failures, old staging files and stale FBB recovery records. Tune the minimum growth and age thresholds under **Operational alerts**. Trend monitoring can run with administrator email off. Stale or missing samples have no current findings. Links open existing review screens. Monitoring preserves all mail and never retries, replays or clears a spool.

Under **Mail & Forwarding → Delivery and forwarding queues**, filter the summary and paginated delivery records by transport and state. The page covers packet RF and AX/IP, individual bulletin destinations, FBB recovery, FTN netmail and echomail, APRS, JS8 relay, and available Internet, Winlink, QWKnet exchange, and file distribution queues. Select JS8 relay or QWKnet to inspect those records. Use the row actions to retry failed FTN netmail, cancel eligible JS8 requests, or cancel remaining file delivery. **Open controls** takes you to the native screen for actions that require protocol-specific recovery, such as resolving an uncertain FBB delivery. The transport rechecks state when you act. Queue rows show delivery metadata. FBB heartbeat counts require a fresh snapshot.

**Station Setup → Configuration consistency** checks station identities, listener collisions, radio endpoints and digipeater targets, AX/IP MAPs, FBB scripts and schedules, FTN route matches and BinkP next hops, Convers and APRS dependencies, and Internet mail, Winlink, and NNTP requirements. Each finding links to its setting. Check bind addresses and real connectivity on your installed station.

**Maintenance & Recovery → Support bundle** downloads a ZIP containing a README, build and runtime versions, a limited configuration summary, worker and modem health, aggregate queue counts, and configuration findings. It omits credentials, host endpoints, private logs, and message bodies. Review the ZIP before sharing it.

**Maintenance & Recovery → Configuration backup and selective restore** exports portable settings for the station and packet services, AX/IP maps, radio cards, terminal services and appearance, BinkP nodes, Netmail routes, FBB partners, Internet mail, Winlink, NNTP, APRS, file service, and operational alerts. Keep this JSON private because it includes endpoints and routes. Credentials, access grants, host file paths, radio authorizations, and free-form forwarding commands stay local. A normal database and host backup is required for full disaster recovery.

Download the current configuration before restoring. Upload the backup to compare current and proposed values, select the sections to apply, then review the affected workers and configuration findings. A preview belongs to the administrator who uploaded it and expires after 15 minutes. Restore validates the selected sections together and commits them in one transaction. Existing keyed radio, node, and forwarding records retain local fields. Ordered Netmail routes and AX/IP MAP lists follow the selected backup. Configure a changed credentialed endpoint on its own settings screen. The restore history records who applied the changes and which sections were selected.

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

When Packet Mail is off, its six dependent pages stay unavailable. Their task links explain the dependency and take you to **Station Setup → Enabled features**. Enabling a feature may require additional installation or a worker restart. The [installation guide](INSTALL.md) explains those steps. A saved setting alone cannot confirm a working connection.

## Daily checks

- **Dashboard** lists items to review and links to worker and communication details. Database attention counts stop at 100+. AX/IP shows the worker’s total spool file count, which can include legitimate traffic. A heartbeat older than 45 seconds hides those counts. The latest transfer for up to five peers links to the 24-hour FBB report. Service states can be cached for 60 seconds. Unavailable systemd data is not evidence of an outage. Radio rows use existing local worker snapshots. Opening the dashboard does not contact a modem or enumerate the inbound spool.
- **Ports & Radio** lists the actual configured port numbers. Select a port to configure it. Open a radio activity link to filter by that port. The advanced AX/IP sections retain their values when collapsed.
- **Mail & Forwarding** summarizes stored outgoing states. For a single partner, open **Forwarding partners**, expand the callsign and choose **Forwarding activity**. The AX/IP history opens at 90 minutes filtered to that peer. **FBB recovery** and **Radio activity** on the same card open the corresponding views.
- **Reports & Logs → Forwarding activity** reads up to the latest 64 MiB of the current AX/IP log. Select a window from 15 minutes to seven days. Check coverage before comparing totals. A seven-day selection cannot recover rotated records. Use **Radio activity log** for custom UTC dates and port, direction and callsign filters.
- In the peer-filtered **Forwarding activity** report, compare AX.25 and TCP connection events with FBB readiness, confirmation, failure and retry events. The NET/ROM section records route changes plus per-peer NODES schedule, fragment submission and interruption. A submitted table records all fragments reaching the local transport.
- Under **Forwarding partners → Link bit rates, YAPP and trace capture**, set a link rate to enable airtime estimates. Each configured partner can preview its next eligible queued message at its stored size. During an offer the worker reports the actual application byte count, the local queue's progress and the last mailbox confirmation it received since worker startup. Airtime is an estimate from size, bit rate and packet framing, with delays and retries excluded. Modem buffer progress and AX.25 acknowledgments are separate from FBB mailbox confirmation.
- Use `MON TRACE port peer` in an authenticated sysop terminal to see the recent local link and then follow it live. To collect the first 32 payload bytes of information frames from one peer, arm **Trace payload peer** for that port. Capture expires after 10 minutes and stays in the bounded private monitor snapshot. A sysop must also request `MON TRACE port peer PAYLOAD` to view it. Captured prefixes can contain login or message text.
- Open **Content & Services → World BBS Directory** to review a complete F1OYP issue diff. **Approve All** updates the searchable directory. **Decline** keeps the current issue. See the [sysop guide](Web-Sysop-Guide.md#world-bbs-directory).
- Open **Bulletin trace** with the BID to compare ingress, local storage, duplicate proposals by offering peer and forwarding outcomes. B2 proposals with no declared type are included when the BID has retained bulletin evidence.
- Open **RF transmission history** to filter metadata by port, transport and stage. Native APRS, Packet and JS8 delivery records appear alongside KISS, BPQtoAGW, VARA and JS8 modem observations. KISS socket submission is the furthest evidence available from a bare modem link. VARA PTT and JS8 TX events show modem activity, and unlabeled events remain unattributed. APRS acknowledgment and JS8 first-hop acknowledgment have different meanings. The history uses bounded worker files and native queue retention.
- **Maintenance & Recovery → AX/IP inbound spool** offers bulk archive, reprocessing and archived file deletion. **FBB recovery** can archive receiver holds or authorize retries across all pages in one preview. Both screens have **Scheduled queue maintenance** with configurable timing, a minimum age and an optional peer filter. See [queue maintenance](AXIP-Persistence-and-Isolation.md#schedule-queue-maintenance).
- **Users & Security → Caller directory** links WordPress profiles to their mailbox and permission scope. Check the scope before saving. **Emergency operations** shows the authorized user IDs, ports and duration. A banner appears during an active window. See [Personal Mail](Unified-Mail.md).
- Retention is grouped under **Maintenance & Recovery**. Follow the relevant link to change the original policy. Radio archive retention is per port. Personal trash retention governs restoration. Permanent removal and protocol recovery remain separate.
- In **Mail & Forwarding → Echomail areas**, expand a row and select **Save area** to update that area. To update a setting across all configured areas, choose **Select all** or **Unselect all** in its column and use **Save bulk changes**. **Downloadable** controls inclusion in caller QWK packets. **Sysop Only** restricts local Web, terminal, QWK, and NNTP access to sysops. Both access settings preserve upstream mail routing.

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
