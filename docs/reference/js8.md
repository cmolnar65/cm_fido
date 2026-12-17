# JS8 integration references and design

These upstream repositories are read-only references. Source links for the core JS8 projects pin the revisions reviewed. Anything Goes BBS continues to use PHP for installed plugin code.

| Repository | Role and source |
| --- | --- |
| [JS8Call-improved](https://github.com/JS8Call-improved/JS8Call-improved.git) | Desktop transceiver and first adapter target. [API](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/docs/API.md), [TCP server](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/JS8_Main/MessageServer.cpp). |
| [JS8Net](https://github.com/JS8Call-improved/JS8Net.git) | Headless transceiver candidate with a separate HTTP/WebSocket API. [Architecture](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/README.md), [server](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/server/js8server.py). |
| [JS8Core](https://github.com/JS8Call-improved/JS8Core.git) | MIT-licensed C++20 modem, decoder, timing and JS8 framing engine. [Integration notes](https://github.com/JS8Call-improved/JS8Core/blob/f609849cbd3ae27e2e9b1223a6668e458556baa6/README.md). |
| [JS8Call-WX_Station](https://github.com/f4iey/JS8Call-WX_Station.git) | Reference for reporting weather station data on request over JS8Call. |
| [ham-microblog](https://github.com/KD9YQK/ham-microblog.git) | Reference for experimental microblogging through the JS8Call API. |

## Implemented JS8Call TCP adapter

Anything Goes BBS uses an optional **JS8 (JS8Call TCP)** port and dedicated PHP worker. JS8Call on the radio host owns audio, tuning and PTT. The worker reads newline-delimited JSON, tracks socket state separately from the last decode, and publishes per-port monitor, station and activity snapshots.

Anything Goes BBS displays raw `RX.ACTIVITY` and `RX.DIRECTED` events. For fragmented activity, it uses first and last flags, dial frequency, speed and offset to assemble a bounded sequence with a known sender. Small offset drift is accepted only when there is one matching buffer. An assembled monitor line is evidence of reception, not a committed mail message.

The [reviewed JS8Call API implementation](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Mainwindow/networkMessage.cpp) provides the station identity, PTT and transmit queue checks used by Anything Goes BBS. The [command receive handler](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Mainwindow/processCommandActivity.cpp) is the interoperability reference for heartbeat and station-query replies. Anything Goes BBS uses `STATION.SEND_HB` for a native heartbeat and `TX.SEND_MESSAGE` for directed traffic. It records the local receive SNR separately from reports sent by a remote station. A submission to JS8Call, its TX/PTT cycle and a remote decode are distinct observations.

### Station and operator callsigns

The [directed-frame encoder](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Main/Varicode.cpp#L1600) uses the station callsign as the RF sender. JS8Call’s separate operator field goes into [ADIF logging](https://github.com/JS8Call-improved/JS8Call-improved/blob/a4233d362ff511c02c3d27441e95f315cfe3e977/JS8_Logbook/ADIF.cpp#L393). Anything Goes BBS therefore permits a queued caller query only when the verified caller’s approved callsign matches the modem’s station callsign. The modem then encodes that same callsign in the frame. An RF callsign received from another station does not establish BBS permissions.

### Remaining interoperability work

Verify messages and mailbox workflows separately from the monitor history. Test routed calls and return paths, operator identification for differing callsigns, and independent acknowledgments with a controlled second station. Evaluate the weather and microblogging references above before choosing wire formats and caller workflows. JS8Net or native JS8Core may be revisited if a headless backend becomes necessary. [Deferred roadmap](../deferred-roadmap.md#js8-radio-port--next-work)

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

### Explicit transmit with native AUTO off

The pinned stock AppImage stages normal-priority API text and can wait for a
local Enter when AUTO is off. The [companion patch](js8call-api-immediate.patch)
targets JS8Call-improved source revision
`a4233d362ff511c02c3d27441e95f315cfe3e977`. Apply it to a separate source copy
and build JS8Call using its normal build instructions. The patch advertises
`API_TX_IMMEDIATE` in `STATION.CONFIG` and accepts `IMMEDIATE: true` on
`TX.SEND_MESSAGE`. The BBS uses it after preflight. JS8Call still checks TX
enablement, idle state, frequency, and pending text before starting.

The stock build still supports supervised sends. With AUTO off, check MON for
the prompt to send at the modem. Leave native AUTO off and retain the self-only
allowlist for BBS-owned mailbox replies. Verify an explicit send on a
controlled second station before relying on unattended operation.
