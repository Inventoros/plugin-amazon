<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Fakes;

use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\SpApi\AmazonClient;
use Inventoros\Plugins\Amazon\SpApi\ClientFactory;

/**
 * Hands every connection its own fake seller account (keyed by connection
 * id), so tenant tests can tell two accounts apart. The default fake
 * serves any connection without one of its own.
 */
final class FakeClientFactory extends ClientFactory
{
    /** @var array<int, FakeAmazonClient> */
    public array $accounts = [];

    /** @var array<int, int> connection ids served, in order */
    public array $served = [];

    public function __construct(public FakeAmazonClient $default) {}

    public function make(Connection $connection, int $timeout = 30): AmazonClient
    {
        $this->served[] = $connection->id;

        return $this->accounts[$connection->id] ?? $this->default;
    }
}
