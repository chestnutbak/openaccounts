# Hosting, installation, and recovery

## Shared-host deployment

1. Check PHP 8.3-8.5, PDO MySQL, mbstring, intl, sessions, and
   MySQL 8.0.16+ or MariaDB 10.11+. Use a dedicated database with InnoDB.
2. Build the production ZIP locally using the README packaging command.
3. Upload/extract the application **outside** the public document root.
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

The initial release has one schema migration and **no supported upgrade path
yet**. Future releases must provide versioned, explicit operator-driven upgrade
steps, backup requirements, and compatibility checks. There is no public
browser upgrade endpoint.

## Backup and restore

- Back up the database with a consistent InnoDB dump (`--single-transaction`)
  using the host's database tools. Include all application tables and the
  installation marker.
- Back up private `config/local.php` separately, encrypt it, and limit access.
  Keep a copy of the release ZIP and its dependency lockfile.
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
