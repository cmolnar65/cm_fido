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

## Forwarding and recovery comments-only review

Compared `d7b855d8d132` with `cb5097d8cdcb`. Only PHPCS comments changed in the four PHP files listed in the December 31 table below. The 12 errors and 17 warnings were addressed with documented exceptions at individual statements. Revisit these exceptions if the underlying code changes.

- Recovery exceptions keep plain text for CLI use. The admin page escapes output and the frame ID has a strict format.
- Recovery operations read current data on the connection holding the transaction or lock. The bulk query generates one placeholder per validated ID.
- Queue queries use fixed personal and bulletin expressions and separately bound identifiers. The interpolation exceptions end immediately after each statement.

PHP 8.4.27 parsed both revisions using `token_get_all` with `TOKEN_PARSE`. Ignoring comments, whitespace and token positions while preserving line-sensitive constants, all 35,157 executable tokens matched exactly. All 442 PHP files passed lint. The four staged files matched the tested source byte for byte.

### Plugin Check results

Disposable WordPress 6.8.12 with Plugin Check 2.2.0 and the BBS active. Used the staging procedure below without compression. Development build ID `e0c1ea1d5c79f171bd21d6ca1745e71f773e0e451529a9ab0dbcedbcaf6f6814`. Severity 1, no excluded files. Default static, four focused package and five runtime checks each returned **0 errors and 0 warnings**.

### Off-air regression results

All 153 scripts passed their assertions, including JNOS NET/ROM, B1/FA, B2/FC, queue ownership, receiver restart, claims, send intents, quarantine, reconciliation and recovery. The separate raw AX/IP loopback passed in an isolated network. No live station, RF or production tests were run.

- The B2 receive retry fixture refused existing data. All 48 checks passed on a fresh disposable WordPress site without clearing the old data.
- The warning-sensitive runner flagged `packet_bulletin_fanout.php`. Both revisions exited successfully with 35 passing assertions and the same four undefined subject warnings from synthetic rows. This remains a separate fixture follow-up.
- An additional transfer probe passed its core checks and skipped optional libarchive metadata paging because the lab lacked `/usr/bin/bsdtar`.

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

All 292 findings in the 32 reviewed files cleared through changes or documented exceptions. The 29 findings below remained at that revision. Each matches the baseline. No forwarding or recovery code was changed.

| File | Errors | Warnings |
| --- | ---: | ---: |
| `worker/class-cm-fido-fbb-retire-receiver.php` | 5 | 5 |
| `includes/class-cm-fido-fbb-bulk-recovery-admin.php` | 7 | 2 |
| `worker/cm-fido-ax25-fbb-forwarder.php` | 0 | 8 |
| `worker/class-cm-fido-fbb-recovery-db.php` | 0 | 2 |

The errors concern exception escaping. The warnings concern database access, SQL fragments and placeholder counts. See the [comments-only review](#forwarding-and-recovery-comments-only-review) for the subsequent results.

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
