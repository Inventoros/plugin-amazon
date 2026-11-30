<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\KitStock;
use Inventoros\Plugins\Amazon\Sync\ShipmentConfirmer;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;

/**
 * amazon:sync, every 15 minutes: for each connection that can sync, queue
 * an incremental order sync (orders updated since the cursor), a listings
 * read every 6 hours and an FBA read every hour (when FBA is read at all),
 * queue mapped kits whose count changed without a hook (KitStock, when
 * stock is pushed), drain due quantity pushes, and sweep shipments of
 * imported orders that still need confirming. Only queues work; nothing
 * calls Amazon here.
 */
final class SyncCommand extends Command
{
    protected $signature = 'amazon:sync {--connection= : Only this connection id}';

    protected $description = 'Queue incremental Amazon syncs, quantity pushes and shipment confirmations';

    public function handle(Outbox $outbox, ShipmentConfirmer $shipments): int
    {
        $connections = Connection::query()
            ->where('status', Connection::CONNECTED)
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey((int) $id))
            ->get();

        foreach ($connections as $connection) {
            if (! $connection->canSync()) {
                $this->line("{$connection->name}: paused, skipped.");

                continue;
            }

            $policy = SyncPolicy::for($connection);
            $resources = [];

            if (! $this->ranRecently($connection, 'listings', 360)) {
                $resources[] = 'listings';
            }

            if ($policy->readsFba() && ! $this->ranRecently($connection, 'fba', 60)) {
                $resources[] = 'fba';
            }

            $resources[] = 'orders';

            RunSync::dispatch($connection->id, $resources, 'incremental', 'schedule');

            if ($policy->pushesStock()) {
                KitStock::queueChanged($connection);
            }

            if ($outbox->hasDue($connection, InventoryPush::KIND)) {
                PushInventory::dispatch($connection->id);
            }

            $swept = $shipments->sweep($connection);

            $this->line("{$connection->name}: ".implode(', ', $resources)." queued, {$swept} shipment confirmation(s) queued.");
        }

        return self::SUCCESS;
    }

    private function ranRecently(Connection $connection, string $resource, int $minutes): bool
    {
        return SyncRun::query()
            ->where('connection_id', $connection->id)
            ->where('resource', $resource)
            ->where('status', '!=', SyncRun::FAILED)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }
}
