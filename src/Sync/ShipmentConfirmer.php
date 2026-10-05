<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use App\Models\Shipping\Shipment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\Amazon\Jobs\ConfirmShipment;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\SpApi\CarrierCodes;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\Support\Core;
use Throwable;

/**
 * Confirms shipments of imported Amazon orders back to Amazon, exactly
 * once per Inventoros shipment.
 *
 * A shipment that leaves (core ShipmentService marks it shipped, in
 * transit or delivered, from any surface) is tracked: a confirmation row
 * is created under the unique (connection, shipment) key, and a job sends
 * it. Sending claims the row with a conditional update (pending, failed or
 * skipped -> sending), so two workers, a repeated hook or the scheduled
 * sweep never send the same shipment twice; a confirmed row is final. The
 * package reference id sent to Amazon is "INV-{shipment id}", so a retry
 * after a lost answer is recognised by Amazon as the same package.
 *
 * The package names the Amazon order items in the shipment (kept on the
 * order mapping at import), their shipped quantities, the carrier (mapped
 * to Amazon's carrier codes, else "Other" with its name), the service and
 * the tracking number. A shipment without a tracking number, or without
 * Amazon items, is skipped with the reason and re-checked when the
 * shipment changes or on the next sweep.
 *
 * Orders API v0 updateShipmentStatus is not used: it reports store pickup
 * states (ReadyForPickup, PickedUp, RefusedPickup), not carrier shipments.
 */
final class ShipmentConfirmer
{
    /** A claim older than this is a worker that died: it may be taken over. */
    public const STALE_CLAIM_MINUTES = 15;

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly SyncRecorder $recorder,
    ) {}

    public static function packageReference(int $shipmentId): string
    {
        return 'INV-'.$shipmentId;
    }

    /**
     * A shipment left (or changed after leaving): create its confirmation
     * for the connection that imported its order, and queue the send.
     * Cheap and safe to call any number of times.
     */
    public function track(Shipment $shipment): ?ShipmentConfirmation
    {
        if (! $shipment->status->hasLeft()) {
            return null;
        }

        $mapping = Mapping::query()
            ->where('organization_id', $shipment->organization_id)
            ->where('entity', OrderImporter::ENTITY)
            ->where('internal_type', 'order')
            ->where('internal_id', $shipment->order_id)
            ->first();

        if ($mapping === null) {
            return null;
        }

        $connection = Connection::query()->find($mapping->connection_id);

        if ($connection === null || $connection->status === Connection::DISCONNECTED || ! SyncPolicy::for($connection)->confirmsShipments()) {
            return null;
        }

        $confirmation = $this->row($connection, $shipment, $mapping);

        if (in_array($confirmation->status, [ShipmentConfirmation::PENDING, ShipmentConfirmation::SKIPPED], true)) {
            ConfirmShipment::dispatch($connection->id, $confirmation->id);
        }

        return $confirmation;
    }

    /**
     * Send one confirmation, if no one else has or is.
     *
     * @return string confirmed, skipped or claimed (someone else holds it / it is done)
     */
    public function confirm(Connection $connection, ShipmentConfirmation $confirmation): string
    {
        if (! $this->claim($confirmation)) {
            return 'claimed';
        }

        $confirmation->refresh();

        try {
            $package = $this->package($connection, $confirmation);

            if (is_string($package)) {
                $this->release($confirmation, ShipmentConfirmation::SKIPPED, $package);
                $this->log($connection, SyncLog::WARNING, "Shipment for Amazon order {$confirmation->amazon_order_id} not confirmed yet: {$package}", $confirmation, 'skip_confirm');

                return 'skipped';
            }

            $marketplace = (string) (Mapping::query()->where('connection_id', $connection->id)->where('entity', OrderImporter::ENTITY)
                ->where('external_id', $confirmation->amazon_order_id)->first()?->meta('marketplace_id') ?? SyncPolicy::for($connection)->primaryMarketplace() ?? '');

            $this->clients->make($connection)->confirmShipment($confirmation->amazon_order_id, $marketplace, $package);
        } catch (Throwable $error) {
            $permanent = $error instanceof PermanentError;
            $this->release($confirmation, $permanent ? ShipmentConfirmation::FAILED : ShipmentConfirmation::PENDING, SyncRecorder::scrub($connection, $error->getMessage()));

            throw $error;
        }

        $confirmation->forceFill([
            'status' => ShipmentConfirmation::CONFIRMED,
            'package' => $package,
            'last_error' => null,
            'confirmed_at' => now(),
        ])->save();

        $this->log($connection, SyncLog::INFO, "Confirmed the shipment of Amazon order {$confirmation->amazon_order_id} ({$package['carrier_code']}, tracking {$package['tracking_number']}).", $confirmation, 'confirm_shipment');

        return 'confirmed';
    }

    /**
     * Track every shipment of an imported order that left in the last
     * $days days and has no confirmation yet, and re-queue confirmations
     * left waiting (a missed hook, a worker that died, a skipped shipment
     * that has a tracking number now).
     */
    public function sweep(Connection $connection, int $days = 30): int
    {
        if (! SyncPolicy::for($connection)->confirmsShipments()) {
            return 0;
        }

        $queued = 0;
        $orderIds = Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', OrderImporter::ENTITY)
            ->where('internal_type', 'order')
            ->whereNotNull('internal_id')
            ->select('internal_id');

        Core::shipments($connection->organization_id)
            ->whereIn('order_id', $orderIds)
            ->whereNotNull('shipped_at')
            ->where('shipped_at', '>=', now()->subDays($days))
            ->whereNotIn('id', ShipmentConfirmation::query()->where('connection_id', $connection->id)->whereIn('status', [ShipmentConfirmation::CONFIRMED, ShipmentConfirmation::FAILED])->select('shipment_id'))
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (Shipment $shipment) use (&$queued) {
                if ($this->track($shipment) !== null) {
                    $queued++;
                }
            });

        return $queued;
    }

    /**
     * The package to send, or why there is nothing to send yet.
     *
     * @return array<string, mixed>|string
     */
    private function package(Connection $connection, ShipmentConfirmation $confirmation): array|string
    {
        $shipment = Core::shipments($connection->organization_id)->with('items')->find($confirmation->shipment_id);

        if ($shipment === null || ! $shipment->status->hasLeft()) {
            return 'the shipment has not left.';
        }

        $tracking = trim((string) $shipment->tracking_number);

        if ($tracking === '') {
            return 'the shipment has no tracking number. Add one, and it is confirmed on the next sync.';
        }

        $mapping = Mapping::query()->where('connection_id', $connection->id)->where('entity', OrderImporter::ENTITY)
            ->where('external_id', $confirmation->amazon_order_id)->first();
        $lines = collect((array) ($mapping?->meta('items') ?? []))->keyBy('order_item_id');
        $items = [];

        foreach ($shipment->items as $shipmentItem) {
            $line = $lines->get((int) $shipmentItem->order_item_id);

            if ($line === null || (int) $shipmentItem->quantity <= 0) {
                continue;
            }

            $items[] = ['order_item_id' => (string) $line['amazon_order_item_id'], 'quantity' => (int) $shipmentItem->quantity];
        }

        if ($items === []) {
            return 'none of the shipped lines came from the Amazon order.';
        }

        $carrier = CarrierCodes::for($shipment->carrier, $shipment->carrier_name);

        return array_filter([
            'package_reference_id' => $confirmation->package_reference_id,
            'carrier_code' => $carrier['code'],
            'carrier_name' => $carrier['name'],
            'shipping_method' => $shipment->service !== null && $shipment->service !== '' ? mb_substr((string) $shipment->service, 0, 100) : null,
            'tracking_number' => $tracking,
            'ship_date' => ($shipment->shipped_at ?? now())->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'items' => $items,
        ], fn ($value) => $value !== null);
    }

    private function row(Connection $connection, Shipment $shipment, Mapping $mapping): ShipmentConfirmation
    {
        $existing = ShipmentConfirmation::query()->where('connection_id', $connection->id)->where('shipment_id', $shipment->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => ShipmentConfirmation::create([
                'organization_id' => $connection->organization_id,
                'connection_id' => $connection->id,
                'shipment_id' => $shipment->id,
                'order_id' => $shipment->order_id,
                'amazon_order_id' => $mapping->external_id,
                'package_reference_id' => self::packageReference((int) $shipment->id),
                'status' => ShipmentConfirmation::PENDING,
            ]));
        } catch (UniqueConstraintViolationException) {
            return ShipmentConfirmation::query()->where('connection_id', $connection->id)->where('shipment_id', $shipment->id)->firstOrFail();
        }
    }

    /**
     * Take the row for sending: succeeds for exactly one caller.
     */
    private function claim(ShipmentConfirmation $confirmation): bool
    {
        return ShipmentConfirmation::query()
            ->whereKey($confirmation->id)
            ->where(fn ($q) => $q
                ->whereIn('status', [ShipmentConfirmation::PENDING, ShipmentConfirmation::FAILED, ShipmentConfirmation::SKIPPED])
                ->orWhere(fn ($stale) => $stale->where('status', ShipmentConfirmation::SENDING)->where('updated_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES))))
            ->update([
                'status' => ShipmentConfirmation::SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]) === 1;
    }

    private function release(ShipmentConfirmation $confirmation, string $status, string $error): void
    {
        $confirmation->forceFill(['status' => $status, 'last_error' => mb_substr($error, 0, 2000)])->save();
    }

    private function log(Connection $connection, string $level, string $message, ShipmentConfirmation $confirmation, string $action): void
    {
        $this->recorder->log($connection, null, $level, $message, [
            'entity' => OrderImporter::ENTITY,
            'external_id' => $confirmation->amazon_order_id,
            'internal_id' => $confirmation->order_id,
            'action' => $action,
        ]);
    }
}
