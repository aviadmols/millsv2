<?php

namespace Tests\Feature;

use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Models\ActivityEvent;
use App\Models\Customer;
use App\Models\User;
use App\Modules\MillsSubscriptions\Services\CustomerAddressService;
use App\Modules\MillsSubscriptions\Services\Shopify\CustomerAddressPusher;
use App\Modules\MillsSubscriptions\Support\CustomerMapper;
use App\Support\StorefrontToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * One address, everywhere (Aviad, 2026-11-23): a change made in any place — the personal
 * area, the admin, Shopify, a checkout — is written once, logged with who and what, and
 * reaches the other places. Shopify's echo of our own push, and its unrelated customer
 * updates, must not undo anything.
 */
class CustomerAddressSyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> what was pushed to Shopify */
    private array $pushed = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['shopify.storefront_token_secret' => 'test-storefront-secret']);

        $pusher = Mockery::mock(CustomerAddressPusher::class);
        $pusher->shouldReceive('push')->andReturnUsing(function (Customer $c) {
            $this->pushed[] = $c->only(['address1', 'address2', 'city', 'zip']);

            return true;
        });
        $this->app->instance(CustomerAddressPusher::class, $pusher);
    }

    private function customer(array $overrides = []): Customer
    {
        return Customer::query()->create(array_merge([
            'email' => uniqid('a', true).'@x.co',
            'shopify_customer_id' => '7001',
            'first_name' => 'נועה',
            'address1' => 'הרצל 5',
            'address2' => 'דירה 3',
            'city' => 'תל אביב',
            'zip' => '6100000',
        ], $overrides));
    }

    /** @return array<string, mixed> */
    private function shopifyPayload(array $address): array
    {
        return ['id' => 7001, 'email' => 'x@x.co', 'default_address' => $address];
    }

    private function lastAddressEvent(Customer $customer): ?ActivityEvent
    {
        return ActivityEvent::query()->where('customer_id', $customer->id)->where('kind', 'address_updated')->latest('id')->first();
    }

    // --- the personal area ------------------------------------------------------

    public function test_a_customer_change_is_logged_with_before_and_after_and_pushed(): void
    {
        $customer = $this->customer();

        $this->patchJson('/storefront/me/address', ['address1' => 'ביאליק 3', 'address2' => ''], ['Authorization' => 'Bearer '.StorefrontToken::mint('7001')])
            ->assertOk()
            ->assertJsonPath('data.shopify_synced', true);

        $customer->refresh();
        $this->assertSame('ביאליק 3', $customer->address1);
        $this->assertNull($customer->address2, 'a cleared field is cleared');

        $event = $this->lastAddressEvent($customer);
        $this->assertSame('customer', $event->actor);
        $this->assertSame(['הרצל 5', 'ביאליק 3'], $event->details['changes']['address1']);
        $this->assertSame(['דירה 3', null], $event->details['changes']['address2']);
        $this->assertCount(1, $this->pushed);
    }

    public function test_an_address_without_a_street_is_refused(): void
    {
        $customer = $this->customer();

        $this->patchJson('/storefront/me/address', ['address1' => ' '], ['Authorization' => 'Bearer '.StorefrontToken::mint('7001')])
            ->assertStatus(422);

        $this->assertSame('הרצל 5', $customer->fresh()->address1);
    }

    public function test_saving_the_same_address_logs_and_pushes_nothing(): void
    {
        $customer = $this->customer();

        app(CustomerAddressService::class)->update($customer, ['address1' => 'הרצל 5', 'city' => 'תל אביב'], 'customer', 'customer');

        $this->assertNull($this->lastAddressEvent($customer));
        $this->assertSame([], $this->pushed);
    }

    // --- the admin ----------------------------------------------------------------

    public function test_an_admin_edit_is_logged_under_the_admin_and_pushed_to_shopify(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $customer = $this->customer();

        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['city' => 'רמת גן', 'address1' => 'ז\'בוטינסקי 1'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('רמת גן', $customer->fresh()->city);
        $event = $this->lastAddressEvent($customer);
        $this->assertSame('admin:'.$admin->id, $event->actor);
        $this->assertSame('admin', $event->details['source']);
        $this->assertSame(['תל אביב', 'רמת גן'], $event->details['changes']['city']);
        $this->assertCount(1, $this->pushed);
    }

    // --- Shopify → here ------------------------------------------------------------

    public function test_our_own_push_echoing_back_from_shopify_changes_nothing(): void
    {
        $customer = $this->customer();
        app(CustomerAddressService::class)->update($customer, ['address1' => 'ביאליק 3'], 'customer', 'customer');
        $events = ActivityEvent::query()->count();

        $result = app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'ביאליק 3', 'address2' => 'דירה 3', 'city' => 'תל אביב', 'zip' => '6100000',
        ]));

        $this->assertSame('unchanged_in_shopify', $result);
        $this->assertSame($events, ActivityEvent::query()->count());
    }

    public function test_a_real_change_made_in_shopify_comes_back_and_is_not_pushed_again(): void
    {
        $customer = $this->customer();
        app(CustomerAddressService::class)->update($customer, ['address1' => 'ביאליק 3'], 'customer', 'customer');
        $this->pushed = [];

        $result = app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'סוקולוב 10', 'address2' => '', 'city' => 'הרצליה', 'zip' => '4600000',
        ]));

        $this->assertSame('applied', $result);
        $customer->refresh();
        $this->assertSame('סוקולוב 10', $customer->address1);
        $this->assertSame('הרצליה', $customer->city);
        $this->assertNull($customer->address2);
        $this->assertSame('shopify', $this->lastAddressEvent($customer)->details['source']);
        $this->assertSame([], $this->pushed, 'a change from Shopify is not pushed back');
    }

    public function test_an_unrelated_shopify_update_does_not_revert_a_fresh_edit(): void
    {
        // Shopify still holds the OLD address; a tag change fires customers/update with it.
        $customer = $this->customer();
        app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'הרצל 5', 'address2' => 'דירה 3', 'city' => 'תל אביב', 'zip' => '6100000',
        ]));

        // The customer edits here, and the push to Shopify FAILS — Shopify keeps the old one.
        $pusher = Mockery::mock(CustomerAddressPusher::class);
        $pusher->shouldReceive('push')->andReturnFalse();
        $this->app->instance(CustomerAddressPusher::class, $pusher);
        $this->app->forgetInstance(CustomerAddressService::class);
        app(CustomerAddressService::class)->update($customer->fresh(), ['address1' => 'ביאליק 3'], 'customer', 'customer');

        $result = app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'הרצל 5', 'address2' => 'דירה 3', 'city' => 'תל אביב', 'zip' => '6100000',
        ]));

        $this->assertSame('unchanged_in_shopify', $result);
        $this->assertSame('ביאליק 3', $customer->fresh()->address1);
    }

    public function test_an_old_mismatch_is_left_for_a_person_to_decide(): void
    {
        $customer = $this->customer();

        $result = app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'רופין 34', 'city' => 'כפר סבא',
        ]));

        $this->assertSame('baseline_mismatch', $result);
        $this->assertSame('הרצל 5', $customer->fresh()->address1);
        $this->assertNotNull($customer->fresh()->shopify_address_hash);
    }

    public function test_a_customer_with_no_address_takes_shopify_s(): void
    {
        $customer = $this->customer(['address1' => null, 'address2' => null, 'city' => null, 'zip' => null]);

        $this->assertSame('applied', app(CustomerAddressService::class)->fromShopifyCustomer($this->shopifyPayload([
            'address1' => 'רופין 34', 'city' => 'כפר סבא',
        ])));

        $this->assertSame('רופין 34', $customer->fresh()->address1);
    }

    public function test_an_import_no_longer_silently_overwrites_an_existing_address(): void
    {
        $customer = $this->customer();

        CustomerMapper::upsert($this->shopifyPayload(['address1' => 'רופין 34', 'city' => 'כפר סבא']));

        $this->assertSame('הרצל 5', $customer->fresh()->address1);
    }

    // --- what Shopify is sent -------------------------------------------------------

    public function test_phones_are_sent_in_international_form_or_not_at_all(): void
    {
        $this->assertSame('+972501234567', CustomerAddressPusher::internationalPhone('050-123 4567'));
        $this->assertSame('+97236123456', CustomerAddressPusher::internationalPhone('03-6123456'));
        $this->assertSame('+972501234567', CustomerAddressPusher::internationalPhone('+972 50 123 4567'));
        $this->assertNull(CustomerAddressPusher::internationalPhone('123'));
        $this->assertNull(CustomerAddressPusher::internationalPhone(null));
    }
}
