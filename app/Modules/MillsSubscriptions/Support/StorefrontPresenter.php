<?php

namespace App\Modules\MillsSubscriptions\Support;

use App\Models\Customer;
use App\Models\Dog;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\Shopify\DraftOrderService;
use App\Support\ShopifyId;
use Throwable;

/**
 * Maps the v2 DB read-model onto the FROZEN theme payload shapes (SYSTEM-MAP §3.3).
 * The Shopify theme is unchanged, so the JSON it receives must keep the v1 field
 * names and value vocabulary even though the underlying model is different:
 *
 *  - v1 `integration_source` ("payme"|"icount") ⇐ v2 `payment_state`. The theme
 *    keys its card-update banner off `icount`/`requires_card_update`, so a
 *    subscription needing a card update is presented as "icount" to keep that
 *    logic working byte-for-byte. v2 itself has no iCount.
 *  - v1 status vocabulary is active|pending|disable|paused ⇐ v2 SubscriptionStatus
 *    (cancelled is presented as "disable").
 *  - v1 `charge_cycle` (Y-m-d string) ⇐ v2 `next_charge_at` (datetime).
 *  - Ids are presented as the legacy Shopify GID when the row was imported, else
 *    the numeric DB id. Both forms are accepted back on writes (see ResolvesRecords).
 */
final class StorefrontPresenter
{
    /** @return array<string, mixed> */
    public static function me(Customer $customer): array
    {
        $customer->loadMissing(['subscriptions.dogs', 'dogs']);

        $subscriptions = $customer->subscriptions
            ->map(fn (Subscription $s) => self::subscription($s))
            ->values()
            ->all();

        $anyRequiresCardUpdate = $customer->subscriptions
            ->contains(fn (Subscription $s) => $s->payment_state === PaymentState::NEEDS_CARD_UPDATE);

        $dogs = $customer->dogs->map(fn (Dog $d) => self::dog($d))->values()->all();

        return [
            'customer' => self::customer($customer),
            'subscriptions' => $subscriptions,
            'dogs' => $dogs,
            'flags' => [
                'is_icount' => $anyRequiresCardUpdate,
                'any_requires_card_update' => $anyRequiresCardUpdate,
                'is_legacy_note' => false,   // v2 has no legacy-note customers (imported once)
                'is_empty' => $subscriptions === [] && $dogs === [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function customer(Customer $customer): array
    {
        return [
            'id' => self::customerId($customer),
            'numeric_id' => (string) ($customer->shopify_customer_id ?? $customer->id),
            'email' => $customer->email,
            // The settings tab printed these from Liquid `customer`, which the SMS-login
            // dashboard never has — so every customer saw an empty account box.
            'phone' => $customer->phone,
            'display_name' => $customer->fullName(),
            'addresses' => array_values(array_filter([self::address($customer)])),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function address(Customer $customer): ?array
    {
        $address = [
            'firstName' => $customer->first_name,
            'lastName' => $customer->last_name,
            'address1' => $customer->address1,
            'address2' => $customer->address2,
            'city' => $customer->city,
            'province' => $customer->province,
            'country' => $customer->country,
            'zip' => $customer->zip,
            'phone' => $customer->phone,
        ];

        return array_filter($address, fn ($v) => $v !== null && $v !== '') === [] ? null : $address;
    }

    /** @return array<string, mixed> */
    public static function subscription(Subscription $subscription): array
    {
        $subscription->loadMissing('dogs');

        $requiresCardUpdate = $subscription->payment_state === PaymentState::NEEDS_CARD_UPDATE;
        $dogs = $subscription->dogs;

        return [
            'id' => self::subscriptionId($subscription),
            'numeric_id' => (string) $subscription->id,
            'status' => self::status($subscription->status),
            'frequency' => self::frequency($subscription->frequency_months),
            'frequency_months' => (int) $subscription->frequency_months,
            'charge_cycle' => $subscription->next_charge_at?->format('Y-m-d'),
            'integration_source' => $requiresCardUpdate ? 'icount' : 'payme',
            'requires_card_update' => $requiresCardUpdate,
            'draft_order_id' => $subscription->draft_order_id,
            'original_order_id' => $subscription->original_order_id,
            'dogs' => $dogs->map(fn (Dog $d) => self::dog($d))->values()->all(),
            'subscription_products' => self::subscriptionProducts($subscription),
            // The customer's extras, repeated every order, priced like every other line.
            'recurring_addons' => self::recurringAddons($subscription),
            // The standing note on every order — the customer's or an admin's.
            'order_note' => $subscription->order_note,
            // What the next charge really is — discount and delivery included.
            'upcoming_charge' => self::upcomingCharge($subscription),
            // False for a subscription created by mistake from a one-time purchase: the page
            // hides "הפעל מנוי", and the server refuses it (MistakenSignup).
            'customer_can_activate' => ! MistakenSignup::is($subscription),
        ];
    }

    /**
     * The next charge as the customer will pay it, from the same ChargePreview the admin
     * screen shows and the biller checks against.
     *
     * The personal area used to add up list prices on its own, so a customer with the 10%
     * subscriber discount and a ₪29 delivery saw ₪198.00 where they would be charged
     * ₪207.20 — neither the discount nor the delivery ever reached the page.
     *
     * AGOROT, like every other price in this payload. Null when it cannot be worked out:
     * the page then falls back to its own sum rather than failing to load.
     *
     * @return array<string, mixed>|null
     */
    private static function upcomingCharge(Subscription $subscription): ?array
    {
        try {
            $preview = ChargePreview::for($subscription);
        } catch (Throwable $e) {
            SystemLog::warning('storefront', 'could not work out the upcoming charge for the personal area', [
                'message' => $e->getMessage(),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return null;
        }

        $agorot = fn (float $shekels): int => (int) round($shekels * 100);

        return [
            'subtotal' => $agorot($preview['subtotal']),
            'discount_name' => $preview['discount_name'],
            'discount_percent' => $preview['discount_percent'],
            'discount_amount' => $agorot($preview['discount_amount']),
            'shipping_title' => $preview['shipping_title'],
            'shipping_fee' => $agorot($preview['shipping_fee']),
            'total' => $agorot($preview['total']),
            // A line we cannot price makes the total incomplete — say so instead of under-quoting.
            'complete' => $preview['unpriced'] === [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function recurringAddons(Subscription $subscription): array
    {
        $lines = DraftOrderService::recurringAddons($subscription);

        if ($lines === []) {
            return [];
        }

        $variants = VariantResolver::resolve(array_column($lines, 'variant_id'))
            ->keyBy(fn (ProductVariant $v) => (string) $v->shopify_variant_id);

        return array_map(function (array $line) use ($variants): array {
            $variant = $variants->get($line['variant_id']);

            return array_filter([
                'variant_id' => $line['variant_id'],
                'quantity' => $line['quantity'],
                'name' => $variant !== null ? VariantResolver::label($variant) : null,
                'price' => $variant !== null ? (int) round(((float) $variant->price) * 100) : null,
            ], fn ($v) => $v !== null);
        }, $lines);
    }

    /**
     * The frozen products-per-dog map:
     * {"dogs": {"<dogId>": {"subscription_products": [...], "addons_products": [...]}}}
     *
     * @return array<string, mixed>
     */
    public static function subscriptionProducts(Subscription $subscription): array
    {
        $subscription->loadMissing('dogs');

        $dogs = [];
        foreach ($subscription->dogs as $dog) {
            $dogs[self::dogId($dog)] = [
                'subscription_products' => self::pricedVariantList($dog->selected_variants),
                'addons_products' => self::pricedVariantList($dog->addons_products),
            ];
        }

        return ['dogs' => $dogs];
    }

    /**
     * The lines the personal area prices — name and price included, from OUR catalog.
     *
     * The theme used to receive bare variant ids and fetch each price from the storefront's
     * own /variants/{id}.js. That silently breaks for any product Shopify does not publish:
     * a customer whose subscription contains "סלמון, תפוח אדמה - לא נמכר" (a DRAFT product)
     * got a 404 per line, no price, and a personal area showing "—" for every total — while
     * we held the correct ₪382 in our own product_variants table the whole time.
     *
     * A subscription legitimately outlives a product's life on the shelf. Pricing it must not
     * depend on whether that product is still for sale to new customers.
     *
     * The shape is the one the theme already understands for legacy-note lines
     * ({name, price} used directly, no fetch), with `variant_id` kept so every existing
     * consumer that extracts an id from these entries keeps working.
     *
     * @return list<array<string, mixed>>
     */
    private static function pricedVariantList(mixed $value): array
    {
        $ids = self::variantList($value);

        if ($ids === []) {
            return [];
        }

        $variants = VariantResolver::resolve($ids)->keyBy(fn (ProductVariant $v) => (string) $v->shopify_variant_id);

        $lines = [];

        foreach ($ids as $id) {
            $variant = $variants->get(ShopifyId::numeric($id));

            $lines[] = array_filter([
                'variant_id' => $id,
                'name' => $variant !== null ? VariantResolver::label($variant) : null,
                // AGOROT: the theme divides by 100 to display. Sending shekels here would
                // price a ₪382 pack at ₪3.82.
                'price' => $variant !== null ? (int) round(((float) $variant->price) * 100) : null,
            ], fn ($v) => $v !== null);
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    public static function dog(Dog $dog): array
    {
        return [
            'id' => self::dogId($dog),
            'numeric_id' => (string) $dog->id,
            'name' => $dog->name,
            'status' => $dog->status ?: 'active',
            'subscription_status' => $dog->subscription_status,
            'sex' => $dog->sex,
            'weight' => $dog->weight,
            'age' => $dog->age,
            'activity' => $dog->activity,
            'body' => $dog->body,
            'allergies' => $dog->allergies,
            'avatar' => $dog->avatar,
            'addons_products' => self::variantList($dog->addons_products),
            'selected_variants' => self::variantList($dog->selected_variants),
            // Every food line ships ×2 when set — the editor's quantity for this dog.
            'double_food' => (bool) $dog->double_food,
        ];
    }

    public static function subscriptionId(Subscription $subscription): string
    {
        return (string) ($subscription->legacy_shopify_gid ?: $subscription->id);
    }

    public static function dogId(Dog $dog): string
    {
        return (string) ($dog->legacy_shopify_gid ?: $dog->id);
    }

    public static function customerId(Customer $customer): string
    {
        return (string) ($customer->legacy_shopify_gid ?: $customer->shopify_customer_id ?: $customer->id);
    }

    /** v2 enum → the v1 status vocabulary the theme understands (active|pending|disable). */
    public static function status(?SubscriptionStatus $status): string
    {
        return ($status ?? SubscriptionStatus::PENDING)->toLegacy();
    }

    public static function frequency(?int $months): string
    {
        return (int) $months === 2 ? 'Every 2 Months' : 'Monthly';
    }

    /**
     * Variant id lists are stored as JSON arrays; always present them as a flat
     * list of strings so the theme can compare ids without type juggling.
     *
     * @return list<string>
     */
    private static function variantList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $item = $item['id'] ?? null;
            }
            if ($item !== null && $item !== '') {
                $out[] = (string) $item;
            }
        }

        return $out;
    }
}
