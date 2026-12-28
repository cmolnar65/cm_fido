# Anything Goes BBS 0.5.3 — draft release notes

> **Archived draft.** The status, version-specific commands and unchecked items below describe the original draft. For the 0.5.8 release use [the tagged source](https://github.com/cmolnar65/cm_fido/tree/0.5.8). For 0.6.0 development status see the [changelog](../readme.txt) and [development handoff](development/Anything_Goes_BBS_Development_Handoff_058.md) and [current installation instructions](INSTALL.md).

**Status at drafting** — Development on develop, untagged and unpublished. Independent
distribution cleanup completed in code; sysop regression testing and WordPress
Plugin Check are pending. Do not publish or merge before acceptance.

## What's new

- Recover incomplete plugin database schema initialization instead of marking an
  incomplete table repair as successful.
- Discover heard JS8 groups passively in the Console and map, with band-aware sender observations and sysop-only additive modem subscriptions.
- Permit group-directed text, queries and MSG from the JS8 Console with existing caller transmit permissions; retain individual mailbox retrieval and BBS-owned heartbeat control.
- Show outbound JS8 heartbeat API submission and modem TX observations in the
  JS8 console without representing an API request as confirmed RF transmission.
- Retain skipped JS8 heartbeats for bounded retry, distinguish busy and recent
  TX cooldown, and rearm the automatic interval after submission. Add the
  per-port console timezone setting (UTC by default).
- Add sysop-only JS8Call radio controls in the Console and port card, with
  correlated readback, persistent transmit hold and configurable TUNE timeout
  (20 seconds by default, 5–30 allowed). Show the live dial frequency on the map.
- Keep existing chat identities, names, QTH and recent message references
  accessible across future WordPress authentication salt rotations.
- Harden direct PHP entry protection, request authorization, typed browser input,
  output handling and admin script/style enqueueing.
- Improve CLI WordPress-root discovery and dependency checks while keeping native
  workers and private file storage.
- Disclose actual external services and their data use. For fresh installations,
  public Packet Nodes and BPQ Chat Map reports, automatic Nodelist downloads and
  automatic BACKBONE.NA downloads now require opt-in.
- Add an independent weekly BACKBONE.NA schedule control; manual downloads
  are unaffected.

## Compatibility and upgrade notes

- Existing installations preserve saved reporting settings and Nodelist cadence,
  as well as previous implicit enabled defaults. BACKBONE.NA weekly updates stay
  enabled on an upgrade until the sysop disables them. No existing options are
  overwritten by the new defaults. The per-site classification persists across
  activation/deactivation and worker restarts.
- Back up WordPress database and private worker state. With the original WP
  authentication salts still in place, complete a normal WordPress load to
  migrate chat identities before rotating salts. Existing BPQ password, ISP Mail
  and Winlink encryption still depends on the original WP-derived keys.
- Follow the [installation guide](INSTALL.md), the
  [migration guide](Upgrade-from-Fido-Packet.md), and the
  [Web Sysop Guide](Web-Sysop-Guide.md). Keep the existing service configuration,
  private directories and user permissions. Apply worker updates using the
  documented restart process.
- No change to RF transmission requirements, peer protocols, or optional service
  settings beyond the four new-installation defaults. Heartbeat retries preserve
  all transmit-readiness checks.

## Sysop acceptance checklist (pending)

Record the tested commit, exact package, PHP/WordPress versions, and PASS/FAIL
before marking the release ready.

### New and existing installations

- [ ] Fresh database: activate; confirm schema setup completes and both public map
  reporting checkboxes are unchecked (even after enabling Packet Mail).
- [ ] Fresh database: no Nodelist or BACKBONE.NA automatic cron event exists.
  Enable then disable each schedule independently using its admin form; check
  the schedule is created/removed and cached data is retained.
- [ ] Verify on-demand refresh works with the corresponding schedule disabled.
  Verify a stale scheduled callback does not perform network I/O when disabled.
- [ ] Upgrade a copy of a configured installation: explicit on/off map flags and
  Nodelist settings/cadence are unchanged. When legacy values were missing,
  old enabled defaults remain. BACKBONE.NA retains its previous weekly schedule.
- [ ] Confirm fresh-install opt-outs and upgrade defaults survive reactivation,
  normal WordPress loads and worker restarts; check that missing map flags use
  the same defaults in the UI and worker.
- [ ] Confirm existing JS8/PSK Reporter, APRS-IS, Winlink, map tiles and configured
  peers retain their prior enablement and behavior.

### Security and functionality regressions

- [ ] Database initialization/repair, chat identity migration and salt rotation
  on a disposable installation; existing chat profiles and messages retained.
- [ ] Nonces, role/owner enforcement, direct-access protection, malformed form
  values and valid literal radio/message text.
- [ ] Scoped admin assets, map-row editing, radio port settings, 15-second route
  refresh, print view and Mark All Read confirmation.
- [ ] CLI bootstrap with standard and custom WordPress paths, invalid explicit
  roots, and missing optional dependencies.
- [ ] Approved private file uploads/downloads, storage path checks, radio
  archive filtering/retention and sysop export.
- [ ] BinkP, AX/IP/NET-ROM/FBB, terminal/mail/doors, NNTP, Winlink, APRS, JS8
  mailbox/query and heartbeat console regressions for enabled features.
- [ ] Review any prior baseline failures in radio archive, bulletin navigation,
  ISP Mail, terminal screen and door tests with native PHP.

Suggested focused offline checks from the repository root:

```sh
php test_script/external_service_defaults_regression.php
php test_script/independent_cleanup_regression.php
php test_script/schema_install_regression.php
php test_script/js8_heartbeat_monitor_regression.php
```

### Package and Plugin Check

On the development checkout, confirm it is clean and build the test ZIP:

```sh
cd /home/cmolnar/code/cm_fido
git switch develop
git pull --ff-only origin develop
git log -1 --oneline
git status --short
bash scripts/build-plugin.sh -release 0.5.3
```

- [ ] Install the resulting `dist/anything-goes-bbs-0.5.3.zip` on a test site and
  check the version/build identifier.
- [ ] Run WordPress Plugin Check on the ZIP/install and record findings.
- [ ] Record regression and Plugin Check results; resolve blockers before
  approving merge/tag/release. Do not claim WordPress.org approval.
- [ ] After explicit release authorization, build from the approved release
  commit, publish the ZIP and release notes, and link the installation, upgrade
  and user guides.

No release status or test outcome is asserted by this checklist.

- JS8Call directed receive protection is enabled by default: six configurable slots (1–12); early directed frames and outbound queries protect the receive window, defer unrelated BBS TX, and allow a ready response to the sole completed peer. RIG STATUS and console/monitor show the guard. See the JS8 reference and sysop guide.

- JS8 ham-microblog compatibility: dedicated MICROBLOG bulletin area, verified local publishing, opt-in station announcements and directed/group POST? replies, separately opt-in named-author sharing, console reading/query commands and sysop RF hold. Original author/time deduplication, provenance and normal bulletin readers; no Packet forwarding or automatic rebroadcast.
- Independent persistent private JS8 message-processing log for local MSG assembly, mailbox outcomes, outgoing queue and possible RF activity; 30-day retention by default. See docs/reference/js8.md.
- BBS-owned JS8 heartbeat replies advertise the oldest eligible waiting message ID, honoring existing pickup preferences and logging the offer in the private message processing journal.
