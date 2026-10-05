<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Services\Plugins\PluginRequirements;
use Inventoros\Plugins\Amazon\AmazonPlugin;
use Inventoros\Plugins\Amazon\Tests\TestCase;

final class ManifestTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/plugin.json'), true);
        $this->assertIsArray($manifest, 'plugin.json must be a JSON object');

        return $manifest;
    }

    public function test_the_folder_is_named_after_the_slug(): void
    {
        $this->assertSame(AmazonPlugin::SLUG, basename(dirname(__DIR__, 2)));
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{0,63}$/', AmazonPlugin::SLUG, 'marketplace slug rule');
    }

    public function test_the_manifest_has_the_required_fields_and_a_semantic_version(): void
    {
        $manifest = $this->manifest();

        foreach (['name', 'description', 'version', 'author', 'requires', 'requires_php', 'main_file'] as $field) {
            $this->assertNotEmpty($manifest[$field] ?? null, "plugin.json needs \"{$field}\"");
        }

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $manifest['version']);
        $this->assertSame('Inventoros\\Plugins\\Amazon', $manifest['inventoros']['namespace']);
        $this->assertSame('plg_amazon_', $manifest['inventoros']['table_prefix']);
    }

    public function test_the_manifest_declares_the_plugin_route_namespace(): void
    {
        $block = $this->manifest()['inventoros'];

        $this->assertSame(AmazonPlugin::ROUTE, $block['route_name_prefix']);
        $this->assertSame('plg.'.AmazonPlugin::SLUG.'.', $block['route_name_prefix']);
        $this->assertSame(AmazonPlugin::URI, $block['uri_prefix']);
        $this->assertSame('p/'.AmazonPlugin::SLUG, $block['uri_prefix']);
        $this->assertSame(AmazonPlugin::SLUG.'.', $block['permission_prefix']);
    }

    public function test_this_inventoros_meets_the_declared_requirements(): void
    {
        PluginRequirements::assertMet($this->manifest(), 'Amazon');
        $this->addToAssertionCount(1);
    }

    public function test_the_ui_bundle_is_built(): void
    {
        $ui = $this->manifest()['ui'];
        $dist = dirname(__DIR__, 2).'/dist/';

        $this->assertFileExists($dist.$ui['entry'], 'run: cd ui && npm ci && npm run build');
        foreach ($ui['styles'] as $style) {
            $this->assertFileExists($dist.$style);
        }
    }

    public function test_the_manifest_names_its_icon_and_its_integration_kit_copy(): void
    {
        $manifest = $this->manifest();
        $root = dirname(__DIR__, 2).'/';

        $this->assertFileExists($root.$manifest['icon']);
        $this->assertFileExists($root.$manifest['icon_png']);
        $this->assertSame('free', $manifest['inventoros']['tier']);
        $this->assertSame('AGPL-3.0-or-later', $manifest['license']);
        $this->assertSame(\Inventoros\Plugins\Amazon\Kit\Kit::VERSION, $manifest['inventoros']['kit_version']);
        $this->assertSame('amazon', \Inventoros\Plugins\Amazon\Kit\Kit::SLUG);
        $this->assertSame('plg_amazon_', \Inventoros\Plugins\Amazon\Kit\Kit::TABLE_PREFIX);
    }

    public function test_every_table_the_plugin_creates_carries_its_prefix(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            $this->assertStringContainsString('_plg_amazon_', basename($file), 'migration file names carry the prefix');

            preg_match_all("/Schema::create\\('([^']+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $table) {
                $this->assertStringStartsWith('plg_amazon_', $table);
            }
        }
    }
}
