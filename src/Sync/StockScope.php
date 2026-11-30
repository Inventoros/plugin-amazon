<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Services\ProductLocationStockService;
use App\Services\StockReservationService;
use App\Services\WarehouseStockLevelService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Support\Core;

/**
 * How an Inventoros record's stock becomes the merchant-fulfilled (MFN)
 * quantity Amazon shows, and which bin reconciled FBA stock lands in.
 *
 *   variant                       the variant's stock (core keeps variant
 *                                 stock without a location breakdown)
 *   product, all warehouses       the product's total stock, less what
 *                                 sits in the FBA warehouse (when FBA is
 *                                 reconciled into one)
 *   product, chosen warehouses    the product's bins in those warehouses
 *   product without any bins      its total stock, whatever is chosen
 *   kit (core 2.7+)               how many its components' free stock in
 *                                 that scope can make (KitStock)
 *
 * The connection's stock buffer is then held back, and negative stock is
 * reported as 0. FBA stock is NEVER part of the MFN quantity: Amazon ships
 * FBA orders from its own fulfillment centres.
 */
final class StockScope
{
    public function __construct(
        private readonly WarehouseStockLevelService $warehouseLevels,
        private readonly ProductLocationStockService $bins,
    ) {}

    /**
     * The quantity Amazon should offer as merchant-fulfilled, or null when
     * the Inventoros record no longer exists.
     */
    public function quantity(Connection $connection, string $internalType, int $internalId): ?int
    {
        $policy = SyncPolicy::for($connection);

        if ($internalType === 'variant') {
            $variant = Core::variants($connection->organization_id)->find($internalId);

            if (! $variant instanceof ProductVariant) {
                return null;
            }

            return KitStock::isKit($variant) ? 0 : max(0, (int) $variant->stock - $policy->stockBuffer());
        }

        $product = Core::products($connection->organization_id)->find($internalId);

        if (! $product instanceof Product) {
            return null;
        }

        $quantity = KitStock::isKit($product)
            ? KitStock::available($product, fn (Product $component) => $this->freeQuantity($connection, $component))
            : $this->productQuantity($connection, $product);

        return max(0, $quantity - $policy->stockBuffer());
    }

    /**
     * The product's MFN stock before the buffer (may be negative).
     */
    public function productQuantity(Connection $connection, Product $product): int
    {
        $policy = SyncPolicy::for($connection);
        $fba = $policy->fbaWarehouseId();

        if ($this->bins->totalAssigned($product) <= 0) {
            return (int) $product->stock;
        }

        if ($policy->allStock()) {
            return (int) $product->stock - ($fba === null ? 0 : $this->warehouseLevels->onHandInWarehouse((int) $product->id, $fba));
        }

        $total = 0;

        foreach ($policy->stockWarehouses() as $warehouseId) {
            $total += $this->warehouseLevels->onHandInWarehouse((int) $product->id, $warehouseId);
        }

        return $total;
    }

    /**
     * A kit component's MFN stock less what is reserved of it. FBA units
     * cannot cover a reservation made outside the FBA warehouse.
     */
    private function freeQuantity(Connection $connection, Product $component): int
    {
        $policy = SyncPolicy::for($connection);
        $reservations = app(StockReservationService::class);
        $held = $reservations->reservedByLocation((int) $component->id);
        $heldIn = fn (array $locationIds): int => array_sum(array_intersect_key($held, array_flip($locationIds)));

        $free = (int) $component->stock - $this->fbaQuantity($connection, $component)
            - ($reservations->reservedTotal((int) $component->id, null) - $heldIn($this->locationsOutsideScope($connection)));

        if ($policy->allStock()) {
            return $free;
        }

        $chosen = Core::locations($connection->organization_id)->whereIn('warehouse_id', $policy->stockWarehouses())->pluck('id')->all();

        return min($free, $this->productQuantity($connection, $component) - $heldIn($chosen));
    }

    /**
     * What the FBA warehouse holds of a product.
     */
    public function fbaQuantity(Connection $connection, Product $product): int
    {
        $fba = SyncPolicy::for($connection)->fbaWarehouseId();

        return $fba === null ? 0 : $this->warehouseLevels->onHandInWarehouse((int) $product->id, $fba);
    }

    /**
     * The FBA warehouse's bin for $product: the one already holding it,
     * else the warehouse's first active location.
     */
    public function fbaBin(Connection $connection, Product $product): int
    {
        $warehouseId = SyncPolicy::for($connection)->fbaWarehouseId();

        if ($warehouseId === null) {
            throw new PermanentError('FBA stock is not reconciled for this connection.');
        }

        $holding = DB::table('product_location_stocks')
            ->join('product_locations', 'product_locations.id', '=', 'product_location_stocks.location_id')
            ->where('product_location_stocks.product_id', $product->id)
            ->where('product_locations.warehouse_id', $warehouseId)
            ->whereNull('product_locations.deleted_at')
            ->orderByDesc('product_location_stocks.quantity')
            ->value('product_location_stocks.location_id');

        if ($holding !== null) {
            return (int) $holding;
        }

        $first = Core::locations($connection->organization_id)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if ($first === null) {
            throw new PermanentError('The Amazon FBA warehouse has no location to keep stock in. Add a location to it, then retry.');
        }

        return (int) $first;
    }

    /**
     * The warehouse ids whose changes do not affect the MFN quantity.
     *
     * @return array<int, int>
     */
    public function locationsOutsideScope(Connection $connection): array
    {
        $fba = SyncPolicy::for($connection)->fbaWarehouseId();

        if ($fba === null) {
            return [];
        }

        return Core::locations($connection->organization_id)->where('warehouse_id', $fba)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
