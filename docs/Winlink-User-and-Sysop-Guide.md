# Winlink user and sysop guide

## Reading Winlink alongside other mail

Use **BBS home → Personal Mail** and filter by Winlink, or open `GUIDE IN` and look for the Winlink mode. `GUIDE SENT` shows outgoing history. Select a received message and choose reply to retain Winlink. For a new message enter `GUIDE WRITE`, leave the physical port blank and select Winlink if permitted. Use a callsign or Internet address. Outbound submission must be enabled on the mailbox.

A unified mailbox entry does not initiate a CMS connection or enable RF pickup. Check [mail permissions](Unified-Mail.md) before forwarding across modes. Keep gateway, polling and Relay acceptance tests separate. Reverse Relay SYNC reconciliation and native Hybrid routing remain [on hold](development/TODO.md#5-winlink).

Winlink mailbox polling, gateway access, and Relay SYNC use separate settings.
Start with one mailbox on a Winlink-compatible endpoint you are authorized to
test. Each feature is opt-in.

## Sysop setup

1. Update the plugin and open WordPress administration to install the Winlink
   tables. Keep your WordPress authentication salts backed up securely.
   Changing those salts requires entering the stored Winlink secrets again.
2. Under **Mail & Forwarding → Winlink**, set the mailbox host and TCP
   port. Enable **per-account mailbox polling**. Keep outbound submission,
   redirection, the CMS gateway, and Relay SYNC disabled for the receive-only
   trial. Select verified TLS if the endpoint provides TLS.
3. In **Users & Security → Caller directory** or the **imported BPQ user editor**, verify the user's
   approved callsign. Enable RMS polling for that user. A linked imported user
   uses the approved WordPress Packet account. An unlinked, approved imported
   identity has its own account and inbox, administered from the editor.
4. Ask the account owner to configure their own Winlink password and the SSIDs
   they are authorized to poll. The base callsign is always included. Account
   passwords and the gateway secret are stored separately and never displayed.

## Receive and read mail

From the server, run one poll for the approved callsign using the actual
installed plugin path.

```sh
php /var/www/cmolnar.com/wp-content/plugins/anything-goes-bbs/worker/cm-fido-winlink-poll.php \
  --wp-path=/var/www/cmolnar.com --call=KO4YAW
```

A plain poll downloads mail and never sends from the outbox. Check the
**Winlink inbox** on the Packet profile, or the imported user editor for a
standalone BPQ identity. Open the subject to read the body and download
attachments. The BBS terminal command `POLLRMS` displays the account's last
poll result.

If the manual poll rejects a proposal block, its command output identifies a
sanitized category: invalid FC proposal (with a field category and counts),
checksum without proposals, invalid checksum format, checksum mismatch, or an
unexpected protocol line. For a server notice it also reports fixed `notice`
categories (`authentication`, `service`, `protocol`, or `other`) and a
fixed `marker` (`asterisks`, `error`, `invalid`, `denied`, or
`rejected`). For example, `type=server_notice, notice=other,
marker=asterisks, accepted_proposals=0`. The category is a wording-based hint,
not proof of the cause, authentication success or rejection, or server state.
It does not print the received line, message ID, message contents, password or
authentication response. A generic unexpected line does not establish its cause. The account
page and `POLLRMS` retain the general last status; they do not show the
detailed CLI diagnostic. Share only the sanitized error when requesting help.
A rejected block is not accepted by the BBS; earlier blocks in the same session
may already have been processed.

For a manually requested, receive-only notice investigation, add the opt-in
`--diagnose-notice` option:

```sh
php /var/www/cmolnar.com/wp-content/plugins/anything-goes-bbs/worker/cm-fido-winlink-poll.php \
  --wp-path=/var/www/cmolnar.com --call=KO4YAW --diagnose-notice
```

This performs an ordinary receive poll, so mail may be received and stored.
It cannot be combined with `--send` or `--relay-sync`. For a server notice,
the command adds `indicators=` followed only by fixed allowlisted labels
such as `callsign_term|not_term|registered_term`, or `none` if no labels
match. It also reports `tokens=`, a sequence of up to 32 fixed allowlisted
word labels in the order encountered, or `none`. Unlisted words, numbers,
punctuation and identifiers are discarded, so adjacent labels do not imply
the original words were adjacent. Labels only describe matched wording; they
do not establish the cause or server state. No raw notice, arbitrary text,
identifiers, password, authentication response, or message contents are
printed or saved by this diagnostic. The server notice is still rejected.

A poll accepts an envelope addressed in To or Cc to the configured callsign or
SSID. A transfer block is acknowledged after storage. MIDs suppress repeat
deliveries within that mailbox. The database retains a bounded checkpoint for
one interrupted proposal per account. The next poll of the same endpoint and
proposal can request a restart from the last saved data record. Checkpoints
older than 24 hours are ignored. The full compressed CRC and wire checksum are
checked before the message is stored. An incompatible offset or repeated
header clears the partial so a later poll can start again.

## Send or redirect Packet Personal Mail

Enable **explicit per-account Winlink submission** and leave the account's RMS
polling enabled. The profile shows an outbox and form for one or more callsigns
or Internet addresses and an optional attachment. Queueing saves an immutable
compressed B2F envelope with its MID. It does not start a session.

Run the same poll command with `--send` to attempt one queued message and then
check for inbound mail. The outbox separates acknowledged transfer, peer
duplicate, deferral, and rejection. A dropped transfer stays queued under the
same MID. If the peer requests an offset, Anything Goes BBS retransmits from its stored
compressed envelope.

To allow Packet Personal Mail to enter the Winlink outbox, also enable
**Packet Personal Mail redirection**. The routes `RMS` and `WINLINK.ORG` are
explicit Winlink requests. For mail with no explicit route, an approved local
recipient's **Redirect to RMS** flag applies when **Don't add @winlink.org** is
clear. Redirection uses the sender's enabled Winlink account. A redirected
message is queued once and is not inserted into the local Packet inbox.

## System gateway and AX.25 RMS

Enter the authorized gateway callsign, secret, host, and port in the system
card, then enable the CMS gateway. An authenticated direct Telnet user can
open `CONNECT CMS`. For AX.25 use, configure a distinct **RMS application
callsign** on Port 1 and restart the AX/IP worker. Only callers from a verified,
configured MAP endpoint with an approved Packet callsign can use that
application. RMS carries client data through the gateway session. It does
not read messages from an individual WordPress inbox.

You can configure an external RMS Relay host for connection-failure fallback
from a plain TCP gateway. Verify client authentication and binary transfers
with the intended CMS and Relay before advertising the gateway. Anything Goes BBS does not
fall back from TLS to plain TCP.

## External RMS Relay SYNC

Use a dedicated, trusted Relay SYNC listener. Configure its host and port,
enable SYNC, and set the gateway callsign. Prefer verified TLS where the
listener supports it. The PO Sync callsign logon provides no password challenge,
so keep a plain listener on an isolated private path.

Run the mailbox command with `--relay-sync` instead of `--send` to submit
one queued message. A positive AddMessage acknowledgment records
`relay_accepted`. This means Relay has the message. Delivery to CMS or the
addressee is a separate event. Duplicate and refusal outcomes remain visible
in the outbox. Reverse SYNC reconciliation is pending. Use the normal
per-account mailbox poll for receive.

## Radio-only Hybrid operation

Native participation in Winlink's radio-only Hybrid network is pending an
approved third-party interoperability path. For outage operation, use an
authorized external RMS Relay and its supported radio stack. Anything Goes BBS's gateway
fallback and SYNC submission do not independently select HF paths or act as a
Winlink Message Pickup Station.

[Winlink Hybrid network and participation requirements](https://winlink.org/HybridNetwork)
