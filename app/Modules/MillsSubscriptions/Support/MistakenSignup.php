<?php

namespace App\Modules\MillsSubscriptions\Support;

use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Modules\MillsSubscriptions\Services\PaidOrderIngestor;

/**
 * A subscription created from an order that was never a subscription purchase.
 *
 * One-time purchases from the quiz results page became subscriptions — first through the
 * webhook until 2026-10-26, then through the scheduler's ingest sweep, which kept running
 * the old code until 2026-12-13 (64 more). Those were paused, and the personal area then
 * offered the customer "הפעל מנוי" with no warning: a customer who never asked for a
 * subscription pressed it and was charged two days later (#76882 → ₪270.90).
 *
 * The test is the ingest rule itself, applied to the order the subscription came from: if
 * that order would not create a subscription today, this one should not exist. A
 * subscription with no stored order (an import, a manual one) is never called mistaken.
 */
final class MistakenSignup
{
    public static function is(Subscription $subscription): bool
    {
        if (empty($subscription->original_order_id)) {
            return false;
        }

        return self::check((string) $subscription->original_order_id);
    }

    private static function check(string $orderId): bool
    {
        if (! ctype_digit($orderId)) {
            return false;
        }

        $event = WebhookEvent::query()
            ->where('topic', 'orders/paid')
            ->where('payload->id', (int) $orderId)
            ->latest('id')
            ->first();

        if ($event === null) {
            return false;
        }

        return app(PaidOrderIngestor::class)->subscriptionLines((array) $event->payload) === [];
    }
}
