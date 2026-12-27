# AX/IP efficiency rollback

Each switch affects only `cm-fido-axip.service`. It takes effect at startup and
can be changed independently, including after deploying newer builds. The
switches require no database migration. All three features default to enabled.

| To disable | Add this line under `[Service]` | Startup field that should read `false` |
| --- | --- | --- |
| Batched forwarding queue lookup | `Environment=CM_FIDO_AXIP_BATCH_QUEUE_LOOKUP=0` | `batch_queue_lookup` |
| Queued retry backoff | `Environment=CM_FIDO_AXIP_QUEUED_RETRY_BACKOFF=0` | `queued_retry_backoff` |
| Independent NODES pacing | `Environment=CM_FIDO_AXIP_INDEPENDENT_NODES_PACING=0` | `independent_nodes_pacing` |

## Apply a rollback

1. Run `sudo systemctl edit cm-fido-axip.service`. Keep existing overrides and
   add the line for the feature you want to disable under `[Service]`.
2. Wait until Port 1 is idle. Restarting closes active Port 1 links.
3. Verify that the effective `ExecStart` and drop-ins reference the deployed
   plugin before restarting.

   ```sh
   sudo systemctl show cm-fido-axip.service -p ExecStart -p DropInPaths
   sudo systemctl daemon-reload
   sudo systemctl restart cm-fido-axip.service
   sudo systemctl is-active cm-fido-axip.service
   ```

4. Check the latest listener startup event. Confirm that the selected field is
   `false` and the other fields reflect your intended settings.

   ```sh
   sudo journalctl -u cm-fido-axip.service -b -o cat --no-pager \
     | grep -F '"event":"listener_started"' | tail -n 1
   ```

## Re-enable a feature

Change its value to `1` or remove only its environment line. Reload systemd,
restart the AX/IP worker when idle, and verify that the corresponding startup
field reads `true`.

## What each switch changes

- **Batched lookup.** Disabling restores the per-partner queue checks. An error
  in the batch query already falls back to those checks for that pass.
- **Queued retry backoff.** Disabling restores the previous timing for
  automatic attempts triggered by queued mail. When enabled, successive
  failures use a 30-second delay that doubles up to five minutes. Due
  scheduled polls, manual polls, and Mail For reverse pickup can still run.
- **Independent NODES pacing.** Disabling restores the shared NODES
  advertisement queue. When enabled, eligible MAPs share the Port 1
  advertisement budget and each failed send gets its own 60-second retry
  delay.

## Verify outbound broadcasts in Packet Routes

Check **Independent NODES pacing** above the table after the worker publishes
a fresh snapshot. Older workers and stale snapshots show **Unavailable**.
Expand **Outbound NODES** beside a MAP's transport to see its last successful
local send, last complete broadcast and next scheduled opportunity in UTC.
A broadcast is complete when the worker sends all its fragments in order.
Only the receiving station can confirm reception.

Progress and advertised destinations cover successful fragments of the current
or latest broadcast. A retry increments the failure count on each failed
attempt. A discarded partial broadcast counts once as interrupted. Refresh
requests during independent transmission leave the current sequence intact.
Counters reset on worker restart. The worker does not reconstruct earlier
interruptions from the journal.

During a broadcast the next time applies to the next fragment. After completion
it applies to the next broadcast. Other peers share the same send budget and
may delay transmission. In shared queue mode only the head of an active queue
has a scheduled time. A dash indicates an unknown or unscheduled time.
