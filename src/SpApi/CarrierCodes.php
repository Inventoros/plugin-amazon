<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

/**
 * Inventoros carrier names to Amazon's carrier codes for shipment
 * confirmations.
 *
 * Amazon accepts a fixed list of carrier codes (the CarrierCode values of
 * the Orders and Feeds APIs); anything else is sent as "Other" with the
 * carrier's own name, which Amazon accepts with a tracking number. Only
 * codes that are widely documented are mapped here; extend the list when a
 * carrier you use is reported as "Other".
 */
final class CarrierCodes
{
    public const OTHER = 'Other';

    /** lowercase name or key => Amazon carrier code */
    private const CODES = [
        'usps' => 'USPS',
        'ups' => 'UPS',
        'ups mail innovations' => 'UPS Mail Innovations',
        'fedex' => 'FedEx',
        'fedex smartpost' => 'FedEx SmartPost',
        'dhl' => 'DHL',
        'dhl express' => 'DHL',
        'dhl ecommerce' => 'DHL eCommerce',
        'canada post' => 'Canada Post',
        'canadapost' => 'Canada Post',
        'royal mail' => 'Royal Mail',
        'royalmail' => 'Royal Mail',
        'parcelforce' => 'Parcelforce',
        'dpd' => 'DPD',
        'gls' => 'GLS',
        'tnt' => 'TNT',
        'chronopost' => 'Chronopost',
        'la poste' => 'La Poste',
        'colissimo' => 'La Poste',
        'deutsche post' => 'Deutsche Post',
        'hermes' => 'Hermes Logistik Gruppe',
        'evri' => 'Hermes Logistik Gruppe',
        'yodel' => 'Yodel',
        'ontrac' => 'OnTrac',
        'lasership' => 'Lasership',
        'poste italiane' => 'Poste Italiane',
        'sda' => 'SDA',
        'yamato' => 'YAMATO',
        'sagawa' => 'SAGAWA',
        'japan post' => 'JP_EXPRESS',
        'blue dart' => 'BlueDart',
        'india post' => 'India Post',
        'aramex' => 'Aramex',
    ];

    /**
     * @return array{code: string, name: string|null} name only for "Other"
     */
    public static function for(?string $carrierKey, ?string $carrierName): array
    {
        foreach ([$carrierName, $carrierKey] as $candidate) {
            $key = strtolower(trim((string) $candidate));

            if ($key !== '' && isset(self::CODES[$key])) {
                return ['code' => self::CODES[$key], 'name' => null];
            }
        }

        $name = trim((string) ($carrierName ?: $carrierKey));

        return ['code' => self::OTHER, 'name' => $name === '' || strtolower($name) === 'manual' ? 'Other' : mb_substr($name, 0, 64)];
    }
}
