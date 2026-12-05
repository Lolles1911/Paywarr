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
    // From Paywarr: what each subscription includes; without it, prices and descriptions only.
    $store = app()->bound('wizarr.storefront') ? (array) app('wizarr.storefront') : [];
    $h = 'paywarr-theme::home.';
    $currency = session('currency', config('settings.default_currency'));
    // The cheapest plan of a product, for the price and how often it is paid.
    $cheapest = function ($product) use ($currency) {
        $best = null; $bestPrice = null;
        foreach ($product->availablePlans() as $plan) {
            $amount = $plan->type === 'free' ? 0.0 : (float) ($plan->prices->where('currency_code', $currency)->first()->price ?? INF);
            if ($bestPrice === null || $amount < $bestPrice) { $best = $plan; $bestPrice = $amount; }
        }
        return $best;
    };
    $period = function ($plan) use ($h) {
        if (!$plan || $plan->type === 'free') { return ''; }
        if ($plan->type === 'one-time') { return __($h . 'one_time'); }
        $unit = (string) $plan->billing_unit;
        return (int) $plan->billing_period <= 1 ? (__($h . 'per')[$unit] ?? '') : __($h . 'every', ['count' => (int) $plan->billing_period, 'unit' => __($h . 'units')[$unit] ?? $unit]);
    };
    $types = []; $trials = []; $anyStreams = false; $anyRequests = false;
    foreach ($store as $row) {
        $types = array_merge($types, $row['types'] ?? []);
        if (($row['trial_days'] ?? 0) > 0) { $trials[] = (int) $row['trial_days']; }
        $anyStreams = $anyStreams || ($row['streams'] ?? 0) > 0;
        $anyRequests = $anyRequests || !empty($row['requests']);
    }
    $types = array_values(array_intersect(['plex', 'jellyfin', 'emby', 'silo'], $types));
    $trialDays = $trials ? min($trials) : 0;
    $faq = [['fast', []]];
    if ($trialDays) { $faq[] = ['trial', ['days' => $trialDays]]; }
    if ($anyStreams) { $faq[] = ['screens', []]; }
    if ($anyRequests) { $faq[] = ['requests', []]; }
    $faq[] = ['devices', []];
    $faq[] = ['cancel', []];
    $user = auth()->user();
    $watch = $user && app()->bound('wizarr.watchLinks') ? array_slice((array) app('wizarr.watchLinks'), 0, 3) : [];
@endphp
<div class="hub hub-home" data-pw-home>
    <div class="hub-heading"><span>{{ config('app.name') }} / {{ __('paywarr-theme::home.subscriptions') }}</span><span class="hub-dot" aria-hidden="true"></span></div>
    <div class="hub-grid">
        <section class="hub-intro hub-tile" data-pw-parallax>
            <div class="hub-aurora" aria-hidden="true"><i></i><i></i><i></i></div>
            <div class="hub-orbit" aria-hidden="true" data-depth="18"><i></i><i></i><i></i><b>▶</b></div>
            <div class="hub-copy" data-depth="-6">
                @if($badge)<span class="hub-kicker">{{ $badge }}</span>@endif
                <h1>{!! $titleHtml !!}</h1>
                <div class="hub-description">{!! Str::markdown($text, $markdown) !!}</div>
                @if($shopLocked)
                    <a class="hub-cta" href="{{ auth()->check() ? route('extensions.wizarr.discord') : route('login') }}" wire:navigate>{{ auth()->check() ? __('paywarr-theme::home.locked_connect') : __('paywarr-theme::home.locked_login') }} <span aria-hidden="true">↗</span></a>
                @else
                    <a class="hub-cta" href="#subscriptions">{{ $button }} <span aria-hidden="true">↓</span></a>
                @endif
            </div>
        </section>

        {{-- Next to the headline: sign in for visitors, Watch for customers. --}}
        <section class="hub-account hub-tile pw-glow" data-pw-tilt>
            @if($user)
                <span class="hub-symbol"><x-ri-play-circle-line class="size-6" /></span>
                <div class="hub-account-body">
                    <h2>{{ __($h . 'welcome_back', ['name' => trim((string) ($user->first_name ?? '')) ?: $user->name]) }}</h2>
                    @foreach($watch as $link)
                        <a class="hub-account-button" href="{{ $link['url'] }}" target="_blank" rel="noopener">{{ $link['label'] }} <span aria-hidden="true">↗</span></a>
                    @endforeach
                    <a class="hub-account-link" href="{{ route('dashboard') }}" wire:navigate>{{ __($h . 'to_dashboard') }} <span aria-hidden="true">→</span></a>
                </div>
            @else
                <span class="hub-symbol"><x-ri-user-line class="size-6" /></span>
                <div class="hub-account-body">
                    @if($trialDays && !$shopLocked)<span class="pw-badge pw-badge-trial">{{ __($h . 'try_free', ['days' => $trialDays]) }}</span>@endif
                    <h2>{{ __($h . 'member_title') }}</h2>
                    <p>{{ __($h . 'member_text') }}</p>
                    <a class="hub-account-button" href="{{ route('login') }}" wire:navigate>{{ __($h . 'sign_in') }} <span aria-hidden="true">→</span></a>
                    @if(!config('settings.registration_disabled', false) && Route::has('register'))
                    <a class="hub-account-link" href="{{ route('register') }}" wire:navigate>{{ __($h . 'create_account') }}</a>
                    @endif
                </div>
            @endif
        </section>
        @if(theme('show_steps', true))
        <section class="hub-guide hub-tile" data-pw-reveal>
            <h2>{{ __('paywarr-theme::home.steps_title') }}</h2>
            <ol>
            @foreach([__('paywarr-theme::home.step1_title'), __('paywarr-theme::home.step2_title'), __('paywarr-theme::home.step3_title')] as $i => $step)
                <li><span>0{{ $i+1 }}</span>{{ $step }}</li>
            @endforeach
            </ol>
        </section>
        @endif
    </div>

    {{-- Right under the top: what is going on now (Paywarr Seasons' event card). --}}
    {!! hook('pages.home.top') !!}

    @if($categories->isNotEmpty() && !$shopLocked)
    <section id="subscriptions" class="hub-store">
        <div class="hub-heading" data-pw-reveal><h2>{{ __('paywarr-theme::home.subscriptions') }}</h2></div>
        @foreach($categories as $category)
        @php
            $products = $category->products->where('hidden', false)->sortBy('sort')->values();
            $children = $category->children()->orderBy('sort')->get();
        @endphp
        <div class="pw-shelf" style="--pw-cols: {{ max(1, min(3, $products->count() + $children->count())) }}">
            @if($categories->count() > 1 || $category->description)
            <header class="pw-shelf-head" data-pw-reveal>
                <h3>{{ $category->name }}</h3>
                @if(theme('show_category_description', true) && $category->description)<div class="hub-description">{!! $category->description !!}</div>@endif
            </header>
            @endif
            <div class="pw-prices">
                @foreach($products as $product)
                @php
                    $info = $store[$product->id] ?? [];
                    $plan = $cheapest($product);
                    $available = $product->stock !== 0 && $plan !== null;
                    $features = [];
                    foreach ($info['types'] ?? [] as $type) { $features[] = ucfirst($type); }
                    if (($info['streams'] ?? 0) > 0) { $features[] = trans_choice($h . 'streams', $info['streams']); }
                    if (!empty($info['requests'])) { $features[] = __($h . 'requests'); }
                    if (($info['extra_users'] ?? 0) > 0) { $features[] = trans_choice($h . 'extra_users', $info['extra_users']); }
                @endphp
                <article class="pw-price hub-tile pw-glow {{ !empty($info['popular']) ? 'is-popular' : '' }}" data-pw-tilt data-pw-reveal>
                    <div class="pw-price-art">
                        @if($product->image)
                            <img src="{{ Storage::url($product->image) }}" alt="" loading="lazy">
                        @elseif($category->image)
                            <img src="{{ Storage::url($category->image) }}" alt="" loading="lazy">
                        @else
                            <span class="pw-price-mark" aria-hidden="true">▶</span>
                        @endif
                        <div class="pw-price-badges">
                            @if(!empty($info['popular']))<span class="pw-badge pw-badge-popular">★ {{ __($h . 'popular') }}</span>@endif
                            @if(($info['trial_days'] ?? 0) > 0)<span class="pw-badge pw-badge-trial">{{ __($h . 'trial', ['days' => $info['trial_days']]) }}</span>@endif
                        </div>
                    </div>
                    <div class="pw-price-body">
                        <h4>{{ $product->name }}</h4>
                        @if($plan)
                        <p class="pw-price-amount"><strong>{{ $plan->price()->formatted->price }}</strong><span>{{ $period($plan) }}</span></p>
                        @endif
                        @if($features)
                        <ul class="pw-price-features">
                            @foreach($features as $feature)<li>{{ $feature }}</li>@endforeach
                        </ul>
                        @endif
                        @if($product->description)
                        <div class="pw-price-text hub-description">{!! $product->description !!}</div>
                        @endif
                        <div class="pw-price-actions">
                            @if($available)
                            <a class="hub-cta pw-price-cta" href="{{ route('products.checkout', ['category' => $category, 'product' => $product->slug]) }}" wire:navigate>{{ __($h . 'choose') }} <span aria-hidden="true">→</span></a>
                            @else
                            <span class="pw-price-soldout">{{ __($h . 'sold_out') }}</span>
                            @endif
                            <a class="pw-price-more" href="{{ route('products.show', ['category' => $category, 'product' => $product->slug]) }}" wire:navigate>{{ __($h . 'details') }}</a>
                        </div>
                    </div>
                </article>
                @endforeach
                @foreach($children as $child)
                <a class="pw-price hub-tile pw-glow pw-price-group" href="{{ route('category.show', ['category' => $child->slug]) }}" wire:navigate data-pw-tilt data-pw-reveal>
                    <div class="pw-price-body">
                        <h4>{{ $child->name }}</h4>
                        @if(theme('show_category_description', true) && $child->description)<div class="pw-price-text hub-description">{!! $child->description !!}</div>@endif
                        <span class="pw-price-more">{{ __('common.button.view_all') }} <span aria-hidden="true">↗</span></span>
                    </div>
                </a>
                @endforeach
            </div>
        </div>
        @endforeach
    </section>
    @endif

    {{-- Where to watch: the apps of the media servers the shop sells. --}}
    <section class="pw-apps hub-tile" data-pw-reveal>
        <div class="pw-apps-head">
            <h2>{{ __($h . 'apps_title') }}</h2>
            <p class="hub-description">{{ __($h . 'apps_text') }}</p>
            <div class="pw-devices" aria-hidden="true">
                <span><x-ri-tv-2-line class="size-7" /></span><span><x-ri-smartphone-line class="size-7" /></span><span><x-ri-tablet-line class="size-7" /></span><span><x-ri-macbook-line class="size-7" /></span>
            </div>
        </div>
        @if($types)
        <ul class="pw-apps-list">
            @foreach($types as $type)
            <li class="pw-app pw-app-{{ $type }}" data-pw-reveal><strong>{{ ucfirst($type) }}</strong><span>{{ __($h . 'devices')[$type] }}</span></li>
            @endforeach
        </ul>
        @endif
    </section>

    <section class="pw-faq" data-pw-reveal>
        <h2>{{ __($h . 'faq_title') }}</h2>
        <dl class="pw-faq-grid">
            @foreach($faq as [$key, $values])
            <div class="pw-faq-item hub-tile" data-pw-reveal><dt>{{ __($h . 'faq_' . $key . '_q', $values) }}</dt><dd>{{ __($h . 'faq_' . $key . '_a', $values) }}</dd></div>
            @endforeach
        </dl>
    </section>

    {!! hook('pages.home') !!}
</div>
{{-- The movement: cards that tilt and light up under the pointer, a headline that follows it, and sections that slide in.
     Nothing moves for visitors who asked for less motion. Runs again after wire:navigate. --}}
<script>
(function () {
    var root = document.querySelector('[data-pw-home]');
    if (!root || root.dataset.pwReady) return;
    root.dataset.pwReady = '1';
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var items = root.querySelectorAll('[data-pw-reveal]');
    if (still || !('IntersectionObserver' in window)) {
        items.forEach(function (el) { el.classList.add('is-in'); });
    } else {
        root.classList.add('pw-animate');
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                var siblings = Array.prototype.filter.call(entry.target.parentNode.children, function (c) { return c.hasAttribute('data-pw-reveal'); });
                entry.target.style.transitionDelay = Math.min(siblings.indexOf(entry.target), 6) * 80 + 'ms';
                entry.target.classList.add('is-in');
                io.unobserve(entry.target);
            });
        }, { rootMargin: '0px 0px -8% 0px' });
        items.forEach(function (el) { io.observe(el); });
    }
    if (still || !window.matchMedia('(hover: hover)').matches) return;
    root.querySelectorAll('[data-pw-tilt]').forEach(function (card) {
        card.addEventListener('pointermove', function (e) {
            var r = card.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
            card.style.setProperty('--mx', (x * 100) + '%');
            card.style.setProperty('--my', (y * 100) + '%');
            card.style.setProperty('--rx', ((0.5 - y) * 8).toFixed(2) + 'deg');
            card.style.setProperty('--ry', ((x - 0.5) * 10).toFixed(2) + 'deg');
            card.classList.add('is-tilting');
        });
        card.addEventListener('pointerleave', function () {
            card.classList.remove('is-tilting');
            card.style.removeProperty('--rx');
            card.style.removeProperty('--ry');
        });
    });
    var hero = root.querySelector('[data-pw-parallax]');
    if (hero) {
        var layers = hero.querySelectorAll('[data-depth]');
        hero.addEventListener('pointermove', function (e) {
            var r = hero.getBoundingClientRect(), x = (e.clientX - r.left) / r.width - 0.5, y = (e.clientY - r.top) / r.height - 0.5;
            hero.style.setProperty('--hx', (x * 100 + 50) + '%');
            hero.style.setProperty('--hy', (y * 100 + 50) + '%');
            layers.forEach(function (l) { var d = +l.dataset.depth; l.style.translate = (x * d) + 'px ' + (y * d) + 'px'; });
        });
        hero.addEventListener('pointerleave', function () { layers.forEach(function (l) { l.style.translate = ''; }); });
    }
})();
</script>
