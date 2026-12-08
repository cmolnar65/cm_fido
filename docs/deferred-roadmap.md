# Deferred and temporarily skipped work

This file records features that are intentionally incomplete or on hold. Update their status here when work resumes so the current scope is clear across development sessions.

## Onward FBB forwarding — live verification pending

Newly received bulletins can be queued for matching downstream cards with **Forward received bulletins** enabled. Verify delivery to two live feeds, independent acknowledgments, and routing-history loop prevention before closing this item.

## Bulletin delivery housekeeping — deferred

Add a configurable maximum queue age for pending deliveries to persistently unavailable peers. Expire the individual delivery without deleting the stored bulletin, its BID or routing history, or another partner's delivery record. Leave in-flight deliveries alone and keep expired deliveries from being recreated during reconciliation.

## Other deferred packet-mail work

- **KISS mail and routing:** Direct AX.25 terminal links and optional KISS UI operations are available. NET/ROM and FBB forwarding over KISS are deferred.
- **NTS handling:** Keep NTS traffic in private deferred storage until its delivery and user-facing handling are implemented.
- **Poll RMS user option:** The per-user Poll RMS option is recorded for future use but is not included in the current user profile implementation.
- **Winlink CMS gateway:** Defer gateway connections, CMS authentication, and Winlink mail exchange.

## BPQ IPv4 gateway (`IPGATEWAY`) — on hold

Revisit when there is a specific IPv4 host or subnet to reach across an AX.25 link. The gateway would route IPv4 traffic to those destinations. Station discovery, packet mail, FBB forwarding, and terminal access already have their own paths.

Start with opt-in static IPv4-over-AX.25 datagram routing on Port 1. Confirm the packet peer, the destination prefix, the IPv4 next hop, and the return path before configuring routes. Consider dynamic AX.25 ARP, AMPRNet IP-in-IP (`44ENCAP`), and SNMP separately if needed.

[LinBPQ gateway source](https://github.com/g8bpq/linbpq/blob/228047d76f410e13a564fb00787516f69b96ff44/IPCode.c)

## Terminal sysop commands — on hold for review

- **BBS:** Evaluate `DOHOUSEKEEPING`, `EXPORT`, `IMPORT`, `REROUTEMSGS`, `SETNEXTMESSAGENUMBER`, `SHOWRMSPOLL`, and `UH ALL` / `UH <message numbers>`. Also evaluate whether `FWD` and `EU <callsign>` should support changes from the terminal. Their existing terminal handlers display forwarding partners and user flags.
- **Node:** Evaluate `MHEARD <port> CLEAR`, `LINKS RESET`, `NODES ADD` / `NODES DEL`, and `ROUTES <call> <port> <quality>`.

Implementation is on hold until the sysop commands have been reviewed and selected.

## FidoNet terminal netmail access

- **View all netmail:** Defer a terminal command that allows sysops to open all local netmail messages.
- **View another user's mailbox:** Defer selecting and opening an individual user's mailbox from the terminal. The current sysop queue view exposes delivery metadata.
