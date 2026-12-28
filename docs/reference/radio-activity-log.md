# Radio activity log and archive

The Radio Activity Log is a general, opt-in journal for physical radio modem
integrations. Use [RF transmission history](../WordPress-Administration.md#daily-checks) for retained Packet, APRS, KISS, BPQtoAGW, VARA and JS8 transmission evidence. Supported archive sources are JS8Call TCP, JS8Modem and the receive-only
JS8Net WebSocket. AX.25/AX-IP, Telnet, SSH, packet networking, APRS-IS and
other non-RF transports are not recorded by this feature. Other RF modem
adapters may be added later. There is no new service, database migration,
external reporting, radio control command or transmission.

Access to stored logs is restricted to administrators. Amateur radio transmissions are public. Treat downloaded reports as sensitive operational records, especially when decoded text is included. Use **Maintenance & Recovery → Radio log retention** to review each port’s policy. For connection health use **Ports & Radio → JS8 diagnostics**.

## Configure a port

In **Anything Goes BBS → Ports & Radio → Radio ports**, expand
the JS8Call, JS8Modem or JS8Net port. The Radio Activity Logging section is part of that
card and saves with **Save port**. Existing and new ports have logging disabled.

- **Enable persistent radio activity logging:** master switch for this port.
- **Log inbound communications:** log receive observations. With overheard
  logging off, only events explicitly addressed to the configured local
  callsign are retained; group calls, broadcasts and unknown fragments are
  excluded. With overheard logging on, include group, third-party, unidentified
  frames, spot observations and locally assembled receive text. The same
  transmission may generate several distinct API observations; this is not a
  unique QSO or frame-count report.
- **Log outbound requests and observed transmit events:** records application
  TX.SEND_MESSAGE / STATION.SEND_HB socket submission, skips and failures
  separately from modem TX.START, TX.END, TX.FRAME and RIG.PTT notifications
  when supplied. A successful socket write is requested_unconfirmed, not proof
  of RF transmission. An observed start/end/PTT is modem evidence only; never
  assume it corresponds to the preceding BBS request or was decoded remotely.
  Native JS8Call activity lacking event text or frequency remains blank.
- **Include overheard traffic and unidentified receive frames:** explicit,
  independent opt-in; comply with applicable reception and privacy rules.
- **Retain decoded message content:** explicit, independent opt-in; when off,
  the archive does not store message text. Callsigns, metadata and event
  categories may still be recorded.
- **Log radio connection, frequency and station events:** records worker
  start/normal stop, archive start/stop on policy changes, API connections
  and disconnects, and correlated read-only rig frequency observations
  (initial observation and changes, not every poll). These are worker/API
  operating periods, not certification of physical station opening/closure.
- **Archive retention:** 0 means indefinitely; 1–3650 days are supported.
  Default 365. Only completed UTC days strictly older than the retention
  window are removed during the running worker's hourly maintenance. Disabled
  logging, disabled/removed ports and old drivers are not pruned. Reusing a
  logical port with the same driver also reuses its archive history and
  retention policy; back up first if necessary.

The running worker applies archive option changes at its next approximately
one-second settings refresh for an existing matching endpoint. New ports and
endpoint changes still require the normal worker restart. Listen only affects
transmission, not passive archive capture. Logging failures do not stop radio
processing; the port status and log page show failures since worker startup
and the log page shows last successful write when available.

JS8Net records decoded frames, fresh frequency/SNR/offset/mode metadata, local assemblies and connection/rig state. Unverified JS8Net observations require the overheard option; decoded content still requires its separate opt-in. Assemblies are observation only, not authenticated or checksum-verified messages. No TX events are inferred or generated. Cached hello history is not replayed.

## View, export and print

Go to **Anything Goes BBS → Reports & Logs → Radio activity log** in WordPress, or use the link
in a JS8 card. Only users with WordPress manage_options may view or export the
archive. The page is not public and there are no new caller/RF/terminal archive
commands. MON, JS8 CONSOLE, the Received Map and Who Heard Us retain their
existing recent-activity behavior; PSK Reporter data is not RF archive input.

Choose up to 31 UTC days, a logical port (0 for all), exact callsign, direction
(RX/TX/EVENT), band or unknown, and optional case-insensitive message search.
Dates select UTC archive partitions even when the display time zone is changed.
Choose UTC, WordPress local time, or Indian Standard Time; UTC is always kept.
Records are grouped by newest UTC day, then port and recording order (not a
cross-port global chronology). There are 100 rows per page. Use the browser
Print command for each filtered log page (landscape layout) or Export filtered
CSV for every matching row over the selected date range. CSV contains the
individual fields and neutralizes spreadsheet formulas in RF text.
The logbook includes local, source, destination, modem/event type, frequency,
band, SNR, speed, origin, request ID and message when available. The configured
local callsign is not proof of actual modem identity. A TX request may have a
recent correlated dial observation, not a measurement of its emitted frequency.
Unknown fields (including power) remain blank rather than being inferred.
An integrity error is shown even if other filters exclude the damaged row.
Storage usage per port and current worker write status appear above the log.

## Storage and limitations

Private daily JSONL files are stored below
`/var/lib/cm-fido-js8/radio-archive/` (under the configured JS8 state directory
if customized). The optional constant `CM_FIDO_RADIO_ARCHIVE_DIR` can point to
a private, non-web-accessible directory writable by the radio worker and readable
by the authorized WordPress process. Never point it into a public document root.
The worker uses its existing systemd StateDirectory and UMask, creates a 0750
directory and 0640 journal files, and appends under an exclusive file lock.
Each record contains UTC epoch, structured values and a SHA-256 checksum of
the encoded record; the reader detects malformed, partial or checksum-invalid
records. This is corruption detection, not a signed or tamper-proof audit log.
A crash or disk failure can lose observations, and files can be deleted outside
the application. Record integrity errors and worker failures, back up the
archive independently, monitor free disk space, and protect copies and exports.
Disable logging or use indefinite retention when preservation is required.

The archive records only events exposed by the configured modem API while the
worker is connected and logging is enabled; it cannot reconstruct earlier RF
traffic or guarantee every transmission, frame, message or power setting was
reported. JS8Call ALL.TXT on the RF host is independent and may provide additional
evidence. The archive is not a certification of regulatory compliance and does
not replace a required signed or bound paper log. Check your jurisdiction's
licence terms, retention, recording and disclosure obligations before enabling
overheard traffic or content. No automatic data transfer to regulators exists.

## Acceptance (tests 39–46)

39. Save a JS8 card with logging off; verify no new archive day. Enable only
    one port, confirm settings persist independently, and verify an AX/IP or
    Telnet session creates no archive records.
40. On Listen only, observe a directed frame; verify RX metadata and text
    suppression. Opt into content, then overheard traffic separately, and
    verify explicit messages, unidentified frames and assembled records.
41. With an authorized controlled RF test, verify TX request, skip/failure,
    observed TX start/end/PTT and native modem activity are distinguished.
    Compare API observations and ALL.TXT. Never infer successful RF delivery.
42. Observe a 20m to 40m frequency change, connect/disconnect, normal worker
    restart and stop. Verify UTC dates, unknown data, and JS8Net limitations.
43. As WordPress admin filter by port, date, callsign, band, direction and
    text; check paging and UTC/local/IST reporting. As an ordinary caller,
    confirm the archive page and CSV export are denied.
44. Export filtered CSV; validate content, formula neutralization and UTC / IST
    timestamps. Print a logbook page in landscape, including long text.
45. Test retention with old fixture files (not live records), zero/disabled
    retention, restart persistence, permissions, storage usage, malformed
    records and simulated write failure. Verify private storage is not exposed.
46. Run `php test_script/radio_archive_regression.php`,
    `php test_script/js8_band_regression.php`,
    `php test_script/js8_mail_bulletins_regression.php` and
    `node test_script/js8_band_map_logic.cjs`. Run live browser, real worker/RF
    and Plugin Check separately only when authorized. Preserve prior test results.

### JS8Modem authenticated RF backend

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. The activity log labels checksum-less responses reported as structurally complete `complete, unverified`; incomplete or inconsistent observations remain `incomplete or unverified`. That display label alone does not authorize application handling; only the explicitly validated command, heartbeat and complete-text paths can perform their documented actions. For JS8Modem, the BBS stores up to 16 group subscriptions per port; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

The log distinguishes queue acceptance, correlated TX lifecycle, verified completed RX and unverified observations; the token is never logged.

