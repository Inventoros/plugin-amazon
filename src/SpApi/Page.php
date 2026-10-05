<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

/**
 * One page of a Selling Partner API list. SP-API pages with an opaque
 * NextToken (orders, FBA inventory) or pageToken (listings); null when
 * this is the last page.
 *
 * @template T
 */
final class Page
{
    /**
     * @param  array<int, T>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly ?string $nextToken = null,
    ) {}

    public function hasNextPage(): bool
    {
        return $this->nextToken !== null && $this->nextToken !== '';
    }
}
