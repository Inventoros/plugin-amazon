<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Sync\FbaInventory;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\StockScope;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Fulfillment by Amazon stock is Amazon's: it is shown, never mixed into
 * Inventoros stock, and only kept in a dedicated warehouse when the user
 * opts in (through core's audited adjustments).
 */
final class FbaTest extends TestCase
{
    use AmazonWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
        $this->mapFbaBolt();
    }

    private function reconcileInto(): void
    {
        $this->configure(['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id]);
    }

    public function test_fba_summaries_are_stored_for_display(): void
    {
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $bolt = FbaSnapshot::query()->where('seller_sku', 'BOLT-1-FBA')->sole();
        $this->assertSame(12, $bolt->fulfillable);
        $this->assertSame(6, $bolt->inbound());
        $this->assertSame(2, $bolt->reserved);
        $this->assertSame(1, $bolt->unfulfillable);
        $this->assertSame('X00FIXB0LT', $bolt->fn_sku);

        $totals = FbaInventory::totals($this->account);
        $this->assertSame(2, $totals['skus']);
        $this->assertSame(52, $totals['fulfillable']);
    }

    public function test_reading_fba_again_replaces_the_snapshot(): void
    {
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        $this->amazon->fbaPages[0][0][0]['fulfillable'] = 9;
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(2, FbaSnapshot::query()->count());
        $this->assertSame(9, FbaSnapshot::query()->where('seller_sku', 'BOLT-1-FBA')->value('fulfillable'));
    }

    public function test_in_display_mode_fba_never_changes_inventoros_stock(): void
    {
        $ledger = StockAdjustment::query()->count();

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(10, $this->binTotal($this->bolt));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->fbaBin));
        $this->assertSame($ledger, StockAdjustment::query()->count());
        $this->assertSame([], $this->amazon->patches, 'nothing pushed either');
    }

    public function test_an_fba_sku_nobody_has_seen_is_listed_for_review(): void
    {
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $gadget = $this->mapping(Listings::FBA_ENTITY, 'GADGET-FBA');
        $this->assertNotNull($gadget);
        $this->assertSame(Mapping::UNMATCHED, $gadget->status);
        $this->assertFalse($gadget->meta('mfn'));
    }

    public function test_the_same_product_can_have_a_merchant_and_an_fba_seller_sku(): void
    {
        $this->assertSame($this->bolt->id, $this->mapping(Listings::ENTITY, 'BOLT-1')->internal_id);
        $this->assertSame($this->bolt->id, $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA')->internal_id);
    }

    public function test_reconciling_keeps_the_dedicated_warehouse_at_amazons_fulfillable_quantity(): void
    {
        $this->reconcileInto();

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(12, $this->binQuantity($this->bolt, $this->fbaBin));
        $this->assertSame(22, $this->bolt->fresh()->stock);
        $this->assertSame(22, $this->binTotal($this->bolt), 'SUM(bins) equals stock');
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA), 'the merchant bins are untouched');

        $adjustment = StockAdjustment::query()->where('reason', FbaInventory::REASON)->sole();
        $this->assertSame(12, (int) $adjustment->adjustment_quantity);
        $this->assertSame($this->admin->id, (int) $adjustment->user_id);
        $this->assertSame($this->fbaBin->id, (int) $adjustment->location_id);

        // Amazon sold some: the warehouse follows down, once.
        $this->amazon->fbaPages[0][0][0]['fulfillable'] = 8;
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(8, $this->binQuantity($this->bolt, $this->fbaBin));
        $this->assertSame(18, $this->bolt->fresh()->stock);
        $this->assertSame(2, StockAdjustment::query()->where('reason', FbaInventory::REASON)->count(), 'a repeat read changes nothing');
    }

    public function test_fba_stock_is_never_offered_as_merchant_fulfilled_stock(): void
    {
        $this->reconcileInto();
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(10, app(StockScope::class)->quantity($this->account->fresh(), 'product', $this->bolt->id));
        $this->assertSame([], $this->amazon->patches, 'a reconcile alone pushes nothing');
        $this->assertSame(0, OutboxEntry::query()->count());

        StockAdjustment::adjust($this->bolt->fresh(), -2, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(8, $this->amazon->lastQuantity('BOLT-1'), '20 on hand, 12 of them at Amazon');
    }

    public function test_the_fba_warehouse_is_excluded_even_from_a_chosen_stock_scope(): void
    {
        $this->reconcileInto();
        $this->configure(['stock_warehouses' => [$this->main->id, $this->fbaWarehouse->id]]);
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(10, app(StockScope::class)->quantity($this->account->fresh(), 'product', $this->bolt->id));
    }

    public function test_a_merchant_fulfilled_order_never_takes_units_from_the_fba_warehouse(): void
    {
        $this->reconcileInto();
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        // Core draws order units by warehouse priority: make the FBA warehouse first.
        $this->fbaWarehouse->forceFill(['priority' => 100])->save();

        $this->importOrder('113-1000001-1000001');

        $this->assertSame(20, $this->bolt->fresh()->stock, 'two sold');
        $this->assertSame(12, $this->binQuantity($this->bolt, $this->fbaBin), 'the FBA warehouse still holds what Amazon holds');
        $this->assertSame(8, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(20, $this->binTotal($this->bolt));

        // The next FBA read finds nothing to correct.
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        $this->assertSame(1, StockAdjustment::query()->where('reason', FbaInventory::REASON)->count());
    }

    public function test_variant_fba_listings_are_shown_but_never_reconciled(): void
    {
        $this->reconcileInto();
        $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA')->forceFill(['internal_type' => 'variant', 'internal_id' => $this->teeS->id])->save();

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(5, $this->teeS->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->where('reason', FbaInventory::REASON)->count());
        $this->assertNotNull(FbaSnapshot::query()->where('seller_sku', 'BOLT-1-FBA')->first());
    }

    public function test_fba_is_not_read_when_turned_off(): void
    {
        $this->configure(['fba_mode' => 'off']);

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(0, $this->amazon->callsTo('fbaInventory'));
        $this->assertSame(0, FbaSnapshot::query()->count());
    }

    public function test_the_settings_refuse_an_fba_warehouse_that_is_part_of_merchant_stock(): void
    {
        $base = $this->settingsPayload();

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.connections.update', $this->account), $base + ['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->main->id, 'stock_warehouses' => [$this->main->id]])
            ->assertSessionHasErrors('fba_warehouse_id');

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.connections.update', $this->account), $base + ['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->main->id, 'order_warehouse_id' => $this->main->id])
            ->assertSessionHasErrors('fba_warehouse_id');

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.connections.update', $this->account), $base + ['fba_mode' => 'reconcile'])
            ->assertSessionHasErrors('fba_warehouse_id');

        $this->assertSame('display', $this->account->fresh()->settings['fba_mode']);

        Queue::fake([PushInventory::class]);
        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.connections.update', $this->account), $base + ['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('reconcile', $this->account->fresh()->settings['fba_mode']);
        Queue::assertPushed(PushInventory::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(): array
    {
        return [
            'name' => 'Acme on Amazon',
            'marketplace_ids' => [self::US],
            'push_stock' => true,
            'import_orders' => true,
        ];
    }
}
