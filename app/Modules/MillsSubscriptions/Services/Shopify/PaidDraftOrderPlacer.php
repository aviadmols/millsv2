<?php

namespace App\Modules\MillsSubscriptions\Services\Shopify;

use App\Models\PaymentLedger;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Support\ShopifyErrors;
use App\Support\ShopifyId;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Places an already-paid order by creating a draft and completing it.
 *
 * Shopify does not let the merchant edit an order an app created directly, but does let
 * them edit one that started as a draft — same order, different birth. This takes the very
 * payload the direct route would post, so both routes ship the same thing.
 *
 * A draft is priced and taxed by SHOPIFY, not by us, so it is checked against the charge
 * before it becomes an order. Anything that does not match is discarded and null returned:
 * the caller then creates the order directly. An order that cannot be edited is an
 * inconvenience; one with the wrong total or no VAT is a wrong invoice (134216).
 *
 * The one case that must NOT fall back is a completion whose outcome is unknown — a second
 * order there is a second box. That throws, and the charge is reported as missing its order.
 */
class PaidDraftOrderPlacer
{
    private const READY_ATTEMPTS = 6;

    private const READY_WAIT_MS = 500;

    /** Shekels. Less than one agora: a total that is off by one is off. */
    private const TOTAL_TOLERANCE = 0.005;

    /** Shopify rounds tax per line and we allocate it from the total, so agorot may differ. */
    private const TAX_TOLERANCE = 0.05;

    private const FIELDS = 'id status ready totalPriceSet { shopMoney { amount } } totalTaxSet { shopMoney { amount } } order { id name }';

    private const CREATE = 'mutation($input: DraftOrderInput!) { draftOrderCreate(input: $input) { draftOrder { '.self::FIELDS.' } userErrors { field message } } }';

    private const COMPLETE = 'mutation($id: ID!, $sourceName: String) { draftOrderComplete(id: $id, sourceName: $sourceName) { draftOrder { '.self::FIELDS.' } userErrors { field message } } }';

    private const GET = 'query($id: ID!) { draftOrder(id: $id) { '.self::FIELDS.' } }';

    private const DELETE = 'mutation($input: DraftOrderDeleteInput!) { draftOrderDelete(input: $input) { deletedId userErrors { field message } } }';

    public function __construct(private readonly ShopifyAdminClient $client) {}

    /**
     * The order an earlier attempt for this charge already placed, if there is one.
     *
     * The draft id is written to the charge before completion is asked for, so an attempt
     * that died waiting for the answer is found here instead of being repeated.
     *
     * @return array{id: string, name: ?string}|null null when it is safe to place an order
     *
     * @throws RuntimeException when Shopify cannot say whether an order exists
     */
    public function recover(PaymentLedger $ledger): ?array
    {
        return empty($ledger->draft_order_id) ? null : $this->settle($ledger);
    }

    /**
     * @param  array<string, mixed>  $order  the REST order payload, fully reconciled and taxed
     * @return array{id: string, name: ?string}|null null when the direct route should be used
     *
     * @throws RuntimeException when the completion's outcome is unknown
     */
    public function place(array $order, PaymentLedger $ledger): ?array
    {
        try {
            $result = $this->client->graphql(self::CREATE, ['input' => $this->input($order)]);
            $draft = $result['data']['draftOrderCreate']['draftOrder'] ?? null;
            $errors = $result['data']['draftOrderCreate']['userErrors'] ?? ($result['errors'] ?? []);

            if (! empty($errors) || empty($draft['id'])) {
                return $this->decline($ledger, ShopifyErrors::describe($errors));
            }

            $ledger->forceFill(['draft_order_id' => ShopifyId::numeric((string) $draft['id'])])->save();

            $draft = $this->waitUntilReady($draft);
            $problem = $this->mismatch($draft, $order, $ledger);
        } catch (Throwable $e) {
            // Nothing has been completed yet, so there is no order to duplicate.
            $problem = $e->getMessage();
        }

        if ($problem !== null) {
            $this->discard($ledger);

            return $this->decline($ledger, $problem);
        }

        try {
            $result = $this->client->graphql(self::COMPLETE, [
                'id' => ShopifyId::gid((string) $ledger->draft_order_id, 'DraftOrder'),
                'sourceName' => $order['source_name'] ?? ShopifyOrderAttribution::sourceName(),
            ]);

            $placed = $this->orderOf($result['data']['draftOrderComplete']['draftOrder'] ?? null);

            if ($placed !== null) {
                return $placed;
            }

            $reason = ShopifyErrors::describe(
                $result['data']['draftOrderComplete']['userErrors'] ?? ($result['errors'] ?? [])
            );
        } catch (Throwable $e) {
            $reason = $e->getMessage();
        }

        // Refused, or never answered. Ask the draft itself which of the two it was.
        return $this->settle($ledger) ?? $this->decline($ledger, $reason);
    }

    /**
     * Decide what became of a draft: its order, or certainty that there will never be one.
     *
     * Deleting it is what makes that certain. A draft merely seen OPEN could still be
     * completing on Shopify's side; one that has been deleted cannot.
     *
     * @return array{id: string, name: ?string}|null
     */
    private function settle(PaymentLedger $ledger): ?array
    {
        $result = $this->client->graphql(self::GET, [
            'id' => ShopifyId::gid((string) $ledger->draft_order_id, 'DraftOrder'),
        ]);

        if (! empty($result['errors']) || ! array_key_exists('draftOrder', $result['data'] ?? [])) {
            throw new RuntimeException(__('ledgers.order_error_draft_unknown'));
        }

        $draft = $result['data']['draftOrder'];

        if ($draft === null) {
            $ledger->forceFill(['draft_order_id' => null])->save();

            return null;
        }

        $placed = $this->orderOf($draft);

        if ($placed !== null) {
            return $placed;
        }

        if (! $this->discard($ledger)) {
            throw new RuntimeException(__('ledgers.order_error_draft_unknown'));
        }

        return null;
    }

    /** @return bool true when Shopify confirmed the draft is gone */
    private function discard(PaymentLedger $ledger): bool
    {
        if (empty($ledger->draft_order_id)) {
            return true;
        }

        try {
            $result = $this->client->graphql(self::DELETE, [
                'input' => ['id' => ShopifyId::gid((string) $ledger->draft_order_id, 'DraftOrder')],
            ]);
        } catch (Throwable) {
            return false;
        }

        if (empty($result['data']['draftOrderDelete']['deletedId'])) {
            return false;
        }

        $ledger->forceFill(['draft_order_id' => null])->save();

        return true;
    }

    private function decline(PaymentLedger $ledger, string $reason): null
    {
        SystemLog::warning('billing', 'the draft route was not used — the order is created directly and will not be editable in Shopify', [
            'ledger_id' => $ledger->id,
            'reason' => $reason,
        ], ['subscription_id' => $ledger->subscription_id, 'customer_id' => $ledger->customer_id]);

        return null;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function waitUntilReady(array $draft): array
    {
        for ($i = 0; $i < self::READY_ATTEMPTS && ! ($draft['ready'] ?? false); $i++) {
            Sleep::for(self::READY_WAIT_MS)->milliseconds();

            $draft = $this->client->graphql(self::GET, ['id' => $draft['id']])['data']['draftOrder'] ?? $draft;
        }

        return $draft;
    }

    /**
     * Why this draft must not become an order, or null when it matches the charge.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $order
     */
    private function mismatch(array $draft, array $order, PaymentLedger $ledger): ?string
    {
        if (! ($draft['ready'] ?? false)) {
            return 'draft not ready';
        }

        $total = (float) ($draft['totalPriceSet']['shopMoney']['amount'] ?? 0);

        if (abs($total - (float) $ledger->amount) > self::TOTAL_TOLERANCE) {
            return "draft total {$total}, charged {$ledger->amount}";
        }

        $tax = (float) ($draft['totalTaxSet']['shopMoney']['amount'] ?? 0);
        $expected = $this->taxOf($order);

        if (abs($tax - $expected) > self::TAX_TOLERANCE) {
            return "draft VAT {$tax}, expected {$expected}";
        }

        return null;
    }

    /** @param  array<string, mixed>  $order */
    private function taxOf(array $order): float
    {
        $tax = 0.0;

        foreach (array_merge($order['line_items'] ?? [], $order['shipping_lines'] ?? []) as $line) {
            foreach ($line['tax_lines'] ?? [] as $taxLine) {
                $tax += (float) $taxLine['price'];
            }
        }

        return round($tax, 2);
    }

    /**
     * @param  array<string, mixed>|null  $draft
     * @return array{id: string, name: ?string}|null
     */
    private function orderOf(?array $draft): ?array
    {
        $id = ShopifyId::numeric((string) ($draft['order']['id'] ?? ''));

        return $id === '' ? null : ['id' => $id, 'name' => $draft['order']['name'] ?? null];
    }

    /**
     * The REST order payload, as a draft.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function input(array $order): array
    {
        $currency = (string) ($order['currency'] ?? 'ILS');

        $input = [
            'lineItems' => array_map(fn (array $line) => [
                'variantId' => ShopifyId::gid((string) $line['variant_id'], 'ProductVariant'),
                'quantity' => (int) $line['quantity'],
            ], $order['line_items']),
            // The charge already holds every discount this customer gets.
            'acceptAutomaticDiscounts' => false,
            'sourceName' => $order['source_name'],
            'tags' => array_values(array_filter(array_map('trim', explode(',', (string) ($order['tags'] ?? ''))))),
            'customAttributes' => array_map(fn (array $attribute) => [
                'key' => $attribute['name'],
                'value' => $attribute['value'],
            ], $order['note_attributes'] ?? []),
        ];

        if (! empty($order['customer']['id'])) {
            $input['purchasingEntity'] = ['customerId' => ShopifyId::gid((string) $order['customer']['id'], 'Customer')];
        }

        if (! empty($order['note'])) {
            $input['note'] = $order['note'];
        }

        foreach (['shipping_address' => 'shippingAddress', 'billing_address' => 'billingAddress'] as $from => $to) {
            if (! empty($order[$from])) {
                $input[$to] = $this->address($order[$from]);
            }
        }

        if (! empty($order['shipping_lines'][0])) {
            $input['shippingLine'] = [
                'title' => $order['shipping_lines'][0]['title'],
                'priceWithCurrency' => ['amount' => $order['shipping_lines'][0]['price'], 'currencyCode' => $currency],
            ];
        }

        if (! empty($order['discount_codes'][0])) {
            $input['appliedDiscount'] = [
                'valueType' => 'FIXED_AMOUNT',
                'value' => (float) $order['discount_codes'][0]['amount'],
                'title' => $order['discount_codes'][0]['code'],
            ];
        }

        return $input;
    }

    /**
     * @param  array<string, string>  $address
     * @return array<string, string>
     */
    private function address(array $address): array
    {
        $mapped = [];

        foreach ([
            'first_name' => 'firstName', 'last_name' => 'lastName', 'address1' => 'address1', 'address2' => 'address2',
            'city' => 'city', 'province' => 'province', 'country' => 'country', 'zip' => 'zip',
        ] as $from => $to) {
            if (isset($address[$from])) {
                $mapped[$to] = $address[$from];
            }
        }

        if (in_array(mb_strtolower(trim($mapped['country'] ?? '')), ['israel', 'ישראל', 'il'], true)) {
            unset($mapped['country']);
            $mapped['countryCode'] = 'IL';
        }

        if (isset($address['phone'])) {
            // A number we cannot normalise still goes as written: the courier needs it.
            $mapped['phone'] = CustomerAddressPusher::internationalPhone($address['phone']) ?? $address['phone'];
        }

        return $mapped;
    }
}
