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

New manual journals are posted directly once complete and balanced. Older
unposted journals remain accessible. Posting is atomic and idempotent by
journal ID. Journal creation and FX/reversal actions use unique request identifiers.
Reusing a creation identifier for different data is an explicit conflict.
Posted lines/rates/base values are not editable. Corrections use linked
reversals and replacement entries. Reversals cannot precede their source date,
target locked periods, or reverse an already-reversed entry.

When correction review is enabled under Administration > Modules, an administrator
or accountant can request a correction for ordinary two-line base-currency money
entries and same-account fund transfers. A different administrator or accountant
must approve or reject it. Disabling requests does not remove existing requests.
Approval rechecks the entry and periods, then records an atomic reversal and
replacement with their original and corrected dates. The requester, reviewer,
reason and linked entries remain in the audit history. Receipt images remain
attached to their original expense and can also be viewed from its replacement.
Invoices, conversions, FX and complex journals cannot be
corrected through this workflow. The existing direct reversal action remains
available separately; this is not a mandatory two-person control over reversals.
The Edit control in transaction details opens this same review workflow when it
is enabled; it does not directly modify a posted entry.

All company accounting mutations serialize on the company database row.
Period locks and posting therefore cannot race. Periods must not overlap.
Only administrators can lock/unlock periods; both actions are audited.
Dates outside defined locked periods remain open.

The base currency is frozen once **any** journal or invoice exists, a deliberately
stricter safeguard than freezing only posted entries. Account category,
currency, and parent relationships are fixed after creation in this release;
names and active status can be edited. Accounts are not deleted.

Administrators can merge an income or expense category into an active posting
category of the same type from Administration > Income & expense categories.
The source is archived permanently. Posted journal lines retain their original
accounts, while financial reports and the general ledger group their activity
under the destination, including in locked periods. Existing draft journals and
unissued invoices are reassigned to the destination; reversals and corrections
use the destination for new entries. The merge and its source and destination
are recorded in the audit log. Categories with pending corrections must wait
until those requests are resolved. Cash-flow and equity classifications must
match before merging; subsequent classification changes apply to the combined
activity. System FX and rounding accounts cannot be merged.

## Money accounts

The Money screen tracks any number of separate real or virtual accounts for
the installed company, in its base currency. These are manual records, not bank
connections. Each account starts at zero; a starting balance may be recorded
against an equity account even after activity exists. It adds to the selected
fund on the entered date, so avoid double-counting existing transactions.
Only one unreversed starting balance is allowed per fund; reverse it before
replacing it. Money in posts
against an income category, money out against an expense category, and moving
money between accounts does not create income or expense. Each action creates
a balanced posted journal; period locks, permissions, idempotency, and normal
reversal rules apply. Balances include all posted entries, even future dates.
Invoice payments and matching are not tracked by this workflow.

Money in and money out entries can include a JPEG, PNG, or PDF receipt when
saved, or a receipt can be attached later from transaction details. Posting and
attachment are atomic. Authenticated users can view them; administrators and accountants can
add or remove them. Removal is audited and hides the receipt from its original
entry and any corrections, but retains its bytes in the database and backups.
Receipts are limited to 4 MB; images are limited to 12 megapixels.
Money amounts accept correctly grouped numbers in the organization's locale.

Each fund designates the purpose of money held in one specific account; it is
not a separate bank account. Money in, money out, and starting balances select
that account's fund. A transfer between accounts selects the source and
destination funds. Entries without an explicit designation use the account's
default fund; a reversal retains the original allocations. Negative fund
balances are visible and are not blocked.
Moving money between funds changes only its designation, not any bank account
or the double-entry ledger. Fund transfers are recorded as immutable, dated,
audited allocations; approved corrections record an opposite transfer. They respect
period locks and appear in fund balances as of the selected date, but not as
income or expense. This does not enforce donor restrictions.

Administrators can archive accounts and funds with an all-time zero balance and
restore them later. Administrators can rename accounts and funds, including
archived items and the default fund. Archived items remain in historical reports.
The default fund cannot be archived because it receives entries without a designation. An
account also requires all its funds to have zero balances before archiving.
Administrators can convert a fund into a new account or an account into a fund
in another account. Conversion posts audited transfers and archives the source;
its original history remains available.
In Manage Accounts & Funds, use Edit in a row to change its name and save,
or open Convert structure and choose a conversion in the modal. When converting a
fund to an account, the suggested account name can be edited. The displayed
balance is from page load; the transfer uses the balance at conversion time.
Archive actions explain
when a balance or a required default fund prevents archiving.

Administrators choose the organization's date and time formats in Company
settings. Reports use the chosen date order; native date inputs are displayed
according to the browser or device locale. Timestamps use the chosen time format and organization timezone.
Stored accounting dates and export data remain in ISO format.

Administrators manage income and expense categories in Administration; open
Edit on a category row and save the desired name or status.
The Accounts & Funds workspace links administrators to account and fund setup;
other users can view balances without managing them. Its Transfer dialog offers
account-to-account and same-account fund transfers. Recent activity includes
both types of transfer; money out is shown as a negative amount.
The activity ledger defaults to a single month and also supports calendar
years, fiscal years, all time, and custom date ranges. Fiscal years are labeled
by their start year and use the organization's configured fiscal start date.
Additional pages load while scrolling; older months remain available through
navigation in month mode. Account, fund, receipt-status, and text filters apply
to the selected period, its CSV export, and its money-in, money-out, and net summary. Receipt status
includes receipts inherited through approved corrections. Missing receipt
includes transactions without attachments, including transfers. The summary measures
cash movement: transfers within the selection cancel out, while transfers
into or out of a selected account or fund are included. Month selection and
pagination links remain available without JavaScript. In Full Accounting mode,
running balances for a selected account or fund include all prior movements,
even when search or receipt filters hide some transactions.
The bulk entry screen records up to 100 income and expense rows as one atomic,
retry-safe batch when all rows are complete. Add rows before completing the
batch. Incomplete rows are not saved; a failed batch leaves no
partially posted rows. Previously unsaved information remains available in a
private, read-only recovery view. Check the activity first because an earlier
save attempt may already have completed.

Excel import supports monthly `.xlsx` and `.xls` worksheets. Inspect the
workbook, select the target account and its fund, map the columns on each
selected tab, and choose income and expense categories. Select the same file
again to preview and post; it is not kept as a draft. Dates must be Excel dates
or text in the selected format, and amounts must be positive numeric values without
grouping separators. Exactly one withdrawal, deposit, or transfer is required
per transaction row. Enter direction and the other fund for each transfer.
Outstanding balances are informational and never posted. The import is atomic;
reimporting the exact file to the same account and fund with the same settings
does not duplicate it. Modified files can contain duplicates, so review them
against existing activity before importing. Possible matching transactions are
flagged and require confirmation, but similar entries can be legitimate and
not all duplicates can be detected. Balance-only rows are listed separately
in the preview and are not imported. When a running balance column is mapped,
every transaction is checked against the preceding balance; supply an opening
balance for a tab if it has no opening row. Mismatches and missing balances
block import, and transfer directions must agree with the balance check.
Consecutive, chronological tabs are also checked for matching closing and
opening balances. These checks occur during preview; final posting verifies the
successful preview instead of checking workbook balances again.
The preview puts balance issues, possible duplicates, confirmations, and
transfer details before the full transaction record.
These checks use workbook balances, not the existing OpenAccounts fund balance;
record any actual opening balance separately before importing.
Entries are posted in date order, preserving workbook order for the same date,
to comply with the ledger's chronological-posting rule.
Select the date order explicitly for non-ISO text and displayed numeric Excel
dates. The chosen order interprets the displayed date, even if Excel's stored
date differs. Unformatted Excel serials and ISO dates retain their stored
meaning. Two-digit years mean 2000–2099.

When upgrading an older database, activity using the same fund in multiple
accounts is split into account-specific funds. An older fund transfer whose
account cannot be determined prevents migration before schema changes. Resolve
the allocation and rehearse the upgrade against a verified backup before
retrying.

Fund balances and the account reconciliation include posted money-account
lines through the report end date, not receivables or other non-cash assets.
Monthly income and expense by fund uses posted income and expense lines in the
selected date range, including accrual entries; undesignated journals are in
General Fund. Consequently monthly income or expense need not equal a fund's
cash movement. A manual journal involving multiple account funds and income or
expense cannot be allocated uniquely, so its income and expense appear under
“Multiple accounts (not assigned)” rather than being attributed arbitrarily.

On Home, income, expenses and the category breakdown use posted accounting
income and expense lines, including non-cash entries. The period comparison
uses the immediately preceding range of the same number of days. Fund and
account balances are as of the selected end date. Category bars use positive
net category movements; recent activity is configurable to five through ten
entries. Fund-filtered category cards include only entries whose fund
allocation is unambiguous and disclose when other entries cannot be assigned.
Receipt reminders check posted cash expenses throughout the selected
period, excluding reversed entries and considering receipts inherited through
approved corrections. Spotlight inflows and outflows include posted cash
movements and fund transfers. Upcoming entries cover the next 30 days within
the selected period; preset periods include the remainder of the calendar month,
quarter, or year. Invoice reminders show due dates only: payment status is
not tracked, so a past due date does not establish that an invoice is unpaid.

## Invoices

The Sales module is enabled by default and can be disabled or re-enabled by an
administrator under Administration > Modules. Disabling it hides invoice
screens and prevents invoice changes and issuance; it does not delete invoices
or change posted ledger entries. Journals remain accessible and can still be
reversed under the normal accounting rules. Estimates and payment receipts are
planned Sales features, not yet implemented.

Unissued invoices contain a unique number, customer name, dates, a selected
base-currency receivable asset account, and one or more income lines. They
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

The Reports directory links to board and accounting views. Reports read only
posted lines and their stored base values, never current rates. Opening balances
come from all posted entries before the selected start date. The income
statement covers the selected interval. The trial balance shows separate debit
and credit balances; general-ledger running balances use debits as positive.

The fund summary includes active funds in active accounts; archived funds remain
in the historical reconciliation and account/fund registers. Each fund's cash
share uses total bank and cash balances, not the sum of displayed active funds;
the share is omitted when total cash is zero. Fund transfers are
shown in fund registers alongside posted cash movements. Fund-filtered income
and expenses include a journal only when it has one cash account and fund, no
other non-category accounts, and its cash movement equals income less expenses.
Other journals are excluded and counted as unattributed; all-funds income and
expense includes them. Transfers and other ambiguous movements appear as
adjustments in the fund summary, not as inferred income or expenses.

The balance sheet is as of the end date and includes all unclosed historical
earnings, including earlier fiscal years. Administrators may explicitly label
individual equity, income, and expense posting accounts unrestricted or designated,
including archived accounts. An income or expense account should be classified only
when all of its entries belong to that classification; mixed or uncertain accounts
must remain unclassified. Unclosed earnings are split only by these explicit
account classifications; other equity and earnings remain unclassified.
These labels do not establish legal restrictions or allocate equity to funds, and
are never inferred from fund cash. Classification changes are audited and affect
historical presentation without changing posted journals. The classification
breakdown reconciles to net assets (equity plus unclosed earnings), separately
from the accounting equation. There is no automatic year-end closing
in this release. A normal closing journal transfers income/expense balances to
equity when appropriate. The statement equation must be exactly zero.

Administrators can explicitly classify non-cash posting accounts as operating,
investing, or financing in the cash-flow report. No classifications are
assigned automatically. The report classifies a journal's net cash movement
only when its cash lines all have the same direction and all its non-cash
counteraccounts have the same explicit classification. Journals with both cash
debits and credits plus non-cash lines, and journals with missing or mixed
classifications, remain unclassified even when their net cash movement is zero.
Pure internal cash transfers are excluded. Inflows and outflows are
the positive and negative net cash movements per journal, rather than a guessed
gross allocation. Opening cash plus all classified and unclassified net
movements is reconciled to ending cash, including archived money accounts.
Changing a classification affects historical reports as well as future ones,
but does not alter posted journals. The balance sheet does not invent a
fund-equity split. CSV export includes the
period, filters, and applicable limitations; it uses canonical decimal strings,
not localized thousands separators. Text cells that could be interpreted as
spreadsheet formulas are escaped. Export PDF generates a server-side report for
the selected period and filters, both from the directory and from individual
report views. Print / Save PDF separately uses the browser's print dialog.
In Simple mode, report views and CSV exports omit account codes, and the balance
sheet presents totals rather than the individual account classification mapping.
There is no cash-basis conversion, consolidated reporting, or statutory filing.

## User access

Schema 16 adds empty user-to-fund assignments with an expense grant defaulting
to off. Existing `reader` users currently have organization-wide access. The
standalone policy defaults to restricted access unless a trusted setting
explicitly grants all funds. Its reserved `fund_lead` role is not enabled by the
application; fund leads additionally require the grant for the relevant fund
to create expenses. Do not enable this role directly: shared routes and reports
do not enforce fund scoping. Scoped Board / Leadership Viewer is also disabled;
existing readers retain organization-wide access. Administrators may stage
designated-fund assignments on the Users page, but these grant no access.
Saving an assignment clears its expense permissions. General/default funds
cannot be staged. These staged assignments require review before any future
activation: designated funds can contain payroll and other sensitive details,
and the ledger does not yet classify such information reliably.

Schema 17 enables `data_entry`. Administrators can create or assign this role.
Its separate dashboard shows only the user's own directly recorded income and
expense entries and missing receipts; manual journals and shared drafts are not
included. The Home period selector filters these entries and receipt reminders
by their entry dates. Schema 19 stores this role's preferences independently:
users can show, hide, reorder, and reset the three allowed cards in a modal,
with a normal form fallback without JavaScript. Its Record menu opens a
dedicated income or expense modal, with a normal form fallback without JavaScript.
The form shows active account, fund, and category names but no balances. Data Entry users
cannot access reports, exports, the shared dashboard, imports, or other users'
journals and receipts. They can attach and view their own receipts on their own
eligible entries, but cannot see receipts attached by others or remove them.
Missing receipt prompts mean that the user has not attached a receipt.
They cannot create transfers, opening balances, manual
journals, or use system FX categories. The posting check allows backdated
base-currency money entries for this role, avoiding disclosure of the latest
posting date; locked periods and other posting validations still apply.

Administrators can change existing users among the enabled roles; the last
administrator cannot be demoted. User creation and role changes are audited
and serialized with ledger and receipt mutations. Readers continue to see the
entire organization.
Before Fund Lead activation, all entry points must enforce the policy and derive complete
journal fund scopes from trusted database state. Missing, ambiguous, or partial
allocations must not be presented as complete, and a cross-fund journal requires
access to every fund. Sensitive General Fund details remain unavailable to fund
leads unless a trusted classification establishes that they are safe to show.

The fund assignment migration uses InnoDB, standard foreign keys and a CHECK
constraint. Schema 17 replaces the users role CHECK without changing existing
roles; interrupted DDL is detected and requires restoring the verified backup.
MySQL enforces CHECK constraints
from 8.0.16; older MySQL 8 releases parse but ignore them. MariaDB versions before
10.2.1 do not enforce CHECK constraints. Application validation remains
necessary. MySQL and MariaDB DDL can implicitly commit, so an interrupted
migration requires restoring the verified backup; installer validation detects
a missing or unexpectedly present assignment table, not every possible defect
in its definition. Earlier migration 008 also relies on the implicit `name`
index created for the unique fund name; database upgrades should be tested on
the target server version with a restored backup before release.
