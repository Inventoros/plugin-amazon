<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use Illuminate\Support\Collection;
use Inventoros\Plugins\Amazon\Jobs\PushItem;
use Inventoros\Plugins\Amazon\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\Amazon\Kit\Kit;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Kit\Models\SyncLog;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;

/**
 * Pushes Inventoros stock to Amazon as merchant-fulfilled quantities.
 *
 * The outbox holds one row per changed item ("p{product id}" or
 * "v{variant id}"), however many times it changed before the push ran. A
 * push reads the CURRENT quantity of each (StockScope: never a stale
 * delta) and sets it on the mapped listing with one patchListingsItem call
 * per seller SKU (the Listings Items API has no batch call; its usage plan
 * is enforced per operation). Absolute values make a retried or duplicated
 * push harmless.
 *
 * Only listings with a merchant-fulfilled offer (fulfillment channel
 * DEFAULT) are patched. A listing Amazon fulfils (FBA) is never given a
 * merchant quantity: that would add a second, merchant-fulfilled offer.
 *
 * Each row is cleared as soon as its SKU is done, so a rate limit halfway
 * through keeps what was pushed and the job resumes with the rest. A
 * listing Amazon answers INVALID for is logged, cleared, and waits in the
 * failed list as a PushItem that can be retried on its own.
 */
final class InventoryPush
{
    public const KIND = 'inventory';

    /** Used when Amazon has not told us the listing's product type. */
    public const FALLBACK_PRODUCT_TYPE = 'PRODUCT';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly MappingStore $mappings,
        private readonly Outbox $outbox,
        private readonly StockScope $scope,
        private readonly SyncRecorder $recorder,
        private readonly DeadLetterQueue $deadLetters,
    ) {}

    public static function subject(string $internalType, int $internalId): string
    {
        return ($internalType === 'variant' ? 'v' : 'p').$internalId;
    }

    /**
     * @return array{0: string, 1: int} [internal type, internal id]
     */
    public static function parse(string $subject): array
    {
        return [str_starts_with($subject, 'v') ? 'variant' : 'product', (int) substr($subject, 1)];
    }

    /**
     * Queue every mapped merchant-fulfilled listing for a full push
     * (initial sync, manual resync, settings changed).
     */
    public function queueAll(Connection $connection): int
    {
        $count = 0;

        foreach ($this->mappings->mapped($connection, Listings::ENTITY) as $mapping) {
            if ($mapping->meta('mfn') !== true) {
                continue;
            }

            $this->outbox->put($connection, self::KIND, self::subject((string) $mapping->internal_type, (int) $mapping->internal_id));
            $count++;
        }

        return $count;
    }

    /**
     * Push the given outbox rows.
     *
     * @param  Collection<int, OutboxEntry>  $entries
     */
    public function push(Connection $connection, Collection $entries, SyncRun $run): void
    {
        $client = null;

        foreach ($entries as $entry) {
            [$type, $id] = self::parse($entry->subject);
            $mapping = $this->mappings->forInternal($connection, Listings::ENTITY, $type, $id);

            if ($mapping === null) {
                $this->outbox->done($entry);

                continue;
            }

            $this->recorder->count($run, 'processed');

            if ($mapping->meta('mfn') !== true) {
                $this->recorder->count($run, 'skipped');
                $this->log($connection, $run, SyncLog::INFO, "Did not push {$mapping->sku}: it has no merchant-fulfilled offer on Amazon (Amazon fulfils it), so Inventoros never sets its quantity.", $mapping, 'skip_push');
                $this->outbox->done($entry);

                continue;
            }

            $quantity = $this->scope->quantity($connection, $type, $id);

            if ($quantity === null) {
                $this->recorder->count($run, 'skipped');
                $this->outbox->done($entry);

                continue;
            }

            $sent = KitStock::remembered($connection, $type, $id, $quantity);
            $client ??= $this->clients->make($connection);
            $result = $client->setQuantity((string) $mapping->sku, (string) ($mapping->meta('product_type') ?? self::FALLBACK_PRODUCT_TYPE), $quantity);

            if ($result['status'] !== 'ACCEPTED') {
                // Sent, though refused: the scheduled sync does not send it again (KitStock).
                $mapping->meta = array_merge($mapping->meta ?? [], ['sent_quantity' => $sent]);
                $mapping->save();

                $this->failed($connection, $run, $mapping, $entry->subject, $result['issues'] === [] ? "status {$result['status']}" : implode('; ', $result['issues']));
                $this->outbox->done($entry);

                continue;
            }

            $this->recorder->count($run, 'updated');
            $this->log($connection, $run, SyncLog::INFO, "Set the merchant-fulfilled quantity of {$mapping->sku} to {$quantity} on Amazon.", $mapping, 'push_inventory', [
                'quantity' => $quantity,
                'submission_id' => $result['submission_id'],
            ]);

            $mapping->meta = array_merge($mapping->meta ?? [], ['amazon_quantity' => $quantity, 'pushed_quantity' => $quantity, 'sent_quantity' => $sent]);
            $mapping->synced_at = now();
            $mapping->save();

            $this->outbox->done($entry);
        }
    }

    private function failed(Connection $connection, SyncRun $run, Mapping $mapping, string $subject, string $error): void
    {
        $message = "Amazon refused the quantity of {$mapping->sku}: {$error}";

        $this->recorder->count($run, 'failed');
        $this->log($connection, $run, SyncLog::ERROR, $message, $mapping, 'push_inventory');

        $letter = $this->deadLetters->record($connection, new PushItem($connection->id, $subject, (string) $mapping->sku), SyncRecorder::scrub($connection, $message));

        Kit::fire('sync_failed', $connection, $letter);
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    private function log(Connection $connection, SyncRun $run, string $level, string $message, Mapping $mapping, string $action, ?array $context = null): void
    {
        $this->recorder->log($connection, $run, $level, $message, [
            'entity' => Listings::ENTITY,
            'external_id' => $mapping->external_id,
            'internal_id' => $mapping->internal_id,
            'action' => $action,
            'context' => $context,
        ]);
    }
}
