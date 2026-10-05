<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Amazon\Kit\Jobs\TestConnection;
use Inventoros\Plugins\Amazon\Kit\Kit;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\SpApi\AmazonClient;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\SpApi\HttpAmazonClient;
use Inventoros\Plugins\Amazon\SpApi\LwaTokenProvider;
use Inventoros\Plugins\Amazon\SpApi\RestrictedDataDenied;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\Fakes\FakeAmazonClient;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * The real Selling Partner API client against recorded responses: Login
 * with Amazon token refresh and caching, what each call sends, how each
 * response is read, and how failures are reported.
 */
final class HttpClientTest extends TestCase
{
    use AmazonWorld;

    private const API = 'https://sellingpartnerapi-na.amazon.com';

    private const FIRST_TOKEN = 'Atza|IwEBIA7fixtureAccessTokenOne0000000000000000000000000000000000000000000000000000000000';

    private const SECOND_TOKEN = 'Atza|IwEBIA7fixtureAccessTokenTwo0000000000000000000000000000000000000000000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->configure(['marketplace_ids' => [self::US, 'A2EUQ1WTGCTBG2']]);

        // The real client, token provider and throttle, against faked HTTP.
        $this->app->instance(ClientFactory::class, new ClientFactory);
        ClientFactory::throttle($this->account->id)->reset();
    }

    private function client(): AmazonClient
    {
        return app(ClientFactory::class)->make($this->account->fresh());
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function fixture(string $name): array
    {
        return FakeAmazonClient::fixture($name);
    }

    private function fakeToken(): void
    {
        Http::fake([LwaTokenProvider::TOKEN_URL => Http::sequence()
            ->push(self::fixture('lwa_token'))
            ->push(self::fixture('lwa_token_second'))]);
    }

    public function test_the_refresh_token_is_exchanged_once_and_the_access_token_reused(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::response(self::fixture('marketplace_participations'))]);

        $client = $this->client();
        $first = $client->participations();
        $client->participations();

        $this->assertSame('ATVPDKIKX0DER', $first[0]['marketplace_id']);
        $this->assertSame('USD', $first[0]['currency']);
        $this->assertFalse($first[2]['participating']);

        $tokenRequests = Http::recorded(fn (Request $request) => $request->url() === LwaTokenProvider::TOKEN_URL);
        $this->assertCount(1, $tokenRequests, 'one token for both calls');

        [$tokenRequest] = $tokenRequests->first();
        $this->assertSame('POST', $tokenRequest->method());
        $this->assertTrue($tokenRequest->isForm());
        $this->assertSame([
            'grant_type' => 'refresh_token',
            'refresh_token' => self::REFRESH_TOKEN,
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET,
        ], $tokenRequest->data());

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/sellers/v1/marketplaceParticipations'
            && $request->hasHeader('x-amz-access-token', self::FIRST_TOKEN)
            && $request->hasHeader('User-Agent', HttpAmazonClient::USER_AGENT)
            && ! $request->hasHeader('Authorization'));
    }

    public function test_a_new_access_token_is_requested_once_the_cached_one_expires(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::response(self::fixture('marketplace_participations'))]);

        $this->client()->participations();

        $this->travel(3600 - LwaTokenProvider::SKEW_SECONDS - 5)->seconds();
        $this->client()->participations();
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === LwaTokenProvider::TOKEN_URL), 'still valid');

        $this->travel(10)->seconds();
        $this->client()->participations();

        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === LwaTokenProvider::TOKEN_URL), 'refreshed before Amazon expires it');
        $last = Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::API))->last()[0];
        $this->assertTrue($last->hasHeader('x-amz-access-token', self::SECOND_TOKEN));
    }

    public function test_the_cached_access_token_is_encrypted(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::response(self::fixture('marketplace_participations'))]);

        $this->client()->participations();

        $key = Kit::key('lwa', $this->account->id, substr(hash('sha256', self::CLIENT_ID.'|'.self::REFRESH_TOKEN), 0, 16));
        $stored = Cache::get($key);

        $this->assertIsString($stored);
        $this->assertStringNotContainsString('Atza|', $stored);
        $this->assertStringContainsString(self::FIRST_TOKEN, decrypt($stored, false));
    }

    public function test_changed_credentials_never_reuse_a_token_minted_for_the_old_ones(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::response(self::fixture('marketplace_participations'))]);

        $this->client()->participations();
        $this->account->forceFill(['credentials' => ['refresh_token' => 'Atzr|IwEBIanotherRefreshToken'] + $this->account->credentials])->save();
        $this->client()->participations();

        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === LwaTokenProvider::TOKEN_URL));
    }

    public function test_a_revoked_refresh_token_puts_the_connection_in_error_without_leaking_secrets(): void
    {
        Http::fake([LwaTokenProvider::TOKEN_URL => Http::response(self::fixture('lwa_invalid_grant'), 400)]);

        dispatch(new TestConnection($this->account->id, $this->admin->id));

        $account = $this->account->fresh();
        $this->assertSame(Connection::ERROR, $account->status);
        $this->assertStringContainsString('refused the refresh token', $account->last_error);
        foreach ([self::REFRESH_TOKEN, self::CLIENT_SECRET, self::CLIENT_ID] as $secret) {
            $this->assertStringNotContainsString($secret, $account->last_error);
        }
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), self::API));
    }

    public function test_a_wrong_client_secret_is_reported_as_such(): void
    {
        Http::fake([LwaTokenProvider::TOKEN_URL => Http::response(self::fixture('lwa_invalid_client'), 401)]);

        try {
            $this->client()->participations();
            $this->fail('expected a credentials failure');
        } catch (PermanentError $error) {
            $this->assertTrue($error->authentication);
            $this->assertStringContainsString('client id or secret', $error->getMessage());
        }
    }

    public function test_an_access_token_amazon_calls_expired_is_dropped_and_the_next_attempt_gets_a_new_one(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::sequence()
            ->push(self::fixture('unauthorized_expired'), 403)
            ->push(self::fixture('marketplace_participations'), 200)]);

        try {
            $this->client()->participations();
            $this->fail('expected a transient error');
        } catch (TransientError $error) {
            $this->assertStringContainsString('access token', $error->getMessage());
        }

        $this->client()->participations();

        $calls = Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::API))->values();
        $this->assertTrue($calls[0][0]->hasHeader('x-amz-access-token', self::FIRST_TOKEN));
        $this->assertTrue($calls[1][0]->hasHeader('x-amz-access-token', self::SECOND_TOKEN));
    }

    public function test_a_missing_role_is_permanent_but_not_a_credentials_failure(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/fba/inventory/v1/summaries*' => Http::response(self::fixture('unauthorized_role'), 403)]);

        try {
            $this->client()->fbaInventory();
            $this->fail('expected a permanent error');
        } catch (PermanentError $error) {
            $this->assertFalse($error->authentication);
            $this->assertStringContainsString('getInventorySummaries', $error->getMessage());
            $this->assertStringContainsString('role', $error->getMessage());
        }
    }

    public function test_a_server_error_is_transient(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders*' => Http::response(self::fixture('internal_failure'), 500)]);

        $this->expectException(TransientError::class);

        $this->client()->orders('2026-10-01T00:00:00Z');
    }

    public function test_orders_are_read_by_marketplace_list_for_merchant_fulfilled_orders(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders*' => Http::sequence()
            ->push(self::fixture('orders_page1'))
            ->push(self::fixture('orders_page2'))]);

        $first = $this->client()->orders('2026-10-01T00:00:00Z');
        $second = $this->client()->orders(null, null, $first->nextToken);

        $this->assertCount(3, $first->items);
        $this->assertSame('2YgYW55IGNhcm5hbCBwbGVhc3VyZS4=', $first->nextToken);
        $this->assertNull($second->nextToken);
        $this->assertSame('AFN', $second->items[1]['channel']);

        $order = $first->items[0];
        $this->assertSame('113-1000001-1000001', $order['id']);
        $this->assertSame('Unshipped', $order['status']);
        $this->assertSame('22.00', $order['total']);
        $this->assertSame('USD', $order['currency']);
        $this->assertNull($order['address'], 'a city and postcode without a street is not an address');
        $this->assertNull($order['customer_name']);

        $requests = Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::API))->values();
        parse_str((string) parse_url($requests[0][0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame([
            'MarketplaceIds' => 'ATVPDKIKX0DER,A2EUQ1WTGCTBG2',
            'LastUpdatedAfter' => '2026-10-01T00:00:00Z',
            'FulfillmentChannels' => 'MFN',
            'MaxResultsPerPage' => '100',
        ], $query);

        parse_str((string) parse_url($requests[1][0]->url(), PHP_URL_QUERY), $next);
        $this->assertSame(['MarketplaceIds' => 'ATVPDKIKX0DER,A2EUQ1WTGCTBG2', 'NextToken' => '2YgYW55IGNhcm5hbCBwbGVhc3VyZS4='], $next);
    }

    public function test_order_items_are_normalized_with_unit_prices(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders/113-1000001-1000001/orderItems*' => Http::response(self::fixture('order_items_113-1000001-1000001'))]);

        $items = $this->client()->orderItems('113-1000001-1000001');

        $this->assertSame([
            'id' => '52986411826454',
            'sku' => 'BOLT-1',
            'asin' => 'B0FIXBOLT1',
            'title' => 'Hex bolt M8 x 40, zinc plated',
            'quantity' => 2,
            'shipped' => 0,
            'line_total' => '8.00',
            'price' => '4.00',
            'tax' => '0.80',
            'shipping' => '0.00',
            'shipping_tax' => '0.00',
            'discount' => '0.00',
        ], $items[0]);
        $this->assertSame('1.00', $items[1]['discount']);
    }

    public function test_an_unknown_order_is_null(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders/*' => Http::response(['errors' => [['code' => 'NotFound', 'message' => 'Not found']]], 404)]);

        $this->assertNull($this->client()->order('999-0000000-0000000'));
    }

    public function test_buyer_details_are_read_with_a_restricted_data_token(): void
    {
        $this->fakeToken();
        Http::fake([
            self::API.'/tokens/2021-03-01/restrictedDataToken' => Http::response(self::fixture('restricted_data_token')),
            self::API.'/orders/v0/orders/113-1000001-1000001' => Http::response(self::fixture('order_with_buyer_details')),
        ]);

        $buyer = $this->client()->buyerDetails('113-1000001-1000001');

        $this->assertSame('Jordan Rivers', $buyer['customer_name']);
        $this->assertSame('0x9fixturebuyer@marketplace.amazon.com', $buyer['email']);
        $this->assertSame("410 Terry Ave N\nSuite 200\nSeattle WA 98109\nUS", $buyer['address']);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/tokens/2021-03-01/restrictedDataToken'
            && $request->method() === 'POST'
            && $request->data() === ['restrictedResources' => [[
                'method' => 'GET',
                'path' => '/orders/v0/orders/113-1000001-1000001',
                'dataElements' => ['buyerInfo', 'shippingAddress'],
            ]]]
            && $request->hasHeader('x-amz-access-token', self::FIRST_TOKEN));

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/orders/v0/orders/113-1000001-1000001'
            && $request->hasHeader('x-amz-access-token', 'Atz.sprdt|IQEBLjAsAhRmHjNgHpi0U-Dme37rR6CuUpSR'));
    }

    public function test_a_refused_restricted_data_token_is_reported_as_denied(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/tokens/2021-03-01/restrictedDataToken' => Http::response(self::fixture('unauthorized_role'), 403)]);

        $this->expectException(RestrictedDataDenied::class);

        $this->client()->buyerDetails('113-1000001-1000001');
    }

    public function test_listings_are_read_from_the_primary_marketplace(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/listings/2021-08-01/items/'.self::SELLER_ID.'*' => Http::sequence()
            ->push(self::fixture('listings_page1'))
            ->push(self::fixture('listings_page2'))]);

        $first = $this->client()->listings();
        $second = $this->client()->listings($first->nextToken);

        $this->assertEquals(['sku' => 'BOLT-1', 'mfn' => true, 'afn' => false, 'quantity' => 7, 'product_type' => 'HARDWARE'], array_intersect_key($first->items[0], array_flip(['sku', 'mfn', 'afn', 'quantity', 'product_type'])));
        $this->assertEquals(['sku' => 'BOLT-1-FBA', 'mfn' => false, 'afn' => true, 'quantity' => null], array_intersect_key($second->items[0], array_flip(['sku', 'mfn', 'afn', 'quantity'])));
        $this->assertNull($second->nextToken);

        $requests = Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::API))->values();
        parse_str((string) parse_url($requests[0][0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['marketplaceIds' => self::US, 'includedData' => 'summaries,fulfillmentAvailability', 'pageSize' => '20'], $query);
        parse_str((string) parse_url($requests[1][0]->url(), PHP_URL_QUERY), $next);
        $this->assertSame($first->nextToken, $next['pageToken']);
    }

    public function test_a_quantity_is_set_with_a_listings_patch_on_the_default_channel(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(self::fixture('patch_accepted'))]);

        $result = $this->client()->setQuantity('BOLT 1/A', 'HARDWARE', 9);

        $this->assertSame(['status' => 'ACCEPTED', 'submission_id' => 'f1dc2914-75dd-11ea-bc55-0242ac130003', 'issues' => []], $result);

        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'PATCH'
                && str_starts_with($request->url(), self::API.'/listings/2021-08-01/items/'.self::SELLER_ID.'/BOLT%201%2FA?')
                && $query === ['marketplaceIds' => 'ATVPDKIKX0DER,A2EUQ1WTGCTBG2']
                && $request->data() === [
                    'productType' => 'HARDWARE',
                    'patches' => [[
                        'op' => 'replace',
                        'path' => '/attributes/fulfillment_availability',
                        'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => 9]],
                    ]],
                ];
        });
    }

    public function test_an_invalid_patch_is_returned_with_its_error_issues_only(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(self::fixture('patch_invalid'))]);

        $result = $this->client()->setQuantity('TEE-S', 'SHIRT', 4);

        $this->assertSame('INVALID', $result['status']);
        $this->assertSame(["90220: 'fulfillment_availability' is required but not supplied."], $result['issues'], 'warnings are not errors');
    }

    public function test_fba_inventory_is_read_with_details_for_the_primary_marketplace(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/fba/inventory/v1/summaries*' => Http::response(self::fixture('fba_summaries'))]);

        $page = $this->client()->fbaInventory();

        $this->assertNull($page->nextToken);
        $this->assertSame([
            'sku' => 'BOLT-1-FBA', 'asin' => 'B0FIXBOLT1', 'fn_sku' => 'X00FIXB0LT', 'condition' => 'NewItem',
            'name' => 'Hex bolt M8 x 40, zinc plated', 'fulfillable' => 12, 'inbound_working' => 0, 'inbound_shipped' => 5,
            'inbound_receiving' => 1, 'reserved' => 2, 'unfulfillable' => 1, 'researching' => 0, 'total' => 21,
            'updated_at' => '2026-10-02T06:00:00Z',
        ], $page->items[0]);

        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), self::API.'/fba/inventory/v1/summaries')
                && $query === ['details' => 'true', 'granularityType' => 'Marketplace', 'granularityId' => self::US, 'marketplaceIds' => self::US];
        });
    }

    public function test_a_shipment_is_confirmed_with_its_package_and_a_repeat_counts_as_done(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders/113-1000001-1000001/shipmentConfirmation' => Http::sequence()
            ->push('', 204)
            ->push(self::fixture('shipment_duplicate'), 400)]);

        $package = [
            'package_reference_id' => 'INV-7',
            'carrier_code' => 'UPS',
            'shipping_method' => 'Ground',
            'tracking_number' => '1Z999AA10123456784',
            'ship_date' => '2026-10-02T15:00:00Z',
            'items' => [['order_item_id' => '52986411826454', 'quantity' => 2]],
        ];

        $this->client()->confirmShipment('113-1000001-1000001', self::US, $package);
        $this->client()->confirmShipment('113-1000001-1000001', self::US, $package);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->data() === [
                'marketplaceId' => self::US,
                'packageDetail' => [
                    'packageReferenceId' => 'INV-7',
                    'carrierCode' => 'UPS',
                    'shippingMethod' => 'Ground',
                    'trackingNumber' => '1Z999AA10123456784',
                    'shipDate' => '2026-10-02T15:00:00Z',
                    'orderItems' => [['orderItemId' => '52986411826454', 'quantity' => 2]],
                ],
            ]);
    }

    public function test_a_rejected_shipment_confirmation_is_permanent(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/orders/v0/orders/*/shipmentConfirmation' => Http::response(self::fixture('invalid_input'), 400)]);

        $this->expectException(PermanentError::class);
        $this->expectExceptionMessage('confirmShipment');

        $this->client()->confirmShipment('113-1000001-1000001', self::US, [
            'package_reference_id' => 'INV-8', 'carrier_code' => 'Other', 'carrier_name' => 'Local courier',
            'tracking_number' => 'X1', 'ship_date' => '2026-10-02T15:00:00Z', 'items' => [['order_item_id' => '1', 'quantity' => 1]],
        ]);
    }

    public function test_the_connection_test_checks_the_marketplaces_and_stores_what_amazon_said(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/sellers/v1/marketplaceParticipations' => Http::response(self::fixture('marketplace_participations'))]);
        $this->account->forceFill(['status' => Connection::PENDING, 'remote' => null])->save();
        \Illuminate\Support\Facades\Queue::fake([\Inventoros\Plugins\Amazon\Jobs\RunSync::class]);

        dispatch(new TestConnection($this->account->id, $this->admin->id));
        \Illuminate\Support\Facades\Queue::assertPushed(\Inventoros\Plugins\Amazon\Jobs\RunSync::class, fn ($job) => $job->resources === ['listings', 'fba'] && $job->mode === 'initial');

        $account = $this->account->fresh();
        $this->assertSame(Connection::CONNECTED, $account->status);
        $this->assertSame('USD', $account->remote['currency']);
        $this->assertSame(['ATVPDKIKX0DER', 'A2EUQ1WTGCTBG2'], array_column($account->remote['marketplaces'], 'id'), 'only marketplaces the seller participates in');

        $this->configure(['marketplace_ids' => [self::US, 'A1AM78C64UM0Y8']]);
        dispatch(new TestConnection($this->account->id, $this->admin->id));

        $this->assertSame(Connection::ERROR, $this->account->fresh()->status);
        $this->assertStringContainsString('Amazon.com.mx', $this->account->fresh()->last_error);
    }
}
