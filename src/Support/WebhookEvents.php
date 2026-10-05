<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter\Support;

/**
 * The plugin's outbound webhook events.
 *
 * Named "{slug}.{event}" (lowercase letters, digits and underscores after the
 * dot). Users subscribe to them in Settings > Webhooks next to the core
 * events; core signs, delivers, retries and SSRF-checks every delivery.
 * On cores without register_webhook_event() nothing is registered and
 * dispatch() does nothing, so the plugin still works there.
 */
final class WebhookEvents
{
    public const SETTINGS_UPDATED = 'starter.settings_updated';

    public static function available(): bool
    {
        return function_exists('register_webhook_event') && function_exists('dispatch_webhook_event');
    }

    /**
     * @return array<string, string> event => description shown in the event picker
     */
    public static function definitions(): array
    {
        return [
            self::SETTINGS_UPDATED => 'When the Starter settings of the organization are saved',
        ];
    }

    /**
     * Send an event to the organization's subscribed webhooks, after the
     * surrounding transaction commits. Never put secrets in $data.
     *
     * @param  array<string, mixed>  $data
     */
    public static function dispatch(string $event, array $data, int $organizationId): void
    {
        if (! self::available()) {
            return;
        }

        dispatch_webhook_event($event, $data, $organizationId);
    }
}
