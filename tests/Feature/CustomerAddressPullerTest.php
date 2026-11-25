<?php

namespace Tests\Feature;

use App\Models\ActivityEvent;
use App\Models\Customer;
use App\Models\ShopifyConnection;
use App\Modules\MillsSubscriptions\Services\CustomerAddressService;
use App\Modules\MillsSubscriptions\Services\Shopify\CustomerAddressPuller;
use App\Modules\MillsSubscriptions\Services\Shopify\CustomerAddressPusher;
use Mockery;
use App\Support\StorefrontToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A customer created from a checkout had no address: an empty box in the personal area and
 * orders shipped with no address (63 customers, 24 orders in 30 days — 2026-10-18).
 */
class CustomerAddressPullerTest extends TestCase
{
    use RefreshDatabase;

    private const SHOPIFY_ADDRESS = [
        'first_name' => 'אמיר',
        'last_name' => 'ב',
        'address1' => 'גליקסון 9',
        'address2' => 'דירה 11',
        'city' => 'תל אביב',
        'country' => 'Israel',
        'zip' => '6314109',
        'phone' => '0524484477',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['shopify.storefront_token_secret' => 'test-storefront-secret']);

        ShopifyConnection::query()->create([
            'shop_domain' => 'millsforpets.myshopify.com',
            'access_token' => 'shpat_test',
            'installed_at' => now(),
        ]);

        $pusher = Mockery::mock(CustomerAddressPusher::class);
        $pusher->shouldReceive('push')->andReturnTrue();
        $this->app->instance(CustomerAddressPusher::class, $pusher);
    }

    private function customer(array $overrides = []): Customer
    {
        return Customer::query()->create(array_merge([
            'email' => 'a@example.com',
            'shopify_customer_id' => '7001',
            'first_name' => 'אמיר',
        ], $overrides));
    }

    public function test_the_checkout_address_is_stored_on_a_customer_who_has_none(): void
    {
        $customer = $this->customer();

        $this->assertTrue(app(CustomerAddressPuller::class)->fromOrder($customer, ['shipping_address' => self::SHOPIFY_ADDRESS]));

        $customer->refresh();
        $this->assertSame('גליקסון 9', $customer->address1);
        $this->assertSame('תל אביב', $customer->city);
        $this->assertSame('0524484477', $customer->phone);
        $this->assertSame('אמיר', $customer->first_name); // never overwritten
    }

    public function test_shopify_s_default_address_never_overwrites_one_the_customer_already_has(): void
    {
        Http::fake();
        $customer = $this->customer(['address1' => 'הרצל 1', 'city' => 'חיפה']);

        $this->assertFalse(app(CustomerAddressPuller::class)->fromShopify($customer));

        $this->assertSame('הרצל 1', $customer->fresh()->address1);
        Http::assertNothingSent();
    }

    public function test_a_new_address_typed_at_checkout_replaces_the_old_one_and_is_logged(): void
    {
        // Aviad, 2026-11-23: the latest word wins, wherever it was said.
        $customer = $this->customer(['address1' => 'הרצל 1', 'city' => 'חיפה']);

        $this->assertTrue(app(CustomerAddressPuller::class)->fromOrder($customer, $this->order()));

        $this->assertSame('גליקסון 9', $customer->fresh()->address1);
        $this->assertDatabaseHas('activity_events', ['customer_id' => $customer->id, 'kind' => 'address_updated']);
    }

    /** An order as the webhook / sweep hands it: shipping address plus when it was placed. */
    private function order(string $placedAt = '-1 hour'): array
    {
        return ['processed_at' => now()->modify($placedAt)->toIso8601String(), 'shipping_address' => self::SHOPIFY_ADDRESS];
    }

    public function test_the_sweep_reading_the_same_order_again_changes_the_address_once(): void
    {
        $customer = $this->customer(['address1' => 'הרצל 1', 'city' => 'חיפה']);
        $order = $this->order();

        $this->assertTrue(app(CustomerAddressPuller::class)->fromOrder($customer, $order));
        $this->assertFalse(app(CustomerAddressPuller::class)->fromOrder($customer->fresh(), $order));

        $this->assertSame(1, ActivityEvent::query()->where('customer_id', $customer->id)->where('kind', 'address_updated')->count());
    }

    public function test_a_change_made_after_the_checkout_is_not_reverted_by_re_reading_that_order(): void
    {
        // The sweep re-reads a week of paid orders every 15 minutes. A customer who moved
        // their address in the personal area the day after checkout must keep the new one.
        $customer = $this->customer(['address1' => 'הרצל 1', 'city' => 'חיפה']);
        $order = $this->order('-2 days');
        app(CustomerAddressPuller::class)->fromOrder($customer, $order);

        app(CustomerAddressService::class)->update($customer->fresh(), ['address1' => 'ביאליק 3', 'city' => 'רמת גן'], 'customer', 'customer');

        $this->assertFalse(app(CustomerAddressPuller::class)->fromOrder($customer->fresh(), $order));
        $this->assertSame('ביאליק 3', $customer->fresh()->address1);
    }

    public function test_a_change_pushed_before_the_change_log_existed_also_wins_over_an_older_order(): void
    {
        $customer = $this->customer(['address1' => 'ביאליק 3', 'city' => 'רמת גן', 'address_pushed_at' => now()->subDay()]);

        $this->assertFalse(app(CustomerAddressPuller::class)->fromOrder($customer, $this->order('-3 days')));
        $this->assertSame('ביאליק 3', $customer->fresh()->address1);
    }

    public function test_an_order_with_no_time_never_overwrites_an_address(): void
    {
        $customer = $this->customer(['address1' => 'הרצל 1', 'city' => 'חיפה']);

        $this->assertFalse(app(CustomerAddressPuller::class)->fromOrder($customer, ['shipping_address' => self::SHOPIFY_ADDRESS]));
        $this->assertSame('הרצל 1', $customer->fresh()->address1);
    }

    public function test_the_same_checkout_address_written_differently_changes_nothing(): void
    {
        $customer = $this->customer(['address1' => 'גליקסון, 9', 'city' => 'תל אביב', 'address2' => self::SHOPIFY_ADDRESS['address2'] ?? null, 'zip' => self::SHOPIFY_ADDRESS['zip'] ?? null]);

        $this->assertFalse(app(CustomerAddressPuller::class)->fromOrder($customer, ['shipping_address' => self::SHOPIFY_ADDRESS]));
        $this->assertSame('גליקסון, 9', $customer->fresh()->address1);
    }

    public function test_the_personal_area_fills_a_missing_address_from_shopify_and_shows_the_account_details(): void
    {
        Http::fake(['*/customers/7001.json*' => Http::response(['customer' => ['default_address' => self::SHOPIFY_ADDRESS]])]);
        $this->customer(['phone' => '+972533018048']);

        $response = $this->getJson('/storefront/me', ['Authorization' => 'Bearer '.StorefrontToken::mint('7001')]);

        $response->assertOk()
            ->assertJsonPath('data.customer.email', 'a@example.com')
            ->assertJsonPath('data.customer.phone', '+972533018048')
            ->assertJsonPath('data.customer.addresses.0.address1', 'גליקסון 9')
            ->assertJsonPath('data.customer.addresses.0.city', 'תל אביב');
    }

    public function test_a_shopify_failure_leaves_the_customer_as_they_were(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        $customer = $this->customer();

        $this->assertFalse(app(CustomerAddressPuller::class)->fromShopify($customer));
        $this->assertNull($customer->fresh()->address1);
    }
}
