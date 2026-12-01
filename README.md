# Atlas ERP

Atlas ERP is a Laravel 13 and MySQL 8 application with a Flutter web workspace. It provides a shared document lifecycle and linked workflows across core business and industry modules.

## Workflows

See the [ERP module checklist](docs/erp-module-coverage.md) for the requested core and industry workflows and current coverage.

| Module | Available workflows |
| --- | --- |
| Finance and sales | Sales invoices with optional sales tax, partial customer and supplier payments with overpayment protection, journal vouchers, general ledger, trial balance, profit and loss, balance sheet, cash activity, receivables and payables aging, and posting reversals. |
| CRM and sales planning | Lead → opportunity → quotation → sales order. |
| Procurement and inventory | Purchase requisitions, RFQs, supplier quotes and awards, single-item purchase orders, partial receipts, supplier bills, warehouse balances, reorder alerts, stock movement history, transfers, stock issues, and reversals. |
| Manufacturing | Single-component bill of materials → work order → production runs with planned-quantity limits and optional component consumption and finished-goods receipts. |
| Point of sale | Register shifts, cash sales, closing counts, and ledger posting for cash variances. |
| Projects and people | Projects, tasks, timesheets, milestone billing, employee onboarding, attendance, performance reviews, training, and overlapping-leave checks. |
| Payroll | Gross pay and manual withholding entries, non-overlapping pay periods, and take-home payments. |
| Fixed assets, quality, and support | Cash asset capitalization, periodic depreciation capped at cost less salvage, maintenance, inspections, corrective actions, tickets, and resolutions. |
| Healthcare | External patient references and appointment records. |
| Education | Students, courses, and enrollment with duplicate prevention. |
| Hospitality | Rooms and bookings with guest-capacity and date-overlap checks. Checkout may coincide with the next check-in. |
| Construction | Bid estimates, project sites, bill-of-quantities lines, and progress with planned-quantity limits. |
| Printing and packaging | Print quote estimates, versioned proof decisions, press runs gated on proof approval, and scrap counts. |
| Interior design | Design selections and markup, client decision records, and approval-gated FF&E sourcing. |
| Agriculture | Field plots, crop cycles with overlapping-date checks, and harvest records. |
| Logistics | Vehicles, dispatch with payload and schedule checks, and delivery confirmation. |
| Utilities | Meter records and dated readings. |

Drafts are editable. Submission assigns linked records an immutable lifecycle and requires the linked records to be submitted. Cancel active dependent records before cancelling a parent. The web form includes date and option fields, and a searchable picker for submitted linked records. Older drafts of upgraded document types can be edited to supply the new fields.

Current limits include a single workspace key, whole-unit inventory, two-decimal currency amounts, and a shared chart of accounts. CRM sales orders and invoices are separate. Purchasing expenses supplier bills and tracks stock quantities independently of inventory valuation. Manufacturing supports a single component per bill of materials. POS supports individual cash sales and drawer reconciliation. Payroll uses entered gross pay and withholding amounts, and depreciation uses manually entered period charges. Sales tax is a manually entered single rate. Statutory payroll and tax rules, automated depreciation schedules, inventory valuation, multi-company access controls, and specialized regulatory workflows remain open. Use synthetic data, especially for employee and patient references.

## Installation wizard

From the repository root, run this with Python 3 and Docker Compose v2 installed:

```bash
python3 scripts/install.py
```

Choose an industry preset, workspace name, and local API port. Presets move the relevant modules to the top of the workspace and leave every module accessible. The installer generates credentials in a private local `.env` file, starts MySQL and Laravel, runs migrations, and checks authenticated API and database access. Rerunning with the same file preserves its settings and credentials.

To start the browser workspace as part of setup, install Flutter 3.44.0 and run `python3 scripts/install.py --web`. Open the address printed by the installer and sign in using `ERP_WORKSPACE_KEY` from your local `.env`. For unattended setup, run `python3 scripts/install.py --yes --profile manufacturing --workspace "Factory ERP"`. The installer also accepts `--port` and `--env-file` for local installations.

- Under **Sales**, submit an invoice and check **General ledger** or **Trial balance**. Cancelling the invoice adds reversing entries.
- Under **Procurement**, submit a purchase order and a receipt against its order number. Check **Stock balances**, then use **Stock Issue** to reduce the quantity on hand.

## Architecture

The API controller translates requests into lifecycle operations. The catalog owns document and profile metadata. Input validation normalizes fields before the lifecycle service writes anything. The lifecycle handles transitions and transaction boundaries. Document links, warehouse stock, and financial ledger postings implement the same posting interface. Laravel's service provider registers them, so an additional posting handler can plug in without adding module-specific branches to the controller or lifecycle service.

The trial balance shows lifetime net debit or credit by account, including reversals. Journal vouchers post an equal debit and credit to two distinct accounts from the built-in chart. The **Financial reports** menu adds date-filtered profit and loss, balance sheet, cash activity, and invoice aging. Reports use ledger posting dates and include reversals at their actual posting dates. Aging uses the invoice due date when entered, then falls back to the supplier invoice date or original posting date. It tracks invoice-linked settlements. Manual journal adjustments to control accounts appear in the general ledger and financial statements.

## Verify

- Backend with PHP 8.5, from `backend`: `composer install`, copy `.env.example` to `.env`, then `php artisan test`. The feature suite checks authentication, invalid inputs, status transitions, immutable submitted documents, balanced postings, partial receipts, stock guards, booking conflicts, duplicate enrollment, payment limits, profile setup, financial reports, payroll, asset depreciation, stock transfers, manufacturing, POS cash counts, and reversals. PHPUnit uses SQLite in memory.
- Frontend, from `frontend`: `flutter pub get --enforce-lockfile`, `flutter analyze`, and `flutter build web --release`.

## Deploy

- **Render** runs the Apache/Laravel container using the repository's Blueprint. The Blueprint declares a free web service. Supply an external MySQL 8 database and fill in `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in Render. Use the database provider's verified TLS settings. If the provider supplies a CA bundle, mount it as a Render secret file and set `MYSQL_ATTR_SSL_CA` to its path. Set `APP_KEY` and `ERP_WORKSPACE_KEY` using securely generated values. Optionally set `ERP_WORKSPACE_NAME` and `ERP_INDUSTRY_PROFILE`. Set `ERP_WEB_ORIGIN` to the exact Vercel production origin, with no trailing slash. The service applies migrations on startup, so initial deployment should run a single replica. Verify the API health endpoint at `/up`.
- **Vercel** imports this repository with **Root Directory** set to `frontend`. Set `ERP_API_URL` to the HTTPS Render origin. Vercel runs the Flutter release build and serves `build/web`. Only the API origin is built into the client. Enter the workspace key in the app after loading it.
