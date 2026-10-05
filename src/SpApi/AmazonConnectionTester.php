<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Inventoros\Plugins\Amazon\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\Amazon\Kit\Connections\TestResult;
use Inventoros\Plugins\Amazon\Kit\Exceptions\IntegrationException;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;

/**
 * Exchanges the refresh token for an access token and reads the seller's
 * marketplace participations: proves the LWA credentials, the region and
 * the Sellers API role in one cheap call. Also checks that the seller
 * sells in every marketplace the connection names.
 */
final class AmazonConnectionTester implements ConnectionTester
{
    public function __construct(private readonly ClientFactory $clients) {}

    public function test(Connection $connection): TestResult
    {
        try {
            $participations = $this->clients->make($connection)->participations();
        } catch (IntegrationException $error) {
            return TestResult::failed($error->getMessage());
        }

        $policy = SyncPolicy::for($connection);
        $active = [];

        foreach ($participations as $participation) {
            if ($participation['participating']) {
                $active[$participation['marketplace_id']] = $participation;
            }
        }

        $missing = array_values(array_diff($policy->marketplaceIds(), array_keys($active)));

        if ($missing !== []) {
            $names = implode(', ', array_map([Region::class, 'marketplaceName'], $missing));

            return TestResult::failed("The credentials work, but this seller does not sell in {$names}. Choose the marketplaces the account participates in.");
        }

        $primary = $active[$policy->primaryMarketplace()] ?? null;

        return TestResult::passed('Connected to '.count($active).' Amazon marketplace(s) in '.Region::NAMES[$policy->region()].'.', [
            'marketplaces' => array_values(array_map(fn (array $p) => [
                'id' => $p['marketplace_id'],
                'name' => $p['name'],
                'country' => $p['country'],
                'currency' => $p['currency'],
                'suspended_listings' => $p['suspended_listings'],
                'synced' => in_array($p['marketplace_id'], $policy->marketplaceIds(), true),
            ], $active)),
            'currency' => $primary['currency'] ?? null,
            'store_name' => $primary['domain'] ?? ($primary['name'] ?? null),
        ]);
    }
}
