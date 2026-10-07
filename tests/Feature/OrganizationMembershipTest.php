<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\User;
use Inventoros\Plugins\Amazon\Jobs\ImportOrder;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Support\Core;
use Inventoros\Plugins\Amazon\Sync\FbaInventory;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * A connection's acting user may work in the organization through a
 * membership (Multi-Company, 3PL operator staff) rather than as their home
 * organization: background work acts as them, working in the connection's
 * organization. Someone who is not a member at all still cannot be used.
 */
final class OrganizationMembershipTest extends TestCase
{
    use AmazonWorld;

    private const MEMBERSHIPS = 'App\\Services\\Organizations\\OrganizationMembershipService';

    private const UNSHIPPED = '113-1000001-1000001';

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(self::MEMBERSHIPS)) {
            $this->markTestSkipped('This core has no organization memberships.');
        }

        $this->setUpWorld();
        $this->mapCatalog();
        $this->mapFbaBolt();
    }

    private function outsider(): User
    {
        return $this->makeUser($this->makeOrganization('Elsewhere'), 'admin');
    }

    private function actAs(User $user): void
    {
        $this->account->forceFill(['acting_user_id' => $user->id])->save();
    }

    private function member(): User
    {
        $member = $this->outsider();
        app(self::MEMBERSHIPS)->add($this->organization->fresh(), $member, 'admin');

        return $member;
    }

    public function test_a_member_from_another_organization_is_the_actor_of_background_work(): void
    {
        $member = $this->member();
        $this->actAs($member);

        $actor = Core::actor($this->account->fresh());
        $this->assertSame($member->id, $actor->id);
        $this->assertSame($this->organization->id, (int) $actor->organization_id, 'working in the connection\'s organization');
    }

    public function test_a_member_from_another_organization_reconciles_fba_stock(): void
    {
        $this->actAs($this->member());
        $this->configure(['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id]);

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));

        $this->assertSame(22, $this->bolt->fresh()->stock);
        $adjustment = StockAdjustment::query()->where('reason', FbaInventory::REASON)->sole();
        $this->assertSame((int) $this->account->acting_user_id, (int) $adjustment->user_id);
        $this->assertSame($this->organization->id, (int) $adjustment->organization_id);
    }

    public function test_a_member_from_another_organization_imports_orders_into_the_connection_organization(): void
    {
        $member = $this->member();
        $this->actAs($member);

        dispatch(new ImportOrder($this->account->id, self::UNSHIPPED));

        $order = Order::withoutGlobalScopes()->where('external_id', self::UNSHIPPED)->sole();
        $this->assertSame($this->organization->id, (int) $order->organization_id);
        $this->assertSame($member->id, (int) $order->created_by);
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(0, DeadLetter::query()->count());
    }

    public function test_a_user_of_another_organization_without_a_membership_is_still_refused(): void
    {
        $this->actAs($this->outsider());
        $this->configure(['fba_mode' => 'reconcile', 'fba_warehouse_id' => $this->fbaWarehouse->id]);

        dispatch(new RunSync($this->account->id, ['fba'], 'manual', 'user'));
        dispatch(new ImportOrder($this->account->id, self::UNSHIPPED));

        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->where('reason', FbaInventory::REASON)->count());
        $this->assertTrue(SyncLog::query()->where('message', 'like', '%no user to act as%')->exists());
        $this->assertSame(0, Order::withoutGlobalScopes()->where('external_id', self::UNSHIPPED)->count());
        $this->assertStringContainsString('no user to act as', (string) DeadLetter::query()->sole()->error);

        $this->expectException(PermanentError::class);
        Core::actor($this->account->fresh());
    }
}
