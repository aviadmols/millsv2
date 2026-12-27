<?php

namespace App\Modules\MillsSubscriptions\Support;

use App\Domain\Billing\IdempotencyKey;
use App\Models\ActivityEvent;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Models\User;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Next-charge dates saved more than two months after the last charge.
 *
 * Several dates were saved a whole year off (December 2027 for December 2026). Nothing
 * failed and nothing was logged: the customer simply stopped being charged and stopped
 * getting orders (found 2026-12-27). An admin now approves such a date or changes it.
 *
 * Read from the data rather than raised by each writer, so a date saved from any screen,
 * the personal area or an import is caught — including the ones saved before this existed.
 */
final class FarChargeDates
{
    // === CONSTANTS ===
    public const MAX_MONTHS = 2;

    private const TIMEZONE = 'Asia/Jerusalem';

    /** @return Collection<int, Subscription> furthest date first */
    public static function pending(): Collection
    {
        return self::candidates()
            ->with('customer')
            ->orderByDesc('next_charge_at')
            ->get()
            ->filter(fn (Subscription $s) => self::needsReview($s))
            ->values();
    }

    /** The subscription, if its date is waiting for an admin right now. */
    public static function find(int $subscriptionId): ?Subscription
    {
        $subscription = self::candidates()->whereKey($subscriptionId)->first();

        return $subscription !== null && self::needsReview($subscription) ? $subscription : null;
    }

    /**
     * Approve exactly the date the admin was looking at. False when it has moved since the
     * page was drawn — approving a date nobody saw is the mistake this exists to stop.
     */
    public static function approve(int $subscriptionId, string $date, int $adminId): bool
    {
        $subscription = self::find($subscriptionId);

        if ($subscription === null || $subscription->next_charge_at->toDateString() !== $date) {
            return false;
        }

        $subscription->forceFill([
            'far_charge_approved_date' => $date,
            'far_charge_approved_by' => $adminId,
            'far_charge_approved_at' => now(),
        ])->save();

        Timeline::record(Timeline::KIND_NOTE, [
            'action' => 'far_charge_date_approved',
            'date' => $date,
        ], $subscription->id, $subscription->customer_id, Timeline::admin($adminId));

        SystemLog::info('admin', 'far next charge date approved', [
            'admin_id' => $adminId,
            'date' => $date,
        ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

        return true;
    }

    public static function lastChargeAt(Subscription $subscription): ?CarbonInterface
    {
        $last = $subscription->getAttribute('last_charge_at');

        return $last === null ? null : Carbon::parse($last)->timezone(self::TIMEZONE);
    }

    /** Who saved the current date, or null when no record of that change exists. */
    public static function savedBy(Subscription $subscription): ?string
    {
        $date = $subscription->next_charge_at?->toDateString();

        $event = ActivityEvent::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('kind', [Timeline::KIND_NOTE, Timeline::KIND_PLAN_UPDATED])
            ->latest('id')
            ->get()
            ->first(fn (ActivityEvent $e) => $date !== null
                && ($e->details['charge_date_to'] ?? $e->details['to'] ?? null) === $date);

        if ($event === null) {
            return null;
        }

        if (str_starts_with((string) $event->actor, 'admin:')) {
            return User::query()->find((int) substr($event->actor, 6))?->name ?? $event->actor;
        }

        return $event->actor === Timeline::ACTOR_CUSTOMER
            ? __('dashboard.far_dates_by_customer')
            : __('dashboard.far_dates_by_system');
    }

    /**
     * Only subscriptions that would really be charged on that date. A paused one, or one
     * still waiting for a card, enters the list when it goes live.
     *
     * @return Builder<Subscription>
     */
    private static function candidates(): Builder
    {
        return Subscription::query()
            ->where('status', SubscriptionStatus::ACTIVE->value)
            ->where('payment_state', PaymentState::PAYME->value)
            ->where('next_charge_at', '>', now())
            // The card-verification charge (₪0.10) is not a charge for an order.
            ->withMax(['ledgerEntries as last_charge_at' => fn (Builder $q) => $q
                ->where('status', LedgerStatus::SUCCEEDED->value)
                ->whereIn('context', IdempotencyKey::billingContexts())], 'executed_at');
    }

    /** Never charged here yet → measured from today, the only other date there is. */
    private static function needsReview(Subscription $subscription): bool
    {
        $date = $subscription->next_charge_at->toDateString();

        if ($subscription->far_charge_approved_date?->toDateString() === $date) {
            return false;
        }

        $from = self::lastChargeAt($subscription) ?? now(self::TIMEZONE);

        return $date > $from->copy()->addMonthsNoOverflow(self::MAX_MONTHS)->toDateString();
    }
}
