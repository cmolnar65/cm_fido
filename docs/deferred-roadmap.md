# Deferred and temporarily skipped work

This file records packet-mail features that are intentionally incomplete or on hold. Update their status here when work resumes so the current scope is clear across development sessions.

## Automatic onward FBB forwarding — on hold

Scheduled FBB delivery of locally queued packet mail and bulletins is implemented. The remaining work is to queue received bulletins for eligible downstream partners while preserving raw content and routing lines and enforcing loop and BID checks.

## Other deferred packet-mail work

- **NTS handling:** Keep NTS traffic in private deferred storage until its delivery and user-facing handling are implemented.
- **Poll RMS user option:** The per-user Poll RMS option is recorded for future use but is not included in the current user profile implementation.
- **Winlink CMS gateway:** Defer gateway connections, CMS authentication, and Winlink mail exchange.

## Terminal sysop commands — on hold for review

- **BBS:** Evaluate `DOHOUSEKEEPING`, `EXPORT`, `IMPORT`, `REROUTEMSGS`, `SETNEXTMESSAGENUMBER`, `SHOWRMSPOLL`, and `UH ALL` / `UH <message numbers>`. Also evaluate whether `FWD` and `EU <callsign>` should support changes from the terminal. Their existing terminal handlers display forwarding partners and user flags.
- **Node:** Evaluate `MHEARD <port> CLEAR`, `LINKS RESET`, `NODES ADD` / `NODES DEL`, and `ROUTES <call> <port> <quality>`.

Implementation is on hold until the sysop commands have been reviewed and selected.

## FidoNet terminal netmail access

- **View all netmail:** Defer a terminal command that allows sysops to open all local netmail messages.
- **View another user's mailbox:** Defer selecting and opening an individual user's mailbox from the terminal. The current sysop queue view exposes delivery metadata.
