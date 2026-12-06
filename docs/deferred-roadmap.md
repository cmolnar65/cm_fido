# Deferred and temporarily skipped work

This file records packet-mail features that are intentionally incomplete or on hold. Update their status here when work resumes so the current scope is clear across development sessions.

## Step 7: Outbound FBB forwarding — on hold

Outbound FBB forwarding is intentionally paused at the user's request and has not been implemented. Keep it as the final packet-mail roadmap step.

When resumed, the planned work includes:

- Per-partner bulletin area and route selection.
- B1 compressed, B2, and uncompressed proposal/transfer options.
- Preserve each bulletin's complete raw content and routing lines.
- Never forward a bulletin back to any system named in its routing lines.
- Never store or pass on duplicate BIDs.

Do not begin this step until the user resumes it.

## Other deferred packet-mail work

- **Packet forwarding partner card status:** On the administrator-only forwarding settings cards, show the last successful connection, the last successful message transfer with its direction (sent or received), and the current status. Empty polls should leave the transfer timestamp alone, and stale active states should expire. Show the next poll due when the schedule can be determined.
- **Personal and NTS handling:** Keep these messages in the private deferred queue. Do not expose or deliver them through user-facing mail until their handlers and callsign mapping are defined.
- **Local bulletin posting:** Bulletin pages are read-only for now. Local posting rights and behavior remain deferred.
- **FBB nonzero restart offsets:** The receiver currently rejects nonzero restart offsets. Safe offset/resume semantics remain a separate deferred capability; incomplete transfer records must remain recoverable.
- **Poll RMS user option:** The per-user Poll RMS option is recorded for future use but is not included in the current user profile implementation.
- **Winlink CMS gateway:** Defer gateway connections, CMS authentication, and Winlink mail exchange. Include `CMS`, `CMSCALL`, and `CMSPASS` in the Port 2 settings as configuration only. Store `CMSPASS` as plain text as requested, mask it in the admin form, and exclude it from logs. It is a separate credential from the user's WordPress password.

## Terminal sysop commands — on hold for review

- **BBS:** Evaluate `DOHOUSEKEEPING`, `EXPORT`, `IMPORT`, `REROUTEMSGS`, `SETNEXTMESSAGENUMBER`, `SHOWRMSPOLL`, and `UH ALL` / `UH <message numbers>`. Also evaluate whether `FWD` and `EU <callsign>` should support changes from the terminal. Their existing terminal handlers display forwarding partners and user flags.
- **Node:** Evaluate `MHEARD <port> CLEAR`, `LINKS RESET`, `NODES ADD` / `NODES DEL`, and `ROUTES <call> <port> <quality>`.

Implementation is on hold until the sysop commands have been reviewed and selected.

## FidoNet terminal netmail access

- **View all netmail:** Defer a terminal command that allows sysops to open all local netmail messages.
- **View another user's mailbox:** Defer selecting and opening an individual user's mailbox from the terminal. The current sysop queue view exposes delivery metadata.
