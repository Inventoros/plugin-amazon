# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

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
