<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Mcp\SyncStatusTool;

/**
 * GET /api/v1/plugins/amazon/status: the same health report as the
 * amazon_sync_status MCP tool, for monitoring. Sanctum token, checked by
 * core's api.permission against the user's role and the token's
 * abilities; scoped to the token user's organization. Never returns
 * credentials.
 */
final class StatusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $health = app(ConnectionHealth::class);

        $connections = Connection::query()
            ->forOrganization((int) $request->user()->organization_id)
            ->orderBy('name')
            ->get()
            ->map(fn (Connection $connection) => SyncStatusTool::status($connection, $health))
            ->values();

        return response()->json(['data' => $connections]);
    }
}
