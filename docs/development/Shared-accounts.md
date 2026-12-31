# Shared BBS user records

## Deployment and migration

Start with a private staging copy. Keep SMTP intercepted, disable scheduling, disconnect external workers and use only local terminal clients for this check. Back up the database, plugin and WordPress keys and salts together. Keep the existing terminal login open while checking administrator access. A privileged user who previously relied on a WordPress password alone for Telnet needs a dedicated terminal password. This can be set over HTTPS in the mailbox under **Separate terminal password**. SSH key mappings remain valid.

Install the plugin and restart the terminal worker with matching code. Refresh the Web Terminal assets. Check for PHP sodium, transactional MySQL or MariaDB tables and permission to create tables and use named locks. Use a standalone WordPress site. Site-local provisioning is disabled on multisite because the user database spans sites.

1. Open **Sysop → User management → Account migration**. Select **Analyze accounts**. Select **Continue batch** until the packet and WordPress passes finish. The cursor and counts persist across page loads. Analysis records progress and history only.
2. Review each conflict. Compare login, email, callsign claims and both source records privately. Confirm ownership independently before using the existing link controls. Reprocess a resolved record or analyze again. Never link an automated station to resolve a name collision.
3. Select **Run migration** and continue through both passes. Up to 20 IDs are examined at a time. New identities beyond the starting maximum wait for a later pass. If interrupted, resume. Check the status and history after each failure. The unique owner indexes prevent duplicate reservations.
4. Use **User directory** for ordinary administration. Search by name, callsign or login, open one record and inspect its terminal details, packet profile and WordPress link. **Process this record** retries a single record. **Add user and import tools** retains the LinBPQ import functions.
5. Enable **Reserve Subscriber logins on approval** if new approved callers should receive a reserved login automatically. This is initially off. A pending application can use terminal recovery codes. No web login is granted by submitting an application.
6. For a migration rollback, select **Roll back unused records** and continue through the batches, or roll back a single unused card. Batch rollback is limited to entries created or reserved by that run. An unused reservation remains blocked and can be reprocessed. Other unused directory entries are removed. Source cards, archives and WordPress users remain intact. Review activated, verified or consolidated accounts individually. Automatic rollback cannot safely reverse subsequent user changes. Do not restore an old database over newer mail or revive retired passwords.

Do not run a production migration, change station configuration, or perform on-air or live-partner acceptance without separate authorization.

## Ownership and credential rules

The directory combines packet cards with their existing WordPress owners and includes otherwise unlinked WordPress users. The accounts table records the association, credential policy and activation state. Live mail, callsign claims, settings, subscriptions, flags and reader progress retain their original numeric owners. Original cards are archived once in authenticated encryption using the site's WordPress authentication salt. Preserve the salts used for both the archive and original BPQ credentials. History contains operator, time, record and operation. Recovery codes are stored as keyed digests.

| State | Meaning |
| --- | --- |
| indexed | Existing account, without a new web reservation |
| linked | Existing explicit WordPress association |
| restricted | Pending, rejected, excluded or disabled record |
| protected | Standalone privileged terminal record |
| station | Automated BBS record, excluded from provisioning |
| conflict | Verify ownership or correct a conflicting claim before retrying |
| reserved | Subscriber created with a random password, no email and web authentication blocked |
| active | Verified caller finished web activation |
| rolled_back | Reservation quarantined and unavailable for web login |

A verified active reservation maps back to its native packet owner in Web Terminal, caller preferences and the combined mailbox. The station routing table, approved packet profiles, source flags and packet owner columns are not rewritten by the migration. In particular, an unlinked BPQ BBS card must retain its empty WordPress owner field for the existing AX/IP inbound eligibility check. The BBS flag alone never authenticates an arbitrary network user.

For an existing linked pair, sharing requires both passwords. A new reservation requires the terminal credential and verification of an unused email address. Sharing uses WordPress authentication, retires independent terminal secrets and invalidates recovery codes. Choosing a separate web password leaves the terminal password alone. Sysops, administrators, BBS stations and accounts subject to a separate-password policy cannot consolidate. Ordinary callers can opt in regardless of their nonprivileged WordPress role. Revocation blocks managed web access. Original independent WordPress accounts remain under WordPress control.

## Installed acceptance checklist

- [ ] Compare analysis totals with existing WordPress, packet and BPQ records. Verify a matching username or email alone remains a conflict. Confirm pending, rejected, excluded, sysop and BBS records retain their original access.
- [ ] Interrupt a batch and resume. Reprocess a card twice. Check the history, encrypted archive, single directory entry, flags, original owner IDs, messages, subscriptions, read positions and display preferences.
- [ ] Roll back an unused reservation, confirm web login stays blocked, then reprocess it. Confirm no source records were deleted.
- [ ] Test an existing dual-password account. Each password works only on its own interface. Wrong proof must fail. A test Subscriber can elect to share, change the password from either interface and sign in with the new password. The old passwords must fail.
- [ ] Check that the administrator and sysop use separate terminal credentials, cannot share and retain their SSH keys. Verify pending and ordinary callers cannot obtain elevated access.
- [ ] Register a caller without a callsign or email. Save recovery codes and verify a pending menu. Approve with automatic reservation enabled. Test email verification, separate web activation and shared activation on different test callers.
- [ ] Test hidden input, cancellation, the privacy of the Web Terminal transcript, email delivery, sysop and emergency codes, expiry, replay denial and rate limits. Revoke a managed test user and confirm web and terminal access stop.
- [ ] Compare authorized station eligibility and passwordless polling before and after using the off-air fixtures. Keep disabled partners disabled. Live forwarding acceptance remains a separate authorization and checklist.

## Development evidence

The CLI account regression requires an empty disposable WordPress installation with one administrator and the plugin enabled. It creates users and persistent fixtures. Never point it at an installed BBS. Set CM_FIDO_TEST_WP_ROOT to the disposable WordPress root and CM_FIDO_ACCOUNT_TEST to disposable. Run php test_script/account_migration_regression.php. Mail delivery is intercepted. The poll comparison uses the existing inbound FBB handler in memory. The AX/IP, FBB and terminal regressions are separate from installed acceptance and WordPress Plugin Check.

### Fresh terminal caller regression

Use a separate, newly installed disposable single-site WordPress with one administrator, no packet cards and this plugin active. The test changes registration settings, creates synthetic users and stores messages. It intercepts WordPress mail and exercises the terminal session in memory. With the same environment variables described above, run

```bash
php test_script/terminal_account_lifecycle_regression.php
```

This covers approval, automatic Subscriber reservation, emergency recovery, shared activation, password changes through the terminal and WordPress profile handler, and mailbox isolation. Discard the test site after the run. Use a fresh site for each repeat.

### Account safeguards regression

Run `php test_script/account_safeguards_regression.php` on another fresh disposable site using the same environment variables. This test seeds local mail, subscriptions, read positions and display preferences. It checks them during migration, reprocessing, activation and recovery. It exercises the sysop review handler, recovery quotas, privilege checks, SSH identity mappings, password consolidation and each service control. The SSH tests supply the identity normally passed by sshd. They do not install keys or start a listener. Radio checks use local permission checks and a synthetic receive snapshot. WordPress email is intercepted.
