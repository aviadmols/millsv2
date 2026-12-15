<?php

namespace Tests\Feature;

use App\Domain\Billing\Contracts\PaymentGateway;
use App\Domain\Billing\GatewayResult;
use App\Domain\Billing\IdempotencyKey;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Models\ActivityEvent;
use App\Models\Customer;
use App\Models\PaymentLedger;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\ChargeOrchestrator;
use App\Modules\MillsSubscriptions\Services\SubscriptionActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A second charge within a day: refused by default, possible on purpose.
 *
 * Subscription 136, 2026-12-14: charged ₪316.80 at 12:20 by the scheduler. Three admins
 * then pressed "charge now" four times for ₪439.20; every press was rightly refused by the
 * same-day wall, and every press was toasted "Charged, and the order was created".
 */
class ExtraChargeTest extends TestCase
{
    use RefreshDatabase;

    private object $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new class implements PaymentGateway
        {
            public int $charges = 0;

            public function chargeWithReference(string $reference, int $amountAgorot, string $idempotencyKey, array $opts = []): GatewayResult
            {
                $this->charges++;

                return GatewayResult::success('sale-'.$this->charges);
            }

            public function lookup(string $idempotencyKey): GatewayResult
            {
                return GatewayResult::success('sale-lookup');
            }
        };

        $this->app->instance(PaymentGateway::class, $this->gateway);
    }

    /** Charged ₪316.80 by the scheduler this morning, now set up to ship ₪439.20. */
    private function chargedThisMorning(): Subscription
    {
        $customer = Customer::query()->create(['email' => 'extra@example.com', 'shopify_customer_id' => '5151']);

        PaymentMethod::query()->create([
            'customer_id' => $customer->id, 'gateway' => 'payme', 'buyer_key' => 'buyer-key-abc',
            'is_active' => true, 'captured_at' => now(),
        ]);

        $subscription = new Subscription;
        $subscription->fill([
            'customer_id' => $customer->id,
            'payment_state' => PaymentState::PAYME->value,
            'frequency_months' => 1,
            'next_charge_at' => now()->startOfDay(),
            'next_charge_amount' => 316.80,
        ]);
        $subscription->forceFill(['status' => SubscriptionStatus::ACTIVE->value])->save();

        app(ChargeOrchestrator::class)->charge($subscription);

        // As on 136: the date was put back to today and the order edited to ₪439.20.
        $subscription->forceFill(['next_charge_at' => now()->startOfDay(), 'next_charge_amount' => 439.20])->save();

        return $subscription->fresh();
    }

    public function test_charge_now_inside_the_day_is_refused_and_says_so(): void
    {
        $subscription = $this->chargedThisMorning();
        $this->actingAs(User::factory()->create());

        Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
            ->callAction('chargeNow')
            ->assertNotified(__('subscriptions.charge_not_done'));

        $this->assertSame(1, $this->gateway->charges);
    }

    public function test_the_extra_charge_button_charges_again_and_moves_the_cycle(): void
    {
        $subscription = $this->chargedThisMorning();
        $this->actingAs(User::factory()->create());

        Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
            ->assertActionVisible('chargeAgain')
            ->callAction('chargeAgain')
            ->assertNotified(__('subscriptions.charged_ok'));

        $this->assertSame(2, $this->gateway->charges);
        $this->assertSame(['316.80', '439.20'], PaymentLedger::query()
            ->where('status', LedgerStatus::SUCCEEDED->value)->orderBy('id')->pluck('amount')->all());
        $this->assertTrue($subscription->fresh()->next_charge_at->isSameDay(now()->startOfDay()->addMonthNoOverflow()));
        $this->assertTrue(ActivityEvent::query()->where('details->action', 'extra_charge_within_day')->exists());
    }

    public function test_the_same_confirmation_sent_twice_moves_money_once(): void
    {
        $subscription = $this->chargedThisMorning();
        $morning = PaymentLedger::chargedWithinDay($subscription->id);
        $actions = app(SubscriptionActions::class);

        $actions->chargeAgain($subscription, 7, $morning->id);

        // The resubmit lands seconds later — after the first one's charge, which is now the
        // latest — and after the cycle was put back again.
        $this->travel(5)->seconds();
        $subscription->forceFill(['next_charge_at' => now()->startOfDay()])->save();
        $second = $actions->chargeAgain($subscription->fresh(), 7, $morning->id);

        $this->assertSame(2, $this->gateway->charges);
        $this->assertSame('already_charged', $second['status']);
    }

    public function test_a_new_confirmation_after_an_extra_charge_is_a_new_decision(): void
    {
        $subscription = $this->chargedThisMorning();
        $actions = app(SubscriptionActions::class);

        $actions->chargeAgain($subscription, 7, PaymentLedger::chargedWithinDay($subscription->id)->id);

        $this->travel(5)->seconds();
        $subscription->forceFill(['next_charge_at' => now()->startOfDay()])->save();
        $third = $actions->chargeAgain($subscription->fresh(), 7, PaymentLedger::chargedWithinDay($subscription->id)->id);

        $this->assertSame('charged', $third['status']);
        $this->assertSame(3, $this->gateway->charges);
    }

    public function test_the_button_is_offered_only_while_the_day_is_open(): void
    {
        $subscription = $this->chargedThisMorning();
        $this->actingAs(User::factory()->create());

        $this->travel(25)->hours();

        Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
            ->assertActionHidden('chargeAgain');
    }

    public function test_only_a_manual_charge_can_step_over_the_wall(): void
    {
        $subscription = $this->chargedThisMorning();

        $result = app(ChargeOrchestrator::class)->charge(
            $subscription,
            IdempotencyKey::CONTEXT_RECURRING,
            IdempotencyKey::recurring($subscription->id, now()->toDateString().'-again'),
            extraCharge: true,
        );

        $this->assertSame('already_charged', $result['status']);
        $this->assertSame(1, $this->gateway->charges);
    }
}
