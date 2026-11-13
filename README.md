# OpenAccounts

A GPL-3.0-only, self-hosted accounting foundation for ordinary PHP web hosting.
This is an early usable ledger, **not** a feature-complete QuickBooks replacement
or certified accounting/tax software for any jurisdiction.

## Included

- Single company, local users, administrator/accountant/read-only roles.
- Editable chart of accounts and grouping accounts.
- Accrual double-entry drafts, atomic posting, opening balances, linked reversals,
  period locks, and an application audit trail.
- Multi-currency journals, immutable historical applied rates, monetary positions,
  and previewed FX settlement/revaluation journals.
- Trial balance, general ledger, income statement, balance sheet, and CSV export.
- English UI catalog, locale-aware decimal display/input, and RTL layout hooks.
- Guarded browser installation and optional CLI setup.

Invoicing, bills, payment matching, banking integrations, payroll, tax returns,
and jurisdiction rule packs are not included.

## Requirements and setup

PHP 8.3-8.5 with PDO MySQL, mbstring, intl, and session support.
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

## Validation and release packaging

```text
composer test -- --testsuite unit
composer analyse
composer format:check
```

Integration tests require `OA_TEST_DSN`, `OA_TEST_USER`, and `OA_TEST_PASSWORD`.
They deliberately reset named application tables in a **dedicated disposable
database whose name starts with `oa_test_`**. Never point them at live data.

```text
composer test
```

CI runs real MySQL and MariaDB integration fixtures. Locally, configure each
database family and run the same suite. Database tests skip with an explicit
reason if no test DSN is supplied; a skipped run is not database verification.

Set `COMPOSER_PHAR` to a local Composer PHAR, then run:

```text
composer package
```

The result is `dist/openaccounts.zip`, containing production dependencies and
source, but no private configuration, storage, or development dependencies.
Packaging requires PHP's zip extension and Composer **on the build machine
only**. The uploaded application requires neither Node.js nor Composer.

## License

GPL-3.0-only; see [LICENSE](LICENSE). Dependencies retain their own licenses.
Use original code and assets; QuickBooks is a product reference, not a source of
code, branding, or copied interface assets.
