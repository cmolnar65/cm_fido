# Personal Mail

These menu paths apply to development after the 0.6.1 checkpoint. Compare the installed Git revision in the BBS footer or with `VERSION` at the terminal before using the menus below.

BBS home, Personal Mail, interactive terminal sign-in, direct `MAIL` commands, and guided mail use the same mailbox summary. **Unread Inbox** shows unread items out of the caller's visible Inbox total. **Pending delivery** counts queued, active, and deferred sent records. The counters refresh when the view opens or a message is read. Local SYSOP replies share read state between their authorized readers. Expert and automated BBS sign-in use their existing prompts.

## Choose the view

| Goal | Web | Interactive terminal |
| --- | --- | --- |
| Incoming or outgoing mail | Messaging → Combined Inbox or Sent & Queued | Messaging on the Main Menu, `GUIDE IN` or `GUIDE SENT` |
| Search | Use the folder, mode, order and text controls | `GUIDE SEARCH` or `GUIDE FINDOUT` |
| Write a new message | Choose **Compose** for a text message. For attachments or local JS8 pickup use the service’s own composer. | `GUIDE WRITE` asks for port, mode, destination, subject and body. |
| Reply or forward | Open the message and choose an available action | Open a numbered row and type `R` or `F`. Sent messages can be forwarded. |
| Save or reuse an address | Choose **Address book** or **Save address** from a message. Select a contact in the editor and choose **Use contact**. | `GUIDE BOOK` manages contacts. At a delivery prompt use `/BOOK`, then `/USE ID`. From an open message use `SAVE ADDRESS`. |
| Save or resume a message | Choose **Save draft** in the editor. Open **Drafts** to resume or delete one. | Use `/SAVE` while writing. Open `GUIDE DRAFTS` and choose a draft by ID. |
| Restore deleted mail | Open the corresponding trash folder | `GUIDE TRASH` or `GUIDE OUTTRASH`, select a row and type `RESTORE` |

In the guided editor, use Enter for the original mode and port when permitted. For new Packet, APRS or JS8 traffic enter the configured port number first. A forward includes the original text. Finish the body with `/EX` on a separate line, check the route and type `SEND` to submit. Use `/ABORT` to cancel. This confirmation belongs to the editor. The direct `MAIL REPLY` and `MAIL FORWARD` commands below submit immediately.

The address book and drafts belong to the signed-in, linked caller. Save a contact with its delivery mode, address and optional port. A radio contact with port 0 uses the port already selected in the editor. Drafts keep the subject and body entered so far, mode, destination, port and the original message reference for replies or forwards. In a terminal draft use `SHOW` to read the saved text, `BODY` to replace it, or `APPEND` to add to it. Mode, route and mailbox permissions are checked again when sending. If a send was interrupted and its result is uncertain, check **Sent Mail** before deleting the draft and trying again.

Open **Caller Settings** for per-mode notices. Choose web, interactive terminal, both or off for unread and pending summaries by mode. On the terminal use `SETTINGS NOTIFY` to see the current choices, or `SETTINGS NOTIFY FTN OFF` to change one. The regular Inbox and pending totals remain visible. For stations that already offer Packet Mail For or APRS notices, callers can also opt out by origin mode for Packet, JS8 and Internet. The sysop’s delivery, pickup, port and transmission settings still apply.

Moving a sent record to trash does not cancel delivery. Use the service’s queue controls before submission where supported.

A sysop can use `GUIDE REVIEW` or `GUIDE OUTREVIEW` and enter a WordPress ID, `packet:ID` or `guest:CALL`. Review is audited and preserves the owner’s read state. Observer, editor and coordinator profiles do not grant mailbox oversight.

Open **Personal Mail** on the BBS home page, or enter `MAIL` at the terminal node, BBS or FidoNet prompt. The default site path is `/cm-fido/?mailbox=in`. The older protocol-specific readers and composers remain available. **New Mail** continues to scan public areas.

**Amateur radio transmissions are public.** Anyone monitoring the frequency may receive them. The sender chooses what to transmit. The advisory does not require confirmation or inspect messages for personal information. No RF content encryption is added. Use HTTPS or SSH for account access where possible. A callsign in an RF pickup request does not prove who sent it.

## Reading and responding

The same account sees Inbox and Sent Mail on the web and terminal. An asterisk marks unread mail. Use sender, recipient or subject text, a mode filter and date ordering. Pages contain 20 entries. IDs include a folder and source prefix. Copy the entire ID, including letters.

| Terminal command | Action |
|---|---|
| `MAIL` or `MAIL IN` | Inbox |
| `MAIL SENT` | Sent Mail and queue status |
| `MAIL IN 2\|Packet\|oldest\|test` | Second page, oldest first, matching test |
| `MAIL READ ip42` | Read a specific message |
| `MAIL MODES ip42\|7` | Check reply and forward permissions for port 7 |
| `MAIL REPLY ip42\|\|\|\|Thanks` | Use the original mode and sender |
| `MAIL REPLY ip42\|JS8\|7\|K1ABC\|Thanks` | Request a JS8 reply through port 7 |
| `MAIL FORWARD ip42\|Internet\|\|user@example.org\|FYI` | Forward text with an optional note |
| `MAIL TRASH ip42` | Move this message to trash |
| `MAIL TRASH` or `MAIL SENT-TRASH` | List trashed messages |
| `MAIL RESTORE ip42` | Restore a trashed message |

Terminal actions use vertical bars between fields. A blank mode keeps the original service. Replies to Inbox messages default to the sender. A forward needs an explicit destination. On the web, select **Check modes** after changing ports. Existing service permissions, addressing, size limits and radio controls still apply. The mailbox does not silently fall back to a different mode. Forwarding copies text only. Use the original reader for attachments. An accepted queue request does not establish remote delivery.

| Mode | Address and history |
|---|---|
| Packet | CALL or CALL@BBS. New FBB personal mail records the receiving port. Port 1 covers AX/IP including NET/ROM. Other labels use the configured KISS, BPQtoAGW or VARA driver. Older records can lack port details. An explicit port must match the configured partner route. |
| JS8 | Individual callsign and enabled port. The direct JS8 send path is shared with the console. Pending status uses the request number. A completed local transmission is not proof of delivery. |
| Internet | Email address. Outbound ISP text is retained with the sent record during the provider worker's 30-day cleanup window. Attachment bytes are cleared on successful send. Older cleared bodies cannot be recovered. |
| FTN | Name@zone:net/node. A same-address reply preserves the reply reference when available. |
| APRS | Individual callsign and message port. The existing 67-character limit applies. |
| Winlink | Callsign or Internet address. The original mailbox must be enabled for outbound submission. |
| QWKnet | peer/name, including the serve- prefix where configured. Only mapped aliases may send. Acknowledged mail history starts with this change and retains the latest 100 per account and peer. |
| Local | SYSOP for terminal caller correspondence. Pending callers retain their restricted access. |

QWK/REP and POP3S/SMTP are access methods. They do not create duplicate inboxes. Packet and FidoNet read state uses the existing reader flags. Other unified flags belong to the account. Moving a pending message to trash does not cancel delivery. Unlinked terminal callers have no WordPress trash or user preferences.

Open **Mailbox help** or **Permissions and RF access** above the folder links. At the interactive node use `HELP mailbox` for the guided workflow or `MAIL HELP` for direct commands. Direct replies and forwards submit immediately.

## Sysop configuration

Use **Anything Goes BBS → Users & Security → Authentication & permissions**. Load a scope before saving overrides. Start with `default`, then a mode such as `mode:JS8`, a WordPress ID such as `user:42`, or `user:42:JS8`. A setting of Inherit leaves the broader decision in place. A `port:7` denial takes priority. User-specific permission overrides a port grant. Use the exact displayed mode names.

- Reply and forward are separate actions. The two switch permissions govern the destination mode. Switching defaults off. Grant both the appropriate switch permission and destination send permission. Mode permission never grants station credentials, an approved callsign, external sender rights or a valid route.
- Internet over RF and explicit pickup of previously read messages default off. For connected terminal sessions, the incoming port controls RF pickup. The selected outgoing port controls transmission. JS8 mailbox discovery continues to omit read messages. Users must opt into **All eligible Personal Messages** for Internet pickup. Pickup Off, group exclusion, deleted flags, validated recipient ownership, disabled ports and listen-only settings remain effective. Guest storage and guest pickup can be disabled separately. Existing guest limits and expiry stay on each port.
- For temporary emergency operations, enter the participating WordPress IDs, actual port numbers and duration in minutes (1–1440). Set zero to end early. Matching users and ports can change modes, use pickup and handle Internet-originated radio mail. Explicit port denials, transport permissions and the user's pickup preference remain in effect. Expiration is evaluated when the request is processed. It does not recall work already queued.
- Admin packet, Telnet, BPQ and SSH sign-on permissions default on. Set a distinct terminal password via HTTPS in Personal Mail before requiring separate passwords. A stored terminal password replaces WordPress password fallback. Imported BPQ and caller credentials remain independent. A radio password can still be overheard.
- Administrators may review another WordPress ID, an unlinked caller ID or an active guest callsign. Review does not alter unread status, submit mail or delete it. Administrative reads and settings changes go to the host error log. Normal access logging and review notification emails are optional. Logs omit subjects, addresses, bodies and passwords.
- The restore window defaults to unlimited. It controls visibility in unified trash. Existing Packet and FTN housekeeping policies control permanent removal. Review those policies before enabling them. Delivery queues, BID evidence and recovery records retain their existing owners.
- Optional incoming ISP attachment scans require WordPress Cron, /usr/bin/timeout, /usr/bin/clamscan and current local virus definitions. The event stores the receipt key and owner, then rechecks the receipt at scan time. Scan results are advisory. Files are never executed or uploaded to a scanning service. Missing scan results do not imply clean files.

Use a disposable WordPress database for `bash scripts/check-plugin.sh`. Plugin Check remains on demand. After a future upgrade, compare installed and running worker revisions before conducting live operator tests.

## ANSI message reading

New FTN Echomail and Netmail imports retain the exact original ANSI message body, including FTN control lines, in the same database row as the message. The nullable `ansi_source` field contains two Base64 strings separated by one period. The first holds the original body bytes. The second holds the charset-decoded display portion before control filtering. The encoding is for binary storage. Access follows the message's existing permissions. Include these fields in protected database backups. The separate `body` field supplies readable text for search, quoting and plain readers. Existing messages and duplicate keys are left in place.

- **Web** — Use Show ANSI, Show plain text and Show original text in the reader. The original view shows the decoded display portion with control characters made visible. Private transport metadata stays out of all three panels. Narrow screens can scroll artwork horizontally. Each message in a thread has its own controls.
- **Terminal** — ANSI-capable sessions receive colors and underlining generated by the BBS. For a classic screen use 80 columns and match the caller's UTF-8 or CP437 preference to the terminal. Narrower screens wrap. ASCII and radio sessions receive plain text. The message cannot address the actual terminal cursor.
- **QWK** — The web download form offers Include ANSI colors. The default follows Caller Settings, with ASCII selecting plain text. Classic QWK encodes text in CP437, reserves byte E3 for line endings and substitutes unsupported characters. For a reader that displays color codes literally, uncheck the option on a new download. Recovery returns the previously staged packet. QWKnet exchange is separate.
- **Older imports** — When ESC was already removed, the reader can infer some patterns from a combination of color and cursor or reset codes. Original text shows what remains. No database backfill can recover missing bytes.

The renderer handles static 16-color artwork, cursor motion, overwrite, save/restore, line erasure and screen clearing within a bounded canvas. Unsupported control strings and terminal queries are never replayed. It does not emulate a live session or reproduce animation. Limits include 128 KiB of display input, 65,536 written cells, 1,024 columns, 2,048 rows and 8,192 controls or style runs. Over-limit messages use a plain fallback. Terminal and QWK length limits still apply.

After installing, verify the schema upgrade and reload the affected long-running workers with the same build as the plugin. Check a new FTN import, an older ANSI example, a normal message and a mixed thread. Verify paging, the return to the prompt, and colored and plain downloads in your offline reader.
