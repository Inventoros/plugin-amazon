<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Support;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductVariant;
use App\Models\Order\Order;
use App\Models\Scopes\OrganizationScope;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;

/**
 * Queries on core records for one organization, explicitly.
 *
 * Core's OrganizationScope filters by the signed-in user, and the plugin's
 * jobs run without one (or, in a request, possibly as a user of another
 * organization). Every core read here names the connection's organization
 * instead, so the scope's answer never matters. The plugin never signs a
 * user in: core services that write ledger rows take the actor as a
 * parameter (OrderService::create($data, $creator), cancel($order,
 * actor: ...), StockAdjustment::adjust(actor: ...)).
 */
final class Core
{
    /** @return Builder<Product> */
    public static function products(int $organizationId): Builder
    {
        return Product::withoutGlobalScope(OrganizationScope::class)->where('products.organization_id', $organizationId);
    }

    /** @return Builder<ProductVariant> */
    public static function variants(int $organizationId): Builder
    {
        return ProductVariant::withoutGlobalScope(OrganizationScope::class)->where('product_variants.organization_id', $organizationId);
    }

    /** @return Builder<Order> */
    public static function orders(int $organizationId): Builder
    {
        return Order::withoutGlobalScope(OrganizationScope::class)->where('orders.organization_id', $organizationId);
    }

    /** @return Builder<Shipment> */
    public static function shipments(int $organizationId): Builder
    {
        return Shipment::withoutGlobalScopes()->where('shipments.organization_id', $organizationId);
    }

    /** @return Builder<Warehouse> */
    public static function warehouses(int $organizationId): Builder
    {
        return Warehouse::withoutGlobalScope(OrganizationScope::class)->where('warehouses.organization_id', $organizationId);
    }

    /** @return Builder<ProductLocation> */
    public static function locations(int $organizationId): Builder
    {
        return ProductLocation::withoutGlobalScope(OrganizationScope::class)->where('product_locations.organization_id', $organizationId);
    }

    /**
     * The user background work acts as (core ledger rows and orders name an
     * actor): the person who connected the account, while they still
     * belong to the organization.
     *
     * They may work in the organization through a membership rather than
     * as their home organization; the user returned works in the
     * connection's organization either way.
     */
    public static function actor(Connection $connection): User
    {
        $user = Members::userIn($connection->acting_user_id === null ? null : (int) $connection->acting_user_id, (int) $connection->organization_id);

        if ($user === null) {
            throw new PermanentError('This connection has no user to act as. Open the connection settings and save them to act as yourself.');
        }

        return $user;
    }
}
