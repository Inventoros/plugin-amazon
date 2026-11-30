# Amazon for Inventoros

**Connect Amazon listing stock and orders with Inventoros.** An Inventoros Official plugin (free, AGPL-3.0-or-later).

Connect Inventoros with Amazon through the Amazon Selling Partner API. Synchronize inventory for your listings and import orders into your inventory workflow.

The integration includes awareness of Fulfillment by Amazon, or FBA, inventory. Keep that fulfillment context in view when working with your Amazon channel.

![A connected seller account with its sync health](docs/screenshots/overview.png)

## Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Set up an account](#set-up-an-account)
- [Configuration](#configuration)
- [Permissions](#permissions)
- [Compatibility](#compatibility)
- [Develop and test](#develop-and-test)
- [FAQ](#faq)
- [License](#license)

## Features

- **Selling Partner API** with a Login with Amazon refresh token from a private, self-authorized app (no AWS account or request signing), behind a client interface; tested against recorded responses, never a live account.
- **Seller SKU mapping with review**: exact SKU matches are suggested, everything else is listed for you to link; merchant-fulfilled and FBA seller SKUs can point at the same product.
- **Merchant-fulfilled stock to Amazon**: stock changes from any surface are coalesced in an outbox and sent with `patchListingsItem` at the current quantity, from the warehouses you choose, less a safety buffer. Listings Amazon fulfils are never touched.
- **FBA awareness**: FBA inventory (fulfillable, inbound, reserved, unfulfillable) shown per SKU, never mixed into your stock. Opt in to keep it in a dedicated warehouse through audited adjustments that never count as merchant stock.
- **Orders into Inventoros, exactly once**: merchant-fulfilled orders polled by last update, imported through core's `OrderService` (ledger rows, bins) with `external_reference`. Pending orders wait for payment, Canceled restocks once, FBA orders are skipped. Buyer details only through a Restricted Data Token when your app has the role.
- **Shipment confirmation**: shipments of imported orders marked shipped in Inventoros are confirmed to Amazon once, with carrier, tracking number and the order items in the box.
- **Rate limits per operation**: SP-API usage plans (rate and burst) enforced per account and operation, the reported rate adopted, 429 QuotaExceeded waited out without using up retries; 5xx backoff, circuit breaker, failed items you can retry.
- **Health and history**: last sync, waiting work, error rate, listings to review, shipments to confirm, FBA totals, every run with its per-record log.
- `amazon.order_imported` and `amazon.sync_failed` webhook events, a read-only `amazon_sync_status` MCP tool and `GET /api/v1/plugins/amazon/status`.
- Built on the reusable [integration kit](src/Kit/README.md) shared with the Shopify and WooCommerce plugins.

## Screenshots

| | |
|-|-|
| ![Mapping review of seller SKUs](docs/screenshots/mappings.png) | ![FBA inventory, shown for awareness](docs/screenshots/fba.png) |
| ![Imported Amazon orders](docs/screenshots/orders.png) | ![Shipment confirmations](docs/screenshots/shipments.png) |
| ![Sync history with a run's log](docs/screenshots/history.png) | ![Failed items with retry](docs/screenshots/failed.png) |
| ![Connecting an account](docs/screenshots/connect.png) | ![The account card on a phone](docs/screenshots/overview-mobile.png) |

## Install

From a release: download `amazon-X.Y.Z.zip` from the [releases](../../releases), upload it in **Plugins**, then activate it. Or install it from **Plugins > Marketplace** once it is listed.

From source:

```bash
cd ui && npm ci && npm run build && cd ..
cp -r . /path/to/inventoros/plugins/amazon     # the folder name is the slug
php artisan plugin:activate amazon             # from the Inventoros root
```

Activation creates the plugin's `plg_amazon_*` tables. Deactivation keeps them. Deleting the plugin drops them and removes its permissions from roles; orders it imported and stock changes it made are core records and stay. Nothing is registered at Amazon, so nothing needs removing there (revoke the app in Seller Central to cut its access).

The plugin needs the Inventoros **queue worker** and **scheduler** running (`amazon:sync` every 15 minutes, `amazon:prune` daily). On cPanel the scheduler drains the queue too.

## Set up an account

In short: register as a **private developer** in Seller Central (**Apps and Services > Develop Apps**), add an SP-API app with the Product Listing, Inventory and Order Tracking and (for FBA) Amazon Fulfillment roles, copy its LWA client id and secret, **authorize** it for your own account to get a refresh token, then paste them with your merchant token under **Amazon > Connect an Amazon seller account**. Confirm the SKU suggestions and run a full sync.

The step-by-step guide, including the SP-API details that should be checked against Amazon's current documentation: **[docs/setup.md](docs/setup.md)**. How listings, stock, FBA, orders, shipments, rate limits and retries behave: **[docs/sync.md](docs/sync.md)**.

## Configuration

Per account, on the account card's **Settings**:

| Setting | Default | Effect |
|---------|---------|--------|
| Region, seller id | (set on connect) | The SP-API endpoint and the account; a different one is a new connection |
| Marketplaces to sync | (chosen on connect) | The first is the primary marketplace for listings and FBA; quantities are set in all of them |
| Send Inventoros stock to Amazon | On | Merchant-fulfilled quantities pushed from Inventoros |
| Units to hold back | 0 | Amazon is offered this many units fewer |
| Warehouses that make up the Amazon quantity | All but the FBA warehouse | The merchant-fulfilled quantity is the stock of these warehouses |
| Warehouse for imported orders | The first stock warehouse | Where imported orders are placed |
| Import orders, statuses | On; Unshipped, Partially shipped, Shipped | Pending always waits |
| Import orders placed on or after | The day you connect | Older orders are skipped |
| Ask for buyer names and addresses | Off | Needs the Direct-to-Consumer Shipping role |
| Fulfillment by Amazon inventory | Show (does not change stock) | Off, Show, or Keep FBA stock in a dedicated warehouse |
| Confirm shipments to Amazon | On | Carrier and tracking sent once per shipment |

## Permissions

| Permission | Allows |
|------------|--------|
| `amazon.view` (View Amazon sync) | The Amazon pages, the `amazon_sync_status` MCP tool and the status API |
| `amazon.manage` (Manage Amazon sync) | Connecting accounts, settings, mappings, syncs, retrying and dismissing failed work |

Admins hold both. On Inventoros versions without plugin permissions they fall back to **View Settings** and **Edit Settings**. Every action is checked on the server and limited to the user's organization.

## Compatibility

- Inventoros 2.0.0 or newer with the plugin SDK of Inventoros#250, #251 and #254: plugin permissions, shared UI components and translations, the `stock_changed` domain hook, `register_webhook_event`, `register_mcp_tool`, the `plg.{slug}.*` route namespace and `OrderService::cancel(?User $actor)`. Permissions, webhook events and the MCP tool are feature-detected; `stock_changed` is required for stock pushes. The plugin never signs a user in: core services receive the connecting user as the actor.
- On cores with organization memberships (Inventoros#257) members from other organizations are included as the user a connection acts as; older cores use the home organization only.
- Routes: pages under `/p/amazon/`, writes under `/p/amazon/actions/`, API under `/api/v1/plugins/amazon/`, all named `plg.amazon.*`. No inbound webhook route.
- Selling Partner API as described in [docs/setup.md, Assumptions to verify](docs/setup.md#assumptions-to-verify).
- Tested against Inventoros `main` on SQLite, PostgreSQL and MySQL.
- Known limitations and SDK gaps:
  - Core has no hook for "shipment marked shipped" (only `shipment_created` and `shipment_delivered`): the plugin listens to the core `Shipment` model's update event and sweeps on schedule. A `shipment_shipped` domain hook would replace both.
  - Core draws an order's units from bins by warehouse priority, not from the order's warehouse; in the FBA reconcile mode the plugin moves any units drawn from the FBA warehouse back (see [sync.md](docs/sync.md#fba)).
  - Core has no stock reservations (SDK gap G4): an Amazon order takes stock when it is imported (Unshipped), not when it is placed (Pending). Keep a hold-back buffer if you sell the same stock elsewhere.
  - One Inventoros product or variant maps to one merchant-fulfilled seller SKU (and one FBA SKU) per account.
  - SP-API notifications (Amazon SQS) are not consumed; orders are polled every 15 minutes.
  - Amazon's merchant quantity is never pulled into Inventoros; Inventoros owns it. FBA reconciliation applies to products, not variants or kits.
  - Kits (Inventoros 2.7+) that share a component each show the full count it allows (see [sync.md](docs/sync.md#kits)). The Mappings page still shows a kit's own stock. In the FBA reconcile mode, units of a kit's components drawn from the FBA warehouse are not moved back.
  - Order edits after import (item changes, partial cancellations) are not re-applied; only full cancellation is.

## Develop and test

The tests run inside a real Inventoros against a fake seller account built from recorded SP-API responses (`tests/Fixtures/spapi`); the real HTTP client is exercised against the same recordings with `Http::fake()`. No test reaches Amazon.

```bash
git clone https://github.com/Inventoros/Inventoros.git && cd Inventoros
composer install && cp .env.example .env && php artisan key:generate
git clone git@github.com:Inventoros/plugin-amazon.git plugins/amazon
(cd plugins/amazon/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/amazon/phpunit.xml          # SQLite
vendor/bin/phpunit -c plugins/amazon/phpunit.pgsql.xml    # PostgreSQL (DB_* from the environment)
vendor/bin/phpunit -c plugins/amazon/phpunit.mysql.xml    # MySQL
```

README screenshots: `SCREENSHOTS=1 npx playwright test -c plugins/amazon/e2e/playwright.config.ts` against a served, seeded core (see the config file).

## FAQ

**Does this need an AWS account?** No. Since October 2023 the Selling Partner API needs only Login with Amazon credentials. You need a Professional seller account and a private developer profile.

**Will Inventoros ever change my FBA stock or send FBA quantities to Amazon?** No. FBA inventory is shown for awareness. Only if you choose the dedicated warehouse mode is it mirrored into that one warehouse, which never counts as merchant-fulfilled stock and receives no orders.

**Why are some orders not imported yet?** Pending orders wait until Amazon authorizes payment (Unshipped). Orders whose seller SKU is not mapped wait in **Activity > Failed items**; map the SKU and retry.

**Why does the sync seem slow?** Amazon allows about one `getOrders` call a minute (with a burst of 20). The plugin waits out every limit instead of failing; work is never lost.

**Why do orders show "Amazon customer"?** Buyer names and addresses need the restricted Direct-to-Consumer Shipping role. Request it in Develop Apps, then turn on **Ask for buyer names and addresses**.

**Can I connect two regions or two accounts?** Yes, one connection per seller account and region. Two organizations never see each other's data.

**What happens to my data if I remove the plugin?** Its own tables are dropped. Imported orders, stock adjustments, shipments and products stay in Inventoros.

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
