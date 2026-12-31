# LinBPQ and Anything Goes BBS feature comparison

## Current interoperability notes

- **Caller identity.** An authenticated BBS account uses a plain node prompt. Unlinked imported identities use the BPQ BBS bit `0x10`. Linked users use the Packet profile. An ordinary caller can also type `BBS`. Forwarding eligibility still requires the configured partner and route.
- **Current routing.** Port 1 advertises NODES with independent per-partner timers by default. Review [outbound pacing](AXIP-Rollback.md#independent-broadcast-timing) and the [sanitized BPQ excerpt](reference/bpq32.cfg.example). Direct RF polling on numbered ports is separate from NET/ROM over KISS.
- **Mail and chat.** The [unified mailbox](Unified-Mail.md) retains native addressing and permissions. The [optional Convers worker](INSTALL.md#optional-convers-peer-links) can bridge selected topics to BPQ Chat. Confirm interoperability with the actual partner.

Reviewed source baselines are [LinBPQ 6.0.26.1 master](https://github.com/g8bpq/linbpq/commit/228047d76f410e13a564fb00787516f69b96ff44) and [Anything Goes BBS develop](https://github.com/cmolnar65/cm_fido/commit/cbd728d5fcf662b4756671e9283d8602fafe6cd0). Both matched their remote branch heads at review time. The feature tables also include subsequent Anything Goes BBS develop changes. The live observations section records the narrower set exercised on the deployed site.

## Packet network and operator controls

| Capability | Anything Goes BBS coverage | Remaining LinBPQ difference |
| --- | --- | --- |
| AX/IP and NET/ROM | Port 1 supports raw IPv4 protocol 93, AX/UDP, AX/TCP master/slave, MAP controls, heard and route views, opt-in NET/ROM transit, and selected INP3 features. | Wider NET/ROM and INP3 interoperability, route failover, and NET/ROM over KISS. |
| Live node, port and forwarding controls | Port 1 has NODES polls and advertisements, port and MAP start/stop, live QUALITY/FRACK/RETRIES, heard clears, idle link reset, and manual routes. Terminal `FWD` shows settings and queue counts, saves polling settings, and requests a one-shot poll with the saved script. | Equivalent live mutation controls for Port 2 and KISS, broader diagnostics and tuning, and one-shot forwarding script overrides. Port 1 live changes reset on worker restart. |
| KISS and digipeating | TCP KISS has direct AX.25 links, live monitor, per-port heard history, UNPROTO, explicit-path digipeating, and listen-only mode. Packet and APRS receptions can share a port. | Native serial TNC support, broader RF port options, and scheduled outbound FBB over KISS. Mail For-triggered reverse pickup is already supported. |
| Native drivers and external applications | Dedicated BBS and Chat destinations, TCP KISS, BPQtoAGW and VARA HF modem connections. | AGW host APIs, native VARA/ARDOP/PACTOR and rig control, and general-purpose BPQ APPLICATION slots. |
| IPv4 gateway | Opt-in static IPv4 host routes on Port 1 through raw AX/IP MAPs and Linux TUN. Live interoperability pending. | Connected mode, IPv4 prefix transit, dynamic AX.25 ARP, and AMPRNet encapsulation. |

[Terminal guide](Terminal-User-Guide.md) · [LinBPQ node commands](https://github.com/g8bpq/linbpq/blob/228047d/Cmd.c) · [AGW interface](https://github.com/g8bpq/linbpq/blob/228047d/AGWAPI.c) · [IPv4 gateway](https://github.com/g8bpq/linbpq/blob/228047d/IPCode.c)

## BBS, forwarding and chat

| Capability | Anything Goes BBS coverage | Remaining LinBPQ difference |
| --- | --- | --- |
| BBS mailbox and client access | Web, browser terminal, Telnet, BPQTermTCP and optional SSH access. Personal and bulletin replies, area selection, and limited BPQ bulletin archive import/export. NNTP serves Packet bulletins and FidoNet echomail. Packet Bulletins and Echomail have session-sticky unread filters. Packet area lists show unread and total counts. | Terminal K and KM cover the owner’s received personal mail. NAME, QTH, ZIP, and EU cover commonly used profile operations. Broader kill selectors and shared-message administration, terminal text-file reading, YAPP, general BBS attachments, and full BPQ mailbase migration remain open. |
| Caller file catalog | Web and terminal file areas, moderated uploads, archive browsing, binary Telnet YMODEM or ZMODEM uploads and batch downloads, and opt-in YAPP downloads on connected AX.25. FidoNet TIC feeds and manual BinkP hatching use the same catalog. | AX.25 uploads and BPQTermTCP file transfers remain open. |
| FBB and onward delivery | Classic FBB and B1/B2 handling, direct AX.25 and NET/ROM mailbox sessions on Port 1, and onward bulletin delivery to eligible forwarding cards. | Live two-feed delivery, independent acknowledgments and loop prevention still need confirmation. Direct scheduled KISS FBB is implemented. NET/ROM over KISS remains open. |
| Forwarding scripts and MBL | Multi-step remote commands, prompt matching, delays, time bands, basic MSGTYPE selection, and opt-in plain-text MBL for offers and reverse pickup. Verified partner sessions can use MBL on the inbound BBS application. | BPQ ELSE reconnect branches, local modem/radio directives, and MSGTYPE size overrides. |
| BPQ Mail For | Beacon transmission on configured Port 1 and writable KISS ports. A qualifying beacon for the station or a callsign homed here can trigger reverse pickup on the receiving port. Listen-only ports can monitor the beacon without transmitting. | Live multi-port checks remain, particularly reverse pickup from an RF-only station on KISS. |
| NTS and mail policies | Private operator review and disposition, opt-in NTS push/pickup, quarantine, held-delivery release, retention and non-delivery notices. | A shared LinBPQ-style hold/reject policy across sender, recipient, route, BID, type, size and content. Broader NTS and housekeeping interoperability still needs live validation. |
| White Pages | Incoming updates, directed Personal WP transit, Home BBS resolution, and terminal WP/SWP. Opt-in partner cards send local callsign and Home BBS updates with a preview. | Live LinBPQ and JNOS exchange remains unverified. Anything Goes BBS publishes Personal batches with privacy-limited fields. |
| BPQ Chat | Up to eight simultaneous peers with independent links, topic relaying, directed messages, and branch cleanup. | Direct links, explicit digipeater paths, outbound connect scripts, and outbound NET/ROM application circuits are supported. Native inbound NET/ROM Chat and redundant topology remain open. Live verification of the new routed paths and two simultaneous LinBPQ peers is pending. |
| Winlink/RMS | Mailbox polling, CMS bridging, and outbound Relay SYNC. | Reverse Relay SYNC reconciliation, native HF forwarding, and Message Pickup Station routing. |

[LinBPQ mail commands](https://github.com/g8bpq/linbpq/blob/228047d/MailCommands.c) · [LinBPQ MBL](https://github.com/g8bpq/linbpq/blob/228047d/MBLRoutines.c) · [Deferred roadmap](deferred-roadmap.md)

## APRS and Internet mail

| Capability | Anything Goes BBS coverage | Remaining LinBPQ difference |
| --- | --- | --- |
| APRS receive, messaging and beacons | AX/IP and KISS receive, map, station, object and weather views, fixed-position and LinBPQ-style weather-file beacons, plus direct messaging with acknowledgments and retries. Opt-in APRS Mail For sends a generic alert to a configured SSID when personal mail arrives. | Wider APRS packet decoding and APRS-specific WIDEn-N digipeating beyond the existing explicit-path KISS repeater. |
| APRS-IS / iGate | Dedicated feed with server filter and status. Each gateway direction is independently opt-in. RF-to-IS can use listen-only KISS. IS-to-RF sends addressed messages to stations heard directly within 30 minutes on a writable KISS port. | Associated position gating, a configurable downlink digipeater path, and broader range/port policies. Anything Goes BBS's gateway uses KISS for RF locality decisions. Port 1 supports local APRS. |
| POP3S and SMTP submission | Packet Personal Mail retrieval with stable IDs and shared web read/delete state. Authenticated SMTP queues through existing packet routes. Both client-facing services use implicit TLS and an approved linked WordPress packet profile. | Rich mail and attachments. |
| Upstream ISP mail | A timer collects a dedicated upstream POP3S mailbox into one approved packet inbox and sends allowlisted users' outbound mail through authenticated SMTP. Persistent UIDL receipts avoid repeat imports. The worker keeps provider copies by default and verifies upstream TLS. | Shared mailbox routing to multiple packet accounts and broader MIME/attachment handling. Anything Goes BBS's gateway covers plain text and the plain-text part of multipart/alternative mail. |

[LinBPQ APRS source](https://github.com/g8bpq/linbpq/blob/228047d/APRSCode.c) · [LinBPQ mail transports](https://github.com/g8bpq/linbpq/blob/228047d/MailTCP.c) · [Anything Goes BBS installation guide](INSTALL.md)

## Verification record

- **Observed on the site.** The operator verified the browser terminal via its Apache proxy and NNTP login in NEO after scoping Turnstile to the WordPress login page. The December 8 N2NOV-7 log showed two inbound bulletins and successful NET/ROM reverse polling after a cluster of failed attempts. The filtered capture ended with a clean `FQ` and no mail offered.
- **Covered by offline checks.** Regression coverage includes live-control command handling, scripted forwarding, MBL, multi-peer chat, APRS encode/decode and gateway policy, POP3/SMTP protocol sessions, and upstream POP3 UIDL and authorization behavior.
- **Live checks still open.** APRS-IS and RF gateway operation, APRS and BPQ Mail For on mixed traffic ports, POP3S/SMTP with live TLS, ISP provider access and delivery, multi-peer chat, two-feed FBB, and deployed mailbox filter/count behavior.

## Separate JS8 work

Anything Goes BBS supports JS8Modem, receive-only JS8Net and an optional [JS8Call TCP adapter](INSTALL.md#optional-js8call-radio-port) for monitor activity, a received-station map, heartbeats and station queries. The JS8 path uses its own modem API and has a separate [interoperability roadmap](deferred-roadmap.md#js8-radio-port--next-work).

## Separate FidoNet work

Anything Goes BBS's FTN/BinkP stack has authentication, scheduled per-node polling and Zone Mail Hour, Type-2+ netmail and echomail, inbound ZIP bundles, subscriptions, and mailbox ownership. The following are FidoNet development items.

- **Multi-downlink echomail.** An area has one configured uplink, and the outbound queue selects locally authored posts. Hub operation needs per-area peer links, onward distribution of eligible inbound echoes, and per-link SEEN-BY/PATH and duplicate handling.
- **AreaFix server and rescan.** Anything Goes BBS sends remote AreaFix requests. Inbound authenticated AreaFix commands and controlled backlog rescans remain open.
- **FTN outbound bundles.** Per-uplink ZIP packaging, DOS 8.3 names, ArcMail weekday extensions and private debug copies are implemented for outbound Netmail and Echomail. Installed peer acceptance is pending. Other inbound archive formats remain open.

[Echomail importer and queue](../includes/class-cm-fido-echomail.php) · [BinkP worker](../worker/cm-fido-binkp-worker.php) · [BinkP client](../includes/class-cm-fido-binkp-client.php)
