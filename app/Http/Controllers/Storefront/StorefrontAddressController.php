<?php

namespace App\Http\Controllers\Storefront;

use App\Modules\MillsSubscriptions\Services\CustomerAddressService;
use App\Modules\MillsSubscriptions\Support\StorefrontPresenter;
use App\Modules\MillsSubscriptions\Support\Timeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PATCH /storefront/me/address — the customer's shipping address.
 *
 * Through CustomerAddressService like every other address change: written to our DB (what
 * the boxes ship to), logged with before → after, and pushed to the Shopify customer's
 * default address. A failed push is surfaced as `shopify_synced:false`, never a failure.
 */
class StorefrontAddressController extends AbstractStorefrontController
{
    public function update(Request $request, CustomerAddressService $addresses): JsonResponse
    {
        $customer = $this->requireCustomer($request);

        $data = $request->validate([
            'firstName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lastName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'province' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'zip' => ['sometimes', 'nullable', 'string', 'max:32'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        if ($data === []) {
            return $this->fail('no_fields', 'לא נשלחו שדות לעדכון.', 422);
        }

        // A street and a city are what a courier needs; an address without them is not a
        // change worth shipping to.
        foreach (['address1', 'city'] as $required) {
            if (array_key_exists($required, $data) && trim((string) $data[$required]) === '') {
                return $this->fail('address_incomplete', 'יש למלא רחוב ומספר ועיר.', 422);
            }
        }

        $map = [
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'address1' => 'address1',
            'address2' => 'address2',
            'city' => 'city',
            'province' => 'province',
            'country' => 'country',
            'zip' => 'zip',
            'phone' => 'phone',
        ];

        $fields = [];
        foreach ($data as $key => $value) {
            $fields[$map[$key]] = $value;
        }

        $result = $addresses->update($customer, $fields, CustomerAddressService::SOURCE_CUSTOMER, Timeline::ACTOR_CUSTOMER);

        return $this->ok([
            'address' => StorefrontPresenter::address($customer->fresh()),
            // Nothing changed is nothing to sync — reported as synced, not as a failure.
            'shopify_synced' => $result['pushed'] ?? true,
        ]);
    }
}
