# JS8 integration references and design

## First checks on a live port

1. In **Anything Goes BBS → Ports & Radio → Radio ports**, identify the logical port, driver, band and callsign. Replace 7 in examples with that port. JS8Net is receive-only.
2. Check BBS AUTO and Respond to @ALLCALL events. Both default on for applicable ports. Set the per-requester cooldown in minutes (1–1440, default 30). Check local operating rules before allowing automatic transmissions. The modem’s native AUTO control is separate.
3. From the terminal enter `JS8 CONSOLE 7` using the actual port. As sysop, use `RIG STATUS` for a fresh request and `TXQUEUE` for outstanding work. **Ports & Radio → JS8 diagnostics** shows the worker snapshot.
4. On JS8Modem with `RIG.GET_HEALTH` support, compare sample age, connection duration, successes and attempts, PTT, failure streak, cleanup errors and transient reads over time. An unavailable health sample is inconclusive. A reported busy transmitter should be checked at the radio before resuming transmission.

**Packet Station → Radio Ports → Received** shows an in-memory count for each connected JS8 port, starting at zero when its worker starts and resetting on worker restart. JS8Call counts nonempty `RX.ACTIVITY` events, not additional `RX.DIRECTED` or `RX.SPOT` representations. JS8Modem counts `RX.FRAME` observations, not buffer or assembly updates. JS8Net counts normalized live decoded frames, not imported history or assembled messages. Counts are independent per logical port and are not message-delivery confirmations. Waiting, disabled, stale or mismatched ports show a dash.

See the [console command reference](../Anything_Goes_BBS_JS8_Console_Command_Reference.docx), [response settings](../Web-Sysop-Guide.md#js8-port-settings-and-verification) and [radio archive](radio-activity-log.md).

These upstream repositories are read-only references. Source links for the core JS8 projects pin the revisions reviewed. Anything Goes BBS continues to use PHP for installed plugin code.

| Repository | Role and source |
| --- | --- |
| [JS8Call-improved](https://github.com/JS8Call-improved/JS8Call-improved.git) | Desktop transceiver and first adapter target. [API](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/docs/API.md), [TCP server](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/JS8_Main/MessageServer.cpp). |
| [JS8Net](https://github.com/JS8Call-improved/JS8Net.git) | Headless transceiver candidate with a separate HTTP/WebSocket API. [Architecture](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/README.md), [server](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/server/js8server.py). |
| [JS8Core](https://github.com/JS8Call-improved/JS8Core.git) | MIT-licensed C++20 modem, decoder, timing and JS8 framing engine. [Integration notes](https://github.com/JS8Call-improved/JS8Core/blob/f609849cbd3ae27e2e9b1223a6668e458556baa6/README.md). |
| [JS8Call-WX_Station](https://github.com/f4iey/JS8Call-WX_Station.git) | Reference for reporting weather station data on request over JS8Call. |
| [ham-microblog](https://github.com/KD9YQK/ham-microblog.git) | Reference for experimental microblogging through the JS8Call API. |

## Implemented JS8Call TCP adapter

With JS8Call, `MON <port>`, the JS8 Console, and station activity on the web Received Map show decoded over-the-air text, including mail and pickup requests. Mailbox TX request notices identify the request type.

Anything Goes BBS uses an optional **JS8 (JS8Call TCP)** port and dedicated PHP worker. JS8Call on the radio host owns audio, tuning and PTT. The worker reads newline-delimited JSON, tracks socket state separately from the last decode, and publishes per-port monitor, station and activity snapshots.

Anything Goes BBS displays raw `RX.ACTIVITY` and `RX.DIRECTED` events. For fragmented activity, it uses first and last flags, dial frequency, speed and offset to assemble a bounded sequence with a known sender. Small offset drift is accepted only when there is one matching buffer. An assembled monitor line is evidence of reception, not a committed mail message.

The [reviewed JS8Call API implementation](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Mainwindow/networkMessage.cpp) provides the station identity, PTT and transmit queue checks used by Anything Goes BBS. The [command receive handler](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Mainwindow/processCommandActivity.cpp) is the interoperability reference for heartbeat and station-query replies. Anything Goes BBS uses `STATION.SEND_HB` for a native heartbeat and `TX.SEND_MESSAGE` for directed traffic. It records the local receive SNR separately from reports sent by a remote station. A submission to JS8Call, its TX/PTT cycle and a remote decode are distinct observations.

### Station and operator callsigns

The [directed-frame encoder](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Main/Varicode.cpp#L1600) uses the station callsign as the RF sender. JS8Call’s separate operator field goes into [ADIF logging](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Logbook/ADIF.cpp#L393). Web and terminal transmissions preserve the modem identity. The author separator is `AT` because JS8Call treats `VIA` and `*DE*` as relay history. An RF callsign received from another station does not establish BBS permissions.

For enabled cross-callsign origination, the worker verifies the account still owns the approved callsign and checks `js8_origin.blocked` by WordPress ID and base callsign. The independent `js8_relay.blocked` list covers every callsign on a routed path, including the deposit recipient. Both lists default empty. Neither alters the native JS8Call auto-reply allowlist. The worker rechecks queued work before submission. See [port settings](../Web-Sysop-Guide.md#js8-cross-callsign-transmissions).

### Remaining interoperability work

Verify messages and mailbox workflows separately from the monitor history. Test routed calls and return paths, operator identification for differing callsigns, and independent acknowledgments with a controlled second station. Evaluate the weather and microblogging references above before choosing wire formats and caller workflows. JS8Net or native JS8Core may be revisited if a headless backend becomes necessary. [Deferred roadmap](../deferred-roadmap.md#js8-radio-port--next-work)

## Native relay transactions

The read-only [JS8Call-improved source](https://github.com/JS8Call-improved/JS8Call-improved/tree/a4233d362ff511c02c3d27441e95f315cfe3e977) implements this in `processCommandActivity.cpp` and `parseRelayPathCallsigns` in `mainwindow.cpp`. `RX.DIRECTED` carries the immediate sender in `FROM`, the addressed station in `TO`, `CMD` of `>`, dial frequency in Hz, UTC in milliseconds and the assembled text, sometimes ending with a diamond. A leading next call with a space or `>` can trigger forwarding. The modem appends `*DE*` followed by the previous sender. At the endpoint, the reverse path starts with the immediate sender followed by history in reverse order. Native parsing also recognizes `VIA`. These are claims, never authenticated identities.

The worker isolates a second command with the same sender and UTC after a relay, including native mailbox redispatch. It preserves monitoring and receive protection. Only complete locally addressed events with a supported path, fresh timestamp, unblocked stations and a matching dial band qualify for recording. Assessment alone never initiates RF. Forwarding requires `forward` and ACK return additionally requires `return_ack`. Both default off. [Port controls](../Web-Sysop-Guide.md#js8-relay-permissions-and-limits) are independent of route observations.

Explicit Console paths pass through the existing operator and endpoint checks. A correlated `RIG.FREQ` response determines the band. The worker checks current policy before reserving a transaction. The private JS8 state directory defaults to `/var/lib/cm-fido-js8`. `relay.json` stores IDs, port, band, endpoint hash, station, user and packet IDs, operator, claimed origin, immediate peer, path, destination, recipient, reverse path, type, timestamps and stage. The duplicate key hashes the normalized origin, final station and uppercased whitespace-normalized payload. The pending native line temporarily contains the body until claimed, rejected or expired. Keep the directory private. The worker removes the pending line under lock before attempting a write. A restart can resume only unclaimed work. A partial or uncertain write is never retried.

The incoming request must end in `♢` or `♦`. The worker removes the current hop, normalizes the remaining path and appends `*DE*` and the immediate sender. Before transmission it checks the saved path, endpoint, operator settings, ownership, current dial band, radio availability and receive protection. Only a complete `>` ACK matching one submitted reverse path on that port, endpoint and band within the return window can travel back. A partial first-hop ACK only updates local tracking. If several submissions share that path during the return window, the ACK remains ambiguous. Plain direct ACKs, unsolicited ACKs and duplicate returns cannot trigger forwarding.

The non-autoloaded `cm_fido_js8_relay_outbox` option holds up to 1,024 records. Pending automatic SEND jobs include their body until claimed, cancelled, failed or expired. Interactive requests retain the body until staged, cancelled or expired. The terminal and worker compare and replace the exact previous value. Cancellation and submission compete for the same state transition. A failed tracking claim prevents transmission. Separate activity logs retain their own policies.

The worker serializes updates across ports with `relay.json.lock` and replaces the ledger atomically. Busy, unreadable, invalid or full state blocks submission. The limits are 4,096 records and 8 MiB. Reservations survive interruption, including uncertain writes. Submitted, started and ended are observations only. A socket write is never retried automatically. On updates and once per minute while running, the worker expires transactions, removes expired reverse paths and drops rows after all retention and hourly windows close.

## Ranked routes and persistent forwarding

The worker builds directed links from HEARING lists, local decodes and optional cached PSK Reporter spots for the configured station. Only reciprocal pairs within 3 kHz of the current dial on the same band qualify. Radio observations stay on their originating port. The cache alone cannot qualify a path. Future observations and entries older than the shorter of the route and history limits are ignored. No lookup fetches network data or retunes.

Search starts with direct delivery and expands up to the configured intermediate count, at most three. Each level retains up to 128 candidate prefixes. For equal hop counts, prefer the path whose oldest observation is most recent. Break ties by callsign order. The worker checks the actual traffic type, endpoint, authenticated operator, radio protection, permissions, duplicate and rate limits before submission. The Node and Console rank text paths. The public map keeps advisory observations without exposing the configured permission list.

Explicit `SEND` and web Automatic Route requests enter the automatic queue. Mail deposits can use the longer queue lifetime. The worker re-evaluates unclaimed jobs after restart. A missing route does not consume a radio attempt. Busy or timed-out checks use the configured attempt limit. Delayed incoming mail uses the private ledger and keeps the native path. Return ACKs remain separately gated. Cancellation or expiry removes the pending body. Storage at a remote mailbox cannot be inferred from a modem event.

## Automatic response ownership

The PHP worker rereads the port card before submission and checks correlated `STATION.CONFIG` and `STATION.CALLSIGN` responses. It never toggles the desktop client’s native AUTO. The table assumes the BBS AUTO gate is enabled. See [sysop setup](../Web-Sysop-Guide.md#automatic-response-ownership).

| `js8_response_owner` | Native AUTO off | Native AUTO on |
|---|---|---|
| `conservative` or absent | Permit | Block |
| `bbs` | Require confirmation | Require confirmation |
| `native` | Block | Block |

These decisions apply to `mail-ack`, `mail-query`, the optional ID on a heartbeat response, standard automatic queries and microblog replies. An unknown mode, unknown AUTO, mismatched station, or active or unknown native HB timer or HBACK blocks these replies. The confirmation checkbox persists independently of the selected mode. Only BBS managed can use it with native AUTO on. The confirmation binds the logical port, host, TCP port, channel, base callsign and station revision. The API cannot verify the native allowlist. A modem profile change at the same endpoint requires manual review.

Mail ownership is checked before ACK claim, retrieval or ID lookup. An unclaimed ACK blocked by the preflight can be checked again after 15 seconds within its existing lifetime. A claimed ACK is never automatically resubmitted. Native-owned deposits do not schedule BBS ACKs. A blocked offer leaves an otherwise eligible plain heartbeat response intact. WX and BULL retain separate checks. All paths retain their existing feature permissions, radio holds, receive protection, cooldown and busy checks. TUNE still requires AUTO off.

`RIG STATUS` lists the ownership decision separately from the configured feature switches. An ownership pass alone does not authorize TX. Use MON and the private message log to distinguish suppression, submission and observed modem activity. Check the remote station independently.

## ALLCALL compatibility

The worker accepts completed directed broadcasts from [JS8Call](https://github.com/js8call/js8call/blob/a7ff1be0b389d287fdc56e2ea0d06962aa68127d/mainwindow.cpp#L8665-L8705) with a matching sender prefix and [JS8Call Improved](https://github.com/JS8Call-improved/JS8Call-improved/blob/537e40595b96b817c6a3d9b9def345da3887edc0/JS8_Mainwindow/processCommandActivity.cpp#L135-L169) with a separate sender. Both use the default diamond end marker. JS8Modem supplies a verified command 13 envelope for callsign inquiries. The adapter also recognizes a final command 12 header without data as an unverified bare mailbox inquiry. That exception cannot authorize retrieval, storage or relaying. A completed YES may lack a message checksum and is never promoted to a verified message.

Only QUERY CALL and QUERY MSGS (including QUERY MSGS?) can produce positive directed answers through this path. Ordinary group subscriptions, CQ, free text, signal and station queries, AGN, message storage, relay requests and acknowledgements do not trigger broadcast replies. The existing @HB handler remains independent of the ALLCALL switch.

Each logical port retains up to 16 pending requesters. A random delay of one to three received-mode slots precedes normal transmit readiness checks. Requests expire after five slots plus 30 seconds. The worker rechecks band, ownership, eligibility and current settings at submission. A WordPress transient records the submission time per station, port and requester for up to 24 hours. Clearing transients can reset cooldowns. No negative answer is sent.

The offline replay uses synthetic JS8Core packed frames in [JS8Modem assembly tests](https://github.com/cmolnar65/JS8Modem/blob/3c2616f1820cdd66ada9c9dae53c9b3b35251e40/tests/assembly_test.cpp) and their captured v1 payloads in `test_script/fixtures/js8_allcall.json`. Run `php test_script/js8_allcall_regression.php` to exercise the adapter, scheduler and memory-stream TX. A terminal excerpt cannot establish why a particular over-air continuation was lost.

## Personal Mail and guest pickup

The PHP worker accepts checksummed directed `MSG`, `MSG TO:`, and mailbox
queries addressed to its confirmed station callsign. It uses the pinned build's
`RX.DIRECTED` envelope and default `♢` end marker. Guest deposits and verified
Personal Mail share the same stable row IDs. A guest record is promoted to
Personal Mail in place after verification. JS8 source is recorded in the
`js8_port` column. A committed row may schedule a short-lived ACK.
A claimed ACK with an uncertain socket outcome is not resent automatically.

`QUERY MSGS` sends `YES MSG ID <id> +<remaining>` or `NO`. A successful
`QUERY MSG <id>` can include `NEXT MSG ID` for the following unread
message. A retrieval reply leaves read state to the normal Personal Mail
reader. On-air interoperability and ACK behavior need two-station validation.
See [the sysop guide](../Web-Sysop-Guide.md#js8-personal-mail).

## JS8 reachability and acceptance tests

The optional shared PSK Reporter cache uses the documented
[retrieval API](https://pskreporter.info/pskdev#retrieval) for the local sender
callsign and JS8 mode. Queries for individual callers and map refreshes use
cached data. The site serializes attempts, persists attempt time, and backs off
after failures. Reports from other modes do not count when explicitly marked.
A missing mode in the response is interpreted using the JS8 query filter.

**14. Shared cache.** Confirm it is off on upgrade and while disabled produces
no internet request. Enable it, save a value under six minutes, and confirm it
is clamped to six. Set a longer interval and verify it is respected. Check that
map refreshes, terminal lookups, failed fetches, and overlapping Cron checks
cannot cause a request inside the effective interval. Simulate a failed fetch
and confirm the last good data and fetch time remain visible with backoff.
Verify on the production feed that the JS8-filtered lookup returns suitable spots.

**15. Who Heard Us.** Supply one local HEARING report listing KO4YAW and one
JS8 spot for KO4YAW from the external cache. Verify the map, `JS8 WHOHEARD`, and
console `WHOHEARD` show the reporting stations, sources, times, and frequencies.
Confirm that 14078812 Hz displays as 14.078812 MHz in both Who Heard Us and
route observations.
Keep the terminal session open across a cache refresh and disable or re-enable the option in WordPress. Confirm subsequent lookups see the new cache or setting without a worker restart. With the cache disabled, local observations remain. Expired evidence
should disappear. No lookup should transmit.

**16. Read-only route lookup.** In the map, the Node prompt (`JS8 ROUTE XX9XXX`),
and console (`ROUTE XX9XXX`), compare direct evidence with a candidate whose
two forward legs were observed on the same channel. Ensure stale or mismatched
channel evidence cannot form a candidate and a missing return leg is labeled.
Check the RF monitor and outbound queues to verify the lookup sends nothing.

**17. PSK Reporter map pins.** With the cache enabled and a recent report with a valid receiver grid, turn on **Show orange PSK Reporter pins**. Verify that the orange pin uses the receiver grid, with the callsign, report time, and frequency in its popup. Turn it off and verify the band-colored RF pins and purple local pin remain. With the option on, confirm that automatic refresh and a full page reload preserve the checkbox and updates the overlay, and that reports without grids remain in Who Heard Us without creating a marker. A station with both sources may show both markers. Toggling never fetches PSK Reporter directly.

**18. JS8 map time zone.** Verify UTC is shown by default in a browser with no saved preference. Turn on **Show local times** and compare the station cards, RF and PSK popups, activity times, Who Heard Us, and route observations with your browser time zone. Confirm the toggle survives automatic refresh and a full page reload. Turn it off and reload again to verify UTC is restored. Terminal and stored times stay in UTC.

### JS8Net receive monitoring

The JS8Net receive-only backend shares passive history and group observation processing with JS8Call. Select JS8Net (WebSocket) on an existing JS8Call card or create a new card, enter the host and listener TCP port, and save. The logical port and saved JS8 service policy are retained; Listen only is enforced. Returning to JS8Call restores saved preferences (including the previous Listen only choice), but endpoint-specific BBS ownership and native relay confirmation must be renewed; inbound relay settings are shown for re-confirmation and remain inactive until then. Restart the existing JS8 worker after changing the driver or endpoint. Use a private network or SSH tunnel; JS8Net accepts radio commands without application authentication. Configure audio/CAT/PTT on the RF host.

Use PORTS, MON 8 or JS8 CONSOLE 8 (replace 8 with your logical port). Raw decoded frames show SNR, offset, mode, frame flags and fresh rig frequency when available. Locally assembled observations require first/last flags, contiguous UTC slots, bounded buffers and an unambiguous channel; missing or ambiguous fragments are not delivered as messages. History supplied in hello is not replayed. Map, Heard Groups and hearing history include passive observations; group subscriptions are unknown. RX STATUS, RX BUFFERS and RIG STATUS show read-only diagnostics for sysops. JS8Net's flattened text and flags do not establish protocol frame class or checksum-valid directed messages; microblog POST and mailbox content remain observation only, not bulletin or Personal Mail inserts. No RF transmissions, automated replies, queue submissions, tuning or group mutations are enabled through JS8Net. Those require later backend work. JS8Call remains unchanged.

For direct `MSG` requests, the BBS starts an ACK observation window when transmission ends. On the JS8 port card, **ACK observation window** defaults to 3 minutes and can be set from 1 to 60 minutes. Manual and scheduled heartbeats and BBS heartbeat replies wait while any ACK window for that port is open; a pending heartbeat remains queued and is retried after the window closes, subject to normal radio readiness. Other transmissions can still occur. A matching ACK is only a possible acknowledgment: it does not prove delivery or storage. If overlapping requests to the same station cannot be distinguished, the BBS does not assign the ACK to either request. Station query replies are tracked separately and do not open an ACK window.

### Sending storage messages from the JS8 Console

**Store a message for JS8 pickup**

In the JS8 Console, use `MSG TO:XX9XXX MEET AT NOON` or `MSG TO: XX9XXX MEET AT NOON`. Use the selected JS8 Mail port and a verified operator matching the station. Prefix the command with a remote callsign to request storage over RF.

In **Packet Station → Personal Mail → Compose**, type `XX9XXX@JS8` or check **Store for JS8 Pickup**. The suffix selects the checkbox automatically. Clear the checkbox to remove the suffix and return to Packet delivery. Leave Home BBS blank. An approved profile with Permit Email is required. The subject stays in the inbox. Only the body is used for RF pickup. Replace XX9XXX with the recipient’s callsign.

Enter one line of up to 160 JS8 characters. The BBS stores it in uppercase and confirms the message ID. Storage never transmits, queues Packet forwarding or falls back to Packet. An enabled JS8 Mail and RF Pickup port is required. Web deposits use the lowest numbered eligible port for guest limits, expiry and logging. Guest mail can be picked up before verification. Verified mail remains in Personal Mail even with pickup off. JS8-only and All allow pickup. Eligible unread IDs can appear in heartbeat replies and `QUERY MSGS`. Use `QUERY MSG ID` with the number to retrieve. Neither advertising nor RF retrieval marks mail read.

**Sending under your own callsign through the BBS.** On a port with cross-callsign transmissions enabled, signed-in approved users with verified callsigns can use the usual Console commands unless the sysop has blocked their WordPress ID or callsign. No individual setup is required. The modem still transmits as the station. For example, with caller `XX9XXX` (a placeholder) and station `KO4YAW`, `DESTCALL MSG MEET AT NOON` sends `DESTCALL MSG FROM XX9XXX AT KO4YAW MEET AT NOON`. Replace `DESTCALL` with a different station. The BBS adds the author after any `MSG TO:RECIPIENT` header. Leave room for the author in the 160-character body. Omit your own `FROM`, `VIA` and `*DE*` markers.

Eligible callers can send station queries on the map, at the Node and in the Console. Native replies describe the RF station. Console `QUERY MSGS` checks offers for the station. Cross-callsign access gives no access to `GET`, group transmissions, heartbeat or radio controls. `SEND` still requires automatic routing. Explicit or automatic relay use also requires relay permission.

**Getting a reply.** Ask the other station to send `KO4YAW MSG TO:XX9XXX TEXT` with the real station and caller callsigns. With JS8 Mail enabled, check Personal Mail. Use `OUTBOX` and `TRACK ID` on the sending port. A unique addressed match within 24 hours shows `REPLIED` and the mail number. Ordinary RF replies and ACKs stay visible as activity and cannot identify a private recipient. Only one cross-callsign request per destination and port can be active at a time. `CANCEL ID` works before submission.

In the JS8 Console, enter `CALLSIGN MSG MESSAGE` to send a storage message to that station, or `CALLSIGN MSG TO:RECIPIENT MESSAGE` to store it there for another recipient. Use a transmit-enabled JS8Call port and a verified account with a station match or enabled cross-callsign access. The console reports queueing. The remote station controls storage and acknowledgments.

Use `CALLSIGN QUERY MSGS` to list messages held by a remote station and `CALLSIGN QUERY MSG ID` to retrieve one. Enter `CALLSIGN MESSAGE` for direct text. Use `RELAYCALL>DESTCALL>MESSAGE` for an explicit native path. `RELAYCALL>MESSAGE` addresses the first station and specifies no further destination unless the message starts with a callsign followed by a space or `>`. The console also accepts `CALLSIGN SNR REPORT`, `CALLSIGN INFO TEXT`, `CALLSIGN GRID LOCATOR`, and the directed commands `AGN?`, `QSL?`, `QSL`, `YES`, `NO`, `HW CPY?`, `RR`, `FB`, `73`, `SK`, and `DIT DIT`. Each command goes through the existing caller identity and transmit checks. The remote station determines how it replies or relays.

Both relay roles default off. The sysop must enable outbound relay use and select traffic types. A blank relay blacklist allows all stations. A listed base callsign blocks that station and its portable variants anywhere on the path. Cross-callsign access is a separate port switch. Use distinct callsigns and omit `*DE*` and `VIA` history. A queued request can still fail the worker’s band, duplicate, rate or radio checks. Watch `MON` for the reason. Neither a modem TX event nor an ambiguous ACK proves delivery. `ROUTE` only shows observations. Forwarding and ACK return each require explicit activation. Local `MSG TO:` and `@JS8` pickup remain local.

| JS8 Console command | Action |
| --- | --- |
| `ROUTE DESTCALL [BAND]` | Preview ranked text paths and alternatives. No transmission. |
| `SEND DESTCALL TEXT` | Choose a direct or eligible relay path on the current port and channel. |
| `SEND DESTCALL MSG TEXT` | Request remote storage. Persistent queueing requires a separate opt-in. |
| `RELAY RELAYCALL DESTCALL TEXT` | Request one explicit relay. Substitute two distinct callsigns. |
| `SEND VIA RELAYCALL DESTCALL TEXT` | Same request using the longer spelling. |
| `RELAY RELAYCALL DESTCALL MSG TEXT` | Request remote storage with deposit permission. |
| `OUTBOX` | Show up to ten of your pending or recent requests on this port. |
| `TRACK ID` | Enter the number printed when queued. Shows the path, UTC transmission history, elapsed time and any failure reason. |
| `CANCEL ID` | Cancel before the worker starts submission. An on-air transmission cannot be recalled. |

Replace `DESTCALL` with an individual callsign. For example, `SEND XX9XXX MSG ARRIVING AT NOON` uses a placeholder. `SEND` requires a verified, authorized caller and an enabled traffic type. It prefers direct two-way evidence, then fewer relays and fresher observations. The preview is for text. Deposits require their own traffic switch for routing. Use `SEND VIA` to specify the relay yourself. Ordinary directed commands and local pickup never enter automatic routing.

Use `TRACK ID` for the path, waiting reason, attempt count and next check. `QUEUED` includes `WAITING_ROUTE`, `ROUTE_SELECTED` and `WAITING_RADIO`. You can cancel until `SUBMITTING`. The BBS never retries a modem write automatically.

#### Reading transmission feedback

Your numbered requests in the current Console show progress even with `DEBUG OFF`. Live lines use the Console clock. `TRACK ID` retains UTC history on the same port after you reconnect. Use `DEBUG ON` for individual PTT changes and raw frame events.

| What you see | What it tells you |
|---|---|
| `SUBMITTED` | The BBS wrote the request to the JS8Call API. |
| `TRANSMITTING` | The worker observed a possible matching `TX.START`. |
| `TX COMPLETED (2m 12s)` | The worker observed `TX.END`. The example duration runs from start to end, including pauses between frames. For an individual MSG, the Console allows at least 60 seconds after completion for an ACK. |
| `ACK RECEIVED` | `POSSIBLE_ACK` is a tentative direct match. `RELAY_ACK` covers the first hop only. `DESTINATION_ACK` follows the recorded reverse path. |
| `DELIVERY UNCONFIRMED` | The tracking window expired without a matching acknowledgment or submission was interrupted. Check the preceding events before resending. |

JS8Call supplies no request ID on these transmit events or RF ACKs. A completed local transmission can remain unconfirmed. Neither modem activity nor a path match establishes mailbox storage or reading.

**Received Map station cards.** Open a station and verify that Send Query appears first when authorized, with scrollable Recent Activity below. Open another station and verify that the previous card closes. From a band-colored RF pin, use View station or Send Query to open the matching card. Check that automatic refresh restores the open card and activity scroll position.

For group traffic, enter `@MYGROUP HELLO EVERYONE`, `@MYGROUP SNR?`, or `@MYGROUP MSG MESSAGE` directly in the JS8 Console. Existing verified, station-matching transmit permissions and modem preflight still apply; no sysop role is required. The destination is sent once through TX.SEND_MESSAGE (not expanded into individual callsigns). JS8 compound group names allow up to eight alphanumeric characters after @, excluding supported slash separators (for example `@GROUP/1`; compound slash slots follow the third or sixth non-slash character, including @); `@ALLCALL HELLO` is also supported. `@HB` and group heartbeat or relay commands are reserved/not supported. An addressed group station may reply to queries or save a group MSG in its own inbox and send an ACK depending on its implementation/configuration; multiple stations may respond. Stock JS8Call does not process SNR?/MSG addressed to @ALLCALL as it does a subscribed group. Group replies appear in live activity; use individual callsigns with MAILBOX/GET for correlated retrieval. Local group mailbox delivery requires separate permission and subscription.

### JS8 transmit queue and receive diagnostics

Open the JS8 Console on the port you want to inspect. The following commands require sysop access. At the Node prompt, open the Console first. Ordinary callers can continue to use `OUTBOX`, `TRACK ID` and `CANCEL ID` for their own requests.

| Console command | What it does |
| --- | --- |
| `TXQUEUE` | List pending BBS transmissions, their age, UTC expiry and wait reason. Check the port summary for a hold, PTT, cooldown, preflight or receive protection. |
| `TXQUEUE ID` | Look up a pending seven-digit request on this port. Enter the digits without `#`. |
| `TXQUEUE CANCEL ID` | Cancel a numbered request before submission, including another caller’s pending request. System replies and incoming relay work are view-only. |
| `TXQUEUE HOLD` | Pause new BBS submissions. The hold survives worker restarts. Reception, native AUTO, radio controls and expiry clocks continue. |
| `TXQUEUE RESUME` | Release only the queue hold. The worker repeats readiness checks. Expired work stays expired. |
| `RX STATUS` | Show connection, PTT, last decode, directed receive protection, eligible reply peer and active assembly count. |
| `RX BUFFERS` | Show incomplete assemblies by callsign, dial, speed code and offset, with byte count, age and idle seconds. Entries idle over 60 seconds drop from the display. No message text is shown. |

In **Ports & Radio → Radio ports → JS8 routing and delivery → Forwarding Queue**, refresh to see each port and use **Hold queue**, **Resume queue** or **Cancel**. The list combines caller requests, incoming relays, mail ACKs, pickup, automatic replies, blog traffic and due heartbeats. If worker status is unavailable, local replies and RX diagnostics are missing. A blank list in that state cannot establish that the port is idle.

Queue hold cannot recall a submission or stop a transmission in progress. `HALT` stops the modem and can discard work. `RIG RESUME` and `BLOG RESUME` release their separate holds. Check `RIG STATUS` for ownership and `HB STATUS` for future heartbeat deadlines. A queue entry or modem response alone does not confirm RF delivery.

Multiple callers can queue work. Each JS8Call port accepts up to 16 waiting interactive requests with a three-minute initial lifetime. Mailbox replies, ACKs and automatic pickup precede heartbeats. A pending `GET` can move ahead of ordinary requests on that port. After three foreground selections the worker gives due forwarding or repost work a turn when receive protection allows. Existing permissions, duplicate limits and modem checks still apply.

The shared queue uses the existing outbox and an atomic compare-and-swap for each claim. The worker stages one interactive request per port. It takes the oldest eligible request, preferring a numbered `QUERY MSG` on that port. The former single option is drained for upgrades. Interactive requests stay in the outbox through preflight. The process holding `worker.lock` claims each request with a worker identifier. If that process exits or the connection fails, a replacement can recover the request before expiry and repeat permissions, endpoint, radio and receive protection checks. Automatic replies held only in memory can still be lost on restart.

The worker removes the interactive body when it records `SUBMITTING` before the API write. A crash at that point leaves the outcome uncertain, even if the modem received no bytes. Check `TRACK ID` and the modem log before manually resending. The worker never automatically replays an uncertain submission. Cancellation, expiry and explicit modem stops also remove pending bodies. A request already missing its body from an older installation cannot be reconstructed.

Scheduling counts preflight selections, including unsuccessful ones. During directed receive protection only replies eligible for the sole decoded peer can proceed. Heartbeat SNR reports do not start or extend the timer. Outside protection the worker rotates due inbound forwarding, automatic routing and automatic reposts after three foreground turns or when foreground work is absent. Poll intervals and retry deadlines still apply. A due heartbeat remains subject to the existing retry window.

`cm_fido_js8_tx_hold_<port>` defaults off. The worker checks it before staging and scheduling. A hold during preflight returns unsubmitted work for fresh checks. `status.json` carries bounded `tx_queue` metadata. The sysop views combine this with pending ACK timestamps, outbox metadata and the private `relay.json` snapshot. No message body or endpoint is added to the queue display.

### JS8 group mail

In **Packet Station → Personal Mail → JS8 group mail**, choose **Subscribe** or **Unsubscribe**. In the JS8 Console, `GROUPMAIL` lists eligible groups. Use `GROUPMAIL @CLUB ON` or `GROUPMAIL @CLUB OFF`. At the Node use `JS8 GROUPMAIL @CLUB ON`. Replace `@CLUB` with an approved group. This preference follows your verified account and callsign across eligible ports. It does not change the modem or send a transmission.

A complete `@CLUB MSG MEETING AT NOON` from an allowed sender creates an unread Personal Mail copy for each eligible subscriber except the sender. The subject identifies the group. No guest delivery, Packet forwarding, BBS ACK, heartbeat offer or RF retrieval occurs for these copies, even with pickup set to All. The modem has separate native controls. Group chat, `MSG TO:`, missing frames and relay history are excluded. The BBS suppresses repeated copies of the same normalized body from the same sender to the same group and account across ports for 24 hours. RF callsigns are claims and can be impersonated.

**Sysop setup.** Open **Ports & Radio → Radio ports → JS8Call**, enable **JS8 Mail and RF Pickup** and **JS8 group mail**, then save a rule for each group. Example with placeholders for the group, remote sender and local account on a KO4YAW installation:

```text
@CLUB XX9XXX 42:KO4YAW
```

Replace `42` with the WordPress ID that owns the approved callsign. Separate additional senders or additional ID/callsign pairs with commas, without spaces. Up to 50 recipients are allowed per group. Blank rules deny delivery. Reserved service and broadcast groups are rejected. The worker checks caller ownership and individual opt-in on delivery. Removing an account from a rule prevents new delivery on that port.

Use `GROUPS ADD @CLUB` separately. JS8Call uses its native modem subscriptions; JS8Modem uses the BBS-owned list for that port. The worker requires a matching station identity, a fresh subscription list and a complete directed MSG of up to 160 characters with a timestamp within five minutes. Listen only permits reception. Check `RIG STATUS` and `GROUPS`. Hearing a group alone grants no access.

### Passive group discovery

On JS8Call TCP ports, completed directed API events addressed to a valid group (except routine `@HB` and `@ALLCALL`) are recorded even when the sender has no grid. The Console/MON announces `New group discovered: @MYGROUP` once per retained group on a port. Normal traffic and history stay unchanged. `HEARDGROUPS [BAND]` lists observations across enabled JS8Call and JS8Net receive ports; `HEARDGROUP @MYGROUP [BAND]` lists observed senders and their most recent traffic. Both are read-only for standard users; bands default to all, including unknown. The JS8 Map **Heard Groups** table shares the existing band and time filters and refresh, with first/last heard, latest reported frequency, unique senders and local subscription status per group, band and port. A sender is not necessarily subscribed. Subscription appears unknown when no fresh correlated modem list is available. History follows the port's existing activity retention (default 24 hours, 1–168 hours) and bounded 1,024 sender/group/band records per port; first heard reflects retained records, not a permanent directory. Endpoint changes invalidate old group snapshots. Discovery never transmits RF or joins groups, and works in Listen only; JS8Net includes locally assembled observations only; subscription state is unknown.

In the JS8 port card under **Sysop radio controls → Heard groups on this port**, click **Subscribe** to add a group without replacing existing subscriptions. Sysops can also use `GROUPS ADD @MYGROUP` in the Console. On JS8Call, the worker reads the native list using idle preflight and verifies the modem response. On JS8Modem, the BBS saves a separate list per port. The card shows saved and heard groups in one table, with **Subscribed** and **Unsubscribe** or **Not subscribed** and **Subscribe** in each eligible row. A saved group outside retained heard history remains in the table with **Not in retained history**. These labels describe the saved BBS list; the worker must load the setting before it takes effect. Sysops can also use `GROUPS REMOVE @MYGROUP`. `GROUPS` lists, `GROUPS @GROUP ...` replaces, and `GROUPS CLEAR` clears the selected driver's list. The limit is 16 groups. JS8Modem lists survive restarts and conversions among JS8 drivers; they do not change the native JS8Call list. Discovery alone never subscribes or transmits. Personal Mail opt-in and group-mail rules are separate.

Sysops can enter `HB` inside the JS8 Console or `JS8 HB 7` at the Node to request a one-shot heartbeat outside the recurring interval. The JS8 Received Map also offers **Send Heartbeat** when a transmit-enabled JS8Call port is connected. These controls use the Ports card’s manual heartbeat checks. Queue confirmation does not establish RF transmission.

### JS8 web messaging and transmission status

**Received Map → Show Routes** opens a read-only preview for the selected station. It lists eligible automatic paths by port and traffic type, the oldest link, estimated transmissions and your latest retained destination ACK or addressed reply when available. Each leg counts once, excluding frames, retries and responses. Green lines indicate direct paths, blue preferred relays and dashed orange alternates. Lines require the local position and visible stations with grids on the same band. Missing coordinates do not prevent routing.

Under **Send Query** or **Send Message**, choose a port. **Send Direct** uses that station without a relay. **Send via Relay** requires one unblocked callsign in **Preferred relay**. **Automatic Route** lets the worker choose again at send time. A preview never queues traffic or changes frequency. Port, peer, band and account permissions still apply.

**Packet Station → Personal Mail → Compose** defaults to **Normal delivery**. Keep that selection for local **Store for JS8 Pickup** or `@JS8`. For public RF delivery, clear pickup and Home BBS. Enter the recipient in **To callsign**. Direct, automatic and relay modes send `MSG`. **Deposit at Remote JS8 Mailbox** sends `MSG TO:` directly to the separate mailbox station for that recipient. Only the single-line body goes on air, up to 160 characters including caller identification. RF delivery requires an approved profile with Permit Email. A failed RF request never switches to Packet or SMTP.

Open **JS8 Outbox** on the map or in Personal Mail and refresh to check progress. You can cancel pending requests before submission. Use the same account and port for `TRACK ID` or `CANCEL ID` in the Console. The outbox shows the selected path, status and any linked Personal Mail reply. Automatic requests may be waiting for a route. Check this outbox for automatic sends even if **Latest Transmission** still shows an earlier direct request.

After a caller’s individual JS8 `MSG` transmission completes, its body is saved in that account’s Personal Mail sent and queued list as **Sent via JS8 (delivery unconfirmed)**. This is a completed record and is not queued for Packet forwarding or another delivery mode. A modem completion or possible ACK does not confirm remote delivery. Queries and transmissions that do not complete do not create a sent copy. Direct sent copies use the same message and recipient rules as the JS8 Console; the remote mailbox decides whether it accepts a deposit. This change does not recreate copies for earlier transmissions. The temporary JS8 Outbox remains available for tracking.

Authorized callers can open a station card and choose **Send Message** for directed text, `MSG`, or `MSG TO:`. The selected station is the RF destination. For `MSG TO:`, enter the callsign that should receive the stored message. The map’s **Latest Transmission** section shows the most recent web or console request for the signed-in WordPress account and refreshes automatically. It distinguishes BBS queueing, submission to JS8Call, observed TX start/end, and a directed ACK from the destination after a storage send. JS8Call does not tag these TX events or ACKs with a request ID, and TX end can also mean the transmission was halted. A matching ACK is evidence from the destination, while mailbox storage must be checked at that station.

### Directed JS8 weather replies

On a saved JS8Call port card, use **Save Weather File** to enter the shared APRS **Weather text file (WXFileName)** path. APRS can remain disabled and coordinates are optional for JS8. Enable **Reply to directed WX? requests** and optionally set the report location, for example `AURORA CO`. From a remote JS8Call station, send `CALLSIGN WX?`, replacing CALLSIGN with the BBS station callsign. The worker replies directly to the sender. Listen only and radio readiness checks apply. The worker skips missing, malformed, and stale observations. It uses the file’s UTC observation header when present and the file modification time when the header is absent. Zero hourly rain, rain since midnight, and solar values display as zeros. Absent fields display as `N/A`.

### Retrieve stored JS8 messages

In the JS8 Console, enter `MAILBOX CALLSIGN` to send `CALLSIGN QUERY MSGS`. When the remote station offers an ID, enter `GET ID` to send `CALLSIGN QUERY MSG ID`. Enter `MAILBOX` by itself to redisplay the current offer. If the station returns a next ID, use `GET` again with that ID. The stock commands `CALLSIGN QUERY MSGS` and `CALLSIGN QUERY MSG ID` also work directly. A directed response matching the request is displayed in the console and saved under the verified operator’s Personal Mail as read. Stock JS8 provides no request ID on the air, so the worker matches the reply by station, local callsign, and the transmit window.

### Automatic pickup of advertised JS8 mail

On a JS8Call port, enable **Automatically pick up advertised JS8 mail** to retrieve messages advertised to the BBS station callsign for its verified Personal Mail account. It defaults off and the worker rereads the checkbox as it runs. A directed heartbeat ACK/SNR or mailbox offer with an ID can trigger `QUERY MSG <id>`. An offer without an ID triggers `QUERY MSGS` first. If a successful retrieval advertises a next ID, the worker can request it in turn. It uses the existing radio readiness checks, honors Listen only, and saves automatic pickups unread. Manual `GET` still marks the saved message read. Requests are suppressed for ten minutes after submission and for a day after successful storage of that ID. An in-flight reply can still be saved after pickup is turned off.

### Local JS8 replies for sysops

Address the configured base call in the JS8 Console, for example `KO4YAW BULLS?`. The local alias `BULLS?` means `BULL?`. The console adds a private `[LOCAL KO4YAW]` label to the reply. The preview bypasses RF scheduling and transmit settings, including on listen-only ports. It never queues unsupported commands for transmission.

- Use `BULL?`, `BULL AREAS?`, area and BEFORE filters, or `BULL 124?` with the usual JS8 area restrictions.
- `INFO?` and `STATUS?` prefer configured text. Otherwise they and `GRID?` use matching JS8Call station data. `HEARING?` and `QUERY CALL XX9XXX?` use the selected port’s current band and last 30 minutes of observations. XX9XXX is a placeholder. `AGN?` repeats the last eligible station reply in this session for five minutes.
- `WX?` and `POST?` use the enabled weather and directed microblog services. `QUERY MSGS` and `QUERY MSG 124` use your verified callsign and pickup preferences. `MAILBOX KO4YAW` and `BLOG QUERY KO4YAW` also stay local.
- A local query has no received signal for an SNR or heartbeat report. Directed `MSG` and `MSG TO:` previews store nothing. Use standalone `MSG TO:` for a real local deposit.

### JS8 Packet Bulletin queries

Under **Anything Goes BBS → Content & Services → Bulletins & microblog**, select the existing Packet Bulletin areas to expose over RF. All areas default off. The worker answers only directed, complete requests on a transmit-enabled JS8Call port. From a remote station or the JS8 Console, use `CALLSIGN BULL AREAS?` to discover the area tags available over JS8, `CALLSIGN BULL?` for the latest across enabled areas, `CALLSIGN BULL AREA?` for one area, `CALLSIGN BULL ID?` to read an article, or `CALLSIGN BULL [AREA] BEFORE ID?` to list older entries. Replace CALLSIGN with the BBS callsign and omit the brackets. Lists return up to three entries newest first. Use the last listed ID as the cursor when MORE appears on a bulletin list. The area-tag list uses MORE to indicate truncation. Every reply, including the receiving callsign, fits within 160 characters. Long articles return a preview from the first two nonblank body lines and a short `/b/ID` link. IDs are global bulletin IDs, separate from Personal Mail IDs and Packet area message numbers. The short link works for existing bulletins in enabled Packet Bulletin areas and preserves the normal WordPress sign-in requirement. RF access and web access are checked separately.

In **Packet Report**, **JS8 requests** counts eligible bulletin ID requests by area. Listing queries do not increment the column. **JS8 weather requests** shows the report date and lifetime `WX?` counts. The console shows outgoing text at modem submission and reports observed TX start and end separately.

### JS8 multiband observations and filters

On the JS8 Received Map, **Heard within** selects 30 minutes or 1, 2, 6, 12 or 24 hours (default 24). It works with the band filters on local pins, station cards, activity, **Who heard us?** and orange PSK Reporter pins. Select **Heard Groups** to collapse or expand the table. The browser remembers both choices across refreshes and visits.

The map accumulates up to 24 hours of available PSK observations from scheduled fetches, capped at 4,096 records. Longer windows fill as reports arrive. Changing the filter makes no external request. Terminal WHOHEARD and route evidence still use one hour.

The Received Map retains the latest grid-bearing observation per callsign, port and band for 24 hours (subject to the existing bounded snapshot). The station list also includes callsigns without a known grid from retained receive activity, labeled Grid Unknown; these have no map marker or calculated distance until a valid grid is received. The configured activity retention and bounded history apply, so the 24-hour filter cannot restore expired activity. Historical records with frequency are classified automatically; records without frequency are unknown, never assigned the current radio band. Local RF marker colors identify the latest visible band's observation at a shared grid; the popup contains all selected band/port observations at that grid. Orange Who Heard Us pins remain source-distinct, and purple identifies the local BBS. Band checkboxes, Select all, Clear all, and Current radio bands only filter local pins, cards, activity, the Who Heard Us report list and the optional orange PSK Reporter layer together. Current radio bands only uses the union of connected ports with fresh dial-frequency responses; if no known band is available, it shows no remote markers. Preferences persist in the browser. The local BBS pin remains visible.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

At the Node use `JS8 WHOHEARD` for all bands or `JS8 WHOHEARD 20M` for both local HEARING and cached PSK Reporter observations on 20m. In the console use `WHOHEARD` or `WHOHEARD 40M`. Also use `JS8 HEARD XX9XXX 20M` and `JS8 ROUTE XX9XXX 40M` (omit JS8 in the console). Bare HEARD retains the latest-report behavior. Bare ROUTE considers all bands, keeping relay evidence on the same channel. A web route lookup accepts the same callsign and optional band. These lookups are read-only, do not retune or transmit, and do not trigger PSK Reporter retrieval. PSK Reporter remains opt-in with a six-minute minimum fetch interval.

The JS8 worker polls the stock JS8Call read-only RIG.GET_FREQ API every 15 seconds, even on Listen only ports, and accepts the matching RIG.FREQ response. A stale or disconnected port is unavailable. Map refreshes update the filter about every 30 seconds. A map query or message on a different or unknown selected radio band displays a warning and asks for confirmation in the browser. It does not retune the radio or guarantee the destination is still reachable. Verify the selected port and dial frequency before sending.

**31. Band transition acceptance.** With JS8Call on 14.078 MHz capture a valid grid observation and a Who Heard Us report; switch to 7.078 MHz and observe both bands for the same station. Check colors, grouped popup, separate activity, filters on both sources, current-band refresh, and stale/disconnected or multiple ports. Verify unknown legacy observations are not assigned a band, all/none and persisted choices, no-grid reports remain in Who Heard Us, and PSK polling remains unchanged. Verify WHOHEARD, WHOHEARD 20M, WHOHEARD 40M, invalid bands, HEARD and ROUTE with and without bands in native/ANSI Node and console. With an eligible account open a mismatched station query/message and cancel the confirmation; verify no transmission or tune command. Repeat same-band with a controlled station only when authorized. Run the offline PHP fixture at test_script/js8_band_regression.php and the optional Playwright browser fixture at test_script/js8_band_map_regression.cjs. The live frequency transition, browser and RF checks must be recorded separately.

**38. Station distance acceptance.** Configure BBS grid DM79oq75 and use a grid-bearing station observation at EM52 (about 1,009 mi / 1,624 km). Verify every existing card field remains and Distance appears between Port and Local SNR. Open the local and orange PSK Reporter popups, verify matching distances, then filter bands and refresh. Test same grid (zero), missing or invalid BBS grid (no distance), gridless reports (no invented location), and narrow/mobile cards. Run the PHP and JavaScript regression fixtures; record the live browser results separately.

### Optional radio activity archive

Optional private [Radio Activity Log](radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

**JS8 Console display preferences**

Type `CLEAR` or `RESET` by itself to clear the current screen and return to the JS8 prompt. New traffic continues on the same port. Both commands preserve display preferences, mailbox offers, queued messages and logs. Neither sends anything over RF.

| Command | Default | What changes |
|---|---|---|
| `DEBUG [ON\|OFF]` | OFF | Turn on PTT, raw TX events, individual frames, heartbeat API and retry details, and receive protection notices. Failures and transmit hold warnings remain visible either way. |
| `SHOWHB [ON\|OFF]` | ON | Turn off routine received heartbeats and plain heartbeat SNR replies. Mail offers including `MSG ID`, outgoing requests and other station traffic remain visible. |

Enter either command alone to check its value. Changes apply immediately to new output and follow your account across ports and logins. To see all activity, use `DEBUG ON` and `SHOWHB ON`. Neither setting changes `MON`, web activity, logs, mailbox processing or radio operation.

With `DEBUG OFF`, the console waits for assembled text when the JS8Call worker can match fragments. Unmatched traffic remains visible. After more than 60 seconds without another matching fragment, the console shows the available parts with `[INCOMPLETE]`. SHOWHB affects only the display.

The terminal session reads WordPress user metadata `cm_fido_js8_debug` and `cm_fido_js8_showhb` on entry. The JS8 worker tags matching raw events with `js8_fragment` and the assembled event with `js8_complete`, keyed by the first sequence number within a worker generation. Older snapshots without tags still display raw text.

### Outbound heartbeat monitor activity

The JS8 Console and MON show both manual and scheduled BBS heartbeat requests, including the station callsign and grid. Use `DEBUG ON` or MON for the matching `STATION.SEND_HB` API response and possible TX stages. Stock JS8Call TX.START, TX.FRAME and TX.END notifications have no request ID or decoded heartbeat text; when observed after a pending heartbeat they are labeled **possible** heartbeat events, not proof of transmitted content or remote reception. The observation expires or is cleared on interruption or another BBS submission. The worker retains one pending manual or scheduled heartbeat when JS8Call is busy, in the 30-second transmit cooldown, disconnected, or a readiness check times out. It retries at five-second intervals (or after the cooldown), with a five-minute limit. A manual and scheduled request can coalesce. The next scheduled interval begins at the scheduled API submission attempt rather than the original due time; expired or cancelled scheduled requests start a new interval. An off-cycle manual send preserves the existing schedule unless it satisfies an already-due request. No catch-up burst or automatic repeat of an attempted API write occurs. Listen only, disabled/changed ports, invalid identity/grid and JS8Call native HB/HBACK or TX-disabled settings still prevent submission.

The JS8 Console defaults to UTC. Enable **Show local time in JS8 Console** on the JS8 port card to use the WordPress site timezone, including daylight saving time. Reopen the console to apply the preference. MON and stored activity timestamps remain unchanged.


### Sysop radio controls

The JS8 Console and each existing JS8Call port card expose the same sysop-only live radio controls. In the console enter:

- `RIG STATUS` (response ownership, allowlist confirmation, station, native AUTO/HB controls, mail and query settings, frequency, PTT, TX queue, modem configuration and speed), `VERSION`, and `HB STATUS` (BBS scheduler due time, pending retry and transmission hold).
- `FREQ [Hz]`, `BAND [40m]`, `OFFSET [Hz]` (500–2500), and `SPEED [NORMAL|FAST|JS8 40|SLOW|JS8 60]`. Without arguments these show current values. BAND uses the editable per-port band=Hz presets; verify the selected frequencies for your station. Frequency and JS8Call speed writes are checked by a fresh correlated modem readback. On JS8Modem, SPEED changes the BBS transmit speed only; all supported receive modes remain enabled. See the JS8Modem section.
- `FREE` (recently unoccupied audio segments), `FILTER [ON|OFF|center width]` (software filter), and `GROUPS [ADD @GROUP|@GROUP ...|CLEAR]` (replace subscribed groups or inspect with no argument). JS8Modem additionally supports `GROUPS REMOVE @GROUP` and keeps the list in the BBS per port.
- `HALT` stops TX and holds BBS-originated transmissions; `TUNE ON` starts tuning only with idle, transmit-enabled modem and native automatic controls off; `TUNE OFF` stops tuning. The per-port TUNE timeout defaults to 20 seconds and accepts 5–30 seconds. The worker attempts the stop at timeout, on graceful shutdown, and after reconnection/restart if unconfirmed. A network or modem failure can prevent immediate RF stop; the modem's own tune safety limit and physical radio controls remain essential.
- `RIG RESUME` releases the persistent BBS transmit hold once the modem is idle; it does not turn on native TX if it was disabled. HALT and TUNE leave BBS TX held until explicitly resumed. Frequency/speed changes with an uncertain readback also hold TX. Listen only still prevents TUNE ON and automatic BBS TX.

Use the separate live control form on the port card (first save any configuration or preset changes). Refresh after the command to see the correlated result; a queued command does not mean the modem executed it. Console results are restricted to the requesting sysop, and automatic stop results to sysops. The BBS remains responsible for native heartbeat requests and automatic replies; no control changes JS8Call's native HB timer or HBACK.

The Received Map shows the fresh current dial frequency in MHz next to each port's current band above the map. A stale or disconnected port is not shown as live.

### Directed receive protection

On JS8Call TCP port cards, **Enable directed receive protection** defaults ON (including existing ports with no saved value); **Directed receive protection (slots)** defaults to 6, selectable 1–12. Directed heartbeat replies (`HEARTBEAT SNR`), including mail offers, neither start nor extend the timer. They leave existing protection intact. Other directed headers addressed to the local callsign start a receive window even in early RX.ACTIVITY frames. Unambiguous subsequent frames extend it. Durations use the decoded submode: Normal 15s, Fast 10s, JS8 40 6s, Slow 30s, JS8 60 4s per slot (unknown speed uses 30s). Caller queries and MSG/QUERY requests also reserve a window at submission and extend it during observed TX through TX.END. For Normal, six slots means 90 seconds.

The worker defers scheduled/manual heartbeats, unrelated automatic replies, caller transmissions and automatic pickup; short-lived automatic replies may expire rather than transmit stale data. A complete request from the sole protected peer may receive its normal directed query/mail response or stored-mail ACK if ready. Multiple protected peers or incomplete activity prevent that exception. An accepted caller transmission held by protection may remain queued up to ten additional minutes, with authorization, endpoint and readiness rechecked before submission. The heartbeat retry deadline remains five minutes. HALT and TUNE OFF remain available; TUNE ON is blocked during protection. RIG STATUS shows protection and remaining time; use MON or `DEBUG ON` to see the start, changes, deferred requests and end. This is a BBS-side guard, not channel-busy detection or a guarantee of receiving every frame; it cannot undo a modem submission or prevent native/manual JS8Call TX. Keep native HB scheduling and HB ACK off. Follow the selected ownership mode for AUTO. JS8Net observes receive protection only; all transmit actions remain unavailable.

### JS8 microblog publishing and reception

Under **Anything Goes BBS → Content & Services → Bulletins & microblog → Microblog Posts**, enable microblog storage and local publishing and save. The BBS creates the ordinary Packet Bulletin area `MICROBLOG` (display name Microblog Posts) if it does not already exist. Existing rows, numbering, display name and radio-read settings are preserved; a disabled area is not silently re-enabled. On each desired JS8Call TCP **Ports & Radio → Radio ports** card, check **Receive microblog posts into MICROBLOG** and set the group (default `@BLOG`). Both switches default off; both must be enabled. No subscription is added automatically. Listen only works; settings are reread by the worker.

The PHP adapter accepts complete ham-microblog `POST TIMECODE TEXT` and `POST AUTHOR TIMECODE TEXT` envelopes addressed to the configured group or local station callsign. The reference decimal timestamp mapping is 1–9→A–I, 0→J; the ten-character timestamp must be numeric after decoding, with no more than five minutes of future skew. Incomplete frames, `POST?`, ordinary group chat, self-transmissions, unrelated destinations and invalid or ambiguous post formats are not stored. The receiver permits printable ASCII text up to 1,024 bytes and rejects missing-frame markers. Original author plus original UTC timestamp form a stable unique bulletin BID; repeated or relayed copies on any port or band do not allocate another bulletin number. Conflicting bodies for the same identity are rejected and logged, never overwrite the original. The original post date, receiving time, transmitting callsign, destination, port, band and available frequency are preserved in the ordinary bulletin record and message headers. RF author claims are not authenticated.

Read received posts in the existing web or terminal Packet Bulletin area `MICROBLOG`, with normal sign-in/unread rules. BULL and NNTP access remain separate settings. The console/MON reports stored posts, conflicts and failures. No new tables or Packet forwarding entries are created.

**Local posting:** Approved verified WordPress-linked bulletin senders can use the separate *Publish a microblog post* form on the bulletin compose screen or `BLOG POST MESSAGE` in Packet BBS or JS8 Console. Posts contain 1–120 printable ASCII characters, are converted to uppercase, and cannot contain the missing-frame marker `..`. The BBS stores the original timestamp and author; locally verified provenance is distinct from received RF claims. A failed announcement does not roll back the local post. Ordinary bulletin composition remains unchanged.

**Console commands:** `BLOG` (latest 30), `BLOG NEW` (latest unread), `BLOG BY CALLSIGN`, `BLOG READ ID` (area message number, marks read), `BLOG POST MESSAGE`, `BLOG QUERY` (configured group), `BLOG QUERY CALLSIGN` (direct), `BLOG QUERY TARGET AUTHOR` (named author), `BLOG HELP`. Local reading does not require RF permission. Query transmission uses existing verified station identity and port permissions; it is not scheduled automatically.

**Sysop:** On each JS8Call port, separately opt in to local announcements, directed POST? replies, group POST? replies, and sharing received named-author posts. All four default off. Automatic RF activity also requires master storage, port reception, modem identity and transmit readiness; replies require Conservative with AUTO off or confirmed BBS-managed ownership. Local station posts announce as `@BLOG POST TIMECODE TEXT` (configured group). A bare POST? requests the station's latest locally authored post; a named POST? asks for that author's latest stored post (other-author sharing requires opt-in; RF author claims are unverified). Replies are addressed to the requester, retain the original author's timestamp, and add the author's callsign when different from the transmitter. Group replies wait a random 1–3 slots; at most one reply is queued per 120 seconds per port. No reply for missing or over-length posts. All submissions follow existing modem preflight and directed receive protection.

`BLOG STATUS`, `BLOG QUEUE`, `BLOG ANNOUNCE ID`, `BLOG HOLD`, `BLOG RESUME` are sysop-only console commands for the selected port. Hold blocks automatic replies and queued announcements before modem submission; it does not recall submitted RF traffic or block ordinary operator commands. ANNOUNCE retries a locally authored station post using normal TX permissions, not a third-party rebroadcast. A post is saved locally even when no unique eligible port/queue is available. Third-party reposts require the separate policy below.

### Microblog redistribution

**Ports & Radio → Radio ports → JS8Call → Microblog redistribution** defaults to **Off**. Enable MICROBLOG storage and port reception first. Configure an explicit list of original author callsigns. Choose **Sysop BLOG REPOST only** for manual review or **Automatic new posts and sysop BLOG REPOST** for unattended operation. RF identities remain unverified. An empty allowlist cannot enable redistribution.

A verified station sysop can inspect `BLOG READ ID` and issue `BLOG REPOST ID` on the receiving port. `BLOG ANNOUNCE ID` remains for local station posts. Use `BLOG STATUS` for limits, `BLOG QUEUE` for pending manual requests and `MON` for worker activity. `BLOG HOLD` stops new repost submissions until `BLOG RESUME`. A submission already at the modem cannot be recalled.

| Per-port limit | Default | Range |
|---|---:|---:|
| Maximum original post age in hours | 24 | 1–168 |
| Minimum minutes between attempts | 30 | 1–1,440 |
| Attempts in the previous hour | 2 | 1–20 |
| Attempts in the previous 24 hours | 6 | 1–100 |

Only original RF posts received directly from an allowed author on the configured group and port qualify. The BBS keeps the original author and timecode in `POST AUTHOR TIMECODE TEXT`. It excludes local posts, directed replies, already relayed posts and bodies over 120 characters. Entering a third-party POST envelope directly in a group send is blocked. Named-author `POST?` replies retain their separate controls.

Automatic mode considers newly stored posts only. One candidate per port waits at least 60 seconds for an idle radio and expires after five minutes. There is no backlog replay. Manual and automatic reposts share the same limits, worker preflight, radio holds and receive protection. A site-wide reservation permits one attempt per original author and timestamp across ports during the seven-day eligibility horizon. An uncertain socket write consumes the attempt.

### Persistent JS8 message processing log

JS8Call TCP workers independently journal local directed MSG/MSG TO:, mailbox query/offer/ACK activity, complete locally assembled MSG text, parsing/delivery result (including guest or verified recipient, BID, mailbox ID when known, duplicate/failure and ACK pending), caller queue outcomes, outbound modem submissions and possible TX/ACK observations. This is not the optional Radio Activity Log and does not depend on its switches. Only completed incoming envelopes or locally assembled messages include content; incomplete messages get metadata. Overheard traffic between other stations is not copied into this diagnostic log. A locally assembled monitor entry is not proof of mailbox delivery. API TX events lack unique RF attribution; possible starts, ends and remote ACKs do not establish remote storage.

Sysop shell access only: default private path `/var/lib/cm-fido-js8/message-log/port-7-js8-YYYY-MM-DD.jsonl`, owner/group permissions 0640 in private directory. Files contain checksum envelopes (`record` is a JSON string). Tracked outbound submissions include the JS8 Outbox number in `transaction_id` and the selected path in `route`. Ordinary routed text adds metadata only. Trace IDs correlate incoming processing or the outbound queue, and mailbox IDs correlate stored mail/ACK where available. No credentials or public export. Complete message content is retained independently of archive content settings; protect backups and shared service-group access. Retention defaults to 30 UTC days, with `CM_FIDO_JS8_MESSAGE_LOG_DAYS` (1–365) and `CM_FIDO_JS8_MESSAGE_LOG_DIR` optional wp-config.php overrides. Only recognized expired diagnostic files are removed. Logging failures do not block mail or TX; check the worker journal for a write failure. The log is not retroactive.

For six hours on Port 7 (UTC):
```bash
jq -r '.record | fromjson | select(.time >= (now - 21600)) | "\(.time|todateiso8601) \(.direction) \(.kind) \(.trace_id // "-") \(.text // "") \(.reason // "") mail=\(.mail_id // "-")"' /var/lib/cm-fido-js8/message-log/port-7-js8-*.jsonl
```

For the optional radio activity archive, decode its envelope first as well: `jq -r '.record | fromjson | select((.text // "") | test("\\b(MSG|MSGS|ACK)\\b"; "i"))' /var/lib/cm-fido-js8/radio-archive/port-7-js8-*.jsonl`.


**Heartbeat mail offers:** A BBS-owned HB response on a transmit-enabled, mail-enabled JS8Call TCP port with matching station identity and permission under Automatic Response Ownership includes `MSG ID n` when the calling station has eligible unread mail (for example, `XX9XXX HEARTBEAT SNR -13 MSG ID 142`). The same eligibility and pickup preferences as QUERY MSGS apply: JS8-origin only by default, ALL or OFF for verified callers, eligible unexpired guest mail otherwise. Only the oldest ID is advertised, no separate transmission, and no read/claim on the offer. With no eligible mail, the reply is unchanged. The independent message log records the offered mailbox ID, destination, API submission result and possible TX stages under origin `heartbeat-mail-offer`. Retrieve with `QUERY MSG n`; API observations are not RF confirmation.

JS8Call, JS8Net and JS8Modem decoded source calls are recorded per logical port for `MHEARD`, `MHU` and the dated web MHEARD view. Callsigns are unverified observations. Records contain UTC time, source and backend, and follow the shared log-retention policy.

### Rig status and heartbeat retries

Use `RIG STATUS` to request fresh readings. `RX STATUS` and the port card show recent observations. JS8Modem reports the PTT mode and separates Hamlib connectivity from keying. An offline radio shows unknown PTT and the worker clears its cached dial frequency. The monitor reports loss and restoration once per change. Check the modem host's CAT service if decoding continues with an empty queue and an offline rig. A recovered connection alone does not authorize a transmission.

JS8Call reports PTT through its own API. The worker labels rig connectivity unreported when that API supplies no separate online flag. Both drivers check readiness again before sending. The monitor identifies the driver and distinguishes active or unknown PTT, queue depth, pending TX text, TX availability and a missing response.

Automatic heartbeat replies can retry a temporary readiness failure or timeout twice, five seconds apart. Each attempt requests new readings. The normal 20-second reply deadline still applies. An existing direct ACK window can postpone the first attempt. Retries never extend the deadline. A disabled port, changed endpoint, disabled TX or expired reply cannot cause a new submission. Once an API write is attempted the worker never retries that reply, even if the outcome is unknown. The five-minute retry policy applies separately to manual and scheduled heartbeats.

### Optional external VOX

Keep existing Hamlib ports unchanged. For a dedicated external VOX station, first verify the radio's frequency, keying, release and audio path locally. Use a [JS8Modem version supporting external VOX](https://github.com/cmolnar65/JS8Modem/blob/3cf43219798446a41c713390c54fbe70c72e4aa8/docs/API.md#external-vox-status) with `tx_ptt_mode=vox` and `rig_enabled=false`. To authorize only logical port 8, for example, add the following to `wp-config.php` and restart the JS8 worker.

```php
define('CM_FIDO_JS8MODEM_VOX_PORTS', [8]);
```

The default permits no VOX ports. An offline Hamlib rig never switches to VOX. The authenticated modem must advertise VOX and `TX.GET_STATUS`, report consistent external VOX settings, confirm an idle engine with no queued or active work, and report fresh audio capture. The worker accepts the correlated TX status only during its receipt second or the following second. Ordinary permissions, station identity, holds, receive protection and cooldowns still apply.

External VOX cannot confirm physical PTT or actual dial frequency. CAT retuning and automatic release of interrupted transmit holds are unavailable. Verify the radio and modem before using `RIG RESUME`. Remove the port from the list before repurposing it and restart the worker.

### JS8Modem authenticated RF backend

With `DEBUG OFF`, the JS8Modem Console shows complete unverified observations once, identifiable incomplete observations, and heartbeat or CQ frames. Available estimated RF frequency (`freq~`) and decoded audio offset remain visible in Hz; when RF frequency is unavailable, a recent dial value (`dial~`) is shown if available. `DEBUG ON` shows individual frames and modem reasons in `RX OBS`, including `missing_slot` or `integrity_not_available`. `MON` retains the full observations regardless of Console settings. The dial is from a correlated poll at most 45 seconds old; estimated RF is dial plus offset, so both are approximate rather than frame-time measurements. Missing values are omitted. Observations do not establish message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. While the modem is disconnected or still authenticating and discovering capabilities, the hold reports that recovery capability is being checked. Once the modem is ready, the status and monitor report whether TX.GET_STATUS is unsupported, or automatic recovery is waiting for eligible stable-idle and rig-PTT-off checks; the start of valid stable checks is reported when available. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. The activity log labels checksum-less responses reported as structurally complete `complete, unverified`; incomplete or inconsistent observations remain `incomplete or unverified`. That display label alone does not authorize application handling; only the explicitly validated command, heartbeat and complete-text paths can perform their documented actions. For JS8Modem, the BBS stores up to 16 group subscriptions per port; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem reports `unsupported_character` when a TX request contains a character it cannot accept, and `message_cannot_be_encoded_losslessly` if frame construction cannot preserve the normalized text. These failures do not establish transmission or delivery; correct the text before making a new request. Unknown modem error details remain redacted.


JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

JS8Modem receive observations use the same JS8 Console monitor as JS8Call and JS8Net. With debug on, the Console abbreviates the monitor label to `RX OBS`. They remain observations and do not authorize BBS processing unless verified.

The [JS8Modem API v1 reference](https://github.com/cmolnar65/JS8Modem/blob/39e7c0d9648e5ddcac2a9c0b88ea2dd39deda020/docs/API.md) documents the upstream contract. Use `PORTS`, `MON 8`, `JS8 CONSOLE 8`, `TRACK`, and sysop `RIG STATUS`, `FREQ`, `BAND`, `OFFSET`, `SPEED` (Normal/Fast/Slow), `HALT` and `RIG RESUME`, substituting the configured logical port. JS8Modem API v1 has no native TUNE, FILTER, FREE text or group subscription controls. HALT requests cancellation of the correlated BBS request and holds BBS TX. After connection loss during a request, eligible interruption holds can recover automatically as described above when the modem supports TX.GET_STATUS. Otherwise reconcile or cancel the request and verify the modem before manual resume. A terminal event or absent request does not prove delivery. No automatic retransmission occurs.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.

### Worker connections and recovery

Each configured port connects independently. DNS hostnames use PHP `proc_open` and `/usr/bin/getent` on the worker host. Numeric addresses bypass the resolver. TCP failures retry after about five seconds with a small offset per port. JS8Modem continues to require its loopback tunnel and API token. JS8Net remains receive-only.

* Check `status.json` in the JS8 state directory. Its `updated_at` heartbeat indicates worker liveness. Monitor files change on a new worker generation, a new event or a missing file. An old monitor modification time is normal on a quiet port.
* When `settings_valid` is false, check the worker log, WordPress database and saved packet and radio options. The worker suspends connections and submissions while the options are unavailable. It rechecks settings each status cycle. Existing expiry deadlines continue.
* For each port, check `endpoint_enabled`, `connecting`, `last_error` and the wait reason in `TXQUEUE`. A disabled port or a changed driver, host, TCP port or channel closes the previous connection. Restart the worker to load newly added or changed endpoints.
* Temporary JS8Modem startup, reconnects and settings read failures preserve pending relays and return ACKs until expiry. Explicit port disablement, listen-only selection or revoking forwarding clears pending inbound relay work. Revoking only return ACKs clears that lane. Use `TXQUEUE HOLD` for a temporary pause.

### Received Map refresh

The visible map requests live sections about every 30 seconds using the same signed-in Packet Mail route. It sends station versions and receives changed station cards and activity, current radio information, reports and transmit status. Versions also change when operator permissions, delivery options or form nonces change. Hidden tabs skip requests. An open station query keeps its draft until the form closes. Reload the page after changing the local locator or station settings.
