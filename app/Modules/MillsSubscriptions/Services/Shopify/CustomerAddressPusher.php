<?php

namespace App\Modules\MillsSubscriptions\Services\Shopify;

use App\Models\Customer;
use App\Models\SystemLog;
use App\Support\ShopifyId;
use Throwable;

/**
 * Pushes the customer's address back to Shopify so shipping labels are right
 * (D-address). The LOCAL DB is the source of truth: it is written first, and a
 * Shopify failure is logged but NEVER blocks or reverts the local write.
 */
class CustomerAddressPusher
{
    private const DEFAULT_ADDRESS_QUERY = <<<'GQL'
    query($id: ID!) {
      customer(id: $id) { defaultAddress { id } }
    }
    GQL;

    private const UPDATE_MUTATION = <<<'GQL'
    mutation($addressId: ID!, $address: MailingAddressInput!) {
      customerAddressUpdate(addressId: $addressId, address: $address, setAsDefault: true) {
        userErrors { field message }
      }
    }
    GQL;

    private const CREATE_MUTATION = <<<'GQL'
    mutation($customerId: ID!, $address: MailingAddressInput!) {
      customerAddressCreate(customerId: $customerId, address: $address, setAsDefault: true) {
        userErrors { field message }
      }
    }
    GQL;

    public function __construct(private readonly ShopifyAdminClient $client) {}

    /** @return bool true when Shopify accepted the address */
    public function push(Customer $customer): bool
    {
        if (! $this->client->isConnected() || empty($customer->shopify_customer_id)) {
            return false;
        }

        $customerGid = ShopifyId::gid((string) $customer->shopify_customer_id, 'Customer');

        $address = array_filter([
            'firstName' => $customer->first_name,
            'lastName' => $customer->last_name,
            'address1' => $customer->address1,
            'city' => $customer->city,
            'country' => $customer->country,
        ], fn ($v) => $v !== null && $v !== '');

        // Fields a customer may CLEAR (no apartment, no zip) are sent even when empty: left
        // out, Shopify kept the old apartment number on a new street.
        foreach (['address2' => $customer->address2, 'zip' => $customer->zip, 'province' => $customer->province] as $key => $value) {
            $address[$key] = (string) ($value ?? '');
        }

        // Shopify validates the address phone; a local 05x number can be refused and take
        // the whole address down with it. Sent in +972 form, or not at all.
        $phone = self::internationalPhone($customer->phone);
        if ($phone !== null) {
            $address['phone'] = $phone;
        }

        try {
            $existing = $this->client->graphql(self::DEFAULT_ADDRESS_QUERY, ['id' => $customerGid]);
            $addressId = $existing['data']['customer']['defaultAddress']['id'] ?? null;

            $result = $addressId !== null
                ? $this->client->graphql(self::UPDATE_MUTATION, ['addressId' => $addressId, 'address' => $address])
                : $this->client->graphql(self::CREATE_MUTATION, ['customerId' => $customerGid, 'address' => $address]);

            $errors = $result['data']['customerAddressUpdate']['userErrors']
                ?? $result['data']['customerAddressCreate']['userErrors']
                ?? ($result['errors'] ?? []);

            if (! empty($errors)) {
                SystemLog::warning('shopify', 'address push rejected by Shopify', [
                    'errors' => $errors,
                ], ['customer_id' => $customer->id]);

                return false;
            }

            $customer->forceFill(['address_pushed_at' => now()])->save();

            SystemLog::info('shopify', 'address pushed to Shopify', [], ['customer_id' => $customer->id]);

            return true;
        } catch (Throwable $e) {
            // Compensating, logged — the local address stays authoritative.
            SystemLog::error('shopify', 'address push failed', [
                'message' => $e->getMessage(),
            ], ['customer_id' => $customer->id]);

            return false;
        }
    }

    /** "050-123 4567" → "+972501234567"; already-international numbers pass; junk → null. */
    public static function internationalPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '' || $digits === null) {
            return null;
        }

        if (str_starts_with((string) $phone, '+') || str_starts_with($digits, '972')) {
            $digits = ltrim($digits, '0');

            return strlen($digits) >= 11 && strlen($digits) <= 13 ? '+'.$digits : null;
        }

        if (str_starts_with($digits, '0') && (strlen($digits) === 9 || strlen($digits) === 10)) {
            return '+972'.substr($digits, 1);
        }

        return null;
    }
}
