<?php

namespace App\Filament\Widgets;

use App\Models\Subscription;
use App\Modules\MillsSubscriptions\Services\SubscriptionActions;
use App\Modules\MillsSubscriptions\Support\FarChargeDates;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/** Next-charge dates over two months past the last charge: approve each one, or change it. */
class FarChargeDateReview extends Widget
{
    // === CONSTANTS ===
    protected static ?int $sort = 1;

    protected string $view = 'filament.widgets.far-charge-date-review';

    protected int|string|array $columnSpan = 'full';

    /** @var array<int, string|null> the replacement date typed on each row, by subscription id */
    public array $newDates = [];

    public static function canView(): bool
    {
        return FarChargeDates::pending()->isNotEmpty();
    }

    /** @return Collection<int, Subscription> */
    public function getPending(): Collection
    {
        return FarChargeDates::pending();
    }

    public function approve(int $subscriptionId, string $date): void
    {
        if (! FarChargeDates::approve($subscriptionId, $date, (int) auth()->id())) {
            Notification::make()->title(__('dashboard.far_dates_stale'))->warning()->send();

            return;
        }

        Notification::make()->title(__('dashboard.far_dates_approved'))->success()->send();
    }

    public function changeDate(int $subscriptionId): void
    {
        $subscription = FarChargeDates::find($subscriptionId);

        if ($subscription === null) {
            Notification::make()->title(__('dashboard.far_dates_stale'))->warning()->send();

            return;
        }

        try {
            $typed = Carbon::createFromFormat('!Y-m-d', (string) ($this->newDates[$subscriptionId] ?? ''));
            $date = app(SubscriptionActions::class)->changeNextChargeDate($subscription, $typed);
        } catch (Throwable) {
            Notification::make()->title(__('dashboard.far_dates_invalid'))->danger()->send();

            return;
        }

        unset($this->newDates[$subscriptionId]);

        Notification::make()
            ->title(__('subscriptions.change_charge_date_ok', ['date' => $date->format('d/m/Y')]))
            ->success()
            ->send();
    }
}
