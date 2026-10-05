<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderItemException;
use App\Exceptions\InvalidStateException;
use App\Models\Inventory\Product;
use App\Models\Order\Order;
use App\Services\OrderService;
use App\Services\ProductLocationStockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\SpApi\AmazonClient;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\SpApi\Normalizer;
use Inventoros\Plugins\Amazon\SpApi\Region;
use Inventoros\Plugins\Amazon\SpApi\RestrictedDataDenied;
use Inventoros\Plugins\Amazon\Support\Core;
use Inventoros\Plugins\Amazon\Support\Events;

/**
 * Imports merchant-fulfilled Amazon orders as Inventoros orders, exactly
 * once.
 *
 * Statuses (SyncPolicy):
 *   Unshipped, PartiallyShipped, Shipped (configurable)
 *       create the Inventoros order through core's OrderService as the
 *       connection's user: stock is locked, a ledger row is written per
 *       line, units are drawn from their bins and order_created fires.
 *       Source "amazon", external_id the AmazonOrderId, external_reference
 *       "amazon:{seller id}:{AmazonOrderId}".
 *   Pending, PendingAvailability, InvoiceUnconfirmed
 *       wait: Amazon has not authorized the payment (and shares no buyer
 *       details yet). The order is remembered and imported when a later
 *       update brings an importable status.
 *   Canceled
 *       cancels an imported order through OrderService::cancel(actor: ...),
 *       which restocks it, once. Before import it is remembered as ignored.
 * FBA orders (fulfillment channel AFN) are never imported: Amazon ships
 * them from its own stock.
 *
 * Buyer details: Amazon withholds the buyer's name, e-mail and address
 * unless the app holds an approved restricted role; with request_pii on,
 * they are read through a Restricted Data Token, and an order imports
 * without them ("Amazon customer") when Amazon refuses.
 *
 * The order mapping row is locked while the order is created, and core's
 * unique external_reference backs it up, so concurrent or repeated reads
 * create one order. Updates older than the newest one applied
 * (LastUpdateDate) are ignored. Lines whose seller SKU is not mapped stop
 * the import with an error naming the SKU; it is retried from the failed
 * list once mapped.
 *
 * The mapping keeps which Inventoros order line is which Amazon order item,
 * for shipment confirmations.
 */
final class OrderImporter
{
    public const ENTITY = 'order';

    public const SOURCE = 'amazon';

    /** Ignored for its status, so a newer update may still import it. */
    private const REVIVABLE = ['status', 'cancelled'];

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
        private readonly OrderService $orders,
        private readonly ClientFactory $clients,
        private readonly StockScope $scope,
        private readonly ProductLocationStockService $bins,
    ) {}

    public static function reference(Connection $connection, string $amazonOrderId): string
    {
        return 'amazon:'.SyncPolicy::for($connection)->sellerId().':'.$amazonOrderId;
    }

    /**
     * @param  array<string, mixed>  $order  Normalizer::order() shape
     * @return string created, cancelled, unchanged, stale or skipped
     */
    public function import(Connection $connection, array $order, ?SyncRun $run = null, ?AmazonClient $client = null): string
    {
        $id = (string) ($order['id'] ?? '');
        if ($id === '') {
            return 'skipped';
        }

        $policy = SyncPolicy::for($connection);
        $updatedAt = $this->time($order['updated_at'] ?? null);
        $status = (string) ($order['status'] ?? '');

        $existing = $this->mappings->find($connection, self::ENTITY, $id);
        if ($existing !== null && $this->mappings->isStale($existing, $updatedAt)) {
            $this->log($connection, $run, 'info', "Ignored an older update of Amazon order {$id}.", $id, $existing->internal_id, 'stale');

            return 'stale';
        }

        if ($existing !== null && $existing->internal_id !== null) {
            return $this->update($connection, $existing, $order, $updatedAt, $policy, $run);
        }

        if (($order['channel'] ?? Normalizer::MFN) !== Normalizer::MFN) {
            return $this->ignore($connection, $id, $updatedAt, 'fba', 'Amazon fulfils it from FBA stock', $run, $status);
        }

        if ($existing !== null && $existing->status === Mapping::IGNORED) {
            $revivable = in_array($existing->meta('ignored_reason'), self::REVIVABLE, true) && $policy->imports($status);

            if (! $revivable) {
                $existing->meta = array_merge($existing->meta ?? [], ['status' => $status]);
                $this->mappings->touch($existing, $updatedAt);

                return 'skipped';
            }
        }

        if (! $policy->importsOrders()) {
            return 'skipped';
        }

        if ($policy->cancels($status)) {
            return $this->ignore($connection, $id, $updatedAt, 'cancelled', 'it was canceled before it was imported', $run, $status);
        }

        if (! $policy->imports($status)) {
            $why = $policy->waits($status)
                ? "it is {$status} on Amazon (payment not yet authorized); it is imported once it moves to ".implode(', ', (array) $policy->all()['import_statuses'])
                : "its Amazon status is {$status}";

            return $this->ignore($connection, $id, $updatedAt, 'status', $why, $run, $status);
        }

        $since = $policy->ordersSince();
        $createdAt = $this->time($order['created_at'] ?? null);
        if ($since !== null && $createdAt !== null && $createdAt->lt(Carbon::parse($since)->startOfDay())) {
            return $this->ignore($connection, $id, $updatedAt, 'since', "placed before {$since}", $run, $status);
        }

        return $this->create($connection, $id, $order, $updatedAt, $policy, $run, $client ?? $this->clients->make($connection));
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function create(Connection $connection, string $id, array $order, ?Carbon $updatedAt, SyncPolicy $policy, ?SyncRun $run, AmazonClient $client): string
    {
        $actor = Core::actor($connection);
        $amazonItems = $client->orderItems($id);
        [$items, $lines] = $this->items($connection, $id, $amazonItems);

        if ($items === []) {
            return $this->ignore($connection, $id, $updatedAt, 'no_lines', 'it has no items left to ship', $run, (string) $order['status']);
        }

        $buyer = $this->buyer($connection, $id, $policy, $run, $client);
        $reference = self::reference($connection, $id);
        $mapping = $this->mappings->remember($connection, self::ENTITY, $id, ['external_label' => $id]);

        try {
            $created = DB::transaction(function () use ($connection, $mapping, $reference, $order, $items, $actor, $policy, $buyer) {
                // Serialize concurrent imports of the same order on its mapping row.
                $locked = Mapping::query()->whereKey($mapping->id)->lockForUpdate()->first();

                if ($locked->internal_id !== null) {
                    return null;
                }

                $duplicate = Core::orders($connection->organization_id)->where('external_reference', $reference)->first();
                if ($duplicate !== null) {
                    $this->mappings->link($locked, 'order', (int) $duplicate->id);

                    return null;
                }

                $fbaBefore = $this->fbaLevels($connection, $items);
                $created = $this->orders->create($this->orderData($connection, $order, $items, $reference, $policy, $buyer), $actor, self::SOURCE);
                $this->keepFbaWarehouseWhole($connection, $fbaBefore);
                $this->mappings->link($locked, 'order', (int) $created->id);

                return $created;
            });
        } catch (InsufficientStockException $error) {
            throw new PermanentError("Amazon order {$id}: not enough stock in Inventoros ({$error->getMessage()}). Adjust the stock, then retry.");
        } catch (InvalidOrderItemException|BusinessRuleException|InvalidStateException $error) {
            throw new PermanentError("Amazon order {$id}: {$error->getMessage()}");
        } catch (ValidationException $error) {
            throw new PermanentError("Amazon order {$id}: ".implode(' ', $error->validator->errors()->all()));
        }

        $mapping = $mapping->refresh();

        if ($created === null) {
            $this->mappings->touch($mapping, $updatedAt);
            $this->log($connection, $run, 'info', "Amazon order {$id} was already imported.", $id, $mapping->internal_id, 'duplicate');

            return 'unchanged';
        }

        $mapping->meta = array_merge($mapping->meta ?? [], [
            'status' => $order['status'] ?? null,
            'marketplace_id' => $order['marketplace_id'] ?? null,
            'ignored_reason' => null,
            'has_buyer_details' => $buyer !== null,
            'items' => $this->lineMap($created, $lines),
        ]);
        $this->mappings->touch($mapping, $updatedAt);

        $this->log($connection, $run, 'info', "Imported Amazon order {$id} ({$order['status']}) as {$created->order_number}.", $id, (int) $created->id, 'import_order');

        Events::orderImported($connection, $created, $order);

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function update(Connection $connection, Mapping $mapping, array $order, ?Carbon $updatedAt, SyncPolicy $policy, ?SyncRun $run): string
    {
        $core = Core::orders($connection->organization_id)->find($mapping->internal_id);
        $id = (string) $order['id'];

        if ($core === null) {
            // The Inventoros order was deleted: never re-create it.
            $this->mappings->touch($mapping, $updatedAt);

            return 'skipped';
        }

        $status = (string) ($order['status'] ?? '');
        $previous = $mapping->meta('status');
        $outcome = 'unchanged';

        if ($policy->cancels($status) && $core->status !== OrderStatus::CANCELLED) {
            try {
                $this->orders->cancel($core, actor: Core::actor($connection));
                $outcome = 'cancelled';
                $this->log($connection, $run, 'info', "Canceled order {$core->order_number} (Amazon order {$id} was canceled) and restocked it.", $id, (int) $core->id, 'cancel_order');
            } catch (InvalidStateException|BusinessRuleException $error) {
                $this->log($connection, $run, 'warning', "Amazon order {$id} was canceled, but Inventoros order {$core->order_number} cannot be canceled: {$error->getMessage()}", $id, (int) $core->id, 'cancel_order');
            }
        } elseif ($previous !== null && $previous !== $status && $status !== '') {
            $this->log($connection, $run, 'info', "Amazon order {$id} is now {$status} (Inventoros order {$core->order_number}).", $id, (int) $core->id, 'status');
        }

        $mapping->meta = array_merge($mapping->meta ?? [], ['status' => $status]);
        $this->mappings->touch($mapping, $updatedAt);

        return $outcome;
    }

    /**
     * Inventoros order lines for the Amazon items still to ship.
     *
     * @param  array<int, array<string, mixed>>  $amazonItems
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} [order lines, the Amazon item of each line]
     */
    private function items(Connection $connection, string $orderId, array $amazonItems): array
    {
        $items = [];
        $lines = [];

        foreach ($amazonItems as $line) {
            if ((int) $line['quantity'] <= 0) {
                continue;
            }

            $sku = (string) ($line['sku'] ?? '');
            $mapping = $sku === '' ? null : $this->mappings->find($connection, Listings::ENTITY, $sku);

            if ($mapping === null || ! $mapping->isMapped()) {
                throw new PermanentError("Amazon order {$orderId}: \"{$line['title']}\" (seller SKU ".($sku === '' ? 'none' : $sku).') is not mapped to an Inventoros product. Map it on the Mappings page, then retry.');
            }

            if ($mapping->internal_type === 'variant') {
                $variant = Core::variants($connection->organization_id)->find($mapping->internal_id);
                if ($variant === null) {
                    throw new PermanentError("Amazon order {$orderId}: the Inventoros variant mapped to {$sku} no longer exists. Map it again, then retry.");
                }
                $item = ['product_id' => (int) $variant->product_id, 'product_variant_id' => (int) $variant->id];
            } else {
                $item = ['product_id' => (int) $mapping->internal_id];
            }

            $item['quantity'] = (int) $line['quantity'];
            $item['unit_price'] = $line['price'];

            if ((float) $line['discount'] > 0) {
                $item['discount_type'] = 'fixed';
                $item['discount_value'] = $line['discount'];
            }

            $items[] = $item;
            $lines[] = $line;
        }

        return [$items, $lines];
    }

    /**
     * @return array{customer_name: string|null, email: string|null, address: string|null}|null
     */
    private function buyer(Connection $connection, string $id, SyncPolicy $policy, ?SyncRun $run, AmazonClient $client): ?array
    {
        if (! $policy->requestsPii()) {
            return null;
        }

        try {
            return $client->buyerDetails($id);
        } catch (RestrictedDataDenied $denied) {
            $this->log($connection, $run, 'warning', "Amazon order {$id} is imported without buyer details: {$denied->getMessage()}", $id, null, 'buyer_details');

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<int, array<string, mixed>>  $items
     * @param  array{customer_name: string|null, email: string|null, address: string|null}|null  $buyer
     * @return array<string, mixed>
     */
    private function orderData(Connection $connection, array $order, array $items, string $reference, SyncPolicy $policy, ?array $buyer): array
    {
        $created = $this->time($order['created_at'] ?? null) ?? now();
        $marketplace = Region::marketplaceName((string) ($order['marketplace_id'] ?? ''));
        $id = (string) $order['id'];

        return array_filter([
            'items' => $items,
            'customer_name' => $buyer['customer_name'] ?? 'Amazon customer',
            'customer_email' => $buyer['email'] ?? null,
            'customer_address' => $buyer['address'] ?? null,
            'status' => OrderStatus::PENDING->value,
            'order_date' => $created->toDateString(),
            'warehouse_id' => $policy->orderWarehouseId(),
            'currency' => ($order['currency'] ?? '') !== '' ? $order['currency'] : null,
            'notes' => "Imported from Amazon order {$id} ({$marketplace}).",
            'external_id' => $id,
            'external_reference' => $reference,
            'metadata' => [
                'amazon' => [
                    'connection_id' => $connection->id,
                    'seller_id' => SyncPolicy::for($connection)->sellerId(),
                    'order_id' => $id,
                    'marketplace_id' => $order['marketplace_id'] ?? null,
                    'status' => $order['status'] ?? null,
                    'fulfillment_channel' => $order['channel'] ?? null,
                    'is_prime' => $order['is_prime'] ?? false,
                    'is_business' => $order['is_business'] ?? false,
                    'ship_service_level' => $order['ship_service_level'] ?? null,
                    'latest_ship_date' => $order['latest_ship_date'] ?? null,
                    'total' => $order['total'] ?? null,
                    'buyer_details' => $buyer !== null,
                ],
            ],
        ], fn ($value) => $value !== null);
    }

    /**
     * Which Inventoros order line is which Amazon order item, in the order
     * they were created (OrderService creates lines in input order).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array{order_item_id: int, amazon_order_item_id: string, sku: string|null, quantity: int}>
     */
    private function lineMap(Order $order, array $lines): array
    {
        $map = [];

        foreach ($order->items()->orderBy('id')->get() as $index => $orderItem) {
            $line = $lines[$index] ?? null;

            if ($line === null) {
                continue;
            }

            $map[] = [
                'order_item_id' => (int) $orderItem->id,
                'amazon_order_item_id' => (string) $line['id'],
                'sku' => $line['sku'] ?? null,
                'quantity' => (int) $line['quantity'],
            ];
        }

        return $map;
    }

    /**
     * What the FBA warehouse holds of each product an order takes, before
     * the order is created (reconcile mode only).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, int> product id => FBA on-hand
     */
    private function fbaLevels(Connection $connection, array $items): array
    {
        if (SyncPolicy::for($connection)->fbaWarehouseId() === null) {
            return [];
        }

        $levels = [];

        foreach ($items as $item) {
            if (isset($item['product_variant_id'])) {
                continue;
            }

            $product = Core::products($connection->organization_id)->find($item['product_id']);

            if ($product instanceof Product) {
                $levels[(int) $product->id] = $this->scope->fbaQuantity($connection, $product);
            }
        }

        return $levels;
    }

    /**
     * Core draws an order's units from the product's bins by warehouse
     * priority, whatever warehouse the order names. A merchant-fulfilled
     * order must never take units out of the FBA warehouse (they are in
     * Amazon's fulfillment centre), so any units it drew from there are
     * moved back from the product's other bins (a bin move: the product's
     * total is unchanged).
     *
     * @param  array<int, int>  $before  product id => FBA on-hand before the order
     */
    private function keepFbaWarehouseWhole(Connection $connection, array $before): void
    {
        $fbaLocations = $this->scope->locationsOutsideScope($connection);

        foreach ($before as $productId => $level) {
            $product = Core::products($connection->organization_id)->find($productId);

            if (! $product instanceof Product) {
                continue;
            }

            $missing = $level - $this->scope->fbaQuantity($connection, $product);

            if ($missing <= 0) {
                continue;
            }

            $target = $this->scope->fbaBin($connection, $product);
            $sources = DB::table('product_location_stocks')
                ->where('product_id', $productId)
                ->where('quantity', '>', 0)
                ->whereNotIn('location_id', $fbaLocations === [] ? [0] : $fbaLocations)
                ->orderByDesc('quantity')
                ->get(['location_id', 'quantity']);

            foreach ($sources as $source) {
                if ($missing <= 0) {
                    break;
                }

                $take = min($missing, (int) $source->quantity);
                $this->bins->move($product, (int) $source->location_id, $target, $take);
                $missing -= $take;
            }
        }
    }

    private function ignore(Connection $connection, string $id, ?Carbon $updatedAt, string $reason, string $why, ?SyncRun $run, string $status): string
    {
        $mapping = $this->mappings->remember($connection, self::ENTITY, $id, ['external_label' => $id, 'status' => Mapping::IGNORED]);
        if ($mapping->status !== Mapping::IGNORED && $mapping->internal_id === null) {
            $this->mappings->mark($mapping, Mapping::IGNORED);
        }
        $alreadyNoted = $mapping->meta('ignored_reason') === $reason && $mapping->meta('status') === $status;
        $mapping->meta = array_merge($mapping->meta ?? [], ['ignored_reason' => $reason, 'status' => $status]);
        $this->mappings->touch($mapping, $updatedAt);

        if (! $alreadyNoted) {
            $this->log($connection, $run, 'info', "Did not import Amazon order {$id}: {$why}.", $id, null, 'skip_order');
        }

        return 'skipped';
    }

    private function log(Connection $connection, ?SyncRun $run, string $level, string $message, string $externalId, ?int $internalId, string $action): void
    {
        $this->recorder->log($connection, $run, $level, $message, [
            'entity' => self::ENTITY,
            'external_id' => $externalId,
            'internal_id' => $internalId,
            'action' => $action,
        ]);
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
