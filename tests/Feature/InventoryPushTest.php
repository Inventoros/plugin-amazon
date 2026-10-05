<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;
use Illuminate\Support\Facades\Queue;

/**
 * Merchant-fulfilled quantities go to Amazon from Inventoros: coalesced
 * through the outbox, at the current quantity, one patch per seller SKU,
 * never to a listing Amazon fulfils.
 */
final class InventoryPushTest extends TestCase
{
    use AmazonWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    private function adjust(int $by): void
    {
        StockAdjustment::adjust($this->bolt->fresh(), $by, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
    }

    public function test_a_stock_change_pushes_the_current_quantity_of_the_listing(): void
    {
        $this->adjust(-3);

        $this->assertSame([['sku' => 'BOLT-1', 'product_type' => 'HARDWARE', 'quantity' => 7]], $this->amazon->patches);
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame(7, $this->mapping(Listings::ENTITY, 'BOLT-1')->meta('pushed_quantity'));
    }

    public function test_many_changes_before_the_push_runs_become_one_patch_with_the_final_quantity(): void
    {
        Queue::fake([PushInventory::class]);

        foreach ([-1, -1, -2, 5, -4] as $by) {
            $this->adjust($by);
        }

        $entry = OutboxEntry::query()->sole();
        $this->assertSame('p'.$this->bolt->id, $entry->subject);
        $this->assertSame(4, $entry->coalesced, 'five changes, one row');
        Queue::assertPushed(PushInventory::class);

        (new PushInventory($this->account->id))->handle();

        $this->assertSame([['sku' => 'BOLT-1', 'product_type' => 'HARDWARE', 'quantity' => 7]], $this->amazon->patches);
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_a_change_made_while_the_push_runs_is_kept_for_the_next_push(): void
    {
        Queue::fake([PushInventory::class]);
        $this->adjust(-1);

        $entries = app(Outbox::class)->due($this->account, InventoryPush::KIND);
        $this->adjust(-1);

        foreach ($entries as $entry) {
            $this->assertFalse(app(Outbox::class)->done($entry), 'changed after it was read');
        }

        $this->assertSame(1, OutboxEntry::query()->count());
    }

    public function test_variants_push_their_own_stock(): void
    {
        StockAdjustment::adjustVariant($this->teeM->fresh(), -2, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame([['sku' => 'TEE-M', 'product_type' => 'SHIRT', 'quantity' => 2]], $this->amazon->patches);
    }

    public function test_the_buffer_is_held_back_and_negative_stock_is_zero(): void
    {
        $this->configure(['stock_buffer' => 3]);
        $this->adjust(-1);
        $this->assertSame(6, $this->amazon->lastQuantity('BOLT-1'));

        $this->adjust(-8);
        $this->assertSame(0, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_only_the_chosen_warehouses_make_up_the_quantity(): void
    {
        $this->configure(['stock_warehouses' => [$this->annex->id]]);
        StockAdjustment::adjust($this->bolt->fresh(), 4, 'manual', 'test', null, null, true, $this->admin, $this->annexBin->id);

        $this->assertSame(4, $this->amazon->lastQuantity('BOLT-1'), 'only the Annex bin counts');
    }

    public function test_a_listing_amazon_fulfils_is_never_given_a_merchant_quantity(): void
    {
        $fba = $this->mapping(Listings::ENTITY, 'BOLT-1');
        $fba->meta = array_merge($fba->meta, ['mfn' => false, 'afn' => true]);
        $fba->save();

        $this->adjust(-1);
        app(InventoryPush::class)->queueAll($this->account);
        dispatch(new PushInventory($this->account->id));

        $this->assertNull($this->amazon->lastQuantity('BOLT-1'));
        $this->assertEqualsCanonicalizing(['TEE-S', 'TEE-M'], array_column($this->amazon->patches, 'sku'), 'only merchant-fulfilled listings');
        $this->assertSame(0, OutboxEntry::query()->count(), 'nothing left waiting');
    }

    public function test_unmapped_and_unconfirmed_listings_are_never_pushed(): void
    {
        Mapping::query()->where('external_id', 'BOLT-1')->update(['status' => Mapping::SUGGESTED]);

        $this->adjust(-1);

        $this->assertSame([], $this->amazon->patches);
    }

    public function test_an_invalid_listing_is_dead_lettered_alone_and_can_be_retried(): void
    {
        $this->amazon->refuse['TEE-S'] = ["90220: 'fulfillment_availability' is required but not supplied."];
        Queue::fake([PushInventory::class]);

        app(InventoryPush::class)->queueAll($this->account);
        (new PushInventory($this->account->id))->handle();

        $this->assertSame(['BOLT-1', 'TEE-M'], array_column($this->amazon->patches, 'sku'), 'the rest of the push went through');
        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_inventory', $letter->kind);
        $this->assertSame('TEE-S', $letter->reference);
        $this->assertStringContainsString('fulfillment_availability', $letter->error);
        $this->assertSame(0, OutboxEntry::query()->count());

        unset($this->amazon->refuse['TEE-S']);
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.failed.retry', $letter))->assertSessionHasNoErrors();

        $this->assertSame(5, $this->amazon->lastQuantity('TEE-S'));
        $this->assertNotNull($letter->fresh()->resolved_at);
    }

    public function test_a_rate_limit_halfway_keeps_what_was_pushed_and_waits_for_the_rest(): void
    {
        Queue::fake([PushInventory::class]);
        app(InventoryPush::class)->queueAll($this->account);
        $this->amazon->failOn('setQuantity', 2, new RateLimited('The patchListingsItem rate limit is used up.', 1));

        (new PushInventory($this->account->id))->handle();

        $this->assertSame(['BOLT-1'], array_column($this->amazon->patches, 'sku'));
        $this->assertSame(2, OutboxEntry::query()->count(), 'the two listings not yet pushed wait');
        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->throttles === 1 && $job->attempt === 1);
        $this->assertSame(0, DeadLetter::query()->count());
        $this->assertSame(0, $this->account->fresh()->consecutive_failures, 'a rate limit is not a failure');

        (new PushInventory($this->account->id))->handle();

        $this->assertEqualsCanonicalizing(['BOLT-1', 'TEE-S', 'TEE-M'], array_column($this->amazon->patches, 'sku'));
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_a_full_push_queues_every_mapped_merchant_fulfilled_listing(): void
    {
        dispatch(new RunSync($this->account->id, ['inventory'], 'manual', 'user'));

        $this->assertEqualsCanonicalizing(['BOLT-1', 'TEE-S', 'TEE-M'], array_column($this->amazon->patches, 'sku'));
        $this->assertSame([10, 5, 4], array_column($this->amazon->patches, 'quantity'));
    }

    public function test_turning_the_push_off_drops_waiting_rows_and_sends_nothing(): void
    {
        Queue::fake([PushInventory::class]);
        $this->adjust(-1);
        $this->configure(['push_stock' => false]);

        (new PushInventory($this->account->id))->handle();

        $this->assertSame([], $this->amazon->patches);
        $this->assertSame(0, OutboxEntry::query()->count());

        $this->adjust(-1);
        $this->assertSame(0, OutboxEntry::query()->count(), 'nothing is queued while it is off');
    }

    public function test_a_paused_connection_keeps_its_work_for_later(): void
    {
        Queue::fake([PushInventory::class]);
        $this->adjust(-1);
        $this->account->forceFill(['paused_until' => now()->addMinutes(15)])->save();

        (new PushInventory($this->account->id))->handle();

        $this->assertSame([], $this->amazon->patches);
        $this->assertSame(1, OutboxEntry::query()->count());
    }
}
