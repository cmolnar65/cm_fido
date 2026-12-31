# Anything Goes BBS Web Sysop Guide

## Choose the right control

The WordPress dashboard manages the station. The public-facing BBS home provides caller services. **Personal Mail** on the BBS home aggregates incoming and sent mail. **Packet Station → Personal Mail** includes packet composition and JS8 pickup options. For audited oversight, use **Anything Goes BBS → Users & Security → Mailbox review**.

For a new installation, start with [installation](INSTALL.md) and [guided setup](WordPress-Administration.md#starting-a-station). For a running station, check [worker status](#start-of-shift), [terminal roles](#shared-terminal-navigation) and [mail permissions](Unified-Mail.md). Saving a terminal staff profile does not grant WordPress administration rights.

See the [WordPress administration map](WordPress-Administration.md) for guided setup, task search and the previous menu names.

See [Unified Personal Mail](Unified-Mail.md) for shared Inbox and Sent Mail, reply and forward permissions, emergency RF access and oversight.

Use the **Anything Goes BBS** menu in the WordPress dashboard to configure the station, manage callers and mail, and review reports. The administration screens require the WordPress **manage_options** capability. Enable **Amateur Radio Packet Mail** under **Station Setup → Enabled features** to expose the Packet Mail, Packet Ports, Packet Users, and Packet BBS Forwarding screens.

For service installation, storage paths, and configuration changes that require a worker restart, see the [Installation Guide](INSTALL.md). For sysop commands over a terminal connection, see the [Terminal User Guide](Terminal-User-Guide.md).

- [Start of shift](#start-of-shift)
- [Station and peer settings](#station-and-peer-settings)
- [Callers, terminal, and doors](#callers-terminal-and-doors)
- [Mail operations](#mail-operations)
- [Reports](#reports)
- [Offline mail](#offline-mail)
- [Caller file areas](#caller-file-areas)
- [Custom Node and Files screens](#custom-node-and-files-screens)
- [Radio and optional services](#radio-and-optional-services)

## Start of shift

1. Open **Worker Status** and check the services you expect to run. Compare the PID, last process start, and automatic restart count with an earlier check if you suspect a restart loop.
2. Open **Packet Report** or **FidoNet Report** and check the activity coverage and report date. Inspect the counters for the peer or area you’re investigating.
3. Follow up in **Mail & Forwarding → Forwarding partners**, **Maintenance & Recovery → Bulletin quarantine**, or **Echomail Areas** when the report points to a particular peer, spool record, or area.

### Worker Status

Open **Anything Goes BBS → Dashboard → Worker status** (page slug cm-fido-worker-status). This page shows system uptime, disk capacity and available space for the host and existing Anything Goes BBS data paths, systemd service state, and timer schedules.

| What you see | How to read it |
| --- | --- |
| An enabled unit | Its unit file is enabled for startup. Check **State** and **Substate** for what it is doing now. |
| Active / running | The process is up. Use the reports or worker logs to verify that it is handling traffic. |
| Inactive / dead on the ISP service | This is normal between runs of the timer-triggered one-shot service. Check **Result** and the timer's previous and next triggers. |
| Matches installed build | A running PHP worker, including Convers, reports its package at startup. **No** means the package differs. **Unknown** means the build or current process identity could not be verified. |
| Restart helper missing, outdated or modified | Update the [shared restart helper](INSTALL.md#automatic-worker-restart-after-plugin-replacement) before requesting a restart. Older copies can skip Convers on updates or reject an entire manual selection containing Convers. |
| Cannot verify the restart helper | Check PHP read access to the host helper and the checksum in build-info.json. A failed check alone does not establish that an upgrade is needed. |
| Automatic restarts increasing | The process is repeatedly restarting under systemd. Check the unit journal for the failure reason. |
| Local systemd status unavailable | The WordPress process could not read systemd. Check host and timer status from the shell with [fido-worker-status.sh](../scripts/fido-worker-status.sh). |

With the manual watcher active and its request marker writable, administrators can select active PHP workers and click **Restart Selected Workers**. Wait for any transfers to finish first. Refresh the page to verify the result and process start times. Selecting Convers can disconnect chat sessions. A worker started before it supported build reporting may show **Unknown** until its next start.

The screen uses the WordPress site time zone for displayed start and trigger times. A timer can be active now and disabled for future boots.

## Station and peer settings

### General Settings and FidoNet peers

Under **System identity**, **BBS URL Slug** sets the first path segment for public BBS pages. The default is `cm-fido`. For example, `anything-goes` puts the BBS at `/anything-goes/` and its JS8 Received Map at `/anything-goes/packet/js8map/`. Existing `/cm-fido/` links and the original JS8 query link still work. Save a single unused slug with letters, digits, and hyphens, or clear it to restore the default.

- Set the BBS name, sysop identity, optional BBS home page, and primary and alternate FTN addresses. For a packet-only station, follow the [packet-only setup](INSTALL.md#packet-only-installation).
- Under the FidoNet settings, configure the BinkP listener, receive directory, files per session, and remote peers. Remote BinkP, packet, and AreaFix credentials serve separate functions. Use the generated protocol values to check the advertised identity.
- Save **Outbound routes** for netmail next hops. Add **Recipient mappings** when a name in an inbound FTN To field must resolve to a specific WordPress user. Explicit mappings take precedence over automatic name matching.
- Automatic external catalog downloads are optional on new installations. In **Mail & Forwarding → Nodelist**, enable the desired daily or weekly schedule or manually update the list. In **Mail & Forwarding → Echomail areas → AreaFix requests**, use **Automatically refresh BACKBONE.NA weekly** and **Save BACKBONE.NA schedule** to change the independent catalog schedule; **Refresh BACKBONE.NA now** works whether or not automatic refresh is enabled. Disabling either schedule retains its local cache.
- **Station Setup → Packet identity → Report to Packet Nodes** and **Report to BPQ Chat Map** are opt-in for new installations. Existing settings and implicit upgrade defaults remain unchanged. Restart the AX/IP worker using the normal authorized procedure to apply reporting changes.
- Use the **FidoNet nodelist** panel for list status. **Poll a nodelist node → Poll node now** starts an actual BinkP attempt. Check the FidoNet Report and the BinkP session log for the outcome.

### Packet Mail

Use **Station Setup → Packet identity** for the node and BBS identity and greetings. Use **Mail & Forwarding → Packet delivery** for mail defaults. Mail exchange is configured on **Mail & Forwarding → Forwarding partners**.

### Packet Ports

Open **Anything Goes BBS → Ports & Radio** to configure the Port 1 AX/IP listeners and MAPs, the Port 2 terminal listeners, and the KISS, BPQtoAGW, or VARA HF radio ports. Each card saves its own settings. For radio ports, choose the modem driver and set **Listen only** per logical port. See the [restart table](INSTALL.md#5-restart-services-after-configuration-changes) for which worker loads each saved port.

**Packet Station → Routes** lists connected peers first, followed by other peers in descending order of last heard time. Peers without a valid receive time appear last. A stale worker snapshot falls back to configured order. **Ports & Radio → AX/IP & NET/ROM** displays enabled MAPs first. **Mail & Forwarding → Forwarding partners** groups enabled cards above disabled cards across both WordPress and imported partners. Display order does not change routing priority.

Expand **Outbound NODES** on **Packet Station → Routes** for each partner’s remaining fragments, estimated finish and failure counters. At the five-second default, 85 fragments take about seven minutes on an uncongested AX/IP port. **Route expiry risk** flags a duration approaching the local route lifetime. Check retries, load and [Port 1 settings](AXIP-Rollback.md#independent-broadcast-timing) before raising quality or lifetime thresholds. Confirm reception with the remote sysop.

The **Packet Station → Routes** page separates connected-mode session state from recent peer activity. **Heard within 30 minutes** means the AX/IP worker accepted an inbound frame, including a NODES broadcast; it does not prove that a new connection will succeed. The exact last-heard UTC time remains visible. Direction and NET/ROM evidence are marked current, attempt, or last as applicable. While connected, Node-Node means an incoming NET/ROM frame was accepted or an outgoing NET/ROM frame was acknowledged. A missing or stale worker snapshot is unavailable.

For Port 1 forwarding, the suffix in `KO4YAW-15` is an AX.25 **SSID**. Keep it in the MAP and connect command when it identifies the intended endpoint. During mailbox sign-on, a peer connected as `KO4YAW-15` can identify itself with either `;FW: KO4YAW` or `;FW: KO4YAW-15`. An explicit different SSID fails verification. The FBB **SID** is the separate bracketed software and capability string.

Open **Anything Goes BBS → Maintenance & Recovery → FBB recovery** to check Port 1 configuration, the worker heartbeat, receiver queues, storage warnings, outstanding claims and per-peer DNS and transfer status. A stale heartbeat means current operation is unverified. A stale DNS entry uses the previous address while the worker retries. The loop duration includes the normal socket wait.

Port 1 checks saved settings about every ten seconds. A busy MAP waits for idle. If the status shows `bind_failed`, restore the previous UDP port or clear the conflict. For `restart_required`, arrange a controlled restart after all sessions drain. A supervised replacement can request exit 75 when enabled. See [Port 1 configuration](AXIP-Persistence-and-Isolation.md#4-apply-saved-configuration-automatically).

Filter by MAP callsign or BID and select **Pending only** to review unresolved attempts. Check both mailboxes before choosing a delivery outcome. A blocked send can remain on hold with an operator note. Resolve receiving BIDs and send intents before releasing claims. For an interrupted B1 or B2 transfer, the checkpoint form can retain a validated prefix for up to two days. Only a new matching proposal from the same peer can use the prefix. Approving a spool archive moves the matching bytes into the private `.quarantine` directory on a later worker start. Check disk usage there separately.

The dashboard accepts actions from administrators with an approved packet terminal profile. Use the partner callsign to request a poll and the exact MAP callsign for link controls. Suspending a MAP disconnects it and can interrupt a transfer. Restart requires the existing supervisor and restart permissions. Refresh to see the worker result. **Download anonymous counters** exports numeric worker metrics and the heartbeat time without station names, endpoints, routes or message content. An accepted request may expire while the worker is busy.

Forwarding cards support separate mailbox prompt and reverse timeouts. Zero inherits the connection timeout. The effective minimum is 30 seconds. Connection retry cooldown defaults to 300 seconds. Leave binary negotiation and connect scripts at their existing values unless the partner requires a change. A bare calling station can match its verified base call. An explicit SSID such as `KO4YAW-15` must match the transport identity.

Startup and fresh Port 1 exchanges recover abandoned receives and make their unfinished BIDs available for reoffer. Check `packet_fbb_abandoned_receive_failed` and `packet_fbb_receive_retry_allowed`. Unmatchable records and explicit holds remain in **Anything Goes BBS → Maintenance & Recovery → FBB recovery** under state `held`. Scheduled forward polls automatically return eligible interrupted outbound BIDs for the selected peer to the normal queue. Local queue acceptance alone cannot establish outbound delivery.

After a direct Port 1 FBB exchange, the worker waits for that peer's queued and unacknowledged application data before requesting an idle link disconnect. A different peer can drain or disconnect independently. This does not keep an FBB session or AX.25 neighbor link permanently open; see the [AX/IP persistence and isolation stages](AXIP-Persistence-and-Isolation.md).

When a direct FBB poll needs to close an idle Port 1 link first, that peer is reserved through the disconnect and the handoff to the poll; another peer remains free to reconnect. The worker logs `packet_fbb_link_reservation_acquired` and `packet_fbb_link_reservation_released`. Reservations are cleared when their route or peer becomes unavailable, the poll is no longer due, or the session takes ownership. NET/ROM mailbox sessions do not reserve their neighbor's automatic connection. This reservation alone does not enable the persistent-link policy.

For each enabled Port 1 MAP, **Maintain link** opts that peer into persistent AX.25 reconnect and idle validation; it defaults off and requires Port 1 **Automatic link initiation**. After 60 seconds without received link activity, an idle peer is sent RR(P). A valid final response completes the check; unanswered polls use Port 1 FRACK and RETRIES, then the link is disconnected. The peer reconnects after at most 30 seconds or the shorter configured Link retry delay, subject to stopped transports and FBB or terminal reservations. Direct FBB sessions may still close and reconnect. This checks the local AX.25 connection, not message delivery. Save the MAP and restart the AX/IP worker for the setting to take effect.



Port 1 resolves hostname MAPs in separate short-lived processes. A slow lookup for one peer can time out without waiting for other peers. If the worker cannot start a resolver process, it logs `map_resolver_start_failed` and `map_resolver_fallback` and uses the previous synchronous lookup. `map_resolve_timeout` identifies a lookup that exceeded 15 seconds. A learned UDP endpoint is retained while it is recent; after 15 minutes without that peer, a changed DNS address can replace it.


If an AX/IP information frame is not acknowledged after its retries, the worker marks that peer's link unavailable and records an `ax25_information_timeout` event. A subsequent disconnect records `information_timeout` as its reason; other peers can continue operating. Scheduled forwarding peers still follow their existing forwarding schedule.


The same screen contains **Packet Chat** and **Public map reporting**. Optional Convers settings configure a unique host name, outbound TCP peers and channel-to-topic mappings. The separate BPQ bridge checkbox enables mapped cross-network traffic; both options default off. See the installation guide for the worker and topology precautions. Configure the local Chat service and any intended BPQ Chat peers, then verify the peer handshake before testing messages. Packet Nodes and BPQ Chat Map have distinct reporting settings and identifiers. Check the published viewer when you need to verify public visibility.

### Packet BBS Forwarding

Review each forwarding card's **Enable forwarding**, **FBB blocked mode**, connect script, transport, allowed times, and reverse-poll policy. Use the card's current status and poll result to see whether a request ran. A mailbox handshake, a reverse poll, and a saved or forwarded message are separate events.

Open **KISS diagnostics** on a live KISS or BPQtoAGW card to check transmission permissions, modem queues, link retries and the inbound spool. Administrators can rescan, request fresh pickup or move inactive records to and from the archive. Read [KISS recovery](reference/kiss.md#recovery) before moving records.

Scheduled direct RF mailbox forwarding uses the existing partner card. Enable forwarding and FBB blocked mode; leave NET/ROM mailbox off. Set **Allowed times** (HHMM-HHMM in the WordPress site time zone), forward and reverse intervals, and Request reverse as needed. Start the Connect script with `C 3 XX9XXX` (replace 3 with the actual enabled transmit-capable KISS, BPQtoAGW or VARA HF logical port, and XX9XXX with the remote station). Put `BBS` on a separate line if the remote node requires mailbox entry. `C 1 XX9XXX` and existing implicit MAP selection continue to use Port 1. A `TIMES HHMM-HHMM` block can select a different port at different times; the partner's Allowed times still applies. Port 2, JS8, listen-only and unavailable ports cannot originate FBB. RF connections need no AX/IP MAP and do not fall back to Port 1. The selected worker reuses FBB queue claims, BIDs, transfer negotiation and reverse receipt. VARA HF outbound calls use the configured modem callsign; incoming ordinary terminal sessions remain unchanged. Manual `FWD call NOW` is still a Port 1 control. Shared KISS/VARA transmitter coordination is not implemented; avoid overlapping schedules when sharing a transmitter. Live interoperability and RF acceptance remain pending.

After an outbound FBB session fails, automatic forwarding, reverse polling, queued-mail attempts and Mail For pickup to that peer on the same port wait at least five minutes (300 seconds). Existing partner cards need no changes. The cooldown is worker-local and is cleared by worker restart; the existing queued-message retry delay can also apply. An explicit sysop `FWD call NOW` request on Port 1 may override the cooldown once, but not Allowed times, disabled or unavailable transports, active conversations or terminal reservations. A local modem-busy or unavailable connection request is not a failed established session. The card shows Automatic retry cooldown and the next eligible scheduled poll. Journal event `packet_fbb_connection_retry_backoff` identifies the peer, port, reason and retry time. Failed sessions record their phase; incompatible SIDs include the bounded remote SID (or invalid-format marker), the capability reason and the local binary/B1/B2 choices. Timeout records include the configured/effective timeout, elapsed seconds, SID-received and payload-sent flags. A failure before mailbox entry is not a protocol incompatibility.

Known FBB/MBL BIDs are checked before reservation: completed BIDs are rejected without a duplicate INSERT, active reservations deferred. An atomic primary key still arbitrates concurrent reservations. Expected collisions are handled quietly after ledger confirmation; database failures defer the offer and log `packet_fbb_bid_reservation_error` (stage and bounded metadata, no raw INSERT). `packet_fbb_duplicate_rejected` is normal; `packet_fbb_bid_deferred` distinguishes in-progress and failed reservations. The new reservation error event includes peer, BID, message type, stage (`lookup`, `insert`, `conflict_lookup`, `conflict_unconfirmed`) and a database-error flag. Do not delete the ledger to resolve a duplicate.

Use **Anything Goes BBS → Maintenance & Recovery → FBB recovery** to review retained staged-frame claims, database checkpoints, send intents, and BIDs left in the receiving state. The page shows redacted checkpoint summaries and requires an operator note for each resolution. Receiving BIDs are reviewed first: retry authorization is refused if matching inbound storage exists, and an existing stored record can be reconciled to the BID ledger. Check the link and spool outcome before resolving a send intent. “Accepted by link queue” means local queue acceptance only; it does not confirm remote storage. Resolution is blocked while a receiver still holds that peer's active database lock.

See [scheduled direct RF mailbox forwarding](INSTALL.md#scheduled-direct-rf-mailbox-forwarding).

| Task | Settings to check |
| --- | --- |
| Send bulletins by area | List the accepted area tags under **Bulletin areas for this partner**. |
| Send bulletins by distribution | Enable **Match bulletins by distribution across all areas**. Enter the accepted distribution, such as WW, in **Hierarchical Routes (Flood Bulls)**. The area list can be blank. Use an explicit @WW on the post. |
| Relay bulletins received from elsewhere | Enable **Forward received bulletins** on each intended downstream card. Newly accepted bulletins must also match the card’s area or distribution rules. The relay preserves the BID, excludes ingress and previously visited peers, and tracks each delivery separately. |
| Keep a feed limited to Personal Mail | Turn on **Send Personal Mail only**. |

For a bulletin fan-out test, keep the BID and check each intended peer separately. A forwarded result records that leg as delivered. A remote duplicate means the peer reported it already held that BID. When other mail is queued, correlate using per-peer delivery records or the exact BID on the remote BBS. For scripts, NET/ROM mailbox entry, and diagnostics, see [Port 1 BBS forwarding](INSTALL.md#8-configure-port-1-bbs-forwarding).

On a connected transmit-enabled radio card, select a configured position,
weather, or Mail For beacon and click **Send Beacon Now**. The request bypasses
the scheduled interval. Check the radio worker journal for the result. The
[installation guide](INSTALL.md#send-an-rf-beacon-on-demand) also lists the
equivalent terminal commands.

## Callers, terminal, and doors

- **Packet Users:** Review and approve callsign claims, manage administrative flags, and add or import packet-only identities where applicable. **Permit Email** governs Personal Mail, including private bulletin replies. **Allow Sending Bulls** governs public bulletin posting. A forwarding card still requires its own configuration and enablement.
- **Terminal Settings:** Configure terminal behavior and session limits, ANSI menus and login screens, caller access, and the optional web terminal. Review the [terminal guide](Terminal-User-Guide.md) for caller and sysop workflows.
- **Door Settings:** Add or edit each door's executable, launcher, arguments, terminal mode, encoding, and time limit. Test from the terminal index with the intended display mode. For browser Tic-Tac-Toe, enable **Browser Door Access** on its existing enabled card. The browser terminal must also be enabled. For other trusted native standard-I/O or Usurper doors, enable Browser Door Access and separately confirm the door is suitable for browser keyboard/ANSI operation. Existing non-Tic-Tac-Toe cards are not automatically browser-enabled. Changing a previously confirmed launcher, executable, arguments, mode or encoding clears its confirmation. Validate safe exit, input, cursor display, timeouts and disconnect cleanup with a controlled account; incompatible games stay Telnet/SSH-only. The worker blocks Ctrl+C, Ctrl+D, Ctrl+Z, Ctrl+\\ and other non-game control bytes across door transports; the dedicated SSH bridge suppresses terminal-generated signals. This is not a sandbox: only enable trusted programs that cannot expose a shell, debugger or host files through any game feature or abnormal exit. Keep any known unsafe door disabled on every transport. See [Terminal doors and caller accounts](INSTALL.md#terminal-doors-and-caller-accounts).

**Caller Settings** is at the bottom of the BBS home’s right column. It displays the caller’s verification, approved callsign, and access, and lets callers save their reading and terminal preferences. Linked users share settings and permissions across both logins. Review pending callers and their **Contact Sysop** messages under **Terminal callers**, where terminal `SP SYSOP` messages also arrive. Verified callers can post to subscribed echomail groups subject to area read-only and moderation settings. Packet postings require an approved callsign and the applicable station and caller grants.

## Mail operations

### Echomail Areas

Open **Echomail Areas** to create, enable, or disable areas, select the uplink, and set posting and moderation options. AreaFix requests are queued for the selected uplink. Review inbound quarantine on the same page. For an unknown area, create or enable the correct area and use **Retry** on the quarantined record. Use bulk deletion only when the listed records can be discarded.

### Packet bulletins and quarantine

Open **Anything Goes BBS → Reports & Logs → Bulletin trace** and enter the exact BID. The lookup shows retained ingress and quarantine records, routing history, and the latest persisted outcome for each forwarding peer. **Body forwarded** and **Remote already had BID** are distinct outcomes. A mailbox handshake is not a delivery receipt. The current forwarding-card section uses today's settings, so it can differ from the recorded delivery history. The trace is read-only and shows times in Mountain time.

On the **Packet Station**, the bulletin reader offers **Reply** for a public follow-up and **Reply to Sender** for private Personal Mail. Both quote the original in the web draft. Public replies prefill the area and distribution. Review the selected distribution before posting, particularly on cards that forward by explicit distribution.

For a large backlog, open **Anything Goes BBS → Maintenance & Recovery → AX/IP inbound spool → Background spool maintenance**. Back up the spool and database. Queue a preview, inspect the counts and protected sessions, then approve the matching files. **When idle** lets the updated AX/IP worker archive or restore in small batches. The page can be closed. Message recovery and the older manual controls require a stopped worker. See the [maintenance and rollback guide](AXIP-Persistence-and-Isolation.md#background-spool-maintenance).

Open **Maintenance & Recovery → Bulletin quarantine** (page slug cm-fido-packet-quarantine) to review the source, BID, reason, and received message. Personal Mail and NTS traffic use separate private storage. Expand **View message** to see routing and control details. The AX/IP spool section shows staged records and allows diagnostic decoding. Use **Debug and temporary files** with the worker stopped to remove expired temporary files and handled debug records. Pending frames use reversible archive and restore. Recovery references in the Packet Report identify frame IDs used by saved FBB sessions.

### World BBS Directory

Open **Anything Goes BBS → Content & Services → World BBS Directory**. On the first run after upgrading, Anything Goes scans received bulletins in the **BBS** area and publishes the newest valid F1OYP *World BBS Listing* by issue month. If no matching complete issue is stored, the directory waits for the first review. WordPress cron checks for new issues hourly. Opening the review page also checks.

Each pending issue shows one diff against the published issue, with the source BID and added, changed and no-longer-listed entries. **Approve All** publishes that issue in one click. **Decline** keeps the current directory and records the decision. Older issues cannot replace a newer published edition. An updated diff is required if another administrator has published an issue while a review was open.

Signed-in callers open **Packet Station → World BBS Directory** to search by callsign, country or advertised details. Each BBS has one row with separate columns for its route, hostname or IP, port, software and city. Missing values are blank. Matching numbers keep alternate access details associated across columns, and software codes come from the bulletin. At the Node or Packet BBS prompt, `BBSLIST callsign or country [page]` searches the same issue in Web Terminal, SSH and ANSI Telnet. Listing data goes to the directory only. Packet forwarding, routing, AX/IP maps, NET/ROM and White Pages use their existing sources. The directory lists individual rows from the bulletin. Regions the publisher refers to an external list require consulting that source.

### NTS Traffic and legacy bulletin pages

- **NTS Traffic:** Review traffic by record or **Active alerts**. Use **Enter a radiogram for review** to save a new radiogram, then follow the actions offered for its current state. Check relay outcome and any outstanding delivery or disposition before closing the record. See [Packet NTS traffic](INSTALL.md#packet-nts-traffic).
- **Legacy Bulletin Pages:** Use this screen for the compatibility workflow when migrating existing bulletin pages. Preserve their page IDs, shortcodes, and permalinks, and verify representative links while signed out before retiring the old plugin. See the [legacy shortcode migration procedure](INSTALL.md#replace-the-ko4yaw-nntp-bulletin-shortcodes).

## Reports

Both reports offer a date picker and previous-day navigation. Today's report uses the WordPress site’s day boundary. **Stored** counts are retained inventory. **Today** counts are activity within the selected day. Use the **Total** row at the bottom of populated tables for the column sums. A dash indicates unavailable data where a count is expected. Older saved snapshot tables retain the layout captured at the time.

Historical reports have two parts. The saved snapshot shows inventory and queues as they stood at the indicated capture time. WordPress Cron schedules snapshots about every 15 minutes. The full-day rollup counts recorded events after the day closes. If a snapshot was missed, the report may still have a full-day activity rollup. Use the coverage note and capture time before comparing days. Activity collection begins when enabled, and workers on older builds may have left gaps.

### Packet Report

For one partner, go to **Mail & Forwarding → Forwarding partners**, expand its callsign and select **Forwarding activity**. The **AX/IP partner and FBB history** opens at 90 minutes with that peer selected. Choose a window from 15 minutes to seven days. The report reads up to 64 MiB of the current AX/IP log and flags partial coverage. The transfers and diagnostics table shows up to 100 recent matching events. Use **FBB recovery** on the same partner card to review an unresolved delivery.

Open **Anything Goes BBS → Reports & Logs → Packet activity** (page slug cm-fido-packet-report).

| Section | What to look for |
| --- | --- |
| Live Packet Port Status | Current AX/IP and terminal worker states and the configured mode and modem state for every enabled KISS, BPQtoAGW, and VARA port. The live table also appears when viewing a historical report. |
| Enabled forwarding partners today | AX.25 counts are link connections. FBB counts are inbound mailbox opens and outbound attempts. Personal and bulletin mail columns count stored inbound messages and acknowledged outbound deliveries. Read failure reasons alongside the counts. |
| Bulletins by area | Retained bulletin inventory and incoming traffic by area. |
| Stored private mail by recipient | Retained and new mail grouped by assigned WordPress account. Check the separate unassigned count when a recipient reports missing mail. |
| AX/IP inbound spool | Pending frames by peer and type, oldest received time, and saved FBB recovery references. |
| Packet rejections and quarantine | Rejections recorded in the day, any separately counted rate-limited events, and stored quarantine counts by reason. |

For housekeeping, review the saved retention policies and use **Preview saved retention policies** before **Run housekeeping now**. Retention covers distinct stores including mail, logs, spool records, BIDs, and partner deliveries. See [Configure housekeeping](INSTALL.md#configure-housekeeping).

### FidoNet Report

Open **Anything Goes BBS → Reports & Logs → FidoNet activity** (page slug cm-fido-fidonet-report).

| Section | What to look for |
| --- | --- |
| Received netmail by recipient | Stored and newly received netmail grouped by recipient and mapping status. |
| Outbound deliveries by current status | Queue and delivery inventory for NetMail and Echomail. **Updated today** is based on the record’s update time. |
| Echomail groups | Area state and uplink, retained posts, inbound mail, local posts, and delivery counts. One post can have more than one delivery. |
| FidoNet systems today | Netmail and echomail traffic by system, alongside BinkP inbound sessions, polls, direct-send attempts, and failures. Read the BinkP coverage note above the table. |
| BinkP failures and Echomail quarantine | Failure and receive issue categories, and quarantined mail by reason with its oldest received time. |

When a BinkP poll shows activity but no new mail, check the handshake log for completed file transfers and skipped offers, then check the relevant report or quarantine for the toss outcome.

## Radio and optional services

| Screen or card | Sysop workflow |
| --- | --- |
| **Ports & Radio → Radio ports → JS8 (JS8Call TCP)** | Configure the modem endpoint, Listen only, activity retention, heartbeat and station-query controls. See [JS8 port settings and verification](#js8-port-settings-and-verification). |
| **APRS** | Configure selected ports, weather and station beacons, APRS messaging, APRS-IS options, associated sender position gating and per-port RF downlink paths. Check the APRS page for received data and the relevant worker status for transport. See [APRS setup](INSTALL.md#aprs). |
| **Mail & Forwarding → NNTP** | Choose which Packet and FidoNet areas the reader exposes and set NNTP read-only independently of web posting. See [NNTP setup](INSTALL.md#nntp-reader-for-packet-and-fidonet). |
| **POP3S / SMTP submission** | Configure this optional mail-client listener on the host. Check cm-fido-mail.service in Worker Status. See [Packet Personal Mail over POP3S and SMTP](INSTALL.md#packet-personal-mail-over-pop3s-and-smtp-submission). |
| **Mail & Forwarding → Internet email** | Configure the upstream provider and permitted accounts. Check cm-fido-isp.timer for schedule and the service log for actual provider transfers. See [Upstream ISP email gateway](INSTALL.md#upstream-isp-email-gateway). |
| **Winlink** | Use the station and per-user controls for RMS polling and the CMS gateway. Manual polling reports sanitized proposal errors and fixed server-notice categories, with optional receive-only CLI indicators and ordered allowlisted labels; account status shows the general result. See the [Winlink User and Sysop Guide](Winlink-User-and-Sysop-Guide.md). |

For the APRS-IS gateway, associated position gating is optional and defaults off. Set the RF downlink path for each enabled downlink port (blank means direct). Positions are eligible only after a message is accepted for RF, using recent APRS-IS history and the same port; unchanged station positions are suppressed for 30 minutes. These settings do not extend the existing local-recipient eligibility rules. See [APRS-IS gateway setup](INSTALL.md#aprs-is-gateway).

Use [Features and Functionality](Features-and-Functionality.md) for an overview and the [deferred roadmap](deferred-roadmap.md) for work that still needs implementation or live verification.

## Offline mail

The BBS home page has an **Offline mail (QWK/REP)** tile. Enable the PHP ZIP extension for WordPress web requests and for the PHP CLI runtime that runs `cm-fido-telnet.service`. The web runtime uses it for QWK export and REP import. The Telnet worker uses it for QWK export and direct REP import. The PHP upload limit must allow up to 4 MiB, with room for multipart form overhead in the POST limit. The transfer page requires HTTPS.

Callers manage Packet and echomail areas on the **Echomail groups** and **Bulletin areas** lists. Each row has a **Subscribe** and a **Download** checkbox. **Subscribe** preserves the existing echomail posting subscription or saves Packet area membership. **Download** controls which enabled conferences contribute unread messages to QWK. Use **All** or **None** at the top of either column to select or clear its enabled checkboxes, then choose **Save area preferences**. The **Offline mail** screen handles transfers. Packet posting continues to use the account’s Packet permissions.

Web callers choose **Prepare QWK**, **Download QWK**, then **Confirm saved download**. Telnet callers open Packet BBS or FidoNet mail and enter `QWK DOWNLOAD` for ZMODEM or `QWK DOWNLOAD YMODEM` for YMODEM. The client must negotiate Telnet binary mode in both directions. Successful protocol completion records receipt automatically. A confirmed download updates the shared echomail read pointers and the Packet bulletin read marks for both linked and terminal-only callers. Previously confirmed Packet QWK downloads are included in the upgrade. An interrupted download leaves the retained packet available to retry. Verified callers can use `QWK UPLOAD YMODEM` or `QWK UPLOAD ZMODEM` to upload one REP file of at most 4 MiB over binary Telnet, or `QWK WEB` for HTTPS transfers from Telnet and SSH. The receiver validates CRC and size and imports only a completed single-file transfer; the shared importer validates board and packet contents. Both receivers reject additional files and require a complete bounded transfer.

Verified WordPress-linked callers can opt in to private mail on the Offline mail page or with `QWK PRIVATE ON`. Conference 0 contains only their own unread, undeleted messages. Private inclusion is off by default; turning it on or off discards an unconfirmed staged packet. Retained private packets require current authorization and message visibility. Confirming delivery marks included Packet Personal Mail and FTN NetMail read. Private replies to an available owned Personal Mail message use the original stored sender (Packet, ISP, or JS8 pickup); existing permission, route and size rules apply. For new private messages in conference 0, clear the reply reference and set To to a base callsign, CALL@route or CALL@JS8 (local pickup, no immediate RF). For longer destinations set To to SMTP and start the body with TO: email, or set To to FTN and start with ADDRESS: FTN-address followed by TO: recipient-name, then the message. Use a real destination in place of each placeholder. FTN NetMail exports use reserved seven-digit references above 8000000; a confirmed FTN reference replies to the original stored sender, FTN origin and MSGID through the usual outbound queue. References that collide with old Packet messages or exceed the classic range fail closed. Retained archives are private database records; protect database backups and downloaded files.

REP imports report each reply separately. An already imported reply shows its prior outcome. An unconfirmed reply may still be processing or may have been interrupted after it was claimed. Check the destination area, moderation queue, and active requests before intervening. The system keeps that receipt reserved to avoid posting the same reply twice.

### QWKnet (Synchronet HTTPS hub)

Node and hub exchange uses the Synchronet `qnet-http` convention. Obtain a QWK node ID/password and conference numbers from the hub sysop. Classic CP437 is the default. Enable UTF-8/QWKE, private mail, files and voting only for peers configured to exchange them. Enable stable Message-ID and VIA. Configure distinct, enabled local echomail areas **with no FidoNet uplink**. They must use the existing local posting permissions and moderation. A local area cannot map to two hubs.

In private `wp-config.php`, add a constant like this (replace every example value, especially the start time and password):

```php
define('CM_FIDO_QWKNET_HUBS', [
    'HUBID' => [
        'node' => 'MYBBS',
        'url' => 'https://hub.example.org/qwk.ssjs',
        'password' => 'REPLACE_WITH_HUB_PASSWORD',
        'since' => '2026-12-22 00:00:00', // UTC; no older local posts exported
        'conferences' => [100 => 'QWK.CHAT', 101 => 'QWK.TECH'],
    ],
]);
```

Open **Anything Goes BBS → Mail & Forwarding → QWKnet configuration → Poll now** as sysop. Manual polling remains the default. Set 'auto_poll' => true for a configured hub to enable hourly WordPress Cron; disable it to stop scheduled requests. The page shows the last automatic result. A retained REP with an uncertain upload attempt (including legacy pending packets without an attempt marker) blocks automatic resend; review the remote hub and check the explicit retry confirmation before manually retrying. No systemd service is needed. Each poll sends a bounded classic REP of published local posts created on or after the UTC start time, downloads the hub's QWK, validates its records and mapped conferences, and acknowledges the byte count only after import. The hub receives no caller private mail. Imported posts appear in mapped Echomail groups and are not exported to the originating hub or FidoNet. A message's remote ID is retained for duplicate suppression. Unknown conferences, disabled private/voting records or missing public IDs stop import without acknowledgment; correct the hub settings or mappings before retrying. Ancillary ZIP members are not extracted.

Outbound packets are retained privately in the database until accepted (HTTP 200) and recorded. An uncertain upload may already have been accepted; verify with the hub before manually polling again. The same retained REP uses stable message IDs. A confirmed outbound upload whose local receipts fail can finish recording receipts on the next poll without another upload. Do not change the hub identity, mappings, or start time while a pending packet remains. The expanded options below enable those functions independently. Inbound dates are stored using the local receipt time. Keep passwords and database backups private.

#### Serving as a QWKnet hub and expanded exchange

The hub is opt-in. Configure distinct passwords per node, a local board ID, UTC starting time and conference maps in private wp-config.php. Example:

```php
define('CM_FIDO_QWKNET_SERVER', [
    'id' => 'MYBBS',
    'nodes' => [
        'NODE1' => [
            'password' => 'REPLACE_WITH_UNIQUE_NODE_PASSWORD',
            'since' => '2026-12-22 00:00:00',
            'conferences' => [100 => 'QWK.CHAT'],
            'utf8' => true,
            'private_users' => ['Local User' => 123], // actual verified WordPress user ID
            'exchange_files' => true,
            'exchange_votes' => true,
            'relay_private_to' => ['NODE2'], // optional explicit downstream destination IDs
            'accept_private_relay' => false,
            'relay_votes' => true,
        ],
    ],
]);
```

Use the same optional feature keys inside individual CM_FIDO_QWKNET_HUBS entries for a node. Default values are false or an empty private-user map. A hub client connects to `https://your-bbs.example.org/qwk.ssjs` with HTTP Basic authentication over HTTPS; configure the web server to route this path through WordPress and pass the Authorization header to PHP. Do not expose it over HTTP. It serves retained QWK packets by GET, accepts REP by POST, and acknowledges a matching retained byte count on POST ?received=N. Existing hub mappings must not overlap outbound node mappings; the server republishes eligible public posts between configured downstream nodes with loop suppression. Credentials remain in wp-config.php. No new systemd service.

Private federation is separate from caller Packet/ISP/FTN/JS8 mail. Set explicit peer-specific local alias-to-verified-user mappings. Users open their WordPress account/profile **QWKnet mail** page to send and read their own peer-specific messages. For a node sending to a remote address use Name@BBS when appropriate. The hub serves private messages to the selected peer; received messages must address an explicitly mapped local recipient or an expressly permitted downstream private route. Unmapped private mail is rejected without acknowledgment unless the hub source node explicitly lists the destination node in relay_private_to and the destination enables accept_private_relay. The destination receives the original private message through its retained packet, with stable identity and VIA; no arbitrary RF, Internet or FidoNet relay. Both downstream nodes must enable relay_votes and exchange_votes for automatic voting-event redistribution in a shared mapped area. The sysop **QWKnet exchange** screen exposes only their own mapped mail, plus enabled peer-specific file/voting queues. Files are uploaded or downloaded explicitly (2 MiB outgoing, total packet 4 MiB maximum), kept private and not automatically published as caller files. Voting entries use a single Synchronet VOTING.DAT event, with an offset marker, [poll:ID], [vote:ID] or [close:ID] and mapped Conference. The screen permits reviewing received events and queueing outgoing events; it is an exchange interface, not a native local poll/tally engine. Unrecognized/disallowed records stop the packet without acknowledgment. Remove reviewed received items to reclaim storage; duplicate receipts are retained.

UTF-8 uses Synchronet HEADERS.DAT offset records and LF bodies, and QWKE uses full Subject/To lines rather than relying on fixed 25-byte fields. Keep classic CP437 for peers that do not support these extensions. Test with an isolated peer before enabling any live polling or hub access.

## Caller file areas

Open **Anything Goes BBS → Content & Services → File areas** to set the private storage directory and upload limit, configure areas, and review uploads. File areas start disabled. Create an absolute directory writable by the WordPress PHP service account, outside the site document root and without a web-server alias. Uploaded files use private generated storage names. Changing the directory affects future uploads. Keep the previous directory available for existing catalog entries. The site's PHP upload and POST limits also apply.

Use **Add area** to create an area and set listing, download, and upload access independently. Listing and downloading are available to signed-in callers where enabled. Uploading also requires BBS verification. Save each area with its own button. Once enabled, callers open **Files** from the BBS home to browse, search, filter by publication date, scan **New since previous visit**, list supported archive contents, or submit an upload in an eligible area. Browser file visits use a signed 30-minute snapshot. Terminal `NEW` uses the prior visit timestamp of the authenticated caller (shared by linked identities); pagination preserves the same snapshot, and a first visit includes older files. The scan uses UTC publication time, not upload time, and may repeat records at the same-second boundary.

Under **Pending uploads**, the sysop can download an attachment for review, edit its description, and approve or reject it. Only approved files can be served through the caller download handler. Callers see their own recent submission statuses on the Files page. Binary Telnet callers can enter `UPLOAD [YMODEM|ZMODEM] area-id description` and send one file up to the configured 1–100 MiB limit; private storage must be writable by the Telnet service user. Uploads stream into a bounded temporary file, reject unsafe names, and recheck caller verification and area permission before recording a pending submission. Cancellation, incomplete transfer and failed recording must not publish a file. Omitting the protocol uses YMODEM.

Open File Settings as a sysop after upgrading so WordPress can initialize or upgrade the catalog, terminal download receipts, area associations, and outbound hatch queue. If WordPress and Telnet run as different service users, use a private setgid storage directory owned by a shared service group (for example, mode `2770`). New uploads use mode `0640` in that directory. Apply equivalent group ownership and read access to existing uploads as needed. Keep the directory and files inaccessible to unrelated accounts. `MARK`/`UNMARK` and `BATCH [YMODEM|ZMODEM]` allow a terminal caller to select up to 20 files and receive them in a single protocol session. Every file is rechecked for access, individually acknowledged and recorded; cancellation leaves unconfirmed IDs selected. An archive listing in the browser or `BROWSE id [page]` requires both listing and download permissions, an archive no larger than 100 MiB and at most 100,000 members. The BBS lists only names and sizes, does not extract or execute members, and sanitizes display controls. Archive metadata listings show names and sizes without extracting files. ZIP, TAR and ARJ have PHP paths; optional libarchive-tools adds TAR.XZ, extended TAR, 7z, RAR and LHA/LZH. Corrupt archives, unavailable decoders and resource limits fail closed.

### Local TIC intake testing

The private file-echo inbox accepts a completed .TIC or payload from a local fixture. Run WP-CLI as the account that owns the configured file store and specify a WordPress administrator with `--user`. Use an existing file-area ID in `--map`. Keep the same link and mapping for both commands. The TIC's From must match the configured link AKA, and To, when supplied, must match the local AKA. Multiple AKAs and mappings can be comma-separated. Use `CM_FIDO_TIC_PASSWORD` in the process environment if the fixture uses a TIC password.

```bash
wp --user=admin cm-fido tic-stage /tmp/SAMPLE.TIC --link=fixture --from=1:104/126 --to=1:104/125 --map=TESTFILES:1
wp --user=admin cm-fido tic-stage /tmp/TEST.BIN --link=fixture --from=1:104/126 --to=1:104/125 --map=TESTFILES:1
```

The order of the two commands can be reversed. **Maintenance & Recovery → File recovery** shows waiting, rejected, duplicate, conflict, expired, and paired objects. A valid match appears under **Pending uploads** and becomes available to callers only after sysop approval. `Replaces` is recorded for review and does not replace anything automatically. On subsequent intake, unmatched receipts expire after seven days and old receipt records age out after fourteen days. The inbox holds up to 250 receipts and 100 MiB of payloads. This local fixture command makes no BinkP connection.

### Inbound BinkP file feeds

File-echo intake defaults to off. In **Content & Services → File areas → BinkP file echoes — inbound feeds and downstream distribution**, expand a saved remote node and enable intake only for an agreed feed. The remote node must be enabled and use a BinkP session password. Map each allowed file echo to a local file area with one `TAG area-id` line, for example `TESTFILES 1`. Set a separate TIC password when the feed requires one. Leave the password blank to keep the stored password, or use **Clear saved TIC password**. The TIC From must match that link's configured AKA. When To is supplied, it must match a local AKA on that link. The link's domain is used for addresses that omit a domain.

On enabled links, ordinary payload files and `.TIC` files enter the private inbox. `.PKT` and weekday-suffixed bundles keep their mail meaning. Generic `.ZIP` files also keep their mail meaning unless their wire names start with a prefix explicitly reserved on the link, such as `EF-`. Agree that prefix with the peer before using it. A prefixed ZIP can arrive before its TIC. A ZIP without an agreed prefix travels through the echomail bundle path.

BinkP records an individual `M_GOT` after writing the private receipt and any payload bytes. The handshake log then records the file-echo processing result separately from netmail and echomail. A size or CRC mismatch, denied area, or wrong TIC password is visible in **File echo receipts** and never publishes a file. A complete valid pair goes to **Pending uploads** for approval unless its area is explicitly transit-only and it has no Replaces request. If private staging is unavailable or full, the worker uses `M_SKIP`; the peer can offer the object again later. If catalog processing fails after receipt, a subsequent object or reoffer from that link retries pairing. Existing BinkP session limits apply, and TIC control files have a 64 KiB limit. Each link can hold up to 125 receipts and 50 MiB of payloads within the shared inbox limits.

The WordPress and BinkP accounts both need access to the configured private storage. If they are distinct, use a shared service group and a private setgid directory as described above. If a local fixture already created a private `tic-inbox`, give the group access to that subdirectory (mode `2770`), group read access to existing receipts and blobs (mode `0640`), and group read/write access to `inbox.lock` (mode `0660`). After deploying the code, the running BinkP listener must be restarted to load it. Restart the listener after changing an active file feed so its next session uses the saved settings. The local protocol fixture can be run with `php test_script/binkp_file_echo_test.php` with the PHP ZIP extension.

#### Automatically create file areas

Under the upstream link in **BinkP file echoes — inbound feeds and downstream distribution**, enable **Automatically create local areas for unmapped file echoes** if that link may introduce new file echoes. After the TIC and its payload match and pass validation, Anything Goes BBS creates an area named for the TIC's `Area` tag and records that tag and the upstream link on the area card. Caller listing, download, and upload access start disabled. The file goes to **Pending uploads** for approval. Later files on the same link and tag use the same area. Turning off auto-create still allows that link to feed areas that it previously created. Disabling inbound intake for the link stops those imports.

To connect an existing local area to a file echo, use its area ID in the upstream's **File echo mappings**, such as `TESTFILES 1`. Its area card then displays the file echo tag and upstream. Explicit mappings override automatically assigned destinations. The same tag on a different upstream can be mapped to the same local area explicitly. The association controls inbound delivery and makes that upstream and tag selectable for a manual hatch. Open **Content & Services → File areas** after upgrading to install the area-association columns before enabling auto-create.

### Manually hatch an approved file

Open **Content & Services → File areas** as sysop after upgrading so WordPress can create the outbound queue. Under **Manual file hatch**, enter the approved local file ID (shown to sysops in the caller file catalog) and select an upstream file echo for that file's area. The upstream must be enabled, use a BinkP session password, and have an enabled file-echo mapping. The TIC uses the primary local AKA as Origin and From, the selected upstream as To, and the configured TIC password if present.

Use **Queue hatch for BinkP** to stage the delivery for the next authenticated session with that upstream, whether it connects to you or you make an ordinary FidoNet poll. Queueing does not initiate a connection. Files up to 10 MiB are supported. An optional 8.3 wire name can match the receiving system's ZIP naming convention. For example, if the upstream reserves the prefix `EF-` for file-echo ZIPs, enter a name such as `EF-1.ZIP`. The generated TIC carries the payload's exact wire name, size and CRC, and includes the original catalog name as `Lfile` when needed.

**Recent hatch and downstream deliveries** shows separate payload and TIC receipts. The worker offers the payload first when both are outstanding. A skipped or interrupted object stays queued for a later session; a recorded acknowledgment prevents that object being reoffered. **Transport delivered** means the upstream acknowledged both objects. The upstream's validation and publication are separate. Cancel remaining delivery from the queue when it is idle. Each approved file can be hatched once per upstream and tag. Imported TIC files are ineligible for manual hatching so their original provenance is retained.

### Downstream file distribution and FileFix

Open **Content & Services → File areas** after the authorized update to complete file schema 5. Expand the enabled password-authenticated remote node under **BinkP file echoes — inbound feeds and downstream distribution**. Enter one remote TAG and existing local area ID per line in **Downstream permitted mappings**, e.g. `TESTFILES 1`. This grants outbound permission independently of inbound mappings or auto-create. Mappings start subscribed; remove a mapping to revoke it. **Reset all permitted downstream mappings to subscribed** resets remote unsubscriptions. A peer can only change subscriptions inside those permitted mappings. Configure the agreed outbound TIC password and ZIP wire-name conventions. No downstream routes are added to existing links automatically.

Normal received files remain pending review. Approval automatically queues a delivery for each currently subscribed mapped downlink; rejection does not distribute it. Select **Transit only** on an area to turn off all three caller access flags and allow verified matched TICs without ordinary moderation. Existing published files in that area are hidden while those access flags are off; newly received transit files never acquire public publication status. The local bytes and TIC metadata are retained privately for retries and rescans. Replaces requests still wait for explicit review.

The forwarded TIC keeps its original Origin, all prior Path records and Seenby, appends this BBS to Path, and adds the ingress, local and destination AKAs to Seenby. From/To and password are hop-specific. The original 8.3 payload wire name is preserved; ensure each downstream uses the agreed ZIP classification prefix. A destination matching Origin, inbound peer, From, Path or Seenby is skipped on normal forwarding. The independent payload and TIC acknowledgments and cancellations are displayed in **Recent hatch and downstream deliveries**. Unsubscribed/removed mappings cannot claim new deliveries; an in-progress session may complete. Restoring the subscription allows outstanding queued work to resume. A new mapping does not automatically distribute historical files; use a rescan. Delivery occurs on a normal authenticated BinkP session, not a connection initiated by approval. Transport ACK is not remote catalog import.

#### FileFix service

Enable **Permit authenticated FileFix requests and rescans for these mappings** and assign a separate nonempty FileFix password (not the session password). The explicit FTN recipient mapping for `Sysop` must point to a WordPress administrator so private responses have a valid sender. From the exact authenticated configured peer AKA, send private netmail to `FileFix` at the local AKA, with the FileFix password as the subject and commands on individual lines. No forwarded or unverified request is accepted; invalid credentials receive no response. Requests and secrets do not enter the ordinary mailbox. Responses queue as private direct netmail for the requester.

| FileFix command | Effect |
| --- | --- |
| `%HELP` | List supported commands. |
| `%LIST` | List permitted mappings and current subscription state. |
| `%QUERY` | List currently subscribed mappings. |
| `+TESTFILES` | Subscribe to an allowed mapping. |
| `-TESTFILES` | Unsubscribe; future automatic deliveries and outstanding claims are paused. |
| `%RESCAN TESTFILES 10` | Queue up to ten most recent retained files from a currently subscribed area. |
| `+TESTFILES R` | Subscribe and request the default recent twenty. |

A rescan is capped at 50 files across a request and 50 commands per request; explicit duplicate request identities are ignored. It can redistribute retained accepted received files with saved provenance and approved local files previously delivered by manual hatch. It may bypass prior Seenby for the requesting peer only, never Origin, From, ingress or Path. Pending, rejected or superseded files are excluded. Recover legacy TIC provenance by catalog ID in File Settings only from a unique retained authenticated receipt with matching stored payload identity, CRC, file and original link. Missing/ambiguous receipts or legacy Replaces cannot be reconstructed. Recovery does not redistribute unless the sysop selects the separate queue checkbox; existing downlink and loop checks still apply. In File Settings, configure a separate outbound FileFix password for an enabled authenticated BinkP node; use the outbound commands form to queue +TAG, -TAG, %LIST, %QUERY, %HELP or a bounded rescan. The request uses the existing private netmail queue, never displays the credential in the outbox, and does not confirm the remote subscription until a reply is received. No wildcard subscription, remote area creation, or remote file deletion is granted by FileFix.

#### TIC Replaces approval

A replacement may identify exactly one previously accepted received file in the same local area by its stored filename and matching original Origin. The optional wildcard Replaces setting is off by default. A safe basename pattern containing * or ? must identify exactly one already accepted received file in the same area with matching Origin. The sysop explicitly approves it; the target is rechecked at approval, and only the approved exact filename is propagated. No arbitrary deletion, broad wildcard or multi-file replacement is supported. Unmatched targets, local uploads and cross-origin requests remain conflicts. In Pending uploads, **Approve replacement** supersedes the old catalog entry and accepts the new file, or choose Reject to preserve the older file. The original bytes and historical delivery receipts remain private; already queued deliveries can finish. Only approved Replaces metadata is sent downstream. Only one matching prior received file may be superseded; its private bytes remain intact.

### Check BinkP file-echo results

The default handshake log is `/var/lib/cm-fido/handshakes.jsonl`. Each record is written when its session ends. In `received_files`, status `staged_file_echo` records transport receipt and `file_echo_status` records the processing result. A waiting status identifies the missing TIC or payload. A paired payload or `pending_review` TIC points to **Pending uploads**. A skipped offer includes a reason. A paired entry on disk can be newer than the historical status in the first object's log entry.

For example, inspect the last eight hours for peer `1:154/10`. Replace the address in the regular expression for another link. The output uses UTC, includes the session result, shows skipped offers even when classification never reached the TIC handler, and lists outbound hatch states alongside inbound file results.

```bash
sudo jq -r --arg since "$(date -u -d '8 hours ago' +%Y-%m-%dT%H:%M:%S)" '
  select(((.completed_at // .started_at // "")[0:19]) >= $since) |
  select((.remote_node // "") | test("^1:154/10(\\.0)?(@[^ ]+)?$"; "i")) |
  (
    ["SESSION", (.completed_at // .started_at), (.result // "-")],
    (.received_files[]? |
      select(((.kind // "") | startswith("file_echo_")) or .status == "skipped") |
      ["IN", .remote_filename, (.status // "-"), (.file_echo_status // "-"),
       ([.processing_error, .reason] | map(select(type == "string" and length > 0)) | first // "-")]),
    (.sent_files[]? | select(has("hatch_id")) |
      ["HATCH", (.hatch_id | tostring), .remote_filename, .kind, .status])
  ) | @tsv
' /var/lib/cm-fido/handshakes.jsonl
```

For live monitoring, pipe `sudo tail -n 0 -F /var/lib/cm-fido/handshakes.jsonl` into the same `jq` filter. Remove the filename at the end and add `--unbuffered`. A completed outbound pair is **Transport delivered** in **Recent hatches**. This records acknowledgment by the peer's mailer. Check with the upstream sysop for its import and publication result. A blank result for an idle link can simply mean the upstream has offered no files. FileFix service replies and rescan deliveries are queued for the requesting node; issuing FileFix commands to an upstream from a dedicated sysop panel is not implemented.

## Online help

Open **Help** from BBS home. Search for a command or phrase such as `GUIDE SENT`, `NET/ROM` or `@ALLCALL`. Follow related topics to move between caller instructions and service details. The menu command index describes the bundled menus. Assigned custom menus can differ. Use `HELP MENU` in the caller session to check the actual choices.

The public manual contains general guidance. WordPress administrators see the sysop article and maintenance commands. Terminal sessions check the linked caller independently. An observer, editor or coordinator designation alone does not grant sysop access. Avoid serving cached administrator pages to anonymous visitors.

## Menu upgrade after 0.6.1

On first load the plugin clears custom terminal screens and trees, resets the guide and theme, removes per-user menu and theme overrides and unsets the custom BBS home page. The page itself, news, staff assignments, account permissions and Expert and BBS flags remain intact. New customizations survive later loads. Restart terminal workers after installing the matching code.

Under **Fido Echomail Areas → Echomail network categories**, enter one zone and display name per line. Defaults are `1 = FidoNet`, `999 = HealthNet` and `0 = Local/Unassigned`. An explicit area zone takes priority over the uplink address. An area without either uses zone 0. Other zones display as Zone followed by their number until named. These labels affect browsing only. Routing, wire tags and forwarding credentials remain unchanged.

## Shared terminal navigation

Go to **Anything Goes BBS → Station Setup → Terminal screen editor → Terminal main menu, station news and staff**. Web Terminal, SSH and ANSI Telnet use [the same action list](Terminal-User-Guide.md#main-menu). Each client still negotiates its own encoding and dimensions. Existing door restrictions and binary file transfer capabilities apply.

- The shared main menu defaults on. Enabled custom trees and existing custom Node screens take precedence. To return to classic navigation, clear the shared main menu checkbox and save. Reconnect to verify the login presentation.
- Select classic, amber or green menu colors. Artwork can use `{LAST_CALL}`, `{SESSION_TIME}` and `{ACCESS_LEVEL}` in addition to existing placeholders. Use `{LAST_CALL:21}` to reserve 21 columns. Time is UTC. Last call is recorded at interactive login.
- Save one station announcement up to 4096 bytes. A terminal editor can replace it with one line using `GUIDE PUBLISH` and explicit `PUBLISH` confirmation. The announcement is separate from packet bulletins and never enters the forwarding queue.
- To customize, use **Load shared main menu** in the tree editor. This replaces the working copy after confirmation. Adjust labels, order, context, rules or help. Use **Preview caller** with the role, optional caller ID and connection. Preview runs no commands. Save after checking link targets and shortcuts. A saved copy has static staff shortcuts restricted to sysops. Custom trees can still separate transports if explicitly configured.
- **Restore built-in navigation** removes saved tree overrides. Inspect any customized Node screen before troubleshooting a missing main menu. Keep `BBS` and `B` in their traditional roles and use command names in scripts.

For scripted callers, the **BBS** flag starts an authenticated interactive session at the node prompt even with Normal help selected. An unlinked imported BPQ identity uses its BBS bit (0x10). A linked identity uses the current Packet user record. The caller can send `BBS` directly or explicitly request `MENU`. This display rule does not set Expert on the record, skip authentication, or authorize forwarding by itself.

### Staff and oversight

Staff assignments use one WordPress ID and profile per line, for example `42 observer`. An approved caller must have WordPress read access. Remove the line to revoke delegated access. The worker checks the assignment when an action is requested and before publication.

| Profile | Access |
| --- | --- |
| observer | Read AX/IP heartbeat age, spool count and pending claims via `GUIDE HEALTH`. |
| editor | Replace the current station announcement. |
| coordinator | Both observer and editor functions. |
| Sysop | Requires a linked packet profile and WordPress administrator capability. Includes workers, packet flags, forwarding queues, radio diagnostics, maintenance, and mailbox oversight. |

The sysop can enter `GUIDE USER` to inspect packet flags or `GUIDE FLAGS` to propose a change using the native EU syntax. Verify the callsign and flags before typing `APPLY`. Use `GUIDE REVIEW` or `GUIDE OUTREVIEW` for read-only inbox or sent traffic. Enter a numeric WordPress ID, `packet:ID` for an unlinked caller, or `guest:CALL` for retained guest traffic. Reviews audit the actor and record, preserve read state and disallow reply, forward and delete. Use the existing worker and recovery pages for intervention. A spool file count alone does not establish a fault.

## Custom Node and Files screens

Open **Anything Goes BBS → Station Setup → Terminal screen editor**. The screen registry now includes Node, Files, Packet BBS, Personal Mail, Bulletins, FidoNet, NetMail, EchoMail, bulletin/echo/file area selectors, Doors, Chat, New Mail, Caller Settings, Offline Mail, and Node/Packet/FidoNet Sysop screens. Login artwork remains in **Station Setup → Terminal preferences → ANSI login screen**. Original bundled 80×25 ANSI artwork is supplied for every menu and the optional Telnet login, without requiring an upload. The global checkbox disables both bundled and uploaded ANSI artwork (including login); the per-screen checkbox selects the artwork or original layout. Existing explicitly disabled settings are honored. Each card saves and resets independently. Existing Node and Files settings survive upgrades. The optional native text checkbox retains existing native menu overrides; leave it off for artwork-only changes.

The bundled screens have a station/caller header, framed live entries, and a station sidebar on standard menus; dynamic lists use the full width. To replace one, upload an 80×25 CP437 .ANS file up to 32 KiB, leaving space for the live menu rectangle, navigation row and prompt. Use the per-screen coordinates. Labels, order, permitted letter shortcuts and visibility can be changed for predefined actions; return and text-mode controls cannot be hidden. Dynamic lists (areas, Doors, New Mail) keep their authorized live entries, counts and pagination. Packet BBS/FidoNet are parent templates; a saved Personal Mail/Bulletins/NetMail/EchoMail screen overrides the parent, including an explicit disabled screen. Chat uses artwork as an entry header and then streams normally. Active games, editors, readers, radio monitors and file transfers retain their own display.

The saved-layout preview shows sample entries and classic ANSI colors; save before previewing an upload. Actual caller data and terminal colors may differ. Copy the per-screen JSON export or paste a matching screen export and save to import; all imported coordinates, allowed actions and artwork are validated. Clear an individual field to restore its default; clear uploaded artwork to restore the bundled theme and its fixed coordinates, or reset the screen independently. No WordPress or terminal account data is exported.

Use placeholders in artwork, titles and configured labels: `{BBS_NAME}`, `{CALLER_NAME}`, `{FIRST_NAME}`, `{CALLSIGN}`, `{USERNAME}`, `{NODE_CALL}`, `{NODE_ALIAS}`, `{BBS_CALL}`, `{SYSOP_NAME}`, `{QTH}`, `{FIDONET_ADDRESS}`, `{VERSION}`. Menu artwork also supports `{SCREEN_TITLE}` for the current menu location. BBS name and station details come from configured settings; BBS_CALL is the existing terminal protocol callsign, not the BBS name. The greeting prefers the recorded first name, then approved callsign, account username, or Guest. For artwork reserve cells with a width, e.g. `{BBS_NAME:30}` or `{CALLER_NAME:20}`; the value is padded/truncated and sanitized before insertion. Plain tokens have no fixed padding. The login screen has no authenticated identity until successful sign-in. Reconnect or redraw after saving.

Callers can enter DISPLAY ANSI (alias for DISPLAY CP437) to select ANSI graphics; SSH, browser and XTERM/VT220 Telnet sessions use UTF-8, while compatible ANSI-BBS Telnet sessions retain CP437. Display changes redraw the current menu in Normal help mode; DISPLAY TEXT restores the native command list and MENU OFF is respected. In the Packet Users card, Expert (menus on request) suppresses automatic menu displays; explicit MENU, HELP and requested readers/lists remain available. Either Expert or BBS on the Packet user record takes priority over saved Normal help for Web Terminal, SSH and Telnet. Bundled and uploaded artwork require compatible non-RF ANSI (Telnet, SSH or browser terminal) with graphical menu mode and at least 80×25 cells. Smaller terminals use built-in ANSI; RF, ASCII (DISPLAY TEXT is an alias for DISPLAY ASCII) and MENU OFF retain native text. When split monitoring is active the built-in layout protects the monitor pane. Test both modes and check permissions before using a new artwork set.

### Custom menu trees and caller profiles

In **Station Setup → Terminal screen editor → Custom menu trees and caller profiles**, the editor starts with the existing Node actions. Custom trees are off by default. Add named menus with stable IDs, then add entries with a label, type (native command, submenu link or door), target, optional unique letter shortcut, access and help. A command target is a single existing BBS command; select Node, Packet, FidoNet, Files or Doors as its native context (for example `BBS`, `FIDO`, `FILES`, `JS8 CONSOLE 7`); select Packet for QWK or FidoNet for NetMail commands. The context must open successfully before the action runs; no command is forwarded into an authentication prompt or draft. Specialized contexts retain their native menus and commands. A door target is its registered door ID shown on the Door Settings card (not an executable path). Drag entry handles onto another entry or the destination menu’s drop area to reorder and move actions or submenu links, or use the Up/Down and Move to end buttons. Circular links, missing targets and duplicate shortcuts are rejected.

Assign a root menu using ordered profile rules. Caller ID is blank for all or `wp:123` / `packet:123` for a specific WordPress or packet identity. Select access (any, guest, pending, approved, verified, sysop) and transport (any, Telnet, SSH, web, RF). Put more specific rules before broad rules. First match wins; unmatched callers retain existing menus. Entry visibility does not replace the native dispatcher’s permission checks. Save, reconnect, and check both graphical and text modes as each affected caller. `MENU ROOT`, `BACK`, `HELP MENU`, `MENU OFF` and `MENU` are available at the custom Node menus. Restore built-in navigation disables/removes the tree configuration; existing screen settings remain.

### Interactive ANSI artwork editor

After saving a tree, its menus appear as additional Terminal Screens cards. Open **Edit ANSI artwork** on any menu card to load its existing upload or bundled artwork into the 80×25 editor. Choose foreground/background colors, a CP437 block or line character, and Draw, Erase, Text, Line, Box or Fill. Click or drag to draw; click and type or use arrow keys to position the cursor. Undo/Redo and Clear are available. Insert fixed-width placeholders such as `{CALLER_NAME:20}` using the placeholder button. The cell editor normalizes existing artwork to a static display grid; animation and unsupported ANSI attributes are not preserved. Keep the live menu, navigation row and prompt rectangles free. Select **Apply artwork**, review the layout coordinates, then **Save screen**. Use the saved preview, existing export/import, or restore bundled artwork. The Telnet login screen remains in Terminal Settings with its existing upload option.

## JS8 port settings and verification

With JS8Call, `MON <port>`, the JS8 Console, and station activity on the web Received Map show decoded over-the-air text, including mail and pickup requests. Mailbox TX request notices identify the request type.

Add a **JS8 (JS8Call TCP)** card under **Ports & Radio → Radio ports**. The [installation guide](INSTALL.md#optional-js8call-radio-port) covers the modem API, systemd unit, first decode and transmit test. JS8Call manages the rig. Anything Goes BBS displays API connection state and the last decode independently.

| Port setting | Default and behavior |
| --- | --- |
| **Listen only** | On. Blocks all Anything Goes BBS transmissions on the port. |
| **Received activity retention (hours)** | 24. Set 1–168 hours, with up to 2,048 saved entries per port. |
| **Send Heartbeat** | Manual send from the port card when the connected port and modem permit it. |
| **Send Heartbeat Every** | 0 (off). Sets the interval in minutes. Busy or cooldown heartbeats retry for up to five minutes. |
| **ACK observation window** | 3 minutes (1–60). Begins at TX completion for direct MSG requests. Manual and scheduled heartbeats and BBS heartbeat replies wait until all ACK windows close, then retry when the radio is ready. ACKs are tentative; overlapping indistinguishable requests are not assigned. |  
| **Show local time in JS8 Console** | Off (UTC). Uses the WordPress site timezone when enabled; reopen the console to apply. |
| **JS8 cross-callsign transmissions** | [Authorize individual web and terminal users](#js8-cross-callsign-transmissions). Defaults off. |
| **JS8 relay permissions and limits** | [Configure independent outbound and incoming rules](#js8-relay-permissions-and-limits). Both default off. |
| **Automatic Response Ownership** | Conservative by default. See [setup and verification](#automatic-response-ownership) before changing AUTO. |
| **AUTO — allow BBS automatic responses** | On. Turn this off to suspend automatic BBS replies, scheduled heartbeats, automatic pickup and automatic forwarding on this port. Manual requests remain available. |
| **Respond to @ALLCALL events** | On. The callsign and mailbox inquiry switches each default on. Mailbox discovery also requires JS8 Mail and RF Pickup. |
| **Per-requester reply cooldown (minutes)** | 30. Enter 1–1440. A submitted reply starts the same cooldown for both inquiry types on this port. |
| **Heard station expiration (minutes)** | 30. Enter 1–1440. Applies to ALLCALL callsign inquiries on the same band. |
| **Auto Respond to Heartbeats** | Off. Replies to a decoded `@HB` announcement with a directed `HEARTBEAT SNR` report, subject to radio readiness and cooldown. |
| **Auto Reply to Queries** | Off. Enables supported direct query responses. The selected ownership mode also applies. |
| **Station Info** / **Station Status** | Blank. Use the corresponding JS8Call text when blank. Port overrides are sent in response to `INFO?` and `STATUS?`. Treat the values as public on-air text. |

Anything Goes BBS responds to direct `SNR?`, `INFO?`, `GRID?`, `STATUS?`, `HEARING?` and `QUERY CALL <call>?` requests. The grid comes from JS8Call. Heard-station responses use the port’s last 30 minutes of receptions. `AGN?` can repeat the last query reply Anything Goes BBS queued to that same caller within five minutes.

### JS8 broadcast inquiries

On each JS8Call or JS8Modem port, review **Automatic responses and @ALLCALL** before enabling transmission. Existing cards without the new settings inherit the defaults above. Listen Only and the existing individual heartbeat and direct query settings are preserved. JS8Net remains receive-only.

**Where unattended responses are prohibited**, turn off BBS AUTO and disable automatic replies and heartbeat controls in any independent JS8Call client. BBS AUTO controls the worker only. It cannot cancel a transmission already handed to a modem. Use Listen Only to block BBS transmissions entirely.

A complete `@ALLCALL QUERY CALL W1ABC?` from N6GRG can receive `N6GRG YES -10 (27M)` if this port heard W1ABC at −10 dB 27 minutes ago. An incomplete query, unknown band, missed station or expired observation produces no reply. An eligible `@ALLCALL QUERY MSGS` can receive `N6GRG YES MSG ID 123 +2` when three messages await pickup. Retrieval is directed. A station with no available mail remains silent.

Use `RIG STATUS` to check the BBS switches and ownership, `TXQUEUE` to inspect delayed requests and `DEBUG ON` for modem assembly details. **Worker Status** shows counters per logical port. Submitted counts requests written to the modem API. Use the modem's TX events or a receiving station to confirm RF activity.

### JS8 transmit queue and receive diagnostics

Open the JS8 Console on the port you want to inspect. The following commands require sysop access. At the Node prompt, open the Console first. Ordinary callers can continue to use `OUTBOX`, `TRACK ID` and `CANCEL ID` for their own requests.

| Console command | What it does |
| --- | --- |
| `TXQUEUE` | List pending BBS transmissions, their age, UTC expiry and wait reason. Check the port summary for a hold, PTT, cooldown, preflight or receive protection. |
| `TXQUEUE ID` | Look up a pending seven-digit request on this port. Enter the digits without `#`. |
| `TXQUEUE CANCEL ID` | Cancel a numbered request before submission, including another caller’s pending request. System replies and incoming relay work are view-only. |
| `TXQUEUE HOLD` | Pause new BBS submissions. The hold survives worker restarts. Reception, native AUTO, radio controls and expiry clocks continue. |
| `TXQUEUE RESUME` | Release only the queue hold. The worker repeats readiness checks. Expired work stays expired. |
| `RX STATUS` | Show connection, PTT, last decode, directed receive protection, eligible reply peer and active assembly count. |
| `RX BUFFERS` | Show incomplete assemblies by callsign, dial, speed code and offset, with byte count, age and idle seconds. Entries idle over 60 seconds drop from the display. No message text is shown. |

In **Ports & Radio → Radio ports → JS8 routing and delivery → Forwarding Queue**, refresh to see each port and use **Hold queue**, **Resume queue** or **Cancel**. The list combines caller requests, incoming relays, mail ACKs, pickup, automatic replies, blog traffic and due heartbeats. If worker status is unavailable, local replies and RX diagnostics are missing. A blank list in that state cannot establish that the port is idle.

Queue hold cannot recall a submission or stop a transmission in progress. `HALT` stops the modem and can discard work. `RIG RESUME` and `BLOG RESUME` release their separate holds. Check `RIG STATUS` for ownership and `HB STATUS` for future heartbeat deadlines. A queue entry or modem response alone does not confirm RF delivery.

Multiple callers can queue work. Each JS8Call port accepts up to 16 waiting interactive requests with a three-minute initial lifetime. Mailbox replies, ACKs and automatic pickup precede heartbeats. A pending `GET` can move ahead of ordinary requests on that port. After three foreground selections the worker gives due forwarding or repost work a turn when receive protection allows. Existing permissions, duplicate limits and modem checks still apply.

### JS8 routing and delivery

Open **Ports & Radio → Radio ports → JS8 routing and delivery**. Review **JS8 Relay Stations** for blocked stations on each port. **Routing Table** displays current reciprocal links on automatic ports. Use **Show Routes** on the Received Map to check eligible paths. **Forwarding Queue** lists pending caller requests and incoming work from the worker snapshot. **Delivery History** lists retained outcomes. These views omit message bodies. Sysops can pause and resume the queue or cancel pending numbered requests. Edit permissions on the individual port. Inbound records require read access to the worker’s private `relay.json`.

The private JS8 transmission log records `transaction_id` (the outbox number), `trace_id` and `route` at modem submission. A submitted request or observed ACK alone cannot establish storage or reading.

### JS8 cross-callsign transmissions

Under **Ports & Radio → Radio ports → JS8Call → JS8 cross-callsign transmissions**, enable origination on the desired transmit port. It defaults off. Once enabled, every signed-in, approved user with a verified callsign can send through the terminal and web. Leave the **User blacklist** blank to allow all eligible users.

To deny access, enter **one WordPress user ID or callsign per line** and save the port. For example, `42` blocks a placeholder account and `XX9XXX` blocks a placeholder callsign, including portable variants. Either match is sufficient. Remove the line and save to restore eligibility. The blacklist applies only to cross-callsign origination. It does not grant or revoke normal station, mailbox or radio-control rights.

Directed text, `MSG`, `MSG TO:`, station queries and `QUERY MSGS` are supported. Relay and automatic routing require their separate port switches and traffic types. Enable JS8 Mail to accept addressed replies. The worker rechecks ownership, blacklist, endpoint and station before submission. The limit defaults to five attempts per user per hour (1–100). Shared rate and duplicate limits remain active. A modem submission cannot be recalled.

### JS8 relay permissions and limits

Open **Ports & Radio → Radio ports**, expand the JS8Call card, then open **JS8 relay permissions and limits**. Save each port separately. An empty relay blacklist allows all stations for enabled roles and traffic. Normal direct traffic needs neither role.

**Saving a JS8Call card.** Save port applies valid edits even if another setting fails. A warning lists the problems and the card reopens with the saved values. Invalid numbers and lists retain their previous values or use defaults on a new port. Both blacklists can be empty. Clearing a blacklist removes its blocks. A malformed list cannot enable new access. A new port still needs a valid, unique port number and modem endpoint.

For example, selecting forwarding without assessment leaves forwarding off and saves unrelated changes such as heartbeat timing. Turning off a prerequisite also turns off features that depend on it. After correcting the prerequisite, select the desired features again and save.

| Role | Setup | Effect |
| --- | --- | --- |
| Use relays | Enable the outbound checkbox and select traffic. | A verified station operator may enter an explicit native path. Automatic use also requires SEND permission. |
| Assess incoming requests | Disable native JS8Call relaying, confirm it on the card, configure [BBS managed ownership](#automatic-response-ownership), clear Listen only, and select traffic. | By itself, records eligible requests without transmitting. |
| Forward eligible incoming requests | Enable assessment first, then check forwarding. | Save a complete request briefly and submit the remaining native path once when the same band and radio are ready. |
| Return a matching destination ACK | Enable forwarding first, then check ACK return. | Pass back a uniquely matched native ACK once. No ACK is generated merely for queueing or forwarding. |

The modem can act independently. The worker cannot verify its relay switch. Check it again after any profile change. Use `RIG STATUS` to review the configured roles. Clearing assessment also disables forwarding, ACK return and delayed inbound storage. Group relaying remains disabled.

Enter **one blocked station callsign per line** in the relay station blacklist. For example, replace `XX9XXX` with the problem station. The worker compares base callsigns in both directions, including portable variants, prior senders, intermediate relays, destinations and `MSG TO:` recipients. The list applies to manual relay paths, automatic `SEND` (including direct candidates), delayed forwarding and return ACKs. Remove a line to restore eligibility. Ordinary direct transmissions and passive monitoring are separate.

| Limit | Default |
| --- | --- |
| Intermediate stations | One. Enable multiple relays and raise the limit for two or three. |
| Per port and direction | 120 seconds apart, at most 10 in a rolling hour |
| Transaction lifetime | Five minutes for messages, two for queries and pickup. Interactive requests initially wait up to three minutes before submission. |
| Duplicate memory and return paths | 24 hours each. Identical content between the same endpoints can be rejected even on another band, port or path. |
| Observation lifetime | 60 minutes, capped by port history |
| Persistent mail | Off. Outgoing queue 24 hours, incoming storage 72 hours |
| Readiness attempts | Three, with a 15-minute interval for persistent mail |

The port traffic switches apply across recognized bands. Leave forwarding off to evaluate your rules. Keep the standard `♢` end marker. Requests addressed to the local endpoint without another hop stay local to monitoring. The BBS never treats relay history as authority to read mail.

Watch `MON 7` on port 7 for `JS8 relay RX observed only`, `forward_queued`, `return_queued`, `unmatched_or_ambiguous_ack` or a reason such as `hop_limit`, `duplicate`, `rate_limit` or `ledger_unavailable`. Check the private state directory and worker permissions before retrying a storage failure. Never clear the ledger to force a retry. See [transaction details](reference/js8.md#native-relay-transactions).

### Automatic JS8 routing

In **JS8 relay permissions and limits**, choose the functions needed on each port. All three are independent opt-ins with the following prerequisites.

| Setting | Operation |
| --- | --- |
| Automatic path selection | Enable the desired traffic types. To use intermediaries, also enable outbound relays. Shorter paths win, then fresher two-way observations. |
| Persist outgoing SEND mailbox deposits | Enable automatic selection and deposits. Eligible stations need no individual entry. |
| Hold incoming mailbox deposits | Enable BBS-managed assessment, forwarding and deposits. Leave native relaying disabled. |

Delayed forwarding waits for a reciprocal next hop on the original band. The BBS preserves the specified path and never retunes. `MON 7` shows `mail_held` for stored traffic on port 7. ACK return remains separate. Local storage for pickup does not create an outbound job.

Use `RIG STATUS` to check the switches. Compare `ROUTE XX9XXX 40M` with `TRACK ID`. Missing evidence and rate limits defer a pending request without spending a modem attempt. Busy or timed-out preflight checks consume attempts. For short-lived SEND requests the worker checks again after 15 seconds. Stored deposits use the configured retry interval. Disabled automatic selection pauses pending SEND work until expiry or re-enablement. Cancel unwanted requests before turning it back on.

### Automatic Response Ownership

In **Ports & Radio → Radio ports**, open the saved JS8Call TCP card. This setting covers BBS acknowledgments after storage, `QUERY MSGS` and `QUERY MSG <id>` replies, heartbeat `MSG ID` offers, standard station queries and microblog `POST?` replies.

| Mode | When the BBS may answer |
|---|---|
| **Conservative** (default) | Only when the modem reports AUTO off. Stock JS8Call may wait for operator input before sending API text. |
| **BBS managed — restricted native AUTO** | With AUTO on or off after explicit confirmation. Use AUTO on for unattended submissions. |
| **JS8Call managed** | Suppresses the listed BBS responses even with AUTO off. JS8Call can answer only commands it supports and permits. Its inbox and IDs are separate from BBS mail. |

**To configure unattended BBS replies**

1. Start with **Listen only**. Save the endpoint and station identity first. In JS8Call use the same base callsign as NODECALL, for example KO4YAW for KO4YAW-7.
2. Set the native auto-reply allowlist to **only the local base callsign**. An empty list is unrestricted. Turn off the native heartbeat timer and HB ACK. Keep native message relay disabled. Enable AUTO for unattended API transmissions.
3. Reopen the saved card, select **BBS managed**, check the confirmation and save. Enable only the features you want. Mail offers need both **JS8 Mail and RF Pickup** and **Auto Respond to Heartbeats**. Storage ACKs also require **ACK Stored JS8 Mail**. Query and microblog switches remain independent.
4. Use **Rig status** on the card or `RIG STATUS` in the JS8 Console. Check the station, owner, AUTO, HB, HBACK, hold and receive timer. “Sysop confirmed” records your assertion. The API cannot read the allowlist. Recheck it manually after changing profiles or modem settings. Listen only and BBS holds do not silence JS8Call itself.
5. When ready for a controlled RF check, clear **Listen only**. Use a cooperating station to deposit mail, list it and retrieve the advertised ID. Check for exactly one appropriate remote reply per request and no native duplicate. Local API acceptance and PTT alone cannot establish delivery.

The verification checkbox saves independently of the selected mode. Checking it in Conservative mode leaves Conservative behavior in place. Select **BBS managed** to use it. To clear the confirmation, choose another mode and uncheck it. The native JS8Call auto-reply allowlist is independent of both BBS blacklists.

Changing the logical port or endpoint requires saving in Conservative first, then confirming the new card. Changing the NODECALL base invalidates the previous confirmation even if you change back. Reload the worker after endpoint or identity changes. A mode-only change is read live. If the allowlist is uncertain, return to Conservative and verify the radio before resuming.

The mode does not enable any feature or change JS8Call settings. Local storage, caller-initiated traffic, outbound pickup, BBS heartbeat scheduling, plain heartbeat replies, weather and bulletins keep their existing controls. A restricted native allowlist can silence native-only commands. The BBS does not add substitutes for those commands.

### JS8 Received Map and caller queries

Open **BBS → Packet Station → JS8 Received Map**. Its default path is `/cm-fido/packet/js8map/`; the first segment follows **BBS URL Slug**. The map shows the local Packet Mail locator and remote stations with grids decoded during the last 24 hours. The station list also includes callsigns from retained receive activity without a known grid, labeled Grid Unknown; map markers and distances require a valid grid. The per-port activity retention and bounded history still apply. A pin shows **Last Heard**, **Frequency** and **Local SNR** from reception. **Remote SNR** appears with its own UTC timestamp when the remote station reports how it heard the Anything Goes BBS station in a directed heartbeat or `SNR?` reply.

Expand a callsign below the map to see raw and directed decodes, assembled fragments when available, and remote SNR reports. The page checks for fresh data about every 30 seconds and pauses updates while a query form is open. Collapse the station to close its query form as well.

Select **Send Query** beside the recipient, choose the port and query, and select **Transmit Query**. **Callsign to look up** only appears for `QUERY CALL`. It tells the recipient which station to search for in its heard list. **Verified operator** displays the logged-in caller’s approved callsign. A different callsign requires enabled cross-callsign access and must pass the user blacklist. The worker checks the caller and the modem again before sending. [Terminal syntax](Terminal-User-Guide.md#sending-js8-station-queries)

**Queued** means Anything Goes BBS accepted the request. Watch `MON <port>` for the transmit request, local modem TX/PTT events and remote decode. The JS8 worker journal also records caller queries submitted to the modem. The query feature is independent of **Auto Reply to Queries**. The map and Console use the same per-port blacklists.

Restart the JS8 worker after deploying JS8 PHP worker code or changing a modem endpoint. For PHP changes to Telnet or the browser terminal, restart the Telnet worker and reconnect. A map-only change needs a page reload.

## JS8 Personal Mail

On the JS8 Packet Ports card, enable **JS8 Mail and RF Pickup** to let the BBS
handle `MSG`, `MSG TO:`, `QUERY MSGS`, and `QUERY MSG <id>`. **ACK Stored JS8
Mail** enables a separate acknowledgment after durable storage. Both controls
default off. **Listen only** permits storage and suppresses BBS ACKs and RF
retrieval replies. The worker checks the modem callsign against the configured
station identity before accepting mail. Follow the [radio setup](INSTALL.md#upgrading-older-js8-personal-mail-installations)
so the BBS owns storage and replies on that endpoint.

Verified recipients receive messages in Packet Personal Messages. Pending and
unregistered callers can retrieve their JS8 deposits by exact RF callsign.
Guest retention defaults to seven days and the per-callsign limit defaults to
20. The card accepts 1–30 days and 1–100 messages. A changed retention setting
applies to new deposits. A full guest queue stops accepting new deposits.
The worker checks for newly verified recipients approximately every 30 seconds
while JS8 Mail is enabled. It transfers unexpired guest messages to the
verified inbox with the same IDs. An RF query after verification also performs
that transfer. Callsign-only pickup is available to anyone able to transmit as
that callsign. Treat RF content as public.

Verified users manage pickup for their own mailbox from the Personal Mail page
or with **JS8 PICKUP** at the Node prompt. Callers in the JS8 Console must enter
**EXIT** first. The sysop controls port-wide availability through **JS8 Mail and
RF Pickup** and **Listen only** on the Packet Ports card. Existing and new verified users default to JS8-origin messages
only. **All eligible Personal Messages** is opt-in. Mail bodies up to 160 bytes
in the supported uppercase character set can go out over RF. Longer or
incompatible Personal Mail gets a `LONG MESSAGE` notice with the site's
login-protected mailbox available from its home page. The notice sends the site
address over RF without embedding a private message link or login token.

### PSK Reporter and JS8 reachability

On the **Amateur radio packet mail** card in General Settings, enable **PSK
Reporter for JS8** to retrieve public JS8 spots for the configured station
callsign. It defaults off. Set the refresh interval in minutes (minimum and
default 6, maximum 1440). WordPress Cron checks whether the shared cache is due.
Use a regular WordPress Cron runner on low-traffic sites. The fetch is separate
from the radio worker. The optional feed requires PHP SimpleXML and outbound
HTTPS to `retrieve.pskreporter.info`.

The map shows the last successful fetch and if the latest attempt failed.
Retries back off and preserve the last results. Terminal WHOHEARD and route lookups use
observations from the past hour, even when the cache refresh interval is longer.
Direct observations and one-relay candidates do not authorize forwarding.

The JS8 Received Map can overlay orange PSK Reporter receiver pins from the shared cache. Missing or invalid receiver grids leave a report available in the list. Map visits and checkbox changes use cached data.

### JS8Net receive monitoring

The JS8Net receive-only backend shares passive history and group observation processing with JS8Call. Select JS8Net (WebSocket) on an existing JS8Call card or create a new card, enter the host and listener TCP port, and save. The logical port and saved JS8 service policy are retained; Listen only is enforced. Returning to JS8Call restores saved preferences (including the previous Listen only choice), but endpoint-specific BBS ownership and native relay confirmation must be renewed; inbound relay settings are shown for re-confirmation and remain inactive until then. Restart the existing JS8 worker after changing the driver or endpoint. Use a private network or SSH tunnel; JS8Net accepts radio commands without application authentication. Configure audio/CAT/PTT on the RF host.

Use PORTS, MON 8 or JS8 CONSOLE 8 (replace 8 with your logical port). Raw decoded frames show SNR, offset, mode, frame flags and fresh rig frequency when available. Locally assembled observations require first/last flags, contiguous UTC slots, bounded buffers and an unambiguous channel; missing or ambiguous fragments are not delivered as messages. History supplied in hello is not replayed. Map, Heard Groups and hearing history include passive observations; group subscriptions are unknown. RX STATUS, RX BUFFERS and RIG STATUS show read-only diagnostics for sysops. JS8Net's flattened text and flags do not establish protocol frame class or checksum-valid directed messages; microblog POST and mailbox content remain observation only, not bulletin or Personal Mail inserts. No RF transmissions, automated replies, queue submissions, tuning or group mutations are enabled through JS8Net. Those require later backend work. JS8Call remains unchanged.

**JS8 Console display preferences**

Type `CLEAR` or `RESET` by itself to clear the current screen and return to the JS8 prompt. New traffic continues on the same port. Both commands preserve display preferences, mailbox offers, queued messages and logs. Neither sends anything over RF.

| Command | Default | What changes |
|---|---|---|
| `DEBUG [ON\|OFF]` | OFF | Turn on PTT, raw TX events, individual frames, heartbeat API and retry details, and receive protection notices. Failures and transmit hold warnings remain visible either way. |
| `SHOWHB [ON\|OFF]` | ON | Turn off routine received heartbeats and plain heartbeat SNR replies. Mail offers including `MSG ID`, outgoing requests and other station traffic remain visible. |

Enter either command alone to check its value. Changes apply immediately to new output and follow your account across ports and logins. To see all activity, use `DEBUG ON` and `SHOWHB ON`. Neither setting changes `MON`, web activity, logs, mailbox processing or radio operation.

With `DEBUG OFF`, the console waits for assembled text when the JS8Call worker can match fragments. Unmatched traffic remains visible. After more than 60 seconds without another matching fragment, the console shows the available parts with `[INCOMPLETE]`. SHOWHB affects only the display.

After updating the plugin, ensure both `cm-fido-telnet.service` and `cm-fido-js8.service` have loaded the new code. The terminal worker handles preferences and the JS8 worker identifies related fragments. No schema change or port reconfiguration is required.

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

Use `TRACK ID` for the path, waiting reason, attempt count and next check. `QUEUED` includes `WAITING_ROUTE`, `ROUTE_SELECTED` and `WAITING_RADIO`. You can cancel until `SUBMITTING`. The BBS never retries a modem write automatically.

#### Reading transmission feedback

Your numbered requests in the current Console show progress even with `DEBUG OFF`. Live lines use the Console clock. `TRACK ID` retains UTC history on the same port after you reconnect. Use `DEBUG ON` for individual PTT changes and raw frame events.

| What you see | What it tells you |
|---|---|
| `SUBMITTED` | The BBS wrote the request to the JS8Call API. |
| `TRANSMITTING` | The worker observed a possible matching `TX.START`. |
| `TX COMPLETED (2m 12s)` | The worker observed `TX.END`. The example duration runs from start to end, including pauses between frames. For an individual MSG, the Console allows at least 60 seconds after completion for an ACK. |
| `ACK RECEIVED` | `POSSIBLE_ACK` is a tentative direct match. `RELAY_ACK` covers the first hop only. `DESTINATION_ACK` follows the recorded reverse path. |
| `DELIVERY UNCONFIRMED` | The tracking window expired without a matching acknowledgment or submission was interrupted. Check the preceding events before resending. |

JS8Call supplies no request ID on these transmit events or RF ACKs. A completed local transmission can remain unconfirmed. Neither modem activity nor a path match establishes mailbox storage or reading.

For group traffic, enter `@MYGROUP HELLO EVERYONE`, `@MYGROUP SNR?`, or `@MYGROUP MSG MESSAGE` directly in the JS8 Console. Existing verified, station-matching transmit permissions and modem preflight still apply; no sysop role is required. The destination is sent once through TX.SEND_MESSAGE (not expanded into individual callsigns). JS8 compound group names allow up to eight alphanumeric characters after @, excluding supported slash separators (for example `@GROUP/1`; compound slash slots follow the third or sixth non-slash character, including @); `@ALLCALL HELLO` is also supported. `@HB` and group heartbeat or relay commands are reserved/not supported. An addressed group station may reply to queries or save a group MSG in its own inbox and send an ACK depending on its implementation/configuration; multiple stations may respond. Stock JS8Call does not process SNR?/MSG addressed to @ALLCALL as it does a subscribed group. Group replies appear in live activity; use individual callsigns with MAILBOX/GET for correlated retrieval. Local group mailbox delivery requires separate permission and subscription.

### JS8 group mail

In **Packet Station → Personal Mail → JS8 group mail**, choose **Subscribe** or **Unsubscribe**. In the JS8 Console, `GROUPMAIL` lists eligible groups. Use `GROUPMAIL @CLUB ON` or `GROUPMAIL @CLUB OFF`. At the Node use `JS8 GROUPMAIL @CLUB ON`. Replace `@CLUB` with an approved group. This preference follows your verified account and callsign across eligible ports. It does not change the modem or send a transmission.

A complete `@CLUB MSG MEETING AT NOON` from an allowed sender creates an unread Personal Mail copy for each eligible subscriber except the sender. The subject identifies the group. No guest delivery, Packet forwarding, BBS ACK, heartbeat offer or RF retrieval occurs for these copies, even with pickup set to All. The modem has separate native controls. Group chat, `MSG TO:`, missing frames and relay history are excluded. The BBS suppresses repeated copies of the same normalized body from the same sender to the same group and account across ports for 24 hours. RF callsigns are claims and can be impersonated.

**Sysop setup.** Open **Ports & Radio → Radio ports → JS8Call**, enable **JS8 Mail and RF Pickup** and **JS8 group mail**, then save a rule for each group. Example with placeholders for the group, remote sender and local account on a KO4YAW installation:

```text
@CLUB XX9XXX 42:KO4YAW
```

Replace `42` with the WordPress ID that owns the approved callsign. Separate additional senders or additional ID/callsign pairs with commas, without spaces. Up to 50 recipients are allowed per group. Blank rules deny delivery. Reserved service and broadcast groups are rejected. The worker checks caller ownership and individual opt-in on delivery. Removing an account from a rule prevents new delivery on that port.

Use `GROUPS ADD @CLUB` separately. JS8Call uses its native modem subscriptions; JS8Modem uses the BBS-owned list for that port. The worker requires a matching station identity, a fresh subscription list and a complete directed MSG of up to 160 characters with a timestamp within five minutes. Listen only permits reception. Check `RIG STATUS` and `GROUPS`. Hearing a group alone grants no access.

### Passive group discovery

On JS8Call TCP ports, completed directed API events addressed to a valid group (except routine `@HB` and `@ALLCALL`) are recorded even when the sender has no grid. The Console/MON announces `New group discovered: @MYGROUP` once per retained group on a port. Normal traffic and history stay unchanged. `HEARDGROUPS [BAND]` lists observations across enabled JS8Call and JS8Net receive ports; `HEARDGROUP @MYGROUP [BAND]` lists observed senders and their most recent traffic. Both are read-only for standard users; bands default to all, including unknown. The JS8 Map **Heard Groups** table shares the existing band and time filters and refresh, with first/last heard, latest reported frequency, unique senders and local subscription status per group, band and port. A sender is not necessarily subscribed. Subscription appears unknown when no fresh correlated modem list is available. History follows the port's existing activity retention (default 24 hours, 1–168 hours) and bounded 1,024 sender/group/band records per port; first heard reflects retained records, not a permanent directory. Endpoint changes invalidate old group snapshots. Discovery never transmits RF or joins groups, and works in Listen only; JS8Net includes locally assembled observations only; subscription state is unknown.

In the JS8 port card under **Sysop radio controls → Heard groups on this port**, click **Subscribe** to add a group without replacing existing subscriptions. Sysops can also use `GROUPS ADD @MYGROUP` in the Console. On JS8Call, the worker reads the native list using idle preflight and verifies the modem response. On JS8Modem, the BBS saves a separate list per port. The card shows saved and heard groups in one table, with **Subscribed** and **Unsubscribe** or **Not subscribed** and **Subscribe** in each eligible row. A saved group outside retained heard history remains in the table with **Not in retained history**. These labels describe the saved BBS list; the worker must load the setting before it takes effect. Sysops can also use `GROUPS REMOVE @MYGROUP`. `GROUPS` lists, `GROUPS @GROUP ...` replaces, and `GROUPS CLEAR` clears the selected driver's list. The limit is 16 groups. JS8Modem lists survive restarts and conversions among JS8 drivers; they do not change the native JS8Call list. Discovery alone never subscribes or transmits. Personal Mail opt-in and group-mail rules are separate.

Sysops can enter `HB` inside the JS8 Console or `JS8 HB 7` at the Node to request a one-shot heartbeat outside the recurring interval. The JS8 Received Map also offers **Send Heartbeat** when a transmit-enabled JS8Call port is connected. These controls use the Ports card’s manual heartbeat checks. Queue confirmation does not establish RF transmission.

### JS8 web messaging and transmission status

**Received Map → Show Routes** opens a read-only preview for the selected station. It lists eligible automatic paths by port and traffic type, the oldest link, estimated transmissions and your latest retained destination ACK or addressed reply when available. Each leg counts once, excluding frames, retries and responses. Green lines indicate direct paths, blue preferred relays and dashed orange alternates. Lines require the local position and visible stations with grids on the same band. Missing coordinates do not prevent routing.

Under **Send Query** or **Send Message**, choose a port. **Send Direct** uses that station without a relay. **Send via Relay** requires one unblocked callsign in **Preferred relay**. **Automatic Route** lets the worker choose again at send time. A preview never queues traffic or changes frequency. Port, peer, band and account permissions still apply.

**Packet Station → Personal Mail → Compose** defaults to **Normal delivery**. Keep that selection for local **Store for JS8 Pickup** or `@JS8`. For public RF delivery, clear pickup and Home BBS. Enter the recipient in **To callsign**. Direct, automatic and relay modes send `MSG`. **Deposit at Remote JS8 Mailbox** sends `MSG TO:` directly to the separate mailbox station for that recipient. Only the single-line body goes on air, up to 160 characters including caller identification. RF delivery requires an approved profile with Permit Email. A failed RF request never switches to Packet or SMTP.

Open **JS8 Outbox** on the map or in Personal Mail and refresh to check progress. You can cancel pending requests before submission. Use the same account and port for `TRACK ID` or `CANCEL ID` in the Console. The outbox shows the selected path, status and any linked Personal Mail reply. Automatic requests may be waiting for a route. Check this outbox for automatic sends even if **Latest Transmission** still shows an earlier direct request.

After a caller’s individual JS8 `MSG` transmission completes, its body is saved in that account’s Personal Mail sent and queued list as **Sent via JS8 (delivery unconfirmed)**. This is a completed record and is not queued for Packet forwarding or another delivery mode. A modem completion or possible ACK does not confirm remote delivery. Queries and transmissions that do not complete do not create a sent copy. Direct sent copies use the same message and recipient rules as the JS8 Console; the remote mailbox decides whether it accepts a deposit. This change does not recreate copies for earlier transmissions. The temporary JS8 Outbox remains available for tracking.

Authorized callers can open a station card and choose **Send Message** for directed text, `MSG`, or `MSG TO:`. The selected station is the RF destination. For `MSG TO:`, enter the callsign that should receive the stored message. The map’s **Latest Transmission** section shows the most recent web or console request for the signed-in WordPress account and refreshes automatically. It distinguishes BBS queueing, submission to JS8Call, observed TX start/end, and a directed ACK from the destination after a storage send. JS8Call does not tag these TX events or ACKs with a request ID, and TX end can also mean the transmission was halted. A matching ACK is evidence from the destination, while mailbox storage must be checked at that station.

### Directed JS8 weather replies

On a saved JS8Call port card, use **Save Weather File** to enter the shared APRS **Weather text file (WXFileName)** path. APRS can remain disabled and coordinates are optional for JS8. Enable **Reply to directed WX? requests** and optionally set the report location, for example `AURORA CO`. From a remote JS8Call station, send `CALLSIGN WX?`, replacing CALLSIGN with the BBS station callsign. The worker replies directly to the sender. Listen only and radio readiness checks apply. The worker skips missing, malformed, and stale observations. It uses the file’s UTC observation header when present and the file modification time when the header is absent. Zero hourly rain, rain since midnight, and solar values display as zeros. Absent fields display as `N/A`.

### Worker status and selected restarts

**Dashboard → Worker status → Services** shows the start time and current systemd state of the workers managed by the update watcher, the installed build, the build recorded by the current worker invocation, and the last watcher run. A process started before startup reporting was installed or from an unpackaged checkout may show Unknown. Release and development ZIPs carry a package identifier to distinguish builds even when they share a version number.

After installing the updated plugin, install the host-side controls once from the current source checkout:

```bash
sudo bash scripts/fido-worker-setup.sh --watcher-only
```

Use `--web-group GROUP` if the WordPress PHP writer uses a group other than `www-data`. This setup updates and starts the two watcher path units without restarting the radio workers. On Worker Status, select the running workers and choose **Restart Selected Workers**. Refresh the report to confirm the new start times and build match. The host watcher accepts only its fixed list of units, restarts only workers that are running, and uses no sudo privilege for the WordPress process. Check `journalctl -u cm-fido-worker-manual.service` if a restart batch fails.

### Retrieve stored JS8 messages

In the JS8 Console, enter `MAILBOX CALLSIGN` to send `CALLSIGN QUERY MSGS`. When the remote station offers an ID, enter `GET ID` to send `CALLSIGN QUERY MSG ID`. Enter `MAILBOX` by itself to redisplay the current offer. If the station returns a next ID, use `GET` again with that ID. The stock commands `CALLSIGN QUERY MSGS` and `CALLSIGN QUERY MSG ID` also work directly. A directed response matching the request is displayed in the console and saved under the verified operator’s Personal Mail as read. Stock JS8 provides no request ID on the air, so the worker matches the reply by station, local callsign, and the transmit window.

### Automatic pickup of advertised JS8 mail

On a JS8Call port, enable **Automatically pick up advertised JS8 mail** to retrieve messages advertised to the BBS station callsign for its verified Personal Mail account. It defaults off and the worker rereads the checkbox as it runs. A directed heartbeat ACK/SNR or mailbox offer with an ID can trigger `QUERY MSG <id>`. An offer without an ID triggers `QUERY MSGS` first. If a successful retrieval advertises a next ID, the worker can request it in turn. It uses the existing radio readiness checks, honors Listen only, and saves automatic pickups unread. Manual `GET` still marks the saved message read. Requests are suppressed for ten minutes after submission and for a day after successful storage of that ID. An in-flight reply can still be saved after pickup is turned off.

### Local JS8 replies for sysops

Open `JS8 CONSOLE 7` for port 7 and enter `KO4YAW BULLS?`, substituting your configured base callsign. The private preview works on listen-only ports and uses the same shared areas and reply text as `BULL?`. It does not exercise RF permissions, modem transmission or automatic reply timing. Station queries can be previewed with automatic transmission disabled. Weather, mail and microblog access still depend on their settings. The worker polls JS8Call for station fields every 30 seconds. After upgrading, restart the JS8 and terminal workers to use the new snapshot.

### JS8 Packet Bulletin queries

Under **Anything Goes BBS → Content & Services → Bulletins & microblog**, select the existing Packet Bulletin areas to expose over RF. All areas default off. The worker answers only directed, complete requests on a transmit-enabled JS8Call port. From a remote station or the JS8 Console, use `CALLSIGN BULL AREAS?` to discover the area tags available over JS8, `CALLSIGN BULL?` for the latest across enabled areas, `CALLSIGN BULL AREA?` for one area, `CALLSIGN BULL ID?` to read an article, or `CALLSIGN BULL [AREA] BEFORE ID?` to list older entries. Replace CALLSIGN with the BBS callsign and omit the brackets. Lists return up to three entries newest first. Use the last listed ID as the cursor when MORE appears on a bulletin list. The area-tag list uses MORE to indicate truncation. Every reply, including the receiving callsign, fits within 160 characters. Long articles return a preview from the first two nonblank body lines and a short `/b/ID` link. IDs are global bulletin IDs, separate from Personal Mail IDs and Packet area message numbers. The short link works for existing bulletins in enabled Packet Bulletin areas and preserves the normal WordPress sign-in requirement. RF access and web access are checked separately.

Packet Report shows a **JS8 requests** count by bulletin area for the report day. It counts directed requests for eligible bulletin IDs. Area and article listings do not increment this column. **JS8 weather requests** shows directed `WX?` requests for the report date and the total recorded to date. Counts start when this build is installed and count requests received even if radio readiness or stale weather prevents a reply. Outgoing JS8 requests and reply text appear in the JS8 Console at modem submission. TX start/end are separate observations.

The **Path Watchers** table on Worker Status shows `cm-fido-worker-update.path` and `cm-fido-worker-manual.path`. **Active / waiting** means that path unit is armed. Its companion oneshot service can remain inactive after a successful batch.

### JS8 multiband observations and filters

On the JS8 Received Map, **Heard within** selects 30 minutes or 1, 2, 6, 12 or 24 hours (default 24). It works with the band filters on local pins, station cards, activity, **Who heard us?** and orange PSK Reporter pins. Select **Heard Groups** to collapse or expand the table. The browser remembers both choices across refreshes and visits.

The map accumulates up to 24 hours of available PSK observations from scheduled fetches, capped at 4,096 records. Longer windows fill as reports arrive. Changing the filter makes no external request. Terminal WHOHEARD and route evidence still use one hour.

The Received Map retains the latest grid-bearing observation per callsign, port and band for 24 hours (subject to the existing bounded snapshot). Historical records with frequency are classified automatically; records without frequency are unknown, never assigned the current radio band. Local RF marker colors identify the latest visible band's observation at a shared grid; the popup contains all selected band/port observations at that grid. Orange Who Heard Us pins remain source-distinct, and purple identifies the local BBS. Band checkboxes, Select all, Clear all, and Current radio bands only filter local pins, cards, activity, the Who Heard Us report list and the optional orange PSK Reporter layer together. Current radio bands only uses the union of connected ports with fresh dial-frequency responses; if no known band is available, it shows no remote markers. Preferences persist in the browser. The local BBS pin remains visible.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

At the Node use `JS8 WHOHEARD` for all bands or `JS8 WHOHEARD 20M` for both local HEARING and cached PSK Reporter observations on 20m. In the console use `WHOHEARD` or `WHOHEARD 40M`. Also use `JS8 HEARD XX9XXX 20M` and `JS8 ROUTE XX9XXX 40M` (omit JS8 in the console). Bare HEARD retains the latest-report behavior. Bare ROUTE considers all bands, keeping relay evidence on the same channel. A web route lookup accepts the same callsign and optional band. These lookups are read-only, do not retune or transmit, and do not trigger PSK Reporter retrieval. PSK Reporter remains opt-in with a six-minute minimum fetch interval.

The JS8 worker polls the stock JS8Call read-only RIG.GET_FREQ API every 15 seconds, even on Listen only ports, and accepts the matching RIG.FREQ response. A stale or disconnected port is unavailable. Map refreshes update the filter about every 30 seconds. A map query or message on a different or unknown selected radio band displays a warning and asks for confirmation in the browser. It does not retune the radio or guarantee the destination is still reachable. Verify the selected port and dial frequency before sending.

### JS8 worker recovery checks

Use `TXQUEUE` for the current wait reason and `TRACK ID` for submission history. The worker can recover unexpired interactive messages through preflight. A request that reached `SUBMITTING` may already have gone to the radio. Check the modem log before resending.

Check `status.json` for the worker heartbeat and `settings_valid`. A quiet monitor file can remain unchanged for hours. An invalid settings snapshot suspends ports until WordPress settings recover. Use `TXQUEUE HOLD` to pause work without clearing the pending relay queue. See [JS8 worker connections and recovery](reference/js8.md#worker-connections-and-recovery) for connection dependencies and cancellation behavior.

### Optional radio activity archive

Optional private [Radio Activity Log](reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

### Schema recovery and JS8 heartbeat monitoring

Schema installers verify required tables, columns and indexes before certifying the installation version. Existing installations receive a one-time verification; incomplete groups are retried during their normal installer scope (some require a sysop administration request). No table is dropped. The JS8 Console with `DEBUG ON` and MON show the heartbeat request, correlated API response and possible subsequent modem TX events separately; these observations are not proof of RF content or delivery.

The worker retains one pending manual or scheduled heartbeat when JS8Call is busy, in the 30-second transmit cooldown, disconnected, or a readiness check times out. It retries at five-second intervals (or after the cooldown), with a five-minute limit. A manual and scheduled request can coalesce. The next scheduled interval begins at the scheduled API submission attempt rather than the original due time; expired or cancelled scheduled requests start a new interval. An off-cycle manual send preserves the existing schedule unless it satisfies an already-due request. No catch-up burst or automatic repeat of an attempted API write occurs. Listen only, disabled/changed ports, invalid identity/grid and JS8Call native HB/HBACK or TX-disabled settings still prevent submission.

The JS8 Console defaults to UTC. Enable **Show local time in JS8 Console** on the JS8 port card to use the WordPress site timezone, including daylight saving time. Reopen the console to apply the preference. MON and stored activity timestamps remain unchanged.


### Sysop radio controls

The JS8 Console and each existing JS8Call port card expose the same sysop-only live radio controls. In the console enter:

- `RIG STATUS` (response ownership, allowlist confirmation, station, native AUTO/HB controls, mail and query settings, frequency, PTT, TX queue, modem configuration and speed), `VERSION`, and `HB STATUS` (BBS scheduler due time, pending retry and transmission hold).
- `FREQ [Hz]`, `BAND [40m]`, `OFFSET [Hz]` (500–2500), and `SPEED [NORMAL|FAST|JS8 40|SLOW|JS8 60]`. Without arguments these show current values. BAND uses the editable per-port band=Hz presets; verify the selected frequencies for your station. Frequency and JS8Call speed writes are checked by a fresh correlated modem readback. On JS8Modem, SPEED changes the BBS transmit speed only; all supported receive modes remain enabled. See the JS8Modem section.
- `FREE` (recently unoccupied audio segments), `FILTER [ON|OFF|center width]` (software filter), and `GROUPS [ADD @GROUP|@GROUP ...|CLEAR]` (replace subscribed groups or inspect with no argument). JS8Modem additionally supports `GROUPS REMOVE @GROUP` and keeps the list in the BBS per port.
- `HALT` stops TX and holds BBS-originated transmissions; `TUNE ON` starts tuning only with idle, transmit-enabled modem and native automatic controls off; `TUNE OFF` stops tuning. The per-port TUNE timeout defaults to 20 seconds and accepts 5–30 seconds. The worker attempts the stop at timeout, on graceful shutdown, and after reconnection/restart if unconfirmed. A network or modem failure can prevent immediate RF stop; the modem's own tune safety limit and physical radio controls remain essential.
- `RIG RESUME` releases the persistent BBS transmit hold once the modem is idle; it does not turn on native TX if it was disabled. HALT and TUNE leave BBS TX held until explicitly resumed. Frequency/speed changes with an uncertain readback also hold TX. Listen only still prevents TUNE ON and automatic BBS TX.

Use the separate live control form on the port card (first save any configuration or preset changes). Refresh after the command to see the correlated result; a queued command does not mean the modem executed it. Console results are restricted to the requesting sysop, and automatic stop results to sysops. The BBS remains responsible for native heartbeat requests and automatic replies; no control changes JS8Call's native HB timer or HBACK.

The Received Map shows the fresh current dial frequency in MHz next to each port's current band above the map. A stale or disconnected port is not shown as live.

The control mailbox uses the existing private JS8 state directory (default /var/lib/cm-fido-js8), not a direct database query. For distinct trusted WordPress and worker service accounts, configure a shared private setgid directory (mode 2770) and group-writable radio-control mailbox files (0660). Do not expose this directory over HTTP. The standard same-account installation needs no permission change.

### Directed receive protection

On JS8Call TCP port cards, **Enable directed receive protection** defaults ON (including existing ports with no saved value); **Directed receive protection (slots)** defaults to 6, selectable 1–12. Directed heartbeat replies (`HEARTBEAT SNR`), including mail offers, neither start nor extend the timer. They leave existing protection intact. Other directed headers addressed to the local callsign start a receive window even in early RX.ACTIVITY frames. Unambiguous subsequent frames extend it. Durations use the decoded submode: Normal 15s, Fast 10s, JS8 40 6s, Slow 30s, JS8 60 4s per slot (unknown speed uses 30s). Caller queries and MSG/QUERY requests also reserve a window at submission and extend it during observed TX through TX.END. For Normal, six slots means 90 seconds.

The worker defers scheduled/manual heartbeats, unrelated automatic replies, caller transmissions and automatic pickup; short-lived automatic replies may expire rather than transmit stale data. A complete request from the sole protected peer may receive its normal directed query/mail response or stored-mail ACK if ready. Multiple protected peers or incomplete activity prevent that exception. An accepted caller transmission held by protection may remain queued up to ten additional minutes, with authorization, endpoint and readiness rechecked before submission. The heartbeat retry deadline remains five minutes. HALT and TUNE OFF remain available; TUNE ON is blocked during protection. RIG STATUS shows protection and remaining time; use MON or `DEBUG ON` to see the start, changes, deferred requests and end. This is a BBS-side guard, not channel-busy detection or a guarantee of receiving every frame; it cannot undo a modem submission or prevent native/manual JS8Call TX. Keep native HB scheduling and HB ACK off. Follow the selected ownership mode for AUTO. JS8Net observes receive protection only; all transmit actions remain unavailable.

### JS8 microblog publishing and reception

Under **Anything Goes BBS → Content & Services → Bulletins & microblog → Microblog Posts**, enable microblog storage and local publishing and save. The BBS creates the ordinary Packet Bulletin area `MICROBLOG` (display name Microblog Posts) if it does not already exist. Existing rows, numbering, display name and radio-read settings are preserved; a disabled area is not silently re-enabled. On each desired JS8Call TCP **Ports & Radio → Radio ports** card, check **Receive microblog posts into MICROBLOG** and set the group (default `@BLOG`). Both switches default off; both must be enabled. No subscription is added automatically. Listen only works; settings are reread by the worker.

The PHP adapter accepts complete ham-microblog `POST TIMECODE TEXT` and `POST AUTHOR TIMECODE TEXT` envelopes addressed to the configured group or local station callsign. The reference decimal timestamp mapping is 1–9→A–I, 0→J; the ten-character timestamp must be numeric after decoding, with no more than five minutes of future skew. Incomplete frames, `POST?`, ordinary group chat, self-transmissions, unrelated destinations and invalid or ambiguous post formats are not stored. The receiver permits printable ASCII text up to 1,024 bytes and rejects missing-frame markers. Original author plus original UTC timestamp form a stable unique bulletin BID; repeated or relayed copies on any port or band do not allocate another bulletin number. Conflicting bodies for the same identity are rejected and logged, never overwrite the original. The original post date, receiving time, transmitting callsign, destination, port, band and available frequency are preserved in the ordinary bulletin record and message headers. RF author claims are not authenticated.

Read received posts in the existing web or terminal Packet Bulletin area `MICROBLOG`, with normal sign-in/unread rules. BULL and NNTP access remain separate settings. The console/MON reports stored posts, conflicts and failures. No new tables or Packet forwarding entries are created.

**Local posting:** Approved verified WordPress-linked bulletin senders can use the separate *Publish a microblog post* form on the bulletin compose screen or `BLOG POST MESSAGE` in Packet BBS or JS8 Console. Posts contain 1–120 printable ASCII characters, are converted to uppercase, and cannot contain the missing-frame marker `..`. The BBS stores the original timestamp and author; locally verified provenance is distinct from received RF claims. A failed announcement does not roll back the local post. Ordinary bulletin composition remains unchanged.

**Console commands:** `BLOG` (latest 30), `BLOG NEW` (latest unread), `BLOG BY CALLSIGN`, `BLOG READ ID` (area message number, marks read), `BLOG POST MESSAGE`, `BLOG QUERY` (configured group), `BLOG QUERY CALLSIGN` (direct), `BLOG QUERY TARGET AUTHOR` (named author), `BLOG HELP`. Local reading does not require RF permission. Query transmission uses existing verified station identity and port permissions; it is not scheduled automatically.

**Sysop:** On each JS8Call port, separately opt in to local announcements, directed POST? replies, group POST? replies, and sharing received named-author posts. All four default off. Automatic RF activity also requires master storage, port reception, modem identity and transmit readiness; replies require Conservative with AUTO off or confirmed BBS-managed ownership. Local station posts announce as `@BLOG POST TIMECODE TEXT` (configured group). A bare POST? requests the station's latest locally authored post; a named POST? asks for that author's latest stored post (other-author sharing requires opt-in; RF author claims are unverified). Replies are addressed to the requester, retain the original author's timestamp, and add the author's callsign when different from the transmitter. Group replies wait a random 1–3 slots; at most one reply is queued per 120 seconds per port. No reply for missing or over-length posts. All submissions follow existing modem preflight and directed receive protection.

`BLOG STATUS`, `BLOG QUEUE`, `BLOG ANNOUNCE ID`, `BLOG HOLD`, `BLOG RESUME` are sysop-only console commands for the selected port. Hold blocks automatic replies and queued announcements before modem submission; it does not recall submitted RF traffic or block ordinary operator commands. ANNOUNCE retries a locally authored station post using normal TX permissions, not a third-party rebroadcast. A post is saved locally even when no unique eligible port/queue is available. Third-party reposts require the separate policy below.

### Microblog redistribution

**Ports & Radio → Radio ports → JS8Call → Microblog redistribution** defaults to **Off**. Enable MICROBLOG storage and port reception first. Configure an explicit list of original author callsigns. Choose **Sysop BLOG REPOST only** for manual review or **Automatic new posts and sysop BLOG REPOST** for unattended operation. RF identities remain unverified. An empty allowlist cannot enable redistribution.

A verified station sysop can inspect `BLOG READ ID` and issue `BLOG REPOST ID` on the receiving port. `BLOG ANNOUNCE ID` remains for local station posts. Use `BLOG STATUS` for limits, `BLOG QUEUE` for pending manual requests and `MON` for worker activity. `BLOG HOLD` stops new repost submissions until `BLOG RESUME`. A submission already at the modem cannot be recalled.

| Per-port limit | Default | Range |
|---|---:|---:|
| Maximum original post age in hours | 24 | 1–168 |
| Minimum minutes between attempts | 30 | 1–1,440 |
| Attempts in the previous hour | 2 | 1–20 |
| Attempts in the previous 24 hours | 6 | 1–100 |

Only original RF posts received directly from an allowed author on the configured group and port qualify. The BBS keeps the original author and timecode in `POST AUTHOR TIMECODE TEXT`. It excludes local posts, directed replies, already relayed posts and bodies over 120 characters. Entering a third-party POST envelope directly in a group send is blocked. Named-author `POST?` replies retain their separate controls.

Automatic mode considers newly stored posts only. One candidate per port waits at least 60 seconds for an idle radio and expires after five minutes. There is no backlog replay. Manual and automatic reposts share the same limits, worker preflight, radio holds and receive protection. A site-wide reservation permits one attempt per original author and timestamp across ports during the seven-day eligibility horizon. An uncertain socket write consumes the attempt.

### Persistent JS8 message processing log

JS8Call TCP workers independently journal local directed MSG/MSG TO:, mailbox query/offer/ACK activity, complete locally assembled MSG text, parsing/delivery result (including guest or verified recipient, BID, mailbox ID when known, duplicate/failure and ACK pending), caller queue outcomes, outbound modem submissions and possible TX/ACK observations. This is not the optional Radio Activity Log and does not depend on its switches. Only completed incoming envelopes or locally assembled messages include content; incomplete messages get metadata. Overheard traffic between other stations is not copied into this diagnostic log. A locally assembled monitor entry is not proof of mailbox delivery. API TX events lack unique RF attribution; possible starts, ends and remote ACKs do not establish remote storage.

Sysop shell access only: default private path `/var/lib/cm-fido-js8/message-log/port-7-js8-YYYY-MM-DD.jsonl`, owner/group permissions 0640 in private directory. Files contain checksum envelopes (`record` is a JSON string). Trace IDs correlate incoming processing or the outbound queue, and mailbox IDs correlate stored mail/ACK where available. No credentials or public export. Complete message content is retained independently of archive content settings; protect backups and shared service-group access. Retention defaults to 30 UTC days, with `CM_FIDO_JS8_MESSAGE_LOG_DAYS` (1–365) and `CM_FIDO_JS8_MESSAGE_LOG_DIR` optional wp-config.php overrides. Only recognized expired diagnostic files are removed. Logging failures do not block mail or TX; check the worker journal for a write failure. The log is not retroactive.

For six hours on Port 7 (UTC):
```bash
jq -r '.record | fromjson | select(.time >= (now - 21600)) | "\(.time|todateiso8601) \(.direction) \(.kind) \(.trace_id // "-") \(.text // "") \(.reason // "") mail=\(.mail_id // "-")"' /var/lib/cm-fido-js8/message-log/port-7-js8-*.jsonl
```

For the optional radio activity archive, decode its envelope first as well: `jq -r '.record | fromjson | select((.text // "") | test("\\b(MSG|MSGS|ACK)\\b"; "i"))' /var/lib/cm-fido-js8/radio-archive/port-7-js8-*.jsonl`.


**Heartbeat mail offers:** A BBS-owned HB response on a transmit-enabled, mail-enabled JS8Call TCP port with matching station identity and permission under Automatic Response Ownership includes `MSG ID n` when the calling station has eligible unread mail (for example, `XX9XXX HEARTBEAT SNR -13 MSG ID 142`). The same eligibility and pickup preferences as QUERY MSGS apply: JS8-origin only by default, ALL or OFF for verified callers, eligible unexpired guest mail otherwise. Only the oldest ID is advertised, no separate transmission, and no read/claim on the offer. With no eligible mail, the reply is unchanged. The independent message log records the offered mailbox ID, destination, API submission result and possible TX stages under origin `heartbeat-mail-offer`. Retrieve with `QUERY MSG n`; API observations are not RF confirmation.

### Shared Internet mail and attachments

Under **Anything Goes BBS → Mail & Forwarding → Internet email**, the existing dedicated
recipient mode is unchanged. To share an upstream mailbox, enable **Shared
inbound mailbox**, select the authoritative provider envelope header and enter
one address/callsign mapping per line. For example `chris@example.org KO4YAW`
and `other@example.org XX9XXX` (XX9XXX is a placeholder). The provider must
remove sender-supplied copies of the chosen header and provide exactly one
envelope address per delivered message. Unmatched, ambiguous and unapproved
recipients stay at the provider and are reconsidered after an hour. No shared
fallback is used. Monitor counts in the ISP service journal; it does not log
mail addresses or attachment contents.

Authorized callers can upload Internet attachments through Personal Mail with
`SMTP:recipient@example.org`, normal delivery and a blank Home BBS. Received
files appear in the owner's message, or as MIME parts through POP3S. The browser
requires owner authorization and a download nonce; files are never published.
The cap is three files totaling 1 MiB, with 2 MiB wire and 64 KiB body limits.
The first configured alias for each authorized sender becomes Reply-To when
shared POP collection is enabled; the provider From address stays unchanged.
Test with a controlled provider account before enabling deletion. See the
[installation guide](INSTALL.md#upstream-isp-email-gateway) for exact settings,
upgrade behavior and unsupported formats.

Expanded archive browsing supports ZIP, TAR, TAR.GZ/TGZ, TAR.BZ2/TBZ2, TAR.XZ/TXZ, 7z, RAR, ARJ, LHA/LZH and extended TAR. Install optional `libarchive-tools` as described in INSTALL.md; unavailable decoders or malformed archives fail closed.

JS8Call, JS8Net and JS8Modem source observations appear in `MHEARD port`, `MHU port`, and the dated **Display MHeard** page for that logical port. The JS8 worker records callsign, UTC time and backend in its private state directory; the shared log-retention policy applies. Callsigns are observations, not authenticated identities. `MHEARD port CLEAR` clears the terminal view without deleting history.

### JS8Modem authenticated RF backend

With `DEBUG OFF`, the JS8Modem Console shows complete unverified observations once, identifiable incomplete observations, and heartbeat or CQ frames. Available estimated RF frequency (`freq~`) and decoded audio offset remain visible in Hz; when RF frequency is unavailable, a recent dial value (`dial~`) is shown if available. `DEBUG ON` shows individual frames and modem reasons in `RX OBS`, including `missing_slot` or `integrity_not_available`. `MON` retains the full observations regardless of Console settings. The dial is from a correlated poll at most 45 seconds old; estimated RF is dial plus offset, so both are approximate rather than frame-time measurements. Missing values are omitted. Observations do not establish message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. While the modem is disconnected or still authenticating and discovering capabilities, the hold reports that recovery capability is being checked. Once the modem is ready, the status and monitor report whether TX.GET_STATUS is unsupported, or automatic recovery is waiting for eligible stable-idle and rig-PTT-off checks; the start of valid stable checks is reported when available. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. The activity log labels checksum-less responses reported as structurally complete `complete, unverified`; incomplete or inconsistent observations remain `incomplete or unverified`. That display label alone does not authorize application handling; only the explicitly validated command, heartbeat and complete-text paths can perform their documented actions. For JS8Modem, the BBS stores up to 16 group subscriptions per port; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem reports `unsupported_character` when a TX request contains a character it cannot accept, and `message_cannot_be_encoded_losslessly` if frame construction cannot preserve the normalized text. These failures do not establish transmission or delivery; correct the text before making a new request. Unknown modem error details remain redacted.


JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

In **Radio Ports**, select **JS8Modem (authenticated TCP)** on an existing JS8 card or create a new one. Keep the logical port and service preferences; change the host to the local SSH listener (for example `127.0.0.1`) and the TCP API port to the tunnel listener (for example `18083`). Only literal loopback addresses `127.0.0.1` and `::1` are accepted. Configure the same nonempty shared `api_token` on JS8Modem and its logical port in the BBS host's private `wp-config.php` (example for logical port 8):

```php
define('CM_FIDO_JS8MODEM_API_TOKENS', [8 => 'REPLACE_WITH_SHARED_TOKEN']);
```

Use a secret of at least 16 characters, not the example value. Do not commit or display it. The worker requires a token and authenticates before capability discovery or subscriptions; it never stores the token in the port card, status or journal. Keep the API private and use a dedicated modem with no competing transmitter clients. Start with Listen only enabled, then separately authorize TX on the modem and BBS. Existing `cm-fido-js8.service` is used; after authorized installation restart that worker to load endpoint/driver or token changes. Switching back to JS8Call requires fresh native response/relay confirmation. JS8Modem has no native AUTO/HB/relay service; BBS owns responses, subject to identity, policies and integrity gates. Native settings remain saved for JS8Call.

Use `PORTS`, `MON 8`, `JS8 CONSOLE 8`, `TRACK`, and sysop `RIG STATUS`, `FREQ`, `BAND`, `OFFSET`, `SPEED` (Normal/Fast/Slow), `HALT` and `RIG RESUME`, substituting the configured logical port. JS8Modem API v1 has no native TUNE, FILTER, FREE text or group subscription controls. HALT requests cancellation of the correlated BBS request and holds BBS TX. After connection loss during a request, eligible interruption holds can recover automatically as described above when the modem supports TX.GET_STATUS. Otherwise reconcile or cancel the request and verify the modem before manual resume. A terminal event or absent request does not prove delivery. No automatic retransmission occurs.

Every logical port configured as JS8Modem has its own diagnostics in **Anything Goes BBS → Dashboard → Worker status → JS8Modem rig health** and **Radio Ports → Sysop radio controls**. Refresh the page for a new snapshot. The modem API can be connected while the radio is offline. Use `RIG STATUS` in the selected port's console to request a refresh. Older modems retain basic rig status. JS8Call uses its own controls.

The worker checks for `RIG.GET_HEALTH` during capability discovery and requests the modem's cached diagnostics every ten seconds on the authenticated connection. Connections show successes/attempts. The last error can predate a successful reconnect. Compare poll age, failure streak, cleanup errors, transient reads and retry delay. Samples older than 30 seconds or online polls older than 75 seconds are stale. VOX cannot confirm physical PTT. **Check the transmitter locally if release is unconfirmed.** These diagnostics never authorize transmission or release a hold.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.
