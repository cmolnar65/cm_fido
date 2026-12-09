# LinBPQ and Fido For WordPress feature comparison

Source baselines are [LinBPQ 6.0.26.1](https://github.com/g8bpq/linbpq/commit/228047d76f410e13a564fb00787516f69b96ff44) and [Fido For WordPress develop](https://github.com/cmolnar65/cm_fido/commit/8d4edc924c66ff057b837c36c55f4335709607a1). This review covers packet networking, radio and application interfaces, terminal and web access, chat, and mail. Live checks are noted separately from source coverage.

## Partial parity

| Capability | Fido coverage | Remaining difference |
| --- | --- | --- |
| AX/IP and NET/ROM | Raw IPv4 protocol 93, AX/UDP, AX/TCP master/slave, MAP controls, heard/route views, opt-in NET/ROM transit, and selected INP3 features are implemented. | Wider NET/ROM and INP3 compatibility and failover still need live verification. |
| Live node and port controls | Port 1 supports NODES polls and advertisements, start/stop for the port and MAP peers, live QUALITY/FRACK/RETRIES, heard clears, idle link reset, and manual node routes. | Equivalent controls for Port 2 and KISS, broader BPQ diagnostics, and additional live tuning remain open. Changes on Port 1 reset on worker restart. |
| Live forwarding controls | Terminal `FWD` shows partner settings and queue counts, requests a one-shot poll, and saves intervals and enable/reverse/send-immediate flags. | LinBPQ can override the saved connect script for a one-shot poll. Fido uses the saved script and time window. |
| Forwarding scripts and MBL | Supports multi-step remote commands, prompt matching, delays, time bands, basic MSGTYPE selection, and opt-in plain-text MBL via TEXTFORWARDING. MBL supports outbound offers and reverse pickup, and verified partner sessions can use it on the inbound BBS application. | BPQ ELSE reconnect branches, local modem/radio directives, and MSGTYPE size overrides remain unsupported. MBL has no binary attachment transfer. |
| KISS and digipeating | TCP KISS supports direct AX.25 terminal links, monitoring, UNPROTO, heard lists, and explicit-path digipeating. | NET/ROM and scheduled outbound FBB forwarding over KISS, native serial TNC support, and broader RF port options remain open. |
| BBS mailbox and migration | Web and terminal mail, personal/bulletin replies, area selection, and limited BPQ bulletin archive import/export are implemented. | Terminal status filters, kill/read-mail cleanup, profile commands, file listing/reading, YAPP, general BBS attachments, and full BPQ mailbase migration remain open. |
| White Pages | Incoming updates, Home BBS resolution, and terminal WP/SWP are implemented. | Generate and distribute local White Pages updates. |
| Packet mail acceptance policy | Fido has quarantine, guarded imports, and release of held outbound deliveries. | A shared LinBPQ-style hold/reject policy by sender, recipient, route, BID, type, size, and content. |
| BPQ Chat | Up to eight simultaneous peers with independent links, topic relaying, directed messages, and branch cleanup. | The implementation assumes a tree with one path between chat nodes. Two live LinBPQ peers still need interoperability testing. |
| Winlink/RMS | Mailbox polling, CMS bridging, and outbound Relay SYNC are implemented. | Reverse Relay SYNC reconciliation, native HF forwarding, and Message Pickup Station routing are deferred. |

Sources: [Fido terminal guide](Terminal-User-Guide.md), [installation guide](INSTALL.md), [deferred roadmap](deferred-roadmap.md), [LinBPQ node commands](https://github.com/g8bpq/linbpq/blob/228047d/Cmd.c), [LinBPQ mail commands](https://github.com/g8bpq/linbpq/blob/228047d/MailCommands.c), and [LinBPQ MBL](https://github.com/g8bpq/linbpq/blob/228047d/MBLRoutines.c).

## Capabilities still missing

| LinBPQ capability | Gap in Fido |
| --- | --- |
| Native modem, rig, and external application interfaces | AGW host interfaces, native VARA/ARDOP/PACTOR and rig control, and general-purpose BPQ APPLICATION slots. Fido has dedicated BBS and Chat destinations. |
| APRS | Fido supports APRS receive and station views, position and weather beacons, direct messaging, APRS-IS receive and optional KISS gating, and opt-in APRS new-mail notices. Downlink is limited to addressed messages for directly heard stations. Associated position gating remains. BPQ Mail For beacons and reverse polling use a separate protocol. |
| SMTP and POP3 | Fido supports Packet Personal Mail via POP3S and authenticated SMTP submission, plus optional upstream ISP POP3S collection and authenticated SMTP delivery. |
| IPv4 gateway | IPGATEWAY, IPv4-over-AX.25 routing, AX.25 ARP, and AMPRNet encapsulation remain deferred. |

Sources: [LinBPQ source tree](https://github.com/g8bpq/linbpq/tree/228047d), [APRS](https://github.com/g8bpq/linbpq/blob/228047d/APRSCode.c), [SMTP/POP3](https://github.com/g8bpq/linbpq/blob/228047d/MailTCP.c), and [IPv4 gateway](https://github.com/g8bpq/linbpq/blob/228047d/IPCode.c).

## Implemented and verification status

- **Browser terminal.** Fido’s WordPress-authenticated WebSocket terminal and Apache proxy setup were verified by the site operator.
- **FBB forwarding and NTS.** Direct AX.25 and inbound/outbound NET/ROM FBB mailbox sessions, per-partner onward bulletin delivery, and NTS operator workflows and opt-in push/pickup are implemented. The JNOS reverse poll was verified earlier. Live two-feed fan-out, loop prevention, and broader NTS interoperability remain open.
- **New operator controls and MBL.** Offline regressions cover sysop commands, scripted sessions, MBL reverse polling and message receipt, and multi-peer chat. Live partner checks remain open.
- **Web mail and NNTP.** The site operator confirmed NNTP login in NEO after scoping Turnstile to the WordPress login page. Broader NNTP posting and interoperability checks remain open. Packet Bulletin and Echomail lists have session-sticky Show All/Show Unread filters. The Packet area index shows total and per-user unread counts. The new filter and count screens still need deployed verification.
- **Housekeeping.** Configurable retention, reporting, and non-delivery notices are implemented. See the deferred roadmap for pending production checks.

## FidoNet gaps in the WordPress implementation

These items belong to Fido’s separate FTN/BinkP stack. Fido For WordPress has a separate FTN/BinkP stack with authentication, scheduled per-node polling and Zone Mail Hour, Type-2+ netmail and echomail, inbound ZIP bundles, subscriptions, full-name sender attribution, and mailbox ownership. Keep that stack separate from the packet BBS/FBB transport.

- **Echomail distribution to downlinks.** An area has one configured uplink, and the outbound queue selects locally authored posts. A full FTN hub needs per-area links for multiple peers, onward distribution of eligible inbound echoes, and per-link SEEN-BY/PATH and duplicate handling.
- **AreaFix server and rescan.** The plugin can send remote AreaFix commands. Its area-link table is reserved for future downlink handling. Inbound authenticated AreaFix commands and controlled backlog rescans remain gaps.
- **Outbound FTN bundles.** The worker can receive ZIP bundles. The reviewed outgoing BinkP paths build Type-2+ packets directly. Outbound packing policies and other inbound archive formats remain separate compatibility work.

Source paths: [echomail importer and delivery queue](https://github.com/cmolnar65/cm_fido/blob/8d4edc924c66ff057b837c36c55f4335709607a1/includes/class-cm-fido-echomail.php), [BinkP worker](https://github.com/cmolnar65/cm_fido/blob/8d4edc924c66ff057b837c36c55f4335709607a1/worker/cm-fido-binkp-worker.php), and [BinkP client](https://github.com/cmolnar65/cm_fido/blob/8d4edc924c66ff057b837c36c55f4335709607a1/includes/class-cm-fido-binkp-client.php).
