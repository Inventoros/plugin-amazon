<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter\Tests\Feature;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Plugins\PluginPermissionRegistry;
use App\Services\Plugins\PluginWebhookEventRegistry;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Starter\StarterPlugin;
use Inventoros\Plugins\Starter\Support\Permissions;
use Inventoros\Plugins\Starter\Support\WebhookEvents;
use Inventoros\Plugins\Starter\Tests\TestCase;

/**
 * What the plugin registers with the core SDK: permission names, outbound
 * webhook events, and the translation keys its menu items point at.
 */
final class SdkRegistrationTest extends TestCase
{
    public function test_permissions_are_named_slug_dot_ability_with_underscores(): void
    {
        $this->assertNotEmpty(Permissions::definitions());

        foreach (array_keys(Permissions::definitions()) as $name) {
            $this->assertStringStartsWith(StarterPlugin::SLUG.'.', $name);
            $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]*\.[a-z0-9][a-z0-9_]*$/', $name, 'abilities use underscores, never hyphens');
            $this->assertMatchesRegularExpression(PluginPermissionRegistry::NAME_PATTERN, $name);
            $this->assertTrue(app(PluginPermissionRegistry::class)->has($name), "{$name} should be registered");
        }
    }

    public function test_admins_hold_the_plugin_permission_and_members_do_not(): void
    {
        $this->assertTrue($this->admin->hasPermission(Permissions::MANAGE));
        $this->assertFalse($this->member->hasPermission(Permissions::MANAGE));
    }

    public function test_the_outbound_webhook_events_are_registered_under_the_slug(): void
    {
        $registry = app(PluginWebhookEventRegistry::class);

        $this->assertNotEmpty(WebhookEvents::definitions());

        foreach (array_keys(WebhookEvents::definitions()) as $event) {
            $this->assertStringStartsWith(StarterPlugin::SLUG.'.', $event);
            $this->assertTrue($registry->has($event), "{$event} should be registered");
        }
    }

    public function test_saving_settings_sends_the_webhook_event_to_subscribed_webhooks_only(): void
    {
        Queue::fake();

        $subscribed = $this->makeWebhook($this->organization->id, [WebhookEvents::SETTINGS_UPDATED]);
        $this->makeWebhook($this->organization->id, ['product.created']);
        $this->makeWebhook($this->makeOrganization('Globex')->id, [WebhookEvents::SETTINGS_UPDATED]);

        $this->actingAs($this->admin)
            ->put('/p/starter/actions/settings', ['greeting' => 'Hooked', 'log_low_stock' => false])
            ->assertSessionHasNoErrors();

        $deliveries = WebhookDelivery::query()->where('event', WebhookEvents::SETTINGS_UPDATED)->get();

        $this->assertCount(1, $deliveries);
        $this->assertSame($subscribed->id, $deliveries->first()->webhook_id);
        $this->assertSame(['greeting' => 'Hooked', 'log_low_stock' => false], $deliveries->first()->payload['data']);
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

    public function test_every_translation_key_the_plugin_registers_exists_in_the_english_messages(): void
    {
        $messages = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/ui/src/locales/en.json'), true);
        $prefix = 'plugins.'.StarterPlugin::SLUG.'.';

        $keys = collect($this->actingAs($this->admin)->get(route('dashboard'))->viewData('page')['props']['pluginMenuItems'])
            ->pluck('label_key')
            ->filter()
            ->values();

        $this->assertNotEmpty($keys, 'menu items carry a label_key');

        foreach ($keys as $key) {
            $this->assertStringStartsWith($prefix, $key);
            $this->assertIsString(data_get($messages, substr($key, strlen($prefix))), "{$key} is missing from ui/src/locales/en.json");
        }
    }
}
