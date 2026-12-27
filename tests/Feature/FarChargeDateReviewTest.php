<?php

namespace Tests\Feature;

use App\Domain\Billing\IdempotencyKey;
use App\Filament\Resources\Subscriptions\Pages\EditSubscription;
use App\Filament\Widgets\FarChargeDateReview;
use App\Models\ActivityEvent;
use App\Models\Customer;
use App\Models\PaymentLedger;
use App\Models\Subscription;
use App\Models\User;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Support\FarChargeDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** A next-charge date over two months past the last charge waits for an admin. */
class FarChargeDateReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->admin = User::factory()->create(['name' => 'Dana']);
        $this->actingAs($this->admin);
    }

    private function subscription(string $next, ?string $lastCharge = '2026-11-23 11:45:00', array $overrides = [], string $context = IdempotencyKey::CONTEXT_MANUAL): Subscription
    {
        $customer = Customer::query()->create(['email' => uniqid('f', true).'@example.com', 'first_name' => 'Test']);

        $subscription = new Subscription;
        $subscription->fill([
            'customer_id' => $customer->id,
            'payment_state' => PaymentState::PAYME->value,
            'frequency_months' => 1,
            'next_charge_at' => $next,
        ]);
        $subscription->forceFill(['status' => SubscriptionStatus::ACTIVE->value, ...$overrides])->save();

        if ($lastCharge !== null) {
            (new PaymentLedger)->forceFill([
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'context' => $context,
                'idempotency_key' => uniqid('k', true),
                'status' => LedgerStatus::SUCCEEDED->value,
                'amount' => 100,
                'currency' => 'ILS',
                'executed_at' => $lastCharge,
            ])->save();
        }

        return $subscription;
    }

    /** @return list<int> */
    private function pendingIds(): array
    {
        return FarChargeDates::pending()->pluck('id')->all();
    }

    public function test_only_a_date_past_two_months_from_the_last_charge_is_flagged(): void
    {
        $this->subscription('2027-01-23');                    // exactly two months
        $dayOver = $this->subscription('2027-01-24');
        $wrongYear = $this->subscription('2027-12-22');       // the reported mistake

        $this->assertSame([$wrongYear->id, $dayOver->id], $this->pendingIds());
    }

    public function test_never_charged_is_measured_from_today_and_a_card_check_is_not_a_charge(): void
    {
        $this->subscription('2027-02-27', null);
        $far = $this->subscription('2027-02-28', null);
        // Counted from the ₪0.10 check on 1 October this would be flagged.
        $this->subscription('2027-01-14', '2026-10-01 10:00:00', [], IdempotencyKey::CONTEXT_CARD_UPDATE);

        $this->assertSame([$far->id], $this->pendingIds());
    }

    public function test_a_subscription_that_will_not_be_charged_is_not_flagged(): void
    {
        $this->subscription('2027-12-22', overrides: ['status' => SubscriptionStatus::PAUSED->value]);
        $this->subscription('2027-12-22', overrides: ['payment_state' => PaymentState::NEEDS_CARD_UPDATE->value]);
        $this->subscription('2027-12-22', overrides: ['payment_state' => PaymentState::NO_CHARGE->value]);

        $this->assertSame([], $this->pendingIds());
        $this->assertFalse(FarChargeDateReview::canView());
    }

    public function test_approving_clears_the_alert_until_the_date_moves_again(): void
    {
        $subscription = $this->subscription('2027-04-30');

        Livewire::test(FarChargeDateReview::class)->call('approve', $subscription->id, '2027-04-30');

        $this->assertSame([], $this->pendingIds());
        $this->assertSame($this->admin->id, (int) $subscription->fresh()->far_charge_approved_by);
        $this->assertSame('2027-04-30', $subscription->fresh()->next_charge_at->toDateString());
        $this->assertTrue(ActivityEvent::query()->where('actor', 'admin:'.$this->admin->id)->exists());

        $subscription->fresh()->update(['next_charge_at' => '2027-05-30']);
        $this->assertSame([$subscription->id], $this->pendingIds());
    }

    public function test_a_date_that_moved_after_the_page_was_drawn_is_not_approved(): void
    {
        $subscription = $this->subscription('2027-12-22');

        Livewire::test(FarChargeDateReview::class)->call('approve', $subscription->id, '2027-04-30');

        $this->assertSame([$subscription->id], $this->pendingIds());
    }

    public function test_the_date_can_be_changed_from_the_alert(): void
    {
        $subscription = $this->subscription('2027-12-22');

        Livewire::test(FarChargeDateReview::class)
            ->set('newDates.'.$subscription->id, '2027-01-22')
            ->call('changeDate', $subscription->id);

        $this->assertSame('2027-01-22', $subscription->fresh()->next_charge_at->toDateString());
        $this->assertSame([], $this->pendingIds());
    }

    public function test_an_empty_or_past_date_changes_nothing(): void
    {
        $subscription = $this->subscription('2027-12-22');

        foreach ([null, '', '2026-12-27', 'nonsense'] as $bad) {
            Livewire::test(FarChargeDateReview::class)
                ->set('newDates.'.$subscription->id, $bad)
                ->call('changeDate', $subscription->id);

            $this->assertSame('2027-12-22', $subscription->fresh()->next_charge_at->toDateString());
        }
    }

    public function test_saving_a_far_date_in_the_edit_form_warns_and_records_who_did_it(): void
    {
        $subscription = $this->subscription('2027-01-22');

        Livewire::test(EditSubscription::class, ['record' => $subscription->id])
            ->fillForm(['next_charge_at' => '2027-12-22'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('dashboard.far_dates_saved_title', ['date' => '22/12/2027']));

        $this->assertSame([$subscription->id], $this->pendingIds());
        $this->assertSame('Dana', FarChargeDates::savedBy($subscription->fresh()));
    }

    public function test_the_banner_shows_on_other_admin_pages_only_while_something_waits(): void
    {
        $this->get('/admin/subscriptions')->assertOk()->assertDontSee('mills-far-banner');

        $subscription = $this->subscription('2027-12-22');

        $this->get('/admin/subscriptions')->assertOk()->assertSee('mills-far-banner');
        $this->get('/admin')->assertOk()->assertSee('far-charge-dates');

        Livewire::test(FarChargeDateReview::class)
            ->assertSee($subscription->customer->email)
            ->assertSee('22/12/2027')
            ->assertSee('23/11/2026');
    }
}
