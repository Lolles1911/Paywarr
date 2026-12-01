@php
    $t = \Paymenter\Extensions\Servers\Wizarr\Wizarr::t(...);
    $direct = fn (array $params = []) => route('extensions.wizarr.requests.direct', $params + ['service' => $serviceId, 'type' => $type]);
    $label = fn ($type) => $type === 'movie' ? $t('Movies') : $t('TV episodes');
@endphp
<div id="paywarr-requests" class="container mt-14">
    <style>{!! $css !!}</style>
    <header class="pr-head pr-hero">
        <div>
            <h1>{{ $t('Requests') }}</h1>
            <p class="pr-muted">{{ $t('Each movie or missing episode uses one credit.') }}</p>
        </div>
        <div class="pr-balance">
            <span class="pr-muted pr-small">{{ $label($type) }}</span>
            <strong>{{ $quota === null ? $t('Unlimited') : $quota }}</strong>
            @if($quota !== null)
                <span class="pr-muted pr-small">{{ $t('Credits left · :days days', ['days' => $days]) }}</span>
            @endif
            @if($topUpUrl)
                <div><a class="pr-button pr-empty-action" href="{{ $topUpUrl }}">{{ $t('Buy more requests') }}</a></div>
            @endif
        </div>
    </header>
    @if(count($sources) > 1 || $otherRequests)
        <nav class="pr-tabs" aria-label="{{ $t('Libraries') }}">
            @foreach($sources as $id => $source)
                <a href="{{ $direct(['service' => $id, 'view' => $view === 'mine' ? 'mine' : null, 'status' => $view === 'mine' ? $history['selected'] : null]) }}" @if($id === $serviceId) class="pr-active" aria-current="page" @endif>
                    {{ $source['service']->product->name }} · #{{ $id }}
                </a>
            @endforeach
            @if($otherRequests)
                <a href="{{ route('extensions.wizarr.requests') }}">{{ $t('Other libraries') }}</a>
            @endif
        </nav>
    @endif
    <nav class="pr-views" aria-label="{{ $t('Requests') }}">
        @foreach($types as $option)
            <a href="{{ $direct(['type' => $option]) }}" @if($view === 'browse' && $option === $type) aria-current="page" @endif>{{ $label($option) }}</a>
        @endforeach
        <a href="{{ $direct(['view' => 'mine']) }}" @if($view === 'mine') aria-current="page" @endif>{{ $t('My requests') }}</a>
    </nav>
    @if($error)
        <p class="pr-flash pr-error" role="alert">{{ $error }}</p>
    @endif
    @if($notice)
        <p class="pr-flash pr-ok" role="status">{{ $notice }}</p>
    @endif
    @if($view === 'mine')
        @if(!$history['filters']['all']['count'])
            <div class="pr-card">
                <p>{{ $t('You haven’t made any requests on this subscription yet.') }}</p>
                <a class="pr-button pr-empty-action" href="{{ $direct() }}">{{ $t('Find titles') }}</a>
            </div>
        @else
            <nav class="pr-tabs pr-filters" aria-label="{{ $t('Filter request history') }}">
                @foreach($history['filters'] as $key => $filter)
                    <a href="{{ $direct(['view' => 'mine', 'status' => $key === 'all' ? null : $key]) }}"
                        @if($history['selected'] === $key) class="pr-active" aria-current="page" @endif>
                        {{ $filter['label'] }} <span>{{ $filter['count'] }}</span>
                    </a>
                @endforeach
            </nav>
            <ul class="pr-card pr-list">
                @forelse($history['items'] as $record)
                    <li class="pr-line">
                        <div class="pr-grow">
                            <strong>{{ $record['title'] }}</strong>
                            @if($record['type'] === 'episode')
                                <div class="pr-muted pr-small">{{ $t('Season :season · Episode :episode', ['season' => $record['season'], 'episode' => $record['episode']]) }}</div>
                            @endif
                            <div class="pr-muted pr-small"><time datetime="{{ date(DATE_ATOM, $record['created']) }}">{{ date($t('M j, Y'), $record['created']) }}</time></div>
                            @if($record['due'] && in_array($record['state'], ['queued', 'requested'], true))
                                <div class="pr-muted pr-small">{{ $t('Refund check: :date', ['date' => date($t('M j, Y'), $record['due'])]) }}</div>
                            @endif
                        </div>
                        <span class="pr-badge {{ in_array($record['state'], ['imported', 'returned'], true) ? 'pr-b-ok' : 'pr-b-info' }}">{{ match($record['state']) {
                            'queued' => $t('Queued'),
                            'requested' => $t('Requested'),
                            'imported' => $t('Imported'),
                            'returned' => $t('Credit returned'),
                        } }}</span>
                    </li>
                @empty
                    <li class="pr-line pr-muted">{{ $t('No requests match this status.') }}</li>
                @endforelse
            </ul>
        @endif
    @else
        @if($series)
            <a class="pr-small" href="{{ $direct(['q' => $query]) }}">{{ $t('Back to series search') }}</a>
        @else
            <form class="pr-search" role="search" method="get" action="{{ route('extensions.wizarr.requests.direct') }}">
                <input type="hidden" name="service" value="{{ $serviceId }}">
                <input type="hidden" name="type" value="{{ $type }}">
                <input type="search" name="q" aria-label="{{ $type === 'movie' ? $t('Movie title') : $t('Series title') }}" placeholder="{{ $type === 'movie' ? $t('Movie title') : $t('Series title') }}" value="{{ $query }}" minlength="2" maxlength="100" required>
                <button>{{ $t('Search') }}</button>
            </form>
            @if($type === 'episode')
                <p class="pr-muted pr-small">{{ $t('Choose missing episodes from monitored series already in Sonarr.') }}</p>
            @endif
        @endif
        @if(!$results && !$error && ($series || mb_strlen($query) >= 2))
            <p class="pr-muted">{{ $series ? $t('No missing episodes found.') : $t('No results found.') }}</p>
        @endif
        @if($results)
            <ul class="pr-card pr-list pr-results">
                @foreach($results as $item)
                    @php
                        $id = (int) ($type === 'movie' ? ($item['tmdbId'] ?? 0) : ($item['id'] ?? 0));
                    @endphp
                    @continue($id <= 0)
                    <li class="pr-line">
                        <div class="pr-grow">
                            <strong>{{ $item['title'] }}</strong>
                            <div class="pr-muted pr-small">
                                @if($series)
                                    {{ $t('Season :season · Episode :episode', ['season' => $item['seasonNumber'], 'episode' => $item['episodeNumber']]) }}
                                @elseif(!empty($item['year']))
                                    {{ $item['year'] }}
                                @endif
                            </div>
                        </div>
                        @if($type === 'episode' && !$series)
                            <a class="pr-button" href="{{ $direct(['series' => $id, 'q' => $query]) }}">{{ $t('Choose episodes') }}</a>
                        @elseif(!empty($item['hasFile']))
                            <span class="pr-badge">{{ $t('Imported') }}</span>
                        @elseif(isset($pending[$series . ':' . $id]))
                            <span class="pr-badge">{{ $t('In My requests') }}</span>
                        @elseif($quota !== 0)
                            <form method="post" action="{{ route('extensions.wizarr.requests.direct.submit') }}">
                                @csrf
                                <input type="hidden" name="service" value="{{ $serviceId }}">
                                <input type="hidden" name="type" value="{{ $type }}">
                                <input type="hidden" name="item" value="{{ $id }}">
                                @if($series)
                                    <input type="hidden" name="series" value="{{ $series }}">
                                @endif
                                <input type="hidden" name="q" value="{{ $query }}">
                                <button class="pr-button">{{ $t('Request · 1 credit') }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
