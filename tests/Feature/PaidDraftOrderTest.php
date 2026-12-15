<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\DiscountRule;
use App\Models\Dog;
use App\Models\PaymentLedger;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\Shopify\OrderCreationService;
use App\Modules\MillsSubscriptions\Services\Shopify\ShopifyAdminClient;
use App\Modules\MillsSubscriptions\Support\ShippingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\TestCase;

/**
 * Paid orders placed as draft → complete, so the merchant can edit them in Shopify.
 *
 * The card is already charged in every test here. Two things must hold whatever Shopify
 * does: the customer ends up with exactly ONE order, and it states the money and the VAT
 * that were really taken.
 */
class PaidDraftOrderTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $calls = [];

    /** @var array<string, mixed> */
    private array $input = [];

    private ?string $completedAs = null;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        DiscountRule::query()->delete();
        AppSetting::put('vat_rate', '18');
        AppSetting::put(ShippingPolicy::SETTING_FEE, '0');
        AppSetting::put(ShippingPolicy::SETTING_THRESHOLD, '0');
        config(['shopify.order_via_draft' => true]);
    }

    /** ₪541.00 of food, ₪486.90 charged, ₪74.27 of VAT inside it — order #80202. */
    private function charge(): PaymentLedger
    {
        $product = Product::query()->create(['shopify_product_id' => 'p-1', 'title' => 'Food']);
        ProductVariant::query()->create([
            'shopify_variant_id' => '111', 'product_id' => $product->id, 'title' => '30 pack', 'price' => 541.00,
        ]);

        $customer = Customer::query()->create([
            'email' => 'draft@example.com', 'shopify_customer_id' => '900700',
            'first_name' => 'מנוי', 'last_name' => 'לבדיקה', 'phone' => '0501234567',
            'address1' => 'הצורף 7', 'city' => 'חולון', 'country' => 'Israel',
        ]);

        $subscription = new Subscription;
        $subscription->fill([
            'customer_id' => $customer->id, 'payment_state' => PaymentState::PAYME->value, 'frequency_months' => 1,
        ]);
        $subscription->forceFill(['status' => SubscriptionStatus::ACTIVE->value, 'order_note' => 'להשאיר ליד הדלת'])->save();

        Dog::query()->create([
            'customer_id' => $customer->id, 'subscription_id' => $subscription->id, 'name' => 'Rex', 'status' => 'active',
            'selected_variants' => ['gid://shopify/ProductVariant/111'], 'addons_products' => [],
        ]);

        $ledger = PaymentLedger::query()->create([
            'subscription_id' => $subscription->id, 'customer_id' => $customer->id, 'context' => 'recurring',
            'idempotency_key' => uniqid('k', true), 'amount' => 486.90, 'currency' => 'ILS', 'executed_at' => now(),
        ]);
        $ledger->forceFill(['status' => LedgerStatus::SUCCEEDED->value])->save();

        return $ledger->fresh();
    }

    /** @param  array<string, mixed>  $with */
    private function draft(array $with = []): array
    {
        return array_replace([
            'id' => 'gid://shopify/DraftOrder/777', 'status' => 'OPEN', 'ready' => true,
            'totalPriceSet' => ['shopMoney' => ['amount' => '486.9']],
            'totalTaxSet' => ['shopMoney' => ['amount' => '74.27']],
            'order' => null,
        ], $with);
    }

    private function completed(): array
    {
        return $this->draft(['status' => 'COMPLETED', 'order' => ['id' => 'gid://shopify/Order/999', 'name' => '#999']]);
    }

    /** @param  array<string, callable|array<string, mixed>>  $answers  overrides per operation */
    private function placeOrder(PaymentLedger $ledger, array $answers = []): ?string
    {
        $answers += [
            'draftOrderCreate' => ['data' => ['draftOrderCreate' => ['draftOrder' => $this->draft(), 'userErrors' => []]]],
            'draftOrderComplete' => ['data' => ['draftOrderComplete' => ['draftOrder' => $this->completed(), 'userErrors' => []]]],
            'draftOrderDelete' => ['data' => ['draftOrderDelete' => ['deletedId' => 'gid://shopify/DraftOrder/777', 'userErrors' => []]]],
            'get' => ['data' => ['draftOrder' => $this->draft()]],
        ];

        $client = Mockery::mock(ShopifyAdminClient::class);
        $client->shouldReceive('isConnected')->andReturnTrue();
        $client->shouldReceive('graphql')->andReturnUsing(function (string $query, array $variables) use ($answers) {
            $operation = preg_match('/draftOrder(Create|Complete|Delete)\(/', $query, $m) === 1 ? 'draftOrder'.$m[1] : 'get';
            $this->calls[] = $operation;

            if ($operation === 'draftOrderCreate') {
                $this->input = $variables['input'];
            }

            if ($operation === 'draftOrderComplete') {
                $this->completedAs = $variables['sourceName'];
            }

            $answer = $answers[$operation];

            return is_callable($answer) ? $answer() : $answer;
        });
        $client->shouldReceive('restPost')->andReturnUsing(function () {
            $this->calls[] = 'direct';

            return ['order' => ['id' => 555, 'name' => '#555']];
        });

        return (new OrderCreationService($client))->createPaidOrder($ledger->subscription, $ledger);
    }

    public function test_the_order_is_placed_by_completing_a_draft_that_states_the_charge(): void
    {
        $ledger = $this->charge();

        $this->assertSame('999', $this->placeOrder($ledger));
        $this->assertSame(['draftOrderCreate', 'draftOrderComplete'], $this->calls);
        $this->assertSame('999', $ledger->fresh()->shopify_order_id);
        $this->assertNull($ledger->fresh()->order_error);

        $this->assertSame([['variantId' => 'gid://shopify/ProductVariant/111', 'quantity' => 1]], $this->input['lineItems']);
        $this->assertSame('FIXED_AMOUNT', $this->input['appliedDiscount']['valueType']);
        $this->assertSame(54.10, $this->input['appliedDiscount']['value']);
        $this->assertSame('0.00', $this->input['shippingLine']['priceWithCurrency']['amount']);
        $this->assertFalse($this->input['acceptAutomaticDiscounts']);
        $this->assertSame('להשאיר ליד הדלת', $this->input['note']);
        $this->assertSame('gid://shopify/Customer/900700', $this->input['purchasingEntity']['customerId']);
        $this->assertSame('IL', $this->input['shippingAddress']['countryCode']);
        $this->assertSame('+972501234567', $this->input['shippingAddress']['phone']);
        $this->assertSame($this->input['shippingAddress'], $this->input['billingAddress']);

        // Law #11: the channel attribution survives the change of route.
        $this->assertSame('mills-subscriptions', $this->input['sourceName']);
        $this->assertSame('mills-subscriptions', $this->completedAs);
        $this->assertSame(['mills-subscriptions'], $this->input['tags']);
        $this->assertContains(
            ['key' => 'mills_subscription_id', 'value' => (string) $ledger->subscription_id],
            $this->input['customAttributes'],
        );
    }

    public function test_the_route_is_off_unless_switched_on(): void
    {
        config(['shopify.order_via_draft' => false]);

        $this->assertSame('555', $this->placeOrder($this->charge()));
        $this->assertSame(['direct'], $this->calls);
    }

    public function test_a_draft_without_vat_never_becomes_an_order(): void
    {
        // What the store's Shopify returned on 2026-12-14: no Israeli tax is configured there.
        $draft = $this->draft(['totalTaxSet' => ['shopMoney' => ['amount' => '0.0']]]);

        $this->assertSame('555', $this->placeOrder($this->charge(), [
            'draftOrderCreate' => ['data' => ['draftOrderCreate' => ['draftOrder' => $draft, 'userErrors' => []]]],
        ]));
        $this->assertSame(['draftOrderCreate', 'draftOrderDelete', 'direct'], $this->calls);
    }

    public function test_a_draft_whose_total_is_not_the_charge_never_becomes_an_order(): void
    {
        $draft = $this->draft(['totalPriceSet' => ['shopMoney' => ['amount' => '486.91']]]);

        $this->assertSame('555', $this->placeOrder($this->charge(), [
            'draftOrderCreate' => ['data' => ['draftOrderCreate' => ['draftOrder' => $draft, 'userErrors' => []]]],
        ]));
        $this->assertNotContains('draftOrderComplete', $this->calls);
    }

    public function test_a_refused_draft_still_leaves_the_customer_with_an_order(): void
    {
        $this->assertSame('555', $this->placeOrder($this->charge(), [
            'draftOrderCreate' => ['data' => ['draftOrderCreate' => [
                'draftOrder' => null, 'userErrors' => [['field' => ['input'], 'message' => 'no']],
            ]]],
        ]));
    }

    public function test_a_draft_still_calculating_is_waited_for(): void
    {
        $this->assertSame('999', $this->placeOrder($this->charge(), [
            'draftOrderCreate' => ['data' => ['draftOrderCreate' => ['draftOrder' => $this->draft(['ready' => false]), 'userErrors' => []]]],
        ]));
        $this->assertSame(['draftOrderCreate', 'get', 'draftOrderComplete'], $this->calls);
    }

    public function test_a_refused_completion_falls_back_only_after_the_draft_is_gone(): void
    {
        $this->assertSame('555', $this->placeOrder($this->charge(), [
            'draftOrderComplete' => ['data' => ['draftOrderComplete' => [
                'draftOrder' => null, 'userErrors' => [['field' => ['id'], 'message' => 'out of stock']],
            ]]],
        ]));
        $this->assertSame(['draftOrderCreate', 'draftOrderComplete', 'get', 'draftOrderDelete', 'direct'], $this->calls);
    }

    public function test_a_completion_that_timed_out_but_worked_is_not_ordered_twice(): void
    {
        $this->assertSame('999', $this->placeOrder($this->charge(), [
            'draftOrderComplete' => fn () => throw new ConnectionException('timeout'),
            'get' => ['data' => ['draftOrder' => $this->completed()]],
        ]));
        $this->assertNotContains('direct', $this->calls);
    }

    public function test_an_unknown_outcome_is_reported_and_the_next_attempt_finds_the_order(): void
    {
        $ledger = $this->charge();
        $down = fn () => throw new ConnectionException('timeout');

        $this->assertNull($this->placeOrder($ledger, ['draftOrderComplete' => $down, 'get' => $down]));
        $this->assertNotContains('direct', $this->calls);
        $this->assertNotNull($ledger->fresh()->order_error);
        $this->assertSame('777', $ledger->fresh()->draft_order_id);

        // Later — even with the route switched back off — the order it did create is found.
        config(['shopify.order_via_draft' => false]);
        $this->calls = [];

        $this->assertSame('999', $this->placeOrder($ledger->fresh(), ['get' => ['data' => ['draftOrder' => $this->completed()]]]));
        $this->assertSame(['get'], $this->calls);
        $this->assertNull($ledger->fresh()->order_error);
    }

    public function test_a_draft_that_cannot_be_deleted_after_a_failed_completion_blocks_a_second_order(): void
    {
        $this->assertNull($this->placeOrder($this->charge(), [
            'draftOrderComplete' => ['errors' => [['message' => 'Internal error']]],
            'draftOrderDelete' => ['data' => ['draftOrderDelete' => ['deletedId' => null, 'userErrors' => [['message' => 'busy']]]]],
        ]));
        $this->assertNotContains('direct', $this->calls);
    }
}
