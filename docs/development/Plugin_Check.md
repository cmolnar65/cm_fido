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

## December 31 account and mailbox cleanup

Compared the installed report generated at 17:06:53 with local development baseline `df950fc4b300`. The export contains no checker version or Git revision. The local run reproduced the same findings by file, rule and type. Three terminal warnings moved by line number. The clean runtime source for the follow-up run is `19853176f941`, still labeled 0.6.1 internally. No release was created.

### Reproduction

Used separate disposable WordPress 6.8.12 installations with PHP 8.4.27, Plugin Check 2.2.0 and the BBS active. Each installation used a fresh directory prepared by the development staging steps in `scripts/build-plugin.sh` through creation of `build-info.json`. Stopped before compression. No installation ZIP was generated. The development build IDs were

- Baseline `80ef96e75f857c288554f0ac58429aebf6cd2f86313d2a5f13d0ed67fb15b5af`
- Candidate `906ea8affc107fd8e264ea04a0cef04c18ca069ce81f76aaf944c6d188940737`

Used the commands above at severity 1, with no files excluded from Plugin Check. The counts include the untouched forwarding and recovery files. Inspect the result data even if WP-CLI returns status zero.

### Decisions and scope

1. **Queries and form handling.** Bind the account lookup column as an identifier. Prepare each mailbox search with its own literal SQL template. Bind the packet mail mode separately from the fixed CASE expression. Keep the ownership, sorting, subscription and unread predicates. Validate directory zones, checkbox values and bulk settings after unslashing. Account edits still require the editor nonce and administrator capability. The QWK zone selects the nonce action before any subscription write.
2. **WordPress compatibility and presentation.** Use literal ANSI wrapper tags, escape panel and permission attributes, and preserve double encoding of entity-like message text. Keep translator context, structured error options and CLI-only entry checks. The child mail entry point still requires a direct CLI invocation.
3. **Reviewed exceptions.** Scope PHPCS directives to an individual line or a single multiline SQL statement. The dynamic parts are fixed expressions, validated integers, prepared owner filters or allowlisted sort choices. The Echomail bulk update adds a pair of identifier and value placeholders per selected field in both clauses. Keep live database reads for credentials, cross-process state and mailbox ownership. Read-only navigation does not save settings. Preserve exact password bytes, native process pipes, private exclusive BinkP debug files, ZIP temporary streams and failure-only logging. The fixed PHP child runs with an argument array and receives secrets via stdin. Recheck the exceptions if those inputs change.
4. **Validation.** See the separate development evidence below. Plugin Check is independent of installed acceptance, live forwarding and WordPress.org approval.

| Check set | Baseline errors | Baseline warnings | Candidate errors | Candidate warnings |
| --- | ---: | ---: | ---: | ---: |
| Default static | 67 | 254 | 12 | 17 |
| Five runtime checks | 0 | 0 | 0 | 0 |
| Four focused package checks | 0 | 0 | 0 | 0 |

All 292 findings in the 32 reviewed files cleared through changes or documented exceptions. The 29 findings below remain open. Each matches the baseline. No forwarding or recovery code was changed.

| File | Errors | Warnings |
| --- | ---: | ---: |
| `worker/class-cm-fido-fbb-retire-receiver.php` | 5 | 5 |
| `includes/class-cm-fido-fbb-bulk-recovery-admin.php` | 7 | 2 |
| `worker/cm-fido-ax25-fbb-forwarder.php` | 0 | 8 |
| `worker/class-cm-fido-fbb-recovery-db.php` | 0 | 2 |

The errors concern exception escaping. The warnings concern database access, SQL fragments and placeholder counts. Preserve these findings for separately authorized forwarding review. This is not a zero-finding package.

### Development evidence

- PHP lint passed on 441 tracked files and the new regression. All 91 selected off-air scripts passed, including account lifecycle, safeguards, mail workspace in Chromium, ANSI, Echomail, nodelist ingestion, terminal mail transport, permissions and Signal Fleet.
- The account-only run of the migration regression passed 104 checks on disposable data. The local runner loaded the terminal classes instead of the AX/IP worker and omitted poll fixtures and comparisons. The repository's full migration regression remains intact.
- Compared 10 rendering outputs and 8 search filters against the baseline byte for byte. All matched. Run `php test_script/message_rendering_regression.php` with `CM_FIDO_TEST_WP_ROOT` pointing to a disposable site to repeat the 12 literal rendering and search checks.
- No station connections, RF, production changes or installed acceptance. Test and documentation commits after the candidate do not change the tested PHP payload. A later build may have a different build ID.

## Baseline and remediation

At 63702481e392, Plugin Check 2.2.0 reported 214 errors and 329 warnings across 66 package files. These included 115 direct query and 109 cache findings, 130 native file operations and 36 entry point guards. A single line can trigger multiple findings.

The 0.6.0 development package at `9c79a0b106d1` had 127 errors and 143 warnings across 33 files in the 31 default static checks on WordPress 6.8.12 and PHP 8.4.27. The five runtime checks and four focused package checks had zero findings. A separate compatibility test reproduced a backup-list failure when `array_is_list()` was unavailable, which includes PHP 8.0 with WordPress 6.2–6.4.

The remediation package at `82124c352102` returned zero findings across all three check sets. The verified release ZIP `anything-goes-bbs-0.6.0.zip` from tag commit `991a3fafece6` passed the static, runtime and focused package runs. The package also passed fresh installation, upgrade from `0.5.8` and a browser export and selective restore round trip on PHP 8.0.30 with WordPress 6.2. [Package and backup verification](Anything_Goes_BBS_Development_Handoff_058.md#060-plugin-check-remediation)

The post-tag `af2f6d6` AX/IP checkpoint and `5fa4587` Signal Fleet checkpoint have separate off-air regression records. The `5fa4587` development ZIP passed integrity verification. Its Plugin Check status remains pending if a new audit is requested. The zero-finding 0.6.0 result applies to the preserved tagged package. [Current development verification](Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification)

Worker entry points retain standalone CLI access. Web entry points require WordPress. Use literal SQL templates with bound identifiers and values, unslash and validate request fields at input, escape output for its destination and document translation placeholders. The offline mail regression checks recipient boundaries and immediate visibility of message flags in MariaDB.

## How to review exceptions

Name the affected PHPCS rule and give the local reason after `--`. Review the operation again if its inputs, caller, ownership or transport change. Limit exceptions to one line or bracket only the affected multiline query. A clean report includes these exceptions and does not imply directory approval.

* RF, AX/IP and FBB workers need nonblocking descriptor access, bounded reads and writes, EOF and explicit close. The parent owns the link and must service timers while children work. WordPress filesystem methods cannot stand in for sockets and process pipes.
* Spool, recovery and file transfer code relies on local exclusive creation, locking, permissions, flush and sync, and same-filesystem rename where used. Preserve atomic publication and recovery ordering. Stream large payloads in bounded chunks. Do not add credential prompts or remote filesystem transports to worker loops.
* Database transactions, advisory locks, reservations, duplicate checks, mailbox state and live queues require current connection or committed state. Cached results could permit a duplicate offer or a stale recovery decision. Keep prepared ownership predicates restricted to internal helpers. Do not interpolate request data.
* Read-only filters, page selection and notices use no action nonce. Retain permission and nonce checks on administrative mutations. Machine exchanges use protocol authentication. Preserve exact bytes for protocol payloads and credentials where text normalization would change their meaning.
* CLI diagnostics belong on the error stream or in the service journal. Displaying PHP errors on a child protocol stream can corrupt frames. Keep process invocation confined to controlled executables and arguments. Review diagnostics for sensitive content.
* Validate binary download authorization and headers before streaming. HTML escaping would alter binary data. Escape HTML separately when rendering administrative views.

Local regressions exercise behavior. They do not measure on-air latency or replace live monitoring.
