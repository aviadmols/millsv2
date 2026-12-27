{{-- On every admin page while a far next-charge date is waiting for approval. --}}
<a class="mills-far-banner" role="alert" href="{{ \App\Filament\Pages\Dashboard::getUrl() }}#far-charge-dates">
    <strong>{{ trans_choice('dashboard.far_dates_banner', $count, ['count' => $count]) }}</strong>
    <span>{{ __('dashboard.far_dates_banner_link') }}</span>
</a>
<style>
    .mills-far-banner {
        display: flex; gap: .75rem; flex-wrap: wrap; justify-content: space-between;
        margin-top: 1rem; padding: .75rem 1rem; border-radius: .5rem; font-size: .9rem;
        border: 1px solid rgb(217 119 6); background: rgb(255 251 235); color: rgb(120 53 15);
    }
    .mills-far-banner span { text-decoration: underline; }
</style>
