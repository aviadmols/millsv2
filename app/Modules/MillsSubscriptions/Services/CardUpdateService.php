<?php

namespace App\Modules\MillsSubscriptions\Services;

use App\Domain\Billing\IdempotencyKey;
use App\Domain\Billing\Ledger;
use App\Models\Customer;
use App\Models\PaymentLedger;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Services\PayMe\PaymeClient;
use App\Modules\MillsSubscriptions\Support\Timeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The card-update flow (SYSTEM-MAP §3.4).
 *
 * 1. createSession() opens a PayMe hosted sale that captures a buyer_key and stashes a
 *    single-use session (UUID, 15-minute TTL) in the cache.
 * 2. consume() exchanges the PayMe sale for the buyer_key, stores it as the customer's
 *    active PaymentMethod, and lifts the card-update wall.
 *
 * Frozen v1 behaviour preserved: the wall is lifted for the whole customer — the target
 * subscription AND every sibling still marked needs_card_update — because one card backs all
 * of them (the 2026-06 fix).
 *
 * TWO THINGS THE CACHE ALONE CANNOT DO, which is why every session also opens a ledger row:
 *
 *  - The verification sale is REAL MONEY on a real card (PayMe will not tokenise for free).
 *    Money that moves without a ledger row is money the system cannot account for.
 *  - The buyer_key is only fetched when the customer's BROWSER comes back. Close the tab and
 *    PayMe has taken the money and captured the card while we hold nothing — the customer
 *    stays blocked from being charged and no one ever finds out. The pending ledger row
 *    outlives the cache and is what `mills:reconcile-card-updates` sweeps to recover it.
 */
class CardUpdateService
{
    private const SESSION_TTL_SECONDS = 900;   // 15 minutes, single use

    public function __construct(private readonly PaymeClient $payme) {}

    /**
     * @param  string  $actor  who is doing this — Timeline::ACTOR_CUSTOMER, or
     *                         Timeline::admin($id) when staff act on the customer's behalf.
     * @return array<string, mixed> the frozen session envelope the theme expects
     */
    public function createSession(
        Customer $customer,
        ?Subscription $subscription = null,
        string $actor = Timeline::ACTOR_CUSTOMER,
    ): array {
        $subscription ??= $this->pickSubscription($customer);

        if ($subscription === null) {
            throw new RuntimeException('no_subscription_found');
        }

        // Hosted Fields is the v1 flow the store actually ran on: OUR page, OUR fields,
        // tokenised in the browser, no verification sale and no ₪1. The hosted-page flow
        // below needs get-buyer-key — which this PayMe account refuses ("Merchant not
        // allowed to use this buyer", 21+26 Aug) — so when the Hosted Fields key is
        // configured it always wins.
        if ($this->hostedFieldsConfigured()) {
            return $this->createHostedFieldsSession($customer, $subscription, $actor);
        }

        // Fail before the ledger row, not after: a misconfigured environment must not leave
        // dangling `pending` rows for the reconciler to chew on forever.
        if (! $this->payme->isConfigured()) {
            throw new RuntimeException('payme_not_configured');
        }

        $sessionId = (string) Str::uuid();
        $callbackUrl = route('storefront.payment-method.payme-callback', ['session_id' => $sessionId]);
        $agorot = $this->verificationAgorot();

        $ledger = $this->openLedger($sessionId, $customer, $subscription, $agorot, $actor);

        try {
            $sale = $this->payme->createBuyerCaptureSale([
                'price' => $agorot,
                'productName' => 'בדיקת כרטיס',
                'callbackUrl' => $callbackUrl,
                'transactionId' => $sessionId,
            ]);
        } catch (Throwable $e) {
            $this->closeLedger($ledger, LedgerStatus::FAILED, ['failure_message' => $e->getMessage()]);

            throw new RuntimeException('payme_session_failed');
        }

        $saleId = (string) ($sale['payme_sale_id'] ?? $sale['sale_id'] ?? '');
        $hostedUrl = (string) ($sale['sale_url'] ?? $sale['payme_sale_url'] ?? '');

        if ($saleId === '' || $hostedUrl === '') {
            SystemLog::error('billing', 'PayMe did not return a hosted sale for the card update', [
                'response_keys' => array_keys($sale),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $customer->id]);

            $this->closeLedger($ledger, LedgerStatus::FAILED, ['failure_code' => 'no_hosted_sale']);

            throw new RuntimeException('payme_session_failed');
        }

        // The durable trace. Without the sale id on the row, a card captured at PayMe but
        // never returned to us could never be found again.
        $ledger?->forceFill(['payme_transaction_id' => $saleId])->save();

        Cache::put($this->cacheKey($sessionId), [
            'customer_id' => $customer->id,
            'subscription_id' => $subscription->id,
            'payme_sale_id' => $saleId,
            'actor' => $actor,
        ], self::SESSION_TTL_SECONDS);

        SystemLog::info('billing', 'card-update session opened', [
            'session_id' => $sessionId,
            'verification_agorot' => $agorot,
            'actor' => $actor,
        ], ['subscription_id' => $subscription->id, 'customer_id' => $customer->id]);

        // The envelope is frozen — the live theme reads these exact keys.
        return [
            'session_id' => $sessionId,
            'mode' => 'legacy_hosted_page',
            'hosted_url' => $hostedUrl,
            'return_url' => $callbackUrl,
            'subscription_id' => $subscription->id,
            'expires_in_seconds' => self::SESSION_TTL_SECONDS,
        ];
    }

    public function hostedFieldsConfigured(): bool
    {
        return trim((string) config('payme.hosted_fields_api_key', '')) !== '';
    }

    /** @return array{api_key: string, test_mode: bool} */
    public function hostedFieldsConfig(): array
    {
        return [
            'api_key' => trim((string) config('payme.hosted_fields_api_key', '')),
            'test_mode' => (bool) config('payme.hosted_fields_test_mode', false),
        ];
    }

    /**
     * The Hosted Fields session: same envelope, but `hosted_url` is OUR form page and no
     * money moves — the browser tokenises the card with PayMe directly, so there is no
     * verification sale, no ledger row, and no get-buyer-key call to be refused.
     *
     * @return array<string, mixed>
     */
    private function createHostedFieldsSession(Customer $customer, Subscription $subscription, string $actor): array
    {
        $sessionId = (string) Str::uuid();

        Cache::put($this->cacheKey($sessionId), [
            'mode' => 'hosted_fields',
            'customer_id' => $customer->id,
            'subscription_id' => $subscription->id,
            'actor' => $actor,
        ], self::SESSION_TTL_SECONDS);

        SystemLog::info('billing', 'card-update session opened (hosted fields)', [
            'session_id' => $sessionId,
            'actor' => $actor,
        ], ['subscription_id' => $subscription->id, 'customer_id' => $customer->id]);

        return [
            'session_id' => $sessionId,
            'mode' => 'hosted_fields',
            'hosted_url' => route('storefront.payment-method.payme-form', ['session_id' => $sessionId]),
            'return_url' => route('storefront.payment-method.payme-callback', ['session_id' => $sessionId]),
            'subscription_id' => $subscription->id,
            'expires_in_seconds' => self::SESSION_TTL_SECONDS,
        ];
    }

    /**
     * Peek at a session WITHOUT consuming it — the form page renders against this on GET,
     * and only the token POST burns it. Peeking with pull() would make refreshing the page
     * eat the session before the customer ever typed a digit.
     *
     * @return array<string, mixed>|null
     */
    public function sessionForForm(string $sessionId): ?array
    {
        $session = Cache::get($this->cacheKey($sessionId));

        return is_array($session) ? $session : null;
    }

    /**
     * Store the token the browser got from PayMe Hosted Fields, and lift the wall.
     *
     * Cache only, single use, on purpose: a hosted-fields session moved no money, so there
     * is no ledger row to fall back to and nothing for the reconciler to recover — the
     * token either arrives here within the TTL or the customer starts over for free.
     *
     * @return array<string, mixed>
     */
    public function completeWithToken(string $sessionId, string $token, string $maskedCard = ''): array
    {
        $token = trim($token);

        // A pasted card number must never reach the database pretending to be a token.
        if ($token === '' || preg_match('/^\d{12,19}$/', preg_replace('/[\s-]/', '', $token) ?? '') === 1) {
            throw new RuntimeException('invalid_token');
        }

        $session = Cache::pull($this->cacheKey($sessionId));

        if (! is_array($session) || ($session['mode'] ?? '') !== 'hosted_fields') {
            throw new RuntimeException('session_expired');
        }

        $customer = Customer::query()->find($session['customer_id']);
        if ($customer === null) {
            throw new RuntimeException('customer_not_found');
        }

        $this->storeBuyerKey($customer, $token, $maskedCard);
        $lifted = $this->liftCardUpdateWall($customer);

        $actor = (string) ($session['actor'] ?? Timeline::ACTOR_CUSTOMER);

        // The raw token is the charging credential — log its fingerprint, never itself.
        // Named 'credential_fingerprint': any key containing 'token' is redacted by
        // PaymentContextMasker, and a sha256 is exactly the thing that is SAFE to keep.
        SystemLog::info('billing', 'card updated (hosted fields) — wall lifted', [
            'subscriptions_unblocked' => $lifted,
            'credential_fingerprint' => hash('sha256', $token),
            'actor' => $actor,
        ], ['subscription_id' => $session['subscription_id'], 'customer_id' => $customer->id]);

        Timeline::record(
            Timeline::KIND_CARD_UPDATED,
            ['subscriptions_unblocked' => $lifted, 'mode' => 'hosted_fields'],
            $session['subscription_id'],
            $customer->id,
            $actor,
        );

        return ['ok' => true, 'subscription_id' => $session['subscription_id'], 'subscriptions_unblocked' => $lifted];
    }

    /**
     * Exchange the session for a buyer_key and lift the wall.
     *
     * @return array<string, mixed>
     */
    public function consume(string $sessionId): array
    {
        $session = $this->resolveSession($sessionId);

        if ($session === null) {
            throw new RuntimeException('session_expired');
        }

        if ($session['already_done'] ?? false) {
            return ['ok' => true, 'subscription_id' => $session['subscription_id'], 'subscriptions_unblocked' => 0];
        }

        $customer = Customer::query()->find($session['customer_id']);
        if ($customer === null) {
            throw new RuntimeException('customer_not_found');
        }

        try {
            $result = $this->payme->getBuyerKey((string) $session['payme_sale_id']);
        } catch (Throwable $e) {
            /*
             * PayMe refused to hand over the key ("Merchant not allowed to use this buyer",
             * a 5xx, an outage). This throw used to escape as-is: RequestException is not a
             * RuntimeException, so the callback's catch missed it and a customer who had
             * just entered a real card got Laravel's raw 500 page (21 Aug).
             *
             * The ledger row deliberately stays PENDING — the card may well be captured at
             * PayMe, and the reconciler (mills:reconcile-card-updates) or the admin retry
             * can still recover it without asking the customer to type the card again.
             */
            SystemLog::error('billing', 'card update failed — PayMe refused get-buyer-key', array_merge(
                ['session_id' => $sessionId],
                $this->payme->getLastErrorContext(),
            ), ['subscription_id' => $session['subscription_id'] ?? null, 'customer_id' => $customer->id]);

            throw new RuntimeException('payme_rejected', 0, $e);
        }

        $buyerKey = (string) ($result['buyer_key'] ?? '');

        if ($buyerKey === '') {
            SystemLog::error('billing', 'card update failed — PayMe returned no buyer_key', [
                'session_id' => $sessionId,
            ], ['customer_id' => $customer->id]);

            throw new RuntimeException('buyer_key_missing');
        }

        $this->storeBuyerKey($customer, $buyerKey, (string) ($result['masked_card'] ?? $result['card_mask'] ?? ''));
        $lifted = $this->liftCardUpdateWall($customer);

        $this->settleLedger($sessionId);

        $actor = (string) ($session['actor'] ?? Timeline::ACTOR_CUSTOMER);

        SystemLog::info('billing', 'card updated — wall lifted', [
            'subscriptions_unblocked' => $lifted,
            'actor' => $actor,
        ], ['subscription_id' => $session['subscription_id'], 'customer_id' => $customer->id]);

        Timeline::record(
            Timeline::KIND_CARD_UPDATED,
            ['subscriptions_unblocked' => $lifted],
            $session['subscription_id'],
            $customer->id,
            // NOT hardcoded to the customer any more. An admin who updates a card on the
            // phone must not appear in the audit trail as the customer doing it themselves.
            $actor,
        );

        return ['ok' => true, 'subscription_id' => $session['subscription_id'], 'subscriptions_unblocked' => $lifted];
    }

    /**
     * The session, from the cache if it is still there and from the LEDGER if it is not.
     *
     * The cache lives 15 minutes. A card-update link sent to a customer by SMS may be opened
     * an hour later — and without this fallback that customer would enter their card, be
     * charged, and be told the link had expired while we threw the token away.
     *
     * @return array<string, mixed>|null
     */
    private function resolveSession(string $sessionId): ?array
    {
        $cached = Cache::pull($this->cacheKey($sessionId));   // single use

        if (is_array($cached)) {
            return $cached;
        }

        $ledger = Ledger::find(IdempotencyKey::cardUpdate($sessionId));

        if ($ledger === null) {
            return null;
        }

        // Already settled — a double-submit, not an error. Say so rather than re-charging
        // the flow or shouting at a customer who did nothing wrong.
        if ($ledger->status === LedgerStatus::SUCCEEDED) {
            return [
                'already_done' => true,
                'subscription_id' => $ledger->subscription_id,
                'customer_id' => $ledger->customer_id,
            ];
        }

        if ($ledger->status !== LedgerStatus::PENDING) {
            return null;
        }

        return [
            'customer_id' => $ledger->customer_id,
            'subscription_id' => $ledger->subscription_id,
            'payme_sale_id' => (string) $ledger->payme_transaction_id,
            'actor' => (string) ($ledger->meta['initiated_by'] ?? Timeline::ACTOR_CUSTOMER),
        ];
    }

    /** The verification charge, in agorot. 0 ⇒ no charge, and therefore no ledger row. */
    private function verificationAgorot(): int
    {
        return max(0, (int) config('payme.card_update_verification_agorot', 10));
    }

    private function openLedger(
        string $sessionId,
        Customer $customer,
        Subscription $subscription,
        int $agorot,
        string $actor,
    ): ?PaymentLedger {
        if ($agorot === 0) {
            return null;   // nothing was charged, so there is no money to account for
        }

        return Ledger::open(
            IdempotencyKey::CONTEXT_CARD_UPDATE,
            IdempotencyKey::cardUpdate($sessionId),
            $agorot / 100,
            'ILS',
            [
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'meta' => ['initiated_by' => $actor, 'session_id' => $sessionId],
            ],
        );
    }

    /** @param  array<string, mixed>  $patch */
    private function closeLedger(?PaymentLedger $ledger, LedgerStatus $to, array $patch = []): void
    {
        if ($ledger === null) {
            return;
        }

        Ledger::transition($ledger, $to, $patch);
    }

    /** The card is ours; the ₪0.10 was really taken. Both facts belong on the same row. */
    private function settleLedger(string $sessionId): void
    {
        $ledger = Ledger::find(IdempotencyKey::cardUpdate($sessionId));

        if ($ledger === null || $ledger->status !== LedgerStatus::PENDING) {
            return;
        }

        Ledger::transition($ledger, LedgerStatus::SUCCEEDED, ['executed_at' => now()]);
    }

    /**
     * @param  string  $source  where the card came from — 'card_update' (the customer or an
     *                          admin ran the update flow) or 'checkout' (captured from the
     *                          order's own payment). The Cardcom hand-off queue reads this:
     *                          a checkout-born customer was never billed by Cardcom.
     */
    public function storeBuyerKey(Customer $customer, string $buyerKey, string $maskedCard, string $source = 'card_update'): void
    {
        // One active card per customer — retire the previous one.
        $customer->paymentMethods()->where('is_active', true)->update(['is_active' => false]);

        PaymentMethod::query()->create([
            'customer_id' => $customer->id,
            'gateway' => 'payme',
            'buyer_key' => $buyerKey,
            'masked_card' => $maskedCard !== '' ? $maskedCard : null,
            'is_active' => true,
            'source' => $source,
            'captured_at' => now(),
        ]);
    }

    /**
     * Lift the wall on EVERY subscription of this customer that still needs a card
     * — one card backs them all.
     */
    public function liftCardUpdateWall(Customer $customer): int
    {
        $blocked = $customer->subscriptions()
            ->where('payment_state', PaymentState::NEEDS_CARD_UPDATE->value)
            ->get();

        foreach ($blocked as $subscription) {
            $moved = self::alignToNextCycle($subscription);

            $subscription->forceFill(['payment_state' => PaymentState::PAYME->value])->save();

            if ($moved === null) {
                continue;
            }

            SystemLog::info('billing', $moved['rescheduled']
                ? 'missed charge rescheduled for tomorrow after a card update'
                : 'missed cycles skipped after a card update', [
                'from' => $moved['charge_date_from'],
                'to' => $moved['charge_date_to'],
            ],['subscription_id' => $subscription->id, 'customer_id' => $customer->id]);

            $reason = $moved['rescheduled']
                ? __('activity.reason_missed_charge_rescheduled')
                : __('activity.reason_missed_cycles_skipped');
            unset($moved['rescheduled']);

            Timeline::record(
                Timeline::KIND_PLAN_UPDATED,
                $moved + ['reason' => $reason],
                $subscription->id,
                $customer->id,
            );
        }

        return $blocked->count();
    }

    /**
     * Point the subscription at the customer's NEXT order in their own sequence.
     *
     * This does not move anyone's billing cycle. The cadence and the billing day belong to
     * the customer — due on the 5th, still the 5th; a two-month plan still steps two months
     * — and all this does is stop pointing at a date that has already gone by.
     *
     * It exists because lifting the wall left the old due date sitting in the past, so the
     * first thing that happened after a customer helpfully entered a new card was a charge
     * for a box they never received. For the imported iCount book, whose dates are months
     * stale by definition, that would have been every single one of them.
     *
     * A date landing TODAY stays today and is charged — that is a live cycle, not a missed
     * one — UNLESS an order has already been paid for today, in which case charging again
     * would bill the same day twice.
     *
     * A date missed by LESS than one whole cycle is different: that order is still owed, and
     * stepping a full cycle quietly deleted it. A customer whose charge failed on the 28th and
     * who fixed the card on the 1st had their order jump to the 28th of next month, and called
     * support asking where it was (2026-12-01). Those move to tomorrow instead — the same
     * grace a resumed subscription gets (billing.resume_grace_days), so the rest of today is
     * left to edit the order before it is charged. Aviad's decision (2026-12-02): legacy
     * Cardcom customers included.
     *
     * @return array{charge_date_from: string, charge_date_to: string, rescheduled: bool}|null null when nothing moved
     */
    private static function alignToNextCycle(Subscription $subscription): ?array
    {
        $due = $subscription->next_charge_at;

        if ($due === null) {
            return null;
        }

        $months = max(1, (int) $subscription->frequency_months);
        $today = now()->startOfDay();

        $missedRecently = $due->copy()->startOfDay()->lt($today)
            && $due->copy()->startOfDay()->addMonthsNoOverflow($months)->gt($today);

        if ($missedRecently && ! self::alreadyPaidToday($subscription)) {
            $tomorrow = $today->copy()->addDays(max(1, (int) config('billing.resume_grace_days', 1)));

            $subscription->next_charge_at = $tomorrow;
            // The retry clock of the failed attempt belongs to the old card.
            $subscription->attempt_count = 0;
            $subscription->next_retry_at = null;

            return [
                'charge_date_from' => $due->toDateString(),
                'charge_date_to' => $tomorrow->toDateString(),
                'rescheduled' => true,
            ];
        }

        $next = $due->copy();

        // Bounded: a date corrupted to the distant past must not spin here forever.
        for ($i = 0; $i < 600 && $next->copy()->startOfDay()->lt(now()->startOfDay()); $i++) {
            $next->addMonthsNoOverflow($months);
        }

        if ($next->isSameDay(now()) && self::alreadyPaidToday($subscription)) {
            $next->addMonthsNoOverflow($months);
        }

        if ($next->toDateString() === $due->toDateString()) {
            return null;
        }

        $subscription->next_charge_at = $next;

        return [
            'charge_date_from' => $due->toDateString(),
            'charge_date_to' => $next->toDateString(),
            'rescheduled' => false,
        ];
    }

    /**
     * Has this subscription already been paid for today?
     *
     * Two ways it can have been, and both must count. A charge WE took leaves a settled
     * ledger row. A checkout the customer paid at the till leaves none — the ingestor writes
     * no ledger row — so the subscription born from that order is the only trace, and
     * without it someone who signed up this morning and fixed their card this afternoon
     * would be charged a second time on their first day.
     */
    private static function alreadyPaidToday(Subscription $subscription): bool
    {
        $charged = PaymentLedger::query()
            ->where('subscription_id', $subscription->id)
            ->where('status', LedgerStatus::SUCCEEDED->value)
            ->whereDate('executed_at', now()->toDateString())
            ->exists();

        if ($charged) {
            return true;
        }

        return $subscription->original_order_id !== null
            && $subscription->created_at?->isToday() === true;
    }

    private function pickSubscription(Customer $customer): ?Subscription
    {
        return $customer->subscriptions()
            ->orderByRaw('CASE WHEN payment_state = ? THEN 0 ELSE 1 END', [PaymentState::NEEDS_CARD_UPDATE->value])
            ->orderByDesc('id')
            ->first();
    }

    private function cacheKey(string $sessionId): string
    {
        return 'card_update_session:'.$sessionId;
    }
}
