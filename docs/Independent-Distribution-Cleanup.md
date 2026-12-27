# 0.5.3 independent-distribution cleanup

> **Historical scope.** This file records the 0.5.3 packaging review. For current build instructions use [INSTALL](INSTALL.md). For the later findings and documented performance exceptions see [Plugin Check](development/Plugin_Check.md). The production ZIP is built from the runtime allowlist. Check the exact archive for the intended revision before distribution.

This is a codebase security/compatibility cleanup, not certification for the
WordPress directory. After separate approval, four external-service defaults are opt-in for new installations. Existing installations retain their saved settings and previous implicit defaults. RF transmission policy, storage architecture, existing protocol payloads and worker service topology are unchanged.

| Review area | Implemented or verified |
| --- | --- |
| Authentication | Local chat actor IDs are independent of authentication-salt rotation after migration. Existing local profile, session and recent message IDs are retained. A non-autoloaded option contains a plugin-specific random key and opaque legacy ID mappings, never the WP salt. Web terminal tickets remain single-use, bound to a validated WordPress session. |
| Request authorization | Reviewed registered admin-post and AJAX handlers for nonce and role/owner checks. The mail rule renderer now explicitly requires manage_options, chat requires POST, and runtime/library PHP files without a direct-access guard now reject web execution outside WordPress. Worker scripts remain executable through CLI and include-able where required. |
| Text and rendering | Rule comments and browser bulletin bodies, radiogram text and Winlink compose fields check text/control characters without HTML-stripping protocol data. Existing escaped display, prepared SQL and per-field door JSON argument validation remain. BID validation occurs before redisplay; malformed scalar input is rejected. |
| Assets | Packet route/node refresh, MAP row editing, port-card CSS, radio archive print CSS and mark-all-read dialog behavior are served as scoped WordPress-enqueued assets. |
| Paths and dependencies | JS8, KISS, VARA, Telnet and outbound resend no longer assume a fixed plugin directory depth. Explicit WP root remains authoritative; the CLI setup checks PHP 8+, ISP checks the core mailer dependency before loading it. Optional feature requirements are documented. |
| External services | Readme documents actual endpoints, transmitted fields, circumstances and current configuration controls, including BACKBONE.NA and PSK Reporter. No external policy research is included. The approved default changes apply only to fresh installations. |
| Local data | Verified file-area storage boundary, PHP upload provenance, size and filename validation, random object keys, moderation and download authorization. Uploads keep their PHP-provided temporary path intact and reject collisions. Radio archive validation now also covers document/content roots, rejects unsafe paths before creation, and limits reads/retention to private directories and regular daily files. |

## Operational limits

* Complete the chat migration with the existing WordPress salts before rotating
  them. Unmatched legacy actors are not reassigned or deleted. A previously
  orphaned profile cannot be reconstructed without the original salt.
* BPQ password, ISP Mail and Winlink encryption still deliberately derives keys
  from the site's WordPress configuration. Moving those credentials to an
  independently managed encryption key requires an operator-controlled secret
  provisioning/backup and migration design; storing a decryption key beside
  ciphertext in the database would weaken existing at-rest protection.
* Keep private directories writable only by the worker or its trusted shared
  group, outside all web-served paths. WordPress cannot discover arbitrary web
  server aliases; sysops must verify their web server configuration. This
  preserves native streaming and locking, rather than using public uploads or
  moving raw packets and journals into WordPress.
* New installations require opt-in for both public maps and both automatic catalog downloads. Upgrade detection runs before schema setup and retains legacy defaults without rewriting saved choices. The BACKBONE.NA schedule has its own administrator control; both manual catalog refreshes remain available. Formal third-party policy verification and WordPress-directory certification are outside this independent-distribution change.
* Offline tests cannot exercise real RF, live WordPress/MySQL migration, admin
  hooks in a real browser, native systemd or actual file uploads. Verify on a
  staging installation with existing chat profiles before production use.

Run `php test_script/independent_cleanup_regression.php` to test migration,
salt rotation, text validation and CLI/archival path boundaries without network.

The [draft release notes and acceptance checklist](Release-Notes-0.5.3.md) document the remaining sysop testing and Plugin Check steps.

## Development checks for future changes

- Use the WordPress Options API for settings and policy markers. On a first
  external-service policy publication, honor a successful option write even if
  a stale negative object-cache entry hides its immediate read-back. Refresh the
  option/negative-options cache, retain the confirmed policy for that site in
  the current request, and fail closed on an actual unsuccessful write without
  a valid existing marker. Do not flush the entire site cache or alter an
  existing installation's saved reporting/schedule settings.
- Prefer WordPress APIs wherever they implement the required operation.
  Custom BBS tables, live worker queues, one-time chat identity migration and
  schema verification may require direct prepared queries. Use identifier and
  value placeholders, check query outcomes, and document each necessary
  uncached direct query beside the statement with the specific
  `WordPress.DB.DirectDatabaseQuery.DirectQuery` and
  `WordPress.DB.DirectDatabaseQuery.NoCaching` exceptions. Do not globally
  disable these checks or cache state where it can become stale across workers.
- Runtime PHP libraries that support standalone CLI use must retain an
  explicit WordPress access guard with a CLI exception (nested condition).
  Keep the guard recognizable to the direct-file-access checker; never add a
  blanket `ABSPATH` requirement that breaks native workers or doors.
- For modified PHP, check the applicable prepared SQL, direct database query,
  validated input, global prefix and direct-access findings before a release
  checkpoint. Preserve literal wire/message text with explicit validation,
  not HTML-stripping sanitization. The release-package Plugin Check remains a
  sysop acceptance step.

The focused `external_service_defaults_regression.php` fixture covers a
successful write with stale read-back, actual write failure and retry,
competing publication, unexpected marker values and separate sites.
