<?php

namespace App\Modules\MillsSubscriptions\Services\Shopify;

use App\Models\AppSetting;
use App\Models\PaymentLedger;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Support\ChargePreview;
use App\Modules\MillsSubscriptions\Support\DiscountResolver;
use App\Modules\MillsSubscriptions\Support\ShopifyErrors;
use App\Support\ShopifyId;
use Throwable;

/**
 * Creates the Shopify order for a charge that has ALREADY been paid.
 *
 * Money moved through PayMe before we get here, so the order is recorded as paid with an
 * inline transaction (kind: sale, status: success, gateway: manual, source: external) —
 * Shopify is not asked to collect anything, only to record what happened. This is why it
 * never completes the PREVIEW draft: that is a forecast, the charge is the truth.
 *
 * With `shopify.order_via_draft` on, the same payload is first placed as a fresh draft and
 * completed (PaidDraftOrderPlacer), because only such an order can be edited in Shopify.
 *
 * Every order goes through ShopifyOrderAttribution so it lands under the app's Sales
 * Channel (CLAUDE.md law #11) — a plain source_name does not populate Shopify's native
 * Channel column; the channel handle does.
 *
 * COMPENSATING, NEVER BLOCKING: the customer's card is already charged. If Shopify
 * refuses the order we log loudly and leave the ledger intact — we must never unwind or
 * re-attempt money because a downstream write failed. The missing order is a repairable
 * problem; a double charge is not.
 */
class OrderCreationService
{
    public function __construct(private readonly ShopifyAdminClient $client) {}

    /**
     * @return string|null the numeric Shopify order id, or null when it could not be created
     */
    public function createPaidOrder(Subscription $subscription, PaymentLedger $ledger): ?string
    {
        if (! $this->client->isConnected()) {
            SystemLog::error('billing', 'charge succeeded but Shopify is not connected — no order created', [
                'ledger_id' => $ledger->id,
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return $this->recordFailure($ledger, __('ledgers.order_error_not_connected'));
        }

        $lineItems = $this->lineItems($subscription);

        if ($lineItems === []) {
            SystemLog::error('billing', 'charge succeeded but the subscription has no products — no order created', [
                'ledger_id' => $ledger->id,
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return $this->recordFailure($ledger, __('ledgers.order_error_no_products'));
        }

        try {
            $order = [
                'line_items' => $lineItems,
                'financial_status' => 'paid',
                'currency' => $ledger->currency ?: 'ILS',
                'send_receipt' => false,
                'send_fulfillment_receipt' => false,
                // The customer has ALREADY paid by the time this runs. "obeying policy" let
                // Shopify refuse the order for a product it counted as out of stock — money
                // taken, no order (2026-12-01). Stock is still decremented; it is just not
                // allowed to veto an order that has been paid for.
                'inventory_behaviour' => 'decrement_ignoring_policy',
                'transactions' => [[
                    'kind' => 'sale',
                    'status' => 'success',
                    'amount' => (string) $ledger->amount,
                    // The name Shopify shows as the payment method. A LABEL — the money
                    // moved through PayMe and Shopify only records it, whatever this says.
                    'gateway' => self::gatewayLabel(),
                    'source' => (string) config('shopify.order_tx_source', 'external'),
                ]],
            ];

            // The order must total what was actually taken, or Shopify records it as
            // partially paid and it sits in the admin looking like an unpaid debt.
            $order = $this->reconcileToAmountPaid($order, $lineItems, $subscription, $ledger);

            // After reconciliation, so the tax is worked out on the prices and delivery the
            // order actually carries — and outside it, so an order that took an early exit
            // there (nothing to discount, a variant we could not price) is still taxed.
            $order = $this->applyVat($order, round((float) $ledger->amount, 2));

            if (! empty($subscription->customer?->shopify_customer_id)) {
                $order['customer'] = ['id' => (int) $subscription->customer->shopify_customer_id];
            }

            // Where the box goes. Attaching the customer does NOT put an address on the
            // order — Shopify copies nothing from the customer record for an order created
            // through the API — so without this every recurring order arrived unshippable.
            $order = $this->addShippingAddress($order, $subscription, $ledger);

            // The subscription's standing note — written by the customer or an admin — rides
            // on every order it produces, where the warehouse reads it.
            if (trim((string) $subscription->order_note) !== '') {
                $order['note'] = trim((string) $subscription->order_note);
            }

            // The ONLY path that stamps channel attribution — never bypass it.
            $order = ShopifyOrderAttribution::apply($order, $subscription->id);

            // A draft that became an order is one the merchant can edit; an order posted
            // directly is not. Null means the draft route is off or did not fit this charge.
            $drafts = new PaidDraftOrderPlacer($this->client);
            $placed = $drafts->recover($ledger);

            if ($placed === null && config('shopify.order_via_draft')) {
                $placed = $drafts->place($order, $ledger);
            }

            $response = $placed !== null
                ? ['order' => $placed]
                : $this->client->restPost('orders.json', ['order' => $order]);

            $orderId = ShopifyId::numeric((string) ($response['order']['id'] ?? ''));

            if ($orderId === '') {
                SystemLog::error('billing', 'Shopify refused the paid order', [
                    'ledger_id' => $ledger->id,
                    'response' => $response['errors'] ?? $response,
                ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

                // Shopify's own words — "shipping_address: country is not valid" is a thing
                // an admin can fix; "refused" is not.
                return $this->recordFailure($ledger, ShopifyErrors::describe($response['errors'] ?? $response));
            }

            // Success clears any earlier failure: a retried order that finally went through
            // must stop being reported as missing.
            $ledger->forceFill([
                'shopify_order_id' => $orderId,
                'order_error' => null,
                'order_attempted_at' => now(),
            ])->save();

            SystemLog::info('billing', 'Shopify order created for the charge', [
                'order_id' => $orderId,
                'order_name' => $response['order']['name'] ?? null,
                'amount' => (string) $ledger->amount,
                'ledger_id' => $ledger->id,
                'via' => $placed !== null ? 'draft' : 'direct',
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return $orderId;
        } catch (Throwable $e) {
            // The card is already charged. Log and move on — never let this unwind money.
            SystemLog::error('billing', 'order creation threw after a successful charge', [
                'ledger_id' => $ledger->id,
                'message' => $e->getMessage(),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return $this->recordFailure($ledger, $e->getMessage());
        }
    }

    /**
     * Write down, on the charge itself, why it has no order.
     *
     * The system log already had it; the screens did not. The billing history showed a
     * silent "—" and nothing flagged the customer who had paid and would receive nothing
     * (subscription 321: charged ₪414, no order, noticed four days later). On the charge,
     * the reason is where both the billing history and the home screen can read it.
     *
     * Never throws: this runs on the failure path of a charge that has already succeeded,
     * and being unable to record the failure must not become a second one.
     */
    private function recordFailure(PaymentLedger $ledger, string $reason): ?string
    {
        try {
            $ledger->forceFill([
                'order_error' => mb_substr(trim($reason) !== '' ? trim($reason) : __('subscriptions.shopify_refused_unknown'), 0, 1000),
                'order_attempted_at' => now(),
            ])->save();
        } catch (Throwable) {
            // The system log line above is the record of last resort.
        }

        return null;
    }

    /**
     * REST wants numeric variant ids, not GIDs.
     *
     * @return list<array{variant_id: int, quantity: int}>
     */
    private function lineItems(Subscription $subscription): array
    {
        $items = [];

        foreach (app(DraftOrderService::class)->lineItems($subscription) as $item) {
            $variantId = ShopifyId::numeric((string) $item['variantId']);
            if ($variantId === '') {
                continue;
            }

            $items[] = [
                'variant_id' => (int) $variantId,
                'quantity' => (int) $item['quantity'],
            ];
        }

        return $items;
    }

    /**
     * What Shopify names as the payment method on the orders we create.
     *
     * Set in Settings so it reads as the store's real processor ("PayMe") rather than
     * "manual". It is a label and nothing more: the charge went through PayMe and Shopify
     * only RECORDS it, so a refund issued in Shopify still returns nothing to the customer
     * whatever this says — the "החזר ללקוח" button on the payment ledger is the refund.
     */
    public static function gatewayLabel(): string
    {
        $label = trim((string) AppSetting::get('order_gateway_label', ''));

        return $label !== '' ? $label : (string) config('shopify.order_tx_gateway', 'manual');
    }

    /**
     * Put the customer's delivery address on the order.
     *
     * `customer: {id}` links the customer and nothing more: Shopify does not copy their
     * default address onto an order created through the API, the way its own checkout does.
     * That single missing step is why every order this system ever created arrived with no
     * address — the money taken, the order recorded, and nobody able to say where the box
     * goes (orders 74411, 74412, 74457).
     *
     * The address we hold locally IS the authority — it is what CustomerAddressPusher sends
     * to Shopify as the customer's default — so the same mapping is used here, and the
     * billing address is set to match: nothing in this system ever collects a separate one,
     * and leaving it empty makes an order look half-filled in every export that reads it.
     *
     * An address too thin to ship to does NOT block the order. The card is already charged,
     * and a missing order is worse than an unshippable one — but it is logged as the
     * operational problem it is, rather than being created quietly.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function addShippingAddress(array $order, Subscription $subscription, PaymentLedger $ledger): array
    {
        $customer = $subscription->customer;

        // Last chance for a customer who never got an address locally: the one Shopify has.
        if ($customer !== null && ! CustomerAddressPuller::hasAddress($customer)) {
            app(CustomerAddressPuller::class)->fromShopify($customer);
        }

        $address = array_filter([
            'first_name' => $customer?->first_name,
            'last_name' => $customer?->last_name,
            'address1' => $customer?->address1,
            'address2' => $customer?->address2,
            'city' => $customer?->city,
            'province' => $customer?->province,
            'country' => $customer?->country,
            'zip' => $customer?->zip,
            'phone' => $customer?->phone,
        ], fn ($v) => $v !== null && trim((string) $v) !== '');

        // A street and a city are the minimum a courier can work with. Anything less is not
        // a partial address, it is no address — and sending it would dress the same failure
        // up as success.
        if (empty($address['address1']) || empty($address['city'])) {
            SystemLog::warning('billing', 'order created with no deliverable address — nobody can ship it', [
                'ledger_id' => $ledger->id,
                'has_address1' => ! empty($address['address1']),
                'has_city' => ! empty($address['city']),
            ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

            return $order;
        }

        $order['shipping_address'] = $address;
        $order['billing_address'] = $address;

        return $order;
    }

    /**
     * Make the order total equal the money that was actually taken.
     *
     * Shopify derives an order's financial status from its TRANSACTIONS, so an order whose
     * lines add up to ₪171.00 carrying a ₪153.90 sale is not "paid" — it is PARTIALLY PAID,
     * with ₪17.10 outstanding, and it sits in the merchant's admin looking like a customer
     * who still owes money. Every discounted recurring order was created that way: the
     * discount was applied when calculating the charge and then never carried onto the
     * order it paid for.
     *
     * The fix is to state the discount on the order itself, as a named line the customer
     * can read on their invoice. `fixed_amount` rather than a percentage: the exact shekel
     * gap is the only value guaranteed to reconcile to the last agora, and a rounding
     * difference of one agora is enough to leave the order partially paid all over again.
     *
     * Priced from OUR cache so the arithmetic is ours end to end — Shopify pricing the
     * lines itself would reintroduce the very mismatch this exists to close. A line we
     * cannot price means we cannot do the sum honestly, so the order is created exactly as
     * before and the discrepancy is logged rather than papered over with a guessed number.
     *
     * @param  array<int, array<string, mixed>>  $lineItems
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function reconcileToAmountPaid(array $order, array $lineItems, Subscription $subscription, PaymentLedger $ledger): array
    {
        $paid = round((float) $ledger->amount, 2);

        if ($paid <= 0) {
            return $order;
        }

        $prices = ProductVariant::query()
            ->whereIn('shopify_variant_id', array_map(fn (array $l) => (string) $l['variant_id'], $lineItems))
            ->pluck('price', 'shopify_variant_id');

        $subtotal = 0.0;

        foreach ($lineItems as $i => $line) {
            $price = $prices[(string) $line['variant_id']] ?? null;

            if ($price === null) {
                SystemLog::warning('billing', 'order created without a reconciled total — a variant is not in the product cache', [
                    'variant_id' => $line['variant_id'],
                    'ledger_id' => $ledger->id,
                ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);

                return $order;
            }

            // Always two decimals: money sent as "171" and money sent as "171.00" are the
            // same number to PHP and not always to an API that parses currency strings.
            $order['line_items'][$i]['price'] = number_format((float) $price, 2, '.', '');
            $subtotal += round((float) $price, 2) * (int) $line['quantity'];
        }

        $subtotal = round($subtotal, 2);

        /*
         * Delivery, decided by the same arithmetic that priced the draft. The draft carried
         * the fee, so the amount charged includes it — and an order without the matching
         * shipping line is underpaid by exactly that fee, back in "partially paid" by the
         * other door. It also has to be known BEFORE the discount is worked out, because the
         * gap between the lines and the money is (products + delivery) − paid, not
         * products − paid.
         */
        $preview = ChargePreview::for($subscription, array_map(
            fn (array $l) => ['variant_id' => (string) $l['variant_id'], 'quantity' => (int) $l['quantity']],
            $lineItems,
        ));

        $shipping = round((float) $preview['shipping_fee'], 2);

        /*
         * Always a line, free delivery included — the store's own checkout writes
         * "משלוח חינם עד הבית" at ₪0.00. Shopify shows the parcel's weight ON the shipping
         * line, so an order without one gives the warehouse no weight and no delivery method.
         */
        $order['shipping_lines'] = [[
            'title' => $shipping > 0 ? (string) $preview['shipping_title'] : __('subscriptions.free_shipping_title'),
            'price' => number_format($shipping, 2, '.', ''),
            'code' => 'mills-subscription-delivery',
        ]];

        $discount = round(($subtotal + $shipping) - $paid, 2);

        if ($discount <= 0) {
            // Charged the full price, or more than the lines come to. Nothing to explain —
            // and inventing a NEGATIVE discount to force a match would be a lie on an invoice.
            if ($discount < 0) {
                SystemLog::warning('billing', 'the charge exceeds the order total — order left for a human to look at', [
                    'charged' => $paid,
                    'line_items_total' => $subtotal,
                    'shipping' => $shipping,
                    'ledger_id' => $ledger->id,
                ], ['subscription_id' => $subscription->id, 'customer_id' => $subscription->customer_id]);
            }

            return $order;
        }

        $order['discount_codes'] = [[
            'code' => $this->discountTitle($subscription),
            'amount' => number_format($discount, 2, '.', ''),
            'type' => 'fixed_amount',
        ]];

        return $order;
    }

    /**
     * State the VAT the prices already contain.
     *
     * Shopify does NOT work tax out for an order created through the API — its tax engine
     * runs at checkout, and an order posted here carries exactly the tax it is given. Given
     * none, the order says zero, and everything downstream believes it: invoice 134216
     * printed the food at "+0% מע״מ", the delivery as "פטור ממע״מ", and then found the only
     * line it thought taxable was the DISCOUNT — so it billed 18% of that, arriving at
     * minus ₪2.75 of VAT and a total ₪2.75 short of what the customer actually paid.
     *
     * Store prices include VAT, so `taxes_included` is true and each line's tax is the
     * portion already inside it: price × rate / (100 + rate). The order-level discount is
     * spread across the lines in proportion first, so the tax is worked out on what was
     * really paid for each line — and the last line absorbs the rounding, so the tax lines
     * add up to exactly the VAT inside the amount charged rather than a fraction more.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function applyVat(array $order, float $paid): array
    {
        $rate = round((float) AppSetting::get('vat_rate', '18'), 2);

        if ($rate <= 0) {
            return $order;   // a shop that does not charge VAT says nothing about it
        }

        // Every taxable component, keyed so the tax can be written back where it came from.
        $components = [];

        foreach ($order['line_items'] ?? [] as $i => $line) {
            $gross = round((float) ($line['price'] ?? 0) * (int) ($line['quantity'] ?? 1), 2);

            if ($gross > 0) {
                $components[] = ['path' => ['line_items', $i], 'gross' => $gross];
            }
        }

        foreach ($order['shipping_lines'] ?? [] as $i => $line) {
            $gross = round((float) ($line['price'] ?? 0), 2);

            if ($gross > 0) {
                $components[] = ['path' => ['shipping_lines', $i], 'gross' => $gross];
            }
        }

        $grossTotal = round(array_sum(array_column($components, 'gross')), 2);

        if ($components === [] || $grossTotal <= 0 || $paid <= 0) {
            return $order;
        }

        // The VAT actually inside the money taken. Every line's share must add up to this.
        $vatTotal = round($paid * $rate / (100 + $rate), 2);
        $title = trim((string) AppSetting::get('vat_title', '')) ?: __('subscriptions.vat');

        $allocated = 0.0;
        $last = count($components) - 1;

        foreach ($components as $index => $component) {
            $vat = $index === $last
                // The remainder, so a repeating third of an agora cannot make the tax lines
                // disagree with the total by a rounding error nobody can explain.
                ? round($vatTotal - $allocated, 2)
                : round($vatTotal * ($component['gross'] / $grossTotal), 2);

            $allocated = round($allocated + $vat, 2);

            [$group, $i] = $component['path'];

            $order[$group][$i]['tax_lines'] = [[
                'title' => $title,
                'rate' => $rate / 100,
                'price' => number_format($vat, 2, '.', ''),
            ]];
        }

        // The prices we send already contain the tax stated above — without this Shopify
        // reads them as net and adds the VAT on top, overcharging every customer.
        $order['taxes_included'] = true;

        return $order;
    }

    /**
     * What the discount is called on the customer's invoice.
     *
     * The rule's own name when a rule granted it — that is the wording the merchant chose
     * for customers to read — and the generic subscriber wording otherwise.
     */
    private function discountTitle(Subscription $subscription): string
    {
        $decision = DiscountResolver::for($subscription, app(DraftOrderService::class)->lineItems($subscription));

        $name = trim((string) ($decision['rule_name'] ?? ''));

        return $name !== '' ? $name : __('subscriptions.discount_title');
    }
}
