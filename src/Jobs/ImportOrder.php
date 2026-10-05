<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Jobs;

use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\Sync\OrderImporter;
use Throwable;

/**
 * Reads one Amazon order and imports it (a manual resync of an order, or
 * the retry of an order that failed during a sync). Idempotent: an order
 * already imported is left alone, or canceled if Amazon canceled it.
 */
class ImportOrder extends IntegrationJob
{
    public function __construct(public int $connectionKey, public string $orderId) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->orderId];
    }

    public function reference(): ?string
    {
        return 'order '.$this->orderId;
    }

    protected function perform(Connection $connection): void
    {
        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, 'manual', 'orders', 'retry');

        try {
            $client = app(ClientFactory::class)->make($connection);
            $order = $client->order($this->orderId);

            if ($order === null) {
                throw new PermanentError("Amazon order {$this->orderId} was not found.");
            }

            $recorder->count($run, 'processed');
            $outcome = app(OrderImporter::class)->import($connection, $order, $run, $client);
            $recorder->count($run, match ($outcome) {
                'created' => 'created',
                'cancelled' => 'updated',
                default => 'skipped',
            });
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);
    }
}
