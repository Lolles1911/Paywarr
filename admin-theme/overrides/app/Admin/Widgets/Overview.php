<?php

// Paywarr Admin Theme: replaces Paymenter's own file (tools/paywarr-admin-theme.sh).
namespace App\Admin\Widgets;

use App\Enums\InvoiceTransactionStatus;
use App\Models\InvoiceTransaction;
use App\Models\Service;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Models\Ticket;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class Overview extends BaseWidget
{
    protected string $view = 'admin.widgets.paywarr-overview';

    protected function getViewData(): array
    {
        $orders = collect();
        $services = collect();
        $orderResource = 'App\\Admin\\Resources\\OrderResource';
        $serviceResource = 'App\\Admin\\Resources\\ServiceResource';
        if (class_exists($orderResource) && $orderResource::canAccess() && $orderResource::canViewAny()) {
            $orders = $orderResource::getEloquentQuery()->with(['user', 'services.product'])->latest('created_at')->limit(5)->get();
        }
        if (class_exists($serviceResource) && $serviceResource::canAccess() && $serviceResource::canViewAny()) {
            $services = $serviceResource::getEloquentQuery()->selectRaw('status, count(*) as total')->groupBy('status')->get();
        }
        $mrr = []; $renewals = collect(); $overdue = 0; $growth = []; $orderLinks = [];
        if ($serviceResource::canAccess() && $serviceResource::canViewAny()) {
            $active = $serviceResource::getEloquentQuery()->where('status', 'active');
            foreach ((clone $active)->with('plan')->lazyById(200) as $service) {
                $plan = $service->plan;
                if (!$plan || in_array($plan->type, ['free', 'one-time'], true)) continue;
                $amount = self::monthlyAmount((float) $service->price * $service->quantity, $plan->billing_unit, $plan->billing_period);
                $currency = $service->currency_code;
                $mrr[$currency] = ($mrr[$currency] ?? 0) + $amount;
            }
            $renewals = (clone $active)->whereBetween('expires_at', [today(), today()->addDays(30)])->with(['user','product'])->orderBy('expires_at')->limit(8)->get();
            $overdue = (clone $active)->where('expires_at', '<', today())->count();
        }
        foreach ($orders as $order) {
            if ($orderResource::canEdit($order)) $orderLinks[$order->getKey()] = $orderResource::getUrl('edit', ['record' => $order]);
        }
        $userResource = 'App\\Admin\\Resources\\UserResource';
        if ($userResource::canAccess() && $userResource::canViewAny()) {
            $counts = $userResource::getEloquentQuery()->where('created_at', '>=', today()->subDays(13))->selectRaw('DATE(created_at) as day, COUNT(*) as total')->groupByRaw('DATE(created_at)')->pluck('total','day');
            for ($i = 13; $i >= 0; $i--) {
                $day = today()->subDays($i);
                $growth[] = ['label'=>$day->format('d M'), 'count'=>(int) ($counts[$day->toDateString()] ?? 0)];
            }
        }
        return ['mrr'=>$mrr,'renewals'=>$renewals,'overdue'=>$overdue,'growth'=>$growth,'orderLinks'=>$orderLinks,'metrics' => $this->getStats(), 'recentOrders' => $orders, 'serviceBreakdown' => $services];
    }

    public static function monthlyAmount(float $price, ?string $unit, ?int $period): float
    {
        if (!$period || $period < 1) return 0;
        return match ($unit) {
            'day' => $price * 365 / 12 / $period,
            'week' => $price * 365 / 7 / 12 / $period,
            'month' => $price / $period,
            'year' => $price / 12 / $period,
            default => 0,
        };
    }

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $revenue = InvoiceTransaction::query()
            ->where('invoice_transactions.status', InvoiceTransactionStatus::Succeeded)
            ->where('is_credit_transaction', false)
            ->where('invoice_transactions.created_at', '>=', now()->subDays(30))
            ->join('invoices', 'invoices.id', '=', 'invoice_transactions.invoice_id')
            ->selectRaw('invoices.currency_code, SUM(invoice_transactions.amount) as total')
            ->groupBy('invoices.currency_code')->pluck('total', 'currency_code')
            ->map(fn ($amount, $currency) => number_format((float) $amount, 2) . ' ' . $currency)->implode(' / ');
        $revenue = $revenue ?: '0';

        $stats = [
            Stat::make('Revenue', $revenue)
                ->description('Successful payments · last 30 days')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('info'),
            Stat::make('Active services', Service::query()->where('status', 'active')->count())
                ->description('Currently active subscriptions')
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success'),
            Stat::make('Open tickets', Ticket::query()->where('status', '!=', 'closed')->count())
                ->description('Unresolved support requests')
                ->descriptionIcon('heroicon-m-chat-bubble-left-right')
                ->color('warning'),
            Stat::make('Pending invoices', Invoice::query()->where('status', 'pending')->count())
                ->description('Awaiting payment')->descriptionIcon('heroicon-m-document-text')->color('warning'),
            Stat::make('New orders', Order::query()->where('created_at', '>=', now()->subDays(30))->count())
                ->description('Orders · last 30 days')->descriptionIcon('heroicon-m-shopping-bag')->color('info'),
            Stat::make('Registered users', User::query()->count())
                ->description('Registered user accounts')->descriptionIcon('heroicon-m-users')->color('gray'),
        ];
        foreach (['InvoiceResource', 'ServiceResource', 'TicketResource', 'InvoiceResource', 'OrderResource', 'UserResource'] as $index => $resource) {
            $class = 'App\\Admin\\Resources\\' . $resource;
            if (class_exists($class) && $class::canAccess() && $class::canViewAny()) {
                $stats[$index]->url($class::getUrl('index'));
            }
        }
        return $stats;
    }

    public static function canView(): bool
    {
        return auth()->user()->hasPermission('admin.widgets.overview');
    }
}
