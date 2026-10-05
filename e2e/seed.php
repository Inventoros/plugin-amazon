<?php

/**
 * Seeds the README screenshots: run from the Inventoros root after
 * `php artisan db:seed --class=E2ETestSeeder`, with the plugin active and
 * QUEUE_CONNECTION=sync.
 *
 *     php plugins/amazon/e2e/seed.php
 *
 * Connects a seller account served by the test suite's fake Amazon client
 * (the recorded fixtures in tests/Fixtures; nothing reaches Amazon), reads
 * listings and FBA inventory, confirms some mappings, imports orders and
 * ships one, so every page has realistic content: suggestions, unmatched
 * SKUs, imported orders, a pending order, a quantity push, a shipment
 * confirmation and one order waiting in the failed list. Safe to run again.
 */

declare(strict_types=1);

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shipping\ShipmentService;
use Illuminate\Contracts\Console\Kernel;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Inventoros\Plugins\Amazon\Tests\Fakes\FakeAmazonClient;
use Inventoros\Plugins\Amazon\Tests\Fakes\FakeClientFactory;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require $root.'/plugins/amazon/bootstrap.php';

config(['queue.default' => 'sync']);
App\Models\System\SystemSetting::set('installed', true, 'boolean');

$user = User::where('email', 'e2e-test@inventoros.test')->firstOrFail();
$organization = Organization::findOrFail($user->organization_id);
auth()->login($user);

$fake = new FakeAmazonClient;
app()->instance(ClientFactory::class, new FakeClientFactory($fake));

Connection::query()->where('organization_id', $organization->id)->delete();
Order::withoutGlobalScopes()->where('organization_id', $organization->id)->where('source', 'amazon')->get()->each(fn (Order $order) => $order->forceDelete());

$warehouse = static fn (string $code, string $name, int $priority = 0) => Warehouse::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => $code],
    ['name' => $name, 'is_active' => true, 'priority' => $priority],
);
$main = $warehouse('AMZ-MAIN', 'Main warehouse', 10);
$warehouse('AMZ-OVER', 'Overflow', 5);
$warehouse('AMZ-FBA', 'Amazon FBA', 0);

$bin = ProductLocation::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => 'AZ-A-01'],
    ['name' => 'Bin AZ-A-01', 'warehouse_id' => $main->id, 'is_active' => true],
);

$bolt = Product::withTrashed()->updateOrCreate(
    ['organization_id' => $organization->id, 'sku' => 'BOLT-1'],
    ['name' => 'Hex bolt', 'price' => 4, 'purchase_price' => 2, 'currency' => 'USD', 'stock' => 40, 'min_stock' => 5, 'is_active' => true, 'location_id' => $bin->id, 'deleted_at' => null],
);
ProductLocationStock::updateOrCreate(
    ['product_id' => $bolt->id, 'location_id' => $bin->id],
    ['organization_id' => $organization->id, 'quantity' => 40],
);

$tee = Product::withTrashed()->updateOrCreate(
    ['organization_id' => $organization->id, 'sku' => 'TEE'],
    ['name' => 'Trail T-shirt', 'price' => 15, 'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true, 'has_variants' => true, 'deleted_at' => null],
);
foreach (['S' => 12, 'M' => 9] as $size => $stock) {
    ProductVariant::withTrashed()->updateOrCreate(
        ['organization_id' => $organization->id, 'sku' => 'TEE-'.$size],
        ['product_id' => $tee->id, 'title' => $size, 'option_values' => ['Size' => $size], 'price' => 15, 'stock' => $stock, 'min_stock' => 0, 'is_active' => true, 'deleted_at' => null],
    );
}

$connection = Connection::create([
    'organization_id' => $organization->id,
    'acting_user_id' => $user->id,
    'name' => 'Amazon US',
    'shop_domain' => 'NA:A2FIXTURESELLER',
    'credentials' => ['client_id' => 'amzn1.application-oa2-client.screenshot', 'client_secret' => 'screenshot-only-secret', 'refresh_token' => 'Atzr|screenshot-only'],
    'status' => Connection::CONNECTED,
    'remote' => [
        'store_name' => 'www.amazon.com',
        'currency' => 'USD',
        'marketplaces' => [
            ['id' => 'ATVPDKIKX0DER', 'name' => 'Amazon.com', 'country' => 'US', 'currency' => 'USD', 'synced' => true],
            ['id' => 'A2EUQ1WTGCTBG2', 'name' => 'Amazon.ca', 'country' => 'CA', 'currency' => 'CAD', 'synced' => false],
        ],
    ],
    'settings' => array_merge(SyncPolicy::sanitize([
        'region' => 'NA',
        'seller_id' => 'A2FIXTURESELLER',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'orders_since' => '2026-01-01',
        'stock_warehouses' => [$main->id],
        'stock_buffer' => 2,
    ]), ['push_delay_seconds' => 0]),
    'last_tested_at' => now()->subHours(3),
    'last_success_at' => now(),
]);

RunSync::dispatch($connection->id, ['listings', 'fba'], 'initial', 'user', $user->id);

// Confirm the bolt and the small T-shirt; leave the medium as a suggestion to review.
$store = app(MappingStore::class);
foreach (['BOLT-1', 'TEE-S'] as $sku) {
    $store->mark($store->find($connection, 'listing', $sku), Mapping::MAPPED);
}
$store->link($store->find($connection, 'fba_listing', 'BOLT-1-FBA'), 'product', (int) $bolt->id, Mapping::MAPPED);

// The pending order has been paid since: it imports, but its T-shirt is not mapped yet.
$fake->updateOrder('113-1000002-1000002', ['status' => 'Unshipped', 'updated_at' => '2026-10-01T18:00:00Z']);

RunSync::dispatch($connection->id, ['inventory', 'orders'], 'initial', 'user', $user->id);

StockAdjustment::adjust($bolt->fresh(), 12, 'manual', 'Received from supplier', null, null, true, $user, $bin->id);

$order = Order::withoutGlobalScopes()->where('organization_id', $organization->id)->where('external_id', '113-1000001-1000001')->first();
if ($order !== null) {
    $shipments = app(ShipmentService::class);
    $shipment = $shipments->create($order, ['carrier' => 'manual', 'carrier_name' => 'UPS', 'service' => 'Ground', 'tracking_number' => '1Z999AA10123456784', 'warehouse_id' => $main->id], $user);
    $shipments->markShipped($shipment, $user);
}

echo json_encode(['connection' => $connection->id]).PHP_EOL;
