<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\Fakes\FakeAmazonClient;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Who may see and change what, and two organizations with two seller
 * accounts that never see or touch each other's data.
 */
final class PermissionsAndIsolationTest extends TestCase
{
    use AmazonWorld;

    private const PAGES = ['/p/amazon', '/p/amazon/mappings', '/p/amazon/fba', '/p/amazon/activity'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        foreach (self::PAGES as $page) {
            $this->get($page)->assertRedirect();
        }

        $this->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'all'])->assertRedirect();
        $this->assertSame([], $this->amazon->calls);
    }

    public function test_a_member_without_the_permissions_sees_nothing_and_changes_nothing(): void
    {
        $user = $this->worker(['view_products', 'view_orders']);

        foreach (self::PAGES as $page) {
            $this->actingAs($user)->get($page)->assertForbidden();
        }

        $this->actingAs($user)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'all'])->assertForbidden();
        $this->actingAs($user)->post(route('plg.amazon.actions.connections.store'), ['name' => 'x'])->assertForbidden();
        $this->actingAs($user)->post(route('plg.amazon.actions.mappings.link', $this->mapping(Listings::ENTITY, 'WASH-1')), ['sku' => 'BOLT-1'])->assertForbidden();
    }

    public function test_view_only_users_see_the_pages_but_cannot_change_anything(): void
    {
        $viewer = $this->worker([Permissions::VIEW]);

        $this->actingAs($viewer)->get('/p/amazon')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', false));
        foreach (self::PAGES as $page) {
            $this->actingAs($viewer)->get($page)->assertOk();
        }

        $this->actingAs($viewer)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'all'])->assertForbidden();
        $this->actingAs($viewer)->post(route('plg.amazon.actions.mappings.ignore', $this->mapping(Listings::ENTITY, 'BOLT-1')))->assertForbidden();
        $this->actingAs($viewer)->post(route('plg.amazon.actions.connections.destroy', $this->account))->assertForbidden();
        $this->assertNotNull($this->account->fresh());
        $this->assertSame(Mapping::MAPPED, $this->mapping(Listings::ENTITY, 'BOLT-1')->status);
    }

    public function test_managers_can_act(): void
    {
        $manager = $this->worker([Permissions::MANAGE]);

        $this->actingAs($manager)->get('/p/amazon')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', true));
        $this->actingAs($manager)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'listings'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertGreaterThan(0, $this->amazon->callsTo('listings'));
    }

    public function test_another_organization_cannot_read_or_change_this_ones_records(): void
    {
        $other = $this->makeOrganization('Other');
        $intruder = $this->makeUser($other, 'admin');
        $letter = DeadLetter::create([
            'organization_id' => $this->organization->id, 'connection_id' => $this->account->id, 'kind' => 'push_inventory',
            'payload' => ['job' => 'x', 'args' => []], 'error' => 'boom', 'failed_at' => now(),
        ]);
        $this->importOrder('113-1000001-1000001');
        $shipment = $this->ship($this->importedOrder('113-1000001-1000001'));
        $confirmation = ShipmentConfirmation::query()->sole();

        $this->actingAs($intruder)->get('/p/amazon')->assertOk()->assertInertia(fn ($page) => $page->has('connections', 0));
        $this->actingAs($intruder)->get('/p/amazon/mappings?connection='.$this->account->id)->assertOk()->assertInertia(fn ($page) => $page->where('connection', null)->has('rows', 0));
        $this->actingAs($intruder)->get('/p/amazon/activity?connection='.$this->account->id.'&tab=failed')->assertOk()->assertInertia(fn ($page) => $page->has('deadLetters', 0));
        $this->actingAs($intruder)->get('/p/amazon/activity?connection='.$this->account->id.'&tab=shipments')->assertOk()->assertInertia(fn ($page) => $page->has('shipments', 0));
        $this->actingAs($intruder)->get('/p/amazon/fba?connection='.$this->account->id)->assertOk()->assertInertia(fn ($page) => $page->has('rows', 0));

        $this->actingAs($intruder)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'all'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.amazon.actions.connections.update', $this->account), ['name' => 'Mine'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.amazon.actions.connections.destroy', $this->account))->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.amazon.actions.mappings.link', $this->mapping(Listings::ENTITY, 'WASH-1')), ['sku' => 'BOLT-1'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.amazon.actions.failed.retry', $letter))->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.amazon.actions.shipments.retry', $confirmation))->assertNotFound();

        $this->assertSame('Acme on Amazon', $this->account->fresh()->name);
        $this->assertNotNull($shipment->fresh());
    }

    public function test_two_organizations_with_two_seller_accounts_sync_independently(): void
    {
        $otherOrg = $this->makeOrganization('Beta');
        $otherAdmin = $this->makeUser($otherOrg, 'admin');
        $otherMain = $this->warehouse('Main', $otherOrg);
        $otherBin = $this->bin('B-01', $otherMain);
        $otherBolt = $this->product('BOLT-1', 'Beta bolt', 40, $otherBin, $otherOrg);
        // The same seller id may exist in two organizations: each sees its own copy.
        $otherAccount = $this->connect([], $otherOrg, $otherAdmin);

        $beta = new FakeAmazonClient;
        $this->clients->accounts[$otherAccount->id] = $beta;
        $this->mapCatalog($otherAccount);

        $this->assertSame($otherBolt->id, $this->mapping(Listings::ENTITY, 'BOLT-1', $otherAccount)->internal_id);
        $this->assertSame($this->bolt->id, $this->mapping(Listings::ENTITY, 'BOLT-1')->internal_id);

        // A Beta order lands in Beta only.
        $beta->orderItems['113-1000001-1000001'] = [$beta->orderItems['113-1000001-1000001'][0]];
        $this->importOrder('113-1000001-1000001', $otherAccount);

        $this->assertSame(1, Order::withoutGlobalScopes()->where('organization_id', $otherOrg->id)->count());
        $this->assertSame(0, Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->count());
        $this->assertSame(38, $otherBolt->fresh()->stock);
        $this->assertSame(10, $this->bolt->fresh()->stock);

        // An Acme stock change is pushed to Acme's account only.
        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(9, $this->amazon->lastQuantity('BOLT-1'));
        $this->assertSame(38, $beta->lastQuantity('BOLT-1'), 'Beta only ever hears Beta stock');
        $this->assertNotContains(9, array_column($beta->patches, 'quantity'));
        $this->assertNotContains(38, array_column($this->amazon->patches, 'quantity'));

        // FBA snapshots stay with their account.
        dispatch(new \Inventoros\Plugins\Amazon\Jobs\RunSync($otherAccount->id, ['fba'], 'manual', 'user'));
        $this->assertSame(0, FbaSnapshot::query()->where('organization_id', $this->organization->id)->count());
        $this->assertSame(2, FbaSnapshot::query()->where('organization_id', $otherOrg->id)->count());
    }
}
