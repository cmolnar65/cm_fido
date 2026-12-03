# Fido For WordPress (`cm_fido`)

Initial plugin scaffold for connecting WordPress to FTN private mail and echomail.

## Current scope

- Administrator-only system identity settings under **Settings → Fido For WordPress**.
- Validates the primary and additional local FTN AKAs.
- Builds the local values needed for BinkP session greetings and echomail origin metadata.
- Includes the generated plugin icon at `assets/cm-fido-icon.png`.
- Keeps per-remote session and packet passwords out of the global system settings.

This first version does not yet connect to a mailer, send or receive packets, store messages, or toss inbound packets. WordPress does not provide a persistent TCP listener; inbound BinkP will need a separate mailer/worker or hosting service.

## System configuration fields

- **BBS name** — used for the BinkP `SYS` value and echomail origin line.
- **Sysop name** — used for the BinkP `ZYZ` value.
- **Primary and additional AKAs** — local FTN addresses advertised in `ADR` and used as packet origin addresses. Use assigned addresses; a point number and domain are optional.
- **City, state/province, country** — combined to form the BinkP `LOC` value.
- **Inbound hostname and port** — optional advertised endpoint, when a separate BinkP mailer accepts inbound sessions. The common port default is 24554.
- **PHN contact value** — optional BinkP greeting field for a published phone/contact value.
- **NDL capability string** — BinkP session capability description, defaulting to `115200,TCP,BINKP`.

The plugin derives `VER` from its name and version and uses the WordPress site timezone for session and message timestamps. The transport layer is planned to use Type-2+ packet addressing. Remote session credentials and packet passwords belong to individual node/link records, not to the system-wide settings page.

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later

## Standards basis

The initial field model follows BinkP `SYS`, `ZYZ`, `LOC`, `NDL`, `TIME`, `VER`, `OPT`, and `ADR` session data; FTN Type-2+ addressing; and echomail origin/area/`SEEN-BY`/`PATH` conventions. Link- and message-specific information is intentionally not treated as a system-wide setting.
