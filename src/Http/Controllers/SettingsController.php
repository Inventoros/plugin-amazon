<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter\Http\Controllers;

use App\Models\User;
use App\Services\PluginUIService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\Starter\Jobs\RecordActivity;
use Inventoros\Plugins\Starter\Models\Activity;
use Inventoros\Plugins\Starter\StarterPlugin;
use Inventoros\Plugins\Starter\Support\Permissions;
use Inventoros\Plugins\Starter\Support\Settings;
use Inventoros\Plugins\Starter\Support\WebhookEvents;

/**
 * Paid plugins: check the licence before every write and degrade to
 * read-only, never block. plugin_licence() never throws and never calls the
 * marketplace; only `valid` unlocks writes. Free plugins (like this
 * template) carry no licence logic. A paid plugin would do:
 *
 *     // pageProps(): tell the page to render read-only with a renew notice.
 *     $licence = function_exists('plugin_licence')
 *         ? plugin_licence(StarterPlugin::SLUG, $organizationId)
 *         : null;
 *     $props['readOnly'] = $licence !== null && ! $licence->allowsWrites();
 *     $props['licence'] = $licence?->toArray();
 *
 *     // update(): refuse the write with a clear message, keep the data.
 *     if ($licence !== null && ! $licence->allowsWrites()) {
 *         return back()->with('error', __('starter::messages.licence_required'));
 *     }
 *
 * Queued jobs, commands and schedules pass the organization explicitly
 * (plugin_licence($slug, $organizationId)) and skip their work, saying so in
 * their history, when the licence does not allow writes.
 */
final class SettingsController extends Controller
{
    /**
     * Props of the settings page (register_page calls this per request, only
     * for users who passed the page's permission check).
     *
     * @return array<string, mixed>
     */
    public static function pageProps(User $user): array
    {
        $organizationId = (int) $user->organization_id;

        return [
            'settings' => Settings::for($organizationId)->all(),
            'activity' => Activity::query()
                ->forOrganization($organizationId)
                ->latest('id')
                ->limit(10)
                ->get(['id', 'type', 'message', 'created_at'])
                ->map(fn (Activity $line) => [
                    'id' => $line->id,
                    'type' => $line->type,
                    'message' => $line->message,
                    'created_at' => $line->created_at?->toIso8601String(),
                ])
                ->all(),
            'updateUrl' => route(StarterPlugin::ROUTE.'settings.update'),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless(PluginUIService::allows($user, Permissions::manage()), 403);

        $validated = $request->validate([
            'greeting' => ['required', 'string', 'max:120'],
            'log_low_stock' => ['required', 'boolean'],
        ]);

        $organizationId = (int) $user->organization_id;

        Settings::for($organizationId)->put([
            'greeting' => $validated['greeting'],
            'log_low_stock' => (bool) $validated['log_low_stock'],
        ]);

        RecordActivity::dispatch($organizationId, 'settings', 'Settings updated by '.$user->name);

        WebhookEvents::dispatch(WebhookEvents::SETTINGS_UPDATED, [
            'greeting' => $validated['greeting'],
            'log_low_stock' => (bool) $validated['log_low_stock'],
        ], $organizationId);

        return back()->with('success', __('starter::messages.saved'));
    }
}
