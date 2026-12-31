# INSTALL — Anything Goes BBS

## Choose the build and verify the first login

Check **Help** from BBS home while signed out. Search for `GUIDE IN` and open the mailbox article. After signing in as an administrator, check the **Help** tab in **Ports & Radio**. At a fresh terminal node, try `HELP SEARCH @ALLCALL`. These checks require no transmission or new service.

For **0.6.1**, use `anything-goes-bbs-0.6.1.zip` built from the [0.6.1 tag](https://github.com/cmolnar65/cm_fido/tree/0.6.1). To build it from a clean checkout of that tag, run `bash scripts/build-plugin.sh -release 0.6.1` and find the ZIP in `dist/`. Confirm the exact Git revision before upgrading or comparing test results. Keep the plugin and workers on the same build. Use a disposable site for database regressions.

- **Development ZIP** — Look for `dev`, the Git revision and the first 12 characters of the package fingerprint on the Plugins page or BBS footer. A `-dirty` suffix means tracked, staged or untracked local changes were present. Development ZIPs may include those changes and are for testing only.
- **Release ZIP** — Run `bash scripts/build-plugin.sh -release MAJOR.MINOR.PATCH` with the intended numeric version from a clean Git checkout. It must match the plugin header, `CM_FIDO_VERSION` and the `Stable tag` in `readme.txt`. A dirty checkout or mismatch stops the build before replacing any existing ZIP. Release inputs come from the exact committed revision; ignored local files cannot enter the package. The command neither creates a Git tag nor updates the version declarations.
- **Packaged README** — Links to source-only documentation point to the exact GitHub commit used for the package. The source README keeps relative links. Run `python3 test_script/build_package_regression.py` to check package safeguards and documentation links.
- **Disposable installation regression** — Set `CM_FIDO_TEST_WP_ROOT` to the disposable WordPress site and run `python3 test_script/package_install_regression.py`. It installs the generated ZIP into an isolated fresh site and upgrades a separate isolated site from tag `0.5.8`. It uses unique database table prefixes, retains settings and mail during the upgrade, and removes only its own test tables. Never point this command at a production WordPress root.
- **Unpackaged installation** — Missing or malformed build metadata produces an explicit fallback label. The plugin versions local JavaScript and CSS by file content in this case. A packaged installation uses the Git revision and package fingerprint for the asset URLs.

After replacement, reload a BBS page and compare its build label with `VERSION` at an interactive node. If Packet Mail is enabled, check the World BBS Directory in **Content & Services**. Its first run can publish the newest valid F1OYP issue already stored in BBS. Later issues wait for sysop approval. Cached HTML can still point to old assets. Check any page cache and use **Dashboard → Worker status** to identify workers that still report the previous build.

1. In **Anything Goes BBS → Station Setup**, save station identity and enabled features. The optional guided setup links to the real forms. Enable Packet Mail before looking for radio and forwarding tasks.
2. Under **Users & Security**, review caller approvals, authentication and mail permissions. Keep a tested administrator login available when changing sign-on requirements.
3. In **Ports & Radio**, use **Telnet & SSH** for Port 2, **AX/IP & NET/ROM** for Port 1 and **Radio ports** for the configured physical or JS8 ports. Review BBS AUTO and @ALLCALL before enabling a transmitter. Both default on. Use listen-only during receive tests.
4. After service setup, check **Dashboard → Worker status**. Compare the running services, installed build, restart helper and both path watchers. A successful ZIP upload alone cannot confirm a worker restart.
5. Connect as an ordinary caller, then with an Expert or BBS account. Check the [main menu](Terminal-User-Guide.md#main-menu), plain prompt, direct `BBS` command and `NODE` return. Existing custom trees and Node screens can take precedence.

See the [WordPress administration map](WordPress-Administration.md) for guided setup, task search and the previous menu names.

This guide covers installing Anything Goes BBS, starting the Linux workers, and adding optional services. The examples use systemd, WordPress at `/var/www/wordpress`, PHP CLI at `/usr/bin/php`, and the unprivileged service account `www-data`. Substitute your own paths, account, hostnames, and ports.

### Installation at a glance

1. Upload and activate the `anything-goes-bbs-<version>.zip` package in WordPress. Activation creates the plugin’s data structures. The ZIP also includes the worker scripts and systemd templates.
2. [Check the host and configure the station](#1-check-the-host-and-save-the-station-identity), then [create the private state directories](#2-create-the-private-state-directories).
3. [Install the services you need](#3-install-and-start-the-services-you-need), then [verify the network paths and worker logs](#4-open-the-required-network-paths-and-verify).
4. Add optional services as needed. See [Packet Chat](#6-set-up-packet-chat), [doors](#terminal-door-catalog), [KISS radio ports](#7-configure-kiss-ports), [FBB forwarding](#8-configure-port-1-bbs-forwarding), [APRS](#aprs), and [mail and news services](#mail-and-news-services).

When deploying updated plugin files, see the [restart checklist](#5-restart-services-after-configuration-changes). For an amateur radio station without FidoNet, follow the [packet-only setup](#packet-only-installation). After setup, use the [Web Sysop Guide](Web-Sysop-Guide.md) for dashboard operations and reports.

## Upgrade from Fido Packet

Follow the [migration guide](Upgrade-from-Fido-Packet.md) to switch the active plugin and repoint installed workers without starting over.

## Packet-only installation

A packet-only station can leave the FidoNet AKA, BinkP peer credentials, FTN mappings, netmail routes, and echomail areas blank. In **Anything Goes BBS → Station Setup → Enabled features**, turn on **Enable Amateur Radio Packet Mail**. In **Station Setup → Packet identity**, save the station's packet callsign (**NODECALL**) and configure the ports you use in **Ports & Radio**. Skip the FidoNet configuration in step 1, the BinkP directories in step 2, and the BinkP service in step 3.

- Start `cm-fido-axip` for Port 1 packet links and forwarding.
- Start `cm-fido-telnet` for Port 2 terminal sessions. Set up `cm-fido-ssh` only if you want SSH access.
- Leave `cm-fido-binkp` disabled. If started without a primary FTN address, it exits with a configuration error.

Packet bulletins, packet personal mail, White Pages, and the terminal `BBS` menu work without an FTN address. The FidoNet web pages and terminal `FIDO` menu can still appear. Sending FidoNet netmail or AreaFix requests requires a valid primary FTN address.

## 1. Check the host and save the station identity

1. Find the directory containing `wp-load.php` and confirm the installed plugin directory. If you use a custom WordPress content directory, use the actual plugin path in every unit and command.
2. Check the PHP executable and extensions used by the services. Use PHP 8.0 or newer for this installation with the terminal workers. PHP must be able to load WordPress and connect to its database. Enable the PHP ZIP extension on both CLI and the web PHP runtime if the site receives ZIP echomail bundles through the listener or polls. For QWK/REP, enable PHP ZIP in the web runtime and in the Telnet worker’s CLI runtime. Use HTTPS for Offline mail and allow REP uploads up to 4 MiB, with additional room in the POST limit for multipart overhead. Direct REP upload uses binary Telnet YMODEM or ZMODEM with the same 4 MiB limit and PHP ZIP validation. Optional QWKnet uses WordPress HTTPS and PHP ZIP in the web runtime; configure a Synchronet hub only if needed, as described in [QWKnet](Web-Sysop-Guide.md#qwknet-synchronet-https-hub). No service is installed; hourly WordPress Cron polling is optional and defaults off. A hub endpoint can be enabled separately with the authenticated node configuration described in the Web Sysop Guide. See [Offline mail in the Web Sysop Guide](Web-Sysop-Guide.md#offline-mail). Raw IPv4 AX/IP also requires the CLI sockets extension. Optional expanded archive dependencies: on Debian/Ubuntu run `sudo apt install libarchive-tools`; PHP must permit proc_open. See Caller file areas below for limits.
3. In **Anything Goes BBS → Station Setup → Station identity**, save the BBS name, sysop, and location. For amateur radio packet, enable **Amateur Radio Packet Mail** under **Station Setup → Enabled features**, then save the station’s **NODECALL** under **Station Setup → Packet identity** and the port settings under **Ports & Radio**.
4. For FidoNet, save your assigned FTN AKA, BinkP port, and inbound packet directory in **Station Setup → Station identity**. Under **Mail & Forwarding**, use **Remote nodes**, **Netmail routes** and **Nodelist** to complete routing. Under **FTN recipient to WordPress user mappings**, map the exact FTN name `Sysop` to the administrator who should receive private sysop mail and quarantine notices. Configure areas and uplinks in **Mail & Forwarding → Echomail areas**. Keep WordPress scheduled tasks running for scheduled polls and outbound processing.

```sh
command -v php
/usr/bin/php -v
/usr/bin/php -m
test -f /var/www/wordpress/wp-load.php
test -f /var/www/wordpress/wp-content/plugins/anything-goes-bbs/anything-goes-bbs.php
```

For nonstandard plugin locations, set `WP_ROOT` to the actual WordPress root
(or use the worker's existing `--wp-path` option). JS8, VARA, KISS and Telnet
can find a WordPress root in their installed-path ancestors if no root is supplied.
An explicitly invalid root fails rather than silently selecting another site.
PSK Reporter needs SimpleXML only when enabled; SMTP/POP TLS needs OpenSSL;
stored BPQ, ISP and Winlink secrets require Sodium. Do not enable optional
features until their required extensions are present.

### Upgrading chat identities (0.5.3)

Back up the database and complete one normal WordPress load with the **existing**
authentication salts still in place before rotating them. The upgrade preserves
existing local chat actor IDs in a non-autoloaded plugin option
(`cm_fido_chat_identities_v1`); new IDs use a plugin-specific random key.
Keep that option in database backups, including during deactivation or migration.
Chat names, QTH, active presence and recent direct messages keep their original
IDs. Profiles already orphaned by an earlier salt rotation cannot be matched
without restoring the original salts before migration.
This does not change BPQ imported password, ISP Mail or Winlink secret encryption,
which still uses WordPress-derived keys. Retain secure backups of those keys or
plan to re-enter/import those secrets when rotating them.

### Optional background external services

Fresh installations do not automatically publish station reports or download
the two external FidoNet catalogs. Enable the controls you need:

| Control | Location | Effect when enabled |
| --- | --- | --- |
| Report to Packet Nodes | Anything Goes BBS → Station Setup → Packet identity → Public map reporting | Public UK Packet Network node reports from the AX/IP worker |
| Report to BPQ Chat Map | Anything Goes BBS → Station Setup → Packet identity → Public map reporting | Public chat destination/position/peer status reports when Chat is configured |
| Automatic nodelist updates | Anything Goes BBS → Mail & Forwarding → Nodelist | Daily by default (or selected weekly cadence) |
| Automatically refresh BACKBONE.NA weekly | Anything Goes BBS → Mail & Forwarding → Echomail areas → AreaFix requests | Weekly catalog refresh |

Existing installations keep explicitly saved reporting and nodelist schedule
settings, including disabled values; missing values retain their previous enabled
defaults. Existing installations retain automatic BACKBONE.NA updates until the
new schedule switch is disabled. Manual downloads and cached catalog entries
are unaffected by schedule changes. The map switches take effect when the AX/IP
worker reloads its configuration through the normal worker restart procedure.
No radio transmission settings or other optional service defaults change.

The per-site option `cm_fido_external_service_defaults_v1` records whether a
site is a fresh installation or an upgrade. Preserve it in backups; activation
or deactivation does not reset it. The
`cm_fido_backbone_schedule_enabled` option, once saved, takes precedence.

## 2. Create the private state directories

For the defaults shown below, create the directories for the features you plan to use. Use the same unprivileged account for WordPress and the workers in these examples. Port 1 and Port 2 must share the service account when using the terminal bridge and monitor. For a customized deployment, ensure both the relevant worker and WordPress can access the state they share. Keep state outside the document root, WordPress root and WordPress content directory, including resolved symlink targets. Allow writes only to the designated service account or trusted shared group; do not make worker state world-writable.

```sh
# FidoNet / BinkP
sudo install -d -o www-data -g www-data -m 0750 \
  /var/lib/cm-fido /var/lib/cm-fido/inbound

# Packet Port 1 and Port 2
sudo install -d -o www-data -g www-data -m 0750 \
  /var/lib/cm-fido-packet /var/lib/cm-fido-packet/ax25-inbound
```

| Location | Purpose |
| --- | --- |
| `/var/lib/cm-fido/inbound/` | Staged inbound BinkP packets and bundles. Use the same path in General Settings if you follow this example. |
| `/var/lib/cm-fido/handshakes.jsonl` | BinkP receive worker session log. |
| `/var/lib/cm-fido-packet/ax25-inbound/` | Validated inbound AX.25 frame spool. |
| `/var/lib/cm-fido-packet/axip.jsonl` | AX/IP worker event log. |
| `/var/lib/cm-fido-packet/ax25-link-status.json` | Live Port 1 status used by the route, node, and terminal views. |
| `/var/lib/cm-fido-packet/ax25-monitor.json` | Port 1 frame metadata for terminal monitoring. |
| `/var/lib/cm-fido-packet/terminal-activity.json` and `port2-mheard.json` in the same directory | Terminal presence and optional Port 2 heard history. |
| `/run/cm-fido-port1/terminal.sock` | Local socket for outbound Port 1 terminal connections. systemd creates the parent runtime directory when AX/IP starts. |

The workers create their files as needed. If you customize paths, use corresponding settings or service arguments and update any consumer of the same file. See the [Port 1 terminal handoff](../README.md#enable-the-port-1-terminal-handoff) for shared path overrides.

## 3. Install and start the services you need

| Service | Start it when you need |
| --- | --- |
| `cm-fido-binkp` | Inbound FidoNet BinkP connections. |
| `cm-fido-axip` | Packet Port 1, including UDP, raw IPv4, or AX/TCP links and associated packet processing. |
| `cm-fido-telnet` | Packet Port 2 menu sessions through Telnet, SSH, or BPQTermTCP. |
| `cm-fido-ssh` | Optional key-only SSH access to the menu, through the Port 2 worker. The setup script installs this unit. |

Use the copy commands for fresh installations. For upgrades with existing units, merge template changes into your installed units so site-specific paths and drop-ins remain in place. A systemd reload is needed after unit or drop-in edits. Plugin or WordPress settings changes alone can be picked up by restarting the affected worker.

### BinkP

Under **Mail & Forwarding → BinkP**, set **BinkP files per session** to a whole number from 1 to 100. The default is 10. This setting caps received files on both inbound calls and outbound polls, and also caps the combined outbound mail-packet and file-echo offers. The 10 MiB per-file and 25 MiB per-session receive limits still apply. Restart the listener after saving. Scheduled polls load the setting when they run.

```sh
cd /var/www/wordpress/wp-content/plugins/anything-goes-bbs
sudo cp worker/cm-fido-binkp.service /etc/systemd/system/cm-fido-binkp.service
sudoedit /etc/systemd/system/cm-fido-binkp.service
```

In the unit, set `WP_SERVER_NAME` to the site's hostname and update `ExecStart` for your installed PHP and worker paths. Adjust `User` and `Group` if needed. The supplied unit binds IPv4 on all interfaces and uses the saved BinkP port, normally TCP 24554.

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-binkp
sudo systemctl status cm-fido-binkp --no-pager
sudo journalctl -u cm-fido-binkp -n 50 --no-pager
```

#### Separate FTN zones

1. In **Station Setup → Station identity**, keep your **Primary FTN address (AKA)**. Add the new network's assigned numeric address to **Additional local AKAs** and **Local AKAs for isolated FTN zones**. Use one local AKA per isolated zone. Set the agreed `@domain` on the isolated AKA to apply it to the matching additional address. The zone number selects the nodelist directory. A poll to an isolated zone advertises its local AKA and checks the peer's exact node address. Other BinkP sessions continue to advertise their configured primary and additional AKAs.
2. In **Mail & Forwarding → Remote nodes**, add the new network's hub with the agreed BinkP and packet credentials. Give it an address in the isolated zone. Enter its IPv4 BinkP endpoint or use an active entry in the zone's nodelist. In **Netmail routes**, add a **Zone** match for that zone and select its hub. Leave **Message routing AKA** blank for ordinary routing. Netmail uses the isolated AKA as its FTN sender and waits if there is no usable route within the network. Crash / Direct in an isolated zone requires an enabled remote node for the exact recipient. Review any messages queued for that zone before isolating it. Earlier messages with a different sender identity require a new submission to use the new AKA.
3. In **Mail & Forwarding → Echomail areas**, create a new area, select the isolated AKA under **FTN network**, and select its hub as **Outbound uplink**. Choose a distinct local **Area tag** if the upstream tag is already in use. Enter the hub's exact tag in **Separate wire area tag** if it differs from the local tag. Inbound echomail must arrive from that uplink to the isolated AKA. If the hub has automatic echomail area creation enabled, newly mapped tags receive a zone prefix in their local tag. Review unmapped messages by peer in **Inbound messages needing review**.
4. Restart the BinkP listener after saving identity and peer settings. Compare the installed and running revisions in **Worker Status**. With each configured hub, verify a test netmail and a local echomail post in both directions. Check the outbound packet source, netmail INTL sender, echomail Origin line, and independent local areas for matching wire tags.

##### Attach a nodelist to an isolated zone

In **Mail & Forwarding → Nodelist**, expand a network under **Nodelist sources**. Each isolated AKA starts in **Manual upload only**. FidoNet keeps its existing schedule until you explicitly choose a different source. Select **Existing FidoNet download schedule** to restore the saved cadence. To import by hand, choose **Upload destination**, select a complete text or ZIP nodelist, and choose **Upload nodelist**.

**File echo setup**

1. In File Settings confirm the authenticated BinkP uplink is enabled and the required file echo is mapped to a local area. Auto-created mappings appear after receipt. Enable the PHP ZIP extension for both the receiving worker and WordPress when using ZIP editions.
2. Under **Nodelist sources**, choose **Authorized file echo** and select the exact tag, local area and upstream address. Use a case-insensitive filename pattern such as `NODELIST.Z??` for FidoNet. Each `?` matches one character. A single `*` can match several. Save the source. For an isolated network, confirm its own full-list tag and naming convention first. Never select a nodediff or a BinkD text export.
3. New matching TIC deliveries are checked as soon as the authenticated pair is recorded. Public review, rejection, publishing and downstream forwarding are separate. An unapproved file can update the private directory. Publication alone cannot trigger an import. A failed import leaves the file in its existing review state.
4. To process a file received earlier, reopen the network and select it under **Recent matching deliveries** or enter its file ID. Choose **Reprocess**. Both the original private payload and retained TIC metadata must be available. If a legacy file lacks metadata, use the existing File Settings provenance recovery only with a verifiable matching receipt. Reprocessing rechecks the saved mapping, payload, CRC and network. It can rebuild an identical edition. It cannot restore an older or conflicting one. **View history** shows up to 30 checks per directory.
5. **Scheduled URL** and **File echo with URL fallback** support a public HTTP or HTTPS URL and an independent daily or weekly schedule. The first run is scheduled for 03:00 site time on the chosen day. Fallback only runs when the directory lacks an edition or its edition is at least seven days old. **Check now** uses the saved URL immediately or checks the most recent matching delivery for a file-echo-only source. Keep WordPress scheduled tasks running.

The source must provide a complete edition with a year, day number and valid header CRC. A ZIP may contain one nodelist and accompanying ordinary files, up to 32 top-level members. The input and total expanded data must each be under 2 MiB. For example, `nodelist.z52` can contain `NODELIST.352` for day 352. The date shown in File Directory is the publication date. The importer compares the edition year and day, including across New Year. The FidoNet distribution can contain multiple zones. Isolated directories accept only their configured zone.

Select the same **Nodelist network** in **Search stored nodes** or in the **Remote nodes** picker. Use the network's configured domain suffix if it has one. An enabled remote node with a blank endpoint can use its directory's INA and IBN values. Netmail can use a listed Hub or Host when that system is an enabled peer in the same network. The isolated directory does not inherit FidoNet's Zone Mail Hour rules.

### Optional caller file areas and BinkP file echoes

1. Create a private directory outside the document root and WordPress content directories. Give the WordPress PHP account access. Add read/write access for Port 2 Telnet if you plan to offer direct uploads and downloads, and for the BinkP listener and the PHP account that runs scheduled polls if you plan to exchange file echoes.

   Example for a shared service account, using a dedicated path:

   ```sh
   sudo install -d -o www-data -g www-data -m 0700 /var/lib/cm-fido-files
   ```

   When workers run under different accounts, use a shared service group and a private setgid directory such as mode `2770`. Keep it outside web-server aliases. For an existing `tic-inbox` created under a different account, see [file inbox permissions](Web-Sysop-Guide.md#inbound-binkp-file-feeds).
**Optional expanded archive browsing dependency (Debian/Ubuntu):**

```bash
sudo apt update
sudo apt install libarchive-tools
```

This installs /usr/bin/bsdtar. PHP web and CLI workers need proc_open enabled to use the fixed-argument, metadata-only listing. ZIP, ordinary TAR and ARJ use native PHP listing paths; compressed TAR requires the corresponding existing filters or libarchive. TAR.XZ/TXZ, 7z, RAR, LHA/LZH and extended TAR use libarchive. No archive is extracted or executed. Verify the package on each host serving browser or terminal file lists. No new systemd service or mandatory dependency for other features is introduced.

2. Open **Anything Goes BBS → Content & Services → File areas** as an administrator after deploying the upgrade. This initializes the catalog, area associations, download receipts, and hatch queue. Enter the private directory, choose an upload limit, enable caller file areas, and save. Create an area and choose listing, download, and upload permissions. PHP's web upload and POST limits still apply. The Telnet YMODEM or ZMODEM upload receiver uses the configured file-area limit and bounded private temporary storage; provide sufficient space. Archive metadata listings show names and sizes without extracting files. ZIP, TAR and ARJ have PHP paths; optional libarchive-tools adds TAR.XZ, extended TAR, 7z, RAR and LHA/LZH. Corrupt archives, unavailable decoders and resource limits fail closed.
3. For file echoes, add and enable the upstream in **Mail & Forwarding → Remote nodes** with a BinkP session password. In **Content & Services → File areas → BinkP file echoes — inbound feeds and downstream distribution**, enable only the agreed link and add `TAG area-id` mappings or enable auto-create for unmapped tags. Set the separate TIC password if agreed. Reserve a ZIP prefix only when the peer uses it for file payloads. See [inbound file feeds](Web-Sysop-Guide.md#inbound-binkp-file-feeds).
4. Restart the BinkP listener after deploying worker changes or changing an active file feed. Restart Telnet after deploying new terminal worker code. Verify the effective paths and drop-ins first. Leave feeds off until ready for the agreed transfer, since an enabled upstream can send on its next normal authenticated session.
5. Verify upload, approval, and web download with a small test file. Then verify `FILES`, `GET <id>`, `UPLOAD [YMODEM|ZMODEM] area-id description`, `MARK`, `BATCH`, `BROWSE id` and `NEW` on binary Telnet, and archive browsing/new-files scan in the browser. For BinkP, run the local fixtures below before an agreed peer test. Check both the handshake log and **Content & Services → File areas** for processing results.

```sh
php test_script/tic_inbox_test.php
php test_script/binkp_file_echo_test.php
php test_script/file_echo_relay_probe.php
```

Run these from the repository checkout with the PHP ZIP extension. The relay probe checks TIC provenance, loop suppression and approved Replaces without a network connection. They use disposable private state and a scripted peer. For manual hatching and log checks, see the [Web Sysop Guide](Web-Sysop-Guide.md#manually-hatch-an-approved-file). To distribute received files, open File Settings as an administrator to apply file schema 5, add explicit downstream mappings and optionally separate FileFix credentials and transit-only areas. No existing link is automatically enabled for downstream delivery. Map Sysop to an administrator for FileFix replies. Recover legacy TIC provenance by catalog ID in File Settings only from a unique retained authenticated receipt with matching stored payload identity, CRC, file and original link. Missing/ambiguous receipts or legacy Replaces cannot be reconstructed. Recovery does not redistribute unless the sysop selects the separate queue checkbox; existing downlink and loop checks still apply. In File Settings, configure a separate outbound FileFix password for an enabled authenticated BinkP node; use the outbound commands form to queue +TAG, -TAG, %LIST, %QUERY, %HELP or a bounded rescan. The request uses the existing private netmail queue, never displays the credential in the outbox, and does not confirm the remote subscription until a reply is received. The optional wildcard Replaces setting is off by default. A safe basename pattern containing * or ? must identify exactly one already accepted received file in the same area with matching Origin. The sysop explicitly approves it; the target is rechecked at approval, and only the approved exact filename is propagated. No arbitrary deletion, broad wildcard or multi-file replacement is supported. Restart the BinkP listener after an authorized deployment and verify its effective installed path. See [downstream distribution and FileFix](Web-Sysop-Guide.md#downstream-file-distribution-and-filefix).

### Packet Port 1 — AX/IP

Turn on **Enable Amateur Radio Packet Mail** in **Station Setup → Enabled features**. Save your station callsign in **Station Setup → Packet identity**. Set the Port 1 listener ports and upstream MAP entries in **Ports & Radio → AX/IP & NET/ROM**. Choose the transport for each peer. For UDP, coordinate the port with the other station. For AX/TCP, configure complementary TCP-Master and TCP-Slave modes. Start with the documented defaults for dynamic admission, switching, and INP3 preference unless you intend to enable those features.

```sh
cd /var/www/wordpress/wp-content/plugins/anything-goes-bbs
sudo cp worker/cm-fido-axip.service /etc/systemd/system/cm-fido-axip.service
sudoedit /etc/systemd/system/cm-fido-axip.service
```

Set `WP_SERVER_NAME`, the PHP and worker paths in `ExecStart`, and the service account. The supplied unit uses `RuntimeDirectory=cm-fido-port1`, mode `0700`, and sets `CM_FIDO_PORT1_TERMINAL_SOCKET=/run/cm-fido-port1/terminal.sock` for the terminal bridge.

Port 1 now starts a supervised PHP receiver for each active FBB peer. Install the worker files together. The CLI account needs `proc_open`, `proc_get_status`, `proc_terminate`, `proc_close`, readable WordPress files and enough database connections for the parent, up to 32 receivers, one configuration reader and up to four scheduled message readers. Allow additional resources for the web application and DNS processes. PCNTL enables orderly SIGTERM and SIGINT handling. Check the startup log's `supervised_fbb` field. The diagnostic `--once` path runs in-process.

See [Port 1 configuration and restart behavior](AXIP-Persistence-and-Isolation.md#4-apply-saved-configuration-automatically) before enabling automatic service replacement. Check the private spool filesystem supports file and directory sync when using PHP 8.1 or newer.

For an explicit rollback, stop forwarding, review outstanding recovery records, and set `CM_FIDO_AXIP_FBB_CHILDREN=0` in the service environment before the next start. Never run two Port 1 workers on the same station. A child failure does not trigger an automatic switch to the in-process receiver. See [FBB IPC and recovery](FBB-IPC-Protocol.md).

For raw IPv4 MAPs only, confirm sockets support, then edit a systemd drop-in.

```sh
/usr/bin/php --ri sockets
sudo systemctl edit cm-fido-axip
```

```ini
[Service]
AmbientCapabilities=CAP_NET_RAW
CapabilityBoundingSet=CAP_NET_RAW
```

Keep the worker under its unprivileged account. The network path must carry IPv4 protocol 93 for raw AX/IP. For UDP and AX/TCP, see the [Port 1 transport notes](../README.md#amateur-radio-packet-udp-listener-ax25-links-and-netrom-routes).

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-axip
sudo systemctl status cm-fido-axip --no-pager
sudo journalctl -u cm-fido-axip -n 50 --no-pager
```

### Optional NET/ROM over KISS

In **Ports & Radio → Radio ports**, edit the TCP KISS card. Set a nonzero **QUALITY** and enter up to eight same-channel **NET/ROM neighbours**. PACLEN must be at least 40. Apply the settings by restarting the KISS worker when idle. Listen only suspends NET/ROM link traffic.

**Maximum learned routes per NODES table** defaults to 25 and accepts 0–25. The home station identity is in the header of every directed update. A cap of zero sends that header alone. The worker applies split horizon before selecting learned routes by descending quality. It submits at most one fragment per port every 15 seconds, with at least 30 minutes between tables to each neighbour. Large configurations extend the interval. The learned table and AX/IP are independent of this advertisement cap.

View learned routes and the next schedule in the live KISS card. `CONNECT port callsign` can use a learned route from that port's table. Transit stays within the KISS channel and respects direct terminal and FBB link ownership. Use the existing FBB Connect script for scheduled direct mailbox forwarding.

### Optional AX.25 YAPP downloads

Enable the file catalog, publish a small test file in a readable area with downloads enabled, and open **Mail & Forwarding → Forwarding partners → Link bit rates, YAPP and trace capture**. Set the port's effective bit rate, byte limit and estimated airtime limit. Enable YAPP for the intended AX/IP, TCP KISS or BPQtoAGW port. Restart the KISS worker when idle to open the optional inbound listener. KISS and BPQtoAGW callers connect to the station's NODECALL on that channel. AX/IP callers use the existing interactive admission and login settings.

On the test link, sign in as an approved caller and use `FILES` then `GET <id> YAPP`. Test with a compatible receiver, including a canceled transfer and a resumed download. Check the resulting bytes and receipt. Listen Only suspends KISS caller sessions, and automatic forwarding retains ownership of links already in use.

### Optional BPQ IPv4 gateway on Port 1

The **BPQ IPv4 gateway** card in **Anything Goes BBS → Ports & Radio → IP gateway** is off by default and saves independently. Port 1 AX/IP, NET/ROM, and packet applications work independently of the gateway.

This Linux gateway carries IPv4 in direct AX.25 UI frames with PID `0xCC` over enabled Port 1 **Raw IP** MAPs. Configure one local IPv4 host address and one remote IPv4 host address plus MAP callsign per line. Use ordinary IPv4 addresses without CIDR suffixes on the card. Each peer must have a reciprocal static neighbor for the local address using Anything Goes BBS's node callsign. In LinBPQ this is `ARP <FIDO-IP> <FIDO-NODECALL> <BPQ-AXIP-PORT> D` in its `IPGATEWAY` block. The BPQ port number is local to that node. Use one local host address and individual host routes for this setup. The initial gateway accepts unfragmented IPv4 datagrams with a 20-byte header up to 256 bytes.

The gateway requires Linux CLI PHP with the FFI extension, permission to use `FFI::cdef()`, and access to `/dev/net/tun`. PHP's `ffi.enable=preload` setting permits this in CLI PHP. Check the INI loaded by the PHP executable in the AX/IP unit. FFI is needed only by this optional gateway and can remain disabled for the WordPress web runtime. Create a persistent TUN owned by the effective AX/IP service user. Substitute the agreed addresses and effective user in these Linux setup commands.

```sh
sudo ip tuntap add dev cmfidoip mode tun user <AXIP-SERVICE-USER>
sudo ip link set dev cmfidoip mtu 256 up
sudo ip address add <FIDO-IP>/32 dev cmfidoip
sudo ip route add <REMOTE-IP>/32 dev cmfidoip src <FIDO-IP>
```

Keep the outer AX/IP MAP endpoint reachable via its existing network interface. Add one TUN route per configured inner neighbor. The gateway's inbound destination and outbound source are limited to the configured local host address. The Linux host firewall controls which local services are reachable through `cmfidoip`.

Save the card and restart `cm-fido-axip` to load the settings. Look for `ipv4_gateway_ready` in the AX/IP log. If the interface cannot be attached or CLI FFI is unavailable, AX/IP logs `ipv4_gateway_start_failed` with the reason and continues its packet services. A runtime TUN read failure logs `ipv4_gateway_tun_closed` and also leaves Port 1 running. Verify the round trip with a small ICMP Echo Request and matching Echo Reply on both ends. For rollback, uncheck the gateway, restart the AX/IP worker, and delete the dedicated interface with `sudo ip tuntap del dev cmfidoip mode tun`. Linux removes the routes attached to that interface.

### Packet Port 2 — Telnet and BPQTermTCP

Terminal email verification and password recovery run in a separate PHP process with a 30-second deadline. WordPress mail plugins can supply SMTP or handle the message directly. On Linux, the code sender checks for `NoNewPrivileges=yes` and assumes the restriction is active if process status is unreadable. Under that restriction it routes PHP mail, sendmail and qmail through IPv4 loopback SMTP at `127.0.0.1:25` without authentication or TLS. The local MTA must accept submission from loopback and handle onward delivery. Keep `NoNewPrivileges=yes` and the existing mail queue permissions. The sender does not retry via sendmail on failure. This setting applies only to terminal account codes and is independent of caller Internet mail permissions.

In **Ports & Radio → Telnet & SSH**, save **TCPPORT** and **FBBPORT**. Set **MAXSESSIONS** under **Anything Goes BBS → Station Setup → Terminal preferences**. Typical values are 8010 for Telnet and 8011 for BPQTermTCP. Set **FBBPORT** to `0` to disable that listener. Monitoring uses Port 1 data when `cm-fido-axip` is running.

```sh
cd /var/www/wordpress/wp-content/plugins/anything-goes-bbs
sudo cp worker/cm-fido-telnet.service /etc/systemd/system/cm-fido-telnet.service
sudoedit /etc/systemd/system/cm-fido-telnet.service
```

Set `WP_ROOT` to the directory containing `wp-load.php`, set `WP_SERVER_NAME`, and update `ExecStart` for your PHP and worker paths. Use the Port 1 service account for shared state and the terminal bridge. The example bind address is all IPv4 interfaces. To limit the listener to a specific address, set `CM_FIDO_TELNET_BIND` in the unit environment. Telnet and BPQTermTCP transmit credentials without encryption.

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-telnet
sudo systemctl status cm-fido-telnet --no-pager
sudo journalctl -u cm-fido-telnet -n 50 --no-pager
telnet 127.0.0.1 8010
```

Use the configured address and port for the connection check. Sign in, enter `?`, then `BYE`. For BPQTermTCP use a compatible client pointed at FBBPORT. See the [Terminal User Guide](Terminal-User-Guide.md) for commands and account requirements.

Under **Anything Goes BBS → Station Setup → Terminal preferences → ANSI menu colors**, choose separate terminal colors for menu text, the selected item, information and headings, and navigation and footer text. The default selection uses reverse video. A custom selection color uses underlined text. Save Terminal Settings and reconnect after the worker picks up the new palette.

### Optional ANSI Telnet login

In **Anything Goes BBS → Station Setup → Terminal preferences → ANSI login screen**, the bundled 80×25 login is available without an upload when enabled (existing explicit disabled settings remain disabled). Optionally upload a CP437 `.ANS` file up to 32 KiB, enable the screen, and save. Clearing the upload restores the bundled login and its fixed prompt positions. Uploaded artwork is stored with the WordPress settings and survives plugin upgrades. Use an 80×25 layout and leave space from each prompt column to the right edge. Set the one-based row and column of **Login**, **Password**, and the **NEW hint**. Login and Password can share a row. Use a separate row for the NEW hint, which appears only when terminal applications are enabled.

The worker allows standard ANSI graphics and cursor positioning and strips SAUCE trailers. It gives Telnet negotiation about one second to finish. A non-ANSI client, a session that cannot negotiate the required mode, or a window smaller than 80×25 gets the plain login prompt. A caller entering `NEW` proceeds to the normal in-terminal signup. Reconnect after the worker picks up the new screen.

### Optional custom terminal screens

Open **Anything Goes BBS → Station Setup → Terminal screen editor** to configure the built-in terminal menu registry and dynamic area/door screens independently. Bundled artwork is enabled by default for compatible graphical sessions, with no upload required. Use the global enable and each screen checkbox to turn artwork off and restore the original layout. Existing uploaded login artwork remains under Terminal Settings. Artwork is optional for non-RF ANSI graphical sessions only. DISPLAY ANSI uses CP437 on compatible classic Telnet clients and UTF-8 on SSH, browser, and XTERM/VT220 Telnet clients; DISPLAY TEXT restores native commands. Normal help mode redraws the menu after display changes. Expert callers can open artwork with MENU without receiving automatic menus. Text-mode customization is separate for the legacy Node and Files cards. Upload CP437 artwork (80×25, 32 KiB), reserve the live entry rectangle, navigation row and prompt, and use the saved-layout preview. Use `{BBS_NAME:30}` and `{CALLER_NAME:20}` for configured station and authenticated caller values. Per-screen import/export validates the same fields as a regular save. See [custom screen settings](Web-Sysop-Guide.md#custom-node-and-files-screens) for the complete menu list, tokens, and fallbacks. The optional menu tree editor starts disabled; add menus, drag links/actions between menus and assign ordered caller profiles before enabling. The interactive **Edit ANSI artwork** button builds static CP437 menu art in the administration interface; Apply then Save screen. No additional runtime package or schema change is required.

### Optional SSH terminal access

On a Debian-style systemd host, install OpenSSH Server and first configure `cm-fido-telnet`. Save **SSHPRT** in the Port 2 settings. Supply the operator's **public key** or an authorized-keys file. The script configures the dedicated menu-only SSH service, installs its local Port 2 bridge, and starts it. Preserve the complete key list when replacing that file. See the [SSH setup and key mapping notes](../README.md#enable-ssh-on-port-2).

```sh
cd /var/www/wordpress/wp-content/plugins/anything-goes-bbs
sudo WP_ROOT=/var/www/wordpress WP_SERVER_NAME=example.com \
  sh worker/setup-cm-fido-ssh.sh /path/to/operator.pub
sudo systemctl status cm-fido-ssh cm-fido-telnet --no-pager
sudo journalctl -u cm-fido-ssh -u cm-fido-telnet -n 50 --no-pager
```

From a client with the matching private key, run `ssh -p 8022 cm-fido-terminal@example.com`, substituting your saved SSH port and hostname.

### Optional Web Terminal

1. In **Anything Goes BBS → Station Setup → Terminal preferences**, enable **Web Terminal** and save. The default BBS home displays the **Terminal** tile for signed-in WordPress users with approved linked packet profiles. For a custom BBS home page, add a link to `/cm-fido/terminal/` that opens in a new tab.
2. On Debian or Ubuntu with Apache, find the site's HTTPS virtual host and enable WebSocket proxy support.

   ```bash
   sudo apache2ctl -S
   sudo a2enmod proxy proxy_http proxy_wstunnel
   ```

3. Open the configuration file shown for your site's port `443` virtual host with `sudoedit`. Add the following line inside its existing `<VirtualHost …:443>` block, before any catch-all `ProxyPass` rule.

   ```apache
   ProxyPass "/cm-fido/terminal/socket/" "ws://127.0.0.1:8024/cm-fido/terminal/socket/"
   ```

   Keep this proxy path when changing the BBS URL Slug. The public terminal page uses the new slug and opens its socket through this fixed endpoint.

   For WordPress installed under a URL subdirectory, include that prefix in both paths. If you set `CM_FIDO_WEB_TERMINAL_PORT` in the worker's systemd environment, use the same port in the proxy target and listener check. Preserve the browser's `Origin` and `Cookie` headers and ensure WordPress recognizes the site as HTTPS.

4. Validate and reload Apache, then check the listener after the worker picks up the Web Terminal setting.

   ```bash
   sudo apache2ctl configtest && sudo systemctl reload apache2
   sudo systemctl restart cm-fido-telnet
   sudo ss -ltnp 'sport = :8024'
   ```

   The listener should appear on `127.0.0.1:8024` and shares Port 2's **MAXSESSIONS**. Keep it bound to loopback. No firewall change is needed for this port.

5. Sign in with an approved linked packet profile, then open **Terminal** from `/cm-fido/` or visit `/cm-fido/terminal/` directly. The terminal should display **Connected** and the local node prompt. Use **Disconnect**, `BYE`, or close the tab to release the session.

If the page opens but the terminal fails to connect, check the worker journal and the Apache error log. If the virtual host defines a separate `ErrorLog`, use that file. Enable Port 2 logging for worker listener startup and terminal lifecycle events.

```bash
sudo journalctl -u cm-fido-telnet -n 50 --no-pager
sudo tail -n 50 /var/log/apache2/error.log
```

## 4. Open the required network paths and verify

Open only the listeners you intend to reach. Apply the equivalent filter on your host and at any provider firewall or router. For example, on a UFW host where you intend to accept public BinkP and a Port 1 UDP listener at 10093:

```sh
sudo ufw allow 24554/tcp
sudo ufw allow 10093/udp
sudo ss -ltnup
```

For AX/TCP Slave, allow the configured **local TCP** listener port from the intended peer. A TCP-Master row initiates the connection to the configured remote port. If you make terminal listeners reachable remotely, allow only the intended TCP ports and sources. For raw IPv4, use the firewall's protocol-number rule for 93.

Check the service journal and confirm the configured listener addresses and ports. Use a cooperating peer to confirm BinkP traffic and Port 1 links.

```sh
sudo tail -n 30 /var/lib/cm-fido/handshakes.jsonl
sudo tail -n 30 /var/lib/cm-fido-packet/axip.jsonl
```

### Order workers after the local database

The AX/IP, BinkP, KISS, NNTP, and Telnet templates order startup after local
MariaDB or MySQL when systemd starts or restarts them together. If those
workers have existing installed unit files, add the ordering as a drop-in.
For a local MariaDB host, first review the active units and their drop-ins
with `systemctl cat` and verify that `ExecStart` points to the deployed plugin.
Then apply the ordering to the installed workers:

```bash
for worker in axip binkp kiss nntp telnet; do
    unit="cm-fido-${worker}.service"
    [ "$(systemctl show "$unit" -p LoadState --value)" = loaded ] || continue
    directory="/etc/systemd/system/${unit}.d"
    sudo install -d -m 0755 "$directory"
    printf '[Unit]\nAfter=mariadb.service\n' |
        sudo tee "$directory/20-fido-database-order.conf" >/dev/null
done
sudo systemctl daemon-reload
```

Use `mysql.service` in the drop-in if that is your local database unit.
The reload applies the ordering for future jobs without restarting services.
Deploy the updated plugin files too. A failed WordPress startup now returns
a failure status so `Restart=on-failure` can retry after a temporary database
outage. Intentional exits after a successful WordPress load keep their
existing status.

### Check worker and host status

Open **Anything Goes BBS → Dashboard → Worker status** to see local Anything Goes BBS service states,
automatic restarts, process start times, timer triggers, system uptime, and
filesystem capacity. Times use the WordPress site time zone. The screen
uses read-only systemd queries without sudo. It can show host information
even if the system bus or PHP process execution is unavailable to WordPress.
Timer scheduling details require systemd's JSON timer listing. A linked WordPress sysop can also enter `SYSOP WORKERS` in a text or ANSI terminal, or choose **Sysop → Worker status** in the ANSI menu. On the Linux host, use [`scripts/fido-worker-status.sh`](../scripts/fido-worker-status.sh).

## 5. Restart services after configuration changes

Save the settings in WordPress first. Restart only the installed services that use the changed settings.

| Configuration change | What to restart |
| --- | --- |
| **Station Setup → Station identity** — local FTN AKAs, BinkP port, BinkP files per session, inbound directory, BBS or sysop identity shown in the BinkP greeting, inbound authentication policy, or peer credentials used by the listener | `cm-fido-binkp`. The listener loads these values at startup. A port specified in its unit overrides the WordPress port. |
| **Station Setup → Station identity** — scheduled poll interval, outbound netmail routes, nodelist updates, recipient mappings, BBS home page, or BBS URL Slug | No listener restart for these settings alone. WordPress uses them during requests or scheduled work. If the same save also changes inbound peer credentials, restart BinkP as above. |
| **Ports & Radio → IP gateway** | `cm-fido-axip`. The gateway card loads at startup. |
| **Ports & Radio → AX/IP & NET/ROM** — Port 1 listener ports, MAPs, NET/ROM or INP3 options, AX.25 timers, or raw-IP settings | Check **Anything Goes BBS → Maintenance & Recovery → FBB recovery**. The worker can rebind UDP and apply eligible MAP changes after draining. If restart_required appears, restart `cm-fido-axip` when idle. If you also change a port name or heard setting displayed by the terminals, restart `cm-fido-telnet` as well. |
| **Station Setup → Packet identity** — station callsign, alias, welcome or information text. **Ports & Radio** — port labels or Port 1 MHEARD. **Station Setup → Terminal preferences** — Port 2 MHEARD | Both `cm-fido-axip` and `cm-fido-telnet` if installed. They each load settings for their terminal entry points. |
| **Ports & Radio → Radio ports** — radio port cards, including Listen only and modem parameter settings | Live restrictions apply on refresh. Restart `cm-fido-kiss` to fully apply KISS or BPQtoAGW changes, or `cm-fido-vara` for VARA HF. |
| **Ports & Radio → Radio ports** — JS8 card added, enabled, renumbered, or moved to a different API endpoint, or **Station Setup → Packet identity** NODECALL changed | Restart `cm-fido-js8`. The worker opens its ports and loads its local callsign at startup. |
| **Ports & Radio → Radio ports** — JS8 Listen only, heartbeat timer, response ownership, cross-callsign and relay blacklists, auto replies, station info/status, or activity retention | No restart. The JS8 worker rereads these fields for ports it already opened. |
| **Ports & Radio → Telnet & SSH** — Port 2 **TCPPORT** and **FBBPORT** | The running Telnet worker checks for changes every 10 seconds. It keeps existing listeners if a new bind fails. |
| **Station Setup → Terminal preferences** or **Station Setup → Terminal screen editor** | The Telnet worker reloads settings on the same schedule. Reconnect for per-session settings or redraw the menu after a custom screen change. Restart the worker when deploying updated PHP code. |
| **Content & Services → File areas** — BinkP file-feed mappings, auto-create, ZIP prefix, or TIC password | Restart `cm-fido-binkp` when idle so the listener uses the saved feed settings. Scheduled polls read settings when they run. Queuing a hatch or approving a caller file does not require a restart. |
| **Content & Services → Packet chat** — Packet Chat enabled or direct BBS or Chat destination callsigns | Restart `cm-fido-axip` and `cm-fido-telnet` where installed. Reconnect existing SSH terminal sessions. WordPress applies the chat setting on the next request. |
| **Content & Services → Packet chat** — BPQ Chat link mode, alias, peer list, or public map reporting | Restart `cm-fido-axip`. |
| **Ports & Radio → Telnet & SSH** — **SSHPRT** | Re-run `setup-cm-fido-ssh.sh` without a key file after saving the port. It regenerates the dedicated SSH configuration and restarts both `cm-fido-telnet` and `cm-fido-ssh`. |
| **Mail & Forwarding → Forwarding partners** — partner routing, NET/ROM mailbox mode, or schedules | AX/IP checks about every ten seconds. KISS and VARA check about once a minute. If the worker continues to use old settings, restart `cm-fido-axip` when Port 1 is idle so it reloads the saved values. |
| **Mail & Forwarding → Echomail areas** or **Users & Security → Caller directory** — area or moderation settings, callsign approvals, and user permissions | No listener restart for routine edits. Reconnect a terminal session after changing its account link or sign-in identity. |

### Verify mailbox negotiation after upgrading

On the new AX/IP worker invocation, look for `packet_fbb_outbound_mailbox_ready` with a local SID beginning `[ANYGO-0.6.1-`. Typical `proposal_format` values are `FA` for B1 and `FC` for B2. An AX.25 link-up shows that the transport is connected. A subsequent `packet_fbb_reverse_fq_received` shows that the peer ended its reverse-poll turn. Look for `packet_fbb_inbound_message_committed` to verify that a received message was stored.

### AX/IP efficiency rollback switches

The [AX/IP rollback guide](AXIP-Rollback.md) lists the systemd switches for
batched queue lookup, queued retry backoff, and independent NODES pacing.

When turning **Enable Amateur Radio Packet Mail** off, stop and disable the installed packet services, including `cm-fido-ssh` if configured. When turning it back on, save the packet configuration and use `systemctl enable --now` for the services you use, as shown above.

For example, after saving a shared packet station change:

```sh
sudo systemctl restart cm-fido-axip cm-fido-telnet
sudo systemctl status cm-fido-axip cm-fido-telnet --no-pager
```

A Port 2 restart closes active menu sessions. A Port 1 restart drops its live links. After changing a systemd unit or drop-in, run `sudo systemctl daemon-reload` before restarting that service. After installing updated plugin code, restart the installed PHP workers that use it so they load the new files.

To restart all installed Anything Goes BBS workers after deploying a build, run the helper
from the repository checkout:

```sh
/home/cmolnar/code/cm_fido/scripts/fido-worker-restart.sh
```

It discovers worker units from the service templates in the checkout, skips
uninstalled or masked units, and shows the status of every worker it tried to
restart. The script runs from the Git checkout because release ZIPs exclude
the `scripts/` directory.

### Restart the AX/IP worker from the terminal

The Node sysop command `RESTART AXIP` uses the existing Port 1 request
queue and requires an approved linked WordPress account with administrator
permissions. Enable **Allow terminal AX/IP restart** in **Ports & Radio → AX/IP & NET/ROM** and save Port 1. The checkbox defaults to off. The worker checks the saved setting before accepting a restart. It waits up to 30 seconds for forwarding to be idle.
All Port 1 links close when the worker restarts. Use a separate Telnet
or browser terminal if you want to remain connected and check
`SYSOP STATUS` after the restart.

New AX/IP service templates include the required settings. For an
existing installation, use `sudo systemctl edit cm-fido-axip.service`
to add the following alongside existing overrides:

```ini
[Service]
Environment=CM_FIDO_AXIP_SELF_RESTART=1
SuccessExitStatus=75
RestartForceExitStatus=75
```

Run `sudo systemctl daemon-reload` and restart `cm-fido-axip` once from
the shell after deploying. Restart the Telnet worker after installing
the new terminal code if you use Telnet, SSH, or the browser terminal.
Check `SYSOP STATUS` for the new listener and use the systemd journal
to diagnose startup issues. This command operates on AX/IP only.

## 6. Set up Packet Chat

### Enable local web and terminal chat

1. In **Anything Goes BBS → Station Setup → Enabled features**, enable **Amateur Radio Packet Mail** if it is off.
2. In **Anything Goes BBS → Content & Services → Packet chat**, select **Enable Packet Chat** and save. Chat is off by default. The web page and terminal use the same conversations and online user list.
3. Restart the installed packet workers using the [restart table](#5-restart-services-after-configuration-changes). Chat uses the existing workers and WordPress.
4. Sign in to WordPress and open **Packet Station → Communications → Chat** at `/cm-fido/packet/chat/`. At the node prompt, sign in with credentials accepted by the terminal and enter `CHAT`. Both open **General** by default.

Any signed-in WordPress user can use local web chat. A user with an approved linked packet profile is displayed by callsign. Other WordPress users are displayed by name with a **Web** label. A terminal user can sign in with an accepted imported BPQ account or a linked WordPress account.

### Optional direct Port 1 application callsigns

The default application slots are **1 for BBS** and **2 for Chat**. Set **BBS destination** and **Chat destination** to distinct callsigns, such as `KO4YAW-1` and `KO4YAW-2`, and keep both distinct from the station's `NODECALL`. The destination callsign is configured separately from the application slot. A connection to either destination prompts for the terminal login before opening that application. Leave a destination blank if you only want access through the node prompt or the web page.

### Optional Convers peer links

In **Content & Services → Packet chat**, enable Packet Chat and set a unique **Convers host** of up to ten characters. Enter one outbound `host port` per line under **Convers peers**, and one `channel topic` mapping per line under **Convers channel mappings**. Channels must be 0–32767 and mappings must be one-to-one. Enable Convers and save. The worker uses uncompressed JNOS-style host links; coordinate endpoints with the peer sysop. Configure topology without redundant paths to the same Convers hosts; the worker disconnects a duplicate remote host route.

Copy `worker/cm-fido-convers.service` to the systemd configuration directory, edit `WP_ROOT`, `WP_SERVER_NAME`, and the installed plugin path for your installation, then enable and start the service when authorized. `/P` or **Chat links** shows worker and peer status; `journalctl -u cm-fido-convers.service` shows failures. Restart the Convers worker after changing its settings. If the optional BPQ bridge setting changes, also restart the AX/IP worker so it reads the new setting. Add the Convers unit to the installed worker-update restart helper when updating that helper.

**Bridge Convers and BPQ Chat** is separately disabled by default. Enable it only for intended mappings and coordinated network topology. A ten-minute recent-message fingerprint suppresses reflected copies, which can also suppress identical repeated traffic during that interval; it cannot guarantee loop prevention for all external topologies. Directed messages require an unambiguous online identity. Convers host records have a 255-byte limit; message bodies over 200 bytes are not forwarded to Convers and are reported in the worker journal. The implementation targets JNOS 2.0k wire records; actual peer interoperability must be verified.

### Optional BPQ Chat peer link

1. Configure **Chat destination** and **Chat alias** and select **Link to BPQ Chat**.
2. Add an enabled Port 1 MAP for the remote **Chat application callsign** and its transport endpoint. Under **Chat link peers**, enter that callsign followed by **OUT** if this station initiates the link, **IN** if the remote station initiates, or **BOTH** to accept inbound and retry outbound on one peer entry. A direct `BOTH` peer uses its MAP and needs no Anything Goes BBS connect script. `BOTH` also supports explicit `DIGI` paths. `VIA` scripts and native `NETROM` paths use `OUT`.
3. On the LinBPQ side, list this station's chat alias and Chat destination as `ALIAS:CALLSIGN` under **Other Chat Nodes**. Configure its AX/IP path back to the local Chat destination. The initiating side opens a direct AX.25 connection to the other side's Chat application. If a LinBPQ connect script contains spaces and is edited directly in `chatconfig.cfg`, end the quoted entry with literal `\r\n`. This preserves the full command at startup, for example `YAWCHT:KO4YAW-4|C 1 KO4YAW-4\r\n`. Up to eight configured peers can link simultaneously. Each **OUT** entry is an independent connection. Arrange the BPQ Chat links as a tree, with a single path between chat nodes.
4. Save and restart `cm-fido-axip`. Use `/P` in Chat or **Chat links** on the web Chat page to inspect peer state. In the Port 1 log, look for `bpq_chat_stage` and `bpq_chat_link_ready`. Use `bpq_chat_link_closed` and `bpq_chat_peer_missing_map` when diagnosing a link that fails to open or stay up.

Users with authenticated packet callsigns can exchange topic messages through a linked BPQ network. Web users without a packet callsign stay local. Topic messages are relayed to the other linked peers, and direct messages are routed only to the peer serving the recipient. A peer disconnect removes the presence learned through that peer while the other links stay active. An allowlisted peer uses the Chat destination for the link protocol and can log in as a terminal user through the normal node destination.

For a routed Chat peer, put one of these forms under **Chat link peers**. Use the remote Chat application callsign in the first column.

| Entry | Path |
| --- | --- |
| `N0CHT-4 OUT VIA N0HOP-7\|C 1 N0DST-7\|CHAT` | Open AX.25 to the first-hop node and send the configured commands in order. The port in a command is the port on that node. The final application must return a BPQ Chat SID. |
| `N0CHT-4 OUT NETROM N0HOP-7` | Open an outbound NET/ROM application circuit through an AX.25 neighbor that can route to the Chat callsign. |
| `N0CHT-4 OUT DIGI N0DIG-1,N0DIG-2` | Send an AX.25 connection with an explicit digipeater path. Use `IN DIGI` to accept an inbound circuit with the configured reverse path. |

Enable a MAP for the first hop named after `VIA`, `NETROM`, or `DIGI`. A direct peer continues to use an enabled MAP for its own Chat callsign. Connect scripts support `C`, `CONNECT`, and `CHAT` and use the remote connect response to advance. Each peer needs a distinct on-wire AX.25 source callsign for dispatch. Keep peer links arranged as a tree. Save the settings and restart AX/IP to load the routes.

## Terminal doors and caller accounts

### Terminal door catalog

Use **Anything Goes BBS → Content & Services → Doors** to add a door or expand an existing
card to edit, disable, or remove it. Each door has a display name, time limit,
and one terminal mode: **ANSI only**, **Text only**, or **ANSI and text**.
Removing a card removes it from the terminal menu and keeps the game's saved
data. An empty catalog stays empty. Existing Usurper settings become the
first card and retain the existing game database.

Enabled doors appear under **Games** in the web manual and in `HELP GAME` at the Node prompt. Use **Public game help** to add up to 500 characters of plain-text rules or controls to an individual guide. Anyone who can read the manual can see this text. Keep credentials, server paths and private details out of it. The directory uses the same short names as the launcher. Signal Fleet remains available independently of the external door catalog.

Set **Game short name** to a unique command such as `RACE-1`. Callers enter `GAME RACE-1` to launch the door and `HELP GAME RACE-1` for its guide. Names are case-insensitive and allow 1–32 letters (A–Z), digits and hyphens. Start with a letter or digit and avoid numbers alone. Signal Fleet and its commands are reserved. Disabled cards keep their saved names.

Leave the field blank to generate a name from the display name. Existing cards receive defaults automatically. Duplicate generated names get a numeric suffix. Saving the catalog stores the names so editing a title keeps its command. Short names do not change door IDs, launcher paths or saved games. `TICTACTOE` and `USURPER` remain shortcuts for the corresponding enabled games even if you assign custom names.

For additional games, install a native program or a launcher for a standard-I/O
game in its own subdirectory under `/opt/cm-fido/doors`. The executable and
its parent directories must be root-owned and must not be writable by the
group or other users. The launcher's working directory is the executable's
directory. Anything Goes BBS passes the configured arguments directly to the program
without shell expansion. Choose a program that accepts piped terminal input
and output and handles its own prompts and input echo.

The worker launches doors without an intermediate shell or PTY, and drops interrupt, EOF, suspend, quit, flow-control and other non-game control bytes before the child receives them (including Ctrl+C, Ctrl+D, Ctrl+Z and Ctrl+\\). Ordinary text, Enter, Backspace, Delete, Tab, Escape and navigation sequences remain available. Telnet interrupt/break/abort-output commands do not interrupt a door. The dedicated SSH bridge disables terminal-generated signals and software flow control during the interactive session and restores the original terminal settings when it exits; reconnect after updating.

**Security boundary:** The input filter is not an operating-system sandbox. Never enable a program, script, emulator or launcher that can invoke a command interpreter, enter a debugger, expose host files, or leave a caller at an operating-system prompt. Root ownership and argument-vector invocation alone do not prevent a door's own shell escape. Keep known unsafe doors disabled. Verify every enabled third-party door using an isolated test account: ordinary keys, control keys, game exit, disconnect, timeout and failed launch must never expose a shell. If shell access is possible, disable that door rather than relying on keyboard filtering. No additional runtime packages are required for this input hardening.

In the door card, select **Standard I/O with DOOR32.SYS** and set the program
path relative to the installation directory, for example `mygame/play`.
Set the game's encoding and JSON argument array. For example,
`["--dropfile", "{dropfile}", "--data", "{state}", "--display", "{mode}"]`
passes the private DOOR32.SYS path, the door's private state directory, and
`ansi` or `text`. Use the options accepted by the installed program.
Anything Goes BBS creates new per-door directories under `/var/lib/cm-fido-doors`.
Make that parent writable by the Telnet worker.

```bash
sudo install -d -o www-data -g www-data -m 0750 /var/lib/cm-fido-doors
```

### Optional browser access for other native doors

The **Games** button appears on standard and custom BBS home pages for approved callers. Signal Fleet runs directly in WordPress. Other enabled games show their Telnet or SSH commands when browser play is unavailable. For direct browser launch, enable HTTPS Web Terminal and configure browser access on each eligible card. Deploy the matching Port 2 Telnet worker with the plugin and restart it after updating. The selected door travels in a single-use terminal ticket. A text-only or ANSI-only door uses its required display mode for the session without overwriting the caller’s stored preference.

With the browser terminal enabled, select **Enabled**, **Browser Door Access** and **Confirm this native door is suitable for browser keyboard/ANSI operation** only for a trusted standard-I/O or Usurper native program. Confirm its safe exit and lack of shell escape before enabling. The browser general door mode supports an 80×25 cursor-addressed ANSI subset and ordinary keyboard/navigation input. It does not provide a PTY, DOS emulator, arbitrary shell, full terminal emulation or binary file transfer. Test display, input, owner isolation, timeout, revocation and disconnect cleanup on a controlled account. Changed launcher configuration clears a prior confirmation; re-confirm after review. Existing Tic-Tac-Toe cards retain their separate browser behavior.

### Signal Fleet door

The plugin ZIP installs the game, command handlers, web interface and stylesheet together in `wp-content/plugins/anything-goes-bbs/doors/signal-fleet/`. WordPress loads this built-in door directly. No separate launcher or copy under `/opt/cm-fido/doors` is needed. Matches remain in the WordPress database. After an update, check that **Games → Play Signal Fleet** opens a styled lobby and that `GAME MINE` shows the same matches for the same caller. See the [Signal Fleet caller guide](Terminal-User-Guide.md#signal-fleet) for play and JS8 opt-in.

### Tic-Tac-Toe door

For browser play, enable **Browser Door Access** on the existing Tic-Tac-Toe card in **Door Settings** and save it. The browser uses the same launcher and match state as Telnet and SSH. Both **Enabled** and **Browser Door Access** must be checked. The browser terminal must already be enabled and working.

The bundled game runs on the same PHP CLI as the Telnet worker. To install
it, run the following from the plugin directory or a repository checkout:

```bash
sudo install -d -o root -g root -m 0755 /opt/cm-fido/doors/tic-tac-toe
sudo install -o root -g root -m 0755 doors/tic-tac-toe/play.php /opt/cm-fido/doors/tic-tac-toe/
sudo install -o root -g root -m 0644 doors/tic-tac-toe/matches.php /opt/cm-fido/doors/tic-tac-toe/
sudo install -d -o www-data -g www-data -m 0750 /var/lib/cm-fido-doors
```

Add and enable a **Door Settings** card with these values:

| Field | Value |
| --- | --- |
| Display name | Tic-Tac-Toe |
| Executable path | `tic-tac-toe/play.php` |
| Launcher | Standard I/O with DOOR32.SYS |
| Terminal mode | ANSI and text |
| Standard I/O encoding | UTF-8 |
| Standard I/O arguments | `["{mode}", "{state}"]` |

Choose **1** to play the computer or **2** to queue for another caller. Two
separate terminal logins must enter the same door and select **2** to play
each other. Clear the queue by pressing **M** for the game menu or **Q** to
quit. A disconnected caller is released from play after about 20 seconds.
For computer-only play, omit the state argument and use `["{mode}"]`.
Saved door settings reload automatically.

### Usurper Reborn door

Unpack the upstream Linux release so the executable is
`/opt/cm-fido/doors/usurper-reborn/UsurperReborn`. Keep the executable and
bundled files owned by root and make the executable readable and executable
by the Telnet worker account. For the standard `www-data` service account:

```bash
sudo chmod 0755 /opt/cm-fido/doors/usurper-reborn/UsurperReborn
sudo install -d -o www-data -g www-data -m 0750 \
  /var/lib/cm-fido-doors/usurper-reborn \
  /opt/cm-fido/doors/usurper-reborn/logs
```

If a manual test created `logs/debug.log` as root, make that file writable
by the worker too. The game shares one SQLite database at
`/var/lib/cm-fido-doors/usurper-reborn/usurper_online.db`. Use a separate
database for standalone tests. Keep the state directory private to the
worker account. Back up the shared database as game data.

In **Anything Goes BBS → Content & Services → Doors**, enable **Usurper Reborn** and choose the
allowed display modes and maximum play time. The Telnet worker reloads these
settings for new door launches. After deploying the plugin code, restart
`cm-fido-telnet.service` once. The launcher accepts approved Telnet and SSH
callers and passes stable account-derived handles such as `wp-42` or
`packet-42`. Game passwords, email addresses, and real names are omitted.
The session drop file is generated per active door slot. The Usurper launcher supplies its own arguments and grants ordinary player access.

Usurper can also offer an in-game connection to an external online server.
Use Usurper's SysOp Console against the **live game database** to disable
that option if callers should stay in the local world.

### First-time terminal callers

In **Anything Goes BBS → Users & Security → First-time callers**, enable **Allow terminal applications**. The Telnet login prompt offers `NEW` and collects the application in the terminal. Interactive AX/IP offers the HTTPS form. Each application creates a terminal-native account with a separate username and a hashed password. The optional callsign is assigned at approval after checking existing packet identities and WordPress claims.

Set **Minimum password length** in the same section. The default is 8. New passwords use ASCII letters and digits only and need at least one uppercase letter, one lowercase letter, and one digit. Existing account passwords continue to work.

Review applications and local sysop messages under **Terminal callers**. Pending web callers can use **Contact Sysop** on the BBS home, and terminal callers can use `SP SYSOP`. Both use the same local mailbox. Linking an account preserves both logins and shares account permissions. Use **Send private reply** to respond in the caller’s local Personal Mail inbox. **Approve** enables normal FidoNet terminal features. **Reject** or **Revoke access** blocks the terminal login. Reload the terminal connection after installing the updated terminal worker. The first WordPress request applies the database upgrade.

## Public map reporting

In **Anything Goes BBS → Station Setup → Packet identity → Public map reporting**, **Report to BPQ Chat Map** and **Report to Packet Nodes** are independently enabled by default, including on existing installations with no saved preference. Clear either checkbox to opt out of that report, save, and restart `cm-fido-axip`.

- **BPQ Chat Map** uses the configured Chat destination callsign and sends AX.25 UI reports directly to `chatupdate.g8bpq.net` on UDP 81. Enable Packet Chat and set a Chat destination. Set `LOCATOR` for the map position. The Chat Map INFO report uses decimal latitude and longitude. A Maidenhead locator is converted to the center of its grid square. `MAPCOMMENT` becomes public popup text. The report also publishes configured Chat peer callsigns and their link status. A Port 1 MAP entry for the reporting server is unnecessary.
- **Packet Nodes** sends the node callsign, alias, location and software version to the UK Packet Network API. Set `LOCATOR` to a Maidenhead grid or latitude and longitude. Reports start after about two minutes and repeat every 15 minutes while Port 1 is running.

The AX/IP journal records `bpq_chat_map_sent` and `packet_nodes_map_dispatched` or their failure events. A send or dispatch confirms a local submission attempt. Check the public maps to verify publication.

The site operator verified that messages sent in both directions between the WordPress page and the terminal appear in the same order on both. That check covered local chat. For multi-peer verification, bring up two peer links, check for a ready event for each, and test topic messages and direct messages in both directions. Disconnect one peer and confirm the other link remains active and the disconnected branch disappears from chat presence.

## 7. Configure KISS ports

In **Anything Goes BBS → Ports & Radio → Radio ports**, add one card per logical port. Ports **1** and **2** are reserved. Choose any unused number from **3** through **255**. Gaps are allowed.

For the HF example, choose logical **Port 4**, enter a label and the Dire Wolf hostname, and set **TCPPORT** to `8100`. Use **CHANNEL** `2` for LinBPQ `CHANNEL=C` on an all-channel KISS listener. If that Dire Wolf TCP listener exposes only one radio channel and remaps it to wire channel zero, use **CHANNEL** `0`. Cards can share a hostname and TCP port when their wire channels differ.

Set the AX.25 link timers and window per port. **FRACK** and **RESPTIME** are in milliseconds. The KISS modem timing fields use 10 ms increments. Leave **Apply these KISS parameters on each connection** unchecked to use the values configured in Dire Wolf. MHEARD is a persistent logging requirement for every KISS port and has no off switch.

**Listen only** receives and logs frames on that logical port and suppresses all writes for its KISS channel, including parameter commands. Another enabled channel on the same TCP endpoint can still use its own settings. Listen only controls this worker. Other applications connected to Dire Wolf are configured separately.

### Use a BPQtoAGW listener

On the same radio port card, select **BPQtoAGW (AGWPE TCP)** under **Driver**.
Enter the modem server hostname, the TCP port of its AGWPE listener, and the
zero-based AGW radio port under **CHANNEL**. For example, use **TCPPORT**
`8000` if the server's AGWPE listener is configured there, and **CHANNEL** `0`
for its first radio port. Check the AGW channel independently of the KISS
channel. Use a listener that accepts connections without AGW sign-on.

Set modem transmit timing and channel access on the AGWPE server. The AX.25
timers and window, MHEARD, and **Listen only** work on the existing logical port.
In listen-only mode the worker subscribes to incoming raw frames and suppresses
outbound radio frames. KISS and BPQtoAGW cards can run in the same
`cm-fido-kiss.service`. Restart that service after saving the card and check
the card's connection status and fresh MHEARD traffic.

### Install the TCP KISS receive worker

The service uses the saved radio port cards, makes outbound TCP connections to KISS or AGWPE servers, and uses no inbound listener. Use a private network or VPN for a remote modem. Hostname lookups use the Linux system resolver through `/usr/bin/getent` and PHP `proc_open`. The worker resolves a hostname at startup and before each reconnect cycle. A healthy connection stays on its current address. The system resolver's DNS cache still applies.

From the installed plugin directory, copy the unit and set the service's WordPress path, site hostname, worker path, and service account.

```sh
sudo cp worker/cm-fido-kiss.service /etc/systemd/system/cm-fido-kiss.service
sudoedit /etc/systemd/system/cm-fido-kiss.service
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-kiss
sudo journalctl -u cm-fido-kiss -n 30 --no-pager
```

For a ready-to-run install, paste this script in a shell on the WordPress server. This example uses `/var/www/cmolnar.com`, `cmolnar.com`, `/usr/bin/php`, and the template's `www-data` account. Change the WordPress path and hostname for another site. Enable and save at least one KISS card first. The script preserves an existing unit and its drop-ins.

```bash
bash <<'BASH'
set -euo pipefail
cd /var/www/cmolnar.com
site=cmolnar.com
wp_root=$(pwd -P)
worker_dir="$wp_root/wp-content/plugins/anything-goes-bbs/worker"
unit=/etc/systemd/system/cm-fido-kiss.service

test -f "$wp_root/wp-load.php"
test -x /usr/bin/php
test -r "$worker_dir/cm-fido-kiss-worker.php"
test -r "$worker_dir/cm-fido-kiss.service"

if sudo test -e "$unit" || sudo test -L "$unit"; then
    printf '%s\n' "Using the existing $unit"
else
    sed -e "s|/var/www/wordpress|$wp_root|g" \
        -e "s|^Environment=WP_SERVER_NAME=example.com$|Environment=WP_SERVER_NAME=$site|" \
        "$worker_dir/cm-fido-kiss.service" | sudo tee "$unit" >/dev/null
fi

sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-kiss.service
sudo systemctl status cm-fido-kiss.service --no-pager
BASH
```

Review recent KISS worker events with `sudo journalctl -u cm-fido-kiss.service -n 50 --no-pager`, or follow live events with `sudo journalctl -u cm-fido-kiss.service -f`.

The unit creates `/var/lib/cm-fido-kiss` for the service account. Keep the worker and WordPress on accounts that can share read access to the status file. To relocate state, define `CM_FIDO_KISS_STATE_DIR` in `wp-config.php` and provide a writable directory outside the web root. The command-line `--state-dir` override is for running a standalone worker when a separate state path is needed.

Open the port card for the current connection state and resolved address, or read `/var/lib/cm-fido-kiss/status.json`. Frame counters start at worker startup. Each logical port has its own append-only `mheard-port-<port>.jsonl` file with UTC timestamps, source and destination callsigns, and digipeater path. The history survives worker restarts and follows the shared log retention settings. The worker receives AX.25 and can send standard KISS parameter commands on eligible channels. The status file also lists active direct AX.25 links and their outstanding and queued frames. KISS digipeating and unconnected UI transmission are available as separate opt-ins. Mail For can trigger a direct reverse-mail pickup over KISS. Scheduled forwarding uses direct RF connections. See [KISS operations and recovery](reference/kiss.md) for setup, live restrictions and spool handling.

### Direct AX.25 on KISS ports

Each enabled KISS port with **Listen only** off uses the configured **NODECALL** and its own modulo-8 link engine. The engine uses the card's **PACLEN**, **MAXFRAME**, **FRACK**, **RESPTIME**, and **RETRIES**. AX.25 timers use a monotonic clock. FRACK starts when the worker queues a frame for the modem. Dire Wolf controls channel access and PTT, so allow for modem queueing and RF turnaround when setting FRACK.

After installing the updated service unit, run `sudo systemctl daemon-reload` and restart `cm-fido-kiss`. The unit creates an owner-only Unix socket at `/run/cm-fido-kiss/port-<number>.sock` for each transmit-capable port. A manual worker can use `CM_FIDO_KISS_SOCKET_DIR` to select an existing private directory. Its default is the state directory.

The local socket uses a single newline-terminated request. Send the remote callsign to start a direct connection, or `LISTEN CALLSIGN` to wait for a direct connection from that specific station. Wait for `OK` before sending application bytes. `ERR` indicates failure. Unclaimed RF connections are logged through MHEARD and have no local application attached. These private sockets are for the service account. The normal packet terminal uses these sockets when an approved linked user enters `CONNECT <port> <callsign>`. The KISS worker and terminal service need the same Unix account and socket directory. With a custom directory, set `CM_FIDO_KISS_SOCKET_DIR` in both service environments or define the constant in `wp-config.php` for both workers. A service environment value takes precedence. When deploying terminal support, restart the installed `cm-fido-kiss`, `cm-fido-telnet`, and `cm-fido-axip` services so their workers load the updated code.

Open **Packet Station → KISS Ports** at `/cm-fido/packet/kiss/` to view configured ports and modem status. Select a port to view its recent MHEARD entries and frame headers. Details require an approved linked packet profile. Use **Refresh port status** for a new snapshot, or `MON <port>` over Telnet, SSH, or the Web Terminal for streaming updates. A transmit header indicates a complete write to the modem TCP socket. The readout does not measure RF keying or delivery.

### Optional KISS digipeating and UNPROTO

Both features start off, including on cards with a previously saved DIGIFLAG or UNPROTO destination. After saving changes, restart `cm-fido-kiss`. KISS ports in **Listen only** mode receive and log traffic while blocking outbound frames. A listen-only port also cannot repeat traffic through another port.

- **Enable explicit-path digipeating** repeats frames only when **NODECALL** is the next unused digipeater in the AX.25 path. Choose **UI frames only** (`DIGIFLAG=-1`) or **Enabled** (`DIGIFLAG=1`) for UI and connected-mode traffic. **Off** (`DIGIFLAG=0`) disables repeat transmission. `DIGIPORT=0` uses the receiving KISS port. A different value must name another enabled, transmit-capable KISS port. A repeat marks the used path entry. Identical UI repeats queued to the same port are suppressed for five seconds. If Dire Wolf already repeats the same paths, choose which application owns the digipeater.
- **Allow UNPROTO transmission** lets an approved linked terminal user send unconnected UI frames. Set an optional default destination and comma-separated path, such as `FBB` or `FBB,KO4YAW-1`. Run `UNPROTO 4` for the saved Port 4 destination or `UNPROTO 4 FBB,KO4YAW-1` to override it. Each completed text line generates one UI frame from **NODECALL**, subject to **PACLEN** including its terminating carriage return. Exit with `/EX`, Ctrl-Z, or `/DISCONNECT`.

`MON <port>` shows received headers and frames queued to the modem. The KISS worker status includes a per-receive-port digipeat count since startup. For a cross-port repeat, the receive port records MHEARD and the destination port shows the transmit header.

### Send a packet station ID on RF

Save **IDMSG** and **IDINTERVAL** in **Station Setup → Packet identity**. On each intended KISS or BPQtoAGW card under **Ports & Radio → Radio ports**, check **Send station ID (IDMSG)**. Leave **Station ID interval override** blank to inherit IDINTERVAL, or enter a per-port interval in minutes. Zero disables scheduled IDs and still allows a manual ID when the checkbox is enabled. Save the card and restart `cm-fido-kiss.service` to load the changes.

The worker queues a direct AX.25 UI frame from NODECALL to `ID`. The payload fits the port's PACLEN, including a trailing carriage return. It logs `packet_rf_station_id_queued` when the frame is queued for the modem. Listen-only ports cannot queue station IDs.

### Send an RF beacon on demand

Under **Ports & Radio → Radio ports**, open an existing KISS or BPQtoAGW card,
select an enabled beacon type, and click **Send Beacon Now**. Save any changed
settings and load them in the radio worker before using the button. The action
uses the station ID text, station position, current weather file, or pending Mail For callsigns
already configured for that port. It uses the live modem connection and honors
**Listen only**. The worker takes the request on its next check and the modem
applies its usual channel access rules.

From a sysop Node terminal, use `BEACON 4` to list enabled types, then
`BEACON 4 ID`, `BEACON 4 POSITION`, `BEACON 4 WEATHER`, or `BEACON 4 MAIL`. The
`packet_rf_manual_beacon` event in the `cm-fido-kiss.service` journal
shows whether the worker queued a frame to the modem, found no eligible
payload, or could not use the port.


### VARA HF terminal port

Run the VARA modem separately on the radio host. Use a private network path to reach both VARA TCP listeners from WordPress. In **Ports & Radio → Radio ports**, add a **VARA HF** card. Pick a free logical port from 3 through 255, enter the modem hostname, command TCP port (usually 8300), station callsign and bandwidth. The data listener is the next TCP port. A disabled card still reserves its logical number.

Leave **Accept inbound node connections** off while verifying the modem connection. **Listen only** disables both inbound and outbound RF sessions on this driver. Keep other software sharing the same radio receive-only for the first RF test. The interlock group coordinates VARA cards inside this worker. It cannot control Dire Wolf, a separate VARA client, or an external PTT controller.

Install `worker/cm-fido-vara.service` on the WordPress host. Set `WP_ROOT`, `WP_SERVER_NAME` and `ExecStart` to match your deployment, as for the KISS worker. For example:

```ini
[Service]
Environment=WP_ROOT=/var/www/example.com
Environment=WP_SERVER_NAME=example.com
ExecStart=
ExecStart=/usr/bin/php /var/www/example.com/wp-content/plugins/anything-goes-bbs/worker/cm-fido-vara-worker.php
```

Run `sudo systemctl daemon-reload` and `sudo systemctl start cm-fido-vara.service`. The worker status is available in the radio port card and `PORTS`. Use `CONNECT <port> <callsign>` from an approved linked terminal account. Inbound callers reach the node login when inbound acceptance is enabled. Restart the VARA worker after changing its cards. If converting an active KISS or BPQtoAGW card, restart the KISS worker to release the previous configuration.


## 8. Configure Port 1 BBS forwarding

1. Add the remote node as an enabled Port 1 MAP using its correct callsign and transport. For raw IPv4 use **Raw IP** with the peer address, and verify that IP protocol 93 reaches both ends. **Packet Station → Routes** shows raw IPv4 MAP peers alongside UDP peers.
2. In **Anything Goes BBS → Mail & Forwarding → Forwarding partners**, enable forwarding and **FBB blocked mode** for the intended partner. Keep its partner callsign and the MAP association correct. The **AT (remote BBS call)** field supplies mail routing information. The mailbox circuit uses the mapped node callsign.
3. Enable **Open mailbox over NET/ROM on the mapped node** if the peer presents its mailbox through NET/ROM, as in the verified JNOS setup. On N2NOV, the MAP is `N2NOV-7` and the imported partner is `N2NOV`. The circuit can reuse the node's connected AX.25 link. This option does not require enabling NET/ROM transit. For a direct AX.25 mailbox, leave the option off. A peer that opens at a node menu can receive the built-in `BBS` command, while a peer that presents a mailbox SID immediately can enter forwarding directly. The **Connect script** can run a sequence of remote mailbox or node commands.
4. Enable **Request reverse** to ask the partner for its queued mail. Set the forward and reverse intervals separately and confirm the allowed times in the WordPress site time zone. **Next poll due** shows the earlier eligible schedule. It can show a future time while the current attempt is still running. Active application sessions can defer a due poll. Direct AX.25 polling can reopen an idle peer link before entry. NET/ROM mailbox mode uses a separate circuit and leaves the underlying link available.

### Scheduled direct RF mailbox forwarding

Scheduled direct RF mailbox forwarding uses the existing partner card. Enable forwarding and FBB blocked mode; leave NET/ROM mailbox off. Set **Allowed times** (HHMM-HHMM in the WordPress site time zone), forward and reverse intervals, and Request reverse as needed. Start the Connect script with `C 3 XX9XXX` (replace 3 with the actual enabled transmit-capable KISS, BPQtoAGW or VARA HF logical port, and XX9XXX with the remote station). Put `BBS` on a separate line if the remote node requires mailbox entry; the existing BPQ-style inline `C 3 XX9XXX|BBS` is also accepted. `C 1 XX9XXX` and existing implicit MAP selection continue to use Port 1. A `TIMES HHMM-HHMM` block can select a different port at different times; the partner's Allowed times still applies. Port 2, JS8, listen-only and unavailable ports cannot originate FBB. RF connections need no AX/IP MAP and do not fall back to Port 1. The selected worker reuses FBB queue claims, BIDs, transfer negotiation and reverse receipt. VARA HF outbound calls use the configured modem callsign; incoming ordinary terminal sessions remain unchanged. Manual `FWD call NOW` is still a Port 1 control. Shared KISS/VARA transmitter coordination is not implemented; avoid overlapping schedules when sharing a transmitter. Live interoperability and RF acceptance remain pending.

Check the forwarding card for the selected port, current session state, last connection, last successful transfer, and next eligible poll. Forward and reverse interval runtime is maintained per port. A busy or reserved terminal link defers an RF poll. The VARA worker also honors modem BUSY/PENDING and configured VARA interlock groups. After installing the updated files, restart the affected `cm-fido-axip`, `cm-fido-kiss` and `cm-fido-vara` workers (where installed and enabled); restart terminal workers for updated sysop help. No database migration or additional PHP dependency is needed. A newly enabled RF route can connect within its allowed times, so keep the partner disabled until ready for authorized production verification.

### Optional terminal bulletin exchange

For sysop `IMPORT` and `EXPORT`, create a private exchange directory owned by the account running the terminal worker. The default is `/var/lib/cm-fido-packet/exchange`. Set the absolute path with `CM_FIDO_PACKET_EXCHANGE_DIR` in `wp-config.php` if needed. Give write access only to accounts that maintain bulletin archives.

### Forward bulletins by distribution

For a feed that takes matching distributions across area tags, enable **Match bulletins by distribution across all areas** on its forwarding card. Add accepted distributions such as `WW` under **Hierarchical Routes (Flood Bulls)**, one per line. A bulletin addressed to `TEST@WW` can then qualify on that card even with **Bulletin areas for this partner** blank. An explicit matching distribution is required in this mode, and the area list is ignored. The existing BBS HA, AT, and hierarchical route matching rules still apply.

Leave this option off to restrict the card to explicit area tags. With the option off, an empty area list offers no bulletins. Both modes honor **FBB blocked mode**, **Send Personal Mail only**, and the routing trace.

### Relay received packet bulletins

Enable **Forward received bulletins** on each intended downstream forwarding card. The card must already be enabled for blocked FBB forwarding and match the bulletin using its area list or distribution-only setting. An explicit distribution must match the partner's routing filters. A newly accepted bulletin keeps its original BID, carries the original body and routing lines, and adds one local `R:` hop. The ingress peer and partners already in the trace are skipped. Each destination has its own delivery and acknowledgment.

This setting defaults off. Turning it on applies to newly accepted bulletins with eligible downstream partners. Previously stored bulletins are not backfilled.

The Packet bulletin area index shows total and unread counts for the signed-in
user. **Show All** and **Show Unread** are remembered separately for Packet
bulletins and Echomail during the current WordPress sign-in. Opening a Packet
bulletin marks that bulletin read. Existing bulletins start unread when this
feature is first installed. The Echomail unread list shows individual unread
messages, and the all-messages view can still group conversations.

### Verify locally posted bulletin replies

On an enabled bulletin area, use **Reply** for a public follow-up or **Reply to Sender** for private Personal Mail. The buttons appear above and below the bulletin when the caller has the relevant permission. The public draft preselects the original area and distribution. Both web drafts include an editable quote. The plugin refreshes its saved rewrite rules when upgrading the bulletin compose route. In a terminal bulletin area, use `SR n [@route]` for a public follow-up or `REPLY n [@route]` for a private reply. The ANSI bulletin reader's **R** key opens the private reply. Enter `/NOQUOTE` while composing to remove the quote.

After installing an updated forwarding worker, restart `cm-fido-axip` before testing. Record the BID of a new local bulletin and verify the exact BID on an intended remote BBS. For B1, the received body should start with the originating `R:` line and contain the message text. The B2 envelope fields belong to B2 transfers. A relayed bulletin keeps its prior routing lines and adds the local hop. The originating line for locally posted bulletins is added at send time, including on older queued drafts. A saved local queue record does not show the serialized B1 payload.

### Mail For beacons and reverse polls

Enable **Send Mail For on Port 1** in Packet Mail to send BPQ-compatible
`MAIL` UI beacons to enabled MAPs marked **Broadcast**. On a transmit-capable
KISS port, select **Send Mail For beacons** on that port card. Both use
**Send Mail For Beacons every (minutes)**. Set it to zero to stop transmitting
beacons on all ports. Restart `cm-fido-axip` or `cm-fido-kiss` for the
affected settings. Beacons list callsigns with unread local Personal Mail
or partner callsigns with Personal Mail ready to forward.

A received `Mail For:` beacon can trigger a reverse poll when it lists
NODECALL, the BBS application callsign, or a user whose approved profile or
White Pages entry points to the local BBS. Enable the forwarding card and
**Request reverse**, or include `R` in its script's `MSGTYPE`. Polls honor
forwarding windows and busy links. Repeated requests are limited to one
per five minutes on each port.

- **Port 1:** The sender must match a unique forwarding partner and its
  verified MAP endpoint.
- **KISS:** The worker connects to the beacon's source callsign directly on
  the same RF port after matching an enabled forwarding card. No AX/IP MAP is
  required. Use the partner callsign or list the RF mailbox callsign in
  **AT**. RF pickup is receive-only at the mail level, and uses a direct AX.25
  circuit rather than a NET/ROM mailbox. A blank connect script works when
  the RF station presents its BBS automatically. An explicit RF port selection restricts beacon pickup to that port and connect target; the older implicit or Port 1 scripts retain their existing beacon pickup behavior.
- **Listen only or unavailable:** A KISS port can hear a beacon while in
  Listen only mode, but it cannot transmit a poll or a beacon. A disconnected
  modem cannot transmit either.

Look for `packet_mail_for_beacon_queued` on KISS and `packet_mail_for_poll_requested`
in the worker logs. A subsequent `packet_fbb_outbound_session_started` with
`mail_for_poll` set records that the poll started.

### BPQ forwarding scripts and MBL

Connect scripts accept one command per line. For direct AX/IP, an initial
`C 1 CALLSIGN` selects an enabled Port 1 MAP. An initial `C port CALLSIGN` with a configured logical port 3–255 selects a direct RF connection using that port's KISS, BPQtoAGW or VARA HF driver. On a NET/ROM mailbox circuit,
commands run after the circuit opens to the mapped peer. Subsequent commands
are sent to the remote station in order, retaining their case. Intermediate
commands wait for a connection banner, an OK response, or a prompt ending in
`>`. Use `EXPECT text` for a different prompt, `DELAY seconds` for a delay
up to 60 seconds, and `SKIPPROMPT` before a command to send it without
waiting for its reply. `TIMES HHMM-HHMM` selects the first matching script
time band in the WordPress site time zone. `MSGTYPE BPT` selects bulletin,
personal, and traffic messages. Include `R` to request reverse polling.
Blank lines and lines starting
with `;` or `#` are ignored. The forwarding card's allowed times also apply.

Add `TEXTFORWARDING` to select legacy MBL for a partner. Keep **FBB blocked
mode** enabled to admit the card to the current forwarding worker. Anything Goes BBS uses
a text SID and sends `SP`, `SB`, or `ST` offers, preserving each message's
BID. The **Send Ctrl/Z** setting selects Ctrl-Z instead of `/ex`.
**Request reverse** enables pickup on an outbound poll; the
receiving side also accepts MBL on the configured BBS application from
endpoint-verified, approved partners. Test with a cooperating peer before
using the mode for production mail.

BPQ local radio and modem commands, script `ELSE` reconnect branches, and
`MSGTYPE` per-type size overrides are outside the implemented script syntax.
An unsupported local directive prevents the worker from running that script.

### Receive over a peer-initiated NET/ROM mailbox circuit

An approved BBS user with an enabled forwarding card and **FBB blocked mode** can open a NET/ROM circuit to the configured **BBS destination** over its endpoint-verified Port 1 MAP link. The same partner can target **NODECALL** when **Open mailbox over NET/ROM on the mapped node** is enabled on its card. The peer's NET/ROM source and originating node must match its verified AX.25 source. NET/ROM transit is independent of this mailbox and can be left disabled.

An accepted circuit sends the FBB SID and prompt and uses the card's existing receive negotiation, BID checks, and spool handling. The receive turn does not start a scheduled reverse poll. Check for `packet_fbb_inbound_mailbox_opened` with `transport:netrom`, followed by `packet_fbb_inbound_sid_negotiated` and, for mail accepted and saved, `packet_fbb_inbound_message_committed`. The peer must already be able to reach the chosen callsign over NET/ROM.

### Outbound White Pages and transit updates

In **Anything Goes BBS → Mail & Forwarding → Forwarding partners**, open the card for the peer
that should carry the updates. Enter the receiving address under **White
Pages destination**, such as `WP@BBS.#CO.USA.NOAM`, and enter the approved
local profile callsigns to publish. The receiving BBS may differ from the
carrying peer. Leave **Send White Pages updates** off while saving and
checking **White Pages preview**. The preview uses saved fields and shows
the wire records awaiting publication for that card. Enable sending after
reviewing the batch.

Anything Goes BBS sends Personal `WP Update` batches using the selected partner's normal
forwarding schedule. It publishes the callsign and Home BBS. Name, postal
code and QTH are sent as unknown. Tracking is per partner and destination.
An unchanged record is skipped, and a second change on the same UTC day is
deferred until a later day. The forwarding card displays the latest batch
BID and queue status.

Received updates are still learned locally, including updates in transit.
A directed Personal WP message addressed elsewhere keeps its original
destination and BID and follows normal AT and hierarchical route rules.
The receiving peer and systems already present in its route history are
excluded from onward delivery. A bulletin addressed to WP follows normal
bulletin forwarding rules. Received directory records are excluded from
locally generated batches.

After an outbound FBB session fails, automatic forwarding, reverse polling, queued-mail attempts and Mail For pickup to that peer on the same port wait at least five minutes (300 seconds). Existing partner cards need no changes. The cooldown is worker-local and is cleared by worker restart; the existing queued-message retry delay can also apply. An explicit sysop `FWD call NOW` request on Port 1 may override the cooldown once, but not Allowed times, disabled or unavailable transports, active conversations or terminal reservations. A local modem-busy or unavailable connection request is not a failed established session. No new services, settings or database schema are required. Restart/reload the AX/IP, KISS and VARA workers after installing the update.

### Inbound BID reservation and duplicate diagnostics

Known FBB/MBL BIDs are checked before reservation: completed BIDs are rejected without a duplicate INSERT, active reservations deferred. An atomic primary key still arbitrates concurrent reservations. Expected collisions are handled quietly after ledger confirmation; database failures defer the offer and log `packet_fbb_bid_reservation_error` (stage and bounded metadata, no raw INSERT). Unknown/conflict-unconfirmed states are deferred, not accepted. FBB replies remain `+` (accept), `-` (duplicate) and `=` (defer); MBL retains `OK`, `NO - BID` and `NO - TRY LATER`. Watch `packet_fbb_duplicate_rejected`, `packet_fbb_bid_deferred`, and `packet_fbb_bid_reservation_error` on the receiving worker. A repeated proposal is not a database fault. A real reservation error indicates a retryable failure; investigate rather than deleting BIDs. No configuration or schema changes; reload the applicable AX/IP, KISS and VARA workers after installation.

### Per-station forwarding diagnostics

In **Ports & Radio → AX/IP & NET/ROM → MAP entries**, check **Enable diagnostics** for
the station you are troubleshooting, save Port 1, and restart
`cm-fido-axip`. The setting defaults to off. Open that partner's card in
**Mail & Forwarding → Forwarding partners** and expand **Recent forwarding diagnostics**.
The panel shows up to 32 recent AX.25 and FBB events for the MAP, newest
first. Refresh the page after a poll. The timeline starts fresh when the
worker restarts and records event names and status codes. Message content
and credentials are excluded. The normal service journal still provides
the existing operational logs.

The service journal records `packet_fbb_connection_retry_backoff` with `retry_after_seconds` (300) and `retry_at` (Unix UTC). `packet_fbb_outbound_session_failed` includes phase, port, transport, and whether a SID or payload was observed. For `incompatible_fbb_sid`, inspect `remote_sid` (bounded SID-shaped text or invalid-format marker), `sid_reason`, `allow_binary`, `use_b1` and `use_b2`; negotiation rules are unchanged. For `session_timeout`, inspect `timeout_seconds` and `elapsed_seconds`. No message content, connect-script text or credentials are logged by these diagnostics. If the failure is in phase `connecting`, investigate AX.25/transport before changing FBB mode. Check logs on the selected worker:

```sh
sudo journalctl --since '12 hours ago' --no-pager -l \
  -u cm-fido-axip.service -u cm-fido-kiss.service -u cm-fido-vara.service |
  grep -E 'packet_fbb_(connection_retry_backoff|outbound_session_failed)'
```

The Port 1 optional recent diagnostics panel also shows the bounded failure metadata. A successful local send or modem connection is not evidence of delivery.

### Verify a reverse poll and bulletin import

Use the AX/IP journal to follow one partner, replacing the example callsign with the enabled MAP peer:

```sh
sudo journalctl -u cm-fido-axip.service --utc --since '10 minutes ago' -f |
  grep --line-buffered -F 'N2NOV-7' |
  grep --line-buffered -E 'packet_fbb_|ax25_link_'
```

| Event | What it verifies |
| --- | --- |
| `packet_fbb_outbound_session_started` with `reverse_poll:true` | The worker started a reverse attempt. `transport:netrom` identifies a NET/ROM mailbox attempt. |
| `packet_fbb_netrom_circuit_connected` and `packet_fbb_outbound_mailbox_ready` | The NET/ROM circuit was accepted and the mailbox handshake reached the point where the worker can send its SID. |
| `packet_fbb_reverse_requested` | The worker queued `FF` to request queued mail. |
| `packet_fbb_proposal_accepted` and `packet_fbb_inbound_message_committed` | The worker accepted an offer and committed the completed message locally. |
| `packet_fbb_bulletin_tossed` or `packet_fbb_bulletin_quarantined` | WordPress assigned an area and number, or recorded a quarantine result. |

`packet_fbb_poll_deferred` reports why a due poll is waiting. `packet_fbb_decode_failed` reports the proposal format and validation detail. `packet_fbb_toss_failed` concerns a completed message already held for import. Keep the inbound queue intact. The worker retries pending bulletin imports at startup and during later receive activity, so a failed import can be retried without requesting the message again.

For a raw-IP problem, check the startup record for `raw_ip_listening:true` and the mapped peer in `enabled_raw_maps`. A host capture can distinguish interface traffic from the worker's frame validation. Filter by the peer's IPv4 address and `ip proto 93`. A NET/ROM connect request from the peer indicates a remotely initiated circuit, while a connect acknowledgment can be the response to our outbound circuit. Locally initiated circuits can receive bulletins during reverse polls.

### Upgrade bulletin date ordering

After installing updated plugin code, load a WordPress page to apply the bulletin schema update before restarting Port 1. Existing rows are backfilled in batches by bulletin area views and the packet cron. WordPress lists use the B2 posted date when available, the earliest valid leading routing timestamp for classic FBB, or the receipt time as a fallback. Bulletin detail retains **Received**, and existing message numbers and URLs continue to work.

## Packet mail policies and NTS

### Configure housekeeping

In **Mail & Forwarding → Packet delivery → BBS**, set message count and age limits, BID retention, and the default pending bulletin delivery age. A forwarding card can inherit that delivery age, override it, or disable expiration for that partner with zero. Old deliveries without an original queue timestamp start their retention clock at the database upgrade. Held, in-flight, and completed deliveries are protected from queue-age expiration.

In **Maintenance & Recovery → FidoNet retention**, set the count and age for netmail and echomail. Each policy is applied per bulletin or echomail area and per mailbox or sent-mail owner. Zero leaves that limit unset. If both limits are set, only mail outside both the age window and the newest-message quota can be removed. Pending mail, unresolved packet personal mail, and echomail parents with surviving replies are protected. Packet BID retention only removes unreferenced BIDs, so set its age independently from message retention. FidoNet has no separate BID retention.

Save policies, then use **Maintenance & Recovery → Housekeeping → Preview saved retention policies**. The preview shows the next batch without deleting mail. Turn on **Enable scheduled and manual housekeeping** in **Maintenance & Recovery → Shared retention** when ready. WordPress runs a bounded batch hourly. The report and terminal command can run a batch manually.

The shared log days apply to the active AX/IP, BinkP, and KISS MHEARD JSONL files. The shared spool days apply to processed AX/IP records, recognized disposable frames, and abandoned temporary writes. Complete BinkP files retained for validation or recovery, unfinished FBB data, and unrecognized files are protected. File retention runs in the workers using their configured paths. Zero leaves their existing file cleanup behavior in effect. The AX/IP worker also clears empty FBB session files during spool cleanup and preserves incomplete frames and restart checkpoints. Systemd journal retention is managed separately.

### Packet non-delivery housekeeping

In **Mail & Forwarding → Packet delivery → BBS-wide settings**, set **Unresolved NTS retention (days)**
to expire unresolved traffic measured from receipt or local entry. Zero
disables expiry. Enable **Notify sender when unresolved NTS expires** to queue
a private Packet message to the sender containing the original radiogram.
Housekeeping removes the radiogram and its inactive relay queue entry only
after the notice is saved. If it cannot find a return route, it retains the
radiogram for later review. An active transfer or completed relay prevents
this expiry. Closed NTS traffic uses its own retention setting.

Set **Personal mail non-delivery notice wait (days)** to queue one private
notice to the local sender after Packet Personal Mail has been in the outbox
for that many days without delivery. Zero disables the notices. The original
message stays in the outbox. The Packet Report housekeeping preview shows
candidates and regular runs report removals and queued notices.

### Packet NTS traffic

**Anything Goes BBS → Mail & Forwarding → NTS traffic** is an administrator workspace for the private
traffic store. Existing received type T records appear there with their existing
numbers and BIDs. Newly received and locally entered traffic also starts in
operator review. Review the digital address and radiogram before queuing it for
relay or accepting it for local delivery.

On a forwarding card, **Enable NTS traffic forwarding** opts the peer in.
Configure its postal prefixes or exact postal routes in **TO**, and its
NTS destination routes in **AT**. Enable **NTS MPS (pickup only)** for a peer
that calls in and requests reverse forwarding. Existing cards default to
disabled for NTS. Keep production NTS routes disabled until interoperability
and traffic-handler coverage have been verified.

**Closed NTS retention** in the Packet BBS settings uses days and defaults to
zero. It applies to locally confirmed delivery and positive FBB relay
acknowledgments. Unresolved traffic and remote duplicate responses remain
available for review.

Open WordPress administration after updating so the NTS operator-history table
can be installed, then restart the AX/IP worker. Pending traffic is scanned in
batches on its maintenance tick. Check **NTS Traffic → Active alerts** and the
AX/IP journal for `packet_nts_operator_alert`. The journal contains only the
local record number, alert type, precedence and UTC deadline. Alerts are
visible in WordPress and the existing worker log destination.

Enter the verified filing time in UTC to calculate the end-to-end and HXB
deadlines. The local relay timer starts at receipt. An attempted delivery
satisfies that timer and leaves the end-to-end deadline active. The published
ARRL Priority timing table and its relay footnote differ. Anything Goes BBS uses the earlier
two-hour alert. Alerts leave the disposition to the traffic handler.

## APRS

### APRS settings and landing page

Open **Anything Goes BBS → Ports & Radio → APRS** to enable the APRS tile on the default BBS
home page, set an optional APRS callsign, and select receive ports. Packet
Mail must also be enabled. The default APRS callsign inherits NODECALL.
The receive list includes AX/IP Port 1 and the configured KISS ports.
A custom BBS home page can link to `/cm-fido/aprs/`.

Save the receive ports, then restart `cm-fido-axip` for Port 1 and
`cm-fido-kiss` for KISS ports. Port 1 uses existing MAP admission. KISS
can collect APRS on listen-only channels. Weather transmission is configured separately.

The receiver decodes uncompressed and compressed positions, objects,
status, and position and positionless weather. It retains recognizable
unsupported or malformed APRS payloads for diagnostics. Receptions of the
same packet within 30 seconds preserve each hearing port and suppress
duplicate position events. WordPress prunes old packet history using
the saved history limit and keeps each station's latest state. The APRS dashboard links to the map, stations and station detail, objects,
weather, and packet activity. The map uses Leaflet and OpenStreetMap tiles.
The station and weather lists also work without map assets.

### APRS weather text file and beacon

In **Anything Goes BBS → Ports & Radio → APRS → Weather transmission**, enter the absolute path
to the existing weather file in **Weather text file (WXFileName)**. Use a
regular file readable by the packet worker. The reader accepts LinBPQ-style
weather text and wview exports. A plain file can contain the following
weather line, with an optional date line above it.

```text
203/006g007t032r000P000p000h00b10171
```

Enter the station latitude and longitude in decimal degrees, set the
interval, and select transmit ports. Then enable **Transmit APRS weather
beacons**. The beacon uses the APRS callsign or NODECALL and adds the file
modification time and configured position. Missing, malformed, or stale
files are skipped. The age limit is three beacon intervals, matching
LinBPQ's WXFileName behavior.

KISS transmission uses direct UI frames and requires a connected,
transmit-capable port. **Listen only** still prevents transmission.
Port 1 sends only to enabled broadcast MAPs while the port and MAP are
active. Restart `cm-fido-kiss` or `cm-fido-axip` after changing settings.
Updates written to the designated weather file are read at each interval.
The successful queue event is `packet_aprs_weather_sent`.

### APRS station beacons and messaging

Under **Anything Goes BBS → Ports & Radio → APRS → Station beaconing**, enter the fixed station
coordinates, a two-character APRS symbol (for example `/>`), and an optional
ASCII comment. Enable the station beacon on each intended transmit port
and give each port its own interval and optional comma-separated digipeater
path. Then select **Transmit station position beacons**. Beacons use the
configured APRS callsign or NODECALL and are independent of the weather
file schedule.

Select **APRS messaging** and **Receive ports** for each messaging port.
Signed-in users with an approved linked packet profile and **Permit Email**
can use **APRS → Messages** to view their inbox, sent status, and conversations
or compose a direct message of up to 67 printable ASCII characters.
Messages use the sender's approved packet callsign. Classic numbered
APRS messages are acknowledged, duplicates collapse in the inbox, and
outbound messages are attempted up to four times. **Acknowledged** and
**Rejected by recipient** come from the matching over-the-air response.

Port 1 sends new APRS messages and station beacons to enabled broadcast
MAPs. A Port 1 message acknowledgment goes back to the receiving MAP.
KISS messaging is direct on the selected port. Listen-only ports can
receive messages but cannot acknowledge or transmit them. A disconnected
modem leaves pending messages queued until the port recovers or the
message expires. Restart `cm-fido-axip` or `cm-fido-kiss` after changing
these settings.

### APRS-IS gateway

Enable the APRS-IS connection under **Anything Goes BBS → Ports & Radio → APRS**. Set the server
host, TCP port and an APRS-IS server filter such as `r/39.73/-104.83/50`.
An empty filter uses the server's default feed. Install the worker service
from the active plugin directory, adjusting its WordPress path, plugin path
and server name as for the other workers.

```sh
sudo install -m 0644 worker/cm-fido-aprs-is.service /etc/systemd/system/
sudo systemctl edit cm-fido-aprs-is
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-aprs-is.service
sudo journalctl -u cm-fido-aprs-is.service -f
```

Start in receive-only mode with both gateway directions unchecked. With no
passcode, the worker requests an unverified receive-only login. Check the
worker status in APRS settings and look for **APRS-IS** receptions in the
APRS pages. For gating, place `APRS_IS_PASSCODE=<authorized passcode>` in
`/etc/cm-fido/aprs-is.env` with owner root and mode 0600. The service uses
the configured APRS callsign or NODECALL and requires a verified login
before gating in either direction. The connection uses the server's
plain TCP APRS-IS listener. If the host has trouble reaching APRS-IS over
IPv6, select **Use IPv4 only for the APRS-IS connection** and keep a server
hostname such as `noam.aprs2.net`. The worker uses the hostname's IPv4 DNS
records on each reconnect. Save and restart `cm-fido-aprs-is.service` to
apply the setting.

To advertise this station on APRS-IS, enter its coordinates, symbol, and
comment under **Station beaconing**, then select **Send station beacon to
APRS-IS** under **APRS-IS gateway**. Set the interval (5–1440 minutes,
default 30), save, and restart `cm-fido-aprs-is.service`. The worker sends
in the background after its first verified login, then at the configured
interval. RF beaconing and RF gateway ports are optional for this feature.
The service journal records `aprs_is_station_beacon_sent` after a socket
write. Check the station's raw packets on APRS-IS to verify delivery.

To publish weather directly to APRS-IS, configure the local weather text file
and its coordinates under **Weather transmission**, then select **Send station
weather to APRS-IS** and set its own interval (5–1440 minutes, default 30).
Save and restart `cm-fido-aprs-is.service`. The feature is off by default
and runs in the background after a verified login. RF weather transmission,
RF gateway ports, and the APRS-IS position beacon are optional. The worker
uses the file modification time as the report time and skips missing,
malformed, or stale weather. A file is stale after three APRS-IS weather
intervals. Preserve its modification time if you sync it from another host.
The service journal records `aprs_is_weather_sent` after a socket write.

Enable either direction independently and select KISS channels attached
to RF under both **Receive ports** and the desired gateway direction.
Listen-only KISS channels support RF-to-IS. IS-to-RF only sends addressed
messages to stations heard directly in the preceding 30 minutes. It
excludes recently RF-heard senders and recipients observed as directly
connected to APRS-IS. Port 1 AX/IP is available for local APRS use. This gateway uses KISS channels for RF locality decisions.

The optional **Gate associated sender position after an eligible APRS-IS message** setting (off by default) looks up the sender's most recent station position from APRS-IS receive history after the RF transport accepts the message. The lookup uses the same downlink port and existing ten-second RF queue spacing, so a companion position received shortly after the message can qualify. The position must be no more than 30 minutes old, match the exact source callsign/SSID, and pass existing gating and loop checks. UTC timestamps must also be recent; sender-local timestamps, objects, positionless weather and unsupported encodings such as Mic-E are excluded. Unchanged coordinates, ambiguity and symbol are suppressed per port for 30 minutes; no standalone Internet position is gated. A message or position submission is not proof of on-air delivery.

Under **APRS-IS RF downlink digipeater paths**, enter a comma-separated path for each transmit-capable port, for example `WIDE1-1`. Blank preserves direct transmission. Up to eight valid RF callsigns or aliases are accepted. The path applies to the outer AX.25 frame for gated messages and associated positions only; the enclosed third-party Internet origin and loop-prevention header are unchanged. This does not expand recipient eligibility or change local station/weather beacons, caller messaging or Mail For notifications. Only enabled receive and downlink RF ports can transmit.

The APRS-IS server filter must supply a compatible position packet; the gateway does not request additional Internet traffic automatically. No database schema change is required.

Restart `cm-fido-aprs-is.service` and `cm-fido-kiss.service` after
changing gateway settings. The worker drops expired gateway traffic
instead of replaying it after an outage.

### APRS Mail For notifications

In APRS settings, select a writable **Notification transmit port**. In the
approved recipient's Packet User settings, enable **Send APRS Mail For to
SSID**. Leave the SSID field blank to use the approved callsign as saved,
enter 0 for the base call, or enter 1–15 to override its SSID.

The worker sends one short APRS notice per eligible unread personal
message received in the previous five minutes. The notice contains the
station callsign and contains no sender, subject or body from the mail.
This uses a distinct APRS message and leaves the BPQ `MAIL` beacon and
reverse polling behavior intact. A send logged as
`packet_aprs_mail_notice_sent` means the worker accepted the frame for
transmit. Notices do not request an APRS acknowledgment. Restart the
worker for the selected notice port after changing its APRS settings.

## Mail and news services

### Install the APRS and mail units together

After deploying the plugin, save APRS settings in WordPress and configure the
mail environment files for the features you want. From the Git checkout on
the production server, run:

```sh
cd /home/cmolnar/code/cm_fido
sudo bash scripts/fido-worker-setup.sh --aprs-is
```

The defaults use `/var/www/cmolnar.com` and the deployed plugin directory
`/var/www/cmolnar.com/wp-content/plugins/anything-goes-bbs`. Override these using
`--wp-root`, `--plugin-dir`, and `--server-name` if needed. The script installs
APRS-IS, POP3S/SMTP, and the ISP service and timer. It writes a dedicated
systemd drop-in for each worker's paths and preserves customized units and
environment files. It updates the unchanged older ISP service template to
make its environment file optional. Omit `--aprs-is` for local APRS only.
POP3S/SMTP starts when its environment file contains the required settings.
Use `--isp` to start the ISP timer for WordPress-managed mail. A complete legacy
ISP environment configuration can also start the timer. Installed AX/IP and KISS workers are restarted if enabled or
running. Use `--install-only` to stage the units without starting or
restarting them.

After future deployments, `scripts/fido-worker-restart.sh` also restarts
enabled or active APRS-IS and POP3S/SMTP units, and restarts the ISP timer
when enabled or active. The timer schedules the ISP oneshot worker.

### Winlink mailbox polling and CMS gateway

See the [Winlink user and sysop guide](Winlink-User-and-Sysop-Guide.md) for
individual mailbox setup, gateway setup, Relay SYNC operation, and sanitized
manual-poll proposal and opt-in ordered server-notice diagnostics.

### NNTP reader for Packet and FidoNet

Configure **Mail & Forwarding → NNTP** and select the Packet bulletin areas
to expose. Both ports default to zero (disabled). Each listener has its own bind
address, which defaults to `127.0.0.1`. Use `0.0.0.0` to listen on all IPv4
interfaces, `::` for the IPv6 wildcard, or enter a specific address assigned
to the server. Use the TLS listener for connections over the network, with
absolute paths to its certificate chain and private key. The service account
must be able to read the key.

Saving tests a local connection to the configured endpoint. A failed check
leaves the previous settings saved. To change the address of a running
listener on the same port, stop the NNTP service before saving. Test outside
firewall and router access separately from the newsreader.

Install the separate worker and update the paths and host in the unit for
your WordPress installation:

```sh
sudo cp worker/cm-fido-nntp.service /etc/systemd/system/cm-fido-nntp.service
sudoedit /etc/systemd/system/cm-fido-nntp.service
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-nntp.service
sudo journalctl -u cm-fido-nntp.service -f
```

Use a port above 1023 with the sample unit, which runs unprivileged. To use
119 or 563 on a host that restricts low ports, grant only
`CAP_NET_BIND_SERVICE` to this service with a systemd drop-in or use a
TLS-capable TCP front end with the plain listener on loopback. Do not expose
the plain listener directly to remote users. Restart the NNTP service after
changing settings. Recent listener status appears on the settings card.

In the newsreader, select implicit TLS for the configured TLS port and use a
WordPress account with the read capability. Subscribe to an enabled
`packet.*` group. To add FidoNet, select **Enable FidoNet echomail reading**,
choose the echo areas in the same settings card, save, and restart
`cm-fido-nntp.service`. Refresh the group list in the newsreader and subscribe
to a `fidonet.*` group. FidoNet defaults to off. The same WordPress login applies to both networks.

**CAPTCHA and NNTP sign-in.** An NNTP reader cannot complete a browser
CAPTCHA. A WordPress login plugin that checks for CAPTCHA during authentication
can cause `481 Authentication rejected` even with a valid WordPress password.
For **Simple CAPTCHA with Cloudflare Turnstile**, keep **WordPress Login**
enabled and select **Only enable on default wp-login.php page**. This keeps
Turnstile on the standard WordPress login page and allows NNTP to authenticate
with WordPress credentials. Verify CAPTCHA coverage separately for any custom
browser login forms. Save the settings, run
`sudo systemctl restart cm-fido-nntp`, and retry in your newsreader.

New enabled areas are approved for NNTP automatically, with **Read only
(NNTP)** unchecked. Existing NNTP approvals are preserved on upgrade and
existing areas retain their read-only behavior until changed. Use **Approve
for NNTP** to remove an area from the catalog, or **Read only (NNTP)** to
prevent posting while keeping the area readable. These controls do not
change web access or web posting.

Authenticated readers can post plain-text articles to one writable group at
a time. Packet posting requires an approved packet profile with **Allow
Sending Bulls**. FidoNet submissions follow existing moderation; NNTP
posting does not require a web subscription. The server uses the signed-in
user's identity, and existing Packet and FidoNet submission paths handle
routing and forwarding.

Articles retain their native per-area numbers.
FidoNet replies reference published parents from the same area, including
parents found by FTN reply MSGID. Hidden or unpublished messages and private
mail stay out of the catalog. Adding FidoNet preserves existing Packet group
names, numbers, and article IDs.

### Packet Personal Mail over POP3S and SMTP submission

The optional mail worker lets an email client retrieve Packet Personal Mail
and submit messages through Anything Goes BBS's existing personal-mail routing. It uses
implicit TLS for both protocols. This service handles the Packet Personal Mail
inbox and outbox. The optional ISP integration below adds outbound delivery to external addresses and collects incoming mail into Packet Personal Mail. FidoNet Netmail uses its existing transports.

Install the unit from the active plugin directory. Use a PHP CLI build with
the `pcntl` and `openssl` extensions. Install a TLS certificate for the
hostname clients connect to, with the certificate and private key readable
by the service account. Set the following values in `/etc/cm-fido/mail.env`,
using a root-owned file with mode 0600. Replace the example paths and names.

```ini
WP_ROOT=/var/www/wordpress
WP_SERVER_NAME=bbs.example.org
MAIL_BIND=127.0.0.1
MAIL_PACKET_DOMAIN=packet.example.org
MAIL_TLS_CERT=/path/to/service-readable/fullchain.pem
MAIL_TLS_KEY=/path/to/service-readable/privkey.pem
POP3S_PORT=995
SMTPS_PORT=465
```

The packet domain is an address suffix used by this submission service.
It can differ from the TLS hostname. Use the site's hostname as the packet
domain by omitting `MAIL_PACKET_DOMAIN`. For remote clients, set `MAIL_BIND`
to the appropriate service IP and allow the selected ports through the server
firewall. Set either port to `0` to disable that listener independently.

```sh
sudo install -m 0644 worker/cm-fido-mail.service /etc/systemd/system/
sudo systemctl edit cm-fido-mail
sudo systemctl daemon-reload
sudo systemctl enable --now cm-fido-mail.service
sudo journalctl -u cm-fido-mail.service -f
```

If the active plugin path differs from the unit template, set an override for
`ExecStart`. Restart `cm-fido-mail.service` after editing its environment or
replacing its TLS certificate.

In the client, select **SSL/TLS** for both POP3 and SMTP, and use the WordPress
login and password with normal password authentication. The WordPress account
must have an approved linked Packet User profile with **Permit Email** enabled.
A browser CAPTCHA on the WordPress authentication hook can block POP3 and SMTP
logins. For Simple CAPTCHA with Cloudflare Turnstile, use the same login-hook
configuration described in the NNTP section.

Set the account email address to `YOURCALL@packet.example.org`. Send to one
recipient per submission using `RECIPIENT@packet.example.org`, or use
`RECIPIENT+BBS.HIERARCHICAL.ROUTE@packet.example.org` to specify a packet route.
Use a subject and a plain-text body. Packet-domain submissions accept a plain-text part in multipart/alternative and reject attachments; their existing 64 KiB wire limit remains. For an authorized external Internet address, SMTP accepts the expanded ISP MIME format described below (2 MiB wire limit). POP3S returns private ISP attachments as multipart/mixed MIME. HTML-only mail is not supported.

Enable **Leave messages on server** in your POP3 client if you also use the
web inbox. POP3 retrieval marks the message read. A successful POP3 QUIT
applies any deletion requests to the same inbox the web and terminal use.

### Upstream ISP email gateway

Install this optional gateway to collect a dedicated or shared provider mailbox into
approved Packet Personal Mail inboxes and deliver authorized outgoing Internet
mail through a provider's authenticated SMTP server. Either direction can be
enabled independently. Use a provider account that supports password or
app-password authentication. Both directions verify the provider's TLS certificate.

Open **Anything Goes BBS → Mail & Forwarding → Internet email**. Enable ISP Mail and the
directions you want to use. For POP3S, enter the provider hostname, account and
password, then select the approved linked packet recipient for dedicated mode.
Existing installations and legacy environment configuration retain this mode.
All collected mail goes to this callsign. Provider copies are kept by default.

For a shared POP3S mailbox, enable **Shared inbound mailbox**. Select the
provider's authoritative envelope recipient header (Delivered-To, X-Original-To,
or Envelope-To). Use this only with a provider that removes sender-supplied
versions of that header and supplies exactly one authoritative address per
delivered copy. The visible To and Cc fields are not used; a shared copy with
missing, repeated or ambiguous delivery headers is not assigned to anyone.
Enter one exact address and linked callsign separated by whitespace per line,
for example:

```text
chris@example.org KO4YAW
other@example.org XX9XXX
```

XX9XXX is a placeholder. Address comparison is case-insensitive; duplicate
aliases are rejected. Multiple different aliases can map to one callsign.
The destination must be approved, linked, not excluded, and have Permit Email
at import time. Unmatched copies stay upstream and retry after one hour; there
is no default recipient in shared mode. For mail with multiple envelope
recipients, configure the provider to deliver an individual authoritative copy
for each recipient. A copy is never broadcast to several users. Do not switch
a shared mailbox containing pending user mail to dedicated mode.

For SMTP, enter the provider account, password, and authorized From address.
Select the approved linked packet callsigns permitted to send. The recipient
and senders must retain **Permit Email** on their profiles. Blank ports use
995 for POP3S, 587 for SMTP STARTTLS, or 465 for implicit SMTP TLS. The From
address receives Internet replies in dedicated mode. In shared mode, the
first mapped address for the sending callsign is set as Reply-To when shared
POP collection is enabled; the provider-authorized From address stays unchanged.
Configure that alias at the provider. A sender with no mapping has no
automatic per-user reply address.

The card reports the last worker run. ISP Mail starts disabled on new
installations. A disabled worker or incomplete direction exits or skips
cleanly. A complete direction can still run if the other needs configuration.
Saved passwords are encrypted using PHP sodium and stable WordPress keys and
salts. A blank password entry keeps the saved password. Use **Clear saved
password** to remove it.

A server operator installs the service and timer once. From the checkout,
use `sudo bash scripts/fido-worker-setup.sh --install-only` to install units
and set their paths. Verify the effective ISP `ExecStart` and drop-ins before
starting the timer.

```sh
sudo systemctl show cm-fido-isp.service -p ExecStart -p EnvironmentFiles -p DropInPaths
sudo systemctl enable --now cm-fido-isp.timer
sudo systemctl start cm-fido-isp.service
sudo journalctl -u cm-fido-isp.service -n 30 --no-pager
```

**Existing installations.** Until the WordPress card is first saved,
`/etc/cm-fido/isp-mail.env` and `CM_FIDO_ISP_SEND_CALLS` still configure ISP mail.
Saving the card makes it authoritative, including its disabled state. Enter
your provider settings and passwords again when migrating. The environment
file can still provide WordPress bootstrap paths if your unit uses them.

For a customized older service that still shows the ISP environment file as
required, edit the unit with `sudo systemctl edit cm-fido-isp.service` and use
this override. Re-add any other environment files your custom service needs
after the reset line.

```ini
[Service]
EnvironmentFile=
EnvironmentFile=-/etc/cm-fido/isp-mail.env
```

Run `sudo systemctl daemon-reload` before testing the next service run.

The timer checks every two minutes after each run. POP3S requires stable
`UIDL` support. The worker records each handled UIDL so repeated polling
does not re-import mail. Messages remain at the provider by default.
Enable **Delete provider copies after successful import** only if you intend
to remove successfully imported mail from the provider inbox. Unsupported or oversized messages remain at the
provider and are skipped on later polls. The gateway handles plain text,
multipart/alternative with a plain-text part, and multipart/mixed with named or
explicit attachment parts (base64, quoted-printable or 7bit/8bit). Up to three
attachments may total 1 MiB decoded; the wire limit is 2 MiB and the text body
limit is 64 KiB. Unsupported or malformed MIME is not partially delivered.
HTML alternatives are not rendered. HTML-only messages, unsupported MIME
structures and OAuth-only accounts remain outside this gateway.

Attachment names are normalized for safe download. Files are private database
records, never placed in the WordPress Media Library or public file catalog.
Only the owner of a visible approved Personal Mail message can retrieve its
files from browser Personal Mail or via authenticated POP3S. Downloads are
forced as application/octet-stream; files are not scanned or executed by the
BBS. The terminal displays an attachment notice; Packet, JS8 and QWK do not
transfer these file bytes. Successful provider receipts prevent re-imports
and are preserved even after local message removal. Provider copies are only
deleted after durable local delivery and receipt storage. Incoming attachment
bytes are cleared during collection after the corresponding local mail row is
purged.

To send from WordPress Personal Mail, enter `SMTP:recipient@example.org` and
leave the Home BBS route blank, select normal delivery and optionally select
up to three files in **Internet mail attachments (SMTP only)**. The WordPress/PHP
upload and POST size settings must permit the selected files. From the packet
terminal use `SP SMTP:recipient@example.org` for text only. An authorized user
of the SMTP submission service can use the Internet address directly in their
email client and attach supported MIME files. Outbound attachments are queued
with the message, retained on retries and cleared on provider acceptance or
permission revocation; failed queue records expire under the existing 30-day
cleanup.
Messages sent via the provider are tracked separately from packet forwarding.
The Personal Mail compose page shows recent ISP submission outcomes for the
signed-in user. **Accepted by provider** confirms SMTP acceptance by the
provider. The provider handles onward delivery and any later bounce.

### Preview and enable Packet Personal Mail rules

In **Anything Goes BBS → Mail & Forwarding → Forwarding partners**, open **Packet Personal Mail rules** above the partner cards.
Rules apply to new Packet Personal Mail submitted through the web,
terminal, or SMTP submission service. Enter one rule per line as
`FROM TO VIA ACTION [TARGET]`. Callsigns and routes match exactly, `*`
matches any value, and `-` in the VIA column matches a blank route.
Rules are evaluated in order and the first match wins.

- `* K1OLD * REWRITE K1NEW@BBS.#CO.USA` changes the destination.
  A replacement callsign without an @route lets normal routing resolve it.
- `* K2ABC - ROUTE BBS.CO.USA` supplies a route only when one was omitted.
- `K1ABC K2XYZ * HOLD` stores the message in the private outbox for
  operator review. The hold reason includes the rule line number.
  Release a selected queue ID with the sysop terminal command `UH <id>`.

Enter test callsigns and an optional route, then click **Preview rule** to
test the draft without saving it or sending any mail. The preview shows the resulting address and normal packet routing decision, including the selected partner when one matches. Winlink redirection is evaluated at submission. To use the rules,
check **Apply rules to new Packet Personal Mail** and save. Existing queued
messages, incoming FBB, bulletins, FidoNet, and direct Internet mail via
`SMTP:` keep their existing handling.

### Replace the KO4YAW NNTP bulletin shortcodes

Anything Goes BBS can render the existing three public pages from its Packet Bulletin
tables. Keep WordPress page IDs `16644`, `16757`, and `16946` and the existing
shortcodes `[ko4yaw_get_bull_groups]`, `[ko4yaw_get_bull_list]`, and
`[ko4yaw_get_message]`. Keep their permalinks and the `groupname` and
`message_id` query parameters. Anything Goes BBS reuses the original table and reader
styles. It makes no NNTP requests or schedules NNTP cache refreshes.

1. Take a consistent, read-only copy of LinBPQ's `DIRMES.SYS`. Convert a
   supported format-2 snapshot with the script from the Anything Goes BBS Git checkout.

   ```sh
   python3 scripts/export-linbpq-bulletin-index.py /path/to/DIRMES.SYS ko4yaw-article-index.csv
   ```

   The exporter validates the format used by the reviewed LinBPQ revision.
   For a different format, prepare a CSV with the columns
   `groupname,message_id,bid,date`. The optional date preserves the old
   list display. The BID must identify the original message. Never derive
   the legacy number from Anything Goes BBS's per-area numbering.
2. Open **Anything Goes BBS → Content & Services → Legacy bulletin pages**. Upload the CSV and enter
   only the old NNTP group names you want accessible without a login.
   Saving with the compatibility checkbox off lets you review mapping
   coverage while the old plugin still owns the pages.
3. Review the number of available local messages for each group. If a
   mapped BID is missing, restore the bulletin from an existing backup or
   import its BPQ text archive using the original BID. A mapping CSV
   contains identities and dates, so it cannot restore missing bodies.
4. Enable the compatibility shortcodes and deactivate the old plugin.
   Anything Goes BBS leaves existing shortcode handlers in place while both are active.
   Check representative indexed message URLs against their expected BIDs
   and test the links as a signed-out visitor before removing the old plugin.
   Clear any page cache after cutover.

Anything Goes BBS keeps imported article numbers fixed. Locally received bulletins
without an imported mapping use IDs above the LinBPQ range. An unmapped
legacy number displays an unavailable-message notice. New local articles
appear under the LinBPQ-style group formed by bulletin area and
distribution, provided that group has been explicitly approved for public
display. Disabled areas, private mail and quarantined messages stay out of
the public views.

## WordPress administration screens

Open **Anything Goes BBS** as a WordPress administrator. Use **Find a setting or former menu item** to locate existing pages. The [administration map](WordPress-Administration.md#previous-menu-names) lists the former names and the tasks that open them. Enable Amateur Radio Packet Mail under Station Setup before configuring dependent services.

| Section | First installation checks |
| --- | --- |
| Dashboard | Review service status, worker build, restart helper and path watchers. |
| Station Setup | Save identity and enabled features. Set terminal preferences and preview the caller menu. |
| Users & Security | Approve callers, import BPQ identities, verify packet flags and select authentication and mail policies. |
| Ports & Radio | Configure AX/IP and NET/ROM on Port 1, Telnet and SSH on Port 2, then each radio port separately. |
| Mail & Forwarding | Check packet delivery, FBB partners, BinkP, echomail, Winlink, NNTP and ISP mail as applicable. |
| Content & Services | Configure files, pending uploads, packet chat, doors, JS8 bulletins and microblog. |
| Reports & Logs | Validate incoming and outgoing traffic, bulletin traces and optional radio logging. |
| Maintenance & Recovery | Review quarantine, inbound spool, FBB recovery and retention before scheduling cleanup. |

## MHEARD history

Open **Packet Station → Station Pages → Display MHeard** with an approved linked packet profile. Select a port, a date, and **UTC** or **Local time**. Local time uses the WordPress site time zone for both the day boundary and the displayed timestamps. The result lists the latest retained observation for each callsign on that date.

- **Port 1** uses retained receive events from `/var/lib/cm-fido-packet/axip.jsonl` and the latest AX/IP snapshot. Older dates depend on the events the worker recorded and which logs are still retained and readable. If the worker uses a custom `--log` path, define `CM_FIDO_PORT1_LOG` in `wp-config.php` with that same absolute path.
- **Port 2** stores the latest authenticated terminal activity per callsign. Later activity can replace an earlier date's entry. The terminal record is not a multi-day archive.
- **KISS ports** use their persistent per-port MHEARD logs. Numeric and date-suffixed log rotations are included, including readable gzip archives. A port's retained history remains selectable after its card is removed.
- **JS8Call, JS8Net and JS8Modem ports** record decoded source callsigns and UTC times in `/var/lib/cm-fido-js8/mheard-port-<port>.jsonl` by default, or the configured JS8 state directory. No message text is stored there. The shared log-retention policy applies. Records begin after the updated JS8 worker is installed and restarted; prior JS8 activity is not reconstructed. Callsigns are unverified observations.

## Visitor and operator pages

These examples use the default **BBS URL Slug**, `cm-fido`. Change it under **Anything Goes BBS → Station Setup → Station identity**. WordPress refreshes the rules automatically and retains the original default-prefix URLs. The paths below are relative to the WordPress site's public URL. If the routes return 404 after activation, check that WordPress pretty permalinks work and save **Settings → Permalinks** to refresh the rewrite rules. Packet routes require the packet feature to be enabled. Mail and posting views enforce the appropriate login and account permissions.

| Path | Purpose |
| --- | --- |
| `/cm-fido/` | BBS landing page, with links to netmail, echomail, and the Packet Station when enabled. |
| `/cm-fido/?mailbox=in` | Unified Inbox for the signed-in account. Use `?mailbox=sent` for Sent Mail, `?mailbox=trash` for Inbox trash and `?mailbox=sent-trash` for Sent trash. |
| `/cm-fido/?caller_files=1` | Signed-in caller file catalog when enabled. Open it from the **Files** tile. |
| `/cm-fido/netmail/` | Private FidoNet inbox and outbound status. Use `compose/` for a new message, `<id>/` for an inbox message, and `outgoing/<id>/` for an outbound item. |
| `/cm-fido/echomail/` | Echomail group directory and subscriptions. An area opens at `<tag>/`, a post at `<tag>/<number>/`, a thread at `<tag>/thread/<number>/`, and the composer at `<tag>/new/`. |
| `/cm-fido/packet/` | Packet Station home and navigation. |
| `/cm-fido/terminal/` | Optional Web Terminal for an approved linked WordPress account. |
| `/cm-fido/packet/js8map/` | Signed-in JS8 Received Map with heard stations and, when authorized, station query controls. The original `?cm_fido_route=packet-js8-received` link still opens it. |
| `/cm-fido/packet/mheard/` | Heard stations by port and date, in UTC or the site time zone. |
| `/cm-fido/packet/kiss/` | Configured KISS ports, modem status, recent MHEARD, and frame headers. |
| `/cm-fido/packet/routes/` | Live Port 1 link and neighbor route status. |
| `/cm-fido/packet/nodes/` | NET/ROM node directory. Append the node callsign to open its route detail. |
| `/cm-fido/packet/white-pages/` | Search packet callsigns, names, and Home BBS routing information. |
| `/cm-fido/packet/bulletins/` | Packet bulletin area directory. Open `<tag>/` for an area, `<tag>/<number>/` for an individual bulletin, or `compose/` to post with permission. |
| `/cm-fido/packet/personal/` | Packet-only personal mail and JS8 pickup options. Append `<id>/` to read a message or `compose/` to send with permission. |
| `/cm-fido/packet/chat/` | Signed-in web chat with shared topics, online users, and direct messages. Requires Packet Chat to be enabled. |
| `/cm-fido/packet/profile/` | Request or manage your packet callsign profile and see its approval status. |

## Optional JS8Call radio port

Choose the backend that matches the remote application. The steps here configure JS8Call TCP. For JS8Modem use the [authenticated TCP instructions](#js8modem-authenticated-rf-backend). JS8Net provides receive-only observations. Before leaving listen-only mode review [automatic responses](Web-Sysop-Guide.md#js8-port-settings-and-verification) and the configured requester cooldown.

JS8Call runs on the radio host and handles audio, rig control, timing and PTT. Anything Goes BBS uses the JS8Call TCP API through a separate PHP worker. Use a private connection or restrict the radio host’s API to the Anything Goes BBS host. The API accepts rig and transmit commands.

1. In JS8Call **Settings → Reporting**, enable the **TCP Server API** and choose the listen address and port. Enable **Accept TCP Requests** when Anything Goes BBS will send API commands. The Anything Goes BBS card defaults to TCP **2242**. Enter the actual number shown under **TCP Server Port** in JS8Call. The Anything Goes test setup used **2442**; the UDP API setting is separate.
2. In **Anything Goes BBS → Station Setup → Enabled features**, enable **Amateur Radio Packet Mail**. Set **NODECALL** and the local Maidenhead **LOCATOR** under **Station Setup → Packet identity**. In **Ports & Radio → Radio ports**, add an unused logical port, choose **JS8 (JS8Call TCP)**, enter the radio host and TCP API port, and save the enabled card with **Listen only** checked. Keep JS8Call’s own automatic transmissions off during receive-only testing.
3. Install the systemd unit from the deployed plugin. Adjust the example plugin path for your site, then set the effective `WP_ROOT`, `WP_SERVER_NAME` and `ExecStart` in the unit. The example runs as `www-data`; the WordPress web process and terminal workers need read access to the JS8 state snapshots. Keep those files private when adjusting ownership or permissions. Systemd creates `/var/lib/cm-fido-js8` through `StateDirectory`.

   ```sh
   plugin_dir=/var/www/wordpress/wp-content/plugins/anything-goes-bbs
   sudo install -m 0644 "$plugin_dir/worker/cm-fido-js8.service" /etc/systemd/system/cm-fido-js8.service
   sudoedit /etc/systemd/system/cm-fido-js8.service
   sudo systemctl daemon-reload
   systemctl show cm-fido-js8.service -p ExecStart -p User -p Group
   sudo systemctl enable --now cm-fido-js8.service
   sudo journalctl -u cm-fido-js8.service -n 30 --no-pager
   sudo cat /var/lib/cm-fido-js8/status.json
   ```

4. Verify that the JS8 card or status file shows `connected`, then wait for a fresh decode to confirm reception. Sign in to Telnet, SSH or the browser terminal with an approved linked Packet profile and run `MON <port>` from the Node prompt. Watch for `RX.ACTIVITY`, `RX.DIRECTED` or `RX.ASSEMBLED` in UTC. Under **Packet Station → JS8 Received Map**, check the local pin and a remote station with a decoded grid. TCP connectivity alone establishes only API access.
5. Restart `cm-fido-js8.service` after deploying JS8 worker code or after adding or changing a JS8 port endpoint. When converting an active card from another driver, also restart its previous worker. After deploying terminal PHP changes, restart `cm-fido-telnet.service` for Telnet and browser terminal sessions and reconnect. Map-only PHP, CSS and JavaScript changes just require reloading the web page.

### JS8 transmit setup and verification

[JS8 transmit queue and receive diagnostics](Web-Sysop-Guide.md#js8-transmit-queue-and-receive-diagnostics) are available on JS8Call ports without schema changes. Let staged transmissions finish before upgrading. Restart `cm-fido-js8.service` and `cm-fido-telnet.service` after deployment. The queue starts unheld unless a sysop previously saved a hold. Verify the selected port with `TXQUEUE` and `RX STATUS`. No native AUTO change is needed for this upgrade. Both updated workers are required for [Console transmission feedback](Terminal-User-Guide.md#reading-transmission-feedback). Earlier requests have no recorded start or end times to display.

[JS8 group mail](Web-Sysop-Guide.md#js8-group-mail) and [microblog redistribution](Web-Sysop-Guide.md#microblog-redistribution) default off on new and existing ports. Existing modem memberships and named-author replies do not enable either option. Reload the JS8 and terminal workers after replacing the files. No schema migration is required.

[Cross-callsign web and terminal access](Web-Sysop-Guide.md#js8-cross-callsign-transmissions) defaults off. When enabled, all signed-in approved users with verified callsigns are eligible. Enter one blocked WordPress ID or callsign per line. The separate relay blacklist takes one callsign per line. Blank lists allow all otherwise eligible users and stations. Review the enabled switches before starting the workers. The native auto-reply allowlist remains separate. Its confirmation saves even in Conservative mode and takes effect for BBS managed ownership. [Check routing and delivery](Web-Sysop-Guide.md#js8-routing-and-delivery) after loading the updated JS8 and terminal workers. No schema migration is needed.

Leave both [relay roles](Web-Sysop-Guide.md#js8-relay-permissions-and-limits) off for normal direct operation. The JS8 worker needs write access to its existing private state directory for relay.json and relay.json.lock. Keep these files outside the web root. No additional service or database migration is needed. Port policy edits take effect without restarting the worker. Native JS8Call relaying has its own switch. Disable it separately before enabling incoming assessment. Confirm BBS managed ownership and keep the default `♢` end marker. Forwarding and ACK return each require explicit activation. Verify the saved settings with `RIG STATUS`. Pending RF text can be present temporarily in the private ledger. Console tracking uses a non-autoloaded WordPress option. Pending SEND bodies can reside in that option. Protect the database and its backups. Automatic SEND, persistent outgoing mailbox routing and delayed inbound deposits default off. Follow [routing setup](Web-Sysop-Guide.md#automatic-js8-routing). No external reporting service is required. Verify observed paths with `JS8 ROUTE XX9XXX 40M`, replacing the placeholder. This lookup leaves the radio idle.

Leave **Listen only** checked until the modem and station identity are ready. Before letting Anything Goes BBS transmit, configure JS8Call’s station callsign and Maidenhead grid, enable JS8Call transmit, and turn off its native heartbeat timer and heartbeat acknowledgments. For BBS replies, restrict the JS8Call auto-reply allowlist to the local base callsign alone. A blank list allows remote senders. Some native commands can respond even with AUTO off. Leave AUTO off for the default **Conservative** mode. For unattended operation with AUTO on, first save the port, then follow [Automatic Response Ownership](Web-Sysop-Guide.md#automatic-response-ownership) to select **BBS managed** and confirm your settings. The API cannot verify the allowlist. The BBS extensions `WX?` and `BULL` have their own opt-ins and can submit replies with native AUTO on.

On the JS8 port card, uncheck **Listen only** and save. **Send Heartbeat** runs a manual test. **Send Heartbeat Every** defaults to 0 (off). **Auto Respond to Heartbeats** and **Auto Reply to Queries** default unchecked. Test one action at a time with a second station. The automatic checkboxes control Anything Goes BBS’s responses; callers can send a permitted query with **Auto Reply to Queries** unchecked.

For caller query tests, use an approved account whose callsign matches the JS8Call station callsign and Packet Mail NODECALL without its AX.25 SSID. Use **Send Query** on the map or `JS8 <port> <remote-call> STATUS?` at the Node prompt. Watch `MON <port>` for the queued transmit request, modem TX/PTT events and any decoded reply. A request records what Anything Goes BBS submitted. A transmit cycle and a remote decode establish separate results.

The worker rereads **Listen only**, response ownership, heartbeat and query settings, automatic pickup, the shared weather file path, station text, and history retention for an existing endpoint. **Received activity retention** defaults to 24 hours, accepts 1–168 hours, and is capped at 2,048 entries per port. Map pins use grids received in the last 24 hours. See the [Web Sysop Guide](Web-Sysop-Guide.md#js8-port-settings-and-verification) and [Terminal User Guide](Terminal-User-Guide.md#sending-js8-station-queries).

### Local JS8 pickup

Enable JS8 Mail and RF Pickup on a JS8Call port. No schema change is needed. Load the updated terminal worker during the normal upgrade. Verify that WordPress, the terminal and the JS8 worker can append to the same private message log (daily files use mode 0640 by default). Use a common service identity or appropriate private ACLs. Verify database support for GET_LOCK and RELEASE_LOCK for concurrent guest deposits. See [local pickup](reference/js8.md) for console and Personal Mail instructions.

### Upgrading older JS8 Personal Mail installations

Install the selected current plugin ZIP over Anything Goes BBS and open WordPress Admin
once to apply the additive packet mail table upgrade. Restart the JS8 worker
and the enabled workers that serve the Node terminal. On a typical installation:

```sh
sudo systemctl restart cm-fido-js8.service cm-fido-telnet.service
```

Also restart `cm-fido-axip.service` if you offer the terminal through AX/IP or NET/ROM,
`cm-fido-kiss.service` if you offer it through KISS or BPQtoAGW, and
`cm-fido-vara.service` if you offer it through VARA. Restarting those terminal
workers disconnects active sessions. SSH connects to the Port 2 terminal worker,
so restarting `cm-fido-telnet.service` also updates SSH terminal sessions. A
restart of `cm-fido-ssh.service` is unnecessary. Web and web-terminal requests
load the updated plugin on their next request under the normal PHP deployment setup.

On the radio host, turn off automatic **HB** and **HB ACK**. Keep **AUTO** off
for Conservative BBS replies. Only use AUTO on for BBS mail after completing
the [BBS-managed setup](Web-Sysop-Guide.md#automatic-response-ownership). In the auto-reply allowlist, enter only the station callsign
(`KO4YAW` at the reference station). An empty allowlist allows remote callers
through the native command handler. Enable **Disable message relay (>) when
autoreply is enabled**. Use the private TCP API endpoint configured for this logical port.
The BBS port number and the modem TCP port serve different purposes. Keep the default
JS8Call end-of-transmission marker `♢`. Use [the sysop guide](Web-Sysop-Guide.md#js8-personal-mail)
to enable reception and RF pickup on the Packet Ports card.

## Automatic worker restart after plugin replacement

**Dashboard → Worker status** compares the shared automatic and manual restart helper
at `/usr/local/libexec/cm-fido-worker-update-restart` with the SHA-256
checksum recorded by `scripts/build-plugin.sh` in `build-info.json`.
A source checkout without build metadata uses the repository helper as
its reference. The ZIP contains only the checksum. WordPress cannot update
the root-installed script. A mismatch can also mean a local customization.
Review any differences before replacing the helper.

To refresh only the restart helper and both watchers, use the checkout
matching the installed package on the BBS host. Substitute the site's
WordPress root and PHP group. This leaves the worker service definitions
and running radio sessions alone.

```sh
sudo bash scripts/fido-worker-setup.sh --watcher-only --wp-root /var/www/wordpress --web-group www-data
```

Refresh **Worker Status** to confirm that the helper matches and both
path watchers are active. The associated one-shot services normally show
as inactive between requests.

Run the updated `scripts/fido-worker-setup.sh` from the project checkout
once on the BBS host. If your WordPress PHP process uses a group other than
`www-data`, pass `--web-group GROUP`. To install the watcher without starting
workers through setup, use `--install-only`, then enable the watcher:

```sh
sudo bash scripts/fido-worker-setup.sh --install-only
sudo systemctl enable --now cm-fido-worker-update.path
```

The watcher supports WordPress plugin upgrades, including bulk upgrades, and
**Replace current with uploaded** ZIP reinstalls, including the same version.
Both the old and new active copies should include the update hook. For the
first installation of this feature, restart workers once manually. Following
a successful replacement, let WordPress complete a fresh request so plugin
initialization and database migrations run before the notification. Failed
package installs do not request a restart.

systemd restarts running PHP workers. Stopped workers stay stopped, the ISP
timer keeps its schedule, and the SSH daemon continues to use the Port 2
worker. Running terminal sessions can disconnect. Review results with:

```sh
sudo journalctl -u cm-fido-worker-update.service -n 30 --no-pager
```

For updates made by copying files from a shell, finish the copy and load
WordPress once to apply migrations. Then explicitly notify the watcher:

```sh
date -u +%s%N | sudo tee /var/lib/cm-fido-worker-update/request >/dev/null
```

The root-installed service uses a fixed unit list and does not execute the
marker contents. Leave the marker directory owned by root with only the
marker itself writable by the WordPress group.


Use **Content & Services → Bulletins & microblog** to opt in existing Packet Bulletin areas after opening WordPress to apply the schema and rewrite updates. `BULL AREAS?` lists enabled RF areas. See the [JS8 reference](reference/js8.md#js8-packet-bulletin-queries) for listing, paging, and short-link verification. Use the [terminal guide](Terminal-User-Guide.md#retrieve-stored-js8-messages) for `MAILBOX`, `GET`, and manual or automatic pickup tests.

### Optional JS8 PSK Reporter cache

Enable the cache in General Settings on the Amateur radio packet mail card.
Keep WordPress Cron running. The optional feed requires PHP SimpleXML and HTTPS
access to `retrieve.pskreporter.info`. Cache retrieval runs in WordPress Cron.
Restart the terminal worker after installing to load the new terminal commands.

### JS8Net receive monitoring

The JS8Net receive-only backend shares passive history and group observation processing with JS8Call. Select JS8Net (WebSocket) on an existing JS8Call card or create a new card, enter the host and listener TCP port, and save. The logical port and saved JS8 service policy are retained; Listen only is enforced. Returning to JS8Call restores saved preferences (including the previous Listen only choice), but endpoint-specific BBS ownership and native relay confirmation must be renewed; inbound relay settings are shown for re-confirmation and remain inactive until then. Restart the existing JS8 worker after changing the driver or endpoint. Use a private network or SSH tunnel; JS8Net accepts radio commands without application authentication. Configure audio/CAT/PTT on the RF host.

Use PORTS, MON 8 or JS8 CONSOLE 8 (replace 8 with your logical port). Raw decoded frames show SNR, offset, mode, frame flags and fresh rig frequency when available. Locally assembled observations require first/last flags, contiguous UTC slots, bounded buffers and an unambiguous channel; missing or ambiguous fragments are not delivered as messages. History supplied in hello is not replayed. Map, Heard Groups and hearing history include passive observations; group subscriptions are unknown. RX STATUS, RX BUFFERS and RIG STATUS show read-only diagnostics for sysops. JS8Net's flattened text and flags do not establish protocol frame class or checksum-valid directed messages; microblog POST and mailbox content remain observation only, not bulletin or Personal Mail inserts. No RF transmissions, automated replies, queue submissions, tuning or group mutations are enabled through JS8Net. Those require later backend work. JS8Call remains unchanged.

### Directed JS8 weather replies

On a saved JS8Call port card, use **Save Weather File** to enter the shared APRS **Weather text file (WXFileName)** path. APRS can remain disabled and coordinates are optional for JS8. Enable **Reply to directed WX? requests** and optionally set the report location, for example `AURORA CO`. From a remote JS8Call station, send `CALLSIGN WX?`, replacing CALLSIGN with the BBS station callsign. The worker replies directly to the sender. Listen only and radio readiness checks apply. The worker skips missing, malformed, and stale observations. It uses the file’s UTC observation header when present and the file modification time when the header is absent. Zero hourly rain, rain since midnight, and solar values display as zeros. Absent fields display as `N/A`.

### Worker status and selected restarts

**Dashboard → Worker status → Services** shows the start time and current systemd state of the workers managed by the update watcher, the installed build, the build recorded by the current worker invocation, and the last watcher run. A process started before startup reporting was installed or from an unpackaged checkout may show Unknown. Release and development ZIPs carry a package identifier to distinguish builds even when they share a version number.

After installing the updated plugin, install the host-side controls once from the current source checkout:

```bash
sudo bash scripts/fido-worker-setup.sh --watcher-only
```

Use `--web-group GROUP` if the WordPress PHP writer uses a group other than `www-data`. This setup updates and starts the two watcher path units without restarting the radio workers. On Worker Status, select the running workers and choose **Restart Selected Workers**. Refresh the report to confirm the new start times and build match. The host watcher accepts only its fixed list of units, restarts only workers that are running, and uses no sudo privilege for the WordPress process. Check `journalctl -u cm-fido-worker-manual.service` if a restart batch fails.

The **Path Watchers** table on Worker Status shows `cm-fido-worker-update.path` and `cm-fido-worker-manual.path`. **Active / waiting** means that path unit is armed. Its companion oneshot service can remain inactive after a successful batch.

### JS8 frequency-aware map and terminal observations

On the JS8 Received Map, **Heard within** selects 30 minutes or 1, 2, 6, 12 or 24 hours (default 24). It works with the band filters on local pins, station cards, activity, **Who heard us?** and orange PSK Reporter pins. Select **Heard Groups** to collapse or expand the table. The browser remembers both choices across refreshes and visits.

The map accumulates up to 24 hours of available PSK observations from scheduled fetches, capped at 4,096 records. Longer windows fill as reports arrive. Changing the filter makes no external request. Terminal WHOHEARD and route evidence still use one hour.

The JS8 worker retains observations per callsign, port and band, colors local pins by band, and filters local and cached PSK Reporter reports together. Existing snapshots migrate on read. Current-band display uses the stock read-only frequency API; restart the JS8 worker using the normal authorized update process and verify current port status. No new runtime dependency or schema change. See [JS8 reference](reference/js8.md#js8-multiband-observations-and-filters) for terminal commands and live acceptance.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

### Optional radio activity archive

Optional private [Radio Activity Log](reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

The archive uses the existing JS8 worker state directory, normally `/var/lib/cm-fido-js8/radio-archive/`. No new daemon or schema migration. Ensure private permissions and sufficient disk, include the archive in backups, and restart the JS8 worker through the normal authorized installation process if its code changed. Preserve existing records; logging remains off until explicitly enabled.

### Database installation verification

On initialization the plugin checks required table columns and indexes before marking schema installers complete; an incomplete installation retries through the installer on subsequent eligible requests. If a database permission or schema error persists, check the database grants and WordPress diagnostics before using the affected feature. Admin-scoped installers require a sysop request. Existing schema versions are verified once without dropping tables.

### JS8Modem authenticated RF backend

Before first transmission, check the selected logical port under **Ports & Radio → Radio ports**. Review native modem ownership separately from BBS AUTO. Use the port’s `RIG STATUS` and [worker diagnostics](reference/js8.md#first-checks-on-a-live-port) to confirm the callsign, frequency, fresh rig sample and PTT state. An older modem may lack `RIG.GET_HEALTH`. Verify at the radio if PTT is unknown.

JS8Modem `RX.INCOMPLETE` observations show the modem reason in `RX OBS` and `MON`, for example `incomplete or unverified; missing_slot` or `complete, unverified; integrity_not_available`. A missing or malformed reason appears as `unknown`. Observations also show available audio `offset` in Hz. `dial~` is the most recent correlated dial poll (at most 45 seconds old), and `rf~` is that dial plus the offset; both are approximate, not frame-time measurements. Unavailable values are omitted. Long JS8Modem Console observations wrap to show their text and metadata. These are observations, not proof of message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. For JS8Modem, the BBS stores up to 16 group subscriptions per port in existing port settings (initially empty); the port card displays saved and heard groups together with row-level Subscribe or Unsubscribe controls; no schema migration is required. JS8Call's native list is independent and is not copied automatically. For local group mail, verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

In **Radio Ports**, select **JS8Modem (authenticated TCP)** on an existing JS8 card or create a new one. Keep the logical port and service preferences; change the host to the local SSH listener (for example `127.0.0.1`) and the TCP API port to the tunnel listener (for example `18083`). Only literal loopback addresses `127.0.0.1` and `::1` are accepted. Configure the same nonempty shared `api_token` on JS8Modem and its logical port in the BBS host's private `wp-config.php` (example for logical port 8):

```php
define('CM_FIDO_JS8MODEM_API_TOKENS', [8 => 'REPLACE_WITH_SHARED_TOKEN']);
```

Use a secret of at least 16 characters, not the example value. Do not commit or display it. The worker requires a token and authenticates before capability discovery or subscriptions; it never stores the token in the port card, status or journal. Keep the API private and use a dedicated modem with no competing transmitter clients. Start with Listen only enabled, then separately authorize TX on the modem and BBS. Existing `cm-fido-js8.service` is used; after authorized installation restart that worker to load endpoint/driver or token changes. Switching back to JS8Call requires fresh native response/relay confirmation. JS8Modem has no native AUTO/HB/relay service; BBS owns responses, subject to identity, policies and integrity gates. Native settings remain saved for JS8Call.

Use `PORTS`, `MON 8`, `JS8 CONSOLE 8`, `TRACK`, and sysop `RIG STATUS`, `FREQ`, `BAND`, `OFFSET`, `SPEED` (Normal/Fast/Slow), `HALT` and `RIG RESUME`, substituting the configured logical port. JS8Modem API v1 has no native TUNE, FILTER, FREE text or group subscription controls. HALT requests cancellation of the correlated BBS request and holds BBS TX. After connection loss during a request, eligible interruption holds can recover automatically as described above when the modem supports TX.GET_STATUS. Otherwise reconcile or cancel the request and verify the modem before manual resume. A terminal event or absent request does not prove delivery. No automatic retransmission occurs.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.

### Port 1 application queue limits

The PHP worker admits whole writes before fragmentation. By default it allows
2 MiB per station and 16 MiB across direct and NET/ROM forwarding queues.
Set `CM_FIDO_AXIP_PEER_BYTES` (4096–16777216),
`CM_FIDO_AXIP_TOTAL_BYTES` (at least the peer limit, up to 67108864) and
`CM_FIDO_AXIP_LOW_PERCENT` (10–95, default 60) in the service environment to
change these limits. Allow space for encoded messages and frame overhead.
A write larger than the peer limit cannot be queued. Existing separate child,
terminal, TCP and transport control limits still apply. These limits cover
queued bytes, excluding PHP object overhead and in-flight frames.
