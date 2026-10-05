<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\Amazon\Jobs\ImportOrder;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Support\Permissions;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/**
 * The amazon_sync_status MCP tool and the amazon.order_imported and
 * amazon.sync_failed webhook events.
 */
final class McpAndEventsTest extends TestCase
{
    use AmazonWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? (object) [] : $params,
        ])->assertOk();
    }

    /**
     * @return array<int, string>
     */
    private function toolNames(): array
    {
        $names = [];
        $cursor = null;
        $pages = 0;

        do {
            $response = $this->rpc('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            $names = array_merge($names, collect($response->json('result.tools'))->pluck('name')->all());
            $cursor = $response->json('result.nextCursor');
        } while ($cursor !== null && ++$pages < 20);

        return $names;
    }

    public function test_the_status_tool_reports_this_organizations_connections(): void
    {
        $viewer = $this->worker([Permissions::VIEW]);
        Sanctum::actingAs($viewer, ['*']);
        $this->connect([], $this->makeOrganization('Other'), null, 'A3OTHERSELLER');
        $this->importOrder('113-1000001-1000001');
        $this->configure(['confirm_shipments' => false]);
        $this->ship($this->importedOrder('113-1000001-1000001'));
        $this->configure(['confirm_shipments' => true]);
        app(\Inventoros\Plugins\Amazon\Sync\ShipmentConfirmer::class)->sweep($this->account->fresh());

        $this->assertContains('amazon_sync_status', $this->toolNames());

        $response = $this->rpc('tools/call', ['name' => 'amazon_sync_status', 'arguments' => (object) []]);
        $payload = json_decode((string) $response->json('result.content.0.text'), true);

        $this->assertCount(1, $payload['connections']);
        $connection = $payload['connections'][0];
        $this->assertSame(self::SELLER_ID, $connection['seller_id']);
        $this->assertSame('NA', $connection['region']);
        $this->assertSame('healthy', $connection['state']);
        $this->assertSame(3, $connection['listings_to_review'], 'WASH-1, AMZ-BOLT and BOLT-1-FBA');
        $this->assertSame(0, $connection['shipments_to_confirm']);
        $this->assertArrayHasKey('queue_depth', $connection);
        $this->assertArrayHasKey('error_rate', $connection);
        $this->assertSame('display', $connection['fba_mode']);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, (string) $response->getContent());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, (string) $response->getContent());
    }

    public function test_the_status_tool_is_hidden_from_users_without_the_permission(): void
    {
        Sanctum::actingAs($this->worker(['view_products']), ['*']);

        $this->assertNotContains('amazon_sync_status', $this->toolNames());
    }

    public function test_a_failure_that_gives_up_is_announced(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        Webhook::create([
            'organization_id' => $this->organization->id,
            'created_by' => $this->admin->id,
            'name' => 'Ops',
            'url' => 'https://hooks.example.com/inventoros',
            'events' => ['amazon.sync_failed'],
            'is_active' => true,
        ]);
        $this->amazon->failNext('order', new PermanentError('Amazon order 999-0000000-0000000 was not found.'));

        dispatch(new ImportOrder($this->account->id, '999-0000000-0000000'));

        $delivery = WebhookDelivery::query()->where('event', 'amazon.sync_failed')->sole();
        $this->assertSame('import_order', $delivery->payload['data']['kind']);
        $this->assertSame('order 999-0000000-0000000', $delivery->payload['data']['reference']);
        $this->assertStringContainsString('was not found', $delivery->payload['data']['error']);
        $this->assertSame(self::SELLER_ID, $delivery->payload['data']['seller_id']);
        Queue::assertPushed(WebhookDeliveryJob::class);
    }
}
