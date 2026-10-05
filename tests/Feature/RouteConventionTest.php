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
            'plg.amazon.api.settings.show' => 'GET api/v1/plugins/amazon/settings',
            'plg.amazon.settings' => 'GET p/amazon/settings',
            'plg.amazon.settings.update' => 'PUT p/amazon/actions/settings',
        ], $uris);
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
        $this->actingAs($this->admin)->get('/'.AmazonPlugin::SLUG.'/settings')->assertNotFound();
        $this->assertFalse(Route::has(AmazonPlugin::SLUG.'.settings'));
        $this->assertFalse(Route::has(AmazonPlugin::SLUG.'.settings.update'));
    }
}
