# JS8 integration references and design

These upstream repositories are read-only references. Source links for the core JS8 projects pin the revisions reviewed. Fido Packet continues to use PHP for installed plugin code.

| Repository | Role and source |
| --- | --- |
| [JS8Call-improved](https://github.com/JS8Call-improved/JS8Call-improved.git) | Desktop transceiver and first adapter target. [API](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/docs/API.md), [TCP server](https://github.com/JS8Call-improved/JS8Call-improved/blob/a455f086c3b80aadeb7c66a8e68fb2ae31d52a18/JS8_Main/MessageServer.cpp). |
| [JS8Net](https://github.com/JS8Call-improved/JS8Net.git) | Headless transceiver candidate with a separate HTTP/WebSocket API. [Architecture](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/README.md), [server](https://github.com/JS8Call-improved/JS8Net/blob/5019ceb2e51b75ac655f47dc7d1edac6c6329ff4/server/js8server.py). |
| [JS8Core](https://github.com/JS8Call-improved/JS8Core.git) | MIT-licensed C++20 modem, decoder, timing and JS8 framing engine. [Integration notes](https://github.com/JS8Call-improved/JS8Core/blob/f609849cbd3ae27e2e9b1223a6668e458556baa6/README.md). |
| [JS8Call-WX_Station](https://github.com/f4iey/JS8Call-WX_Station.git) | Reference for reporting weather station data on request over JS8Call. |
| [ham-microblog](https://github.com/KD9YQK/ham-microblog.git) | Reference for experimental microblogging through the JS8Call API. |

## First port

Add an optional **JS8** port in **Packet Ports** with a dedicated PHP worker and a JS8Call TCP backend. JS8Call remains on the radio host and owns audio, tuning, and PTT. Fido connects to its configured API endpoint, normally localhost TCP 2242, using newline-delimited JSON. With a separate radio host, keep the API on loopback behind a private tunnel or restrict it to an isolated management network. The API can issue transmit and rig commands. Keep it off the public Internet.

Use port numbering, **Listen only**, worker status and `MON` conventions from the existing radio ports. Reuse their configuration and status patterns. JS8 carries short text messages and directed decodes, so give it message-oriented handling independent of AX.25 link state, NET/ROM circuits, FBB and KISS framing. The native modem library would require an additional process or native binding and an implementation for audio timing and rig control. JS8Net already supplies those pieces for a future headless backend, with its own API and runtime dependencies.

## Receive and transmit phases

1. Start disabled by default and configure the first test port **Listen only**. Validate API connectivity and the backend station callsign. Consume `RX.ACTIVITY` for monitoring and `RX.DIRECTED` for directed traffic. Show time, callsign, dial frequency, offset, speed and SNR when present. Track socket health and the most recent decode separately. Bound line sizes and monitor retention. Store ordinary traffic only as needed for monitoring. Route messages addressed to the configured station to a separate JS8 inbox if enabled. An RF callsign is unauthenticated input and conveys no BBS login, posting, relay or sysop privileges.
2. After receive-only verification, add short, explicit sysop sends through `TX.SEND_MESSAGE`. Serialize requests per rig and track local transmit activity and PTT using the supported API events. A request, a local transmit cycle and a remote acknowledgment are separate events. The documented behavior for a nonempty transmit editor and the availability of newer events such as `TX.START`, `TX.END` and queue depth must be checked with the installed build. Handle inconclusive or interrupted sends without automatically repeating them.
3. Keep heartbeats, automatic replies, relaying and caller-originated sends off in the first version. Configure the radio-side app accordingly for a receive-only test, since the Fido setting controls Fido's own requests. Keep shared HF audio and transmitter coordination separate. Test transmit with a dedicated rig or an explicitly coordinated transmitter after authorization.

## Verification

Use a mock TCP server first to test split JSON lines, unsolicited events, reconnects, malformed messages, listen-only send blocking and directed-message routing. Then use a controlled JS8Call station for receive-only testing and confirm that a live decode appears on the correct Fido port. A later authorized two-station test should record the local send, the independent remote decode or explicit acknowledgment, and the resulting Fido status. Check that enabling or stopping the JS8 worker has no effect on existing AX/IP, KISS, VARA or BinkP operation.

JS8Net is a candidate for a later Linux or Raspberry Pi backend. Review its WebSocket command handling and deployment before use. The reviewed server defaults to binding all interfaces. Native JS8Core integration remains a separate option if operating an external backend becomes a practical limitation.
