<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Jobs\TestConnection;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * Connecting, changing and disconnecting a seller account: validation,
 * encrypted write-only credentials, the background connection test and
 * what follows it.
 */
final class ConnectionsTest extends TestCase
{
    use AmazonWorld;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Amazon US',
            'region' => 'NA',
            'seller_id' => ' a2fixtureseller ',
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET,
            'refresh_token' => self::REFRESH_TOKEN,
            'marketplace_ids' => [self::US, 'A2EUQ1WTGCTBG2'],
            'push_stock' => true,
            'stock_buffer' => 2,
            'import_orders' => true,
            'import_statuses' => ['Unshipped'],
            'fba_mode' => 'display',
        ], $overrides);
    }

    public function test_connecting_stores_encrypted_credentials_and_tests_in_the_background(): void
    {
        Queue::fake([TestConnection::class]);

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        $connection = Connection::query()->sole();
        $this->assertSame('NA:A2FIXTURESELLER', $connection->shop_domain);
        $this->assertSame(Connection::PENDING, $connection->status);
        $this->assertSame($this->admin->id, $connection->acting_user_id);
        $this->assertSame(self::REFRESH_TOKEN, $connection->credential('refresh_token'));
        $this->assertSame('A2FIXTURESELLER', $connection->settings['seller_id']);
        $this->assertSame([self::US, 'A2EUQ1WTGCTBG2'], $connection->settings['marketplace_ids']);
        $this->assertSame(2, $connection->settings['stock_buffer']);
        $this->assertSame(['Unshipped'], $connection->settings['import_statuses']);
        $this->assertSame(now()->toDateString(), $connection->settings['orders_since'], 'orders from today on, unless told otherwise');

        $raw = (string) DB::table('plg_amazon_connections')->value('credentials');
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, $raw);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $raw);
        $this->assertArrayNotHasKey('credentials', $connection->toArray());

        Queue::assertPushed(TestConnection::class, fn (TestConnection $job) => $job->connectionKey === $connection->id && $job->userId === $this->admin->id);
        $this->assertSame([], $this->amazon->calls, 'nothing calls Amazon inside the request');
    }

    public function test_a_passing_test_connects_and_reads_listings_and_fba(): void
    {
        Queue::fake([RunSync::class]);
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload());

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::CONNECTED, $connection->status);
        $this->assertSame('USD', $connection->remote['currency']);
        Queue::assertPushed(RunSync::class, fn (RunSync $job) => $job->resources === ['listings', 'fba'] && $job->mode === 'initial');
    }

    public function test_a_marketplace_the_seller_does_not_sell_in_fails_the_test(): void
    {
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload(['marketplace_ids' => ['A1AM78C64UM0Y8']]));

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::ERROR, $connection->status);
        $this->assertStringContainsString('Amazon.com.mx', $connection->last_error);
    }

    public function test_the_page_never_receives_credentials(): void
    {
        $this->setUpWorld();

        $response = $this->actingAs($this->admin)->get('/p/amazon')->assertOk();
        $content = (string) $response->getContent();

        foreach ([self::REFRESH_TOKEN, self::CLIENT_SECRET, self::CLIENT_ID, htmlspecialchars(self::REFRESH_TOKEN)] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }

        $response->assertInertia(fn ($page) => $page
            ->component('Plugin::amazon/Overview')
            ->where('connections.0.seller_id', self::SELLER_ID)
            ->where('connections.0.has_refresh_token', true)
            ->where('connections.0.health.state', 'healthy')
            ->where('connections.0.region', 'NA')
            ->has('regions', 3));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'unknown region' => [['region' => 'XX'], 'region'],
            'seller id with symbols' => [['seller_id' => 'A2-FIX!'], 'seller_id'],
            'not an LWA client id' => [['client_id' => 'my-client'], 'client_id'],
            'not a refresh token' => [['refresh_token' => 'Atza|an-access-token'], 'refresh_token'],
            'no marketplace' => [['marketplace_ids' => []], 'marketplace_ids'],
            'marketplace of another region' => [['marketplace_ids' => ['A1PA6795UKMFR9']], 'marketplace_ids.0'],
            'unknown status' => [['import_statuses' => ['Pending']], 'import_statuses.0'],
            'reconcile without warehouse' => [['fba_mode' => 'reconcile'], 'fba_warehouse_id'],
            'negative buffer' => [['stock_buffer' => -1], 'stock_buffer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPayloads')]
    public function test_invalid_settings_are_refused(array $overrides, string $field): void
    {
        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload($overrides))->assertSessionHasErrors($field);

        $this->assertSame(0, Connection::query()->count());
    }

    public function test_another_organizations_warehouse_is_refused(): void
    {
        $foreign = $this->warehouse('Foreign', $this->makeOrganization('Other'));

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload(['stock_warehouses' => [$foreign->id]]))
            ->assertSessionHasErrors('stock_warehouses.0');
    }

    public function test_the_same_seller_and_region_cannot_be_connected_twice(): void
    {
        $this->setUpWorld();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.store'), $this->payload(['seller_id' => self::SELLER_ID]))
            ->assertSessionHasErrors('seller_id');
    }

    public function test_settings_can_change_without_retyping_the_credentials(): void
    {
        Queue::fake([TestConnection::class]);
        $this->setUpWorld();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.update', $this->account), [
            'name' => 'Renamed',
            'region' => 'EU',
            'seller_id' => 'ANOTHERSELLER',
            'marketplace_ids' => [self::US],
            'push_stock' => true,
            'stock_buffer' => 5,
            'import_orders' => true,
            'fba_mode' => 'off',
            'client_id' => '',
            'client_secret' => '',
            'refresh_token' => '',
        ])->assertSessionHasNoErrors();

        $account = $this->account->fresh();
        $this->assertSame('Renamed', $account->name);
        $this->assertSame('NA', $account->settings['region'], 'the account never changes');
        $this->assertSame(self::SELLER_ID, $account->settings['seller_id']);
        $this->assertSame(self::REFRESH_TOKEN, $account->credential('refresh_token'), 'blank keeps the saved value');
        $this->assertSame(5, $account->settings['stock_buffer']);
        $this->assertSame('off', $account->settings['fba_mode']);
        $this->assertSame(Connection::CONNECTED, $account->status, 'no new test needed');
        Queue::assertNotPushed(TestConnection::class);
    }

    public function test_new_credentials_or_marketplaces_are_tested_again(): void
    {
        Queue::fake([TestConnection::class]);
        $this->setUpWorld();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.update', $this->account), [
            'name' => 'Acme on Amazon',
            'marketplace_ids' => [self::US, 'A2EUQ1WTGCTBG2'],
            'push_stock' => true,
            'import_orders' => true,
            'fba_mode' => 'display',
        ])->assertSessionHasNoErrors();

        $this->assertSame(Connection::PENDING, $this->account->fresh()->status);
        Queue::assertPushed(TestConnection::class);
    }

    public function test_disconnecting_removes_the_plugins_records_and_keeps_core_ones(): void
    {
        $this->setUpWorld();
        $this->mapCatalog();
        $this->importOrder('113-1000001-1000001');
        $order = $this->importedOrder('113-1000001-1000001');

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.destroy', $this->account))->assertRedirect(route('plg.amazon.overview'));

        $this->assertSame(0, Connection::query()->count());
        $this->assertSame(0, Mapping::query()->count());
        $this->assertNotNull($order->fresh());
        $this->assertSame(8, $this->bolt->fresh()->stock);
    }

    public function test_a_manual_sync_is_queued_not_run_in_the_request(): void
    {
        Queue::fake([RunSync::class]);
        $this->setUpWorld();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'all'])->assertSessionHasNoErrors();

        Queue::assertPushed(RunSync::class, fn (RunSync $job) => $job->resources === RunSync::RESOURCES && $job->mode === 'manual' && $job->userId === $this->admin->id);
        $this->assertSame([], $this->amazon->calls);
    }

    public function test_a_connection_in_error_cannot_sync(): void
    {
        Queue::fake([RunSync::class]);
        $this->setUpWorld();
        $this->account->forceFill(['status' => Connection::ERROR])->save();

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.sync', $this->account), ['resource' => 'orders'])->assertSessionHas('error');

        Queue::assertNotPushed(RunSync::class);
    }
}
