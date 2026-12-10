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
