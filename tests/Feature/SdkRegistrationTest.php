<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Plugins\PluginPermissionRegistry;
use App\Services\Plugins\PluginWebhookEventRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\AmazonPlugin;
use Inventoros\Plugins\Amazon\Support\Events;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * What the plugin registers with the core SDK: permission names, outbound
 * webhook events, commands and schedule, and the translation keys its menu
 * items and permissions point at.
 */
final class SdkRegistrationTest extends TestCase
{
    use AmazonWorld;

    public function test_permissions_are_named_slug_dot_ability_with_underscores(): void
    {
        $this->assertSame([Permissions::VIEW, Permissions::MANAGE], array_keys(Permissions::definitions()));

        foreach (array_keys(Permissions::definitions()) as $name) {
            $this->assertStringStartsWith(AmazonPlugin::SLUG.'.', $name);
            $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]*\.[a-z0-9][a-z0-9_]*$/', $name, 'abilities use underscores, never hyphens');
            $this->assertMatchesRegularExpression(PluginPermissionRegistry::NAME_PATTERN, $name);
            $this->assertTrue(app(PluginPermissionRegistry::class)->has($name), "{$name} should be registered");
        }
    }

    public function test_admins_hold_the_plugin_permissions_and_members_do_not(): void
    {
        $this->assertTrue($this->admin->hasPermission(Permissions::VIEW));
        $this->assertTrue($this->admin->hasPermission(Permissions::MANAGE));
        $this->assertFalse($this->member->hasPermission(Permissions::VIEW));
        $this->assertFalse($this->member->hasPermission(Permissions::MANAGE));
    }

    public function test_the_outbound_webhook_events_are_registered_under_the_slug(): void
    {
        $registry = app(PluginWebhookEventRegistry::class);

        $this->assertSame([Events::ORDER_IMPORTED, Events::SYNC_FAILED], array_keys(Events::definitions()));

        foreach (array_keys(Events::definitions()) as $event) {
            $this->assertStringStartsWith(AmazonPlugin::SLUG.'.', $event);
            $this->assertMatchesRegularExpression('/^amazon\.[a-z0-9_]+$/', $event);
            $this->assertTrue($registry->has($event), "{$event} should be registered");
        }
    }

    public function test_an_imported_order_is_announced_to_subscribed_webhooks_of_its_organization_only(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        $this->setUpWorld();
        $this->mapCatalog();

        $subscribed = $this->makeWebhook($this->organization->id, [Events::ORDER_IMPORTED]);
        $this->makeWebhook($this->organization->id, ['product.created']);
        $this->makeWebhook($this->makeOrganization('Globex')->id, [Events::ORDER_IMPORTED]);

        $this->importOrder('113-1000001-1000001');

        $deliveries = WebhookDelivery::query()->where('event', Events::ORDER_IMPORTED)->get();

        $this->assertCount(1, $deliveries);
        $this->assertSame($subscribed->id, $deliveries->first()->webhook_id);
        $data = $deliveries->first()->payload['data'];
        $this->assertSame('113-1000001-1000001', $data['amazon_order_id']);
        $this->assertSame('Unshipped', $data['amazon_status']);
        $this->assertSame(self::SELLER_ID, $data['seller_id']);
        $this->assertSame(self::US, $data['marketplace_id']);
        $this->assertArrayNotHasKey('customer_email', $data, 'no buyer details in webhook payloads');
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, json_encode($data));
    }

    public function test_the_commands_and_schedule_are_registered(): void
    {
        $this->assertArrayHasKey('amazon:sync', Artisan::all());
        $this->assertArrayHasKey('amazon:prune', Artisan::all());

        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");
        $this->assertStringContainsString('amazon:sync', $commands);
        $this->assertStringContainsString('amazon:prune', $commands);
    }

    public function test_every_translation_key_the_plugin_registers_exists_in_the_english_messages(): void
    {
        $messages = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/ui/src/locales/en.json'), true);
        $prefix = 'plugins.'.AmazonPlugin::SLUG.'.';

        $keys = collect($this->actingAs($this->admin)->get(route('dashboard'))->viewData('page')['props']['pluginMenuItems'])
            ->pluck('label_key')
            ->filter()
            ->values();

        $this->assertNotEmpty($keys, 'menu items carry a label_key');

        foreach ($keys as $key) {
            $this->assertStringStartsWith($prefix, $key);
            $this->assertIsString(data_get($messages, substr($key, strlen($prefix))), "{$key} is missing from ui/src/locales/en.json");
        }

        foreach (array_keys(Permissions::definitions()) as $permission) {
            $ability = substr($permission, strlen(AmazonPlugin::SLUG) + 1);
            $this->assertIsString(data_get($messages, "permissions.{$ability}.label"), "permissions.{$ability}.label is missing");
            $this->assertIsString(data_get($messages, "permissions.{$ability}.description"));
        }
    }

    public function test_every_locale_has_the_same_keys_as_english_and_no_em_dashes(): void
    {
        $dir = dirname(__DIR__, 2).'/ui/src/locales/';
        $english = $this->flatten(json_decode((string) file_get_contents($dir.'en.json'), true));

        foreach (glob($dir.'*.json') as $file) {
            $messages = $this->flatten(json_decode((string) file_get_contents($file), true));
            $this->assertSame(array_keys($english), array_keys($messages), basename($file).' has the same keys as en.json');

            foreach ($messages as $key => $text) {
                $this->assertStringNotContainsString("\u{2014}", (string) $text, basename($file).": {$key} has an em dash");
                // vue-i18n reads | as a plural separator and @ as a linked message.
                $this->assertDoesNotMatchRegularExpression('/[|@]/', (string) $text, basename($file).": {$key} has a vue-i18n special character");

                preg_match_all('/\{(\w+)\}/', (string) $english[$key], $expected);
                preg_match_all('/\{(\w+)\}/', (string) $text, $actual);
                $this->assertEqualsCanonicalizing($expected[1], $actual[1], basename($file).": {$key} keeps its placeholders");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $tree
     * @return array<string, string>
     */
    private function flatten(array $tree, string $prefix = ''): array
    {
        $flat = [];

        foreach ($tree as $key => $value) {
            if (is_array($value)) {
                $flat += $this->flatten($value, $prefix.$key.'.');
            } else {
                $flat[$prefix.$key] = (string) $value;
            }
        }

        ksort($flat);

        return $flat;
    }

    /**
     * @param  array<int, string>  $events
     */
    private function makeWebhook(int $organizationId, array $events): Webhook
    {
        $webhook = new Webhook([
            'name' => 'Receiver',
            'url' => 'https://hooks.example.com/'.bin2hex(random_bytes(4)),
            'events' => $events,
            'is_active' => true,
            'organization_id' => $organizationId,
        ]);
        $webhook->forceFill(['secret' => bin2hex(random_bytes(16))])->save();

        return $webhook;
    }
}
