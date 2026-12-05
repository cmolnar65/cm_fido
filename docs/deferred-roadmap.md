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

- **Personal and NTS handling:** Keep these messages in the private deferred queue. Do not expose or deliver them through user-facing mail until their handlers and callsign mapping are defined.
- **Local bulletin posting:** Bulletin pages are read-only for now. Local posting rights and behavior remain deferred.
- **FBB nonzero restart offsets:** The receiver currently rejects nonzero restart offsets. Safe offset/resume semantics remain a separate deferred capability; incomplete transfer records must remain recoverable.
- **Poll RMS user option:** The per-user Poll RMS option is recorded for future use but is not included in the current user profile implementation.
- **CMS Pass:** Deferred. This is a separate credential for future outbound connections to the Winlink server, not the user's WordPress password. Define secure credential storage when the Winlink outbound integration is scoped.
