<?php

namespace App\Observers;

use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\Shopify\DraftOrderService;
use App\Modules\MillsSubscriptions\Support\Timeline;
use BackedEnum;
use Throwable;

/**
 * Puts every move of the billing gate on the timeline.
 *
 * `payment_state` is written from half a dozen places — a card update, the charge
 * pipeline failing closed, an import, the admin edit form — and none of them recorded it.
 * When a saved card was followed two minutes later by "card required" there was no way to
 * tell which of them had done it (subscription 62, 2026-10-28). Hooking the model rather
 * than each writer means a new code path cannot forget.
 */
class SubscriptionObserver
{
    /**
     * A subscription switched back on never charges on the spot.
     *
     * The dispatcher charges anything due "now or earlier", so resuming a subscription whose
     * charge date passed while it was paused billed it within two minutes — on whatever food
     * it held at that moment. A customer who resumed, meaning to change the food next, was
     * charged for the old food before they could (2026-12-01): ₪347.40 instead of ₪316.80,
     * and the order itself then failed on stock.
     *
     * Hooked on the model, not on each button, so the personal area, the admin's resume
     * action and the edit form all get it. The date moves to tomorrow (billing.resume_grace_days),
     * leaving the rest of the day to edit the order; "charge now" is still there for an admin
     * who means it.
     */
    public function updating(Subscription $subscription): void
    {
        if (! $subscription->isDirty('status') || $subscription->next_charge_at === null) {
            return;
        }

        $to = self::value($subscription->status);
        $from = self::value($subscription->getRawOriginal('status'));

        // Only a subscription somebody switched OFF. past_due → active is debt collection
        // (a new card, a manual retry) and keeps its own clock.
        $switchedOff = [SubscriptionStatus::PENDING->value, SubscriptionStatus::PAUSED->value, SubscriptionStatus::CANCELLED->value];

        if ($to !== SubscriptionStatus::ACTIVE->value || ! in_array($from, $switchedOff, true)) {
            return;
        }

        $graceDays = max(1, (int) config('billing.resume_grace_days', 1));
        $earliest = now()->startOfDay()->addDays($graceDays);

        if ($subscription->next_charge_at->greaterThanOrEqualTo($earliest)) {
            return;
        }

        $before = $subscription->next_charge_at->toDateString();
        $subscription->next_charge_at = $earliest;
        // A retry clock from before the pause belongs to a cycle that is no longer being billed.
        $subscription->attempt_count = 0;
        $subscription->next_retry_at = null;

        Timeline::record(Timeline::KIND_PLAN_UPDATED, [
            'charge_date_from' => $before,
            'charge_date_to' => $earliest->toDateString(),
            'reason' => __('subscriptions.resume_moved_charge_reason'),
        ], $subscription->id, $subscription->customer_id, Timeline::ACTOR_SYSTEM);

        SystemLog::info('billing', 'charge date moved forward on resume — no charge on the spot', [
            'from' => $before,
            'to' => $earliest->toDateString(),
            'status_from' => $from,
        ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
    }

    public function updated(Subscription $subscription): void
    {
        // The upcoming draft carries the standing note, so a changed note rebuilds it —
        // whoever changed it (the customer, an admin). Never blocks the save.
        if ($subscription->wasChanged('order_note') && ! empty($subscription->draft_order_id)) {
            try {
                app(DraftOrderService::class)->refresh($subscription->fresh());
            } catch (Throwable $e) {
                SystemLog::warning('shopify', 'could not put the changed note on the upcoming order', [
                    'message' => $e->getMessage(),
                ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
            }
        }

        if (! $subscription->wasChanged('payment_state')) {
            return;
        }

        $from = self::value($subscription->getRawOriginal('payment_state'));
        $to = self::value($subscription->payment_state);

        if ($from === $to) {
            return;
        }

        // A signed-in admin is a person with a name; anything else (a queue job, the
        // storefront, a webhook) is the system acting, and the neighbouring event says why.
        $actor = auth()->check() ? 'admin:'.auth()->id() : Timeline::ACTOR_SYSTEM;

        Timeline::record(
            Timeline::KIND_PAYMENT_STATE_CHANGED,
            ['from' => $from, 'to' => $to],
            $subscription->id,
            $subscription->customer_id,
            $actor,
        );
    }

    private static function value(mixed $state): ?string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return $state === null ? null : (string) $state;
    }
}
