<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Concerns;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Order\Order;
use App\Models\Role;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shipping\ShipmentService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;

/**
 * A small seller for the sync tests, matching the recorded SP-API
 * fixtures: two warehouses with a bin each plus a warehouse kept for
 * Amazon FBA, a product BOLT-1 (10 in bin A-01) and a T-shirt sold by
 * variant (TEE-S 5, TEE-M 4).
 *
 * Amazon listings (seller SKUs): BOLT-1, TEE-S, TEE-M (merchant-fulfilled),
 * BOLT-1-FBA (fulfilled by Amazon), WASH-1 (merchant-fulfilled, not in
 * Inventoros) and AMZ-BOLT (a second seller SKU for the bolt).
 */
trait AmazonWorld
{
    protected Warehouse $main;

    protected Warehouse $annex;

    protected Warehouse $fbaWarehouse;

    protected ProductLocation $binA;

    protected ProductLocation $annexBin;

    protected ProductLocation $fbaBin;

    protected Product $bolt;

    protected Product $tee;

    protected ProductVariant $teeS;

    protected ProductVariant $teeM;

    protected Connection $account;

    protected const SELLER_ID = 'A2FIXTURESELLER';

    protected const CLIENT_ID = 'amzn1.application-oa2-client.0f1e2d3c4b5a69788796a5b4c3d2e1f0';

    protected const CLIENT_SECRET = 'amzn1.oa2-cs.v1.9f8e7d6c5b4a39281706f5e4d3c2b1a09f8e7d6c5b4a39281706f5e4d3c2b1a0';

    protected const REFRESH_TOKEN = 'Atzr|IwEBIFixtureRefreshToken000000000000000000000000000000000000000000000000000000000000';

    protected const US = 'ATVPDKIKX0DER';

    protected function setUpWorld(): void
    {
        Mail::fake();
        Notification::fake();

        $this->main = $this->warehouse('Main');
        $this->annex = $this->warehouse('Annex');
        $this->fbaWarehouse = $this->warehouse('Amazon FBA');
        $this->binA = $this->bin('A-01', $this->main);
        $this->annexBin = $this->bin('X-01', $this->annex);
        $this->fbaBin = $this->bin('FBA', $this->fbaWarehouse);

        $this->bolt = $this->product('BOLT-1', 'Hex bolt', 10, $this->binA);

        $this->tee = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEE',
            'name' => 'T-shirt',
            'price' => 15,
            'currency' => 'USD',
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
            'has_variants' => true,
        ]);
        $this->teeS = $this->variant($this->tee, 'TEE-S', 'S', 5);
        $this->teeM = $this->variant($this->tee, 'TEE-M', 'M', 4);

        $this->account = $this->connect();
    }

    protected function warehouse(string $name, ?Organization $organization = null): Warehouse
    {
        return Warehouse::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => $name,
            'code' => strtoupper(substr(str_replace(' ', '', $name), 0, 3)).'-'.bin2hex(random_bytes(2)),
            'is_active' => true,
        ]);
    }

    protected function bin(string $code, Warehouse $warehouse): ProductLocation
    {
        return ProductLocation::create([
            'organization_id' => $warehouse->organization_id,
            'name' => 'Bin '.$code,
            'code' => $code.'-'.bin2hex(random_bytes(2)),
            'warehouse_id' => $warehouse->id,
            'is_active' => true,
        ]);
    }

    protected function product(string $sku, string $name, int $stock, ?ProductLocation $bin = null, ?Organization $organization = null): Product
    {
        $product = Product::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'sku' => $sku,
            'name' => $name,
            'price' => 4,
            'purchase_price' => 2,
            'currency' => 'USD',
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
            'location_id' => $bin?->id,
        ]);

        if ($bin !== null && $stock > 0) {
            ProductLocationStock::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $bin->id,
                'quantity' => $stock,
            ]);
        }

        return $product;
    }

    protected function variant(Product $product, string $sku, string $size, int $stock): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id,
            'organization_id' => $product->organization_id,
            'sku' => $sku,
            'title' => $size,
            'option_values' => ['Size' => $size],
            'price' => 15,
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * A tested, connected seller account (no Amazon call: as if TestConnection passed).
     *
     * @param  array<string, mixed>  $settings
     */
    protected function connect(array $settings = [], ?Organization $organization = null, ?User $actor = null, string $sellerId = self::SELLER_ID): Connection
    {
        $organization ??= $this->organization;
        $input = $settings + [
            'region' => 'NA',
            'seller_id' => $sellerId,
            'marketplace_ids' => [self::US],
            'orders_since' => '2026-01-01',
        ];

        return Connection::create([
            'organization_id' => $organization->id,
            'acting_user_id' => ($actor ?? $this->admin)->id,
            'name' => 'Acme on Amazon',
            'shop_domain' => 'NA:'.$sellerId,
            'credentials' => ['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET, 'refresh_token' => self::REFRESH_TOKEN],
            'status' => Connection::CONNECTED,
            'remote' => ['store_name' => 'www.amazon.com', 'currency' => 'USD', 'marketplaces' => [['id' => self::US, 'name' => 'Amazon.com', 'country' => 'US', 'currency' => 'USD', 'synced' => true]]],
            'settings' => array_merge(SyncPolicy::sanitize($input), ['push_delay_seconds' => $settings['push_delay_seconds'] ?? 0]),
            'last_success_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function configure(array $settings, ?Connection $connection = null): void
    {
        $connection ??= $this->account;
        $connection->forceFill(['settings' => array_merge($connection->settings ?? [], $settings)])->save();
        $connection->refresh();
    }

    /**
     * Ingest the recorded listings and confirm every SKU suggestion
     * (BOLT-1, TEE-S, TEE-M).
     */
    protected function mapCatalog(?Connection $connection = null): void
    {
        $connection ??= $this->account;
        $run = app(SyncRecorder::class)->start($connection, 'initial', 'listings', 'user');
        $client = $this->clients->accounts[$connection->id] ?? $this->amazon;

        foreach ($client->listingPages as [$items]) {
            foreach ($items as $listing) {
                app(Listings::class)->ingest($connection, $listing, $run);
            }
        }

        Mapping::query()->where('connection_id', $connection->id)->where('status', Mapping::SUGGESTED)->update(['status' => Mapping::MAPPED]);
    }

    /**
     * Link the FBA seller SKU BOLT-1-FBA to the bolt (as a person would on the Mappings page).
     */
    protected function mapFbaBolt(?Connection $connection = null): Mapping
    {
        $connection ??= $this->account;
        $mapping = $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA', $connection);

        $mapping->forceFill(['internal_type' => 'product', 'internal_id' => $this->bolt->id, 'status' => Mapping::MAPPED])->save();

        return $mapping;
    }

    protected function mapping(string $entity, string $externalId, ?Connection $connection = null): ?Mapping
    {
        return Mapping::query()
            ->where('connection_id', ($connection ?? $this->account)->id)
            ->where('entity', $entity)
            ->where('external_id', $externalId)
            ->first();
    }

    /**
     * Import one recorded order as the order sync would.
     */
    protected function importOrder(string $amazonOrderId, ?Connection $connection = null): string
    {
        $connection ??= $this->account;
        $client = $this->clients->accounts[$connection->id] ?? $this->amazon;

        return app(OrderImporter::class)->import($connection, $client->orders[$amazonOrderId], null, $client);
    }

    protected function importedOrder(string $amazonOrderId, ?Organization $organization = null): ?Order
    {
        return Order::withoutGlobalScopes()
            ->where('organization_id', ($organization ?? $this->organization)->id)
            ->where('external_id', $amazonOrderId)
            ->first();
    }

    /**
     * Ship every line of an order through core's ShipmentService, as a user would.
     */
    protected function ship(Order $order, ?string $tracking = '1Z999AA10123456784', string $carrierName = 'UPS', ?array $items = null): Shipment
    {
        $service = app(ShipmentService::class);
        $shipment = $service->create($order->fresh(), array_filter([
            'carrier' => 'manual',
            'carrier_name' => $carrierName,
            'service' => 'Ground',
            'tracking_number' => $tracking,
            'warehouse_id' => $this->main->id,
            'items' => $items,
        ], fn ($value) => $value !== null), $this->admin);

        return $service->markShipped($shipment, $this->admin);
    }

    /**
     * A member holding exactly these permissions (through a custom role).
     *
     * @param  array<int, string>  $permissions
     */
    protected function worker(array $permissions, ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $user = $this->makeUser($organization, 'member');
        $role = Role::create([
            'slug' => 'worker-'.bin2hex(random_bytes(3)),
            'name' => 'Worker',
            'is_system' => false,
            'organization_id' => $organization->id,
            'permissions' => $permissions,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }

    /**
     * Every bin quantity of a product, summed.
     */
    protected function binTotal(Product $product): int
    {
        return (int) ProductLocationStock::query()->where('product_id', $product->id)->sum('quantity');
    }

    protected function binQuantity(Product $product, ProductLocation $bin): int
    {
        return (int) ProductLocationStock::query()->where('product_id', $product->id)->where('location_id', $bin->id)->value('quantity');
    }
}
