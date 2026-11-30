<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Support;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductVariant;
use App\Models\Shipping\Shipment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\KitStock;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\ShipmentConfirmer;
use Inventoros\Plugins\Amazon\Sync\StockScope;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Throwable;

/**
 * Core hook listeners. They run inside Inventoros requests (after the
 * change committed), so they only record that something needs sending and
 * queue a delayed job: no call to Amazon ever happens here, and a failure
 * here is logged, never thrown into the core request.
 */
final class Listeners
{
    /** @var array<int, Collection<int, Connection>> connected accounts per organization, per request */
    private static array $connections = [];

    /**
     * stock_changed($product, $variant, $change): queue a quantity push for
     * every connection that pushes stock and maps this item to a
     * merchant-fulfilled listing, and for every mapped kit that has this
     * product as a component (how many kits can be made may have changed;
     * see KitStock). A change confined to the FBA warehouse (an FBA
     * reconcile) does not touch the merchant-fulfilled quantity, so it
     * queues nothing.
     *
     * @param  array<string, mixed>  $change
     */
    public static function stockChanged(mixed $product, mixed $variant = null, mixed $change = []): void
    {
        if (! $product instanceof Product) {
            return;
        }

        self::guard(function () use ($product, $variant, $change) {
            $connections = self::connected((int) $product->organization_id);

            if ($connections->isEmpty()) {
                return;
            }

            if ($variant instanceof ProductVariant) {
                self::queue($connections, [['variant', (int) $variant->id]]);

                return;
            }

            $subjects = [['product', (int) $product->id]];

            foreach (KitStock::kitsUsing((int) $product->organization_id, (int) $product->id) as $kitId) {
                $subjects[] = ['product', $kitId];
            }

            $change = is_array($change) ? $change : [];

            self::queue($connections->reject(fn (Connection $connection) => self::onlyOutsideScope($connection, $change)), $subjects);
        });
    }

    /**
     * eloquent.saved / eloquent.deleted on a core ProductComponent: queue
     * the kit whose component list changed, after the surrounding
     * transaction commits (core fires no hook for it).
     */
    public static function componentChanged(mixed $component): void
    {
        if (! $component instanceof ProductComponent || ! KitStock::supported()) {
            return;
        }

        DB::afterCommit(static function () use ($component): void {
            self::guard(function () use ($component) {
                $kit = Product::withoutGlobalScopes()->find($component->parent_product_id);

                if ($kit instanceof Product && KitStock::isKit($kit)) {
                    self::queue(self::connected((int) $kit->organization_id), [['product', (int) $kit->id]]);
                }
            });
        });
    }

    /**
     * eloquent.updated on a core Shipment: once it has left (shipped, in
     * transit, delivered) and it belongs to an imported Amazon order, queue
     * its confirmation to Amazon, after the surrounding transaction
     * commits.
     */
    public static function shipmentUpdated(mixed $shipment): void
    {
        if (! $shipment instanceof Shipment || ! $shipment->status->hasLeft()) {
            return;
        }

        $changed = $shipment->wasChanged('status') || $shipment->wasChanged('tracking_number');

        if (! $changed) {
            return;
        }

        DB::afterCommit(static function () use ($shipment): void {
            self::guard(fn () => app(ShipmentConfirmer::class)->track($shipment));
        });
    }

    /**
     * Forget the per-request connection cache (tests, long-running workers).
     */
    public static function flush(): void
    {
        self::$connections = [];
    }

    /**
     * Queue a quantity push of the items each connection maps.
     *
     * @param  Collection<int, Connection>  $connections
     * @param  array<int, array{0: string, 1: int}>  $subjects  [internal type, internal id]
     */
    private static function queue(Collection $connections, array $subjects): void
    {
        foreach ($connections as $connection) {
            $policy = SyncPolicy::for($connection);

            if (! $policy->pushesStock()) {
                continue;
            }

            $queued = false;

            foreach ($subjects as [$type, $id]) {
                if (! self::isMapped($connection, $type, $id)) {
                    continue;
                }

                app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject($type, $id), [], $policy->pushDelay());
                $queued = true;
            }

            if ($queued) {
                PushInventory::dispatch($connection->id)->delay(now()->addSeconds($policy->pushDelay()));
            }
        }
    }

    /**
     * @return Collection<int, Connection>
     */
    private static function connected(int $organizationId): Collection
    {
        if (app()->runningInConsole() || ! isset(self::$connections[$organizationId])) {
            // Workers and commands live long: always read fresh there.
            self::$connections[$organizationId] = Connection::query()
                ->forOrganization($organizationId)
                ->where('status', Connection::CONNECTED)
                ->get();
        }

        return self::$connections[$organizationId];
    }

    private static function isMapped(Connection $connection, string $type, int $id): bool
    {
        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', Listings::ENTITY)
            ->where('status', Mapping::MAPPED)
            ->where('internal_type', $type)
            ->where('internal_id', $id)
            ->exists();
    }

    /**
     * Whether every location the change touched is outside the MFN scope
     * (the FBA warehouse).
     *
     * @param  array<string, mixed>  $change
     */
    private static function onlyOutsideScope(Connection $connection, array $change): bool
    {
        $locations = array_map('intval', array_keys((array) ($change['locations'] ?? [])));

        if ($locations === []) {
            return false;
        }

        $outside = app(StockScope::class)->locationsOutsideScope($connection);

        return $outside !== [] && array_diff($locations, $outside) === [];
    }

    private static function guard(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $error) {
            Log::warning('Amazon plugin could not queue work', ['error' => $error->getMessage()]);
        }
    }
}
