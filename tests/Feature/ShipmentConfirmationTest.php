<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Models\Order\Order;
use App\Services\OrderService;
use App\Services\Shipping\ShipmentService;
use Illuminate\Support\Facades\Artisan;
use Inventoros\Plugins\Amazon\Jobs\ConfirmShipment;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\Sync\ShipmentConfirmer;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * A shipment of an imported Amazon order that leaves Inventoros is
 * confirmed to Amazon exactly once, with its carrier, tracking number and
 * the Amazon order items in the box.
 */
final class ShipmentConfirmationTest extends TestCase
{
    use AmazonWorld;

    private const ORDER = '113-1000001-1000001';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
        $this->importOrder(self::ORDER);
        $this->order = $this->importedOrder(self::ORDER);
    }

    public function test_marking_a_shipment_shipped_confirms_it_to_amazon(): void
    {
        $shipment = $this->ship($this->order);

        $this->assertCount(1, $this->amazon->confirmations);
        $sent = $this->amazon->confirmations[0];
        $this->assertSame(self::ORDER, $sent['order_id']);
        $this->assertSame(self::US, $sent['marketplace_id']);
        $this->assertSame('INV-'.$shipment->id, $sent['package']['package_reference_id']);
        $this->assertSame('UPS', $sent['package']['carrier_code']);
        $this->assertArrayNotHasKey('carrier_name', $sent['package'], 'a known carrier needs no name');
        $this->assertSame('Ground', $sent['package']['shipping_method']);
        $this->assertSame('1Z999AA10123456784', $sent['package']['tracking_number']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sent['package']['ship_date']);
        $this->assertEqualsCanonicalizing([
            ['order_item_id' => '52986411826454', 'quantity' => 2],
            ['order_item_id' => '52986411826455', 'quantity' => 1],
        ], $sent['package']['items']);

        $confirmation = ShipmentConfirmation::query()->sole();
        $this->assertSame(ShipmentConfirmation::CONFIRMED, $confirmation->status);
        $this->assertNotNull($confirmation->confirmed_at);
        $this->assertSame(1, $confirmation->attempts);
    }

    public function test_a_shipment_is_confirmed_exactly_once_however_often_it_is_seen(): void
    {
        $shipment = $this->ship($this->order);
        $confirmation = ShipmentConfirmation::query()->sole();

        // The hook fires again (tracking updates, delivery), the job runs twice, the sweep runs.
        $shipment->refresh()->forceFill(['tracking_status_detail' => 'Out for delivery'])->save();
        app(ShipmentService::class)->applyTrackingStatus($shipment->fresh(), \App\Enums\ShipmentStatus::DELIVERED);
        dispatch(new ConfirmShipment($this->account->id, $confirmation->id));
        dispatch(new ConfirmShipment($this->account->id, $confirmation->id));
        app(ShipmentConfirmer::class)->sweep($this->account);
        Artisan::call('amazon:sync');

        $this->assertCount(1, $this->amazon->confirmations);
        $this->assertSame(1, ShipmentConfirmation::query()->count());
        $this->assertSame(1, $confirmation->fresh()->attempts);
    }

    public function test_two_workers_cannot_both_send_the_same_confirmation(): void
    {
        $this->configure(['confirm_shipments' => false]);
        $shipment = $this->ship($this->order);
        $this->configure(['confirm_shipments' => true]);
        \Illuminate\Support\Facades\Queue::fake([ConfirmShipment::class]);
        $confirmation = app(ShipmentConfirmer::class)->track($shipment->fresh());

        // Another worker claimed it a moment ago.
        ShipmentConfirmation::query()->whereKey($confirmation->id)->update(['status' => ShipmentConfirmation::SENDING, 'updated_at' => now()]);

        $this->assertSame('claimed', app(ShipmentConfirmer::class)->confirm($this->account, $confirmation->fresh()));
        $this->assertSame([], $this->amazon->confirmations);

        // A claim abandoned for longer than the timeout is taken over.
        ShipmentConfirmation::query()->whereKey($confirmation->id)->update(['updated_at' => now()->subMinutes(ShipmentConfirmer::STALE_CLAIM_MINUTES + 1)]);
        $this->assertSame('confirmed', app(ShipmentConfirmer::class)->confirm($this->account, $confirmation->fresh()));
        $this->assertCount(1, $this->amazon->confirmations);
    }

    public function test_a_partial_shipment_confirms_only_its_items(): void
    {
        $line = $this->order->items()->orderBy('id')->first();

        $this->ship($this->order, items: [['order_item_id' => $line->id, 'quantity' => 1]]);

        $this->assertSame([['order_item_id' => '52986411826454', 'quantity' => 1]], $this->amazon->confirmations[0]['package']['items']);
    }

    public function test_an_unknown_carrier_is_sent_as_other_with_its_name(): void
    {
        $this->ship($this->order, carrierName: 'Speedy Local Couriers');

        $package = $this->amazon->confirmations[0]['package'];
        $this->assertSame('Other', $package['carrier_code']);
        $this->assertSame('Speedy Local Couriers', $package['carrier_name']);
    }

    public function test_a_shipment_without_tracking_waits_and_is_confirmed_once_tracking_is_added(): void
    {
        $shipment = $this->ship($this->order, tracking: null);

        $this->assertSame([], $this->amazon->confirmations);
        $confirmation = ShipmentConfirmation::query()->sole();
        $this->assertSame(ShipmentConfirmation::SKIPPED, $confirmation->status);
        $this->assertStringContainsString('tracking number', $confirmation->last_error);

        $shipment->refresh()->forceFill(['tracking_number' => '9400111899223197428490'])->save();

        $this->assertCount(1, $this->amazon->confirmations);
        $this->assertSame('9400111899223197428490', $this->amazon->confirmations[0]['package']['tracking_number']);
        $this->assertSame(ShipmentConfirmation::CONFIRMED, $confirmation->fresh()->status);
    }

    public function test_shipments_of_other_orders_are_never_sent_to_amazon(): void
    {
        $manual = app(OrderService::class)->create([
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 1, 'unit_price' => '4.00']],
            'customer_name' => 'Walk-in',
            'status' => 'pending',
            'order_date' => now()->toDateString(),
        ], $this->admin, 'manual');

        $this->ship($manual);

        $this->assertSame([], $this->amazon->confirmations);
        $this->assertSame(0, ShipmentConfirmation::query()->count());
    }

    public function test_a_shipment_that_has_not_left_is_not_confirmed(): void
    {
        app(ShipmentService::class)->create($this->order->fresh(), ['carrier' => 'manual', 'carrier_name' => 'UPS', 'tracking_number' => '1Z1', 'warehouse_id' => $this->main->id], $this->admin);

        $this->assertSame([], $this->amazon->confirmations);
        $this->assertSame(0, ShipmentConfirmation::query()->count());
    }

    public function test_confirmations_can_be_turned_off(): void
    {
        $this->configure(['confirm_shipments' => false]);

        $this->ship($this->order);

        $this->assertSame([], $this->amazon->confirmations);
    }

    public function test_a_transient_failure_is_retried_and_a_rejection_waits_in_the_failed_list(): void
    {
        $this->amazon->failNext('confirmShipment', new TransientError('Amazon had a server error on confirmShipment (HTTP 503).'));
        $this->amazon->failNext('confirmShipment', new PermanentError('Amazon rejected confirmShipment (HTTP 400, InvalidInput): Invalid Input'));

        $this->ship($this->order);

        // Transient: retried (the sync queue runs the retry at once), then rejected: dead-lettered.
        $confirmation = ShipmentConfirmation::query()->sole();
        $this->assertSame(ShipmentConfirmation::FAILED, $confirmation->status);
        $this->assertSame(2, $confirmation->attempts);
        $letter = DeadLetter::query()->sole();
        $this->assertSame('confirm_shipment', $letter->kind);
        $this->assertSame('shipment of order '.self::ORDER, $letter->reference);

        // Fixed at Amazon's end: retry from the shipments tab.
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.shipments.retry', $confirmation))->assertSessionHasNoErrors();

        $this->assertCount(1, $this->amazon->confirmations);
        $this->assertSame(ShipmentConfirmation::CONFIRMED, $confirmation->fresh()->status);
    }

    public function test_the_sweep_confirms_shipments_whose_hook_was_missed(): void
    {
        $this->configure(['confirm_shipments' => false]);
        $this->ship($this->order);
        $this->assertSame([], $this->amazon->confirmations);

        $this->configure(['confirm_shipments' => true]);
        Artisan::call('amazon:sync');

        $this->assertCount(1, $this->amazon->confirmations);
    }

    public function test_a_confirmed_shipment_cannot_be_sent_again_from_the_ui(): void
    {
        $this->ship($this->order);
        $confirmation = ShipmentConfirmation::query()->sole();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.shipments.retry', $confirmation))->assertSessionHas('error');

        $this->assertCount(1, $this->amazon->confirmations);
    }
}
