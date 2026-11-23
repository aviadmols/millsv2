<?php

namespace App\Modules\MillsSubscriptions\Services;

use App\Models\Customer;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Services\Shopify\CustomerAddressPusher;
use App\Modules\MillsSubscriptions\Support\Timeline;

/**
 * THE one door every change to a customer's shipping address goes through.
 *
 * The address used to live in three places that each had their own writers: the customer
 * edited Shopify's own address page (Shopify only), an admin edited the customer form (our
 * DB only, never pushed, never logged), and a change in Shopify never came back at all. The
 * box ships to OUR address, so whichever side was edited last was right only by luck.
 *
 * Now: whoever changes it — the customer, an admin, the Shopify admin, a new checkout — the
 * change is written here, the latest change wins, it is logged with who did it and what
 * changed (before → after), and it is pushed to Shopify's default address so every place
 * shows the same thing. A change that CAME from Shopify is not pushed back.
 */
class CustomerAddressService
{
    /** The address columns, as stored on customers. */
    public const FIELDS = ['first_name', 'last_name', 'phone', 'address1', 'address2', 'city', 'province', 'country', 'zip'];

    /** The fields that decide where the box goes — the ones the Shopify fingerprint covers. */
    private const LOCATION_FIELDS = ['address1', 'address2', 'city', 'zip'];

    public const SOURCE_CUSTOMER = 'customer';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_SHOPIFY = 'shopify';

    public const SOURCE_CHECKOUT = 'checkout';

    public function __construct(private readonly CustomerAddressPusher $pusher) {}

    /**
     * Apply an address change.
     *
     * @param  array<string, mixed>  $fields  any of FIELDS; '' or null clears a field
     * @param  string  $actor  Timeline actor: customer | admin:{id} | system
     * @return array{changed: array<string, array{0: ?string, 1: ?string}>, pushed: ?bool}
     */
    public function update(Customer $customer, array $fields, string $source, string $actor): array
    {
        $changes = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $new = trim((string) ($fields[$field] ?? ''));
            $new = $new === '' ? null : $new;
            $old = $customer->{$field} === null ? null : trim((string) $customer->{$field});
            $old = $old === '' ? null : $old;

            if ($new !== $old) {
                $changes[$field] = [$old, $new];
                $customer->{$field} = $new;
            }
        }

        if ($changes === []) {
            return ['changed' => [], 'pushed' => null];
        }

        $customer->save();

        // The history, on the customer's timeline: who, from where, and what it was before.
        // Phone digits are part of a delivery address here, not a secret — the admin needs
        // to see exactly what the courier will get.
        Timeline::record(Timeline::KIND_ADDRESS_UPDATED, [
            'source' => $source,
            'changes' => $changes,
            'fields' => array_keys($changes),
        ], null, $customer->id, $actor);

        SystemLog::info('customer', 'address changed', [
            'source' => $source,
            'actor' => $actor,
            'fields' => array_keys($changes),
        ], ['customer_id' => $customer->id]);

        // A change that came FROM Shopify is already there; pushing it back would only echo.
        $pushed = null;

        if ($source === self::SOURCE_SHOPIFY) {
            $this->rememberShopifyState($customer, self::locationOf($customer->only(self::LOCATION_FIELDS)));
        } else {
            $pushed = $this->pusher->push($customer);

            if ($pushed) {
                // What Shopify now holds is what we hold: its echo webhook will match and be
                // ignored, and only a REAL later change in Shopify will come back.
                $this->rememberShopifyState($customer, self::locationOf($customer->only(self::LOCATION_FIELDS)));
            }
        }

        return ['changed' => $changes, 'pushed' => $pushed];
    }

    /**
     * A Shopify customer payload arrived (customers/update): bring a REAL change of the
     * default address back to our DB.
     *
     * customers/update fires for anything — a tag, an order count, a note. Applying Shopify's
     * address every time would revert a customer's own fresh edit with whatever stale address
     * Shopify happened to hold. So the address is applied only when it differs from what
     * Shopify held at the last sync (the fingerprint), i.e. somebody changed it THERE.
     *
     * @param  array<string, mixed>  $payload  Shopify REST customer
     * @return string what happened (for the webhook log)
     */
    public function fromShopifyCustomer(array $payload): string
    {
        $id = (string) ($payload['id'] ?? '');
        $address = $payload['default_address'] ?? null;

        if ($id === '' || ! is_array($address) || trim((string) ($address['address1'] ?? '')) === '') {
            return 'no_address';
        }

        $customer = Customer::query()->where('shopify_customer_id', $id)->first();

        if ($customer === null) {
            return 'unknown_customer';
        }

        $fingerprint = self::fingerprint(self::locationOf($address));

        if ($customer->shopify_address_hash === $fingerprint) {
            return 'unchanged_in_shopify';
        }

        $ours = self::locationOf($customer->only(self::LOCATION_FIELDS));

        // First time we see this customer's Shopify address, and it disagrees with ours: the
        // two drifted before sync existed. Which is right is a person's call (the mismatch
        // report), so remember Shopify's state and leave both alone — a later change there
        // will come through.
        if ($customer->shopify_address_hash === null
            && trim((string) $customer->address1) !== ''
            && self::fingerprint($ours) !== $fingerprint) {
            $this->rememberShopifyState($customer, self::locationOf($address));

            SystemLog::warning('customer', 'address differs from Shopify — left for reconciliation', [], ['customer_id' => $customer->id]);

            return 'baseline_mismatch';
        }

        $fields = [];
        foreach (['address1', 'address2', 'city', 'province', 'country', 'zip'] as $field) {
            $fields[$field] = $address[$field] ?? null;
        }

        $result = $this->update($customer, $fields, self::SOURCE_SHOPIFY, Timeline::ACTOR_SYSTEM);

        // Unchanged locally (only the fingerprint was new) still records Shopify's state.
        if ($result['changed'] === []) {
            $this->rememberShopifyState($customer, self::locationOf($address));
        }

        return $result['changed'] === [] ? 'already_equal' : 'applied';
    }

    /**
     * Whether a Shopify-shaped address names a different place from ours — spacing,
     * punctuation and case aside, so "הרצל 5" and "הרצל, 5" are the same street.
     *
     * @param  array<string, mixed>  $address
     */
    public static function differsFrom(Customer $customer, array $address): bool
    {
        return self::fingerprint(self::locationOf($address))
            !== self::fingerprint(self::locationOf($customer->only(self::LOCATION_FIELDS)));
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    private static function locationOf(array $address): array
    {
        $out = [];
        foreach (self::LOCATION_FIELDS as $field) {
            $out[$field] = (string) ($address[$field] ?? '');
        }

        return $out;
    }

    /** @param  array<string, string>  $location */
    private static function fingerprint(array $location): string
    {
        $normalised = array_map(
            fn (string $v) => mb_strtolower((string) preg_replace('/[\s,.\-\'"״׳\/]+/u', '', $v)),
            $location,
        );

        return sha1(implode('|', $normalised));
    }

    /** @param  array<string, string>  $location */
    private function rememberShopifyState(Customer $customer, array $location): void
    {
        $customer->forceFill(['shopify_address_hash' => self::fingerprint($location)])->saveQuietly();
    }
}
