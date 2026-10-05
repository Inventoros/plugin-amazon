<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Sync;

use Illuminate\Support\Carbon;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\Amazon\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\Mapping;
use Inventoros\Plugins\Amazon\Kit\Models\SyncRun;
use Inventoros\Plugins\Amazon\Kit\Sync\SyncRecorder;
use Throwable;

/**
 * Amazon listings (seller SKUs) against Inventoros products and variants.
 *
 * Every listing of the seller in the primary marketplace gets a mapping
 * row keyed by its seller SKU, with what Amazon says about it: ASIN,
 * product type (needed to patch it), fulfillment channels (merchant-
 * fulfilled DEFAULT, Amazon-fulfilled AMAZON_*), its current MFN quantity
 * and status.
 *
 * Merchant-fulfilled and Amazon-fulfilled listings are two mapping
 * entities, because a seller sells the same product under two SKUs (one
 * per channel, as Amazon requires) and both must point at the same
 * Inventoros product:
 *   listing      has a merchant-fulfilled offer: quantity pushes and order
 *                imports use it
 *   fba_listing  fulfilled by Amazon only: FBA inventory is shown (and,
 *                when the connection opts in, reconciled) through it; never
 *                pushed to, never imported
 *
 * A seller SKU equal to exactly one Inventoros variant SKU (or product SKU
 * of a product not sold by variant) is SUGGESTED; a person confirms
 * suggestions on the Mappings page before anything syncs. No match,
 * several matches, or a match another Amazon SKU already holds are left
 * for review as unmatched or conflict, never guessed. Seller SKUs often
 * differ from warehouse SKUs; those are linked by hand.
 */
final class Listings
{
    public const ENTITY = 'listing';

    public const FBA_ENTITY = 'fba_listing';

    public const ENTITIES = [self::ENTITY, self::FBA_ENTITY];

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * @param  array<string, mixed>  $listing  Normalizer::listing() shape
     * @return string the run counter to bump (created, updated, skipped, failed)
     */
    public function ingest(Connection $connection, array $listing, ?SyncRun $run = null): string
    {
        $sku = (string) ($listing['sku'] ?? '');

        if ($sku === '') {
            return 'skipped';
        }

        $entity = self::entityFor($listing);

        try {
            $existing = $this->mappings->find($connection, $entity, $sku);
            $updatedAt = isset($listing['updated_at']) ? Carbon::parse($listing['updated_at']) : null;

            if ($existing !== null && $this->mappings->isStale($existing, $updatedAt)) {
                return 'skipped';
            }

            $mapping = $this->mappings->remember($connection, $entity, $sku, [
                'external_label' => ($listing['name'] ?? '') !== '' ? $listing['name'] : $sku,
                'sku' => $sku,
                'meta' => [
                    'asin' => $listing['asin'] ?? null,
                    'product_type' => $listing['product_type'] ?? null,
                    'condition' => $listing['condition'] ?? null,
                    'channels' => $listing['channels'] ?? [],
                    'mfn' => (bool) ($listing['mfn'] ?? false),
                    'afn' => (bool) ($listing['afn'] ?? false),
                    'amazon_quantity' => $listing['quantity'] ?? null,
                    'listing_status' => $listing['status'] ?? [],
                ],
            ]);

            if (in_array($mapping->status, [Mapping::PENDING, Mapping::UNMATCHED, Mapping::CONFLICT], true)) {
                $this->match($connection, $mapping);
            }

            $this->mappings->touch($mapping, $updatedAt);

            return $existing === null ? 'created' : 'updated';
        } catch (Throwable $error) {
            $this->recorder->log($connection, $run, 'error', "Listing {$sku}: {$error->getMessage()}", [
                'entity' => $entity,
                'external_id' => $sku,
                'action' => 'ingest',
            ]);

            return 'failed';
        }
    }

    /**
     * A listing with a merchant-fulfilled offer is a "listing"; one Amazon
     * fulfils only is an "fba_listing".
     *
     * @param  array<string, mixed>  $listing
     */
    public static function entityFor(array $listing): string
    {
        return ($listing['mfn'] ?? false) === true || ($listing['afn'] ?? false) !== true ? self::ENTITY : self::FBA_ENTITY;
    }

    /**
     * The mapping FBA stock of a seller SKU belongs to: its FBA listing,
     * else a listing with the same SKU.
     */
    public function forFba(Connection $connection, string $sku): ?Mapping
    {
        return $this->mappings->find($connection, self::FBA_ENTITY, $sku) ?? $this->mappings->find($connection, self::ENTITY, $sku);
    }

    /**
     * Suggest the Inventoros record with the same SKU, when there is exactly one.
     */
    public function match(Connection $connection, Mapping $mapping): Mapping
    {
        if ($mapping->sku === null || $mapping->sku === '') {
            return $this->mappings->unlink($mapping, Mapping::UNMATCHED);
        }

        $candidates = SkuMatcher::candidates($connection->organization_id, $mapping->sku);

        if ($candidates === []) {
            $this->noteConflict($mapping, null);

            return $this->mappings->unlink($mapping, Mapping::UNMATCHED);
        }

        if (count($candidates) > 1) {
            $this->noteConflict($mapping, 'Several Inventoros records have this SKU.');

            return $this->mappings->unlink($mapping, Mapping::CONFLICT);
        }

        try {
            $this->mappings->link($mapping, $candidates[0]['type'], $candidates[0]['id'], Mapping::SUGGESTED);
            $this->noteConflict($mapping, null);
        } catch (MappingConflict $conflict) {
            $this->noteConflict($mapping, $conflict->getMessage());
            $this->mappings->unlink($mapping->refresh(), Mapping::CONFLICT);
        }

        return $mapping->refresh();
    }

    private function noteConflict(Mapping $mapping, ?string $reason): void
    {
        $meta = $mapping->meta ?? [];

        if ($reason === null) {
            unset($meta['conflict']);
        } else {
            $meta['conflict'] = $reason;
        }

        $mapping->meta = $meta;
        $mapping->save();
    }
}
