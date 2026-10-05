<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\Amazon\AmazonPlugin;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Every route the plugin adds lives in its own namespace, which core never
 * uses: names plg.{slug}.*, URIs under /p/{slug}/, /api/v1/plugins/{slug}/
 * or /webhooks/plugins/{slug}/. Core refuses to activate a plugin whose
 * routes collide with the application's, so this is what keeps it
 * installable next to any core version and any other plugin.
 */
final class RouteConventionTest extends TestCase
{
    /**
     * @return array<string, RoutingRoute> name => route
     */
    private function pluginRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $controller = (string) ($route->getAction('controller') ?? '');

            if (str_starts_with($name, 'plg.'.AmazonPlugin::SLUG.'.')
                || str_starts_with($controller, 'Inventoros\\Plugins\\Amazon\\')) {
                $routes[$name] = $route;
            }
        }

        ksort($routes);

        return $routes;
    }

    public function test_the_plugin_registers_its_page_write_and_api_routes(): void
    {
        $uris = array_map(
            fn (RoutingRoute $route) => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri(),
            $this->pluginRoutes(),
        );

        $this->assertSame([
            'plg.amazon.actions.connections.confirm-all' => 'POST p/amazon/actions/connections/{connection}/confirm-all',
            'plg.amazon.actions.connections.destroy' => 'POST p/amazon/actions/connections/{connection}/delete',
            'plg.amazon.actions.connections.resume' => 'POST p/amazon/actions/connections/{connection}/resume',
            'plg.amazon.actions.connections.store' => 'POST p/amazon/actions/connections',
            'plg.amazon.actions.connections.sync' => 'POST p/amazon/actions/connections/{connection}/sync',
            'plg.amazon.actions.connections.test' => 'POST p/amazon/actions/connections/{connection}/test',
            'plg.amazon.actions.connections.update' => 'POST p/amazon/actions/connections/{connection}',
            'plg.amazon.actions.failed.dismiss' => 'POST p/amazon/actions/failed/{deadLetter}/dismiss',
            'plg.amazon.actions.failed.retry' => 'POST p/amazon/actions/failed/{deadLetter}/retry',
            'plg.amazon.actions.mappings.confirm' => 'POST p/amazon/actions/mappings/{mapping}/confirm',
            'plg.amazon.actions.mappings.ignore' => 'POST p/amazon/actions/mappings/{mapping}/ignore',
            'plg.amazon.actions.mappings.link' => 'POST p/amazon/actions/mappings/{mapping}/link',
            'plg.amazon.actions.mappings.reset' => 'POST p/amazon/actions/mappings/{mapping}/reset',
            'plg.amazon.actions.mappings.resync' => 'POST p/amazon/actions/mappings/{mapping}/resync',
            'plg.amazon.actions.shipments.retry' => 'POST p/amazon/actions/shipments/{confirmation}/retry',
            'plg.amazon.activity' => 'GET p/amazon/activity',
            'plg.amazon.api.status' => 'GET api/v1/plugins/amazon/status',
            'plg.amazon.fba' => 'GET p/amazon/fba',
            'plg.amazon.mappings' => 'GET p/amazon/mappings',
            'plg.amazon.overview' => 'GET p/amazon',
        ], $uris);
    }

    public function test_the_status_api_needs_a_token_with_the_view_permission(): void
    {
        $this->getJson('/api/v1/plugins/amazon/status')->assertUnauthorized();

        $member = $this->member->createToken('member', ['*'])->plainTextToken;
        $this->withToken($member)->getJson('/api/v1/plugins/amazon/status')->assertForbidden();

        $narrow = $this->admin->createToken('narrow', ['view_products'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($narrow)->getJson('/api/v1/plugins/amazon/status')->assertForbidden();

        $scoped = $this->admin->createToken('scoped', [\Inventoros\Plugins\Amazon\Support\Permissions::VIEW])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($scoped)->getJson('/api/v1/plugins/amazon/status')->assertOk()->assertJson(['data' => []]);
    }

    public function test_every_plugin_route_is_named_and_placed_in_the_plugin_namespace(): void
    {
        $slug = AmazonPlugin::SLUG;
        $namespaces = ["p/{$slug}/", "api/v1/plugins/{$slug}/", "webhooks/plugins/{$slug}/"];

        $this->assertNotEmpty($this->pluginRoutes());

        foreach ($this->pluginRoutes() as $name => $route) {
            $this->assertStringStartsWith("plg.{$slug}.", $name, 'route names are plg.{slug}.*');

            $uri = trim($route->uri(), '/').'/';
            $this->assertTrue(
                collect($namespaces)->contains(fn (string $prefix) => str_starts_with($uri, $prefix)),
                "/{$route->uri()} must sit under /p/{$slug}/, /api/v1/plugins/{$slug}/ or /webhooks/plugins/{$slug}/",
            );
        }
    }

    public function test_nothing_is_left_at_the_old_unprefixed_uris(): void
    {
        $this->actingAs($this->admin)->get('/'.AmazonPlugin::SLUG)->assertNotFound();
        $this->actingAs($this->admin)->get('/'.AmazonPlugin::SLUG.'/mappings')->assertNotFound();
        $this->assertFalse(Route::has(AmazonPlugin::SLUG.'.overview'));
        $this->assertFalse(Route::has(AmazonPlugin::SLUG.'.actions.connections.store'));
    }
}
