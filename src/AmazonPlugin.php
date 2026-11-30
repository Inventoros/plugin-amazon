<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon;

use App\Models\Inventory\ProductComponent;
use App\Models\Shipping\Shipment;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\Amazon\Console\PruneCommand;
use Inventoros\Plugins\Amazon\Console\SyncCommand;
use Inventoros\Plugins\Amazon\Http\Controllers\ActionsController;
use Inventoros\Plugins\Amazon\Http\Controllers\Api\StatusController;
use Inventoros\Plugins\Amazon\Http\Controllers\PagesController;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\Amazon\Kit\Kit;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Mcp\SyncStatusTool;
use Inventoros\Plugins\Amazon\SpApi\AmazonConnectionTester;
use Inventoros\Plugins\Amazon\Support\Events;
use Inventoros\Plugins\Amazon\Support\Listeners;
use Inventoros\Plugins\Amazon\Support\Permissions;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 *
 * Routes live in the plugin's own namespace, which core never uses:
 *  - names       plg.amazon.*            (API: plg.amazon.api.*)
 *  - pages/web   /p/amazon/...           (writes under /p/amazon/actions/...)
 *  - API         /api/v1/plugins/amazon/...
 * Amazon delivers notifications to an Amazon SQS queue, not to a URL, so
 * the plugin registers no inbound webhook route (see docs/sync.md).
 */
final class AmazonPlugin
{
    public const SLUG = 'amazon';

    /** Prefix of every route name the plugin registers. */
    public const ROUTE = 'plg.'.self::SLUG.'.';

    /** URI of the plugin's pages and web routes. */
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
        $this->registerServices();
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

    private function registerServices(): void
    {
        app()->bindIf(ConnectionTester::class, AmazonConnectionTester::class);
    }

    /**
     * Server strings live in lang/{locale}/messages.php: __('amazon::messages.key').
     * Browser strings live in ui/src/locales/{locale}.json under plugins.amazon.*.
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'Amazon');
        }
    }

    private function registerWebhookEvents(): void
    {
        Events::register();
    }

    /**
     * Writes under /p/amazon/actions (web group: session, CSRF, sign-in),
     * and a read-only status endpoint under /api/v1/plugins/amazon (Sanctum,
     * core's api.permission checks the role and the token's abilities).
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'throttle:120,1'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE.'actions.')
            ->group(function (): void {
                Route::post('connections', [ActionsController::class, 'storeConnection'])->name('connections.store');
                Route::post('connections/{connection}', [ActionsController::class, 'updateConnection'])->whereNumber('connection')->name('connections.update');
                Route::post('connections/{connection}/test', [ActionsController::class, 'testConnection'])->whereNumber('connection')->name('connections.test');
                Route::post('connections/{connection}/resume', [ActionsController::class, 'resumeConnection'])->whereNumber('connection')->name('connections.resume');
                Route::post('connections/{connection}/sync', [ActionsController::class, 'sync'])->whereNumber('connection')->name('connections.sync');
                Route::post('connections/{connection}/confirm-all', [ActionsController::class, 'confirmAll'])->whereNumber('connection')->name('connections.confirm-all');
                Route::post('connections/{connection}/delete', [ActionsController::class, 'destroyConnection'])->whereNumber('connection')->name('connections.destroy');
                Route::post('mappings/{mapping}/confirm', [ActionsController::class, 'confirmMapping'])->whereNumber('mapping')->name('mappings.confirm');
                Route::post('mappings/{mapping}/link', [ActionsController::class, 'linkMapping'])->whereNumber('mapping')->name('mappings.link');
                Route::post('mappings/{mapping}/ignore', [ActionsController::class, 'ignoreMapping'])->whereNumber('mapping')->name('mappings.ignore');
                Route::post('mappings/{mapping}/reset', [ActionsController::class, 'resetMapping'])->whereNumber('mapping')->name('mappings.reset');
                Route::post('mappings/{mapping}/resync', [ActionsController::class, 'resyncMapping'])->whereNumber('mapping')->name('mappings.resync');
                Route::post('failed/{deadLetter}/retry', [ActionsController::class, 'retryDeadLetter'])->whereNumber('deadLetter')->name('failed.retry');
                Route::post('failed/{deadLetter}/dismiss', [ActionsController::class, 'dismissDeadLetter'])->whereNumber('deadLetter')->name('failed.dismiss');
                Route::post('shipments/{confirmation}/retry', [ActionsController::class, 'retryShipment'])->whereNumber('confirmation')->name('shipments.retry');
            });

        Route::middleware(['api', 'throttle:api', 'auth:sanctum', 'api.permission:'.implode('|', (array) Permissions::view())])
            ->prefix('api/v1/plugins/'.self::SLUG)
            ->name(self::ROUTE.'api.')
            ->group(function (): void {
                Route::get('status', StatusController::class)->name('status');
            });
    }

    private function registerPages(): void
    {
        $pages = [
            'overview' => ['Overview', '', 'Amazon'],
            'mappings' => ['Mappings', '/mappings', 'Amazon mappings'],
            'activity' => ['Activity', '/activity', 'Amazon sync activity'],
            'fba' => ['Fba', '/fba', 'Amazon FBA inventory'],
        ];

        foreach ($pages as $name => [$component, $uri, $title]) {
            register_page(self::ROUTE.$name, 'Plugin::'.self::SLUG.'/'.$component, [
                'uri' => self::URI.$uri,
                'title' => $title,
                'permission' => Permissions::view(),
                'props' => fn ($request, $user) => [PagesController::class, $name]($request, $user),
            ]);
        }
    }

    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'Amazon',
            'label_key' => 'plugins.'.self::SLUG.'.nav.title',
            'route' => self::ROUTE.'overview',
            'permission' => Permissions::view(),
            'position' => 275,
        ]);
    }

    /**
     * Core change hooks only queue work (Listeners); the kit's own hooks
     * chain follow-up work and outbound events.
     *
     * Shipments: core fires no hook when a shipment is marked shipped
     * (only shipment_created and shipment_delivered), so the plugin listens
     * to the Shipment model's updated event, which fires from every surface
     * (web, REST, MCP, carrier tracking, EasyPost webhooks), and the
     * scheduled sweep catches anything missed (SDK gap, see the README).
     *
     * Kits: core fires no hook when a kit's component list changes either.
     */
    private function registerHooks(): void
    {
        add_action('stock_changed', [Listeners::class, 'stockChanged']);

        Event::listen('eloquent.updated: '.Shipment::class, [Listeners::class, 'shipmentUpdated']);
        Event::listen(['eloquent.saved: '.ProductComponent::class, 'eloquent.deleted: '.ProductComponent::class], [Listeners::class, 'componentChanged']);

        add_action(Kit::HOOK_PREFIX.'connection_verified', static function (Connection $connection, ?int $userId = null): void {
            // Read listings for the mapping review (and FBA for display);
            // orders follow on the schedule once SKUs are mapped.
            RunSync::dispatch($connection->id, ['listings', 'fba'], 'initial', 'user', $userId);
        });

        add_action(Kit::HOOK_PREFIX.'sync_failed', static function (Connection $connection, DeadLetter $letter): void {
            Events::syncFailed($connection, $letter);
        });
    }

    private function registerMcpTools(): void
    {
        if (function_exists('register_mcp_tool')) {
            register_mcp_tool(self::SLUG, SyncStatusTool::class, (array) Permissions::view());
        }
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
        return [SyncCommand::class, PruneCommand::class];
    }

    private function registerSchedule(): void
    {
        $define = static function (Schedule $schedule): void {
            $schedule->command('amazon:sync')->everyFifteenMinutes()->withoutOverlapping();
            $schedule->command('amazon:prune')->dailyAt('04:40')->withoutOverlapping();
        };

        if (app()->resolved(Schedule::class)) {
            $define(app(Schedule::class));

            return;
        }

        app()->afterResolving(Schedule::class, $define);
    }
}
