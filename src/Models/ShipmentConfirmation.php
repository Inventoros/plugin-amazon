<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Models;

use Inventoros\Plugins\Amazon\Kit\Models\KitModel;

/**
 * Whether one Inventoros shipment of an imported Amazon order was
 * confirmed to Amazon.
 *
 *   pending    waiting for (or between) attempts
 *   sending    claimed by a worker that is calling Amazon
 *   confirmed  Amazon accepted it (final)
 *   failed     Amazon refused it; retry from the failed list
 *   skipped    nothing to send yet (no tracking number, no Amazon items);
 *              re-checked when the shipment changes or on the next sweep
 *
 * @property int $id
 * @property int $organization_id
 * @property int $connection_id
 * @property int $shipment_id
 * @property int $order_id
 * @property string $amazon_order_id
 * @property string $package_reference_id
 * @property string $status
 * @property int $attempts
 * @property array<string, mixed>|null $package
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 */
class ShipmentConfirmation extends KitModel
{
    protected const TABLE = 'shipment_confirmations';

    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const CONFIRMED = 'confirmed';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected function casts(): array
    {
        return [
            'package' => 'array',
            'attempts' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }
}
