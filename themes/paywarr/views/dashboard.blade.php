@php
    $user = Auth::user();
    $active = $user->services()->where('status', 'active')->count();
    $pending = $user->invoices()->where('status', 'pending')->count();
    $support = !config('settings.tickets_disabled', false);
    $danish = app()->getLocale() === 'da';
@endphp
<div class="hub hub-dashboard">
    <x-navigation.breadcrumb />
    <header class="hub-welcome">
        <div><h1>{{ $danish ? 'Velkommen tilbage' : 'Welcome back' }}, {{ $user->name }}</h1><p>{{ __('dashboard.dashboard_description') }}</p></div>
        <a class="hub-cta" href="{{ route('services') }}" wire:navigate>{{ __('dashboard.active_services') }} ↗</a>
    </header>
    {{-- Paywarr: the customer's requests (the same place as in Paymenter's default theme). --}}
    {!! hook('pages.dashboard.requests') !!}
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
        <section class="hub-tile hub-detail hub-quick">
            <h2>{{ $danish ? 'Genveje' : 'Quick actions' }}</h2>
            <a href="{{ url('/') }}#subscriptions">{{ $danish ? 'Se abonnementer' : 'Browse subscriptions' }} ↗</a>
            <a href="{{ route('invoices') }}" wire:navigate>{{ __('dashboard.unpaid_invoices') }} ↗</a>
            @if($support)<a href="{{ route('tickets.create') }}" wire:navigate>{{ $danish ? 'Kontakt support' : 'Contact support' }} ↗</a>@endif
        </section>
    </div>
    <section class="hub-tile hub-detail hub-invoices"><h2>{{ __('dashboard.unpaid_invoices') }}</h2><livewire:invoices.widget :limit="3" /><a class="hub-product-link" href="{{ route('invoices') }}" wire:navigate>{{ __('dashboard.view_all') }} ↗</a></section>
    @if($support)
    <section class="hub-tile hub-detail hub-invoices"><h2>{{ __('dashboard.open_tickets') }}</h2><livewire:tickets.widget /><a class="hub-product-link" href="{{ route('tickets') }}" wire:navigate>{{ __('dashboard.view_all') }} ↗</a></section>
    @endif
    {!! hook('pages.dashboard') !!}
</div>
