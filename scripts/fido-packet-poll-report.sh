#!/usr/bin/env bash
set -euo pipefail

# Report packet FBB successes and duplicate BIDs from midnight UTC through now.
# Committed, tossed, and staged entries may describe the same inbound message.
# Run with sudo if your account cannot read the worker journal.
day=$(date -u +%F)
printf 'Packet FBB mailbox activity for %s UTC\n\n' "$day"

format_report() {
    if command -v column >/dev/null; then
        column -t -s $'\t'
    else
        cat
    fi
}

journalctl -u cm-fido-axip.service \
    --since "$day 00:00:00 UTC" --until now --no-pager -o cat |
jq -Rnr '
  def count($kind): map(select(.kind == $kind)) | length;

  [inputs | fromjson? | objects | select(.peer? != null and .peer != "")
   | if .event == "packet_fbb_reverse_fq_received" then
       . + {kind: "poll", activity: "Reverse poll completed"}
     elif .event == "packet_fbb_outbound_message_finished" and .result == "forwarded" then
       . + {kind: "sent", activity: "Outbound mail forwarded"}
     elif .event == "packet_fbb_inbound_message_committed" then
       . + {kind: "received", activity: "Inbound mail committed"}
     elif .event == "packet_fbb_bulletin_tossed" then
       . + {kind: "bulletin", activity: "Bulletin tossed"}
     elif .event == "packet_fbb_message_staged" and .message_type == "P" then
       . + {kind: "personal", activity: "Personal mail staged"}
     elif .event == "packet_fbb_duplicate_rejected" and .message_type == "B" then
       . + {kind: "bulletin_duplicate", activity: "Inbound bulletin offer rejected (duplicate BID)"}
     elif .event == "packet_fbb_duplicate_discarded" and .message_type == "B" then
       . + {kind: "bulletin_duplicate", activity: "Inbound bulletin discarded (duplicate BID)"}
     elif .event == "packet_fbb_duplicate_rejected" and .message_type == "B2" then
       . + {kind: "b2_duplicate", activity: "Inbound B2 offer rejected (duplicate BID, mail type unknown)"}
     elif .event == "packet_fbb_outbound_duplicate_skipped" then
       . + {kind: "outbound_duplicate", activity: "Outbound offer skipped (duplicate BID)"}
     else empty end] as $events
  | if ($events | length) == 0 then
      "No matching poll, transfer, or duplicate BID events in the retained journal for today UTC."
    else
      (["PEER", "REVERSE POLLS", "SENT", "RX COMMITTED", "BULLETINS TOSSED", "PERSONAL STAGED",
        "IN BULLETIN DUPS", "IN B2 DUPS (TYPE UNKNOWN)", "OUT DUPS"] | @tsv),
      ($events | group_by(.peer)[] |
        [.[0].peer, count("poll"), count("sent"), count("received"),
         count("bulletin"), count("personal"), count("bulletin_duplicate"),
         count("b2_duplicate"), count("outbound_duplicate")] | @tsv),
      "",
      (["TIME (UTC)", "PEER", "ACTIVITY", "BID", "AREA"] | @tsv),
      ($events[] | [.time, .peer, .activity, (.bid // "-"), (.area // "-")] | @tsv)
    end
' | format_report
