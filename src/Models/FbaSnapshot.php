<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Models;

use Inventoros\Plugins\Amazon\Kit\Models\KitModel;

/**
 * The latest FBA inventory summary of one seller SKU (display and reports;
 * see the migration for why it never changes stock on its own).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $connection_id
 * @property string $marketplace_id
 * @property string $seller_sku
 * @property string|null $asin
 * @property string|null $fn_sku
 * @property string|null $condition
 * @property string|null $product_name
 * @property int $fulfillable
 * @property int $inbound_working
 * @property int $inbound_shipped
 * @property int $inbound_receiving
 * @property int $reserved
 * @property int $unfulfillable
 * @property int $researching
 * @property int $total
 * @property \Illuminate\Support\Carbon|null $amazon_updated_at
 * @property \Illuminate\Support\Carbon $captured_at
 * @property \Illuminate\Support\Carbon|null $reconciled_at
 * @property int|null $reconciled_quantity
 */
class FbaSnapshot extends KitModel
{
    protected const TABLE = 'fba_snapshots';

    public const QUANTITIES = ['fulfillable', 'inbound_working', 'inbound_shipped', 'inbound_receiving', 'reserved', 'unfulfillable', 'researching', 'total'];

    protected function casts(): array
    {
        return [
            'fulfillable' => 'integer',
            'inbound_working' => 'integer',
            'inbound_shipped' => 'integer',
            'inbound_receiving' => 'integer',
            'reserved' => 'integer',
            'unfulfillable' => 'integer',
            'researching' => 'integer',
            'total' => 'integer',
            'reconciled_quantity' => 'integer',
            'amazon_updated_at' => 'datetime',
            'captured_at' => 'datetime',
            'reconciled_at' => 'datetime',
        ];
    }

    public function inbound(): int
    {
        return $this->inbound_working + $this->inbound_shipped + $this->inbound_receiving;
    }
}
