@php
    $user = Auth::user();
    $active = $user->services()->where('status', 'active')->count();
    $pending = $user->invoices()->where('status', 'pending')->count();
    $support = !config('settings.tickets_disabled', false);
    $danish = app()->getLocale() === 'da';
    $hour = (int) now()->format('G');
    $greeting = $hour < 5 ? 'Good night' : ($hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening'));
    $first = trim((string) ($user->first_name ?? '')) ?: $user->name;
@endphp
<div class="hub hub-dashboard">
    <x-navigation.breadcrumb />
    <header class="hub-welcome">
        <div><h1>{{ $greeting }}, {{ $first }}</h1><p>{{ __('dashboard.dashboard_description') }}</p></div>
    </header>
    {{-- Paywarr: what needs doing, Watch, posters, requests, stats, movie night and more (the customer's home). --}}
    {!! hook('pages.dashboard.paywarr') !!}

    {{-- The account: compact, at the bottom. --}}
    <h2 class="hub-account-heading" style="margin:2rem 0 .8rem;font-size:13px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;opacity:.7">Account</h2>
    <div class="hub-dashboard-grid">
        <a class="hub-tile hub-stat services" href="{{ route('services') }}" wire:navigate><h2>{{ __('dashboard.active_services') }}</h2><strong class="hub-number">{{ $active }}</strong></a>
        <a class="hub-tile hub-stat" href="{{ route('invoices') }}" wire:navigate><h2>{{ __('dashboard.unpaid_invoices') }}</h2><strong class="hub-number">{{ $pending }}</strong></a>
        @if($support)
        <a class="hub-tile hub-stat" href="{{ route('tickets') }}" wire:navigate><h2>{{ __('dashboard.open_tickets') }}</h2><strong class="hub-number">{{ $user->tickets()->where('status', '!=', 'closed')->count() }}</strong></a>
        @endif
    </div>
    <div class="hub-detail-grid">
        <section class="hub-tile hub-detail">
            <h2>{{ $danish ? 'Mine abonnementer' : 'My subscriptions' }}</h2>
            <livewire:services.widget status="active" />
            @if(!$active)
            <div class="hub-empty"><p>{{ $danish ? 'Ingen aktive abonnementer' : 'No active subscriptions' }}</p><a class="hub-cta" href="{{ url('/') }}#subscriptions">{{ $danish ? 'Se abonnementer' : 'Explore plans' }} ↗</a></div>
            @endif
            <a class="hub-product-link" href="{{ route('services') }}" wire:navigate>{{ __('dashboard.view_all') }} ↗</a>
        </section>
        <section class="hub-tile hub-detail hub-invoices"><h2>{{ __('dashboard.unpaid_invoices') }}</h2><livewire:invoices.widget :limit="3" /><a class="hub-product-link" href="{{ route('invoices') }}" wire:navigate>{{ __('dashboard.view_all') }} ↗</a></section>
    </div>
    @if($support)
    <section class="hub-tile hub-detail hub-invoices"><h2>{{ __('dashboard.open_tickets') }}</h2><livewire:tickets.widget /><a class="hub-product-link" href="{{ route('tickets') }}" wire:navigate>{{ __('dashboard.view_all') }} ↗</a></section>
    @endif
    {!! hook('pages.dashboard') !!}
</div>
