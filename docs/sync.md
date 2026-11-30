# How the Amazon sync behaves

Everything that talks to Amazon runs in queued jobs. No Inventoros request ever waits on Amazon; a slow or unavailable Amazon shows up as waiting work, retries and failed items, never as a slow page.

## Contents

- [Listings and mappings](#listings-and-mappings)
- [Merchant-fulfilled stock](#merchant-fulfilled-stock)
- [FBA](#fba)
- [Orders](#orders)
- [Shipment confirmations](#shipment-confirmations)
- [Schedule](#schedule)
- [Rate limits, retries and failures](#rate-limits-retries-and-failures)
- [Notifications (future)](#notifications-future)
- [Data the plugin keeps](#data-the-plugin-keeps)

## Listings and mappings

`searchListingsItems` reads every listing of the seller in the primary marketplace (on connect, on **Resync listings**, and every 6 hours). Each seller SKU becomes a mapping row with its ASIN, product type, fulfillment channels and current merchant quantity.

There are two kinds, because Amazon requires one SKU per fulfillment channel and both must point at the same Inventoros product:

| Kind | Holds | Used for |
|------|-------|----------|
| Merchant-fulfilled (`listing`) | listings with a `DEFAULT` fulfillment channel | quantity pushes and order imports |
| Fulfilled by Amazon (`fba_listing`) | listings fulfilled only by Amazon | FBA display and (opt-in) reconciliation; never pushed to, never imported |

A seller SKU equal to exactly one Inventoros variant SKU, or product SKU of a product not sold by variant, is **suggested**. Nothing syncs until a person confirms it. Several matches, no match, or a record another seller SKU of the same kind already holds are left for review (**conflict**, **unmatched**); nothing is guessed. Seller SKUs that differ from warehouse SKUs are linked by hand.

## Merchant-fulfilled stock

When **Send Inventoros stock to Amazon** is on, Inventoros owns the merchant-fulfilled quantity.

- Every on-hand change of a mapped product or variant (core's `stock_changed` hook, from any surface: adjustments, orders, receipts, transfers, audits, imports) puts one row in the outbox. Ten changes before the push runs are still one row.
- The push reads the **current** quantity and sends it with `patchListingsItem` (`/attributes/fulfillment_availability`, channel `DEFAULT`), one call per seller SKU, in every connected marketplace. Absolute quantities make a repeated push harmless.
- Quantity = the stock of the chosen warehouses (all but the FBA warehouse when none are chosen), less **Units to hold back**, never below 0. Variants send their own stock (core keeps variant stock without warehouses).
- Listings without a merchant-fulfilled offer are **never** patched: setting a `DEFAULT` quantity there would create a second, merchant-fulfilled offer.
- Amazon answers `ACCEPTED` (applied a little later) or `INVALID` with issues. An invalid listing is logged and waits in the failed list on its own; the rest of the push goes through.

### Kits

Inventoros 2.7 and newer sells a kit by taking its components and never moves the kit's own stock. On those cores:

- **Quantity**: how many whole kits the components can make, counting each component's on-hand stock less reservations, then less **Units to hold back**. A component counts only what is free in the chosen warehouses, and never what is in the FBA warehouse. A kit core cannot sell (no components, a fractional quantity, a component that is tracked, deleted, sold by variant or itself a kit or assembly) and a variant of a kit are sent as 0.
- **When**: a change of a component's stock or reservations queues every mapped kit that uses it, and so does a change of a kit's component list. `amazon:sync` also queues a mapped kit, or a variant of one, whose count differs from the last one sent, for changes no hook reports (a component was deleted, or a product became a kit, for example), and a product or variant last sent as a kit that no longer is one. An unchanged kit is not sent again: that would use up the `patchListingsItem` rate and undo a sale Amazon has counted and Inventoros has not imported yet.
- **Orders**: an order for a kit takes its components through core's `OrderService`; one that cannot be filled waits in the failed list with the short component named.
- Kits that share a component each show the full count that component allows, so Amazon can sell more of them together than it covers until the next push.

Older cores sell a kit from its own stock, and the plugin treats it like any other product.

Amazon's own sales of merchant-fulfilled units reach Inventoros as imported orders, which take the stock, which is then pushed back. There is no pull of Amazon's merchant quantity into Inventoros.

## FBA

FBA units sit in Amazon's fulfillment centres. They are not in any Inventoros warehouse, so by default they never touch Inventoros stock.

| Mode | What happens |
|------|--------------|
| **Show** (default) | `getInventorySummaries` is read every hour (and on **Resync FBA inventory**). The **FBA inventory** page shows fulfillable, inbound, reserved and unfulfillable units per seller SKU, next to the Inventoros product it is linked to. Inventoros stock never changes. |
| **Off** | FBA inventory is not read. |
| **Keep FBA stock in a dedicated warehouse** (opt-in) | You choose an empty warehouse kept only for this (for example *Amazon FBA*, with the lowest priority). After every FBA read, each product linked to an FBA seller SKU is kept at Amazon's **fulfillable** quantity in that warehouse, as one audited stock adjustment (type *correction*, reason *Amazon FBA reconcile*) into a bin of that warehouse, attributed to the user who connected the account. |

Rules that keep FBA and merchant stock apart in the reconcile mode:

- The FBA warehouse can never be a stock warehouse or the warehouse for imported orders (the settings refuse it), and it never counts towards the merchant-fulfilled quantity.
- A reconcile changes nothing Amazon sees, so it queues no push.
- Core takes an order's units from a product's bins by warehouse priority, whatever warehouse the order names. When an imported merchant-fulfilled order takes units from the FBA warehouse anyway, the plugin moves the same number back into it from the product's other bins (a bin move: the product's total is unchanged).
- Variants carry no warehouse breakdown in core, so variant FBA listings are shown only. So are FBA listings mapped to a [kit](#kits): a kit keeps no stock of its own.
- The move back above does not cover the components of a kit on an order. Give the FBA warehouse the lowest priority, or set the warehouse for imported orders, so components come from your own bins.
- FBA orders (fulfillment channel `AFN`) are never imported: Amazon's own FBA numbers already include them.

## Orders

Merchant-fulfilled orders are polled with `getOrders`:

- **Incremental** (every 15 minutes): orders updated since the stored cursor (`LastUpdatedAfter`, five minutes of overlap). The cursor advances page by page, so a run that stops resumes.
- **Initial and manual**: orders created since the connection's start date.
- Only `FulfillmentChannels=MFN` is requested; an `AFN` order that appears anyway is skipped.

Each order is imported once, through core's `OrderService` as the connection's user:

| Amazon status | What happens |
|---------------|--------------|
| Unshipped, PartiallyShipped, Shipped (configurable) | `getOrderItems` is read and an Inventoros order is created: stock locked and taken, a ledger row per line, units drawn from bins, `order_created` fired. Source `amazon`, `external_id` the AmazonOrderId, `external_reference` `amazon:{seller id}:{AmazonOrderId}`. |
| Pending, PendingAvailability, InvoiceUnconfirmed | Waits. Amazon has not authorized payment and shares no buyer details. Imported as soon as a later read shows an importable status. |
| Canceled | Before import: remembered, never imported. After import: the Inventoros order is canceled through `OrderService::cancel()` with the connection's user as the actor, which restocks it. Reading the cancellation again restocks nothing more. |

- The order's mapping row is locked while the order is created and core's unique `external_reference` backs it up, so overlapping syncs, retries and two workers create one order.
- An update older than the newest one applied (`LastUpdateDate`) is ignored.
- Unit price is `ItemPrice` divided by the quantity (`ItemPrice` is per line); `PromotionDiscount` becomes a fixed line discount.
- A seller SKU that is not mapped stops that order with an error naming the SKU; it waits once in the failed list and imports on **Retry** after you map it. Not enough stock is reported the same way. The rest of the sync carries on.
- **Buyer details**: with **Ask for buyer names and addresses** on, the plugin requests a Restricted Data Token for the order and reads the buyer's name, e-mail and shipping address with it. When Amazon refuses (no Direct-to-Consumer Shipping role), the order is imported as "Amazon customer" without them and the history says why.
- `amazon.order_imported` is sent to subscribed Inventoros webhooks (order ids, status, marketplace; never buyer details).

## Shipment confirmations

When a shipment of an imported order leaves Inventoros (marked shipped, in transit or delivered, from any surface, including carrier tracking), it is confirmed to Amazon with `confirmShipment`:

- The package names the Amazon order items in the shipment and their quantities, the carrier (UPS, USPS, FedEx, DHL, Canada Post, Royal Mail and other common carriers by their Amazon code; anything else as `Other` with its name), the service and the tracking number, and the ship date.
- Each Inventoros shipment is confirmed **exactly once**: a confirmation row is created under a unique (connection, shipment) key and claimed before anything is sent; a confirmed row is final. The package reference sent to Amazon is `INV-{shipment id}`, so a retry after a lost answer is recognised as the same package.
- A shipment without a tracking number is **not sent yet**; it is confirmed once a tracking number is added.
- Partial shipments confirm only their own lines. Shipments of orders that did not come from Amazon are ignored.
- Core fires no hook when a shipment is marked shipped, so the plugin listens to the core `Shipment` model's update event, and `amazon:sync` sweeps the last 30 days for shipments that left without a confirmation.
- `updateShipmentStatus` is not used: it reports store pickup states (ReadyForPickup, PickedUp, RefusedPickup), not carrier shipments.

## Schedule

`amazon:sync` runs every 15 minutes and only queues work: incremental orders, listings every 6 hours, FBA every hour (when read), mapped kits whose count changed, due quantity pushes, and the shipment sweep. `amazon:prune` runs daily and deletes sync history older than 30 days and resolved failed items; open failed items, mappings, cursors, snapshots and confirmations are kept.

## Rate limits, retries and failures

- **Per-operation usage plans.** Every SP-API operation has its own rate and burst. The plugin keeps one token bucket per account **and** operation (the integration kit's `OperationThrottle`), takes a token before each call, and adopts the rate Amazon reports in `x-amzn-RateLimit-Limit`. When the bucket is empty the job is re-queued for when a token exists; it never sleeps in a worker. A 429 `QuotaExceeded` empties the bucket and waits `Retry-After` (or one refill). Waiting does not use up retries.
- **Access tokens** are refreshed with the refresh token, cached encrypted until a minute before they expire and shared by every worker. A token Amazon calls expired is dropped and the call retried with a new one.
- **Server errors and timeouts** are retried after 15 s, 1 min, 4 min and 15 min, then the work waits in the failed list (`amazon.sync_failed` is sent).
- **Rejected credentials** (revoked refresh token, wrong client secret) put the account in **Error** at once; it stops until a test passes.
- **Missing roles and invalid requests** are permanent: the item waits in the failed list with Amazon's reason.
- **Circuit breaker**: five failures in a row pause the account for 15 minutes (doubling up to 4 hours); **Resume syncing** reopens it.
- Waiting work is never lost: the outbox and the confirmation rows are picked up again by the next sync.

## Notifications (future)

Amazon delivers SP-API notifications (`ORDER_CHANGE`, `FBA_INVENTORY_AVAILABILITY_CHANGES` and others) to an **Amazon SQS queue** or EventBridge, not to a web address. Consuming them needs an AWS account, a queue and a poller, which is more setup than polling is worth for most sellers. The plugin polls instead; the kit's webhook inbox is ready for a notification consumer if one is added later.

## Data the plugin keeps

All in `plg_amazon_*` tables, scoped by organization and dropped when the plugin is deleted: connections (credentials encrypted), sync runs and logs, mappings, cursors, the outbox, failed items, FBA snapshots and shipment confirmations. Orders it imported, stock movements and shipments are core records and stay.
