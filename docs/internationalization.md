# Internationalization and jurisdiction packs

The core is country-neutral, **not legally compliant in every jurisdiction**.
There is no initial jurisdiction pack, tax engine, tax return, statutory chart,
or certification.

- Database/application encoding is UTF-8.
- English is the initial UI catalog (`translations/en.php`). Template labels use
  translation keys. Add reviewed locale catalogs and catalog selection as
  language support is introduced; changing company locale currently changes
  numeric presentation, not the English text.
- Number presentation uses locale separators/grouping without converting exact
  money to floating point. Input accepts ASCII decimal digits and the locale
  decimal separator, without grouping separators. Alternate numeral scripts
  and language-specific error catalogs are future translation work.
- Currency metadata comes from Brick's ISO provider. Currency is explicit, not
  inferred from language/country. Currencies with undefined monetary precision
  are rejected. Keep metadata updated through reviewed dependency releases.
- Company timezone controls the UI's accounting-date defaults. Database audit
  timestamps use UTC; posting dates are calendar dates, not timestamp offsets.
- Fiscal-year start is configurable; calendars currently use Gregorian dates.
- Arabic, Persian, Hebrew, and Urdu locales enable RTL document direction.

Future jurisdiction modules should supply concrete, independently tested
services for charts, tax calculations, document requirements, reporting,
retention, and required rounding policies. Business documents must generate
entries through the existing posting service; they must not maintain separate
mutable balance totals.

Do not infer accounting requirements from locale or automatically load uploaded
PHP rule-pack code. Introduce each pack only with authoritative local
specifications, expected-value fixtures, contributor review, and a maintenance
process for regulatory updates. Non-Gregorian fiscal calendars, alternate FX
allocation methods, e-invoicing, local tax rounding, withholding, and filing
formats require explicit future work.
