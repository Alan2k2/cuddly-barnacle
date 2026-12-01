# Atlas ERP

Atlas ERP is a Laravel 13 and MySQL 8 application with a Flutter web workspace. It provides a shared document lifecycle and linked workflows across core business and industry modules.

## Workflows

| Module | Available workflows |
| --- | --- |
| Finance and sales | Sales invoices, partial customer payments with overpayment protection, general ledger, and posting reversals. |
| CRM and sales planning | Lead → opportunity → quotation → sales order. |
| Procurement and inventory | Single-item purchase orders, partial receipts, warehouse balances, stock issues, and reversals. |
| Manufacturing | Single-component bill of materials → work order → production runs with planned-quantity limits. |
| Point of sale | Register shifts and cash sales with ledger posting. |
| Projects and people | Projects, tasks, timesheets, employee records, training, and overlapping-leave checks. |
| Fixed assets, quality, and support | Asset maintenance, inspections and corrective actions, tickets and resolutions. |
| Healthcare | External patient references and appointment records. |
| Education | Students, courses, and enrollment with duplicate prevention. |
| Hospitality | Rooms and bookings with guest-capacity and date-overlap checks. Checkout may coincide with the next check-in. |
| Construction | Project sites, bill-of-quantities lines, and progress with planned-quantity limits. |
| Agriculture | Field plots, crop cycles with overlapping-date checks, and harvest records. |
| Logistics | Vehicles, dispatch with payload and schedule checks, and delivery confirmation. |
| Utilities | Meter records and dated readings. |

Drafts are editable. Submission assigns linked records an immutable lifecycle and requires the linked records to be submitted. Cancel active dependent records before cancelling a parent. The web form includes date and option fields, and a searchable picker for submitted linked records. Older drafts of upgraded document types can be edited to supply the new fields.

Current limits include a single workspace key, whole-unit inventory, two-decimal currency amounts, and a shared chart of accounts. CRM sales orders and invoices are separate. Manufacturing records track output without issuing components or valuing stock. POS supports individual cash sale postings without cart checkout or shift reconciliation. Payroll, tax, depreciation, inventory valuation, multi-company access controls, and specialized regulatory workflows remain outside the current implementation. Use synthetic data, especially for employee and patient references.

## Run locally

1. Copy `.env.example` to `.env`. Generate an application key with `printf 'base64:'; openssl rand -base64 32`. Generate distinct random values for the other three settings with `openssl rand -hex 32`.
2. Run `docker compose up --build` from the repository root. It starts MySQL, migrates the database, and serves the API on port 3001. `curl -fsS http://127.0.0.1:3001/up` checks the API process.
3. With Flutter 3.44.0, run `flutter pub get` in `frontend`, then run `flutter run -d chrome --web-port=5173 --dart-define=ERP_API_URL=http://localhost:3001`. Connect using the workspace key you configured.
4. Open **Sales**, create an invoice draft, submit it, and inspect **General ledger**. Cancel the invoice to see its reversals and create an amendment from the original.
5. Under **Procurement**, open **Purchase Order**, create and submit a purchase order with an item SKU, warehouse code, and quantity. Open **Purchase Receipt** and submit a receipt against the order number. Check **Stock balances**, then submit a **Stock Issue** to reduce the warehouse balance.

## Verify

- Backend with PHP 8.5, from `backend`: `composer install`, copy `.env.example` to `.env`, then `php artisan test`. The feature suite checks authentication, invalid inputs, status transitions, immutable submitted documents, balanced postings, partial receipts, stock guards, booking conflicts, duplicate enrollment, payment limits, and reversals. PHPUnit uses SQLite in memory.
- Frontend, from `frontend`: `flutter pub get --enforce-lockfile`, `flutter analyze`, and `flutter build web --release`.

## Deploy

- **Render** runs the Apache/Laravel container using the repository's Blueprint. The Blueprint declares a free web service. Supply an external MySQL 8 database and fill in `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in Render. Use the database provider's verified TLS settings. If the provider supplies a CA bundle, mount it as a Render secret file and set `MYSQL_ATTR_SSL_CA` to its path. Set `APP_KEY` and `ERP_WORKSPACE_KEY` using securely generated values. Set `ERP_WEB_ORIGIN` to the exact Vercel production origin, with no trailing slash. The service applies migrations on startup, so initial deployment should run a single replica. Verify the API health endpoint at `/up`.
- **Vercel** imports this repository with **Root Directory** set to `frontend`. Set `ERP_API_URL` to the HTTPS Render origin. Vercel runs the Flutter release build and serves `build/web`. Only the API origin is built into the client. Enter the workspace key in the app after loading it.
