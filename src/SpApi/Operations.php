<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

/**
 * The Selling Partner API operations the plugin calls and their default
 * usage plans: a steady rate (requests per second) and a burst.
 *
 * These are the published defaults. Amazon may grant a seller a different
 * rate, and says so in the x-amzn-RateLimit-Limit response header, which
 * the client adopts (OperationThrottle::observeRate()); the burst stays as
 * published. A 429 (QuotaExceeded) empties the operation's bucket.
 */
final class Operations
{
    public const MARKETPLACE_PARTICIPATIONS = 'getMarketplaceParticipations';

    public const GET_ORDERS = 'getOrders';

    public const GET_ORDER = 'getOrder';

    public const GET_ORDER_ITEMS = 'getOrderItems';

    public const CONFIRM_SHIPMENT = 'confirmShipment';

    public const CREATE_RESTRICTED_DATA_TOKEN = 'createRestrictedDataToken';

    public const SEARCH_LISTINGS = 'searchListingsItems';

    public const GET_LISTING = 'getListingsItem';

    public const PATCH_LISTING = 'patchListingsItem';

    public const FBA_INVENTORY = 'getInventorySummaries';

    /**
     * operation => [rate per second, burst]
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const LIMITS = [
        self::MARKETPLACE_PARTICIPATIONS => [0.016, 15],
        self::GET_ORDERS => [0.0167, 20],
        self::GET_ORDER => [0.5, 30],
        self::GET_ORDER_ITEMS => [0.5, 30],
        self::CONFIRM_SHIPMENT => [2.0, 10],
        self::CREATE_RESTRICTED_DATA_TOKEN => [1.0, 10],
        self::SEARCH_LISTINGS => [5.0, 5],
        self::GET_LISTING => [5.0, 10],
        self::PATCH_LISTING => [5.0, 10],
        self::FBA_INVENTORY => [2.0, 2],
    ];
}
