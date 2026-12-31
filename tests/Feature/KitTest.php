<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Feature;

use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\Amazon\Kit\Support\CostBudget;
use Inventoros\Plugins\Amazon\Kit\Support\OperationThrottle;
use Inventoros\Plugins\Amazon\Kit\Support\RetryAfter;
use Inventoros\Plugins\Amazon\Kit\Sync\CursorStore;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Amazon\Kit\Webhooks\HmacSignature;
use Inventoros\Plugins\Amazon\Kit\Webhooks\WebhookInbox;
use Inventoros\Plugins\Amazon\SpApi\CarrierCodes;
use Inventoros\Plugins\Amazon\SpApi\Region;
use Inventoros\Plugins\Amazon\Tests\Concerns\AmazonWorld;
use Inventoros\Plugins\Amazon\Tests\TestCase;
use InvalidArgumentException;

/**
 * The integration kit's building blocks on their own, as the next
 * integration plugins will use them, plus the small Amazon tables.
 */
final class KitTest extends TestCase
{
    use AmazonWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_an_inbox_entry_can_be_claimed_exactly_once(): void
    {
        $inbox = app(WebhookInbox::class);
        [$entry] = $inbox->accept($this->account, 'ORDER_CHANGE', 'evt-1', '{"id":1}');
        $copy = WebhookInboxEntry::query()->find($entry->id);

        $this->assertTrue($inbox->claim($entry));
        $this->assertFalse($inbox->claim($copy), 'a second worker gets nothing');

        $inbox->processed($entry);
        $this->assertFalse($inbox->claim($entry->refresh()), 'a processed entry is never claimed again');
    }

    public function test_hmac_signatures(): void
    {
        $signature = HmacSignature::sign('body', 'secret');

        $this->assertTrue(HmacSignature::matches('body', 'secret', $signature));
        $this->assertFalse(HmacSignature::matches('body ', 'secret', $signature));
        $this->assertFalse(HmacSignature::matches('body', null, $signature));
    }

    public function test_mappings_are_unique_both_ways_per_entity(): void
    {
        $store = app(MappingStore::class);
        $a = $store->remember($this->account, 'listing', 'A', ['sku' => 'A']);
        $b = $store->remember($this->account, 'listing', 'B', ['sku' => 'B']);
        $fba = $store->remember($this->account, 'fba_listing', 'A-FBA', ['sku' => 'A-FBA']);

        $store->link($a, 'product', $this->bolt->id);
        $store->link($fba, 'product', $this->bolt->id);
        $this->addToAssertionCount(1);

        $this->expectException(MappingConflict::class);
        $store->link($b, 'product', $this->bolt->id);
    }

    public function test_out_of_order_changes_are_recognised(): void
    {
        $store = app(MappingStore::class);
        $mapping = $store->remember($this->account, 'order', '9');
        $store->touch($mapping, now());

        $this->assertTrue($store->isStale($mapping, now()->subMinute()));
        $this->assertFalse($store->isStale($mapping, now()->addMinute()));
    }

    public function test_cursors_never_move_backwards(): void
    {
        $cursors = app(CursorStore::class);
        $cursors->advance($this->account, 'orders', 'a', now());
        $cursors->advance($this->account, 'orders', 'b', now()->subDay());

        $this->assertSame('b', $cursors->get($this->account, 'orders')->cursor);
        $this->assertTrue($cursors->position($this->account, 'orders')->gt(now()->subHour()));
    }

    public function test_the_cost_budget_leaks_and_refills_even_at_very_slow_rates(): void
    {
        $budget = CostBudget::for(99, 100, 10);
        $budget->reset();

        $budget->reserve(80);
        $this->assertSame(0, $budget->waitFor(20));

        try {
            $budget->reserve(50);
            $this->fail('expected a rate limit');
        } catch (RateLimited $limited) {
            $this->assertSame(3, $limited->retryAfter, '(50 - 20) / 10 per second');
        }

        $slow = CostBudget::for(98, 1, 0.0167);
        $slow->reset();
        $slow->reserve(1);
        $this->assertSame(60, $slow->waitFor(1), 'one per minute, not rounded up to one per 10 seconds');

        $this->travel(61)->seconds();
        $this->assertSame(0, $slow->waitFor(1), 'follows the application clock');
    }

    public function test_operation_throttles_keep_a_bucket_per_operation_and_connection(): void
    {
        $limits = ['fast' => [5.0, 2.0], 'slow' => [0.5, 1.0]];
        $one = new OperationThrottle(1, $limits);
        $two = new OperationThrottle(2, $limits);
        $one->reset();
        $two->reset();

        $one->reserve('fast');
        $one->reserve('fast');

        try {
            $one->reserve('fast');
            $this->fail('the burst of 2 is used up');
        } catch (RateLimited $limited) {
            $this->assertSame(1, $limited->retryAfter);
            $this->assertStringContainsString('fast', $limited->getMessage());
        }

        $one->reserve('slow');
        $two->reserve('fast');
        $two->reserve('fast');
        $this->assertSame(2, $one->waitFor('slow'), 'one token at 0.5 per second');

        $one->observeRate('slow', '0.25');
        $this->assertSame(4, $one->waitFor('slow'), 'the reported rate wins');
        $one->observeRate('slow', 'garbage');
        $this->assertSame(4, $one->waitFor('slow'));

        $refused = $one->exhausted('fast', '7');
        $this->assertSame(7, $refused->retryAfter, 'Retry-After when the provider sent one');
        $this->assertSame(1, $one->exhausted('fast')->retryAfter);
        $this->assertSame([1.0, 1.0], (new OperationThrottle(3, []))->limitsFor('unknown'), 'a default for unlisted operations');
    }

    public function test_retry_after_headers(): void
    {
        $this->assertSame(2, RetryAfter::seconds('2.0'));
        $this->assertSame(5, RetryAfter::seconds(null, 5));
        $this->assertSame(5, RetryAfter::seconds('tomorrow', 5));
        $this->assertSame(5, RetryAfter::seconds('-3', 5));
        $this->assertSame(5, RetryAfter::seconds('1e10', 5));
        $this->assertEqualsWithDelta(30, RetryAfter::seconds(now()->addSeconds(30)->toRfc7231String()), 2);
    }

    public function test_history_never_holds_credentials(): void
    {
        $log = app(SyncRecorder::class)->log($this->account, null, 'error', 'Failed with '.self::REFRESH_TOKEN.', x-amz-access-token: Atza|IwEBIother-token-value, refresh_token=Atzr|leak&client_secret=amzn1.oa2-cs.v1.abc123 and amzn1.oa2-cs.v1.0123456789abcdef', [
            'context' => ['header' => self::CLIENT_SECRET, 'token' => 'Atza|IwEBIcontext'],
        ]);

        foreach ([self::REFRESH_TOKEN, 'Atza|IwEBIother', 'Atzr|leak', 'abc123', '0123456789abcdef'] as $secret) {
            $this->assertStringNotContainsString($secret, $log->message);
        }
        $this->assertStringNotContainsString(self::CLIENT_SECRET, json_encode($log->context));
        $this->assertStringNotContainsString('IwEBIcontext', json_encode($log->context));
    }

    public function test_a_dead_letter_only_rebuilds_this_plugins_jobs_for_its_own_connection(): void
    {
        $queue = app(DeadLetterQueue::class);
        $base = ['organization_id' => $this->organization->id, 'connection_id' => $this->account->id, 'kind' => 'x', 'error' => 'e', 'failed_at' => now()];

        foreach ([
            ['job' => \Illuminate\Foundation\Bus\PendingDispatch::class, 'args' => []],
            ['job' => \Inventoros\Plugins\Amazon\Jobs\PushInventory::class, 'args' => [$this->account->id + 1000]],
            ['job' => \Inventoros\Plugins\Amazon\Jobs\PushInventory::class, 'args' => 'nope'],
        ] as $payload) {
            try {
                $queue->rebuild(DeadLetter::create($base + ['payload' => $payload]));
                $this->fail('expected a refusal');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_regions_and_marketplaces(): void
    {
        $this->assertSame('https://sellingpartnerapi-eu.amazon.com', Region::endpoint('EU'));
        $this->assertTrue(Region::inRegion('A2EUQ1WTGCTBG2', 'NA'));
        $this->assertFalse(Region::inRegion('A1PA6795UKMFR9', 'NA'));
        $this->assertContains('A1VC38T7YXB528', Region::marketplaces('FE'));
        $this->assertSame('Amazon.co.uk', Region::marketplaceName('A1F83G8C2ARO7P'));
        $this->assertCount(3, Region::catalog());
    }

    public function test_carrier_codes(): void
    {
        $this->assertSame(['code' => 'UPS', 'name' => null], CarrierCodes::for('manual', 'UPS'));
        $this->assertSame(['code' => 'Canada Post', 'name' => null], CarrierCodes::for('canada post', null));
        $this->assertSame(['code' => 'Other', 'name' => 'Speedy'], CarrierCodes::for('manual', 'Speedy'));
        $this->assertSame(['code' => 'Other', 'name' => 'Other'], CarrierCodes::for('manual', null));
    }
}
