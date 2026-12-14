# Hosting, installation, and recovery

## Shared-host deployment

1. Check PHP 8.3-8.5, PDO MySQL, mbstring, intl, sessions, and
   MySQL 8.0.16+ or MariaDB 10.11+. Use a dedicated database with InnoDB.
2. Obtain a published GitHub release's source archive,
   `release-dependencies.zip`, and `SHA256SUMS`. Verify both archive checksums
   before extraction. A checksum distributed by the same release detects
   corruption but does not authenticate a compromised release.
3. Extract the source archive **outside** the public document root, then
   extract the dependency bundle so its `vendor` directory is at the
   application root. Record the exact release tag in the root `VERSION` file.
4. Prefer pointing the domain document root at the application's `public`
   directory. If cPanel fixes the document root to `public_html`, copy only
   `public/index.php`, `public/style.css`, and `public/.htaccess` there.
   Edit `$root` in the copied entry point to the absolute private application
   directory. Do not upload the whole application into `public_html`.
5. Copy the private `config/local.example.php` to `config/local.php`. Set the
   database DSN, credentials, and writable private storage path. Generate a setup
   token locally with `php -r "echo bin2hex(random_bytes(32));"`. Keep the token
   private and out of URLs, shell history, source control, and logs.
6. Set `production` to `true`, enable HTTPS, and configure `base_path` if
   installed under a URL prefix such as `/accounts`.
7. Visit `/install` and supply the token, company settings, and administrator
   credentials. Passwords must be 12-72 bytes. Use a password manager.
8. Verify sign-in, chart of accounts, a balanced opening journal, report
   reconciliation, and denial of subsequent installer access.

No SSH, Composer, Node.js, Redis, queue daemon, or cron is required on the host.
The host must permit private files outside the document root. A host that cannot
do so is intentionally unsupported; deny rules alone are not a safe substitute.

Apache rewrite configuration is provided. If the host rejects `Options`,
remove that directive only after confirming directory listing is disabled by
the host. If rewrites are unavailable, remove the rewrite directives and set
`rewrite` to `false`; routes then use `index.php?route=%2F...`. This also supports
subdirectory deployment. Configure other web servers to send missing paths to
the public front controller without exposing private files.

Production requires the server's HTTPS flag to be `on`. For TLS-terminating
proxies, configure a **trusted server-side** mapping; the application does not
trust arbitrary forwarded headers. Never set `production=false` as a workaround.
Runtime errors return a reference or a startup explanation; diagnostics stay
in private storage/server logs, not browser stack traces.

## CLI installation

The same installer can receive an object on standard input:

```text
php bin/install.php --stdin
```

Fields are `token`, `company`, `currency`, `email`, `password`, `locale`,
`timezone`, and `fiscal_start`. All are strings. Supply JSON through a protected
input stream; do not put credentials in command-line arguments or commit a
filled-in JSON file.

## Installer lifecycle and upgrades

Setup requires a dedicated database and acquires a database-specific advisory
lock. Schema creation is idempotent because MySQL DDL implicitly commits.
Company/user/account initialization and the completion marker commit together.
After a failed setup, correct the logged error and retry with the same operator
token; already-created empty tables are reused. Unrelated tables cause a refusal.
Do not remove the installed marker to reinstall a live database.

Administrators can view automatic GitHub release checks under Administration >
Updates. The checker uses public GitHub API access, caches successful results
for one hour, and can be refreshed manually. Failed checks are displayed
explicitly and retried after five minutes. It recognizes `YYYY-MM-DD` followed
by optional numeric suffixes such as `YYYY-MM-DD.2`; drafts and prereleases are
ignored. A `development` version is not comparable to a released version.
Release maintainers publish tags using the date format above. The release
workflow attaches production dependencies and checksums for both those
dependencies and GitHub's generated source archive. To support immutable
releases, create and push the tag, create a draft release for it, run the
**Release assets** workflow with that tag, verify both assets are present,
and only then publish the draft. Never guess an installed version from a
release date or the database schema.

For UI installation, use a dated installed `VERSION`, point the web server
directly at the application's `public` directory, and configure
`update_restore_dsn`, `update_restore_user`, and `update_restore_password` in
private configuration. This must be a **different, dedicated, empty database**
whose account can create and drop tables. The live account needs migration
privileges. PHP must have the zip extension, HTTPS streams enabled, adequate
disk space for the staged release and backups, and permission to replace
application files. Changed PHP version constraints require a manual deployment
after verifying host compatibility. Releases with new root-level deployment
paths or new public files also require a manual deployment until the updater
supports their layout. The updater preserves private configuration, private
storage, and the existing public `.htaccess`.

Before pressing Install, take an independent backup and stop external database
writers and other deployments. The updater downloads the selected release,
checks both checksums, and stages its files privately. It then obtains an
exclusive request lock, creates a private application/database backup,
verifies its contents by restoring it to the separate database, and rehearses
the candidate migrations there. Only then does it migrate the live database and
replace application files. A busy application refuses the update; retry when
requests have finished. The release and its migrations are trusted code:
release-provided checksums do not authenticate a compromised release. A
development checkout cannot be updated through the UI until manually deployed
from a known dated release.

Numbered PHP migrations under
`database/migrations` return a callable accepting a PDO connection. They run in
order up to `database/schema-version`. MySQL DDL may commit implicitly; a failed
migration requires restoring a verified backup, not retrying blindly.
Code with schema target 2 can still serve the original schema 1 ledger when
neither invoice table exists, but invoicing is unavailable until migration 2
has completed through the verified update procedure. A partially created
invoice schema or Sales setting is rejected. Do not apply migrations to a live database without
a verified backup and the update maintenance procedure.
Money accounts require schema version 3 and remain unavailable until the
verified update procedure applies migration 3.
If the repository's releases are private, configure `github_token` in the
private configuration with a narrowly scoped, read-only GitHub token granting
access to this repository's contents. Keep the token out of public files,
logs, and source control. The token is sent only to `api.github.com` over HTTPS;
the checker does not follow redirects. Public releases need no token.

### Recovering a failed or interrupted update

Do not delete `maintenance.json` or retry an update while the state is uncertain.
The application remains unavailable after live changes begin. In private
storage, inspect `maintenance.json` and the application log. A marker with
state `migrating` or `deploying` identifies the verified backup in its `backup`
field. If the marker is missing a valid backup path, use your independently
verified backup and contact your host if necessary. A failure during backup
verification may leave partial tables in the dedicated restore-test database;
do not reuse it until the operator has emptied or replaced it.

To restore the updater's verified backup, obtain an empty dedicated database
and run `php bin/restore.php --stdin` from a private copy of the release tools.
Supply a JSON object with string fields `archive`, `dsn`, `db_user`, and
`db_password` through a protected input stream. Do not put credentials in
command-line arguments, public files, or logs. For example, a protected file
containing those fields can be passed as `php bin/restore.php --stdin <
/private/path/recovery.json`; delete the credential file afterward. This
verifies every archived file and restores and checks the database contents.
The destination must be empty; on failure it may contain partial tables and
must be replaced or emptied before retrying.

Extract the verified archive's `files/` contents into a **new private**
application directory, update that copy's private database credentials to
the restored database, and point the document root at its `public` directory.
Keep the original private storage and maintenance marker in place while
checking the recovered database and files. Only after confirming the matching
release and database are restored should the operator remove the marker and
resume traffic. Hosts without CLI access must arrange recovery with their host
or use an independently verified host backup and restore procedure.

## Backup and restore

- Back up the database with a consistent InnoDB dump (`--single-transaction`)
  using the host's database tools. Include all application tables and the
  installation marker.
- Back up private `config/local.php` separately, encrypt it, and limit access.
  Keep the matching release source archive, dependency bundle, checksums, and
  dependency lockfile.
- Do not store database dumps, logs, or configuration under the document root.
- Restore into a new dedicated database, restore matching application source
  and private configuration, and update credentials/paths.
- Do **not** run installation on a restored database. Confirm installer denial,
  users, posted journals, FX quantities/carrying values, trial balance, and
  the balance-sheet equation before replacing the live deployment.
- Sessions are disposable: restore without old session files and sign in again.

Use a least-privilege runtime database account after installation where the host
allows it. Runtime needs SELECT/INSERT/UPDATE/DELETE; DELETE is needed only for
editing draft lines. The application never deletes posted entries or audit
events. Separate schema privileges for future operator upgrades. Host/database
administrators can alter database contents; application audit records do not
provide cryptographic tamper evidence.
