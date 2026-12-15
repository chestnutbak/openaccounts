# OpenAccounts

A GPL-3.0-only, self-hosted accounting foundation for ordinary PHP web hosting.
This is an early usable ledger, **not** a feature-complete QuickBooks replacement
or certified accounting/tax software for any jurisdiction.

## Included

- Single company, local users, administrator, accountant, organization-wide read-only, and restricted data-entry roles.
- Editable chart of accounts and grouping accounts.
- Accrual double-entry, atomic posting, opening balances, linked reversals,
  period locks, and an application audit trail.
- Base-currency invoices and issuance to chosen receivable and income accounts.
- Manual money accounts for real or virtual balances, money in and out,
  starting balances, and transfers. No bank connection is made.
  Administrators add money accounts and funds in Administration.
  Money forms record complete entries automatically; failed saves are retried
  automatically. If a save still cannot be
  confirmed, retry the same entry before making changes.
- Organization settings, experience mode, and module settings are applied
  automatically on field exit or Enter. Existing account and category edits
  are opened from their rows and saved explicitly.
  Complete new invoices, users, categories, accounts, rates, and periods save
  on field exit or Enter. Bulk rows are recorded together when complete;
  journals require Post Entry. Incomplete forms are not saved; check
  them before leaving. Older unsaved information is preserved in a private,
  read-only recovery view, but is never posted automatically.
- Each fund belongs to one money account and designates its purpose. Transfers
  can move money between accounts or redesignate it between funds. Fund balances
  track money-account activity, not receivables or other non-cash assets.
- Administrators manage categories and can archive empty accounts and funds or
  convert between them. Bulk entry records up to 100 transactions atomically.
- An administrator-controlled Sales module; disabling it preserves documents
  and posted ledger entries.
- Multi-currency journals, immutable historical applied rates, monetary positions,
  and previewed FX settlement/revaluation journals.
- Trial balance, general ledger, income statement, balance sheet, and CSV export.
- Home-page account and fund balances, recent activity, and period snapshots.
- English UI catalog, locale-aware decimal display/input, and RTL layout hooks.
- Guarded browser installation and optional CLI setup.
- Administration hub for company settings, users, accounting periods, and audit
  history. Audit history remains available to non-admin users.
- Administration offers Simple and Full Accounting experiences and an optional
  foreign-currency display. These settings do not alter accounting records.
- Administrator-facing GitHub release checks and guarded UI updates with
  backup verification and versioned migrations.

Invoice payments and delivery, bills, payment matching, banking integrations,
payroll, tax returns, and jurisdiction rule packs are not included.

## Requirements and setup

PHP 8.3-8.5 with PDO MySQL, mbstring, intl, GD, zip, XML, and session support.
UI updates also require HTTPS stream access.
MySQL 8.0.16+ or MariaDB 10.11+, with InnoDB, foreign keys, and strict decimal
handling. A dedicated database and writable private storage are required.

See [hosting and installation](docs/hosting.md),
[accounting rules](docs/accounting.md), and
[internationalization boundaries](docs/internationalization.md).

For local development:

```text
composer install
```

Copy `config/local.example.php` to `config/local.php`, configure a dedicated
database and a random setup token, and set `production` to `false` for loopback-only
development. Never use that setting on a public host.

```text
php -S 127.0.0.1:8080 -t public public/router.php
```

Visit `/install`. Application code and storage must remain outside the document
root even in development.

## Validation and releases

```text
composer test -- --testsuite unit
composer analyse
composer format:check
```

Integration tests require `OA_TEST_DSN`, `OA_TEST_USER`, and `OA_TEST_PASSWORD`.
Backup tests also require `OA_TEST_RESTORE_DSN`, pointing to a separate, empty
database accessible with the same test credentials. Both must be **dedicated
disposable databases whose names start with `oa_test_`**. The tests reset
application tables and restore backup data there. Never point them at live data.

```text
composer test
```

CI runs real MySQL and MariaDB integration fixtures. Locally, configure each
database family and run the same suite. Database tests skip with an explicit
reason if no test DSN is supplied; a skipped run is not database verification.

Date-tagged GitHub releases publish the generated source archive, a
`release-dependencies.zip` containing production Composer dependencies, and
`SHA256SUMS`. See [hosting and installation](docs/hosting.md) for the release
contract and the current update limitations.

## License

GPL-3.0-only; see [LICENSE](LICENSE). Dependencies retain their own licenses.
The interface uses [Bootstrap Icons](https://icons.getbootstrap.com/), distributed
under the MIT license; its license is included with the Composer dependency.
Use original code and assets; QuickBooks is a product reference, not a source of
code, branding, or copied interface assets.
