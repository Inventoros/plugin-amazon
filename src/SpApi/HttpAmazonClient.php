<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Amazon\Kit\Support\OperationThrottle;

/**
 * AmazonClient over the Selling Partner API.
 *
 * Authentication: every request carries a Login with Amazon access token
 * in the x-amz-access-token header (LwaTokenProvider refreshes and caches
 * it). Since October 2023 SP-API needs no AWS Signature Version 4 and no
 * IAM user or role, so the plugin holds only the app's LWA client id and
 * secret and the seller's refresh token. Buyer details need a Restricted
 * Data Token in place of the access token on that one call.
 *
 * Rate limits: every operation has its own usage plan (a rate and a burst,
 * Operations::LIMITS). OperationThrottle keeps a token bucket per
 * connection and operation, adopts the rate Amazon reports in
 * x-amzn-RateLimit-Limit, and turns a 429 QuotaExceeded into RateLimited
 * with the wait; the job re-queues itself instead of sleeping in a worker.
 *
 * Errors: 5xx and network failures are transient; an access token Amazon
 * calls expired or invalid is dropped and the call retried later with a
 * fresh one; 400/404/422 and a missing role (403) are permanent and name
 * the operation. Redirects are never followed. Credentials never appear
 * in messages.
 */
final class HttpAmazonClient implements AmazonClient
{
    public const USER_AGENT = 'Inventoros-Amazon/1.0 (Language=PHP)';

    private const MAX_PAGES = 20;

    /**
     * @param  array<int, string>  $marketplaceIds  the first one is the primary marketplace
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly string $sellerId,
        private readonly array $marketplaceIds,
        private readonly LwaTokenProvider $tokens,
        private readonly OperationThrottle $throttle,
        private readonly int $timeout = 30,
    ) {}

    public function participations(): array
    {
        $body = $this->json($this->send(Operations::MARKETPLACE_PARTICIPATIONS, 'get', '/sellers/v1/marketplaceParticipations'));

        return array_map([Normalizer::class, 'participation'], array_values(array_filter((array) ($body['payload'] ?? []), 'is_array')));
    }

    public function orders(?string $lastUpdatedAfter = null, ?string $createdAfter = null, ?string $nextToken = null): Page
    {
        $query = ['MarketplaceIds' => implode(',', $this->marketplaceIds)];

        if ($nextToken !== null && $nextToken !== '') {
            $query['NextToken'] = $nextToken;
        } else {
            $query += array_filter([
                'LastUpdatedAfter' => $lastUpdatedAfter,
                'CreatedAfter' => $lastUpdatedAfter === null ? ($createdAfter ?? now()->subDays(30)->utc()->format('Y-m-d\TH:i:s\Z')) : null,
                // Amazon fulfils FBA orders from FBA stock: never Inventoros stock.
                'FulfillmentChannels' => Normalizer::MFN,
                'MaxResultsPerPage' => 100,
            ], fn ($value) => $value !== null);
        }

        $payload = (array) ($this->json($this->send(Operations::GET_ORDERS, 'get', '/orders/v0/orders', $query))['payload'] ?? []);

        return new Page(
            array_map([Normalizer::class, 'order'], array_values(array_filter((array) ($payload['Orders'] ?? []), 'is_array'))),
            isset($payload['NextToken']) && $payload['NextToken'] !== '' ? (string) $payload['NextToken'] : null,
        );
    }

    public function order(string $amazonOrderId): ?array
    {
        $response = $this->send(Operations::GET_ORDER, 'get', '/orders/v0/orders/'.rawurlencode($amazonOrderId), allowMissing: true);

        if ($response === null) {
            return null;
        }

        $payload = $this->json($response)['payload'] ?? null;

        return is_array($payload) && ($payload['AmazonOrderId'] ?? '') !== '' ? Normalizer::order($payload) : null;
    }

    public function orderItems(string $amazonOrderId): array
    {
        $items = [];
        $token = null;
        $pages = 0;

        do {
            $payload = (array) ($this->json($this->send(
                Operations::GET_ORDER_ITEMS,
                'get',
                '/orders/v0/orders/'.rawurlencode($amazonOrderId).'/orderItems',
                $token === null ? [] : ['NextToken' => $token],
            ))['payload'] ?? []);

            foreach ((array) ($payload['OrderItems'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = Normalizer::orderItem($item);
                }
            }

            $token = isset($payload['NextToken']) && $payload['NextToken'] !== '' ? (string) $payload['NextToken'] : null;
        } while ($token !== null && ++$pages < self::MAX_PAGES);

        return $items;
    }

    public function buyerDetails(string $amazonOrderId): ?array
    {
        $path = '/orders/v0/orders/'.rawurlencode($amazonOrderId);

        try {
            $body = $this->json($this->send(Operations::CREATE_RESTRICTED_DATA_TOKEN, 'post', '/tokens/2021-03-01/restrictedDataToken', json: [
                'restrictedResources' => [[
                    'method' => 'GET',
                    'path' => $path,
                    'dataElements' => ['buyerInfo', 'shippingAddress'],
                ]],
            ]));

            $rdt = (string) ($body['restrictedDataToken'] ?? '');

            if ($rdt === '') {
                throw new RestrictedDataDenied('Amazon did not return a Restricted Data Token.');
            }

            $response = $this->send(Operations::GET_ORDER, 'get', $path, accessToken: $rdt, allowMissing: true);
        } catch (PermanentError $error) {
            if ($error->authentication) {
                throw $error;
            }

            throw new RestrictedDataDenied('Amazon did not share the buyer details: '.$error->getMessage());
        }

        $payload = $response === null ? null : ($this->json($response)['payload'] ?? null);

        if (! is_array($payload)) {
            return null;
        }

        $order = Normalizer::order($payload);

        if ($order['customer_name'] === null && $order['email'] === null && $order['address'] === null) {
            return null;
        }

        return ['customer_name' => $order['customer_name'], 'email' => $order['email'], 'address' => $order['address']];
    }

    public function listings(?string $pageToken = null): Page
    {
        $body = $this->json($this->send(Operations::SEARCH_LISTINGS, 'get', '/listings/2021-08-01/items/'.rawurlencode($this->sellerId), array_filter([
            'marketplaceIds' => $this->primary(),
            'includedData' => 'summaries,fulfillmentAvailability',
            'pageSize' => 20,
            'pageToken' => $pageToken,
        ], fn ($value) => $value !== null && $value !== '')));

        $next = $body['pagination']['nextToken'] ?? null;

        return new Page(
            array_map(fn (array $item) => Normalizer::listing($item, $this->primary()), array_values(array_filter((array) ($body['items'] ?? []), 'is_array'))),
            is_string($next) && $next !== '' ? $next : null,
        );
    }

    public function listing(string $sku): ?array
    {
        $response = $this->send(Operations::GET_LISTING, 'get', $this->listingPath($sku), [
            'marketplaceIds' => $this->primary(),
            'includedData' => 'summaries,fulfillmentAvailability',
        ], allowMissing: true);

        return $response === null ? null : Normalizer::listing($this->json($response), $this->primary());
    }

    public function setQuantity(string $sku, string $productType, int $quantity): array
    {
        $body = $this->json($this->send(Operations::PATCH_LISTING, 'patch', $this->listingPath($sku), [
            'marketplaceIds' => implode(',', $this->marketplaceIds),
        ], [
            'productType' => $productType,
            'patches' => [[
                'op' => 'replace',
                'path' => '/attributes/fulfillment_availability',
                'value' => [[
                    'fulfillment_channel_code' => Normalizer::MFN_CHANNEL_CODE,
                    'quantity' => max(0, $quantity),
                ]],
            ]],
        ]));

        $issues = [];

        foreach ((array) ($body['issues'] ?? []) as $issue) {
            if (is_array($issue) && strtoupper((string) ($issue['severity'] ?? 'ERROR')) === 'ERROR') {
                $issues[] = $this->clean(trim(($issue['code'] ?? '').': '.($issue['message'] ?? ''), ': '));
            }
        }

        return [
            'status' => strtoupper((string) ($body['status'] ?? 'INVALID')),
            'submission_id' => isset($body['submissionId']) ? (string) $body['submissionId'] : null,
            'issues' => $issues,
        ];
    }

    public function fbaInventory(?string $nextToken = null): Page
    {
        $body = $this->json($this->send(Operations::FBA_INVENTORY, 'get', '/fba/inventory/v1/summaries', array_filter([
            'details' => 'true',
            'granularityType' => 'Marketplace',
            'granularityId' => $this->primary(),
            'marketplaceIds' => $this->primary(),
            'nextToken' => $nextToken,
        ], fn ($value) => $value !== null && $value !== '')));

        $payload = (array) ($body['payload'] ?? []);
        $next = $body['pagination']['nextToken'] ?? null;

        return new Page(
            array_map([Normalizer::class, 'fbaSummary'], array_values(array_filter((array) ($payload['inventorySummaries'] ?? []), 'is_array'))),
            is_string($next) && $next !== '' ? $next : null,
        );
    }

    public function confirmShipment(string $amazonOrderId, string $marketplaceId, array $package): void
    {
        $detail = array_filter([
            'packageReferenceId' => (string) $package['package_reference_id'],
            'carrierCode' => (string) $package['carrier_code'],
            'carrierName' => $package['carrier_name'] ?? null,
            'shippingMethod' => $package['shipping_method'] ?? null,
            'trackingNumber' => (string) $package['tracking_number'],
            'shipDate' => (string) $package['ship_date'],
            'orderItems' => array_map(fn (array $item) => [
                'orderItemId' => (string) $item['order_item_id'],
                'quantity' => (int) $item['quantity'],
            ], (array) $package['items']),
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $this->send(Operations::CONFIRM_SHIPMENT, 'post', '/orders/v0/orders/'.rawurlencode($amazonOrderId).'/shipmentConfirmation', json: [
                'marketplaceId' => $marketplaceId,
                'packageDetail' => $detail,
            ], expectEmpty: true);
        } catch (PermanentError $error) {
            // A retried confirmation: Amazon already has this package for the order.
            if (! $error->authentication && preg_match('/already|duplicate/i', $error->getMessage()) === 1 && stripos($error->getMessage(), 'package') !== false) {
                return;
            }

            throw $error;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $json
     */
    private function send(
        string $operation,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        ?string $accessToken = null,
        bool $allowMissing = false,
        bool $expectEmpty = false,
    ): ?Response {
        $this->throttle->reserve($operation);

        $token = $accessToken ?? $this->tokens->accessToken();
        $url = rtrim($this->endpoint, '/').$path;
        $options = $query === [] ? [] : ['query' => $query];

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-amz-access-token' => $token])
                ->withUserAgent(self::USER_AGENT)
                ->timeout($this->timeout)
                ->connectTimeout(min(10, $this->timeout))
                ->withoutRedirecting()
                ->send(strtoupper($method), $url, $options);
        } catch (ConnectionException $error) {
            throw new TransientError("Could not reach Amazon ({$operation}): ".$this->clean($error->getMessage()));
        }

        $this->throttle->observeRate($operation, $response->header('x-amzn-RateLimit-Limit'));

        if ($allowMissing && $response->status() === 404) {
            return null;
        }

        $this->check($operation, $response, $accessToken !== null, $expectEmpty);

        return $response;
    }

    private function check(string $operation, Response $response, bool $restricted, bool $expectEmpty): void
    {
        $status = $response->status();
        [$code, $message] = $this->error($response);
        $detail = $message === '' ? '' : ": {$message}";

        if ($status === 429) {
            throw $this->throttle->exhausted($operation, $response->header('Retry-After'), "Amazon refused {$operation} for exceeding its rate limit (QuotaExceeded).");
        }

        if ($status >= 300 && $status < 400) {
            throw new PermanentError("Amazon redirected {$operation} (HTTP {$status}); the region endpoint may be wrong.");
        }

        if (($status === 401 || $status === 403) && ! $restricted && preg_match('/access token|token.*(expired|invalid)/i', $message) === 1) {
            // The cached access token was rejected: drop it; the retry gets a fresh one.
            $this->tokens->forget();

            throw new TransientError("Amazon rejected the access token for {$operation}{$detail}. A new one is requested on the next attempt.");
        }

        if ($status === 401 || $status === 403) {
            throw new PermanentError("Amazon denied {$operation} (HTTP {$status}{$this->codeLabel($code)}){$detail}. Check that the app has the Selling Partner API role this needs and that the seller authorized it.");
        }

        if ($status >= 500) {
            throw new TransientError("Amazon had a server error on {$operation} (HTTP {$status}).");
        }

        if ($status >= 400) {
            throw new PermanentError("Amazon rejected {$operation} (HTTP {$status}{$this->codeLabel($code)}){$detail}");
        }

        if ($expectEmpty || $status === 204) {
            return;
        }

        if (! is_array($response->json())) {
            throw new TransientError("Amazon answered {$operation} with something that is not JSON (HTTP {$status}).");
        }
    }

    /**
     * The first entry of SP-API's {"errors": [{"code", "message", "details"}]}.
     *
     * @return array{0: string, 1: string}
     */
    private function error(Response $response): array
    {
        $body = $response->json();
        $first = is_array($body) && is_array($body['errors'][0] ?? null) ? $body['errors'][0] : [];

        return [(string) ($first['code'] ?? ''), $this->clean((string) ($first['message'] ?? ''))];
    }

    private function codeLabel(string $code): string
    {
        return $code === '' ? '' : ", {$code}";
    }

    private function listingPath(string $sku): string
    {
        return '/listings/2021-08-01/items/'.rawurlencode($this->sellerId).'/'.rawurlencode($sku);
    }

    private function primary(): string
    {
        return (string) ($this->marketplaceIds[0] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function json(?Response $response): array
    {
        $body = $response?->json();

        return is_array($body) ? $body : [];
    }

    private function clean(string $message): string
    {
        $message = (string) preg_replace('/\bAtz[ar]\|[A-Za-z0-9\-_.+\/=|]+/', '[redacted]', $message);

        return mb_substr($message, 0, 500);
    }
}
