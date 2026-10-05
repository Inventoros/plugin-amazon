<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Jobs;

use Inventoros\Plugins\Amazon\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Kit\Outbox\Outbox;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Throwable;

/**
 * Pushes one listing's quantity again: the retry of a listing Amazon
 * answered INVALID for, or a manual resync. Sends the item's CURRENT
 * quantity, so a retry after the cause was fixed is always up to date.
 * Refused again, it goes back to the failed list.
 */
class PushItem extends IntegrationJob
{
    public function __construct(
        public int $connectionKey,
        public string $subject,
        public ?string $label = null,
    ) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->subject, $this->label];
    }

    public function kind(): string
    {
        return 'push_inventory';
    }

    public function reference(): ?string
    {
        return $this->label ?? $this->subject;
    }

    protected function perform(Connection $connection): void
    {
        if (! SyncPolicy::for($connection)->pushesStock()) {
            return;
        }

        $entry = app(Outbox::class)->put($connection, InventoryPush::KIND, $this->subject);
        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, 'push', InventoryPush::KIND, 'retry');

        try {
            app(InventoryPush::class)->push($connection, OutboxEntry::query()->whereKey($entry->id)->get(), $run);
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);
    }
}
