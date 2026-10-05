<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\Starter\Support\Settings;

/**
 * GET /api/v1/plugins/starter/settings
 *
 * The route's api.permission middleware has already checked the user's role
 * AND the token's abilities; this only scopes to the caller's organization.
 */
final class SettingsApiController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $organizationId = (int) $request->user()->organization_id;

        return response()->json(['data' => Settings::for($organizationId)->all()]);
    }
}
