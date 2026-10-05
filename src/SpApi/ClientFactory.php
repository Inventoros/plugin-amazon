<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Support\OperationThrottle;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;

/**
 * Builds the client for a connection. Resolved from the container, so the
 * tests swap in a factory that returns a fake client.
 *
 * Amazon's endpoints are fixed per region (Region::ENDPOINTS), never a
 * user-entered URL, so there is no address to check for SSRF.
 */
class ClientFactory
{
    public function make(Connection $connection, int $timeout = 30): AmazonClient
    {
        $clientId = $connection->credential('client_id');
        $clientSecret = $connection->credential('client_secret');
        $refreshToken = $connection->credential('refresh_token');

        if ($clientId === null || $clientSecret === null || $refreshToken === null) {
            throw new PermanentError('This connection is missing its Login with Amazon client id, client secret or refresh token. Add them in the connection settings.', authentication: true);
        }

        $policy = SyncPolicy::for($connection);

        if ($policy->sellerId() === '') {
            throw new PermanentError('This connection has no seller id (Merchant Token).');
        }

        if ($policy->marketplaceIds() === []) {
            throw new PermanentError('Choose at least one marketplace for this connection.');
        }

        return new HttpAmazonClient(
            Region::endpoint($policy->region()),
            $policy->sellerId(),
            $policy->marketplaceIds(),
            $this->tokens($connection, $clientId, $clientSecret, $refreshToken),
            self::throttle($connection->id),
            $timeout,
        );
    }

    public function tokens(Connection $connection, string $clientId, string $clientSecret, string $refreshToken): LwaTokenProvider
    {
        return new LwaTokenProvider($connection->id, $clientId, $clientSecret, $refreshToken);
    }

    public static function throttle(int $connectionId): OperationThrottle
    {
        return new OperationThrottle($connectionId, Operations::LIMITS);
    }
}
