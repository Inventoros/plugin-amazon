<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;

/**
 * Everything the plugin asks of one Amazon seller account (one region), in
 * the plugin's own terms.
 *
 * HttpAmazonClient implements it over the Selling Partner API with a Login
 * with Amazon access token; the tests use a fake built from recorded
 * responses. No other class talks to Amazon.
 *
 * Records come back normalized by Normalizer. Every method may throw
 * RateLimited (HTTP 429 QuotaExceeded, or the operation's local token
 * bucket is empty), TransientError (5xx, network, an expired access token)
 * or PermanentError (rejected credentials, a missing role, invalid input).
 *
 * @throws RateLimited|TransientError|PermanentError
 */
interface AmazonClient
{
    /**
     * The marketplaces the seller participates in (Sellers API): the
     * cheapest call that proves the credentials work.
     *
     * @return array<int, array{marketplace_id: string, name: string, country: string, currency: string|null, domain: string|null, participating: bool, suspended_listings: bool}>
     */
    public function participations(): array;

    /**
     * Orders in the connection's marketplaces (Orders API v0 getOrders),
     * updated after $lastUpdatedAfter or created after $createdAfter (ISO
     * 8601, UTC), or the page $nextToken points at. Normalizer::order()
     * shape, without buyer details.
     *
     * @return Page<array<string, mixed>>
     */
    public function orders(?string $lastUpdatedAfter = null, ?string $createdAfter = null, ?string $nextToken = null): Page;

    /**
     * One order, or null when Amazon does not know it.
     *
     * @return array<string, mixed>|null
     */
    public function order(string $amazonOrderId): ?array;

    /**
     * Every item of an order (all pages), in Normalizer::orderItem() shape.
     *
     * @return array<int, array<string, mixed>>
     */
    public function orderItems(string $amazonOrderId): array;

    /**
     * The buyer's name, e-mail and shipping address, read with a Restricted
     * Data Token (Tokens API). Only applications approved for the Direct-to-
     * Consumer Shipping role get one; Amazon also withholds them while an
     * order is Pending.
     *
     * @return array{customer_name: string|null, email: string|null, address: string|null}|null null when the order has none (yet)
     *
     * @throws RestrictedDataDenied when Amazon refuses the token or the data
     */
    public function buyerDetails(string $amazonOrderId): ?array;

    /**
     * The seller's listings in the primary marketplace (Listings Items API
     * searchListingsItems), Normalizer::listing() shape.
     *
     * @return Page<array<string, mixed>>
     */
    public function listings(?string $pageToken = null): Page;

    /**
     * One listing by seller SKU, or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function listing(string $sku): ?array;

    /**
     * Set the merchant-fulfilled (MFN, fulfillment channel DEFAULT)
     * quantity of a listing in every connected marketplace (Listings Items
     * API patchListingsItem on /attributes/fulfillment_availability).
     *
     * Amazon validates the patch and answers ACCEPTED (applied shortly
     * after) or INVALID with issues; INVALID is returned, not thrown.
     *
     * @return array{status: string, submission_id: string|null, issues: array<int, string>}
     */
    public function setQuantity(string $sku, string $productType, int $quantity): array;

    /**
     * Fulfillment by Amazon inventory in the primary marketplace (FBA
     * Inventory API getInventorySummaries with details),
     * Normalizer::fbaSummary() shape.
     *
     * @return Page<array<string, mixed>>
     */
    public function fbaInventory(?string $nextToken = null): Page;

    /**
     * Confirm that a merchant-fulfilled order (or part of it) shipped
     * (Orders API v0 confirmShipment). $package is
     * {package_reference_id, carrier_code, carrier_name, shipping_method,
     * tracking_number, ship_date, items: [{order_item_id, quantity}]}.
     *
     * A package reference id Amazon already has for this order counts as
     * confirmed (a retried confirmation).
     *
     * @param  array<string, mixed>  $package
     */
    public function confirmShipment(string $amazonOrderId, string $marketplaceId, array $package): void;
}
