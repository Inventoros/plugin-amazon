<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Http\Controllers;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inventoros\Plugins\Amazon\AmazonPlugin;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Models\FbaSnapshot;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\SpApi\Region;
use Inventoros\Plugins\Amazon\Support\Core;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Sync\FbaInventory;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;

/**
 * Props of the plugin's pages. register_page() calls these only for users
 * who passed the page permission; every query is limited to the viewer's
 * organization, and no credential ever leaves the server.
 */
final class PagesController
{
    private const PER_PAGE = 50;

    /**
     * @return array<string, mixed>
     */
    public static function overview(Request $request, User $user): array
    {
        $organizationId = (int) $user->organization_id;
        $health = app(ConnectionHealth::class);

        $connections = Connection::query()
            ->forOrganization($organizationId)
            ->where('status', '!=', Connection::DISCONNECTED)
            ->orderBy('name')
            ->get()
            ->map(fn (Connection $connection) => self::connection($connection) + [
                'health' => $health->summary($connection),
                'review' => Mapping::query()->where('connection_id', $connection->id)->whereIn('entity', Listings::ENTITIES)
                    ->whereIn('status', Mapping::NEEDS_REVIEW)->count(),
                'shipments_waiting' => ShipmentConfirmation::query()->where('connection_id', $connection->id)
                    ->whereIn('status', [ShipmentConfirmation::PENDING, ShipmentConfirmation::SKIPPED, ShipmentConfirmation::FAILED])->count(),
                'fba' => FbaInventory::totals($connection),
            ])
            ->values()
            ->all();

        return [
            'connections' => $connections,
            'canManage' => Permissions::canManage($user),
            'regions' => Region::catalog(),
            'defaults' => SyncPolicy::DEFAULTS,
            'importableStatuses' => SyncPolicy::IMPORTABLE_STATUSES,
            'fbaModes' => SyncPolicy::FBA_MODES,
            'warehouses' => self::warehouses($organizationId),
            'urls' => self::urls(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function mappings(Request $request, User $user): array
    {
        $organizationId = (int) $user->organization_id;
        $connections = self::connectionList($organizationId);
        $connection = self::selected($request, $organizationId, $connections);

        $entity = in_array($request->query('entity'), [...Listings::ENTITIES, OrderImporter::ENTITY], true)
            ? (string) $request->query('entity')
            : Listings::ENTITY;
        $status = in_array($request->query('status'), Mapping::STATUSES, true) ? (string) $request->query('status') : null;
        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));

        $rows = [];
        $total = 0;
        $counts = [];

        if ($connection !== null) {
            $base = Mapping::query()->forOrganization($organizationId)->where('connection_id', $connection->id)->where('entity', $entity);

            $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')
                ->map(fn ($count) => (int) $count)->all();

            $query = (clone $base)
                ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where('sku', 'like', '%'.self::escapeLike($search).'%')
                    ->orWhere('external_label', 'like', '%'.self::escapeLike($search).'%')
                    ->orWhere('external_id', $search)));

            $total = (clone $query)->count();
            $mappings = $query->orderByRaw('case when status = ? then 0 when status = ? then 1 when status = ? then 2 else 3 end', [Mapping::CONFLICT, Mapping::SUGGESTED, Mapping::UNMATCHED])
                ->orderBy('id')
                ->forPage($page, self::PER_PAGE)
                ->get();

            $rows = self::mappingRows($organizationId, $mappings);
        }

        return [
            'connections' => $connections,
            'connection' => $connection === null ? null : self::connection($connection),
            'entity' => $entity,
            'status' => $status,
            'search' => $search,
            'rows' => $rows,
            'counts' => $counts,
            'pagination' => ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total],
            'canManage' => Permissions::canManage($user),
            'urls' => self::urls(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function activity(Request $request, User $user): array
    {
        $organizationId = (int) $user->organization_id;
        $connections = self::connectionList($organizationId);
        $connection = self::selected($request, $organizationId, $connections);
        $tab = in_array($request->query('tab'), ['runs', 'errors', 'failed', 'shipments'], true) ? (string) $request->query('tab') : 'runs';
        $page = max(1, (int) $request->query('page', 1));

        $runs = [];
        $logs = [];
        $deadLetters = [];
        $shipments = [];
        $run = null;
        $total = 0;

        if ($connection !== null) {
            if ($tab === 'runs') {
                $query = SyncRun::query()->forOrganization($organizationId)->where('connection_id', $connection->id);
                $total = (clone $query)->count();
                $runs = $query->latest('id')->forPage($page, self::PER_PAGE)->get()->map(fn (SyncRun $r) => self::runRow($r))->all();

                $runId = (int) $request->query('run', 0);
                if ($runId > 0) {
                    $selected = SyncRun::query()->forOrganization($organizationId)->where('connection_id', $connection->id)->find($runId);
                    if ($selected !== null) {
                        $run = self::runRow($selected) + [
                            'logs' => $selected->logs()->orderBy('id')->limit(500)->get()->map(fn (SyncLog $l) => self::logRow($l))->all(),
                        ];
                    }
                }
            } elseif ($tab === 'errors') {
                $query = SyncLog::query()->forOrganization($organizationId)->where('connection_id', $connection->id)
                    ->whereIn('level', [SyncLog::WARNING, SyncLog::ERROR]);
                $total = (clone $query)->count();
                $logs = $query->latest('id')->forPage($page, self::PER_PAGE)->get()->map(fn (SyncLog $l) => self::logRow($l))->all();
            } elseif ($tab === 'shipments') {
                $query = ShipmentConfirmation::query()->forOrganization($organizationId)->where('connection_id', $connection->id);
                $total = (clone $query)->count();
                $orders = Core::orders($organizationId)->whereIn('id', (clone $query)->select('order_id'))->pluck('order_number', 'id');
                $shipments = $query->latest('id')->forPage($page, self::PER_PAGE)->get()->map(fn (ShipmentConfirmation $c) => [
                    'id' => $c->id,
                    'amazon_order_id' => $c->amazon_order_id,
                    'order_number' => $orders[$c->order_id] ?? null,
                    'order_url' => route('orders.show', $c->order_id),
                    'shipment_id' => $c->shipment_id,
                    'status' => $c->status,
                    'attempts' => $c->attempts,
                    'carrier' => $c->package['carrier_name'] ?? $c->package['carrier_code'] ?? null,
                    'tracking_number' => $c->package['tracking_number'] ?? null,
                    'error' => $c->last_error,
                    'confirmed_at' => $c->confirmed_at?->toIso8601String(),
                    'updated_at' => $c->updated_at?->toIso8601String(),
                ])->all();
            } else {
                $query = DeadLetter::query()->forOrganization($organizationId)->where('connection_id', $connection->id)->whereNull('resolved_at');
                $total = (clone $query)->count();
                $deadLetters = $query->latest('id')->forPage($page, self::PER_PAGE)->get()->map(fn (DeadLetter $d) => [
                    'id' => $d->id,
                    'kind' => $d->kind,
                    'reference' => $d->reference,
                    'error' => $d->error,
                    'attempts' => $d->attempts,
                    'failed_at' => $d->failed_at?->toIso8601String(),
                ])->all();
            }
        }

        return [
            'connections' => $connections,
            'connection' => $connection === null ? null : self::connection($connection),
            'health' => $connection === null ? null : app(ConnectionHealth::class)->summary($connection),
            'tab' => $tab,
            'runs' => $runs,
            'run' => $run,
            'logs' => $logs,
            'deadLetters' => $deadLetters,
            'shipments' => $shipments,
            'pagination' => ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total],
            'canManage' => Permissions::canManage($user),
            'urls' => self::urls(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fba(Request $request, User $user): array
    {
        $organizationId = (int) $user->organization_id;
        $connections = self::connectionList($organizationId);
        $connection = self::selected($request, $organizationId, $connections);
        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));

        $rows = [];
        $total = 0;
        $totals = null;

        if ($connection !== null) {
            $query = FbaSnapshot::query()->forOrganization($organizationId)->where('connection_id', $connection->id)
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where('seller_sku', 'like', '%'.self::escapeLike($search).'%')
                    ->orWhere('product_name', 'like', '%'.self::escapeLike($search).'%')
                    ->orWhere('asin', $search)));

            $total = (clone $query)->count();
            $totals = FbaInventory::totals($connection);
            $snapshots = $query->orderBy('seller_sku')->forPage($page, self::PER_PAGE)->get();
            $mapped = Mapping::query()->where('connection_id', $connection->id)->whereIn('entity', Listings::ENTITIES)
                ->whereIn('external_id', $snapshots->pluck('seller_sku'))->get()->keyBy('external_id');
            $internal = collect(self::mappingRows($organizationId, $mapped->values()))->keyBy('external_id');

            $rows = $snapshots->map(fn (FbaSnapshot $s) => [
                'id' => $s->id,
                'sku' => $s->seller_sku,
                'asin' => $s->asin,
                'fn_sku' => $s->fn_sku,
                'name' => $s->product_name,
                'condition' => $s->condition,
                'fulfillable' => $s->fulfillable,
                'inbound' => $s->inbound(),
                'reserved' => $s->reserved,
                'unfulfillable' => $s->unfulfillable,
                'researching' => $s->researching,
                'total' => $s->total,
                'mapping_status' => $mapped->get($s->seller_sku)?->status,
                'internal' => $internal->get($s->seller_sku)['internal'] ?? null,
                'reconciled_at' => $s->reconciled_at?->toIso8601String(),
                'captured_at' => $s->captured_at?->toIso8601String(),
            ])->all();
        }

        return [
            'connections' => $connections,
            'connection' => $connection === null ? null : self::connection($connection),
            'search' => $search,
            'rows' => $rows,
            'totals' => $totals,
            'pagination' => ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total],
            'canManage' => Permissions::canManage($user),
            'urls' => self::urls(),
        ];
    }

    /**
     * What the browser may know about a connection: never the credentials,
     * only whether each one is set.
     *
     * @return array<string, mixed>
     */
    public static function connection(Connection $connection): array
    {
        $remote = $connection->remote ?? [];
        $policy = SyncPolicy::for($connection);

        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'region' => $policy->region(),
            'region_name' => Region::NAMES[$policy->region()],
            'seller_id' => $policy->sellerId(),
            'status' => $connection->status,
            'settings' => $policy->all(),
            'marketplaces' => array_map(fn (string $id) => ['id' => $id, 'name' => Region::marketplaceName($id)], $policy->marketplaceIds()),
            'participations' => array_values((array) ($remote['marketplaces'] ?? [])),
            'store_name' => $remote['store_name'] ?? null,
            'currency' => $remote['currency'] ?? null,
            'has_client_id' => $connection->hasCredential('client_id'),
            'has_client_secret' => $connection->hasCredential('client_secret'),
            'has_refresh_token' => $connection->hasCredential('refresh_token'),
            'last_tested_at' => $connection->last_tested_at?->toIso8601String(),
            'created_at' => $connection->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function urls(): array
    {
        return [
            'overview' => route(AmazonPlugin::ROUTE.'overview'),
            'mappings' => route(AmazonPlugin::ROUTE.'mappings'),
            'activity' => route(AmazonPlugin::ROUTE.'activity'),
            'fba' => route(AmazonPlugin::ROUTE.'fba'),
            'connections' => route(AmazonPlugin::ROUTE.'actions.connections.store'),
            'actions' => url(AmazonPlugin::URI.'/actions'),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, seller_id: string, region: string, status: string}>
     */
    private static function connectionList(int $organizationId): array
    {
        return Connection::query()->forOrganization($organizationId)->where('status', '!=', Connection::DISCONNECTED)->orderBy('name')->get()
            ->map(fn (Connection $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'seller_id' => SyncPolicy::for($c)->sellerId(),
                'region' => SyncPolicy::for($c)->region(),
                'status' => $c->status,
            ])
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     */
    private static function selected(Request $request, int $organizationId, array $connections): ?Connection
    {
        $id = (int) $request->query('connection', $connections[0]['id'] ?? 0);

        return $id > 0 ? Connection::query()->forOrganization($organizationId)->where('status', '!=', Connection::DISCONNECTED)->find($id) : null;
    }

    /**
     * @param  Collection<int, Mapping>  $mappings
     * @return array<int, array<string, mixed>>
     */
    private static function mappingRows(int $organizationId, Collection $mappings): array
    {
        $ids = fn (string $type) => $mappings->where('internal_type', $type)->pluck('internal_id')->filter()->unique()->values()->all();

        $products = Core::products($organizationId)->whereIn('id', $ids('product'))->get(['id', 'name', 'sku', 'stock'])->keyBy('id');
        $variants = Core::variants($organizationId)->whereIn('id', $ids('variant'))->with('product:id,name')->get()->keyBy('id');
        $orders = Core::orders($organizationId)->whereIn('id', $ids('order'))->get(['id', 'order_number', 'status'])->keyBy('id');

        return $mappings->map(function (Mapping $m) use ($products, $variants, $orders) {
            $internal = null;

            if ($m->internal_id !== null) {
                $internal = match ($m->internal_type) {
                    'product' => ($p = $products->get($m->internal_id)) instanceof Product
                        ? ['label' => $p->name, 'sku' => $p->sku, 'stock' => (int) $p->stock, 'url' => route('products.show', $p->id)] : null,
                    'variant' => ($v = $variants->get($m->internal_id)) instanceof ProductVariant
                        ? ['label' => trim(($v->product?->name ?? '').' / '.($v->title ?? ''), ' /'), 'sku' => $v->sku, 'stock' => (int) $v->stock, 'url' => route('products.show', $v->product_id)] : null,
                    'order' => ($o = $orders->get($m->internal_id)) !== null
                        ? ['label' => $o->order_number, 'status' => $o->status instanceof \BackedEnum ? $o->status->value : (string) $o->status, 'url' => route('orders.show', $o->id)] : null,
                    default => null,
                };
            }

            return [
                'id' => $m->id,
                'entity' => $m->entity,
                'external_id' => $m->external_id,
                'external_label' => $m->external_label,
                'sku' => $m->sku,
                'status' => $m->status,
                'internal_type' => $m->internal_type,
                'internal_id' => $m->internal_id,
                'internal' => $internal,
                'asin' => $m->meta('asin'),
                'mfn' => $m->meta('mfn'),
                'afn' => $m->meta('afn'),
                'amazon_quantity' => $m->meta('amazon_quantity'),
                'order_status' => $m->meta('status'),
                'ignored_reason' => $m->meta('ignored_reason'),
                'conflict' => $m->meta('conflict'),
                'synced_at' => $m->synced_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function runRow(SyncRun $run): array
    {
        return [
            'id' => $run->id,
            'type' => $run->type,
            'resource' => $run->resource,
            'trigger' => $run->trigger,
            'status' => $run->status,
            'processed' => $run->processed,
            'created' => $run->created,
            'updated' => $run->updated,
            'skipped' => $run->skipped,
            'failed' => $run->failed,
            'error_summary' => $run->error_summary,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function logRow(SyncLog $log): array
    {
        return [
            'id' => $log->id,
            'level' => $log->level,
            'entity' => $log->entity,
            'external_id' => $log->external_id,
            'internal_id' => $log->internal_id,
            'action' => $log->action,
            'message' => $log->message,
            'run_id' => $log->sync_run_id,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private static function warehouses(int $organizationId): array
    {
        return Core::warehouses($organizationId)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($w) => ['id' => (int) $w->id, 'name' => (string) $w->name])->values()->all();
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
