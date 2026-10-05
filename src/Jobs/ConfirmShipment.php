<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Jobs;

use Inventoros\Plugins\Amazon\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\Sync\ShipmentConfirmer;

/**
 * Confirms one shipment to Amazon (ShipmentConfirmer::confirm()). Running
 * it twice, or alongside another copy, sends at most one confirmation: the
 * row is claimed before anything is sent, and a confirmed row is final.
 */
class ConfirmShipment extends IntegrationJob
{
    public function __construct(public int $connectionKey, public int $confirmationKey) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->confirmationKey];
    }

    public function reference(): ?string
    {
        $confirmation = ShipmentConfirmation::query()->find($this->confirmationKey);

        return $confirmation === null ? 'shipment confirmation' : 'shipment of order '.$confirmation->amazon_order_id;
    }

    protected function perform(Connection $connection): void
    {
        $confirmation = ShipmentConfirmation::query()
            ->where('connection_id', $connection->id)
            ->find($this->confirmationKey);

        if ($confirmation === null || $confirmation->status === ShipmentConfirmation::CONFIRMED) {
            return;
        }

        app(ShipmentConfirmer::class)->confirm($connection, $confirmation);
    }
}
