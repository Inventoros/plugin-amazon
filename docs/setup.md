# Setting up the Amazon connection

This guide connects one Amazon seller account (in one Selling Partner API region) to one Inventoros organization, through a **private** Selling Partner API (SP-API) application that you register for your own account and authorize yourself. No app is published to the Selling Partner Appstore, and no data passes through anyone else.

You need the primary user (or an admin user) of the Seller Central account, and an Inventoros user with **Manage Amazon sync** (or **Edit Settings** on cores without plugin permissions).

> Amazon changes the Seller Central screens and the developer registration from time to time. The names below match the Seller Central menus as of late 2026; if a screen has moved, Amazon's "Register as a private developer" and "Self-authorization" pages in the Selling Partner API documentation describe the current path. The points this plugin depends on are listed in [Assumptions to verify](#assumptions-to-verify).

## Contents

1. [Before you start](#1-before-you-start)
2. [Register as a private developer](#2-register-as-a-private-developer)
3. [Create the app and choose its roles](#3-create-the-app-and-choose-its-roles)
4. [Copy the LWA credentials and authorize the app](#4-copy-the-lwa-credentials-and-authorize-the-app)
5. [Find your seller id](#5-find-your-seller-id)
6. [Connect it in Inventoros](#6-connect-it-in-inventoros)
7. [Review listings and run the first sync](#7-review-listings-and-run-the-first-sync)
8. [Rotating credentials, disconnecting, troubleshooting](#8-rotating-credentials-disconnecting-troubleshooting)
9. [Assumptions to verify](#assumptions-to-verify)

## 1. Before you start

- A Professional selling plan in Seller Central (SP-API access is not offered to Individual sellers).
- The Inventoros **queue worker** and **scheduler** running. The plugin reads orders every 15 minutes (`amazon:sync`); on cPanel the scheduler also drains the queue (see the core's CPANEL.md).
- Inventoros does not need to be reachable from the internet: every call goes from Inventoros to Amazon.

## 2. Register as a private developer

1. In Seller Central, open **Apps and Services > Develop Apps**. The first time, Amazon asks you to complete a **developer profile**.
2. Choose **Private developer**: you build an application that integrates your own business with the Selling Partner API.
3. Fill in the contact details and the data access questions. Describe the use honestly: "Inventory management: synchronize merchant-fulfilled listing quantities, import merchant-fulfilled orders, confirm shipments, read FBA inventory for reporting."
4. Submit and wait for approval (usually one to a few working days).

## 3. Create the app and choose its roles

1. In **Develop Apps**, choose **Add new app client**.
2. **App name**: for example *Inventoros*. **API type**: **SP API**.
3. Select the roles. The plugin uses:

   | Role | Needed for |
   |------|------------|
   | **Product Listing** | Reading your listings (seller SKU, ASIN, product type) and setting merchant-fulfilled quantities |
   | **Inventory and Order Tracking** | Reading orders and order items |
   | **Amazon Fulfillment** | Reading FBA inventory (only if you use the FBA view) |
   | **Direct-to-Consumer Shipping** (restricted) | Buyer names and shipping addresses, and shipment confirmations (see the note below) |

   Direct-to-Consumer Shipping is a *restricted* role: Amazon asks for more information and reviews it separately. Without it the plugin still imports orders, without buyer details (they show as "Amazon customer"). Ask for buyer details in Inventoros only once the role is approved.

4. Save. Since October 2023 SP-API apps need **no AWS account, IAM user or IAM role ARN**: leave any IAM field empty if one is still shown.

## 4. Copy the LWA credentials and authorize the app

1. In **Develop Apps**, open **View** under **LWA credentials** for the app. Copy the **Client identifier** (starts with `amzn1.application-oa2-client.`) and the **Client secret** (starts with `amzn1.oa2-cs.v1.`).
2. In the app's **Edit App** menu choose **Authorize** (self-authorization). Amazon shows a **refresh token** that starts with `Atzr|`. Copy it at once: it is shown only once. Authorize again whenever you need a new one.
3. The refresh token belongs to the region of the Seller Central account you authorized from. For a second region (for example Europe as well as North America), authorize from that region's Seller Central and create a second connection in Inventoros.

## 5. Find your seller id

In Seller Central open **Settings > Account Info > Business Information > Merchant Token**. That value (for example `A2EXAMPLE12345`) is the seller id: the Listings Items API addresses your listings by it.

## 6. Connect it in Inventoros

Open **Amazon** in the sidebar and fill in **Connect an Amazon seller account**:

| Field | Value |
|-------|-------|
| Name | Anything that tells your accounts apart, for example *Amazon US* |
| Region | **North America** (US, CA, MX, BR), **Europe** (UK, EU, Middle East, India, South Africa) or **Far East** (JP, AU, SG): where your account is registered. It cannot change later. |
| Seller ID | The merchant token from step 5. It cannot change later. |
| LWA client id, client secret, refresh token | From step 4. Stored encrypted; never shown again. |
| Marketplaces to sync | The marketplaces of that region you sell in. The first one ticked is the primary marketplace: listings and FBA inventory are read there. |
| Send Inventoros stock to Amazon | On by default. Only listings you ship yourself get a quantity. |
| Units to hold back | Offered to Amazon fewer than you hold, to absorb sales on other channels |
| Warehouses that make up the Amazon quantity | None ticked: every warehouse except the FBA one |
| Warehouse for imported orders | Defaults to the first stock warehouse |
| Import orders, statuses, start date | Unshipped, Partially shipped and Shipped by default, from today |
| Ask for buyer names and addresses | Only with the Direct-to-Consumer Shipping role |
| Fulfillment by Amazon inventory | **Show** (default), **Off**, or **Keep FBA stock in a dedicated warehouse** (see [sync.md](sync.md#fba)) |
| Confirm shipments to Amazon | On by default |

**Save and test** saves the account and tests it in the background: it exchanges the refresh token for an access token and reads your marketplace participations. The account card shows **Healthy** when the test passes; otherwise **Error** with Amazon's reason. A passing test reads your listings (and FBA inventory) right away.

## 7. Review listings and run the first sync

1. Open **Mappings**. Every seller SKU is listed: **Suggested** when exactly one Inventoros product or variant has the same SKU, **Unmatched** otherwise, **Conflict** when several Inventoros records share it or the record is already linked to another seller SKU.
2. Confirm the suggestions (one by one or **Confirm all suggestions**). For seller SKUs that differ from your warehouse SKUs, type the Inventoros SKU and choose **Link**. Ignore what you never want synced.
3. Confirmed merchant-fulfilled listings get their quantity at once. Listings Amazon fulfils sit under **Fulfilled by Amazon**: link them to the same Inventoros product as the merchant SKU to see the FBA stock beside it.
4. Back on **Accounts**, **Run full sync** reads listings, pushes every mapped quantity, reads FBA inventory and imports orders since the start date. After that, `amazon:sync` keeps it up to date.

## 8. Rotating credentials, disconnecting, troubleshooting

**Rotating the client secret.** Amazon expires LWA client secrets periodically (every 180 days at the time of writing) and e-mails the developer contact beforehand. Generate the new secret in **Develop Apps**, then paste it into the account's **Settings** in Inventoros; the account is tested again. The refresh token stays valid.

**New refresh token.** Authorize the app again (step 4) and paste the new token into **Settings**.

**Disconnecting.** **Disconnect** deletes the credentials, mappings, history and FBA snapshots the plugin kept for the account. Orders it imported and stock it changed stay in Inventoros. To cut Amazon access too, remove the authorization under **Apps and Services > Manage Your Apps** in Seller Central.

| What you see | What it means |
|--------------|---------------|
| "Login with Amazon refused the refresh token" | The token was revoked, belongs to another app, or was copied incompletely. Authorize again and paste the new token. |
| "Login with Amazon refused the client id or secret" | The secret expired (rotation) or was mistyped. |
| "Amazon denied getInventorySummaries ... role" | The app lacks the Amazon Fulfillment role. Add it in Develop Apps, then authorize again. Same pattern for other operations and roles. |
| "this seller does not sell in Amazon.com.mx" | Untick marketplaces your account does not participate in. |
| "... is not mapped to an Inventoros product" in the failed list | An order contains a seller SKU you have not mapped. Map it, then **Retry**. |
| Waiting work stays high, runs show "rate limit" | Normal: Amazon limits every operation (getOrders allows about one call a minute). Work resumes on its own. |
| Shipment confirmation "not sent yet" | The shipment has no tracking number. Add one; it is confirmed on the next change or sync. |

## Assumptions to verify

The plugin was built and tested against recorded responses only; no call was made to a live account. These points come from the Selling Partner API documentation as known at the time of writing and should be checked against the current documentation before relying on the plugin in production:

1. **No AWS Signature Version 4.** Since October 2023 SP-API calls need only the `x-amz-access-token` header carrying an LWA access token; no IAM role or request signing. The plugin sends no signature.
2. **Endpoints**: `https://sellingpartnerapi-na.amazon.com`, `-eu`, `-fe`; LWA token endpoint `https://api.amazon.com/auth/o2/token` with `grant_type=refresh_token`.
3. **API versions**: Orders v0 (`getOrders`, `getOrder`, `getOrderItems`, `confirmShipment`), Listings Items 2021-08-01 (`searchListingsItems`, `getListingsItem`, `patchListingsItem`), FBA Inventory v1 (`getInventorySummaries`), Sellers v1 (`getMarketplaceParticipations`), Tokens 2021-03-01 (`createRestrictedDataToken`).
4. **Merchant quantity patch**: `PATCH /listings/2021-08-01/items/{sellerId}/{sku}` with `productType` (the listing's product type, or `PRODUCT` when unknown) and one patch `replace /attributes/fulfillment_availability` value `[{fulfillment_channel_code: "DEFAULT", quantity: N}]`. Amazon answers `ACCEPTED` or `INVALID` with issues; acceptance is asynchronous.
5. **Usage plans** (rate per second, burst): getOrders 0.0167/20, getOrder and getOrderItems 0.5/30, confirmShipment 2/10, createRestrictedDataToken 1/10, Listings Items 5/10 (search 5/5), getInventorySummaries 2/2, getMarketplaceParticipations 0.016/15. The plugin adopts whatever rate Amazon reports in `x-amzn-RateLimit-Limit` and waits on 429 `QuotaExceeded`.
6. **Buyer personal information** (name, e-mail, shipping address) is available only through a Restricted Data Token for apps holding the Direct-to-Consumer Shipping role, and not while an order is Pending.
7. **Shipment confirmation** (`POST /orders/v0/orders/{orderId}/shipmentConfirmation`) with `packageReferenceId`, `carrierCode` (or `Other` plus `carrierName`), `trackingNumber`, `shipDate` and `orderItems`; the role it requires may be Direct-to-Consumer Shipping. Re-sending a known `packageReferenceId` is treated as already confirmed (matched on the error message). The carrier code list is a subset of Amazon's.
8. **Order statuses**: Pending, Unshipped, PartiallyShipped, Shipped, Canceled, Unfulfillable, InvoiceUnconfirmed, PendingAvailability; `ItemPrice` is the price of the whole line.
9. **searchListingsItems** pages with `pageToken`, up to 20 items per page, and returns `summaries` and `fulfillmentAvailability` when asked through `includedData`. Fulfillment channel `DEFAULT` is merchant-fulfilled; `AMAZON_*` codes are FBA.
10. **Seller id**: the merchant token in Account Info is the `sellerId` the Listings Items API expects.
