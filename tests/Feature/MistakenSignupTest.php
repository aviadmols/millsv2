<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Support\StorefrontToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A customer cannot switch on a subscription that came from a one-time purchase.
 *
 * Order #76882 (2026-10-14) was a one-time purchase that became a subscription by mistake.
 * We paused it; the personal area showed it with "הפעל מנוי", the button was pressed, and
 * two days later the card was charged for a subscription nobody had asked for.
 */
class MistakenSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shopify.storefront_token_secret' => 'test-secret-for-storefront-token']);
    }

    /** @param  array<string, string>  $properties  the order line's properties */
    private function subscriptionFrom(array $properties): Subscription
    {
        WebhookEvent::query()->create([
            'topic' => 'orders/paid',
            'payload' => ['id' => 76882, 'line_items' => [[
                'product_id' => 111,
                'title' => 'הודו, בטטה וחמוציות',
                'properties' => collect($properties)->map(fn ($v, $k) => ['name' => $k, 'value' => $v])->values()->all(),
            ]]],
        ]);

        $customer = Customer::query()->create(['email' => 'once@example.com', 'shopify_customer_id' => '900800']);

        $subscription = new Subscription;
        $subscription->fill([
            'customer_id' => $customer->id,
            'payment_state' => PaymentState::PAYME->value,
            'frequency_months' => 1,
            'original_order_id' => '76882',
        ]);
        $subscription->forceFill(['status' => SubscriptionStatus::PAUSED->value])->save();

        return $subscription->fresh();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.StorefrontToken::mint('900800')];
    }

    private function activate(Subscription $subscription)
    {
        return $this->patchJson('/storefront/me/subscription/'.$subscription->id, [
            'subscription_status' => 'active',
        ], $this->auth());
    }

    public function test_a_subscription_from_a_one_time_purchase_cannot_be_activated_by_the_customer(): void
    {
        // What the quiz results page sends with a one-time purchase: the keys, empty.
        $subscription = $this->subscriptionFrom(['_subscription' => '', 'תדירות' => '']);

        $this->activate($subscription)
            ->assertStatus(409)
            ->assertJsonPath('error', 'not_a_subscription_purchase');

        $this->assertSame(SubscriptionStatus::PAUSED, $subscription->fresh()->status);
    }

    public function test_the_personal_area_is_told_not_to_offer_the_button(): void
    {
        $this->subscriptionFrom(['_subscription' => '']);

        $this->getJson('/storefront/me', $this->auth())
            ->assertSuccessful()
            ->assertJsonPath('data.subscriptions.0.customer_can_activate', false);
    }

    public function test_a_real_subscriber_can_still_resume_their_subscription(): void
    {
        $subscription = $this->subscriptionFrom(['_subscription' => 'true', 'תדירות' => 'חודשי']);

        $this->activate($subscription)->assertSuccessful();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->status);
    }

    public function test_the_other_changes_on_a_mistaken_subscription_still_work(): void
    {
        $subscription = $this->subscriptionFrom(['_subscription' => '']);

        // Moving it to "inactive" or cancelling it must never be blocked.
        $this->patchJson('/storefront/me/subscription/'.$subscription->id, [
            'subscription_status' => 'disable',
        ], $this->auth())->assertSuccessful();

        $this->assertSame(SubscriptionStatus::CANCELLED, $subscription->fresh()->status);
    }
}
