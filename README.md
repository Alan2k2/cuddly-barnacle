# Atlas ERP

Atlas ERP is a Laravel 13 and MySQL 8 application with a Flutter web workspace. It covers the shared document lifecycle, sales invoice posting, and a purchase-to-stock workflow.

## Implemented

- Metadata-defined forms, server-side field validation, numbered drafts, and paginated document and ledger lists.
- Draft editing, submission locks, cancellation, and linked amendments.
- Sales invoice debit to accounts receivable and credit to sales revenue, posted atomically. Cancelling an invoice appends equal and opposite entries while preserving the originals.
- Single-item purchase orders, partial receipts, warehouse balances, and stock issues. Posting and cancellation update balances and append movements in one transaction.
- A single workspace access key. The browser keeps it in memory for the current session.

The remaining catalog entries provide reference records only. The purchase-to-stock workflow tracks whole units. It has no item master, valuation, transfers, purchase invoices, or supplier payments. The reference records do not yet implement manufacturing, POS, payroll, depreciation, quality or SLA automation, or healthcare, education, hospitality, and construction workflows. The invoice uses integer cents with a two-decimal currency assumption and has no tax, inventory movement, payment, or currency conversion. This version has no individual users, role permissions, tenant isolation, or offline/mobile clients. Use synthetic data.

## Run locally

1. Copy `.env.example` to `.env`. Generate an application key with `printf 'base64:'; openssl rand -base64 32`. Generate distinct random values for the other three settings with `openssl rand -hex 32`.
2. Run `docker compose up --build` from the repository root. It starts MySQL, migrates the database, and serves the API on port 3001. `curl -fsS http://127.0.0.1:3001/up` checks the API process.
3. With Flutter 3.44.0, run `flutter pub get` in `frontend`, then run `flutter run -d chrome --web-port=5173 --dart-define=ERP_API_URL=http://localhost:3001`. Connect using the workspace key you configured.
4. Open **Sales**, create an invoice draft, submit it, and inspect **General ledger**. Cancel the invoice to see its reversals and create an amendment from the original.
5. Open **Procurement**, create and submit a purchase order with an item SKU, warehouse code, and quantity. Open **Purchase Receipts** and submit a receipt against the order number. Check **Stock balances**, then submit a **Stock Issue** to reduce the warehouse balance.

## Verify

- Backend with PHP 8.5, from `backend`: `composer install`, copy `.env.example` to `.env`, then `php artisan test`. The feature suite checks authentication, invalid inputs, status transitions, immutable submitted documents, balanced postings, partial receipts, stock guards, and reversals. PHPUnit uses SQLite in memory.
- Frontend, from `frontend`: `flutter pub get --enforce-lockfile`, `flutter analyze`, and `flutter build web --release`.

## Deploy

- **Render** runs the Apache/Laravel container using the repository's Blueprint. The Blueprint declares a free web service. Supply an external MySQL 8 database and fill in `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in Render. Use the database provider's verified TLS settings. If the provider supplies a CA bundle, mount it as a Render secret file and set `MYSQL_ATTR_SSL_CA` to its path. Set `APP_KEY` and `ERP_WORKSPACE_KEY` using securely generated values. Set `ERP_WEB_ORIGIN` to the exact Vercel production origin, with no trailing slash. The service applies migrations on startup, so initial deployment should run a single replica. Verify the API health endpoint at `/up`.
- **Vercel** imports this repository with **Root Directory** set to `frontend`. Set `ERP_API_URL` to the HTTPS Render origin. Vercel runs the Flutter release build and serves `build/web`. Only the API origin is built into the client. Enter the workspace key in the app after loading it.
