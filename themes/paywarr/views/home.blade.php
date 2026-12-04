@php
    // The theme's texts (lang/). Newer Paymenter versions register them by
    // themselves; v1.5.9 doesn't, so do it here. Registering twice is harmless.
    app('translator')->addNamespace('paywarr-theme', base_path('themes/paywarr/lang'));
    // An empty field means the default text, in the visitor's language (lang/).
    $title = theme('hero_title', '') ?: __('paywarr-theme::home.title', ['name' => config('app.name')]);
    // The shop's own name gets the accent gradient where it appears in the headline.
    $titleHtml = str_replace(e(config('app.name')), '<span class="text-glow">' . e(config('app.name')) . '</span>', e($title));
    $badge = theme('hero_badge', '') ?: __('paywarr-theme::home.badge');
    $button = theme('hero_button', '') ?: __('paywarr-theme::home.button');
    $text = theme('home_page_text', '') ?: e(__('paywarr-theme::home.text'));
    $markdown = ['allow_unsafe_links' => false, 'renderer' => ['soft_break' => '<br>']];
    // Set by the Paywarr (Wizarr) extension when only Discord members may see the shop.
    $shopLocked = app()->bound('wizarr.shopLocked') && app('wizarr.shopLocked');
@endphp
<div class="hub">
    <div class="hub-heading"><span>{{ config('app.name') }} / {{ __('paywarr-theme::home.subscriptions') }}</span><span class="hub-dot" aria-hidden="true"></span></div>
    <div class="hub-grid">
        <section class="hub-intro hub-tile">
            <div class="hub-orbit" aria-hidden="true"><i></i><i></i><i></i><b>▶</b></div>
            <div class="hub-copy">
                @if($badge)<span class="hub-kicker">{{ $badge }}</span>@endif
                <h1>{!! $titleHtml !!}</h1>
                <div class="hub-description">{!! Str::markdown($text, $markdown) !!}</div>
                @if($shopLocked)
                    <a class="hub-cta" href="{{ auth()->check() ? route('extensions.wizarr.discord') : route('login') }}" wire:navigate>{{ auth()->check() ? __('paywarr-theme::home.locked_connect') : __('paywarr-theme::home.locked_login') }} <span aria-hidden="true">↗</span></a>
                @elseif($categories->isNotEmpty())
                    <a class="hub-cta" href="#subscriptions">{{ $button }} <span aria-hidden="true">↓</span></a>
                @endif
            </div>
        </section>
        <a class="hub-account hub-tile" href="{{ auth()->check() ? route('dashboard') : route('login') }}" wire:navigate>
            <span class="hub-symbol"><x-ri-user-line class="size-6" /></span>
            <div><h2>{{ auth()->check() ? __('navigation.dashboard') : __('navigation.login') }}</h2><span class="hub-arrow" aria-hidden="true">↗</span></div>
        </a>
        @if(theme('show_steps', true))
        <section class="hub-guide hub-tile">
            <h2>{{ __('paywarr-theme::home.steps_title') }}</h2>
            <ol>
            @foreach([__('paywarr-theme::home.step1_title'), __('paywarr-theme::home.step2_title'), __('paywarr-theme::home.step3_title')] as $i => $step)
                <li><span>0{{ $i+1 }}</span>{{ $step }}</li>
            @endforeach
            </ol>
        </section>
        @endif
    </div>
    @if($categories->isNotEmpty() && !$shopLocked)
    <section id="subscriptions" class="hub-store">
        <div class="hub-heading"><h2>{{ __('paywarr-theme::home.subscriptions') }}</h2><span>{{ $categories->count() }}</span></div>
        <div class="hub-products">
        @foreach($categories as $category)
            <a class="hub-product hub-tile" href="{{ route('category.show', ['category' => $category->slug]) }}" wire:navigate>
                <div class="hub-art">
                    @if($category->image)
                        <img src="{{ Storage::url($category->image) }}" alt="" loading="lazy">
                    @else
                        <x-ri-tv-2-line class="size-6" />
                    @endif
                    <span class="hub-index">0{{ $loop->iteration }}</span>
                </div>
                <div class="hub-product-copy">
                    <h3>{{ $category->name }}</h3>
                    @if(theme('show_category_description', true) && $category->description)
                    <div class="hub-description">{!! $category->description !!}</div>
                    @endif
                    <span class="hub-product-link">{{ __('common.button.view_all') }} <span aria-hidden="true">↗</span></span>
                </div>
            </a>
        @endforeach
        </div>
    </section>
    @endif
    {!! hook('pages.home') !!}
</div>
