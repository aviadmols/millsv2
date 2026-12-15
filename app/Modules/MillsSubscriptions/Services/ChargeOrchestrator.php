<?php

namespace App\Modules\MillsSubscriptions\Services;

use App\Domain\Billing\Contracts\PaymentGateway;
use App\Domain\Billing\IdempotencyKey;
use App\Domain\Billing\Ledger;
use App\Models\PaymentLedger;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\Shopify\DraftOrderService;
use App\Modules\MillsSubscriptions\Services\Shopify\OrderCreationService;
use App\Modules\MillsSubscriptions\Support\ChargePreview;
use App\Modules\MillsSubscriptions\Support\SubscriptionPricing;
use App\Modules\MillsSubscriptions\Support\Timeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The charge pipeline (CLAUDE.md laws #2/#4/#5, ARCHITECTURE.md §5). Money truth
 * first, side effects after: lock → succeeded-precheck → payment-method precheck
 * (fail closed) → open pending ledger → PayMe charge → transition → advance the
 * cycle + Timeline, then the compensating Shopify order (channel-attributed).
 * Failures schedule the [4,24,72]h backoff; exhausted → past_due.
 */
class ChargeOrchestrator
{
    /** Shekels the stored amount may differ from the live order total before a charge stops. */
    private const AMOUNT_TOLERANCE = 1.00;

    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * `$extraCharge` lets an ADMIN's manual charge through the same-day wall — and only that
     * wall. Every other check below still applies, and the key still dedupes repeats.
     *
     * @return array{success: bool, status: string, ledger_id?: int, error?: string}
     */
    public function charge(
        Subscription $subscription,
        string $context = IdempotencyKey::CONTEXT_RECURRING,
        ?string $idempotencyKey = null,
        bool $extraCharge = false,
    ): array {
        $extraCharge = $extraCharge && $context === IdempotencyKey::CONTEXT_MANUAL;

        if (config('billing.kill_switch')) {
            Log::warning('billing.kill_switch_active', ['subscription_id' => $subscription->id]);

            return ['success' => false, 'status' => 'kill_switch'];
        }

        // A stored amount that no longer matches the products is rebuilt BEFORE the lock —
        // the rebuild talks to Shopify and must not hold the row while it does.
        $this->rebuildIfStale($subscription);

        // Lock + preconditions + open the pending ledger row in one transaction.
        [$ledger, $preflight] = DB::transaction(function () use ($subscription, $context, &$idempotencyKey, $extraCharge) {
            /** @var Subscription $locked */
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($locked->currentStatus() !== SubscriptionStatus::ACTIVE) {
                return [null, ['success' => false, 'status' => 'not_active']];
            }

            // Asked before the generic refusal: "the payment method needs updating" is the
            // wrong thing to tell an admin about a subscription that was never meant to be
            // charged, and the wrong thing to act on.
            if ($locked->payment_state === PaymentState::NO_CHARGE) {
                return [null, ['success' => false, 'status' => 'no_charge']];
            }

            if ($locked->payment_state !== PaymentState::PAYME) {
                return [null, ['success' => false, 'status' => 'needs_card_update']];
            }

            /*
             * A subscription more than one whole cycle behind never charges automatically.
             *
             * The dispatcher already refuses to queue these, but this is the wall that
             * actually holds: a job queued before the subscription fell behind, a retry, an
             * admin re-dispatch — any of them would otherwise walk straight into billing a
             * customer for months of boxes that were never shipped, one cycle every five
             * minutes. A human decides what happens to these.
             *
             * `charge now` from the admin is deliberately NOT exempt: if support wants to bill
             * a lapsed customer, they should move the date forward first and see what they are
             * doing.
             */
            if ($locked->isTooFarBehindToCharge()) {
                return [null, ['success' => false, 'status' => 'too_far_behind']];
            }

            $method = $locked->customer?->activePaymentMethod();
            if ($method === null) {
                // Fail closed: no saved card → require a card update, don't charge.
                $locked->forceFill(['payment_state' => PaymentState::NEEDS_CARD_UPDATE->value])->save();
                Timeline::record(Timeline::KIND_STATUS_CHANGED, ['payment_state' => 'needs_card_update', 'reason' => 'no_payment_method'], $locked->id, $locked->customer_id);

                return [null, ['success' => false, 'status' => 'needs_card_update']];
            }

            $amount = $this->resolveAmount($locked);
            if ($amount <= 0) {
                return [null, ['success' => false, 'status' => 'no_amount']];
            }

            /*
             * Never charge more than the order that will be placed.
             *
             * The amount is a STORED number; the order is built at charge time from the
             * products. When the two drift apart the order used to go out anyway with a
             * "charge exceeds the order total" warning — written after the money had moved.
             * Subscription 921: charged ₪342 for an order of ₪200 (2026-10-02, #76177).
             *
             * The ceiling is the products at full price plus delivery, before any discount:
             * a discount can only lower the right amount, so anything above this is wrong.
             * Lines the cache cannot price make the ceiling unknowable, not zero — then this
             * wall stands aside rather than block a correct charge on a guess.
             */
            $ceiling = $this->orderCeiling($locked);
            if ($ceiling !== null && $amount > $ceiling + 0.01) {
                SystemLog::error('billing', 'charge blocked — the amount is higher than the order it pays for', [
                    'amount' => $amount,
                    'order_total' => $ceiling,
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                return [null, ['success' => false, 'status' => 'amount_exceeds_order']];
            }

            /*
             * Never charge an amount that is not the order's — in EITHER direction.
             *
             * The order is built from the products at charge time; the money is the stored
             * draft total. When a dog or a flavor changed and the draft was not rebuilt, the
             * card was charged the OLD total and the gap went onto the invoice as a "discount"
             * nobody granted: subscription 971 paid ₪534.60 for ₪1,135 of food on 2026-11-17
             * (#78786, a ₪600.40 "subscription discount"); subscription 1048 paid ₪209 for an
             * order of ₪359.10 on 2026-11-11. rebuildIfStale() above fixes the number; if it
             * could not (Shopify down, a customer record Shopify refuses), we stop here
             * rather than bill a figure we know is wrong. A shekel of tolerance: the preview
             * and Shopify round on different routes.
             */
            $expected = $this->expectedAmount($locked);
            if ($expected !== null && abs($amount - $expected) > self::AMOUNT_TOLERANCE) {
                SystemLog::error('billing', 'charge blocked — the stored amount does not match the upcoming order', [
                    'amount' => $amount,
                    'expected' => $expected,
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                return [null, ['success' => false, 'status' => 'amount_mismatch']];
            }

            $cycleDate = ($locked->next_charge_at ?? now())->toDateString();
            $idempotencyKey ??= IdempotencyKey::recurring($locked->id, $cycleDate);

            if (Ledger::hasSucceeded($idempotencyKey)) {
                return [null, ['success' => true, 'status' => 'already_charged', 'ledger_id' => Ledger::find($idempotencyKey)?->id]];
            }

            /*
             * THE SAME-DAY WALL, and it is about the SUBSCRIPTION, not the key.
             *
             * Everything above dedupes by idempotency key, which holds only while both
             * attempts agree on the key. They do not when the paths differ: "charge now"
             * from the admin writes `manual:…` and advances the cycle, while a recurring job
             * for the old cycle date carries `recurring:{id}:{date}` — a key that has no
             * ledger row, so every check above waves it through.
             *
             * That is exactly what happened to subscription 197 on 2026-09-24: charged by
             * hand at 08:54 while the queue was stopped, charged again at 09:12 by the job
             * that had been waiting in it — ₪277.20 twice, eighteen minutes apart.
             *
             * No subscription is ever legitimately charged twice within a day: the shortest
             * cycle here is a month. A second charge inside 24 hours is a duplicate whatever
             * key it arrives under.
             */
            $recent = PaymentLedger::chargedWithinDay($locked->id);

            /*
             * …unless a person says otherwise. An admin may need a second box the same day
             * (subscription 136, 2026-12-14: charged ₪316.80 at 12:20, the customer then
             * wanted different food). That is a decision, not an accident, so it is allowed
             * only from its own button, and recorded as what it is.
             */
            if ($recent !== null && $extraCharge) {
                SystemLog::warning('billing', 'an admin overrode the same-day wall — charging again within 24 hours', [
                    'key' => $idempotencyKey,
                    'previous_key' => $recent->idempotency_key,
                    'previous_at' => $recent->executed_at?->toIso8601String(),
                    'previous_amount' => $recent->amount,
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);
            }

            if ($recent !== null && ! $extraCharge) {
                SystemLog::warning('billing', 'duplicate charge blocked — this subscription was already charged in the last 24 hours', [
                    'blocked_key' => $idempotencyKey,
                    'blocked_context' => $context,
                    'charged_by' => $recent->idempotency_key,
                    'charged_at' => $recent->executed_at?->toIso8601String(),
                    'amount' => $recent->amount,
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                return [null, ['success' => true, 'status' => 'already_charged', 'ledger_id' => $recent->id]];
            }

            /*
             * THE DAILY WALL: one automatic attempt a day.
             *
             * After a decline the next automatic try is a day away, whatever queued this job —
             * the retry schedule, a customer reactivating from the personal area, a dispatch
             * that found next_retry_at empty. Subscription 766 was tried every five minutes on
             * 2026-11-09 because nothing here asked when the card was last tried.
             *
             * `charge now` from the admin is exempt: a person chose to try again, now.
             */
            if ($context !== IdempotencyKey::CONTEXT_MANUAL) {
                $lastDecline = PaymentLedger::query()
                    ->where('subscription_id', $locked->id)
                    ->whereIn('context', [IdempotencyKey::CONTEXT_RECURRING, IdempotencyKey::CONTEXT_RETRY])
                    ->whereIn('status', [LedgerStatus::FAILED->value, LedgerStatus::RETRY_SCHEDULED->value])
                    ->where('executed_at', '>=', now()->subHours((int) config('billing.min_hours_between_attempts', 20)))
                    ->latest('executed_at')
                    ->first();

                if ($lastDecline !== null) {
                    $notBefore = $lastDecline->executed_at->copy()->addDay();

                    // Tell the dispatcher too, so it stops queuing this subscription until then.
                    if ($locked->next_retry_at === null || $locked->next_retry_at->lt($notBefore)) {
                        $locked->forceFill(['next_retry_at' => $notBefore])->save();
                    }

                    SystemLog::info('billing', 'charge deferred — the card was declined less than a day ago', [
                        'ledger_id' => $lastDecline->id,
                        'declined_at' => $lastDecline->executed_at->toIso8601String(),
                        'next_attempt_at' => $notBefore->toIso8601String(),
                    ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                    return [null, ['success' => false, 'status' => 'retry_not_due']];
                }
            }

            /*
             * THE LEASE.
             *
             * A `pending` row means a charge for this key is either still in flight or
             * died without an answer — so we DO NOT KNOW whether the card was debited.
             * Charging again on top of that is exactly how a customer is billed twice.
             *
             * The unique index on idempotency_key only ever prevented a duplicate ROW; it
             * prevented nothing about the money. This does. A pending row blocks every
             * further attempt until mills:reconcile-payments has asked PayMe what really
             * happened and resolved it to succeeded or failed.
             *
             * A `failed` / `retry_scheduled` row is different: PayMe told us no, so the
             * money definitely did not move and a retry is safe.
             */
            $existing = Ledger::find($idempotencyKey);

            if ($existing !== null && $existing->status === LedgerStatus::PENDING) {
                SystemLog::error('billing', 'charge blocked — a previous attempt has no known outcome', [
                    'ledger_id' => $existing->id,
                    'idempotency_key' => $idempotencyKey,
                    'opened_at' => $existing->created_at?->toIso8601String(),
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                return [null, ['success' => false, 'status' => 'reconciliation_required']];
            }

            $row = Ledger::open($context, $idempotencyKey, $amount, config('billing.currency', 'ILS'), [
                'subscription_id' => $locked->id,
                'customer_id' => $locked->customer_id,
                'payment_method_id' => $method->id,
            ]);

            /*
             * A retry of a definite decline reopens the SAME row — put it back into
             * `pending` so it leases the charge exactly like a first attempt would.
             *
             * That includes a row left `failed` after the retries ran out. It used to be
             * charged while still `failed`: PayMe took the money, `failed → succeeded` is not
             * a legal move, the job died before recording anything, and the next dispatch
             * five minutes later charged again. Subscription 766 on 2026-11-09, after the
             * customer reactivated it from the personal area: ₪442.10 fourteen times in 65
             * minutes, none of them in this ledger.
             */
            if ($row->status === LedgerStatus::FAILED) {
                Ledger::transition($row, LedgerStatus::RETRY_SCHEDULED);
            }

            if ($row->status === LedgerStatus::RETRY_SCHEDULED) {
                Ledger::transition($row, LedgerStatus::PENDING);
            }

            /*
             * THE INVARIANT: PayMe is called only on a row that is `pending` — a lease this
             * attempt holds, which a crash leaves behind to block the next one. Anything else
             * (a refunded row for this key, a state nobody planned for) is refused BEFORE any
             * money moves, never discovered after.
             */
            if ($row->status !== LedgerStatus::PENDING) {
                SystemLog::error('billing', 'charge blocked — the ledger row for this key cannot hold a new charge', [
                    'ledger_id' => $row->id,
                    'idempotency_key' => $idempotencyKey,
                    'ledger_status' => $row->status instanceof LedgerStatus ? $row->status->value : (string) $row->status,
                ], ['subscription_id' => $locked->id, 'customer_id' => $locked->customer_id]);

                return [null, ['success' => false, 'status' => 'ledger_blocked']];
            }

            return [$row, ['amount' => $amount, 'method_id' => $method->id]];
        });

        if ($ledger === null) {
            return $preflight + ['success' => $preflight['success'] ?? false];
        }

        // Charge OUTSIDE the transaction (no DB lock held across the HTTP call).
        $method = $subscription->customer->activePaymentMethod();
        $amountAgorot = (int) round(((float) $preflight['amount']) * 100);

        $result = $this->gateway->chargeWithReference(
            (string) $method->buyer_key,
            $amountAgorot,
            (string) $ledger->idempotency_key,
        );

        if ($result->success) {
            return $this->onSuccess($subscription, $ledger, $result->transactionId, $result->raw);
        }

        // PayMe never answered. The card MAY already be debited, so the one thing we must
        // not do is decide it failed and try again — that is the double charge.
        if ($result->ambiguous) {
            return $this->onAmbiguous($subscription, $ledger, $result->failureMessage, $result->raw);
        }

        return $this->onFailure($subscription, $ledger, $result->failureCode, $result->failureMessage, $result->raw);
    }

    /**
     * The outcome is UNKNOWN.
     *
     * The ledger row is deliberately LEFT `pending`. That is not an oversight — a pending
     * row is the lease, and it now blocks every further charge for this key until
     * mills:reconcile-payments asks PayMe what actually happened. No retry is scheduled,
     * because a retry is precisely the wrong move: if the card was debited, retrying takes
     * the money a second time, and the ledger would show only one charge.
     *
     * @param  array<string,mixed>  $raw
     * @return array{success: bool, status: string, ledger_id: int, error: string}
     */
    private function onAmbiguous(Subscription $subscription, PaymentLedger $ledger, ?string $message, array $raw): array
    {
        // Record what we know WITHOUT moving the row out of pending.
        $ledger->forceFill([
            'failure_code' => 'ambiguous',
            'failure_message' => $message,
            'raw_response_masked' => $raw,
        ])->save();

        SystemLog::error('billing', 'PayMe did not answer — the charge outcome is UNKNOWN and must be reconciled', [
            'ledger_id' => $ledger->id,
            'idempotency_key' => $ledger->idempotency_key,
            'amount' => (string) $ledger->amount,
            'message' => $message,
        ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

        Timeline::record(Timeline::KIND_NOTE, [
            'event' => 'charge_outcome_unknown',
            'ledger_id' => $ledger->id,
        ], $subscription->id, $subscription->customer_id);

        return [
            'success' => false,
            'status' => 'ambiguous',
            'ledger_id' => $ledger->id,
            'error' => (string) $message,
        ];
    }

    /**
     * @param  array<string,mixed>  $raw
     * @return array{success: bool, status: string, ledger_id: int}
     */
    private function onSuccess(Subscription $subscription, PaymentLedger $ledger, ?string $txId, array $raw): array
    {
        $patch = [
            'payme_transaction_id' => $txId,
            'raw_response_masked' => $raw,
            'executed_at' => now(),
        ];

        /*
         * The money has moved. Recording that is not optional, and a state-machine
         * objection must never be the reason it goes unrecorded — an unrecorded success is
         * a charge the next run repeats. Record it regardless, and shout.
         */
        try {
            Ledger::transition($ledger, LedgerStatus::SUCCEEDED, $patch);
        } catch (Throwable $e) {
            $ledger->forceFill(array_merge($patch, ['status' => LedgerStatus::SUCCEEDED->value]))->save();

            SystemLog::error('billing', 'charge succeeded on a ledger row in an unexpected state — recorded as succeeded anyway', [
                'ledger_id' => $ledger->id,
                'transaction_id' => $txId,
                'message' => $e->getMessage(),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
        }

        $months = max(1, (int) $subscription->frequency_months);
        $base = $subscription->next_charge_at ?? now();

        $subscription->forceFill([
            'next_charge_at' => $base->copy()->addMonthsNoOverflow($months),
            'attempt_count' => 0,
            'next_retry_at' => null,
        ])->save();

        Timeline::record(Timeline::KIND_CHARGE_SUCCEEDED, [
            'ledger_id' => $ledger->id,
            'amount' => (string) $ledger->amount,
            'transaction_id' => $txId,
        ], $subscription->id, $subscription->customer_id);

        // Compensating side effect: create the channel-attributed Shopify order.
        // Skipped (logged) until the Shopify app is connected — never unwinds money.
        $this->createShopifyOrder($subscription, $ledger);

        return ['success' => true, 'status' => 'charged', 'ledger_id' => $ledger->id];
    }

    /**
     * @param  array<string,mixed>  $raw
     * @return array{success: bool, status: string, ledger_id: int, error: string}
     */
    private function onFailure(Subscription $subscription, PaymentLedger $ledger, ?string $code, ?string $message, array $raw): array
    {
        Ledger::transition($ledger, LedgerStatus::FAILED, [
            'failure_code' => $code,
            'failure_message' => $message,
            'raw_response_masked' => $raw,
            'executed_at' => now(),
        ]);

        $backoff = (array) config('billing.retry_backoff_hours', [24, 24, 24, 24]);
        $attempt = ((int) $subscription->attempt_count) + 1;

        if ($attempt <= count($backoff)) {
            $subscription->forceFill([
                'attempt_count' => $attempt,
                'next_retry_at' => now()->addHours((int) $backoff[$attempt - 1]),
            ])->save();
            Ledger::transition($ledger, LedgerStatus::RETRY_SCHEDULED);
        } else {
            $subscription->transitionTo(SubscriptionStatus::PAST_DUE, ['reason' => 'retries_exhausted']);
        }

        Timeline::record(Timeline::KIND_CHARGE_FAILED, [
            'ledger_id' => $ledger->id,
            'attempt' => $attempt,
            'code' => $code,
            'message' => $message,
        ], $subscription->id, $subscription->customer_id);

        return ['success' => false, 'status' => 'failed', 'ledger_id' => $ledger->id, 'error' => (string) $message];
    }

    /**
     * The recurring charge amount (ILS) — the total of the upcoming order.
     *
     * Returns 0 when the amount is genuinely unknown, which aborts the charge upstream
     * (`no_amount`). That is deliberate: a subscription whose price we cannot establish
     * must not be billed a guess. The number comes from the draft order, so what the
     * admin sees on screen and what PayMe is asked for are the same number.
     */
    private function resolveAmount(Subscription $subscription): float
    {
        return SubscriptionPricing::amount($subscription) ?? 0.0;
    }

    /**
     * The most the upcoming order can cost: its products at full price plus delivery.
     * Null when it cannot be known — no lines at all, or a line the cache cannot price.
     */
    private function orderCeiling(Subscription $subscription): ?float
    {
        $preview = ChargePreview::for($subscription);

        if ($preview['lines'] === [] || $preview['unpriced'] !== []) {
            return null;
        }

        return round($preview['subtotal'] + $preview['shipping_fee'], 2);
    }

    /**
     * What the upcoming order comes to right now — products, discount, delivery — or null
     * when it cannot be known (no lines, or a line the cache cannot price).
     */
    private function expectedAmount(Subscription $subscription): ?float
    {
        $preview = ChargePreview::for($subscription);

        if ($preview['lines'] === [] || $preview['unpriced'] !== []) {
            return null;
        }

        return round((float) $preview['total'], 2);
    }

    /**
     * Rebuild the upcoming order when its stored total has drifted from the products.
     *
     * Only for a subscription that is about to be charged at all, and never fatal: a rebuild
     * that fails leaves the stale number in place, and the wall inside the lock refuses it.
     */
    private function rebuildIfStale(Subscription $subscription): void
    {
        if ($subscription->currentStatus() !== SubscriptionStatus::ACTIVE
            || $subscription->payment_state !== PaymentState::PAYME) {
            return;
        }

        $expected = $this->expectedAmount($subscription);
        $stored = SubscriptionPricing::amount($subscription);

        if ($expected === null || ($stored !== null && abs($stored - $expected) <= 0.01)) {
            return;
        }

        try {
            app(DraftOrderService::class)->refresh($subscription);

            SystemLog::warning('billing', 'the stored amount was stale — the upcoming order was rebuilt before charging', [
                'stored' => $stored,
                'expected' => $expected,
                'rebuilt' => $subscription->fresh()?->next_charge_amount,
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
        } catch (Throwable $e) {
            SystemLog::error('billing', 'the stored amount is stale and the upcoming order could not be rebuilt', [
                'stored' => $stored,
                'expected' => $expected,
                'message' => $e->getMessage(),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
        }
    }

    /**
     * Compensating side effect: record the paid order in Shopify, then build the preview
     * draft for the NEXT cycle (which also refreshes next_charge_amount).
     *
     * Neither may unwind the charge. The money has moved; a failure here is logged loudly
     * and left for repair, because a missing order is fixable and a double charge is not.
     */
    private function createShopifyOrder(Subscription $subscription, PaymentLedger $ledger): void
    {
        // The order goes out with whatever the upcoming order actually said — including a
        // hand-edited one. This must happen BEFORE the override is cleared.
        app(OrderCreationService::class)->createPaidOrder($subscription, $ledger);

        // A hand-edited order was a one-off for the cycle just charged. The next cycle goes
        // back to the dogs' real products; a permanent change belongs on the dog.
        if (! empty($subscription->line_items_override)) {
            $subscription->forceFill([
                'line_items_override' => null,
                'line_items_overridden_at' => null,
            ])->save();
        }

        // recurring_addons are NOT cleared here: a customer's extras repeat every order, like
        // their food (Aviad, 2026-11-12).

        try {
            app(DraftOrderService::class)->refresh($subscription->fresh());
        } catch (Throwable $e) {
            SystemLog::warning('billing', 'could not build the next upcoming order', [
                'message' => $e->getMessage(),
                'ledger_id' => $ledger->id,
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
        }
    }
}
