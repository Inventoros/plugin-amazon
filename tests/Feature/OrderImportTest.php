<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use Inventoros\Plugins\Amazon\Jobs\ImportOrder;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Sync\CursorStore;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Merchant-fulfilled orders become Inventoros orders exactly once, through
 * core's OrderService: Pending waits (no payment, no buyer details),
 * Unshipped imports, Canceled restocks once, FBA orders never import, and
 * buyer details come only through a Restricted Data Token.
 */
final class OrderImportTest extends TestCase
{
    use AmazonWorld;

    private const UNSHIPPED = '113-1000001-1000001';

    private const PENDING = '113-1000002-1000002';

    private const CANCELED = '113-1000003-1000003';

    private const SHIPPED = '113-1000004-1000004';

    private const FBA = '114-2000005-2000005';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    public function test_an_unshipped_order_is_imported_through_core_with_its_stock_taken(): void
    {
        $this->assertSame('created', $this->importOrder(self::UNSHIPPED));

        $order = $this->importedOrder(self::UNSHIPPED);
        $this->assertNotNull($order);
        $this->assertSame('amazon', $order->source);
        $this->assertSame('amazon:'.self::SELLER_ID.':'.self::UNSHIPPED, $order->external_reference);
        $this->assertSame('Amazon customer', $order->customer_name, 'no buyer details without a Restricted Data Token');
        $this->assertNull($order->customer_email);
        $this->assertSame('USD', $order->currency);
        $this->assertSame(OrderStatus::PENDING, $order->status);
        $this->assertSame(self::UNSHIPPED, $order->metadata['amazon']['order_id']);
        $this->assertFalse($order->metadata['amazon']['buyer_details']);

        $lines = $order->items()->orderBy('id')->get();
        $this->assertCount(2, $lines);
        $this->assertSame($this->bolt->id, $lines[0]->product_id);
        $this->assertSame(2, (int) $lines[0]->quantity);
        $this->assertSame('4.00', number_format((float) $lines[0]->unit_price, 2), 'ItemPrice is per line; the unit price is divided');
        $this->assertSame($this->teeS->id, $lines[1]->product_variant_id);

        // Stock through core: ledger rows, bins and totals agree.
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(8, $this->binTotal($this->bolt));
        $this->assertSame(4, $this->teeS->fresh()->stock);
        $this->assertSame(2, StockAdjustment::query()->where('reference_id', $order->id)->count());

        // The mapping remembers which Inventoros line is which Amazon item (for confirmations).
        $items = $this->mapping('order', self::UNSHIPPED)->meta('items');
        $this->assertEquals([
            ['order_item_id' => $lines[0]->id, 'amazon_order_item_id' => '52986411826454', 'sku' => 'BOLT-1', 'quantity' => 2],
            ['order_item_id' => $lines[1]->id, 'amazon_order_item_id' => '52986411826455', 'sku' => 'TEE-S', 'quantity' => 1],
        ], $items);
    }

    public function test_importing_the_same_order_again_changes_nothing(): void
    {
        $this->importOrder(self::UNSHIPPED);
        $ledger = StockAdjustment::query()->count();

        $this->assertSame('unchanged', $this->importOrder(self::UNSHIPPED));
        dispatch(new ImportOrder($this->account->id, self::UNSHIPPED));

        $this->assertSame(1, Order::withoutGlobalScopes()->where('external_id', self::UNSHIPPED)->count());
        $this->assertSame($ledger, StockAdjustment::query()->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
    }

    public function test_an_order_already_in_core_under_its_reference_is_linked_not_duplicated(): void
    {
        $this->importOrder(self::UNSHIPPED);
        $order = $this->importedOrder(self::UNSHIPPED);

        // The mapping was lost (say, a restore): the reference still finds the order.
        Mapping::query()->where('entity', 'order')->delete();

        $this->assertSame('unchanged', $this->importOrder(self::UNSHIPPED));
        $this->assertSame($order->id, $this->mapping('order', self::UNSHIPPED)->internal_id);
        $this->assertSame(1, Order::withoutGlobalScopes()->where('external_id', self::UNSHIPPED)->count());
    }

    public function test_a_pending_order_waits_and_imports_once_amazon_moves_it_to_unshipped(): void
    {
        $this->assertSame('skipped', $this->importOrder(self::PENDING));
        $this->assertNull($this->importedOrder(self::PENDING));
        $this->assertSame(4, $this->teeM->fresh()->stock, 'nothing is taken from stock for a Pending order');
        $this->assertSame(0, $this->amazon->callsTo('orderItems'), 'no item read for an order that waits');

        $mapping = $this->mapping('order', self::PENDING);
        $this->assertSame(Mapping::IGNORED, $mapping->status);
        $this->assertSame('status', $mapping->meta('ignored_reason'));

        $this->amazon->updateOrder(self::PENDING, ['status' => 'Unshipped', 'updated_at' => '2026-10-01T18:00:00Z']);

        $this->assertSame('created', $this->importOrder(self::PENDING));
        $this->assertNotNull($this->importedOrder(self::PENDING));
        $this->assertSame(3, $this->teeM->fresh()->stock);
        $this->assertSame(Mapping::MAPPED, $this->mapping('order', self::PENDING)->status);
    }

    public function test_cancelling_an_imported_order_restocks_it_exactly_once(): void
    {
        $this->importOrder(self::UNSHIPPED);
        $this->assertSame(8, $this->bolt->fresh()->stock);

        $this->amazon->updateOrder(self::UNSHIPPED, ['status' => 'Canceled', 'updated_at' => '2026-10-01T20:00:00Z']);

        $this->assertSame('cancelled', $this->importOrder(self::UNSHIPPED));
        $order = $this->importedOrder(self::UNSHIPPED);
        $this->assertSame(OrderStatus::CANCELLED, $order->status);
        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(10, $this->binTotal($this->bolt));
        $this->assertSame(5, $this->teeS->fresh()->stock);

        // The same cancellation read again (overlapping sync windows) restocks nothing more.
        $this->assertSame('unchanged', $this->importOrder(self::UNSHIPPED));
        $this->amazon->updateOrder(self::UNSHIPPED, ['updated_at' => '2026-10-01T21:00:00Z']);
        $this->assertSame('unchanged', $this->importOrder(self::UNSHIPPED));
        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(5, $this->teeS->fresh()->stock);

        // The restock ledger rows name the connection's user (no one was signed in).
        $restock = StockAdjustment::query()->where('reference_id', $order->id)->where('adjustment_quantity', '>', 0)->get();
        $this->assertNotEmpty($restock);
        $this->assertTrue($restock->every(fn ($row) => (int) $row->user_id === $this->admin->id));
        $this->assertNull(auth()->user(), 'the plugin never signs a user in');
    }

    public function test_an_order_canceled_before_import_is_never_imported(): void
    {
        $this->assertSame('skipped', $this->importOrder(self::CANCELED));
        $this->assertNull($this->importedOrder(self::CANCELED));
        $this->assertSame('cancelled', $this->mapping('order', self::CANCELED)->meta('ignored_reason'));
    }

    public function test_fba_orders_are_never_imported(): void
    {
        $this->assertSame('skipped', $this->importOrder(self::FBA));

        $this->assertNull($this->importedOrder(self::FBA));
        $this->assertSame('fba', $this->mapping('order', self::FBA)->meta('ignored_reason'));
        $this->assertSame(0, $this->amazon->callsTo('orderItems'));
        $this->assertSame(10, $this->bolt->fresh()->stock);
    }

    public function test_an_older_update_never_undoes_a_newer_one(): void
    {
        $this->importOrder(self::UNSHIPPED);
        $this->amazon->updateOrder(self::UNSHIPPED, ['status' => 'Canceled', 'updated_at' => '2026-10-01T09:00:00Z']);

        $this->assertSame('stale', $this->importOrder(self::UNSHIPPED));
        $this->assertSame(OrderStatus::PENDING, $this->importedOrder(self::UNSHIPPED)->status);
        $this->assertSame(8, $this->bolt->fresh()->stock);
    }

    public function test_an_unmapped_seller_sku_stops_the_order_and_names_the_sku(): void
    {
        $this->amazon->updateOrder('113-1000006-1000006', ['status' => 'Unshipped', 'created_at' => '2026-10-01T10:00:00Z', 'updated_at' => '2026-10-01T10:00:00Z', 'currency' => 'USD']);

        try {
            $this->importOrder('113-1000006-1000006');
            $this->fail('expected a permanent error');
        } catch (PermanentError $error) {
            $this->assertStringContainsString('WASH-1', $error->getMessage());
            $this->assertStringContainsString('not mapped', $error->getMessage());
        }

        $this->assertNull($this->importedOrder('113-1000006-1000006'));
    }

    public function test_buyer_details_come_through_a_restricted_data_token_when_allowed(): void
    {
        $this->configure(['request_pii' => true]);
        $this->amazon->buyers[self::UNSHIPPED] = ['customer_name' => 'Jordan Rivers', 'email' => '0x9fixturebuyer@marketplace.amazon.com', 'address' => "410 Terry Ave N\nSeattle WA 98109\nUS"];

        $this->importOrder(self::UNSHIPPED);

        $order = $this->importedOrder(self::UNSHIPPED);
        $this->assertSame('Jordan Rivers', $order->customer_name);
        $this->assertSame('0x9fixturebuyer@marketplace.amazon.com', $order->customer_email);
        $this->assertStringContainsString('410 Terry Ave N', (string) $order->customer_address);
        $this->assertSame(1, $this->amazon->callsTo('buyerDetails'));
    }

    public function test_an_order_imports_without_buyer_details_when_amazon_refuses_the_token(): void
    {
        $this->configure(['request_pii' => true]);
        $this->amazon->denyBuyerDetails = true;

        $this->assertSame('created', $this->importOrder(self::UNSHIPPED));

        $this->assertSame('Amazon customer', $this->importedOrder(self::UNSHIPPED)->customer_name);
        $this->assertTrue(SyncLog::query()->where('action', 'buyer_details')->where('level', 'warning')->exists());
    }

    public function test_buyer_details_are_not_requested_unless_turned_on(): void
    {
        $this->importOrder(self::UNSHIPPED);

        $this->assertSame(0, $this->amazon->callsTo('buyerDetails'));
    }

    public function test_the_order_sync_pages_imports_skips_and_advances_its_cursor(): void
    {
        $this->amazon->orderItems[self::SHIPPED] ??= [];

        dispatch(new RunSync($this->account->id, ['orders'], 'initial', 'user'));

        $this->assertNotNull($this->importedOrder(self::UNSHIPPED));
        $this->assertNotNull($this->importedOrder(self::SHIPPED), 'an order shipped outside Inventoros still takes its stock');
        $this->assertNull($this->importedOrder(self::PENDING));
        $this->assertNull($this->importedOrder(self::CANCELED));
        $this->assertNull($this->importedOrder(self::FBA));
        $this->assertSame(7, $this->bolt->fresh()->stock);

        $calls = collect($this->amazon->calls)->where(0, 'orders')->values();
        $this->assertCount(2, $calls, 'two pages, by NextToken');
        $this->assertNull($calls[0][1][0], 'an initial sync reads by creation date');
        $this->assertSame('2026-01-01T00:00:00Z', $calls[0][1][1]);
        $this->assertSame('2YgYW55IGNhcm5hbCBwbGVhc3VyZS4=', $calls[1][1][2]);

        $cursor = app(CursorStore::class)->position($this->account, 'orders');
        $this->assertSame('2026-10-02T10:00:00+00:00', $cursor->toIso8601String());

        $run = SyncRun::query()->where('resource', 'orders')->latest('id')->first();
        $this->assertSame(SyncRun::SUCCEEDED, $run->status);
        $this->assertSame(5, $run->processed);
        $this->assertSame(2, $run->created);
    }

    public function test_incremental_syncs_read_orders_updated_since_the_cursor(): void
    {
        app(CursorStore::class)->advance($this->account, 'orders', null, \Illuminate\Support\Carbon::parse('2026-10-02T10:00:00Z'));

        dispatch(new RunSync($this->account->id, ['orders'], 'incremental', 'schedule'));

        $first = collect($this->amazon->calls)->where(0, 'orders')->first();
        $this->assertSame('2026-10-02T09:55:00Z', $first[1][0], 'LastUpdatedAfter: the cursor less five minutes of overlap');
        $this->assertNull($first[1][1]);
    }

    public function test_an_order_that_fails_is_dead_lettered_once_and_the_rest_of_the_run_continues(): void
    {
        $this->amazon->orderPages[0][0][] = $this->amazon->updateOrder('113-1000006-1000006', [
            'status' => 'Unshipped', 'created_at' => '2026-10-01T10:00:00Z', 'updated_at' => '2026-10-01T10:00:00Z', 'currency' => 'USD',
        ]);

        dispatch(new RunSync($this->account->id, ['orders'], 'initial', 'user'));
        dispatch(new RunSync($this->account->id, ['orders'], 'manual', 'user'));

        $this->assertNotNull($this->importedOrder(self::UNSHIPPED));
        $letters = DeadLetter::query()->where('kind', 'import_order')->get();
        $this->assertCount(1, $letters, 'one failed item per order, however often it is re-read');
        $this->assertSame('order 113-1000006-1000006', $letters[0]->reference);
        $this->assertSame(SyncRun::PARTIAL, SyncRun::query()->where('resource', 'orders')->oldest('id')->first()->status);

        // Map the SKU, retry from the failed list: the order imports.
        $washer = $this->product('WASH-1', 'Washer', 20, $this->binA);
        $this->mapping('listing', 'WASH-1')->forceFill(['internal_type' => 'product', 'internal_id' => $washer->id, 'status' => Mapping::MAPPED])->save();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.failed.retry', $letters[0]))->assertSessionHasNoErrors();

        $this->assertNotNull($this->importedOrder('113-1000006-1000006'));
        $this->assertSame(19, $washer->fresh()->stock);
    }

    public function test_not_enough_stock_is_a_permanent_error_naming_the_order(): void
    {
        $this->bolt->forceFill(['stock' => 1])->save();
        \App\Models\Inventory\ProductLocationStock::query()->where('product_id', $this->bolt->id)->update(['quantity' => 1]);

        $this->expectException(PermanentError::class);
        $this->expectExceptionMessage(self::UNSHIPPED);

        $this->importOrder(self::UNSHIPPED);
    }

    public function test_order_import_can_be_turned_off(): void
    {
        $this->configure(['import_orders' => false]);

        dispatch(new RunSync($this->account->id, ['orders'], 'initial', 'user'));

        $this->assertSame(0, $this->amazon->callsTo('orders'));
        $this->assertSame(0, Order::withoutGlobalScopes()->where('source', OrderImporter::SOURCE)->count());
    }
}
