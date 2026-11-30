<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\StockAdjustment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Support\Core;

/**
 * Fulfillment by Amazon inventory: awareness first, stock only on request.
 *
 * Every FBA read replaces the connection's snapshot of each seller SKU
 * (fulfillable, inbound, reserved, unfulfillable, researching). Snapshots
 * are shown on the FBA page and in reports; on their own they never change
 * Inventoros stock, because those units sit in Amazon's fulfillment
 * centres, not in any Inventoros warehouse.
 *
 * Reconciling is opt-in (SyncPolicy fba_mode "reconcile" with a warehouse
 * dedicated to Amazon FBA): the fulfillable quantity of each mapped
 * product is then kept in that warehouse, the difference booked as one
 * audited stock adjustment (type "correction") through core's
 * StockAdjustment::adjust() into a bin of that warehouse, under a row lock,
 * attributed to the connection's user. The FBA warehouse is excluded from
 * the merchant-fulfilled quantity (StockScope), so FBA units are never
 * offered as merchant-fulfilled stock. Variants carry no location
 * breakdown in core, and kits sold from components keep no stock of their
 * own (KitStock), so those listings are displayed only.
 */
final class FbaInventory
{
    public const ADJUSTMENT_TYPE = 'correction';

    public const REASON = 'Amazon FBA reconcile';

    public function __construct(
        private readonly Listings $listings,
        private readonly StockScope $scope,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * Store one summary and, when reconciling, apply it.
     *
     * @param  array<string, mixed>  $summary  Normalizer::fbaSummary() shape
     * @return string the run counter to bump (created, updated, skipped)
     */
    public function ingest(Connection $connection, array $summary, ?SyncRun $run = null): string
    {
        $sku = (string) ($summary['sku'] ?? '');

        if ($sku === '') {
            return 'skipped';
        }

        $policy = SyncPolicy::for($connection);
        $snapshot = FbaSnapshot::query()->where('connection_id', $connection->id)->where('seller_sku', $sku)->first()
            ?? new FbaSnapshot(['organization_id' => $connection->organization_id, 'connection_id' => $connection->id, 'seller_sku' => $sku]);
        $created = ! $snapshot->exists;

        $snapshot->fill([
            'marketplace_id' => (string) ($policy->primaryMarketplace() ?? ''),
            'asin' => $summary['asin'] ?? null,
            'fn_sku' => $summary['fn_sku'] ?? null,
            'condition' => $summary['condition'] ?? null,
            'product_name' => isset($summary['name']) ? mb_substr((string) $summary['name'], 0, 255) : null,
            'fulfillable' => (int) ($summary['fulfillable'] ?? 0),
            'inbound_working' => (int) ($summary['inbound_working'] ?? 0),
            'inbound_shipped' => (int) ($summary['inbound_shipped'] ?? 0),
            'inbound_receiving' => (int) ($summary['inbound_receiving'] ?? 0),
            'reserved' => (int) ($summary['reserved'] ?? 0),
            'unfulfillable' => (int) ($summary['unfulfillable'] ?? 0),
            'researching' => (int) ($summary['researching'] ?? 0),
            'total' => (int) ($summary['total'] ?? 0),
            'amazon_updated_at' => isset($summary['updated_at']) ? Carbon::parse($summary['updated_at']) : null,
            'captured_at' => now(),
        ]);
        $snapshot->save();

        // An FBA SKU the listings read has not seen yet still gets a mapping
        // row, so it can be reviewed and linked.
        if ($this->listings->forFba($connection, $sku) === null) {
            $this->listings->ingest($connection, [
                'sku' => $sku,
                'asin' => $summary['asin'] ?? null,
                'name' => $summary['name'] ?? '',
                'condition' => $summary['condition'] ?? null,
                'channels' => ['AMAZON'],
                'mfn' => false,
                'afn' => true,
                'quantity' => null,
                'status' => [],
            ], $run);
        }

        if ($policy->reconcilesFba()) {
            $this->reconcile($connection, $snapshot, $run);
        }

        return $created ? 'created' : 'updated';
    }

    /**
     * Keep the dedicated FBA warehouse at Amazon's fulfillable quantity.
     *
     * @return string applied, unchanged or skipped
     */
    public function reconcile(Connection $connection, FbaSnapshot $snapshot, ?SyncRun $run = null): string
    {
        $mapping = $this->listings->forFba($connection, $snapshot->seller_sku);

        if ($mapping === null || ! $mapping->isMapped()) {
            return 'skipped';
        }

        if ($mapping->internal_type !== 'product') {
            $this->noteDisplayOnly($connection, $mapping, $snapshot, $run, 'fba_variant_noted', 'a variant, and core keeps variant stock without warehouses');

            return 'skipped';
        }

        $mapped = Core::products($connection->organization_id)->find($mapping->internal_id);

        if ($mapped instanceof Product && KitStock::isKit($mapped)) {
            $this->noteDisplayOnly($connection, $mapping, $snapshot, $run, 'fba_kit_noted', 'a kit, which keeps no stock of its own');

            return 'skipped';
        }

        $actor = Core::actor($connection);
        $target = max(0, $snapshot->fulfillable);

        $outcome = DB::transaction(function () use ($connection, $mapping, $snapshot, $target, $actor) {
            $product = Core::products($connection->organization_id)->lockForUpdate()->find($mapping->internal_id);

            if (! $product instanceof Product) {
                return 'skipped';
            }

            $delta = $target - $this->scope->fbaQuantity($connection, $product);

            if ($delta === 0) {
                return 'unchanged';
            }

            StockAdjustment::adjust(
                $product,
                $delta,
                self::ADJUSTMENT_TYPE,
                self::REASON,
                "Amazon FBA fulfillable quantity {$target} for {$snapshot->seller_sku}",
                null,
                true,
                $actor,
                $this->scope->fbaBin($connection, $product),
            );

            return 'applied';
        });

        $snapshot->forceFill(['reconciled_at' => now(), 'reconciled_quantity' => $target])->save();

        if ($outcome === 'applied') {
            $this->recorder->log($connection, $run, 'info', "Set the Amazon FBA warehouse to {$target} of {$snapshot->seller_sku}.", [
                'entity' => $mapping->entity, 'external_id' => $snapshot->seller_sku, 'internal_id' => $mapping->internal_id, 'action' => 'fba_reconcile',
            ]);
        }

        return $outcome;
    }

    /**
     * Say once, in the history, why a listing's FBA stock is not reconciled.
     */
    private function noteDisplayOnly(Connection $connection, Mapping $mapping, FbaSnapshot $snapshot, ?SyncRun $run, string $flag, string $why): void
    {
        if ($mapping->meta($flag) === true) {
            return;
        }

        $this->recorder->log($connection, $run, 'info', "FBA stock of {$snapshot->seller_sku} is shown only: it is mapped to {$why}.", [
            'entity' => $mapping->entity, 'external_id' => $snapshot->seller_sku, 'internal_id' => $mapping->internal_id, 'action' => 'fba_display_only',
        ]);
        $mapping->meta = array_merge($mapping->meta ?? [], [$flag => true]);
        $mapping->save();
    }

    /**
     * Totals of the connection's latest snapshots, for the health views.
     *
     * @return array{skus: int, fulfillable: int, inbound: int, reserved: int, unfulfillable: int, captured_at: string|null}
     */
    public static function totals(Connection $connection): array
    {
        $row = FbaSnapshot::query()->where('connection_id', $connection->id)
            ->selectRaw('count(*) as skus, coalesce(sum(fulfillable), 0) as fulfillable, coalesce(sum(inbound_working + inbound_shipped + inbound_receiving), 0) as inbound, coalesce(sum(reserved), 0) as reserved, coalesce(sum(unfulfillable), 0) as unfulfillable, max(captured_at) as captured_at')
            ->first();

        return [
            'skus' => (int) ($row->skus ?? 0),
            'fulfillable' => (int) ($row->fulfillable ?? 0),
            'inbound' => (int) ($row->inbound ?? 0),
            'reserved' => (int) ($row->reserved ?? 0),
            'unfulfillable' => (int) ($row->unfulfillable ?? 0),
            'captured_at' => $row?->captured_at === null ? null : Carbon::parse($row->captured_at)->toIso8601String(),
        ];
    }
}
