<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\Starter\Console\PruneActivityCommand;
use Inventoros\Plugins\Starter\Http\Controllers\Api\SettingsApiController;
use Inventoros\Plugins\Starter\Http\Controllers\SettingsController;
use Inventoros\Plugins\Starter\Jobs\RecordActivity;
use Inventoros\Plugins\Starter\Support\Permissions;
use Inventoros\Plugins\Starter\Support\Settings;
use Inventoros\Plugins\Starter\Support\WebhookEvents;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 *
 * Routes live in the plugin's own namespace, which core never uses:
 *  - names       plg.{slug}.*            (API: plg.{slug}.api.*, webhooks: plg.{slug}.webhooks.*)
 *  - pages/web   /p/{slug}/...           (writes under /p/{slug}/actions/...)
 *  - API         /api/v1/plugins/{slug}/...
 *  - webhooks    /webhooks/plugins/{slug}/...
 * Core refuses to activate a plugin whose routes collide with the
 * application's, naming the conflict.
 */
final class StarterPlugin
{
    public const SLUG = 'starter';

    /**
     * Prefix of every route name the plugin registers.
     */
    public const ROUTE = 'plg.'.self::SLUG.'.';

    /**
     * URI of the plugin's pages and web routes.
     */
    public const URI = 'p/'.self::SLUG;

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerTranslations();
        $this->registerPermissions();
        $this->registerWebhookEvents();
        $this->registerRoutes();
        $this->registerPages();
        $this->registerNavigation();
        $this->registerHooks();
        $this->registerMcpTools();
        $this->registerCommands();
        $this->registerSchedule();
    }

    /**
     * Server-side strings (flash messages, page titles) live in
     * lang/{locale}/messages.php and are read as __('starter::messages.key').
     * Browser strings live in ui/src/locales/{locale}.json under
     * plugins.starter.* (see ui/src/i18n.js).
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    /**
     * Plugin permissions, named "{slug}.{ability}" (abilities in lowercase
     * with underscores, never hyphens). Older cores fall back to an existing
     * core permission (see Permissions).
     */
    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'Starter');
        }
    }

    /**
     * Outbound webhook events ("{slug}.{event}"), offered in Settings >
     * Webhooks and sent with WebhookEvents::dispatch().
     */
    private function registerWebhookEvents(): void
    {
        if (! WebhookEvents::available()) {
            return;
        }

        foreach (WebhookEvents::definitions() as $event => $description) {
            register_webhook_event($event, $description, 'Starter');
        }
    }

    /**
     * Write and API routes. Reads are plugin pages (register_page).
     *
     * Writes are plain Laravel routes in the `web` group, so they get the
     * session, CSRF, two-factor and locale middleware like every core form.
     * They live under /p/starter/actions so a page URI never doubles as a
     * write URI.
     *
     * API routes use Sanctum and core's api.permission middleware, which
     * checks the user's role AND the token's abilities.
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE)
            ->group(function (): void {
                Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
            });

        Route::middleware(['api', 'throttle:api', 'auth:sanctum', 'api.permission:'.Permissions::manage()])
            ->prefix('api/v1/plugins/'.self::SLUG)
            ->name(self::ROUTE.'api.')
            ->group(function (): void {
                Route::get('settings', [SettingsApiController::class, 'show'])->name('settings.show');
            });

        // Inbound webhooks from an external service sit outside the `web`
        // group (no session, no CSRF), verify a signature before storing
        // anything, answer at once and process in a queued job:
        //
        // Route::middleware(['api', 'throttle:60,1'])
        //     ->prefix('webhooks/plugins/'.self::SLUG)
        //     ->name(self::ROUTE.'webhooks.')
        //     ->group(function (): void {
        //         Route::post('{connection}', [WebhookController::class, 'receive'])->name('receive');
        //     });
    }

    private function registerPages(): void
    {
        register_page(self::ROUTE.'settings', 'Plugin::'.self::SLUG.'/Settings', [
            'uri' => self::URI.'/settings',
            'title' => 'Starter',
            'permission' => Permissions::manage(),
            'props' => fn ($request, $user) => SettingsController::pageProps($user),
        ]);
    }

    /**
     * `label` is the English fallback (and what older cores show);
     * `label_key` names the translation under plugins.starter.* that the
     * browser shows once the bundle has added its messages. Dashboard
     * widgets take a `title_key` the same way:
     *
     * register_dashboard_widget([
     *     'id' => 'starter-activity',
     *     'title' => 'Starter activity',
     *     'title_key' => 'plugins.starter.widgets.activity',
     *     'plugin' => self::SLUG,
     *     'component' => 'ActivityWidget',
     *     'permission' => Permissions::manage(),
     *     'data' => fn ($user) => [...],
     * ]);
     */
    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'Starter',
            'label_key' => 'plugins.'.self::SLUG.'.nav.title',
            'route' => self::ROUTE.'settings',
            'permission' => Permissions::manage(),
            'position' => 900,
        ]);
    }

    /**
     * React to core events. The work itself is queued: a hook runs inside the
     * request (or job) that fired it and must stay cheap.
     *
     * Domain hooks fire after commit, once per record per transaction, from
     * EVERY surface (web, REST, GraphQL, MCP, imports, jobs, commands):
     * product_*, variant_*, order_*, purchase_order_*, supplier_*,
     * category_*, location_*, warehouse_* (created/updated/deleted),
     * approval_requested, approval_decided, import_finished, and
     * stock_changed. Listen to those rather than to a single controller.
     */
    private function registerHooks(): void
    {
        add_action('low_stock_alert', static function ($product): void {
            $organizationId = (int) $product->organization_id;

            if (! Settings::for($organizationId)->get('log_low_stock')) {
                return;
            }

            RecordActivity::dispatch($organizationId, 'low_stock', (string) $product->sku);
        });

        // Every on-hand change of a product or variant, whatever caused it
        // (adjustments, orders, receipts, transfers, returns, audits,
        // imports). $change = ['before' => int, 'after' => int,
        // 'locations' => [location_id => ['before' => int, 'after' => int]]].
        //
        // add_action('stock_changed', static function ($product, $variant, array $change): void {
        //     RecordActivity::dispatch((int) $product->organization_id, 'stock', $product->sku.': '.$change['before'].' -> '.$change['after']);
        // });
        //
        // A filter can hold a stock audit's completion: return true to allow
        // it, or a reason string to refuse it (shown to the user, 422 in the
        // API). It runs under the audit lock, before any recount is booked.
        //
        // add_filter('stock_audit_completing', static function ($allowed, $audit, $user, bool $allowUncounted) {
        //     return $allowed;
        // }, 10, 4);
    }

    /**
     * Tools for the Inventoros MCP server: a laravel/mcp Tool class whose
     * $name starts with the slug in snake case (starter_...). Core lists and
     * runs it only for users who hold the permission AND whose token allows
     * it; scope every query to $request->user()->organization_id.
     */
    private function registerMcpTools(): void
    {
        if (! function_exists('register_mcp_tool')) {
            return;
        }

        // register_mcp_tool(self::SLUG, \Inventoros\Plugins\Starter\Mcp\SettingsTool::class, Permissions::manage());
    }

    private function registerCommands(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands(self::commands());
        });
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [PruneActivityCommand::class];
    }

    /**
     * Scheduled work runs from the core scheduler (cron on cPanel, the
     * scheduler container in Docker). The Schedule is only built in console
     * processes, so this costs nothing on web requests.
     */
    private function registerSchedule(): void
    {
        $define = static function (Schedule $schedule): void {
            $schedule->command('starter:prune-activity')
                ->dailyAt('04:10')
                ->withoutOverlapping();
        };

        if (app()->resolved(Schedule::class)) {
            $define(app(Schedule::class));

            return;
        }

        app()->afterResolving(Schedule::class, $define);
    }
}
