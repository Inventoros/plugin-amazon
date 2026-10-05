<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Inventoros\Plugins\Amazon\Kit\Exceptions\IntegrationException;

/**
 * Amazon refused the Restricted Data Token (or the restricted data) for an
 * order: the application is not approved for the role that covers buyer
 * personal information, or the order is not eligible. Orders are imported
 * without buyer details instead; nothing is retried.
 */
final class RestrictedDataDenied extends IntegrationException
{
    public function retryable(): bool
    {
        return false;
    }
}
