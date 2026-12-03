# Fido For WordPress (`cm_fido`)

Initial plugin and host-side BinkP handshake listener for connecting WordPress to FidoNet-style private mail and echomail.

## Current scope

- Administrator-only system identity settings under **Settings → Fido For WordPress**.
- Validates the primary and additional local FTN AKAs.
- Forms local BinkP identity values and echomail origin metadata.
- Includes a host-side, handshake-only BinkP answering service in `worker/`.
- Writes handshake events to a private JSON Lines log and can also send summaries to Linux Syslog.
- Includes the plugin icon at `assets/cm-fido-icon.png`.

This proof of concept does not exchange, accept, or save packet files. It does not store private messages or echomail yet. The listener accepts only the BinkP no-password marker (`M_PWD "-"`), replies `M_OK non-secure`, records the attempt as unauthenticated, and closes before file transfer. Other password values are rejected without being logged.

## System configuration fields

- **BBS name** — BinkP `SYS` and the echomail origin name.
- **Sysop name** — BinkP `ZYZ`.
- **Primary and additional AKAs** — local addresses sent in `ADR` and used as packet origin addresses. Use addresses assigned to this system.
- **City, state/province, country** — combined for BinkP `LOC`.
- **Inbound hostname and port** — advertised endpoint for a separate mailer/listener; default BinkP port is 24554.
- **PHN contact value** — optional BinkP greeting value.
- **NDL capability string** — BinkP capability description, default `115200,TCP,BINKP`.

The plugin derives `VER` from its name and version and uses UTC for BinkP `TIME`. Packet passwords and session credentials belong to individual remote-node links. Echo area tags and `SEEN-BY`/`PATH` data belong to individual areas and messages.

## Remote-node credentials

Under **Settings → Fido For WordPress → Remote-node credentials**, add one row for each remote FTN address. For the laptop handshake test, use `1:999/998`; the server's local AKA remains `1:999/999`.

- **BinkP session password** is the password negotiated during the BinkP connection. Use the exact secret configured by the remote peer.
- **FTN packet password** is the separate password carried in packet headers. It is limited to eight letters or digits and saved in uppercase.
- **Enabled** records whether the peer should be enabled for later transport use. **Remove node** deletes the row.

Password inputs are blank when the page loads. A blank input keeps the saved value; select **Clear** to erase it. Credentials are stored in a separate, non-autoloaded WordPress database option and are not exposed through the plugin's REST settings. WordPress database backups include option data, so handle those backups as containing credentials.

The current handshake-only listener does not read these settings yet. It still accepts only the no-password marker and rejects password-authenticated sessions. The credential screen prepares the per-node configuration; the next transport change must connect it to BinkP authentication before these values can authenticate the laptop.

## Install and start the Linux handshake listener

The WordPress plugin supplies the PHP worker and a systemd unit template. WordPress activation does not start a network listener; a Linux administrator installs and manages the service separately. The listener needs PHP CLI and an available TCP port, normally 24554. It runs as an unprivileged service account and stores its JSONL log outside the web root in `/var/lib/cm-fido/handshakes.jsonl`.

1. Install and activate the plugin ZIP. In **Settings → Fido For WordPress**, save the BBS name, sysop, local AKA, and location. Use an assigned AKA for public network traffic; reserve test addresses for controlled testing.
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

The handshake record labels remote `ADR` values and greeting fields as unverified input. A successful no-password handshake proves only that the two endpoints exchanged the BinkP setup frames. It does not authenticate the peer or enable mail transfer. Do not treat the current listener as a production mailer.

To stop and disable the listener:

```sh
sudo systemctl disable --now cm-fido-binkp
```

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later
- For the host listener: PHP CLI, stream sockets, systemd (for the supplied unit), and optional PHP Syslog support

## Standards basis

The initial fields follow BinkP `SYS`, `ZYZ`, `LOC`, `NDL`, `TIME`, `VER`, optional `PHN`, and `ADR` session data; FTN Type-2+ addressing; and echomail area/origin/routing conventions. The listener implements only the BinkP session setup needed for a no-password probe.
