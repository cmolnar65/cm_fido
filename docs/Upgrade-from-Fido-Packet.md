# Upgrade from Fido Packet to Anything Goes BBS

## Before replacing an installation

Back up the database, private spools, WordPress authentication salts, plugin directory and local systemd overrides together. Record the installed build and enabled services. Wait for live forwarding and transfers to finish. Retain the old files and database snapshot until acceptance is complete.

For an existing Anything Goes BBS installation, use the [worker restart checklist](INSTALL.md#5-restart-services-after-configuration-changes). The legacy slug migration below applies to Fido Packet installations. Use the Git revision to distinguish builds of 0.6.0 on `develop`. The acceptance suite uses tag 0.5.8 as the previous-version upgrade baseline.

After activation, verify the [new administration paths](WordPress-Administration.md), per-user permissions, and both Inbox and Sent in [Personal Mail](Unified-Mail.md). Inspect the existing custom Node screen and tree before resetting anything. Compare normal and BBS-flagged sign-ins and confirm scripted `BBS` still reaches the packet prompt. Check pending mail and recovery records before retrying any delivery. With Packet Mail enabled, confirm the [World BBS Directory](Web-Sysop-Guide.md#world-bbs-directory) selects the expected stored issue and looks the same by callsign in the web directory and at the `BBSLIST` prompt.

Anything Goes BBS installs as `wp-content/plugins/anything-goes-bbs/anything-goes-bbs.php`. The old Fido Packet plugin uses `cm-fido/cm_fido.php`. The new plugin reuses the same database tables and options, caller accounts and read markers, forwarding configuration and queues, encryption keys, and existing file, door and worker state. The plugin starts only after the old copy is inactive.

The **BBS URL Slug** is independent of the installed directory. Existing public URLs and WordPress page IDs still apply. Existing `cm-fido-*.service` unit names, systemd state directories, cron hooks, and `/etc/cm-fido` configuration remain in use.

## Before the cutover

1. Keep the currently deployed plugin and its release ZIP available for rollback. Take a verified WordPress database backup and retain a backup of worker, spool, file and door state, plus service configuration and credential files. Store these backups outside the web root with restricted permissions.
2. Schedule a maintenance window. Let active BinkP transfers, packet sessions and caller downloads finish before stopping any workers. Save the list of workers and timers that are running and review what should return to service.
3. Install the new ZIP with activation off. In WordPress, use **Plugins → Add New Plugin → Upload Plugin**, then skip activation. In WP-CLI, use `wp plugin install /path/to/anything-goes-bbs.zip` without `--activate`.
4. Preview the worker path changes from the source checkout. This checks installed Anything Goes BBS unit fragments, their effective drop-ins, and the dedicated Anything Goes BBS SSH configuration. Check external crontabs, environment files and custom launchers separately if they invoke PHP files by absolute path.

   ```sh
   bash scripts/fido-worker-migrate-plugin-path.sh /var/www/cmolnar.com
   ```

## Switch the active plugin and workers

Use your installation's WordPress path. The example commands are for the production site on `mail.cmolnar.com` and are run from the source checkout as root.

```bash
wp_root=/var/www/cmolnar.com
wp_cmd=(wp --path="$wp_root" --allow-root)
"${wp_cmd[@]}" plugin list --fields=name,status,version
systemctl list-units 'cm-fido-*' --all --no-pager
```

1. Stop the maintenance-window workers and timers you recorded. Stop the ISP timer before its oneshot if it is configured. Leave their boot enablement alone. Confirm the WordPress backup and old deployment are available.
2. Switch plugins using separate WP-CLI invocations. If activation fails, reactivate the old copy and resolve the error before starting workers. On multisite, deactivate the old copy wherever it is active, including Network Admin, before activating the new copy at the appropriate scope.

   ```bash
   "${wp_cmd[@]}" plugin deactivate cm-fido
   "${wp_cmd[@]}" plugin activate anything-goes-bbs
   "${wp_cmd[@]}" plugin list --fields=name,status,version
   ```

   If your old installed directory actually uses `cm_fido`, use that name for the deactivate command. Leave the unrelated old bulletin plugin in place if it still serves indexed bulletin links.

3. Apply the path changes. Keep the backup directory printed by the helper. It replaces exact old plugin-directory paths in existing unit files and drop-ins, retaining service arguments, environment settings and overrides. It does not start services. If it reports an external or symlinked configuration file, inspect and migrate that file or its effective override before continuing.

   ```sh
   sudo bash scripts/fido-worker-migrate-plugin-path.sh /var/www/cmolnar.com --apply
   sudo systemctl daemon-reload
   ```

4. Inspect each worker's effective `ExecStart` and drop-ins. For SSH installations, also check the dedicated `ForceCommand` path and validate the config with `sudo /usr/sbin/sshd -t -f /etc/cm-fido-ssh/sshd_config`. Start only the services and timers you stopped for the cutover.

   ```sh
   systemctl show cm-fido-axip.service -p ExecStart -p FragmentPath -p DropInPaths --no-pager
   systemctl show cm-fido-telnet.service -p ExecStart -p FragmentPath -p DropInPaths --no-pager
   ```

## Verify and remove the old copy

Open the existing BBS URL and the dashboard. Check caller sign-in, saved ports and peers, existing mail and files, and read markers. Inspect worker status and the journal for the new startup window. Check the BinkP and AX/IP listener paths, then confirm ordinary poll, connect or decode activity on the services you use. The displayed version can match the old deployment, so inspect the effective path and the source archive identity as well.

After verification, remove the **inactive** Fido Packet plugin files. The old packaged plugin has no uninstall routine. Remove only its plugin directory. Preserve `/var/lib/cm-fido*`, `/etc/cm-fido*`, existing WordPress tables and pages, and any externally configured storage paths. If any custom data was stored inside the old directory, move and verify it before removing those files.

## Roll back before removing the old copy

Stop the cutover workers and timers. Deactivate Anything Goes BBS and reactivate Fido Packet. If the path helper ran, restore just the saved configuration files from its backup directory with `sudo cp -a /var/backups/anything-goes-bbs-paths.<id>/etc/. /etc/`, substituting the actual backup path. Restore any manually changed launchers separately. Reload systemd, verify effective paths, then start the previously running services. The shared database can ordinarily remain in place for this rename. Restore a database backup only if needed, because restoring it replaces newer activity.

The JS8Net receive-only backend shares passive history and group observation processing with JS8Call. Select JS8Net (WebSocket) on an existing JS8Call card or create a new card, enter the host and listener TCP port, and save. The logical port and saved JS8 service policy are retained; Listen only is enforced. Returning to JS8Call restores saved preferences (including the previous Listen only choice), but endpoint-specific BBS ownership and native relay confirmation must be renewed; inbound relay settings are shown for re-confirmation and remain inactive until then. Restart the existing JS8 worker after changing the driver or endpoint. Use a private network or SSH tunnel; JS8Net accepts radio commands without application authentication. Configure audio/CAT/PTT on the RF host.

When upgrading older bulletin installations, install the current ZIP and open WordPress to apply the bulletin-area and JS8 request-counter schema changes and register the short bulletin links. Check **Dashboard → Worker status → Services** for matching worker builds and **Path Watchers** for the automatic and selected-worker restart watchers. See the [installation guide](INSTALL.md#worker-status-and-selected-restarts) for the one-time host setup.

For custom menu trees and expanded browser doors on develop, the existing screens, preferences and door cards remain intact. Custom navigation is disabled until explicitly saved and enabled; the existing Node actions seed the menu editor. Menu artwork stays in the existing Terminal Screens option, with no database schema change. Existing Tic-Tac-Toe browser access is retained; other native doors require explicit browser compatibility confirmation and are not automatically activated. Restart applicable PHP terminal workers using the normal deployment procedure and reload the browser assets. No new runtime dependencies.

Door input hardening retains existing door cards and state. Interrupt, suspend, EOF and other non-game control keys are filtered at the shared child input pipe, and the SSH bridge suppresses terminal-generated signals. Update all terminal-serving PHP workers and reconnect SSH sessions using the normal procedure. Keep unsafe third-party doors disabled and verify safe exits in a controlled environment; the filter does not sandbox a door's own code.

When upgrading terminal screens, existing Node, Files and login artwork and settings are retained. Menus without uploaded art use the bundled original ANSI theme when enabled; clearing an upload restores that theme. Explicitly disabled settings are retained. Expert users now receive menus on request; MENU and HELP remain available, and Normal help restores automatic displays. SSH/browser and XTERM/VT220 Telnet clients receive Unicode artwork for DISPLAY ANSI; classic ANSI-BBS Telnet clients continue to use CP437. Open Terminal Screens to disable, replace, or preview each menu. The native text flag is separate on legacy cards; RF never receives custom ANSI. Restart the PHP terminal workers using the normal deployment procedure and reconnect. No database schema change is required.

### JS8 relay permissions

[JS8 transmit queue and receive diagnostics](Web-Sysop-Guide.md#js8-transmit-queue-and-receive-diagnostics) are available on JS8Call ports without schema changes. Let staged transmissions finish before upgrading. Restart `cm-fido-js8.service` and `cm-fido-telnet.service` after deployment. The queue starts unheld unless a sysop previously saved a hold. Verify the selected port with `TXQUEUE` and `RX STATUS`. No native AUTO change is needed for this upgrade. Both updated workers are required for [Console transmission feedback](Terminal-User-Guide.md#reading-transmission-feedback). Earlier requests have no recorded start or end times to display.

[JS8 group mail](Web-Sysop-Guide.md#js8-group-mail) and [microblog redistribution](Web-Sysop-Guide.md#microblog-redistribution) default off on new and existing ports. Existing modem memberships and named-author replies do not enable either option. Reload the JS8 and terminal workers after replacing the files. No schema migration is required.

[Cross-callsign web and terminal access](Web-Sysop-Guide.md#js8-cross-callsign-transmissions) defaults off. When enabled, all signed-in approved users with verified callsigns are eligible. Enter one blocked WordPress ID or callsign per line. The separate relay blacklist takes one callsign per line. Blank lists allow all otherwise eligible users and stations. Review the enabled switches before starting the workers. The native auto-reply allowlist remains separate. Its confirmation saves even in Conservative mode and takes effect for BBS managed ownership. [Check routing and delivery](Web-Sysop-Guide.md#js8-routing-and-delivery) after loading the updated JS8 and terminal workers. No schema migration is needed.

Both [relay roles](Web-Sysop-Guide.md#js8-relay-permissions-and-limits) default off. Enabled ports no longer require individual approvals. An observe-only port stays passive until you enable forwarding. ACK return is a separate opt-in. Let any old queued relay drain before upgrading because untracked submissions will be rejected. Use `RIG STATUS` after reconnecting. The new automatic SEND and delayed incoming forwarding switches start off. Review traffic switches, retry intervals and queue lifetimes before enabling them. A previously reserved outgoing storage checkbox now controls persistent SEND deposits when automatic routing is enabled. [Review routing setup](Web-Sysop-Guide.md#automatic-js8-routing). Direct traffic and local pickup keep their existing controls. Reload the JS8 and terminal workers after replacing the code and reconnect terminal sessions. No schema changes. Retain the private JS8 state directory across updates so outstanding duplicate windows survive restarts. Disabling the BBS roles leaves native modem settings unchanged.

### JS8 automatic response ownership

Existing JS8Call ports keep Conservative behavior. No schema migration, modem patch or automatic change to AUTO is involved. After replacement, verify that the JS8 and terminal workers have loaded the new build. For unattended BBS replies with AUTO on, review the [port setup and allowlist confirmation](Web-Sysop-Guide.md#automatic-response-ownership). Check `RIG STATUS` after saving. To undo the opt-in, return the port to Conservative and save.

### JS8 frequency-aware map and terminal observations

The JS8 worker retains observations per callsign, port and band, colors local pins by band, and filters local and cached PSK Reporter reports together. Existing snapshots migrate on read. Current-band display uses the stock read-only frequency API; restart the JS8 worker using the normal authorized update process and verify current port status. No new runtime dependency or schema change. See [JS8 reference](reference/js8.md#js8-multiband-observations-and-filters) for terminal commands and live acceptance.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

### Optional radio activity archive

Optional private [Radio Activity Log](reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

The archive uses the existing JS8 worker state directory, normally `/var/lib/cm-fido-js8/radio-archive/`. No new daemon or schema migration. Ensure private permissions and sufficient disk, include the archive in backups, and restart the JS8 worker through the normal authorized installation process if its code changed. Preserve existing records; logging remains off until explicitly enabled.

### 0.5.3 schema verification

Existing schema version markers are verified once against the actual plugin tables and indexes; missing structures are retried through the normal additive installers. Open WordPress administration as a sysop for features whose installers are admin-scoped. Keep a database backup; no schema version or table names change. JS8 Console/MON heartbeat observation changes require the usual authorized JS8 worker update/restart.

### Offline QWK and REP mail

Direct REP uploads use YMODEM or ZMODEM over binary Telnet; the existing web transfer remains available. Restart the Telnet worker through the normal authorized update process after installing the changed code. PHP ZIP is still required in the web and Telnet runtimes. There is no new database schema or external runtime requirement. Existing public conference IDs and receipts are preserved. Private Packet Personal Mail is off by default; eligible linked callers may opt in from Offline mail or with `QWK PRIVATE ON`. Protect private database backups and locally downloaded packets. The optional Synchronet-compatible QWKnet node starts unconfigured and sends nothing until a sysop configures explicit local-only conference mappings and selects Poll now (or explicitly enables auto_poll); existing public mail, FTN routing and QWK receipts remain intact. See [Offline mail](Web-Sysop-Guide.md#offline-mail).

### Caller file catalog enhancements

Existing private storage, publication/moderation decisions, file IDs, TIC records and download receipts are retained. Restart the Telnet worker after an authorized installation of the updated code. Ensure the worker has write access to the private file directory (shared setgid group if different from WordPress), enough private temporary space and PHP ZIP for ZIP browsing. Verified callers may now upload one file with `UPLOAD [YMODEM|ZMODEM] area-id description` over binary Telnet; YMODEM remains the default; approved files can be selected for one YMODEM or ZMODEM batch. `BROWSE id` shows supported ZIP/TAR metadata and `NEW` scans since the previous Files visit in the terminal; web catalog also offers archive browsing and the previous-visit scan. Visit timestamps are stored as non-autoloaded per-caller WordPress options; no catalog schema migration or new runtime dependency is required. Existing date filters and single-file downloads remain available.

### FidoNet file-echo downstream distribution

Open WordPress **Content & Services → File areas** as an administrator after deploying the new build to install file schema 5 (TIC metadata, transit and replacement state, separate downstream deliveries, subscription and FileFix receipt tables). Existing areas, feed configuration, files, manual hatch queues and receipts remain. No new downlink, FileFix password or transit area is enabled automatically. Recover legacy TIC provenance by catalog ID in File Settings only from a unique retained authenticated receipt with matching stored payload identity, CRC, file and original link. Missing/ambiguous receipts or legacy Replaces cannot be reconstructed. Recovery does not redistribute unless the sysop selects the separate queue checkbox; existing downlink and loop checks still apply. The optional wildcard Replaces setting is off by default. A safe basename pattern containing * or ? must identify exactly one already accepted received file in the same area with matching Origin. The sysop explicitly approves it; the target is rechecked at approval, and only the approved exact filename is propagated. No arbitrary deletion, broad wildcard or multi-file replacement is supported. In File Settings, configure a separate outbound FileFix password for an enabled authenticated BinkP node; use the outbound commands form to queue +TAG, -TAG, %LIST, %QUERY, %HELP or a bounded rescan. The request uses the existing private netmail queue, never displays the credential in the outbox, and does not confirm the remote subscription until a reply is received. Configure each authenticated downlink explicitly in File Settings and map Sysop to an administrator if enabling FileFix. Use the normal authorized BinkP worker restart procedure; queued deliveries and requests persist. Review [downstream distribution and FileFix](Web-Sysop-Guide.md#downstream-file-distribution-and-filefix) before enabling a link. No added runtime dependency.


### Scheduled RF forwarding

Existing Port 1 forwarding scripts and schedules remain valid. No new database schema or dependency is required. To opt into scheduled direct KISS, BPQtoAGW or VARA HF, configure a transmit-capable port and change the partner's initial Connect script to `C port callsign`. Verify Allowed times and disable NET/ROM mailbox for RF. Restart the affected AX/IP, KISS, VARA and terminal workers after installing the code. Keep RF forwarding disabled until ready to verify against a cooperating peer. See [installation and setup](INSTALL.md#scheduled-direct-rf-mailbox-forwarding).


### APRS-IS gateway downlink options

Existing gateway settings and RF message gating retain their behavior. Associated position gating is off by default and downlink paths are blank for direct transmission. Enable either enhancement in APRS settings when desired; no schema migration or additional dependency is required. Install the updated code and restart the affected APRS-IS and KISS workers for changed settings. See [APRS-IS gateway setup](INSTALL.md#aprs-is-gateway).

### Shared ISP mailbox and Internet mail attachments

Existing dedicated POP3S accounts, SMTP provider settings, sender authorizations,
receipts and queued mail remain valid. The ISP worker or next authorized queue
submission verifies the additive ISP schema version 2 (outbox attachment column,
receipt attachment and retry columns); no existing tables are dropped. Previously
unsupported retained provider copies recorded with owner zero are reconsidered
once under the expanded decoder. Confirm a database backup and the successful
schema verification before enabling shared mode. Configure explicit aliases and
a trusted authoritative provider header in **Mail & Forwarding → Internet email**; existing
environment-only configuration remains dedicated. See [ISP setup](INSTALL.md#upstream-isp-email-gateway).

For the authorized maintenance window, ensure the installed plugin is updated
and restart the existing long-running mail and terminal workers that use the
changed mail classes. The ISP timer's next oneshot run loads the updated code;
use the existing ISP timer/service setup. Validate with an isolated mailbox and
test accounts before switching real shared mail. No new PHP runtime dependencies
or service units are required.

For expanded archive browsing, install the optional Debian/Ubuntu package with `sudo apt install libarchive-tools` and permit PHP `proc_open` in the web and terminal worker runtimes. See the installation dependencies. Existing ZIP/TAR/ARJ paths do not require that program. Private QWK preference and existing receipt tables are retained; verified linked callers may now export FTN NetMail with owner-scoped references. The opt-in QWKnet hub and additional exchanges use private wp-config.php settings and existing WordPress storage; leave them unset to preserve the prior behavior. No new systemd unit is required.

### Packet forwarding failure handling

Existing forwarding partner cards require no change: failed outbound FBB sessions now impose a five-minute automatic retry cooldown per peer and worker port, with an explicit Port 1 sysop poll override. AX/IP, KISS and VARA workers must reload the installed PHP to use the new scheduling and diagnostic events. Known incoming FBB/MBL BIDs are now rejected or deferred before attempting a reservation; confirmed concurrent collisions are quiet and genuine failures remain retryable with structured diagnostics. Existing BID ledger and duplicate protection are unchanged. No new service, dependency or schema change is required.

### JS8Modem authenticated RF backend

JS8Modem `RX.INCOMPLETE` observations show the modem reason in `RX OBS` and `MON`, for example `incomplete or unverified; missing_slot` or `complete, unverified; integrity_not_available`. A missing or malformed reason appears as `unknown`. Observations also show available audio `offset` in Hz. `dial~` is the most recent correlated dial poll (at most 45 seconds old), and `rf~` is that dial plus the offset; both are approximate, not frame-time measurements. Unavailable values are omitted. Long JS8Modem Console observations wrap to show their text and metadata. These are observations, not proof of message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. For JS8Modem, the BBS stores up to 16 group subscriptions per port in existing port settings (initially empty); the port card displays saved and heard groups together with row-level Subscribe or Unsubscribe controls; no schema migration is required. JS8Call's native list is independent and is not copied automatically. For local group mail, verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

See [installation and configuration](INSTALL.md#js8modem-authenticated-rf-backend) for token and tunnel configuration.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.

### JS8 per-port heard history

After installing this build and restarting the JS8 and terminal workers, stations observed on JS8Call, JS8Net, and JS8Modem ports appear in that port's MHEARD history. The new log starts with observations made by the updated worker; earlier activity is not backfilled. Preserve the private JS8 state directory, and review the shared log retention setting. Callsigns are observations, not authenticated identities.
