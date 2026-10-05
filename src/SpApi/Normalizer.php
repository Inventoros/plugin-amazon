<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

/**
 * Turns Selling Partner API JSON into the plugin's own shapes, so the rest
 * of the plugin never reads Amazon's field names.
 *
 * Money is a decimal string with two places; quantities are integers;
 * times are ISO 8601 strings as Amazon sent them (UTC).
 */
final class Normalizer
{
    /** Order statuses (Orders API v0 OrderStatus). */
    public const PENDING = 'Pending';

    public const UNSHIPPED = 'Unshipped';

    public const PARTIALLY_SHIPPED = 'PartiallyShipped';

    public const SHIPPED = 'Shipped';

    public const CANCELED = 'Canceled';

    public const UNFULFILLABLE = 'Unfulfillable';

    public const INVOICE_UNCONFIRMED = 'InvoiceUnconfirmed';

    public const PENDING_AVAILABILITY = 'PendingAvailability';

    /** Fulfillment channels: merchant-fulfilled (the seller ships) and Amazon-fulfilled (FBA). */
    public const MFN = 'MFN';

    public const AFN = 'AFN';

    /** The Listings Items fulfillment channel code of merchant-fulfilled stock. */
    public const MFN_CHANNEL_CODE = 'DEFAULT';

    /**
     * @param  array<string, mixed>  $order  an Orders API v0 Order
     * @return array<string, mixed>
     */
    public static function order(array $order): array
    {
        $buyer = is_array($order['BuyerInfo'] ?? null) ? $order['BuyerInfo'] : [];
        $address = is_array($order['ShippingAddress'] ?? null) ? $order['ShippingAddress'] : [];

        return [
            'id' => (string) ($order['AmazonOrderId'] ?? ''),
            'seller_order_id' => isset($order['SellerOrderId']) ? (string) $order['SellerOrderId'] : null,
            'status' => (string) ($order['OrderStatus'] ?? ''),
            'channel' => strtoupper((string) ($order['FulfillmentChannel'] ?? self::MFN)),
            'marketplace_id' => (string) ($order['MarketplaceId'] ?? ''),
            'sales_channel' => isset($order['SalesChannel']) ? (string) $order['SalesChannel'] : null,
            'created_at' => self::time($order['PurchaseDate'] ?? null),
            'updated_at' => self::time($order['LastUpdateDate'] ?? null),
            'currency' => isset($order['OrderTotal']['CurrencyCode']) ? strtoupper((string) $order['OrderTotal']['CurrencyCode']) : null,
            'total' => self::money($order['OrderTotal'] ?? null),
            'ship_service_level' => isset($order['ShipServiceLevel']) ? (string) $order['ShipServiceLevel'] : null,
            'shipment_service_level_category' => isset($order['ShipmentServiceLevelCategory']) ? (string) $order['ShipmentServiceLevelCategory'] : null,
            'is_prime' => (bool) ($order['IsPrime'] ?? false),
            'is_business' => (bool) ($order['IsBusinessOrder'] ?? false),
            'earliest_ship_date' => self::time($order['EarliestShipDate'] ?? null),
            'latest_ship_date' => self::time($order['LatestShipDate'] ?? null),
            'items_shipped' => (int) ($order['NumberOfItemsShipped'] ?? 0),
            'items_unshipped' => (int) ($order['NumberOfItemsUnshipped'] ?? 0),
            'customer_name' => self::text($buyer['BuyerName'] ?? null) ?? self::text($address['Name'] ?? null),
            'email' => self::text($buyer['BuyerEmail'] ?? null),
            'address' => self::address($address),
        ];
    }

    /**
     * @param  array<string, mixed>  $item  an Orders API v0 OrderItem
     * @return array<string, mixed>
     */
    public static function orderItem(array $item): array
    {
        $quantity = max(0, (int) ($item['QuantityOrdered'] ?? 0));
        $lineTotal = self::money($item['ItemPrice'] ?? null) ?? '0.00';

        return [
            'id' => (string) ($item['OrderItemId'] ?? ''),
            'sku' => isset($item['SellerSKU']) ? trim((string) $item['SellerSKU']) : null,
            'asin' => isset($item['ASIN']) ? (string) $item['ASIN'] : null,
            'title' => (string) ($item['Title'] ?? ''),
            'quantity' => $quantity,
            'shipped' => max(0, (int) ($item['QuantityShipped'] ?? 0)),
            // ItemPrice is the price of the whole line (unit price x quantity).
            'line_total' => $lineTotal,
            'price' => $quantity > 0 ? number_format((float) $lineTotal / $quantity, 2, '.', '') : $lineTotal,
            'tax' => self::money($item['ItemTax'] ?? null) ?? '0.00',
            'shipping' => self::money($item['ShippingPrice'] ?? null) ?? '0.00',
            'shipping_tax' => self::money($item['ShippingTax'] ?? null) ?? '0.00',
            'discount' => self::money($item['PromotionDiscount'] ?? null) ?? '0.00',
        ];
    }

    /**
     * @param  array<string, mixed>  $item  a Listings Items API Item
     * @return array<string, mixed>
     */
    public static function listing(array $item, ?string $marketplaceId = null): array
    {
        $summaries = array_values(array_filter((array) ($item['summaries'] ?? []), 'is_array'));
        $summary = $summaries[0] ?? [];

        foreach ($summaries as $candidate) {
            if ($marketplaceId !== null && ($candidate['marketplaceId'] ?? null) === $marketplaceId) {
                $summary = $candidate;
            }
        }

        $channels = [];
        $quantity = null;

        foreach ((array) ($item['fulfillmentAvailability'] ?? []) as $availability) {
            if (! is_array($availability)) {
                continue;
            }

            $code = (string) ($availability['fulfillmentChannelCode'] ?? '');
            $channels[] = $code;

            if ($code === self::MFN_CHANNEL_CODE && isset($availability['quantity'])) {
                $quantity = (int) $availability['quantity'];
            }
        }

        $channels = array_values(array_unique(array_filter($channels)));

        return [
            'sku' => trim((string) ($item['sku'] ?? '')),
            'asin' => isset($summary['asin']) ? (string) $summary['asin'] : null,
            'name' => (string) ($summary['itemName'] ?? ''),
            'product_type' => isset($summary['productType']) ? (string) $summary['productType'] : null,
            'condition' => isset($summary['conditionType']) ? (string) $summary['conditionType'] : null,
            'status' => array_values(array_map('strval', (array) ($summary['status'] ?? []))),
            'channels' => $channels,
            'mfn' => in_array(self::MFN_CHANNEL_CODE, $channels, true),
            'afn' => array_filter($channels, fn (string $code) => $code !== self::MFN_CHANNEL_CODE) !== [],
            'quantity' => $quantity,
            'updated_at' => self::time($summary['lastUpdatedDate'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary  an FBA Inventory API InventorySummary
     * @return array<string, mixed>
     */
    public static function fbaSummary(array $summary): array
    {
        $details = is_array($summary['inventoryDetails'] ?? null) ? $summary['inventoryDetails'] : [];

        return [
            'sku' => trim((string) ($summary['sellerSku'] ?? '')),
            'asin' => isset($summary['asin']) ? (string) $summary['asin'] : null,
            'fn_sku' => isset($summary['fnSku']) ? (string) $summary['fnSku'] : null,
            'condition' => isset($summary['condition']) ? (string) $summary['condition'] : null,
            'name' => (string) ($summary['productName'] ?? ''),
            'fulfillable' => (int) ($details['fulfillableQuantity'] ?? 0),
            'inbound_working' => (int) ($details['inboundWorkingQuantity'] ?? 0),
            'inbound_shipped' => (int) ($details['inboundShippedQuantity'] ?? 0),
            'inbound_receiving' => (int) ($details['inboundReceivingQuantity'] ?? 0),
            'reserved' => (int) ($details['reservedQuantity']['totalReservedQuantity'] ?? 0),
            'unfulfillable' => (int) ($details['unfulfillableQuantity']['totalUnfulfillableQuantity'] ?? 0),
            'researching' => (int) ($details['researchingQuantity']['totalResearchingQuantity'] ?? 0),
            'total' => (int) ($summary['totalQuantity'] ?? 0),
            'updated_at' => self::time($summary['lastUpdatedTime'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $participation  a Sellers API MarketplaceParticipation
     * @return array{marketplace_id: string, name: string, country: string, currency: string|null, domain: string|null, participating: bool, suspended_listings: bool}
     */
    public static function participation(array $participation): array
    {
        $marketplace = is_array($participation['marketplace'] ?? null) ? $participation['marketplace'] : [];
        $state = is_array($participation['participation'] ?? null) ? $participation['participation'] : [];

        return [
            'marketplace_id' => (string) ($marketplace['id'] ?? ''),
            'name' => (string) ($marketplace['name'] ?? ''),
            'country' => (string) ($marketplace['countryCode'] ?? ''),
            'currency' => isset($marketplace['defaultCurrencyCode']) ? (string) $marketplace['defaultCurrencyCode'] : null,
            'domain' => isset($marketplace['domainName']) ? (string) $marketplace['domainName'] : null,
            'participating' => (bool) ($state['isParticipating'] ?? false),
            'suspended_listings' => (bool) ($state['hasSuspendedListings'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $money  {CurrencyCode, Amount}
     */
    public static function money(mixed $money): ?string
    {
        if (! is_array($money) || ! isset($money['Amount']) || ! is_numeric($money['Amount'])) {
            return null;
        }

        return number_format((float) $money['Amount'], 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private static function address(array $address): ?string
    {
        $street = array_filter(array_map(fn ($key) => self::text($address[$key] ?? null), ['AddressLine1', 'AddressLine2', 'AddressLine3']));
        $city = trim(implode(' ', array_filter([
            self::text($address['City'] ?? null),
            self::text($address['StateOrRegion'] ?? null),
            self::text($address['PostalCode'] ?? null),
        ])));
        $lines = array_filter([...$street, $city === '' ? null : $city, self::text($address['CountryCode'] ?? null)]);

        // Without a street the "address" Amazon sends for a non-PII order is
        // only a city and country: not an address to ship to.
        return $street === [] ? null : implode("\n", $lines);
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
