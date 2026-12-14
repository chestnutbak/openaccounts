# Accounting contract

## Core ledger

Accrual double-entry accounting, one company/base currency per installation.
Amounts are decimal strings using Brick exact arithmetic and DECIMAL database
columns. Monetary values support up to 16 integer digits and 8 fractional
digits; exchange rates support up to 16 integer and 12 fractional digits.
Per-currency amounts must fit that currency's minor units.

Each normal line has a positive transaction amount and a debit/credit side.
The journal must have at least two lines and positive total base debits.
Base debits must equal base credits exactly. Conversion rounds half away from
zero at the base currency's minor-unit precision. An imbalance is an explicit
error, not an automatically inserted amount: preview the amounts and add a
separate base-currency rounding or FX line to a chosen account if appropriate.

Drafts can be changed. Posting is atomic and idempotent by journal ID.
Draft creation and FX/reversal actions also use unique request identifiers.
Reusing a creation identifier for different data is an explicit conflict.
Posted lines/rates/base values are not editable. Corrections use linked
reversals and replacement entries. Reversals cannot precede their source date,
target locked periods, or reverse an already-reversed entry.

All company accounting mutations serialize on the company database row.
Period locks and posting therefore cannot race. Periods must not overlap.
Only administrators can lock/unlock periods; both actions are audited.
Dates outside defined locked periods remain open.

The base currency is frozen once **any** journal or invoice exists, a deliberately
stricter safeguard than freezing only posted entries. Account category,
currency, and parent relationships are fixed after creation in this release;
names and active status can be edited. Accounts are not deleted.

## Money accounts

The Money screen tracks any number of separate real or virtual accounts for
the installed company, in its base currency. These are manual records, not bank
connections. Each account starts at zero; a starting balance can be recorded
once before other posted activity, against an equity account. Money in posts
against an income category, money out against an expense category, and moving
money between accounts does not create income or expense. Each action creates
a balanced posted journal; period locks, permissions, idempotency, and normal
reversal rules apply. Balances include all posted entries, even future dates.
Invoice payments and matching are not tracked by this workflow.

## Invoices

The Sales module is enabled by default and can be disabled or re-enabled by an
administrator under Administration > Modules. Disabling it hides invoice
screens and prevents invoice changes and issuance; it does not delete invoices
or change posted ledger entries. Journals remain accessible and can still be
reversed under the normal accounting rules. Estimates and payment receipts are
planned Sales features, not yet implemented.

Invoice drafts contain a unique number, customer name, dates, a selected
base-currency receivable asset account, and one or more income lines. Drafts
do not affect the ledger. Issuing atomically posts a debit to the receivable
and credits to the selected income accounts, subject to period locks and the
same permissions and audit trail as other postings. Issued invoices cannot be
edited. Reversing the linked journal marks the invoice as reversed.

The initial workflow supports only the company base currency and records
amounts directly; it does not calculate tax, track payments or balances due,
deliver invoices, or provide credit notes. An issued status does not mean an
invoice is paid. Use an appropriately configured receivables account rather
than a cash account.

## FX and monetary positions

Rate direction is **base-currency units per one transaction-currency unit**.
For a USD company, EUR 100 at 1.20 is USD 120. Base-currency lines use rate one.
Reference rate quotes are manually maintained; a journal explicitly chooses its
applied rate. Quotes are not fetched automatically or substituted silently.

Currency-specific asset/liability accounts track signed foreign quantities and
signed base carrying values. Debits increase signed positions, credits decrease
them. Foreign monetary postings must be chronological. Ordinary manual lines
use their selected rate; **use FX settlement for disposing a position at its
carrying value**, not a normal credit converted at a new spot rate.

Settlement:

- Preview a foreign monetary position and a base-currency asset counter-account.
- Allocate existing carrying value proportionally to quantity settled, rounding
  once to base minor units; a final settlement consumes the entire remainder.
- Post disposal at allocated carrying value, counter-account cash at the
  settlement rate, and the difference to chosen realized gain/loss accounts.
- Liability settlement uses the corresponding opposite signs.

Revaluation:

- Preview the difference between quantity times the new rate and current
  carrying value.
- Post an explicit base-only adjustment on the monetary account with **zero
  foreign quantity change**, balanced against chosen unrealized gain/loss
  accounts. Ordinary zero-amount lines are not accepted.
- Repeating the same revaluation produces an explicit no-adjustment error.
- Later settlements consume the revalued carrying value, so previously
  recognized gains/losses are not counted again.
- Choose realized or unrealized gain/loss accounts deliberately; the UI defaults
  to starter realized accounts, and revaluation operators must select the
  unrealized accounts.

Both workflows require confirmation of the previewed position fingerprint.
Concurrent position changes reject stale confirmation. Audits record source
quantity, carrying value, and applied rate. This initial proportional allocation
policy is **not** a universally compliant statutory policy.

To reverse monetary activity, unwind later unreversed monetary entries first.
This conservative restriction protects settlement/revaluation allocations;
chronological replacements are needed instead of retrospective restatement.
No tax treatment, automatic document matching, or invoice settlement is implied.

## Reports

Reports read only posted lines and their stored base values, never current rates.
Trial balance/general ledger show signed balances (debits positive). Opening
balances come from all posted entries before the selected start date. The income
statement covers the selected interval.

The balance sheet is as of the end date and includes all unclosed historical
earnings, including earlier fiscal years. There is no automatic year-end closing
in this release. A normal closing journal transfers income/expense balances to
equity when appropriate. The statement equation must be exactly zero.

CSV export uses canonical decimal strings, not localized thousands separators.
Text cells that could be interpreted as spreadsheet formulas are escaped.
There is no cash-basis conversion, consolidated reporting, or statutory filing.
