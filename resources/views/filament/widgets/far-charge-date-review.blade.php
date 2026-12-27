{{-- Next-charge dates over two months past the last charge. Each waits for an admin. --}}
@php
    use App\Filament\Resources\Subscriptions\SubscriptionResource;
    use App\Modules\MillsSubscriptions\Support\FarChargeDates;
@endphp
<x-filament::section id="far-charge-dates">
    <x-slot name="heading">{{ __('dashboard.far_dates_heading') }}</x-slot>
    <x-slot name="description">{{ __('dashboard.far_dates_description') }}</x-slot>

    <div class="mills-far">
        @foreach ($this->getPending() as $subscription)
            @php $date = $subscription->next_charge_at->toDateString(); @endphp
            <div class="mills-far__row" wire:key="far-{{ $subscription->id }}-{{ $date }}">
                <div class="mills-far__who">
                    <a class="mills-far__name" href="{{ SubscriptionResource::getUrl('view', ['record' => $subscription]) }}">
                        {{ $subscription->customer?->fullName() }} · {{ $subscription->id }}
                    </a>
                    <div class="mills-far__meta">{{ $subscription->customer?->email }}</div>
                </div>

                <div>
                    <div class="mills-far__date">{{ __('subscriptions.next_charge') }}: {{ $subscription->next_charge_at->format('d/m/Y') }}</div>
                    <div class="mills-far__meta">
                        {{ __('dashboard.far_dates_last', ['date' => FarChargeDates::lastChargeAt($subscription)?->format('d/m/Y') ?? '—']) }}
                        · {{ __('dashboard.far_dates_saved_by', ['who' => FarChargeDates::savedBy($subscription) ?? __('dashboard.far_dates_by_unknown')]) }}
                    </div>
                </div>

                <x-filament::button color="success" icon="heroicon-o-check"
                    wire:click="approve({{ $subscription->id }}, '{{ $date }}')" wire:loading.attr="disabled">
                    {{ __('dashboard.far_dates_approve') }}
                </x-filament::button>

                <form class="mills-far__change" wire:submit="changeDate({{ $subscription->id }})">
                    <x-filament::input.wrapper>
                        <x-filament::input type="date" required :min="now()->addDay()->toDateString()"
                            :aria-label="__('subscriptions.change_charge_date_field')"
                            wire:model="newDates.{{ $subscription->id }}" />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" color="gray" wire:loading.attr="disabled">
                        {{ __('dashboard.far_dates_change') }}
                    </x-filament::button>
                </form>
            </div>
        @endforeach
    </div>

    <style>
        .mills-far { display: grid; gap: .5rem; }
        .mills-far__row {
            display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;
            padding: .625rem .75rem; border-radius: .5rem;
            border: 1px solid rgb(253 230 138); background: rgb(255 251 235 / .6);
        }
        .dark .mills-far__row { border-color: rgb(120 90 20); background: rgb(60 50 20 / .3); }
        .mills-far__who { flex: 1; min-width: 200px; }
        .mills-far__name, .mills-far__date { font-weight: 600; font-size: .9rem; }
        .mills-far__meta { color: rgb(113 113 122); font-size: .8rem; }
        .mills-far__change { display: flex; gap: .5rem; align-items: center; }
    </style>
</x-filament::section>
