# Fido For WordPress (`cm_fido`)

Initial plugin and host-side BinkP receive listener for connecting WordPress to FidoNet-style private mail and echomail.

## Current scope

- Administrator-only system identity settings under **Settings → Fido For WordPress**.
- Validates the primary and additional local FTN AKAs.
- Downloads, validates, parses, and indexes the FidoNet distribution nodelist in a dedicated WordPress database table.
- Forms local BinkP identity values and echomail origin metadata.
- Includes a host-side BinkP answering service in `worker/` that receives and validates inbound Type-2/Type-2+ `.pkt` files.
- Stages packet files in a configurable directory outside the web root and records redacted session and packet metadata in a private JSON Lines log; it can also send summaries to Linux Syslog.
- Includes the plugin icon at `assets/cm-fido-icon.png`.

The receive phase accepts uncompressed `.pkt` files up to 10 MiB each and 25 MiB total per session, with a 10-file limit. It checks packet framing, source and destination AKAs, and a configured FTN packet password, then stages the file using a generated name and records its SHA-256 and validation status. It does not yet toss messages into private or echo mail stores, send outbound files, unpack compressed packets, or automatically deliver unauthenticated mail. Unauthenticated packets remain quarantined for later review. A configured peer with a BinkP session password must use CRAM-MD5; it cannot fall back to no-password or plaintext authentication. Unconfigured peers may use no-password sessions, but their packet files remain unverified and quarantined.

## Planned message portal

The user-facing message interface will live under the site's `/cm-fido/` URL prefix, rendered through WordPress rather than served from a physical directory. Planned routes include:

- `/cm-fido/` — Fido dashboard.
- `/cm-fido/netmail/` — private-message inbox.
- `/cm-fido/netmail/compose/` — compose private netmail.
- `/cm-fido/netmail/{message-id}/` — view a private message.
- `/cm-fido/echo/` — available echo areas.
- `/cm-fido/echo/{area}/` — read an echo area.
- `/cm-fido/echo/{area}/{message-id}/` — view an echomail message.

The portal will use WordPress login and access checks for private messages; system configuration and node administration will remain in **wp-admin**. These routes describe the planned interface and are not implemented yet. WordPress rewrite rules will map the paths to plugin screens and will be refreshed when the plugin is activated.

## System configuration fields

- **BBS name** — BinkP `SYS` and the echomail origin name.
- **Sysop name** — BinkP `ZYZ`.
- **Primary and additional AKAs** — local addresses sent in `ADR` and used as packet origin addresses. Use addresses assigned to this system.
- **City, state/province, country** — combined for BinkP `LOC`.
- **Inbound hostname and port** — advertised endpoint for a separate mailer/listener; default BinkP port is 24554.
- **Inbound packet directory** — absolute filesystem path outside the web root where the service stages received packet files. Default: `/var/lib/cm-fido/inbound`.
- **PHN contact value** — optional BinkP greeting value.
- **NDL capability string** — BinkP capability description, default `115200,TCP,BINKP`.

The plugin derives `VER` from its name and version and uses UTC for BinkP `TIME`. Packet passwords and session credentials belong to individual remote-node links. Echo area tags and `SEEN-BY`/`PATH` data belong to individual areas and messages.

## Nodelist directory

Under **Settings → Fido For WordPress → FidoNet nodelist**, an administrator can download and update the local directory manually. The update downloads the full list from `https://nodelist.5001.ru/download/latest?domain=fidonet`, checks its FTS-5000 header CRC, parses the hierarchy and node fields, and replaces the indexed directory rows only after the download and parse succeed. A failed or unchanged download leaves the existing rows in place. The settings screen shows the stored edition, entry count, last check time, last successful update time, and a directory search.

Scheduled updates are enabled by default and check daily at 3:00 a.m. in the WordPress site timezone. A check only rewrites the table when parsed directory entries have changed. Administrators can disable scheduling or select a weekly check and day from the same screen. WordPress cron is traffic-triggered, so a scheduled event runs when WordPress next processes cron after its due time. Changed imports and errors are written to the PHP error log, which is typically available in the Apache error log for web-triggered cron or manual updates. The settings screen shows the edition, last check, last successful directory refresh, and any recent update error.

The full file is used instead of NODEDIFF files so a missed or out-of-order diff cannot leave the directory out of sync. Remote-node passwords remain in the existing credential settings; public nodelist data never supplies or changes credentials.

In **Remote-node credentials**, each row includes an optional nodelist search. Search by FTN address, system name, location, or sysop, then select an entry to fill the row's address and show its current public listing and advertised BinkP endpoint. The address field remains editable, and a valid address may be saved even when it is absent from the nodelist, including test nodes. BinkP and packet passwords are always entered separately by the administrator.

## Remote-node credentials

Under **Settings → Fido For WordPress → Remote-node credentials**, add one row for each remote FTN address. For the laptop handshake test, use `1:999/998`; the server's local AKA remains `1:999/999`.

- **BinkP session password** is the password negotiated during the BinkP connection. Use the exact secret configured by the remote peer.
- **FTN packet password** is the separate password carried in packet headers. It is limited to eight letters or digits and saved in uppercase.
- **Enabled** records whether the peer should be enabled for later transport use. **Remove node** deletes the row.

Password inputs are blank when the page loads. A blank input keeps the saved value; select **Clear** to erase it. Credentials are stored in a separate, non-autoloaded WordPress database option and are not exposed through the plugin's REST settings. WordPress database backups include option data, so handle those backups as containing credentials.

The listener uses the **BinkP session password** for CRAM-MD5 authentication. After the handshake, it checks the **FTN packet password** in an inbound packet when one is configured for the matched peer. A node marked disabled is rejected. If a configured node has a BinkP password, the listener requires a valid CRAM-MD5 response and rejects no-password and plaintext attempts. Packet password and source/destination mismatches are staged with a quarantine status; they are not tossed into mail stores.

For a laptop test, the local command-line probe supports CRAM-MD5 without putting the secret in the command arguments. From the repository checkout, enter the same secret saved for `1:999/998` into a temporary environment variable, then run:

```sh
read -r -s -p 'BinkP password: ' CM_FIDO_BINKP_PASSWORD
printf '\n'
export CM_FIDO_BINKP_PASSWORD
php test_script/ftn_binkp_host_probe.php cmolnar.com --from=1:999/998 --expect=1:999/999 --password-env=CM_FIDO_BINKP_PASSWORD
unset CM_FIDO_BINKP_PASSWORD
```

The probe should report `M_OK secure`. Use the exact same case-sensitive BinkP session password on both systems. Do not put the password itself in the command line or logs.

To exercise inbound file transfer, use `test_script/ftn_binkp_payload_probe.php`. It builds a small Type-2 packet in memory with a synthetic private message to `Sysop`, connects from `1:999/998` to the server's `1:999/999`, and sends that packet using BinkP. The server's `M_GOT` response confirms it accepted and staged the file; it does not mean that the message was delivered into a mail store. If the server has an FTN packet password saved for the laptop peer, pass that secret through a second environment variable as shown:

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

The script sends one generated packet and does not read arbitrary files from your laptop. The packet password is uppercased to match the plugin's FTN packet-password storage convention. If no FTN packet password is configured for the peer, omit `--packet-password-env` and leave that variable out. After the probe, check `/var/lib/cm-fido/handshakes.jsonl` and the configured inbound directory for the packet's validation status.

## Install and start the Linux BinkP receive listener

The WordPress plugin supplies the PHP worker and a systemd unit template. WordPress activation does not start a network listener; a Linux administrator installs and manages the service separately. The listener needs PHP CLI and an available TCP port, normally 24554. It runs as an unprivileged service account, stores its JSONL log outside the web root in `/var/lib/cm-fido/handshakes.jsonl`, and creates the configured inbound directory on startup if it does not exist. The service account must be able to write to the configured path. After changing plugin files or the receive directory, restart `cm-fido-binkp` so the running worker reloads the code and settings.

1. Install and activate the plugin ZIP. In **Settings → Fido For WordPress**, save the BBS name, sysop, local AKA, location, and inbound packet directory. Use an assigned AKA for public network traffic; reserve test addresses for controlled testing. The default `/var/lib/cm-fido/inbound` works with the supplied systemd unit's `www-data` account on a typical Debian/Ubuntu host.
2. Confirm PHP CLI is installed and find its path with `command -v php`. Confirm port 24554 is available with `sudo ss -ltnp | grep ':24554'`.
3. Copy the unit template into systemd:

   ```sh
   sudo cp /var/www/wordpress/wp-content/plugins/cm_fido/worker/cm-fido-binkp.service /etc/systemd/system/cm-fido-binkp.service
   ```

   Replace the worker path `/var/www/wordpress/wp-content/plugins/cm_fido/worker/cm-fido-binkp-worker.php` with the installed plugin path. Replace `example.com` with the hostname used by the WordPress site. Adjust `/usr/bin/php`, `User=www-data`, and `Group=www-data` for the host. The worker automatically searches upward from its own installed location for `wp-load.php`, so no WordPress root argument is needed in the service. The service account must be able to read WordPress and write to `/var/lib/cm-fido`.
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

The session record marks a peer authenticated only after validating its CRAM-MD5 response against the password configured for one of its announced addresses. Greeting fields and unmatched address claims remain unverified. Each staged packet record includes the remote filename, generated local filename, byte count, SHA-256, packet source/destination, message counts, and validation/quarantine status. The worker does not log message bodies or passwords. In an unauthenticated session, it counts private netmail addressed to `Sysop` as candidates for later review; this does not deliver those messages or override packet validation.

To stop and disable the listener:

```sh
sudo systemctl disable --now cm-fido-binkp
```

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later
- For the host listener: PHP CLI, stream sockets, systemd (for the supplied unit), and optional PHP Syslog support

## Standards basis

The initial fields follow BinkP `SYS`, `ZYZ`, `LOC`, `NDL`, `TIME`, `VER`, optional `PHN`, and `ADR` session data; FTN Type-2/Type-2+ packet addressing; and echomail area/origin/routing conventions. The receive listener handles BinkP file offers and transfers for `.pkt` files, but it does not yet implement message tossing, echomail routing, packet generation, or outbound file transfer.
