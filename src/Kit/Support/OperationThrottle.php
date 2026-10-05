<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Kit\Support;

use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Kit;

/**
 * Per-operation rate limits for providers that limit each API operation on
 * its own (a usage plan of a steady rate plus a burst per operation, like
 * Amazon's Selling Partner API), as opposed to one budget per connection.
 *
 * Every (connection, operation) pair gets its own token bucket (a
 * CostBudget holding `burst` tokens, refilled at `rate` tokens per second).
 * Before a request, reserve() takes one token or throws RateLimited with
 * the seconds until one exists, so the job re-queues instead of sleeping in
 * a worker. After a response, observeRate() adopts the rate the provider
 * reported for this caller (it may differ from the published default), and
 * a refusal (HTTP 429) goes through exhausted(), which empties the bucket
 * and returns the RateLimited to throw.
 *
 * Buckets live in the cache store under plg:{slug}:rate:{connection}:{operation},
 * shared by every worker; a cold cache starts from a full burst, which is
 * what the provider does too.
 */
final class OperationThrottle
{
    /**
     * @param  array<string, array{0: float, 1: float}>  $limits  operation => [rate per second, burst]
     * @param  array{0: float, 1: float}  $default  for operations missing from $limits
     */
    public function __construct(
        private readonly int $connectionId,
        private readonly array $limits,
        private readonly array $default = [1.0, 1.0],
    ) {}

    public function bucket(string $operation): CostBudget
    {
        [$rate, $burst] = $this->limitsFor($operation);

        return new CostBudget(Kit::key('rate', $this->connectionId, $operation), max(1.0, $burst), max(0.0001, $rate));
    }

    /**
     * Take one request's token, or throw RateLimited with the wait.
     *
     * @throws RateLimited
     */
    public function reserve(string $operation): void
    {
        try {
            $this->bucket($operation)->reserve(1);
        } catch (RateLimited $limited) {
            throw new RateLimited("The {$operation} rate limit is used up; waiting for it to refill.", $limited->retryAfter);
        }
    }

    /**
     * The provider reported the steady rate (requests per second) that
     * applies to this caller and operation, e.g. an x-amzn-RateLimit-Limit
     * header. Unreadable values are ignored.
     */
    public function observeRate(string $operation, ?string $header): void
    {
        $header = trim((string) $header);

        if (! is_numeric($header) || (float) $header <= 0) {
            return;
        }

        $bucket = $this->bucket($operation);
        $bucket->observe($bucket->available(), null, (float) $header);
    }

    /**
     * The provider refused a request for exceeding the limit: the bucket is
     * emptied, and the wait is the provider's Retry-After when it sent one,
     * else the time one token takes to refill.
     */
    public function exhausted(string $operation, ?string $retryAfter = null, string $message = ''): RateLimited
    {
        $bucket = $this->bucket($operation);
        $bucket->observe(0);

        $wait = trim((string) $retryAfter) !== ''
            ? RetryAfter::seconds($retryAfter, max(1, $bucket->waitFor(1)))
            : max(1, $bucket->waitFor(1));

        return new RateLimited($message !== '' ? $message : "The provider refused {$operation} for exceeding its rate limit.", $wait);
    }

    /**
     * Seconds until $operation may be called again (0 when it may now).
     */
    public function waitFor(string $operation): int
    {
        return $this->bucket($operation)->waitFor(1);
    }

    public function reset(?string $operation = null): void
    {
        foreach ($operation === null ? array_keys($this->limits) : [$operation] as $name) {
            $this->bucket($name)->reset();
        }
    }

    /**
     * @return array{0: float, 1: float} [rate per second, burst]
     */
    public function limitsFor(string $operation): array
    {
        $limits = $this->limits[$operation] ?? $this->default;

        return [(float) $limits[0], (float) $limits[1]];
    }
}
