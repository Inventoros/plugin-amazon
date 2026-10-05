<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Seller SKUs are matched to Inventoros SKUs for review: exact matches are
 * suggested, nothing is guessed, a core record is mapped once per channel,
 * and only confirmed mappings sync.
 */
final class ListingMappingTest extends TestCase
{
    use AmazonWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function readListings(): void
    {
        dispatch(new RunSync($this->account->id, ['listings'], 'initial', 'user', $this->admin->id));
    }

    public function test_reading_listings_suggests_exact_sku_matches_and_leaves_the_rest_for_review(): void
    {
        $this->readListings();

        $bolt = $this->mapping(Listings::ENTITY, 'BOLT-1');
        $this->assertSame(Mapping::SUGGESTED, $bolt->status);
        $this->assertSame('product', $bolt->internal_type);
        $this->assertSame($this->bolt->id, $bolt->internal_id);
        $this->assertSame('B0FIXBOLT1', $bolt->meta('asin'));
        $this->assertSame('HARDWARE', $bolt->meta('product_type'));
        $this->assertTrue($bolt->meta('mfn'));
        $this->assertSame(7, $bolt->meta('amazon_quantity'));

        $this->assertSame('variant', $this->mapping(Listings::ENTITY, 'TEE-S')->internal_type);
        $this->assertSame($this->teeM->id, $this->mapping(Listings::ENTITY, 'TEE-M')->internal_id);
        $this->assertSame(Mapping::UNMATCHED, $this->mapping(Listings::ENTITY, 'WASH-1')->status);
        $this->assertSame(Mapping::UNMATCHED, $this->mapping(Listings::ENTITY, 'AMZ-BOLT')->status);
        $this->assertSame(Mapping::UNMATCHED, $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA')->status, 'FBA listings are their own entity');

        $run = SyncRun::query()->where('resource', 'listings')->sole();
        $this->assertSame(6, $run->processed);
        $this->assertSame(6, $run->created);
        $this->assertSame(2, $this->amazon->callsTo('listings'), 'two pages');
        $this->assertSame([], $this->amazon->patches, 'suggestions never sync');
    }

    public function test_reading_listings_again_keeps_confirmed_mappings(): void
    {
        $this->readListings();
        Mapping::query()->where('external_id', 'BOLT-1')->update(['status' => Mapping::MAPPED]);

        $this->readListings();

        $this->assertSame(Mapping::MAPPED, $this->mapping(Listings::ENTITY, 'BOLT-1')->status);
        $this->assertSame(6, Mapping::query()->count());
    }

    public function test_several_inventoros_records_with_one_sku_are_a_conflict(): void
    {
        $this->variant($this->tee, 'WASH-1', 'L', 3);
        $this->product('WASH-1', 'Washer', 9);

        $this->readListings();

        $washer = $this->mapping(Listings::ENTITY, 'WASH-1');
        $this->assertSame(Mapping::CONFLICT, $washer->status);
        $this->assertNull($washer->internal_id);
        $this->assertSame('Several Inventoros records have this SKU.', $washer->meta('conflict'));
    }

    public function test_a_core_record_is_mapped_to_one_merchant_listing_at_most(): void
    {
        $this->readListings();
        Mapping::query()->where('external_id', 'BOLT-1')->update(['status' => Mapping::MAPPED]);

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.mappings.link', $this->mapping(Listings::ENTITY, 'AMZ-BOLT')), ['sku' => 'BOLT-1'])
            ->assertSessionHasErrors('sku');

        $this->assertNull($this->mapping(Listings::ENTITY, 'AMZ-BOLT')->internal_id);
        $this->assertStringContainsString('BOLT-1', session('errors')->first('sku'));
    }

    public function test_the_same_record_can_have_a_merchant_and_an_fba_seller_sku(): void
    {
        $this->readListings();
        Mapping::query()->where('external_id', 'BOLT-1')->update(['status' => Mapping::MAPPED]);

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.mappings.link', $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA')), ['sku' => 'BOLT-1'])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->bolt->id, $this->mapping(Listings::FBA_ENTITY, 'BOLT-1-FBA')->internal_id);
        $this->assertSame([], $this->amazon->patches, 'an FBA listing is never pushed to');
    }

    public function test_confirming_a_suggestion_pushes_its_quantity(): void
    {
        $this->readListings();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.confirm', $this->mapping(Listings::ENTITY, 'BOLT-1')))->assertSessionHasNoErrors();

        $this->assertSame(Mapping::MAPPED, $this->mapping(Listings::ENTITY, 'BOLT-1')->status);
        $this->assertSame(10, $this->amazon->lastQuantity('BOLT-1'));
    }

    public function test_confirm_all_confirms_every_suggestion(): void
    {
        Queue::fake([PushInventory::class]);
        $this->readListings();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.confirm-all', $this->account))->assertSessionHasNoErrors();

        $this->assertSame(3, Mapping::query()->where('status', Mapping::MAPPED)->count());
        $this->assertSame(Mapping::UNMATCHED, $this->mapping(Listings::ENTITY, 'WASH-1')->status);
        Queue::assertPushed(PushInventory::class);
    }

    public function test_a_seller_sku_can_be_linked_by_hand(): void
    {
        $washer = $this->product('WSH-100', 'Washer', 20);
        $this->readListings();

        $this->actingAs($this->admin)
            ->post(route('plg.amazon.actions.mappings.link', $this->mapping(Listings::ENTITY, 'WASH-1')), ['sku' => 'WSH-100'])
            ->assertSessionHasNoErrors();

        $mapping = $this->mapping(Listings::ENTITY, 'WASH-1');
        $this->assertSame(Mapping::MAPPED, $mapping->status);
        $this->assertSame($washer->id, $mapping->internal_id);
        $this->assertSame(20, $this->amazon->lastQuantity('WASH-1'));
    }

    public function test_linking_to_an_unknown_or_ambiguous_sku_is_refused(): void
    {
        $this->readListings();
        $row = $this->mapping(Listings::ENTITY, 'WASH-1');

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.link', $row), ['sku' => 'NOPE'])->assertSessionHasErrors('sku');

        $this->variant($this->tee, 'DUP', 'XL', 1);
        $this->product('DUP', 'Duplicate', 1);
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.link', $row), ['sku' => 'DUP'])->assertSessionHasErrors('sku');

        $this->assertNull($row->fresh()->internal_id);
    }

    public function test_ignored_and_reset_mappings(): void
    {
        $this->readListings();
        $row = $this->mapping(Listings::ENTITY, 'BOLT-1');

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.ignore', $row))->assertSessionHasNoErrors();
        $this->assertSame(Mapping::IGNORED, $row->fresh()->status);
        $this->assertNull($row->fresh()->internal_id);

        $this->readListings();
        $this->assertSame(Mapping::IGNORED, $row->fresh()->status, 'an ignored listing stays ignored');

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.reset', $row))->assertSessionHasNoErrors();
        $this->assertSame(Mapping::SUGGESTED, $row->fresh()->status);
        $this->assertSame($this->bolt->id, $row->fresh()->internal_id);
    }

    public function test_an_imported_order_cannot_be_ignored(): void
    {
        $this->mapCatalog();
        $this->importOrder('113-1000001-1000001');

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.mappings.ignore', $this->mapping('order', '113-1000001-1000001')))->assertSessionHas('error');

        $this->assertSame(Mapping::MAPPED, $this->mapping('order', '113-1000001-1000001')->status);
    }

    public function test_the_mappings_page_lists_listings_fba_listings_and_orders(): void
    {
        $this->readListings();

        $this->actingAs($this->admin)->get('/p/amazon/mappings')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Plugin::amazon/Mappings')
            ->where('entity', 'listing')
            ->has('rows', 5)
            ->where('counts.suggested', 3)
            ->where('rows.0.status', 'suggested'));

        $this->actingAs($this->admin)->get('/p/amazon/mappings?entity=fba_listing')->assertOk()->assertInertia(fn ($page) => $page
            ->has('rows', 1)
            ->where('rows.0.sku', 'BOLT-1-FBA')
            ->where('rows.0.mfn', false));

        $this->actingAs($this->admin)->get('/p/amazon/mappings?search=TEE')->assertOk()->assertInertia(fn ($page) => $page->has('rows', 2));
    }
}
