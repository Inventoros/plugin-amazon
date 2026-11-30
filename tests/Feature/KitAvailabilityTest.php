<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\StockAdjustment;
use App\Services\Inventory\KitSaleService;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\StockScope;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * On cores that sell kits from their components, a kit mapped to a
 * merchant-fulfilled listing shows how many its components can make,
 * follows its components' stock and reservations, and an order for it takes
 * the components.
 *
 * The recorded listing BOLT-1 is mapped to a kit of 2 x Part A (7 on hand)
 * and 1 x Part B (20 on hand): 3 kits.
 */
final class KitAvailabilityTest extends TestCase
{
    use AmazonWorld;

    /** A recorded merchant-fulfilled order: 2 x BOLT-1 and 1 x TEE-S. */
    private const ORDER = '113-1000001-1000001';

    private Product $partA;

    private Product $partB;

    private Product $kit;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(KitSaleService::class)) {
            $this->markTestSkipped('This Inventoros release sells kits from their own stock.');
        }

        $this->setUpWorld();
        $this->mapCatalog();

        $this->partA = $this->product('PART-A', 'Part A', 7, $this->binA);
        $this->partB = $this->product('PART-B', 'Part B', 20, $this->binA);
        $this->kit = $this->kitOf('KIT-1', [[$this->partA, 2], [$this->partB, 1]]);
        $this->mapTo(Listings::ENTITY, 'BOLT-1', $this->kit);
    }

    /**
     * @param  array<int, array{0: Product, 1: int}>  $components
     */
    private function kitOf(string $sku, array $components): Product
    {
        $kit = $this->product($sku, $sku, 0);
        $kit->forceFill(['type' => 'kit'])->save();

        foreach ($components as $i => [$component, $quantity]) {
            ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $component->id, 'quantity' => $quantity, 'sort_order' => $i]);
        }

        return $kit;
    }

    private function mapTo(string $entity, string $sku, Product $product): void
    {
        $this->mapping($entity, $sku)->forceFill(['internal_type' => 'product', 'internal_id' => $product->id, 'status' => Mapping::MAPPED])->save();
    }

    private function adjust(Product $product, int $by, ?int $locationId = null): void
    {
        StockAdjustment::adjust($product->fresh(), $by, 'manual', 'test', null, null, true, $this->admin, $locationId ?? $this->binA->id);
    }

    private function quantity(): ?int
    {
        return app(StockScope::class)->quantity($this->account->fresh(), 'product', $this->kit->id);
    }

    private function reserve(Product $product, int $quantity, ?int $locationId = null): void
    {
        app(StockReservationService::class)->reserve($product->fresh(), null, $quantity, 'shop', 'CART-1', $locationId);
    }

    private function bomRow(Product $component): ProductComponent
    {
        return ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $component->id)->sole();
    }

    public function test_a_component_stock_change_pushes_how_many_kits_can_be_made(): void
    {
        $this->adjust($this->partA, -1);

        $this->assertSame([['sku' => 'BOLT-1', 'product_type' => 'HARDWARE', 'quantity' => 3]], $this->amazon->patches, '6 of Part A make 3 kits');
    }

    public function test_the_kits_own_stock_is_never_pushed(): void
    {
        $this->adjust($this->kit, 50);

        $this->assertSame(3, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_reserving_and_releasing_a_component_moves_the_pushed_kit_count(): void
    {
        $this->reserve($this->partB, 19);
        $this->assertSame(1, $this->amazon->lastQuantity('BOLT-1'));

        app(StockReservationService::class)->release('shop', 'CART-1', $this->organization->id);
        $this->assertSame(3, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_the_buffer_is_held_back_from_the_kit_count(): void
    {
        $this->configure(['stock_buffer' => 2]);

        $this->adjust($this->partA, -1);
        $this->assertSame(1, $this->amazon->lastQuantity('BOLT-1'));

        $this->adjust($this->partA, -4);
        $this->assertSame(0, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_a_kit_counts_only_its_components_free_stock_in_the_chosen_warehouses(): void
    {
        $this->configure(['stock_warehouses' => [$this->main->id]]);

        $this->adjust($this->partA, 10, $this->annexBin->id);
        $this->assertSame(3, $this->amazon->lastQuantity('BOLT-1'), 'only the Main bin counts');

        $this->reserve($this->partA, 4, $this->binA->id);
        $this->assertSame(1, $this->amazon->lastQuantity('BOLT-1'), '3 of Part A are free in Main');

        $this->configure(['stock_warehouses' => []]);
        $this->assertSame(6, $this->quantity(), 'all warehouses: 13 of Part A are free');
    }

    public function test_components_at_amazon_never_count_towards_the_merchant_kit_count(): void
    {
        $this->configure(['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id]);

        $this->adjust($this->partA, 100, $this->fbaBin->id);
        $this->assertSame([], $this->amazon->patches, 'a change in the FBA warehouse alone pushes nothing');
        $this->assertSame(3, $this->quantity());

        $this->reserve($this->partA, 4);
        $this->assertSame(1, $this->quantity(), 'FBA units cannot cover a reservation');

        $this->configure(['stock_warehouses' => [$this->main->id]]);
        $this->assertSame(1, $this->quantity());
    }

    public function test_a_change_to_an_unrelated_product_does_not_push_the_kit(): void
    {
        Queue::fake();
        $this->adjust($this->product('LOOSE-1', 'Loose part', 5, $this->binA), 1);

        $this->assertSame(0, OutboxEntry::query()->count());
        Queue::assertNotPushed(PushInventory::class);
    }

    public function test_a_component_shared_by_several_kits_queues_every_mapped_kit(): void
    {
        Queue::fake();
        $second = $this->kitOf('KIT-2', [[$this->partA, 1]]);
        $this->kitOf('KIT-UNMAPPED', [[$this->partA, 1]]);
        $this->mapTo(Listings::ENTITY, 'WASH-1', $second);

        $this->adjust($this->partA, -1);

        $this->assertEqualsCanonicalizing(['p'.$this->kit->id, 'p'.$second->id], OutboxEntry::query()->pluck('subject')->all());

        (new PushInventory($this->account->id))->handle();

        $this->assertSame(3, $this->amazon->lastQuantity('BOLT-1'));
        $this->assertSame(6, $this->amazon->lastQuantity('WASH-1'));
    }

    public function test_nothing_is_queued_while_the_push_is_off(): void
    {
        $this->configure(['push_stock' => false]);
        Queue::fake();

        $this->adjust($this->partA, -1);
        $this->bomRow($this->partA)->update(['quantity' => 1]);
        $this->artisan('amazon:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_changing_the_component_list_pushes_the_kit(): void
    {
        $row = $this->bomRow($this->partA);

        $row->update(['quantity' => 1]);
        $this->assertSame(7, $this->amazon->lastQuantity('BOLT-1'));

        $row->delete();
        $this->assertSame(20, $this->amazon->lastQuantity('BOLT-1'));

        ProductComponent::create(['parent_product_id' => $this->kit->id, 'component_product_id' => $this->partA->id, 'quantity' => 3, 'sort_order' => 2]);
        $this->assertSame(2, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_a_kit_core_cannot_sell_is_pushed_as_zero(): void
    {
        $this->bomRow($this->partA)->update(['quantity' => 1.5]);
        $this->assertSame(0, $this->amazon->lastQuantity('BOLT-1'), 'a fractional quantity');

        ProductComponent::query()->where('parent_product_id', $this->kit->id)->delete();
        $this->assertSame(0, $this->quantity(), 'no components');
    }

    public function test_a_variant_of_a_kit_is_pushed_as_zero(): void
    {
        $this->tee->forceFill(['type' => 'kit'])->save();

        StockAdjustment::adjustVariant($this->teeM->fresh(), 2, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame(0, $this->amazon->lastQuantity('TEE-M'), 'core never sells a kit by variant');
    }

    public function test_a_full_stock_push_sends_the_kit_count(): void
    {
        dispatch(new RunSync($this->account->id, ['inventory'], 'manual', 'user'));

        $this->assertSame([3, 5, 4], array_column($this->amazon->patches, 'quantity'));
    }

    public function test_the_scheduled_sync_pushes_a_kit_whose_count_changed_without_a_hook(): void
    {
        Queue::fake();
        $this->artisan('amazon:sync')->assertSuccessful();
        (new PushInventory($this->account->id))->handle();
        $this->assertSame(3, $this->amazon->lastQuantity('BOLT-1'), 'never sent before');

        $this->artisan('amazon:sync')->assertSuccessful();
        $this->assertSame(0, OutboxEntry::query()->count(), 'unchanged, so nothing to send');

        $this->partB->delete();
        $this->artisan('amazon:sync')->assertSuccessful();
        $this->assertSame(['p'.$this->kit->id], OutboxEntry::query()->pluck('subject')->all());
        Queue::assertPushed(PushInventory::class);

        (new PushInventory($this->account->id))->handle();
        $this->assertSame(0, $this->amazon->lastQuantity('BOLT-1'), 'a component was deleted');
    }

    public function test_the_scheduled_sync_does_not_resend_a_kit_amazon_refused(): void
    {
        Queue::fake();
        $this->amazon->refuse['BOLT-1'] = ['90220: refused'];

        for ($i = 0; $i < 2; $i++) {
            $this->artisan('amazon:sync')->assertSuccessful();
            (new PushInventory($this->account->id))->handle();
        }

        $this->assertSame(1, $this->amazon->callsTo('setQuantity'));
        $this->assertSame(1, DeadLetter::query()->count());
    }

    public function test_the_scheduled_sync_leaves_a_kit_amazon_fulfils_alone(): void
    {
        Queue::fake();
        $mapping = $this->mapping(Listings::ENTITY, 'BOLT-1');
        $mapping->forceFill(['meta' => array_merge($mapping->meta, ['mfn' => false, 'afn' => true])])->save();

        $this->artisan('amazon:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    /**
     * Run the scheduled sync, then whatever it queued.
     *
     * @return array<string, int> SKU => quantity pushed
     */
    private function scheduledSync(): array
    {
        Queue::fake();
        $this->amazon->patches = [];
        $this->artisan('amazon:sync')->assertSuccessful();
        (new PushInventory($this->account->id))->handle();

        return array_column($this->amazon->patches, 'quantity', 'sku');
    }

    public function test_a_kit_turned_into_another_type_is_pushed_once_with_its_own_stock(): void
    {
        $this->assertSame(['BOLT-1' => 3], $this->scheduledSync());

        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $this->assertSame(['BOLT-1' => 2], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());

        $this->kit->forceFill(['type' => 'kit'])->saveQuietly();
        $this->assertSame(['BOLT-1' => 3], $this->scheduledSync(), 'a kit again');
    }

    public function test_the_variants_of_a_product_that_became_a_kit_are_pushed_once_as_zero(): void
    {
        $this->scheduledSync();

        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $this->assertEquals(['TEE-S' => 0, 'TEE-M' => 0], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());

        $this->tee->forceFill(['type' => 'standard'])->saveQuietly();
        $this->assertEquals(['TEE-S' => 5, 'TEE-M' => 4], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());
    }

    public function test_the_scheduled_sync_does_not_resend_a_former_kit_amazon_refused(): void
    {
        $this->scheduledSync();
        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $this->amazon->refuse['BOLT-1'] = ['90220: refused'];

        $this->scheduledSync();
        $this->scheduledSync();

        $this->assertSame(1, DeadLetter::query()->count());
        $this->assertSame([], $this->scheduledSync());
    }

    public function test_the_scheduled_sync_leaves_a_former_kit_amazon_fulfils_alone(): void
    {
        $this->scheduledSync();
        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $mapping = $this->mapping(Listings::ENTITY, 'BOLT-1');
        $mapping->forceFill(['meta' => array_merge($mapping->meta, ['mfn' => false, 'afn' => true])])->save();

        $this->artisan('amazon:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_the_scheduled_sync_leaves_products_that_never_were_kits_alone(): void
    {
        dispatch(new RunSync($this->account->id, ['inventory'], 'manual', 'user'));

        $this->assertSame([], $this->scheduledSync());
    }

    public function test_an_order_for_the_kit_takes_its_components(): void
    {
        $this->assertSame('created', $this->importOrder(self::ORDER));

        $order = $this->importedOrder(self::ORDER);
        $this->assertSame(2, (int) $order->items()->where('product_id', $this->kit->id)->sole()->quantity);
        $this->assertSame(3, $this->partA->fresh()->stock, '2 kits take 4 of Part A');
        $this->assertSame(18, $this->partB->fresh()->stock, '2 kits take 2 of Part B');
        $this->assertSame(0, $this->kit->fresh()->stock, 'the kit itself holds no stock');
        $this->assertSame(1, $this->amazon->lastQuantity('BOLT-1'), '3 of Part A are left');
    }

    public function test_an_order_for_more_kits_than_can_be_made_is_held_back_naming_the_component(): void
    {
        $this->adjust($this->partA, -6);

        try {
            $this->importOrder(self::ORDER);
            $this->fail('The order should have been held back.');
        } catch (PermanentError $error) {
            $this->assertStringContainsString('not enough stock', $error->getMessage());
            $this->assertStringContainsString('Part A', $error->getMessage());
        }

        $this->assertNull($this->importedOrder(self::ORDER));
        $this->assertSame(1, $this->partA->fresh()->stock);
    }

    public function test_an_fba_quantity_is_never_written_onto_a_kit(): void
    {
        $this->configure(['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id]);
        $this->mapTo(Listings::FBA_ENTITY, 'BOLT-1-FBA', $this->kit);

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(0, $this->kit->fresh()->stock);
        $this->assertSame(0, $this->binQuantity($this->kit, $this->fbaBin));
        $this->assertSame(0, StockAdjustment::query()->where('product_id', $this->kit->id)->count());

        $snapshot = FbaSnapshot::query()->where('seller_sku', 'BOLT-1-FBA')->sole();
        $this->assertSame(12, $snapshot->fulfillable, 'still shown');
        $this->assertNull($snapshot->reconciled_at);
        $this->assertSame(1, SyncLog::query()->where('action', 'fba_display_only')->where('message', 'like', '%mapped to a kit%')->count(), 'said once');
    }
}
