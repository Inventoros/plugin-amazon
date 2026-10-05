<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Amazon\Jobs\PushInventory;
use Inventoros\Plugins\Amazon\Jobs\RunSync;
use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Amazon\Kit\Jobs\RetryDecision;
use Inventoros\Plugins\Amazon\Kit\Jobs\RetryPolicy;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Amazon\Sync\InventoryPush;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;
use Inventoros\Plugins\Amazon\SpApi\LwaTokenProvider;
use Inventoros\Plugins\Amazon\SpApi\Operations;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\Fakes\FakeAmazonClient;
use Inventoros\Plugins\Amazon\Tests\TestCase;

/**
 * SP-API usage plans per operation (rate and burst), 429 QuotaExceeded,
 * 5xx retries with backoff then dead-letter, and the circuit breaker,
 * through the real client against faked Amazon responses.
 */
final class RetryAndRateLimitTest extends TestCase
{
    use AmazonWorld;

    private const API = 'https://sellingpartnerapi-na.amazon.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();

        $this->app->instance(ClientFactory::class, new ClientFactory);
        ClientFactory::throttle($this->account->id)->reset();
        // Evaluated per request, so a test can swap the token answer.
        Http::fake([LwaTokenProvider::TOKEN_URL => fn () => $this->tokenResponse ?? Http::response(FakeAmazonClient::fixture('lwa_token'))]);
    }

    private mixed $tokenResponse = null;

    private function apiCalls(string $path): int
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::API.$path))->count();
    }

    public function test_each_operation_has_its_own_burst_and_rate(): void
    {
        Http::fake([
            self::API.'/orders/v0/orders/*' => Http::response(['payload' => ['AmazonOrderId' => '113-1000001-1000001', 'OrderStatus' => 'Unshipped']]),
            self::API.'/orders/v0/orders*' => Http::response(['payload' => ['Orders' => []]]),
        ]);
        $client = app(ClientFactory::class)->make($this->account);

        [$rate, $burst] = Operations::LIMITS[Operations::GET_ORDERS];
        for ($i = 0; $i < $burst; $i++) {
            $client->orders('2026-10-01T00:00:00Z');
        }

        try {
            $client->orders('2026-10-01T00:00:00Z');
            $this->fail('the getOrders burst is used up');
        } catch (RateLimited $limited) {
            $this->assertEqualsWithDelta(1 / $rate, $limited->retryAfter, 2, 'one token refills in about a minute');
            $this->assertStringContainsString('getOrders', $limited->getMessage());
        }

        $this->assertSame((int) $burst, $this->apiCalls('/orders/v0/orders?'), 'the request over the burst was never sent');

        // getOrder has its own bucket and is not affected.
        $this->assertNotNull($client->order('113-1000001-1000001'));

        // Another connection has its own buckets too.
        $other = $this->connect([], null, null, 'A3OTHERSELLER');
        ClientFactory::throttle($other->id)->reset();
        app(ClientFactory::class)->make($other)->orders('2026-10-01T00:00:00Z');
        $this->addToAssertionCount(1);
    }

    public function test_the_rate_amazon_reports_is_adopted(): void
    {
        Http::fake([self::API.'/fba/inventory/v1/summaries*' => Http::response(FakeAmazonClient::fixture('fba_summaries'), 200, ['x-amzn-RateLimit-Limit' => '0.1'])]);
        $client = app(ClientFactory::class)->make($this->account);

        $client->fbaInventory();
        $client->fbaInventory();

        try {
            $client->fbaInventory();
            $this->fail('the burst of 2 is used up');
        } catch (RateLimited $limited) {
            $this->assertEqualsWithDelta(10, $limited->retryAfter, 1, '0.1 requests per second, as Amazon said, not the published 2');
        }
    }

    public function test_a_429_quota_exceeded_waits_without_using_an_attempt_and_keeps_the_work(): void
    {
        Queue::fake([PushInventory::class]);
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(FakeAmazonClient::fixture('quota_exceeded'), 429, ['x-amzn-RateLimit-Limit' => '5.0'])]);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);

        (new PushInventory($this->account->id))->handle();

        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->attempt === 1 && $job->throttles === 1
            && now()->diffInSeconds($job->delay, false) >= 0 && now()->diffInSeconds($job->delay, false) <= 2);
        $this->assertSame(0, DeadLetter::query()->count());
        $this->assertSame(0, $this->account->fresh()->consecutive_failures, 'a rate limit is not a failure');
        $this->assertSame(1, OutboxEntry::query()->count());
        $this->assertGreaterThan(0, ClientFactory::throttle($this->account->id)->waitFor(Operations::PATCH_LISTING), 'the bucket was emptied');
    }

    public function test_a_429_with_retry_after_waits_that_long(): void
    {
        Queue::fake([RunSync::class]);
        Http::fake([self::API.'/orders/v0/orders*' => Http::response(FakeAmazonClient::fixture('quota_exceeded'), 429, ['Retry-After' => '45'])]);

        (new RunSync($this->account->id, ['orders'], 'incremental', 'schedule'))->handle();

        Queue::assertPushed(RunSync::class, fn (RunSync $job) => $job->throttles === 1 && abs(now()->diffInSeconds($job->delay, false) - 45) <= 1);
    }

    public function test_after_the_wait_the_push_goes_through(): void
    {
        Queue::fake([PushInventory::class]);
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::sequence()
            ->push(FakeAmazonClient::fixture('quota_exceeded'), 429)
            ->push(FakeAmazonClient::fixture('patch_accepted'), 200)]);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);

        (new PushInventory($this->account->id))->handle();
        $retry = Queue::pushed(PushInventory::class)->first();

        $this->travel(3)->seconds();
        $retry->handle();

        $this->assertSame(2, $this->apiCalls('/listings/'));
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame(10, $this->mapping('listing', 'BOLT-1')->meta('pushed_quantity'));
    }

    public function test_a_5xx_is_retried_with_backoff(): void
    {
        Queue::fake([PushInventory::class]);
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(FakeAmazonClient::fixture('internal_failure'), 503)]);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);

        (new PushInventory($this->account->id))->handle();

        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->attempt === 2
            && abs(now()->diffInSeconds($job->delay, false) - 15) <= 1);
        $this->assertSame(1, $this->account->fresh()->consecutive_failures);
        $this->assertSame(0, DeadLetter::query()->count());
    }

    public function test_the_last_5xx_attempt_is_dead_lettered_and_announced(): void
    {
        Queue::fake([PushInventory::class]);
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(FakeAmazonClient::fixture('internal_failure'), 500)]);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);
        $failed = [];
        add_action('amazon_sync_failed', function ($connection, $letter) use (&$failed) {
            $failed[] = $letter->id;
        });

        $job = new PushInventory($this->account->id);
        $job->attempt = 5;
        $job->handle();

        Queue::assertNotPushed(PushInventory::class);
        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_inventory', $letter->kind);
        $this->assertSame(5, $letter->attempts);
        $this->assertStringContainsString('HTTP 500', $letter->error);
        $this->assertSame([$letter->id], $failed);
        $this->assertSame(1, OutboxEntry::query()->count(), 'the work is kept');
    }

    public function test_a_retried_job_runs_through_every_backoff_then_dead_letters_once(): void
    {
        Http::fake([self::API.'/listings/2021-08-01/items/*' => Http::response(FakeAmazonClient::fixture('internal_failure'), 500)]);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);

        // The sync queue runs every retry at once: 5 attempts, then one dead letter.
        dispatch(new PushInventory($this->account->id));

        $this->assertSame(5, $this->apiCalls('/listings/'));
        $this->assertSame(1, DeadLetter::query()->count());
        $this->assertSame(5, $this->account->fresh()->consecutive_failures);
        $this->assertTrue($this->account->fresh()->isPaused(), 'five failures in a row open the circuit');
    }

    public function test_rejected_credentials_stop_the_connection_at_once(): void
    {
        Queue::fake([PushInventory::class]);
        $this->tokenResponse = Http::response(FakeAmazonClient::fixture('lwa_invalid_grant'), 400);
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);

        (new PushInventory($this->account->id))->handle();

        Queue::assertNotPushed(PushInventory::class);
        $account = $this->account->fresh();
        $this->assertSame(Connection::ERROR, $account->status);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, $account->last_error);
        $this->assertSame(1, DeadLetter::query()->count());
    }

    public function test_an_open_circuit_sends_nothing_until_resumed(): void
    {
        $health = app(ConnectionHealth::class);

        foreach (range(1, 5) as $i) {
            $health->recordFailure($this->account->refresh(), 'HTTP 503');
        }

        $account = $this->account->fresh();
        $this->assertTrue($account->isPaused());
        $this->assertSame('paused', $health->state($account));

        Http::fake();
        app(\Inventoros\Plugins\Amazon\Kit\Outbox\Outbox::class)->put($this->account, InventoryPush::KIND, 'p'.$this->bolt->id);
        dispatch(new PushInventory($this->account->id));
        $this->assertSame(0, $this->apiCalls(''));
        $this->assertSame(1, OutboxEntry::query()->count());

        $this->actingAs($this->admin)->post(route('plg.amazon.actions.connections.resume', $account))->assertRedirect();
        $this->assertTrue($this->account->fresh()->canSync());
    }

    public function test_the_retry_policy(): void
    {
        $policy = new RetryPolicy;

        $this->assertSame(RetryDecision::RETRY, $policy->decide(new TransientError('x'), 1, 0)->action);
        $this->assertSame([15, 60, 240, 900], [$policy->delayBefore(2), $policy->delayBefore(3), $policy->delayBefore(4), $policy->delayBefore(5)]);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new TransientError('x'), 5, 0)->action);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new PermanentError('x'), 1, 0)->action);
        $this->assertSame(RetryDecision::RETRY, $policy->decide(new \RuntimeException('bug'), 1, 0)->action);

        $throttle = $policy->decide(new RateLimited('x', 12), 5, 3);
        $this->assertSame(RetryDecision::THROTTLE, $throttle->action, 'a rate limit on the last attempt still waits');
        $this->assertSame(12, $throttle->delay);
        $this->assertSame(900, $policy->decide(new RateLimited('x', 99999), 1, 0)->delay, 'capped');
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new RateLimited('x', 1), 1, 30)->action);
    }
}
