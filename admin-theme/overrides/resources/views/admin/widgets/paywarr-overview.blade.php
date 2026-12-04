{{-- Paywarr Admin Theme: the dashboard overview (Control Center), with Dashboard Studio in public/paywarr-admin. --}}
<x-filament-widgets::widget class="wa-studio-widget fi-wi-stats-overview">
<div class="wa-studio wa-v10" wire:poll.60s>
  <div class="wa-v10-heading"><div><span class="wa-eyebrow">WORKSPACE / OVERVIEW</span><h2>Business performance</h2></div><span class="wa-v10-period">30-day reporting · live overview</span></div>
        <div class="wa-metrics">
            @foreach($metrics as $metric)
                @if($metric->getUrl())<a href="{{ $metric->getUrl() }}" class="wa-metric wa-metric-{{ $loop->index }}">@else<div class="wa-metric wa-metric-{{ $loop->index }}">@endif
                    <div class="wa-metric-top"><span>{{ $metric->getLabel() }}</span><span class="wa-metric-icon" aria-hidden="true">@svg(['heroicon-o-banknotes','heroicon-o-server-stack','heroicon-o-chat-bubble-left-right','heroicon-o-document-text','heroicon-o-shopping-bag','heroicon-o-users'][$loop->index])</span></div>
                    <strong>{{ $metric->getValue() }}</strong><small>{{ $metric->getDescription() }}</small>
                @if($metric->getUrl())</a>@else</div>@endif
            @endforeach
        </div>

  <div class="wa-v10-layout">
    <div class="wa-v10-main">
      <section class="wa-detail wa-finance"><p class="wa-eyebrow">FINANCIAL PERFORMANCE</p><h3>Recurring revenue</h3>
                @forelse($mrr as $currency => $amount)
                    <div class="wa-finance-values"><div><small>Estimated MRR</small><strong>{{ number_format($amount, 2) }} {{ $currency }}</strong></div><div><small>Estimated ARR</small><strong>{{ number_format($amount * 12, 2) }} {{ $currency }}</strong></div></div>
                @empty <div class="wa-finance-values"><div><small>Estimated MRR</small><strong>—</strong></div><div><small>Estimated ARR</small><strong>—</strong></div></div><p>No recurring paid plans available.</p> @endforelse
                <p>Active recurring services · excludes free and one-time plans</p>
            </section>
      <section class="wa-detail"><h3>Recent orders</h3><p>Latest five orders</p><div class="wa-orders-head"><span>Customer / product</span><span>Amount / status</span><span>Created</span></div>
                @forelse($recentOrders as $order)
                    <div class="wa-order-row">
                        <div><strong>@if(isset($orderLinks[$order->getKey()]))<a class="wa-order-link" href="{{ $orderLinks[$order->getKey()] }}">Order #{{ $order->getKey() }}</a>@else Order #{{ $order->getKey() }} @endif · {{ $order->user?->name ?? 'Unknown customer' }}</strong><small>{{ $order->services->map(fn ($service) => $service->product?->name ?? 'Unknown product')->unique()->implode(', ') ?: 'No services' }}</small></div>
                        <div><strong>{{ number_format((float) $order->total, 2) }} {{ $order->currency_code }}</strong><small class="wa-order-status" data-status="{{ $order->services->map(fn ($service) => ucfirst($service->status instanceof \BackedEnum ? $service->status->value : $service->status))->unique()->implode(' / ') ?: 'No services' }}">{{ $order->services->map(fn ($service) => ucfirst($service->status instanceof \BackedEnum ? $service->status->value : $service->status))->unique()->implode(' / ') ?: 'No services' }}</small></div>
                        <small>{{ $order->created_at?->format('d M · H:i') }}</small>
                    </div>
                @empty
                    <div class="wa-empty">No orders available to display.</div>
                @endforelse
            </section>
    </div>
    <aside class="wa-v10-rail" aria-label="Customer and subscription activity">
      <section class="wa-detail"><h3>Customer growth</h3><p>New registrations · last 14 days</p><strong class="wa-growth-total">{{ array_sum(array_column($growth, 'count')) }} <small>new customers</small></strong>
                @if(count($growth))
                    @php $peak = max(1, max(array_column($growth, 'count'))); @endphp
                    <div class="wa-growth" role="img" aria-label="{{ array_sum(array_column($growth,'count')) }} new customers">
                    @foreach($growth as $day)<div title="{{ $day['label'] }}: {{ $day['count'] }}"><span>{{ $day['count'] }}</span><i style="height:{{ max(2, 70 * $day['count'] / $peak) }}px"></i><small>{{ $loop->first || $loop->last ? $day['label'] : '' }}</small></div>@endforeach
                    </div>
                @else <p>No customer data available.</p> @endif
            </section>
      <section class="wa-detail"><h3>Subscription breakdown</h3><p>Services grouped by current status</p>
                @php
                    $total = (int) $serviceBreakdown->sum('total');
                    $offset = 0;
                    $palette = ['active'=>'#55d9aa','suspended'=>'#ffc66d','cancelled'=>'#f08090','canceled'=>'#f08090','pending'=>'#91b9ff'];
                @endphp
                <div class="wa-breakdown">
                    <div class="wa-donut" role="img" aria-label="{{ $total }} subscriptions">
                        <svg viewBox="0 0 42 42" aria-hidden="true">
                            <circle cx="21" cy="21" r="15.9155" fill="none" stroke="#303c50" stroke-width="5"/>
                            @foreach($serviceBreakdown as $segment)
                                @php
                                    $status = $segment->status instanceof \BackedEnum ? $segment->status->value : $segment->status;
                                    $portion = $total > 0 ? 100 * (int) $segment->total / $total : 0;
                                @endphp
                                <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $palette[$status] ?? '#8293ae' }}" stroke-width="5" stroke-dasharray="{{ $portion }} {{ 100 - $portion }}" stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 21 21)"/>
                                @php $offset += $portion; @endphp
                            @endforeach
                        </svg><strong>{{ $total }}</strong>
                    </div>
                    <div class="wa-legend">
                @forelse($serviceBreakdown as $service)
                    <div class="wa-data-row"><span>{{ ucfirst($service->status instanceof \BackedEnum ? $service->status->value : $service->status) }}</span><strong>{{ $service->total }}</strong></div>
                @empty
                    <div class="wa-empty">No service data available to display.</div>
                @endforelse
                    </div>
                </div>
            </section>
      <section class="wa-detail wa-attention"><div class="wa-renew-head"><div><h3>Renewal queue</h3><p>Active services due in the next 30 days · first eight</p></div><span>{{ $overdue }} past due</span></div>
            @forelse($renewals as $service)
                <div class="wa-order-row"><div><strong>{{ $service->product?->name ?? 'Service' }} #{{ $service->getKey() }}</strong><small>{{ $service->user?->name ?? 'Unknown customer' }}</small></div><strong>{{ number_format((float) $service->price * $service->quantity, 2) }} {{ $service->currency_code }}</strong><small>{{ $service->expires_at?->format('d M Y') }}</small></div>
            @empty <div class="wa-empty">No upcoming renewals available.</div> @endforelse
        </section>
    </aside>
  </div>

  <div class="wa-extra-widgets">
    @foreach($mrr as $currency => $amount)
      <section class="wa-detail wa-extra-widget"><h3>MRR · {{ $currency }}</h3><strong class="wa-extra-value">{{ number_format($amount, 2) }} {{ $currency }}</strong><p>Estimated monthly recurring revenue</p></section>
      <section class="wa-detail wa-extra-widget"><h3>ARR · {{ $currency }}</h3><strong class="wa-extra-value">{{ number_format($amount * 12, 2) }} {{ $currency }}</strong><p>Estimated annual recurring revenue</p></section>
    @endforeach
    @if(count($growth))
      <section class="wa-detail wa-extra-widget"><h3>New customers today</h3><strong class="wa-extra-value">{{ end($growth)['count'] }}</strong><p>Registrations today</p></section>
      <section class="wa-detail wa-extra-widget"><h3>New customers · 7 days</h3><strong class="wa-extra-value">{{ array_sum(array_column(array_slice($growth, -7), 'count')) }}</strong><p>Registrations over the last seven calendar days</p></section>
      <section class="wa-detail wa-extra-widget"><h3>New customers · 14 days</h3><strong class="wa-extra-value">{{ array_sum(array_column($growth, 'count')) }}</strong><p>Registrations over the last fourteen calendar days</p></section>
    @endif
    @if(\App\Admin\Resources\ServiceResource::canAccess() && \App\Admin\Resources\ServiceResource::canViewAny())
      <section class="wa-detail wa-extra-widget"><h3>Past due services</h3><strong class="wa-extra-value">{{ $overdue }}</strong><p>Active services past their expiry date</p></section>
      <section class="wa-detail wa-extra-widget"><h3>Total subscriptions</h3><strong class="wa-extra-value">{{ $serviceBreakdown->sum('total') }}</strong><p>All visible service statuses</p></section>
      @foreach($serviceBreakdown as $segment)
        <section class="wa-detail wa-extra-widget"><h3>Services · {{ ucfirst($segment->status instanceof \BackedEnum ? $segment->status->value : $segment->status) }}</h3><strong class="wa-extra-value">{{ $segment->total }}</strong><p>Services in this status</p></section>
      @endforeach
    @endif

    @if(auth()->user()?->hasPermission('admin.services.view') && class_exists(\Paymenter\Extensions\Servers\Wizarr\Wizarr::class))
      @php
        $mediaCards = [];
        try {
          $base = \App\Models\Service::query()->where('status','active')->whereHas('product.server', fn ($q) => $q->where('extension','Wizarr'));
          $mediaCards['Free Paywarr subscriptions'] = (clone $base)->where('price',0)->count();
          $mediaCards['Paid Paywarr subscriptions'] = (clone $base)->where('price','>',0)->count();
          $mediaCards['Paywarr renewals · 7 days'] = (clone $base)->whereBetween('expires_at',[now(),now()->addDays(7)])->count();
        } catch (\Throwable $e) {}
        $inventory = null;
        try { $inventory = \Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrInventory::cached(); } catch (\Throwable $e) {}
        $complete = is_array($inventory) && count($inventory)>0 && collect($inventory)->every(fn ($b) => !empty($b['ok']));
        $invitations = $complete ? collect($inventory)->flatMap(fn ($b) => $b['invitations'] ?? []) : null;
        foreach (['pending'=>'Unused invitations','used'=>'Used invitations','expired'=>'Expired invitations'] as $status=>$label) {
          $mediaCards[$label] = $invitations?->filter(fn ($i) => ($i['progress'] ?? $i['status'] ?? '') === $status)->count();
        }
        $mediaCards['Media connections online'] = is_array($inventory) && count($inventory) ? collect($inventory)->filter(fn ($b) => !empty($b['ok']))->count() : null;
        $streamRows = null; $serverRows = null;
        try {
          $snapshot = \Illuminate\Support\Facades\Cache::remember('paywarr:media:dashboard:v1',60,function () {
            $client = (new \Paymenter\Extensions\Servers\Wizarr\Wizarr([]))->tracearrOrAny();
            $result = ['streams'=>null,'servers'=>null];
            if ($client) {
              try { $result['streams']=$client->streams(); } catch (\Throwable $e) {}
              try { $result['servers']=$client->servers(); } catch (\Throwable $e) {}
            }
            return $result;
          });
          $streamRows = $snapshot['streams']; $serverRows = $snapshot['servers'];
        } catch (\Throwable $e) {}
        $mediaCards['Active streams'] = is_array($streamRows) ? count($streamRows) : null;
        $mediaCards['Streaming accounts'] = is_array($streamRows) ? collect($streamRows)->filter(fn ($s)=>!empty($s['username']))->map(fn ($s)=>strtolower(($s['server_type'] ?? '').'|'.($s['server_name'] ?? '').'|'.$s['username']))->unique()->count() : null;
        foreach (['Jellyfin','Plex','Silo','Emby'] as $type) {
          $tracked = is_array($serverRows) && collect($serverRows)->contains(fn ($s)=>strtolower($s['server_type'] ?? '')===strtolower($type));
          $mediaCards[$type.' streams'] = $tracked && is_array($streamRows) ? collect($streamRows)->filter(fn ($s)=>strtolower($s['server_type'] ?? '')===strtolower($type))->count() : null;
        }
        $mediaCards['Tracearr servers online'] = is_array($serverRows) ? collect($serverRows)->where('status','up')->count() : null;
      @endphp
      @foreach($mediaCards as $label=>$value)
        <section class="wa-detail wa-extra-widget wa-media-tile" data-tone="{{ $value === null ? 'unavailable' : (str_contains($label,'online') ? 'online' : (str_contains($label,'Plex') ? 'plex' : 'blue')) }}">
<div class="wa-tile-head"><h3>{{ $label }}</h3><span class="wa-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7">
@if(str_contains($label,'online')) <rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h2M7 17.5h2"/>
@elseif(str_contains($label,'stream')) <circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4z"/>
@else <rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/> @endif
</svg></span></div><strong class="wa-extra-value">{{ $value ?? '—' }}</strong><div class="wa-tile-status"><i></i>{{ $value === null ? 'Data unavailable' : (str_contains($label,'online') ? 'Reported online' : 'Latest server snapshot') }}</div></section>
      @endforeach
    @endif
    <section class="wa-detail wa-extra-widget"><h3>Dashboard refresh</h3><strong class="wa-extra-value">{{ now()->format('H:i:s') }}</strong><p>Last server render · {{ now()->format('d M Y') }}</p></section>
  </div>

</div>
</x-filament-widgets::widget>
