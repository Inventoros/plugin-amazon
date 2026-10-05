<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\Amazon\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\Amazon\Kit\Kit;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Kit\Sync\CursorStore;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\Sync\FbaInventory;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Throwable;

/**
 * Initial, incremental and manual sync of one or more resources, in order:
 * listings, inventory, fba, orders.
 *
 *  listings   every listing of the seller (searchListingsItems), mapped by
 *             seller SKU for review
 *  inventory  queue every mapped merchant-fulfilled listing for a full
 *             quantity push
 *  fba        FBA inventory summaries (display; reconciled into the FBA
 *             warehouse only when the connection opts in)
 *  orders     incremental: orders updated since the stored cursor
 *             (LastUpdatedAfter, with a little overlap); initial and
 *             manual: orders created since the connection's start date
 *
 * Amazon has no webhooks in the plugin's sense (its notifications go to an
 * Amazon SQS queue, see docs/sync.md); orders are polled on a schedule.
 *
 * Lists are read a page at a time (opaque page tokens) and the cursor
 * advances after each page, so a run that stops resumes where it left
 * off. After MAX_PAGES pages the job queues its own continuation (the next
 * page token), so one job never runs for long; a rate limit re-queues the
 * job at its current page. An order that cannot be imported (unmapped SKU,
 * not enough stock) fails on its own: it is logged and dead-lettered as an
 * ImportOrder job, and the rest of the run continues (the run is then
 * "partial").
 */
class RunSync extends IntegrationJob
{
    public const RESOURCES = ['listings', 'inventory', 'fba', 'orders'];

    public const MODES = ['initial', 'incremental', 'manual'];

    private const MAX_PAGES = 10;

    /** Incremental reads start a little before the cursor, for clock skew and late indexing. */
    private const OVERLAP_SECONDS = 300;

    /**
     * @param  array<int, string>  $resources
     */
    public function __construct(
        public int $connectionKey,
        public array $resources,
        public string $mode = 'incremental',
        public string $trigger = 'schedule',
        public ?int $userId = null,
        public ?string $after = null,
    ) {
        $this->resources = array_values(array_intersect(self::RESOURCES, $resources));
    }

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->resources, $this->mode, 'retry', $this->userId, $this->after];
    }

    public function reference(): ?string
    {
        return $this->mode.' sync of '.implode(', ', $this->resources);
    }

    protected function perform(Connection $connection): void
    {
        $resource = $this->resources[0] ?? null;

        if ($resource === null) {
            return;
        }

        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, $this->mode, $resource, $this->trigger, $this->userId);

        try {
            $next = match ($resource) {
                'listings' => $this->listings($connection, $run),
                'inventory' => $this->inventory($connection, $run),
                'fba' => $this->fba($connection, $run),
                'orders' => $this->orders($connection, $run),
            };
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);

        if ($next !== null) {
            dispatch(new static($this->connectionKey, $this->resources, $this->mode, $this->trigger, $this->userId, $next));

            return;
        }

        $rest = array_slice($this->resources, 1);
        if ($rest !== []) {
            dispatch(new static($this->connectionKey, $rest, $this->mode, $this->trigger, $this->userId));
        }
    }

    /**
     * @return string|null the page token to continue from
     */
    private function listings(Connection $connection, SyncRun $run): ?string
    {
        $client = app(ClientFactory::class)->make($connection);
        $listings = app(Listings::class);
        $recorder = app(SyncRecorder::class);
        $cursors = app(CursorStore::class);
        $token = $this->after;

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $page = $client->listings($token);

            foreach ($page->items as $listing) {
                $recorder->count($run, 'processed');
                $recorder->count($run, $listings->ingest($connection, $listing, $run));
            }

            $token = $page->nextToken;
            $cursors->advance($connection, 'listings', $token, now());

            if ($token === null) {
                return null;
            }
        }

        return $token;
    }

    /**
     * Queue every mapped merchant-fulfilled listing for a full push.
     */
    private function inventory(Connection $connection, SyncRun $run): ?string
    {
        $recorder = app(SyncRecorder::class);

        if (! SyncPolicy::for($connection)->pushesStock()) {
            $recorder->log($connection, $run, 'info', 'Stock push is off for this connection; nothing was queued.', ['action' => 'queue_push']);

            return null;
        }

        $queued = app(InventoryPush::class)->queueAll($connection);
        $recorder->log($connection, $run, 'info', "Queued {$queued} mapped listing(s) for a full quantity push to Amazon.", ['action' => 'queue_push']);
        $recorder->count($run, 'processed', $queued);
        $recorder->count($run, 'updated', $queued);

        if ($queued > 0 && app(Outbox::class)->hasDue($connection, InventoryPush::KIND)) {
            PushInventory::dispatch($connection->id);
        }

        return null;
    }

    /**
     * @return string|null the page token to continue from
     */
    private function fba(Connection $connection, SyncRun $run): ?string
    {
        if (! SyncPolicy::for($connection)->readsFba()) {
            return null;
        }

        $client = app(ClientFactory::class)->make($connection);
        $fba = app(FbaInventory::class);
        $recorder = app(SyncRecorder::class);
        $token = $this->after;

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $page = $client->fbaInventory($token);

            foreach ($page->items as $summary) {
                $recorder->count($run, 'processed');

                try {
                    $recorder->count($run, $fba->ingest($connection, $summary, $run));
                } catch (PermanentError $error) {
                    $recorder->count($run, 'failed');
                    $recorder->log($connection, $run, 'error', "FBA {$summary['sku']}: {$error->getMessage()}", [
                        'entity' => Listings::ENTITY, 'external_id' => $summary['sku'], 'action' => 'fba',
                    ]);
                }
            }

            $token = $page->nextToken;

            if ($token === null) {
                return null;
            }
        }

        return $token;
    }

    /**
     * @return string|null the page token to continue from
     */
    private function orders(Connection $connection, SyncRun $run): ?string
    {
        $policy = SyncPolicy::for($connection);

        if (! $policy->importsOrders()) {
            return null;
        }

        $client = app(ClientFactory::class)->make($connection);
        $cursors = app(CursorStore::class);
        $importer = app(OrderImporter::class);
        $recorder = app(SyncRecorder::class);

        $position = $cursors->position($connection, 'orders');
        $updatedSince = $this->mode === 'incremental' && $position !== null ? $this->since($position) : null;
        $start = $policy->ordersSince() ?? $connection->created_at?->toDateString() ?? now()->toDateString();
        $createdSince = $updatedSince === null ? Carbon::parse($start)->startOfDay()->utc()->format('Y-m-d\TH:i:s\Z') : null;
        $token = $this->after;

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $page = $client->orders($updatedSince, $createdSince, $token);
            $newest = null;

            foreach ($page->items as $order) {
                $recorder->count($run, 'processed');
                $newest = $this->later($newest, $order['updated_at'] ?? null);

                try {
                    $outcome = $importer->import($connection, $order, $run, $client);
                    $recorder->count($run, match ($outcome) {
                        'created' => 'created',
                        'cancelled' => 'updated',
                        default => 'skipped',
                    });
                } catch (PermanentError $error) {
                    $recorder->count($run, 'failed');
                    $recorder->log($connection, $run, 'error', $error->getMessage(), [
                        'entity' => OrderImporter::ENTITY, 'external_id' => $order['id'], 'action' => 'import_order',
                    ]);
                    $job = new ImportOrder($connection->id, (string) $order['id']);
                    $open = app(DeadLetterQueue::class)->open($connection)->where('kind', $job->kind())->where('reference', $job->reference())->exists();

                    // One failed item per order, however often a sync re-reads it.
                    if (! $open) {
                        $letter = app(DeadLetterQueue::class)->record($connection, $job, $error->getMessage());
                        Kit::fire('sync_failed', $connection, $letter);
                    }
                }
            }

            $token = $page->nextToken;
            $cursors->advance($connection, 'orders', $token, $newest);

            if ($token === null) {
                return null;
            }
        }

        return $token;
    }

    private function since(CarbonInterface $position): string
    {
        return $position->copy()->subSeconds(self::OVERLAP_SECONDS)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function later(?Carbon $current, mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return $current;
        }

        $time = Carbon::parse($value);

        return $current === null || $time->gt($current) ? $time : $current;
    }
}
