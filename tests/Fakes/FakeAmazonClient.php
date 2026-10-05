<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Tests\Fakes;

use Inventoros\Plugins\Amazon\SpApi\AmazonClient;
use Inventoros\Plugins\Amazon\SpApi\Normalizer;
use Inventoros\Plugins\Amazon\SpApi\Page;
use Inventoros\Plugins\Amazon\SpApi\RestrictedDataDenied;
use Throwable;

/**
 * One Amazon seller account in memory, loaded from the recorded Selling
 * Partner API responses in tests/Fixtures/spapi and read through the same
 * Normalizer as the real client. Records every call; failures can be
 * scripted per method, and listings can be refused (INVALID) per SKU.
 */
final class FakeAmazonClient implements AmazonClient
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $calls = [];

    /** @var array<int, array{sku: string, product_type: string, quantity: int}> one entry per setQuantity() call */
    public array $patches = [];

    /** @var array<int, array{order_id: string, marketplace_id: string, package: array<string, mixed>}> */
    public array $confirmations = [];

    /** @var array<string, array<int, string>> seller SKU => issues: answered INVALID */
    public array $refuse = [];

    /** @var array<int, array<string, mixed>> */
    public array $participations = [];

    /** @var array<int, array{0: array<int, array<string, mixed>>, 1: string|null}> order pages and their next tokens */
    public array $orderPages = [];

    /** @var array<string, array<string, mixed>> AmazonOrderId => order */
    public array $orders = [];

    /** @var array<string, array<int, array<string, mixed>>> AmazonOrderId => items */
    public array $orderItems = [];

    /** @var array<string, array{customer_name: string|null, email: string|null, address: string|null}> */
    public array $buyers = [];

    public bool $denyBuyerDetails = false;

    /** @var array<int, array{0: array<int, array<string, mixed>>, 1: string|null}> */
    public array $listingPages = [];

    /** @var array<int, array{0: array<int, array<string, mixed>>, 1: string|null}> */
    public array $fbaPages = [];

    /** @var array<string, array<int, Throwable>> */
    private array $failures = [];

    public function __construct()
    {
        $this->participations = array_map([Normalizer::class, 'participation'], self::fixture('marketplace_participations')['payload']);

        $first = self::fixture('orders_page1')['payload'];
        $second = self::fixture('orders_page2')['payload'];
        $this->orderPages = [
            [array_map([Normalizer::class, 'order'], $first['Orders']), $first['NextToken']],
            [array_map([Normalizer::class, 'order'], $second['Orders']), null],
        ];

        foreach ([$first['Orders'], $second['Orders']] as $orders) {
            foreach ($orders as $order) {
                $this->orders[$order['AmazonOrderId']] = Normalizer::order($order);
            }
        }

        foreach (glob(dirname(__DIR__).'/Fixtures/spapi/order_items_*.json') as $file) {
            $payload = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['payload'];
            $this->orderItems[$payload['AmazonOrderId']] = array_map([Normalizer::class, 'orderItem'], $payload['OrderItems']);
        }

        $page1 = self::fixture('listings_page1');
        $page2 = self::fixture('listings_page2');
        $this->listingPages = [
            [array_map(fn ($item) => Normalizer::listing($item, 'ATVPDKIKX0DER'), $page1['items']), $page1['pagination']['nextToken']],
            [array_map(fn ($item) => Normalizer::listing($item, 'ATVPDKIKX0DER'), $page2['items']), null],
        ];

        $this->fbaPages = [
            [array_map([Normalizer::class, 'fbaSummary'], self::fixture('fba_summaries')['payload']['inventorySummaries']), null],
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    public static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/spapi/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Make the next call to $method throw $error (queued: several calls fail in turn).
     */
    public function failNext(string $method, Throwable $error): void
    {
        $this->failures[$method][] = $error;
    }

    /**
     * Make the $call-th call (1-based, counted from now) to $method throw $error.
     */
    public function failOn(string $method, int $call, Throwable $error): void
    {
        $this->failOn[$method][$this->callsTo($method) + $call] = $error;
    }

    /** @var array<string, array<int, Throwable>> */
    private array $failOn = [];

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, fn ($call) => $call[0] === $method));
    }

    /**
     * Replace (or add) an order, as Amazon would show it after an update.
     *
     * @param  array<string, mixed>  $changes  normalized fields
     * @return array<string, mixed>
     */
    public function updateOrder(string $id, array $changes): array
    {
        $this->orders[$id] = array_merge($this->orders[$id] ?? ['id' => $id, 'channel' => 'MFN', 'marketplace_id' => 'ATVPDKIKX0DER'], $changes);

        return $this->orders[$id];
    }

    public function participations(): array
    {
        $this->record(__FUNCTION__, []);

        return $this->participations;
    }

    public function orders(?string $lastUpdatedAfter = null, ?string $createdAfter = null, ?string $nextToken = null): Page
    {
        $this->record(__FUNCTION__, [$lastUpdatedAfter, $createdAfter, $nextToken]);

        $page = $this->paged($this->orderPages, $nextToken);

        // Serve the current state of each order (updateOrder() may have changed it).
        return new Page(array_map(fn (array $order) => $this->orders[$order['id']] ?? $order, $page->items), $page->nextToken);
    }

    public function order(string $amazonOrderId): ?array
    {
        $this->record(__FUNCTION__, [$amazonOrderId]);

        return $this->orders[$amazonOrderId] ?? null;
    }

    public function orderItems(string $amazonOrderId): array
    {
        $this->record(__FUNCTION__, [$amazonOrderId]);

        return $this->orderItems[$amazonOrderId] ?? [];
    }

    public function buyerDetails(string $amazonOrderId): ?array
    {
        $this->record(__FUNCTION__, [$amazonOrderId]);

        if ($this->denyBuyerDetails) {
            throw new RestrictedDataDenied('Amazon denied createRestrictedDataToken (HTTP 403, Unauthorized): Access to requested resource is denied.');
        }

        return $this->buyers[$amazonOrderId] ?? null;
    }

    public function listings(?string $pageToken = null): Page
    {
        $this->record(__FUNCTION__, [$pageToken]);

        return $this->paged($this->listingPages, $pageToken);
    }

    public function listing(string $sku): ?array
    {
        $this->record(__FUNCTION__, [$sku]);

        foreach ($this->listingPages as [$items]) {
            foreach ($items as $item) {
                if ($item['sku'] === $sku) {
                    return $item;
                }
            }
        }

        return null;
    }

    public function setQuantity(string $sku, string $productType, int $quantity): array
    {
        $this->record(__FUNCTION__, [$sku, $productType, $quantity]);

        if (isset($this->refuse[$sku])) {
            return ['status' => 'INVALID', 'submission_id' => 'sub-'.$sku, 'issues' => $this->refuse[$sku]];
        }

        $this->patches[] = ['sku' => $sku, 'product_type' => $productType, 'quantity' => $quantity];

        return ['status' => 'ACCEPTED', 'submission_id' => 'sub-'.count($this->patches), 'issues' => []];
    }

    public function fbaInventory(?string $nextToken = null): Page
    {
        $this->record(__FUNCTION__, [$nextToken]);

        return $this->paged($this->fbaPages, $nextToken);
    }

    public function confirmShipment(string $amazonOrderId, string $marketplaceId, array $package): void
    {
        $this->record(__FUNCTION__, [$amazonOrderId, $marketplaceId, $package]);

        $this->confirmations[] = ['order_id' => $amazonOrderId, 'marketplace_id' => $marketplaceId, 'package' => $package];
    }

    /**
     * The quantity last set for a seller SKU, or null.
     */
    public function lastQuantity(string $sku): ?int
    {
        $found = null;

        foreach ($this->patches as $patch) {
            if ($patch['sku'] === $sku) {
                $found = $patch['quantity'];
            }
        }

        return $found;
    }

    /**
     * @param  array<int, array{0: array<int, array<string, mixed>>, 1: string|null}>  $pages
     */
    private function paged(array $pages, ?string $token): Page
    {
        $index = 0;

        if ($token !== null) {
            foreach ($pages as $i => [, $next]) {
                if ($next === $token) {
                    $index = $i + 1;
                }
            }
        }

        [$items, $next] = $pages[$index] ?? [[], null];

        return new Page($items, $next);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    private function record(string $method, array $arguments): void
    {
        $this->calls[] = [$method, $arguments];

        $count = $this->callsTo($method);
        if (isset($this->failOn[$method][$count])) {
            $error = $this->failOn[$method][$count];
            unset($this->failOn[$method][$count]);

            throw $error;
        }

        if (! empty($this->failures[$method])) {
            throw array_shift($this->failures[$method]);
        }
    }
}
