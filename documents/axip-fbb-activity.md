# AX/IP FBB operations

## Collect partner settings

On the WordPress host, run this from a checkout containing the diagnostic script. The standard systemd worker drop-in supplies WP_ROOT and WP_SERVER_NAME. Use the PHP CLI and the WordPress service account.

```bash
umask 077
sudo -u www-data php < scripts/axip-partner-report.php > axip-partners.json
```

For a custom unit, pass the WordPress root and server name explicitly. Additional arguments replace the default callsign list.

```bash
sudo -u www-data php scripts/axip-partner-report.php /var/www/wordpress example.org KC2NJV-8 KE0GB-7
```

The defaults are N5CTS-11, N2MH-7, KE0GB-7, KC2NJV-8 and KO4YAW-15. Matching includes sibling SSIDs and routes with a matching connect target. Times and intervals use the saved values in seconds for intervals and timeouts. Zero prompt or reverse timeout inherits the incoming timeout.

This CLI diagnostic loads WordPress, reads configuration and issues SELECT queries for recovery counts and up to 50 unresolved records. It never requests a poll, releases claims or starts workers. Review the JSON before sharing. It contains MAP addresses, callsigns and unresolved outbound BIDs. Only recognized connection commands are printed. Credentials, unrecognized commands, EXPECT arguments, recovery payloads and message bodies are excluded. The plugin ZIP excludes scripts.

## Direct mailbox detection

For supervised AX.25 connections with a single ordinary BBS step, the parent listens for 1.5 seconds before sending BBS. A partial SID can extend this once by 1.5 seconds. A recognizable unsolicited SID cancels the pending BBS command for this session. The matching prompt produces packet_fbb_direct_mailbox with advertised_mode Normal, B1 or B2. A node prompt alone is ambiguous. Slow greetings may arrive after BBS and cannot establish that BBS was unnecessary.

Explicit SKIPPROMPT, login and multi-hop scripting retain their command order. NET/ROM can also recognize an unsolicited SID at sign-on. The worker never edits the saved script. Check repeated direct greetings and subsequent successful mailbox negotiations before removing a BBS step. The advertised capability and selected transfer format can differ. A Normal SID does not enable automatic fallback from a binary route to text forwarding.

```bash
sudo journalctl -u cm-fido-axip.service --since '90 minutes ago' -o cat --no-pager |
  jq -Rr 'fromjson? | objects | select(.event == "packet_fbb_direct_mailbox") |
    [.time,.peer,.transport,.advertised_mode] | @tsv'
```

## Read the counters

Open Anything Goes BBS → Packet Report → AX/IP FBB activity. Select 30 minutes, 90 minutes, 6 hours or 24 hours. The view reads the latest 64 MiB of the active JSONL file on demand and lists the latest 100 transfers and diagnostics. Configure CM_FIDO_PORT1_LOG on the web host if the worker uses a custom log path. Rotated logs and older workers without typed delivery events can leave gaps.

* Starts, mailbox-ready events and failures can span time windows. A session can transfer mail and later fail.
* RX bulletins count imported bulletins. RX committed can include the same messages.
* TX accepted counts remote acceptance. TX confirmed requires the local delivery update to succeed. TX bulletins are confirmed type B deliveries. Never add these counters together.
* Repeat skips count additional duplicate responses to the same partner for a BID within the window. Offers to different partners are independent.
* Merged counts automatic polls combined with another session for the same route up to ten seconds early. Manual and beacon polls retain their scheduling.
* Reverse done includes remote FQ and supervised completion after the receiver has processed the exchange. A disconnect before completion remains a failure.
* Review events indicate a need to inspect FBB Recovery. A child failure can leave the parent with incomplete payload information. Verify the durable record and the remote BID before considering a resend.
* Configuration warnings flag unsupported scripts, missing MAPs, ambiguous SSID selection and disabled binary capabilities. Remote busy, unavailable mailbox and rejected command responses are recorded separately. A timeout alone cannot establish which end is at fault.
