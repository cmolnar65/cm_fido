# Plugin Check for Anything Goes BBS

## Scope of a result

Record the source revision, package filename, WordPress and PHP versions, checker version and selected checks with each report. Use the Git revision and package fingerprint to identify the 0.6.0 release ZIP. The notes below document findings from earlier builds.

When reviewing admin or terminal changes, check capabilities and nonces on settings saves, escaping in the navigation preview, restoration of reviewer identity and the packaging of both terminal traits. Use the [handoff](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) for the application baseline. No automatic Plugin Check run is attached to documentation changes.

Run on request against the unpacked output of `bash scripts/build-plugin.sh` in disposable WordPress. Keep Plugin Check separate from routine lint and regressions. Use a fresh plugin directory for each candidate. Run from the disposable WordPress root with Plugin Check installed and activated.

```sh
wp plugin check anything-goes-bbs --format=strict-json \
  --fields=file,line,column,type,severity,code,message,docs --severity=1
```

For the five default runtime checks, activate both plugins in a separate disposable site and load Plugin Check's early CLI bootstrap.

```sh
wp plugin check anything-goes-bbs \
  --require="$PWD/wp-content/plugins/plugin-check/cli.php" \
  --checks=enqueued_scripts_size,enqueued_styles_size,enqueued_scripts_scope,enqueued_styles_scope,non_blocking_scripts \
  --format=strict-json --fields=file,line,column,type,severity,code,message,docs --severity=1
```

The focused package check set is `plugin_header_fields,plugin_readme,file_type,plugin_content`. Inspect both warnings and errors even when the process exits successfully. Run `bash scripts/check-plugin.sh` separately in the configured disposable test checkout.

## Baseline and remediation

At 63702481e392, Plugin Check 2.2.0 reported 214 errors and 329 warnings across 66 package files. These included 115 direct query and 109 cache findings, 130 native file operations and 36 entry point guards. A single line can trigger multiple findings.

The 0.6.0 development package at `9c79a0b106d1` had 127 errors and 143 warnings across 33 files in the 31 default static checks on WordPress 6.8.12 and PHP 8.4.27. The five runtime checks and four focused package checks had zero findings. A separate compatibility test reproduced a backup-list failure when `array_is_list()` was unavailable, which includes PHP 8.0 with WordPress 6.2–6.4.

The remediation package at `82124c352102` returned zero findings across all three check sets. The verified release ZIP `anything-goes-bbs-0.6.0.zip` from tag commit `991a3fafece6` passed the static, runtime and focused package runs. The package also passed fresh installation, upgrade from `0.5.8` and a browser export and selective restore round trip on PHP 8.0.30 with WordPress 6.2. [Package and backup verification](Anything_Goes_BBS_Development_Handoff_058.md#060-plugin-check-remediation)

The post-tag `af2f6d6` AX/IP checkpoint and `5fa4587` Signal Fleet checkpoint have separate off-air regression records. The `5fa4587` development ZIP passed integrity verification. Its Plugin Check status remains pending if a new audit is requested. The zero-finding 0.6.0 result applies to the preserved tagged package. [Current development verification](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification)

Worker entry points retain standalone CLI access. Web entry points require WordPress. Use literal SQL templates with bound identifiers and values, unslash and validate request fields at input, escape output for its destination and document translation placeholders. The offline mail regression checks recipient boundaries and immediate visibility of message flags in MariaDB.

## How to review exceptions

Each new PHPCS exception names the affected rule on one line and gives the local reason after `--`. Review the operation again if its inputs, caller, ownership or transport change. Keep the scope limited to that line. A clean report includes these exceptions and does not imply directory approval.

* RF, AX/IP and FBB workers need nonblocking descriptor access, bounded reads and writes, EOF and explicit close. The parent owns the link and must service timers while children work. WordPress filesystem methods cannot stand in for sockets and process pipes.
* Spool, recovery and file transfer code relies on local exclusive creation, locking, permissions, flush and sync, and same-filesystem rename where used. Preserve atomic publication and recovery ordering. Stream large payloads in bounded chunks. Do not add credential prompts or remote filesystem transports to worker loops.
* Database transactions, advisory locks, reservations, duplicate checks, mailbox state and live queues require current connection or committed state. Cached results could permit a duplicate offer or a stale recovery decision. Keep prepared ownership predicates restricted to internal helpers. Do not interpolate request data.
* Read-only filters, page selection and notices use no action nonce. Retain permission and nonce checks on administrative mutations. Machine exchanges use protocol authentication. Preserve exact bytes for protocol payloads and credentials where text normalization would change their meaning.
* CLI diagnostics belong on the error stream or in the service journal. Displaying PHP errors on a child protocol stream can corrupt frames. Keep process invocation confined to controlled executables and arguments. Review diagnostics for sensitive content.
* Validate binary download authorization and headers before streaming. HTML escaping would alter binary data. Escape HTML separately when rendering administrative views.

Local regressions exercise behavior. They do not measure on-air latency or replace live monitoring.
