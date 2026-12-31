# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Malformed Retry-After headers now use the configured delay instead of being interpreted as relative dates or scientific notation.

- Kits on Inventoros 2.7 and newer, which sells a kit from its components. A mapped kit was pushed its own stock, which core never moves; it is now pushed how many kits its components' free stock (on hand less reservations, FBA units left out) can make in the chosen warehouses, less the units to hold back, and 0 when core cannot sell it. It is pushed again when a component's stock or reservations change and when its component list changes, and the 15-minute scheduled sync sends any mapped kit whose count changed for another reason. FBA reconciling no longer writes Amazon's quantity onto a kit; it is shown only. Orders for kits already took the components through core. Older cores push and reconcile a kit's own stock as before.
- The scheduled sync pushes a mapped kit changed to another product type its own stock once (it kept the kit count until its stock next moved), and the variants of a product that became a kit 0 once (they kept their own stock, though Inventoros never sells a kit by variant).

## [1.0.1] - 2026-10-07

### Fixed

- Order imports, Amazon cancellations and FBA reconciliation now work when the connection's user belongs to the organization through a membership rather than as their home organization (Multi-Company, 3PL operator staff in client organizations): such members are accepted as the user the connection acts as, and the records they create belong to the connection's organization. Users who are not members of the organization are still refused.

## [1.0.0] - 2026-10-05

### Added

- Amazon Selling Partner API connection per seller account and region, with Login with Amazon refresh-token credentials (stored encrypted), a background connection test against the seller's marketplace participations, and marketplaces chosen per connection.
- Access tokens refreshed and cached encrypted per connection; per-operation usage plans (rate and burst) enforced through the integration kit's new `OperationThrottle`, adopting `x-amzn-RateLimit-Limit` and waiting out 429 `QuotaExceeded`.
- Seller SKU mapping with review: exact SKU suggestions, conflicts and unmatched listings, manual linking; merchant-fulfilled and FBA listings as separate mapping kinds.
- Merchant-fulfilled quantity push with `patchListingsItem`, coalesced in the outbox, from chosen warehouses less a hold-back buffer; FBA-only listings are never patched.
- FBA inventory summaries shown per SKU; opt-in reconciliation into a dedicated warehouse through audited adjustments that never count as merchant stock, with imported orders kept from drawing on it.
- Merchant-fulfilled order import through core's `OrderService`, idempotent by `external_reference`: Pending waits, Canceled restocks once with an explicit actor, FBA orders are skipped, buyer details only through a Restricted Data Token.
- Shipment confirmation to Amazon, exactly once per Inventoros shipment, with carrier codes, tracking and the shipped order items; a scheduled sweep for missed updates.
- Accounts, Mappings, FBA inventory and Activity pages (sync history, errors, failed items with retry, shipment confirmations), translated into the 14 languages Inventoros ships.
- `amazon.order_imported` and `amazon.sync_failed` webhook events, the `amazon_sync_status` MCP tool and `GET /api/v1/plugins/amazon/status`.
- `amazon:sync` (every 15 minutes) and `amazon:prune` (daily).
- Integration kit 1.2.0 (from the Shopify plugin's kit as updated by WooCommerce).
