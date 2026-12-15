<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\PaymentLedger;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\SystemLog;
use App\Modules\MillsSubscriptions\Enums\LedgerStatus;
use App\Modules\MillsSubscriptions\Enums\PaymentState;
use App\Modules\MillsSubscriptions\Enums\SubscriptionStatus;
use App\Modules\MillsSubscriptions\Services\CardUpdateService;
use App\Modules\MillsSubscriptions\Services\RefundService;
use App\Modules\MillsSubscriptions\Services\Shopify\DraftOrderService;
use App\Modules\MillsSubscriptions\Services\Shopify\OrderCancellationService;
use App\Modules\MillsSubscriptions\Services\Sms\SmsSender;
use App\Modules\MillsSubscriptions\Services\SubscriptionActions;
use App\Modules\MillsSubscriptions\Support\ChargePreview;
use App\Modules\MillsSubscriptions\Support\SmsTemplate;
use App\Modules\MillsSubscriptions\Support\Timeline;
use App\Modules\MillsSubscriptions\Support\VariantResolver;
use App\Support\ShopifyId;
use App\Support\StorefrontToken;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Throwable;

/**
 * The subscription screen and everything an admin can do from it.
 *
 * Two of these actions move money or stop it, so each says plainly what it is about to do
 * before it does it. "Charge now" is a REAL charge and cannot be undone from here, so it
 * confirms with the exact amount — and refuses outright when that amount is unknown,
 * because the one thing this system may not do with money is guess.
 */
class ViewSubscription extends ViewRecord
{
    protected static string $resource = SubscriptionResource::class;

    /**
     * The live PayMe card-update session, minted when the modal opens.
     *
     * Public because the Blade modal and its postMessage bridge read it. It holds a hosted
     * URL and a session id — never card data, and never the buyer_key.
     *
     * @var array<string, mixed>|null
     */
    public ?array $cardUpdateSession = null;

    /**
     * ONE button out front; everything else one click behind it.
     *
     * Nine buttons in a row ran off the edge of the screen and "Charge now" — the one that
     * takes money and cannot be undone — was the half that fell off. Editing the upcoming
     * order is the reason this screen gets opened, so it stays a button. Every other action
     * lives in the menu, where a row of destructive buttons cannot be hit by accident and
     * the header stays the same width whatever the subscription's state allows.
     *
     * The menu is FLAT on purpose. Filament draws a divider between nested groups, and it
     * draws that divider even when every action in the group is hidden — on a cancelled
     * subscription all six billing actions are hidden, so grouping would leave a stray line
     * above an empty gap. Splitting them would also mean restating each action's visibility
     * rule here, where it could drift from the action's own.
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->editUpcomingOrderAction(),

            ActionGroup::make([
                // The money, and the card it moves on.
                $this->updateCardAction(),
                $this->chargeNowAction(),
                $this->chargeAgainAction(),
                // The subscription's own rhythm.
                $this->pauseAction(),
                $this->resumeAction(),
                $this->changeChargeDateAction(),
                $this->postponeAction(),
                $this->buildDraftAction(),
                // Leaving this screen.
                $this->customerPortalAction(),
                EditAction::make(),
            ])
                ->label(__('subscriptions.more_actions'))
                ->icon(Heroicon::OutlinedEllipsisHorizontal)
                ->button()
                ->color('gray')
                // The panel is capped at 14rem by default, which cut "View the customer's
                // personal area" down to "View the customer's pe…". A menu that hides half of
                // its longest label is hinting at an option, not offering it.
                ->dropdownWidth(Width::ExtraSmall),
        ];
    }

    /**
     * Open the customer's personal area, exactly as they see it.
     *
     * The token is a READ-ONLY preview (30 minutes, GET-only, enforced in
     * VerifyStorefrontToken). Support staff have no business writing as the customer, and a
     * tool that can silently change someone's subscription is a liability, not a feature.
     */
    private function customerPortalAction(): Action
    {
        return Action::make('customerPortal')
            ->label(__('subscriptions.action_customer_portal'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->visible(fn (Subscription $record) => ! empty($record->customer?->shopify_customer_id)
                && config('shopify.storefront_url') !== null)
            ->url(fn (Subscription $record) => $this->portalUrl($record))
            ->openUrlInNewTab();
    }

    private function portalUrl(Subscription $record): ?string
    {
        $base = (string) config('shopify.storefront_url', '');
        $shopifyId = (string) ($record->customer?->shopify_customer_id ?? '');

        if ($base === '' || $shopifyId === '') {
            return null;
        }

        SystemLog::info('admin', 'customer portal opened by an admin (read-only)', [
            'admin_id' => auth()->id(),
        ], ['subscription_id' => $record->id, 'customer_id' => $record->customer_id]);

        return rtrim($base, '/').'?mills_preview='.urlencode(StorefrontToken::mintPreview($shopifyId));
    }

    /**
     * Change what goes out next: quantities, extra products, removals.
     *
     * The edit is stored on the SUBSCRIPTION, not just pushed at the Shopify draft — the
     * draft is a projection, so editing only it would leave the charge still billing the
     * original lines, and the customer would be charged for one thing and shipped another.
     *
     * It is a one-off: after the cycle is charged, the order goes back to the dogs' real
     * products. A permanent change belongs on the dog.
     */
    private function editUpcomingOrderAction(): Action
    {
        return Action::make('editUpcomingOrder')
            ->label(__('subscriptions.action_edit_upcoming'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('primary')
            ->modalHeading(__('subscriptions.action_edit_upcoming'))
            ->modalDescription(__('subscriptions.action_edit_upcoming_help'))
            ->modalWidth(Width::TwoExtraLarge)
            ->visible(fn (Subscription $record) => $record->status !== SubscriptionStatus::CANCELLED)
            ->fillForm(fn (Subscription $record) => ['lines' => $this->currentLines($record)])
            ->schema([
                Repeater::make('lines')
                    ->label(__('subscriptions.products'))
                    ->addActionLabel(__('subscriptions.add_product'))
                    ->reorderable(false)
                    ->columns(3)
                    // Live, so the money below answers the edit being made right now. An
                    // order editor that shows you the OLD total is how the wrong number
                    // gets saved with confidence.
                    ->live(debounce: 400)
                    ->schema([
                        Select::make('variant_id')
                            ->label(__('subscriptions.product'))
                            ->options(fn () => self::variantOptions())
                            ->searchable()
                            ->required()
                            ->columnSpan(2),
                        TextInput::make('quantity')
                            ->label(__('subscriptions.quantity'))
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                    ]),

                /*
                 * The whole point of this screen: which discount applies, and what the
                 * customer will actually be charged — priced from the store's own products
                 * and run through the SAME resolver that bills, so the two cannot disagree.
                 */
                Placeholder::make('charge_preview')
                    ->label(__('subscriptions.preview_heading'))
                    ->content(fn (Get $get, Subscription $record) => view(
                        'filament.infolists.charge-preview',
                        ['preview' => ChargePreview::for($record, self::formLines($get('lines')))],
                    )),
            ])
            ->action(function (Subscription $record, array $data) {
                $lines = collect($data['lines'] ?? [])
                    ->filter(fn ($line) => ! empty($line['variant_id']) && (int) ($line['quantity'] ?? 0) >= 1)
                    ->map(fn ($line) => [
                        'variant_id' => (string) $line['variant_id'],
                        'quantity' => (int) $line['quantity'],
                    ])
                    ->values()
                    ->all();

                if ($lines === []) {
                    Notification::make()
                        ->title(__('subscriptions.upcoming_needs_a_line'))
                        ->warning()
                        ->send();

                    return;
                }

                $record->forceFill([
                    'line_items_override' => $lines,
                    'line_items_overridden_at' => now(),
                ])->save();

                try {
                    // Rebuild the draft so the screen, the amount and the shipment agree.
                    $draft = $this->actions()->refreshUpcomingOrder($record->fresh());
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.draft_failed'), $e->getMessage());

                    return;
                }

                SystemLog::warning('admin', 'the upcoming order was edited by hand', [
                    'admin_id' => auth()->id(),
                    'lines' => $lines,
                    'new_total' => $draft['total'] ?? null,
                ], ['subscription_id' => $record->id, 'customer_id' => $record->customer_id]);

                Notification::make()
                    ->title(__('subscriptions.upcoming_updated', [
                        'total' => '₪'.number_format((float) ($draft['total'] ?? 0), 2),
                    ]))
                    ->success()
                    ->send();

                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    /**
     * The repeater's rows, cleaned into the shape the pricing understands.
     *
     * Called on every keystroke while the form is live, so a half-typed row — a product
     * chosen with no quantity yet, a blank line just added — must not blow up the preview
     * that is meant to be guiding the edit.
     *
     * @return list<array{variant_id: string, quantity: int}>
     */
    private static function formLines(mixed $lines): array
    {
        return collect(is_array($lines) ? $lines : [])
            ->filter(fn ($line) => is_array($line) && ! empty($line['variant_id']))
            ->map(fn ($line) => [
                'variant_id' => (string) $line['variant_id'],
                'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            ])
            ->values()
            ->all();
    }

    /**
     * What the next order currently contains — the override if one was made, otherwise the
     * lines derived from the dogs.
     *
     * @return list<array{variant_id: string, quantity: int}>
     */
    private function currentLines(Subscription $subscription): array
    {
        return collect(app(DraftOrderService::class)->lineItems($subscription))
            ->map(fn (array $line) => [
                'variant_id' => ShopifyId::numeric((string) $line['variantId']),
                'quantity' => (int) $line['quantity'],
            ])
            ->all();
    }

    /** @return array<string, string> */
    private static function variantOptions(): array
    {
        return ProductVariant::query()
            ->with('product')
            ->orderBy('product_id')
            ->orderBy('position')
            ->get()
            ->mapWithKeys(fn (ProductVariant $v) => [(string) $v->shopify_variant_id => VariantResolver::label($v)])
            ->all();
    }

    private function actions(): SubscriptionActions
    {
        return app(SubscriptionActions::class);
    }

    /** Stop billing. The dispatcher only selects ACTIVE rows, so this genuinely stops it. */
    private function pauseAction(): Action
    {
        return Action::make('pause')
            ->label(__('subscriptions.action_pause'))
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('subscriptions.action_pause'))
            ->modalDescription(__('subscriptions.action_pause_confirm'))
            ->visible(fn (Subscription $record) => $record->status === SubscriptionStatus::ACTIVE)
            ->action(function (Subscription $record) {
                try {
                    $this->actions()->pause($record);
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.action_failed'), $e->getMessage());

                    return;
                }

                Notification::make()->title(__('subscriptions.paused_ok'))->success()->send();
                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label(__('subscriptions.action_resume'))
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(__('subscriptions.action_resume'))
            ->modalDescription(__('subscriptions.action_resume_confirm'))
            ->visible(fn (Subscription $record) => in_array($record->status, [
                SubscriptionStatus::PAUSED,
                SubscriptionStatus::PAST_DUE,
            ], true))
            ->action(function (Subscription $record) {
                try {
                    $this->actions()->resume($record);
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.action_failed'), $e->getMessage());

                    return;
                }

                Notification::make()->title(__('subscriptions.resumed_ok'))->success()->send();
                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    /** Set the next charge date to any day from tomorrow on — earlier or later. */
    private function changeChargeDateAction(): Action
    {
        return Action::make('changeChargeDate')
            ->label(__('subscriptions.action_change_charge_date'))
            ->icon(Heroicon::OutlinedCalendar)
            ->color('gray')
            ->modalHeading(__('subscriptions.action_change_charge_date'))
            ->modalDescription(function (Subscription $record) {
                $last = PaymentLedger::query()
                    ->where('subscription_id', $record->id)
                    ->where('status', LedgerStatus::SUCCEEDED->value)
                    ->latest('executed_at')
                    ->first();

                return __('subscriptions.change_charge_date_description', [
                    'current' => $record->next_charge_at?->format('d/m/Y') ?? '—',
                    'last' => $last?->executed_at?->timezone('Asia/Jerusalem')->format('d/m/Y') ?? '—',
                ]);
            })
            ->visible(fn (Subscription $record) => $record->status !== SubscriptionStatus::CANCELLED)
            ->schema(fn (Subscription $record) => [
                DatePicker::make('date')
                    ->label(__('subscriptions.change_charge_date_field'))
                    ->helperText(__('subscriptions.change_charge_date_help'))
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->required()
                    ->minDate(now()->addDay()->startOfDay())
                    ->default(
                        $record->next_charge_at !== null && $record->next_charge_at->greaterThan(now()->endOfDay())
                            ? $record->next_charge_at
                            : now()->addDay(),
                    ),
            ])
            ->action(function (Subscription $record, array $data) {
                try {
                    $date = $this->actions()->changeNextChargeDate($record, Carbon::parse($data['date']));
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.action_failed'), $e->getMessage());

                    return;
                }

                Notification::make()
                    ->title(__('subscriptions.change_charge_date_ok', ['date' => $date->format('d/m/Y')]))
                    ->success()
                    ->send();

                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    /** Skip this cycle: push the next charge forward (default: one full period). */
    private function postponeAction(): Action
    {
        return Action::make('postpone')
            ->label(__('subscriptions.action_postpone'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->modalHeading(__('subscriptions.action_postpone'))
            ->modalDescription(__('subscriptions.action_postpone_confirm'))
            ->visible(fn (Subscription $record) => $record->status !== SubscriptionStatus::CANCELLED)
            ->schema(fn (Subscription $record) => [
                DatePicker::make('until')
                    ->label(__('subscriptions.postpone_until'))
                    ->helperText(__('subscriptions.postpone_help'))
                    ->native(false)
                    ->minDate(now()->addDay())
                    ->default(
                        ($record->next_charge_at ?? now())
                            ->copy()
                            ->addMonthsNoOverflow(max(1, (int) $record->frequency_months)),
                    ),
            ])
            ->action(function (Subscription $record, array $data) {
                try {
                    $until = $this->actions()->postponeNextCharge(
                        $record,
                        ! empty($data['until']) ? Carbon::parse($data['until']) : null,
                    );
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.action_failed'), $e->getMessage());

                    return;
                }

                Notification::make()
                    ->title(__('subscriptions.postponed_ok', ['date' => $until->toDateString()]))
                    ->success()
                    ->send();

                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    /** Charge this cycle now. REAL MONEY. */
    private function chargeNowAction(): Action
    {
        return Action::make('chargeNow')
            ->label(__('subscriptions.action_charge_now'))
            ->icon(Heroicon::OutlinedBolt)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('subscriptions.action_charge_now'))
            ->modalDescription(fn (Subscription $record) => $record->next_charge_amount
                ? __('subscriptions.action_charge_now_confirm', [
                    'amount' => '₪'.number_format((float) $record->next_charge_amount, 2),
                ])
                : __('subscriptions.action_charge_now_no_amount'))
            ->modalSubmitActionLabel(__('subscriptions.action_charge_now_submit'))
            // Not offered on a no-charge subscription: the orchestrator would refuse it, and a
            // button that can only fail is a question the admin should not have to ask.
            ->visible(fn (Subscription $record) => $record->status === SubscriptionStatus::ACTIVE
                && $record->payment_state !== PaymentState::NO_CHARGE)
            // No amount → no charge. The button is dead rather than guessing a number.
            ->disabled(fn (Subscription $record) => empty($record->next_charge_amount))
            ->action(fn (Subscription $record) => $this->reportCharge(
                $this->actions()->chargeNow($record, (int) auth()->id()),
                $record,
            ));
    }

    /**
     * Charge again within 24 hours of the last charge — the one way past the same-day wall.
     *
     * Its own button, not a checkbox on "charge now": the wall stops real duplicates
     * (subscription 197), so stepping over it should take a separate, explicit choice, made
     * with the earlier charge in front of the admin. Shown only while that window is open;
     * outside it "charge now" does the job.
     */
    private function chargeAgainAction(): Action
    {
        return Action::make('chargeAgain')
            ->label(__('subscriptions.action_charge_again'))
            ->icon(Heroicon::OutlinedBolt)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('subscriptions.action_charge_again'))
            ->modalDescription(function (Subscription $record) {
                $previous = PaymentLedger::chargedWithinDay($record->id);
                $next = ($record->next_charge_at ?? now())->copy()->addMonthsNoOverflow(max(1, (int) $record->frequency_months));

                return __('subscriptions.action_charge_again_confirm', [
                    'previous' => '₪'.number_format((float) $previous?->amount, 2),
                    'at' => $previous?->executed_at?->timezone('Asia/Jerusalem')->format('d/m/Y H:i') ?? '—',
                    'amount' => '₪'.number_format((float) $record->next_charge_amount, 2),
                    'next' => $next->format('d/m/Y'),
                ]);
            })
            ->modalSubmitActionLabel(__('subscriptions.action_charge_again_submit'))
            // The charge shown above, fixed when the dialog opened: sending this same
            // confirmation twice must charge once.
            ->schema([
                Hidden::make('after_ledger_id')
                    ->default(fn (Subscription $record) => PaymentLedger::chargedWithinDay($record->id)?->id),
            ])
            ->visible(fn (Subscription $record) => $record->status === SubscriptionStatus::ACTIVE
                && $record->payment_state !== PaymentState::NO_CHARGE
                && PaymentLedger::chargedWithinDay($record->id) !== null)
            ->disabled(fn (Subscription $record) => empty($record->next_charge_amount))
            ->action(fn (Subscription $record, array $data) => $this->reportCharge(
                $this->actions()->chargeAgain(
                    $record,
                    (int) auth()->id(),
                    isset($data['after_ledger_id']) ? (int) $data['after_ledger_id'] : null,
                ),
                $record,
            ));
    }

    /**
     * Say what a charge attempt actually did.
     *
     * "Charged" only when money moved. A charge refused because one already went through
     * came back as a success and was toasted "Charged, and the order was created" — four
     * times on subscription 136 on 2026-12-14, by three admins, none of whom charged anyone.
     *
     * @param  array<string, mixed>  $result
     */
    private function reportCharge(array $result, Subscription $record): void
    {
        $status = (string) ($result['status'] ?? 'failed');

        if ($status === 'already_charged') {
            $previous = PaymentLedger::query()->find($result['ledger_id'] ?? null);

            Notification::make()
                ->title(__('subscriptions.charge_not_done'))
                ->body($previous !== null
                    ? __('subscriptions.charge_blocked_recent', [
                        'amount' => '₪'.number_format((float) $previous->amount, 2),
                        'at' => $previous->executed_at?->timezone('Asia/Jerusalem')->format('d/m/Y H:i') ?? '—',
                    ])
                    : __('subscriptions.charge_status_already_charged'))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        if (! ($result['success'] ?? false) || $status !== 'charged') {
            Notification::make()
                ->title(__('subscriptions.charge_failed'))
                ->body($this->chargeError($result))
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->title(__('subscriptions.charged_ok'))->success()->send();
        $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
    }

    /**
     * Cancel one order from the history, and decide there and then whether to refund it.
     *
     * Mounted from the order card itself, with that order's id — the question "cancel this
     * order?" is asked where the order is, not from a page header that would first have to
     * ask which one.
     *
     * The two are separate decisions and the form says so. Cancelling stops a box going
     * out; refunding returns money. A customer who cancels after the box arrived gets no
     * refund. The refund runs FIRST and through PayMe, because that is where the money is —
     * Shopify's own cancel can carry a refund and we never use it: asked for here it would
     * be recorded and never paid, which is the whole reason this button exists.
     */
    public function cancelOrderAction(): Action
    {
        return Action::make('cancelOrder')
            ->label(__('subscriptions.cancel_order'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading(fn (array $arguments) => __('subscriptions.cancel_order_heading', [
                'order' => $arguments['order_name'] ?? '',
            ]))
            ->modalDescription(__('subscriptions.cancel_order_help'))
            ->modalSubmitActionLabel(__('subscriptions.cancel_order_submit'))
            ->schema(function (array $arguments): array {
                $ledger = self::ledgerForOrder((string) ($arguments['order_id'] ?? ''));
                $refundable = $ledger !== null ? self::refundable($ledger) : 0.0;

                return [
                    Toggle::make('refund')
                        ->label(__('subscriptions.cancel_order_refund'))
                        ->helperText($refundable > 0
                            ? __('subscriptions.cancel_order_refund_help', ['amount' => '₪'.number_format($refundable, 2)])
                            : __('subscriptions.cancel_order_no_refundable'))
                        // Off by default, and impossible when there is nothing to give back:
                        // money leaving the business is never the quiet default.
                        ->default(false)
                        ->disabled($refundable <= 0)
                        ->live(),

                    TextInput::make('amount')
                        ->label(__('ledgers.refund_amount'))
                        ->numeric()
                        ->prefix('₪')
                        ->minValue(0.01)
                        ->maxValue($refundable)
                        ->default($refundable)
                        ->visible(fn (Get $get) => (bool) $get('refund'))
                        ->required(fn (Get $get) => (bool) $get('refund')),

                    Toggle::make('restock')
                        ->label(__('subscriptions.cancel_order_restock'))
                        ->helperText(__('subscriptions.cancel_order_restock_help'))
                        ->default(true),

                    Textarea::make('reason')
                        ->label(__('ledgers.refund_reason'))
                        ->rows(2)
                        ->maxLength(200),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                $orderId = (string) ($arguments['order_id'] ?? '');
                $reason = trim((string) ($data['reason'] ?? ''));

                if ($orderId === '') {
                    return;
                }

                // Money first. If the refund fails there is nothing to unwind — and
                // cancelling anyway would leave a customer with no box and no money back.
                if ($data['refund'] ?? false) {
                    $ledger = self::ledgerForOrder($orderId);

                    if ($ledger === null) {
                        $this->fail(__('ledgers.refund_failed'), __('ledgers.refund_no_sale_id'));

                        return;
                    }

                    try {
                        app(RefundService::class)->refund(
                            $ledger,
                            (float) $data['amount'],
                            Timeline::admin((int) auth()->id()),
                            $reason,
                        );
                    } catch (Throwable $e) {
                        $key = 'ledgers.'.$e->getMessage();
                        $this->fail(__('ledgers.refund_failed'), __($key) === $key ? $e->getMessage() : __($key));

                        return;
                    }
                }

                try {
                    app(OrderCancellationService::class)->cancel($orderId, (bool) ($data['restock'] ?? true), $reason);
                } catch (Throwable $e) {
                    $key = 'subscriptions.'.$e->getMessage();

                    // The refund, if there was one, already happened and stands.
                    $this->fail(__('subscriptions.cancel_order_failed'), __($key) === $key ? $e->getMessage() : __($key));

                    return;
                }

                Notification::make()
                    ->title(__(($data['refund'] ?? false) ? 'subscriptions.cancel_order_done_refunded' : 'subscriptions.cancel_order_done'))
                    ->success()
                    ->persistent()
                    ->send();

                $this->redirect(static::getResource()::getUrl('view', ['record' => $this->record]));
            });
    }

    /** The charge that paid for a Shopify order, if this system took it. */
    private static function ledgerForOrder(string $orderId): ?PaymentLedger
    {
        return $orderId === '' ? null : PaymentLedger::query()
            ->where('shopify_order_id', $orderId)
            ->where('status', LedgerStatus::SUCCEEDED->value)
            ->latest('id')
            ->first();
    }

    /** What of that charge has not gone back yet. */
    private static function refundable(PaymentLedger $ledger): float
    {
        return max(0.0, round((float) $ledger->amount - (float) ($ledger->refunded_amount ?? 0), 2));
    }

    /** Build (or rebuild) the upcoming order in Shopify — which also refreshes the amount. */
    private function buildDraftAction(): Action
    {
        return Action::make('buildDraft')
            ->label(__('subscriptions.action_build_draft'))
            ->icon(Heroicon::OutlinedDocumentPlus)
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription(__('subscriptions.action_build_draft_confirm'))
            ->visible(fn (Subscription $record) => $record->status !== SubscriptionStatus::CANCELLED)
            ->action(function (Subscription $record) {
                try {
                    $draft = $this->actions()->refreshUpcomingOrder($record);
                } catch (Throwable $e) {
                    $this->fail(__('subscriptions.draft_failed'), $e->getMessage());

                    return;
                }

                if ($draft === []) {
                    Notification::make()
                        ->title(__('subscriptions.draft_no_products'))
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('subscriptions.draft_ok', [
                        'total' => '₪'.number_format((float) ($draft['total'] ?? 0), 2),
                    ]))
                    ->success()
                    ->send();

                $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));
            });
    }

    /**
     * Replace the customer's card, from the admin.
     *
     * The session is minted in mountUsing — NOT while the page renders. createSession() opens
     * a real sale at PayMe and puts a real (small) charge on the customer's card, so building
     * it on render would bill the customer every time an admin merely LOOKED at this screen.
     *
     * Two ways out of the modal, deliberately: the hosted page in an iframe (for staff sitting
     * with the customer on the phone), and the same link sent to the customer by SMS (for when
     * they are not). PayMe may refuse to be framed, and a flow whose only path is an iframe
     * somebody else controls is a flow that breaks silently.
     */
    private function updateCardAction(): Action
    {
        return Action::make('updateCard')
            ->label(__('subscriptions.action_update_card'))
            ->icon(Heroicon::OutlinedCreditCard)
            ->color(fn (Subscription $record) => $record->payment_state === PaymentState::NEEDS_CARD_UPDATE ? 'warning' : 'gray')
            ->modalHeading(__('subscriptions.action_update_card'))
            ->modalDescription(__('subscriptions.action_update_card_help', [
                'amount' => number_format(((int) config('payme.card_update_verification_agorot', 10)) / 100, 2),
            ]))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitAction(false)     // the work happens inside the iframe; there is nothing to submit
            ->modalCancelActionLabel(__('subscriptions.close'))
            ->visible(fn (Subscription $record) => $record->status !== SubscriptionStatus::CANCELLED
                && $record->customer !== null)
            ->mountUsing(function (Subscription $record) {
                try {
                    $this->cardUpdateSession = app(CardUpdateService::class)->createSession(
                        $record->customer,
                        $record,
                        Timeline::admin((int) auth()->id()),
                    );

                    SystemLog::info('admin', 'card-update session opened from the admin', [
                        'admin_id' => auth()->id(),
                    ], ['subscription_id' => $record->id, 'customer_id' => $record->customer_id]);
                } catch (Throwable $e) {
                    $this->cardUpdateSession = null;
                    $this->fail(__('subscriptions.card_update_failed'), $e->getMessage());
                }
            })
            ->modalContent(fn (Subscription $record) => view('filament.actions.card-update', [
                'session' => $this->cardUpdateSession,
                'record' => $record,
            ]));
    }

    /** Called by the callback page's postMessage once the card is actually stored. */
    public function cardUpdated(bool $ok = true): void
    {
        if (! $ok) {
            $this->fail(__('subscriptions.card_update_failed'), __('subscriptions.card_update_failed_body'));

            return;
        }

        Notification::make()->title(__('subscriptions.card_updated_ok'))->success()->send();

        $this->redirect(static::getResource()::getUrl('view', ['record' => $this->record]));
    }

    /** Send the customer the link instead — the card is entered on their own phone. */
    public function sendCardUpdateSms(): void
    {
        $url = (string) ($this->cardUpdateSession['hosted_url'] ?? '');
        $phone = (string) ($this->record->customer?->phone ?? '');

        if ($url === '' || $phone === '') {
            $this->fail(__('subscriptions.card_update_failed'), __('subscriptions.card_update_no_phone'));

            return;
        }

        $sent = app(SmsSender::class)->send($phone, SmsTemplate::render('subscriptions.sms_card_update', ['url' => $url]));

        if (! $sent) {
            $this->fail(__('subscriptions.card_update_failed'), __('subscriptions.card_update_sms_failed'));

            return;
        }

        SystemLog::info('admin', 'card-update link sent to the customer by SMS', [
            'admin_id' => auth()->id(),
        ], ['subscription_id' => $this->record->id, 'customer_id' => $this->record->customer_id]);

        Notification::make()->title(__('subscriptions.card_update_sms_sent'))->success()->send();
    }

    /** @param array<string, mixed> $result */
    private function chargeError(array $result): string
    {
        $status = (string) ($result['status'] ?? 'failed');
        $key = 'subscriptions.charge_status_'.$status;

        return __($key) !== $key
            ? __($key)
            : (string) ($result['error'] ?? $status);
    }

    private function fail(string $title, string $message): void
    {
        Notification::make()->title($title)->body($message)->danger()->persistent()->send();
    }
}
