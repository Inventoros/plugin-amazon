<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\Amazon\AmazonPlugin;
use Inventoros\Plugins\Amazon\Jobs\ConfirmShipment;
use Inventoros\Plugins\Amazon\Jobs\ImportOrder;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\Amazon\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\Amazon\Kit\Jobs\TestConnection;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\SpApi\Region;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Inventoros\Plugins\Amazon\Sync\SkuMatcher;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use InvalidArgumentException;

/**
 * Every write the pages make, under /p/amazon/actions (web group:
 * session, CSRF, sign-in). Each one checks amazon.manage on the server and
 * loads records only from the user's organization (another organization's
 * id is a 404). Nothing here calls Amazon: tests, syncs, pushes and
 * confirmations are queued.
 */
final class ActionsController extends Controller
{
    private const CREDENTIALS = ['client_id', 'client_secret', 'refresh_token'];

    public function storeConnection(Request $request): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $data = $this->validateConnection($request, null);
        $organizationId = (int) $user->organization_id;
        $account = $data['region'].':'.$data['seller_id'];

        if (Connection::query()->forOrganization($organizationId)->where('shop_domain', $account)->exists()) {
            throw ValidationException::withMessages(['seller_id' => __('amazon::messages.account_taken')]);
        }

        $connection = Connection::create([
            'organization_id' => $organizationId,
            'acting_user_id' => $user->id,
            'name' => $data['name'],
            'shop_domain' => $account,
            'credentials' => [
                'client_id' => trim($data['client_id']),
                'client_secret' => trim($data['client_secret']),
                'refresh_token' => trim($data['refresh_token']),
            ],
            'status' => Connection::PENDING,
            'settings' => SyncPolicy::sanitize($data + ['orders_since' => $data['orders_since'] ?? now()->toDateString()]),
        ]);

        TestConnection::dispatch($connection->id, $user->id);

        return back()->with('success', __('amazon::messages.connection_saved'));
    }

    public function updateConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);
        $data = $this->validateConnection($request, $record);

        $credentials = $record->credentials ?? [];
        $retest = false;

        foreach (self::CREDENTIALS as $key) {
            if (trim((string) ($data[$key] ?? '')) !== '') {
                $credentials[$key] = trim((string) $data[$key]);
                $retest = true;
            }
        }

        $before = SyncPolicy::for($record);
        $settings = SyncPolicy::sanitize($data, $record->settings ?? []);

        $record->forceFill([
            'name' => $data['name'],
            'acting_user_id' => $user->id,
            'credentials' => $credentials,
            'settings' => $settings,
        ]);

        $after = SyncPolicy::for($record);
        $retest = $retest || $before->marketplaceIds() !== $after->marketplaceIds();

        if ($retest) {
            $record->status = Connection::PENDING;
        }

        $record->save();

        if ($retest) {
            TestConnection::dispatch($record->id, $user->id);
        } elseif ($before->stockWarehouses() !== $after->stockWarehouses()
            || $before->stockBuffer() !== $after->stockBuffer()
            || $before->fbaWarehouseId() !== $after->fbaWarehouseId()
            || (! $before->pushesStock() && $after->pushesStock())) {
            // What Amazon should show changed: push every mapped listing.
            $this->queueFullPush($record);
        }

        return back()->with('success', __('amazon::messages.connection_updated'));
    }

    public function testConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        TestConnection::dispatch($this->connection($request, $connection)->id, $user->id);

        return back()->with('success', __('amazon::messages.test_queued'));
    }

    public function resumeConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        app(ConnectionHealth::class)->resume($this->connection($request, $connection));

        return back()->with('success', __('amazon::messages.resumed'));
    }

    /**
     * Remove the connection and everything the plugin kept for it
     * (credentials, mappings, history, queued work, FBA snapshots,
     * shipment confirmations). Nothing is registered at Amazon, so nothing
     * needs removing there; revoke the app's authorization in Seller
     * Central to cut its access too. Orders and stock changes it made are
     * core records and stay.
     */
    public function destroyConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->connection($request, $connection)->delete();

        return redirect()->route(AmazonPlugin::ROUTE.'overview')->with('success', __('amazon::messages.connection_removed'));
    }

    public function sync(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $data = $request->validate([
            'resource' => ['required', Rule::in(['all', ...RunSync::RESOURCES])],
            'mode' => ['nullable', Rule::in(RunSync::MODES)],
        ]);

        if (! $record->canSync()) {
            return back()->with('error', __('amazon::messages.cannot_sync'));
        }

        $resources = $data['resource'] === 'all' ? RunSync::RESOURCES : [$data['resource']];

        RunSync::dispatch($record->id, $resources, $data['mode'] ?? 'manual', 'user', $user->id);

        return back()->with('success', __('amazon::messages.sync_queued'));
    }

    public function confirmMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->status !== Mapping::SUGGESTED || $row->internal_id === null) {
            return back()->with('error', __('amazon::messages.nothing_to_confirm'));
        }

        app(MappingStore::class)->mark($row, Mapping::MAPPED);
        $this->afterLink($row);

        return back()->with('success', __('amazon::messages.mapping_confirmed'));
    }

    public function confirmAll(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $count = 0;
        Mapping::query()->forOrganization($record->organization_id)->where('connection_id', $record->id)
            ->whereIn('entity', Listings::ENTITIES)->where('status', Mapping::SUGGESTED)->whereNotNull('internal_id')
            ->orderBy('id')
            ->each(function (Mapping $row) use (&$count) {
                app(MappingStore::class)->mark($row, Mapping::MAPPED);
                $this->afterLink($row);
                $count++;
            });

        return back()->with('success', __('amazon::messages.mappings_confirmed', ['count' => $count]));
    }

    /**
     * Link an Amazon seller SKU to the Inventoros product or variant with
     * the given SKU (seller SKUs often differ from warehouse SKUs).
     */
    public function linkMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if (! in_array($row->entity, Listings::ENTITIES, true)) {
            return back()->with('error', __('amazon::messages.cannot_link'));
        }

        $data = $request->validate(['sku' => ['required', 'string', 'max:191']]);
        $candidates = SkuMatcher::candidates((int) $row->organization_id, $data['sku']);

        if (count($candidates) !== 1) {
            throw ValidationException::withMessages(['sku' => count($candidates) === 0
                ? __('amazon::messages.sku_not_found')
                : __('amazon::messages.sku_ambiguous')]);
        }

        try {
            app(MappingStore::class)->link($row, $candidates[0]['type'], $candidates[0]['id'], Mapping::MAPPED);
        } catch (MappingConflict $conflict) {
            throw ValidationException::withMessages(['sku' => $conflict->getMessage()]);
        }

        $meta = $row->meta ?? [];
        unset($meta['conflict']);
        $row->forceFill(['meta' => $meta])->save();
        $this->afterLink($row);

        return back()->with('success', __('amazon::messages.mapping_linked'));
    }

    public function ignoreMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->entity === OrderImporter::ENTITY && $row->internal_id !== null) {
            return back()->with('error', __('amazon::messages.cannot_ignore_imported'));
        }

        app(MappingStore::class)->unlink($row, Mapping::IGNORED);

        return back()->with('success', __('amazon::messages.mapping_ignored'));
    }

    /**
     * Drop the link and match again by SKU.
     */
    public function resetMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if (! in_array($row->entity, Listings::ENTITIES, true)) {
            return back()->with('error', __('amazon::messages.cannot_reset_order'));
        }

        app(MappingStore::class)->unlink($row, Mapping::UNMATCHED);
        app(Listings::class)->match(Connection::query()->forOrganization((int) $row->organization_id)->findOrFail($row->connection_id), $row->refresh());

        return back()->with('success', __('amazon::messages.mapping_reset'));
    }

    /**
     * Manual resync of one record: push a listing's quantity again, or
     * re-read and import an order.
     */
    public function resyncMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);
        $connection = Connection::query()->forOrganization((int) $row->organization_id)->findOrFail($row->connection_id);

        if (! $connection->canSync()) {
            return back()->with('error', __('amazon::messages.cannot_sync'));
        }

        if ($row->entity === OrderImporter::ENTITY) {
            ImportOrder::dispatch($connection->id, $row->external_id);

            return back()->with('success', __('amazon::messages.resync_queued'));
        }

        if ($row->entity === Listings::ENTITY && $row->isMapped() && $row->meta('mfn') === true && SyncPolicy::for($connection)->pushesStock()) {
            app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject((string) $row->internal_type, (int) $row->internal_id));
            PushInventory::dispatch($connection->id);

            return back()->with('success', __('amazon::messages.resync_queued'));
        }

        return back()->with('error', __('amazon::messages.cannot_resync'));
    }

    public function retryDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $letter = $this->deadLetter($request, $deadLetter);

        try {
            app(DeadLetterQueue::class)->retry($letter, $user->id);
        } catch (InvalidArgumentException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', __('amazon::messages.retry_queued'));
    }

    public function dismissDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        app(DeadLetterQueue::class)->dismiss($this->deadLetter($request, $deadLetter), $user->id);

        return back()->with('success', __('amazon::messages.dismissed'));
    }

    /**
     * Send a shipment confirmation again (it failed, or was skipped for a
     * missing tracking number that has since been added).
     */
    public function retryShipment(Request $request, int $confirmation): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = ShipmentConfirmation::query()->forOrganization((int) $request->user()->organization_id)->findOrFail($confirmation);

        if (! in_array($row->status, [ShipmentConfirmation::FAILED, ShipmentConfirmation::SKIPPED, ShipmentConfirmation::PENDING], true)) {
            return back()->with('error', __('amazon::messages.shipment_not_retryable'));
        }

        ConfirmShipment::dispatch($row->connection_id, $row->id);

        return back()->with('success', __('amazon::messages.retry_queued'));
    }

    private function afterLink(Mapping $row): void
    {
        if ($row->entity !== Listings::ENTITY || ! $row->isMapped() || $row->meta('mfn') !== true) {
            return;
        }

        $connection = Connection::query()->find($row->connection_id);

        if ($connection !== null && $connection->status === Connection::CONNECTED && SyncPolicy::for($connection)->pushesStock()) {
            $delay = SyncPolicy::for($connection)->pushDelay();
            app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject((string) $row->internal_type, (int) $row->internal_id), [], $delay);
            PushInventory::dispatch($connection->id)->delay(now()->addSeconds($delay));
        }
    }

    private function queueFullPush(Connection $connection): void
    {
        if ($connection->status === Connection::CONNECTED && SyncPolicy::for($connection)->pushesStock()
            && app(InventoryPush::class)->queueAll($connection) > 0) {
            PushInventory::dispatch($connection->id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateConnection(Request $request, ?Connection $existing): array
    {
        $new = $existing === null;
        $required = $new ? 'required' : 'nullable';
        $organizationId = (int) $request->user()->organization_id;
        $warehouse = Rule::exists('warehouses', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at');
        $region = $new ? (string) $request->input('region') : SyncPolicy::for($existing)->region();

        if ($new) {
            $request->merge(['seller_id' => strtoupper(trim((string) $request->input('seller_id', '')))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'region' => $new ? ['required', Rule::in(Region::CODES)] : ['exclude'],
            'seller_id' => $new ? ['required', 'string', 'regex:/^[A-Z0-9]{8,20}$/'] : ['exclude'],
            'client_id' => [$required, 'string', 'max:191', 'regex:/^\s*amzn1\.application-oa2-client\.[A-Za-z0-9]+\s*$/'],
            'client_secret' => [$required, 'string', 'min:16', 'max:191'],
            'refresh_token' => [$required, 'string', 'max:2048', 'regex:/^\s*Atzr\|\S+\s*$/'],
            'marketplace_ids' => ['required', 'array', 'min:1'],
            'marketplace_ids.*' => ['string', Rule::in(Region::marketplaces($region))],
            'push_stock' => ['required', 'boolean'],
            'stock_buffer' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'stock_warehouses' => ['nullable', 'array'],
            'stock_warehouses.*' => ['integer', $warehouse],
            'order_warehouse_id' => ['nullable', 'integer', $warehouse],
            'import_orders' => ['required', 'boolean'],
            'import_statuses' => ['nullable', 'array'],
            'import_statuses.*' => ['string', Rule::in(SyncPolicy::IMPORTABLE_STATUSES)],
            'orders_since' => ['nullable', 'date'],
            'request_pii' => ['nullable', 'boolean'],
            'fba_mode' => ['required', Rule::in(SyncPolicy::FBA_MODES)],
            'fba_warehouse_id' => ['nullable', 'integer', $warehouse],
            'confirm_shipments' => ['nullable', 'boolean'],
        ]);

        $stock = array_map('intval', (array) ($data['stock_warehouses'] ?? []));
        $order = isset($data['order_warehouse_id']) ? (int) $data['order_warehouse_id'] : null;
        $fba = isset($data['fba_warehouse_id']) ? (int) $data['fba_warehouse_id'] : null;

        if ($order !== null && $stock !== [] && ! in_array($order, $stock, true)) {
            throw ValidationException::withMessages(['order_warehouse_id' => __('amazon::messages.order_warehouse_outside_scope')]);
        }

        if ($data['fba_mode'] === 'reconcile') {
            if ($fba === null) {
                throw ValidationException::withMessages(['fba_warehouse_id' => __('amazon::messages.fba_warehouse_required')]);
            }

            // FBA units are in Amazon's fulfillment centres: their warehouse
            // can never be part of the merchant-fulfilled stock or receive orders.
            if (in_array($fba, $stock, true) || $fba === $order) {
                throw ValidationException::withMessages(['fba_warehouse_id' => __('amazon::messages.fba_warehouse_dedicated')]);
            }
        }

        $data['stock_warehouses'] = $stock;
        $data['order_warehouse_id'] = $order;
        $data['fba_warehouse_id'] = $data['fba_mode'] === 'reconcile' ? $fba : null;
        $data['stock_buffer'] = (int) ($data['stock_buffer'] ?? 0);
        $data['request_pii'] = (bool) ($data['request_pii'] ?? false);
        $data['confirm_shipments'] = (bool) ($data['confirm_shipments'] ?? true);

        return $data;
    }

    private function authorizeManage(Request $request): User
    {
        $user = $request->user();

        abort_unless(Permissions::canManage($user), 403);

        return $user;
    }

    private function connection(Request $request, int $id): Connection
    {
        return Connection::query()
            ->forOrganization((int) $request->user()->organization_id)
            ->where('status', '!=', Connection::DISCONNECTED)
            ->findOrFail($id);
    }

    private function mapping(Request $request, int $id): Mapping
    {
        return Mapping::query()->forOrganization((int) $request->user()->organization_id)->findOrFail($id);
    }

    private function deadLetter(Request $request, int $id): DeadLetter
    {
        return DeadLetter::query()->forOrganization((int) $request->user()->organization_id)->whereNull('resolved_at')->findOrFail($id);
    }
}
