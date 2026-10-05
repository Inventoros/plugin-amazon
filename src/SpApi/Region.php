<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

/**
 * Selling Partner API regions, their endpoints and marketplaces.
 *
 * A seller account is authorized per region: one refresh token works for
 * every marketplace of the region it was issued in. A connection therefore
 * names one region and the marketplaces in it that it syncs.
 *
 * Endpoints and marketplace ids are Amazon's published values (Selling
 * Partner API "Endpoints" and "Marketplace IDs" pages). Check them against
 * the current documentation when Amazon opens a new marketplace.
 */
final class Region
{
    public const NA = 'NA';

    public const EU = 'EU';

    public const FE = 'FE';

    public const CODES = [self::NA, self::EU, self::FE];

    /** Production endpoints (no AWS Signature Version 4 since October 2023: the LWA access token alone authorizes a call). */
    public const ENDPOINTS = [
        self::NA => 'https://sellingpartnerapi-na.amazon.com',
        self::EU => 'https://sellingpartnerapi-eu.amazon.com',
        self::FE => 'https://sellingpartnerapi-fe.amazon.com',
    ];

    public const NAMES = [
        self::NA => 'North America',
        self::EU => 'Europe, Middle East, India and Africa',
        self::FE => 'Far East',
    ];

    /**
     * Marketplace id => [country code, name, region].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const MARKETPLACES = [
        'ATVPDKIKX0DER' => ['US', 'Amazon.com', self::NA],
        'A2EUQ1WTGCTBG2' => ['CA', 'Amazon.ca', self::NA],
        'A1AM78C64UM0Y8' => ['MX', 'Amazon.com.mx', self::NA],
        'A2Q3Y263D00KWC' => ['BR', 'Amazon.com.br', self::NA],
        'A1F83G8C2ARO7P' => ['GB', 'Amazon.co.uk', self::EU],
        'A1PA6795UKMFR9' => ['DE', 'Amazon.de', self::EU],
        'A13V1IB3VIYZZH' => ['FR', 'Amazon.fr', self::EU],
        'APJ6JRA9NG5V4' => ['IT', 'Amazon.it', self::EU],
        'A1RKKUPIHCS9HS' => ['ES', 'Amazon.es', self::EU],
        'A1805IZSGTT6HS' => ['NL', 'Amazon.nl', self::EU],
        'A2NODRKZP88ZB9' => ['SE', 'Amazon.se', self::EU],
        'A1C3SOZRARQ6R3' => ['PL', 'Amazon.pl', self::EU],
        'AMEN7PMS3EDWL' => ['BE', 'Amazon.com.be', self::EU],
        'A28R8C7NBKEWEA' => ['IE', 'Amazon.ie', self::EU],
        'A33AVAJ2PDY3EV' => ['TR', 'Amazon.com.tr', self::EU],
        'A2VIGQ35RCS4UG' => ['AE', 'Amazon.ae', self::EU],
        'A17E79C6D8DWNP' => ['SA', 'Amazon.sa', self::EU],
        'ARBP9OOSHTCHU' => ['EG', 'Amazon.eg', self::EU],
        'A21TJRUUN4KGV' => ['IN', 'Amazon.in', self::EU],
        'AE08WJ6YKNBMC' => ['ZA', 'Amazon.co.za', self::EU],
        'A1VC38T7YXB528' => ['JP', 'Amazon.co.jp', self::FE],
        'A39IBJ37TRP1C6' => ['AU', 'Amazon.com.au', self::FE],
        'A19VAU5U5O7RUS' => ['SG', 'Amazon.sg', self::FE],
    ];

    public static function valid(?string $region): bool
    {
        return in_array($region, self::CODES, true);
    }

    public static function endpoint(string $region): string
    {
        return self::ENDPOINTS[$region] ?? self::ENDPOINTS[self::NA];
    }

    /**
     * @return array<int, string> marketplace ids in $region
     */
    public static function marketplaces(string $region): array
    {
        return array_keys(array_filter(self::MARKETPLACES, fn (array $m) => $m[2] === $region));
    }

    public static function inRegion(string $marketplaceId, string $region): bool
    {
        return (self::MARKETPLACES[$marketplaceId][2] ?? null) === $region;
    }

    public static function marketplaceName(string $marketplaceId): string
    {
        return self::MARKETPLACES[$marketplaceId][1] ?? $marketplaceId;
    }

    /**
     * Every region with its marketplaces, for the connection form.
     *
     * @return array<int, array{code: string, name: string, marketplaces: array<int, array{id: string, country: string, name: string}>}>
     */
    public static function catalog(): array
    {
        return array_map(fn (string $code) => [
            'code' => $code,
            'name' => self::NAMES[$code],
            'marketplaces' => array_map(fn (string $id) => [
                'id' => $id,
                'country' => self::MARKETPLACES[$id][0],
                'name' => self::MARKETPLACES[$id][1],
            ], self::marketplaces($code)),
        ], self::CODES);
    }
}
