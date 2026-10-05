<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Plugin;
use App\Models\Role;
use App\Services\PluginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Support\Migrations;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Install, deactivate, re-activate and uninstall: the plugin's tables come
 * and go with it; core records it created (orders, stock movements) stay.
 */
final class LifecycleTest extends TestCase
{
    use AmazonWorld;

    private const TABLES = [
        'plg_amazon_connections',
        'plg_amazon_sync_runs',
        'plg_amazon_sync_logs',
        'plg_amazon_webhook_inbox',
        'plg_amazon_mappings',
        'plg_amazon_cursors',
        'plg_amazon_outbox',
        'plg_amazon_dead_letters',
        'plg_amazon_fba_snapshots',
        'plg_amazon_shipment_confirmations',
    ];

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'amazon')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $ran = DB::table('migrations')->where('migration', 'like', '%_plg_amazon_%')->pluck('migration');

        $this->assertCount(count(glob(Migrations::path().'/*.php')), $ran);
    }

    public function test_deactivating_keeps_the_data_and_reactivating_is_idempotent(): void
    {
        $this->setUpWorld();

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('amazon');

        $this->assertFalse((bool) Plugin::where('slug', 'amazon')->value('is_active'));
        $this->assertTrue(Schema::hasTable('plg_amazon_connections'));

        $plugins->activatePlugin('amazon');

        $connection = Connection::query()->sole();
        $this->assertSame('Acme on Amazon', $connection->name);
        $this->assertSame(self::REFRESH_TOKEN, $connection->credential('refresh_token'));
        $this->assertSame(count(glob(Migrations::path().'/*.php')), DB::table('migrations')->where('migration', 'like', '%_plg_amazon_%')->count());
    }

    public function test_uninstall_drops_only_the_plugin_tables_and_keeps_imported_orders_and_stock(): void
    {
        $this->setUpWorld();
        $this->mapCatalog();
        $this->importOrder('113-1000001-1000001');
        $order = $this->importedOrder('113-1000001-1000001');
        $this->ship($order);
        FbaSnapshot::query()->create([
            'organization_id' => $this->organization->id, 'connection_id' => $this->account->id, 'marketplace_id' => self::US,
            'seller_sku' => 'BOLT-1-FBA', 'fulfillable' => 3, 'captured_at' => now(),
        ]);
        $ledger = StockAdjustment::query()->count();

        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::VIEW, Permissions::MANAGE]]);

        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_amazon_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%_plg_amazon_%')->count());
        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);

        $this->assertNotNull(Order::withoutGlobalScopes()->find($order->id), 'imported orders are core records and stay');
        $this->assertSame('amazon:'.self::SELLER_ID.':113-1000001-1000001', $order->fresh()->external_reference);
        $this->assertSame(1, DB::table('shipments')->where('order_id', $order->id)->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame($ledger, StockAdjustment::query()->count());
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_amazon_connections'));
    }

    public function test_reinstalling_after_uninstall_starts_clean(): void
    {
        $this->runUninstallHook();

        Migrations::run();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_the_migrations_path_points_at_the_plugin(): void
    {
        $this->assertDirectoryExists(Migrations::path());
        $this->assertCount(3, glob(Migrations::path().'/*_plg_amazon_*.php'));
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
