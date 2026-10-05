<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\Support;

use App\Models\Order\Order;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\Amazon\Kit\Models\Connection;
use Inventoros\Plugins\Amazon\Kit\Models\DeadLetter;
use Inventoros\Plugins\Amazon\Sync\SyncPolicy;
use Throwable;

/**
 * The plugin's outbound webhook events, sent through core's webhooks
 * (signed, retried, delivery-logged) when the running Inventoros supports
 * plugin events (register_webhook_event, Inventoros#251).
 *
 *   amazon.order_imported  an Amazon order became an Inventoros order
 *   amazon.sync_failed     sync work gave up and is waiting in the failed list
 *
 * Payloads never carry credentials or buyer personal information.
 */
final class Events
{
    public const ORDER_IMPORTED = 'amazon.order_imported';

    public const SYNC_FAILED = 'amazon.sync_failed';

    /**
     * @return array<string, string> event => description
     */
    public static function definitions(): array
    {
        return [
            self::ORDER_IMPORTED => 'An Amazon order was imported as an Inventoros order',
            self::SYNC_FAILED => 'Amazon sync work failed and needs attention',
        ];
    }

    public static function supported(): bool
    {
        return function_exists('register_webhook_event') && function_exists('dispatch_webhook_event');
    }

    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        foreach (self::definitions() as $event => $description) {
            register_webhook_event($event, $description, 'Amazon');
        }
    }

    public static function orderImported(Connection $connection, Order $order, array $amazonOrder): void
    {
        self::send(self::ORDER_IMPORTED, [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'amazon_order_id' => (string) ($amazonOrder['id'] ?? ''),
            'amazon_status' => (string) ($amazonOrder['status'] ?? ''),
            'marketplace_id' => (string) ($amazonOrder['marketplace_id'] ?? ''),
            'seller_id' => SyncPolicy::for($connection)->sellerId(),
            'connection_id' => $connection->id,
            'total' => $order->total,
            'currency' => $order->currency,
        ], $connection->organization_id);
    }

    public static function syncFailed(Connection $connection, DeadLetter $letter): void
    {
        self::send(self::SYNC_FAILED, [
            'connection_id' => $connection->id,
            'seller_id' => SyncPolicy::for($connection)->sellerId(),
            'kind' => $letter->kind,
            'reference' => $letter->reference,
            'error' => $letter->error,
            'failed_item_id' => $letter->id,
        ], $connection->organization_id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function send(string $event, array $data, int $organizationId): void
    {
        if (! self::supported()) {
            return;
        }

        try {
            dispatch_webhook_event($event, $data, $organizationId);
        } catch (Throwable $error) {
            // Never let an outbound notification fail the sync itself.
            Log::warning('Amazon plugin could not send a webhook event', ['event' => $event, 'error' => $error->getMessage()]);
        }
    }
}
