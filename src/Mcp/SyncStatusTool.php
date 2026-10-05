<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Models\ShipmentConfirmation;
use Inventoros\Plugins\Amazon\Sync\FbaInventory;
use Inventoros\Plugins\Amazon\Sync\Listings;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * amazon_sync_status: the health of the organization's Amazon connections
 * (state, last sync, queue depth, error rate, failed work, listings
 * waiting for review, shipments waiting for confirmation, FBA totals).
 * Read only. Core lists and runs it only for users holding amazon.view
 * (or amazon.manage) whose token allows it.
 */
#[IsReadOnly]
class SyncStatusTool extends Tool
{
    protected string $name = 'amazon_sync_status';

    protected string $description = 'Health of the Amazon seller account connections: state, last sync, queue depth, error rate over 24 hours, failed work waiting for a retry, listings waiting for mapping review, shipments waiting for confirmation and FBA inventory totals.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'connection_id' => $schema->integer()->description('Only this connection (optional).'),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::guard('sanctum')->user() ?? request()?->user();

        if (! $user instanceof User || $user->organization_id === null) {
            return Response::error('Sign in with an Inventoros token.');
        }

        $health = app(ConnectionHealth::class);
        $only = $request->get('connection_id');

        $connections = Connection::query()
            ->forOrganization((int) $user->organization_id)
            ->when($only !== null, fn ($q) => $q->whereKey((int) $only))
            ->orderBy('name')
            ->get();

        if ($only !== null && $connections->isEmpty()) {
            return Response::error('Connection not found in this organization.');
        }

        return Response::json([
            'connections' => $connections->map(fn (Connection $connection) => self::status($connection, $health))->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(Connection $connection, ConnectionHealth $health): array
    {
        $policy = SyncPolicy::for($connection);

        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'region' => $policy->region(),
            'seller_id' => $policy->sellerId(),
            'marketplace_ids' => $policy->marketplaceIds(),
            'status' => $connection->status,
            'listings_to_review' => Mapping::query()->where('connection_id', $connection->id)->whereIn('entity', Listings::ENTITIES)
                ->whereIn('status', Mapping::NEEDS_REVIEW)->count(),
            'shipments_to_confirm' => ShipmentConfirmation::query()->where('connection_id', $connection->id)
                ->whereNotIn('status', [ShipmentConfirmation::CONFIRMED])->count(),
            'fba_mode' => $policy->fbaMode(),
            'fba' => $policy->readsFba() ? FbaInventory::totals($connection) : null,
        ] + $health->summary($connection);
    }
}
