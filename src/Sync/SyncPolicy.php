<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\SpApi\Region;

/**
 * A connection's account and sync settings.
 *
 * Account (fixed when the connection is created; a different seller or
 * region is a new connection):
 *   region       NA, EU or FE: the Selling Partner API endpoint
 *   seller_id    the seller's Merchant Token (Seller Central > Settings >
 *                Account Info); Listings Items calls are made for it
 *
 * marketplace_ids: the marketplaces of the region this connection syncs.
 * The first is the primary one (listings and FBA inventory are read
 * there); MFN quantities are set in all of them.
 *
 * Stock (merchant-fulfilled only). Inventoros owns MFN stock: when
 * push_stock is on, mapped listings that have a merchant-fulfilled offer
 * get Inventoros' quantity, less stock_buffer, as their DEFAULT
 * fulfillment channel quantity. stock_warehouses are the warehouses whose
 * stock makes up that quantity (empty: every warehouse except the FBA one).
 *
 * FBA (fba_mode):
 *   off        FBA inventory is not read.
 *   display    FBA inventory summaries are read for display and reports
 *              only (the default). They never change Inventoros stock.
 *   reconcile  opt-in: the fulfillable FBA quantity of each mapped product
 *              is kept in fba_warehouse_id, a warehouse dedicated to Amazon
 *              FBA, through core's audited stock adjustments. That
 *              warehouse is never part of the MFN quantity.
 *
 * Orders: merchant-fulfilled orders whose status is in import_statuses
 * become Inventoros orders (in order_warehouse_id). Pending orders wait
 * (Amazon has not authorized payment and shares no buyer details);
 * Canceled cancels and restocks an imported one. FBA orders are never
 * imported. request_pii asks for buyer details through a Restricted Data
 * Token (needs an approved role); without it orders import without them.
 *
 * confirm_shipments: a shipment of an imported order marked shipped in
 * Inventoros is confirmed to Amazon (carrier and tracking number).
 */
final class SyncPolicy
{
    public const FBA_MODES = ['off', 'display', 'reconcile'];

    /** Order statuses that may create an Inventoros order. */
    public const IMPORTABLE_STATUSES = ['Unshipped', 'PartiallyShipped', 'Shipped'];

    /** Statuses that wait: imported once a later update brings an importable one. */
    public const WAITING_STATUSES = ['Pending', 'PendingAvailability', 'InvoiceUnconfirmed'];

    /** Statuses that cancel an imported order (and restock it). */
    public const CANCEL_STATUSES = ['Canceled'];

    public const DEFAULTS = [
        'region' => Region::NA,
        'seller_id' => '',
        'marketplace_ids' => [],
        'push_stock' => true,
        'stock_warehouses' => [],
        'stock_buffer' => 0,
        'import_orders' => true,
        'import_statuses' => ['Unshipped', 'PartiallyShipped', 'Shipped'],
        'orders_since' => null,
        'order_warehouse_id' => null,
        'request_pii' => false,
        'fba_mode' => 'display',
        'fba_warehouse_id' => null,
        'confirm_shipments' => true,
        'push_delay_seconds' => 10,
    ];

    /** Settings fixed at creation. */
    public const ACCOUNT = ['region', 'seller_id'];

    /**
     * @param  array<string, mixed>  $settings
     */
    private function __construct(private readonly array $settings) {}

    public static function for(Connection $connection): self
    {
        return new self(array_merge(self::DEFAULTS, array_intersect_key($connection->settings ?? [], self::DEFAULTS)));
    }

    /**
     * Keep the known settings with valid values. Warehouse ids are checked
     * against the organization by the caller; the account settings are
     * only taken from $input when $current has none (a new connection).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $current
     * @return array<string, mixed> settings to store
     */
    public static function sanitize(array $input, array $current = []): array
    {
        $settings = array_merge(self::DEFAULTS, array_intersect_key($current, self::DEFAULTS));
        $new = ($current['seller_id'] ?? '') === '';

        if ($new && Region::valid($input['region'] ?? null)) {
            $settings['region'] = $input['region'];
        }

        if ($new && is_string($input['seller_id'] ?? null)) {
            $settings['seller_id'] = strtoupper(trim($input['seller_id']));
        }

        if (array_key_exists('marketplace_ids', $input) && is_array($input['marketplace_ids'])) {
            $ids = array_values(array_unique(array_filter(
                array_map('strval', $input['marketplace_ids']),
                fn (string $id) => Region::inRegion($id, (string) $settings['region']),
            )));
            $settings['marketplace_ids'] = $ids;
        }

        foreach (['push_stock', 'import_orders', 'request_pii', 'confirm_shipments'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $settings[$flag] = (bool) $input[$flag];
            }
        }

        if (array_key_exists('stock_buffer', $input)) {
            $settings['stock_buffer'] = max(0, min(100000, (int) $input['stock_buffer']));
        }

        if (array_key_exists('import_statuses', $input) && is_array($input['import_statuses'])) {
            $statuses = array_values(array_intersect(self::IMPORTABLE_STATUSES, $input['import_statuses']));
            $settings['import_statuses'] = $statuses === [] ? self::DEFAULTS['import_statuses'] : $statuses;
        }

        if (array_key_exists('orders_since', $input)) {
            $settings['orders_since'] = $input['orders_since'] ?: null;
        }

        if (array_key_exists('stock_warehouses', $input)) {
            $settings['stock_warehouses'] = array_values(array_unique(array_map('intval', array_filter((array) $input['stock_warehouses'], 'is_numeric'))));
        }

        foreach (['order_warehouse_id', 'fba_warehouse_id'] as $key) {
            if (array_key_exists($key, $input)) {
                $settings[$key] = is_numeric($input[$key]) ? (int) $input[$key] : null;
            }
        }

        if (in_array($input['fba_mode'] ?? null, self::FBA_MODES, true)) {
            $settings['fba_mode'] = $input['fba_mode'];
        }

        // Reconciling FBA needs its own warehouse; without one, only display.
        if ($settings['fba_mode'] === 'reconcile' && $settings['fba_warehouse_id'] === null) {
            $settings['fba_mode'] = 'display';
        }

        return $settings;
    }

    public function region(): string
    {
        return Region::valid($this->settings['region']) ? $this->settings['region'] : Region::NA;
    }

    public function sellerId(): string
    {
        return (string) $this->settings['seller_id'];
    }

    /**
     * @return array<int, string>
     */
    public function marketplaceIds(): array
    {
        return array_values(array_map('strval', (array) $this->settings['marketplace_ids']));
    }

    public function primaryMarketplace(): ?string
    {
        return $this->marketplaceIds()[0] ?? null;
    }

    public function pushesStock(): bool
    {
        return (bool) $this->settings['push_stock'];
    }

    public function stockBuffer(): int
    {
        return max(0, (int) $this->settings['stock_buffer']);
    }

    /**
     * The warehouses whose stock is the MFN quantity (empty: every
     * warehouse but the FBA one).
     *
     * @return array<int, int>
     */
    public function stockWarehouses(): array
    {
        return array_values(array_filter(
            array_map('intval', (array) $this->settings['stock_warehouses']),
            fn (int $id) => $id !== $this->fbaWarehouseId(),
        ));
    }

    public function allStock(): bool
    {
        return $this->stockWarehouses() === [];
    }

    public function importsOrders(): bool
    {
        return (bool) $this->settings['import_orders'];
    }

    public function imports(string $status): bool
    {
        return in_array($status, (array) $this->settings['import_statuses'], true);
    }

    public function waits(string $status): bool
    {
        return in_array($status, self::WAITING_STATUSES, true);
    }

    public function cancels(string $status): bool
    {
        return in_array($status, self::CANCEL_STATUSES, true);
    }

    public function ordersSince(): ?string
    {
        return $this->settings['orders_since'];
    }

    /**
     * Where imported orders go: the chosen warehouse, else the first stock
     * warehouse, else none (core's default). Never the FBA warehouse.
     */
    public function orderWarehouseId(): ?int
    {
        $chosen = $this->settings['order_warehouse_id'] !== null ? (int) $this->settings['order_warehouse_id'] : null;

        if ($chosen !== null && $chosen !== $this->fbaWarehouseId()) {
            return $chosen;
        }

        return $this->stockWarehouses()[0] ?? null;
    }

    public function requestsPii(): bool
    {
        return (bool) $this->settings['request_pii'];
    }

    public function fbaMode(): string
    {
        return in_array($this->settings['fba_mode'], self::FBA_MODES, true) ? $this->settings['fba_mode'] : 'display';
    }

    public function readsFba(): bool
    {
        return $this->fbaMode() !== 'off';
    }

    public function reconcilesFba(): bool
    {
        return $this->fbaMode() === 'reconcile' && $this->fbaWarehouseId() !== null;
    }

    /**
     * The warehouse dedicated to FBA stock, only while reconciling.
     */
    public function fbaWarehouseId(): ?int
    {
        return $this->settings['fba_mode'] === 'reconcile' && $this->settings['fba_warehouse_id'] !== null
            ? (int) $this->settings['fba_warehouse_id']
            : null;
    }

    public function confirmsShipments(): bool
    {
        return (bool) $this->settings['confirm_shipments'];
    }

    public function pushDelay(): int
    {
        return max(0, (int) $this->settings['push_delay_seconds']);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->settings;
    }
}
